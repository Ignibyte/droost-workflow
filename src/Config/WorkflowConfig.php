<?php

declare(strict_types=1);

namespace Droost\Workflow\Config;

use Droost\Workflow\State\LoopState;
use Droost\Workflow\Support\DataError;
use Droost\Workflow\Support\TypedArray;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The resolved levers for a workflow run.
 *
 * Read from the project's droost/droost.yml (ConfigLocator; the root
 * droost.workflow.yml for one release) with no Drupal in the picture: the
 * agent must be able to read its own levers while the site is mid-build or
 * broken, and a plain Claude Code or Codex user must get the same answers from
 * the same file with no site at all. Nothing in this class, or anything it
 * calls, touches the Drupal container.
 *
 * Unknown keys are errors. A config loader that shrugs at "phpstain:" hands
 * back a run with static analysis quietly disabled and a report that says
 * everything passed.
 */
final class WorkflowConfig {

  /**
   * The lever file, relative to the project root (ConfigLocator::PATH).
   */
  public const FILENAME = ConfigLocator::PATH;

  /**
   * The top-level keys the file may contain.
   */
  private const KNOWN_SETTINGS = [
    'mode',
    'phases',
    'preset',
    'gates',
    'max_gate_retries',
    'enforcement',
    'require_run',
    'seekers',
    'work_item',
    'baseline',
    'custom_code',
    'flow',
    'max_loops',
    'follow_ups',
    'rules',
    'hooks',
    'walls',
    'operator_only',
    'site_settings',
    'lead',
    'panel',
    'tests',
  ];

  /**
   * The run's lifecycle events a project hook may be told about.
   */
  public const HOOK_EVENTS = ['run_start', 'phase_begin', 'phase_end', 'run_complete'];

  /**
   * Each level's loop budget (owner, 2026-09-29).
   *
   * How many times a failure at test may send the run back to code. A level
   * with no row gets the middle value.
   */
  public const LOOP_BUDGETS = ['low' => 2, 'medium' => 3, 'high' => 5, 'xhigh' => 5, 'max' => 5];

  /**
   * The most returns a lever file may ask for.
   */
  private const MAX_LOOPS_CEILING = 20;

  /**
   * The options the baseline block accepts.
   *
   * `on` only: whether a committed `droost/baseline/` is honoured. Off is
   * strict mode — every gate judges the whole tree as if no baseline existed
   * — in one visible line. What the baseline CONTAINS is never a lever; it is
   * measured and written by the operator's command, not typed.
   */
  private const BASELINE_OPTIONS = ['on'];

  /**
   * The options the seekers block accepts.
   *
   * Two levers, and only two. `on` arms the checkpoint; `rounds` says how
   * many inspections the code phase requires before it advances. The
   * one-hop blast radius and the six lenses stay pattern, not
   * configuration — a per-repo remap of what the reviewer LOOKS AT would be
   * a reviewer you can negotiate with. How many times it looks is a
   * different question, and it is the operator's.
   */
  private const SEEKER_OPTIONS = ['on', 'rounds', 'holds', 'at_complete'];

  /**
   * The open findings that may hold a run, by the lowest severity that does.
   */
  public const SEEKER_HOLDS = ['critical', 'high', 'medium', 'none'];

  /**
   * The most inspections a run may be made to sit through.
   *
   * A ceiling exists for the same reason MAX_RETRIES_CEILING does: a typo
   * should not buy fifty subagent passes over the diff.
   */
  private const MAX_SEEKER_ROUNDS = 5;

  /**
   * The largest retry bound a run may configure.
   */
  private const MAX_RETRIES_CEILING = 10;

  /**
   * Constructs a WorkflowConfig.
   *
   * @param \Droost\Workflow\Config\Mode $mode
   *   Automated or pair.
   * @param list<\Droost\Workflow\Config\Phase> $phases
   *   The phases this run executes, in canonical relative order.
   * @param array<string, \Droost\Workflow\Config\GateSettings> $gates
   *   Every known gate, keyed by name — resolved, not merely as written.
   * @param string $preset
   *   The preset these levers were resolved from.
   * @param int $maxGateRetries
   *   How many times a failing gate may drive the feedback loop.
   * @param \Droost\Workflow\Config\Provenance $provenance
   *   Whether a file was read or the built-in defaults are in force.
   * @param \Droost\Workflow\Config\Enforcement $enforcement
   *   How hard the harness hooks hold the phase discipline mid-run.
   * @param list<string> $deprecations
   *   Notices for keys the file still uses but the vocabulary has retired.
   *   Surfaced by every surface that reports levers; never fatal.
   * @param bool $seekers
   *   Whether the adversarial-review checkpoint holds the run between code
   *   and test, and again at complete. On by default: the seeker is the
   *   judgment half of the gate set, and a repo that says nothing has not
   *   opted out of judgment. Turning it off is allowed and recorded, like
   *   enforcement: off — a visible loosening in a reviewable diff.
   * @param int $seekerRounds
   *   How many seeker inspections the code phase requires before it advances.
   * @param \Droost\Workflow\Config\Enforcement $requireRun
   *   What happens when custom code is edited with no active run: hard blocks
   *   (start a run, or take an operator-granted bypass), soft nudges once, off
   *   is silent. Defaults hard — building is where the pipeline must engage.
   * @param \Droost\Workflow\Config\WorkItemSettings|null $workItem
   *   The optional work_item block: how a run's ticket is fetched and written
   *   back. NULL when the repo declares no integration — the common case. The
   *   engine consumes it only for `provider: markdown` (tickets as files), so
   *   its absence changes nothing here.
   * @param bool $baseline
   *   Whether a committed adoption baseline (`droost/baseline/`) is honoured:
   *   gates fail only on findings the baseline does not record. On by default
   *   — a baseline exists because an operator wrote it — and `baseline: { on:
   *   false }` is strict mode, a visible refusal in one line. Meaningless when
   *   the project has no baseline.
   * @param list<string> $customCode
   *   Project-relative directories whose files are the project's own code to
   *   `require_run`, beside every `modules/custom`, `themes/custom` and
   *   `profiles/custom` (F-154).
   * @param string $flow
   *   Which phase-gate map the run dispatches from: `fast` (each gate at the
   *   phase that owns it, complete running none) or `strict` (every gate at
   *   every phase that writes source, complete re-running the set).
   * @param int $maxLoops
   *   How many times a failure at test may send a fast-flow run back to
   *   code before the failures become follow-up tickets.
   * @param string $followUps
   *   Where follow-up tickets go: `auto` (the cockpit when it is the
   *   project's ticket source, markdown otherwise), `markdown`, `cockpit`, or
   *   `none` (nowhere, so a spent budget fails the phase).
   * @param \Droost\Workflow\Config\BuildRules|null $rules
   *   The owner's rules for what builds a page, as written; NULL for none,
   *   which is every case's defaults (owner, 2026-10-02).
   * @param string $seekerHolds
   *   Which open seeker findings hold the run: critical, medium or none.
   * @param bool $seekerAtComplete
   *   Whether complete needs an inspection of its own.
   * @param array<string, string> $hooks
   *   The project's hook files, by lifecycle event (HOOK_EVENTS): each told
   *   about the event, none able to hold the run.
   * @param array<string, array{tools: string, run: string}> $walls
   *   The project's walls, by id: a regex over a tool's name, and the file
   *   asked before a matching call, which may refuse it.
   * @param list<string> $operatorOnly
   *   Project scripts only the OPERATOR runs: the guard refuses them from the
   *   agent's shell, as it refuses bypass and gate-waive.
   * @param string|null $leadLever
   *   `lead:` as written, or NULL to follow the mode (lead()).
   * @param array<string, array{title: string, run: string, timeout: int}> $panelTabs
   *   The project's own tabs in the run panel, by id: a title, and the file
   *   that prints the tab (`panel.tabs`).
   * @param string $panelOpen
   *   When the droost mod opens the run panel by itself (`panel.open`): auto,
   *   always or never.
   * @param bool $askTests
   *   Whether plan's hold asks the human (`tests.ask`) if this ticket gets
   *   unit tests and if its browser check is saved as a spec; until they say
   *   yes, neither is written (owner, 2026-10-30).
   * @param string $siteSettings
   *   Who may edit the site's settings.php (`site_settings`): `operator`,
   *   the default, or `agent`. The guard reads it; the files settings.php
   *   includes are the operator's either way.
   */
  private function __construct(
    public readonly Mode $mode,
    public readonly array $phases,
    public readonly array $gates,
    public readonly string $preset,
    public readonly int $maxGateRetries,
    public readonly Provenance $provenance,
    public readonly Enforcement $enforcement = Enforcement::Soft,
    public readonly array $deprecations = [],
    public readonly bool $seekers = TRUE,
    public readonly int $seekerRounds = 1,
    public readonly Enforcement $requireRun = Enforcement::Hard,
    public readonly ?WorkItemSettings $workItem = NULL,
    public readonly bool $baseline = TRUE,
    public readonly array $customCode = [],
    public readonly string $flow = 'strict',
    public readonly int $maxLoops = 0,
    public readonly string $followUps = 'auto',
    private readonly ?BuildRules $rules = NULL,
    public readonly string $seekerHolds = 'none',
    public readonly bool $seekerAtComplete = FALSE,
    public readonly array $hooks = [],
    public readonly array $walls = [],
    public readonly array $operatorOnly = [],
    public readonly ?string $leadLever = NULL,
    public readonly array $panelTabs = [],
    public readonly string $panelOpen = 'auto',
    public readonly bool $askTests = FALSE,
    public readonly string $siteSettings = 'operator',
  ) {}

