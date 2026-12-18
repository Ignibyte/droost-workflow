<?php

declare(strict_types=1);

namespace Droost\Workflow;

use Droost\Workflow\Gate\GateResult;
use Droost\Workflow\Config\RuleFiles;
use Droost\Workflow\Driver\RenderedRoutes;
use Droost\Workflow\Baseline\BaselineError;
use Droost\Workflow\Baseline\BaselineStore;
use Droost\Workflow\Baseline\BaselineWriter;
use Droost\Workflow\Cli\CliProcess;
use Droost\Workflow\Event\ProjectHooks;
use Droost\Workflow\Pack\PackManifest;
use Droost\Workflow\State\StateError;
use Droost\Workflow\Vcs\AddedFilesInterface;
use Droost\Workflow\Vcs\AncestryInterface;
use Droost\Workflow\Vcs\CliVcs;
use Droost\Workflow\Vcs\CommitsInterface;
use Droost\Workflow\Vcs\FileHistoryInterface;
use Droost\Workflow\Vcs\LineCountsInterface;
use Droost\Workflow\Vcs\RefResolverInterface;
use Droost\Workflow\Vcs\VcsInterface;
use Droost\Workflow\Config\BuildRules;
use Droost\Workflow\Config\Mode;
use Droost\Workflow\Config\Phase;
use Droost\Workflow\Config\WorkflowConfig;
use Droost\Workflow\Config\GateSettings;
use Droost\Workflow\Event\RunEventLog;
use Droost\Workflow\Intake\IntakeError;
use Droost\Workflow\Intake\IntakeService;
use Droost\Workflow\Gate\GateExecutorInterface;
use Droost\Workflow\Evidence\CheckAdjudicatorInterface;
use Droost\Workflow\Evidence\CheckRecord;
use Droost\Workflow\Evidence\CheckState;
use Droost\Workflow\Evidence\DeclarationAudit;
use Droost\Workflow\Evidence\EvaluationReport;
use Droost\Workflow\Evidence\EvidenceStore;
use Droost\Workflow\Evidence\RunCoverage;
use Droost\Workflow\Evidence\RunSubject;
use Droost\Workflow\Evidence\ScaffoldRecord;
use Droost\Workflow\Evidence\Fault;
use Droost\Workflow\Evidence\SpecFreeze;
use Droost\Workflow\Evidence\SubjectHasher;
use Droost\Workflow\Evidence\WorkType;
use Droost\Workflow\Gate\GateRunner;
use Droost\Workflow\Gate\GateStatus;
use Droost\Workflow\Gate\ParityReference;
use Droost\Workflow\Gate\ShellGateExecutor;
use Droost\Workflow\Mode\ModeEngine;
use Droost\Workflow\Mode\PendingQuestion;
use Droost\Workflow\Mode\Outcome;
use Droost\Workflow\Mode\QuestionSinkInterface;
use Droost\Workflow\Mode\RunOutcome;
use Droost\Workflow\Seeker\SeekerError;
use Droost\Workflow\Seeker\SeekerLedger;
use Droost\Workflow\Spec\CriteriaVerification;
use Droost\Workflow\Spec\SpecContract;
use Droost\Workflow\Spec\SpecError;
use Droost\Workflow\Pack\InitReport;
use Droost\Workflow\Pack\PackMaterializer;
use Droost\Workflow\Pack\PackRemover;
use Droost\Workflow\Pack\RemoveReport;
use Droost\Workflow\State\InstallFreshness;
use Droost\Workflow\State\PhaseStatus;
use Droost\Workflow\State\RunState;
use Droost\Workflow\State\RunStateStore;
use Droost\Workflow\State\TestsChoice;
use Droost\Workflow\WorkItem\CockpitEventRelay;
use Droost\Workflow\WorkItem\FollowUps;
use Droost\Workflow\WorkItem\WorkItem;
use Droost\Workflow\WorkItem\WorkItemError;
use Droost\Workflow\WorkItem\WorkItemSourceInterface;

/**
 * The one place a workflow run is orchestrated.
 *
 * One front calls this since droost left Drupal (2026-10-19): the `droost`
 * command (`droost workflow:<verb>`, and the `droost-workflow` alias), through
 * ArgvDispatcher, which parses input, calls a method here, and renders the
 * result — and does nothing else. A second front (Cockpit's, say) would do
 * the same, so there is no second implementation to drift.
 *
 * This class is also where run state finally gets a production writer. Until
 * now `RunState::begin()` and `RunStateStore` were exercised only by tests,
 * which is why the shipped pack had to be corrected for telling agents to
 * read a file nothing produced.
 */
final class WorkflowFacade {

  /**
   * The source of a ticket the run only named, with `declare-changes`.
   */
  private const string DECLARED_SOURCE = 'declared';

  /**
   * What a criterion's proof can come to (`verify-criterion --outcome=`).
   */
  public const array OUTCOMES = ['proven', 'partly', 'failed'];

  /**
   * Answers where the tree is (base commit) and what changed since.
   */
  private readonly VcsInterface $vcs;

  /**
   * What the project's hooks said during this call, for the caller to show.
   *
   * A hook notifies and cannot hold the run, and what it said reached only
   * `hook-calls.jsonl`, so a hook had no way to tell the agent anything
   * (owner, 2026-10-20: a project's moves the ticket to In Progress at code).
   *
   * @var list<array{event: string, file: string, ok: bool, note: string}>
   */
  private array $hookNotes = [];

  /**
   * Constructs a WorkflowFacade.
   *
   * @param \Droost\Workflow\Gate\GateExecutorInterface $executor
   *   Runs the gates that need only a checkout.
   * @param \Droost\Workflow\Mode\QuestionSinkInterface $sink
   *   Delivers a paused run's question.
   * @param callable(): string $clock
   *   Returns an ISO-8601 timestamp. Injected so a run's recorded times come
   *   from the surface rather than from a value object.
   * @param callable(): string $ids
   *   Returns a fresh run identifier.
   * @param \Droost\Workflow\Vcs\VcsInterface|null $vcs
   *   Version-control facts: the base commit frozen at begin and the files
   *   changed since. Defaults to the git binary; a test injects a fake.
   * @param \Droost\Workflow\Evidence\CheckAdjudicatorInterface|null $checks
   *   The checks this surface asks (the library's own, plan_grounded, and any
   *   a door adds), or NULL. Asked once per phase, after the gates and before
   *   advancing.
   * @param \Droost\Workflow\WorkItem\WorkItemSourceInterface|null $workItems
   *   Where this project's tickets come from (`work_item.provider:
   *   markdown`), or NULL when it has no built-in source: a run then binds
   *   no ticket, as before tickets existed.
   * @param \Droost\Workflow\WorkItem\CockpitEventRelay|null $relay
   *   In cockpit mode, what carries each event to the cockpit as it is
   *   written; NULL otherwise. Never fails or blocks the run.
   */
  public function __construct(
    private readonly GateExecutorInterface $executor,
    private readonly QuestionSinkInterface $sink,
    private readonly mixed $clock,
    private readonly mixed $ids,
    ?VcsInterface $vcs = NULL,
    private readonly ?CheckAdjudicatorInterface $checks = NULL,
    private readonly ?WorkItemSourceInterface $workItems = NULL,
    private readonly ?CockpitEventRelay $relay = NULL,
  ) {
    $this->vcs = $vcs ?? new CliVcs(CliProcess::run(...));
  }

  /**
   * Installs the pack and the default lever file into a project.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $takeUpstream
   *   Pack destinations whose local drift is discarded in favour of the
   *   shipped version. The single value 'all' takes every drifted file. Empty
   *   (the default) keeps every user-edited file, as drift-aware init does.
   *
   * @return \Droost\Workflow\Pack\InitReport
   *   What was written and what was left alone.
   */
  public function init(string $projectRoot, array $takeUpstream = []): InitReport {
    return (new PackMaterializer())->init($projectRoot, $takeUpstream);
  }

  /**
   * Takes the pack back out, leaving the project's own work in place.
   *
   * The half `init` never had. Without it, a project that removed droost kept
   * three guard hooks wired in settings.json, running a guard that reads a
   * lever file for a module no longer installed — and the only way out was to
   * hand-edit the JSON, which the guard refuses.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return \Droost\Workflow\Pack\RemoveReport
   *   What went, what stayed, and what was left for the operator.
   */
  public function uninstall(string $projectRoot): RemoveReport {
    return (new PackRemover())->uninstall($projectRoot);
  }

  /**
   * What a run here is held to, and where it has got to.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return array<string, mixed>
   *   The status document. Always reports whether the levers came from a
   *   committed file or the built-in defaults, because a reader must not have
   *   to guess which.
   */
  public function status(string $projectRoot): array {
    $config = WorkflowConfig::load($projectRoot);
    $store = new RunStateStore($projectRoot);
    $state = $store->load();
    // With none open, the last run if it completed: a completed run is
    // archived the moment it completes (0.14.18), and status showed it, its
    // phase NULL, until someone reset it. `archived` says where it went.
    $archived = FALSE;
    if ($state === NULL) {
      $last = $store->lastArchived();
      if ($last !== NULL && $last->currentPhase === NULL) {
        $state = $last;
        $archived = TRUE;
      }
    }

    $status = [
      // In cockpit mode, how far the run-event log has reached the cockpit:
      // the cursor, the events past it, and the last failure, if any.
      'relay' => $this->relay?->status(),
      'levers' => [
        'provenance' => $config->provenance->value,
        'preset' => $config->preset,
        'mode' => $config->mode->value,
        'enforcement' => $config->enforcement->value,
        'require_run' => $config->requireRun->value,
        // What require_run holds besides the Drupal custom trees (F-154).
        'custom_code' => $config->customCode,
        // Which phase-gate map a run begun now would dispatch from.
        'flow' => $config->flow,
        // The fast flow's loop: how many times a test failure may send the run
        // back to code, and where the follow-ups go once it may not.
        'max_loops' => $config->maxLoops,
        'follow_ups' => $config->followUps,
        // The owner's rules for what builds a page (owner, 2026-10-02): what
        // the file wrote, and the table each site case resolves to. Which
        // case this site is, only the site reads; the composition gate
        // resolves against it, and says so.
        'rules' => [
          'written' => $config->rules()->toArray(),
          'by_case' => array_combine(
            BuildRules::CASES,
            array_map(static fn (string $case): array => $config->rules()->resolve($case), BuildRules::CASES),
          ),
        ],
        'phases' => $config->phaseNames(),
        'gates' => $config->resolvedGates(),
        // WHEN each enabled gate runs — so "why did plan run nothing" is
        // answerable from status alone.
        'phase_gates' => RunState::phaseGatesFor($config),
        'max_gate_retries' => $config->maxGateRetries,
        // Whether the adversarial reviewer inspects the diff after the code
        // gates pass. The single largest difference between `low` and
        // `medium`, frozen into run.json at begin — and until now absent from
        // the one command an operator reads BEFORE there is a run (F-12).
        'seekers' => $config->seekers,
        'seeker_rounds' => $config->seekerRounds,
        'seeker_holds' => $config->seekerHolds,
        'seeker_at_complete' => $config->seekerAtComplete,
        // Whether plan asks the human about unit tests and a saved spec
        // (`tests.ask`), so it can be read before a run asks it.
        'tests' => ['ask' => $config->askTests],
        // The work-item integration for status: how a run's ticket is fetched
        // and written back. NULL when the repo declares none.
        'work_item' => $config->workItem?->toArray(),
        // Whether a committed adoption baseline is honoured (strict mode when
        // FALSE). What it holds is the `baseline` block below.
        'baseline' => $config->baseline,
        // The project's own rules (droost/droost.yml): hook files by event,
        // walls by id, and the scripts only the operator runs.
        'hooks' => $config->hooks,
        'walls' => $config->walls,
        'operator_only' => $config->operatorOnly,
        // Who may edit the site's settings.php: operator (the default) or
        // agent. The guard reads the same key.
        'site_settings' => $config->siteSettings,
      ],
      // The adoption baseline: present or not, honoured or not, what each
      // gate inherits — so "why did phpstan pass over 123 errors" is
      // answerable from status alone.
      'baseline' => $this->baselineSummary($projectRoot, $config),
      // Whether each named gate's tool could actually run here, probed via
      // the executor's own path mapping — the reported row and the executed
      // path are the same fact. Without this, armed-and-working was
      // indistinguishable from armed-and-broken until a run hit it.
      'toolchain' => $this->toolchain($config, $projectRoot),
      // Deprecations are part of the resolved result: a lever file using a
      // retired key should say so everywhere the levers are read.
      'deprecations' => $config->deprecations,
      'run' => NULL,
    ];

    // Which Claude Code ran the latest session here (E5, 2026-10-02), as the
    // guard read it from the transcript, and the mods droost's own mod saw
    // load, when it is installed and running. NULL before any session.
    $status['host'] = self::hostRecord($projectRoot);

    if ($state === NULL) {
      return $status;
    }

    $engine = $this->engine();
    $question = $engine->pendingQuestion($state);
    $status['run'] = [
      'run_id' => $state->runId,
      'archived' => $archived,
      'started_at' => $state->startedAt,
      // The level the run is HELD to — frozen at begin, so it may lawfully
      // differ from levers.preset above after a mid-run lever edit. Without
      // it the drush report's header read "effort ?" (D70 round 1, T25):
      // the renderer asked the status document for a key that was only in
      // run.json.
      'preset' => $state->preset,
      // What the run asked enforcement to be, and what it CAN be on the host
      // the session declared: the wall and the phase guard are Claude Code
      // hooks, and a host without pre-tool hooks holds `hard` with nothing.
      // Said here so a report never claims a discipline the host never had.
      'enforcement' => $this->enforcementOnHost($state, $projectRoot),
      'effective_mode' => $state->effectiveMode()->value,
      'current_phase' => $state->currentPhase?->value,
      // The judgment half of the record: whether the checkpoint is armed,
      // the latest parsed inspection, which browser tier the agent declared
      // and whether it can show the phases as host tasks — so "what was this
      // run actually verified by, and could anyone watch it" is answerable
      // from status alone.
      'seekers' => $state->seekers,
      'seeker_rounds' => $state->seekerRounds,
      'seeker_holds' => $state->seekerHolds,
      'seeker_at_complete' => $state->seekerAtComplete,
      'seeker' => $state->seeker,
      // The arc, not just the verdict: a clean re-inspection replaces the
      // record but must not erase what the earlier ones caught.
      'seeker_history' => $state->seekerHistory,
      'spec' => $state->specPath,
      // Promise against proof: which criteria name a test, which are
      // verified by hand (printed as manual, never as passed), which are
      // still empty — NULL when the spec carries no criteria table.
      // Declared rows first, the markdown table only where a run has none —
      // and `source` says which answered, so a reader is never guessing
      // whether a count came from a tool call or from a heading's position.
      // An archived run's spec went into history/ beside it, when it moved.
      'criteria' => CriteriaVerification::resolve($projectRoot, $state->runId, $archived ? self::archivedSpec($store, $state) : $state->specPath),
      'gate_waivers' => $state->gateWaivers,
      // Plan's test questions and the human's answer (`tests.ask`): why
      // phpunit or playwright reads off is the human's choice, said here.
      'tests' => $state->tests,
      'browser' => $state->browser,
      'tasks' => $state->tasks,
      // Where the run started and which baseline it is held to — frozen at
      // begin, so a report can say what "new" was measured against.
      'base_commit' => $state->baseCommit,
      'baseline_hash' => $state->baselineHash,
      // The project's own rule files the run is held to, with their hashes
      // at begin (droost/droost.yml's gates, hooks and walls; agents.md).
      'rule_files' => $state->ruleFiles,
      // The ticket this run answers (`run --ticket`), NULL when none.
      'work_item' => $state->workItem,
      'phases' => array_map(
        static fn ($s): string => $s->value,
        $state->phases,
      ),
      // The run's own frozen map, which may lawfully differ from the
      // levers' current one above.
      'phase_gates' => $state->phaseGates,
      'gate_reports' => $state->gateResults,
      // HOW MANY TIMES EACH GATE WAS ASKED, and how many asks are left (F-21).
      // The run envelope has carried this since the budget existed; `status`
      // did not, and `status` is what `droost:workflow:report` reads — the
      // surface an operator looks at AFTER a run ends. So no reader could tell
      // "this gate failed" from "this gate failed, spent its budget, and has
      // not been asked since", and only the second sentence explains a verdict
      // that names spec rows the agent has already corrected.
      //
      // Same method as the envelope, not a second copy of the arithmetic.
      'retries' => $state->retries(),
      'awaiting' => $question?->toArray(),
      // A check-in a later step released before anyone answered it is not an
      // answered one: counting every exchange read 5 answered for a run that
      // answered 4 and had one released by a seeker report (F-321).
      'answered' => count(array_filter($state->qaHistory, static fn (mixed $q): bool => is_array($q) && ($q['answer'] ?? NULL) !== NULL)),
      'released' => count(array_filter($state->qaHistory, static fn (mixed $q): bool => is_array($q) && ($q['answer'] ?? NULL) === NULL)),
      // A check-in is the human's; an answer typed with no terminal is how an
      // agent answers one, and the count alone read as four human decisions
      // where an agent's session had made all four (F-335).
      'lead' => $state->lead,
      'answered_by_question' => count(array_filter($state->qaHistory, static fn (mixed $q): bool => is_array($q) && ($q['via'] ?? NULL) === 'question')),
      'answered_by_agent' => count(array_filter($state->qaHistory, static fn (mixed $q): bool => is_array($q) && ($q['answer'] ?? NULL) !== NULL && ($q['via'] ?? NULL) === 'agent')),
    ];
    return $status;
  }

  /**
   * The enforcement a run requested, and what it amounts to on its host.
   *
   * Enforcement is the harness hooks — the write wall, the plan-phase guard,
   * the mid-phase stop challenge — and a host has them only when its hooks
   * can refuse a tool call. The declared task surface is the best proxy for
   * the host the session runs in: `claude-code` runs the pack's hooks;
   * `other` and `none` have no pre-tool hook to run them, so `hard` there is
   * ADVISORY — the briefs carry the rules as instructions, and the gates
   * still hold the run server-side, but nothing stops an out-of-phase edit.
   * An undeclared surface is reported as requested, with the caveat.
   *
   * `codex` runs them too, and is held to more before status says so. Codex
   * runs a project's hooks only once a person has trusted the project and
   * reviewed each hook, so a hooks file that names the guard is a claim. The
   * run is called enforced when the guard's own diary holds a row Codex's
   * hook wrote for it, and advisory until then, with what is missing.
   *
   * @param \Droost\Workflow\State\RunState $state
   *   The run.
   * @param string $projectRoot
   *   The repository.
   *
   * @return array{requested: string, effective: string, reason: string}
   *   The requested level, the effective one, and why.
   */
  private function enforcementOnHost(RunState $state, string $projectRoot): array {
    $requested = $state->enforcement->value;
    if ($requested === 'off') {
      return ['requested' => 'off', 'effective' => 'off', 'reason' => 'the lever turned enforcement off'];
    }
    if ($state->tasks === NULL) {
      return [
        'requested' => $requested,
        'effective' => $requested,
        'reason' => 'the host surface is undeclared (declare-tasks); the pack hooks enforce wherever the host runs them',
      ];
    }
    if ($state->tasks === 'claude-code') {
      return ['requested' => $requested, 'effective' => $requested, 'reason' => 'the declared host runs the pack hooks'];
    }
    if ($state->tasks === 'codex') {
      $held = 'The gates still hold the run server-side and the briefs carry the rules as instructions, but an '
        . 'out-of-phase edit is not stopped.';
      foreach (self::CODEX_WALLS as $mode) {
        if (!self::guardWired($projectRoot, $mode, 'codex')) {
          return [
            'requested' => $requested,
            'effective' => 'advisory',
            'reason' => sprintf(
              'the declared host surface (codex) has no hook calling droost\'s guard for %s: %s does not wire it '
              . '(`droost init` writes it). %s',
              $mode,
              PackManifest::CODEX_HOOKS,
              $held,
            ),
          ];
        }
      }
      $seen = self::codexGuardCalls($projectRoot, $state->runId);
      if ($seen === 0) {
        return [
          'requested' => $requested,
          'effective' => 'advisory',
          'reason' => sprintf(
            'the declared host surface (codex) has droost\'s guard wired in %s, and no call from Codex\'s hooks is on '
            . 'record for this run. Codex runs a project\'s hooks only once the OPERATOR has trusted the project and '
            . 'reviewed the hooks (`/hooks` in Codex), and again after `droost init` changes one. %s',
            PackManifest::CODEX_HOOKS,
            $held,
          ),
        ];
      }
      return [
        'requested' => $requested,
        'effective' => $requested,
        'reason' => sprintf('the declared host (codex) runs the pack hooks: %d guard call(s) from Codex\'s hooks are on record for this run', $seen),
      ];
    }
    return [
      'requested' => $requested,
      'effective' => 'advisory',
      'reason' => sprintf(
        'the declared host surface (%s) runs no pre-tool hooks: the write wall and the phase guard cannot fire there. '
        . 'The gates still hold the run server-side and the briefs carry the rules as instructions, but an '
        . 'out-of-phase edit is not stopped.',
        $state->tasks,
      ),
    ];
  }

  /**
   * The adoption baseline, as a status document block.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return array<string, mixed>
   *   `present`, `honoured`, `dir`, and when present: when and at which
   *   commit it was written, the level then in force, per-gate inherited
   *   counts, how many times it grew, and its current hash. An unreadable
   *   manifest reports `error` rather than pretending to be absent.
   */
  public function baselineStatus(string $projectRoot): array {
    return $this->baselineSummary($projectRoot, WorkflowConfig::load($projectRoot));
  }

  /**
   * The bill: what each consulting gate would inherit if baselined now.
   *
   * Read-only, so anyone may ask — the agent included, which is how it
   * grounds a proposal to baseline. Runs every consulting tool the level
   * turns on, so on a large tree it takes as long as a code-phase gate run.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return array<string, mixed>
   *   The level, the per-gate bill, and the gates that could not be measured.
   */
  public function baselineMeasure(string $projectRoot): array {
    $config = WorkflowConfig::load($projectRoot);
    $measured = $this->writer()->measure($config, $projectRoot);
    return [
      'level' => $config->preset,
      'bill' => $measured->bill(),
      'skipped' => $measured->skipped,
    ];
  }

