<?php

declare(strict_types=1);

namespace Droost\Workflow\Evidence;

use Droost\Workflow\Config\Phase;
use Droost\Workflow\Event\RunEventLog;
use Droost\Workflow\State\PhaseStatus;
use Droost\Workflow\State\RunState;
use Droost\Workflow\State\RunStateStore;
use Droost\Workflow\Vcs\FileHistoryInterface;
use Droost\Workflow\Vcs\VcsInterface;

/**
 * Whether every changed file of the project's own code belongs to a run.
 *
 * The guard refuses an edit made outside a run while it is being made, and
 * only on a host whose hooks are running. This is the question asked
 * afterwards, of the repository and the records, by anyone: since a commit,
 * which files of custom code changed, and was each change made while a run
 * that named the file was open, and did that run complete?
 *
 * A RUN NAMES A FILE when it declared it (`declare-changes --files`, a
 * directory covering what is under it) or when the guard's diary shows the
 * run writing it. A run COMPLETED when its record says so: every phase
 * passed and none is current. A CHANGE is a commit that touched the file, or
 * the working tree's version of it, and its time is the commit's author time
 * (which a rebase keeps) or now.
 *
 * A change is the run's when the run began before the change and ended after
 * the file's change before it: the run was open somewhere between the two.
 * So a file a run finished last month and somebody edited by hand last week
 * is not covered by last month's run, while work committed in two commits
 * during one run is.
 *
 * What this cannot see, and says so in the docs: an edit made by hand after
 * a run ended and committed together with that run's work is one change, and
 * reads as the run's. The records hold which files a run named and when it
 * was open, not the bytes it left.
 *
 * Read-only: no record, no log and no diary is written. The evidence store
 * is opened as every verb opens it, and only when the project has one.
 */
final class RunCoverage {

  /**
   * The guard's names for a tool call that writes a file.
   */
  private const array WRITES = ['Write', 'Edit', 'MultiEdit', 'NotebookEdit'];

  /**
   * Constructs a RunCoverage.
   *
   * @param \Droost\Workflow\Vcs\VcsInterface&\Droost\Workflow\Vcs\FileHistoryInterface $vcs
   *   The repository.
   * @param list<string> $customCode
   *   The directories the project names as its own code (`custom_code`).
   * @param string $now
   *   The time, ISO-8601: when a change still in the working tree was made,
   *   as far as anyone can say.
   */
  public function __construct(
    private readonly VcsInterface&FileHistoryInterface $vcs,
    private readonly array $customCode,
    private readonly string $now,
  ) {}

  /**
   * Audits what changed since a commit.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $since
   *   The commit the changes are counted from, already resolved.
   *
   * @return array{files: int, covered: list<array{file: string, run: string, by: string}>, in_progress: list<array{file: string, run: string, by: string}>, uncovered: list<array{file: string, change: string, named_by: list<array{run: string, state: string}>}>, runs: array{completed: int, open: int, other: int}}|null
   *   The audit, or NULL when the repository cannot say what changed.
   */
  public function since(string $projectRoot, string $since): ?array {
    $changed = $this->vcs->changedFiles($projectRoot, $since);
    $working = $this->vcs->changedFiles($projectRoot, NULL);
    if ($changed === NULL || $working === NULL) {
      return NULL;
    }
    $files = array_values(array_filter($changed, $this->isCustomCode(...)));
    $runs = $this->runs($projectRoot);
    $covered = [];
    $progress = [];
    $uncovered = [];
    foreach ($files as $file) {
      $changes = $this->changes($projectRoot, $file, $since, in_array($file, $working, TRUE));
      if ($changes === NULL) {
        return NULL;
      }
      $verdict = $this->judge($file, $changes, $runs);
      if ($verdict['state'] === 'covered') {
        $covered[] = ['file' => $file, 'run' => $verdict['run'], 'by' => $verdict['by']];
      }
      elseif ($verdict['state'] === 'open') {
        $progress[] = ['file' => $file, 'run' => $verdict['run'], 'by' => $verdict['by']];
      }
      else {
        $uncovered[] = ['file' => $file, 'change' => $verdict['change'], 'named_by' => $verdict['named_by']];
      }
    }
    $count = ['completed' => 0, 'open' => 0, 'other' => 0];
    foreach ($runs as $run) {
      $count[$run['state'] === 'completed' || $run['state'] === 'open' ? $run['state'] : 'other']++;
    }

    return [
      'files' => count($files),
      'covered' => $covered,
      'in_progress' => $progress,
      'uncovered' => $uncovered,
      'runs' => $count,
    ];
  }

