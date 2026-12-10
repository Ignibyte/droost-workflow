<?php

declare(strict_types=1);

namespace Droost\Workflow\Tests\Evidence;

use Droost\Workflow\Cli\ArgvDispatcher;
use Droost\Workflow\Cli\CliProcess;
use Droost\Workflow\Config\Phase;
use Droost\Workflow\Config\WorkflowConfig;
use Droost\Workflow\Event\RunEventLog;
use Droost\Workflow\Evidence\EvidenceStore;
use Droost\Workflow\Evidence\RunCoverage;
use Droost\Workflow\State\RunState;
use Droost\Workflow\Tests\WorkflowTestCase;
use Droost\Workflow\Vcs\CliVcs;

/**
 * After the fact: every changed file of custom code belongs to a run.
 *
 * The guard refuses an unheld edit while it is made, on a host whose hooks
 * run. A Codex session whose hooks were never reviewed is held by nothing,
 * and what it left is in the repository. These are real repositories with
 * commits and runs at fixed times, read the way `droost workflow:audit`
 * reads them.
 */
final class RunCoverageTest extends WorkflowTestCase {

  private const string MODULE = 'web/modules/custom/acme/acme.module';

  private const string THING = 'web/modules/custom/acme/src/Thing.php';

  /**
   * A change made while a completed run that declared it was open is its.
   */
  public function testChangeMadeUnderCompletedRunIsCovered(): void {
    [$root, $since] = $this->repository();
    $this->archive($root, 'run-a', '2026-11-02T09:00:00+00:00', '2026-11-02T09:30:00+00:00', ['web/modules/custom/acme']);
    $this->write($root, self::MODULE, "<?php // a\n");
    $this->write($root, self::THING, "<?php // thing\n");
    $this->write($root, 'README.md', "edited\n");
    $this->commit($root, '2026-11-02T09:35:00+00:00');

    $audit = $this->audit($root, $since);
    $this->assertSame(2, $audit['files'], 'the README is not custom code');
    $this->assertSame([], $audit['uncovered']);
    $this->assertSame([], $audit['in_progress']);
    $this->assertSame([
      ['file' => self::MODULE, 'run' => 'run-a', 'by' => 'declared'],
      ['file' => self::THING, 'run' => 'run-a', 'by' => 'declared'],
    ], $audit['covered'], 'a declared directory covers what is under it');
    $this->assertSame(['completed' => 1, 'open' => 0, 'other' => 0], $audit['runs']);
  }

  /**
   * A change no run names is uncovered, committed or not.
   */
  public function testChangeWithNoRunIsUncovered(): void {
    [$root, $since] = $this->repository();
    $this->write($root, self::MODULE, "<?php // by hand\n");
    $commit = $this->commit($root, '2026-11-02T09:35:00+00:00');
    $this->write($root, 'web/themes/custom/skin/skin.theme', "<?php\n");

    $audit = $this->audit($root, $since);
    $this->assertSame([], $audit['covered']);
    $this->assertSame([
      ['file' => self::MODULE, 'change' => 'commit ' . substr($commit, 0, 10), 'named_by' => []],
      ['file' => 'web/themes/custom/skin/skin.theme', 'change' => 'not committed', 'named_by' => []],
    ], $audit['uncovered']);
  }

