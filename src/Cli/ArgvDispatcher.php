<?php

declare(strict_types=1);

namespace Droost\Workflow\Cli;

use Droost\Workflow\Evidence\CheckAdjudicators;
use Droost\Workflow\Baseline\BaselineError;
use Droost\Workflow\Baseline\BaselineStore;
use Droost\Workflow\Config\ConfigError;
use Droost\Workflow\Config\Phase;
use Droost\Workflow\Config\EffortSwitch;
use Droost\Workflow\Config\WorkflowConfig;
use Droost\Workflow\Config\WorkItemSettings;
use Droost\Workflow\Config\Mode;
use Droost\Workflow\Driver\RenderedRoutes;
use Droost\Workflow\Evidence\EvidenceError;
use Droost\Workflow\Evidence\EvidenceStore;
use Droost\Workflow\Event\RunEventLog;
use Droost\Workflow\Gate\GateStatus;
use Droost\Workflow\Gate\ShellGateExecutor;
use Droost\Workflow\Intake\IntakeError;
use Droost\Workflow\Intake\IntakeFinding;
use Droost\Workflow\Intake\IntakeService;
use Droost\Workflow\Intake\IntakeStore;
use Droost\Workflow\Knowledge\SiteCalls;
use Droost\Workflow\Mode\Outcome;
use Droost\Workflow\Mode\RunStateOnlySink;
use Droost\Workflow\Pack\PackError;
use Droost\Workflow\Pack\PackManifest;
use Droost\Workflow\Panel\ActivityLog;
use Droost\Workflow\Panel\PanelTabRunner;
use Droost\Workflow\Panel\RunPanel;
use Droost\Workflow\Seeker\SeekerError;
use Droost\Workflow\State\OperatorApproval;
use Droost\Workflow\State\RunState;
use Droost\Workflow\State\RunStateStore;
use Droost\Workflow\Spec\SpecError;
use Droost\Workflow\State\StateError;
use Droost\Workflow\Support\DataError;
use Droost\Workflow\WorkflowFacade;
use Droost\Workflow\WorkItem\CockpitEventRelay;
use Droost\Workflow\WorkItem\CockpitWorkItemSource;
use Droost\Workflow\WorkItem\WorkItem;
use Droost\Workflow\WorkItem\WorkItemError;
use Droost\Workflow\WorkItem\WorkItemSourceInterface;
use Droost\Workflow\WorkItem\WorkItemSources;

/**
 * The standalone surface: a handful of verbs, no Drupal, no booted site.
 *
 * Plain argv rather than a console framework. A few verbs for a machine
 * audience do not justify the dependency, and a typed error rendered to
 * stderr with a non-zero exit is the whole UX contract.
 *
 * droost left Drupal (2026-10-19): this is the runtime's whole surface, and
 * no gate needs a booted site.
 */
final class ArgvDispatcher {

  /**
   * Everything went well.
   */
  public const EXIT_OK = 0;

  /**
   * The run itself failed — a gate blocked, or the pipeline stopped.
   */
  public const EXIT_RUN_FAILED = 1;

  /**
   * The invocation or the configuration was wrong.
   */
  public const EXIT_USAGE = 2;

  /**
   * Cockpit mode's relay per project, built once for this dispatcher.
   *
   * @var array<string, \Droost\Workflow\WorkItem\CockpitEventRelay|null>
   */
  private array $relays = [];

  /**
   * Who took the last operator step, when it was not a terminal.
   *
   * `dialog` when a session approval let it through; NULL for a terminal, or
   * no operator step.
   */
  private ?string $approvedBy = NULL;

  /**
   * The verbs that read or set a lever, report, or free a stuck run.
   *
   * None works a ticket, so none stops for a ticket directory that cannot
   * be read (workItemSourceFor(), F-487).
   */
  private const array WITHOUT_TICKETS = [
    'init', 'status', 'report', 'approval', 'lead', 'swap', 'criteria', 'reset', 'baseline', 'uninstall',
    'bypass', 'gate-waive', 'effort', 'evidence', 'events', 'rules', 'gate', 'panel', 'say',
  ];

  /**
   * The verb being run.
   */
  private string $verb = '';

  /**
   * Whether the arguments name a ticket.
   */
  private bool $namesTicket = FALSE;

  /**
   * Constructs an ArgvDispatcher.
   *
   * @param callable(string): void $out
   *   Writes a line to standard output.
   * @param callable(string): void $err
   *   Writes a line to standard error.
   * @param callable(): string $clock
   *   Returns an ISO-8601 timestamp.
   * @param callable(): string $ids
   *   Returns a fresh run identifier.
   * @param callable(): string|null $in
   *   Reads standard input in full. NULL falls back to the real stream;
   *   injected so tests can feed a ledger without a process.
   */
  public function __construct(
    private readonly mixed $out,
    private readonly mixed $err,
    private readonly mixed $clock,
    private readonly mixed $ids,
    private readonly mixed $in = NULL,
  ) {}

  /**
   * Runs one invocation.
   *
   * @param list<string> $argv
   *   The arguments, without the script name.
   * @param string $projectRoot
   *   The repository to act on.
   *
   * @return int
   *   The process exit code.
   */
  public function dispatch(array $argv, string $projectRoot): int {
    // CONSUMED FIRST, AND REMOVED. `--project=` was read out of the tail and
    // left in it, so each verb had to know to skip it and two of them did not:
    // `swap --project=<path> agentic` read the FLAG as the mode and failed
    // with 'swap needs a mode … got "--project=/…"', while
    // `swap agentic --project=<path>` worked — and the usage text says
    // "--project=<path> works on every verb". `answer` was fixed for its own
    // version of this and `swap` was not, which is the shape of a rule applied
    // by hand rather than in one place.
    //
    // Reading it BEFORE the verb also answers `droost-workflow --project=<path>
    // init`, which is how a person writes it and which came back "unknown
    // command --project=/…" with the full usage block.
    $named = FALSE;
    $argv = array_values(array_filter($argv, static function (mixed $argument) use (&$projectRoot, &$named): bool {
      if (is_string($argument) && str_starts_with($argument, '--project=')) {
        $projectRoot = substr($argument, strlen('--project='));
        $named = TRUE;

        return FALSE;
      }

      return TRUE;
    }));

    $verb = $argv[0] ?? '';
    $this->verb = $verb;
    $this->namesTicket = array_filter($argv, static fn (mixed $word): bool => is_string($word) && str_starts_with($word, '--ticket')) !== [];
    if ($verb === '' || $verb === 'help' || $verb === '--help') {
      $this->usage();
      return $verb === '' ? self::EXIT_USAGE : self::EXIT_OK;
    }
    // HELP BEFORE ANY VERB ACTS. `droost workflow:run help` opened a run: the
    // verbs read their own arguments, `run` ignored a word it did not know,
    // and the AGENTS block promises `droost <command> help` explains one (a
    // live project, 2026-10-21: a reviewer looking up a flag opened a run).
    // `help` as the first word, or `--help` / `-h` anywhere, answers here and
    // touches nothing; a later bare `help` stays a value (an answer, a reason).
    $rest = array_slice($argv, 1);
    if (in_array($rest[0] ?? '', ['help', '--help', '-h'], TRUE)
      || array_intersect($rest, ['--help', '-h']) !== []) {
      return $this->verbHelp($verb);
    }

    // `--project` on EVERY verb. When drush and MCP were doors too (until
    // 2026-10-19) they took one and this binary did not, so the same
    // instruction written once for an agent was an unknown flag here; it
    // stays, because a shell that has moved needs it.
    //
    // It also answers the moved-cwd case. An agent's shell can `cd`, and the
    // binary resolving its root from wherever the shell happens to be means the
    // state directory it reads is not necessarily the one the guard is
    // enforcing — two components disagreeing about which repository this is.
    // Naming the root ends the argument.
    // WITHOUT `--project`, walk up to the project that is already here.
    //
    // The working directory was taken as the repository, full stop. Run from a
    // subdirectory, the binary reported built-in defaults as though the project
    // had no levers — and `run` went further: it CREATED a second state root at
    // `lib/sub/droost/droost-workflow/`, whose run.json then blocked the real
    // run as undeclared scope, with no waiver. A second ticket in that repo was
    // stopped by a directory the product itself had made in the wrong place.
    //
    // Only when nothing was named and here is not a project: an explicit
    // `--project` always wins, and a cwd that HAS a lever file or a state
    // directory is the project, which keeps `init` in an empty directory
    // working exactly as before.
    //
    // NOT for `init`, which is how a project comes into existence: climbing
    // there would make `init` in an empty subdirectory silently adopt the
    // parent, and the operator would be told "kept your existing
    // droost.workflow.yml" about a file they have never seen. Caught by running
    // it — the walk is for finding a project, not for creating one.
    // `CLAUDE_PROJECT_DIR` is the HOST's answer to this question, and the guard
    // reads it. The binary ignored it entirely and walked from the working
    // directory — so the two could resolve different projects, which is the
    // worst outcome available here: the engine advances a run the guard is not
    // watching.
    $host = getenv('CLAUDE_PROJECT_DIR');
    if (!$named && $verb !== 'init' && is_string($host) && is_dir($host)) {
      $projectRoot = $host;
    }
    elseif (!$named && $verb !== 'init' && is_dir($projectRoot)) {
      $projectRoot = self::projectAbove($projectRoot);
    }
    if (!is_dir($projectRoot)) {
      // The same refusal the MCP tools give, in the same words, so an agent
      // that learns the phrasing on one surface reads the other correctly.
      $this->fail(sprintf(
        'Not a directory: "%s". Pass --project as an absolute path to the '
        . 'repository, or omit it to use the working directory.',
        $projectRoot,
      ));

      return self::EXIT_USAGE;
    }
    // ABSOLUTE FROM HERE ON (F-160). `--project=.` stayed `.`, and a gate with
    // `root: site` then started `./site/vendor/bin/phpcs` from `./site`, which
    // resolves to site/site/…: exit 127, a missing tool that was not missing.
    // An absolute path is kept as given; only a relative one is resolved.
    $projectRoot = self::absoluteProject($projectRoot);

    $code = $this->verb($verb, $projectRoot, $argv);
    // Cockpit mode: what the verb wrote to the run-event log goes to the
    // cockpit now, once, and never changes how the verb ended.
    $this->flushRelay($projectRoot);

    return $code;
  }

  /**
   * Runs one verb, turning every typed failure into its message and exit 2.
   *
   * @param string $verb
   *   The verb.
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments, the verb first.
   *
   * @return int
   *   The exit code.
   */
  private function verb(string $verb, string $projectRoot, array $argv): int {
    try {
      return match ($verb) {
        'init' => $this->init($projectRoot, $argv),
        'status' => $this->status($projectRoot),
        'report' => $this->report($projectRoot),
        'run' => $this->run($projectRoot, $argv),
        'answer' => $this->answer($projectRoot, $argv),
        'approval' => $this->approval($projectRoot, $argv),
        'lead' => $this->lead($projectRoot, $argv),
        'swap' => $this->swap($projectRoot, $argv),
        'seeker-report' => $this->seekerReport($projectRoot, $argv),
        'declare-browser' => $this->declareBrowser($projectRoot, $argv),
        'declare-tasks' => $this->declareTasks($projectRoot, $argv),
        'declare-changes' => $this->declareChanges($projectRoot, $argv),
        'declare-route' => $this->declareRoute($projectRoot, $argv),
        'declare-criterion' => $this->declareCriterion($projectRoot, $argv),
        'verify-criterion' => $this->verifyCriterion($projectRoot, $argv),
        'criteria' => $this->criteria($projectRoot, $argv),
        'declare-note' => $this->declareNote($projectRoot, $argv),
        'reset' => $this->reset($projectRoot, $argv),
        'baseline' => $this->baseline($projectRoot, $argv),
        'uninstall' => $this->uninstall($projectRoot, $argv),
        'bypass' => $this->bypass($projectRoot, $argv),
        'gate-waive' => $this->gateWaive($projectRoot, $argv),
        'effort' => $this->effort($projectRoot, $argv),
        'evidence' => $this->evidence($projectRoot, $argv),
        'ticket' => $this->ticket($projectRoot, $argv),
        'intake' => $this->intake($projectRoot, $argv),
        'events' => $this->events($projectRoot, $argv),
        'rules' => $this->rules($projectRoot, $argv),
        'specs' => $this->specs($projectRoot),
        'audit' => $this->audit($projectRoot, $argv),
        'gate' => $this->gate($projectRoot, $argv),
        'relay' => $this->relay($projectRoot),
        'panel' => $this->panel($projectRoot, $argv),
        'say' => $this->activity($projectRoot, $argv),
        default => $this->unknown($verb),
      };
    }
    // Every failure this package raises is typed, and each one is already
    // phrased for a human — so the handler prints rather than re-explains.
    //
    // ALL of them, which took three goes to get right. SpecError, EvidenceError
    // and DataError are siblings of the five that were listed, thrown from the
    // same facade this dispatcher calls, and were missing — so the standalone
    // binary answered a failed spec contract with an uncaught exception and a
    // stack trace, while the drush surface printed the sentence the error was
    // written to carry. Same failure, same library, two different products.
    // `CliErrorCoverageTest` now enumerates them so a ninth cannot be added in
    // silence.
    catch (
      ConfigError | StateError | PackError | SeekerError | BaselineError
      | SpecError | EvidenceError | DataError | WorkItemError | IntakeError $e
    ) {
      $this->fail($e->getMessage());
      return self::EXIT_USAGE;
    }
    catch (\InvalidArgumentException $e) {
      $this->fail($e->getMessage());
      return self::EXIT_USAGE;
    }
  }