  /**
   * Writes the adoption baseline, or refreshes it under the ratchet.
   *
   * The OPERATOR's act: the surfaces demand a terminal and the pack guard
   * refuses the agent's shell. Refused while a run is active, because a
   * baseline that changes under a run fails every gate that consults it.
   *
   * @param string $projectRoot
   *   The repository.
   * @param bool $refresh
   *   Re-measure an existing baseline (paid-off debt drops).
   * @param bool $grow
   *   Allow the refresh to record more debt than before.
   * @param string|null $reason
   *   Why growth is accepted; required with $grow.
   * @param bool $commit
   *   Commit droost/baseline/ once written, and nothing else staged (F-391).
   * @param bool $fromHere
   *   Refresh even though HEAD does not descend from the record's commit.
   *
   * @return array<string, mixed>
   *   The manifest written, the bill, the skipped gates, the new hash, the
   *   branch and commit measured beside the one the record replaced, and the
   *   commit made when $commit asked for one.
   *
   * @throws \Droost\Workflow\Baseline\BaselineError
   *   When a run is active, a first write finds a baseline, a refresh finds
   *   none or would measure another line of history, growth is refused, or
   *   --grow lacks its reason.
   */
  public function baselineWrite(
    string $projectRoot,
    bool $refresh = FALSE,
    bool $grow = FALSE,
    ?string $reason = NULL,
    bool $commit = FALSE,
    bool $fromHere = FALSE,
  ): array {
    $store = new RunStateStore($projectRoot);
    $active = $store->load();
    // ONE OPEN RUN MAY TAKE ITS FIRST BASELINE (F-371). An adopter opened a run
    // with the lever on and nothing recorded, could not record a baseline
    // while it was open, and had to reset. While the run is in plan, opened
    // with no baseline, and no gate has run, nothing has been judged against
    // one: the first baseline is written and frozen into the run as if it
    // had been there at the start. A refresh, or any later moment, still
    // waits for the run to end.
    $adopting = $active !== NULL && $active->currentPhase === Phase::Plan
      && $active->baselineHash === NULL && $active->gateResults === [] && !$refresh;
    if ($active !== NULL && $active->currentPhase !== NULL && !$adopting) {
      throw BaselineError::runActive();
    }
    // WHAT IS MEASURED, SAID FIRST (F-390). A refresh measures whatever is
    // checked out: an adopter's ran on a ticket branch that deletes files and
    // recorded its deletions as debt paid off. The record keeps its branch;
    // a refresh on another branch, or off the record's line of history, is
    // refused unless the operator says this tree is the one.
    $head = $this->vcs->head($projectRoot);
    $branch = $this->vcs instanceof AncestryInterface ? $this->vcs->branch($projectRoot) : NULL;
    $recorded = $refresh ? BaselineStore::load($projectRoot)?->manifest : NULL;
    if ($recorded !== NULL && !$fromHere) {
      $elsewhere = $recorded->generatedBranch !== NULL && $branch !== NULL && $recorded->generatedBranch !== $branch;
      $offLine = $recorded->generatedCommit !== NULL && $recorded->generatedCommit !== $head
        && $this->vcs instanceof AncestryInterface && $this->vcs->descends($projectRoot, $recorded->generatedCommit) === FALSE;
      if ($elsewhere || $offLine) {
        throw BaselineError::otherHistory($branch, $head, $recorded->generatedBranch, $recorded->generatedCommit);
      }
    }
    $config = WorkflowConfig::load($projectRoot);
    $measured = $this->writer()->measure($config, $projectRoot);
    $manifest = $this->writer()->write(
      $projectRoot,
      $measured,
      $config->preset,
      $head,
      $refresh,
      $grow,
      $reason,
      $branch,
    );
    $hash = BaselineStore::hash($projectRoot);
    if ($adopting && $active !== NULL && $hash !== NULL && $config->baseline) {
      $store->save($active->withBaselineHash($hash));
    }
    return [
      'manifest' => $manifest->toArray(),
      'bill' => $measured->bill(),
      'skipped' => $measured->skipped,
      'hash' => $hash,
      'dir' => BaselineStore::DIR,
      'frozen_into_run' => $adopting ? $active?->runId : NULL,
      'measured' => [
        'branch' => $branch,
        'commit' => $head,
        'replaces' => $recorded === NULL ? NULL : [
          'branch' => $recorded->generatedBranch,
          'commit' => $recorded->generatedCommit,
        ],
      ],
    ] + ($commit ? ['commit' => $this->commitBaseline($projectRoot, $refresh, $branch, $head, $reason)] : []);
  }

  /**
   * Commits droost/baseline/ as just written, and nothing else (F-391).
   *
   * The guard keeps the agent's shell from the record, staging and
   * committing included, so a developer typed a git command after every
   * refresh. The operator's own command commits its own output instead.
   *
   * @param string $projectRoot
   *   The repository.
   * @param bool $refresh
   *   Whether the write was a refresh.
   * @param string|null $branch
   *   The branch measured.
   * @param string|null $head
   *   The commit measured.
   * @param string|null $reason
   *   The growth reason, if any.
   *
   * @return array{commit: string|null, why: string}
   *   The commit made, or NULL with why none was.
   */
  private function commitBaseline(string $projectRoot, bool $refresh, ?string $branch, ?string $head, ?string $reason): array {
    if (!$this->vcs instanceof CommitsInterface) {
      return ['commit' => NULL, 'why' => 'this surface cannot commit; commit droost/baseline/ yourself'];
    }
    $message = sprintf(
      'droost baseline: %s at %s%s%s',
      $refresh ? 'refreshed' : 'recorded',
      BaselineStore::short($head),
      $branch !== NULL ? ' on ' . $branch : '',
      $reason !== NULL && $reason !== '' ? ' (' . $reason . ')' : '',
    );
    [$commit, $why] = $this->vcs->commitPaths($projectRoot, [BaselineStore::DIR], $message);
    return ['commit' => $commit, 'why' => $why];
  }

  /**
   * The baseline writer for this surface.
   *
   * @return \Droost\Workflow\Baseline\BaselineWriter
   *   The writer.
   *
   * @throws \LogicException
   *   When this facade's executor cannot measure (a test fake).
   */
  private function writer(): BaselineWriter {
    if (!$this->executor instanceof ShellGateExecutor) {
      throw new \LogicException('baseline measurement needs the shell executor — this facade was built with another.');
    }
    return new BaselineWriter($this->executor, $this->clock);
  }

  /**
   * The baseline block for a resolved configuration.
   *
   * @param string $projectRoot
   *   The repository.
   * @param \Droost\Workflow\Config\WorkflowConfig $config
   *   The resolved levers (for the `baseline.on` switch).
   *
   * @return array<string, mixed>
   *   The block.
   */
  private function baselineSummary(string $projectRoot, WorkflowConfig $config): array {
    $block = [
      'present' => BaselineStore::exists($projectRoot),
      'honoured' => FALSE,
      'lever' => $config->baseline,
      'dir' => BaselineStore::DIR,
    ];
    if (!$block['present']) {
      return $block;
    }
    try {
      $baseline = BaselineStore::load($projectRoot);
    }
    catch (BaselineError $e) {
      $block['error'] = $e->getMessage();
      return $block;
    }
    if ($baseline === NULL) {
      return $block;
    }
    $gates = [];
    foreach ($baseline->manifest->gates as $gate => $entry) {
      $gates[$gate] = $entry['count'];
    }
    // Assigned, not unioned: `+` keeps the LEFT operand's keys, so the FALSE
    // placeholder above won every time and a present, lever-on baseline
    // reported "present but OFF (strict mode)" on the first live room.
    $block['honoured'] = $config->baseline;
    return $block + [
      'generated_at' => $baseline->manifest->generatedAt,
      'generated_commit' => $baseline->manifest->generatedCommit,
      'preset' => $baseline->manifest->preset,
      'gates' => $gates,
      'grown' => count($baseline->manifest->grown),
      'hash' => BaselineStore::hash($projectRoot),
    ];
  }

  /**
   * The toolchain rows: per named gate, the binary it runs and its presence.
   *
   * A project's own gates are absent by design — their cmd or file runs
   * itself, and its own failure to start is the probe. The phpunit row also
   * reports whether a suite config exists, because the gate refuses to run
   * without one.
   *
   * @param \Droost\Workflow\Config\WorkflowConfig $config
   *   The resolved levers.
   * @param string $projectRoot
   *   The repository.
   *
   * @return array<string, array<string, bool|string>>
   *   Gate name to its binary path, presence, and armed flag.
   */
  private function toolchain(
    WorkflowConfig $config,
    string $projectRoot,
  ): array {
    $root = rtrim($projectRoot, '/');
    $rows = [];
    foreach ($config->gates as $name => $gate) {
      if (GateSettings::isCustom($name)) {
        continue;
      }
      // Where the gate runs its tool (F-161): a gate's `root` names the
      // Composer project it runs in (F-153), and this probed the project's own
      // vendor/bin whatever the lever said, so status reported phpcs and
      // phpstan absent while the gates ran them from site/vendor/bin.
      $under = $gate->option('root');
      $under = is_string($under) && trim($under, '/') !== '' ? trim($under, '/') . '/' : '';
      $binary = $under . ShellGateExecutor::binaryPathFor($name);
      $present = is_file($root . '/' . $binary);
      if (!$present && ($name === 'parity' || $name === 'wiki_fresh')) {
        // The runner ships in droost's own package (F-344), and so does the
        // droost that wiki_fresh asks: an adopter's droost lives in
        // tools/droost/, with no vendor/bin/droost in the project.
        $binary = $name === 'parity' ? ShellGateExecutor::parityBinary($root) : ShellGateExecutor::droostBinary($root);
        $present = is_file($binary);
      }
      $row = [
        'on' => $gate->on,
        'binary' => $binary,
        'present' => $present,
      ];
      if ($name === 'phpunit' || $name === 'coverage') {
        $row['suite_config'] = is_file($root . '/' . $under . 'phpunit.xml')
          || is_file($root . '/' . $under . 'phpunit.xml.dist');
      }
      if ($name === 'phpcs') {
        // A ruleset where phpcs runs decides the standard: the gate passes no
        // --standard then, so the lever's word is not what runs.
        foreach (ShellGateExecutor::PHPCS_CONFIGS as $ruleset) {
          if (is_file($root . '/' . $under . $ruleset)) {
            $row['ruleset'] = $under . $ruleset;
            break;
          }
        }
      }
      $rows[$name] = $row;
    }
    return $rows;
  }

  /**
   * Starts a run, or advances the one in progress, by one phase.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string|null $spec
   *   The governing spec's path (--spec), when the caller declares one.
   *   Resolved against the record: a declaration that contradicts the
   *   recorded spec refuses rather than silently swapping the run's
   *   criteria.
   * @param string|null $ticket
   *   The ticket this run answers (--ticket), bound when the run begins.
   *   Naming the ticket a run is already bound to is a no-op; naming any
   *   other, or binding a run that began with none, is refused.
   * @param string|null $lead
   *   The lead chosen for a run this call begins (`human-led` or
   *   `autonomous`); NULL for the lever's. Naming one for a run already open
   *   is refused: `workflow:lead` changes it.
   *
   * @return \Droost\Workflow\Mode\RunOutcome
   *   What happened. The state is persisted before this returns.
   *
   * @throws \Droost\Workflow\WorkItem\WorkItemError
   *   When a ticket is named and no source is configured, the source has no
   *   such ticket, or the run already answers another.
   */
  public function run(string $projectRoot, ?string $spec = NULL, ?string $ticket = NULL, ?string $lead = NULL): RunOutcome {
    $store = new RunStateStore($projectRoot);
    $state = $store->load();
    $ticket = $ticket === NULL || trim($ticket) === '' ? NULL : trim($ticket);
    $item = NULL;
    if ($ticket !== NULL) {
      if ($this->workItems === NULL) {
        throw WorkItemError::noSource();
      }
      $item = $this->workItems->get($ticket);
      if ($item === NULL) {
        throw WorkItemError::notFound($ticket, 'this project\'s work-item source');
      }
      // One run, one ticket, bound when the run begins.
      if ($state !== NULL && ($state->workItem['id'] ?? NULL) !== $item->id) {
        $bound = $state->workItem['id'] ?? NULL;
        throw WorkItemError::alreadyStarted($item->id, is_string($bound) ? $bound : NULL, $state->runId);
      }
    }
    if ($lead !== NULL && !in_array($lead, RunState::LEADS, TRUE)) {
      throw new \InvalidArgumentException(sprintf('--lead=%s is not a lead: human-led or autonomous.', $lead));
    }
    // The lead is the run's, chosen when it begins (owner, 2026-10-20).
    if ($lead !== NULL && $state !== NULL && $lead !== $state->lead) {
      throw new \InvalidArgumentException(sprintf(
        'This run is already %s; --lead chooses a run\'s lead when it begins. `droost workflow:lead %s` changes it (to autonomous, only from the operator\'s terminal).',
        $state->lead,
        $lead,
      ));
    }

    if ($state === NULL) {
      // Nothing builds before the human approves an intake's roadmap: while
      // one is open, no run opens (the intake plans the runs).
      $intake = (new IntakeService($projectRoot))->open();
      if ($intake !== NULL) {
        throw IntakeError::buildBeforeApproval($intake->id);
      }
      // Nor on a droost older than the one the project's lock pins: a merged
      // upgrade is not this machine's until it is installed (owner,
      // 2026-10-30). Only at begin, so a run already open is never stranded.
      $stale = InstallFreshness::staleness($projectRoot);
      if ($stale !== NULL) {
        throw StateError::staleInstall($store->directory(), $stale);
      }
      $config = WorkflowConfig::load($projectRoot);
      // Frozen with the levers: where the tree is, and which baseline the
      // run is held to (none when the lever refuses one). A baseline that
      // moves under the run is then caught by every gate that consults it.
      // And the parity reference the run is judged against: a reference the
      // run could rewrite would judge nothing (F-144).
      $parity = $config->resolvedGates()['parity'] ?? NULL;
      $state = RunState::begin(
        $this->newId(),
        $this->now(),
        $config,
        $this->vcs->head($projectRoot),
        $config->baseline ? BaselineStore::hash($projectRoot) : NULL,
        is_array($parity) && ($parity['on'] ?? FALSE) === TRUE
          ? ParityReference::digest($projectRoot, ParityReference::directory($parity['reference'] ?? NULL))
          : NULL,
        RuleFiles::hash($projectRoot, $config),
        $lead,
      );
      if ($item !== NULL) {
        $state = $state->withWorkItem($item->binding());
      }
      // What the tree already held changed: not this run's (0.14.18).
      if ($this->vcs->isRepository($projectRoot)) {
        $state = $state->withPreexisting($projectRoot, $this->vcs->changedFiles($projectRoot, NULL) ?? []);
      }
      $store->save($state);
      if ($item !== NULL) {
        $state = $this->bindTicket($projectRoot, $store, $state, $item);
      }
      $this->event($store, $state, 'run.started', [
        'preset' => $state->preset,
        'mode' => $state->mode->value,
        'enforcement' => $state->enforcement->value,
        'phases' => array_keys($state->phases),
        'spec' => $state->specPath,
        'base_commit' => $state->baseCommit,
      ]);
      // The run's first phase is now active: the first cycle step begins.
      if ($state->currentPhase !== NULL) {
        $begin = $state->currentPhase;
        $this->event($store, $state, 'phase.began', ['phase' => $begin->value]);
      }
    }

    // A run with no spec yet is a run that has just OPENED, not one that has
    // failed. The plan phase grounds before it writes the spec — dozens of
    // knowledge-tool calls — and until the run exists nothing can attribute
    // them: the ledger wrote `run: null`, the evidence store's tool_call table
    // never saw the plan phase at all, and the per-run grounding filter nearly
    // read the plan's own lookups as nobody's (F-25). So the order is: open
    // the run, THEN ground, THEN declare the spec. A bare `run` here has done
    // the first step; it says so and waits, and the plan phase is never gated
    // without a document to gate it against.
    if ($state->currentPhase === Phase::Plan
      && $state->specPath === NULL
      && ($spec === NULL || $spec === '')
      && SpecContract::candidates($projectRoot) === []) {
      return new RunOutcome(Outcome::Blocked, $state, NULL, NULL, [self::awaitingSpecRow($store)]);
    }

    // The governing spec, resolved once and recorded: declared via --spec,
    // carried from the record, or adopted when exactly one candidate exists.
    // Recorded on the state so every later phase checks THE SAME document —
    // and so a --spec that contradicts the record refuses instead of
    // silently swapping the run's criteria mid-flight.
    if ($state->currentPhase !== NULL) {
      $resolved = SpecContract::resolve($projectRoot, $spec, $state->specPath);
      if ($resolved !== $state->specPath) {
        $state = $state->withSpecPath($resolved);
        $store->save($state);
      }
    }

    $phase = $state->currentPhase;
    if ($phase === NULL) {
      // Naming a spec at a run that is OVER is not a no-op, it is a mistake
      // with no feedback. `run --spec=<the next ticket's spec>` returned
      // `{"outcome":"completed","report":null}` — the spec was never adopted,
      // nothing ran, and the caller's next move was made believing a new
      // ticket had started under a new contract. A reviewer hit it on the
      // second of three tickets.
      //
      // The spec resolution above is skipped in this branch (there is no
      // phase to govern), so this is the only place that can notice.
      if ($spec !== NULL && $spec !== '') {
        throw StateError::runEndedBeforeSpec($store->label(), $spec);
      }
      // The run reached its terminal gate. Re-running does not restart it;
      // saying so is more useful than silently beginning a second run.
      return new RunOutcome(Outcome::Completed, $state);
    }

    if ($state->statusOf($phase) === PhaseStatus::Failed) {
      if (!$this->waiversCoverTheFailure($state, $phase)) {
        // The phase spent its retry budget. Re-running would silently restart
        // a run the engine already declared over — so nothing executes.
        //
        // WITH THE REASON, and with the way out. This returned
        // `{"outcome":"failed","report":null,"blocked":[],"awaiting":null}`
        // on every later `run`, byte-identical, for ever — a reviewer drove
        // nine. The `retries` block names a gate and a COUNT, not what the
        // gate found; the comment here used to claim it "says why" and it
        // does not. The same shape was fixed for the two `Blocked` paths and
        // this one was missed.
        //
        // The last real report is still in run.json, and `status` and
        // `evidence` render it in full — but nothing in the envelope named
        // either, or named `reset`, so an agent driving from the envelope had
        // the word `failed` and nothing else.
        return new RunOutcome(
          Outcome::Failed,
          $state,
          NULL,
          NULL,
          self::terminalRows($state, $phase, $projectRoot),
        );
      }
      // Every gate that killed the phase has since been waived by the
      // operator — a signed, reasoned act through the terminal, refused from
      // the agent's shell. That is the one deliberate recovery short of
      // reset: the phase reopens and runs again with those gates recorded
      // as WAIVED (never passed), so a long governed run is not lost to a
      // gate the operator has answered for. D70 round 2: a rendered_check
      // that failed only inside the gate run, on a page that rendered 200
      // every other way, would otherwise have cost a four-hour run at max.
      $state = $state->withPhaseStatus($phase, PhaseStatus::Active);
      $store->save($state);
    }

    // The spec holds up its end before the phase runs. Gating complete needs
    // the realized capture, so a run cannot close having left its own
    // document behind.
    $specPath = $state->specPath;
    // The spec is the contract, and until the plan ends it is still being
    // written. Afterwards it is the thing the run is HELD to — so every phase
    // past plan verifies that the sections the gates read are the ones the
    // plan froze, before reading them.
    //
    // Sections, not the whole file: `## Realized` is appended at complete by
    // requirement and the seeker appends its ledgers as they happen, so the
    // document must stay writable. What may not move is the grounding table,
    // the acceptance criteria and the routes, each as its own rule allows.
    // THE FREEZE IS RECORDED TOO (F-33, F-35). A rewritten frozen section used
    // to throw SpecError::contractChanged, whose only remedy is destroying the
    // run — and P3-T1-a2 took it, honestly, having refused to manufacture tool
    // calls to satisfy a list it no longer meant. An agent that legitimately
    // needs different tooling than it predicted has no lawful edit, so the
    // freeze punished honesty. Recorded now; Phase B removes the need for it
    // entirely by making the facts rows rather than prose.
    if ($specPath !== NULL && $phase !== Phase::Plan) {
      $this->recordFrozenSpecDrift($state, $projectRoot, $specPath, $phase);
    }
    // SPEC SHAPE IS RECORDED, NOT ENFORCED (F-35, Phase A).
    //
    // Everything this block used to do, it did by THROWING. Grounding tiers
    // unreached, routes undeclared, a `## Realized` section absent, criteria
    // without a `Verified By` cell — each was a SpecError that ended the run.
    //
    // Part 3 measured the cost. Across three runs every code-quality gate
    // passed every time — phpcs, phpstan, config_clean, rendered_check — and
    // all three stoppages were the shape of a markdown file: a route list
    // inside a fence (F-32, F-34), a rewritten frozen section whose only
    // remedy was destroying the run (F-33), and a data table under the wrong
    // heading which left a complete, live, verified build unclosable (F-35).
    //
    // The rule this now obeys: there is no judgement from droost, only "did
    // it do the job or not" in binary. The shape of prose is not a job the
    // agent did or did not do — it is a lint. So each observation becomes a
    // finding on a `spec` / `shape` check in CheckState::Recorded, which
    // renders as "recorded (not blocking)": the same treatment a report-mode
    // gate whose tool is absent already gets. The report names every one of
    // them and none of them stops a run.
    //
    // The parser stays deliberately. Phase B replaces it with rows written by
    // tool calls; until then its observations are still worth reading. They
    // were never wrong about what the document said — only about whether that
    // should end a run.
    $observations = $this->specShapeObservations($projectRoot, $specPath, $phase, $state->runId);
    if ($observations !== [] || $this->specShapeWasObserved($projectRoot, $state->runId, $phase)) {
      // An attempt that finds nothing still records, once an earlier one
      // found something: otherwise the earlier row stays the newest, and the
      // report says the spec lacks what the agent has since added (F-324).
      $this->recordSpecShape($state, $projectRoot, $phase, $observations);
    }
    if ($specPath !== NULL && $phase === Phase::Complete) {
      // Still recorded, and still in the report — but the return value no
      // longer gates anything.
      $this->recordCriteriaContract(
        $state,
        $projectRoot,
        CriteriaVerification::resolve($projectRoot, $state->runId, $specPath),
        SpecContract::criteriaVerification($projectRoot, $specPath),
      );
    }

    $outcome = $this->engine($projectRoot)->runPhase(
      $state,
      $phase,
      $projectRoot,
      $this->now(),
    );
    // Scope is audited where it is created. A file touched that nobody declared
    // is the drift the seeker exists to catch by judgement — and the seeker is
    // OFF below `medium`, so on a light run nothing looked at all. This looks
    // by arithmetic, at every level.
    //
    // It runs after the gates and before the advance, so a phase whose tools
    // were all green still does not move while its diff exceeds its plan. The
    // checks land in the evidence store either way, which is what lets the Stop
    // hook name the reason rather than repeat that a phase is open.
    $outcome = $this->auditDeclarations($outcome, $phase, $projectRoot);
    $advanced = $this->advanceIfDue($outcome, $phase, $projectRoot);
    // Plan passed with no hold to ask the test questions at (an autonomous
    // run): the rule's default, neither unit tests nor a saved spec.
    if ($phase === Phase::Plan
      && $advanced->state->asksTests()
      && ($advanced->state->phases[Phase::Plan->value] ?? NULL) === PhaseStatus::Passed) {
      $advanced = new RunOutcome(
        $advanced->outcome,
        $advanced->state->withTests(FALSE, FALSE, 'default', $this->now()),
        $advanced->report,
        $advanced->question,
        $advanced->blocked,
      );
    }
    // The moment the contract stops being drafted and starts being binding.
    // Frozen on the way OUT of plan, not on the way in, because plan is where
    // the spec is written — and only when plan actually passed, so a refused
    // phase does not pin a contract the run never satisfied.
    if ($phase === Phase::Plan
      && $specPath !== NULL
      && ($advanced->state->phases[Phase::Plan->value] ?? NULL) === PhaseStatus::Passed) {
      $this->freezeSpec($projectRoot, $specPath, $advanced->state->runId, $this->now());
    }
    $store->save($advanced->state);
    // Every attempt, pass or fail: a failed gate never ends a phase, so this
    // is the only event that shows one. The gate report alone said `advance:
    // true` on a plan that plan_grounded held (F-296): the checks that held
    // it ride beside it, and the report's advance says what happened.
    $report = $advanced->report?->toArray();
    if ($report !== NULL && $advanced->blocked !== []) {
      $report['advance'] = FALSE;
    }
    $this->event($store, $advanced->state, 'phase.attempted', [
      'phase' => $phase->value,
      'attempt' => (new EvidenceStore($projectRoot))->phaseAttempt($advanced->state->runId, $phase->value),
      'report' => $report,
      'outcome' => $advanced->outcome->value,
      'blocked' => $advanced->blocked,
    ]);
    $this->questionAsked($store, $state, $advanced->state, $advanced->question);
    $this->announceLoop($store, $state, $advanced);
    $this->announceAdvanceOrComplete($phase, $advanced->state, $store);
    if ($advanced->state->currentPhase === NULL) {
      $advanced = new RunOutcome(
        $advanced->outcome,
        $this->ticketToReview($projectRoot, $store, $advanced->state),
        $advanced->report,
        $advanced->question,
        $advanced->blocked,
      );
      $this->event($store, $advanced->state, 'run.completed', ['outcome' => $advanced->toArray()]);
      $this->archiveCompleted($projectRoot);
    }

    return $advanced;
  }

