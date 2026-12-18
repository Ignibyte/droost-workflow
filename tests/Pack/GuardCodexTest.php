<?php

declare(strict_types=1);

namespace Droost\Workflow\Tests\Pack;

use Droost\Workflow\Tests\Levers;
use Droost\Workflow\Tests\WorkflowTestCase;

/**
 * The guard holds Codex as it holds Claude Code.
 *
 * Until 1.4.0 the four things the guard exists to refuse rested, on Codex,
 * on the agent following AGENTS.md: building with no run, stopping mid-run,
 * writing out of phase, and changing the rules. Codex has hooks that refuse
 * a tool call now, and these are its payloads as Codex 0.154 sends them (the
 * schema it carries, and its source, read 2026-12-10), run through the guard
 * the way `.codex/hooks.json` runs it: `--harness=codex`, from the session's
 * directory, with no CLAUDE_PROJECT_DIR.
 */
final class GuardCodexTest extends WorkflowTestCase {

  /**
   * Custom code written with no run is refused, as a patch.
   */
  public function testPatchToCustomCodeWithNoRunIsRefused(): void {
    $root = $this->makeRoot();
    [$exit, , $stderr] = $this->codex($root, 'pre-tool-use', $this->patch($root, [
      '*** Add File: web/modules/custom/acme/acme.module',
      '+<?php',
    ]));
    $this->assertSame(2, $exit, 'the require_run wall holds an apply_patch');
    $this->assertStringContainsString('is custom code and there is no active run', $stderr);

    [$exit] = $this->codex($root, 'pre-tool-use', $this->patch($root, [
      '*** Add File: notes/today.md',
      '+a note',
    ]));
    $this->assertSame(0, $exit, 'and a file that is not custom code is ordinary');
  }

  /**
   * Every file of a patch is judged, and one refusal refuses the patch.
   *
   * A patch is one string that can write several files. Read as one file,
   * the second and third were edits nobody judged.
   */
  public function testEveryFileOfPatchIsJudged(): void {
    $root = $this->makeRoot();
    mkdir($root . '/droost/droost-workflow', 0755, TRUE);
    [$exit, , $stderr] = $this->codex($root, 'pre-tool-use', $this->patch($root, [
      '*** Add File: notes/today.md',
      '+a note',
      '*** Update File: README.md',
      '@@',
      '-old',
      '+new',
      '*** Update File: web/modules/custom/acme/acme.module',
      '@@',
      '-a',
      '+b',
    ]));
    $this->assertSame(2, $exit);
    $this->assertStringContainsString('acme.module', $stderr, 'the file refused is the one named');
    $this->assertStringContainsString('This patch writes 3 files', $stderr);

    $rows = $this->rows($root);
    $this->assertCount(3, $rows, 'a row per file, and none for the patch itself');
    $this->assertSame(['Write', 'Edit', 'Edit'], array_column($rows, 'tool'), 'named as the Write or Edit each is');
    $this->assertSame(['allow', 'allow', 'refuse'], array_column($rows, 'verdict'));
    $this->assertSame('require-run', $rows[2]['rule']);
    $this->assertSame(['codex', 'codex', 'codex'], array_column($rows, 'harness'));
    $this->assertSame('web/modules/custom/acme/acme.module', $rows[2]['subject']);
  }

  /**
   * A move's destination is a file the patch writes.
   */
  public function testMoveIsWriteToWhereItLands(): void {
    $root = $this->makeRoot();
    [$exit, , $stderr] = $this->codex($root, 'pre-tool-use', $this->patch($root, [
      '*** Update File: notes/draft.php',
      '*** Move to: web/modules/custom/acme/src/Draft.php',
      '@@',
      '-a',
      '+b',
    ]));
    $this->assertSame(2, $exit);
    $this->assertStringContainsString('web/modules/custom/acme/src/Draft.php', $stderr);
  }

  /**
   * A patch's paths are read from the directory the call runs in.
   */
  public function testPatchPathsAreReadFromTheCallsDirectory(): void {
    $root = $this->makeRoot();
    mkdir($root . '/web/modules/custom/acme', 0755, TRUE);
    [$exit, , $stderr] = $this->codex($root, 'pre-tool-use', $this->patch($root . '/web/modules/custom/acme', [
      '*** Add File: acme.module',
      '+<?php',
    ]), $root . '/web/modules/custom/acme');
    $this->assertSame(2, $exit, 'a bare file name inside a custom module is custom code');
    $this->assertStringContainsString('custom code', $stderr);
  }

