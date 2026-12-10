<?php

declare(strict_types=1);

namespace Droost\Workflow\Pack;

use Droost\Workflow\Config\ConfigLocator;
use Droost\Workflow\Config\PhpcsStandard;
use Droost\Workflow\State\RunStateStore;
use Droost\Workflow\Support\TypedArray;

/**
 * Installs the pack into a consuming repository.
 *
 * Pure PHP, deliberately. droost already has a harness installer that writes
 * .claude/skills/, but it is a Drupal service and needs a booted container —
 * which the CLI surface, by definition, does not have. So the semantics are
 * borrowed rather than the code: druplit's copy behaviour (a manifest as the
 * sole enumerator, fail-closed, truncating writes so a re-run is idempotent)
 * and droost's ownership behaviour (a sentinel per directory, and only
 * sentinel-bearing directories may be touched again).
 *
 * The lever file is treated differently from everything else: written when
 * absent, never refreshed. The pack is ours; the configuration is the user's.
 */
final class PackMaterializer {

  /**
   * Where the pack says the binary is, as shipped.
   */
  public const DEFAULT_BINARY = 'vendor/bin/droost';

  /**
   * The package root, where the pack/ directory lives.
   */
  private readonly string $packageRoot;

  /**
   * Constructs a PackMaterializer.
   *
   * @param string|null $packageRoot
   *   The package root, or NULL to derive it from this file's location.
   */
  public function __construct(?string $packageRoot = NULL) {
    $this->packageRoot = rtrim(
      $packageRoot ?? dirname(__DIR__, 2),
      '/',
    );
  }