  /**
   * A project root as an absolute path: a relative one resolved (F-160).
   *
   * @param string $path
   *   The root as named or found.
   *
   * @return string
   *   The same path when absolute; otherwise the directory it names, resolved
   *   against the working directory.
   */
  public static function absoluteProject(string $path): string {
    if (str_starts_with($path, '/')) {
      return $path;
    }

    return realpath($path) ?: $path;
  }

  /**
   * The nearest ancestor that is already a droost project, else the input.
   *
   * A repository is where its lever file is, the way git's is where `.git` is
   * and composer's is where `composer.json` is. Taking the working directory
   * literally meant a subdirectory was a different project with no levers —
   * and, on `run`, a NEW one, complete with its own state directory in the
   * wrong place.
   *
   * Stops at the first match, so a nested project stays its own. Bounded, and
   * never climbs past a `.git`: crossing a repository boundary would silently
   * attach a run to somebody else's repo.
   *
   * @param string $from
   *   The working directory.
   *
   * @return string
   *   The project root.
   */
  public static function projectAbove(string $from): string {
    $here = rtrim($from, '/');
    $levers = NULL;
    $boundary = NULL;
    for ($depth = 0; $depth < 32; $depth++) {
      // An ACTIVE RUN wins outright, and wins over anything nearer. An agent
      // that creates `lib/droost/droost-workflow/` — one empty directory, no
      // file content — made the real project's levers and its live run vanish
      // from this resolver, and then `run` wrote a SECOND record there. The
      // run somebody is actually in is not something a mkdir gets to hide.
      if (is_file($here . '/droost/droost-workflow/run.json')
        || is_file($here . '/.droost-workflow/run.json')) {
        return $here;
      }
      if ($levers === NULL && (is_file($here . '/droost/droost.yml') || is_file($here . '/droost.workflow.yml'))) {
        $levers = $here;
      }
      // A repository boundary is a hard stop, checked AFTER the directory
      // itself so a project root that is also a repo root still matches.
      //
      // A WORKTREE and a SUBMODULE carry `.git` as a FILE, so `is_dir` alone
      // walked straight out of them: a run started in a worktree of repo B
      // picked up repo A's levers and wrote its record into repo A. But
      // `file_exists` alone made any file named `.git` a boundary, and one
      // `echo` then moved the project root — the guard has the same walk and
      // the same hole, where moving the root turns the protected paths off.
      // A real `.git` file names a gitdir that exists; a planted one does not.
      //
      // REMEMBERED, NOT OBEYED YET — the same rule the guard learned, because
      // the two have to agree and the guard learned it alone. `git init
      // lib/sub` then made this resolver stop at `lib/sub` while the guard
      // went on enforcing against the real root: the levers a run is HELD to
      // and the levers the guard ENFORCES became two different sets, and a
      // `run` from there wrote a second record.
      //
      // So the walk continues, and an active run above wins. With no run
      // above, the boundary answers and a worktree behaves exactly as it did
      // — which is the case the stop was written for.
      if ($boundary === NULL && self::isRepositoryBoundary($here)) {
        $boundary = ['root' => $here, 'levers' => $levers];
      }
      $parent = dirname($here);
      if ($parent === $here) {
        break;
      }
      $here = $parent;
    }
    if ($boundary !== NULL) {
      return $boundary['levers'] ?? $boundary['root'];
    }

    return $levers ?? $from;
  }

  /**
   * Whether a directory is a real repository boundary.
   *
   * A `.git` DIRECTORY always is. A `.git` FILE is one only when it points at
   * a git directory that exists, which is what git requires of a worktree or a
   * submodule and what a file somebody echoed there does not have.
   *
   * @param string $directory
   *   The directory being tested.
   *
   * @return bool
   *   TRUE when the walk should stop here.
   */
  private static function isRepositoryBoundary(string $directory): bool {
    $dot = rtrim($directory, '/') . '/.git';
    // NOT A SYMLINK. `ln -s /tmp lib/sub/.git` made `is_dir` true and stopped
    // the walk; git does not accept a symlinked repository either.
    if (is_link($dot)) {
      return FALSE;
    }
    if (is_dir($dot)) {
      return self::isGitDirectory($dot);
    }
    if (!is_file($dot)) {
      return FALSE;
    }
    $head = (string) @file_get_contents($dot, FALSE, NULL, 0, 4096);
    if (preg_match('/^gitdir:\s*(\S.*?)\s*$/m', $head, $match) !== 1) {
      return FALSE;
    }
    $target = str_starts_with($match[1], '/')
      ? $match[1]
      : rtrim($directory, '/') . '/' . $match[1];

    return self::isGitDirectory($target);
  }

  /**
   * Whether a directory is actually a git directory.
   *
   * THE GUARD AND THIS HAVE TO AGREE, and they stopped agreeing the moment one
   * of them was hardened alone. The guard learned that `mkdir .git`, a `.git`
   * symlinked anywhere, and `gitdir:` naming any directory that exists are not
   * repositories; this did not. So one `mkdir lib/sub/.git` stopped the engine
   * two levels below the project and it read built-in defaults while the
   * operator's `droost.workflow.yml` sat unread in the directory above — the
   * guard, meanwhile, found it. A divergence in the opposite direction from
   * the last one, created by the fix for the last one.
   *
   * `PackGuardParityTest` now drives both resolvers over the same shapes,
   * because two implementations of one rule is the defect and a test that
   * compares them is the only thing that keeps it from recurring.
   *
   * @param string $directory
   *   The candidate.
   *
   * @return bool
   *   TRUE when it looks like a git directory.
   */
  private static function isGitDirectory(string $directory): bool {
    $path = rtrim($directory, '/');

    return is_file($path . '/HEAD')
      && (is_dir($path . '/objects') || is_dir($path . '/refs') || is_file($path . '/config'));
  }

  /**
   * Installs the pack.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The command arguments; `--take-upstream=all` or
   *   `--take-upstream=<path>[,<path>...]` discards those files' drift and
   *   takes the shipped version instead of keeping the local edit.
   *
   * @return int
   *   The exit code.
   */
  private function init(string $projectRoot, array $argv): int {
    // AN ARGUMENT INIT DOES NOT KNOW STOPS IT (F-155). Every one was ignored,
    // so `init --dry-run` installed for real: twenty-odd files written into a
    // repository whose operator had asked to see what would happen.
    $unknown = array_values(array_filter(
      array_slice($argv, 1),
      static fn (mixed $arg): bool => !is_string($arg) || !str_starts_with($arg, '--take-upstream='),
    ));
    if ($unknown !== []) {
      $this->fail(sprintf(
        'init does not take %s, and installed nothing. It takes --take-upstream=all or --take-upstream=<path>[,<path>...]; there is no dry run: `git status` after init shows what it wrote.',
        implode(' ', array_map(static fn (mixed $arg): string => is_string($arg) ? $arg : gettype($arg), $unknown)),
      ));
      return self::EXIT_USAGE;
    }
    $takeUpstream = [];
    foreach ($argv as $arg) {
      if (!is_string($arg) || !str_starts_with($arg, '--take-upstream=')) {
        continue;
      }
      foreach (explode(',', substr($arg, strlen('--take-upstream='))) as $value) {
        $value = trim($value);
        if ($value !== '') {
          $takeUpstream[] = $value;
        }
      }
    }
    $report = $this->facade($projectRoot)->init($projectRoot, $takeUpstream);
    $this->say($report->summary());
    // THE ONE STEP INIT CANNOT TAKE. Codex skips a project's hook until a
    // person has reviewed it, and says nothing to the agent it is not
    // holding; said here each time the file changes, which is each time the
    // review is owed again.
    if (in_array(PackManifest::CODEX_HOOKS, $report->written, TRUE)) {
      $this->say(sprintf(
        'Codex: the guard is wired in %s. Codex runs it once you have trusted this project and reviewed the hooks: '
        . 'open Codex here and run /hooks. Until then a Codex run reports enforcement: advisory.',
        PackManifest::CODEX_HOOKS,
      ));
    }
    // And SAY WHAT IT JUST SET YOU TO. `init` printed "wrote 21 file(s)" and
    // nothing else, while the lever file it writes moves a repo from the
    // built-in defaults (preset max, enforcement hard, every gate on) to
    // preset custom, enforcement soft, and six optional tiers off. Running the
    // documented first command opted you out of six things in silence — under
    // a README line that says a repo which has said nothing has not opted out
    // of anything.
    //
    // Read back from the file that was just written rather than from what was
    // intended, so this reports the levers a run will actually be held to.
    $this->say('');
    $this->say($this->leverSummary($projectRoot));

    return self::EXIT_OK;
  }

  /**
   * One block naming the levers a run in this repo would be held to.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return string
   *   The summary.
   */
  private function leverSummary(string $projectRoot): string {
    $status = $this->facade($projectRoot)->status($projectRoot);
    $levers = is_array($status['levers'] ?? NULL) ? $status['levers'] : [];
    $gates = is_array($levers['gates'] ?? NULL) ? $levers['gates'] : [];
    $off = [];
    foreach ($gates as $name => $gate) {
      if (is_array($gate) && ($gate['on'] ?? TRUE) === FALSE) {
        $off[] = (string) $name;
      }
    }

    return sprintf(
      "This repo now resolves to:
"
      . "  preset       %s
"
      . "  enforcement  %s
"
      . "  mode         %s
"
      . "  gates off    %s
"
      . "
"
      . "Those come from droost/droost.yml, which is yours to edit — it is
"
      . "version-controlled intent and no re-install overwrites it. `%s`
"
      . "prints this at any time.",
      is_scalar($levers['preset'] ?? NULL) ? (string) $levers['preset'] : '?',
      is_scalar($levers['enforcement'] ?? NULL) ? (string) $levers['enforcement'] : '?',
      is_scalar($levers['mode'] ?? NULL) ? (string) $levers['mode'] : '?',
      $off === [] ? 'none — every gate runs' : implode(', ', $off),
      'droost workflow:status',
    );
  }

  /**
   * Reports the levers and the run.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return int
   *   The exit code.
   */
  private function status(string $projectRoot): int {
    $status = $this->facade($projectRoot)->status($projectRoot);
    $this->say($this->encode($status));
    return self::EXIT_OK;
  }

  /**
   * The current or last run as a readable workchain (RunReport).
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return int
   *   The exit code.
   */
  private function report(string $projectRoot): int {
    $facade = $this->facade($projectRoot);
    $status = $facade->status($projectRoot);
    $runId = is_array($status['run'] ?? NULL) && is_string($status['run']['run_id'] ?? NULL) ? $status['run']['run_id'] : NULL;
    $site = $runId === NULL ? [] : [
      'tools' => SiteCalls::tools($projectRoot, $runId),
      'raw' => SiteCalls::raw($projectRoot, $runId)[1],
      'mcp' => SiteCalls::overMcp($projectRoot, $runId),
    ];
    foreach (RunReport::lines($status, $facade->bypassState($projectRoot), $site) as $line) {
      $this->say($line);
    }
    return self::EXIT_OK;
  }

