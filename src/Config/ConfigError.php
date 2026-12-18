<?php

declare(strict_types=1);

namespace Droost\Workflow\Config;

use Droost\Workflow\State\LoopState;
use Droost\Workflow\Support\DataError;

/**
 * The lever file could not be understood.
 *
 * Every message names the offending key and, where there is one, the set of
 * values that would have been accepted. An unknown key is always an error and
 * never a silent default: a typo in "phpstan" that quietly disables static
 * analysis is a gate weakened by accident, which is the failure this class
 * exists to prevent.
 */
final class ConfigError extends \RuntimeException {

  /**
   * Constructs a ConfigError.
   *
   * @param string $source
   *   The document label, usually "droost.workflow.yml".
   * @param string $problem
   *   The problem, already naming the key.
   * @param \Throwable|null $previous
   *   The underlying error, when there is one.
   */
  private function __construct(
    string $source,
    string $problem,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($source . ': ' . $problem, 0, $previous);
  }

  /**
   * A gate name that is not in the vocabulary.
   *
   * @param string $source
   *   The document label.
   * @param string $name
   *   The offending gate name.
   * @param list<string> $known
   *   The accepted gate names.
   *
   * @return self
   *   The error.
   */
  public static function unknownGate(
    string $source,
    string $name,
    array $known,
  ): self {
    return new self($source, sprintf(
      'unknown gate "%s" (known: %s)',
      $name,
      implode(', ', $known),
    ));
  }

  /**
   * An option a gate does not accept.
   *
   * @param string $source
   *   The document label.
   * @param string $gate
   *   The gate the option was given to.
   * @param string $option
   *   The offending option name.
   * @param list<string> $known
   *   The options this gate accepts, "on" aside.
   *
   * @return self
   *   The error.
   */
  public static function unknownGateOption(
    string $source,
    string $gate,
    string $option,
    array $known,
  ): self {
    return new self($source, sprintf(
      'gate "%s" has no option "%s" (accepts: %s)',
      $gate,
      $option,
      $known === [] ? 'on' : 'on, ' . implode(', ', $known),
    ));
  }

  /**
   * A phase name that is not in the vocabulary.
   *
   * @param string $source
   *   The document label.
   * @param string $name
   *   The offending phase name.
   * @param list<string> $known
   *   The accepted phase names.
   *
   * @return self
   *   The error.
   */
  public static function unknownPhase(
    string $source,
    string $name,
    array $known,
  ): self {
    return new self($source, sprintf(
      'unknown phase "%s" (known: %s)',
      $name,
      implode(', ', $known),
    ));
  }

  /**
   * A mode name that is not in the vocabulary.
   *
   * @param string $source
   *   The document label.
   * @param string $name
   *   The offending mode name.
   * @param list<string> $known
   *   The accepted mode names.
   *
   * @return self
   *   The error.
   */
  public static function unknownMode(
    string $source,
    string $name,
    array $known,
  ): self {
    return new self($source, sprintf(
      'unknown mode "%s" (known: %s)',
      $name,
      implode(', ', $known),
    ));
  }

  /**
   * A preset name that is not in the vocabulary.
   *
   * @param string $source
   *   The document label.
   * @param string $name
   *   The offending preset name.
   * @param list<string> $known
   *   The accepted preset names.
   *
   * @return self
   *   The error.
   */
  public static function unknownPreset(
    string $source,
    string $name,
    array $known,
  ): self {
    return new self($source, sprintf(
      'unknown preset "%s" (known: %s)',
      $name,
      implode(', ', $known),
    ));
  }

  /**
   * A run dropped a phase it may not drop.
   *
   * @param string $source
   *   The document label.
   * @param \Droost\Workflow\Config\Phase $phase
   *   The missing phase.
   *
   * @return self
   *   The error.
   */
  public static function missingRequiredPhase(
    string $source,
    Phase $phase,
  ): self {
    return new self($source, sprintf(
      'phases must include "%s" (plan and complete are mandatory endpoints)',
      $phase->value,
    ));
  }

  /**
   * A run listed its phases out of canonical order.
   *
   * @param string $source
   *   The document label.
   * @param list<string> $given
   *   The phases as written.
   *
   * @return self
   *   The error.
   */
  public static function phasesOutOfOrder(
    string $source,
    array $given,
  ): self {
    return new self($source, sprintf(
      'phases must be a subsequence of %s — got: %s',
      implode(', ', Phase::names()),
      implode(', ', $given),
    ));
  }

