<?php

declare(strict_types=1);

namespace Droost\Workflow\Tests\Contract;

use Droost\Workflow\Pack\PackError;
use Droost\Workflow\Pack\PackManifest;
use Droost\Workflow\Pack\PackMaterializer;
use Droost\Workflow\Tests\WorkflowTestCase;
use Droost\Workflow\WorkflowFacade;

/**
 * Each harness's hooks call the guard in the package, never a copy.
 */
final class GuardShimTest extends WorkflowTestCase {

  /**
   * The entry point runs the guard, as `droost-guard <verb>` or `guard <verb>`.
   */
  public function testTheEntryPointRunsTheGuard(): void {
    $root = $this->makeRoot();
    $entry = dirname(__DIR__, 2) . '/bin/droost-guard';
    $payload = (string) json_encode([
      'tool_name' => 'Write',
      'tool_input' => ['file_path' => $root . '/.claude/settings.json'],
    ]);
    foreach ([['pre-tool-use', '--harness=claude'], ['guard', 'pre-tool-use', '--harness=claude']] as $args) {
      [$exit, $stderr] = $this->process([PHP_BINARY, $entry, ...$args], $payload, $root);
      $this->assertSame(2, $exit, implode(' ', $args));
      $this->assertStringContainsString('wires the enforcement in', $stderr);
    }
  }

  /**
   * Init wires the entry point, anchored to the project when inside it.
   */
  public function testInitWiresThePackagesEntryPoint(): void {
    $root = $this->makeRoot();
    $package = $root . '/tools/droost/vendor/droost/workflow';
    mkdir($package . '/bin', 0755, TRUE);
    $source = dirname(__DIR__, 2) . '/pack';
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
      if (!$file instanceof \SplFileInfo || !$file->isFile()) {
        continue;
      }
      $to = $package . '/pack/' . substr($file->getPathname(), strlen($source) + 1);
      if (!is_dir(dirname($to))) {
        mkdir(dirname($to), 0755, TRUE);
      }
      copy($file->getPathname(), $to);
    }
    mkdir($root . '/.claude/hooks', 0755, TRUE);
    file_put_contents($root . '/' . PackManifest::LEGACY_GUARD, "<?php // an earlier init's copy\n");

    (new PackMaterializer($root . '/tools/droost/vendor/droost/workflow'))->init($root);