  /**
   * Who may finish a run begun on these levers.
   *
   * `lead:` when the file says, else what the mode implies: an interactive
   * run is human-led, an agentic one autonomous (owner, 2026-10-20).
   *
   * @return string
   *   `human-led` or `autonomous`.
   */
  public function lead(): string {
    return $this->leadLever ?? ($this->mode->holdsForConversation() ? 'human-led' : 'autonomous');
  }

  /**
   * The owner's rules for what builds a page, as written.
   *
   * @return \Droost\Workflow\Config\BuildRules
   *   The rules; empty when the file names none, so every kind keeps its
   *   case's default.
   */
  public function rules(): BuildRules {
    return $this->rules ?? BuildRules::none();
  }

  /**
   * Loads the levers for a project.
   *
   * @param string $projectRoot
   *   The repo root to look in.
   *
   * @return self
   *   The resolved configuration; built-in factory defaults when no file
   *   exists.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When the file exists but cannot be read or understood.
   * @throws \InvalidArgumentException
   *   When the project root is empty, is the filesystem root, or is not a
   *   directory.
   */
  public static function load(string $projectRoot): self {
    $root = TypedArray::requireProjectRoot($projectRoot);
    // Where the levers are: droost/droost.yml, or the root
    // droost.workflow.yml for one release, with a notice naming the new file.
    $relative = ConfigLocator::relative($root);
    $path = $root . '/' . $relative;
    $notices = ConfigLocator::isLegacy($root) ? [ConfigLocator::legacyNotice()] : [];

    // is_link() first: file_exists() FOLLOWS a symlink, so a dangling one
    // reads as "no file" and would hand back the built-in levers — the exact
    // silent substitution the checks below exist to refuse.
    if (!is_link($path) && !file_exists($path)) {
      return self::fromArray([], '<built-in defaults>', Provenance::BuiltIn, $projectRoot);
    }

    // Everything below is the same principle: something IS there, so silently
    // substituting the built-in levers would swap the repo's gates for
    // different ones and call that normal. Only genuine absence is allowed to
    // fall back.
    if (!is_file($path)) {
      throw ConfigError::notRegularFile($relative);
    }
    if (!is_readable($path)) {
      throw ConfigError::unreadable($relative);
    }

    try {
      $parsed = Yaml::parseFile($path);
    }
    catch (ParseException $e) {
      throw ConfigError::unparseable($relative, $e, $path);
    }

    // An empty file is a legitimate statement: "the defaults, and I have
    // committed that choice".
    if ($parsed === NULL) {
      $parsed = [];
    }
    if (!is_array($parsed)) {
      throw ConfigError::notMapping($relative, get_debug_type($parsed));
    }
    // A YAML sequence decodes to a PHP array too, so is_array() alone lets a
    // list through to be reported as an unknown setting called "0" — true, but
    // useless. An empty array is exempt: that is the empty file above.
    if ($parsed !== [] && array_is_list($parsed)) {
      throw ConfigError::notMapping($relative, 'a list');
    }

    return self::fromArray($parsed, $relative, Provenance::File, $projectRoot, $notices);
  }