  /**
   * Whether a path is the project's own code, as `require_run` reads it.
   *
   * Drupal's custom trees under any docroot, and the directories the
   * project names.
   *
   * @param string $path
   *   The path, relative to the project.
   *
   * @return bool
   *   TRUE when a change there is build work.
   */
  public function isCustomCode(string $path): bool {
    $path = ltrim(str_replace('\\', '/', $path), '/');
    if (preg_match('#(^|/)(modules|themes|profiles)/custom/#i', $path) === 1) {
      return TRUE;
    }
    foreach ($this->customCode as $directory) {
      if (str_starts_with($path, rtrim($directory, '/') . '/')) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * One file's changes since the commit, oldest first, each with its floor.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $file
   *   The file.
   * @param string $since
   *   The commit the changes are counted from.
   * @param bool $inWorkingTree
   *   Whether the working tree holds a version no commit does.
   *
   * @return list<array{label: string, at: string, after: string|null}>|null
   *   Each change, when it was made, and when the file's change before it
   *   was made (NULL when there was none); NULL when the repository cannot
   *   say.
   */
  private function changes(string $projectRoot, string $file, string $since, bool $inWorkingTree): ?array {
    $inRange = $this->vcs->fileCommits($projectRoot, $file, $since . '..HEAD');
    $before = $this->vcs->fileCommits($projectRoot, $file, $since, 1);
    if ($inRange === NULL || $before === NULL) {
      return NULL;
    }
    $changes = [];
    $after = $before === [] ? NULL : $before[0]['at'];
    foreach (array_reverse($inRange) as $commit) {
      $changes[] = ['label' => 'commit ' . substr($commit['commit'], 0, 10), 'at' => $commit['at'], 'after' => $after];
      $after = $commit['at'];
    }
    // A file the range holds no commit for is in the list because the
    // working tree differs from the base.
    if ($inWorkingTree || $changes === []) {
      $changes[] = ['label' => 'not committed', 'at' => $this->now, 'after' => $after];
    }

    return $changes;
  }

  /**
   * Whether each of a file's changes was made under a run that names it.
   *
   * @param string $file
   *   The file.
   * @param list<array{label: string, at: string, after: string|null}> $changes
   *   The file's changes, oldest first.
   * @param list<array{id: string, state: string, began: int, ended: int, declared: list<string>, wrote: list<string>}> $runs
   *   The recorded runs.
   *
   * @return array{state: string, run: string, by: string, change: string, named_by: list<array{run: string, state: string}>}
   *   `covered` with the run of the last change, `open` when a change is
   *   only a run's that has not ended, or `uncovered` with the first change
   *   no completed run accounts for and every run that names the file.
   */
  private function judge(string $file, array $changes, array $runs): array {
    $naming = [];
    foreach ($runs as $run) {
      $by = $this->names($run, $file);
      if ($by !== NULL) {
        $naming[] = $run + ['by' => $by];
      }
    }
    $namedBy = array_map(static fn (array $run): array => ['run' => $run['id'], 'state' => $run['state']], $naming);
    $last = ['state' => 'uncovered', 'run' => '', 'by' => '', 'change' => '', 'named_by' => $namedBy];
    $open = NULL;
    foreach ($changes as $change) {
      $at = self::time($change['at']);
      $after = $change['after'] === NULL ? NULL : self::time($change['after']);
      $found = NULL;
      foreach ($naming as $run) {
        if ($run['began'] > $at || ($after !== NULL && $run['ended'] < $after)) {
          continue;
        }
        // A completed run answers for the change; an open one only says the
        // answer is not in yet.
        if ($run['state'] === 'completed') {
          $found = $run;
          break;
        }
        if ($run['state'] === 'open') {
          $found ??= $run;
        }
      }
      if ($found === NULL) {
        return ['state' => 'uncovered', 'change' => $change['label']] + $last;
      }
      if ($found['state'] === 'open') {
        $open = $found;
      }
      $last = ['state' => 'covered', 'run' => $found['id'], 'by' => $found['by']] + $last;
    }
    if ($open !== NULL) {
      return ['state' => 'open', 'run' => $open['id'], 'by' => $open['by']] + $last;
    }

    return $last;
  }

  /**
   * How a run names a file, or NULL when it does not.
   *
   * @param array{id: string, state: string, began: int, ended: int, declared: list<string>, wrote: list<string>} $run
   *   The run.
   * @param string $file
   *   The file.
   *
   * @return string|null
   *   `declared`, `written`, or NULL.
   */
  private function names(array $run, string $file): ?string {
    $file = self::normalise($file);
    foreach ($run['declared'] as $declared) {
      if ($declared !== '' && ($file === $declared || str_starts_with($file, rtrim($declared, '/') . '/'))) {
        return 'declared';
      }
    }

    return in_array($file, $run['wrote'], TRUE) ? 'written' : NULL;
  }

  /**
   * Every recorded run: when it was open, how it ended, what it named.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return list<array{id: string, state: string, began: int, ended: int, declared: list<string>, wrote: list<string>}>
   *   The runs, oldest first, the open one last.
   */
  private function runs(string $projectRoot): array {
    $store = new RunStateStore($projectRoot);
    $states = $store->archived();
    try {
      $current = $store->load();
    }
    catch (\Throwable) {
      $current = NULL;
    }
    $archived = count($states);
    if ($current !== NULL) {
      $states[] = $current;
    }
    if ($states === []) {
      return [];
    }
    $ended = $this->endings($store->directory());
    $wrote = $this->written($projectRoot, $store->directory());
    $evidence = is_file(EvidenceStore::pathFor($projectRoot)) ? new EvidenceStore($projectRoot) : NULL;
    $now = self::time($this->now);
    $runs = [];
    foreach ($states as $index => $state) {
      $began = self::time($state->startedAt);
      $kind = self::state($state, $index < $archived);
      $declared = [];
      if ($evidence !== NULL) {
        try {
          $declared = array_map(self::normalise(...), $evidence->declared($state->runId, 'file'));
        }
        catch (\Throwable) {
          $declared = [];
        }
      }
      $runs[] = [
        'id' => $state->runId,
        'state' => $kind,
        'began' => $began,
        // A run still open is open now. One with no recorded end was open
        // at least until the last thing it wrote.
        'ended' => $kind === 'open' ? $now : max($began, $ended[$state->runId] ?? 0, $wrote[$state->runId]['last'] ?? 0),
        'declared' => array_values($declared),
        'wrote' => array_keys($wrote[$state->runId]['files'] ?? []),
      ];
    }

    return $runs;
  }

  /**
   * How a run's record says it ended.
   *
   * @param \Droost\Workflow\State\RunState $state
   *   The run.
   * @param bool $archived
   *   Whether the record is in history/: a run archived mid-phase was
   *   abandoned (`reset --force`), and only the project's current record
   *   can be open.
   *
   * @return string
   *   `completed`, `open`, `failed` or `abandoned`.
   */
  private static function state(RunState $state, bool $archived): string {
    if ($state->currentPhase === NULL) {
      return $state->statusOf(Phase::Complete) === PhaseStatus::Passed ? 'completed' : 'abandoned';
    }
    if ($state->statusOf($state->currentPhase) === PhaseStatus::Failed) {
      return 'failed';
    }

    return $archived ? 'abandoned' : 'open';
  }

  /**
   * When each run ended, from the run-event log.
   *
   * @param string $stateDir
   *   The state directory, absolute.
   *
   * @return array<string, int>
   *   Run id to the time of its last `run.completed` or `run.reset`.
   */
  private function endings(string $stateDir): array {
    $ended = [];
    // The log warns once when it cannot be read; an audit that reads
    // nothing from it falls back to what each run wrote.
    $log = new RunEventLog($stateDir, static function (string $line): void {});
    foreach ($log->read() as $event) {
      if ($event->type === 'run.completed' || $event->type === 'run.reset') {
        $ended[$event->runId] = max($ended[$event->runId] ?? 0, self::time($event->at));
      }
    }

    return $ended;
  }

  /**
   * The files each run wrote through the guard, and when it last did.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $stateDir
   *   The state directory, absolute.
   *
   * @return array<string, array{files: array<string, true>, last: int}>
   *   Run id to its files and the time of its last diary row.
   */
  private function written(string $projectRoot, string $stateDir): array {
    $runs = [];
    $diaries = glob($stateDir . '/history/*.guard-calls.jsonl') ?: [];
    $diaries[] = $stateDir . '/guard-calls.jsonl';
    $root = rtrim($projectRoot, '/') . '/';
    foreach ($diaries as $diary) {
      $handle = is_file($diary) ? @fopen($diary, 'r') : FALSE;
      if ($handle === FALSE) {
        continue;
      }
      while (($line = fgets($handle)) !== FALSE) {
        $row = json_decode($line, TRUE);
        if (!is_array($row) || !is_string($row['run'] ?? NULL) || $row['run'] === '') {
          continue;
        }
        $run = $row['run'];
        $runs[$run] ??= ['files' => [], 'last' => 0];
        if (is_string($row['at'] ?? NULL)) {
          $runs[$run]['last'] = max($runs[$run]['last'], self::time($row['at']));
        }
        $subject = $row['subject'] ?? NULL;
        if (!is_string($subject) || $subject === ''
          || !in_array($row['tool'] ?? NULL, self::WRITES, TRUE)
          || !in_array($row['verdict'] ?? NULL, ['allow', 'nudge'], TRUE)) {
          continue;
        }
        if (str_starts_with($subject, $root)) {
          $subject = substr($subject, strlen($root));
        }
        $runs[$run]['files'][self::normalise($subject)] = TRUE;
      }
      fclose($handle);
    }

    return $runs;
  }

  /**
   * A path in one shape, as the declaration audit spells it.
   *
   * @param string $path
   *   The path.
   *
   * @return string
   *   The normalised path.
   */
  private static function normalise(string $path): string {
    $path = str_replace('\\', '/', trim($path));
    $path = preg_replace('#/+#', '/', $path) ?? $path;
    while (str_starts_with($path, './')) {
      $path = substr($path, 2);
    }

    return ltrim($path, '/');
  }

  /**
   * A recorded time as seconds, 0 when it cannot be read.
   *
   * @param string $at
   *   The time, ISO-8601.
   *
   * @return int
   *   Seconds since the epoch.
   */
  private static function time(string $at): int {
    $seconds = strtotime($at);

    return $seconds === FALSE ? 0 : $seconds;
  }

}