    $settings = (string) file_get_contents($root . '/.claude/settings.json');
    $this->assertStringContainsString('php \"$CLAUDE_PROJECT_DIR/tools/droost/vendor/droost/workflow/bin/droost-guard\" pre-tool-use --harness=claude', $settings);
    $this->assertSame(9, substr_count($settings, 'droost-guard'), 'nine entries, all calling the entry point');
    $this->assertFileDoesNotExist($root . '/' . PackManifest::LEGACY_GUARD, 'the copy nothing calls is gone');
  }

  /**
   * Init wires Codex's hooks to the same entry point, and names Codex.
   *
   * Five entries: an edit (Codex's one editing tool is `apply_patch`), the
   * shell, MCP calls for the record, the stop, and the note after a call.
   */
  public function testInitWiresCodexsHooks(): void {
    $root = $this->makeRoot();
    $report = (new PackMaterializer())->init($root);

    $this->assertContains(PackManifest::CODEX_HOOKS, $report->written);
    $hooks = json_decode((string) file_get_contents($root . '/' . PackManifest::CODEX_HOOKS), TRUE);
    $this->assertIsArray($hooks);
    $wired = [];
    foreach (is_array($hooks['hooks'] ?? NULL) ? $hooks['hooks'] : [] as $event => $groups) {
      foreach (is_array($groups) ? $groups : [] as $group) {
        $this->assertIsArray($group);
        $matcher = is_string($group['matcher'] ?? NULL) ? $group['matcher'] : '*';
        foreach (is_array($group['hooks'] ?? NULL) ? $group['hooks'] : [] as $hook) {
          $this->assertIsArray($hook);
          $this->assertSame('command', $hook['type'] ?? NULL);
          $command = $hook['command'] ?? NULL;
          $this->assertIsString($command);
          $this->assertStringEndsWith(' --harness=codex', $command);
          $wired[] = $event . ' ' . $matcher . ' ' . PackManifest::guardMode($command);
        }
      }
    }
    $this->assertSame([
      'PreToolUse ^apply_patch$ pre-tool-use',
      'PreToolUse ^Bash$ operator-commands',
      'PreToolUse ^mcp__.* record',
      'Stop * stop',
      'PostToolUse ^(Bash|apply_patch)$ nudge',
    ], $wired);
    foreach (['pre-tool-use', 'operator-commands', 'stop'] as $mode) {
      $this->assertTrue(WorkflowFacade::guardWired($root, $mode, 'codex'), $mode);
    }
    $this->assertFalse(WorkflowFacade::guardWired($root, 'question', 'codex'), 'Codex has no question dialog to wire');

    $again = (new PackMaterializer())->init($root);
    $this->assertContains(PackManifest::CODEX_HOOKS, $again->kept, 'a second init changes nothing, so no review is owed again');
  }

  /**
   * Codex's hook finds the guard from the top of the repository.
   *
   * Codex names no project directory to a hook and runs it from wherever
   * the session is, so a package inside the project is reached from the git
   * root, and by its absolute path where the project is not one.
   */
  public function testCodexsHookFindsThePackageFromAnyDirectory(): void {
    $root = $this->makeRoot();
    $package = $root . '/vendor/droost/workflow';
    mkdir($package . '/bin', 0755, TRUE);
    copy(dirname(__DIR__, 2) . '/bin/droost-guard', $package . '/bin/droost-guard');
    $source = dirname(__DIR__, 2) . '/pack';
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
      if (!$file instanceof \SplFileInfo || !$file->isFile()) {
        continue;
      }
      $to = $package . '/pack/' . substr($file->getPathname(), strlen($source) + 1);
      if (!is_dir(dirname($to))) {
        mkdir(dirname($to), 0755, TRUE);
      }
      copy($file->getPathname(), $to);
    }

    (new PackMaterializer($package))->init($root);
    $hooks = (string) file_get_contents($root . '/' . PackManifest::CODEX_HOOKS);
    $real = (string) realpath($package);
    $this->assertStringContainsString('php \"' . $real . '/bin/droost-guard\" stop --harness=codex', $hooks, 'not a repository: the absolute path');

    mkdir($root . '/.git');
    (new PackMaterializer($package))->init($root);
    $hooks = (string) file_get_contents($root . '/' . PackManifest::CODEX_HOOKS);
    $this->assertStringContainsString('php \"$(git rev-parse --show-toplevel)/vendor/droost/workflow/bin/droost-guard\" stop --harness=codex', $hooks);
    $this->assertSame(5, substr_count($hooks, 'droost-guard'), 'rewritten in place, never doubled');
  }

  /**
   * A person's own Codex hooks are kept, and a file init cannot read stops it.
   */
  public function testCodexsHooksFileIsThePersons(): void {
    $root = $this->makeRoot();
    mkdir($root . '/.codex');
    file_put_contents($root . '/.codex/hooks.json', (string) json_encode([
      'description' => 'ours',
      'hooks' => [
        'PreToolUse' => [
          ['matcher' => '^Bash$', 'hooks' => [['type' => 'command', 'command' => 'my-linter']]],
        ],
      ],
    ]));
    (new PackMaterializer())->init($root);
    $hooks = json_decode((string) file_get_contents($root . '/.codex/hooks.json'), TRUE);
    $this->assertIsArray($hooks);
    $this->assertSame('ours', $hooks['description'] ?? NULL);
    $before = is_array($hooks['hooks'] ?? NULL) ? ($hooks['hooks']['PreToolUse'] ?? NULL) : NULL;
    $this->assertIsArray($before);
    $this->assertCount(4, $before, 'theirs, and the guard\'s three');
    $this->assertSame(
      ['matcher' => '^Bash$', 'hooks' => [['type' => 'command', 'command' => 'my-linter']]],
      $before[0] ?? NULL,
      'theirs is first, and as it was',
    );

    $broken = $this->makeRoot();
    mkdir($broken . '/.codex');
    file_put_contents($broken . '/.codex/hooks.json', '{ not json');
    try {
      (new PackMaterializer())->init($broken);
      $this->fail('a hooks file init cannot read is not one it rewrites');
    }
    catch (PackError $e) {
      $this->assertStringContainsString('.codex/hooks.json', $e->getMessage());
    }
    $this->assertFileDoesNotExist($broken . '/.claude/settings.json', 'refused before the first write');
    $this->assertSame('{ not json', file_get_contents($broken . '/.codex/hooks.json'));
  }

  /**
   * Hook commands of every vintage are recognised by mode.
   */
  public function testGuardModeReadsEveryVintage(): void {
    $this->assertSame('stop', PackManifest::guardMode('php .claude/hooks/droost-workflow-guard.php stop'));
    $this->assertSame('pre-tool-use', PackManifest::guardMode('php "$CLAUDE_PROJECT_DIR/.claude/hooks/droost-workflow-guard.php" pre-tool-use'));
    $this->assertSame('record', PackManifest::guardMode('php "/x/bin/droost-guard" record --harness=claude'));
    $this->assertSame('nudge', PackManifest::guardMode('php "/x/bin/droost-guard" guard nudge --harness=claude'));
    $this->assertNull(PackManifest::guardMode('php my-own-linter.php stop'));
  }

  /**
   * Runs a process with stdin.
   *
   * @param list<string> $argv
   *   The command.
   * @param string $stdin
   *   Its input.
   * @param string $root
   *   The project root, as CLAUDE_PROJECT_DIR.
   *
   * @return array{int, string}
   *   Exit code and stderr.
   */
  private function process(array $argv, string $stdin, string $root): array {
    $env = getenv();
    $env['CLAUDE_PROJECT_DIR'] = $root;
    $pipes = [];
    $process = proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $this->assertIsResource($process);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stderr];
  }

}