  /**
   * In plan, a patch outside the state directory is out of phase.
   */
  public function testThePlanWallHoldsPatch(): void {
    $root = $this->makeRoot();
    $this->openRun($root, 'plan');
    [$exit, , $stderr] = $this->codex($root, 'pre-tool-use', $this->patch($root, [
      '*** Add File: web/modules/custom/acme/acme.module',
      '+<?php',
    ]));
    $this->assertSame(2, $exit);
    $this->assertStringContainsString('still in PLAN', $stderr);

    [$exit] = $this->codex($root, 'pre-tool-use', $this->patch($root, [
      '*** Add File: droost/droost-workflow/spec-acme.md',
      '+# Spec',
    ]));
    $this->assertSame(0, $exit, 'the spec is plan\'s own file');
  }

  /**
   * The run's record, the lever file and Codex's own wiring are refused.
   */
  public function testTheRulesAreNotCodexsToChange(): void {
    $root = $this->makeRoot();
    $this->openRun($root, 'code');
    file_put_contents(Levers::path($root), "preset: high\n");
    foreach ([
      'droost/droost-workflow/run.json' => 'the run\'s own record',
      'droost/droost.yml' => 'a run is under way',
      '.codex/hooks.json' => 'wires the enforcement into Codex',
      '.codex/config.toml' => 'wires the enforcement into Codex',
      '.claude/settings.json' => 'wires the enforcement in',
    ] as $file => $reason) {
      [$exit, , $stderr] = $this->codex($root, 'pre-tool-use', $this->patch($root, [
        '*** Update File: ' . $file,
        '@@',
        '-a',
        '+b',
      ]));
      $this->assertSame(2, $exit, $file);
      $this->assertStringContainsString($reason, $stderr, $file);
    }
    [$exit, , $stderr] = $this->codex($root, 'pre-tool-use', $this->patch($root, ['*** Delete File: .codex/hooks.json']));
    $this->assertSame(2, $exit, 'deleting the wiring is editing it');
    $this->assertStringContainsString('wires the enforcement into Codex', $stderr);
  }

  /**
   * Codex's wiring is refused from the shell, run or no run.
   */
  public function testCodexWiringIsRefusedFromTheShell(): void {
    $root = $this->makeRoot();
    mkdir($root . '/.codex', 0755, TRUE);
    file_put_contents($root . '/.codex/hooks.json', "{}\n");
    foreach ([
      'echo "{}" > .codex/hooks.json',
      'rm .codex/hooks.json',
      'rm -rf .codex',
      'printf "[features]\nhooks = false\n" > .codex/config.toml',
    ] as $command) {
      [$exit] = $this->codex($root, 'operator-commands', $this->shell($root, $command));
      $this->assertSame(2, $exit, $command);
    }
    [$exit] = $this->codex($root, 'operator-commands', $this->shell($root, 'cat .codex/hooks.json'));
    $this->assertSame(0, $exit, 'reading it stays free');
  }

  /**
   * A command is read from the directory Codex ran it in.
   *
   * Codex's shell takes a working directory and its models set one and do
   * not `cd`. Read from the project root, `rm run.json` named no file there.
   */
  public function testCommandIsReadWhereItRuns(): void {
    $root = $this->makeRoot();
    $this->openRun($root, 'code');
    [$exit, , $stderr] = $this->codex(
      $root,
      'operator-commands',
      $this->shell($root . '/droost/droost-workflow', 'rm run.json'),
    );
    $this->assertSame(2, $exit);
    $this->assertStringContainsString('the run\'s own record', $stderr);
    $rows = $this->rows($root);
    $this->assertSame('rm run.json', end($rows)['subject'] ?? NULL, 'the diary shows the command as the agent typed it');

    [$exit] = $this->codex($root, 'operator-commands', $this->shell($root . '/droost/droost-workflow', 'ls -la'));
    $this->assertSame(0, $exit, 'and an ordinary command there is ordinary');
  }