  /**
   * Installs the pack into a project.
   *
   * @param string $projectRoot
   *   The repository to install into.
   * @param list<string> $takeUpstream
   *   Pack destinations whose local drift is discarded in favour of the
   *   shipped version. The single value 'all' takes every drifted file. Empty
   *   (the default) keeps every user-edited file, as drift-aware init does.
   *
   * @return \Droost\Workflow\Pack\InitReport
   *   What was written and what was left alone.
   *
   * @throws \Droost\Workflow\Pack\PackError
   *   When a destination directory exists but is not ours, when a pack file
   *   is missing from this package, or when a write fails.
   * @throws \InvalidArgumentException
   *   When the project root is empty, the filesystem root, or not a
   *   directory.
   */
  public function init(string $projectRoot, array $takeUpstream = []): InitReport {
    $root = TypedArray::requireProjectRoot($projectRoot);
    // --take-upstream: 'all', or specific destination paths, whose drift is
    // deliberately discarded to take the shipped version. Everything else that
    // drifted is still kept.
    $takeAll = in_array('all', $takeUpstream, TRUE);

    // Check every directory before writing anything. A half-installed pack
    // where the refusal happened on the sixth file is worse than one that
    // refused up front, because the agent would find some skills present and
    // conclude the install worked.
    // The skills droost's site modules ship join the pack's, read from the
    // module the site has (B3, 2026-10-24).
    $moduleSkills = PackManifest::moduleSkills($root);
    $owned = array_values(array_unique([
      ...PackManifest::ownedDirectories(),
      ...array_map('dirname', array_keys($moduleSkills)),
    ]));
    foreach ($owned as $relative) {
      $this->assertOursOrAbsent($root . '/' . $relative, $relative);
    }
    // EVERY REFUSAL BEFORE THE FIRST WRITE (F-485). A settings.json that
    // will not parse was refused where it is merged, after the skills, the
    // lever file and the AGENTS.md block that says the pipeline is
    // enforced: exit 2, that claim on disk, and no guard wired.
    $this->assertSettingsCanBeMerged($root);
    $this->assertSettingsCanBeMerged($root, PackManifest::CODEX_HOOKS);
    // AND EACH DIRECTORY MARKED AS IT IS MADE. The marker that says a
    // directory is droost's was planted after every file was written, so
    // an init killed in between left its directories unmarked and the next
    // one refused them as somebody else's.
    foreach ($owned as $relative) {
      $this->makeDirectory($root . '/' . $relative, $relative);
      $this->plantSentinel($root . '/' . $relative, $relative);
    }

    // Drift-aware materialisation. pack.lock records the hash of what droost
    // last shipped for each file; a file whose on-disk hash still matches is
    // refreshed, one the user has since edited is KEPT and reported. First
    // init (no lock) writes everything, as before.
    $report = new InitReport();
    $lock = $this->readLock($root);
    $newLock = [];
    $binary = $this->binaryFor($root);
    $sources = [];
    foreach (PackManifest::FILES as $source => $destination) {
      $sources[$destination] = $this->readSource($source);
    }
    foreach ($moduleSkills as $destination => $file) {
      $contents = @file_get_contents($file);
      if ($contents === FALSE) {
        throw PackError::sourceMissing($file);
      }
      $sources[$destination] = $contents;
    }
    foreach ($sources as $destination => $shipped) {
      // Rendered with the binary's real path (F-166), and locked as rendered,
      // so drift is judged against what this init wrote.
      $lastShipped = is_string($lock[$destination] ?? NULL)
        ? $lock[$destination]
        : NULL;
      $to = $root . '/' . $destination;
      // WITH NO RECORD OF HAVING WRITTEN IT, A FILE THAT DIFFERS IS KEPT
      // (F-486). The lock is in the state directory, which git ignores, so
      // a clone has none; with none nothing counted as changed, and init
      // wrote the shipped file over every skill a project had customised.
      // Without the lock droost cannot show it wrote the file, so it does
      // not overwrite it: it is named as drifted, and `--take-upstream`
      // replaces it.
      $drifted = is_file($to) && !hash_equals(
        $lastShipped ?? hash('sha256', $shipped),
        hash('sha256', (string) file_get_contents($to)),
      );
      $take = $takeAll || in_array($destination, $takeUpstream, TRUE);
      if ($drifted && !$take) {
        // Edited since droost shipped it, and not named in --take-upstream:
        // keep it, hold the lock at what we last wrote so the next init still
        // sees the edit.
        $report = $report->withDrifted($destination);
        if ($lastShipped !== NULL) {
          $newLock[$destination] = $lastShipped;
        }
        continue;
      }
      // Not drifted (refresh), or drifted but --take-upstream said take it.
      // Whether it CHANGED is a different question from whether it was
      // written, and the report used to conflate them — announcing "wrote 21
      // file(s)" about a project where nothing moved.
      $unchanged = is_file($to)
        && hash_equals(hash('sha256', $shipped), hash('sha256', (string) file_get_contents($to)));
      $this->writeFile($destination, $to, $shipped);
      $report = $unchanged
        ? $report->withCurrent($destination)
        : $report->withWritten($destination);
      $newLock[$destination] = hash('sha256', $shipped);
    }
    // A module skill an earlier init wrote and no module ships now goes, as
    // the pack's own files would; one edited since is the user's and stays.
    $emptied = [];
    foreach ($lock as $destination => $lastShipped) {
      if (isset($newLock[$destination]) || !PackManifest::isModuleSkillPath($destination)) {
        continue;
      }
      $to = $root . '/' . $destination;
      if (!is_file($to)) {
        continue;
      }
      if (!is_file(dirname($to) . '/' . PackManifest::SENTINEL) || !hash_equals($lastShipped, (string) hash_file('sha256', $to))) {
        $report = $report->withKept($destination);
        $newLock[$destination] = $lastShipped;
        continue;
      }
      @unlink($to);
      $emptied[dirname($to)] = TRUE;
      $report = $report->withRemoved($destination);
    }
    // A skill's directory goes once nothing but its marker is left in it.
    foreach (array_keys($emptied) as $dir) {
      if (array_diff(scandir($dir) ?: [], ['.', '..', PackManifest::SENTINEL]) === []) {
        @unlink($dir . '/' . PackManifest::SENTINEL);
        @rmdir($dir);
      }
    }
    // `.agents/skills/` exists for the module skills alone unless the
    // project had it: it goes when they leave it empty, and stays otherwise.
    if ($emptied !== []) {
      @rmdir($root . '/.agents/skills');
      @rmdir($root . '/.agents');
    }
    $this->writeLock($root, $newLock);

    $report = $this->installConfig($root, $report);
    // The one thing a host that is not Claude Code actually receives, and the
    // one surface every host auto-loads. Written here rather than only by
    // droost's drush installer, which is where it lived until 2026-09-15 — so
    // the documented CLI route produced an installed pipeline that no agent
    // was ever told about. That is eval T01's headline miss, shipped as the
    // default for every non-Drupal consumer.
    $project = is_file($root . '/' . ConfigLocator::AGENTS) ? (string) file_get_contents($root . '/' . ConfigLocator::AGENTS) : '';
    $agents = AgentsBlock::write($root, AgentsBlock::paragraphs($binary, $project));
    if ($agents === 'failed') {
      throw PackError::unwritable(AgentsBlock::FILE, 'the write did not complete');
    }
    $report = $agents === 'kept'
      ? $report->withKept(AgentsBlock::FILE)
      : $report->withWritten(AgentsBlock::FILE);
    $report = $this->wireClaudeSettings($root, $report);
    $report = $this->wireCodexHooks($root, $report);
    // The copy an earlier init made, which nothing calls once the hooks name
    // the package's guard: left behind, it would read as the enforcement
    // while enforcing nothing.
    if (is_file($root . '/' . PackManifest::LEGACY_GUARD)) {
      @unlink($root . '/' . PackManifest::LEGACY_GUARD);
    }
    return $this->ensureGitignore($root, $report);
  }