  /**
   * A file a run finished and somebody changed afterwards is not the run's.
   *
   * The run named the file, and completed. The second commit was made with
   * no run open since the first, so the run does not answer for it.
   */
  public function testChangeAfterTheRunEndedIsNotTheRuns(): void {
    [$root, $since] = $this->repository();
    $this->archive($root, 'run-a', '2026-11-02T09:00:00+00:00', '2026-11-02T09:30:00+00:00', [self::MODULE, self::THING]);
    $this->write($root, self::MODULE, "<?php // a\n");
    $this->write($root, self::THING, "<?php // thing\n");
    $first = $this->commit($root, '2026-11-02T09:35:00+00:00');
    $this->write($root, self::MODULE, "<?php // by hand, later\n");
    $second = $this->commit($root, '2026-11-02T11:00:00+00:00');

    $audit = $this->audit($root, $since);
    $this->assertSame([['file' => self::THING, 'run' => 'run-a', 'by' => 'declared']], $audit['covered']);
    $this->assertSame([[
      'file' => self::MODULE,
      'change' => 'commit ' . substr($second, 0, 10),
      'named_by' => [['run' => 'run-a', 'state' => 'completed']],
    ],
    ], $audit['uncovered'], 'the change named is the one no run was open for');

    // Counted from the run's own commit, last month's run is still not this
    // week's edit.
    $audit = $this->audit($root, $first);
    $this->assertSame(1, $audit['files']);
    $this->assertSame(self::MODULE, $audit['uncovered'][0]['file'] ?? NULL);

    // And a hand edit never committed reads the same.
    $this->write($root, self::THING, "<?php // touched, not committed\n");
    $audit = $this->audit($root, $since);
    $this->assertSame([self::MODULE, self::THING], array_column($audit['uncovered'], 'file'));
    $this->assertSame('not committed', $audit['uncovered'][1]['change']);
  }

  /**
   * Work committed more than once during one run is all that run's.
   */
  public function testWorkCommittedTwiceInOneRunIsCovered(): void {
    [$root, $since] = $this->repository();
    $this->archive($root, 'run-a', '2026-11-02T09:00:00+00:00', '2026-11-02T10:00:00+00:00', [self::MODULE]);
    $this->write($root, self::MODULE, "<?php // first\n");
    $this->commit($root, '2026-11-02T09:20:00+00:00');
    $this->write($root, self::MODULE, "<?php // second\n");
    $this->commit($root, '2026-11-02T09:50:00+00:00');

    $audit = $this->audit($root, $since);
    $this->assertSame([], $audit['uncovered']);
    $this->assertSame([['file' => self::MODULE, 'run' => 'run-a', 'by' => 'declared']], $audit['covered']);
  }

  /**
   * A run that did not complete covers nothing; an open one is not in yet.
   */
  public function testOnlyCompletedRunCovers(): void {
    [$root, $since] = $this->repository();
    // Abandoned mid-code: archived by `reset --force`.
    $this->archive($root, 'run-b', '2026-11-02T09:00:00+00:00', '2026-11-02T09:30:00+00:00', [self::MODULE], FALSE);
    $this->write($root, self::MODULE, "<?php // b\n");
    $commit = $this->commit($root, '2026-11-02T09:35:00+00:00');

    $audit = $this->audit($root, $since);
    $this->assertSame([[
      'file' => self::MODULE,
      'change' => 'commit ' . substr($commit, 0, 10),
      'named_by' => [['run' => 'run-b', 'state' => 'abandoned']],
    ],
    ], $audit['uncovered']);
    $this->assertSame(['completed' => 0, 'open' => 0, 'other' => 1], $audit['runs']);

    // A run open now, with the file in its working tree.
    $state = RunState::begin('run-c', '2026-11-03T09:00:00+00:00', $this->config())->advanceTo(Phase::Code);
    file_put_contents($root . '/droost/droost-workflow/run.json', (string) json_encode($state->toArray()));
    (new EvidenceStore($root))->declare('run-c', 'plan', 'file', self::THING, '2026-11-03T09:01:00+00:00');
    $this->write($root, self::THING, "<?php // in progress\n");

    $audit = $this->audit($root, $since);
    $this->assertSame([['file' => self::THING, 'run' => 'run-c', 'by' => 'declared']], $audit['in_progress']);
    $this->assertSame([self::MODULE], array_column($audit['uncovered'], 'file'));
    $this->assertSame(['completed' => 0, 'open' => 1, 'other' => 1], $audit['runs']);
  }