  /**
   * Resolves a decoded mapping into a configuration.
   *
   * @param array<array-key, mixed> $raw
   *   The decoded document.
   * @param string $source
   *   The document label, for error messages.
   * @param \Droost\Workflow\Config\Provenance $provenance
   *   Where the document came from.
   * @param string|null $projectRoot
   *   The project the document is for, when there is one — what a level's
   *   phpcs standard is checked against. NULL leaves the standard as asked.
   * @param list<string> $notices
   *   Notices the caller already holds about the document (the legacy
   *   location), carried first in the deprecations every report shows.
   *
   * @return self
   *   The resolved configuration.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When the document names anything the vocabulary does not contain, or a
   *   value has the wrong type.
   */
  public static function fromArray(
    array $raw,
    string $source,
    Provenance $provenance = Provenance::File,
    ?string $projectRoot = NULL,
    array $notices = [],
  ): self {
    $root = TypedArray::authored($raw);

    foreach ($root->keys() as $key) {
      if (!in_array($key, self::KNOWN_SETTINGS, TRUE)
        && !self::isProjectBlock($key, $raw[$key] ?? NULL)) {
        throw ConfigError::unknownSetting($source, $key, self::KNOWN_SETTINGS);
      }
    }

    try {
      $deprecations = array_values($notices);
      // A setting that is read and not followed says so, rather than being
      // silently ignored: the evidence store keeps the name the guard walls
      // (StoragePaths).
      $evidence = is_array($raw['storage'] ?? NULL) ? ($raw['storage']['evidence'] ?? NULL) : NULL;
      if ($evidence !== NULL && (!is_string($evidence) || basename(trim($evidence)) !== StoragePaths::EVIDENCE_FILE)) {
        $deprecations[] = 'storage.evidence is not followed: it must name a file called evidence.sqlite, the name the guard walls from the agent wherever the store is. The store stays in the state directory.';
      }
      $declared = $root->optionalString(
        'preset',
        PresetResolver::DEFAULT_PRESET,
      ) ?? PresetResolver::DEFAULT_PRESET;
      if (isset(PresetResolver::RENAMED_PRESETS[$declared])) {
        throw ConfigError::renamedPreset(
          $source,
          $declared,
          PresetResolver::RENAMED_PRESETS[$declared],
        );
      }
      if (!PresetResolver::isKnown($declared)) {
        throw ConfigError::unknownPreset(
          $source,
          $declared,
          PresetResolver::KNOWN_PRESETS,
        );
      }
      // An alias (factory → max, light → medium) resolves and is recorded
      // under its canonical name, with a notice so the file can be brought in
      // line — a synonym is not a retirement, so it is not refused.
      $preset = PresetResolver::canonical($declared);
      if ($preset !== $declared) {
        $deprecations[] = ConfigError::aliasedPresetNotice($source, $declared, $preset);
      }
      $base = PresetResolver::resolve($preset);

      // The phases key is deprecated (0.3): every run walks the canonical
      // sequence. A present key is still VALIDATED — a typo should surface,
      // not vanish into a notice — and then superseded, with the supersession
      // recorded where every lever report will show it.
      if ($root->has('phases')) {
        self::readPhases($root, $source);
        $deprecations[] = ConfigError::phasesDeprecationNotice($source);
      }

      $mode = self::readMode($root, $source, $base->mode);
      $gates = self::scopeTrioLikeThePair(
        self::readGates($root, $source, $base->gates, $deprecations, $base->name === 'custom'),
      );
      // A STANDARD THE PROJECT CAN RUN. The preset bases ask for Drupal's
      // sniffs, and `init` alone knew to write PSR-12 instead on a project
      // that is not Drupal — as a rewrite of the file, once. So the lever
      // file's own advice, "to let a level decide a lever, DELETE that
      // lever's line", handed a plain PHP package the preset's Drupal
      // standard, and phpcs exited 16 with `the "Drupal" coding standard is
      // not installed` on a mandatory gate. Only the LEVEL's word is
      // substituted: a standard the file spells out is the operator's, and
      // stands — phpcs will say what is missing.
      if ($projectRoot !== NULL && isset($gates['phpcs']) && !self::fileSetsStandard($root)) {
        $asked = (string) ($gates['phpcs']->options['standard'] ?? '');
        // Where phpcs runs (F-161): its `root`, when the file names one. The
        // Drupal standard installed in site/vendor was read as absent from the
        // project's, and status said PSR12 while the site's own ruleset ran.
        $under = $gates['phpcs']->options['root'] ?? NULL;
        $phpcsRoot = is_string($under) && trim($under, '/') !== ''
          ? rtrim($projectRoot, '/') . '/' . trim($under, '/')
          : $projectRoot;
        $usable = PhpcsStandard::forProject($phpcsRoot, $asked);
        if ($usable !== $asked) {
          // `+` keeps the LEFT operand's keys, so the substitute wins.
          $gates['phpcs'] = new GateSettings(
            'phpcs',
            $gates['phpcs']->on,
            ['standard' => $usable] + $gates['phpcs']->options,
          );
          $deprecations[] = ConfigError::standardSubstitutedNotice($source, $base->name, $asked, $usable);
        }
      }
      $retries = $root->has('max_gate_retries')
        ? $root->intInRange('max_gate_retries', 0, self::MAX_RETRIES_CEILING)
        : $base->maxGateRetries;
      $enforcement = self::readEnforcement($root, $source, $base->enforcement);
      $seekers = self::readSeekers($root, $source, $base->seekers);
      $seekerRounds = self::readSeekerRounds($root, $source, $base->seekerRounds);

      // WHAT THE DIAL DID NOT DO. Explicit keys beat the preset, which is the
      // right precedence and is not the problem. The problem was that nothing
      // said so: `init` writes every value out longhand under `preset: custom`,
      // so a user who does the documented thing and turns the dial to `max`
      // gets `enforcement: soft` and mutation, playwright and coverage still
      // off — the three gates that distinguish max from xhigh — while `status`
      // reports `preset: max` and an empty deprecations list.
      //
      // Measured on one init'd repo, changing only the preset line: written
      // out here it resolves soft with 10 gates on, and `preset: max` alone
      // resolves hard with 13.
      //
      // Silent, and in the loosening direction. This file's own rationale is
      // that "a visible loosening is the honest way to allow it", so the
      // override is recorded where every lever report already looks.
      $override = $root->has('preset')
        ? self::dialOverrides($base, $mode, $gates, $retries, $enforcement, $seekers)
        : NULL;
      if ($override !== NULL) {
        $deprecations[] = ConfigError::presetOverriddenNotice($source, $base->name, $override);
      }

      return new self(
        $mode,
        Phase::canonical(),
        $gates,
        $base->name,
        $retries,
        $provenance,
        $enforcement,
        $deprecations,
        $seekers,
        $seekerRounds,
        // Preset-independent on purpose: building must engage the pipeline
        // whatever the gate weight, so the default is hard everywhere and the
        // lever is the only thing that loosens it.
        self::readRequireRun($root, $source, Enforcement::Hard),
        self::readWorkItem($root, $source),
        self::readBaseline($root, $source),
        self::readCustomCode($root, $source),
        self::readFlow($root, $source, $base->name),
        $root->has('max_loops')
          ? $root->intInRange('max_loops', 0, self::MAX_LOOPS_CEILING)
          : self::LOOP_BUDGETS[$base->name] ?? 3,
        self::readFollowUps($root, $source),
        $root->has('rules') ? BuildRules::read($root->child('rules'), $source) : BuildRules::none(),
        self::readSeekerHolds($root, $source, self::defaultSeekerHolds($base->name)),
        self::readSeekerAtComplete($root),
        self::readHooks($root, $source),
        self::readWalls($root, $source),
        self::readOperatorOnly($root, $source),
        self::readLead($root, $source),
        self::readPanelTabs($root, $source),
        self::readPanelOpen($root, $source),
        self::readAskTests($root, $source, $base->name),
        self::readSiteSettings($root, $source),
      );
    }
    catch (DataError $e) {
      throw ConfigError::fromData($source, $e);
    }
  }

  /**
   * Whether an unknown top-level key is a project's own settings block.
   *
   * Droost.yml is the project's file, and a project's gate, hook and wall
   * files read their own settings from it (`acme: { webroot }`).
   * A mapping under a name that is not a near-miss of a lever is that, and is
   * left to the files that read it. A near-miss (`gate:`, `seeker:`) and a
   * scalar (`presett: custom`) are still typos, and still refused: a config
   * loader that shrugs at a misspelt lever hands back a run with that lever
   * quietly at its default.
   *
   * @param string $key
   *   The top-level key.
   * @param mixed $value
   *   Its value.
   *
   * @return bool
   *   TRUE when the key is a project block to leave alone.
   */
  private static function isProjectBlock(string $key, mixed $value): bool {
    if (!is_array($value) || ($value !== [] && array_is_list($value))) {
      return FALSE;
    }
    foreach (self::KNOWN_SETTINGS as $known) {
      if (levenshtein($key, $known) <= 2 || str_starts_with($known, $key) || str_starts_with($key, $known)) {
        return FALSE;
      }
    }

    return preg_match('/^[a-z][a-z0-9_]*$/', $key) === 1;
  }

  /**
   * Reads the project's hook files, by lifecycle event.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label.
   *
   * @return array<string, string>
   *   Event => project-relative file.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When an event is unknown or a file is not a project path.
   */
  private static function readHooks(TypedArray $root, string $source): array {
    $node = $root->optionalChild('hooks');
    if ($node === NULL) {
      return [];
    }
    $hooks = [];
    foreach ($node->keys() as $event) {
      if (!in_array($event, self::HOOK_EVENTS, TRUE)) {
        throw ConfigError::unknownSetting($source, 'hooks.' . $event, self::HOOK_EVENTS);
      }
      $hooks[$event] = GateSettings::readRuleFile($node, $event, $source, 'hooks.' . $event);
    }
    return $hooks;
  }