  /**
   * Wires the enforcement guard into .claude/settings.json.
   *
   * A merge, never a copy: settings.json is the user's file and may carry
   * their own hooks. Ours are recognised by their command string, so a
   * re-run is idempotent and a project that already carries them reports
   * "kept". An existing file that does not parse is refused rather than
   * clobbered — rewriting a file we could not read would destroy hooks we
   * never saw.
   *
   * @param string $root
   *   The project root.
   * @param \Droost\Workflow\Pack\InitReport $report
   *   The report so far.
   *
   * @return \Droost\Workflow\Pack\InitReport
   *   The report, extended.
   *
   * @throws \Droost\Workflow\Pack\PackError
   *   When an existing settings.json cannot be parsed, or the write fails.
   */
  private function wireClaudeSettings(
    string $root,
    InitReport $report,
  ): InitReport {
    // Anchor the script to $CLAUDE_PROJECT_DIR, not a bare relative path.
    // Claude Code runs a hook from the invoking tool's cwd, and the agent's
    // Bash tool persists a cwd that moves the moment it runs `cd` — after
    // which `php .claude/hooks/…` fails to open the file and the guard
    // silently stops enforcing (seen live: "Could not open input file",
    // non-blocking, on every Bash call once the agent had cd'd away). The env
    // var is set for every hook execution and is the documented way to
    // reference project files from a hook; the double quotes tolerate a space
    // in the path. The guard resolves the same var internally for its run
    // state, so both the script and what it reads are project-anchored.
    // THE GUARD IN THE PACKAGE (droost off Drupal, 2026-10-19): no copy in
    // the project. Each entry calls the package's entry point and names the
    // harness, so the guard translates the payload it was handed; the guard
    // protects the package it runs from, run or no run.
    $guard = 'php "' . $this->guardEntry($root) . '"';
    // Nine wirings of one script; four of them on PreToolUse with different
    // matchers, so this is a list of (event, entry) pairs and presence is
    // checked per COMMAND, not per event — an install that already carries
    // the edit guard still gets the Bash guard added (R23-F2).
    $wanted = [
      ['PreToolUse', [
        'matcher' => 'Edit|Write|MultiEdit|NotebookEdit',
        'hooks' => [['type' => 'command', 'command' => $guard . ' pre-tool-use --harness=claude']],
      ],
      ],
      ['PreToolUse', [
        'matcher' => 'Bash',
        'hooks' => [['type' => 'command', 'command' => $guard . ' operator-commands --harness=claude']],
      ],
      ],
      // RECORDING ONLY, and the reason it is a third registration rather
      // than a wider matcher on one of the two above (F-37). A hook fires for
      // the tools its matcher names; the two walls name the edit tools and
      // Bash, so no MCP call has ever reached this guard — not Playwright,
      // not droost's own tools. A live run recorded 94 rows across three tool
      // names, zero of them `mcp__*`, while the agent drove a browser
      // throughout, and the step that counts those rows wedged the run.
      //
      // Widening a refusal matcher to `.*` would put every third-party tool's
      // arguments through the file-path and shell checks. This entry runs
      // none of droost's file and shell refusals: `record` returns before
      // them. A project's own walls (droost/droost.yml `walls`) can refuse
      // here, the calls their `tools` regex names, and so can the run, for
      // droost's own site tools offered over MCP (`…__tool_api__droost_*`),
      // held as `drush droost:tool` is.
      ['PreToolUse', [
        'matcher' => 'mcp__.*',
        'hooks' => [['type' => 'command', 'command' => $guard . ' record --harness=claude']],
      ],
      ],
      ['Stop', [
        'hooks' => [['type' => 'command', 'command' => $guard . ' stop --harness=claude']],
      ],
      ],
      // GUIDANCE, after the call (owner, 2026-10-02: "we guide it, not
      // enforce it"). On PostToolUse, so the call has already run and the
      // entry can refuse nothing: it adds a note beside the result when the
      // agent searches core, contrib or vendor, hand-writes a file a
      // generator makes, or writes its spec before consulting droost with
      // it.
      ['PostToolUse', [
        'matcher' => 'Bash|Grep|Glob|Write|Edit|MultiEdit',
        'hooks' => [['type' => 'command', 'command' => $guard . ' nudge --harness=claude']],
      ],
      ],
      // The human's answers to an intake's questions, recorded as they were
      // given (0.14): the dialog's result is the human's, and `intake check`
      // holds the intake's questions.md to it. Records only while an intake
      // is open; never refuses.
      // WHICH SUBAGENTS RAN (0.14.18): a row per Agent or Task call that
      // returned, so seeker-report can refuse a ledger no workflow-seeker
      // wrote. Records only; never refuses.
      ['PostToolUse', [
        'matcher' => 'Agent|Task',
        'hooks' => [['type' => 'command', 'command' => $guard . ' dispatched --harness=claude']],
      ],
      ],
      // A background subagent's RETURN (0.14.19): PostToolUse fires at its
      // launch, so the return is read where it happens. Records only.
      ['SubagentStop', [
        'hooks' => [['type' => 'command', 'command' => $guard . ' subagent-stop --harness=claude']],
      ],
      ],
      ['PostToolUse', [
        'matcher' => 'AskUserQuestion',
        'hooks' => [['type' => 'command', 'command' => $guard . ' answers --harness=claude']],
      ],
      ],
      // A question's input arriving with its answers filled is the agent
      // answering itself; refused before the dialog opens (owner, 2026-10-20).
      ['PreToolUse', [
        'matcher' => 'AskUserQuestion',
        'hooks' => [['type' => 'command', 'command' => $guard . ' question --harness=claude']],
      ],
      ],
    ];

    return $this->mergeGuardHooks($root, $report, '.claude/settings.json', $wanted);
  }