  /**
   * Advances the run by one phase.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments; `--spec=<path>` or `--spec <path>` declares the governing
   *   spec at begin, and `--ticket=<id>` or `--ticket <id>` binds the run to a
   *   ticket.
   *
   * @return int
   *   The exit code.
   */
  private function run(string $projectRoot, array $argv): int {
    $spec = NULL;
    $ticket = NULL;
    $lead = NULL;
    $count = count($argv);
    for ($i = 0; $i < $count; $i++) {
      $arg = $argv[$i];
      if (str_starts_with($arg, '--lead=')) {
        $lead = substr($arg, 7);
        continue;
      }
      if (str_starts_with($arg, '--spec=')) {
        $spec = substr($arg, 7);
        continue;
      }
      if (str_starts_with($arg, '--ticket=')) {
        $ticket = substr($arg, 9);
        continue;
      }
      if ($arg === '--ticket') {
        if ($i + 1 >= $count || str_starts_with($argv[$i + 1], '-')) {
          $this->fail('--ticket needs an id: `--ticket=<id>`, or `--ticket <id>`.');

          return self::EXIT_USAGE;
        }
        $ticket = $argv[++$i];
        continue;
      }
      // The SPACE form too. It was dropped in silence, and the failure that
      // followed said "…and no --spec declared" — which is false, and sends the
      // reader to look for a spec they had just named. Every other CLI in a
      // developer's day takes both spellings; a pipeline that takes one and
      // says nothing about the other is teaching a lesson about itself.
      if ($arg === '--spec') {
        if ($i + 1 >= $count || str_starts_with($argv[$i + 1], '-')) {
          $this->fail('--spec needs a path: `--spec=<path>`, or `--spec <path>`.');

          return self::EXIT_USAGE;
        }
        $spec = $argv[++$i];
      }
    }
    // Choosing autonomous, where the levers would make the run human-led, is
    // the operator's: an agent that could would finish every run it began.
    if ($lead === 'autonomous' && !$this->operatorTerminal()
      && (new RunStateStore($projectRoot))->load() === NULL
      && WorkflowConfig::load($projectRoot)->lead() !== 'autonomous'
      && !$this->approvedInSession($projectRoot, $argv)) {
      $this->fail($this->noTerminalRefusal('run --lead=autonomous', $argv));
      return self::EXIT_USAGE;
    }
    $facade = $this->facade($projectRoot);
    $opening = (new RunStateStore($projectRoot))->load() === NULL;
    $outcome = $facade->run($projectRoot, $spec, $ticket, $lead);
    $document = $outcome->toArray();
    // A RUN THAT OPENS WITH NO BASELINE SAYS SO (F-371). Every gate then
    // judges the whole tree, so a codebase with findings that predate the
    // ticket fails on them. While the run is in plan, the operator can still
    // record one and have it frozen into this run.
    $found = $opening ? $outcome->state->preexistingPaths() : [];
    if ($found !== []) {
      $document['preexisting'] = sprintf(
        '%d file(s) were already changed when this run opened (%s%s). The code gates leave them out unless they change again. '
        . 'If they are this ticket\'s work, claim them: droost workflow:declare-changes --files=<paths> (F-373).',
        count($found),
        implode(', ', array_slice($found, 0, 5)),
        count($found) > 5 ? ', …' : '',
      );
    }
    if ($opening && WorkflowConfig::load($projectRoot)->baseline && !BaselineStore::exists($projectRoot)) {
      $document['baseline'] = 'none recorded: every gate judges the whole tree, so findings that predate this ticket fail it. '
        . 'If the codebase has them, ask the operator to run `droost workflow:baseline` in their terminal now, '
        . 'while the run is in plan: it is frozen into this run. After plan, only a new run takes one.';
    }
    // What the project's hooks said: a hook cannot hold the run, but it can
    // tell the agent something, and this is where the agent reads it.
    $notes = $facade->takeHookNotes();
    if ($notes !== []) {
      $document['hooks'] = $notes;
    }
    $this->say($this->encode($document));

    // A paused run has not failed; it is waiting. Only a genuine failure
    // gets a non-zero exit, so a pair-mode pause does not break a script
    // that treats non-zero as broken. Retryable and terminal failures share
    // the exit code — the difference lives in the envelope's
    // retries.exhausted, where a caller can actually act on it.
    // Blocked is non-zero too — the run did not advance — but the envelope's
    // own word is what tells a reader whether to fix and re-run or to reset.
    // So is Returned: the fast flow sent the run back to code, and the work
    // named in `blocked` is still to do. Deferred moved on, so it exits 0,
    // and the envelope's `loop` names the follow-ups it wrote.
    return in_array($outcome->outcome, [Outcome::Failed, Outcome::Blocked, Outcome::Returned], TRUE)
      ? self::EXIT_RUN_FAILED
      : self::EXIT_OK;
  }

  /**
   * Changes the open run's lead: `lead human-led|autonomous`.
   *
   * Anyone may make a run human-led; only the operator's terminal may make
   * one autonomous (owner, 2026-10-20).
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments.
   *
   * @return int
   *   The exit code.
   */
  private function lead(string $projectRoot, array $argv): int {
    $lead = $argv[1] ?? '';
    if (!in_array($lead, RunState::LEADS, TRUE)) {
      $this->fail('lead takes human-led or autonomous: droost workflow:lead human-led');
      return self::EXIT_USAGE;
    }
    if ($lead === RunState::LEAD_AUTONOMOUS && !$this->operatorTerminal() && !$this->approvedInSession($projectRoot, $argv)) {
      $this->fail($this->noTerminalRefusal('lead autonomous', $argv));
      return self::EXIT_USAGE;
    }
    $state = $this->facade($projectRoot)->lead($projectRoot, $lead);
    $this->say(sprintf('lead: %s — %s', $state->lead, $state->lead === RunState::LEAD_HUMAN
      ? 'the complete hold is answered from the operator\'s terminal'
      : 'the agent may answer every hold, complete\'s included'));
    return self::EXIT_OK;
  }

  /**
   * Answers a paused run.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments.
   *
   * @return int
   *   The exit code.
   */
  private function answer(string $projectRoot, array $argv): int {
    // `--project=…` is consumed by dispatch() for every verb, and this one
    // joined the whole tail into the answer — so a run answered with
    // `answer "stop here" --project=/path` recorded
    // `stop here --project=/private/tmp/…` as what the human said. The record
    // of a human's decision is the one string in a run that has to be theirs.
    //
    // Plan's test choices (`tests.ask`) ride as flags, so they never join the
    // answer either: `--unit-tests=yes|no`, `--save-spec=yes|no`.
    $tests = NULL;
    $words = [];
    foreach (array_slice($argv, 1) as $word) {
      if (str_starts_with($word, '--project=')) {
        continue;
      }
      if (preg_match('/^--(unit-tests|save-spec)=(yes|no)$/', $word, $m) === 1) {
        $tests ??= ['unit' => FALSE, 'spec' => FALSE];
        $tests[$m[1] === 'unit-tests' ? 'unit' : 'spec'] = $m[2] === 'yes';
        continue;
      }
      if (str_starts_with($word, '--unit-tests') || str_starts_with($word, '--save-spec')) {
        $this->fail(sprintf('%s takes yes or no: --unit-tests=yes|no, --save-spec=yes|no', $word));
        return self::EXIT_USAGE;
      }
      $words[] = $word;
    }
    $text = trim(implode(' ', $words));
    if ($text === '') {
      $this->fail('answer needs the answer: droost workflow:answer "yes"');
      return self::EXIT_USAGE;
    }
    $facade = $this->facade($projectRoot);
    $outcome = $facade->answer($projectRoot, $text, $this->operatorTerminal() ? 'terminal' : 'agent', $tests);
    // An answer that moves the run fires the next phase's hooks: say what they
    // said, as `run` does.
    foreach ($facade->takeHookNotes() as $note) {
      $this->say(sprintf('hook %s (%s)%s: %s', $note['event'], $note['file'], $note['ok'] ? '' : ' FAILED', $note['note']));
    }
    $phase = $outcome->state->currentPhase;
    // Answering IS the check-in the pause was for, so the run moved on;
    // say where it now stands rather than a bare acknowledgment.
    //
    // Unless the answer ENDED it. A human told the ceiling "stop here — this is
    // stuck", the phase was failed, and this line said `answered — now at
    // code`, which reads as "carry on". The one place the product asks somebody
    // for a judgement then reported their judgement back as though it had not
    // been made.
    if ($outcome->outcome === Outcome::Failed && $phase !== NULL) {
      $this->say(sprintf(
        'answered — the run is STOPPED at %s on your word, not on a gate. '
        . 'Nothing further will advance it. `droost workflow:evidence` renders '
        . 'what it had measured; `droost workflow:reset --force` archives it '
        . 'once you know what made it stick.',
        $phase->value,
      ));

      return self::EXIT_RUN_FAILED;
    }
    // OR DID NOT MOVE IT. The facade declined to advance because a check is
    // still blocked, and this line was chosen from the phase alone — so it
    // said `answered — now at plan`, exit 0, exactly what an advance says. An
    // agent cannot tell "advanced" from "still here" from that, and one ran
    // forty-three identical cycles trying. A held phase is a non-zero exit
    // with the reason on stderr, which is this surface's whole contract.
    if ($outcome->outcome === Outcome::Blocked && $phase !== NULL && ($outcome->blocked[0]['check'] ?? '') === 'answer_declined') {
      // The person said no. The run stays, and the surface says whose word
      // holds it: an advance and a refusal must not print the same line.
      $this->fail(sprintf(
        'answered — still at %s, on your word: %s. Nothing advanced. Do what it asks, then '
        . '`droost workflow:run`: the hold is asked again.',
        $phase->value,
        $outcome->blocked[0]['why'],
      ));

      return self::EXIT_RUN_FAILED;
    }
    if ($outcome->outcome === Outcome::Blocked && $phase !== NULL) {
      $held = count($outcome->blocked);
      $this->fail(sprintf(
        'answered — still at %s. %d check%s hold%s the phase, and an answer '
        . 'does not change what a check found:',
        $phase->value,
        $held,
        $held === 1 ? '' : 's',
        $held === 1 ? 's' : '',
      ));
      foreach ($outcome->blocked as $row) {
        $this->fail(sprintf(
          '  %s [%s]: %s%s',
          $row['check'],
          $row['fault'],
          $row['why'],
          $row['remedy'] !== '' ? ' — ' . $row['remedy'] : '',
        ));
      }
      $this->fail(
        'Clear what they name and answer again, or `answer "stop here"` to end '
        . 'the run on your word. `droost workflow:evidence` renders every row.',
      );

      return self::EXIT_RUN_FAILED;
    }
    $this->say($phase === NULL
      ? 'answered — the run completed'
      : 'answered — now at ' . $phase->value);
    $tests = $outcome->state->tests;
    if (isset($tests['unit'], $tests['spec']) && $phase === Phase::Code && ($tests['at'] ?? '') !== '') {
      $this->say(sprintf(
        'tests (%s): %s; %s. The work is checked in the browser at code either way.',
        is_string($tests['by'] ?? NULL) ? $tests['by'] : 'default',
        $tests['unit'] ? 'unit tests written and run' : 'no unit tests',
        $tests['spec'] ? 'the browser check saved as a Playwright spec' : 'no saved Playwright spec',
      ));
    }
    return self::EXIT_OK;
  }

  /**
   * Uses a human's session approval of an operator script's command.
   *
   * `approval --consume -- <command>`: a project's operator-only script (its
   * `operator_only` in droost.yml) calls it to learn whether a human approved
   * this exact command in the session (OperatorApproval), and spends it.
   * Exit 0 when one stood, 1 when none did.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments.
   *
   * @return int
   *   The exit code.
   */
  private function approval(string $projectRoot, array $argv): int {
    $at = array_search('--', $argv, TRUE);
    if (!in_array('--consume', $argv, TRUE) || $at === FALSE || count($argv) <= $at + 1) {
      $this->fail('Usage: droost workflow:approval --consume -- <the command as approved>');
      return self::EXIT_USAGE;
    }
    $command = implode(' ', array_slice($argv, $at + 1));
    if (OperatorApproval::spend($projectRoot, $command, 'script', time())) {
      $this->say('approved in the session: ' . $command);
      return self::EXIT_OK;
    }
    $this->fail('No standing approval for: ' . $command);
    return self::EXIT_RUN_FAILED;
  }

  /**
   * Swaps the run's mode.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments.
   *
   * @return int
   *   The exit code.
   */
  private function swap(string $projectRoot, array $argv): int {
    $name = $argv[1] ?? '';
    $mode = Mode::resolve($name);
    if ($mode === NULL) {
      $this->fail(sprintf(
        'swap needs a mode (%s), got "%s"',
        implode(' or ', Mode::names()),
        $name,
      ));
      return self::EXIT_USAGE;
    }
    // TO AGENTIC IS A LOOSENING (F-461): it clears the question the run is
    // waiting on and runs the rest without stopping, and starting a run that
    // way already needs the operator's proof. To interactive is a tightening
    // and needs nobody's.
    if ($mode === Mode::Agentic && !$this->operatorTerminal() && !$this->approvedInSession($projectRoot, $argv)) {
      $this->fail($this->noTerminalRefusal('swap', $argv));
      return self::EXIT_USAGE;
    }
    $this->facade($projectRoot)->swap($projectRoot, $mode);
    $this->say('swapped to ' . $mode->value);
    return self::EXIT_OK;
  }

  /**
   * Records a seeker inspection: from a file named, or from standard input.
   *
   * `seeker-report <spec-or-section.md>` reads the file, and the ledger is its
   * LAST `## Seeker Inspection` section. With no file it reads stdin, and
   * refuses rather than waits when stdin is a terminal: given a file it once
   * ignored, it blocked on an open stdin for good (F-318).
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The verb's arguments: an optional file.
   *
   * @return int
   *   The exit code.
   */
  private function seekerReport(string $projectRoot, array $argv = []): int {
    $usage = 'seeker-report reads the ledger from a file or from stdin: '
      . 'droost workflow:seeker-report droost/droost-workflow/spec-<slug>.md, or '
      . 'droost workflow:seeker-report < section.md';
    $files = array_values(array_filter(array_slice($argv, 1), static fn (string $word): bool => !str_starts_with($word, '--')));
    if (count($files) > 1) {
      $this->fail($usage . ' (one file).');
      return self::EXIT_USAGE;
    }
    if ($files !== []) {
      $path = str_starts_with($files[0], '/') ? $files[0] : rtrim($projectRoot, '/') . '/' . $files[0];
      $text = is_file($path) ? (string) @file_get_contents($path) : '';
      if ($text === '') {
        $this->fail(sprintf('seeker-report: %s is not a readable file. %s', $files[0], $usage));
        return self::EXIT_USAGE;
      }
    }
    elseif ($this->in !== NULL) {
      $text = ($this->in)();
    }
    elseif (function_exists('posix_isatty') && @posix_isatty(\STDIN)) {
      $this->fail($usage . ' (stdin is a terminal, so there is nothing to read).');
      return self::EXIT_USAGE;
    }
    else {
      $text = (string) stream_get_contents(\STDIN);
    }
    if (trim($text) === '') {
      $this->fail($usage);
      return self::EXIT_USAGE;
    }
    $facade = $this->facade($projectRoot);
    $before = self::awaiting($facade->status($projectRoot));
    $record = $facade->recordSeeker($projectRoot, $text);
    $this->say($this->encode($record));
    // A run paused at a hold is released by a new inspection: the next
    // `run` re-runs the phase's gates and holds again. Say so, rather than
    // leave `answer` to report that nothing is waiting (F-319).
    $after = self::awaiting($facade->status($projectRoot));
    if ($before !== NULL && $after === NULL) {
      $this->fail('seeker-report: the run was paused, waiting for an answer; recording the inspection released that hold. `droost workflow:run` re-runs the phase\'s gates and holds again.');
    }
    // Recording findings is a SUCCESSFUL report — the run's advance is
    // where a dirty inspection bites, not here.
    return self::EXIT_OK;
  }