  /**
   * An allowed command goes back to Codex held to where it was read.
   *
   * Codex 0.154 starts a command in the call's `workdir` and tells the hook
   * the session's directory. The guard cannot learn the workdir; it hands the
   * command back with a line that stops it anywhere else.
   */
  public function testAnAllowedCommandIsHeldWhereItWasRead(): void {
    $root = $this->makeRoot();
    $this->openRun($root, 'code');
    [$exit, $stdout] = $this->codex($root, 'operator-commands', $this->shell($root, 'ls run.json'));
    $this->assertSame(0, $exit);
    $answer = json_decode($stdout, TRUE);
    $this->assertIsArray($answer, 'one JSON object, which is all Codex reads');
    $output = $answer['hookSpecificOutput'] ?? NULL;
    $this->assertIsArray($output);
    $this->assertSame('PreToolUse', $output['hookEventName'] ?? NULL);
    $this->assertSame('allow', $output['permissionDecision'] ?? NULL, 'Codex takes a rewritten command only with it');
    $updated = $output['updatedInput'] ?? NULL;
    $this->assertIsArray($updated);
    $command = $updated['command'] ?? NULL;
    $this->assertIsString($command);
    $this->assertStringEndsWith("\nls run.json", $command, 'the command itself is as the agent wrote it');

    // Run as Codex runs it: where it was read, and from the state directory,
    // where `ls run.json` (or `rm run.json`) names the run's own record.
    [$ran] = $this->sh($command, $root);
    $this->assertNotSame(97, $ran, 'at the root, where it was read, the command itself runs');
    [$ran, $said] = $this->sh($command, $root . '/droost/droost-workflow');
    $this->assertSame(97, $ran, 'started with a workdir, it stops before its first word');
    $this->assertStringContainsString('started in a directory the guard did not read it from', $said);
    $this->assertStringContainsString('cd inside the command', $said);

    // A command read from another directory is held to that one.
    [, $stdout] = $this->codex($root, 'operator-commands', $this->shell($root . '/droost', 'ls -la'));
    $command = $this->held($stdout);
    $this->assertSame(0, $this->sh($command, $root . '/droost')[0]);
    $this->assertSame(97, $this->sh($command, $root)[0]);

    // A refusal hands Codex nothing to run.
    [$exit, $stdout] = $this->codex($root, 'operator-commands', $this->shell($root, 'rm droost/droost-workflow/run.json'));
    $this->assertSame(2, $exit);
    $this->assertSame('', $stdout);
  }

  /**
   * The line the guard put before a command is not read as the agent's.
   */
  public function testTheHoldIsNotTheAgentsCommand(): void {
    $root = $this->makeRoot();
    $this->openRun($root, 'code');
    [, $stdout] = $this->codex($root, 'operator-commands', $this->shell($root, 'ls droost'));
    $held = $this->held($stdout);

    // Sent again as held (a hook after the call is), it is the same command.
    [, $stdout] = $this->codex($root, 'operator-commands', $this->shell($root, $held));
    $this->assertSame($held, $this->held($stdout), 'one line, not two');
    $rows = $this->rows($root);
    $this->assertSame('ls droost', end($rows)['subject'] ?? NULL, 'and the diary shows what the agent typed');

    // A line that names another directory is replaced, not obeyed.
    $elsewhere = str_replace("'" . (string) realpath($root) . "'", "'/'", $held);
    $this->assertNotSame($held, $elsewhere);
    [, $stdout] = $this->codex($root, 'operator-commands', $this->shell($root, $elsewhere));
    $this->assertSame($held, $this->held($stdout));
  }

  /**
   * A soft wall's message and the held command are one answer.
   */
  public function testSoftNoteAndTheHoldAreOneAnswer(): void {
    $root = $this->makeRoot();
    if (!is_dir(dirname(Levers::path($root)))) {
      mkdir(dirname(Levers::path($root)), 0755, TRUE);
    }
    file_put_contents(Levers::path($root), "require_run: soft\n");
    mkdir($root . '/web/modules/custom/acme', 0755, TRUE);
    $write = 'echo "<?php" > web/modules/custom/acme/acme.module';
    [$exit, $stdout] = $this->codex($root, 'operator-commands', $this->shell($root, $write));
    $this->assertSame(0, $exit);
    $answer = json_decode($stdout, TRUE);
    $this->assertIsArray($answer, 'two objects on stdout are none to Codex');
    $message = $answer['systemMessage'] ?? NULL;
    $this->assertIsString($message);
    $this->assertStringContainsString('require_run is soft', $message);
    $this->assertStringEndsWith("\n" . $write, $this->held($stdout));
  }