  /**
   * Wires the enforcement guard into .codex/hooks.json.
   *
   * Codex runs a project's hooks before a tool call and refuses the call on
   * exit 2 with a reason, as Claude Code does, so the same guard holds it:
   * `--harness=codex` has the guard translate Codex's payload. Five entries,
   * not nine. Codex has one editing tool (`apply_patch`, a patch that can
   * write several files, each judged), no question dialog (an operator's yes
   * is given in a terminal there), and its subagents are not Claude Code's.
   *
   * WIRED IS NOT RUNNING. Codex loads a project's hooks only when a person
   * has trusted the project, and runs each only once they have reviewed it
   * (`/hooks` in Codex), again after its command changes. Nothing this file
   * writes can do that for them, so the report says it, and status calls a
   * Codex run enforced only once the guard's own diary shows Codex's hook ran
   * in it.
   *
   * @param string $root
   *   The project root.
   * @param \Droost\Workflow\Pack\InitReport $report
   *   The report so far.
   *
   * @return \Droost\Workflow\Pack\InitReport
   *   The report, extended.
   *
   * @throws \Droost\Workflow\Pack\PackError
   *   When an existing hooks.json cannot be parsed, or the write fails.
   */
  private function wireCodexHooks(string $root, InitReport $report): InitReport {
    $guard = 'php "' . $this->guardEntry($root, 'codex') . '"';
    $wanted = [
      // Codex names its editing tool `apply_patch`, whatever the patch does.
      ['PreToolUse', [
        'matcher' => '^apply_patch$',
        'hooks' => [['type' => 'command', 'command' => $guard . ' pre-tool-use --harness=codex']],
      ],
      ],
      // Its shell, by either of Codex's shell tools, is `Bash` to a hook.
      ['PreToolUse', [
        'matcher' => '^Bash$',
        'hooks' => [['type' => 'command', 'command' => $guard . ' operator-commands --harness=codex']],
      ],
      ],
      // Recording only, as for Claude Code: the browser a run looked through.
      ['PreToolUse', [
        'matcher' => '^mcp__.*',
        'hooks' => [['type' => 'command', 'command' => $guard . ' record --harness=codex']],
      ],
      ],
      ['Stop', [
        'hooks' => [['type' => 'command', 'command' => $guard . ' stop --harness=codex']],
      ],
      ],
      // Guidance after the call, and the record of what a generator wrote.
      ['PostToolUse', [
        'matcher' => '^(Bash|apply_patch)$',
        'hooks' => [['type' => 'command', 'command' => $guard . ' nudge --harness=codex']],
      ],
      ],
    ];

    return $this->mergeGuardHooks($root, $report, PackManifest::CODEX_HOOKS, $wanted);
  }

  /**
   * Merges guard entries into a harness's hooks file.
   *
   * Claude Code's settings.json and Codex's hooks.json keep hooks in the
   * same shape (`hooks.<Event>[]`, each a matcher and its hooks), so one
   * merge writes both.
   *
   * @param string $root
   *   The project root.
   * @param \Droost\Workflow\Pack\InitReport $report
   *   The report so far.
   * @param string $relative
   *   The file, relative to the project.
   * @param list<array{string, array{matcher?: string, hooks: list<array{type: string, command: string}>}}> $wanted
   *   The entries, as (event, entry) pairs.
   *
   * @return \Droost\Workflow\Pack\InitReport
   *   The report, extended.
   *
   * @throws \Droost\Workflow\Pack\PackError
   *   When the existing file cannot be parsed, or the write fails.
   */
  private function mergeGuardHooks(string $root, InitReport $report, string $relative, array $wanted): InitReport {
    $path = $root . '/' . $relative;
    $settings = $this->assertSettingsCanBeMerged($root, $relative);
    $raw = is_file($path) ? (string) file_get_contents($path) : '';

    $changed = FALSE;
    $hooks = is_array($settings['hooks'] ?? NULL) ? $settings['hooks'] : [];
    foreach ($wanted as [$event, $entry]) {
      $existing = is_array($hooks[$event] ?? NULL) ? $hooks[$event] : [];
      $command = $entry['hooks'][0]['command'];
      // Identify our guard for this mode by its suffix, not its exact command,
      // so an install carrying an older script path is UPGRADED in place. Add
      // when absent, replace when the command drifted, keep when identical —
      // which keeps a re-init idempotent and never leaves a second, dead guard
      // beside the live one (R27-F1).
      $mode = (string) PackManifest::guardMode($command);
      $at = self::guardIndex($existing, $mode);
      if ($at === NULL) {
        $existing[] = $entry;
        $hooks[$event] = $existing;
        $changed = TRUE;
        continue;
      }
      // OUR HOOK IN THE GROUP, NOT THE GROUP (F-484). The whole group was
      // replaced with ours, so a hook a person had added under the same
      // matcher was deleted by the next init. Only the hook that runs the
      // guard is rewritten, and the matcher, which is ours to keep current.
      $group = is_array($existing[$at]) ? $existing[$at] : [];
      $mine = SettingsJson::guardHookIndex($group, $mode);
      $current = $mine === NULL || !is_array($group['hooks'] ?? NULL) || !is_array($group['hooks'][$mine] ?? NULL)
        ? NULL
        : ($group['hooks'][$mine]['command'] ?? NULL);
      if ($mine === NULL || !is_array($group['hooks'] ?? NULL)) {
        continue;
      }
      if ($current !== $command || ($group['matcher'] ?? NULL) !== ($entry['matcher'] ?? NULL)) {
        $group['hooks'][$mine] = $entry['hooks'][0];
        if (isset($entry['matcher'])) {
          $group['matcher'] = $entry['matcher'];
        }
        else {
          unset($group['matcher']);
        }
        $existing[$at] = $group;
        $hooks[$event] = $existing;
        $changed = TRUE;
      }
    }

    if (!$changed) {
      return $report->withKept($relative);
    }

    $settings['hooks'] = $hooks;
    $this->makeDirectory(dirname($path), $relative);
    // Through SettingsJson, so `"env": {}` is not written back as `[]`
    // (F-483).
    $encoded = self::inTheFilesIndent(SettingsJson::encode($settings, $raw), $raw);
    if (@file_put_contents($path, $encoded) !== strlen($encoded)) {
      throw PackError::unwritable($relative, 'the write did not complete');
    }
    return $report->withWritten($relative);
  }