  /**
   * A top-level key that is not in the vocabulary.
   *
   * The one that matters most in practice: "gate:" for "gates:" would
   * otherwise leave every gate at its preset value while the file says
   * otherwise, and nothing would ever say so.
   *
   * @param string $source
   *   The document label.
   * @param string $name
   *   The offending key.
   * @param list<string> $known
   *   The accepted top-level keys.
   *
   * @return self
   *   The error.
   */
  public static function unknownSetting(
    string $source,
    string $name,
    array $known,
  ): self {
    return new self($source, sprintf(
      'unknown setting "%s" (known: %s)',
      $name,
      implode(', ', $known),
    ));
  }

  /**
   * The file exists but could not be opened.
   *
   * Distinguished from an absent file on purpose: treating an unreadable file
   * as "no configuration" would swap a repo's levers for the built-in ones and
   * report nothing unusual.
   *
   * @param string $source
   *   The document label.
   *
   * @return self
   *   The error.
   */
  public static function unreadable(string $source): self {
    return new self(
      $source,
      'exists but is not readable — check its permissions',
    );
  }

  /**
   * Something exists at the config path, but it is not a regular file.
   *
   * A directory or a dangling symlink there would otherwise take the
   * no-file branch and quietly hand back the built-in levers.
   *
   * @param string $source
   *   The document label.
   *
   * @return self
   *   The error.
   */
  public static function notRegularFile(string $source): self {
    return new self(
      $source,
      'exists but is not a regular file — a directory or a broken symlink '
      . 'is not a configuration',
    );
  }

  /**
   * A phase was listed more than once.
   *
   * Distinguished from an ordering error because the subsequence check
   * rejects both, and telling someone their phases are "out of order" when
   * they merely repeated one sends them looking in the wrong place.
   *
   * @param string $source
   *   The document label.
   * @param string $phase
   *   The repeated phase name.
   *
   * @return self
   *   The error.
   */
  public static function duplicatePhase(string $source, string $phase): self {
    return new self($source, sprintf(
      'phase "%s" is listed more than once; each phase runs at most once',
      $phase,
    ));
  }

  /**
   * A gate was switched off two different ways at once.
   *
   * @param string $source
   *   The document label.
   * @param string $gate
   *   The gate name.
   *
   * @return self
   *   The error.
   */
  public static function contradictorySwitch(
    string $source,
    string $gate,
  ): self {
    return new self($source, sprintf(
      'gate "%s" sets on: true and level: off — these contradict; use '
      . 'on: false to disable it',
      $gate,
    ));
  }

  /**
   * The document is not a mapping.
   *
   * @param string $source
   *   The document label.
   * @param string $found
   *   What was parsed instead, described for a human: "a list", "string".
   *
   * @return self
   *   The error.
   */
  public static function notMapping(string $source, string $found): self {
    return new self($source, sprintf(
      'the file must contain a mapping of settings, got %s',
      $found,
    ));
  }

  /**
   * The YAML could not be parsed at all.
   *
   * @param string $source
   *   The document label.
   * @param \Throwable $previous
   *   The parser's own exception, whose message carries the line.
   * @param string $absolutePath
   *   The path being parsed, so it can be redacted out of the parser's
   *   message. Symfony embeds the full filename for several error classes —
   *   including tab indentation, the commonest YAML mistake there is — which
   *   would put a developer's directory tree into any log this message
   *   reaches. Every other message in this package deliberately uses the
   *   short label; one library's phrasing should not be the exception.
   *
   * @return self
   *   The error.
   */
  public static function unparseable(
    string $source,
    \Throwable $previous,
    string $absolutePath = '',
  ): self {
    $detail = $previous->getMessage();
    if ($absolutePath !== '') {
      $detail = str_replace($absolutePath, $source, $detail);
    }
    return new self(
      $source,
      'could not be parsed as YAML — ' . $detail,
      $previous,
    );
  }

  /**
   * A value had the wrong type or fell outside its range.
   *
   * Wraps the reader's own error so the failing layer is named by the class
   * while the failing key stays named by the message.
   *
   * @param string $source
   *   The document label.
   * @param \Droost\Workflow\Support\DataError $error
   *   The reader's error.
   *
   * @return self
   *   The error.
   */
  public static function fromData(string $source, DataError $error): self {
    return new self($source, $error->getMessage(), $error);
  }

  /**
   * A preset name that was retired by a rename.
   *
   * @param string $source
   *   The document label.
   * @param string $old
   *   The retired name.
   * @param string $new
   *   Its successor.
   *
   * @return self
   *   The error.
   */
  public static function renamedPreset(
    string $source,
    string $old,
    string $new,
  ): self {
    return new self($source, sprintf(
      'preset "%s" was renamed to "%s" in 0.3.0 — update the file; the '
      . 'lever set is the same',
      $old,
      $new,
    ));
  }