  /**
   * What a status report's run is waiting on, or NULL when it waits on nothing.
   *
   * @param array<string, mixed> $status
   *   The facade's status.
   *
   * @return array<mixed>|null
   *   The awaiting record.
   */
  private static function awaiting(array $status): ?array {
    $run = $status['run'] ?? NULL;
    $awaiting = is_array($run) ? ($run['awaiting'] ?? NULL) : NULL;

    return is_array($awaiting) ? $awaiting : NULL;
  }

  /**
   * Declares a route: `declare-route <path> [options] [reason]`.
   *
   * Options: `--status=403`, and for a page `--kind=` and `--owner=`, with
   * `--except=` where it breaks the owner's rules.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The verb's arguments.
   *
   * @return int
   *   The exit code.
   */
  private function declareRoute(string $projectRoot, array $argv): int {
    // `--status=403`, `--kind=`, `--owner=` and `--except=` may sit anywhere
    // after the verb; everything else is the path and then the reason, in
    // that order.
    $status = 200;
    $page = ['kind' => NULL, 'owner' => NULL, 'except' => NULL];
    $words = [];
    foreach (array_slice($argv, 1) as $word) {
      if (preg_match('/^--status=(\d{3})$/', $word, $m) === 1) {
        $status = (int) $m[1];
        continue;
      }
      if (preg_match('/^--(kind|owner|except)=(.*)$/s', $word, $m) === 1) {
        $page[$m[1]] = trim($m[2]) === '' ? NULL : trim($m[2]);
        continue;
      }
      $words[] = $word;
    }
    $path = $words[0] ?? '';
    if ($path === '') {
      $this->fail('declare-route needs the path: declare-route /rinks "the new listing", or declare-route /admin/content/x --status=403 "editors only"');
      return self::EXIT_USAGE;
    }
    $declared = $this->facade($projectRoot)->declareRoute(
      $projectRoot,
      $path,
      ($words[1] ?? '') === '' ? NULL : $words[1],
      $status,
      $page['kind'],
      $page['owner'],
      $page['except'],
    );
    $this->say(sprintf(
      'route: %s%s%s — %d declared in this run',
      $path,
      match (TRUE) {
        $status === 200 => '',
        in_array($status, RenderedRoutes::REDIRECTS, TRUE) => sprintf(' (must redirect an anonymous visitor with %d)', $status),
        in_array($status, RenderedRoutes::ABSENT, TRUE) => sprintf(' (must not be served to an anonymous visitor yet: %d)', $status),
        in_array($status, RenderedRoutes::OTHER_METHOD, TRUE) => sprintf(' (takes another method: an anonymous GET gets %d)', $status),
        default => sprintf(' (must refuse an anonymous visitor with %d)', $status),
      },
      $page['kind'] === NULL ? '' : sprintf(' — a %s, built as %s%s', $page['kind'], $page['owner'], $page['except'] === NULL ? '' : ' (an exception: ' . $page['except'] . ')'),
      is_array($declared['routes'] ?? NULL) ? count($declared['routes']) : 0,
    ));

    return self::EXIT_OK;
  }

  /**
   * Refuses a verb whose sentence arrived as more words than it takes.
   *
   * A verb that keeps its first words and drops the rest records the wrong
   * thing and exits 0. A launcher that loses the quoting (DDEV's custom
   * commands join arguments into one bash -c string) turned "When an account
   * node is saved …" into the criterion "When" (F-316). Every positional
   * argument past the last one the verb takes is refused, naming the cause.
   *
   * @param string $verb
   *   The verb.
   * @param list<string> $argv
   *   The verb and its arguments.
   * @param int $takes
   *   How many positional arguments the verb takes.
   * @param string $example
   *   A correctly quoted call.
   *
   * @return bool
   *   TRUE when refused.
   */
  private function splitSentence(string $verb, array $argv, int $takes, string $example): bool {
    $positional = array_values(array_filter(array_slice($argv, 1), static fn (string $word): bool => !str_starts_with($word, '--')));
    if (count($positional) <= $takes) {
      return FALSE;
    }
    $this->fail(sprintf(
      '%s takes %d argument(s) and got %d: "%s". A sentence arrived split into words, so nothing was recorded. Quote it (%s); if it was quoted, the launcher dropped the quoting: on DDEV use `ddev exec --raw -- php tools/droost/vendor/bin/droost …`, or a custom command with `## ExecRaw: true`.',
      $verb,
      $takes,
      count($positional),
      implode('" "', $positional),
      $example,
    ));

    return TRUE;
  }

  /**
   * Declares a criterion: `declare-criterion <ref> <statement>`.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The verb's arguments.
   *
   * @return int
   *   The exit code.
   */
  private function declareCriterion(string $projectRoot, array $argv): int {
    if ($this->splitSentence('declare-criterion', $argv, 2, 'declare-criterion AC-1 "the listing shows every published rink"')) {
      return self::EXIT_USAGE;
    }
    $ref = $argv[1] ?? '';
    $statement = $argv[2] ?? '';
    if ($ref === '' || $statement === '') {
      $this->fail(
        'declare-criterion needs a ref and a statement: declare-criterion '
        . 'AC-1 "the listing shows every published rink"',
      );
      return self::EXIT_USAGE;
    }
    $this->facade($projectRoot)->declareCriterion($projectRoot, $ref, $statement);
    $this->say('criterion: ' . $ref);

    return self::EXIT_OK;
  }

  /**
   * Prints the run's criteria with their proofs: `criteria [--json]`.
   *
   * What the seeker reads to judge whether each criterion was checked, and
   * when: a proof is the agent's own record, and its time is what a later
   * edit is compared with.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The verb's arguments.
   *
   * @return int
   *   The exit code.
   */
  private function criteria(string $projectRoot, array $argv): int {
    $criteria = $this->facade($projectRoot)->criteria($projectRoot);
    if (in_array('--json', $argv, TRUE)) {
      $this->say($this->encode(['criteria' => $criteria]));
      return self::EXIT_OK;
    }
    if ($criteria === []) {
      $this->say('No criterion is declared for this run.');
      return self::EXIT_OK;
    }
    foreach ($criteria as $criterion) {
      $this->say(sprintf(
        '%s  %s%s',
        $criterion['ref'],
        $criterion['statement'],
        $criterion['verified_by'] === NULL
          ? '  [not checked]'
          : sprintf('  [checked %s, in %s: %s]', $criterion['verified_at'] ?? '?', $criterion['phase'], $criterion['verified_by']),
      ));
      // What this run changed after the proof was recorded (F-289).
      if ($criterion['changed_after'] !== NULL && $criterion['changed_after'] !== []) {
        $this->say('    changed after this proof: ' . implode(', ', $criterion['changed_after']));
      }
    }

    return self::EXIT_OK;
  }

  /**
   * Records a proof: `verify-criterion <ref> <what proves it> [--outcome=…]`.
   *
   * `--outcome=partly` or `--outcome=failed` records a proof that did not
   * hold, which counts the criterion unverified (F-357); `proven` is the
   * default.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The verb's arguments.
   *
   * @return int
   *   The exit code.
   */
  private function verifyCriterion(string $projectRoot, array $argv): int {
    if ($this->splitSentence('verify-criterion', $argv, 2, 'verify-criterion AC-1 "RinkListTest::testEveryPublished"')) {
      return self::EXIT_USAGE;
    }
    $words = array_values(array_filter(array_slice($argv, 1), static fn (string $word): bool => !str_starts_with($word, '--')));
    $ref = $words[0] ?? '';
    $by = $words[1] ?? '';
    $outcome = 'proven';
    foreach ($argv as $argument) {
      if (str_starts_with($argument, '--outcome=')) {
        $outcome = substr($argument, strlen('--outcome='));
      }
    }
    if ($ref === '' || $by === '') {
      $this->fail(
        'verify-criterion needs a ref and what proves it: verify-criterion '
        . 'AC-1 "RinkListTest::testEveryPublished" [--outcome=proven|partly|failed]',
      );
      return self::EXIT_USAGE;
    }
    $this->facade($projectRoot)->verifyCriterion($projectRoot, $ref, $by, $outcome);
    $this->say($outcome === 'proven'
      ? sprintf('verified: %s by %s', $ref, $by)
      : sprintf('recorded: %s %s by %s, so it counts as unverified', $ref, $outcome, $by));

    return self::EXIT_OK;
  }

  /**
   * Records a note: `declare-note <kind> <subject> [detail]`.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The verb's arguments.
   *
   * @return int
   *   The exit code.
   */
  private function declareNote(string $projectRoot, array $argv): int {
    if ($this->splitSentence('declare-note', $argv, 3, 'declare-note grounding "Drupal\\node\\Entity\\Node" "the entity the listing reads"')) {
      return self::EXIT_USAGE;
    }
    $kind = $argv[1] ?? '';
    $subject = $argv[2] ?? '';
    if ($kind === '' || $subject === '') {
      $this->fail(
        'declare-note needs a kind and a subject: declare-note grounding '
        . '"Drupal\\node\\Entity\\Node" "the entity the listing reads"',
      );
      return self::EXIT_USAGE;
    }
    $this->facade($projectRoot)->declareNote(
      $projectRoot,
      $kind,
      $subject,
      ($argv[3] ?? '') === '' ? NULL : $argv[3],
    );
    $this->say(sprintf('note: %s %s', $kind, $subject));

    return self::EXIT_OK;
  }

  /**
   * Records the agent's declared browser capability.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments.
   *
   * @return int
   *   The exit code.
   */
  private function declareBrowser(string $projectRoot, array $argv): int {
    $word = $argv[1] ?? '';
    if ($word === '') {
      $this->fail(
        'declare-browser needs the capability: playwright-mcp, native or '
        . 'none',
      );
      return self::EXIT_USAGE;
    }
    $this->facade($projectRoot)->declareBrowser($projectRoot, $word);
    $this->say('browser: ' . $word);
    return self::EXIT_OK;
  }

  /**
   * Runs one phase's gates outside any run, and keeps nothing.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments: --json for the machine-readable result, --phase=<phase>
   *   for a phase other than test, --base=<ref> to read what changed since a
   *   commit, --skip=<gate,…> to leave gates out.
   *
   * @return int
   *   The exit code: 0 when no gate blocks, 1 when one does.
   */
  private function gate(string $projectRoot, array $argv): int {
    $json = FALSE;
    $phase = Phase::Test;
    $base = NULL;
    $skip = [];
    foreach (array_slice($argv, 1) as $argument) {
      if ($argument === '--json') {
        $json = TRUE;
      }
      elseif (str_starts_with($argument, '--skip=')) {
        $skip = array_values(array_filter(array_map('trim', explode(',', substr($argument, 7)))));
      }
      elseif (str_starts_with($argument, '--base=')) {
        $base = substr($argument, 7);
      }
      elseif (str_starts_with($argument, '--phase=')) {
        $phase = Phase::tryFrom(substr($argument, 8));
        // Plan runs no gates by design, so asking for it would pass on nothing.
        if ($phase === NULL || $phase === Phase::Plan) {
          $this->fail(sprintf('gate: unknown phase "%s" (code, test or complete).', substr($argument, 8)));
          return self::EXIT_USAGE;
        }
      }
      else {
        $this->fail(sprintf('gate: unknown argument "%s" (accepted: --json, --phase=<phase>, --base=<ref>, --skip=<gate,…>).', $argument));
        return self::EXIT_USAGE;
      }
    }
    // Nothing is recorded, but every gate runs for real: say so where it
    // reaches the site (a browser suite can leave state behind), before it
    // does.
    $browser = WorkflowConfig::load($projectRoot)->resolvedGates()['playwright'] ?? NULL;
    if ($phase !== Phase::Code && !in_array('playwright', $skip, TRUE) && is_array($browser) && ($browser['on'] ?? FALSE) === TRUE) {
      $this->fail(sprintf(
        'gate: playwright runs the browser suite against the site at %s%s. Nothing is recorded, but the suite runs for real; --skip=playwright leaves it out.',
        $phase->value,
        $base === NULL ? ' (with no --base the scope is unknown, so the WHOLE suite)' : '',
      ));
    }
    $result = $this->facade($projectRoot)->gates($projectRoot, $phase, $base, $skip);
    if ($json) {
      $this->say($this->encode($result));
    }
    else {
      foreach ($result['gates'] as $gate) {
        $this->say(sprintf('%-8s %s: %s', $gate['outcome'], $gate['gate'], $gate['summary']));
      }
      $this->say(sprintf(
        '%s: %s gates at preset %s, outside any run',
        $result['passed'] ? 'PASSED' : 'FAILED',
        $result['phase'],
        $result['preset'],
      ));
    }

    return $result['passed'] ? self::EXIT_OK : self::EXIT_RUN_FAILED;
  }