  /**
   * The harness settings, decoded, or a refusal when they cannot be merged.
   *
   * @param string $root
   *   The project root.
   * @param string $relative
   *   The harness's hooks file, relative to the project.
   *
   * @return array<array-key, mixed>
   *   The settings; [] when the file is not there.
   *
   * @throws \Droost\Workflow\Pack\PackError
   *   When the file exists and is not a JSON object.
   */
  private function assertSettingsCanBeMerged(string $root, string $relative = '.claude/settings.json'): array {
    $path = $root . '/' . $relative;
    if (!is_file($path)) {
      return [];
    }
    $decoded = json_decode((string) file_get_contents($path), TRUE);
    if (!is_array($decoded)) {
      throw PackError::unwritable(
        $relative,
        'it exists but is not a JSON object; fix it before init can merge hooks (nothing was written)',
      );
    }

    return $decoded;
  }

  /**
   * JSON in the indent the file already had (F-155).
   *
   * `JSON_PRETTY_PRINT` indents four spaces, so a two-space settings.json came
   * back with every line changed, and the diff hid the one hook init added.
   * The file's own first indent (spaces or a tab) is kept; a new file gets
   * PHP's.
   *
   * @param string $encoded
   *   The four-space encoding.
   * @param string $raw
   *   The file as it was, or '' for a new one.
   *
   * @return string
   *   The encoding, re-indented.
   */
  private static function inTheFilesIndent(string $encoded, string $raw): string {
    if (preg_match('/^[\[{]\s*\n([ \t]+)\S/', $raw, $m) !== 1 || $m[1] === '    ') {
      return $encoded;
    }
    $unit = $m[1];

    return (string) preg_replace_callback(
      '/^((?:    )+)/m',
      static fn (array $lead): string => str_repeat($unit, intdiv(strlen($lead[1]), 4)),
      $encoded,
    );
  }

  /**
   * The guard's entry point as a hook command names it.
   *
   * Anchored to `$CLAUDE_PROJECT_DIR` when the package sits inside the
   * project (vendor/ or tools/droost/vendor/), because a hook runs from the
   * agent's cwd and a relative path stops resolving after one `cd`; absolute
   * when it sits outside it.
   *
   * Codex names no project directory to a hook: it runs the command through
   * a shell from the directory the session is in, and its own documentation
   * says to resolve a project's hook from the git root. So for Codex the
   * anchor is `$(git rev-parse --show-toplevel)`, when the project is the
   * top of a repository, and the absolute path when it is not: a path that
   * resolves on this machine is worth more than one that resolves on none.
   *
   * @param string $root
   *   The project root.
   * @param string $harness
   *   The harness whose hook names it.
   *
   * @return string
   *   The path, for inside double quotes.
   */
  private function guardEntry(string $root, string $harness = 'claude'): string {
    $entry = $this->packageRoot . '/' . PackManifest::GUARD_ENTRY;
    $package = realpath($this->packageRoot);
    $project = realpath($root);
    if ($package !== FALSE && $project !== FALSE && str_starts_with($package . '/', $project . '/') && $package !== $project) {
      $inside = trim(substr($package, strlen($project)), '/') . '/' . PackManifest::GUARD_ENTRY;
      if ($harness !== 'codex') {
        return '$CLAUDE_PROJECT_DIR/' . $inside;
      }
      if (file_exists($project . '/.git')) {
        return '$(git rev-parse --show-toplevel)/' . $inside;
      }
    }
    $real = realpath($entry);

    return $real !== FALSE ? $real : $entry;
  }

  /**
   * The index of our guard entry for a mode within an event's list, or NULL.
   *
   * Identity is the guard filename plus the mode suffix (pre-tool-use |
   * operator-commands | stop), independent of the script path it was installed
   * with — so a guard wired by any earlier version is recognised and upgraded
   * in place, never duplicated.
   *
   * @param array<array-key, mixed> $entries
   *   The event's configured entries (a list).
   * @param string $mode
   *   The guard mode to find.
   *
   * @return int|null
   *   The list index of the matching entry, or NULL when none carries it.
   */
  private static function guardIndex(array $entries, string $mode): ?int {
    foreach ($entries as $i => $entry) {
      if (!is_int($i) || !is_array($entry)) {
        continue;
      }
      foreach (is_array($entry['hooks'] ?? NULL) ? $entry['hooks'] : [] as $hook) {
        if (is_array($hook)
          && is_string($hook['command'] ?? NULL)
          && PackManifest::guardMode($hook['command']) === $mode) {
          return $i;
        }
      }
    }
    return NULL;
  }