  /**
   * An enforcement value outside the vocabulary.
   *
   * @param string $source
   *   The document label.
   * @param string $value
   *   The offending value.
   * @param list<string> $known
   *   The accepted values.
   *
   * @return self
   *   The error.
   */
  public static function unknownEnforcement(
    string $source,
    string $value,
    array $known,
  ): self {
    return new self($source, sprintf(
      'unknown enforcement "%s" (known: %s)',
      $value,
      implode(', ', $known),
    ));
  }

  /**
   * The require_run lever names a level that is not hard, soft or off.
   *
   * @param string $source
   *   The document label.
   * @param string $value
   *   The offending value.
   * @param list<string> $known
   *   The accepted levels.
   *
   * @return self
   *   The error.
   */
  public static function unknownRequireRun(
    string $source,
    string $value,
    array $known,
  ): self {
    return new self($source, sprintf(
      'unknown require_run "%s" (known: %s)',
      $value,
      implode(', ', $known),
    ));
  }

  /**
   * A flow the engine does not know.
   *
   * @param string $source
   *   The document label.
   * @param string $flow
   *   The offending value.
   *
   * @return self
   *   The error.
   */
  public static function unknownFlow(string $source, string $flow): self {
    return new self($source, sprintf('unknown flow "%s" (known: %s)', $flow, implode(', ', PhaseGateMap::FLOWS)));
  }

  /**
   * A lead that is neither human-led nor autonomous.
   *
   * @param string $source
   *   The document label.
   * @param string $lead
   *   The offending value.
   *
   * @return self
   *   The error.
   */
  public static function unknownLead(string $source, string $lead): self {
    return new self($source, sprintf('unknown lead "%s" (known: human-led, autonomous)', $lead));
  }

  /**
   * A site_settings that is neither operator nor agent.
   *
   * @param string $source
   *   The document label.
   * @param string $holder
   *   The offending value.
   *
   * @return self
   *   The error.
   */
  public static function unknownSiteSettings(string $source, string $holder): self {
    return new self($source, sprintf('unknown site_settings "%s" (known: operator, agent)', $holder));
  }

  /**
   * A `tests` block naming anything but `ask`.
   *
   * @param string $source
   *   The document label.
   * @param list<string> $keys
   *   The offending keys.
   *
   * @return self
   *   The error.
   */
  public static function unknownTestsOption(string $source, array $keys): self {
    return new self($source, sprintf('unknown tests option(s) %s (known: ask)', implode(', ', $keys)));
  }

  /**
   * Asking about tests at a level whose mandatory trio a file cannot disarm.
   *
   * @param string $source
   *   The document label.
   * @param string $preset
   *   The resolved level.
   *
   * @return self
   *   The error.
   */
  public static function testsAskNeedsCustom(string $source, string $preset): self {
    return new self($source, sprintf(
      'tests.ask needs `preset: custom`: a "no unit tests" answer turns phpunit off, and at `%s` phpunit is mandatory',
      $preset,
    ));
  }

  /**
   * A follow_ups value that is none of the four.
   *
   * @param string $source
   *   The document label.
   * @param string $to
   *   The offending value.
   *
   * @return self
   *   The error.
   */
  public static function unknownFollowUps(string $source, string $to): self {
    return new self($source, sprintf('unknown follow_ups "%s" (known: %s)', $to, implode(', ', LoopState::FOLLOW_UPS)));
  }

  /**
   * A `follow_ups: cockpit` in a file whose tickets come from elsewhere.
   *
   * @param string $source
   *   The document label.
   *
   * @return self
   *   The error.
   */
  public static function followUpsNeedTheCockpit(string $source): self {
    return new self(
      $source,
      'follow_ups: cockpit needs work_item.provider: droost_cockpit; without it a follow-up would be written nowhere '
      . '(auto writes to the cockpit when it is the provider, and to markdown otherwise)',
    );
  }

  /**
   * A custom_code entry outside the project (F-154).
   *
   * @param string $source
   *   The document label.
   * @param string $entry
   *   The offending entry.
   *
   * @return self
   *   The error.
   */
  public static function invalidCustomCode(string $source, string $entry): self {
    return new self($source, sprintf(
      'custom_code "%s" is not a directory relative to the project, inside it (for example modules,recipes)',
      $entry,
    ));
  }