  /**
   * Reads the project's walls: a tool-name regex and a file each.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label.
   *
   * @return array<string, array{tools: string, run: string}>
   *   Wall id => its regex and file.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When a wall is malformed: a bad id, a regex that does not compile, a
   *   file outside the project, or an option it does not take.
   */
  private static function readWalls(TypedArray $root, string $source): array {
    $node = $root->optionalChild('walls');
    if ($node === NULL) {
      return [];
    }
    $walls = [];
    foreach ($node->keys() as $id) {
      if (preg_match('#^[a-z0-9][a-z0-9_-]*$#', $id) !== 1) {
        throw ConfigError::invalidCustomGate($source, 'walls.' . $id, 'a wall id is lowercase letters, digits, "_" and "-"');
      }
      $wall = $node->child($id);
      foreach ($wall->keys() as $key) {
        if (!in_array($key, ['tools', 'run'], TRUE)) {
          throw ConfigError::invalidCustomGate($source, 'walls.' . $id, sprintf('unknown option "%s" (accepted: tools, run)', $key));
        }
      }
      $tools = $wall->string('tools');
      // Delimited here, once, the way the guard compiles it: a regex that
      // does not compile is a wall that never matches, which is no wall.
      if (trim($tools) === '' || @preg_match('#' . str_replace('#', '\\#', $tools) . '#', '') === FALSE) {
        throw ConfigError::invalidCustomGate($source, 'walls.' . $id, sprintf('tools must be a regular expression over a tool\'s name; "%s" does not compile', $tools));
      }
      $walls[$id] = [
        'tools' => $tools,
        'run' => GateSettings::readRuleFile($wall, 'run', $source, 'walls.' . $id),
      ];
    }
    return $walls;
  }

  /**
   * Reads the project's own run panel tabs: `panel.tabs.<id>`.
   *
   * Each is a title and a file droost runs to print the tab (PanelTabRunner),
   * with a timeout in seconds (default 5, at most 30): the panel redraws
   * every few seconds, and a slow tab would hold the whole pane.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label.
   *
   * @return array<string, array{title: string, run: string, timeout: int}>
   *   Tab id => its title, file and timeout.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When a tab is malformed: a bad id, one of droost's own, no title, a
   *   file outside the project, or an option it does not take.
   */
  private static function readPanelTabs(TypedArray $root, string $source): array {
    $panel = $root->optionalChild('panel');
    if ($panel === NULL) {
      return [];
    }
    foreach ($panel->keys() as $key) {
      if (!in_array($key, ['tabs', 'open'], TRUE)) {
        throw ConfigError::unknownSetting($source, 'panel.' . $key, ['tabs', 'open']);
      }
    }
    $node = $panel->optionalChild('tabs');
    if ($node === NULL) {
      return [];
    }
    $tabs = [];
    foreach ($node->keys() as $id) {
      $owner = 'panel.tabs.' . $id;
      if (preg_match('#^[a-z0-9][a-z0-9_-]*$#', $id) !== 1) {
        throw ConfigError::invalidCustomGate($source, $owner, 'a tab id is lowercase letters, digits, "_" and "-"');
      }
      if (in_array($id, ['spec', 'activity', 'gates', 'seeker'], TRUE)) {
        throw ConfigError::invalidCustomGate($source, $owner, 'spec, activity, gates and seeker are droost\'s own tabs; give this one another id');
      }
      $tab = $node->child($id);
      foreach ($tab->keys() as $key) {
        if (!in_array($key, ['title', 'run', 'timeout'], TRUE)) {
          throw ConfigError::invalidCustomGate($source, $owner, sprintf('unknown option "%s" (accepted: title, run, timeout)', $key));
        }
      }
      $title = trim($tab->string('title'));
      if ($title === '' || mb_strlen($title) > 24) {
        throw ConfigError::invalidCustomGate($source, $owner, 'title is the tab\'s label, 1 to 24 characters');
      }
      $tabs[$id] = [
        'title' => $title,
        'run' => GateSettings::readRuleFile($tab, 'run', $source, $owner),
        'timeout' => $tab->has('timeout') ? $tab->intInRange('timeout', 1, 30) : 5,
      ];
    }
    return $tabs;
  }

  /**
   * When the droost mod opens the run panel by itself: `panel.open`.
   *
   * `auto` (the default) when a session starts with a run under way,
   * `always` at every session in this project, `never` only when asked
   * (`/droost-panel`).
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label.
   *
   * @return string
   *   One of auto, always, never.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When it is anything else.
   */
  private static function readPanelOpen(TypedArray $root, string $source): string {
    $panel = $root->optionalChild('panel');
    if ($panel === NULL || !$panel->has('open')) {
      return 'auto';
    }
    $open = $panel->string('open');
    if (!in_array($open, ['auto', 'always', 'never'], TRUE)) {
      throw ConfigError::invalidCustomGate($source, 'panel.open', sprintf('must be auto, always or never; got "%s"', $open));
    }
    return $open;
  }

  /**
   * Whether plan asks the human about tests: `tests.ask`.
   *
   * Off by default, which is how every run behaved before it: the gates the
   * levers name decide what is written and run.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label.
   * @param string $preset
   *   The resolved level's name.
   *
   * @return bool
   *   TRUE when plan asks.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When `tests` names anything but `ask`, or asks at a level other than
   *   custom: a "no" turns phpunit off, and only custom's word stands on the
   *   mandatory trio.
   */
  private static function readAskTests(TypedArray $root, string $source, string $preset): bool {
    $tests = $root->optionalChild('tests');
    if ($tests === NULL) {
      return FALSE;
    }
    $unknown = array_values(array_diff(array_map('strval', array_keys($tests->toArray())), ['ask']));
    if ($unknown !== []) {
      throw ConfigError::unknownTestsOption($source, $unknown);
    }
    $ask = $tests->optionalBool('ask', FALSE);
    if ($ask && $preset !== 'custom') {
      throw ConfigError::testsAskNeedsCustom($source, $preset);
    }
    return $ask;
  }

  /**
   * Reads the project scripts only the operator runs.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label.
   *
   * @return list<string>
   *   Project-relative script paths.
   *
   * @throws \Droost\Workflow\Support\DataError
   *   When the value is not a list of strings.
   * @throws \Droost\Workflow\Config\ConfigError
   *   When an entry is not a project path.
   */
  private static function readOperatorOnly(TypedArray $root, string $source): array {
    if (!$root->has('operator_only')) {
      return [];
    }
    $node = $root->child('operator_only');
    $paths = [];
    foreach ($node->keys() as $index) {
      $paths[] = GateSettings::readRuleFile($node, (string) $index, $source, 'operator_only');
    }
    return array_values(array_unique($paths));
  }

  /**
   * Reads the baseline lever: whether a committed baseline is honoured.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label.
   *
   * @return bool
   *   TRUE (the default) to honour a baseline, FALSE for strict mode.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When the block carries an option other than `on`.
   * @throws \Droost\Workflow\Support\DataError
   *   When `on` is not a boolean.
   */
  private static function readBaseline(TypedArray $root, string $source): bool {
    $node = $root->optionalChild('baseline');
    if ($node === NULL) {
      return TRUE;
    }
    foreach ($node->keys() as $key) {
      if (!in_array($key, self::BASELINE_OPTIONS, TRUE)) {
        throw ConfigError::unknownBaselineOption($source, $key);
      }
    }
    return $node->optionalBool('on', TRUE);
  }

  /**
   * Reads the enforcement lever.
   *
   * Orthogonal to the preset on purpose: a repo may pair the factory gate
   * set with enforcement off — not advised, but a lever file is a reviewable
   * diff, and a visible loosening is the honest way to allow it.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label.
   * @param \Droost\Workflow\Config\Enforcement $default
   *   The preset's enforcement.
   *
   * @return \Droost\Workflow\Config\Enforcement
   *   The resolved enforcement.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When the value is outside hard|soft|off.
   */
  private static function readEnforcement(
    TypedArray $root,
    string $source,
    Enforcement $default,
  ): Enforcement {
    if (!$root->has('enforcement')) {
      return $default;
    }
    $name = $root->string('enforcement');
    $enforcement = Enforcement::tryFrom($name);
    if ($enforcement === NULL) {
      throw ConfigError::unknownEnforcement(
        $source,
        $name,
        Enforcement::names(),
      );
    }
    return $enforcement;
  }