  /**
   * Keeps .droost-workflow/ out of version control by default.
   *
   * Run state and spec files are the run's own working papers; tracking
   * them is an opt-in a repo makes by removing the line, not a default it
   * discovers in review. An existing ignore entry — with or without the
   * trailing slash — is respected and reported "kept".
   *
   * @param string $root
   *   The project root.
   * @param \Droost\Workflow\Pack\InitReport $report
   *   The report so far.
   *
   * @return \Droost\Workflow\Pack\InitReport
   *   The report, extended.
   *
   * @throws \Droost\Workflow\Pack\PackError
   *   When the write fails.
   */
  private function ensureGitignore(
    string $root,
    InitReport $report,
  ): InitReport {
    $relative = '.gitignore';
    $path = $root . '/' . $relative;
    $existing = is_file($path) ? (string) file_get_contents($path) : '';

    // Ignore the RESOLVED state dir (the visible droost/droost-workflow for a
    // fresh init, the legacy hidden dir for a project still on it). Only that
    // directory's own spellings count as already covered: a project upgraded
    // from the hidden dir carries `.droost-workflow/` in its ignore file, and
    // that line says nothing about droost/droost-workflow/ — treating it as
    // cover left the first upgraded site's visible run state (with its
    // preserved legacy history) one `git add -A` away from being committed.
    // The legacy line stays where it is; the visible one is appended.
    $stateDir = RunStateStore::resolveStateDir($root);
    // EVERY missing line, not just the state directory. This returned as soon
    // as it found the state dir — so on a project that had already run `init`,
    // a re-init added nothing, and the cache lines below never reached the
    // repositories that needed them most: the ones that have already run and
    // already have phpunit's cache sitting in their diff. `init` is documented
    // as safe and CONVERGING, and it was converging on whatever the first run
    // happened to write.
    $lines = array_map(static fn (string $line): string => trim($line), explode("\n", $existing));
    $wanted = [];
    foreach (self::gitignoreEntries($stateDir) as $entry) {
      $spellings = [$entry, rtrim($entry, '/'), '/' . $entry, '/' . rtrim($entry, '/')];
      if (array_intersect($spellings, $lines) === []) {
        $wanted[] = $entry;
      }
    }
    if ($wanted === []) {
      return $report->withKept($relative);
    }

    // The gates' own caches too. phpunit writes `.phpunit.result.cache` on
    // every run, and without a line here it lands in the diff — where the
    // declaration audit charged it to the agent as undeclared scope, with no
    // waiver, on the SECOND ticket in a repo. The product wrote the file; the
    // agent paid for it. `NEVER_CREEP` stops it blocking a run; this stops it
    // reaching a review at all.
    $addition = "# droost: run state, specs, its own vendor directory and gate caches (droost init).\n"
      . implode("\n", $wanted) . "\n";
    $contents = $existing === ''
      ? $addition
      : rtrim($existing, "\n") . "\n\n" . $addition;
    if (@file_put_contents($path, $contents) !== strlen($contents)) {
      throw PackError::unwritable($relative, 'the write did not complete');
    }
    return $report->withWritten($relative);
  }

  /**
   * The lines `init` keeps in .gitignore.
   *
   * The state directory, droost's own vendor directory, and the caches the
   * GATES write. `tools/droost/vendor/` is what `composer install -d
   * tools/droost` fills (its composer.json and lock are committed, as any
   * project's are); without the line, a `git add -A` committed the whole of
   * droost into the project, guard and all (2026-10-19). phpunit drops
   * `.phpunit.result.cache` on every run; without a line here it lands in the
   * diff, where the declaration audit charged it to the agent as undeclared
   * scope — `Fault::Agent`, "There is no waiver for it" — on the second ticket
   * in a repo. The product wrote the file and the agent paid for it.
   *
   * @param string $stateDir
   *   The resolved state directory.
   *
   * @return list<string>
   *   The entries, in the order they are written.
   */
  private static function gitignoreEntries(string $stateDir): array {
    return [
      $stateDir . '/',
      'tools/droost/vendor/',
      '.phpunit.result.cache',
      '.phpunit.cache/',
      '.phpcs-cache',
      '.php-cs-fixer.cache',
      '.eslintcache',
      '.stylelintcache',
    ];
  }

  /**
   * Whether a directory was created by this package.
   *
   * @param string $absolute
   *   The directory path.
   *
   * @return bool
   *   TRUE when it carries our sentinel.
   */
  public function owns(string $absolute): bool {
    return is_file($absolute . '/' . PackManifest::SENTINEL);
  }

  /**
   * Refuses a directory that exists and is not ours.
   *
   * @param string $absolute
   *   The directory path.
   * @param string $relative
   *   The path as shown to the user.
   *
   * @throws \Droost\Workflow\Pack\PackError
   *   When the directory exists without our sentinel.
   */
  private function assertOursOrAbsent(
    string $absolute,
    string $relative,
  ): void {
    if (is_dir($absolute) && !$this->owns($absolute)) {
      throw PackError::notOurs($relative);
    }
  }