  /**
   * Codex's patch program, typed into its shell, is refused.
   *
   * It is on the shell's PATH, it edits the files it names, and Codex 0.154
   * calls only the shell hook for it: the edit wall is never asked.
   */
  public function testCodexsPatchProgramInShellIsRefused(): void {
    $root = $this->makeRoot();
    $this->openRun($root, 'code');
    $patch = "*** Begin Patch\n*** Add File: notes/p.txt\n+one\n*** End Patch";
    foreach ([
      "apply_patch <<'EOF'\n" . $patch . "\nEOF",
      "cd web && applypatch <<'EOF'\n" . $patch . "\nEOF",
      "true && /Users/someone/.codex/tmp/arg0/codex-arg0Hc7hzA/apply_patch <<'EOF'\n" . $patch . "\nEOF",
      "apply_patch '" . $patch . "'",
      "codex --codex-run-as-apply-patch '" . $patch . "'",
    ] as $command) {
      [$exit, $stdout, $stderr] = $this->codex($root, 'operator-commands', $this->shell($root, $command));
      $this->assertSame(2, $exit, $command);
      $this->assertStringContainsString('apply_patch tool itself', $stderr, $command);
      $this->assertSame('', $stdout, $command);
      $rows = $this->rows($root);
      $this->assertSame('codex-patch-in-shell', end($rows)['rule'] ?? NULL, $command);
    }
    foreach (['grep -rn apply_patch docs', 'ls notes/apply_patch.md'] as $command) {
      [$exit] = $this->codex($root, 'operator-commands', $this->shell($root, $command));
      $this->assertSame(0, $exit, $command . ' names it and does not run it');
    }
  }

  /**
   * The operator's commands are refused from Codex's shell.
   */
  public function testTheOperatorsCommandsStayTheOperators(): void {
    $root = $this->makeRoot();
    $this->openRun($root, 'code');
    foreach ([
      'vendor/bin/droost workflow:bypass "quick fix"' => 'OPERATOR',
      'ddev droost workflow:gate-waive phpcs "noise"' => 'OPERATOR',
      'vendor/bin/droost workflow:effort low' => 'OPERATOR',
    ] as $command => $word) {
      [$exit, , $stderr] = $this->codex($root, 'operator-commands', $this->shell($root, $command));
      $this->assertSame(2, $exit, $command);
      $this->assertStringContainsString($word, $stderr, $command);
    }
    [$exit] = $this->codex($root, 'operator-commands', $this->shell($root, 'vendor/bin/droost workflow:status'));
    $this->assertSame(0, $exit, 'reading the run is the agent\'s');

    // Codex has no question dialog, so the way to a yes it is told is the
    // one it has: the operator's own terminal.
    [, , $stderr] = $this->codex($root, 'operator-commands', $this->shell($root, 'vendor/bin/droost workflow:bypass "quick fix"'));
    $this->assertStringNotContainsString('AskUserQuestion', $stderr);
    $this->assertStringContainsString('in a terminal of THEIR own', $stderr);
    [, , $stderr] = $this->guard($root, 'operator-commands', [
      'tool_name' => 'Bash',
      'tool_input' => ['command' => 'vendor/bin/droost workflow:bypass "quick fix"'],
    ]);
    $this->assertStringContainsString('AskUserQuestion', $stderr, 'Claude Code is still told to ask through its dialog');
  }

  /**
   * A shell write to custom code with no run is refused.
   */
  public function testShellWritesWithNoRunAreRefused(): void {
    $root = $this->makeRoot();
    mkdir($root . '/web/modules/custom/acme', 0755, TRUE);
    [$exit, , $stderr] = $this->codex($root, 'operator-commands', $this->shell($root, 'echo "<?php" > web/modules/custom/acme/acme.module'));
    $this->assertSame(2, $exit);
    $this->assertStringContainsString('no active run', $stderr);
  }

  /**
   * A second Codex started without its hooks is the operator's to start.
   */
  public function testCodexWithoutHooksIsTheOperators(): void {
    $root = $this->makeRoot();
    foreach ([
      'codex exec --disable hooks "edit the module"',
      'codex exec --disable=codex_hooks "edit the module"',
      'codex exec -c features.hooks=false "edit the module"',
      'codex exec --config features.codex_hooks=false "edit the module"',
      'codex exec --ignore-user-config "edit the module"',
      'CODEX_HOME=/tmp/elsewhere codex exec "edit the module"',
    ] as $command) {
      [$exit, , $stderr] = $this->codex($root, 'operator-commands', $this->shell($root, $command));
      $this->assertSame(2, $exit, $command);
      $this->assertStringContainsString('OPERATOR', $stderr, $command);
    }
    foreach (['codex --version', 'codex exec "summarise the README"', 'codex exec --disable js_repl "x"'] as $command) {
      [$exit] = $this->codex($root, 'operator-commands', $this->shell($root, $command));
      $this->assertSame(0, $exit, $command . ' leaves the hooks alone');
    }
  }