  /**
   * Reads the require_run lever.
   *
   * Governs the guard's behaviour when a code edit fires with NO active run:
   * hard blocks it (start a run first, or take an operator-granted bypass),
   * soft nudges once, off is silent. Distinct from enforcement, which governs
   * phase discipline INSIDE a run — a site can want a soft in-run touch and
   * still refuse ungoverned building. Defaults hard: the whole point is that
   * building is where the pipeline must engage, not an opt-in an eager agent
   * can skip. hard | soft | off, same vocabulary as enforcement.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label, for error messages.
   * @param \Droost\Workflow\Config\Enforcement $default
   *   The preset's require_run.
   *
   * @return \Droost\Workflow\Config\Enforcement
   *   The resolved require_run level.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When the value is not one of hard, soft, off.
   */
  private static function readRequireRun(
    TypedArray $root,
    string $source,
    Enforcement $default,
  ): Enforcement {
    if (!$root->has('require_run')) {
      return $default;
    }
    $name = $root->string('require_run');
    $level = Enforcement::tryFrom($name);
    if ($level === NULL) {
      throw ConfigError::unknownRequireRun(
        $source,
        $name,
        Enforcement::names(),
      );
    }
    return $level;
  }

  /**
   * Reads the flow lever.
   *
   * Omitted, the level decides: `low` and `medium` run fast, where each gate
   * runs once at the phase that owns it and complete runs none; the levels
   * above, and a custom file, run strict. The owner's call, 2026-09-29: most
   * Drupal work lands at the bottom two levels, and a repeated sweep there
   * cost more than it caught.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label, for error messages.
   * @param string $preset
   *   The resolved level's name.
   *
   * @return string
   *   `fast` or `strict`.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When the value is neither.
   */
  private static function readFlow(TypedArray $root, string $source, string $preset): string {
    if (!$root->has('flow')) {
      return in_array($preset, ['low', 'medium'], TRUE) ? 'fast' : 'strict';
    }
    $flow = $root->string('flow');
    if (!in_array($flow, PhaseGateMap::FLOWS, TRUE)) {
      throw ConfigError::unknownFlow($source, $flow);
    }

    return $flow;
  }

  /**
   * Reads where follow-up tickets go.
   *
   * `cockpit` is refused unless the cockpit is the project's ticket source:
   * a follow-up promised to a cockpit nobody configured would be written
   * nowhere, and a run would defer its failures into the void.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label, for error messages.
   *
   * @return string
   *   One of LoopState::FOLLOW_UPS.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When the value is unknown, or names a cockpit the file does not.
   */
  private static function readFollowUps(TypedArray $root, string $source): string {
    if (!$root->has('follow_ups')) {
      return 'auto';
    }
    $to = $root->string('follow_ups');
    if (!in_array($to, LoopState::FOLLOW_UPS, TRUE)) {
      throw ConfigError::unknownFollowUps($source, $to);
    }
    if ($to === 'cockpit') {
      $provider = $root->optionalChild('work_item')?->optionalString('provider');
      if ($provider !== 'droost_cockpit') {
        throw ConfigError::followUpsNeedTheCockpit($source);
      }
    }

    return $to;
  }

  /**
   * Reads the custom_code lever (F-154).
   *
   * The directories, relative to the project, whose files `require_run`
   * holds as the project's own code, beside the Drupal trees it always holds.
   * Druplit's modules live at the repository root (`modules/droost_cockpit`,
   * linked into the site by Composer), under no `modules/custom/` segment, so
   * the wall never saw an edit to them. A comma-separated string, as `paths`
   * is.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label, for error messages.
   *
   * @return list<string>
   *   The directories, without leading `./` or trailing slashes.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When an entry is absolute or climbs out of the project.
   */
  private static function readCustomCode(TypedArray $root, string $source): array {
    if (!$root->has('custom_code')) {
      return [];
    }
    $dirs = [];
    foreach (explode(',', $root->string('custom_code')) as $entry) {
      $dir = trim(str_replace('\\', '/', trim($entry)), '/');
      $dir = (string) preg_replace('#^(\./)+#', '', $dir);
      if ($dir === '' || $dir === '.') {
        continue;
      }
      if (str_starts_with(trim($entry), '/') || preg_match('#(^|/)\.\.(/|$)#', $dir) === 1) {
        throw ConfigError::invalidCustomCode($source, trim($entry));
      }
      $dirs[] = $dir;
    }

    return array_values(array_unique($dirs));
  }

  /**
   * Reads the seekers block.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label.
   * @param bool $default
   *   The preset's seeker default, used when the file does not say (off only
   *   at the bottom of the dial, where speed is the point).
   *
   * @return bool
   *   Whether the checkpoint is armed.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When the block carries anything but its one switch.
   * @throws \Droost\Workflow\Support\DataError
   *   When the switch is not a boolean.
   */
  private static function readSeekers(
    TypedArray $root,
    string $source,
    bool $default,
  ): bool {
    $node = $root->optionalChild('seekers');
    if ($node === NULL) {
      return $default;
    }
    foreach ($node->keys() as $key) {
      if (!in_array($key, self::SEEKER_OPTIONS, TRUE)) {
        throw ConfigError::unknownSeekersOption($source, $key);
      }
    }
    return $node->optionalBool('on', $default);
  }

  /**
   * Reads how many seeker inspections the code phase requires.
   *
   * A FLOOR, not a cap: the engine has always required one before the code
   * phase advances, and this makes that number a lever. One is the default
   * and the fast path — a measured run at `medium` spent three rounds and
   * roughly forty minutes inside one code phase because the PACK text, not
   * any level, told it to keep going.
   *
   * Raising it is for rungs where a second pass earns its cost. On the run
   * that prompted the lever the third inspection found a stored XSS that
   * the first two read straight past.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label.
   * @param int $default
   *   The preset's default.
   *
   * @return int
   *   How many inspections are required, at least one.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When the count is below one or above the ceiling.
   */
  private static function readSeekerRounds(
    TypedArray $root,
    string $source,
    int $default,
  ): int {
    $node = $root->optionalChild('seekers');
    if ($node === NULL) {
      return $default;
    }
    $rounds = $node->optionalInt('rounds', $default);
    if ($rounds < 1 || $rounds > self::MAX_SEEKER_ROUNDS) {
      throw ConfigError::seekerRoundsOutOfRange($source, $rounds, self::MAX_SEEKER_ROUNDS);
    }
    return $rounds;
  }

  /**
   * The open findings a level holds a run on when the file does not say.
   *
   * `high` and above hold on an open CRITICAL (F-35); below that, and at
   * `custom`, the seeker's findings are advisory unless `seekers.holds`
   * says otherwise.
   *
   * @param string $preset
   *   The level.
   *
   * @return string
   *   One of SEEKER_HOLDS.
   */
  public static function defaultSeekerHolds(string $preset): string {
    return in_array($preset, ['high', 'xhigh', 'max', 'factory'], TRUE) ? 'critical' : 'none';
  }

