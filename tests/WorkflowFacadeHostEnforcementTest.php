<?php

declare(strict_types=1);

namespace Droost\Workflow\Tests;

use Droost\Workflow\Config\GateSettings;
use Droost\Workflow\Gate\GateExecutorInterface;
use Droost\Workflow\Gate\GateResult;
use Droost\Workflow\Gate\GateStatus;
use Droost\Workflow\Mode\RunStateOnlySink;
use Droost\Workflow\Pack\PackMaterializer;
use Droost\Workflow\Vcs\VcsInterface;
use Droost\Workflow\WorkflowFacade;

/**
 * Status says what enforcement amounts to on the host the session declared.
 *
 * D72 (2026-09-08, the owner's steer away from host-specific pieces): the
 * write wall and the phase guard are Claude Code hooks. A host without
 * pre-tool hooks holds `hard` with nothing, and a report that claimed the
 * discipline anyway would be worse than one that says "advisory".
 */
final class WorkflowFacadeHostEnforcementTest extends WorkflowTestCase {

  /**
   * Claude Code keeps the requested level; other hosts read as advisory.
   */
  public function testEffectiveEnforcementFollowsTheDeclaredHost(): void {
    $root = $this->makeRootWithConfig("preset: high\nenforcement: hard\n");
    $facade = $this->facade();
    $facade->run($root);

    $undeclared = $this->enforcement($facade, $root);
    $this->assertSame('hard', $undeclared['requested']);
    $this->assertSame('hard', $undeclared['effective']);
    $this->assertStringContainsString('undeclared', $undeclared['reason']);

    $facade->declareTasks($root, 'claude-code');
    $claude = $this->enforcement($facade, $root);
    $this->assertSame('hard', $claude['effective']);
    $this->assertStringContainsString('runs the pack hooks', $claude['reason']);

    $facade->declareTasks($root, 'other');
    $other = $this->enforcement($facade, $root);
    $this->assertSame('hard', $other['requested'], 'what the run asked for is still on record');
    $this->assertSame('advisory', $other['effective']);
    $this->assertStringContainsString('(other) runs no pre-tool hooks', $other['reason']);
    $this->assertStringContainsString('gates still hold the run server-side', $other['reason']);
  }

  /**
   * Codex is enforced when its hooks are wired and one has been seen to run.
   *
   * Codex has hooks that refuse a tool call, and runs a project's only once
   * a person has reviewed them. So neither the declaration nor the hooks
   * file is taken as the answer: the guard's own diary is, a row at a time.
   */
  public function testCodexIsEnforcedOnceItsHooksAreSeenToRun(): void {
    $root = $this->makeRootWithConfig("preset: high\nenforcement: hard\n");
    $facade = $this->facade();
    $facade->run($root);
    $facade->declareTasks($root, 'codex');

    $unwired = $this->enforcement($facade, $root);
    $this->assertSame('hard', $unwired['requested']);
    $this->assertSame('advisory', $unwired['effective'], 'no hooks file, no wall');
    $this->assertStringContainsString('.codex/hooks.json does not wire it', $unwired['reason']);
    $this->assertStringContainsString('droost init', $unwired['reason']);

    (new PackMaterializer())->init($root);
    $unseen = $this->enforcement($facade, $root);
    $this->assertSame('advisory', $unseen['effective'], 'a hooks file nobody has seen run is a claim');
    $this->assertStringContainsString('no call from Codex\'s hooks is on record for this run', $unseen['reason']);
    $this->assertStringContainsString('/hooks', $unseen['reason'], 'and the reason names what the operator does');
    $this->assertStringContainsString('gates still hold the run server-side', $unseen['reason']);

    // Rows that are not this run's Codex rows prove nothing about it.
    $diary = $root . '/droost/droost-workflow/guard-calls.jsonl';
    $row = ['mode' => 'operator-commands', 'verdict' => 'allow'];
    file_put_contents($diary, implode("\n", [
      (string) json_encode(['run' => 'run-host'] + $row),
      (string) json_encode(['run' => 'run-earlier', 'harness' => 'codex'] + $row),
      (string) json_encode(['run' => NULL, 'harness' => 'codex'] + $row),
    ]) . "\n");
    $others = $this->enforcement($facade, $root);
    $this->assertSame('advisory', $others['effective'], 'Claude Code\'s row, another run\'s and no run\'s are not it');

    file_put_contents($diary, json_encode(['run' => 'run-host', 'harness' => 'codex'] + $row) . "\n", FILE_APPEND);
    $seen = $this->enforcement($facade, $root);
    $this->assertSame('hard', $seen['effective']);
    $this->assertStringContainsString('1 guard call(s) from Codex\'s hooks are on record for this run', $seen['reason']);

    // A wall taken out of the file is a wall that is not there.
    $hooks = json_decode((string) file_get_contents($root . '/.codex/hooks.json'), TRUE);
    $this->assertIsArray($hooks);
    $wiring = is_array($hooks['hooks'] ?? NULL) ? $hooks['hooks'] : [];
    unset($wiring['Stop']);
    file_put_contents($root . '/.codex/hooks.json', (string) json_encode(['hooks' => $wiring]));
    $cut = $this->enforcement($facade, $root);
    $this->assertSame('advisory', $cut['effective']);
    $this->assertStringContainsString('guard for stop', $cut['reason']);
  }

  /**
   * Off is off on every host — there is nothing to be advisory about.
   */
  public function testOffIsOffEverywhere(): void {
    $root = $this->makeRootWithConfig("preset: high\nenforcement: off\n");
    $facade = $this->facade();
    $facade->run($root);
    $facade->declareTasks($root, 'none');

    $off = $this->enforcement($facade, $root);
    $this->assertSame('off', $off['requested']);
    $this->assertSame('off', $off['effective']);
  }

  /**
   * The run half's enforcement block.
   *
   * @param \Droost\Workflow\WorkflowFacade $facade
   *   The facade.
   * @param string $root
   *   The root.
   *
   * @return array{requested: string, effective: string, reason: string}
   *   The block.
   */
  private function enforcement(WorkflowFacade $facade, string $root): array {
    $run = $facade->status($root)['run'];
    $this->assertIsArray($run);
    $block = $run['enforcement'];
    $this->assertIsArray($block);
    $this->assertIsString($block['requested']);
    $this->assertIsString($block['effective']);
    $this->assertIsString($block['reason']);
    return ['requested' => $block['requested'], 'effective' => $block['effective'], 'reason' => $block['reason']];
  }

  /**
   * A facade whose gates all pass and whose vcs knows nothing.
   *
   * @return \Droost\Workflow\WorkflowFacade
   *   The facade.
   */
  private function facade(): WorkflowFacade {
    $executor = new class() implements GateExecutorInterface {

      /**
       * {@inheritdoc}
       */
      public function execute(GateSettings $gate, string $projectRoot): GateResult {
        return GateResult::ran($gate->name, GateStatus::Passed, 0, 1, $gate->name . ' passed', [], $gate->name);
      }

    };
    $vcs = new class() implements VcsInterface {

      /**
       * {@inheritdoc}
       */
      public function head(string $projectRoot): ?string {
        return NULL;
      }

      /**
       * {@inheritdoc}
       */
      public function isRepository(string $projectRoot): bool {
        return FALSE;
      }

      /**
       * {@inheritdoc}
       */
      public function changedFiles(string $projectRoot, ?string $base): array {
        return [];
      }

    };
    return new WorkflowFacade(
      $executor,
      new RunStateOnlySink(),
      static fn (): string => '2026-09-08T00:00:00+00:00',
      static fn (): string => 'run-host',
      $vcs,
    );
  }

}