  /**
   * The human's answers to the pending hold, as the guard recorded them.
   *
   * A row in `hold-answers.jsonl` (the state directory, which the agent
   * cannot write) for this run's pending hold, written from an
   * AskUserQuestion's result. Only where the guard refuses a question whose
   * input arrives pre-answered: without that wiring an answer in the record
   * could be the agent's, so nothing is taken from it.
   *
   * @param string $projectRoot
   *   The repository.
   * @param \Droost\Workflow\State\RunStateStore $store
   *   The run's store.
   * @param \Droost\Workflow\State\RunState $state
   *   The run, waiting at a hold a human answers.
   *
   * @return array<string, string>
   *   Their answers by question, from the latest row that carries any; empty
   *   when there is none to take.
   */
  private function humanHoldAnswers(string $projectRoot, RunStateStore $store, RunState $state): array {
    if (!self::guardWired($projectRoot, 'question') || !self::guardWired($projectRoot, 'answers')) {
      return [];
    }
    $askedAt = is_string($state->awaiting['asked_at'] ?? NULL) ? $state->awaiting['asked_at'] : '';
    $found = [];
    foreach (@file($store->directory() . '/hold-answers.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
      $row = json_decode($line, TRUE);
      if (!is_array($row) || ($row['run'] ?? NULL) !== $state->runId || ($row['asked_at'] ?? NULL) !== $askedAt || !is_array($row['answers'] ?? NULL)) {
        continue;
      }
      $answers = array_filter($row['answers'], 'is_string');
      if ($answers !== []) {
        $found = array_combine(array_map(static fn (int|string $q): string => trim((string) $q), array_keys($answers)), array_values($answers));
      }
    }

    return $found;
  }

  /**
   * Why an agent's `answer` to a human-led complete hold was refused.
   *
   * It quotes the hold's question and options, which the dialog must ask
   * word for word, and what the last dialog during this hold asked when it
   * asked something else (F-360): a refusal that only said "ask them" read
   * as though no question had been asked.
   *
   * @param \Droost\Workflow\State\RunStateStore $store
   *   The run's store.
   * @param \Droost\Workflow\State\RunState $state
   *   The run, waiting at complete.
   *
   * @return string
   *   The refusal.
   */
  private function holdRefusal(RunStateStore $store, RunState $state): string {
    $question = is_string($state->awaiting['question'] ?? NULL) ? trim($state->awaiting['question']) : '';
    $options = array_values(array_filter((array) ($state->awaiting['options'] ?? []), 'is_string'));
    $askedAt = is_string($state->awaiting['asked_at'] ?? NULL) ? $state->awaiting['asked_at'] : '';
    $last = [];
    foreach (@file($store->directory() . '/hold-answers.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
      $row = json_decode($line, TRUE);
      if (is_array($row) && ($row['run'] ?? NULL) === $state->runId && ($row['asked_at'] ?? NULL) === $askedAt && is_array($row['asked'] ?? NULL)) {
        $last = array_values(array_filter($row['asked'], 'is_string'));
      }
    }
    $phase = is_string($state->awaiting['phase'] ?? NULL) ? $state->awaiting['phase'] : 'complete';
    $message = 'This run is human-led: its ' . $phase . ' hold is answered by a human. Ask them with AskUserQuestion, '
      . 'the hold\'s question word for word as the question: "' . $question . '"'
      . ($options === [] ? '' : ', and its options as the choices: ' . self::quoted($options));
    foreach (PendingQuestion::fromArray($state->awaiting ?? [])->also ?? [] as $also) {
      $message .= '; in the same dialog, "' . $also['question'] . '"'
        . ($also['options'] === [] ? '' : ' with the choices ' . self::quoted($also['options']));
    }
    $message .= '. Then run `answer` again: droost takes THEIR answer' . ($phase === 'plan' ? 's' : '') . ', as the guard recorded '
      . ($phase === 'plan' ? 'them' : 'it') . ' from the dialog.';
    if ($last !== []) {
      $message .= ' The last dialog asked ' . self::quoted($last) . ', which is not the hold\'s question, so its answer was not taken.';
    }

    return $message . ' Or they type `droost workflow:answer "<answer>"` (`ddev droost workflow:answer …`) in a '
      . 'terminal window of their own; Claude Code\'s `!` runs in the agent\'s shell and is refused. Nothing was '
      . 'recorded, and the run is still waiting.';
  }

  /**
   * Texts quoted and joined for a refusal: "a" / "b".
   *
   * @param list<string> $texts
   *   The texts.
   *
   * @return string
   *   The quoted list.
   */
  private static function quoted(array $texts): string {
    return '"' . implode('" / "', $texts) . '"';
  }

  /**
   * Changes an open run's lead (`workflow:lead`).
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $lead
   *   `human-led` or `autonomous`. The caller holds a move to autonomous to
   *   the operator's terminal.
   *
   * @return \Droost\Workflow\State\RunState
   *   The run, saved.
   *
   * @throws \Droost\Workflow\State\StateError
   *   When there is no run.
   */
  public function lead(string $projectRoot, string $lead): RunState {
    if (!in_array($lead, RunState::LEADS, TRUE)) {
      throw new \InvalidArgumentException(sprintf('"%s" is not a lead: human-led or autonomous.', $lead));
    }
    $store = new RunStateStore($projectRoot);
    $state = $this->requireRun($store)->withLead($lead);
    $store->save($state);

    return $state;
  }

  /**
   * Answers the question a paused run is waiting on.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $answer
   *   What the human said.
   * @param string|null $via
   *   `terminal` or `agent`: where the answer came from (F-335). NULL when
   *   the caller cannot say.
   * @param array{unit?: bool, spec?: bool}|null $tests
   *   Plan's test choices as the operator typed them (`--unit-tests`,
   *   `--save-spec`), or NULL. Only a terminal may give them.
   *
   * @return \Droost\Workflow\Mode\RunOutcome
   *   What answering did — `Advanced`, `Completed`, `Failed` when the answer
   *   ended the run, or `Blocked` with the rows that hold the phase. The run
   *   inside is no longer awaiting and already persisted.
   *
   * @throws \Droost\Workflow\State\StateError
   *   When there is no run to answer.
   */
  public function answer(string $projectRoot, string $answer, ?string $via = NULL, ?array $tests = NULL): RunOutcome {
    $store = new RunStateStore($projectRoot);
    $state = $this->requireRun($store);
    // PLAN'S TEST QUESTIONS (`tests.ask`, owner 2026-10-30): the operator's
    // terminal may say them as flags; nobody else may, so an agent's are
    // refused rather than quietly dropped.
    if ($tests !== NULL && $via !== 'terminal') {
      throw new \InvalidArgumentException('--unit-tests and --save-spec are the human\'s to give, from a terminal of their own. In the session, ask the hold\'s questions with AskUserQuestion and run `answer` again: droost takes their choices from the dialog.');
    }
    $choice = NULL;
    // A HUMAN-LED RUN IS FINISHED BY A HUMAN (owner, 2026-10-20). The agent
    // may answer plan's, code's and test's holds; complete's is the human's:
    // their answer to the agent's question in the session (AskUserQuestion,
    // recorded by the guard from the dialog's result), or typed from the
    // operator's terminal. The agent's own words are never the answer.
    if ($via === 'agent' && $state->awaitsHuman()) {
      $given = $this->humanHoldAnswers($projectRoot, $store, $state);
      if (($state->awaiting['phase'] ?? NULL) === 'plan') {
        // Plan's hold and its test questions, all three from the one dialog:
        // a spec approved with the test questions unasked is not the human
        // choosing no tests.
        $hold = $given[is_string($state->awaiting['question'] ?? NULL) ? trim($state->awaiting['question']) : ''] ?? NULL;
        $unit = $given[TestsChoice::UNIT_QUESTION] ?? NULL;
        $spec = $given[TestsChoice::SPEC_QUESTION] ?? NULL;
        if ($hold === NULL || $unit === NULL || $spec === NULL) {
          throw new \InvalidArgumentException($this->holdRefusal($store, $state));
        }
        $answer = $hold;
        $choice = ['unit' => TestsChoice::saysYes($unit), 'spec' => TestsChoice::saysYes($spec), 'by' => 'dialog'];
      }
      else {
        if ($given === []) {
          throw new \InvalidArgumentException($this->holdRefusal($store, $state));
        }
        $answer = count($given) === 1
          ? (string) reset($given)
          : implode('; ', array_map(static fn (string $q, string $a): string => $q . ' → ' . $a, array_keys($given), $given));
      }
      $via = 'question';
    }
    elseif ($tests !== NULL) {
      $choice = [
        'unit' => ($tests['unit'] ?? FALSE) === TRUE,
        'spec' => ($tests['spec'] ?? FALSE) === TRUE,
        'by' => 'terminal',
      ];
    }
    $answered = $this->engine($projectRoot)->answer($state, $answer, $this->now(), $projectRoot, $via);
    // Plan answered: the test choice is settled now, before any gate runs. No
    // human said yes (an autonomous run, or a terminal answer without the
    // flags), so it is the rule's default: neither.
    if (($state->awaiting['phase'] ?? NULL) === 'plan' && $answered->asksTests()) {
      $choice ??= ['unit' => FALSE, 'spec' => FALSE, 'by' => 'default'];
      $answered = $answered->withTests($choice['unit'], $choice['spec'], $choice['by'], $this->now());
    }
    $answeredEvent = [
      'question_id' => self::questionId($state, $state->awaiting ?? []),
      'answer' => $answer,
    ];
    // A NO KEEPS THE RUN WHERE IT IS (F-444). The hold's own options include
    // its ways of declining, and every one of them advanced: a person's "Not
    // yet — something still needs work" at complete finished the run. The
    // exchange is recorded, the phase stays active, and the next run asks
    // again once the work it asked for is done. It is returned as a held
    // phase, which is what it is, with the person's word as what holds it.
    $asked = PendingQuestion::fromArray($state->awaiting ?? []);
    $heldAt = $answered->currentPhase;
    if ($asked !== NULL && $heldAt !== NULL && $asked->answerDeclines($answer)) {
      $store->save($answered);
      $this->event($store, $answered, 'question.answered', $answeredEvent);

      return new RunOutcome(Outcome::Blocked, $answered, NULL, NULL, [
        [
          'check' => 'answer_declined',
          'fault' => 'operator',
          'why' => sprintf('the answer to the %s hold was "%s", which is not a yes', $heldAt->value, trim($answer)),
          'remedy' => 'do what it asks, then droost workflow:run: the hold is asked again',
        ],
      ]);
    }
    // A "stop here" to the stuck question FAILED the phase in the engine. That
    // is a human's decision about the run and it is returned as one, before
    // the held-check path below can mistake its own `stopped_by_operator` row
    // for an ordinary block.
    $stoppedAt = $answered->currentPhase;
    if ($stoppedAt !== NULL && $answered->statusOf($stoppedAt) === PhaseStatus::Failed) {
      $store->save($answered);
      $this->event($store, $answered, 'question.answered', $answeredEvent);

      return new RunOutcome(Outcome::Failed, $answered);
    }
    // A pause exists for exactly one reason: the current phase passed its
    // gates and pair mode asked its check-in question. The answer IS that
    // check-in, so answering moves the run on — to the next phase, or, at the
    // final gate, to its terminal state. Without this, the next invocation
    // re-ran the same gates and re-asked the same question, forever; the only
    // exits a pair run had were swap and reset. The exchange itself is
    // already in the history — a "no" is recorded, and its remedy is reset
    // (abandon) or swap (finish unattended), both said in the question's own
    // phrasing everywhere it is rendered.
    $phase = $answered->currentPhase;
    if ($phase !== NULL) {
      // INTERACTIVE MODE ADVANCES HERE, NOT THROUGH run(). Both new contracts
      // hung off run()'s non-paused path, so an interactive run froze no spec
      // and audited no declaration: measured, spec_hash NULL, zero declaration
      // rows, and a criterion rewritten mid-run went unnoticed while the same
      // rewrite under agentic mode was refused. A discipline that switches
      // itself off in one of the two supported modes is not a discipline.
      // And it must DECIDE here, not merely record. The verdict was computed
      // and thrown away, so the same undeclared file blocked the code phase
      // under `agentic` and advanced under `interactive` — leaving a blocked
      // row behind in a run that carried on regardless. Half a discipline is
      // the exact shape the comment above was already written against.
      // UNRESOLVED CHECKS HOLD THE PHASE AT EVERY PHASE, not just the two the
      // declaration audit speaks for. `answer` re-audited Code and Test and
      // fell straight through to `advanceTo()`/`complete()` everywhere else,
      // so a reviewer drove sixty blocked rows at `complete`, answered the
      // ceiling's question with "keep going", and got:
      //
      //     answered — the run completed
      //     plan passed | code passed | test passed | complete passed
      //     rows left: 60 blocked contributed_checks at complete
      //
      // Sixty unresolved blocks, every phase reported passed. The ceiling's
      // escape is meant to let a human say "I have seen this, carry on" — and
      // it was laundering the blocks into a green instead of surfacing them.
      // Same at `plan`.
      //
      // A human CAN still end a stuck run: `answer "stop here"` fails the
      // phase and records `stopped_by_operator`. What they cannot do is
      // advance past a check that is still blocked, because the answer does
      // not change what the check found.
      $unresolved = in_array($phase, [Phase::Code, Phase::Test, Phase::Complete], TRUE)
        ? $this->auditDeclarationsFor($answered, $phase, $projectRoot)
        : self::blockingRows($answered, $phase, $projectRoot) !== [];
      if ($unresolved) {
        // The phase does not ADVANCE, and it does not FAIL either. Marking it
        // Failed here was terminal and unrecoverable: `run()` then refuses
        // unless `waiversCoverTheFailure()` agrees, and that reads blocking
        // GATE rows — but the phase paused precisely because the gates passed,
        // so the blocking set is empty and no waiver, however many, could
        // reopen it. The only exit was abandoning the run.
        //
        // A declaration block is a correctable condition: declare the file, or
        // stop touching it, and answer again. Leaving the phase ACTIVE is what
        // makes that possible, and the blocked rows are already recorded.
        //
        // AND IT SAYS SO. The rows were computed one line up and thrown away,
        // and the CLI chose its line from the phase alone — so a held answer
        // printed `answered — now at plan`, exit 0, byte for byte what an
        // advance prints. A reviewer drove forty-three `answer`/`run` cycles
        // that way, every one exit 0, every one saying the same thing, and
        // could not tell "advanced" from "still here" from the surface at
        // all. The phase not moving IS the outcome, so it is returned as one,
        // with what holds it — the same envelope `run()` returns for the same
        // condition.
        $store->save($answered);
        $this->event($store, $answered, 'question.answered', $answeredEvent);
        $this->questionAsked($store, $state, $answered, NULL);

        return new RunOutcome(
          Outcome::Blocked,
          $answered,
          NULL,
          NULL,
          self::blockingRows($answered, $phase, $projectRoot),
        );
      }
      $next = $this->nextPhase($answered, $phase);
      $answered = $next === NULL
        ? $answered->complete()
        : $answered->advanceTo($next);
      if ($phase === Phase::Plan && $answered->specPath !== NULL) {
        $this->freezeSpec($projectRoot, $answered->specPath, $answered->runId, $this->now());
      }
    }
    $store->save($answered);
    $this->event($store, $answered, 'question.answered', $answeredEvent);
    $this->questionAsked($store, $state, $answered, NULL);
    if ($phase !== NULL) {
      $this->announceAdvanceOrComplete($phase, $answered, $store);
    }
    if ($answered->currentPhase === NULL) {
      $answered = $this->ticketToReview($projectRoot, $store, $answered);
    }
    $outcome = new RunOutcome(
      $answered->currentPhase === NULL ? Outcome::Completed : Outcome::Advanced,
      $answered,
    );
    if ($answered->currentPhase === NULL) {
      $this->event($store, $answered, 'run.completed', ['outcome' => $outcome->toArray()]);
      $this->archiveCompleted($projectRoot);
    }

    return $outcome;
  }

  /**
   * Where an archived run's spec is now, project-relative.
   *
   * @param \Droost\Workflow\State\RunStateStore $store
   *   The store.
   * @param \Droost\Workflow\State\RunState $state
   *   The archived run.
   *
   * @return string|null
   *   The archived copy when reset moved it, else the path the run recorded.
   */
  private static function archivedSpec(RunStateStore $store, RunState $state): ?string {
    $base = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $state->runId);
    $copy = $store->directory() . '/history/' . $base . '.spec.md';
    if (is_file($copy)) {
      return $store->directoryLabel() . '/history/' . $base . '.spec.md';
    }
    return $state->specPath;
  }

  /**
   * Archives a run the moment it completes (0.14.18).
   *
   * A completed run.json used to stay where it was until someone ran
   * `reset`, and the next ticket's `run` refused until they did: by hand, on
   * every ticket. The record is final when the run completes, so archiving it
   * then loses nothing, and history/ keeps it readable (`evidence` reads the
   * newest archived run when none is open). `reset --force` stays for
   * abandoning a run that is NOT finished, and a failed run waits for one.
   * An archive that cannot be made leaves the record where it was, as
   * before.
   *
   * @param string $projectRoot
   *   The repository.
   */
  private function archiveCompleted(string $projectRoot): void {
    try {
      $this->reset($projectRoot);
    }
    catch (StateError) {
      // The record stays in place; `reset` remains the way to clear it.
    }
  }

  /**
   * Where the last reset put the run's spec, or NULL when it moved none.
   *
   * @var array{from: string, to: string}|null
   */
  private ?array $resetSpec = NULL;

  /**
   * Where the last reset put the run's spec (F-377).
   *
   * An adopter's reset moved the intake spec into history/ and said nothing,
   * and the reopened run had none until it was found and put back by hand.
   *
   * @return array{from: string, to: string}|null
   *   The spec's path before and after, project-relative, or NULL.
   */
  public function lastResetSpec(): ?array {
    return $this->resetSpec;
  }

  /**
   * Clears a finished run: archives its record and removes run.json.
   *
   * The run's ledgers and the spec it was governed by (when the pack wrote it
   * into the state directory) go into history beside the record (F-6, F-65,
   * F-41).
   *
   * A completed (or failed) run.json persists — deliberately, it is the
   * record — and start refuses to clobber it, so multi-ticket work needs a
   * sanctioned way to finish one run and begin the next. The record is
   * archived to <state dir>/history/<run_id>.json, never discarded; a
   * name collision gets a numeric suffix rather than overwriting an earlier
   * archive. An UNREADABLE run.json is clearable the same way (archived under
   * "run"): a file that cannot be parsed is not a live run, and clearing is
   * exactly the recovery it needs. A run still in progress is refused unless
   * $force — abandoning live work stays a deliberate act.
   *
   * The guard's warn-once markers (.droost-workflow/.guard-warned-*) are
   * cleared too: they are per-run state, and surviving a reset silenced every
   * soft nudge for the checkout's lifetime.
   *
   * @param string $projectRoot
   *   The repository.
   * @param bool $force
   *   Clear even a run still in progress.
   *
   * @return string
   *   The archived record's path.
   *
   * @throws \Droost\Workflow\State\StateError
   *   When there is nothing to reset (noRun), the run is live and $force is
   *   not given (runInProgress), or the record could not be moved
   *   (archiveFailed — nothing is deleted in that case).
   */
  public function reset(string $projectRoot, bool $force = FALSE): string {
    $store = new RunStateStore($projectRoot);
    // Everything below reads the store's RESOLVED state directory, so reset
    // finds the run wherever it lives — the visible droost/droost-workflow or
    // a project still on the legacy hidden dir.
    $stateDir = $store->directory();
    $path = $store->path();
    if (!is_file($path)) {
      throw StateError::noRun($store->label());
    }
    // Classify from the RUN STATE alone. Loading the lever file here would
    // couple "may I clear this run" to "does droost.workflow.yml parse" — and
    // a typo in the lever then archived a LIVE run as if it were finished.
    try {
      $state = $store->load();
    }
    catch (StateError) {
      // Present but unreadable: not a live run, clearable without force.
      $state = NULL;
    }
    $live = $state !== NULL
      && $state->currentPhase !== NULL
      && $state->statusOf($state->currentPhase) !== PhaseStatus::Failed;
    if ($live && !$force) {
      throw StateError::runInProgress(
        $store->label(),
        $state->currentPhase->value,
      );
    }
    $history = $stateDir . '/history';
    if (!is_dir($history) && !@mkdir($history, 0777, TRUE) && !is_dir($history)) {
      throw StateError::archiveFailed($history, 'the history directory could not be created');
    }
    $id = $state !== NULL && $state->runId !== '' ? $state->runId : 'run';
    $base = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $id);
    $target = $history . '/' . $base . '.json';
    for ($n = 2; is_file($target); $n++) {
      $target = $history . '/' . $base . '-' . $n . '.json';
    }
    if (@rename($path, $target) === FALSE) {
      throw StateError::archiveFailed($target, 'the record could not be moved');
    }
    // The append-only ledgers go into history beside the run they belong
    // to. They used to stay put: `tool-calls.jsonl` outlived every reset, its
    // rows carried no run id, and the next run's ingest — a count watermark
    // from zero — took the whole file as its own. Measured: round two of a
    // pair opened holding round one's 51 tool calls, and grounding_check's
    // "the plan named a tool that was never called" drift check was satisfied
    // by the previous round having called it (F-6). Same base name as the
    // record, same collision suffix, so history/<run>.* is one complete run.
    // The scaffold's record of what it wrote goes with them, for the same
    // reason: the next run must not inherit this run's generated files (F-65).
    foreach (['tool-calls.jsonl', 'guard-calls.jsonl', ScaffoldRecord::FILE] as $ledger) {
      $source = $stateDir . '/' . $ledger;
      if (!is_file($source)) {
        continue;
      }
      $archived = $history . '/' . $base . '.' . $ledger;
      for ($n = 2; is_file($archived); $n++) {
        $archived = $history . '/' . $base . '-' . $n . '.' . $ledger;
      }
      if (@rename($source, $archived) === FALSE) {
        throw StateError::archiveFailed($archived, 'the ' . $ledger . ' ledger could not be moved');
      }
    }
    // The spec that governed the run goes with it (F-41). Left in the state
    // directory it was the next run's candidate: one leftover is refused as
    // already governed, several make the next bare run unresolvable, and an
    // observer moved it by hand after every one of five rungs (P11). Only a
    // spec the pack wrote into the state directory moves; one kept elsewhere
    // (a docs/ spec the team owns) is the team's and stays. Re-running the
    // same ticket starts from the archived copy, put back and named with
    // --spec.
    $spec = $state?->specPath;
    if (is_string($spec) && $spec !== '') {
      $specFile = str_starts_with($spec, '/') ? $spec : rtrim($projectRoot, '/') . '/' . $spec;
      $realSpec = is_file($specFile) ? realpath($specFile) : FALSE;
      if ($realSpec !== FALSE && dirname($realSpec) === realpath($stateDir)) {
        $archived = $history . '/' . $base . '.spec.md';
        for ($n = 2; is_file($archived); $n++) {
          $archived = $history . '/' . $base . '-' . $n . '.spec.md';
        }
        if (@rename($realSpec, $archived) === FALSE) {
          throw StateError::archiveFailed($archived, 'the spec could not be moved');
        }
        $this->resetSpec = [
          'from' => (string) $spec,
          'to' => ltrim(substr($archived, strlen(rtrim($projectRoot, '/'))), '/'),
        ];
      }
    }
    foreach (glob($stateDir . '/.guard-warned-*') ?: [] as $marker) {
      @unlink($marker);
    }
    // The log is NOT archived with the run: it spans runs, so a consumer that
    // was offline still finds this run's tail.
    $workItem = $state?->workItem['id'] ?? NULL;
    (new RunEventLog($stateDir, NULL, fn (): string => $this->now()))
      ->append($id, is_string($workItem) ? $workItem : NULL, 'run.reset', ['archived_run_id' => $id]);
    $this->relayEvents();
    return $target;
  }