  /**
   * Reads which open seeker findings hold the run.
   *
   * A lever because `custom` owns every lever (0.14.15) and had no way to say
   * "an open CRITICAL holds this run": a client's first observed run left
   * code at `custom` with the
   * pack's "open CRITICAL or MEDIUM rows hold the run" enforced by nothing.
   * `critical` holds on an open CRITICAL, `high` on an open CRITICAL or
   * HIGH, `medium` on any of the three, `none` on none. LOWs never hold.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label.
   * @param string $default
   *   The level's default.
   *
   * @return string
   *   One of SEEKER_HOLDS.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When the value is not one of them.
   */
  private static function readSeekerHolds(TypedArray $root, string $source, string $default): string {
    $node = $root->optionalChild('seekers');
    $holds = $node?->optionalString('holds', $default) ?? $default;
    if (!in_array($holds, self::SEEKER_HOLDS, TRUE)) {
      throw ConfigError::seekerHoldsUnknown($source, $holds);
    }
    return $holds;
  }

  /**
   * Reads whether the complete phase needs an inspection of its own.
   *
   * Off by default: the inspection is a code-phase step (F-35). On, complete
   * does not finish until a seeker has inspected the run during complete,
   * and `holds` applies to that inspection's findings too.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   *
   * @return bool
   *   Whether complete requires its own inspection.
   */
  private static function readSeekerAtComplete(TypedArray $root): bool {
    return $root->optionalChild('seekers')?->optionalBool('at_complete', FALSE) ?? FALSE;
  }

  /**
   * Reads the optional work_item block.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label.
   *
   * @return \Droost\Workflow\Config\WorkItemSettings|null
   *   The parsed settings, or NULL when the block is absent.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When the block carries an option it does not define.
   * @throws \Droost\Workflow\Support\DataError
   *   When a value is the wrong type.
   */
  private static function readWorkItem(
    TypedArray $root,
    string $source,
  ): ?WorkItemSettings {
    $node = $root->optionalChild('work_item');
    if ($node === NULL) {
      return NULL;
    }
    return WorkItemSettings::fromNode($node, $source);
  }

  /**
   * One gate's resolved levers.
   *
   * @param string $name
   *   A name from GateSettings::KNOWN_GATES.
   *
   * @return \Droost\Workflow\Config\GateSettings
   *   The gate.
   *
   * @throws \InvalidArgumentException
   *   When the name is not a known gate — a programming error, not a config
   *   one, since every known gate is always present.
   */
  public function gate(string $name): GateSettings {
    if (!isset($this->gates[$name])) {
      throw new \InvalidArgumentException(
        sprintf('No such gate: %s', $name),
      );
    }
    return $this->gates[$name];
  }

  /**
   * Every gate's resolved levers as plain data.
   *
   * This is what a run records and a report renders, so that "which levers
   * was this run actually held to" is answerable from the artefacts alone.
   *
   * @return array<string, array<string, int|string|bool>>
   *   Gate name to its "on" flag and options.
   */
  public function resolvedGates(): array {
    $out = [];
    foreach ($this->gates as $name => $gate) {
      $out[$name] = $gate->toArray();
    }
    return $out;
  }

  /**
   * The phase names this run executes.
   *
   * @return list<string>
   *   The backing values, in execution order.
   */
  public function phaseNames(): array {
    return array_map(
      static fn (Phase $p): string => $p->value,
      $this->phases,
    );
  }

  /**
   * Reads the mode.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label.
   * @param \Droost\Workflow\Config\Mode $default
   *   The preset's mode.
   *
   * @return \Droost\Workflow\Config\Mode
   *   The mode.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When the name is not a known mode.
   * @throws \Droost\Workflow\Support\DataError
   *   When the value is not a string.
   */
  private static function readMode(
    TypedArray $root,
    string $source,
    Mode $default,
  ): Mode {
    if (!$root->has('mode')) {
      return $default;
    }
    $name = $root->string('mode');
    // resolve(), not tryFrom(): the installer wrote `automated`/`pair` into
    // every site's lever file before the rename, and those files must keep
    // loading.
    $mode = Mode::resolve($name);
    if ($mode === NULL) {
      throw ConfigError::unknownMode($source, $name, Mode::names());
    }
    return $mode;
  }

  /**
   * Reads `lead:`, or NULL to follow the mode.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The file, for the error.
   *
   * @return string|null
   *   `human-led`, `autonomous`, or NULL.
   */
  private static function readLead(TypedArray $root, string $source): ?string {
    if (!$root->has('lead')) {
      return NULL;
    }
    $lead = $root->string('lead');
    if (!in_array($lead, ['human-led', 'autonomous'], TRUE)) {
      throw ConfigError::unknownLead($source, $lead);
    }
    return $lead;
  }

  /**
   * Reads who may edit the site's settings.php.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label.
   *
   * @return string
   *   `operator` (the default) or `agent`.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When the value is neither.
   * @throws \Droost\Workflow\Support\DataError
   *   When the value is not a string.
   */
  private static function readSiteSettings(TypedArray $root, string $source): string {
    if (!$root->has('site_settings')) {
      return 'operator';
    }
    $holder = $root->string('site_settings');
    if (!in_array($holder, ['operator', 'agent'], TRUE)) {
      throw ConfigError::unknownSiteSettings($source, $holder);
    }
    return $holder;
  }

  /**
   * Reads the phase sequence.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label.
   *
   * @return list<\Droost\Workflow\Config\Phase>
   *   The phases, in execution order.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When a name is unknown, a required phase is dropped, or the order is
   *   not a subsequence of the canonical one.
   * @throws \Droost\Workflow\Support\DataError
   *   When the value is not a list of strings.
   */
  private static function readPhases(
    TypedArray $root,
    string $source,
  ): array {
    if (!$root->has('phases')) {
      return Phase::canonical();
    }

    $names = $root->stringList('phases');
    $phases = [];
    foreach ($names as $name) {
      // "document" was a real phase when this key was last honoured (0.3's
      // five), so a file that lists it is speaking the vocabulary the key
      // belongs to. The key is superseded anyway; refusing the file over a
      // word that was correct when written would punish exactly the files
      // the deprecation notice exists to shepherd.
      if ($name === 'document') {
        continue;
      }
      $phase = Phase::tryFrom($name);
      if ($phase === NULL) {
        throw ConfigError::unknownPhase($source, $name, Phase::names());
      }
      $phases[] = $phase;
    }

    foreach (Phase::REQUIRED as $required) {
      if (!in_array($required, $phases, TRUE)) {
        throw ConfigError::missingRequiredPhase($source, $required);
      }
    }

    // Duplicates are checked before ordering. The subsequence test rejects
    // both, but telling someone their phases are "out of order" when they
    // merely repeated one sends them looking in the wrong place.
    $seen = [];
    foreach ($names as $name) {
      if (isset($seen[$name])) {
        throw ConfigError::duplicatePhase($source, $name);
      }
      $seen[$name] = TRUE;
    }

    if (!Phase::isSubsequence($phases)) {
      throw ConfigError::phasesOutOfOrder($source, $names);
    }

    return $phases;
  }