  /**
   * A file the guard's diary shows a run writing is named by that run.
   */
  public function testFileWrittenThroughTheGuardIsNamed(): void {
    [$root, $since] = $this->repository();
    $this->archive($root, 'run-a', '2026-11-02T09:00:00+00:00', NULL, []);
    $row = static fn (string $tool, string $mode, string $verdict, string $at, string $subject): array => [
      'run' => 'run-a',
      'tool' => $tool,
      'mode' => $mode,
      'verdict' => $verdict,
      'at' => '2026-11-02T' . $at . '+00:00',
      'subject' => $subject,
    ];
    $rows = [
      $row('Write', 'pre-tool-use', 'allow', '09:10:00', self::MODULE),
      $row('Edit', 'pre-tool-use', 'refuse', '09:11:00', self::THING),
      $row('Bash', 'operator-commands', 'allow', '09:41:00', 'ls'),
    ];
    file_put_contents(
      $root . '/droost/droost-workflow/history/run-a.guard-calls.jsonl',
      implode("\n", array_map(static fn (array $row): string => (string) json_encode($row), $rows)) . "\n",
    );
    $this->write($root, self::MODULE, "<?php // a\n");
    $this->write($root, self::THING, "<?php // refused, written anyway\n");
    $this->commit($root, '2026-11-02T09:20:00+00:00');
    // A second commit, after the first and before the run's last diary row:
    // with no completion on record, the run was open until that row.
    $this->write($root, self::MODULE, "<?php // a, again\n");
    $this->commit($root, '2026-11-02T09:40:00+00:00');

    $audit = $this->audit($root, $since);
    $this->assertSame([['file' => self::MODULE, 'run' => 'run-a', 'by' => 'written']], $audit['covered']);
    $this->assertSame([self::THING], array_column($audit['uncovered'], 'file'), 'a refused write names nothing');
  }

  /**
   * The directories a project names as its own code are counted.
   */
  public function testCustomCodeLeverIsCounted(): void {
    [$root, $since] = $this->repository();
    $this->write($root, 'modules/cockpit/cockpit.module', "<?php\n");
    $this->write($root, 'docs/notes.md', "notes\n");
    $this->commit($root, '2026-11-02T09:35:00+00:00');

    $this->assertSame(0, $this->audit($root, $since)['files']);
    $audit = $this->audit($root, $since, ['modules']);
    $this->assertSame(['modules/cockpit/cockpit.module'], array_column($audit['uncovered'], 'file'));
  }

  /**
   * The verb: what it prints, and what it exits with.
   */
  public function testTheVerbPrintsAndExits(): void {
    [$root, $since] = $this->repository();
    $this->archive($root, 'run-a', '2026-11-02T09:00:00+00:00', '2026-11-02T09:30:00+00:00', [self::MODULE]);
    $this->write($root, self::MODULE, "<?php // a\n");
    $this->commit($root, '2026-11-02T09:35:00+00:00');

    [$exit, $out] = $this->verb($root, ['audit', '--since=' . $since]);
    $this->assertSame(0, $exit, $out);
    $this->assertStringContainsString('1 file(s) of custom code changed. 1 belong to a completed run, 0 to a run still open, 0 to no completed run.', $out);
    $this->assertStringContainsString(self::MODULE . '  run-a (declared)', $out);

    $this->write($root, self::THING, "<?php // by hand\n");
    $commit = $this->commit($root, '2026-11-02T11:00:00+00:00');
    [$exit, $out] = $this->verb($root, ['audit', '--since=' . $since]);
    $this->assertSame(1, $exit, $out);
    $this->assertStringContainsString('No completed run accounts for:', $out);
    $this->assertStringContainsString(self::THING . '  [commit ' . substr($commit, 0, 10) . ']  no run names this file', $out);

    [$exit, $out] = $this->verb($root, ['audit', '--since=' . $since, '--json']);
    $this->assertSame(1, $exit);
    $document = json_decode($out, TRUE);
    $this->assertIsArray($document);
    $this->assertSame('uncovered', $document['result'] ?? NULL);
    $this->assertSame(['ref' => $since, 'commit' => $since], $document['since'] ?? NULL);

    [$exit, $out] = $this->verb($root, ['audit']);
    $this->assertSame(2, $exit);
    $this->assertStringContainsString('audit --since=<commit>', $out);

    [$exit, $out] = $this->verb($root, ['audit', '--since=no-such-ref']);
    $this->assertSame(2, $exit);
    $this->assertStringContainsString('not a commit in this repository', $out);

    // A commit this branch does not descend from has no "since".
    $this->git($root, 'checkout -q -b side ' . $since);
    $this->write($root, 'notes.md', "side\n");
    $side = $this->commit($root, '2026-11-02T12:00:00+00:00');
    $this->git($root, 'checkout -q -');
    [$exit, $out] = $this->verb($root, ['audit', '--since=' . $side]);
    $this->assertSame(2, $exit);
    $this->assertStringContainsString('git merge-base', $out);
  }