  /**
   * Swaps the run to automated.
   *
   * @param string $projectRoot
   *   The repository.
   * @param \Droost\Workflow\Config\Mode $to
   *   The mode to switch to.
   *
   * @return \Droost\Workflow\State\RunState
   *   The swapped run, already persisted.
   *
   * @throws \Droost\Workflow\State\StateError
   *   When there is no run to swap.
   * @throws \InvalidArgumentException
   *   When the target mode is not agentic, or the run is waiting on a STUCK
   *   question — which a swap would dismiss without answering, clearing the
   *   pause and resetting the counter with nothing recorded.
   */
  public function swap(string $projectRoot, Mode $to): RunState {
    $store = new RunStateStore($projectRoot);
    $state = $this->requireRun($store);
    $swapped = $this->engine()->swap($state, $to, $this->now());
    $store->save($swapped);
    return $swapped;
  }

  /**
   * Records a seeker inspection from its ledger text.
   *
   * The counts come from PARSING the ledger — never from an agent's summary
   * of it. An unparseable or incomplete section is a typed error, and
   * nothing is recorded: an inspection that cannot be read is an inspection
   * that did not happen.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $ledgerText
   *   The text carrying the "## Seeker Inspection" section — the spec
   *   file's content, or the section alone.
   *
   * @return array<string, bool|int|string>
   *   The recorded inspection, already persisted.
   *
   * @throws \Droost\Workflow\Seeker\SeekerError
   *   When the ledger is missing, incomplete or contradictory.
   * @throws \Droost\Workflow\State\StateError
   *   When there is no run to record against.
   */
  public function recordSeeker(
    string $projectRoot,
    string $ledgerText,
  ): array {
    $store = new RunStateStore($projectRoot);
    $state = $this->requireRun($store);
    $ledger = SeekerLedger::parse($ledgerText);
    $dispatch = $this->seekerDispatch($projectRoot, $store, $state, $ledger->selfReviewed ? NULL : $ledger->digest());
    if ($dispatch === 'none' && !$ledger->selfReviewed) {
      throw SeekerError::notDispatched(self::lastLedgerAt($state));
    }
    $record = $ledger->toRecord($this->now());
    $record['phase'] = self::openPhase($state);
    $record['dispatch'] = $dispatch;
    // A HOLD ASKED ON THE LAST INSPECTION is released, not left standing
    // (a client's first observed run): the code hold said "the inspection is
    // clean" for nineteen
    // minutes through two more inspections that found MEDIUMs. Released, it
    // stays on the record as asked and bypassed, and the next `run` asks
    // again with this ledger's verdict.
    $state = $state->released($this->now())->withSeekerReport($record);
    $store->save($state);

    // The findings as ROWS, not as a count beside prose nobody queries. The
    // table existed and nothing wrote it; `RunState`'s docblock keeps the bill
    // — across four rounds, 6, 25, 12 and 20 findings were caught and recorded
    // as 0, 0, 6 and 2. Never allowed to fail the recording: the inspection
    // itself is already saved above.
    try {
      (new EvidenceStore($projectRoot))->recordSeekerFindings(
        $state->runId,
        $state->currentPhase instanceof Phase ? $state->currentPhase->value : 'code',
        count($state->seekerHistory),
        $ledger->findings,
        $ledger->selfReviewed ? 'self-reviewed' : 'independent',
      );
    }
    catch (\Throwable) {
      // The store is unreachable; the run record still carries the verdict.
    }

    return $record;
  }

  /**
   * The guard modes a Codex run is walled by: edits, the shell, the stop.
   */
  private const array CODEX_WALLS = ['pre-tool-use', 'operator-commands', 'stop'];

  /**
   * How many guard calls Codex's hooks made in a run, by the guard's diary.
   *
   * The guard writes a row for every call a hook hands it, in the state
   * directory, which is not the agent's to write; a row from Codex's hooks
   * says so (`harness: codex`). The diary is kept whole for the run and
   * archived with it, so the count is the run's at any point in it.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $runId
   *   The run.
   *
   * @return int
   *   The rows.
   */
  private static function codexGuardCalls(string $projectRoot, string $runId): int {
    $path = rtrim($projectRoot, '/') . '/' . RunStateStore::resolveStateDir($projectRoot) . '/guard-calls.jsonl';
    $seen = 0;
    foreach (@file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
      $row = json_decode($line, TRUE);
      if (is_array($row) && ($row['run'] ?? NULL) === $runId && ($row['harness'] ?? NULL) === 'codex') {
        $seen++;
      }
    }
    return $seen;
  }

  /**
   * Whether a harness's hooks file wires the guard for a mode.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $mode
   *   The guard mode.
   * @param string $harness
   *   The harness: claude (.claude/settings.json) or codex
   *   (.codex/hooks.json).
   *
   * @return bool
   *   TRUE when a hook command runs droost's guard in that mode.
   */
  public static function guardWired(string $projectRoot, string $mode, string $harness = 'claude'): bool {
    $file = $harness === 'codex' ? PackManifest::CODEX_HOOKS : '.claude/settings.json';
    $settings = json_decode((string) @file_get_contents(rtrim($projectRoot, '/') . '/' . $file), TRUE);
    $hooks = is_array($settings) && is_array($settings['hooks'] ?? NULL) ? $settings['hooks'] : [];
    foreach ($hooks as $entries) {
      foreach (is_array($entries) ? $entries : [] as $entry) {
        foreach (is_array($entry) && is_array($entry['hooks'] ?? NULL) ? $entry['hooks'] : [] as $hook) {
          if (is_array($hook) && is_string($hook['command'] ?? NULL) && PackManifest::guardMode($hook['command']) === $mode) {
            return TRUE;
          }
        }
      }
    }
    return FALSE;
  }