  /**
   * What a named preset would have decided, and the file decided instead.
   *
   * Narrow on purpose, because a notice nobody reads is not a notice. It is
   * asked only when the file NAMES a preset — a file that names none never
   * read the dial, whatever it defaults to — never for `custom`, which IS
   * "the values spelled out below", and for gates only in the loosening
   * direction: a gate the level runs and this file does not.
   *
   * @param \Droost\Workflow\Config\Preset $base
   *   The preset as resolved.
   * @param \Droost\Workflow\Config\Mode $mode
   *   The mode the file resolved to.
   * @param array<string, \Droost\Workflow\Config\GateSettings> $gates
   *   The gates the file resolved to.
   * @param int $retries
   *   The retry budget the file resolved to.
   * @param \Droost\Workflow\Config\Enforcement $enforcement
   *   The enforcement the file resolved to.
   * @param bool $seekers
   *   Whether seekers run.
   *
   * @return list<string>|null
   *   One phrase per overridden lever, or NULL when the dial is intact.
   */
  private static function dialOverrides(
    Preset $base,
    Mode $mode,
    array $gates,
    int $retries,
    Enforcement $enforcement,
    bool $seekers,
  ): ?array {
    if ($base->name === 'custom') {
      return NULL;
    }
    $differences = [];
    if ($mode !== $base->mode) {
      $differences[] = sprintf(
        'mode (%s says %s, this file says %s)',
        $base->name,
        $base->mode->value,
        $mode->value,
      );
    }
    if ($enforcement !== $base->enforcement) {
      $differences[] = sprintf(
        'enforcement (%s says %s, this file says %s)',
        $base->name,
        $base->enforcement->value,
        $enforcement->value,
      );
    }
    if ($seekers !== $base->seekers) {
      $differences[] = sprintf(
        'seekers.on (%s says %s, this file says %s)',
        $base->name,
        $base->seekers ? 'true' : 'false',
        $seekers ? 'true' : 'false',
      );
    }
    if ($retries !== $base->maxGateRetries) {
      $differences[] = sprintf(
        'max_gate_retries (%s says %d, this file says %d)',
        $base->name,
        $base->maxGateRetries,
        $retries,
      );
    }
    // Gates: only the ones the level RUNS and this file does not.
    //
    // Not every difference. A tuning lever (a level, a standard, a path set)
    // is the ordinary reason to write this file at all, and a gate the file
    // turns ON that the level leaves off is somebody asking for MORE — both
    // would drown the line that matters. What was invisible, and what this
    // file's own rationale calls out as needing to be visible, is the
    // loosening: `preset: max` with three of max's gates quietly off.
    foreach ($base->gates as $name => $preset) {
      $resolved = $gates[$name] ?? NULL;
      if ($resolved !== NULL && $preset->on && !$resolved->on) {
        // The loop's own condition settles both values, so they are stated
        // rather than re-derived from it.
        $differences[] = sprintf(
          'gates.%s.on (%s says true, this file says false)',
          $name,
          $base->name,
        );
      }
    }
    // And a gate's OPTIONS, in the loosening direction only. `phpstan: { level:
    // 1 }` under `preset: max` is the same loosening as switching phpstan off,
    // written one line lower down — and on a live site the notice named six
    // levers and not that one (F-11). Tuning stays out, as before: a path
    // set, a timeout, a TIGHTER level or standard are the ordinary reasons to
    // write this file, and would drown the line that matters.
    foreach ($base->gates as $name => $preset) {
      $resolved = $gates[$name] ?? NULL;
      if ($resolved === NULL || !$preset->on || !$resolved->on) {
        continue;
      }
      foreach (self::loosenedOptions($name, $base->name, $preset, $resolved) as $line) {
        $differences[] = $line;
      }
    }
    return $differences === [] ? NULL : $differences;
  }

  /**
   * Which of a gate's options this file set LOOSER than the preset's base.
   *
   * Two shapes of option can loosen. A threshold — phpstan's level, the
   * mutation and coverage floors — loosens when the file's number is lower
   * than the base's (phpstan's `max` ranks above every number). A standard
   * list — phpcs's — loosens when the file keeps some of the base's standards
   * and drops the rest; adding one is tightening, and a wholesale swap is a
   * different standard rather than less of the same one. Neither is named.
   *
   * @param string $gate
   *   The gate.
   * @param string $preset
   *   The base preset's name, for the sentence.
   * @param \Droost\Workflow\Config\GateSettings $base
   *   The preset's settings for the gate.
   * @param \Droost\Workflow\Config\GateSettings $resolved
   *   The file's.
   *
   * @return list<string>
   *   One line per loosened option.
   */
  private static function loosenedOptions(string $gate, string $preset, GateSettings $base, GateSettings $resolved): array {
    $lines = [];
    foreach (self::THRESHOLDS[$gate] ?? [] as $option) {
      $was = self::rank($base->option($option));
      $now = self::rank($resolved->option($option));
      if ($was !== NULL && $now !== NULL && $now < $was) {
        $lines[] = sprintf(
          'gates.%s.%s (%s says %s, this file says %s)',
          $gate,
          $option,
          $preset,
          self::scalar($base->option($option)),
          self::scalar($resolved->option($option)),
        );
      }
    }
    if ($gate === 'phpcs') {
      $was = self::standards($base->option('standard'));
      $now = self::standards($resolved->option('standard'));
      // An option the file never wrote resolves to nothing here and to the
      // preset's value at run time — there is no loosening to name. And a
      // list swapped WHOLESALE (`PSR12` on a project the level thinks is
      // Drupal) is a different choice, not a smaller one: only keeping some
      // of the preset's own standards while dropping the rest is loosening.
      $dropped = $was === NULL || $now === NULL || array_intersect($was, $now) === []
        ? []
        : array_values(array_diff($was, $now));
      if ($dropped !== []) {
        $lines[] = sprintf(
          'gates.phpcs.standard (%s says %s, this file drops %s)',
          $preset,
          implode(',', $was),
          implode(',', $dropped),
        );
      }
    }

    return $lines;
  }

  /**
   * The options where a lower number is a looser gate.
   */
  private const THRESHOLDS = [
    'phpstan' => ['level'],
    'mutation' => ['msi_min'],
    'coverage' => ['min'],
  ];

  /**
   * A threshold option as a comparable number; phpstan's `max` outranks all.
   *
   * @param mixed $value
   *   The option.
   *
   * @return int|null
   *   The rank, or NULL when the option is not a threshold this can read.
   */
  private static function rank(mixed $value): ?int {
    if (is_int($value)) {
      return $value;
    }
    if (is_string($value)) {
      if (strtolower(trim($value)) === 'max') {
        return PHP_INT_MAX;
      }
      return is_numeric($value) ? (int) $value : NULL;
    }
    return NULL;
  }

  /**
   * A comma-separated standards option as a trimmed list.
   *
   * @param mixed $value
   *   The option.
   *
   * @return list<string>|null
   *   The standards named, in order; NULL when the option is not set.
   */
  private static function standards(mixed $value): ?array {
    if (!is_string($value) || trim($value) === '') {
      return NULL;
    }
    return array_values(array_filter(array_map(trim(...), explode(',', $value)), static fn (string $s): bool => $s !== ''));
  }

  /**
   * A scalar option for a sentence.
   *
   * @param mixed $value
   *   The option.
   *
   * @return string
   *   Its spelling.
   */
  private static function scalar(mixed $value): string {
    return is_scalar($value) ? (string) $value : '?';
  }

  /**
   * Scopes the front-end trio to the PHP pair's paths when the file gave none.
   *
   * From xhigh up the level turns eslint, stylelint and prettier on, and the
   * executor scopes each ONLY by its own `paths` — with none, they run
   * unscoped over the repository root. phpcs's `paths` already names where
   * the project's own code lives, and it is the same place for both, so an
   * unscoped trio gate takes them. A trio gate given its own paths keeps them;
   * one the level leaves off is not touched. Found preparing D70 round 2.
   *
   * @param array<string, \Droost\Workflow\Config\GateSettings> $gates
   *   Every known gate, resolved.
   *
   * @return array<string, \Droost\Workflow\Config\GateSettings>
   *   The same set, the trio scoped.
   */
  private static function scopeTrioLikeThePair(array $gates): array {
    $pair = $gates['phpcs']->option('paths') ?? NULL;
    if (!is_string($pair) || $pair === '') {
      return $gates;
    }
    foreach (['eslint', 'stylelint', 'prettier'] as $name) {
      $gate = $gates[$name] ?? NULL;
      if ($gate === NULL || !$gate->on || $gate->option('paths') !== NULL) {
        continue;
      }
      $options = [];
      foreach (GateSettings::optionNames($name) as $option) {
        $value = $gate->option($option);
        if ($value !== NULL) {
          $options[$option] = $value;
        }
      }
      $options['paths'] = $pair;
      $gates[$name] = new GateSettings($name, TRUE, $options);
    }
    return $gates;
  }