  /**
   * The audit writes nothing.
   */
  public function testNothingIsWritten(): void {
    [$root, $since] = $this->repository();
    $this->write($root, self::MODULE, "<?php // by hand\n");
    $this->commit($root, '2026-11-02T09:35:00+00:00');
    $before = $this->git($root, 'status --porcelain --untracked-files=all --ignored');
    $this->verb($root, ['audit', '--since=' . $since]);
    $this->assertSame($before, $this->git($root, 'status --porcelain --untracked-files=all --ignored'), 'no store, no record, no log');

    // With records to read, they are read and left as they were.
    $this->archive($root, 'run-a', '2026-11-02T09:00:00+00:00', '2026-11-02T09:30:00+00:00', [self::MODULE]);
    $held = $this->tree($root . '/droost');
    [$exit] = $this->verb($root, ['audit', '--since=' . $since]);
    $this->assertSame(0, $exit);
    $this->assertSame($held, $this->tree($root . '/droost'));
  }

  /**
   * Every file under a directory, with a hash of what it holds.
   *
   * @param string $directory
   *   The directory.
   *
   * @return array<string, string>
   *   Path to hash, sorted.
   */
  private function tree(string $directory): array {
    $files = [];
    $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
    foreach ($walk as $file) {
      if ($file instanceof \SplFileInfo && $file->isFile()) {
        $files[$file->getPathname()] = (string) hash_file('sha256', $file->getPathname());
      }
    }
    ksort($files);

    return $files;
  }

  /**
   * A repository with a module in it and one commit, on 1 November.
   *
   * @return array{string, string}
   *   The project root and the base commit.
   */
  private function repository(): array {
    $root = $this->makeRoot();
    $this->write($root, self::MODULE, "<?php\n");
    $this->write($root, 'README.md', "readme\n");
    $this->git($root, 'init -q .');
    $since = $this->commit($root, '2026-11-01T10:00:00+00:00');
    mkdir($root . '/droost/droost-workflow/history', 0755, TRUE);

    return [$root, $since];
  }

  /**
   * Archives a run: its record, what it declared, and when it ended.
   *
   * @param string $root
   *   The project root.
   * @param string $id
   *   The run.
   * @param string $began
   *   When it began.
   * @param string|null $ended
   *   When it ended, or NULL for a run with no ending on record.
   * @param list<string> $files
   *   The files it declared.
   * @param bool $completed
   *   FALSE for a run archived mid-code.
   */
  private function archive(string $root, string $id, string $began, ?string $ended, array $files, bool $completed = TRUE): void {
    $state = RunState::begin($id, $began, $this->config())->advanceTo(Phase::Code);
    if ($completed) {
      $state = $state->advanceTo(Phase::Test)->advanceTo(Phase::Complete)->complete();
    }
    file_put_contents($root . '/droost/droost-workflow/history/' . $id . '.json', (string) json_encode($state->toArray()));
    $store = new EvidenceStore($root);
    foreach ($files as $file) {
      $store->declare($id, 'plan', 'file', $file, $began);
    }
    if ($ended !== NULL) {
      $log = new RunEventLog($root . '/droost/droost-workflow', NULL, static fn (): string => $ended);
      $log->append($id, NULL, $completed ? 'run.completed' : 'run.reset', []);
    }
    // The records are the project's, committed or ignored as it chooses;
    // here they are ignored, so a commit holds only the work.
    file_put_contents($root . '/.gitignore', "droost/\n.gitignore\n");
  }