  /**
   * Reads one pack file's shipped content.
   *
   * @param string $source
   *   The path within pack/.
   *
   * @return string
   *   The file's content.
   *
   * @throws \Droost\Workflow\Pack\PackError
   *   When the source is missing or unreadable.
   */
  private function readSource(string $source): string {
    $from = $this->packageRoot . '/' . PackManifest::SOURCE_DIR . '/' . $source;
    if (!is_file($from)) {
      throw PackError::sourceMissing(PackManifest::SOURCE_DIR . '/' . $source);
    }
    $contents = file_get_contents($from);
    if ($contents === FALSE) {
      throw PackError::sourceMissing(PackManifest::SOURCE_DIR . '/' . $source);
    }
    return $contents;
  }

  /**
   * The project-relative path of this package's binary (F-166).
   *
   * The skills call it `droost`; the AGENTS block says where that is. It is
   * `vendor/bin/droost` for a project that requires this package at its own
   * root, and usually somewhere else: droost lives in a Composer project of
   * its own, `tools/droost/`, and an agent told a command that does not exist
   * cannot run it. Composer's bin proxy says where the bin directory is;
   * otherwise the vendor directory the package sits in, then the package's
   * own `bin/` (a checkout). A path that resolves to no file keeps the
   * default.
   *
   * @param string $root
   *   The project.
   *
   * @return string
   *   The path, relative to the project where it lies inside it.
   */
  private function binaryFor(string $root): string {
    $candidates = [];
    $proxy = $GLOBALS['_composer_bin_dir'] ?? NULL;
    if (is_string($proxy) && $proxy !== '') {
      $candidates[] = rtrim($proxy, '/') . '/droost';
    }
    // <vendor>/droost/workflow: the bin directory beside it, by default.
    if (basename(dirname($this->packageRoot)) === 'droost') {
      $candidates[] = dirname($this->packageRoot, 2) . '/bin/droost';
    }
    $candidates[] = $this->packageRoot . '/bin/droost';
    $project = realpath($root) ?: $root;
    foreach ($candidates as $candidate) {
      $real = realpath(dirname($candidate));
      if ($real === FALSE || !is_file($real . '/droost')) {
        continue;
      }
      $real .= '/droost';

      return str_starts_with($real, $project . '/') ? substr($real, strlen($project) + 1) : $real;
    }

    return self::DEFAULT_BINARY;
  }

  /**
   * Writes one pack file into the project, creating its directory.
   *
   * @param string $destination
   *   The path within the project (for error messages).
   * @param string $to
   *   The absolute destination path.
   * @param string $contents
   *   The shipped content.
   *
   * @throws \Droost\Workflow\Pack\PackError
   *   When the destination cannot be written.
   */
  private function writeFile(string $destination, string $to, string $contents): void {
    $this->makeDirectory(dirname($to), $destination);
    // A truncating write, so a re-run refreshes rather than appends and the
    // result does not depend on what was there before.
    if (@file_put_contents($to, $contents) !== strlen($contents)) {
      throw PackError::unwritable($destination, 'the write did not complete');
    }
  }

  /**
   * The pack lock's path — inside the (gitignored) run-state directory.
   */
  private function lockPath(string $root): string {
    return $root . '/' . RunStateStore::resolveStateDir($root) . '/pack.lock';
  }

  /**
   * Reads the per-file shipped-hash lock, or [] when absent or unreadable.
   *
   * An unreadable or malformed lock degrades to "no lock", which is also
   * what a fresh clone has: a file already there that differs from the pack
   * is then kept and named as drifted, since nothing shows droost wrote it
   * (F-486). It used to be overwritten.
   *
   * @param string $root
   *   The project root.
   *
   * @return array<string, string>
   *   Destination path => sha256 of what droost last shipped for it.
   */
  private function readLock(string $root): array {
    $path = $this->lockPath($root);
    if (!is_file($path)) {
      return [];
    }
    $decoded = json_decode((string) file_get_contents($path), TRUE);
    if (!is_array($decoded)) {
      return [];
    }
    $lock = [];
    foreach ($decoded as $file => $hash) {
      if (is_string($file) && is_string($hash)) {
        $lock[$file] = $hash;
      }
    }
    return $lock;
  }

  /**
   * Writes the per-file shipped-hash lock.
   *
   * @param string $root
   *   The project root.
   * @param array<string, string> $lock
   *   Destination path => sha256 of what droost last shipped for it.
   *
   * @throws \Droost\Workflow\Pack\PackError
   *   When the lock cannot be written.
   */
  private function writeLock(string $root, array $lock): void {
    ksort($lock);
    $stateDir = RunStateStore::resolveStateDir($root);
    $relative = $stateDir . '/pack.lock';
    $path = $this->lockPath($root);
    $this->makeDirectory(dirname($path), $stateDir);
    $encoded = json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    if (@file_put_contents($path, $encoded) !== strlen($encoded)) {
      throw PackError::unwritable($relative, 'the write did not complete');
    }
  }

  /**
   * Writes the sentinel that marks a directory as ours.
   *
   * @param string $absolute
   *   The directory path.
   * @param string $relative
   *   The path as shown to the user.
   *
   * @throws \Droost\Workflow\Pack\PackError
   *   When the sentinel cannot be written.
   */
  private function plantSentinel(string $absolute, string $relative): void {
    $marker = $absolute . '/' . PackManifest::SENTINEL;
    $body = "Written by droost init (droost/workflow). Safe to delete along with\n"
      . "this directory; deleting it alone makes the next init refuse.\n";
    if (@file_put_contents($marker, $body) !== strlen($body)) {
      throw PackError::unwritable(
        $relative . '/' . PackManifest::SENTINEL,
        'the write did not complete',
      );
    }
  }