  /**
   * A rules entry that cannot be understood.
   *
   * @param string $source
   *   The document label.
   * @param string $rule
   *   The rule's key under `rules`.
   * @param string $problem
   *   What is wrong with it.
   *
   * @return self
   *   The error.
   */
  public static function invalidRule(string $source, string $rule, string $problem): self {
    return new self($source, sprintf('rules.%s %s', $rule, $problem));
  }

  /**
   * A custom gate entry that cannot be understood.
   *
   * @param string $source
   *   The document label.
   * @param string $name
   *   The custom gate's key under gates.custom.
   * @param string $problem
   *   What is wrong with it.
   *
   * @return self
   *   The error.
   */
  public static function invalidCustomGate(
    string $source,
    string $name,
    string $problem,
  ): self {
    return new self($source, sprintf(
      'custom gate "%s": %s',
      $name,
      $problem,
    ));
  }

  /**
   * The phases key is deprecated; kept as a parse-time notice factory.
   *
   * Not an exception path — the run proceeds on the canonical sequence.
   * Phrased here so the wording lives beside the other vocabulary messages.
   *
   * @param string $source
   *   The document label.
   *
   * @return string
   *   The deprecation notice.
   */

  /**
   * An option the seekers block does not accept.
   *
   * @param string $source
   *   The document label.
   * @param string $key
   *   What the file wrote.
   *
   * @return self
   *   The error.
   */
  public static function unknownSeekersOption(
    string $source,
    string $key,
  ): self {
    return new self($source, sprintf(
      'seekers accepts only "on", "rounds", "holds" and "at_complete" — got "%s". The one-hop blast radius and '
      . 'the six lenses are the pattern, not configuration.',
      $key,
    ));
  }

  /**
   * The notice for a gate name retired with droost's Drupal module.
   *
   * @param string $source
   *   The document label.
   * @param string $name
   *   The retired name.
   * @param string $instead
   *   What to do instead.
   *
   * @return string
   *   The notice.
   */
  public static function retiredGateNotice(string $source, string $name, string $instead): string {
    return sprintf(
      '%s: gates.%s was retired when droost left Drupal and is ignored; %s.',
      $source,
      $name,
      $instead,
    );
  }

  /**
   * The baseline block carries an option it does not define.
   *
   * @param string $source
   *   The document label.
   * @param string $key
   *   The unknown option.
   *
   * @return self
   *   The error.
   */
  public static function unknownBaselineOption(
    string $source,
    string $key,
  ): self {
    return new self($source, sprintf(
      'baseline accepts only "on" — got "%s". What the baseline contains is '
      . 'measured and written by `droost workflow:baseline`, never typed into '
      . 'the lever file; the lever only says whether it is honoured.',
      $key,
    ));
  }

  /**
   * The work_item block carries an option it does not define.
   *
   * @param string $source
   *   The document label.
   * @param string $key
   *   The unknown option.
   * @param list<string> $known
   *   The options the block accepts.
   *
   * @return self
   *   The error.
   */
  public static function unknownWorkItemOption(
    string $source,
    string $key,
    array $known,
  ): self {
    return new self($source, sprintf(
      'work_item accepts only %s — got "%s".',
      implode(', ', $known),
      $key,
    ));
  }

  /**
   * A work_item value that is present and wrong.
   *
   * @param string $source
   *   The document label.
   * @param string $key
   *   The key, dotted from the block (e.g. `cockpit.url_env`).
   * @param string $why
   *   What it must be instead.
   *
   * @return self
   *   The error.
   */
  public static function invalidWorkItemValue(string $source, string $key, string $why): self {
    return new self($source, sprintf('work_item.%s %s.', $key, $why));
  }

  /**
   * The notice recorded when a lever file tries to disarm a mandatory gate.
   *
   * @param string $source
   *   The document label.
   * @param string $gate
   *   The mandatory gate.
   * @param string $attempted
   *   What the file wrote, e.g. "on: false".
   *
   * @return string
   *   The notice.
   */
  public static function mandatoryGateNotice(
    string $source,
    string $gate,
    string $attempted,
  ): string {
    return sprintf(
      '%s: %s is mandatory since 0.4.0 — "%s" is ignored and the gate stays '
      . 'on; tune it (standard, level, paths) instead of disarming it, or set '
      . 'preset: custom, where this file owns every gate',
      $source,
      $gate,
      $attempted,
    );
  }