  /**
   * A turn does not end mid-phase, and is held once.
   */
  public function testTheStopHoldsRunOpenOnce(): void {
    $root = $this->makeRoot();
    $this->openRun($root, 'code');
    $stop = [
      'session_id' => 's-1',
      'cwd' => $root,
      'hook_event_name' => 'Stop',
      'last_assistant_message' => 'done for now',
    ];

    [$exit, $stdout, $stderr] = $this->codex($root, 'stop', $stop + ['stop_hook_active' => FALSE]);
    $this->assertSame(2, $exit, 'Codex continues the turn on exit 2');
    $this->assertStringContainsString('a run is active in phase "code"', $stderr, 'with the reason as its next prompt');
    $this->assertSame('', $stdout, 'and nothing on stdout, which Codex reads as JSON');

    [$exit] = $this->codex($root, 'stop', $stop + ['stop_hook_active' => TRUE]);
    $this->assertSame(0, $exit, 'one continuation per stop, on Codex as anywhere');
  }

  /**
   * A patch that writes `site_settings` into the lever file is refused.
   *
   * The lever that opens settings.php to the agent is the operator's, and a
   * patch's text does not travel with the file it names.
   */
  public function testPatchCannotSetTheSiteSettingsLever(): void {
    $root = $this->makeRoot();
    mkdir($root . '/droost', 0755, TRUE);
    file_put_contents($root . '/droost/droost.yml', "preset: medium\n");
    $lever = ['*** Update File: droost/droost.yml', '@@', ' preset: medium', '+site_settings: agent'];
    $note = ['*** Add File: notes/today.md', '+a note'];
    foreach ([$lever, [...$lever, ...$note], [...$note, ...$lever]] as $lines) {
      [$exit, , $stderr] = $this->codex($root, 'pre-tool-use', $this->patch($root, $lines));
      $this->assertSame(2, $exit, implode(' / ', $lines));
      $this->assertStringContainsString('It is the OPERATOR\'s to set, run or no run', $stderr);
    }
    [$exit, , $stderr] = $this->codex($root, 'pre-tool-use', $this->patch($root, [
      '*** Update File: droost/droost.yml',
      '@@',
      '-preset: medium',
      '+preset: high',
    ]));
    $this->assertSame(0, $exit, 'another lever is still patched between runs: ' . $stderr);
  }

  /**
   * A patch the guard cannot read is refused, not let through.
   */
  public function testPatchNobodyCouldReadIsRefused(): void {
    $root = $this->makeRoot();
    foreach ([
      ['command' => 'not a patch at all'],
      ['command' => "*** Begin Patch\n*** End Patch"],
      [],
    ] as $input) {
      [$exit, , $stderr] = $this->codex($root, 'pre-tool-use', [
        'session_id' => 's-1',
        'cwd' => $root,
        'tool_name' => 'apply_patch',
        'tool_input' => $input,
      ]);
      $this->assertSame(2, $exit, (string) json_encode($input));
      $this->assertStringContainsString('an edit nobody read has not been allowed', $stderr);
    }
  }

  /**
   * The patch is found wherever Codex puts it in the input.
   */
  public function testThePatchIsFoundWhereverItSits(): void {
    $root = $this->makeRoot();
    $patch = "*** Begin Patch\n*** Add File: web/modules/custom/acme/acme.module\n+<?php\n*** End Patch";
    foreach ([['patch' => $patch], ['input' => $patch], ['argv' => ['apply_patch', $patch]]] as $input) {
      [$exit] = $this->codex($root, 'pre-tool-use', [
        'session_id' => 's-1',
        'cwd' => $root,
        'tool_name' => 'apply_patch',
        'tool_input' => $input,
      ]);
      $this->assertSame(2, $exit, 'read from ' . (string) array_key_first($input));
    }
  }