  /**
   * The levers a recorded run is begun with.
   *
   * @return \Droost\Workflow\Config\WorkflowConfig
   *   The configuration.
   */
  private function config(): WorkflowConfig {
    return WorkflowConfig::fromArray(['mode' => 'agentic', 'preset' => 'medium'], 'test');
  }

  /**
   * Audits the repository, as of 4 November.
   *
   * @param string $root
   *   The project root.
   * @param string $since
   *   The commit to count from.
   * @param list<string> $customCode
   *   The directories the project names as its own code.
   *
   * @return array{files: int, covered: list<array{file: string, run: string, by: string}>, in_progress: list<array{file: string, run: string, by: string}>, uncovered: list<array{file: string, change: string, named_by: list<array{run: string, state: string}>}>, runs: array{completed: int, open: int, other: int}}
   *   The audit.
   */
  private function audit(string $root, string $since, array $customCode = []): array {
    $audit = (new RunCoverage(new CliVcs(CliProcess::run(...)), $customCode, '2026-11-04T00:00:00+00:00'))->since($root, $since);
    $this->assertNotNull($audit);

    return $audit;
  }

  /**
   * Runs the verb.
   *
   * @param string $root
   *   The project root.
   * @param list<string> $argv
   *   The verb and its arguments.
   *
   * @return array{int, string}
   *   The exit code, and everything printed.
   */
  private function verb(string $root, array $argv): array {
    $lines = [];
    $sink = static function (string $line) use (&$lines): void {
      $lines[] = $line;
    };
    $dispatcher = new ArgvDispatcher($sink, $sink, static fn (): string => '2026-11-04T00:00:00+00:00', static fn (): string => 'run-x');

    return [$dispatcher->dispatch($argv, $root), implode("\n", $lines)];
  }

  /**
   * Writes a file, with its directories.
   *
   * @param string $root
   *   The project root.
   * @param string $path
   *   The file, relative to it.
   * @param string $content
   *   What it holds.
   */
  private function write(string $root, string $path, string $content): void {
    if (!is_dir(dirname($root . '/' . $path))) {
      mkdir(dirname($root . '/' . $path), 0755, TRUE);
    }
    file_put_contents($root . '/' . $path, $content);
  }

  /**
   * Commits everything, authored at a time.
   *
   * @param string $root
   *   The project root.
   * @param string $at
   *   The author's time.
   *
   * @return string
   *   The commit.
   */
  private function commit(string $root, string $at): string {
    $this->git($root, 'add -A');
    $this->git(
      $root,
      '-c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false commit -q --allow-empty -m work',
      ['GIT_AUTHOR_DATE' => $at, 'GIT_COMMITTER_DATE' => $at],
    );

    return trim($this->git($root, 'rev-parse HEAD'));
  }

  /**
   * Runs git in the project.
   *
   * @param string $root
   *   The project root.
   * @param string $command
   *   The git arguments, as a shell would read them.
   * @param array<string, string> $env
   *   Environment for the call.
   *
   * @return string
   *   What it printed.
   */
  private function git(string $root, string $command, array $env = []): string {
    $prefix = '';
    foreach ($env as $name => $value) {
      $prefix .= $name . '=' . escapeshellarg($value) . ' ';
    }
    exec(sprintf('cd %s && %sgit %s 2>&1', escapeshellarg($root), $prefix, $command), $out, $exit);
    $this->assertSame(0, $exit, $command . ': ' . implode("\n", $out));

    return implode("\n", $out);
  }

}