  /**
   * The notice recorded when a file names a preset by its alias.
   *
   * A notice, not an error: the alias resolves and the run proceeds under the
   * canonical name. The message exists so the recorded levers and the file
   * can be reconciled at leisure.
   *
   * @param string $source
   *   The config path.
   * @param string $alias
   *   The name the file used.
   * @param string $canonical
   *   The name it resolved to.
   *
   * @return string
   *   The notice.
   */
  public static function aliasedPresetNotice(
    string $source,
    string $alias,
    string $canonical,
  ): string {
    return sprintf(
      '%s: preset "%s" is an alias of "%s" — resolved and recorded as "%s"; '
      . 'name it directly when convenient',
      $source,
      $alias,
      $canonical,
      $canonical,
    );
  }

  /**
   * A named preset whose own answers the file spells out and overrides.
   *
   * Explicit beats preset, which is the right precedence. What was missing is
   * that nothing SAID so: `init` writes every value longhand under
   * `preset: custom`, so a user who does the documented thing and turns the
   * dial to `max` keeps `enforcement: soft` and keeps mutation, playwright and
   * coverage off — the three gates that separate max from xhigh — while
   * `status` reports `preset: max` and an empty deprecations list.
   *
   * Silent, and in the loosening direction. The shipped lever file's own
   * rationale is that "a visible loosening is the honest way to allow it".
   *
   * @param string $source
   *   The document label.
   * @param string $preset
   *   The preset the file names.
   * @param list<string> $overridden
   *   One phrase per lever, already carrying both values.
   *
   * @return string
   *   The notice.
   */
  public static function presetOverriddenNotice(
    string $source,
    string $preset,
    array $overridden,
  ): string {
    return sprintf(
      '%s: preset "%s" is named, but these levers are spelled out below and '
      . 'win over it, so moving the dial will not change them: %s. Delete a '
      . 'key to let the level decide it; keep it to keep the explicit value. '
      . 'Both are legitimate — this notice exists because only one of them is '
      . 'what the dial appears to do.',
      $source,
      $preset,
      implode('; ', $overridden),
    );
  }

  /**
   * The notice recorded when a level's phpcs standard cannot run here.
   *
   * @param string $source
   *   The document label.
   * @param string $preset
   *   The level whose default asked for it.
   * @param string $asked
   *   The standard the level named.
   * @param string $usable
   *   The standard the project is held to instead.
   *
   * @return string
   *   The notice.
   */
  public static function standardSubstitutedNotice(
    string $source,
    string $preset,
    string $asked,
    string $usable,
  ): string {
    return sprintf(
      '%s: level "%s" asks phpcs for the "%s" standard, and nothing here can '
      . 'run it — no drupal/coder in vendor/, no Drupal docroot, no module, '
      . 'theme or profile declared at the root — so this project is held to '
      . '"%s" instead. Install drupal/coder, or set gates.phpcs.standard '
      . 'yourself, and this notice goes away.',
      $source,
      $preset,
      $asked,
      $usable,
    );
  }

  /**
   * The notice recorded for the retired phases key.
   *
   * @param string $source
   *   The document label.
   *
   * @return string
   *   The notice.
   */
  public static function phasesDeprecationNotice(string $source): string {
    return sprintf(
      '%s: the "phases" key is deprecated and ignored since 0.3.0 — every '
      . 'run walks plan, code, test, complete (document folded into '
      . 'complete in 0.4.0); tune gate weight per phase instead of '
      . 'dropping phases',
      $source,
    );
  }

  /**
   * A seekers.rounds value outside the allowed range.
   *
   * @param string $source
   *   The document label.
   * @param int $got
   *   What the file asked for.
   * @param int $ceiling
   *   The most rounds a run may be made to sit through.
   *
   * @return self
   *   The refusal.
   */
  public static function seekerRoundsOutOfRange(string $source, int $got, int $ceiling): self {
    return new self($source, sprintf(
      'seekers.rounds must be between 1 and %d — got %d. One is the default '
      . 'and the fast path: the engine requires one inspection before the '
      . 'code phase advances, and this lever raises that floor for rungs '
      . 'where a second pass earns its cost. A ceiling exists so a typo '
      . 'cannot buy fifty subagent passes over the same diff.',
      $ceiling,
      $got,
    ));
  }

  /**
   * Seekers.holds names no severity it knows.
   *
   * @param string $source
   *   The document label.
   * @param string $got
   *   The value written.
   *
   * @return self
   *   The refusal.
   */
  public static function seekerHoldsUnknown(string $source, string $got): self {
    return new self($source, sprintf(
      'seekers.holds must be critical, high, medium or none — got "%s". '
      . 'critical holds the run on an open CRITICAL finding, high on an open '
      . 'CRITICAL or HIGH, medium on any of the three, none on none; a LOW '
      . 'never holds.',
      $got,
    ));
  }

}