  /**
   * A file's content cannot pass for a header.
   *
   * Every body line of a patch starts with `+`, `-`, a space or `@@`, so a
   * line of content that spells a header names no file.
   */
  public function testContentIsNotHeader(): void {
    $root = $this->makeRoot();
    [$exit] = $this->codex($root, 'pre-tool-use', $this->patch($root, [
      '*** Add File: notes/patches.md',
      '+*** Add File: web/modules/custom/acme/acme.module',
      '+ *** Update File: droost/droost-workflow/run.json',
    ]));
    $this->assertSame(0, $exit);
    $rows = $this->rows($root);
    $this->assertSame([], $rows, 'no state directory, so no diary; and one file, so no fan-out');
  }

  /**
   * The session is on record as Codex's, with the version it ran.
   */
  public function testTheHostRecordNamesCodex(): void {
    $root = $this->makeRoot();
    $this->openRun($root, 'code');
    $transcript = $root . '/rollout.jsonl';
    file_put_contents($transcript, json_encode([
      'timestamp' => '2026-12-10T00:00:00Z',
      'type' => 'session_meta',
      'payload' => ['id' => 's-1', 'cli_version' => '0.154.0'],
    ]) . "\n");
    $this->codex($root, 'operator-commands', ['transcript_path' => $transcript] + $this->shell($root, 'ls'));

    $host = json_decode((string) file_get_contents($root . '/droost/droost-workflow/host.json'), TRUE);
    $this->assertIsArray($host);
    $this->assertSame('codex', $host['host']);
    $this->assertSame('0.154.0', $host['codex']);
    $this->assertSame('s-1', $host['session_id']);

    // An ephemeral session keeps no transcript, and is still on record.
    $this->codex($root, 'operator-commands', ['session_id' => 's-2', 'transcript_path' => NULL] + $this->shell($root, 'ls'));
    $host = json_decode((string) file_get_contents($root . '/droost/droost-workflow/host.json'), TRUE);
    $this->assertIsArray($host);
    $this->assertSame('s-2', $host['session_id']);
    $this->assertNull($host['codex']);
    $this->assertIsArray($host['sessions']);
    $this->assertCount(2, $host['sessions']);
  }

  /**
   * Claude Code's rows carry no harness, as before.
   */
  public function testClaudeCodesRowsAreAsTheyWere(): void {
    $root = $this->makeRoot();
    $this->openRun($root, 'code');
    $this->guard($root, 'operator-commands', ['tool_name' => 'Bash', 'tool_input' => ['command' => 'ls']]);
    $rows = $this->rows($root);
    $this->assertCount(1, $rows);
    $this->assertArrayNotHasKey('harness', $rows[0]);
  }

  /**
   * A note after a patch reads the patch as the write it was.
   */
  public function testNudgeReadsPatchAsWrite(): void {
    $root = $this->makeRoot();
    $this->openRun($root, 'plan');
    [$exit, $stdout] = $this->codex($root, 'nudge', ['hook_event_name' => 'PostToolUse', 'tool_response' => 'Success'] + $this->patch($root, [
      '*** Add File: droost/droost-workflow/spec-acme.md',
      '+# Spec',
    ]));
    $this->assertSame(0, $exit, 'a note refuses nothing');
    $note = json_decode($stdout, TRUE);
    $this->assertIsArray($note, 'what Codex is handed is JSON');
    $specific = $note['hookSpecificOutput'] ?? NULL;
    $this->assertIsArray($specific);
    $this->assertSame('PostToolUse', $specific['hookEventName'] ?? NULL);
    $context = $specific['additionalContext'] ?? NULL;
    $this->assertIsString($context);
    $this->assertStringContainsString('look before you spec', $context);
  }

  /**
   * An open run document in a phase.
   *
   * @param string $root
   *   The project root.
   * @param string $phase
   *   The phase the run is in.
   */
  private function openRun(string $root, string $phase): void {
    if (!is_dir($root . '/droost/droost-workflow')) {
      mkdir($root . '/droost/droost-workflow', 0755, TRUE);
    }
    $phases = ['plan' => 'active'];
    if ($phase !== 'plan') {
      $phases = ['plan' => 'passed', $phase => 'active'];
    }
    file_put_contents($root . '/droost/droost-workflow/run.json', (string) json_encode([
      'run_id' => 'run-codex',
      'current_phase' => $phase,
      'phases' => $phases,
      'enforcement' => 'hard',
    ]));
  }