  /**
   * Runs the ticket's browser specs and records the run.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return int
   *   The exit code: non-zero when the run did not pass.
   */
  private function specs(string $projectRoot): int {
    $recorded = $this->facade($projectRoot)->recordSpecs($projectRoot);
    $this->say($this->encode($recorded));

    return ($recorded['result']['status'] ?? NULL) === GateStatus::Passed->value
      ? self::EXIT_OK
      : self::EXIT_RUN_FAILED;
  }

  /**
   * Says which changed files of custom code no completed run accounts for.
   *
   * `audit --since=<commit> [--json]`. Exit 0 when every change belongs to a
   * completed run, 1 when one does not.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The verb's arguments.
   *
   * @return int
   *   The exit code.
   */
  private function audit(string $projectRoot, array $argv): int {
    $since = NULL;
    foreach (array_slice($argv, 1) as $argument) {
      if (str_starts_with($argument, '--since=')) {
        $since = substr($argument, 8);
      }
    }
    if ($since === NULL || $since === '') {
      $this->fail('audit needs the commit to count changes from: audit --since=<commit>, for example '
        . '--since=$(git merge-base origin/main HEAD) for a branch, or a release tag.');
      return self::EXIT_USAGE;
    }
    try {
      $audit = $this->facade($projectRoot)->audit($projectRoot, $since);
    }
    catch (\InvalidArgumentException $e) {
      $this->fail($e->getMessage());
      return self::EXIT_USAGE;
    }
    $exit = $audit['result'] === 'covered' ? self::EXIT_OK : self::EXIT_RUN_FAILED;
    if (in_array('--json', $argv, TRUE)) {
      $this->say($this->encode($audit));
      return $exit;
    }
    $this->say(sprintf(
      'Since %s (%s): %d file(s) of custom code changed. %d belong to a completed run, %d to a run still open, %d to no completed run.',
      $audit['since']['ref'],
      substr($audit['since']['commit'], 0, 10),
      $audit['files'],
      count($audit['covered']),
      count($audit['in_progress']),
      count($audit['uncovered']),
    ));
    if ($audit['uncovered'] !== []) {
      $this->say('');
      $this->say('No completed run accounts for:');
      foreach ($audit['uncovered'] as $row) {
        $named = array_map(static fn (array $run): string => $run['run'] . ' (' . $run['state'] . ')', $row['named_by']);
        $this->say(sprintf(
          '  %s  [%s]%s',
          $row['file'],
          $row['change'],
          $named === [] ? '  no run names this file' : '  named by ' . implode(', ', $named) . ', none open and completed for this change',
        ));
      }
    }
    if ($audit['in_progress'] !== []) {
      $this->say('');
      $this->say('In a run that has not completed:');
      foreach ($audit['in_progress'] as $row) {
        $this->say(sprintf('  %s  %s (%s)', $row['file'], $row['run'], $row['by']));
      }
    }
    if ($audit['covered'] !== []) {
      $this->say('');
      $this->say('In a completed run:');
      foreach ($audit['covered'] as $row) {
        $this->say(sprintf('  %s  %s (%s)', $row['file'], $row['run'], $row['by']));
      }
    }

    return $exit;
  }

  /**
   * Records what this phase will change, and what will cover it.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments: --files=a,b --tests=c,d --type=<work type>; the first
   *   two are repeatable.
   *
   * @return int
   *   The exit code.
   */
  private function declareChanges(string $projectRoot, array $argv): int {
    $files = [];
    $tests = [];
    $type = NULL;
    $workItem = NULL;
    foreach (array_slice($argv, 1) as $argument) {
      if (str_starts_with($argument, '--files=')) {
        $files[] = substr($argument, 8);
      }
      elseif (str_starts_with($argument, '--tests=')) {
        $tests[] = substr($argument, 8);
      }
      elseif (str_starts_with($argument, '--type=')) {
        $type = substr($argument, 7);
      }
      elseif (str_starts_with($argument, '--work-item=')) {
        $workItem = substr($argument, 12);
      }
    }
    try {
      $declared = $this->facade($projectRoot)->declareChanges($projectRoot, $files, $tests, $type, $workItem);
    }
    catch (\InvalidArgumentException $e) {
      $this->fail($e->getMessage());
      return self::EXIT_USAGE;
    }
    $this->say(sprintf(
      'declared: %d file(s), %d test(s)%s',
      count($declared['files']),
      count($declared['tests']),
      $declared['type'] === NULL ? '' : ', type ' . $declared['type'],
    ));

    return self::EXIT_OK;
  }

  /**
   * Records the host task surface the session can drive.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments.
   *
   * @return int
   *   The exit code.
   */
  private function declareTasks(string $projectRoot, array $argv): int {
    $word = $argv[1] ?? '';
    if ($word === '') {
      $this->fail(sprintf(
        'declare-tasks needs the surface: %s',
        implode(', ', RunState::TASK_SURFACES),
      ));
      return self::EXIT_USAGE;
    }
    $facade = $this->facade($projectRoot);
    $facade->declareTasks($projectRoot, $word);
    $this->say('tasks: ' . $word);
    // WHAT THAT HOST IS HELD BY, said where it is declared. Codex is walled
    // by the guard only once a person has trusted its hooks, and a run that
    // believed otherwise would report a discipline nothing was keeping.
    if ($word === 'codex') {
      $run = $facade->status($projectRoot)['run'] ?? NULL;
      $enforcement = is_array($run) ? ($run['enforcement'] ?? NULL) : NULL;
      if (is_array($enforcement) && is_string($enforcement['effective'] ?? NULL) && is_string($enforcement['reason'] ?? NULL)) {
        $this->say('enforcement: ' . $enforcement['effective'] . ' (' . $enforcement['reason'] . ')');
      }
    }
    return self::EXIT_OK;
  }

  /**
   * Renders the run's evaluation from the evidence store.
   *
   * Filling one of these by hand took six files and several hours, and what it
   * produced was a person's reading of a record they could not query. This is
   * the record reading itself out.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments: --run=<id>, --write[=<path>], --full.
   *
   * @return int
   *   The exit code.
   */
  private function evidence(string $projectRoot, array $argv): int {
    $runId = NULL;
    $writeTo = NULL;
    $full = in_array('--full', $argv, TRUE);
    foreach ($argv as $arg) {
      if (str_starts_with($arg, '--run=')) {
        $runId = substr($arg, 6);
      }
      if ($arg === '--write') {
        $writeTo = '';
      }
      if (str_starts_with($arg, '--write=')) {
        $writeTo = substr($arg, 8);
      }
    }

    // An empty --write means "you name it": the facade knows the resolved run
    // id and this does not. The default lands under droost/evidence/ because
    // that path is deliberately NOT covered by the ignore rule — the SQLite
    // file stays out of git (binary, unresolvable conflicts on concurrent
    // runs) and the rendered digest is the review artefact.
    $result = $this->facade($projectRoot)->evidence($projectRoot, $runId, $writeTo, $full);

    if ($result['written_to'] !== NULL) {
      $this->say(sprintf('Evaluation for %s written to %s', $result['run_id'], $result['written_to']));
      return self::EXIT_OK;
    }
    $this->say($result['markdown']);

    return self::EXIT_OK;
  }

  /**
   * Clears a finished run so the next one can start.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments.
   *
   * @return int
   *   The exit code.
   */
  private function reset(string $projectRoot, array $argv): int {
    if ($this->unknownOption('reset', $argv, ['--force'])) {
      return self::EXIT_USAGE;
    }
    $force = in_array('--force', $argv, TRUE);
    $facade = $this->facade($projectRoot);
    $archived = $facade->reset($projectRoot, $force);
    $this->say('run cleared — record archived to ' . $archived);
    $spec = $facade->lastResetSpec();
    if ($spec !== NULL) {
      $this->say(sprintf(
        'its spec moved too: %s → %s. To work the same ticket again, put it back (cp %s %s) or name it: droost workflow:run --spec=%s',
        $spec['from'],
        $spec['to'],
        $spec['to'],
        $spec['from'],
        $spec['to'],
      ));
    }
    return self::EXIT_OK;
  }

  /**
   * The adoption baseline: the bill, the record, or a write.
   *
   * `--status` and `--measure` are read-only and anyone's to ask. A write
   * (first, or `--refresh`, or `--refresh --grow --reason=…`) is the
   * operator's act, and takes a terminal or the dialog's approval as bypass
   * does (F-460). It used to have no check of its own.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments.
   *
   * @return int
   *   The exit code.
   */
  private function baseline(string $projectRoot, array $argv): int {
    $takes = ['--status', '--measure', '--refresh', '--grow', '--reason', '--commit', '--from-here'];
    if ($this->unknownOption('baseline', $argv, $takes)) {
      return self::EXIT_USAGE;
    }
    $flags = array_slice($argv, 1);
    if (in_array('--status', $flags, TRUE)) {
      $this->say($this->encode($this->facade($projectRoot)->baselineStatus($projectRoot)));
      return self::EXIT_OK;
    }
    if (in_array('--measure', $flags, TRUE)) {
      $this->say($this->encode($this->facade($projectRoot)->baselineMeasure($projectRoot)));
      return self::EXIT_OK;
    }
    // A WRITE IS THE OPERATOR'S (F-460). The usage and docs/guard.md said
    // every operator command refuses without a terminal, and this one did
    // not: only the guard stood before it, so on a host with no hook an
    // agent rewrote the inherited debt it is measured against. The guard
    // used to spend the approval because nothing here asked; it reads it
    // now and this spends it, as for bypass.
    if (!$this->operatorTerminal() && !$this->approvedInSession($projectRoot, $argv)) {
      $this->fail($this->noTerminalRefusal('baseline', $argv));
      return self::EXIT_USAGE;
    }
    $reason = NULL;
    foreach ($flags as $flag) {
      if (str_starts_with($flag, '--reason=')) {
        $reason = substr($flag, strlen('--reason='));
      }
    }
    $written = $this->facade($projectRoot)->baselineWrite(
      $projectRoot,
      in_array('--refresh', $flags, TRUE),
      in_array('--grow', $flags, TRUE),
      $reason,
      in_array('--commit', $flags, TRUE),
      in_array('--from-here', $flags, TRUE),
    );
    $this->say($this->encode($written));
    return self::EXIT_OK;
  }

  /**
   * Takes the pack back out.
   *
   * The operator's (F-459): it takes the guard's hooks out of the harness,
   * and it ran from an agent's shell with no terminal and no yes. The same
   * two proofs bypass takes.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The verb and its arguments, for the approval.
   *
   * @return int
   *   The exit code.
   */
  private function uninstall(string $projectRoot, array $argv): int {
    if ($this->unknownOption('uninstall', $argv, [])) {
      return self::EXIT_USAGE;
    }
    if (!$this->operatorTerminal() && !$this->approvedInSession($projectRoot, $argv)) {
      $this->fail($this->noTerminalRefusal('uninstall', $argv));
      return self::EXIT_USAGE;
    }
    $this->say($this->facade($projectRoot)->uninstall($projectRoot)->summary());
    return self::EXIT_OK;
  }

  /**
   * Grants or clears the require_run bypass. The operator's, not the agent's.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments; `--off` clears instead of granting.
   *
   * @return int
   *   The exit code.
   */
  private function bypass(string $projectRoot, array $argv): int {
    if ($this->unknownOption('bypass', $argv, ['--off'])) {
      return self::EXIT_USAGE;
    }
    $flags = array_slice($argv, 1);
    $facade = $this->facade($projectRoot);
    // Clearing re-arms the wall. A tightening needs no operator terminal,
    // for the same reason disarming a write gate does not: nobody has to be
    // protected from more enforcement.
    if (in_array('--off', $flags, TRUE)) {
      $cleared = $facade->clearBypass($projectRoot);
      // A grant that is there and could not be removed is a wall still
      // down. It was reported as "already armed" (F-491).
      if (!$cleared && is_file(rtrim($projectRoot, '/') . '/' . RunStateStore::resolveStateDir($projectRoot) . '/bypass.json')) {
        $this->fail('the bypass could not be removed, so it still stands and the wall is NOT armed: check the permissions on the state directory and its bypass.json, then run `droost workflow:bypass --off` again.');
        return self::EXIT_RUN_FAILED;
      }
      $this->say($cleared
        ? 'require_run bypass cleared — the wall is armed again.'
        : 'no bypass was granted — the wall was already armed.');
      return self::EXIT_OK;
    }
    $words = array_values(array_filter($flags, static fn (string $flag): bool => !str_starts_with($flag, '--')));
    if ($this->splitSentence('bypass', ['bypass', ...$words], 1, 'bypass "the reason, quoted"')) {
      return self::EXIT_USAGE;
    }
    $reason = '';
    foreach ($flags as $flag) {
      if (!str_starts_with($flag, '--')) {
        $reason = $flag;
        break;
      }
    }
    if (trim($reason) === '') {
      $this->fail('Usage: droost workflow:bypass "<why>" — the reason goes on the record. `--off` re-arms the wall.');
      return self::EXIT_USAGE;
    }
    if (!$this->operatorTerminal() && !$this->approvedInSession($projectRoot, $argv)) {
      $this->fail($this->noTerminalRefusal('bypass', $argv));
      return self::EXIT_USAGE;
    }
    $written = $facade->grantBypass($projectRoot, $reason, $this->approvedBy ?? 'terminal');
    $this->say(sprintf(
      'require_run bypass GRANTED (%s): %s. Ungoverned custom-code edits are '
      . 'allowed until you run: droost workflow:bypass --off',
      $written,
      trim($reason),
    ));
    $this->say(
      'NOTE: this drops the WHOLE require_run wall. To waive one blocking gate '
      . 'for the current run instead — the usual intent — use: '
      . 'droost workflow:gate-waive <gate> "<reason>".',
    );
    return self::EXIT_OK;
  }