  /**
   * Whether a seeker ran for the ledger being filed.
   *
   * The guard writes a row for every subagent that returns (PostToolUse on
   * Agent and Task, `mode: dispatched`, its `subagent_type` as `agent`), and
   * the state directory is the guard's to write, not the agent's. A ledger
   * is a seeker's when a `workflow-seeker` row for this run has been
   * written since the last ledger, or since the run began; otherwise it is
   * the main agent's (`none`), which it must say ("Inspector:
   * self-reviewed"). The pack's status update after fixes is one (F-44).
   * Where the project's hooks do not record dispatches (another host, or a
   * pack from before 0.14.18 not re-initialised), the ledger is taken and
   * marked `unverified`, which the record says.
   *
   * @param string $projectRoot
   *   The repository.
   * @param \Droost\Workflow\State\RunStateStore $store
   *   The run's store.
   * @param \Droost\Workflow\State\RunState $state
   *   The open run.
   * @param string|null $digest
   *   The ledger's rows (SeekerLedger::digest()) when it claims to be
   *   independent; NULL for a self-review.
   *
   * @return string
   *   `verified`, `none` or `unverified`.
   *
   * @throws \Droost\Workflow\Seeker\SeekerError
   *   When every seeker that returned kept a ledger, and this is none of them.
   */
  private function seekerDispatch(string $projectRoot, RunStateStore $store, RunState $state, ?string $digest = NULL): string {
    if (!self::guardWired($projectRoot, 'dispatched')) {
      return 'unverified';
    }
    $floor = strtotime(self::lastLedgerAt($state));
    $rows = [];
    foreach (@file(dirname($store->path()) . '/guard-calls.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
      $row = json_decode($line, TRUE);
      if (is_array($row)) {
        $rows[] = $row;
      }
    }
    // What each agent the Agent tool started IS, by its id and its name: the
    // tool's input says its type, and a teammate's SubagentStop says only its
    // name (F-333). A stop with neither on record keeps what it says, which is
    // the type wherever the harness says the type.
    $typeOf = ['agent_id' => [], 'name' => []];
    foreach ($rows as $row) {
      if (in_array($row['tool'] ?? NULL, ['Agent', 'Task'], TRUE) && is_string($row['agent'] ?? NULL)) {
        foreach (['agent_id', 'name'] as $key) {
          if (is_string($row[$key] ?? NULL) && $row[$key] !== '') {
            $typeOf[$key][$row[$key]] = $row['agent'];
          }
        }
      }
    }
    $returned = [];
    foreach ($rows as $row) {
      if (($row['mode'] ?? NULL) !== 'dispatched'
        || ($row['run'] ?? NULL) !== $state->runId
        || !is_string($row['agent'] ?? NULL)) {
        continue;
      }
      $agent = $row['agent'];
      if (!in_array($row['tool'] ?? NULL, ['Agent', 'Task'], TRUE)) {
        $id = is_string($row['agent_id'] ?? NULL) ? $row['agent_id'] : '';
        $agent = $typeOf['agent_id'][$id] ?? $typeOf['name'][$agent] ?? $agent;
      }
      if (preg_match('/(^|:)workflow-seeker$/', $agent) !== 1) {
        continue;
      }
      $at = is_string($row['at'] ?? NULL) ? strtotime($row['at']) : FALSE;
      if ($at !== FALSE && ($floor === FALSE || $at >= $floor)) {
        $returned[] = is_string($row['ledger'] ?? NULL) ? $row['ledger'] : NULL;
      }
    }
    if ($returned === []) {
      return 'none';
    }
    // HELD TO WHAT THE SEEKER WROTE (0.14.19). Where the guard kept the
    // ledger a returning seeker wrote, an independent ledger's rows must be
    // those: a client's agent rewrote a real seeker's statuses to `resolved`
    // and filed it as independent. A return with no ledger kept (an older
    // hook, a seeker that wrote none) binds nothing.
    $kept = array_values(array_filter($returned, 'is_string'));
    if ($digest !== NULL && $kept !== [] && !in_array($digest, $kept, TRUE) && count($kept) === count($returned)) {
      throw SeekerError::notTheSeekersLedger($digest, end($kept));
    }
    return 'verified';
  }

  /**
   * When the last ledger was filed, or the run began when none was.
   *
   * @param \Droost\Workflow\State\RunState $state
   *   The open run.
   *
   * @return string
   *   An ISO-8601 time.
   */
  private static function lastLedgerAt(RunState $state): string {
    $last = $state->seekerHistory === [] ? NULL : $state->seekerHistory[array_key_last($state->seekerHistory)];
    return is_array($last) && is_string($last['reported_at'] ?? NULL) && $last['reported_at'] !== ''
      ? $last['reported_at']
      : $state->startedAt;
  }

  /**
   * The phase a declaration is stamped with.
   *
   * `requireRun()` has already refused a finished run, so in practice this is
   * always set — but the property is nullable and a declaration stamped with
   * an invented phase would be worse than one stamped with nothing. An empty
   * string reads as "the record could not say", which is a fact; `plan` would
   * be a guess wearing the costume of one.
   *
   * @param \Droost\Workflow\State\RunState $state
   *   The open run.
   *
   * @return string
   *   The phase, or ''.
   */
  private static function openPhase(RunState $state): string {
    return $state->currentPhase === NULL ? '' : $state->currentPhase->value;
  }

  /**
   * Declares a route this ticket's change serves.
   *
   * The tool-call half of the redesign: what reads a run's routes reads rows,
   * not a markdown section. `## Routes` stays in the spec for a human, and
   * nothing
   * mechanical depends on where it sits or whether the writer fenced it.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $path
   *   The route, as the site serves it. Must begin with `/`: a route is a
   *   path, and the one thing worth refusing here is a value that cannot be
   *   requested, because the alternative is a gate rendering it and failing.
   * @param string|null $reason
   *   Why the route is in scope, for the reader. Never read mechanically.
   * @param int $status
   *   What the route must answer an anonymous visitor with: 200 to render,
   *   401 or 403 for a page that must refuse one (an admin listing), or a
   *   redirect (301, 302, 303, 307, 308) for one that sends them elsewhere.
   *   Declaring a path again replaces its expectation, so a plan that named
   *   an admin page bare can correct it (F-120).
   * @param string|null $kind
   *   What the page's main content is (BuildRules::KINDS): page, collection,
   *   detail, form, settings, resource or list_section. Declared with its
   *   owner, or not at all.
   * @param string|null $owner
   *   What builds it (BuildRules::OWNERS). The composition gate fails a page
   *   whose real owner is another, whatever the rules say.
   * @param string|null $exception
   *   Why the page breaks the owner's rules, when it does. Recorded beside
   *   the break; under a rule in `block` mode it does not lift the block.
   *
   * @return array<string, mixed>
   *   The routes the run now declares.
   *
   * @throws \InvalidArgumentException
   *   When the path is not a path, or the status is neither.
   */
  public function declareRoute(string $projectRoot, string $path, ?string $reason = NULL, int $status = 200, ?string $kind = NULL, ?string $owner = NULL, ?string $exception = NULL): array {
    $path = trim($path);
    if (($kind === NULL) !== ($owner === NULL)) {
      throw new \InvalidArgumentException(
        'A page is declared with both its kind (--kind=, what its main content is) and its owner (--owner=, what builds it), or with neither',
      );
    }
    if ($kind !== NULL && !BuildRules::isKind($kind)) {
      throw new \InvalidArgumentException(sprintf('--kind=%s is not a kind (known: %s)', $kind, implode(', ', BuildRules::KINDS)));
    }
    if ($owner !== NULL && !BuildRules::isOwner($owner)) {
      throw new \InvalidArgumentException(sprintf('--owner=%s is not an owner (known: %s)', $owner, implode(', ', BuildRules::OWNERS)));
    }
    if ($exception !== NULL && $kind === NULL) {
      throw new \InvalidArgumentException('An exception (--except=) is to a rule, so it needs the page\'s --kind= and --owner=');
    }
    if ($path === '' || !str_starts_with($path, '/') || str_contains($path, '@')) {
      throw new \InvalidArgumentException(sprintf(
        'A route is a path the site serves and must begin with "/" — got "%s"',
        $path,
      ));
    }
    if (!RenderedRoutes::declarable($status)) {
      throw new \InvalidArgumentException(sprintf(
        'A route is declared to render (200), to refuse an anonymous visitor (%s), to redirect one (%s), to be absent until it is published (%s) or to take another method (%s, a POST-only route) — got %d',
        implode(' or ', RenderedRoutes::REFUSALS),
        implode(', ', RenderedRoutes::REDIRECTS),
        implode(' or ', RenderedRoutes::ABSENT),
        implode(' or ', RenderedRoutes::OTHER_METHOD),
        $status,
      ));
    }
    // Stored with its status on it, so every reader of the declaration
    // (rendered_check's two drivers, the record) sees the same route.
    $path = RenderedRoutes::withStatus($path, $status);
    $state = $this->requireRun(new RunStateStore($projectRoot));
    $store = new EvidenceStore($projectRoot);
    $store->declareRoute($state->runId, self::openPhase($state), $path, $reason, $this->now(), $kind, $owner, $exception);

    return ['run' => $state->runId, 'routes' => $store->specRoutes($state->runId)];
  }

  /**
   * The host record the guard and droost's mod keep in the state directory.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return array<string, mixed>|null
   *   The guard's `host.json`, with droost-guard's `host-mods.json` under
   *   `mods` when it exists; NULL when neither does.
   */
  private static function hostRecord(string $projectRoot): ?array {
    $directory = rtrim($projectRoot, '/') . '/' . RunStateStore::resolveStateDir($projectRoot);
    $host = json_decode((string) @file_get_contents($directory . '/host.json'), TRUE);
    $mods = json_decode((string) @file_get_contents($directory . '/host-mods.json'), TRUE);
    if (!is_array($host) && !is_array($mods)) {
      return NULL;
    }
    $record = [];
    foreach (is_array($host) ? $host : [] as $key => $value) {
      $record[(string) $key] = $value;
    }
    if (is_array($mods)) {
      $record['mods'] = $mods;
      // A mod record the guard found older than the previous session's is
      // not this session's (F-223): say so, rather than show it as the host.
      if (($record['mods_recorded'] ?? NULL) === FALSE) {
        $record['mods']['this_session'] = FALSE;
        $record['mods']['note'] = 'written in an earlier session: droost-guard did not record this one (it did not run, or its record failed)';
      }
      elseif (($record['mods_recorded'] ?? NULL) === TRUE) {
        $record['mods']['this_session'] = TRUE;
      }
    }
    return $record;
  }

  /**
   * The files the open run changed, for the panel's Files tab.
   *
   * The same files the gates judge: changed since the base commit, committed
   * or not, untracked included, less each one still as the run found it.
   * Each says how it changed (A added, D deleted, M modified) and its lines
   * added and removed, NULL where there are none to count (a binary file).
   * Newest first by modification time, deleted files last. The run's own
   * state directory is not the run's work and is left out.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return list<array{path: string, status: string, added: int|null, removed: int|null}>|null
   *   The files, or NULL when the repository cannot say (no base commit, no
   *   repository, a diff git could not read).
   */
  public function runFiles(string $projectRoot): ?array {
    $state = $this->requireRun(new RunStateStore($projectRoot));
    if ($state->baseCommit === NULL || !$this->vcs->isRepository($projectRoot)) {
      return NULL;
    }
    $changed = $state->ownChanges($this->vcs->changedFiles($projectRoot, $state->baseCommit), $projectRoot);
    if ($changed === NULL) {
      return NULL;
    }
    $added = $this->vcs instanceof AddedFilesInterface ? $this->vcs->addedFiles($projectRoot, $state->baseCommit) : NULL;
    $added = array_flip($added ?? []);
    $counts = $this->vcs instanceof LineCountsInterface ? $this->vcs->lineCounts($projectRoot, $state->baseCommit) : NULL;
    $root = rtrim($projectRoot, '/');
    $files = [];
    $modified = [];
    foreach ($changed as $path) {
      if (str_starts_with($path, RunStateStore::STATE_DIR . '/')) {
        continue;
      }
      $file = $root . '/' . $path;
      $exists = is_file($file);
      $count = $counts[$path] ?? ($exists && isset($added[$path]) ? self::linesOf($file) : NULL);
      $files[] = [
        'path' => $path,
        'status' => !$exists ? 'D' : (isset($added[$path]) ? 'A' : 'M'),
        'added' => $count['added'] ?? NULL,
        'removed' => $count['removed'] ?? NULL,
      ];
      $modified[] = $exists ? (int) @filemtime($file) : -1;
    }
    array_multisort($modified, SORT_DESC, SORT_NUMERIC, array_column($files, 'path'), SORT_ASC, SORT_STRING, $files);
    return $files;
  }

  /**
   * An untracked file's lines, all added: git has no count for it.
   *
   * @param string $file
   *   The file.
   *
   * @return array{added: int, removed: int}|null
   *   The count, or NULL for a binary file or one too large to read here.
   */
  private static function linesOf(string $file): ?array {
    $size = @filesize($file);
    if ($size === FALSE || $size > 1048576) {
      return NULL;
    }
    $text = @file_get_contents($file);
    if (!is_string($text) || str_contains($text, "\0")) {
      return NULL;
    }
    $lines = substr_count($text, "\n") + ($text !== '' && !str_ends_with($text, "\n") ? 1 : 0);
    return ['added' => $lines, 'removed' => 0];
  }

  /**
   * The open run's criteria, each with its latest proof and when.
   *
   * And `changed_after`: the files this run changed whose last modification
   * is later than the proof, so a proof older than an edit that could break
   * it can be seen without a commit history. The seeker judged that with
   * `git log -p`, and a run that commits only at the end has none (F-289).
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return list<array{ref: string, statement: string, verified_by: string|null, verified_at: string|null, phase: string, revisions: int, outcome: string|null, standing: string, standing_why: string|null, changed_after: list<string>|null}>
   *   The criteria, in the order they were declared. `changed_after` is NULL
   *   for a criterion with no proof, or when the run's diff cannot be read.
   *   `standing` is how the criterion counts (CriteriaVerification::standing():
   *   verified, manual or unverified) and `standing_why` why a proof does not.
   */
  public function criteria(string $projectRoot): array {
    $state = $this->requireRun(new RunStateStore($projectRoot));
    $changed = $state->baseCommit !== NULL && $this->vcs->isRepository($projectRoot)
      ? $this->vcs->changedFiles($projectRoot, $state->baseCommit)
      : NULL;
    $changed = $changed === NULL ? NULL : $state->ownChanges($changed, $projectRoot);
    $root = rtrim($projectRoot, '/');
    $out = [];
    $store = new EvidenceStore($projectRoot);
    $gates = $store->latestGateStates($state->runId);
    foreach ($store->specCriteria($state->runId) as $criterion) {
      $standing = CriteriaVerification::standing($criterion['verified_by'], $criterion['outcome'], $gates);
      $proved = $criterion['verified_at'] === NULL ? FALSE : strtotime($criterion['verified_at']);
      $after = NULL;
      if ($changed !== NULL && $proved !== FALSE) {
        $after = [];
        foreach ($changed as $file) {
          // The run's own record is not code that could break a criterion.
          if (str_starts_with($file, RunStateStore::STATE_DIR . '/')) {
            continue;
          }
          $modified = @filemtime($root . '/' . $file);
          if ($modified !== FALSE && $modified > $proved) {
            $after[] = $file;
          }
        }
      }
      $out[] = $criterion + [
        'standing' => $standing['standing'],
        'standing_why' => $standing['why'],
        'changed_after' => $after,
      ];
    }

    return $out;
  }

  /**
   * Declares an acceptance criterion, or restates one.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $ref
   *   The criterion's id, e.g. `AC-1`.
   * @param string $statement
   *   What must be true, in the agent's own words.
   *
   * @return array<string, mixed>
   *   The criteria the run now declares.
   *
   * @throws \InvalidArgumentException
   *   When either is empty.
   */
  public function declareCriterion(string $projectRoot, string $ref, string $statement): array {
    $ref = trim($ref);
    $statement = trim($statement);
    if ($ref === '' || $statement === '') {
      throw new \InvalidArgumentException(
        'A criterion needs a ref and a statement: declare-criterion AC-1 "the listing shows every published rink"',
      );
    }
    $state = $this->requireRun(new RunStateStore($projectRoot));
    $store = new EvidenceStore($projectRoot);
    $store->declareCriterion($state->runId, self::openPhase($state), $ref, $statement, $this->now());

    return ['run' => $state->runId, 'criteria' => $store->specCriteria($state->runId)];
  }

  /**
   * Records what proves a criterion.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $ref
   *   The criterion's id.
   * @param string $verifiedBy
   *   The test, route or command that proves it.
   * @param string $outcome
   *   What the proof came to: `proven` (the default), `partly` or `failed`.
   *   Only `proven` counts the criterion verified (F-357).
   *
   * @return array<string, mixed>
   *   The criteria the run now declares.
   *
   * @throws \Droost\Workflow\Spec\SpecError
   *   When no such criterion was declared. The only refusal on this surface,
   *   and the reason it is one: a run that can verify unstated criteria
   *   proves whatever it happened to do, which is the circularity the
   *   evidence store exists to make impossible.
   */
  public function verifyCriterion(string $projectRoot, string $ref, string $verifiedBy, string $outcome = 'proven'): array {
    $ref = trim($ref);
    $verifiedBy = trim($verifiedBy);
    if ($ref === '' || $verifiedBy === '') {
      throw new \InvalidArgumentException(
        'A verification needs a ref and what proves it: verify-criterion AC-1 "RinkListTest::testEveryPublished"',
      );
    }
    if (!in_array($outcome, self::OUTCOMES, TRUE)) {
      throw new \InvalidArgumentException(sprintf(
        'A proof\'s outcome is one of %s, not "%s": a proof that did not hold is recorded as partly or failed, and counts as unverified.',
        implode(', ', self::OUTCOMES),
        $outcome,
      ));
    }
    $state = $this->requireRun(new RunStateStore($projectRoot));
    $store = new EvidenceStore($projectRoot);
    if (!$store->verifyCriterion($state->runId, self::openPhase($state), $ref, $verifiedBy, $this->now(), $outcome)) {
      throw SpecError::criterionNotDeclared($ref, array_column($store->specCriteria($state->runId), 'ref'));
    }

    return ['run' => $state->runId, 'criteria' => $store->specCriteria($state->runId)];
  }

  /**
   * Records anything else the spec would have said in prose.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $kind
   *   One of `grounding`, `decision`, or a contributed step's own.
   * @param string $subject
   *   What the note is about.
   * @param string|null $detail
   *   The rest, for a reader.
   *
   * @return array<string, mixed>
   *   The notes the run now declares.
   *
   * @throws \InvalidArgumentException
   *   When either required part is empty.
   */
  public function declareNote(string $projectRoot, string $kind, string $subject, ?string $detail = NULL): array {
    $kind = trim($kind);
    $subject = trim($subject);
    if ($kind === '' || $subject === '') {
      throw new \InvalidArgumentException(
        'A note needs a kind and a subject: declare-note grounding "Drupal\\node\\Entity\\Node"',
      );
    }
    $state = $this->requireRun(new RunStateStore($projectRoot));
    $store = new EvidenceStore($projectRoot);
    $store->declareNote($state->runId, self::openPhase($state), $kind, $subject, $detail, $this->now());

    return ['run' => $state->runId, 'notes' => $store->specNotes($state->runId)];
  }

  /**
   * Runs one phase's gates outside any run, and keeps nothing (0.14.17).
   *
   * For a caller with no run to put them in: druplit's landing merges an
   * agent's worktree into the main site and must hold the result to the same
   * gates a run's test phase runs. The levers are frozen from the lever file
   * the way a run's begin freezes them, into a state that is never saved:
   * no run is opened, advanced or archived, nothing is written to the
   * evidence store, and no retry is spent. With no run there is no base
   * commit, so a gate scoped to the ticket reads its full set and says so,
   * unless the caller names one: the landing's pre-merge commit, so that the
   * gates read only what the merge changed. A recorded browser run is never
   * taken in place of the suite.
   *
   * @param string $projectRoot
   *   The repository.
   * @param \Droost\Workflow\Config\Phase $phase
   *   The phase whose gates run.
   * @param string|null $base
   *   A ref to read "what changed" from, as a run's base commit; NULL for none.
   * @param list<string> $skip
   *   Gates to leave out: each reads off, "left out on the command line", and
   *   never runs.
   *
   * @return array{phase: string, preset: string, base: string|null, passed: bool, gates: list<array{gate: string, status: string, outcome: string, summary: string, exit_code: int|null, duration_ms: int|null}>}
   *   Each gate's result, and whether none of them blocks.
   *
   * @throws \Droost\Workflow\State\StateError
   *   When this project's run is at its test phase, whose gates may be
   *   running now.
   * @throws \Droost\Workflow\Config\ConfigError
   *   When the lever file cannot be read.
   * @throws \InvalidArgumentException
   *   When the base names no commit in this repository.
   */
  public function gates(string $projectRoot, Phase $phase = Phase::Test, ?string $base = NULL, array $skip = []): array {
    $store = new RunStateStore($projectRoot);
    $open = $store->load();
    if ($open !== NULL && $open->currentPhase === Phase::Test) {
      throw StateError::gatesDuringRunTests($store->path(), $open->runId);
    }
    $commit = NULL;
    if ($base !== NULL) {
      $commit = $this->vcs instanceof RefResolverInterface && $this->vcs->isRepository($projectRoot)
        ? $this->vcs->resolveCommit($projectRoot, $base)
        : NULL;
      if ($commit === NULL) {
        throw new \InvalidArgumentException(sprintf(
          'gate --base=%s names no commit in this repository, so what changed since it cannot be read. Name a commit, branch or tag, or leave --base off to run every gate on its full set.',
          $base,
        ));
      }
    }
    $config = WorkflowConfig::load($projectRoot);
    $parity = $config->resolvedGates()['parity'] ?? NULL;
    $state = RunState::begin(
      'gate-' . $this->newId(),
      $this->now(),
      $config,
      $commit,
      $config->baseline ? BaselineStore::hash($projectRoot) : NULL,
      is_array($parity) && ($parity['on'] ?? FALSE) === TRUE
        ? ParityReference::digest($projectRoot, ParityReference::directory($parity['reference'] ?? NULL))
        : NULL,
      RuleFiles::hash($projectRoot, $config),
    );
    // A gate left out on the command line never runs and reads off, with the
    // reason: a run-less check drives every gate for real (the browser suite
    // against the site included), and a pre-flight may not want that.
    $executor = $skip === [] ? $this->executor : new class($this->executor, $skip) implements GateExecutorInterface {

      /**
       * Wraps the executor.
       *
       * @param \Droost\Workflow\Gate\GateExecutorInterface $inner
       *   The executor that runs every gate not left out.
       * @param list<string> $skip
       *   The gates left out.
       */
      public function __construct(
        private readonly GateExecutorInterface $inner,
        private readonly array $skip,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function execute(GateSettings $gate, string $projectRoot): GateResult {
        return in_array($gate->name, $this->skip, TRUE)
          ? GateResult::off($gate->name, 'left out on the command line (gate --skip), not run')
          : $this->inner->execute($gate, $projectRoot);
      }

    };
    $report = (new GateRunner($executor, $this->vcs))
      ->run($state, $phase, $projectRoot, NULL, NULL, FALSE);

    $gates = [];
    $passed = TRUE;
    foreach ($report->results as $result) {
      $blocks = $result->status->blocksAdvance();
      $passed = $passed && !$blocks;
      $gates[] = [
        'gate' => $result->gate,
        'status' => $result->status->value,
        'outcome' => match (TRUE) {
          $blocks => 'fail',
          $result->status->isPass() => 'pass',
          $result->status === GateStatus::Reported => 'reported',
          default => 'skipped',
        },
        // A pass that examined nothing, named as the run record names it
        // (F-326), so the check's JSON does not read it as measured (F-341).
        'labelled' => $result->labelledPass,
        'summary' => $result->summary,
        'exit_code' => $result->exitCode,
        'duration_ms' => $result->durationMs,
      ];
    }

    return [
      'phase' => $phase->value,
      'preset' => $state->preset,
      'base' => $commit,
      'passed' => $passed,
      'gates' => $gates,
    ];
  }

  /**
   * Whether each changed file of custom code belongs to a completed run.
   *
   * The question asked after the fact, of the repository and the records:
   * see RunCoverage. Nothing is written.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $since
   *   The commit the changes are counted from: a hash, a branch, a tag.
   *
   * @return array{since: array{ref: string, commit: string}, result: string, files: int, covered: list<array{file: string, run: string, by: string}>, in_progress: list<array{file: string, run: string, by: string}>, uncovered: list<array{file: string, change: string, named_by: list<array{run: string, state: string}>}>, runs: array{completed: int, open: int, other: int}}
   *   The audit: `result` is `covered`, `in_progress` when a change is only
   *   an open run's, or `uncovered`.
   *
   * @throws \InvalidArgumentException
   *   When the project is not a git repository, the commit is not one here
   *   or is not behind HEAD, or the repository cannot say what changed.
   */
  public function audit(string $projectRoot, string $since): array {
    $vcs = $this->vcs;
    if (!$vcs instanceof FileHistoryInterface || !$vcs instanceof RefResolverInterface || !$vcs instanceof AncestryInterface
      || !$vcs->isRepository($projectRoot)) {
      throw new \InvalidArgumentException('audit reads what changed from git, and this project is not a git repository it can read.');
    }
    $commit = $vcs->resolveCommit($projectRoot, $since);
    if ($commit === NULL) {
      throw new \InvalidArgumentException(sprintf('audit --since=%s: that is not a commit in this repository.', $since));
    }
    if ($vcs->descends($projectRoot, $commit) === FALSE) {
      throw new \InvalidArgumentException(sprintf(
        'audit --since=%s: that commit is not behind HEAD, so "changed since" has no one answer. '
        . 'Name where this branch left it: --since=$(git merge-base %s HEAD).',
        $since,
        $since,
      ));
    }
    $coverage = new RunCoverage($vcs, WorkflowConfig::load($projectRoot)->customCode, $this->now());
    $audit = $coverage->since($projectRoot, $commit);
    if ($audit === NULL) {
      throw new \InvalidArgumentException('audit could not read what changed from git (a diff, a status or a log failed).');
    }
    $result = $audit['uncovered'] !== [] ? 'uncovered' : ($audit['in_progress'] !== [] ? 'in_progress' : 'covered');

    return ['since' => ['ref' => $since, 'commit' => $commit], 'result' => $result] + $audit;
  }

  /**
   * Runs the ticket's browser specs now, and records the run (0.11).
   *
   * The Playwright CLI run an agent makes at test, made by droost instead, so
   * it is a measurement rather than an account of one: the playwright gate,
   * with the run's own frozen levers and ticket scope, down the same path the
   * phase takes. The result is kept as a `recorded_run` row against the
   * fingerprint of the tree it ran on. A level whose gate takes
   * `reuse: recorded` (low) then takes that row at the test phase instead of
   * running the suite a second time, while the tree is unchanged.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return array{run: string, result: array<string, mixed>, recorded: bool, reusable: bool}
   *   The gate's result, and whether a phase may take it.
   *
   * @throws \Droost\Workflow\State\StateError
   *   When there is no run.
   * @throws \InvalidArgumentException
   *   When the run is not at test, or runs no browser gate there.
   */
  public function recordSpecs(string $projectRoot): array {
    $state = $this->requireRun(new RunStateStore($projectRoot));
    if ($state->currentPhase !== Phase::Test) {
      throw new \InvalidArgumentException(sprintf(
        'specs records a browser run for the test phase, and this run is at %s. Its specs run at test.',
        $state->currentPhase->value ?? 'its end',
      ));
    }
    $runner = new GateRunner($this->executor, $this->vcs);
    $result = $runner->run($state, Phase::Test, $projectRoot, NULL, ['playwright'], FALSE)->results[0] ?? NULL;
    if ($result === NULL || $result->status === GateStatus::Off) {
      throw new \InvalidArgumentException(
        'This run\'s test phase runs no playwright gate, so there is no browser run to record.',
      );
    }
    // After the run, so whatever the suite itself wrote is part of the tree it
    // is held to.
    $changed = $this->vcs->isRepository($projectRoot) && $state->baseCommit !== NULL
      ? $state->ownChanges($this->vcs->changedFiles($projectRoot, $state->baseCommit), $projectRoot)
      : NULL;
    $subject = RunSubject::of($projectRoot, $changed, RunSubject::TEST);
    $passed = $result->status === GateStatus::Passed;
    $measuredFailure = $result->status === GateStatus::Failed;
    // A tool that could not run is kept with no fingerprint, so it is never
    // taken for a measurement.
    $reusable = $subject !== NULL && ($passed || $measuredFailure);
    $store = new EvidenceStore($projectRoot);
    $store->record($state->runId, Phase::Test->value, new CheckRecord(
      'recorded_run',
      $result->gate,
      $passed ? CheckState::Satisfied : CheckState::Recorded,
      Fault::None,
      $result->summary,
      NULL,
      $reusable ? $subject : NULL,
      $result->exitCode,
      $result->invocation,
      NULL,
      $result->durationMs,
      $result->findings,
      $result->stdout,
      $result->stderr,
      '',
      $passed ? !$result->labelledPass : NULL,
    ), $this->now());

    return [
      'run' => $state->runId,
      'result' => $result->toArray(),
      'recorded' => TRUE,
      'reusable' => $reusable && ($state->resolvedGates['playwright']['reuse'] ?? 'never') === 'recorded',
    ];
  }

  /**
   * Records the browser capability the running agent declared.
   *
   * Session-scoped truth only the agent can know: no file on disk says
   * whether the session driving this run has a browser tool. Declared once
   * at run start so the test phase and the final report can say which
   * verification tier actually ran.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $browser
   *   One of: playwright-mcp, native, none.
   *
   * @return \Droost\Workflow\State\RunState
   *   The run, already persisted.
   *
   * @throws \InvalidArgumentException
   *   When the word is outside the vocabulary.
   * @throws \Droost\Workflow\State\StateError
   *   When there is no run to record against.
   */
  public function declareBrowser(
    string $projectRoot,
    string $browser,
  ): RunState {
    if (!in_array($browser, ['playwright-mcp', 'native', 'none'], TRUE)) {
      throw new \InvalidArgumentException(sprintf(
        'browser must be playwright-mcp, native or none — got "%s"',
        $browser,
      ));
    }
    $store = new RunStateStore($projectRoot);
    $declared = $this->requireRun($store)->withBrowser($browser);
    $store->save($declared);
    return $declared;
  }

  /**
   * Records what this phase intends to change, and what will cover it.
   *
   * Nothing asked for this before. The plan never named a path; the
   * `Verified By` column names a test and
   * is filled at the TEST phase, after the fact. The only statement of scope
   * was a sentence of prose in the code brief that nothing checked.
   *
   * A declaration is not a promise the agent grades itself against: the code
   * phase audits it against the diff. Files touched but never declared block;
   * files declared and not touched are recorded and do not, because plans
   * shrink for good reasons and a run that wedged over one would teach the
   * agent to pad its declarations.
   *
   * @param string $projectRoot
   *   The repository root.
   * @param list<string> $files
   *   Paths this phase will change. A directory covers what is under it.
   * @param list<string> $tests
   *   Tests that will cover the work — classes, methods or paths.
   * @param string|null $type
   *   What KIND of work this is — see WorkType. Distinct from the effort dial:
   *   preset says how hard to try, this says what is being built, and the two
   *   are orthogonal. Never a waiver; it is audited against the diff.
   * @param string|null $workItem
   *   The ticket or request this run answers, when the site's process wants
   *   one. Sites that contribute the `work_item_declared` check require it;
   *   everywhere else it is simply unrecorded.
   *
   * @return array{files: list<string>, tests: list<string>, type: string|null}
   *   What was recorded.
   *
   * @throws \InvalidArgumentException
   *   When nothing was declared, or there is no run to declare against.
   */
  public function declareChanges(string $projectRoot, array $files, array $tests, ?string $type = NULL, ?string $workItem = NULL): array {
    $files = self::cleanList($files);
    $tests = self::cleanList($tests);
    $workType = NULL;
    if ($type !== NULL && $type !== '') {
      $workType = WorkType::parse($type);
      if ($workType === NULL) {
        throw new \InvalidArgumentException(sprintf(
          'Unknown work type "%s". Use one of: %s.',
          $type,
          implode(', ', WorkType::names()),
        ));
      }
    }
    if ($files === [] && $tests === [] && $workType === NULL) {
      throw new \InvalidArgumentException(
        'declare-changes needs at least one file or test. An empty declaration '
        . 'is not a small scope, it is no scope — and the code phase audits '
        . 'the diff against what was declared.'
        . ($workItem !== NULL && trim($workItem) !== ''
          ? sprintf(' A ticket is declared with the files it covers: declare-changes --work-item=%s --files=<paths> (and --tests=, --type=).', trim($workItem))
          : '')
      );
    }
    $runs = new RunStateStore($projectRoot);
    $state = $this->requireRun($runs);
    $currentPhase = $state->currentPhase;
    $phase = $currentPhase === NULL ? 'plan' : $currentPhase->value;
    $store = new EvidenceStore($projectRoot);
    $now = $this->now();
    if ($workType !== NULL) {
      $store->upsertRun($state->runId, [
        'work_type' => $workType->value,
        'work_type_declared_at' => $now,
      ]);
    }
    // A re-declaration REPLACES. Appending meant an agent correcting a mistake
    // inherited both the old promise and the new one, and with no `undeclare`
    // verb a declaration it could not satisfy left no move but abandoning the
    // run. Only the kinds actually passed are touched, so `--tests=` alone does
    // not silently wipe the file declaration. Replaced, not erased: the
    // superseded rows stay, so the audit can still name the paths the first
    // declaration never predicted (see supersedeDeclarations()).
    // `work_item` is the third kind because a check shipped that READS it and
    // nothing anywhere could write it. Any site adding the documented
    // `work_item:` block got a blocking check with fault `agent`, whose own
    // guidance says "There is no waiver for it" — so every run failed at plan,
    // permanently, told to declare a ticket by a tool with no way to declare
    // one. That is the SpecFreeze deadlock's exact shape, which
    // `DeclarationAudit` names in a comment fifty lines from the bug.
    $kinds = ['file' => $files, 'test' => $tests];
    if ($workItem !== NULL && trim($workItem) !== '') {
      $kinds['work_item'] = [trim($workItem)];
    }
    foreach ($kinds as $kind => $values) {
      self::recordDeclaration($store, $state->runId, $phase, $kind, $values, $now);
    }
    // Declared files are this run's work, even ones it found already
    // changed: the gates judge them (F-373).
    $claimed = array_values(array_intersect($files, $state->preexistingPaths()));
    if ($claimed !== []) {
      $state = $state->withClaimed($claimed);
      $runs->save($state);
    }
    // The run record names the ticket too. It held only `run --ticket`'s
    // binding, so a run whose check said "tied to" its ticket carried
    // `work_item: null` in run.json (F-295). A ticket bound at begin is the
    // source's and stays; a declared one is only a name, never moved.
    if (isset($kinds['work_item']) && ($state->workItem === NULL || ($state->workItem['source'] ?? NULL) === self::DECLARED_SOURCE)) {
      $runs->save($state->withWorkItem([
        'id' => $kinds['work_item'][0],
        'source' => self::DECLARED_SOURCE,
        'number' => NULL,
        'title' => NULL,
        'status' => NULL,
        'type' => NULL,
        'path' => NULL,
      ]));
    }

    return [
      'files' => $files,
      'tests' => $tests,
      'type' => $workType?->value,
      'work_item' => $workItem !== NULL && trim($workItem) !== '' ? trim($workItem) : NULL,
    ];
  }

  /**
   * Records one kind of declaration, replacing that kind's earlier list.
   *
   * The one write `declare-changes` makes per kind, and the one binding a
   * ticket at `run --ticket` makes for `work_item`, so the contributed
   * `work_item_declared` check reads a bound ticket exactly as it reads a
   * declared one.
   *
   * @param \Droost\Workflow\Evidence\EvidenceStore $store
   *   The evidence store.
   * @param string $runId
   *   The run.
   * @param string $phase
   *   The phase declaring it.
   * @param string $kind
   *   One of `file`, `test` or `work_item`.
   * @param list<string> $values
   *   What is declared; nothing is written when empty.
   * @param string $now
   *   The timestamp.
   */
  private static function recordDeclaration(EvidenceStore $store, string $runId, string $phase, string $kind, array $values, string $now): void {
    if ($values === []) {
      return;
    }
    $revision = $store->supersedeDeclarations($runId, $kind, $now);
    foreach ($values as $value) {
      $store->declare($runId, $phase, $kind, $value, $now, $revision);
    }
  }

  /**
   * Binds a just-begun run to its ticket: declared, and moved to in_progress.
   *
   * The run is already saved with the ticket recorded. A move the source
   * refuses is recorded as a note and never stops the run: the binding is
   * the record, the ticket's state a courtesy to whoever watches the queue.
   *
   * @param string $projectRoot
   *   The repository.
   * @param \Droost\Workflow\State\RunStateStore $store
   *   The run's store.
   * @param \Droost\Workflow\State\RunState $state
   *   The run, saved, bound.
   * @param \Droost\Workflow\WorkItem\WorkItem $item
   *   The ticket.
   *
   * @return \Droost\Workflow\State\RunState
   *   The run, its binding brought up to the ticket's new state.
   */
  private function bindTicket(string $projectRoot, RunStateStore $store, RunState $state, WorkItem $item): RunState {
    $evidence = new EvidenceStore($projectRoot);
    $phase = $state->currentPhase === NULL ? 'plan' : $state->currentPhase->value;
    self::recordDeclaration($evidence, $state->runId, $phase, 'work_item', [$item->id], $this->now());

    return $this->moveTicket($projectRoot, $store, $state, 'in_progress', sprintf('run %s started', $state->runId));
  }

  /**
   * Moves a completed run's ticket to review, never to done.
   *
   * `done` is a human's move: the engine says the work is ready to be looked
   * at, and only that.
   *
   * @param string $projectRoot
   *   The repository.
   * @param \Droost\Workflow\State\RunStateStore $store
   *   The run's store.
   * @param \Droost\Workflow\State\RunState $state
   *   The run, completed and saved.
   *
   * @return \Droost\Workflow\State\RunState
   *   The run, its binding brought up to date when it has one.
   */
  private function ticketToReview(string $projectRoot, RunStateStore $store, RunState $state): RunState {
    if ($state->workItem === NULL) {
      return $state;
    }

    return $this->moveTicket($projectRoot, $store, $state, 'review', sprintf('run %s completed', $state->runId));
  }

  /**
   * Moves the run's ticket, recording a refusal rather than raising it.
   *
   * @param string $projectRoot
   *   The repository.
   * @param \Droost\Workflow\State\RunStateStore $store
   *   The run's store.
   * @param \Droost\Workflow\State\RunState $state
   *   The run.
   * @param string $to
   *   Either `in_progress` or `review`.
   * @param string $reason
   *   Why, for the source.
   *
   * @return \Droost\Workflow\State\RunState
   *   The run, saved again with the ticket's new state when it moved.
   */
  private function moveTicket(string $projectRoot, RunStateStore $store, RunState $state, string $to, string $reason): RunState {
    $id = $state->workItem['id'] ?? NULL;
    if (!is_string($id) || $this->workItems === NULL || ($state->workItem['source'] ?? NULL) === self::DECLARED_SOURCE) {
      return $state;
    }
    try {
      $moved = $this->workItems->transition($id, $to, $reason);
    }
    catch (\Throwable $e) {
      (new EvidenceStore($projectRoot))->declareNote(
        $state->runId,
        $state->currentPhase === NULL ? 'complete' : $state->currentPhase->value,
        'work_item',
        $id,
        sprintf('the ticket could not be moved to %s: %s', $to, $e->getMessage()),
        $this->now(),
      );
      return $state;
    }
    $state = $state->withWorkItem($moved->binding());
    $store->save($state);

    return $state;
  }

  /**
   * A comma-or-repeat argument list, trimmed and deduplicated.
   *
   * @param list<string> $values
   *   The raw values.
   *
   * @return list<string>
   *   The cleaned values.
   */
  private static function cleanList(array $values): array {
    $flat = [];
    foreach ($values as $value) {
      foreach (explode(',', $value) as $part) {
        $part = trim($part);
        if ($part !== '') {
          $flat[] = $part;
        }
      }
    }

    return array_values(array_unique($flat));
  }

  /**
   * Records the host task surface the running agent can drive.
   *
   * Same shape and same reason as declareBrowser(): whether this session can
   * show a human where the run is — one task per phase, updated as it moves
   * — is session-scoped truth only the agent can see, so the agent declares
   * it and the run records it. A report that claimed phase visibility the
   * host never had would be worse than one that says none.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $tasks
   *   The surface: claude-code, codex, other, or none.
   *
   * @return \Droost\Workflow\State\RunState
   *   The run, with the declaration recorded.
   *
   * @throws \InvalidArgumentException
   *   When the word is outside its vocabulary.
   */
  public function declareTasks(
    string $projectRoot,
    string $tasks,
  ): RunState {
    if (!in_array($tasks, RunState::TASK_SURFACES, TRUE)) {
      throw new \InvalidArgumentException(sprintf(
        'tasks must be one of %s — got "%s"',
        implode(', ', RunState::TASK_SURFACES),
        $tasks,
      ));
    }
    $store = new RunStateStore($projectRoot);
    $declared = $this->requireRun($store)->withTasks($tasks);
    $store->save($declared);
    return $declared;
  }

  /**
   * The evaluation for a run, generated from the record rather than about it.
   *
   * Filling one of these by hand took six files and several hours, and the
   * hand-filled version is a person's reading of a record they could not query.
   * Every section here that can be derived IS derived; the ones that need a
   * human's judgement say so rather than guessing.
   *
   * The `still green?` column is why `SubjectHasher` exists. A verdict stored
   * alone is a sticker; stored beside a fingerprint of what it examined, it
   * expires by itself when the files move. Recomputing the fingerprints here is
   * what makes that mechanism real rather than merely present — it was built,
   * tested, and called by nothing.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string|null $runId
   *   The run, or NULL for the run recorded in this project's state.
   * @param string|null $writeTo
   *   A project-relative path to write to, or NULL to only return the markdown.
   * @param bool $full
   *   Whether every transcript is shown whole, up to what the store keeps.
   *
   * @return array{markdown: string, run_id: string, written_to: string|null}
   *   The document, the run it describes, and where it was written.
   *
   * @throws \Droost\Workflow\State\StateError
   *   When no run id is given and none can be resolved from the project.
   */
  public function evidence(string $projectRoot, ?string $runId = NULL, ?string $writeTo = NULL, bool $full = FALSE): array {
    if ($runId === NULL || trim($runId) === '') {
      $store = new RunStateStore($projectRoot);
      $state = $store->load();
      // A completed run is archived the moment it completes, so with none
      // open the newest archived run is the one asked about.
      $runId = $state->runId ?? $store->lastArchived()?->runId;
      if ($runId === NULL) {
        throw StateError::noRun($store->label());
      }
    }

    // --full: every stored transcript whole, up to the 16 KB the store keeps
    // (GateResult::OUTPUT_CAP). A client's report-mode gate listed fourteen
    // advisories, and the 2,000-character cut left half unreachable from any
    // surface a run may use (0.14.18).
    $markdown = (new EvaluationReport(new EvidenceStore($projectRoot), $full))
      ->render($runId, $this->currentSubjects($projectRoot));

    $written = NULL;
    if ($writeTo !== NULL) {
      // Named from the RESOLVED run id, never from the argument: `--write`
      // without `--run=` used to land on `droost/evidence/run.md` for every
      // round, so each run silently overwrote the last one's artefact — and the
      // artefact is the committed one, the whole point of keeping the SQLite
      // file out of git.
      $writeTo = trim($writeTo) === ''
        ? 'droost/evidence/' . $runId . '.md'
        : trim($writeTo);
      // AN ABSOLUTE PATH IS ABSOLUTE. `ltrim($writeTo, '/')` turned
      // `--write=/tmp/round.md` into `<root>/tmp/round.md` — a file created
      // somewhere nobody asked for, while the result reported the path that
      // had been passed, so the report was not merely wrong about the
      // location, it named a file that did not exist.
      $target = str_starts_with($writeTo, '/')
        ? $writeTo
        : rtrim($projectRoot, '/') . '/' . $writeTo;
      $directory = dirname($target);
      if (!is_dir($directory) && !@mkdir($directory, 0775, TRUE) && !is_dir($directory)) {
        throw StateError::unwritable($target, 'the directory to hold it could not be created');
      }
      if (@file_put_contents($target, $markdown) === FALSE) {
        throw StateError::unwritable($target, 'the file could not be written');
      }
      // WHERE IT WENT, not what was asked for.
      $written = $target;
    }

    return ['markdown' => $markdown, 'run_id' => $runId, 'written_to' => $written];
  }

  /**
   * A fingerprint of what each gate WOULD examine, as the tree stands now.
   *
   * Compared against the fingerprint stored beside each green, this is what
   * turns "the record says phpstan passed" into "phpstan passed, about the code
   * as it stands right now". A gate whose paths lever resolves to nothing has
   * no fingerprint and gets none here — NULL is a real answer and is not the
   * same as "unchanged".
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return array<string, string|null>
   *   Gate name to current fingerprint. A gate with no `paths` lever is absent;
   *   a gate whose paths now resolve to nothing maps to NULL, which is not the
   *   same answer and must not render as the same one.
   */
  private function currentSubjects(string $projectRoot): array {
    $state = (new RunStateStore($projectRoot))->load();
    if ($state === NULL) {
      return [];
    }
    $subjects = [];
    foreach ($state->resolvedGates as $gate => $levers) {
      if (!is_string($gate) || !is_array($levers)) {
        continue;
      }
      $paths = SubjectHasher::fromLever($levers['paths'] ?? NULL);
      if ($paths === []) {
        // No `paths` lever at all: this gate has no subject to fingerprint and
        // never had one. ABSENT from the map, which reads as unknown.
        continue;
      }
      // Present, possibly NULL. NULL means the gate HAS a path set and it now
      // resolves to nothing — the subject was deleted. That is the loudest
      // possible expiry, and it used to read `unknown` under a note blaming
      // levers that carry no paths, which was the opposite of what happened.
      $subjects[$gate] = SubjectHasher::hash($projectRoot, $paths);
    }

    return $subjects;
  }

  /**
   * Waives ONE gate for the rest of this run, on the operator's authority.
   *
   * The scoped alternative to dropping the whole wall: two live rounds
   * reached for the bypass believing it cleared a gate, and
   * it arms ungoverned edits instead — the wrong hammer. A waiver is
   * per-gate, run-scoped (it dies with the run record), always carries its
   * reason, renders as its own status (never a pass), and enters ONLY
   * through the CLI — there is deliberately no MCP surface for it, so an
   * agent can never waive its own gates.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $gate
   *   The gate to waive.
   * @param string $reason
   *   The operator's reason, non-empty.
   *
   * @return \Droost\Workflow\State\RunState
   *   The run, with the waiver recorded and persisted.
   *
   * @throws \InvalidArgumentException
   *   When the gate is unknown, is one of the mandatory trio on a run whose
   *   preset is not custom, or the reason is empty.
   * @throws \Droost\Workflow\State\StateError
   *   When there is no run to waive against.
   */
  public function waiveGate(
    string $projectRoot,
    string $gate,
    string $reason,
  ): RunState {
    if (trim($reason) === '') {
      throw new \InvalidArgumentException(
        'a gate waiver requires a reason — an unexplained waiver is indistinguishable from tampering',
      );
    }
    $store = new RunStateStore($projectRoot);
    $run = $this->requireRun($store);
    // A PROJECT'S OWN GATE IS WAIVED LIKE A BUILT-IN ONE (F-372). An adopter's
    // run could not waive custom:gitleaks over a finding that predated the
    // ticket: only the built-in names were accepted. A custom:<id> is
    // accepted when this run resolved it, so a typo is still refused.
    $custom = array_values(array_filter(
      array_map('strval', array_keys($run->resolvedGates)),
      static fn (string $name): bool => GateSettings::isCustom($name),
    ));
    if (!in_array($gate, GateSettings::KNOWN_GATES, TRUE) && !in_array($gate, $custom, TRUE)) {
      throw new \InvalidArgumentException(sprintf(
        'unknown gate "%s" (known: %s)',
        $gate,
        implode(', ', [...GateSettings::KNOWN_GATES, ...$custom]),
      ));
    }
    // The trio takes a waiver only on a run that froze `preset: custom`, the
    // level whose file owns every lever (owner, 2026-10-12). Everywhere else
    // its failures are fixed at the source, or the level is changed.
    if (in_array($gate, GateSettings::MANDATORY, TRUE) && $run->preset !== 'custom') {
      throw new \InvalidArgumentException(sprintf(
        'the mandatory trio carries no waiver at preset %s — "%s" failures are fixed at the source, or the operator sets preset: custom, where the lever file owns every gate',
        $run->preset,
        $gate,
      ));
    }
    $waived = $run->withGateWaiver($gate, trim($reason), $this->now());
    $store->save($waived);
    return $waived;
  }

  /**
   * Freezes the spec's contract sections into the evidence store.
   *
   * Called when the plan phase passes, and only then. The text is kept whole
   * beside the fingerprint so a later refusal can say WHICH section moved
   * rather than only that the digest differs — an accusation nobody can check
   * is not much better than no check.
   *
   * Never fails the run. A store that cannot be written costs the run its
   * tamper-detection, which is worth saying out loud and is not worth throwing
   * away a passed phase for.
   *
   * @param string $projectRoot
   *   The repository root.
   * @param string $spec
   *   The spec, project-relative.
   * @param string $runId
   *   The run.
   * @param string $now
   *   The current time, ISO-8601.
   */
  private function freezeSpec(string $projectRoot, string $spec, string $runId, string $now): void {
    $text = @file_get_contents(rtrim($projectRoot, '/') . '/' . $spec);
    if ($text === FALSE) {
      return;
    }
    try {
      (new EvidenceStore($projectRoot))->upsertRun($runId, [
        'spec_path' => $spec,
        'spec_text' => $text,
        'spec_hash' => SpecFreeze::fingerprint($text),
        'spec_frozen_at' => $now,
      ]);
    }
    catch (\Throwable $e) {
      // Deliberately swallowed: see the docblock.
    }
  }

  /**
   * Holds the code phase to the scope its plan declared.
   *
   * Silent unless something was declared: a run that never used
   * `declare-changes` is not retroactively in breach, and the verb is new.
   *
   * @param \Droost\Workflow\Mode\RunOutcome $outcome
   *   What the phase produced.
   * @param \Droost\Workflow\Config\Phase $phase
   *   The phase that just ran.
   * @param string $projectRoot
   *   The repository root.
   *
   * @return \Droost\Workflow\Mode\RunOutcome
   *   The outcome, downgraded to Failed when the audit blocks.
   */
  private function auditDeclarations(RunOutcome $outcome, Phase $phase, string $projectRoot): RunOutcome {
    // Code AND test, because scope and coverage are different promises asked at
    // different moments. Auditing coverage at code made it unanswerable: no
    // test-shaped gate runs there, so every promised test read as never run and
    // the phase could never pass — while the plan brief instructed the very
    // declaration that caused it.
    // InspectionDue as well as Advanced, because SCOPE COMES BEFORE
    // JUDGEMENT. The seeker checkpoint sits inside the engine and stops the
    // phase short of Advanced, so the audit — which only ran on Advanced —
    // happened AFTER the seeker had already reviewed. An agent that touched
    // files it never declared got a human-grade review of a diff nobody had
    // checked the shape of, and the seeker's clean verdict was recorded about
    // it. Then the scope block fired, and the run carried a "clean" inspection
    // of work that was out of bounds.
    //
    // Asking the cheap machine question first is also the kind thing to do: a
    // scope block costs one `declare-changes`, and a seeker round costs a
    // review.
    // Complete too, and on Completed as well as Advanced: the final phase
    // passes as Completed, and scope is asked wherever the diff can still grow
    // (see DeclarationAudit::checks()). This runs before advanceIfDue() writes
    // the terminal state, so a block holds the phase open.
    if (!in_array($phase, [Phase::Code, Phase::Test, Phase::Complete], TRUE)
      || !in_array($outcome->outcome, [Outcome::Advanced, Outcome::InspectionDue, Outcome::Completed, Outcome::Deferred], TRUE)) {
      return $outcome;
    }

    if (!$this->auditDeclarationsFor($outcome->state, $phase, $projectRoot)) {
      return $outcome;
    }

    // A declaration block costs nothing to retry, which is right — the agent is
    // meant to go away, change something real and come back, and a legitimate
    // correction cycle can be long. But nothing was counting, so a phase could
    // be re-entered forever at zero price, and the blocks come from the agent
    // itself: it will keep trying. Past the ceiling the engine stops and ASKS,
    // because it can see the count and nothing else, while the person watching
    // can tell a slow run from a stuck one at a glance.
    $stuck = $this->engine($projectRoot)->stuckOutcome(
      $outcome->state,
      $phase,
      $projectRoot,
      $outcome->report,
      $this->now(),
    );

    // BLOCKED, not failed. A declaration block spends nothing — `attempts` is
    // empty and `exhausted` is false — and one `declare-changes` clears it. It
    // reported `failed`, which the README answers with `reset`, so an agent
    // reading its own envelope destroyed a run it could have saved.
    return $stuck ?? new RunOutcome(
      Outcome::Blocked,
      $outcome->state,
      $outcome->report,
      NULL,
      self::blockingRows($outcome->state, $phase, $projectRoot),
    );
  }

  /**
   * The one row a freshly opened run shows while its spec is unwritten.
   *
   * Synthetic rather than read from the store: no check has run, nothing has
   * failed, and there is nothing to record except that the run is open and
   * waiting. The shape matches blockingRows() so every surface prints it the
   * same way.
   *
   * @param \Droost\Workflow\State\RunStateStore $store
   *   The run's store, for the directory the spec belongs in.
   *
   * @return array<string, string>
   *   The row.
   */
  private static function awaitingSpecRow(RunStateStore $store): array {
    $dir = $store->directoryLabel();

    return [
      'check' => 'spec',
      'fault' => Fault::None->value,
      'why' => 'the run is open and its plan phase is waiting for a spec. Ground '
      . 'now — every knowledge-tool call from here belongs to this run — then '
      . 'write the document.',
      'remedy' => sprintf(
        'Write %s/spec-<slug>.md (tmp-spec-<slug>.md at medium/low) with its '
        . '`## Grounding`, `## Acceptance criteria` and `## Routes` sections, then '
        . '`run --spec=<that path>` to gate the plan phase against it.',
        rtrim($dir, '/'),
      ),
      'guidance' => '',
    ];
  }

  /**
   * Why a phase died, and what to do now, for a terminal envelope.
   *
   * The gates that spent the budget, each with what it found — read from the
   * store, which still holds the last real verdict — plus one row naming the
   * two commands that exist here. An agent driving from the envelope
   * otherwise has the word `failed` and nothing else.
   *
   * @param \Droost\Workflow\State\RunState $state
   *   The run.
   * @param \Droost\Workflow\Config\Phase $phase
   *   The phase that died.
   * @param string $projectRoot
   *   The repository.
   *
   * @return list<array{check: string, fault: string, why: string, remedy: string, guidance: string}>
   *   The rows.
   */
  private static function terminalRows(RunState $state, Phase $phase, string $projectRoot): array {
    $rows = [];
    try {
      foreach ((new EvidenceStore($projectRoot))->checklist($state->runId, $phase->value) as $row) {
        $state_ = CheckState::tryFrom(is_string($row['state'] ?? NULL) ? $row['state'] : '');
        if ($state_ !== CheckState::Blocked) {
          continue;
        }
        $fault = is_string($row['fault'] ?? NULL) ? $row['fault'] : '';
        $rows[] = [
          'check' => is_string($row['name'] ?? NULL) ? $row['name'] : '',
          'fault' => $fault,
          'why' => is_string($row['summary'] ?? NULL) ? $row['summary'] : '',
          'remedy' => is_string($row['remedy'] ?? NULL) ? $row['remedy'] : '',
          'guidance' => (Fault::tryFrom($fault) ?? Fault::None)->guidance(),
        ];
      }
    }
    catch (\Throwable) {
      // A record that cannot be read is not a reason to say nothing at all —
      // the row below still names the way out.
    }
    $rows[] = [
      'check' => 'run',
      'fault' => Fault::None->value,
      'why' => sprintf('the %s phase spent its retry budget; this run is over', $phase->value),
      // THE VERB IS NAMED, AND SO IS THE SURFACE IT LIVES ON. This said "the
      // OPERATOR can waive them" beside a gate whose own guidance said "there
      // is no waiver" — one envelope, two answers — and a reviewer then ran
      // `droost-workflow gate-waive phpstan` and got `unknown command`. The
      // waiver exists, on the drush surface; the standalone binary has none,
      // and a remedy that offers one there is a remedy nobody can follow.
      // BOTH SURFACES HAVE THE WAIVER NOW (F-163). This said the standalone
      // binary had none, and `droost-workflow gate-waive` has been one of its
      // verbs since; an operator on a project with no Drupal was told the only
      // exit was `reset`.
      'remedy' => 'Read the full report with `droost workflow:status` or '
      . '`droost workflow:evidence`, then clear the run with '
      . '`droost workflow:reset` and begin the next one. If every gate that '
      . 'killed the phase has been answered for, the OPERATOR can waive them '
      . 'from a terminal, with `droost workflow:gate-waive <gate> "<reason>"`, '
      . 'and the phase reopens. It refuses without a terminal, so an agent cannot '
      . 'grant one, and the mandatory trio takes one only at preset custom.',
      'guidance' => '',
    ];

    return $rows;
  }

  /**
   * The gates this run's level turned off, from the levers frozen at begin.
   *
   * Read from the run's own frozen levers rather than re-resolving, for the
   * reason the levers are frozen at all: a run is held to the configuration it
   * started under, and an operator editing the dial mid-run must not change
   * what a half-finished run is being judged against.
   *
   * @param \Droost\Workflow\State\RunState $state
   *   The run.
   *
   * @return list<string>
   *   Gate names that are off.
   */
  private static function gatesOff(RunState $state): array {
    $off = [];
    foreach ($state->resolvedGates as $gate => $levers) {
      if (is_string($gate) && is_array($levers) && ($levers['on'] ?? TRUE) === FALSE) {
        $off[] = $gate;
      }
    }

    return $off;
  }

  /**
   * Records that the declaration audit could not run, and why.
   *
   * Best-effort by necessity: the usual reason the audit failed is that the
   * store is unreachable, so writing this row may fail for the same reason. A
   * row that cannot be written still leaves the phase stopped, which is the
   * part that matters.
   *
   * @param \Droost\Workflow\State\RunState $state
   *   The run.
   * @param \Droost\Workflow\Config\Phase $phase
   *   The phase.
   * @param string $projectRoot
   *   The repository.
   * @param \Throwable $error
   *   What stopped the audit.
   */
  private function recordAuditFailure(
    RunState $state,
    Phase $phase,
    string $projectRoot,
    \Throwable $error,
  ): void {
    try {
      (new EvidenceStore($projectRoot))->record(
        $state->runId,
        $phase->value,
        new CheckRecord(
          'declaration',
          'declaration_audit',
          CheckState::Blocked,
          Fault::Environment,
          'The declaration audit could not read the run\'s own record: ' . $error::class,
          'Re-run the phase. If it persists, check that nothing else is holding '
          . 'the evidence store open, then inspect it with `droost workflow:evidence`.',
        ),
        $this->now(),
      );
    }
    catch (\Throwable) {
      // The store is what failed. Nothing to record it with.
    }
  }

  /**
   * Records whether the spec carried an acceptance-criteria table at all.
   *
   * Blocking above `medium`, recorded at or below it, and the dial is what
   * decides: a `high` run asked for verification and a spec with no criteria
   * table cannot supply it, while a `low` run's ten-line quasi-spec was never
   * told to write one and must not be punished for obeying its own brief.
   *
   * Either way the fact lands in the record, because what this closes was not a
   * wrong verdict — it was no verdict at all.
   *
   * @param \Droost\Workflow\State\RunState $state
   *   The run.
   * @param string $projectRoot
   *   The repository.
   * @param bool $present
   *   Whether a criteria table was found.
   */

  /**
   * What the spec's SHAPE looks like, as observations rather than refusals.
   *
   * One entry per thing the old contract would have thrown on. Each is a lint
   * about a markdown document, and the engine records lints — it does not end
   * runs over them (F-35). Order is the order a reader meets them.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string|null $specPath
   *   The governing spec, or NULL when the run has none yet.
   * @param \Droost\Workflow\Config\Phase $phase
   *   The phase being adjudicated; different phases look at different sections.
   * @param string $runId
   *   The run, so the criteria observation reads the DECLARED rows where
   *   there are any and the table only where there are none. Observing the
   *   document about criteria a run declared through the tool would report a
   *   gap in prose nobody is relying on.
   *
   * @return list<array{check: string, why: string}>
   *   Observations, empty when the document says everything it should.
   */
  private function specShapeObservations(string $projectRoot, ?string $specPath, Phase $phase, string $runId): array {
    if ($specPath === NULL) {
      return [];
    }
    $out = [];
    $name = strtolower($phase->value);

    if (in_array($phase, [Phase::Plan, Phase::Code], TRUE)) {
      $grounding = SpecContract::grounding($projectRoot, $specPath);
      if ($grounding === NULL) {
        $out[] = [
          'check' => 'grounding',
          'why' => sprintf(
            'no grounding table. Whether the codebase was actually consulted is '
            . 'answerable from the ledger (%s), which is the mechanical half; '
            . 'the table is the agent showing its working.',
            implode(', ', array_slice(EvaluationReport::KNOWLEDGE_TOOLS, 0, 3)) . ', …',
          ),
        ];
      }
      elseif ($grounding['unanswered'] !== []) {
        $out[] = [
          'check' => 'grounding',
          'why' => sprintf(
            '%d grounding question(s) left unanswered in the %s phase: %s',
            count($grounding['unanswered']),
            $name,
            implode('; ', array_slice($grounding['unanswered'], 0, 5)),
          ),
        ];
      }
      else {
        $missing = array_values(array_diff(SpecContract::TIERS, $grounding['phases'][$name] ?? []));
        if ($missing !== []) {
          $out[] = [
            'check' => 'grounding',
            'why' => sprintf('the %s phase reached no %s tier row(s)', $name, implode('/', $missing)),
          ];
        }
      }
    }

    if ($phase === Phase::Plan) {
      // A run that DECLARED its routes has nothing to observe here. The
      // document is the fallback, and reporting a gap in a section nothing
      // is reading would be a lint about prose the engine has stopped
      // consulting.
      $declaredRoutes = [];
      try {
        $declaredRoutes = (new EvidenceStore($projectRoot))->specRoutes($runId);
      }
      catch (\Throwable) {
        // Unreadable store: fall through to the document, and the phase that
        // could not write the store has already said so.
      }
      $routes = $declaredRoutes !== [] ? NULL : SpecContract::routes($projectRoot, $specPath);
      if ($declaredRoutes === [] && ($routes === NULL || ($routes['routes'] === [] && !$routes['none']))) {
        $out[] = [
          'check' => 'routes',
          'why' => $routes === NULL
            ? sprintf(
              'no route was declared with `declare-route`, and no "%s" section '
              . 'to fall back on — so the record names no page this ticket serves',
              SpecContract::ROUTES_HEADING,
          )
            : sprintf(
              'no route was declared with `declare-route`, and the "%s" '
              . 'section names neither a path nor `none`. Declaring is the '
              . 'route out of this: a row has no shape to get wrong, which is '
              . 'what cost two of Part 3\'s three runs their routes (F-34).',
              SpecContract::ROUTES_HEADING,
          ),
        ];
      }
    }

    if ($phase === Phase::Complete) {
      if (!SpecContract::hasRealizedCapture($projectRoot, $specPath)) {
        $out[] = [
          'check' => 'realized',
          'why' => sprintf('no "%s" capture of what was actually built', SpecContract::REALIZED_HEADING),
        ];
      }
      $criteria = CriteriaVerification::resolve($projectRoot, $runId, $specPath);
      if ($criteria !== NULL && $criteria['unverified'] !== []) {
        $out[] = [
          'check' => 'criteria_verified',
          'why' => sprintf(
            '%d criterion/criteria carry no `Verified By`: %s. This is the one '
            . 'observation worth making mechanical, and Phase B does: '
            . '`verify_criterion` names a test the phpunit run executed, or '
            . 'records `manual` honestly.',
            count($criteria['unverified']),
            implode(', ', array_slice($criteria['unverified'], 0, 8)),
          ),
        ];
      }
    }

    return $out;
  }

  /**
   * Whether an earlier attempt of this phase recorded spec-shape observations.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $runId
   *   The run.
   * @param \Droost\Workflow\Config\Phase $phase
   *   The phase.
   *
   * @return bool
   *   TRUE when the newest spec/shape row of this phase still holds some.
   */
  private function specShapeWasObserved(string $projectRoot, string $runId, Phase $phase): bool {
    try {
      foreach ((new EvidenceStore($projectRoot))->checklist($runId, $phase->value) as $row) {
        if (($row['kind'] ?? NULL) === 'spec' && ($row['name'] ?? NULL) === 'shape') {
          return ($row['state'] ?? NULL) !== CheckState::Satisfied->value;
        }
      }
    }
    catch (\Throwable) {
      return FALSE;
    }
    return FALSE;
  }

  /**
   * Records spec-shape observations as one non-blocking check.
   *
   * `CheckState::Recorded` renders as "recorded (not blocking)" and
   * `blocksAdvance()` is FALSE for it, so the phase proceeds. The findings ride
   * the row, so §8a names each one and a reader can see what the document did
   * not say without the run having died over it.
   *
   * @param \Droost\Workflow\State\RunState $state
   *   The run.
   * @param string $projectRoot
   *   The repository.
   * @param \Droost\Workflow\Config\Phase $phase
   *   The phase these observations belong to.
   * @param list<array{check: string, why: string}> $observations
   *   What specShapeObservations() found.
   */
  private function recordSpecShape(RunState $state, string $projectRoot, Phase $phase, array $observations): void {
    if ($observations === []) {
      try {
        (new EvidenceStore($projectRoot))->record(
          $state->runId,
          $phase->value,
          new CheckRecord(
            'spec',
            'shape',
            CheckState::Satisfied,
            Fault::None,
            'no spec-shape observation now: what an earlier attempt found missing from the document is there.',
          ),
          $this->now(),
        );
      }
      catch (\Throwable) {
        // The store is unreachable; the phase's own audit already says so.
      }
      return;
    }
    $findings = [];
    foreach ($observations as $o) {
      $findings[] = [
        'rule' => 'spec_shape.' . $o['check'],
        'message' => $o['why'],
      ];
    }
    try {
      (new EvidenceStore($projectRoot))->record(
        $state->runId,
        $phase->value,
        new CheckRecord(
          'spec',
          'shape',
          CheckState::Recorded,
          Fault::None,
          sprintf(
            '%d spec-shape observation(s), recorded and not blocking: %s. The '
            . 'document\'s shape is a lint; what the run DID is in the gates and '
            . 'the ledger.',
            count($observations),
            implode(', ', array_column($observations, 'check')),
          ),
          findings: $findings,
        ),
        $this->now(),
      );
    }
    catch (\Throwable) {
      // The store is unreachable; the phase's own audit already says so.
    }
  }

  /**
   * Records whether the spec carries a criteria table at all.
   *
   * Presence and absence are both recorded, because silence is the cheapest
   * cheat in the system: write the criteria as prose and the whole `Verified
   * By` contract never fires. The return value used to gate the complete
   * phase at high+; nothing reads it now (F-35), and Phase B replaces the
   * question with a COUNT of `spec_criterion` rows.
   *
   * @param \Droost\Workflow\State\RunState $state
   *   The run.
   * @param string $projectRoot
   *   The repository.
   * @param array{total: int, verified: list<string>, manual: list<string>, unverified: list<string>, unnamed: list<string>, misshapen: list<string>, column_missing: bool, source: string}|null $criteria
   *   The run's criteria as counted: the declared rows when there are any,
   *   else the spec's table. NULL when neither carries one.
   * @param array{total: int, verified: list<string>, manual: list<string>, unverified: list<string>, unnamed: list<string>, misshapen: list<string>, column_missing: bool}|null $table
   *   The spec's table as parsed, whichever source counted.
   *
   * @return bool
   *   Whether the level would once have refused. Kept so the signature does
   *   not churn while Phase B is built; no caller acts on it.
   */
  private function recordCriteriaContract(RunState $state, string $projectRoot, ?array $criteria, ?array $table): bool {
    $demanding = in_array($state->preset, ['high', 'xhigh', 'max', 'factory'], TRUE);
    if ($criteria !== NULL) {
      // Say what was counted, and by what. This row said "every criterion in
      // it was held to its `Verified By` cell" whatever counted them; on a
      // live run the declared rows did, and the table, read alone, had every
      // `Verified By` in the wrong cell (F-328).
      $summary = $criteria['source'] === 'declared'
        ? sprintf(
          '%d criteria were declared this run and are counted by their declared proofs '
          . '(%d verified by a test, %d manual, %d unverified); the spec\'s table does not count them.',
          $criteria['total'],
          count($criteria['verified']),
          count($criteria['manual']),
          count($criteria['unverified']),
        )
        : sprintf(
          'The spec\'s `## Acceptance criteria` table counts %d criteria, each by its `Verified By` cell '
          . '(%d verified by a test, %d manual, %d unverified).',
          $criteria['total'],
          count($criteria['verified']),
          count($criteria['manual']),
          count($criteria['unverified']),
        );
      if ($table !== NULL && $table['misshapen'] !== []) {
        $summary .= sprintf(
          ' The spec\'s table has %d row(s) with more or fewer cells than its header (%s): each '
          . 'cell sits under another\'s heading, so read alone their `Verified By` is the wrong cell.',
          count($table['misshapen']),
          implode(', ', $table['misshapen']),
        );
      }
      // A SATISFIED row, not silence. The store is append-only and the
      // checklist reads the latest attempt per check, so returning early here
      // left an earlier `blocked` row standing as the current verdict — which
      // meant an agent that did exactly what the block asked could never clear
      // it. A blocking check whose remedy does not work is a deadlock, and
      // driving the loop is the only thing that finds one: the rule was right
      // and the run still wedged.
      try {
        (new EvidenceStore($projectRoot))->record(
          $state->runId,
          Phase::Complete->value,
          new CheckRecord(
            'spec',
            'criteria_table',
            CheckState::Satisfied,
            Fault::None,
            $summary,
          ),
          $this->now(),
        );
      }
      catch (\Throwable) {
        // The store is unreachable; the phase's own audit already says so.
      }

      return FALSE;
    }
    try {
      (new EvidenceStore($projectRoot))->record(
        $state->runId,
        Phase::Complete->value,
        new CheckRecord(
          'spec',
          'criteria_table',
          // RECORDED AT EVERY LEVEL IN PHASE A. This wrote `Blocked` at high+,
          // and `Blocked->blocksAdvance()` is TRUE — so leaving it while the
          // phase now advances would put a row in the store that contradicts
          // what the run did. A record that disagrees with the run is the
          // defect class this whole repo exists to find (F-21, F-31), and it
          // would be self-inflicted.
          //
          // The level still matters and is still said, in the summary: at high+
          // the absent table is called out as something that level expects.
          // Phase B makes it mechanical — criteria are rows, and "are there
          // any" is a COUNT.
          CheckState::Recorded,
          Fault::None,
          $demanding
            ? 'The spec carries no `## Acceptance criteria` table, so nothing in this run was '
            . 'checked against a stated criterion. At this level that is the contract rather than '
            . 'a formality: write the table, one observable behaviour per row, and fill '
            . '`Verified By` with the test that proves it.'
            : 'No `## Acceptance criteria` table, which this level does not require — so nothing '
            . 'here was verified against a stated criterion. Recorded, not verified.',
        ),
        $this->now(),
      );
    }
    catch (\Throwable) {
      // The store is unreachable, and the phase's own audit already says so.
    }

    return $demanding;
  }

  /**
   * The non-gate checks holding a phase, for the envelope.
   *
   * A gate failure is already in the report, with its summary and its exit
   * code. A declaration block, a contributed check and a spec condition were
   * nowhere: the run returned `outcome: failed` with `failed: 0`, every gate
   * green, and no reason a caller could read. A reviewer driving a real run
   * found the cause only by opening the SQLite store with a third-party tool.
   * An agent has no such option, and loops.
   *
   * @param \Droost\Workflow\State\RunState $state
   *   The run.
   * @param \Droost\Workflow\Config\Phase $phase
   *   The phase.
   * @param string $projectRoot
   *   The repository.
   *
   * @return list<array<string, string>>
   *   Name, fault, summary and remedy for each blocking non-gate check.
   */
  private static function blockingRows(RunState $state, Phase $phase, string $projectRoot): array {
    try {
      return (new EvidenceStore($projectRoot))->blockingChecks($state->runId, $phase->value);
    }
    catch (\Throwable) {
      return [];
    }
  }

  /**
   * Adjudicates and records this phase's declaration checks.
   *
   * Split out so the INTERACTIVE path can call it. Interactive runs advance
   * through answer() rather than run(), and hanging the audit off run()'s
   * outcome meant it never fired there at all — measured on a real interactive
   * run: no spec frozen, no declaration rows, and a criterion rewritten mid-run
   * went unnoticed. A discipline that switches itself off in one of the two
   * supported modes is not a discipline.
   *
   * @param \Droost\Workflow\State\RunState $state
   *   The run.
   * @param \Droost\Workflow\Config\Phase $phase
   *   The phase that just ran.
   * @param string $projectRoot
   *   The repository root.
   *
   * @return bool
   *   TRUE when something the audit found blocks the phase.
   */
  private function auditDeclarationsFor(RunState $state, Phase $phase, string $projectRoot): bool {
    try {
      $store = new EvidenceStore($projectRoot);
      $files = $store->declared($state->runId, 'file');
      $tests = $store->declared($state->runId, 'test');
      $first = $store->firstDeclaration($state->runId, 'file');
      $gatesOff = array_values(array_unique(array_merge(
        self::gatesOff($state),
        $store->unmeasurableGates($state->runId),
      )));
      // BEFORE the early return, because this is not a declaration check. "Did
      // phpcs actually look at anything" is a question about the gates, and the
      // answer does not depend on what anybody promised — while the return
      // below fires for a run that declared nothing, which is precisely the
      // agent this check was written for. It was unreachable in its own stated
      // case until a reviewer drove a run that declared nothing and found no
      // declaration rows at all.
      $hollow = DeclarationAudit::mandatoryMeasured(
        $store->measuredGates($state->runId),
        $gatesOff,
        $phase->value,
        $store->blockedGates($state->runId),
        $store->workType($state->runId),
      );
      if ($hollow !== NULL) {
        $store->record($state->runId, $phase->value, $hollow, $this->now());
      }
      if ($files === [] && $tests === [] && $store->workType($state->runId) === NULL) {
        // Nothing was declared, so there is nothing to hold the diff to — and
        // holding it to nothing would block every changed file as undeclared.
        return FALSE;
      }
      $audit = new DeclarationAudit(
        $files,
        $tests,
        // Less the ticket files the engine itself writes: the follow-ups this
        // run filed (0.11), named one by one in the loop record, and the bound
        // ticket, whose `status:` line the engine moves when the run begins
        // (F-162). A plan cannot declare either, and neither is the agent's.
        array_values(array_diff(
          $state->ownChanges($this->vcs->changedFiles($projectRoot, $state->baseCommit), $projectRoot) ?? [],
          array_filter([
            ...array_map(
              static fn (array $record): ?string => $record['path'] ?? NULL,
              $state->loop->followUpsFiled,
            ),
            is_string($state->workItem['path'] ?? NULL) ? $state->workItem['path'] : NULL,
          ]),
        )),
        $store->workType($state->runId),
        $store->measuredGates($state->runId),
        // Off by level, unreachable on this surface, or waived by the
        // operator: three ways a gate cannot show a measurement, none of
        // them anything the agent chose.
        $gatesOff,
        // So the audit can READ a gate binary rather than infer from the diff
        // whether a package manager wrote it.
        $projectRoot,
        // An empty diff is "nothing changed" only when there is a repository
        // to ask (F-36). Asked directly, not inferred from head(): a
        // repository with no commits has no HEAD and a fully visible diff.
        diffVisible: $this->vcs->isRepository($projectRoot),
        // What the plan predicted, which a re-declaration made from the
        // finished diff must not be allowed to stand in for (F-54).
        firstDeclaredFiles: $first['values'],
        firstDeclaredAt: $first['at'],
        // The level's demand that the run test what it wrote (F-61), read
        // from the levers frozen when the run began.
        testsInDiff: ($state->resolvedGates['phpunit']['in_diff'] ?? FALSE) === TRUE,
        phaseGates: $state->phaseGates,
        // The scaffold's own files, still as it wrote them: a generated test
        // is not the run's test (F-65).
        untouchedScaffolds: ScaffoldRecord::untouched(
          $projectRoot,
          (new RunStateStore($projectRoot))->directory(),
          $state->runId,
        ),
      );
      $blocked = FALSE;
      $emitted = [];
      foreach ($audit->checks($phase->value) as $check) {
        $store->record($state->runId, $phase->value, $check, $this->now());
        $emitted[] = $check->name;
        $blocked = $blocked || $check->state->blocksAdvance();
      }
      // A check this pass no longer asks is retired rather than left standing.
      // The audit decides from its own fresh result, so a check that stopped
      // being emitted kept its last blocked row as the record's current
      // verdict — the engine advancing while the store said blocked, and the
      // stop hook refusing on a row nothing could clear.
      if ($hollow !== NULL) {
        $emitted[] = $hollow->name;
      }
      $store->retireUnemitted($state->runId, $phase->value, 'declaration', $emitted, $this->now());
    }
    catch (\Throwable $e) {
      // An audit that cannot read its own record must not fail a green phase —
      // but it must not pass one in silence either. A locked database made the
      // scope audit, the work-type check and type_coverage all quietly succeed,
      // which is a free pass handed out by a transient error nobody sees.
      //
      // So the failure becomes a row: blocked, environment fault, with a
      // remedy. The phase stops, because an audit that did not run has not
      // passed; the fault is environment because a contended database is not
      // the agent's doing and there is nothing for it to fix.
      $this->recordAuditFailure($state, $phase, $projectRoot, $e);

      return TRUE;
    }

    return $blocked;
  }

  /**
   * Records frozen-spec drift instead of refusing over it (F-33, F-35).
   *
   * `requireFrozenSpecIntact()` stays for callers that genuinely want the
   * refusal, and for Phase B to delete. This one records the same breaches as
   * findings on a non-blocking check, so a reader still learns that a frozen
   * section moved — and the run still finishes.
   *
   * The distinction the freeze could never draw is why this had to change: an
   * agent quietly deleting a criterion it failed and an agent correcting a
   * plan it no longer means produce the same breach. Only the second
   * happened in three live rounds, and the remedy for it was destroying the
   * run.
   *
   * @param \Droost\Workflow\State\RunState $state
   *   The run.
   * @param string $projectRoot
   *   The repository.
   * @param string $spec
   *   The spec, project-relative.
   * @param \Droost\Workflow\Config\Phase $phase
   *   The phase being adjudicated.
   */
  private function recordFrozenSpecDrift(RunState $state, string $projectRoot, string $spec, Phase $phase): void {
    try {
      $store = new EvidenceStore($projectRoot);
      $statement = $store->connection()->prepare('SELECT spec_hash, spec_text FROM run WHERE run_id = ?');
      $statement->execute([$state->runId]);
      $row = $statement->fetch();
      if (!is_array($row) || !is_string($row['spec_text'] ?? NULL)) {
        return;
      }
      $text = @file_get_contents(rtrim($projectRoot, '/') . '/' . $spec);
      if ($text === FALSE) {
        return;
      }
      $breaches = SpecFreeze::breaches($text, (string) $row['spec_text']);
      if ($breaches === []) {
        return;
      }
      $store->record(
        $state->runId,
        $phase->value,
        new CheckRecord(
          'spec',
          'frozen_sections',
          CheckState::Recorded,
          Fault::None,
          sprintf(
            '%d frozen-section change(s) since the plan froze the spec, recorded '
            . 'and not blocking. What the run DID is in the gates and the ledger; '
            . 'the ledger in particular cannot be rewritten by the agent.',
            count($breaches),
          ),
          findings: array_map(
            static fn (string $b): array => ['rule' => 'spec_freeze.drift', 'message' => $b],
            $breaches,
          ),
        ),
        $this->now(),
      );
    }
    catch (\Throwable) {
      // The store is unreachable; the phase's own audit already says so.
    }
  }

  /**
   * Whether every gate that terminally failed a phase has since been waived.
   *
   * Read from the phase's recorded report: the gates whose status blocked
   * the advance (failed, tool missing) must each carry an operator waiver.
   * A phase with no recorded report, or no blocking row, was not failed by
   * a gate and is not reopened by this route.
   *
   * @param \Droost\Workflow\State\RunState $state
   *   The run.
   * @param \Droost\Workflow\Config\Phase $phase
   *   The terminally failed phase.
   *
   * @return bool
   *   TRUE when a waiver covers every blocking gate of the last report.
   */
  private function waiversCoverTheFailure(RunState $state, Phase $phase): bool {
    $report = $state->gateResults[$phase->value] ?? NULL;
    if (!is_array($report) || !is_array($report['gates'] ?? NULL)) {
      return FALSE;
    }
    $blocking = [];
    foreach ($report['gates'] as $row) {
      if (!is_array($row)) {
        continue;
      }
      $gate = $row['gate'] ?? NULL;
      $status = $row['status'] ?? NULL;
      if (is_string($gate) && is_string($status)
        && in_array($status, [
          GateStatus::Failed->value,
          GateStatus::ErrorToolMissing->value,
          GateStatus::ErrorToolFailed->value,
        ], TRUE)) {
        $blocking[] = $gate;
      }
    }
    if ($blocking === []) {
      return FALSE;
    }
    foreach ($blocking as $gate) {
      if (!isset($state->gateWaivers[$gate])) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Moves a passing run on to the next phase.
   *
   * @param \Droost\Workflow\Mode\RunOutcome $outcome
   *   What the phase produced.
   * @param \Droost\Workflow\Config\Phase $phase
   *   The phase just worked.
   * @param string $projectRoot
   *   The repository, where a deferred phase's follow-ups are written.
   *
   * @return \Droost\Workflow\Mode\RunOutcome
   *   The outcome, with the state advanced when it should be.
   */
  private function advanceIfDue(
    RunOutcome $outcome,
    Phase $phase,
    string $projectRoot,
  ): RunOutcome {
    if ($outcome->outcome === Outcome::Deferred) {
      return $this->defer($outcome, $phase, $projectRoot);
    }
    if ($outcome->outcome === Outcome::Completed) {
      // The final phase passed. This is the ONLY place the terminal state is
      // written: complete() records the phase passed and drops currentPhase to
      // NULL, so run()'s "already completed" short-circuit, status, report and
      // reset all read the finished run as finished — not as forever "active".
      return new RunOutcome(
        Outcome::Completed,
        $outcome->state->complete(),
        $outcome->report,
      );
    }
    if ($outcome->outcome !== Outcome::Advanced) {
      return $outcome;
    }

    $next = $this->nextPhase($outcome->state, $phase);
    if ($next === NULL) {
      return $outcome;
    }

    return new RunOutcome(
      Outcome::Advanced,
      $outcome->state->advanceTo($next),
      $outcome->report,
    );
  }

  /**
   * The phase after this one, among those the run configured.
   *
   * @param \Droost\Workflow\State\RunState $state
   *   The run.
   * @param \Droost\Workflow\Config\Phase $phase
   *   The current phase.
   *
   * @return \Droost\Workflow\Config\Phase|null
   *   The next configured phase, or NULL when this was the last.
   */
  private function nextPhase(RunState $state, Phase $phase): ?Phase {
    $seen = FALSE;
    foreach (Phase::canonical() as $candidate) {
      if ($candidate === $phase) {
        $seen = TRUE;
        continue;
      }
      if ($seen && $state->statusOf($candidate) !== NULL) {
        return $candidate;
      }
    }
    return NULL;
  }

  /**
   * The run, or a typed error saying there is not one.
   *
   * @param \Droost\Workflow\State\RunStateStore $store
   *   The store.
   *
   * @return \Droost\Workflow\State\RunState
   *   The run.
   *
   * @throws \Droost\Workflow\State\StateError
   *   When no run is recorded.
   */
  private function requireRun(RunStateStore $store): RunState {
    $state = $store->load();
    if ($state === NULL) {
      // Absent, not corrupt: load() returns NULL only when the file does not
      // exist. Say "start a run", not "your unreadable file — move it aside".
      throw StateError::noRun($store->label());
    }
    if ($state->currentPhase === NULL) {
      // Ended, not absent: the terminal record persists until reset, and the
      // mutating verbs must not rewrite a closed record — a browser tier or a
      // "clean" inspection recorded after completion would misstate what the
      // finished work was actually verified by.
      throw StateError::runEnded($store->label());
    }
    return $state;
  }

  /**
   * Writes a deferred phase's follow-ups, then moves the run on.
   *
   * The fast flow's loop, at its end (0.11): each gate the engine could not
   * send back to code becomes a follow-up ticket, the phase is recorded
   * deferred, and a row at the phase names each ticket, so the record says
   * where every failure went. A gate this run already wrote up is not written
   * twice.
   *
   * @param \Droost\Workflow\Mode\RunOutcome $outcome
   *   The Deferred outcome.
   * @param \Droost\Workflow\Config\Phase $phase
   *   The phase being left.
   * @param string $projectRoot
   *   The repository.
   *
   * @return \Droost\Workflow\Mode\RunOutcome
   *   The outcome, with the run moved on.
   */
  private function defer(RunOutcome $outcome, Phase $phase, string $projectRoot): RunOutcome {
    $state = $outcome->state;
    $next = $this->nextPhase($state, $phase);
    if ($next === NULL) {
      // A deferral belongs to test, which complete always follows. A run
      // configured without complete has nowhere to move on to, and a phase
      // that did not pass is not a run that completed.
      return new RunOutcome(Outcome::Failed, $state->withPhaseStatus($phase, PhaseStatus::Failed), $outcome->report);
    }
    // The ticket source as the lever file names it now. A file that no longer
    // loads costs the cockpit, never the follow-ups: markdown takes them.
    try {
      $settings = WorkflowConfig::load($projectRoot)->workItem;
    }
    catch (\Throwable) {
      $settings = NULL;
    }
    $writer = new FollowUps($projectRoot, $this->workItems, $settings);
    $filed = [];
    $store = new EvidenceStore($projectRoot);
    foreach ($outcome->deferred as $gate => $deferral) {
      $record = $state->loop->filedFor($phase->value, $gate)
        ?? $writer->file($state, $phase, $gate, $deferral['summary'], $deferral['why'], $this->now());
      $filed[] = $record;
      $written = is_string($record['id'] ?? NULL);
      try {
        $store->record($state->runId, $phase->value, new CheckRecord(
          'follow_up',
          $gate,
          $written ? CheckState::Recorded : CheckState::Blocked,
          $written ? Fault::None : Fault::Environment,
          $written
            ? sprintf(
              '%s failed and was not fixed here: it is follow-up %s%s (%s)%s.',
              $gate,
              $record['id'],
              is_string($record['path'] ?? NULL) ? ' at ' . $record['path'] : '',
              $deferral['why'] === 'outside' ? 'every failure is in a spec this run did not change' : 'the loop budget is spent',
              is_string($record['note'] ?? NULL) ? '; ' . $record['note'] : '',
            )
            : sprintf('%s failed, and %s.', $gate, $record['note'] ?? 'no follow-up could be written'),
          $written ? NULL : 'Write the follow-up by hand: droost workflow:ticket new --title="…" --type=bug',
        ), $this->now());
      }
      catch (\Throwable) {
        // The run.json record keeps every follow-up whether or not this row
        // could be written.
      }
    }

    return new RunOutcome(
      Outcome::Deferred,
      $state->deferTo($next, array_values(array_filter(
        $filed,
        static fn (array $record): bool => $state->loop->filedFor($phase->value, (string) ($record['gate'] ?? '')) === NULL,
      ))),
      $outcome->report,
      NULL,
      [],
      $outcome->deferred,
    );
  }

  /**
   * The loop's events: a return to code, and each follow-up written.
   *
   * @param \Droost\Workflow\State\RunStateStore $store
   *   The run's store.
   * @param \Droost\Workflow\State\RunState $before
   *   The run before the phase was worked.
   * @param \Droost\Workflow\Mode\RunOutcome $after
   *   What working it did, already saved.
   */
  private function announceLoop(RunStateStore $store, RunState $before, RunOutcome $after): void {
    if ($after->outcome === Outcome::Returned) {
      $return = $after->state->loop->returns[array_key_last($after->state->loop->returns) ?? 0] ?? NULL;
      if (is_array($return)) {
        $this->event($store, $after->state, 'phase.returned', [
          'from' => $return['from'],
          'to' => $return['to'],
          'reason' => $return['reason'],
          'spent' => $after->state->loop->spent(),
          'max_loops' => $after->state->loop->maxLoops,
          'gates' => $return['gates'],
        ]);
      }
      return;
    }
    $new = array_slice($after->state->loop->followUpsFiled, count($before->loop->followUpsFiled));
    foreach ($new as $record) {
      $this->event($store, $after->state, 'follow_up.filed', $record);
    }
  }

  /**
   * Records a run's advance or completion in the event log, if it moved.
   *
   * Derived purely from the resulting state so both run() and answer() share
   * it: a NULL current phase is completion, a changed current phase is an
   * advance, and an unchanged one (paused, failed, inspection-due) is neither.
   *
   * @param \Droost\Workflow\Config\Phase $from
   *   The phase current before this step.
   * @param \Droost\Workflow\State\RunState $after
   *   The run after the step, already persisted.
   * @param \Droost\Workflow\State\RunStateStore $store
   *   The run's store, whose state directory holds the event log.
   */
  private function announceAdvanceOrComplete(Phase $from, RunState $after, RunStateStore $store): void {
    if ($after->currentPhase === NULL) {
      // The final phase ended; then the run completed (its event is written
      // by the caller, which holds the outcome).
      $this->event($store, $after, 'phase.ended', ['phase' => $from->value]);
      return;
    }
    if ($after->currentPhase !== $from) {
      $to = $after->currentPhase;
      // The left phase ended, the run changed phase, the entered phase began.
      $this->event($store, $after, 'phase.ended', ['phase' => $from->value]);
      $this->event($store, $after, 'phase.began', ['phase' => $to->value]);
    }
  }

  /**
   * Appends one event to the run-event log, after the state it records.
   *
   * The engine's record, not a notification: written at every
   * point the run's state is persisted, and a log that cannot be written is
   * reported once and never stops the run.
   *
   * @param \Droost\Workflow\State\RunStateStore $store
   *   The run's store, whose state directory holds the log.
   * @param \Droost\Workflow\State\RunState $state
   *   The run, as just saved.
   * @param string $type
   *   One of RunEvent::TYPES.
   * @param array<string, mixed> $payload
   *   What the type carries.
   */
  private function event(RunStateStore $store, RunState $state, string $type, array $payload): void {
    $workItem = $state->workItem['id'] ?? self::declaredWorkItem($store, $state);
    (new RunEventLog($store->directory(), NULL, fn (): string => $this->now()))
      ->append($state->runId, is_string($workItem) ? $workItem : NULL, $type, $payload);
    $this->relayEvents();
    // The project's hook for this event, told and never asked: a hook that
    // fails is recorded beside the run, and the run goes on.
    $this->notify(function () use ($store, $state, $type, $payload, $workItem): void {
      if (!isset(ProjectHooks::EVENTS[$type])) {
        return;
      }
      $hooks = WorkflowConfig::load($store->projectRoot())->hooks;
      if ($hooks === []) {
        return;
      }
      $row = (new ProjectHooks($store->projectRoot(), $store->directory(), $hooks))->fire($type, [
        'run_id' => $state->runId,
        'phase' => is_string($payload['phase'] ?? NULL) ? $payload['phase'] : $state->currentPhase?->value,
        'work_item' => is_string($workItem) ? $workItem : NULL,
        'payload' => $payload,
      ], $state->ruleFiles, $this->now());
      // What it said, or that it failed: a hook that ran and printed nothing
      // has nothing to tell the agent, and "told" at every phase read as a
      // message (a live run's).
      if ($row !== NULL && (($row['said'] ?? FALSE) === TRUE || ($row['ok'] ?? FALSE) !== TRUE)) {
        $this->hookNotes[] = [
          'event' => is_string($row['event'] ?? NULL) ? $row['event'] : '',
          'file' => is_string($row['file'] ?? NULL) ? $row['file'] : '',
          'ok' => ($row['ok'] ?? FALSE) === TRUE,
          'note' => is_string($row['note'] ?? NULL) ? $row['note'] : '',
        ];
      }
    });
  }

  /**
   * What the project's hooks said since the last call, and forgets it.
   *
   * @return list<array{event: string, file: string, ok: bool, note: string}>
   *   One row per hook told.
   */
  public function takeHookNotes(): array {
    $notes = $this->hookNotes;
    $this->hookNotes = [];

    return $notes;
  }

  /**
   * The ticket a run declared with `declare-changes --work-item`, if one.
   *
   * A run bound to a ticket at begin (`run --ticket`) names it in its
   * record; one that declared it later had it only as a declaration, and
   * every event said `work_item_id: null` (0.14.18, a client's run declared
   * its ticket in plan and the cockpit never learned it).
   *
   * @param \Droost\Workflow\State\RunStateStore $store
   *   The run's store.
   * @param \Droost\Workflow\State\RunState $state
   *   The run.
   *
   * @return string|null
   *   The last declared ticket, or NULL.
   */
  private static function declaredWorkItem(RunStateStore $store, RunState $state): ?string {
    try {
      $declared = (new EvidenceStore($store->projectRoot()))->declared($state->runId, 'work_item');
    }
    catch (\Throwable) {
      return NULL;
    }
    $last = end($declared);
    return is_string($last) && $last !== '' ? $last : NULL;
  }

  /**
   * In cockpit mode, carries what the log holds past the cursor.
   *
   * Never failing the run: the relay stops itself after one failure, and
   * anything it raises is swallowed (notify()).
   */
  private function relayEvents(): void {
    if ($this->relay !== NULL) {
      $relay = $this->relay;
      $this->notify(static function () use ($relay): void {
        $relay->flush();
      });
    }
  }

  /**
   * Writes `question.asked` when a save leaves a question newly awaiting.
   *
   * @param \Droost\Workflow\State\RunStateStore $store
   *   The run's store.
   * @param \Droost\Workflow\State\RunState $before
   *   The run before the step.
   * @param \Droost\Workflow\State\RunState $after
   *   The run as just saved.
   * @param \Droost\Workflow\Mode\PendingQuestion|null $question
   *   The question the step asked, when the step says.
   */
  private function questionAsked(RunStateStore $store, RunState $before, RunState $after, ?PendingQuestion $question): void {
    if ($after->awaiting === NULL) {
      return;
    }
    $id = self::questionId($after, $after->awaiting);
    if ($before->awaiting !== NULL && self::questionId($before, $before->awaiting) === $id) {
      return;
    }
    $this->event($store, $after, 'question.asked', [
      'question_id' => $id,
      'question' => $question?->toArray() ?? $after->awaiting,
    ]);
  }

  /**
   * A question's identity: its run, its phase and when it was asked.
   *
   * What `question.answered` names, so a consumer pairs an answer with the
   * question it answers.
   *
   * @param \Droost\Workflow\State\RunState $state
   *   The run.
   * @param array<array-key, mixed> $awaiting
   *   The pending question as the run records it.
   *
   * @return string
   *   The id.
   */
  private static function questionId(RunState $state, array $awaiting): string {
    $phase = $awaiting['phase'] ?? NULL;
    $asked = $awaiting['asked_at'] ?? NULL;
    return sprintf('%s:%s:%s', $state->runId, is_string($phase) ? $phase : '', is_string($asked) ? $asked : '');
  }

  /**
   * Delivers a notification, swallowing any failure it raises.
   *
   * A notification is never the record: the transition is already persisted,
   * so one that throws must not turn a saved, correct run into a failed one —
   * the state-first/notification-second contract the pause path keeps.
   *
   * @param callable(): void $emit
   *   The callback to run.
   */
  private function notify(callable $emit): void {
    try {
      $emit();
    }
    catch (\Throwable) {
      // Intentionally swallowed: a broken notification cannot break a run.
    }
  }

  /**
   * The mode engine for this surface.
   *
   * @param string|null $projectRoot
   *   The repository whose record a pause is written to before the sink is
   *   called (F-142), or NULL where the engine is only asked, never run.
   *
   * @return \Droost\Workflow\Mode\ModeEngine
   *   The engine.
   */
  private function engine(?string $projectRoot = NULL): ModeEngine {
    return new ModeEngine(
      new GateRunner($this->executor, $this->vcs),
      $this->sink,
      $this->checks,
      $projectRoot === NULL ? NULL : static function (RunState $paused) use ($projectRoot): void {
        (new RunStateStore($projectRoot))->save($paused);
      },
    );
  }

  /**
   * Grants the require_run bypass: the operator's escape from the wall.
   *
   * THE GUARD'S READ CONTRACT LIVES HERE, once. It honours a grant only when
   * `reason` and `granted_at` are both non-empty strings — "a hand-rolled or
   * corrupt marker is not a grant" — and that shape was written by the drush
   * command alone until 2026-09-15, so a project without Drupal had no way to
   * produce it. An exhausted gate then left `reset` as the only exit, on a
   * package whose whole claim is that it needs no Drupal.
   *
   * Writes the RESOLVED state directory, which is the same rule the guard
   * resolves by. Getting that wrong has bitten twice: a grant written to the
   * legacy hidden directory on a project whose run state had moved was simply
   * never seen, and the wall turned back on over a decision a human had made.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $reason
   *   Why the bypass is granted. Recorded, and required.
   * @param string $by
   *   Who granted it: `terminal`, or `dialog` for a human's approval in the
   *   session (OperatorApproval).
   *
   * @return string
   *   The path written, project-relative.
   *
   * @throws \InvalidArgumentException
   *   When the reason is empty.
   * @throws \Droost\Workflow\State\StateError
   *   When the grant cannot be written.
   */
  public function grantBypass(string $projectRoot, string $reason, string $by = 'terminal'): string {
    if (trim($reason) === '') {
      throw new \InvalidArgumentException(
        'a bypass requires a reason — an unexplained bypass is indistinguishable from tampering',
      );
    }
    $relative = RunStateStore::resolveStateDir($projectRoot);
    $directory = rtrim($projectRoot, '/') . '/' . $relative;
    if (!is_dir($directory) && !@mkdir($directory, 0777, TRUE) && !is_dir($directory)) {
      throw StateError::unwritable($relative, 'the directory could not be created');
    }
    $encoded = json_encode([
      'reason' => trim($reason),
      'granted_at' => $this->now(),
      'granted_by' => $by,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    if (@file_put_contents($directory . '/bypass.json', $encoded) !== strlen($encoded)) {
      throw StateError::unwritable($relative . '/bypass.json', 'the write did not complete');
    }
    return $relative . '/bypass.json';
  }

  /**
   * Clears the bypass, re-arming the wall.
   *
   * Not an operator-only act the way granting is: removing a bypass tightens,
   * and a tightening needs nobody's permission.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return bool
   *   TRUE when a grant was removed, FALSE when there was none.
   */
  public function clearBypass(string $projectRoot): bool {
    $path = rtrim($projectRoot, '/') . '/'
      . RunStateStore::resolveStateDir($projectRoot) . '/bypass.json';
    if (!is_file($path)) {
      return FALSE;
    }
    return @unlink($path);
  }

  /**
   * Whether a bypass is active, and on what recorded grounds.
   *
   * Judged by the GUARD'S rule, not by the file's existence: a marker missing
   * either required field is not a grant, and reporting it as one would tell
   * an operator the wall is down when it is up.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return array{active: bool, reason?: string, granted_at?: string}
   *   The state.
   */
  public function bypassState(string $projectRoot): array {
    $path = rtrim($projectRoot, '/') . '/'
      . RunStateStore::resolveStateDir($projectRoot) . '/bypass.json';
    if (!is_file($path)) {
      return ['active' => FALSE];
    }
    $grant = json_decode((string) file_get_contents($path), TRUE);
    $reason = is_array($grant) && is_string($grant['reason'] ?? NULL) ? $grant['reason'] : '';
    $at = is_array($grant) && is_string($grant['granted_at'] ?? NULL) ? $grant['granted_at'] : '';
    if ($reason === '' || $at === '') {
      return ['active' => FALSE];
    }
    return ['active' => TRUE, 'reason' => $reason, 'granted_at' => $at];
  }

  /**
   * The current time, from the injected clock.
   *
   * @return string
   *   An ISO-8601 timestamp.
   */
  private function now(): string {
    /** @var string $now */
    $now = ($this->clock)();
    return $now;
  }

  /**
   * A fresh run identifier, from the injected generator.
   *
   * @return string
   *   The identifier.
   */
  private function newId(): string {
    /** @var string $id */
    $id = ($this->ids)();
    return $id;
  }

}