  /**
   * An apply_patch payload, as Codex sends one.
   *
   * @param string $cwd
   *   The directory the call runs in.
   * @param list<string> $lines
   *   The patch's lines, between its first and last.
   *
   * @return array<string, mixed>
   *   The payload.
   */
  private function patch(string $cwd, array $lines): array {
    return [
      'session_id' => 's-1',
      'transcript_path' => NULL,
      'cwd' => $cwd,
      'hook_event_name' => 'PreToolUse',
      'model' => 'gpt',
      'permission_mode' => 'default',
      'turn_id' => 't-1',
      'tool_name' => 'apply_patch',
      'tool_use_id' => 'call-1',
      'tool_input' => ['command' => "*** Begin Patch\n" . implode("\n", $lines) . "\n*** End Patch"],
    ];
  }

  /**
   * A shell payload, as Codex sends one.
   *
   * @param string $cwd
   *   The directory the command runs in.
   * @param string $command
   *   The command.
   *
   * @return array<string, mixed>
   *   The payload.
   */
  private function shell(string $cwd, string $command): array {
    return [
      'session_id' => 's-1',
      'transcript_path' => NULL,
      'cwd' => $cwd,
      'hook_event_name' => 'PreToolUse',
      'tool_name' => 'Bash',
      'tool_use_id' => 'call-1',
      'tool_input' => ['command' => $command],
    ];
  }

  /**
   * The command the guard handed back to Codex.
   *
   * @param string $stdout
   *   What the hook printed.
   *
   * @return string
   *   The rewritten command.
   */
  private function held(string $stdout): string {
    $answer = json_decode($stdout, TRUE);
    $this->assertIsArray($answer);
    $output = $answer['hookSpecificOutput'] ?? NULL;
    $this->assertIsArray($output);
    $updated = $output['updatedInput'] ?? NULL;
    $this->assertIsArray($updated);
    $command = $updated['command'] ?? NULL;
    $this->assertIsString($command);

    return $command;
  }

  /**
   * Runs a command in a shell, from a directory.
   *
   * @param string $command
   *   The command.
   * @param string $cwd
   *   The directory to start it in.
   *
   * @return array{int, string}
   *   Exit code and stderr.
   */
  private function sh(string $command, string $cwd): array {
    $pipes = [];
    $process = proc_open(['/bin/sh', '-c', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    $this->assertIsResource($process);
    stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $stderr];
  }

  /**
   * The guard's diary rows.
   *
   * @param string $root
   *   The project root.
   *
   * @return list<array<array-key, mixed>>
   *   The rows, oldest first.
   */
  private function rows(string $root): array {
    $rows = [];
    foreach (@file($root . '/droost/droost-workflow/guard-calls.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
      $row = json_decode($line, TRUE);
      if (is_array($row)) {
        $rows[] = $row;
      }
    }
    return $rows;
  }

  /**
   * Runs the guard as Codex's hooks run it.
   *
   * Through the package's entry point, with `--harness=codex`, from the
   * session's directory, and with no CLAUDE_PROJECT_DIR: Codex names no
   * project to a hook, so the guard finds it from where it is run.
   *
   * @param string $root
   *   The project root.
   * @param string $mode
   *   The guard mode.
   * @param array<string, mixed> $payload
   *   The hook payload.
   * @param string|null $cwd
   *   The directory the session is in; the project root when NULL.
   *
   * @return array{int, string, string}
   *   Exit code, stdout, stderr.
   */
  private function codex(string $root, string $mode, array $payload, ?string $cwd = NULL): array {
    // The fixture root sits under the system's temporary directory, which
    // may itself be inside a repository or a project: a lever file here
    // stops the guard's walk at the fixture.
    if (!is_file(Levers::path($root))) {
      if (!is_dir(dirname(Levers::path($root)))) {
        mkdir(dirname(Levers::path($root)), 0755, TRUE);
      }
      file_put_contents(Levers::path($root), "require_run: hard\n");
    }
    $env = getenv();
    unset($env['CLAUDE_PROJECT_DIR']);
    $pipes = [];
    $process = proc_open(
      [PHP_BINARY, dirname(__DIR__, 2) . '/bin/droost-guard', $mode, '--harness=codex'],
      [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
      $pipes,
      $cwd ?? $root,
      $env,
    );
    $this->assertIsResource($process);
    fwrite($pipes[0], (string) json_encode($payload));
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $stdout, $stderr];
  }

}