  /**
   * Waives one gate for the rest of the current run. The operator's.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments: the gate, then the reason.
   *
   * @return int
   *   The exit code.
   */
  private function gateWaive(string $projectRoot, array $argv): int {
    $operands = array_values(array_filter(
      array_slice($argv, 1),
      static fn (string $word): bool => !str_starts_with($word, '--'),
    ));
    if ($this->splitSentence('gate-waive', ['gate-waive', ...$operands], 2, 'gate-waive phpcs "the reason, quoted"')) {
      return self::EXIT_USAGE;
    }
    $gate = $operands[0] ?? '';
    $reason = $operands[1] ?? '';
    if (trim($gate) === '' || trim($reason) === '') {
      $this->fail('Usage: droost workflow:gate-waive <gate> "<reason>" — both are required; the reason goes on the record.');
      return self::EXIT_USAGE;
    }
    if (!$this->operatorTerminal() && !$this->approvedInSession($projectRoot, $argv)) {
      $this->fail($this->noTerminalRefusal('gate-waive', $argv));
      return self::EXIT_USAGE;
    }
    $state = $this->facade($projectRoot)->waiveGate($projectRoot, $gate, $reason);
    $this->say(sprintf(
      'Gate "%s" WAIVED for run %s: %s. It renders as "waived" (never a pass) '
      . 'in every remaining phase and in the report; the waiver dies with the run.',
      $gate,
      $state->runId,
      trim($reason),
    ));
    return self::EXIT_OK;
  }

  /**
   * Reports the effort level, previews a move, or writes one.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments: an optional level, and `--preview`.
   *
   * @return int
   *   The exit code.
   */
  private function effort(string $projectRoot, array $argv): int {
    if ($this->unknownOption('effort', $argv, ['--preview'])) {
      return self::EXIT_USAGE;
    }
    $flags = array_slice($argv, 1);
    $level = '';
    foreach ($flags as $flag) {
      if (!str_starts_with($flag, '--')) {
        $level = $flag;
        break;
      }
    }
    // Reading is nobody's privilege, and neither is pricing a move: a bare
    // `effort` and `effort <level> --preview` write nothing, so the agent is
    // meant to run them — grounding the level it proposes is the point.
    if ($level === '') {
      $this->say($this->leverSummary($projectRoot));
      return self::EXIT_OK;
    }
    if (in_array('--preview', $flags, TRUE)) {
      $change = EffortSwitch::preview($projectRoot, $level);
      $this->say($change->moved()
        ? sprintf('preview: %s → %s would change, for the next run:', $change->previous, $change->level)
        : sprintf('preview: already %s — a move changes nothing', $change->level));
      foreach ($change->delta() as $line) {
        $this->say('  ' . $line);
      }
      return self::EXIT_OK;
    }
    if (!$this->operatorTerminal() && !$this->approvedInSession($projectRoot, $argv)) {
      $this->fail($this->noTerminalRefusal('effort', $argv));
      return self::EXIT_USAGE;
    }
    $change = EffortSwitch::apply($projectRoot, $level);
    $this->say($change->moved()
      ? sprintf('effort: %s → %s written to %s', $change->previous, $change->level, WorkflowConfig::FILENAME)
      : sprintf('effort: already %s — nothing to write', $change->level));
    if ($change->alias !== NULL) {
      $this->say(sprintf('  ("%s" is an alias of %s; the file teaches the canonical name)', $change->alias, $change->level));
    }
    $this->say('');
    $this->say($this->leverSummary($projectRoot));
    return self::EXIT_OK;
  }

  /**
   * Prints the run-event log, one event per line, as the log holds them.
   *
   * Raw lines, not re-encoded: each already is the JSON the schema
   * describes. Anyone's to read; a relay passes the last `seq` it saw as
   * `--after` and gets only what came since.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The verb, then `--after=<seq>` optionally.
   *
   * @return int
   *   The exit code.
   */
  private function events(string $projectRoot, array $argv): int {
    $after = 0;
    foreach (array_slice($argv, 1) as $arg) {
      if (str_starts_with($arg, '--after=')) {
        $value = substr($arg, 8);
        if (!ctype_digit($value)) {
          $this->fail('--after needs a sequence number: `events --after=12`.');
          return self::EXIT_USAGE;
        }
        $after = (int) $value;
      }
    }
    foreach ((new RunEventLog((new RunStateStore($projectRoot))->directory()))->lines($after) as $line) {
      $this->say($line);
    }
    return self::EXIT_OK;
  }