  /**
   * Whether the file itself spells out `gates.phpcs.standard`.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document.
   *
   * @return bool
   *   TRUE when the operator wrote the standard down.
   */
  private static function fileSetsStandard(TypedArray $root): bool {
    try {
      return $root->optionalChild('gates')?->optionalChild('phpcs')?->has('standard') ?? FALSE;
    }
    catch (\Throwable) {
      // `gates.phpcs: false` and other non-mapping spellings: not a standard.
      return FALSE;
    }
  }

  /**
   * Reads the gate overrides onto the preset's base set.
   *
   * @param \Droost\Workflow\Support\TypedArray $root
   *   The document root.
   * @param string $source
   *   The document label.
   * @param array<string, \Droost\Workflow\Config\GateSettings> $base
   *   The preset's gate set.
   * @param list<string> $deprecations
   *   Accumulates supersession notices (mandatory-gate disarm attempts).
   * @param bool $custom
   *   Whether the file names `preset: custom`, where its word on the
   *   mandatory trio stands like its word on any other gate.
   *
   * @return array<string, \Droost\Workflow\Config\GateSettings>
   *   Every known gate, resolved.
   *
   * @throws \Droost\Workflow\Config\ConfigError
   *   When a gate or one of its options is unknown.
   * @throws \Droost\Workflow\Support\DataError
   *   When a value has the wrong type or falls outside its range.
   */
  private static function readGates(
    TypedArray $root,
    string $source,
    array $base,
    array &$deprecations = [],
    bool $custom = FALSE,
  ): array {
    $node = $root->optionalChild('gates');
    if ($node === NULL) {
      return $base;
    }

    $gates = $base;
    foreach ($node->keys() as $name) {
      // gates.custom is a namespace, not a gate: each child becomes a
      // custom:<name> gate built whole from its entry (no preset base to
      // overlay). Appended after the named set so reports keep a stable
      // named-then-custom order.
      if ($name === 'custom') {
        foreach ($node->child('custom')->keys() as $key) {
          $gates[GateSettings::CUSTOM_PREFIX . $key] =
            GateSettings::customFromNode($key, $node->child('custom')->child($key), $source);
        }
        continue;
      }
      // RETIRED WITH DROOST'S DRUPAL MODULE (2026-10-19): gates a Drupal
      // module contributed, and the four gates a booted site answered. A file
      // that still names them is told, once, where each went, and loads: a
      // lever file is version-controlled intent, and refusing it would stop
      // every run in a project that has not moved yet.
      // A PROJECT'S OWN GATE, by its own name: an entry that carries `run`
      // (a file) or `cmd` (one line) is a gate the project declares, the same
      // as one under `custom:`. A retired name used this way is the project
      // taking the gate back as its own (`config_clean: { cmd: … }`).
      $own = $node->child($name);
      if (!in_array($name, GateSettings::KNOWN_GATES, TRUE) && ($own->has('run') || $own->has('cmd'))) {
        $gates[GateSettings::CUSTOM_PREFIX . $name] = GateSettings::customFromNode($name, $own, $source);
        continue;
      }
      if (isset(GateSettings::RETIRED_GATES[$name])) {
        $deprecations[] = ConfigError::retiredGateNotice($source, $name, GateSettings::RETIRED_GATES[$name]);
        continue;
      }
      if (!GateSettings::isKnown($name)) {
        throw ConfigError::unknownGate(
          $source,
          $name,
          GateSettings::KNOWN_GATES,
        );
      }
      $entry = $node->child($name);
      // The mandatory trio cannot be disarmed FROM THIS BLOCK. A disarm
      // attempt is treated exactly like the retired phases key: validated
      // vocabulary, recorded notice, superseded value — never silently
      // obeyed, never fatal. The stripped entry still overlays, so tuning
      // levers beside the attempt ("on: false" next to a paths list) keep
      // their effect.
      //
      // The guard on the base's own switch is the one deliberate exception:
      // the `low` preset's BASE turns phpunit off — the mandate exists to stop
      // a gate being disarmed silently, and `preset: low` is one loud line, so
      // the base is allowed what an override is not. When the base already
      // has the gate off, `on: false` here is redundant, not an attempt, and
      // earns no notice claiming the gate "stays on".
      //
      // `preset: custom` is the other exception, and a whole one (owner,
      // 2026-10-12: "custom should be able to change anything and
      // everything"). A file that names custom has chosen to own every lever
      // in one reviewable line, so its word on the trio stands: off is
      // recorded off and report mode reports, as at any other gate.
      if (!$custom && in_array($name, GateSettings::MANDATORY, TRUE)) {
        $raw = $entry->toArray();
        $attempted = [];
        // Whether this overlay leaves the gate ON, which is a different
        // question from whether the base had it on. Gating the WHOLE block on
        // the base's switch was a hole with a working exploit:
        //
        //     preset: low                        # the base turns phpunit off
        //     gates: { phpunit: { on: true, mode: report } }
        //
        // The guard was skipped entirely, so both keys applied together and a
        // mandatory gate ran in report mode with no notice recorded — it finds
        // failures and the phase advances over them. Two docblocks and the
        // README say that is impossible; it was one line away.
        // `on: false` is an ATTEMPT only when the base had the gate on. The
        // `low` preset's base turns phpunit off — the mandate exists to stop a
        // gate being disarmed silently, and `preset: low` is one loud line, so
        // the base is allowed what an override is not. Beside an already-off
        // base, `on: false` is redundant rather than an attempt, and earns no
        // notice claiming the gate "stays on".
        if ($gates[$name]->on && array_key_exists('on', $raw) && $raw['on'] === FALSE) {
          $attempted[] = 'on: false';
          unset($raw['on']);
        }
        // AFTER the strip above, and the first cut of this had it before —
        // which was a worse hole than the one it closed. With the base on and
        // the overlay saying `on: false, mode: report`, the strip fired (the
        // gate stays on) while $willBeOn had already been computed as FALSE
        // from the `on` key that was about to be removed. The mode guard was
        // then skipped, the gate ran, and its failure was demoted to
        // `reported`, which does not block. That worked at `max`, the default
        // preset, where the hole it replaced needed `preset: low` — and a
        // notice WAS recorded for the `on: false`, so it read as handled.
        //
        // Read it from $raw as it now stands, which is what the overlay will
        // actually apply.
        $willBeOn = array_key_exists('on', $raw) ? $raw['on'] === TRUE : $gates[$name]->on;
        // Mode and level are judged against where the overlay LEAVES the gate,
        // so they are caught whatever the base said — and left alone when the
        // gate ends up off, where neither means anything.
        if ($willBeOn && $name === 'phpstan' && ($raw['level'] ?? NULL) === 'off') {
          $attempted[] = 'level: off';
          unset($raw['level']);
        }
        // Report mode on a mandatory gate is a disarm by another name: the
        // gate would run and the phase would advance over its failure. Same
        // treatment — validated, noticed, superseded.
        if ($willBeOn && ($raw['mode'] ?? NULL) === 'report') {
          $attempted[] = 'mode: report';
          unset($raw['mode']);
        }
        if ($attempted !== []) {
          $deprecations[] = ConfigError::mandatoryGateNotice(
            $source,
            $name,
            implode('", "', $attempted),
          );
          $entry = TypedArray::authored($raw);
        }
      }
      $gates[$name] = $gates[$name]->overlay($entry, $source);
    }

    return $gates;
  }

}