  /**
   * Writes the default lever file, but only when the project has none.
   *
   * @param string $root
   *   The project root.
   * @param \Droost\Workflow\Pack\InitReport $report
   *   The report so far.
   *
   * @return \Droost\Workflow\Pack\InitReport
   *   The report, extended.
   *
   * @throws \Droost\Workflow\Pack\PackError
   *   When the file is missing from this package or cannot be written.
   */
  private function installConfig(
    string $root,
    InitReport $report,
  ): InitReport {
    $destination = PackManifest::CONFIG_FILE;
    $to = $root . '/' . $destination;

    // Never refresh a lever file. It is version-controlled intent that
    // somebody wrote; re-running init must not quietly reset their gates. A
    // project still on the root droost.workflow.yml keeps it, and every lever
    // report says where it should move (ConfigLocator).
    $existing = ConfigLocator::found($root);
    if ($existing !== NULL) {
      return $report->withKept($existing);
    }

    $from = $this->packageRoot . '/' . PackManifest::SOURCE_DIR
      . '/' . PackManifest::CONFIG_TEMPLATE;
    if (!is_file($from)) {
      throw PackError::sourceMissing(
        PackManifest::SOURCE_DIR . '/' . PackManifest::CONFIG_TEMPLATE,
      );
    }
    $contents = file_get_contents($from);
    if ($contents === FALSE) {
      throw PackError::sourceMissing(
        PackManifest::SOURCE_DIR . '/' . PackManifest::CONFIG_TEMPLATE,
      );
    }
    $contents = self::standardThisProjectHas($root, $contents);
    if (!is_dir(dirname($to)) && !@mkdir(dirname($to), 0755, TRUE) && !is_dir(dirname($to))) {
      throw PackError::unwritable($destination, 'its directory could not be created');
    }
    if (@file_put_contents($to, $contents) !== strlen($contents)) {
      throw PackError::unwritable($destination, 'the write did not complete');
    }

    return $report->withWritten($destination);
  }

  /**
   * The shipped lever file with a phpcs standard this project can actually run.
   *
   * INIT'S OWN DEFAULT COULD NOT PASS INIT'S OWN MANDATORY GATE. The shipped
   * file names `Drupal,DrupalPractice`, nothing in `droost/workflow`'s
   * dependency tree provides it, and the README's Install section says the
   * package "requires no Drupal". So a plain PHP project, following the
   * documented happy path literally, got:
   *
   *   phpcs could not run (exit 16): ERROR: the "Drupal" coding standard is
   *   not installed.
   *
   * phpcs is mandatory, the standalone CLI has no `gate-waive`, and `standard`
   * freezes into run.json at begin — so the first run died on the third
   * attempt with `exhausted: true` and `reset` as the only exit. A reviewer
   * lost a whole ticket to it, on a repository where they had written nothing
   * wrong.
   *
   * Drupal's standard ships in `drupal/coder`, so its presence is the
   * question, and PSR-12 is what phpcs itself ships with. Written into the
   * file rather than resolved at gate time, because a lever file is intent
   * somebody can read and change — quietly analysing with a different standard
   * than the one the file names is the sort of thing this project refuses
   * everywhere else.
   *
   * @param string $root
   *   The project root.
   * @param string $contents
   *   The shipped lever file.
   *
   * @return string
   *   The contents, with the standard adjusted if Drupal's is not installed.
   */
  private static function standardThisProjectHas(string $root, string $contents): string {
    // ONE RULE. This kept its own marker list — coder and a docroot, and
    // nothing a module checkout has — while the preset bases knew no rule at
    // all. `PhpcsStandard` is the answer both now ask.
    if (PhpcsStandard::drupalApplies($root)) {
      return $contents;
    }

    // The note goes on its own LINE: `phpcs: { standard: … }` is a YAML flow
    // mapping, and a `#` inside the braces is part of the value, not a
    // comment. Caught by reading the file init wrote.
    return (string) preg_replace(
      '/^(\s*)phpcs:(\s*)\{ standard: "Drupal,DrupalPractice" \}$/m',
      "$1# PSR-12 because drupal/coder is not installed here; switch this to\n"
      . "$1# \"Drupal,DrupalPractice\" once it is.\n"
      . '$1phpcs:$2{ standard: "PSR12" }',
      $contents,
    );
  }

  /**
   * Creates a directory, with the modes this package uses everywhere.
   *
   * @param string $absolute
   *   The directory to create.
   * @param string $relative
   *   The path as shown to the user.
   *
   * @throws \Droost\Workflow\Pack\PackError
   *   When the directory cannot be created.
   */
  private function makeDirectory(string $absolute, string $relative): void {
    if (is_dir($absolute)) {
      return;
    }
    if (!@mkdir($absolute, 0755, TRUE) && !is_dir($absolute)) {
      throw PackError::unwritable($relative, 'could not create its directory');
    }
  }

}