  /**
   * Prints the site's rules: the house rules and the page rules written.
   *
   * What the open run is held to (frozen when it began), or the lever
   * file's when no run is open. The seeker reads it: a house rule judged by
   * the seeker is checked against the diff, and a finding cites its id.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The verb, then `--json` for the document.
   *
   * @return int
   *   The exit code.
   */
  private function rules(string $projectRoot, array $argv): int {
    $state = (new RunStateStore($projectRoot))->load();
    $open = $state !== NULL && $state->currentPhase !== NULL;
    $rules = $open ? $state->rules : WorkflowConfig::load($projectRoot)->rules()->toArray();
    $house = is_array($rules['house'] ?? NULL) ? array_values(array_filter($rules['house'], 'is_array')) : [];
    $written = array_diff_key($rules, ['house' => TRUE]);
    $source = $open ? sprintf('as run %s holds them (frozen when it began)', $state->runId) : 'as droost/droost.yml writes them';
    if (in_array('--json', $argv, TRUE)) {
      $this->say((string) json_encode(['source' => $source, 'house' => $house, 'pages' => $written], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
      return self::EXIT_OK;
    }
    $this->say('House rules, ' . $source . ':');
    if ($house === []) {
      $this->say('  none (rules.house names no rule)');
    }
    $text = static fn (mixed $value, string $default): string => is_scalar($value) ? (string) $value : $default;
    foreach ($house as $rule) {
      $judge = ($rule['judge'] ?? '') === 'gate'
        ? sprintf('gate %s, %s', isset($rule['cmd']) ? 'cmd: ' . $text($rule['cmd'], '?') : $text($rule['check'] ?? NULL, '?'), $text($rule['mode'] ?? NULL, 'report'))
        : 'seeker';
      $this->say(sprintf('  %s [%s] %s', $text($rule['id'] ?? NULL, '?'), $judge, $text($rule['rule'] ?? NULL, '')));
    }
    $this->say('');
    $this->say('Page rules written (every kind not named keeps the site\'s case default; droost workflow:status resolves them):');
    if ($written === []) {
      $this->say('  none');
    }
    foreach ($written as $kind => $rule) {
      $this->say(sprintf('  %s: %s', $kind, (string) json_encode($rule, JSON_UNESCAPED_SLASHES)));
    }
    return self::EXIT_OK;
  }

  /**
   * Lists, shows, files and moves this project's tickets.
   *
   * `list`, `show` and `new` are anyone's: an agent files a follow-up in
   * backlog. `move` is the operator's, like `bypass`, because promoting work
   * is a person's call; the engine itself moves a bound ticket only to
   * in_progress and review.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The verb, then one of `list [--status=<s>]`, `show <id>`, `new
   *   --title=<t> [--type=<type>]` or `move <id> <state>`.
   *
   * @return int
   *   The exit code.
   */
  private function ticket(string $projectRoot, array $argv): int {
    $sub = $argv[1] ?? '';
    $positional = [];
    $options = [];
    foreach (array_slice($argv, 2) as $arg) {
      if (preg_match('/^--([a-z-]+)=(.*)$/s', $arg, $m) === 1) {
        $options[$m[1]] = $m[2];
      }
      elseif (!str_starts_with($arg, '--')) {
        $positional[] = $arg;
      }
    }
    if (!in_array($sub, ['list', 'show', 'new', 'move'], TRUE)) {
      $this->fail('ticket needs one of: list [--status=<state>], show <id>, new --title="…" [--type=<type>], move <id> <state>.');
      return self::EXIT_USAGE;
    }
    $source = $this->workItemSource($projectRoot);
    if ($source === NULL) {
      throw WorkItemError::noSource();
    }

    switch ($sub) {
      case 'list':
        $items = $source->list(isset($options['status']) && $options['status'] !== '' ? $options['status'] : NULL);
        $this->say($this->encode(['tickets' => array_map(static fn (WorkItem $item): array => $item->binding(), $items)]));
        return self::EXIT_OK;

      case 'show':
        if (!isset($positional[0])) {
          $this->fail('ticket show needs an id: `ticket show TICKET-12`.');
          return self::EXIT_USAGE;
        }
        $item = $source->get($positional[0]);
        if ($item === NULL) {
          throw WorkItemError::notFound($positional[0], 'this project\'s work-item source');
        }
        $this->say($this->encode($item->toArray()));
        return self::EXIT_OK;

      case 'new':
        $item = $source->create($options['title'] ?? '', $options['type'] ?? 'feature');
        $this->say($this->encode($item->binding()));
        return self::EXIT_OK;

      default:
        if ($source instanceof CockpitWorkItemSource) {
          throw WorkItemError::moveInTheCockpit();
        }
        if (count($positional) < 2) {
          $this->fail('ticket move needs an id and a state: `ticket move TICKET-12 done`.');
          return self::EXIT_USAGE;
        }
        if (!$this->operatorTerminal() && !$this->approvedInSession($projectRoot, $argv)) {
          $this->fail($this->noTerminalRefusal('ticket move', $argv));
          return self::EXIT_USAGE;
        }
        $item = $source->transition($positional[0], $positional[1], 'moved by the operator');
        $this->say($this->encode($item->binding()));
        return self::EXIT_OK;
    }
  }

  /**
   * The intake: plan a site from a design with the human, before any run.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The arguments: `intake`, the sub-verb, its options.
   *
   * @return int
   *   The exit code.
   */
  private function intake(string $projectRoot, array $argv): int {
    $sub = $argv[1] ?? '';
    $rest = array_slice($argv, 2);
    $options = [];
    $positional = [];
    foreach ($rest as $arg) {
      if (preg_match('/^--([a-z-]+)=(.*)$/s', $arg, $m) === 1) {
        $options[$m[1]] = $m[2];
      }
      elseif (!str_starts_with($arg, '--')) {
        $positional[] = $arg;
      }
    }
    $intake = new IntakeService($projectRoot, fn (): string => date('c'));
    // Approval is the agent's to run once the human has said yes (owner,
    // 2026-10-08): the skill asks through AskUserQuestion, whose answer the
    // guard records. Abandoning and recording an answer stay the operator's.
    // An option given to `answer` without `=` (`--via cockpit`) would leave
    // its value as the question: refuse it rather than record the wrong
    // answer, terminal or not.
    foreach ($sub === 'answer' ? $rest : [] as $arg) {
      if (str_starts_with($arg, '-') && preg_match('/^--via=/', $arg) !== 1) {
        $this->fail(sprintf('intake answer takes only --via=terminal|cockpit, with its "=": "%s" is not one.', $arg));
        return self::EXIT_USAGE;
      }
    }
    // A QUESTION AND AN ANSWER, EACH ONE ARGUMENT (F-491). The first two
    // words were taken and the rest dropped, so an answer that arrived
    // unquoted was recorded as one word of itself.
    if ($sub === 'answer' && count($positional) > 2) {
      $this->fail(sprintf(
        'intake answer takes a question and an answer and got %d words: "%s". A sentence arrived split into words, so nothing was recorded. Quote each (intake answer "the question" "the answer"); on DDEV use `ddev exec --raw -- php tools/droost/vendor/bin/droost …`, which keeps the quoting.',
        count($positional),
        implode(' ', $positional),
      ));
      return self::EXIT_USAGE;
    }
    if (in_array($sub, ['abandon', 'answer'], TRUE) && !$this->operatorTerminal() && !$this->approvedInSession($projectRoot, $argv)) {
      $this->fail($this->noTerminalRefusal('intake ' . $sub, $argv));
      return self::EXIT_USAGE;
    }
    switch ($sub) {
      case 'start':
        $state = $intake->start($options['request'] ?? '', $options['source'] ?? '');
        $this->say($this->encode(['intake' => $state->toArray()]));
        return self::EXIT_OK;

      case 'audit':
        $this->say($this->encode(['audit' => $intake->audit($rest)]));
        return self::EXIT_OK;

      case 'check':
        $findings = $intake->check();
        $this->say($this->encode([
          'ready' => $findings === [],
          'findings' => array_map(static fn (IntakeFinding $f): array => $f->toArray(), $findings),
        ]));
        return $findings === [] ? self::EXIT_OK : 1;

      case 'status':
        $this->say($this->encode($intake->status()));
        return self::EXIT_OK;

      case 'ask':
        $this->say($this->encode(['pending' => $intake->ask($options['file'] ?? '')]));
        return self::EXIT_OK;

      case 'answer':
        $intake->answer($positional[0] ?? '', $positional[1] ?? '', $options['via'] ?? 'terminal');
        $this->say('Answer recorded.');
        return self::EXIT_OK;

      case 'routes':
        // The parity gate's `routes` lever for a rung (F-354), one line to
        // copy into droost/droost.yml between rungs.
        $this->say(implode(',', $intake->routesThrough($positional[0] ?? '')));
        return self::EXIT_OK;

      case 'approve':
        $state = $intake->approve($this->operatorTerminal() ? 'terminal' : 'agent');
        $this->say(sprintf('Intake %s APPROVED: its rungs may run, each from its ticket in %s/tickets/. Its ledgers are in history, so no run inherits its consults.', $state->id, IntakeStore::DIR));
        return self::EXIT_OK;

      case 'abandon':
        $state = $intake->abandon($positional[0] ?? '');
        $this->say(sprintf('Intake %s abandoned: %s', $state->id, (string) $state->reason));
        return self::EXIT_OK;

      default:
        $this->fail('intake needs one of: start --request="…" --source=<path|URL>, audit --url=<served> [--files=<dir>], check, status, ask --file=<batch.json> (a host with no AskUserQuestion), approve (on the human\'s yes), routes <rung> (the parity routes built through a rung), and the operator\'s abandon "<why>", answer [--via=terminal|cockpit] "<question>" "<answer>".');
        return self::EXIT_USAGE;
    }
  }

  /**
   * The project's work-item source, or NULL when it has none.
   *
   * With no built-in provider, the follow-ups droost filed are the source
   * (WorkItemSources::forTickets(), F-358). A lever file that cannot be read
   * has no source here: the verb that needs the levers says what is wrong
   * with them, and every other verb carries on.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return \Droost\Workflow\WorkItem\WorkItemSourceInterface|null
   *   The source.
   */
  private function workItemSource(string $projectRoot): ?WorkItemSourceInterface {
    return WorkItemSources::forTickets($this->workItemSettings($projectRoot), $projectRoot);
  }

  /**
   * The lever file's work_item block.
   *
   * NULL when it has none, or when no lever file can be read.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return \Droost\Workflow\Config\WorkItemSettings|null
   *   The block.
   */
  private function workItemSettings(string $projectRoot): ?WorkItemSettings {
    try {
      return WorkflowConfig::load($projectRoot)->workItem;
    }
    catch (ConfigError) {
      return NULL;
    }
  }

  /**
   * Cockpit mode's relay for a project, one for this dispatcher's life.
   *
   * One, so the facade's appends and the flush at the verb's end share its
   * state: after its first failure it stays silent for the rest of the verb.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return \Droost\Workflow\WorkItem\CockpitEventRelay|null
   *   The relay, or NULL outside cockpit mode.
   */
  private function relayFor(string $projectRoot): ?CockpitEventRelay {
    if (!array_key_exists($projectRoot, $this->relays)) {
      $this->relays[$projectRoot] = WorkItemSources::relayFor($this->workItemSettings($projectRoot), $projectRoot);
    }
    return $this->relays[$projectRoot];
  }

  /**
   * Flushes the relay once at a verb's end, never failing the verb.
   *
   * @param string $projectRoot
   *   The repository.
   */
  private function flushRelay(string $projectRoot): void {
    try {
      $this->relayFor($projectRoot)?->flush();
    }
    catch (\Throwable) {
      // A relay that raises is a relay that did not deliver; the log keeps
      // the events for the next verb.
    }
  }

  /**
   * Delivers the run-event log to the cockpit now.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return int
   *   0 when nothing is pending, or all of it was delivered; 1 otherwise.
   */
  private function relay(string $projectRoot): int {
    $relay = $this->relayFor($projectRoot);
    if ($relay === NULL) {
      $this->fail('relay carries the run-event log to a cockpit, and this project is not in cockpit mode (work_item.provider: droost_cockpit).');
      return self::EXIT_USAGE;
    }
    $result = $relay->flush();
    $this->say($this->encode($result));
    return $result['pending'] === 0 ? self::EXIT_OK : self::EXIT_RUN_FAILED;
  }

  /**
   * Refuses an option a state-changing verb does not take (F-488).
   *
   * Options were read by asking "is --x among the arguments", so one the
   * verb did not know was never looked at: `baseline --staus` wrote a
   * baseline, and `uninstall --dry-run` uninstalled. On a verb that changes
   * state, an option nobody reads is a misuse, and nothing is done.
   *
   * @param string $verb
   *   The verb.
   * @param list<string> $argv
   *   The verb and its arguments.
   * @param list<string> $known
   *   The options it takes, without a value (`--reason`, not `--reason=`).
   *
   * @return bool
   *   TRUE when one was unknown and the refusal was printed.
   */
  private function unknownOption(string $verb, array $argv, array $known): bool {
    foreach (array_slice($argv, 1) as $word) {
      if (!str_starts_with($word, '--') || $word === '--') {
        continue;
      }
      $name = explode('=', $word, 2)[0];
      if (in_array($name, $known, TRUE)) {
        continue;
      }
      $this->fail(sprintf(
        'droost workflow:%s does not take %s, so nothing was done. It takes: %s.',
        $verb,
        $name,
        $known === [] ? 'no options' : implode(', ', $known),
      ));
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Whether a person is typing this into a terminal.
   *
   * The second line of defence for the three operator verbs (drush's door
   * had the same, in the same words, until 2026-10-19). The guard hook is the
   * first line: it refuses these verbs from the agent's Bash tool. Not
   * tamper-proof — a PTY can be faked — but it turns "the agent ran it in
   * passing" into "the agent went out of its way", which the seeker's
   * discipline lens then catches.
   *
   * @return bool
   *   TRUE when STDIN is an interactive terminal.
   */
  private function operatorTerminal(): bool {
    return defined('STDIN') && stream_isatty(STDIN);
  }

  /**
   * The refusal for an operator command issued without a terminal.
   *
   * @param string $command
   *   The verb.
   * @param list<string> $argv
   *   The verb and its arguments, to name the approval; empty for none.
   *
   * @return string
   *   The message.
   */
  private function noTerminalRefusal(string $command, array $argv = []): string {
    $message = sprintf(
      'droost workflow:%1$s is the operator\'s command and this shell has no '
      . 'terminal (an agent\'s tool shell, a pipe, a script). It records a '
      . 'HUMAN\'s decision, and nobody approved this exact command in the session.',
      $command,
    );
    return $argv === []
      ? $message . sprintf(' A human runs `droost workflow:%s …` in a terminal of their own (F-256).', $command)
      : $message . ' ' . OperatorApproval::howToAsk(OperatorApproval::command($argv));
  }

  /**
   * Whether a human approved this exact command in the session, used now.
   *
   * The session's proof that a human took the operator's step, as a terminal
   * is (owner, 2026-10-30): an AskUserQuestion answer the guard recorded,
   * spent once (OperatorApproval).
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The verb and its arguments.
   *
   * @return bool
   *   TRUE when an approval stood and is now spent.
   */
  private function approvedInSession(string $projectRoot, array $argv): bool {
    $spent = OperatorApproval::spend($projectRoot, OperatorApproval::command($argv), 'cli', time());
    if ($spent) {
      $this->approvedBy = 'dialog';
    }
    return $spent;
  }

  /**
   * Reports an unknown verb.
   *
   * @param string $verb
   *   What was asked for.
   *
   * @return int
   *   The exit code.
   */
  private function unknown(string $verb): int {
    $this->fail(sprintf('unknown command "%s"', $verb));
    $this->usage();
    return self::EXIT_USAGE;
  }

  /**
   * Prints how to use this.
   */
  private function usage(): void {
    $this->say(self::usageText());
  }

  /**
   * The run panel: `panel [--json]`.
   *
   * What the droost mod draws (RunPanel), as JSON with `--json`, and as a
   * few lines without: the run, its phases, and each tab's badge.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The verb's arguments.
   *
   * @return int
   *   The exit code.
   */
  private function panel(string $projectRoot, array $argv): int {
    $config = WorkflowConfig::load($projectRoot);
    $facade = $this->facade($projectRoot);
    $status = $facade->status($projectRoot);
    // One check of each: the record, then its id. Asking the id twice read
    // as a redundant check to the oldest phpstan the constraints allow, and
    // the 8.3/lowest leg failed on it.
    $run = is_array($status['run'] ?? NULL) ? $status['run'] : NULL;
    $runId = $run !== NULL && is_string($run['run_id'] ?? NULL) ? $run['run_id'] : NULL;
    if ($runId === NULL) {
      $run = NULL;
    }
    $open = $run !== NULL && ($run['archived'] ?? FALSE) !== TRUE;
    $criteria = [];
    $findings = [];
    $files = NULL;
    if ($open) {
      try {
        $criteria = $facade->criteria($projectRoot);
      }
      catch (\Throwable) {
        // A run whose criteria cannot be read still has a panel.
      }
      try {
        $files = $facade->runFiles($projectRoot);
      }
      catch (\Throwable) {
        // The Files tab says the repository cannot say.
      }
    }
    if ($runId !== NULL) {
      try {
        $findings = (new EvidenceStore($projectRoot))->seekerFindings($runId);
      }
      catch (\Throwable) {
        // No store yet, or one that cannot be read: the Seeker tab says none.
      }
    }
    $summary = $run === NULL ? NULL : RunPanel::summary($run);
    $runner = new PanelTabRunner($projectRoot);
    $tabs = [];
    foreach ($config->panelTabs as $id => $tab) {
      $tabs[$id] = ['title' => $tab['title']] + $runner->run($id, $tab, $summary);
    }
    $spec = NULL;
    $specPath = is_array($run) && is_string($run['spec'] ?? NULL) ? $run['spec'] : NULL;
    if ($specPath !== NULL) {
      $file = str_starts_with($specPath, '/') ? $specPath : rtrim($projectRoot, '/') . '/' . $specPath;
      $read = is_file($file) ? @file_get_contents($file, FALSE, NULL, 0, 200000) : FALSE;
      $spec = is_string($read) ? $read : NULL;
    }
    $log = new ActivityLog($projectRoot);
    $document = RunPanel::document(
      $run,
      $criteria,
      $findings,
      $log->forRun($runId),
      $tabs,
      ($this->clock)(),
      $spec,
      $log->actions($runId),
      $config->panelOpen,
      $files,
    );
    if (in_array('--json', $argv, TRUE)) {
      $this->say($this->encode($document));
      return self::EXIT_OK;
    }
    $this->say($summary === NULL
      ? 'No run: the panel shows the project\'s own tabs only.'
      : sprintf('Run %s · %s · %s', $summary['id'] ?? '?', $summary['phase'] ?? 'done', $summary['state']));
    $this->say(implode(' › ', array_map(static fn (array $p): string => $p['label'] . ' ' . $p['status'], $document['phases'])));
    foreach ($document['tabs'] as $tab) {
      $badge = $tab['badge'] === NULL ? '' : ' (' . $tab['badge'] . ')';
      $this->say(sprintf('  %s%s%s', $tab['title'], $badge, $tab['error'] === NULL ? '' : ' — ' . $tab['error']));
    }

    return self::EXIT_OK;
  }

  /**
   * What the agent says it is doing: `say "<text>" [--detail=<…>]`.
   *
   * A line in the panel's Activity tab, stamped with the open run. The
   * agent's own account, recorded as that, never as evidence.
   *
   * @param string $projectRoot
   *   The repository.
   * @param list<string> $argv
   *   The verb's arguments.
   *
   * @return int
   *   The exit code.
   */
  private function activity(string $projectRoot, array $argv): int {
    $detail = NULL;
    $words = [];
    foreach (array_slice($argv, 1) as $argument) {
      if (str_starts_with($argument, '--detail=')) {
        $detail = substr($argument, strlen('--detail='));
        continue;
      }
      $words[] = $argument;
    }
    $text = trim(implode(' ', $words));
    if ($text === '') {
      $this->fail('Usage: droost workflow:say "<what you are doing>" [--detail="<a file, a count, a name>"]');
      return self::EXIT_USAGE;
    }
    $state = (new RunStateStore($projectRoot))->load();
    if (!(new ActivityLog($projectRoot))->append($text, $detail, $state?->runId, ($this->clock)())) {
      $this->fail('The activity line could not be written to the state directory.');
      return self::EXIT_USAGE;
    }
    $this->say('said: ' . $text);

    return self::EXIT_OK;
  }

  /**
   * One verb's lines of the usage, for `<verb> help`.
   *
   * Read out of the usage text, so the two can never say different things. A
   * verb listed more than once (`ticket`, `intake`: what the agent runs, and
   * what is the operator's) gets every entry.
   *
   * @param string $verb
   *   The verb asked about.
   *
   * @return int
   *   The exit code: 0, or the usage code for a verb that does not exist.
   */
  private function verbHelp(string $verb): int {
    $entries = [];
    $current = NULL;
    foreach (explode("\n", self::usageText()) as $line) {
      if (preg_match('/^  (\S+)/', $line, $match) === 1) {
        $current = $match[1] === $verb ? count($entries) : NULL;
        if ($current !== NULL) {
          $entries[$current] = [$line];
        }
        continue;
      }
      if ($current !== NULL && preg_match('/^   /', $line) === 1) {
        $entries[$current][] = $line;
        continue;
      }
      $current = NULL;
    }
    if ($entries === []) {
      return $this->unknown($verb);
    }
    $this->say(sprintf('droost workflow:%s', $verb));
    $this->say('');
    foreach ($entries as $lines) {
      $this->say(implode("\n", $lines));
    }
    $this->say('');
    $this->say('--project=<path> works on every verb. `droost workflow:help` lists them all.');

    return self::EXIT_OK;
  }

  /**
   * The usage, as text.
   *
   * @return string
   *   Every verb and what it does.
   */
  private static function usageText(): string {
    return <<<'TXT'
    droost-workflow — the phased, gated pipeline, standalone.

      init             install the pack (AGENTS.md on every host, plus
                       .claude/ for Claude Code and the guard's hooks in
                       .codex/hooks.json for Codex) and a default lever file
      uninstall        take it back out: the pack's files, its guard hooks
                       in settings.json and .codex/hooks.json, and its
                       AGENTS.md block. KEEPS
                       droost/droost.yml and the state directory — your
                       intent, and this project's run records — and names
                       them so you can remove them deliberately
      status           what this repo resolves to, and where a run has got to
      report           the current or last run as a readable workchain: each
                       phase, each gate's verdict and why, criteria, seeker
      run              start a run, or advance it by one phase
                   (--spec=<path> declares which spec governs the run;
                   --ticket=<id> binds it to a ticket, which moves to
                   in_progress, and to review when the run completes)
      lead human-led|autonomous
                       who may finish the open run: human-led (the complete
                       hold is answered from the operator's terminal) or
                       autonomous (the agent may answer every hold). Making a
                       run autonomous needs the operator's terminal; `run
                       --lead=<lead>` chooses it when a run begins, and
                       droost.yml's `lead:` is the default (else interactive
                       mode is human-led, agentic autonomous)
      answer <text>    answer a paused run's question (the run then advances).
                       It prints one line, not a JSON envelope: exit 0 when
                       the run moved, non-zero when a check still holds it
                       (the reasons on stderr) or your answer stopped it;
                       `status` and `report` say where it stands. At plan,
                       where droost.yml says `tests: { ask: true }`, the
                       operator's terminal may add --unit-tests=yes|no and
                       --save-spec=yes|no (each no unless given)
      approval --consume -- <command>
                       for a project's operator-only script: use a human's
                       session approval of that exact command (exit 0), or
                       report none stands (exit 1)
      swap agentic     stop holding at phases and finish without stopping
      seeker-report [<file>]
                       record an adversarial inspection (the ledger from the
                       file, or on stdin)
      declare-changes  say what this run will touch, before touching it:
                       --files=<a,b> --tests=<X,Y> [--type=<kind>]
                       [--work-item=<id>]. The code
                       phase audits the claim against the real diff, so a file
                       nobody declared blocks; declared tests are recorded,
                       since droost cannot see which tests a suite ran.
                       Re-declaring replaces the list, and the first one is
                       kept: a path only a later declaration covers is
                       recorded by name. --type is one of code, content_model,
                       theme, script, content, docs, mixed and never turns a
                       gate off; it says which gates must have MEASURED
                       something.
      declare-route    declare a path this change serves, which the seeker,
                       the browser suite and the record read: `declare-route /rinks "the new
                       listing"`. A page that must refuse an anonymous
                       visitor (an admin listing) takes `--status=403`, one
                       that sends them elsewhere its redirect
                       (`--status=303`), one held back until an editor
                       publishes it `--status=404` (`410` once it is gone
                       for good), and a POST-only route the 405 an anonymous
                       GET gets (`--status=405`); declaring a path again replaces it,
                       whatever its status. A page also takes `--kind=` and
                       `--owner=` (what it is, what builds it), and
                       `--except=` where it breaks the owner's rules.
                       Repeatable and idempotent. `## Routes` stays
                       in the spec for a human; nothing mechanical reads it,
                       so a fenced list or a heading in the wrong place can no
                       longer cost a run
      declare-criterion
                       declare what must be true: `declare-criterion AC-1
                       "the listing shows every published rink"`. Restating
                       one is a recorded revision, not a refusal — and it
                       DROPS any verification, because a criterion rewritten
                       to fit what passed is the one thing this record cannot
                       survive
      criteria         the run's criteria and what proved each, with when
                       (`--json` for data): what the seeker reads
      verify-criterion record what proves one: `verify-criterion AC-1
                       "RinkListTest::testEveryPublished"`; a proof that did
                       not hold takes `--outcome=partly` or `--outcome=failed`
                       and counts unverified. Refused when no such criterion
                       was declared, which is the only refusal on this surface
      declare-note     anything else the spec would have said in prose:
                       `declare-note grounding "Drupal\node\Entity\Node"
                       "the entity the listing reads"`. Kinds are open —
                       grounding, decision, or a contributed step's
      declare-browser  record the session's browser tier (playwright-mcp,
                       native, none)
      declare-tasks    record the host task surface this session can drive,
                       one task per phase (claude-code, codex, other, none).
                       It records, it does not enable: the enforcement hooks
                       are Claude Code's and Codex's. Codex runs them once
                       the operator has trusted them (`/hooks` in Codex), and
                       `status` says a Codex run is enforced when the guard
                       has a call from Codex on record for it. On any other
                       host, and until then, it reports enforcement.effective:
                       advisory — the gates still hold the run, nothing stops
                       an out-of-phase edit
      evidence         render the run's evaluation FROM the record, rather
                       than writing one about it: --run=<id> for an archived
                       run, --write[=<path>] to save it (default
                       droost/evidence/<run>.md), --full for every gate's
                       output whole (up to the 16 KB kept), not cut at 2,000
                       characters. With no run open, the newest archived
                       one. Re-measures the fingerprint
                       of what every green examined, so a verdict that no
                       longer describes the code reads EXPIRED.
      specs            at test: run the ticket's browser specs now, as the
                       playwright gate would (the run's levers, ticket
                       scope), and record the run. At a level whose gate
                       takes reuse: recorded (low), the test phase takes that
                       record instead of running them again, while the tree
                       is unchanged
      gate [--json] [--phase=code|test|complete] [--base=<ref>]
           [--skip=<gate,…>]
                       run one phase's gates (test by default) outside any
                       run, from the lever file as a run would freeze it, and
                       keep nothing: no run is opened or advanced, no evidence
                       written, no retry spent. Ticket-scoped gates read what
                       changed since --base, or their full set without it.
                       --skip=<gate,…> leaves gates out (recorded off): the
                       browser suite runs for real against the site, and
                       --skip=playwright leaves it out. Refused while this
                       project's run is at test. Exit 0 when no gate blocks,
                       1 when one does
      audit --since=<commit> [--json]
                       after the fact: every file of custom code changed since
                       the commit, and whether each change was made while a
                       run that names the file (declared it, or wrote it
                       through the guard) was open, and that run completed.
                       Reads git and the records; writes nothing. Exit 0 when
                       every change is a completed run's, 1 when one is not
      reset [--force]  clear a finished run (archives its record to
                       the state dir's history/); --force abandons a live one
      rules [--json]   the site's rules: each house rule (rules.house) with its
                       id and judge (gate, checked on the diff; seeker, read
                       by the seeker, whose finding cites the id) and the page
                       rules written; the open run's, frozen, or the lever
                       file's
      events [--after=<seq>]
                       the run-event log (the state dir's events.jsonl), one
                       JSON event per line: every run start, phase begun,
                       attempted and ended, question asked and answered, run
                       completed and reset. --after prints only what came
                       after that seq; `schema/run-event.v1.json` is the shape
      relay            cockpit mode: send the run-event log's events past the
                       cursor to the cockpit now (they also go after every
                       event and when every command ends); exits 0 when
                       nothing is left to send, 1 otherwise
      panel [--json]   the run panel the droost mod draws: the run, its
                       phases, a question it waits on, and tabs (Spec,
                       Activity, Gates, Seeker, then the project's own
                       from droost.yml panel.tabs)
      say "<what>" [--detail=<…>]
                       tell the panel what you are doing now (its Activity
                       tab): your own account, never evidence
      ticket           this project's tickets, with work_item.provider:
                       markdown or droost_cockpit: `ticket list
                       [--status=<state>]`, `ticket show <id>`, `ticket new
                       --title="…" [--type=<type>]` (filed in backlog).
                       States: backlog, ready, in_progress, review, done.
                       `ticket move <id> <state>` is the operator's (below),
                       and in cockpit mode the cockpit's
      intake           plan a site from a design with the human, before any
                       run (no run opens while one is open): `intake start
                       --request="<the human's words>" --source=<path|URL>`,
                       `intake audit --url=<served source> --files=<dir>`
                       (droost-source, its sha recorded), `intake check`
                       (what approval still needs), `intake status`
                       (with the questions pending and the answers on
                       record), `intake ask --file=<batch.json>` (on a host
                       with no AskUserQuestion: puts up to 4 questions,
                       with their options, on record for the host to show
                       the human), `intake approve` (once the human's yes is
                       on record and `check` finds nothing; its rungs may
                       then run).
                       `abandon` and `answer` are the operator's

    The OPERATOR's commands. Each one loosens what a run is held to, or
    decides what only a person decides, so each refuses to run without an
    interactive terminal, and the pack's guard hook refuses them from the
    agent's shell. Reading is nobody's privilege: a bare
    `effort`, and `effort <level> --preview`, write nothing and are for the
    agent to run when it wants to ground a level it means to propose.

      bypass "<why>"   drop the require_run wall until cleared (--off re-arms
                       it, and needs no terminal — a tightening needs nobody)
      gate-waive <gate> "<why>"
                       waive ONE gate for the rest of this run; it renders as
                       "waived", never as a pass, and dies with the run. The
                       mandatory trio takes one only at preset custom
      effort [<level>] report the level, or write it: low | medium | high |
                       xhigh | max | custom. --preview prices the move without
                       writing. A run in progress keeps the level it froze at
      ticket move <id> <state>
                       move a ticket to another state; `done` only ever by a
                       person. The engine moves a bound ticket to in_progress
                       and review, never further
      intake abandon "<why>"
                       close the intake unapproved
      intake answer [--via=terminal|cockpit] "<question>" "<answer>"
                       record a human's answer to an intake question asked
                       outside AskUserQuestion; --via=cockpit when a host
                       relays the human's answer (through a terminal)
      baseline         write the adoption baseline (droost/baseline/): the
                       debt the tree carries today, inherited from then on.
                       --measure shows the bill without writing; --status
                       shows the recorded baseline; --refresh re-measures
                       (paid-off debt drops, growth is refused unless
                       --grow --reason="…"), and refuses a tree that does not
                       descend from the record's commit unless --from-here;
                       --commit commits droost/baseline/ alone once written.
                       It names the branch and commit it measured. Writing
                       is the operator's act.

    --project=<path> works on every verb and names the repository to act on.
    Without it the working directory is the repository — which
    is wrong the moment a shell has moved, and wrong quietly: a subdirectory
    has no lever file, so the run reports built-in defaults as though the
    project had none.

    TXT;
  }

  /**
   * A facade wired for this surface: the whole runtime, with no Drupal.
   *
   * @param string $projectRoot
   *   The repository the verb acts on.
   *
   * @return \Droost\Workflow\WorkflowFacade
   *   The facade.
   */
  private function facade(string $projectRoot): WorkflowFacade {
    return new WorkflowFacade(
      new ShellGateExecutor(
        static function (array $argv, string $cwd, int $timeout): array {
          return CliProcess::run($argv, $cwd, $timeout);
        },
        static fn (): int => (int) (hrtime(TRUE) / 1_000_000),
      ),
      new RunStateOnlySink(),
      $this->clock,
      $this->ids,
      NULL,
      // The library's own checks (plan_grounded) are the checks there are.
      CheckAdjudicators::withLibraryChecks(),
      $this->workItemSourceFor($projectRoot),
      $this->relayFor($projectRoot),
    );
  }

  /**
   * The ticket source for the facade, where the verb can do without one.
   *
   * Every verb builds a facade, and the facade was handed the project's
   * tickets, so a ticket directory that cannot be read (reached through a
   * symlink, a prefix refused) made `status`, `effort` and `reset` exit 2
   * over tickets none of them reads (F-487). For a verb that reads or sets a
   * lever, or is the way out of a stuck run, the fault is said in a line
   * and the command goes on with no tickets. A verb that works a ticket
   * still stops, with the fault as its answer.
   *
   * @param string $projectRoot
   *   The repository.
   *
   * @return \Droost\Workflow\WorkItem\WorkItemSourceInterface|null
   *   The source, or NULL when there is none or it was done without.
   *
   * @throws \Droost\Workflow\WorkItem\WorkItemError
   *   When the tickets cannot be read and the verb needs them.
   */
  private function workItemSourceFor(string $projectRoot): ?WorkItemSourceInterface {
    try {
      return $this->workItemSource($projectRoot);
    }
    catch (WorkItemError $e) {
      if (!in_array($this->verb, self::WITHOUT_TICKETS, TRUE) || $this->namesTicket) {
        throw $e;
      }
      $this->fail(sprintf('note: this project\'s tickets could not be read (%s); %s does not need them and goes on.', rtrim($e->getMessage(), '.'), $this->verb));
      return NULL;
    }
  }

  /**
   * Encodes a document for output.
   *
   * @param array<string, mixed> $document
   *   The document.
   *
   * @return string
   *   Pretty JSON, or a plain error line if it cannot be encoded.
   */
  private function encode(array $document): string {
    try {
      return json_encode(
        $document,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
      );
    }
    catch (\JsonException $e) {
      return '{"error":"could not render the report: '
        . addslashes($e->getMessage()) . '"}';
    }
  }

  /**
   * Writes a line to standard output.
   *
   * @param string $line
   *   The line.
   */
  private function say(string $line): void {
    ($this->out)($line);
  }

  /**
   * Writes a line to standard error.
   *
   * @param string $line
   *   The line.
   */
  private function fail(string $line): void {
    ($this->err)($line);
  }

}
