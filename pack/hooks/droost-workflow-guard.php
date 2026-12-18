<?php

/**
 * @file
 * The droost workflow enforcement guard, wired as a Claude Code hook.
 *
 * And as a Codex hook, with `--harness=codex`: Codex's payload is translated
 * into the shape the rules below read (`guard_payload_from_codex()`), and
 * every rule holds it as it holds Claude Code.
 *
 * PHASE enforcement exists only inside a run, at the level the run froze at
 * begin (hard | soft | off). Ordinary conversation is never policed for a phase
 * it is not in.
 *
 * That used to be stated as "no active run, no opinion — when run.json is
 * absent, unreadable or the run has ended, the guard exits 0 without a word",
 * and it was false on all three counts by the time anyone read it. THREE THINGS
 * HOLD RUN OR NO RUN, because each of them is what makes a run mean anything:
 *
 *   * the enforcement files — this guard, `.claude/settings(.local).json`,
 *     `run.json`, the bypass grant — and the directories holding them;
 *   * the adoption baseline and the evidence store;
 *   * the `require_run` wall over custom modules and themes, which is the whole
 *     point: building with no run at all is the one way to skip governance
 *     entirely.
 *
 * And under `stop`, a run.json that exists but cannot be PARSED is refused
 * rather than permitted: a damaged record is not the same as no record.
 *
 *   php .claude/hooks/droost-workflow-guard.php pre-tool-use
 *     Blocks (hard) or warns once per phase (soft) when a file-editing tool
 *     fires while the run is still in PLAN. Writes under the state directory
 *     are allowed — the plan phase's whole job is writing the spec — EXCEPT
 *     the run record, the bypass grant and the evidence store, which sit there
 *     too and are nobody's to edit.
 *
 *   php .claude/hooks/droost-workflow-guard.php stop
 *     Blocks (hard) or reminds once per phase (soft) when a turn tries to
 *     end while a run is mid-phase. A failed phase is a legitimate end and
 *     is never blocked; and when Claude reports the stop hook already fired
 *     (stop_hook_active), the guard stands down rather than deadlocking a
 *     run the agent cannot advance.
 *
 *   php .claude/hooks/droost-workflow-guard.php operator-commands
 *     Wired to the Bash tool. Refuses `droost workflow:gate-waive` and
 *     `droost workflow:bypass` (granting; `--off` re-arms the wall and is
 *     allowed) from the agent's own shell, run or no run — plus writing the
 *     baseline and moving the effort dial, and the README's table
 *     lists them with what stays the agent's. Each is the operator's
 *     signature; "CLI-only" never excluded an agent, which has a shell — round
 *     23 watched a subject run the waiver itself after the operator picked it
 *     in a dialog, overwriting the operator's recorded reason. What the phrase
 *     excludes is the MCP transport, and that is a much smaller claim than it
 *     sounds. The agent proposes; a human runs it.
 *
 * Exit 0 allows (optionally emitting a {"systemMessage": ...} nudge);
 * exit 2 blocks, with the reason on stderr for the agent to act on.
 * Warn-once markers live inside the state directory, which is gitignored.
 */

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

$mode = $argv[1] ?? '';
// A hook runs from the invoking tool's cwd, which the agent's Bash tool can
// move out of the project root (a persisted `cd`). getcwd() would then point
// the guard at the wrong tree — reading a run.json and lever that are not
// there, so the wall and the plan-phase block quietly stop firing. Claude Code
// sets CLAUDE_PROJECT_DIR to the real project root for every hook; prefer it,
// and fall back to getcwd() for a manual CLI run where the var is unset.
$named = guard_named_root() !== '';
$root = $named ? guard_named_root() : getcwd();
if ($root === FALSE) {
  exit(0);
}

// And when the var is unset — a plain CLI run, Codex, a hook invoked by hand —
// walk up to the project, exactly as ArgvDispatcher does. It did not, and the
// engine did, so the two resolved different projects: a `cd` into any
// subdirectory left the guard seeing "no active run" and standing the stop wall
// down, while the binary from the same directory happily advanced the real run.
// The engine advancing a run the guard is not watching is the worst outcome
// available here.
//
// An ACTIVE RUN wins outright and wins over anything nearer, because an empty
// `lib/droost/droost-workflow/` — one mkdir, which this guard permits, since
// creating a directory is not an edit — must not hide the run somebody is in.
// Inlined rather than imported: this file carries no autoloader by design, and
// `PackGuardParityTest` is what keeps the two copies honest.
if (!$named) {
  $here = rtrim($root, '/');
  $levers = NULL;
  $boundary = NULL;
  for ($depth = 0; $depth < 32; $depth++) {
    if (is_file($here . '/droost/droost-workflow/run.json')
      || is_file($here . '/.droost-workflow/run.json')) {
      $root = $here;
      $levers = NULL;
      $boundary = NULL;
      break;
    }
    if ($levers === NULL && (is_file($here . '/droost/droost.yml') || is_file($here . '/droost.workflow.yml'))) {
      $levers = $here;
    }
    // A worktree and a submodule carry `.git` as a FILE, so `is_dir` alone
    // walked straight out of them into somebody else's repo. But `file_exists`
    // alone meant ANY file called `.git` was a repository boundary, and
    // `echo x > modules/custom/.git` is one command: the walk stopped there,
    // the root became a directory three levels below the real one, and every
    // protected path — `.claude/hooks/droost-workflow-guard.php` among them —
    // stopped matching. One echo turned the guard off.
    //
    // A real `.git` file says `gitdir: <path>` and that path is on disk. That
    // is the whole difference, it costs a read of a few bytes, and a plant now
    // has to build a plausible git directory rather than write a word.
    if ($boundary === NULL && git_boundary($here)) {
      // REMEMBERED, not obeyed yet. A boundary is a real stop — a run started
      // in a worktree of repo B must not adopt repo A's levers — but it is
      // also one `git init web/modules/custom`, one `ln -s /tmp .git`, or one
      // `gitdir:` pointing at any directory that happens to exist. Each of
      // those hid the active run above and took `stop` from 2 to 0.
      //
      // So the walk keeps going, and an ACTIVE RUN above the boundary wins —
      // the rule this file already states for an empty state directory, which
      // is the same rule for the same reason. With no run above, the boundary
      // answers, and a real worktree behaves exactly as before.
      $boundary = ['root' => $here, 'levers' => $levers];
    }
    $parent = dirname($here);
    if ($parent === $here) {
      break;
    }
    $here = $parent;
  }
  if ($boundary !== NULL) {
    // No active run above it, so the boundary stands and answers — a real
    // worktree or submodule behaves exactly as it did before.
    $root = $boundary['root'];
    $levers = $boundary['levers'];
  }
  if ($levers !== NULL) {
    $root = $levers;
  }
}

// The run-state directory — the visible droost/droost-workflow, or the legacy
// hidden .droost-workflow when only that exists. Resolved exactly as the engine
// does (RunStateStore::resolveStateDir) so the wall reads run state from where
// it actually lives; a mismatch would over- or under-block. Standalone hook, so
// the rule is inlined rather than imported.
// Mirrors RunStateStore::resolveStateDir() exactly, and must keep doing so: a
// mismatch would over- or under-block. Standalone hook, so the rule is inlined
// rather than imported, and `PackGuardParityTest` compares the two.
//
// Where the RECORD is, before which directory exists. Existence alone made
// `mkdir -p droost/droost-workflow` a disarm on a legacy project — the new
// directory wins, holds no run.json, and this guard reads that as "no active
// run" while the real record sits untouched in `.droost-workflow/`.
$stateDir = 'droost/droost-workflow';
if (!is_file($root . '/droost/droost-workflow/run.json')) {
  if (is_file($root . '/.droost-workflow/run.json')
    || (is_dir($root . '/.droost-workflow') && !is_dir($root . '/droost/droost-workflow'))) {
    $stateDir = '.droost-workflow';
  }
}

// A CRASH READS AS PERMISSION. The host runs this hook and interprets its exit
// code: 2 blocks, 0 allows, and anything else is neither — which every host
// tried resolves in the agent's favour. So every way this file can die has to
// land on 2, and two of them did not.
//
// A NUL byte in `file_path` was the live one. `preg_match()` and
// `file_exists()`
// throw ValueError on a NUL in PHP 8, nothing here caught it, and
// `{"tool_input":{"file_path":"a\u0000b"}}` exited 255 — the protected-path
// check never ran. A fatal error anywhere else in the file lands the same way.
//
// These two handlers are the floor: whatever goes wrong, the answer is a
// refusal that says so, never a silent allow. They are deliberately the FIRST
// thing the file does, because a crash before they are installed is exactly the
// crash they exist to catch.
// ONE ENFORCED CONTINUATION PER STOP ATTEMPT, and that has to include these.
// These two handlers refused unconditionally, and a crash is DETERMINISTIC:
// the same payload crashes on attempt one, two and ten, so under `stop` the
// agent was told to continue, tried to stop again, and got the same exit 2 for
// ever. A hook that can never be satisfied is not enforcement, it is a hang —
// and the remedy these print (`droost-workflow init`) fixes none of the
// causes that land here. The file already learned this once, for an
// unparsable run.json; the handlers added later did not inherit it.
//
// Written by the reader below the moment it knows, and defaulted so that a
// crash BEFORE the payload is understood still fails closed. Only `stop` is
// let through: a refusal in pre-tool-use costs one tool call, and the agent
// can do something else.
$GLOBALS['workflow_guard_mode'] = $argv[1] ?? '';
$GLOBALS['workflow_guard_continued'] = FALSE;
$crashExit = static function (): int {
  // A note is guidance on a call that already ran: a nudge that crashed has
  // nothing to refuse, so it never reads as a refusal.
  if (($GLOBALS['workflow_guard_mode'] ?? '') === 'nudge') {
    return 0;
  }
  return (($GLOBALS['workflow_guard_mode'] ?? '') === 'stop'
    && ($GLOBALS['workflow_guard_continued'] ?? FALSE) === TRUE) ? 0 : 2;
};
set_exception_handler(static function (\Throwable $error) use ($crashExit): void {
  $GLOBALS['workflow_guard_verdict'] = 'crash';
  $GLOBALS['workflow_guard_rule'] = 'crash:' . $error::class;
  fwrite(STDERR, sprintf(
    'The droost workflow guard could not complete this check (%s: %s at %s:%d), '
    . 'so it refused rather than permitted. A guard that cannot decide has not '
    . 'decided in your favour. Retry the action as written; if it keeps failing, '
    . 'the OPERATOR reinstalls the hook with `droost init`.',
    $error::class,
    $error->getMessage(),
    basename($error->getFile()),
    $error->getLine(),
  ));
  exit($crashExit());
});
register_shutdown_function(static function () use ($crashExit): void {
  $fatal = error_get_last();
  if ($fatal !== NULL && ($fatal['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) !== 0) {
    $GLOBALS['workflow_guard_verdict'] = 'crash';
    $GLOBALS['workflow_guard_rule'] = 'crash:fatal';
    fwrite(STDERR, sprintf(
      'The droost workflow guard died before it could decide (%s at %s:%d), so '
      . 'it refused. The OPERATOR reinstalls the hook with `droost init`.',
      $fatal['message'],
      basename($fatal['file']),
      $fatal['line'],
    ));
    // WRITTEN HERE, because the ledger's own shutdown function never runs
    // after this one. An exit() inside a shutdown function ends every
    // shutdown function registered after it, and the ledger's is registered
    // later, once the root is known. So a fatal left no row at all, while the
    // comment on the ledger promised one "however this script leaves".
    $record = $GLOBALS['workflow_guard_record'] ?? NULL;
    if ($record instanceof \Closure) {
      $record();
    }
    exit($crashExit());
  }
});

// THE ONE THING THE RECORD COULD NOT SHOW: that this hook ran at all.
//
// `run.json` carries the enforcement level somebody REQUESTED, and the status
// document's `effective` is inferred from the host the session DECLARED — a
// claim derived from a claim. So a run could report `enforcement: hard`, pass
// every phase, and render a clean evaluation while this file was never invoked
// once: settings.json edited, a host that ignores hooks, a stale copy that
// crashed on load. Nothing anywhere contradicted it. Every evaluation written
// so far has had to list "whether enforcement held" as a blind spot, and it
// was the largest one, because it is the thing the entire discipline rests on.
//
// One append per invocation, and it cannot be wrong about the only question it
// answers: a shutdown function runs however this script leaves — normal exit,
// `exit(2)`, an uncaught throw, a fatal. A run whose store holds no guard rows
// while claiming `hard` is now a finding rather than an unknown.
//
// EVERY ROW SAYS WHAT THE GUARD DECIDED, in one of four verdicts:
//
//   refuse: the call was blocked (exit 2). Every refusal leaves through
//   `guard_refuse()`, the only exit(2) in this file, and names its rule;
//   `GuardVerdictLedgerTest` fails if a second exit(2) appears.
//
//   nudge: a soft wall was hit and let the call through, with a message the
//   first time in a phase and silently after. The rule names the wall, so
//   every hit is counted, not only the first.
//
//   crash: the guard failed, and the crash handlers answered for it.
//
//   allow: nothing objected.
//
// Until this chokepoint existed, only the operator-command refusals and the
// require_run wall set a verdict, and every other row read `invoked`: "the
// hook ran, and this row does not say what it decided". At `soft` that hid
// little, because soft walls let the call through anyway. At `hard` the plan
// wall and the shell's plan wall REFUSE, and the record could not say so.
// Rows from a guard older than this one still read `invoked`.
//
// JSONL, ingested by the engine at phase close, rather than a write to the
// evidence store: this file reads that database strictly read-only (see
// `unresolved_checks()`) and must not become a writer of it. The tool-call
// ledger has the same shape for the same reason. The state directory is
// already a protected path, so the agent cannot edit what this writes.
$GLOBALS['workflow_guard_verdict'] = 'allow';
$GLOBALS['workflow_guard_rule'] = NULL;
$recordCall = static function () use ($root, $stateDir): void {
  // Once, whoever calls first: the fatal-error handler writes the row itself
  // (see above), and the shutdown function would otherwise write it again.
  static $written = FALSE;
  if ($written) {
    return;
  }
  $written = TRUE;
  if (($GLOBALS['workflow_guard_quiet'] ?? FALSE) === TRUE) {
    return;
  }
  $directory = $root . '/' . $stateDir;
  // Only where the run state already lives. Creating the directory to record
  // that the hook fired would make this file a writer on every project that
  // has never run anything, and `mkdir droost/droost-workflow` is itself a
  // move this guard treats as significant.
  if (!is_dir($directory)) {
    return;
  }
  // WHICH CLAUDE CODE THIS IS (E5, 2026-10-02): a run's evidence names its
  // host, read from the transcript the hook was handed, once per session.
  // Claude Code 2.1.287 turned mods on, and a mod runs before this hook, so
  // a record that cannot say which host ran it cannot say what could have
  // stood in front of the guard.
  $session = $GLOBALS['workflow_guard_session'] ?? NULL;
  $transcript = $GLOBALS['workflow_guard_transcript'] ?? NULL;
  $calledBy = is_string($GLOBALS['workflow_guard_harness'] ?? NULL) ? $GLOBALS['workflow_guard_harness'] : 'claude';
  // Codex keeps no transcript for an ephemeral session and hands a null
  // path; the session is still one this guard ran in.
  if (is_string($session) && $session !== '' && ((is_string($transcript) && $transcript !== '') || $calledBy === 'codex')) {
    guard_record_host($directory, $session, is_string($transcript) ? $transcript : '', $calledBy);
  }
  $run = NULL;
  // The PHASE AS THE HOOK SAW IT, from the document it is already reading.
  // The engine stamps its rows with the phase open at ingest, which is the
  // phase that CLOSED — so a browser call made during test was filed under
  // whatever came next. Cheap to fix here and unanswerable anywhere else.
  $phase = NULL;
  $record = @file_get_contents($directory . '/run.json');
  if (is_string($record)) {
    $decoded = json_decode($record, TRUE);
    if (is_array($decoded) && is_string($decoded['run_id'] ?? NULL)) {
      $run = $decoded['run_id'];
    }
    if (is_array($decoded) && is_string($decoded['current_phase'] ?? NULL)) {
      $phase = $decoded['current_phase'];
    }
  }
  $row = [
    'run' => $run,
    'phase' => $phase,
    'tool' => $GLOBALS['workflow_guard_tool'] ?? NULL,
    'mode' => $GLOBALS['workflow_guard_mode'] ?? '',
    'verdict' => $GLOBALS['workflow_guard_verdict'] ?? 'allow',
    'rule' => $GLOBALS['workflow_guard_rule'] ?? NULL,
    'at' => date('c'),
  ];
  // WHICH HARNESS CALLED, when it was not Claude Code. A hook wired in a file
  // is a claim; Codex runs a project's hooks only once a person has trusted
  // them, so status calls a Codex run enforced when a row says Codex's hook
  // ran in it, and not before.
  if ($calledBy !== 'claude') {
    $row['harness'] = $calledBy;
  }
  // A raw drush php or SQL call, for the site_tools house rule (F-366).
  $raw = $GLOBALS['workflow_guard_raw_site'] ?? NULL;
  if (is_string($raw) && $raw !== '') {
    $row['raw_site'] = $raw;
  }
  // WHICH SUBAGENT RETURNED, on a `dispatched` row: seeker-report files a
  // ledger only after a `workflow-seeker` has.
  $agent = $GLOBALS['workflow_guard_agent'] ?? NULL;
  if (is_string($agent) && $agent !== '') {
    $row['agent'] = $agent;
  }
  // Made inside a subagent (F-336): not the run agent's own call.
  $subagent = $GLOBALS['workflow_guard_subagent'] ?? NULL;
  if (is_string($subagent) && !in_array($GLOBALS['workflow_guard_mode'] ?? '', ['dispatched', 'launched'], TRUE)) {
    $row['subagent'] = $subagent;
  }
  // And who it is, so a teammate's return is read back to its type (F-333).
  foreach (['name' => 'workflow_guard_agent_name', 'agent_id' => 'workflow_guard_agent_id'] as $key => $global) {
    $value = $GLOBALS[$global] ?? NULL;
    if (is_string($value) && $value !== '') {
      $row[$key] = $value;
    }
  }
  // WHAT IT TOUCHED, in a few words: a project file, or a shell program and
  // the word after it (never its arguments past that, which can hold a
  // secret). The run panel's Activity tab reads it.
  $subject = guard_call_subject(
    is_string($GLOBALS['workflow_guard_tool'] ?? NULL) ? $GLOBALS['workflow_guard_tool'] : '',
    is_array($GLOBALS['workflow_guard_input'] ?? NULL) ? $GLOBALS['workflow_guard_input'] : [],
    $root,
  );
  if ($subject !== NULL) {
    $row['subject'] = $subject;
  }
  // WHAT IT RETURNED, as a ledger digest, so an independent ledger is held to
  // the rows the seeker wrote (0.14.19).
  $ledger = $GLOBALS['workflow_guard_ledger'] ?? NULL;
  if (is_string($ledger) && $ledger !== '') {
    $row['ledger'] = $ledger;
  }
  $line = json_encode($row, JSON_UNESCAPED_SLASHES);
  if ($line === FALSE) {
    return;
  }
  // Silenced and unchecked on purpose. A hook that failed because it could not
  // write its own diary would turn a full disk into an agent that cannot act;
  // the record is worth having and worth nothing if it can block the thing it
  // is recording. LOCK_EX because several tool calls can overlap.
  @file_put_contents($directory . '/guard-calls.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
};
$GLOBALS['workflow_guard_record'] = $recordCall;
register_shutdown_function($recordCall);

// The payload is read ONCE: several branches below consult it, and a stream
// read twice is empty the second time.
$stdin = (string) stream_get_contents(STDIN);

// Decoded HERE and not at the stop branch below, because one refusal that must
// honour `stop_hook_active` fires a hundred lines earlier: an unparsable
// run.json. It did not honour it, and that made the refusal terminal — Claude
// was made to continue once, tried to stop again, and got the same exit 2, for
// ever. A hook that can never be satisfied is not enforcement, it is a hang.
// (This comment used to add that the remedy it prints, `reset --force`, is
// an operator command the stuck agent may not run. It is not one: the guard
// lets `droost workflow:reset --force` through, and the require-run message
// below says so. F-482.) One enforced continuation per stop attempt is the
// contract, and it is the contract for every branch.
$payload = json_decode($stdin, TRUE);
// A CALL THIS CANNOT READ IS NOT ONE IT LETS THROUGH (F-477). An unpaired
// surrogate escape is valid to a harness's encoder and not to this decoder,
// so `echo \ud800; droost workflow:bypass x` arrived as a payload that read
// as empty: nothing to judge, exit 0. Refused in the two modes that stand
// before a tool call. Nothing on stdin is a hand invocation, and the other
// modes report after the fact and hold nothing.
if (!is_array($payload) && trim($stdin) !== '' && in_array($mode, ['pre-tool-use', 'operator-commands'], TRUE)) {
  guard_refuse('payload:unreadable', sprintf(
    'droost workflow: the guard could not read this tool call (%s), so it is refused: a call nobody read has not been allowed. '
    . 'If the command or file holds an unusual character or escape, write it another way. '
    . 'If every call is refused like this, the harness is not sending the hook JSON; tell the OPERATOR.',
    json_last_error_msg(),
  ));
}
$payload = is_array($payload) ? $payload : [];
// TRUTHY, not identical-to-TRUE. Claude Code sends a boolean; this file also
// documents Codex and a hand-invoked hook as supported callers, and `"true"`,
// `1` and `"1"` all read as "the agent was already made to continue once".
// Reading those as FALSE turns the one-continuation contract into a deadlock
// on every host that does not send a JSON boolean.
$flag = $payload['stop_hook_active'] ?? FALSE;
$stopHookActive = $flag === TRUE
  || $flag === 1
  || (is_string($flag) && in_array(strtolower($flag), ['true', '1', 'yes'], TRUE));
$GLOBALS['workflow_guard_continued'] = $stopHookActive;
// The session and its transcript, for the host record the diary writes.
$GLOBALS['workflow_guard_session'] = is_string($payload['session_id'] ?? NULL) ? $payload['session_id'] : NULL;
$GLOBALS['workflow_guard_transcript'] = is_string($payload['transcript_path'] ?? NULL) ? $payload['transcript_path'] : NULL;
// WHICH AGENT MADE THE CALL (F-336). A hook that fires inside a subagent is
// handed `agent_id` and `agent_type`; the main session's calls carry neither.
// A live run's four refusals were a background research subagent's, and the
// diary filed them as the run's.
$GLOBALS['workflow_guard_subagent'] = is_string($payload['agent_id'] ?? NULL) && $payload['agent_id'] !== ''
  ? substr(is_string($payload['agent_type'] ?? NULL) && $payload['agent_type'] !== '' ? $payload['agent_type'] : 'subagent', 0, 120)
  : NULL;

// THE TOOL'S NAME, recorded and never acted on here. Every other branch in
// this file infers what is happening from `tool_input` — a `command` key means
// a shell, a `file_path` means a write — because that is what a REFUSAL can
// safely rest on: a host that renames its tools does not get to walk through a
// wall. Recording is the opposite problem. "Did the agent open a browser and
// look at what it built" has no answer in `tool_input`; `browser_navigate`
// carries a `url`, and so does half of everything else.
//
// So the name goes in the diary and nowhere else. Nothing refuses on it, the
// engine reads it as a count, and a host whose browser tool is called
// something this does not recognise produces an honest zero rather than a
// false permit.
$toolName = $payload['tool_name'] ?? $payload['tool'] ?? NULL;
$GLOBALS['workflow_guard_tool'] = is_string($toolName) && $toolName !== ''
  ? substr($toolName, 0, 120)
  : NULL;
$guardInput = is_array($payload['tool_input'] ?? NULL) ? $payload['tool_input'] : [];

// THE HARNESS, AND DROOST'S OWN EVENT. Each harness's hook configuration
// calls this guard with `--harness=<name>`; its payload is translated into
// the shape the rules below read (Claude Code's passes through), and the call
// is named in droost's own vocabulary for the project's walls.
$harness = guard_harness($argv);
$GLOBALS['workflow_guard_harness'] = $harness;
// Only the translator writes these, and only for the harness it translates.
unset($payload['droost_writes'], $payload['droost_unreadable'], $payload['droost_command'], $payload['droost_held_in']);
$translated = guard_payload_for($harness, $payload, $mode, $root);
if ($translated !== $payload) {
  $payload = $translated;
  $encoded = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
  if ($encoded === FALSE) {
    // The rules below read the call from `$stdin`. One that cannot be
    // written back is one they would read as empty, and allow.
    if (in_array($mode, ['pre-tool-use', 'operator-commands'], TRUE)) {
      guard_refuse('payload:unreadable', 'droost workflow: the guard could not read this tool call once it was translated from '
        . $harness . '\'s shape, so it is refused: a call nobody read has not been allowed. Write it another way, or tell the OPERATOR.');
    }
    $encoded = '{}';
  }
  $stdin = $encoded;
  $guardInput = is_array($payload['tool_input'] ?? NULL) ? $payload['tool_input'] : [];
  // The diary names the call in droost's words: a Codex patch is the Write
  // or Edit it makes, so every count that reads the diary reads it.
  $toolName = $payload['tool_name'] ?? $toolName;
  $GLOBALS['workflow_guard_tool'] = is_string($toolName) && $toolName !== '' ? substr($toolName, 0, 120) : NULL;
}
$guardEvent = guard_event($mode, $payload);
// What the call touched, for the diary's `subject` (the run panel's Activity
// tab shows what the agent did, not only what it says it did). A command the
// translator gave its `cd` is shown as the agent typed it.
$GLOBALS['workflow_guard_input'] = is_string($payload['droost_command'] ?? NULL)
  ? ['command' => $payload['droost_command']] + $guardInput
  : $guardInput;
// A CODEX COMMAND RUNS WHERE IT WAS READ, OR NOT AT ALL. Set up before any
// rule can allow it; a refusal leaves through `guard_refuse()` and hands
// Codex nothing to run.
if ($harness === 'codex' && $mode === 'operator-commands'
  && is_string($payload['droost_held_in'] ?? NULL) && is_string($payload['droost_command'] ?? NULL)) {
  guard_codex_hold($payload['droost_held_in'], $payload['droost_command']);
}
// A PATCH NOBODY COULD READ IS NOT ONE THE WALL LETS THROUGH (as F-477 is
// for a payload). Refused where a write is judged; a note after the call has
// nothing to refuse.
if ($mode === 'pre-tool-use' && is_string($payload['droost_unreadable'] ?? NULL)) {
  guard_refuse('payload:unreadable', sprintf(
    'droost workflow: this is %s, so it is refused: an edit nobody read has not been allowed. '
    . 'Send the patch as Codex writes it (`*** Begin Patch`, then `*** Add File:`, `*** Update File:` or `*** Delete File:` and a path). '
    . 'If every patch is refused like this, tell the OPERATOR.',
    $payload['droost_unreadable'],
  ));
}

// RECORD MODE ENDS HERE, and ending here is the whole design (F-37).
//
// The diary's other two modes are walls that happen to keep a diary. This one
// is a diary and nothing else: it exists because Claude Code fires a hook for
// the tools its MATCHER names, and the two wall registrations name
// `Edit|Write|MultiEdit|NotebookEdit` and `Bash`. An MCP call matches neither,
// so for three phases of a live run the guard recorded 94 rows across exactly
// three tool names and not one `mcp__*` — while the agent was driving a real
// browser. `browser_review` counted zero, blocked `test`, and could never have
// been satisfied.
//
// The fix is NOT a wider wall. Widening a refusal matcher to `.*` would run
// the file-path and shell checks over every third-party tool's arguments, and
// an enforcement surface whose behaviour depends on the shape of somebody
// else's tool input is one nobody can reason about. So: a third registration,
// matched on `mcp__.*`, that returns before any branch that can refuse.
//
// The shutdown function is already registered above and writes the row however
// this script leaves, so `return` here is a complete recording.
if ($mode === 'record') {
  // The project's walls are asked about every call this registration sees:
  // a tracker's write tools are MCP calls (droost off Drupal, 2026-10-19).
  guard_walls($root, $guardEvent, $harness);
  // THE MCP DOOR TO DROOST'S OWN TOOLS (PLAN-DROOST-TOOLS B2). MCP Server's
  // Tool API bridge names a tool `tool_api__<id>`, so a site that offers
  // droost's tools over a local MCP server hands the agent
  // `mcp__<server>__tool_api__droost_entity_create`: the same tool as
  // `drush droost:tool droost_entity_create`, held the same way. Only
  // droost's ids are read; every other MCP tool is recorded, as before.
  if (is_string($toolName) && preg_match('/^mcp__.+__tool_api__(droost_[a-z0-9_]+)$/', $toolName, $mcpTool) === 1) {
    $mcpState = $root . '/' . $stateDir . '/run.json';
    $mcpDocument = is_file($mcpState) ? json_decode((string) @file_get_contents($mcpState), TRUE) : NULL;
    site_tool_judge($mcpTool[1], NULL, (string) json_encode($guardInput, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $root, $stateDir, is_array($mcpDocument) ? $mcpDocument : []);
  }
  return;
}

// DISPATCHED MODE: a subagent has returned. Wired to PostToolUse on Agent and
// Task, so the subagent ran; its `subagent_type` goes in the diary, and
// `seeker-report` refuses a ledger no `workflow-seeker` returned before
// (a client's run: the main agent wrote one and labelled it independent).
// A diary and nothing else, like `record`: nothing here can refuse.
//
// A LAUNCH IS NOT A RETURN (0.14.19). Claude Code runs subagents in the
// background by default, and then PostToolUse fires when the task moves to
// the background, `tool_response.status: "async_launched"`, while the seeker
// is still reading: a client's agent could have filed "Inspector:
// independent" the next second. A launch is recorded as `launched` and counts
// for nothing; a return is a `completed` result here, or SubagentStop (mode
// `subagent-stop`), which carries the subagent's final message. Either way
// the ledger it wrote is kept as a digest the ledger filed must match.
//
// A NAMED AGENT IS A TEAMMATE (F-333). Given a `name`, the Agent tool starts a
// teammate and answers `status: teammate_spawned` at once, which this read as
// a return: a live run's seeker was counted returned the second it launched,
// with no ledger to hold the filed one to. Any status but `completed` is a
// launch now. And a teammate's SubagentStop names it by its NAME, not its
// type, so the launch row keeps both, and seeker-report reads the type back
// through them: a general-purpose agent named `workflow-seeker` is not one.
if ($mode === 'dispatched' || $mode === 'subagent-stop') {
  if ($mode === 'dispatched') {
    $type = $guardInput['subagent_type'] ?? NULL;
    $response = $payload['tool_response'] ?? NULL;
    $text = guard_response_text($response);
    $status = is_array($response) ? ($response['status'] ?? NULL) : NULL;
    $launched = is_string($status)
      ? $status !== 'completed'
      : str_contains($text, 'Async agent launched') || str_contains($text, 'Spawned successfully');
    $name = $guardInput['name'] ?? NULL;
    $agentId = is_array($response) ? ($response['agentId'] ?? $response['agent_id'] ?? NULL) : NULL;
  }
  else {
    $type = $payload['agent_type'] ?? NULL;
    $text = is_string($payload['last_assistant_message'] ?? NULL) ? $payload['last_assistant_message'] : '';
    $launched = FALSE;
    $name = NULL;
    $agentId = $payload['agent_id'] ?? NULL;
    $GLOBALS['workflow_guard_tool'] = 'SubagentStop';
  }
  $GLOBALS['workflow_guard_mode'] = $launched ? 'launched' : 'dispatched';
  $GLOBALS['workflow_guard_agent'] = is_string($type) && $type !== '' ? substr($type, 0, 120) : 'general-purpose';
  $GLOBALS['workflow_guard_agent_name'] = is_string($name) && $name !== '' ? substr($name, 0, 120) : NULL;
  $GLOBALS['workflow_guard_agent_id'] = is_string($agentId) && $agentId !== '' ? substr($agentId, 0, 120) : NULL;
  if (!$launched) {
    $GLOBALS['workflow_guard_ledger'] = guard_ledger_digest($text);
  }
  return;
}

// ANSWERS MODE: the human's answers to an intake's questions, on record.
// QUESTION MODE: PreToolUse on AskUserQuestion, before the dialog opens. A
// question is the human's to answer, and the tool's input has room for
// answers (`answers`, `annotations`) that the dialog fills; input that
// arrives already carrying them is the agent answering its own question,
// which would read as the human's in the intake record and at a human-led
// run's complete hold (owner, 2026-10-20). Refused, whatever else is open.
if ($mode === 'question') {
  $GLOBALS['workflow_guard_quiet'] = TRUE;
  foreach (['answers', 'annotations'] as $key) {
    $prefilled = $guardInput[$key] ?? NULL;
    if ((is_array($prefilled) && $prefilled !== []) || (is_string($prefilled) && trim($prefilled) !== '')) {
      $GLOBALS['workflow_guard_quiet'] = FALSE;
      guard_refuse('question:prefilled', sprintf(
        'This question arrives with its %s already filled in. A question is the human\'s to answer: ask it with `questions` only, and the dialog records what they choose.',
        $key,
      ));
    }
  }
  exit(0);
}

// Wired to PostToolUse on AskUserQuestion, so the dialog has closed and the
// result is what the human chose or typed. An intake's questions are its
// Q&A with the human, and `intake check` holds `questions.md` to what is
// written here: the agent writes the file, never this record, and the state
// directory's rule refuses it the file (intake-answers.jsonl, run or no run).
// With no intake open, a question is ordinary conversation and nothing is
// kept. Never a wall: nothing here can refuse.
if ($mode === 'answers') {
  $GLOBALS['workflow_guard_quiet'] = TRUE;
  // THE COMPLETE HOLD OF A HUMAN-LED RUN (owner, 2026-10-20): the human's
  // answer to the agent's question is what finishes it, so it is recorded
  // here, from the tool's RESULT only (what the dialog returned, never the
  // input the agent wrote), in a file the agent cannot write. `workflow:answer`
  // reads it back. And PLAN'S, when it carries the test questions (owner,
  // 2026-10-30): whether a ticket gets unit tests or a saved spec is theirs.
  $record = json_decode((string) @file_get_contents($root . '/' . $stateDir . '/run.json'), TRUE);
  $awaiting = is_array($record) && is_array($record['awaiting'] ?? NULL) ? $record['awaiting'] : NULL;
  $holdPhase = $awaiting['phase'] ?? NULL;
  $also = is_array($awaiting['also'] ?? NULL) ? $awaiting['also'] : [];
  if ($awaiting !== NULL && ($holdPhase === 'complete' || ($holdPhase === 'plan' && $also !== [])) && ($record['lead'] ?? NULL) === 'human-led' && is_string($record['run_id'] ?? NULL)) {
    $response = $payload['tool_response'] ?? NULL;
    $map = is_array($response) && is_array($response['answers'] ?? NULL) ? $response['answers'] : [];
    // THE HOLD'S OWN QUESTIONS, word for word: a "yes" to some other question
    // asked while the run waits ("shall I run lint?") is not an approval to
    // finish it.
    $holdQuestions = [];
    foreach ([$awaiting, ...$also] as $asked) {
      if (is_array($asked) && is_string($asked['question'] ?? NULL) && trim($asked['question']) !== '') {
        $holdQuestions[] = trim($asked['question']);
      }
    }
    $given = [];
    foreach ($map as $question => $answer) {
      if (is_string($question) && in_array(trim($question), $holdQuestions, TRUE) && (is_string($answer) || is_array($answer))) {
        $given[$question] = is_array($answer) ? implode(', ', array_filter($answer, 'is_string')) : $answer;
      }
    }
    // A dialog that asked something else is kept too, with no answer, so a
    // refused `answer` can say what was asked against what the hold asks
    // (F-360): the reader takes only a row that carries answers.
    $asked = array_values(array_filter(array_keys($map), 'is_string'));
    if ($given !== [] || $asked !== []) {
      $line = json_encode([
        'run' => $record['run_id'],
        'phase' => $holdPhase,
        'asked_at' => is_string($awaiting['asked_at'] ?? NULL) ? $awaiting['asked_at'] : '',
        'answers' => $given,
        'asked' => $asked,
        'via' => 'AskUserQuestion',
        'at' => date('c'),
      ], JSON_UNESCAPED_SLASHES);
      if ($line !== FALSE) {
        @file_put_contents($root . '/' . $stateDir . '/hold-answers.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
      }
    }
    if ($given !== []) {
      $GLOBALS['workflow_guard_quiet'] = FALSE;
      $GLOBALS['workflow_guard_verdict'] = 'note';
      $GLOBALS['workflow_guard_rule'] = 'hold-answer';
    }
  }
  // AN OPERATOR COMMAND APPROVED IN THE SESSION (owner, 2026-10-30). The
  // question names the exact command (guard_approval_question()); the
  // dialog's RESULT says whether the human approved it. droost and the
  // guard use it once, within its time (src/State/OperatorApproval.php).
  $response = $payload['tool_response'] ?? NULL;
  $asked = is_array($response) && is_array($response['answers'] ?? NULL) ? $response['answers'] : [];
  foreach ($asked as $question => $answer) {
    if (!is_string($question) || !str_starts_with(trim($question), guard_approval_question())) {
      continue;
    }
    $answer = is_array($answer) ? implode(', ', array_filter($answer, 'is_string')) : (is_string($answer) ? $answer : '');
    $line = json_encode([
      'id' => bin2hex(random_bytes(8)),
      'command' => guard_approval_normalise(substr(trim($question), strlen(guard_approval_question()))),
      'approved' => trim($answer) === 'Approve',
      'answer' => $answer,
      'at' => time(),
      'via' => 'AskUserQuestion',
    ], JSON_UNESCAPED_SLASHES);
    if ($line !== FALSE) {
      @mkdir($root . '/' . $stateDir, 0777, TRUE);
      @file_put_contents($root . '/' . $stateDir . '/operator-approvals.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
      $GLOBALS['workflow_guard_quiet'] = FALSE;
      $GLOBALS['workflow_guard_verdict'] = 'note';
      $GLOBALS['workflow_guard_rule'] = 'operator-approval';
    }
  }
  $intake = json_decode((string) @file_get_contents($root . '/' . $stateDir . '/intake.json'), TRUE);
  if (is_array($intake) && ($intake['status'] ?? NULL) === 'open' && is_string($intake['id'] ?? NULL)) {
    $answers = guard_question_answers($payload);
    foreach ($answers as $question => $answer) {
      $line = json_encode([
        'intake' => $intake['id'],
        'question' => $question,
        'answer' => $answer,
        'via' => 'AskUserQuestion',
        'at' => date('c'),
      ], JSON_UNESCAPED_SLASHES);
      if ($line !== FALSE) {
        @file_put_contents($root . '/' . $stateDir . '/intake-answers.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
      }
    }
    if ($answers !== []) {
      $GLOBALS['workflow_guard_quiet'] = FALSE;
      $GLOBALS['workflow_guard_verdict'] = 'note';
      $GLOBALS['workflow_guard_rule'] = 'intake-answers';
    }
  }
  exit(0);
}

// NUDGE MODE: guidance, never a wall. Wired to PostToolUse, so the call has
// already run and nothing here can stop it. It adds a note the agent reads
// beside the tool's result: look at the site through droost before the spec
// is written, and ask droost instead of walking core and contrib. It never
// says how to build (owner, 2026-10-15). Each note is
// a diary row (verdict `note`), so a record shows the nudge and what the agent
// did next; a call that earns nothing leaves no row.
if ($mode === 'nudge') {
  $GLOBALS['workflow_guard_quiet'] = TRUE;
  // A generator's files go in the scaffold record before anything else.
  if ($guardEvent['kind'] === 'shell' && guard_scaffold_after($guardEvent['command'], $root, $stateDir) > 0) {
    $GLOBALS['workflow_guard_quiet'] = FALSE;
    $GLOBALS['workflow_guard_verdict'] = 'note';
    $GLOBALS['workflow_guard_rule'] = 'scaffold-recorded';
  }
  $guardResponse = is_array($payload['tool_response'] ?? NULL) ? $payload['tool_response'] : [];
  $note = guard_nudge($root . '/' . $stateDir, $GLOBALS['workflow_guard_tool'] ?? '', $guardInput, $guardResponse);
  if ($note !== NULL) {
    $GLOBALS['workflow_guard_quiet'] = FALSE;
    $GLOBALS['workflow_guard_verdict'] = $note['verdict'];
    $GLOBALS['workflow_guard_rule'] = $note['rule'];
    if ($note['text'] !== NULL) {
      echo json_encode([
        'hookSpecificOutput' => [
          'hookEventName' => 'PostToolUse',
          'additionalContext' => $note['text'],
        ],
      ], JSON_UNESCAPED_SLASHES), "\n";
    }
  }
  exit(0);
}

// A NUL byte is never part of a real path or a real command — no filesystem
// this runs on accepts one — but it IS what truncates a C string, so
// `.claude/hooks/droost-workflow-guard.php\0.txt` is one name to this guard and
// a different one to whatever acts on it. Refusing the byte is the whole
// answer, and it has to happen before any check touches the value.
$carriesNul = static function (mixed $value) use (&$carriesNul): bool {
  if (is_string($value)) {
    return str_contains($value, "\0");
  }
  if (is_array($value)) {
    foreach ($value as $key => $item) {
      if ((is_string($key) && str_contains($key, "\0")) || $carriesNul($item)) {
        return TRUE;
      }
    }
  }

  return FALSE;
};
// The DECODED payload, not just the raw text: a host sends the byte as the six
// characters `\\u0000`, so scanning stdin finds nothing while the value that
// reaches `preg_match()` carries a real NUL. Both are checked, because a host
// that sends the raw byte exists too.
if (str_contains($stdin, "\0") || $carriesNul($payload)) {
  // Under `stop` on a second attempt there is nothing for the agent to do —
  // it named no path, and the refusal's own advice ("write it without the
  // byte") applies to a tool call it did not make. Refusing for ever there is
  // a hang, so the one-continuation contract holds here as everywhere else.
  if ($mode === 'stop' && $stopHookActive) {
    exit(0);
  }
  guard_refuse('nul-byte',
    'A NUL byte appeared in this tool call. No path or command legitimately '
    . 'carries one, and it is the classic way to make a guard read one name '
    . 'while the system acts on another — so this is refused without being '
    . 'interpreted. If you meant an ordinary path, write it without the byte.');
}

// A CODEX PATCH THAT WRITES SEVERAL FILES is judged file by file: the write
// rules below read one path, and a patch is applied whole.
$patchWrites = is_array($payload['droost_writes'] ?? NULL) ? array_values($payload['droost_writes']) : [];
if ($harness === 'codex' && $mode === 'pre-tool-use' && count($patchWrites) > 1) {
  guard_codex_patch_judge($patchWrites, $payload);
  exit(0);
}

if ($mode === 'operator-commands') {
  // The project's own walls and operator-only scripts first: they are the
  // project's signature, run or no run.
  guard_walls($root, $guardEvent, $harness);
  guard_operator_only($guardEvent['command'], $root, $stateDir);
  // A shell is a file editor. `baseline_dir_guard()` refuses the store and the
  // baseline for Edit|Write|MultiEdit|NotebookEdit, and Bash is wired to THIS
  // branch — which only ever looked at drush command names and returned. So the
  // identical write went through: the Write tool was refused and
  // `sqlite3 evidence.sqlite "UPDATE check_result SET state='satisfied'"` was
  // not. Every claim resting on "droost wrote these rows and the agent could
  // not" was false for as long as an agent had a shell.
  protected_path_shell_guard($stdin, $root, $stateDir);
  // Run state is irrelevant to the two tiers above: bypass is granted
  // precisely when there is no run, and a waiver during one. The rule is about
  // WHO, not WHEN.
  operator_commands_guard($stdin, $root, $stateDir);
  // THE PHASE WALLS APPLY TO A SHELL TOO, and they did not. `.claude/
  // settings.json` routes Bash here, this branch exited without ever reading
  // the run, and so during PLAN — the phase whose whole job is "write the
  // spec, do not start building yet" — `Write modules/custom/x.module` was
  // refused while `echo x > modules/custom/x.module` was permitted. The agent
  // that obeyed the refusal was the only one held to it.
  //
  // Read here rather than at the top, so the two tiers above keep costing
  // nothing on a project with no run.
  $shellDocument = [];
  $shellState = $root . '/' . $stateDir . '/run.json';
  if (is_file($shellState)) {
    $decoded = json_decode((string) @file_get_contents($shellState), TRUE);
    $shellDocument = is_array($decoded) ? $decoded : [];
  }
  $shellInput = is_array($payload['tool_input'] ?? NULL) ? $payload['tool_input'] : [];
  $shellCommand = $shellInput['command'] ?? '';
  if (is_string($shellCommand) && $shellCommand !== '') {
    $shellPhase = $shellDocument['current_phase'] ?? NULL;
    $shellPhases = is_array($shellDocument['phases'] ?? NULL) ? $shellDocument['phases'] : [];
    $shellStatus = is_string($shellPhases[$shellPhase] ?? NULL) ? $shellPhases[$shellPhase] : '';
    // A finished or failed phase is not a live plan phase; the pre-tool-use
    // branch makes the same two exceptions and they have to agree.
    // NO RUN OPEN: the require_run wall, for the shell too (F-398). "Open"
    // as the edit wall reads it below: a record with a current phase that
    // has not failed and is not a passed complete.
    $shellOpen = is_string($shellPhase) && $shellPhase !== '' && $shellStatus !== 'failed'
      && !($shellPhase === 'complete' && $shellStatus === 'passed');
    if (!$shellOpen) {
      require_run_shell_guard(operator_commands_scan_text($shellCommand), $root, $stateDir);
    }
    if (is_string($shellPhase) && $shellStatus !== 'failed' && $shellStatus !== 'passed') {
      shell_phase_guard(
        operator_commands_scan_text($shellCommand),
        $root,
        $stateDir,
        $shellDocument,
        $shellPhase,
        is_string($shellDocument['enforcement'] ?? NULL) ? $shellDocument['enforcement'] : 'off',
      );
    }
  }
  // Droost's site-write tools change the live site from the shell, so the
  // run holds them as it holds an edit.
  if (is_string($shellCommand) && $shellCommand !== '') {
    site_tool_guard(operator_commands_scan_text($shellCommand), $root, $stateDir, $shellDocument);
    $GLOBALS['workflow_guard_raw_site'] = site_raw_call(operator_commands_scan_text($shellCommand));
  }
  // Allowed: when it runs a code generator, note what was already untracked,
  // so the call's return can record what the generator wrote.
  guard_scaffold_before($guardEvent['command'], $root, $stateDir);
  exit(0);
}

if ($mode === 'pre-tool-use') {
  guard_walls($root, $guardEvent, $harness);
  // Run or no run, the adoption baseline is never the agent's to edit.
  baseline_dir_guard($stdin, $root, $stateDir);
}

$stateFile = $root . '/' . $stateDir . '/run.json';
if (!is_file($stateFile)) {
  // No active run. The pipeline is silent about ordinary conversation — but
  // there is one moment governance gets skipped entirely: a code edit with no
  // run at all, the agent quietly building outside the pipeline. require_run
  // guards exactly that, and ONLY that (pre-tool-use, custom code paths).
  require_run_guard($root, $mode, $stdin, $stateDir);
  exit(0);
}
$document = json_decode((string) file_get_contents($stateFile), TRUE);
if (!is_array($document)) {
  // Unreadable is not a licence — and until now it was, for the one mode that
  // matters. This branch calls `require_run_guard()`, which returns immediately
  // unless the mode is pre-tool-use, so under `stop` it was a bare permit:
  // corrupting run.json stood the wall down silently and permanently, which is
  // exactly what the previous version of this comment claimed to have closed.
  //
  // A file that EXISTS and cannot be parsed is not "no run". It is a run whose
  // record is damaged, and a turn does not end on one.
  if ($mode === 'stop' && !$stopHookActive) {
    guard_refuse('run-record-unreadable', sprintf(
      'The run record at %s/run.json cannot be read. That is not the same as '
      . 'having no run: something wrote junk into it, or it was truncated '
      . 'mid-write. Nothing can say which phase this run is in or what it has '
      . 'passed, so the turn does not end here. An operator can archive it with '
      . '`droost workflow:reset --force`, which keeps it rather than discarding '
      . 'it.',
      $stateDir,
    ));
  }
  require_run_guard($root, $mode, $stdin, $stateDir);
  exit(0);
}

$phase = $document['current_phase'] ?? NULL;
if (!is_string($phase) || $phase === '') {
  // A run with no current phase has ended; the record is history, not law —
  // and history does not stand the wall down. The finished ticket's run.json
  // sits here until reset, which must not leave the NEXT ticket ungoverned.
  require_run_guard($root, $mode, $stdin, $stateDir);
  exit(0);
}
$phases = is_array($document['phases'] ?? NULL) ? $document['phases'] : [];
$phaseStatus = is_string($phases[$phase] ?? NULL) ? $phases[$phase] : '';
if ($phase === 'complete' && $phaseStatus === 'passed') {
  require_run_guard($root, $mode, $stdin, $stateDir);
  exit(0);
}
if ($phaseStatus === 'failed') {
  // A failed run is a legitimate outcome, already recorded. Holding the
  // agent hostage to a phase it cannot pass would punish the honesty — but
  // an ended run does not license ungoverned building either.
  require_run_guard($root, $mode, $stdin, $stateDir);
  exit(0);
}

$enforcement = $document['enforcement'] ?? 'off';
if ($enforcement !== 'hard' && $enforcement !== 'soft') {
  exit(0);
}

// THE RUN'S OWN MODE, which is a different promise from the enforcement level
// and until F-29 was quietly outranked by it.
//
// `mode: agentic` is documented in the lever file as "run plan through complete
// without stopping". `enforcement` is documented as "how hard the harness hooks
// hold the phase discipline". Read separately those are compatible; read
// together, `agentic` + `soft` meant the agent announced it was continuing and
// the turn ended anyway, because only `hard` held the stop.
//
// Measured over rounds P2-KCH-2 and P2-KCH-3: three stalls at phase boundaries,
// every one needing an operator to type the command the agent had just said it
// was running. One of them sat idle for thirty minutes having built nothing.
// An unattended agentic run that halts at every boundary is not being forced,
// it is being asked.
//
// So agentic raises the floor for the STOP hook alone. `enforcement: off` still
// silences everything — that lever is an explicit "stay out of the way", and it
// has already returned above. Tool-use enforcement is untouched: this is about
// ending a turn mid-phase, not about what may be written during one.
$runMode = $document['mode'] ?? '';
$runMode = is_string($runMode) ? $runMode : '';

/**
 * Emits a soft nudge, at most once per phase per mode.
 */
$warnOnce = static function (string $message, string $rule) use ($root, $stateDir, $mode, $phase): void {
  // EVERY HIT IS COUNTED, the silent ones too. The message goes out once per
  // phase; the call it lets through is a soft wall doing its job each time,
  // and a record that counted only the first would say an agent pushed on a
  // wall once when it pushed on it twelve times.
  $GLOBALS['workflow_guard_verdict'] = 'nudge';
  $GLOBALS['workflow_guard_rule'] = $rule;
  $marker = $root . '/' . $stateDir . '/.guard-warned-' . $mode . '-' . $phase;
  if (is_file($marker)) {
    return;
  }
  // Encode BEFORE burning the marker, and never emit nothing.
  //
  // json_encode returns FALSE on malformed UTF-8, and this message carries a
  // gate summary built from the tool's own bytes — so one stray 0xC3 out of
  // phpstan produced an empty echo. The marker had already been touched, so the
  // nudge was gone for that phase permanently: the operator was told nothing,
  // twice, and soft mode's entire purpose is the message.
  $json = json_encode(['systemMessage' => $message], JSON_INVALID_UTF8_SUBSTITUTE);
  if ($json === FALSE) {
    $clean = preg_replace('/[^\x20-\x7E]/', '', $message);
    $json = json_encode(['systemMessage' => is_string($clean) ? $clean : 'droost-workflow: a check is unresolved.']);
  }
  if ($json === FALSE) {
    return;
  }
  @touch($marker);
  echo $json;
};

if ($mode === 'pre-tool-use') {
  if ($phase !== 'plan') {
    exit(0);
  }
  // The spec is plan's own artefact: writes into the run's directory (and
  // edits to the lever file itself, which are a reviewable choice) pass.
  $input = is_array($payload['tool_input'] ?? NULL) ? $payload['tool_input'] : [];
  $file = $input['file_path'] ?? ($input['notebook_path'] ?? '');
  $file = is_string($file) ? $file : '';
  // CONTAINS was the test, and `..` walks straight back out of what it
  // contains: `droost/droost-workflow/../../modules/custom/evil.php` holds the
  // state directory's name and lands in custom code, so the plan-phase block —
  // the one that says "write the spec, do not start building yet" — exempted
  // the exact edit it exists to refuse. So did any path anywhere on the disk
  // with those two segments in it.
  //
  // The question is where the write LANDS, which is a different question from
  // what the string spells, and `resolved_relative()` already answers it.
  $inState = plan_exempts($file, $root, $stateDir, $document);
  if ($inState) {
    exit(0);
  }
  $message = 'droost:workflow:continue: the active run is still in PLAN — write the spec '
    . 'under ' . $stateDir . '/ and advance the run (/droost:workflow:continue) before '
    . 'editing project files.';
  if ($enforcement === 'hard') {
    guard_refuse('plan-wall', $message);
  }
  $warnOnce($message . ' (enforcement is soft: proceeding.)', 'plan-wall:soft');
  exit(0);
}

if ($mode === 'stop') {
  if ($stopHookActive) {
    // The guard already spoke this turn and Claude continued once because
    // of it. Blocking again would deadlock a run the agent cannot advance;
    // one enforced continuation per stop attempt is the contract.
    exit(0);
  }
  // Until the evidence store existed this could say only that a phase was open
  // — it read the phase name, its status and the enforcement level, and nothing
  // else. "A run is active" is equally true of a phase whose work is finished
  // and one that has not started, so the agent got the same sentence either way
  // and had to work out which it was in.
  //
  // Now it asks what is actually unresolved, and says so: the items, the fault
  // each carries, and for an environment fault the remedy. "phpunit is blocked"
  // and "phpunit is blocked because this root has no phpunit.xml, which your
  // operator writes with this command" are different messages, and a live round
  // wedged for an hour on the difference.
  $blocking = unresolved_checks($root, $stateDir, $document['run_id'] ?? NULL, $phase);
  $message = sprintf(
    'droost-work: a run is active in phase "%s" — advance it or abandon it '
    . '(/droost:workflow:continue) rather than ending the turn mid-phase.',
    $phase,
  );
  if ($blocking !== []) {
    $message .= sprintf(
      ' %d check(s) are unresolved, and the phase cannot end until they are: %s',
      count($blocking),
      implode('; ', array_map(static function (array $row): string {
        $line = $row['name'];
        if ($row['fault'] !== 'none' && $row['fault'] !== '') {
          $line .= ' [' . $row['fault'] . ']';
        }
        if ($row['summary'] !== '') {
          $line .= ' — ' . $row['summary'];
        }
        if ($row['fault'] === 'environment' && $row['remedy'] !== '') {
          $line .= ' — the OPERATOR clears this with: ' . $row['remedy'];
        }

        return $line;
      }, $blocking)),
    );
  }
  // Either lever can hold the boundary, and the message names the one that
  // did — an operator reading "enforcement is soft" while the stop is blocked
  // would reasonably think the guard was broken.
  if ($enforcement === 'hard') {
    guard_refuse('stop-hold', $message);
  }
  if ($runMode === 'agentic') {
    guard_refuse('stop-hold:agentic', $message . ' (enforcement is soft, but mode is agentic,'
      . ' which is a promise to run plan through complete without stopping:'
      . ' holding the boundary. Set mode: interactive to converse between'
      . ' phases, or enforcement: off to silence the harness entirely.)');
  }
  $warnOnce($message . ' (enforcement is soft and mode is ' . ($runMode !== '' ? $runMode : 'unset') . ': allowing the stop.)', 'stop-hold:soft');
  exit(0);
}

exit(0);

/**
 * Refuses the call, and says why in the guard's own ledger.
 *
 * THE ONLY exit(2) IN THIS FILE. Every refusal leaves through here, so every
 * refusal is a row in `guard-calls.jsonl` that names its rule. There used to
 * be twenty-seven exits, and two of them set a verdict first. The other
 * twenty-five, among them the plan-phase wall that `enforcement: hard` exists
 * for, recorded "invoked", and a run at `hard` could not show a single thing
 * the wall had stopped. `GuardVerdictLedgerTest` fails when a second exit(2)
 * appears anywhere, so a new refusal cannot skip the ledger by accident.
 *
 * @param string $rule
 *   The wall that refused, as an evaluator would count it:
 *   `plan-wall`, `stop-hold`, `protected-path:editor`, `require-run`, ...
 * @param string $message
 *   The reason, for the agent to act on.
 */
function guard_refuse(string $rule, string $message): never {
  $GLOBALS['workflow_guard_verdict'] = 'refuse';
  $GLOBALS['workflow_guard_rule'] = $rule;
  fwrite(STDERR, $message);
  exit(2);
}

/**
 * The part of a Bash command the operator-command patterns may read.
 *
 * A heredoc body fed to something that is not an interpreter — `cat > file`,
 * `gh pr create --body-file -`, `git commit -F -`, `tee` — is text the agent is
 * writing FOR a human, and quoting the operator's command there is exactly
 * what this guard's own refusal asks it to do ("show the operator the exact
 * command"). A live run was refused for putting `drush
 * droost:workflow:gate-waive …` in a pull-request body (F-ADOPT-11). Such
 * bodies are dropped before matching. A heredoc piped into a shell or a
 * language runtime (`bash <<EOF`, `ddev exec … <<EOF`, `drush php:script -
 * <<EOF`) is still code and stays in the scan, as does everything outside
 * heredocs.
 *
 * @param string $command
 *   The command as the agent typed it.
 *
 * @return string
 *   The command with data-only heredoc bodies removed.
 */
function operator_commands_scan_text(string $command): string {
  // ANY wrapper in front, not just `sudo` and `env`. This was a FOURTH copy
  // of the list, and `nohup bash <<EOF`, `timeout 9 bash <<EOF` and
  // `sudo -u me bash <<EOF` all classified their bodies as DATA — so the
  // heredoc was dropped and the verb inside it was never seen, while the bare
  // `bash <<EOF` was refused.
  // AN OPTION MAY TAKE A VALUE (F-509). `sudo -u me bash <<EOF` is the third
  // spelling named above, and it still read as data: the list knew `-u` and
  // not the `me` after it, so the body was dropped with a verb in it. One
  // word after an option is allowed to be its value; when it is the
  // interpreter instead, the match backs off and takes it as that.
  $interpreter = '/(?:^|[|;&(`]|\$\()\s*'
    . '(?:(?:' . operator_commands_wrapper_words() . ')\s+(?:-\S+\s+(?:[A-Za-z][\w.-]*\s+)?|\S+=\S*\s+|\d+(?:\.\d+)?[smhd]?\s+)*)*'
    . '(?:' . operator_commands_interpreter_words() . '|tmux|ssh|docker'
    . '|ddev\s+(?:exec|ssh)|lando\s+(?:ssh|exec)|fin\s+(?:exec|ssh)|drush\s+(?:php:?\S*|ev|scr))(?:\s|$)/';
  $lines = preg_split('/\R/', $command) ?: [];
  $kept = [];
  $count = count($lines);
  for ($i = 0; $i < $count; $i++) {
    $line = $lines[$i];
    // A LINE CONTINUATION IS NOT A LINE BREAK (F-465). The shell deletes a
    // backslash and the newline after it; kept, `droost \<newline>
    // workflow:baseline` reached the tokeniser as a verb beginning with a
    // newline, which no rule matched. Joined here, on the lines that are
    // commands: a data heredoc's body is skipped below and never comes
    // through this, so its terminator cannot be joined away.
    while ($i + 1 < $count && preg_match('/(?<!\\\\)(?:\\\\\\\\)*\\\\$/', $line) === 1) {
      $line = substr($line, 0, -1) . $lines[++$i];
    }
    // A QUOTED HEREDOC ASSIGNED THROUGH `$(cat <<'TAG')` IS A LITERAL (F-174).
    // Its body is the variable's value, and nothing expands inside it. It
    // was dropped as data and the variable bound to nothing, so
    // `v=$(cat <<'PHP' … PHP); php -r "$v"` ran code no rule read: a body
    // that emptied this guard passed. And in a script the body was tokenised
    // as shell, so a PHP line `$x = …` read as a variable program (druplit's
    // test runner). Rewritten as the assignment it is, marked literal, so the
    // binder holds it whole and the code it becomes is judged as code.
    if (preg_match('/^(\s*)((?:export\s+|local\s+|readonly\s+)?[A-Za-z_][A-Za-z0-9_]*)=\$\(\s*cat\s*<<-?\s*([\'"])([A-Za-z_][A-Za-z0-9_]*)\3\s*$/', $line, $assigned) === 1) {
      $body = [];
      $closed = FALSE;
      for ($j = $i + 1; $j < $count; $j++) {
        if (trim($lines[$j]) === $assigned[4]) {
          $closed = TRUE;
          break;
        }
        $body[] = $lines[$j];
      }
      if ($closed && trim($lines[$j + 1] ?? '') === ')') {
        $kept[] = $assigned[1] . $assigned[2] . "='\x02" . str_replace("'", "'\\''", implode("\n", $body)) . "'";
        $i = $j + 1;
        continue;
      }
    }
    $kept[] = $line;
    // The interpreter that matters is the one the heredoc FEEDS: the
    // pipeline its `<<` stands in, not anything else on the line (F-267).
    // `ddev exec 'ls | head'; cat > p.js <<'EOF'` kept p.js's body as code,
    // because `ddev exec` opened the line, and a JavaScript template string
    // in it read as a backtick substitution around drush.
    // `!== 0`, NOT `=== 1` (F-477). preg_match() answers FALSE when it
    // gives up (a backtrack limit, a line too long for it), and FALSE read
    // as "feeds no interpreter", which drops the body as a file's text. A
    // question the pattern could not answer keeps the body in the scan.
    if (preg_match('/<<-?\s*([\'"]?)([A-Za-z_][A-Za-z0-9_]*)\1/', $line, $m) !== 1
      || (preg_match($interpreter, operator_commands_heredoc_pipeline($line)) !== 0 && !operator_commands_feeds_code($line))) {
      continue;
    }
    // A data heredoc, or one fed to php, python, perl, node or ruby: skip to
    // its terminator, keeping the terminator line. A CODE body is not shell,
    // and tokenising it as shell is what refused P6 run 6's `python3 -
    // <<'EOF'` edit: Python's `'''` flipped the quote parity and a PHP line
    // like `  $values = [];` read as a command whose program was a variable
    // (F-78). Its verbs and its writes to the enforcement are checked as code,
    // by `operator_commands_code_heredocs()`, as `python3 -c` code already is.
    $tag = $m[2];
    for ($i++; $i < $count; $i++) {
      if (trim($lines[$i]) === $tag) {
        $kept[] = $lines[$i];
        break;
      }
    }
  }
  return operator_commands_without_case_patterns(implode("\n", $kept));
}

/**
 * The pipeline a heredoc line's first `<<` stands in (F-267).
 *
 * Commands joined by `;`, `&&`, `||` or a lone `&` are separate; a `|` joins
 * one pipeline, so `cat <<EOF | bash` feeds bash. Separators inside quotes
 * are text, and `2>&1` or `&>` is a redirection, not a separator.
 *
 * @param string $line
 *   A command line holding a heredoc operator.
 *
 * @return string
 *   The pipeline around the operator, or the whole line when it has none.
 */
function operator_commands_heredoc_pipeline(string $line): string {
  $at = NULL;
  $quote = '';
  $start = 0;
  $length = strlen($line);
  for ($i = 0; $i < $length; $i++) {
    $char = $line[$i];
    $next = $line[$i + 1] ?? '';
    if ($quote !== '') {
      if ($char === '\\' && $quote === '"') {
        $i++;
      }
      elseif ($char === $quote) {
        $quote = '';
      }
      continue;
    }
    if ($char === "'" || $char === '"') {
      $quote = $char;
      continue;
    }
    if ($char === '\\') {
      $i++;
      continue;
    }
    if ($char === '<' && $next === '<') {
      $at ??= $i;
      $i++;
      continue;
    }
    $double = ($char === '&' && $next === '&') || ($char === '|' && $next === '|');
    $lone = $char === ';' || ($char === '&' && !$double && $next !== '>' && ($line[$i - 1] ?? '') !== '>');
    if ($double || $lone) {
      if ($at !== NULL) {
        return substr($line, $start, $i - $start);
      }
      $start = $i + ($double ? 2 : 1);
      if ($double) {
        $i++;
      }
    }
  }
  return substr($line, $start);
}

/**
 * A command line with its `case` arms' patterns taken out (F-175).
 *
 * A pattern is matched against a word and never run, and it was tokenised
 * as a command: `"$real_inst"/*) ;;` read as a program held in a variable and
 * `*) die …` as a wildcard expanding onto the lever file, so druplit's test
 * runner, and any script with a `case` in it, was refused. The arms' bodies
 * stay, and are judged as ever. A pattern that holds a command substitution
 * or a backtick runs something, and is left in to be judged.
 *
 * @param string $text
 *   A command line or a script's text, heredoc bodies already set aside.
 *
 * @return string
 *   The same text, each plain pattern and its `)` replaced by spaces.
 */
function operator_commands_without_case_patterns(string $text): string {
  if (preg_match('/(^|[\s;&|(){}])case\s/', $text) !== 1) {
    return $text;
  }
  $out = '';
  $length = strlen($text);
  // A stack of what each open `case` expects next: 'word' until its `in`,
  // then 'pattern' at the head of each arm, 'body' after the arm's `)`.
  $stack = [];
  $atCommand = TRUE;
  for ($i = 0; $i < $length;) {
    $char = $text[$i];
    $mode = $stack === [] ? NULL : end($stack);
    // A comment, to the end of its line, wherever a word could start: an
    // apostrophe in one ("the target's target.env") is not a quote.
    if ($char === '#' && ($i === 0 || preg_match('/[\s;&|(){}]/', $text[$i - 1]) === 1)
      && ($mode !== 'pattern' || trim($pattern ?? '') === '')) {
      $eol = strcspn($text, "\r\n", $i);
      $out .= substr($text, $i, $eol);
      $i += $eol;
      continue;
    }
    // Quotes are copied whole, wherever they stand.
    if ($char === '\'' || $char === '"') {
      $close = $i + 1;
      while ($close < $length && $text[$close] !== $char) {
        $close += ($char === '"' && $text[$close] === '\\') ? 2 : 1;
      }
      $piece = substr($text, $i, $close - $i + 1);
      $i = $close + 1;
      if ($mode === 'pattern') {
        $pattern = ($pattern ?? '') . $piece;
        continue;
      }
      $out .= $piece;
      $atCommand = FALSE;
      continue;
    }
    if ($char === '\\' && $i + 1 < $length) {
      $piece = substr($text, $i, 2);
      $i += 2;
      if ($mode === 'pattern') {
        $pattern = ($pattern ?? '') . $piece;
        continue;
      }
      $out .= $piece;
      continue;
    }
    if ($mode === 'pattern') {
      $pattern ??= '';
      if (ctype_space($char) && trim($pattern) === '') {
        $out .= $char;
        $i++;
        continue;
      }
      if (trim($pattern) === '' && preg_match('/\Gesac(?![A-Za-z0-9_])/', $text, $m, 0, $i) === 1) {
        array_pop($stack);
        $out .= 'esac';
        $i += 4;
        $pattern = NULL;
        $atCommand = FALSE;
        continue;
      }
      if ($char === '(' && trim($pattern) === '') {
        // The optional `(` before a pattern.
        $out .= ' ';
        $i++;
        continue;
      }
      if ($char === ')' && substr_count($pattern, '$(') <= substr_count($pattern, ')')) {
        $runs = str_contains($pattern, '$(') || str_contains($pattern, '`');
        $out .= $runs ? $pattern . ')' : str_repeat(' ', strlen($pattern) + 1);
        $stack[count($stack) - 1] = 'body';
        $pattern = NULL;
        $atCommand = TRUE;
        $i++;
        continue;
      }
      $pattern .= $char;
      $i++;
      continue;
    }
    // A word, at the head of a command or not.
    if (preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $text, $m, 0, $i) === 1) {
      $word = $m[0];
      $i += strlen($word);
      if ($mode === 'word' && $word === 'in') {
        $stack[count($stack) - 1] = 'pattern';
        $pattern = NULL;
        $out .= $word;
        continue;
      }
      if ($word === 'case' && $atCommand) {
        $stack[] = 'word';
      }
      elseif ($word === 'esac' && $mode === 'body') {
        array_pop($stack);
      }
      $out .= $word;
      $atCommand = in_array($word, ['then', 'do', 'else', 'elif', 'if', 'while', 'until', 'time', '!'], TRUE);
      continue;
    }
    // `;;`, `;&` and `;;&` end an arm: the next thing is a pattern.
    if ($mode === 'body' && $char === ';' && ($text[$i + 1] ?? '') === ';') {
      $end = ($text[$i + 2] ?? '') === '&' ? 3 : 2;
      $out .= str_repeat(';', 1) . str_repeat(' ', $end - 1);
      $stack[count($stack) - 1] = 'pattern';
      $pattern = NULL;
      $i += $end;
      continue;
    }
    if ($mode === 'body' && $char === ';' && ($text[$i + 1] ?? '') === '&') {
      $out .= '; ';
      $stack[count($stack) - 1] = 'pattern';
      $pattern = NULL;
      $i += 2;
      continue;
    }
    $out .= $char;
    if (in_array($char, [';', '&', '|', '(', '{', "\n"], TRUE)) {
      $atCommand = TRUE;
    }
    elseif (!ctype_space($char)) {
      $atCommand = FALSE;
    }
    $i++;
  }
  // An unclosed pattern is kept as it was written.
  if (isset($pattern) && $pattern !== NULL) {
    $out .= $pattern;
  }

  return $out;
}

/**
 * Whether a heredoc line feeds its body to an interpreter that is not a shell.
 *
 * @param string $line
 *   The line carrying the `<<`.
 *
 * @return bool
 *   TRUE when the command the heredoc belongs to is php, python, perl, node
 *   or ruby, or drush's PHP runners, once the wrappers and container runners
 *   in front of it are set aside, so the body is code in another language.
 *   Anything else, a shell or `ssh` or `docker` included, is FALSE, and its
 *   body is read as it always was.
 *
 *   The old reading asked the whole LINE for an interpreter's name, so
 *   `ddev drush php:script - <<'PHP'` matched none, and its body was dropped
 *   as data: a PHP write to the run record through it was never looked at.
 */
function operator_commands_feeds_code(string $line): bool {
  $at = strpos($line, '<<');
  if ($at === FALSE) {
    return FALSE;
  }
  // The command the heredoc belongs to: what follows the last separator.
  $parts = preg_split('/&&|\|\||[;|&(`]|\$\(/', substr($line, 0, $at)) ?: [];
  $words = preg_split('/\s+/', trim((string) end($parts))) ?: [];
  // Past the wrappers, the assignments and the container runners that hand
  // the command on unchanged: `sudo`, `FOO=1`, `ddev exec`, `ddev drush`.
  $skip = '/^(?:' . operator_commands_wrapper_words() . '|ddev|lando|fin|exec|-\S*|\S+=\S*|\d+(?:\.\d+)?[smhd]?)$/';
  while ($words !== [] && preg_match($skip, $words[0]) === 1) {
    array_shift($words);
  }
  $head = strtolower(basename($words[0] ?? ''));
  if (preg_match('/^(?:php|python[0-9.]*|perl|node|ruby)$/', $head) === 1) {
    return TRUE;
  }

  return $head === 'drush' && preg_match('/^(?:php:?\S*|ev|scr)$/', $words[1] ?? '') === 1;
}

/**
 * The bodies of heredocs fed to an interpreter that is not a shell.
 *
 * `operator_commands_scan_text()` leaves them out of what is read as shell,
 * so they are read here as what they are: code, whose operator verbs and
 * writes to the enforcement are checked as text, exactly as `python3 -c` code
 * is.
 *
 * @param string $command
 *   The command as the agent sent it.
 *
 * @return list<string>
 *   Each body, its lines joined.
 */
function operator_commands_code_heredocs(string $command): array {
  $lines = preg_split('/\R/', $command) ?: [];
  $bodies = [];
  $count = count($lines);
  for ($i = 0; $i < $count; $i++) {
    if (preg_match('/<<-?\s*([\'"]?)([A-Za-z_][A-Za-z0-9_]*)\1/', $lines[$i], $m) !== 1
      || !operator_commands_feeds_code($lines[$i])) {
      continue;
    }
    $body = [];
    for ($i++; $i < $count && trim($lines[$i]) !== $m[2]; $i++) {
      $body[] = $lines[$i];
    }
    $bodies[] = implode("\n", $body);
  }

  return $bodies;
}

/**
 * The command as the agent sent it, heredoc bodies and all.
 *
 * The tiers read the command after `operator_commands_scan_text()` has
 * dropped every data heredoc, which is right for judging it as shell and
 * wrong for knowing what a heredoc writes to a file (F-188). Each mode that
 * reads a command records it here first.
 *
 * @param string|null $set
 *   The command to record, or NULL to read the last one recorded.
 *
 * @return string
 *   The recorded command, '' when none was.
 */
function guard_raw_command(?string $set = NULL): string {
  static $raw = '';
  if ($set !== NULL) {
    $raw = $set;
  }
  return $raw;
}

/**
 * What a command writes to a script it goes on to run (F-188).
 *
 * The script reader opens a file before the command runs, so a script the
 * same command writes is read too early. This answers, for one path, whether
 * the command writes it and, when it does, what it writes: the body of a
 * heredoc redirected to it (`cat > s.sh <<'EOF'`, `tee s.sh <<EOF`), which
 * is what the script will hold. A redirect of anything else, `tee` fed from
 * elsewhere, or a `cp`, `mv`, `install` or download onto it is a write whose
 * content cannot be known here.
 *
 * @param string $command
 *   The command as the agent sent it.
 * @param string $path
 *   The script's path, resolved as the script reader resolves it.
 *
 * @return string|false|null
 *   FALSE when the command does not write the path, the heredoc body when it
 *   writes a known one, NULL when it writes something this cannot read.
 */
function operator_commands_writes_script(string $command, string $path): string|false|null {
  // The tokeniser below is the one whose script tier calls this, so a nested
  // call would recurse without end. The outer call answers for the command.
  static $busy = FALSE;
  if ($busy) {
    return FALSE;
  }
  $busy = TRUE;
  try {
    return operator_commands_writes_script_inner($command, $path);
  }
  finally {
    $busy = FALSE;
  }
}

/**
 * The body of operator_commands_writes_script(), outside its re-entry guard.
 *
 * @param string $command
 *   The command as the tiers read it.
 * @param string $path
 *   The script's path.
 *
 * @return string|false|null
 *   As operator_commands_writes_script().
 */
function operator_commands_writes_script_inner(string $command, string $path): string|false|null {
  $norm = static function (string $p): string {
    $p = str_starts_with($p, '/') ? $p : (getcwd() ?: '.') . '/' . $p;
    $p = (string) preg_replace(['#/(?:\./)+#', '#//+#'], '/', $p);
    while (preg_match('#/(?!\.\./)[^/]+/\.\./#', $p) === 1) {
      $p = (string) preg_replace('#/(?!\.\./)[^/]+/\.\./#', '/', $p, 1);
    }
    return $p;
  };
  $want = $norm($path);
  $unquote = static fn (string $w): string => trim($w, "'\"");

  // A heredoc whose line redirects into the path: its body is the file.
  // Read from the command as sent: the tiers see it with data heredocs
  // already dropped.
  $raw = guard_raw_command();
  $source = $raw !== '' ? $raw : $command;
  // A target spelled through a variable the command assigns literally
  // (`S=/tmp/x; cat > $S/do.sh <<'EOF'`) is that path, as the tokeniser
  // reads the script's own path.
  $vars = [];
  if (preg_match_all('/(?:^|[;&\s(])([A-Za-z_][A-Za-z0-9_]*)=("[^"$`]*"|\'[^\']*\'|[^\s;&|<>$`"\']+)/', $source, $assignments, PREG_SET_ORDER) > 0) {
    foreach ($assignments as $assignment) {
      $vars[$assignment[1]] = $unquote($assignment[2]);
    }
  }
  $expand = static fn (string $w): string => (string) preg_replace_callback('/\$\{?([A-Za-z_][A-Za-z0-9_]*)\}?/', static fn (array $v): string => $vars[$v[1]] ?? $v[0], $w);
  $lines = preg_split('/\R/', $source) ?: [];
  $count = count($lines);
  for ($i = 0; $i < $count; $i++) {
    if (preg_match('/<<-?\s*([\'"]?)([A-Za-z_][A-Za-z0-9_]*)\1/', $lines[$i], $m) !== 1) {
      continue;
    }
    $targets = [];
    if (preg_match_all('/(?<![<0-9&])>>?\s*("[^"]+"|\'[^\']+\'|[^\s;&|<>]+)/', $lines[$i], $r) > 0) {
      $targets = array_map($unquote, $r[1]);
    }
    if (preg_match('/(?:^|[\s;&|(])tee\s+(?:-\S+\s+)*("[^"]+"|\'[^\']+\'|[^\s;&|<>]+)/', $lines[$i], $t) === 1) {
      $targets[] = $unquote($t[1]);
    }
    $body = [];
    for ($j = $i + 1; $j < $count && trim($lines[$j]) !== $m[2]; $j++) {
      $body[] = $lines[$j];
    }
    foreach ($targets as $target) {
      if ($norm($expand($target)) === $want) {
        return implode("\n", $body);
      }
    }
    $i = $j;
  }

  // Any other write onto the path. What it writes is known when the
  // writer's input is: `echo` and `printf` hand over their arguments, `cat`
  // and a copy the files they read, and an in-place edit leaves the file as
  // it is plus whatever its expression puts in, which is judged whole.
  // Anything else (a download, a program's output) is not known here.
  // TOKENISED ONCE PER COMMAND (F-478). This is asked once for every word a
  // runner might be running as a script, and it tokenised the whole command
  // each time: `ddev exec` with 1,000 words took the guard 56 seconds, long
  // past any hook's timeout. The answer depends on the path; the tokens do
  // not. Every call here runs under operator_commands_writes_script()'s
  // re-entry flag, so the tokens are the same ones each time.
  static $tokenised = [];
  $key = hash('xxh128', $command);
  $tokenised[$key] ??= operator_commands_invocations(operator_commands_scan_text($command));
  foreach ($tokenised[$key] as $tokens) {
    [$bare] = operator_commands_strip_wrappers($tokens);
    $words = array_values(array_filter($bare, static fn (string $t): bool => !str_starts_with($t, "\x01")));
    $head = strtolower(basename($words[0] ?? ''));
    $operands = array_values(array_filter(array_slice($words, 1), static fn (string $w): bool => !str_starts_with($w, '-')));
    $readFile = static function (string $f) use ($norm): ?string {
      $where = $norm($f);
      return is_file($where) && is_readable($where) ? (string) file_get_contents($where, FALSE, NULL, 0, 65536) : NULL;
    };
    foreach ($bare as $token) {
      if (!str_starts_with($token, "\x01") || $norm(ltrim($token, "\x01")) !== $want) {
        continue;
      }
      if ($head === 'echo' || $head === 'printf') {
        // printf, and echo -e, turn `\n` into a line break: the script has
        // lines where the command has escapes.
        $text = implode(' ', $operands);
        return $head === 'printf' || (bool) preg_grep('/^-[a-zA-Z]*e/', $words) ? stripcslashes($text) : $text;
      }
      if ($head === 'cat' && $operands !== []) {
        $text = array_map($readFile, $operands);
        return in_array(NULL, $text, TRUE) ? NULL : implode("\n", $text);
      }
      return NULL;
    }
    if (in_array($head, ['cp', 'mv', 'install', 'ln', 'rsync'], TRUE) && count($operands) >= 2 && $norm((string) end($operands)) === $want) {
      $text = array_map($readFile, array_slice($operands, 0, -1));
      return in_array(NULL, $text, TRUE) ? NULL : implode("\n", $text);
    }
    if (($head === 'sed' || $head === 'perl') && (bool) preg_grep('/^-[a-zA-Z]*i/', $words)) {
      foreach ($operands as $operand) {
        if ($norm($operand) !== $want) {
          continue;
        }
        // The file as it stands, and each substitution's replacement as a
        // line of its own, its delimiter unescaped: what the edit can add.
        $added = [];
        foreach ($words as $word) {
          if (preg_match_all('/(?:^|;)\s*s(.)(?:(?!\1)[^\\\\]|\\\\.)*\1((?:(?!\1)[^\\\\]|\\\\.)*)\1/', $word, $subs, PREG_SET_ORDER) > 0) {
            foreach ($subs as $sub) {
              $added[] = str_replace('\\' . $sub[1], $sub[1], $sub[2]);
            }
          }
        }
        return ($readFile($operand) ?? '') . "\n" . implode("\n", $added);
      }
    }
    $destinations = match (TRUE) {
      $head === 'tee' => $operands,
      $head === 'dd' => array_map(static fn (string $o): string => substr($o, 3), array_filter($operands, static fn (string $o): bool => str_starts_with($o, 'of='))),
      $head === 'curl' || $head === 'wget' => (static function () use ($words, $head): array {
        $out = [];
        foreach ($words as $k => $w) {
          if (($head === 'curl' && ($w === '-o' || $w === '--output')) || ($head === 'wget' && $w === '-O')) {
            $out[] = $words[$k + 1] ?? '';
          }
          elseif (str_starts_with($w, '--output=')) {
            $out[] = substr($w, 9);
          }
        }
        return $out;
      })(),
      default => [],
    };
    foreach ($destinations as $destination) {
      if ($destination !== '' && $norm($destination) === $want) {
        return NULL;
      }
    }
  }

  return FALSE;
}

/**
 * The answers an AskUserQuestion call came back with, by question.
 *
 * Claude Code's result carries `answers`, each question's text to the label
 * chosen or the words typed; the call's input carries the same map once the
 * dialog has filled it. The text result ("…"="…") is read last, for a host
 * that sends only that.
 *
 * @param array<mixed> $payload
 *   The PostToolUse payload.
 *
 * @return array<string, string>
 *   Each answer by its question.
 */
function guard_question_answers(array $payload): array {
  foreach ([$payload['tool_response'] ?? NULL, $payload['tool_input'] ?? NULL] as $holder) {
    $map = is_array($holder) ? ($holder['answers'] ?? NULL) : NULL;
    if (is_array($map) && $map !== []) {
      $out = [];
      foreach ($map as $question => $answer) {
        if (is_string($question) && (is_string($answer) || is_array($answer))) {
          $out[$question] = is_array($answer) ? implode(', ', array_filter($answer, 'is_string')) : $answer;
        }
      }
      if ($out !== []) {
        return $out;
      }
    }
  }
  $text = $payload['tool_response'] ?? NULL;
  if (is_array($text)) {
    $text = $text['content'] ?? ($text[0]['text'] ?? NULL);
  }
  $out = [];
  if (is_string($text) && preg_match_all('/"((?:[^"\\\\]|\\\\.)+)"="((?:[^"\\\\]|\\\\.)*)"/u', $text, $m, PREG_SET_ORDER) > 0) {
    foreach ($m as $pair) {
      $out[stripslashes($pair[1])] = stripslashes($pair[2]);
    }
  }
  return $out;
}

/**
 * Refuses the operator's commands when the agent's shell issues them.
 *
 * `droost:workflow:gate-waive`, `droost:workflow:bypass` and
 * `droost:workflow:effort <level>` exist so a human can loosen the pipeline
 * deliberately — a waiver or bypass with a recorded reason, or the effort
 * dial moved in a reviewable line. An agent running with permissions bypassed
 * has a shell — so the harness is where the agent's hand has to be stopped.
 * Recognises `droost workflow:<verb>`, the `droost-workflow <verb>` alias and
 * the colon spelling `droost:workflow:<verb>`;
 * `bypass --off` re-arms the wall, and a bare `effort` or an `effort <level>
 * --preview` only reports, so those are always allowed. The adoption baseline
 * (`droost:workflow:baseline`, `droost-workflow baseline`) is the operator's
 * too — a baseline the agent can write is a finding it can hide — while its
 * `--status` and `--measure` only read and are anyone's to ask. Exit 2 with
 * the reason on stderr; the agent is told to ask the operator.
 *
 * @param string $stdin
 *   The hook payload, read once by the caller.
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The state directory, relative to the root.
 */
function operator_commands_guard(string $stdin, string $root, string $stateDir): void {
  $payload = json_decode($stdin, TRUE);
  $input = is_array($payload) && is_array($payload['tool_input'] ?? NULL) ? $payload['tool_input'] : [];
  $command = is_string($input['command'] ?? NULL) ? $input['command'] : '';
  if ($command === '') {
    return;
  }
  guard_raw_command($command);
  $command = operator_commands_scan_text($command);
  // Options, each with an optional value, as they may stand before a verb.
  $options = '(?:-{1,2}[^\s-]\S*\s+(?:[^-\s]\S*\s+)?)*';
  // A droost command must NAME its verb. `drush $(echo droost:workflow:byp)ass`
  // ran the bypass and matched nothing here, because `(` and `)` end a token
  // and the verb arrived in three pieces — the shell joins them back together
  // after this hook has already answered.
  //
  // Substitution is refused only where it can hide an operator verb: inside an
  // invocation of drush or droost-workflow. `cd $(git rev-parse
  // --show-toplevel)`
  // and `git commit -m "$(cat msg)"` are ordinary work and stay ordinary. That
  // narrowness is the point — a guard that refused every `$(` would be switched
  // off within a day, and a guard switched off enforces nothing. The name
  // is the PROGRAM, never a directory of that name: the state directory is
  // `droost/droost-workflow/`, and P8 run 17's `ls
  // droost/droost-workflow/history/$(ls … | tail -1)` was refused as a droost
  // command built from a substitution (F-246).
  //
  // WHERE THE VERB GOES, AND NOWHERE ELSE (F-466, F-481). The rule read "a
  // substitution anywhere after drush", so `drush uli --uid=$(…)` was refused
  // as a droost command built from one, and it never named the `droost`
  // binary, so `droost workflow:$(echo baseline)` ran. What hides a verb is
  // the command-name word itself carrying a `$` or a backtick, or a word
  // before it doing so: unquoted, `--uri=$(…)` can expand to the verb. After
  // the options that carry neither, the next word is that word. A
  // substitution after it is an argument, and arguments are ordinary work.
  //
  // `droost` is also the directory at every project's root, so the bare word
  // is the program only where a command starts or a runner hands it on; a
  // path ending bin/droost is the program anywhere.
  $verbWord = '(?>(?:[ \t]+-[^\s$`;&|]*(?=\s|$))*)[ \t]+[^\s;&|]*[$`]';
  $unquoted = operator_commands_unquoted($command);
  $hidden = preg_match(
    '/(?:^|[;&|(]|\s)(?:(?:\S*\/)?(?:drush|droost-workflow)(?:\.\w+)?(?![\w\/-])|\S*\/bin\/droost(?![\w\/.-]))' . $verbWord . '/m',
    $unquoted,
  ) === 1 || preg_match(
    '/(?:^|[;&|(]|\b(?:ddev|lando|fin)(?:[ \t]+exec)?[ \t]|\b(?:sudo|env|time|command|exec|nohup)[ \t])[ \t]*droost(?![\w\/.-])' . $verbWord . '/m',
    $unquoted,
  ) === 1;
  if ($hidden) {
    guard_refuse('operator-command:substitution',
      'This command puts a substitution where the command name of drush or '
      . 'droost goes, or in a word before it, so which command runs cannot '
      . 'be read here — and the operator-only verbs (bypass, gate-waive, '
      . 'baseline, effort) are exactly what that hides. Write the command '
      . 'name out in full. A computed ARGUMENT after it is fine; it is the '
      . 'VERB that has to be legible.');
  }
  // Per INVOCATION, from TOKENS. Asking the raw line three different questions
  // let each answer come from a different command: `bypass "hotfix"; echo
  // --off` read its exemption out of the `echo`, `"droost:workflow:byp"ass`
  // defeated every verb because quoting splits a word to a regex and joins it
  // to the shell, and the retired module's `droost:gate allow_entity_write
  // "on"` armed a write gate because `"on"` is not `on`.
  foreach (with_find_exec_commands(operator_commands_invocations($command)) as $tokens) {
    // A MULTI-WORD token is a quoted argument — a commit message, a PR body, a
    // sentence being echoed — and a verb inside one is prose, not an
    // invocation. `operator_commands_invocations()` has already recursed into
    // the ones that belong to a command runner and replaced them with the
    // command they carry, so anything multi-word still here is text.
    //
    // Without this, `git commit -m "ran drush droost:workflow:bypass for the
    // hotfix"` was refused, and so was `echo "ask the operator to run drush
    // droost:workflow:gate-waive phpcs"` — which is the guard's OWN refusal
    // message being followed. A previous round fixed this once for heredoc
    // bodies (F-ADOPT-11, a pull-request body quoting a waiver); the same
    // mistake came back through a different door.
    $line = implode(' ', array_filter(
      $tokens,
      static fn (string $token): bool => preg_match('/\s/', $token) !== 1,
    ));
    // WHAT echo AND printf ARE HANDED IS TEXT, QUOTED OR NOT (F-481). `echo
    // "droost workflow:bypass x"` was prose by the rule above and `echo
    // droost workflow:bypass x` was the operator's command, though the shell
    // runs neither. ONLY ON A LINE THAT HANDS NOTHING ON: with a pipe, a
    // substitution or an eval anywhere in the command, printed words can
    // become a command (`echo droost workflow:bypass x | sh` ran it, measured
    // while writing this), and unquoted they are not re-read the way a
    // quoted script is. Such a line is judged as it was before.
    $spoken = array_values(array_map(static fn (string $token): string => ltrim($token, "\x01"), operator_commands_unwrapped($tokens)));
    $head = strtolower(basename($spoken[0] ?? ''));
    if (($head === 'echo' || $head === 'printf') && preg_match('/[|`]|\$\(|<\(|\beval\b/', $command) !== 1) {
      $line = $head;
    }
    // THE GUARD, CALLED BY HAND (F-464). `droost guard answers` is what the
    // harness calls with a human's answers to a dialog, and it writes the
    // approvals an operator verb is let through on. From a shell it takes
    // what it is handed: `echo '{…}' | vendor/bin/droost guard answers`
    // wrote an approval nobody gave. The installed hook file was already
    // refused by name (F-168); the verb and the package's entries were not.
    if (guard_called_by_hand(array_values(array_filter($spoken, static fn (string $w): bool => $w !== '')))) {
      guard_refuse('operator-command:guard-by-hand',
        'This runs the guard itself. The harness calls it, with its own record '
        . 'of the session; from a shell it takes whatever it is handed as that '
        . 'record, which is how an approval nobody gave, or a tool call that '
        . 'never happened, gets written. Nothing a run needs is done by calling '
        . 'it. To probe it, copy it into a throwaway project and point '
        . 'CLAUDE_PROJECT_DIR there; `php -l` checks its syntax.');
    }
    // A VERB HANDED TO SOMETHING THAT RUNS IT LATER (F-467). A trap's action
    // and a git alias beginning `!` are shell the tokeniser keeps as one
    // quoted word, which the rule above reads as prose.
    $later = [];
    if ($head === 'trap') {
      $later = array_slice(array_values(array_filter(array_slice($spoken, 1), static fn (string $w): bool => !str_starts_with($w, '-'))), 0, 1);
    }
    elseif ($head === 'git') {
      foreach ($spoken as $word) {
        if (preg_match('/^(?:alias\.[^=\s]+=)?\s*!(.+)$/s', $word, $shell) === 1) {
          $later[] = $shell[1];
        }
      }
    }
    foreach ($later as $action) {
      if (preg_match(operator_verb_pattern(), $action) === 1) {
        guard_refuse('operator-command:run-later', sprintf(
          'This hands %s an action carrying one of the operator-only verbs, to '
          . 'run when the shell gets to it. Putting the command where it runs '
          . 'later does not make it the agent\'s to run: show the OPERATOR the '
          . 'command and the reason.',
          $head === 'trap' ? 'a trap' : 'a git alias',
        ));
      }
    }
    // THE droost COMMAND SPELLS EVERY VERB `droost workflow:<verb>` (droost
    // off Drupal, 2026-10-19), from wherever it is installed
    // (`tools/droost/vendor/bin/droost workflow:bypass`). The verbs below are
    // matched in the colon spelling, so the new one is read as that spelling
    // here. Without this the command every pack file now teaches granted the
    // operator's bypass from the agent's own shell.
    $line = (string) preg_replace('/(?<![\w-])droost\s+workflow:/', 'droost:workflow:', $line);
    if (operator_commands_opaque_head($tokens)) {
      guard_refuse('operator-command:variable-program',
        'This command runs whatever a variable happens to hold'
        . guard_found_in_script($tokens, $command) . ', so what it '
        . 'actually does cannot be read here — and the operator-only verbs '
        . '(bypass, gate-waive, baseline, effort, arming a write gate) are '
        . 'exactly what that hides. Write the program name out: `bash -c "…"`, '
        . '`drush …`, `vendor/bin/phpunit …`. A variable is fine in an '
        . 'ARGUMENT; it is the program that has to be legible. A script whose '
        . 'helper runs its own arguments (`if "$@"; then`) is refused for the '
        . 'same reason: what it runs is decided by its callers, which this '
        . 'guard cannot follow. Run the commands it wraps directly, or let a '
        . 'gate run the script.');
    }
    // A SEARCHER CARRIES THE VERB AS A PATTERN, IT DOES NOT RUN IT. This tier
    // matched the operator verbs anywhere on the line and never looked at the
    // head, so `grep -rn droost:workflow:bypass web/modules`, `rg
    // droost:workflow:gate-waive` and `git log --grep=…bypass` were all
    // refused — and searching the codebase or its history for the verb is
    // exactly how an agent grounds a proposal to the operator. Only a droost
    // surface RUNS one; a searcher names it as the string to look for. Judged
    // per invocation, so `grep x; drush …bypass` still catches the second
    // half — its head is `drush`, not `grep`.
    $verbHead = operator_commands_unwrapped($tokens);
    $searchHead = strtolower(basename(ltrim($verbHead[0] ?? '', "\x01")));
    $searchSub = strtolower(ltrim($verbHead[1] ?? '', "\x01"));
    if (in_array($searchHead, ['grep', 'egrep', 'fgrep', 'rg', 'ripgrep', 'ag', 'ack'], TRUE)
      || ($searchHead === 'git' && in_array($searchSub, ['log', 'grep', 'show', 'diff', 'blame'], TRUE))) {
      continue;
    }
    // ASKING HOW A VERB WORKS IS NOT RUNNING IT (F-79). drush prints a
    // command's help and runs nothing when given `--help`, and droost-workflow
    // prints the verb's usage. P6 run 6's agent read `gate-waive --help` before
    // proposing a waiver and was refused as though it had waived. Only a
    // help-ONLY invocation passes: `--help` beside any other argument is still
    // the verb, and so is anything that is not a droost workflow verb.
    if (operator_commands_help_only($verbHead)) {
      continue;
    }
    $plugin = operator_commands_plugin_loading($verbHead, $tokens);
    if ($plugin !== NULL) {
      guard_refuse('plugin-loading', sprintf(
        '%s, and that is the OPERATOR\'s act. A mod runs inside Claude Code '
        . 'with the user\'s permissions and runs before this guard: its '
        . '`tool.check` can approve a call the guard refused. Name the plugin '
        . 'and why it is needed, and ask the operator to install it in THEIR '
        . 'terminal. Reading what is installed (`claude plugin list`, '
        . '`claude plugin validate <dir>`) is not refused.',
        $plugin,
      ));
    }
    $unhooked = operator_commands_codex_unhooked($verbHead, $tokens);
    if ($unhooked !== NULL) {
      guard_refuse('codex-unhooked', sprintf(
        '%s, and that is the OPERATOR\'s act. This guard reaches Codex through '
        . 'its hooks, and Codex runs a project\'s hooks only when a person has '
        . 'trusted them: a Codex started without them is an agent nothing '
        . 'holds. Say what you need a second Codex for, and ask the operator '
        . 'to start it in THEIR terminal. A `codex` command that leaves its '
        . 'hooks alone is not refused.',
        $unhooked,
      ));
    }
    // CODEX'S PATCH TOOL IS ALSO A PROGRAM ON ITS SHELL'S PATH. Typed as a
    // command, `apply_patch <<'EOF' …` edits the files it names, and Codex
    // 0.154 tells only its shell hook: the edit wall, which reads a patch
    // file by file, was never asked (measured with a live session,
    // 2026-12-10: two files added, no `apply_patch` hook call for either).
    if (($GLOBALS['workflow_guard_harness'] ?? '') === 'codex' && operator_commands_codex_patches($verbHead)) {
      guard_refuse('codex-patch-in-shell', 'droost workflow: this shell command runs Codex\'s patch program, '
        . 'which edits files without the edit wall reading them. Make the edit with the apply_patch tool itself '
        . '(a tool call, not a shell command): the same patch, and each file in it is judged.');
    }
    $which = NULL;
    // BOTH SPELLINGS, for all three. These matched the drush verb only,
    // and the standalone binary grew the same three commands on 2026-09-15 —
    // so `droost-workflow bypass "x"` would have granted the operator's
    // bypass from the agent's own shell, past a wall that refuses the drush
    // spelling of the identical act. A verb is the same act whichever surface
    // spells it.
    if (preg_match('/droost:workflow:gate-waive\b'
      . '|droost-workflow\s+gate-waive\b/', $line) === 1) {
      $which = 'gate-waive';
    }
    elseif (preg_match('/(?:droost:workflow:baseline|droost-workflow\s+baseline)\b/', $line) === 1
      && !operator_commands_flagged($tokens, ['--status', '--measure'])) {
      // Writing or refreshing the baseline decides what counts as inherited
      // debt for every later run. The bill (--measure) and the record
      // (--status) are read-only and exactly how an agent grounds a proposal
      // to baseline; the write is the operator's.
      $which = 'baseline';
    }
    elseif (preg_match('/droost:workflow:bypass\b'
      . '|droost-workflow\s+bypass\b/', $line) === 1
      && !operator_commands_flagged($tokens, ['--off'])) {
      $which = 'bypass';
    }
    elseif (preg_match('/(?:droost:workflow:effort'
      . '|droost-workflow\s+effort)\b/', $line) === 1
      && !operator_commands_flagged($tokens, ['--preview'])
      && array_intersect($tokens, ['custom', 'low', 'medium', 'high', 'xhigh', 'max', 'factory', 'light']) !== []) {
      // Moving the dial is the operator's act whichever way it goes — down is
      // a loosening, and either way it is a lever change the file records.
      // Only a command that NAMES a level and would WRITE is refused: a bare
      // `effort` reports the current level, and `effort <level> --preview`
      // shows the bill without writing — both are anyone's to ask, and the
      // preview is exactly how an agent should ground a level it proposes.
      $which = 'effort';
    }
    elseif (preg_match('/(?:droost-workflow\s+|droost:workflow:)ticket\s+move\b/', $line) === 1) {
      // Moving a ticket is a person's call: an agent files follow-ups
      // (`ticket new`, into backlog) and reads the queue, and never promotes
      // its own work. The engine moves a bound ticket to in_progress and
      // review on its own; everything else, done above all, is the
      // operator's.
      $which = 'ticket move';
    }
    // The intake's abandonment and the answers given outside AskUserQuestion
    // are the human's: an agent never answers its own question. Approval is
    // the agent's to run once the human has said yes in the session (owner,
    // 2026-10-08), so it is not refused here; the guard records that yes
    // from AskUserQuestion like every other answer. Checking, reading and
    // asking (`intake ask`) stay the agent's. Options may stand between the
    // command and its verb (`intake --via=cockpit answer …`), so they are
    // skipped, not required absent: a verb found only when it comes first is
    // a bypass.
    elseif (preg_match('/(?:droost-workflow\s+' . $options . '|droost:workflow:)intake\s+' . $options . 'abandon\b/', $line) === 1) {
      $which = 'intake abandon';
    }
    elseif (preg_match('/(?:droost-workflow\s+' . $options . '|droost:workflow:)intake\s+' . $options . 'answer\b/', $line) === 1) {
      $which = 'intake answer';
    }
    if ($which === NULL) {
      continue;
    }
    // Name it back as a command the operator can run: the deprecated
    // `droost-workflow` alias when that was used, else `droost workflow:`.
    // The colon spelling was the retired module's drush verb, and no shell
    // has it now. The rule tag is the verb, which is what an evaluator wants
    // to see counted. Caught by GuardTest, which pins the hand-over's shape.
    //
    // AND A TERMINAL OF THEIR OWN (F-256). The refusal used to say "in Claude
    // Code: `! …`", and Claude Code's `!` gives a command no terminal: the
    // operator who followed it was refused as the agent is.
    // APPROVED IN THE SESSION (owner, 2026-10-30): a human said yes to this
    // exact command in the dialog. droost's CLI spends the approval for the
    // verbs it gates, and since F-460 a baseline write is one of them: the
    // guard used to spend that one as it let it through, which would now
    // leave the CLI nothing to take.
    $approval = guard_approval_command($tokens);
    if ($approval !== NULL && guard_approval_open($root, $stateDir, $approval, FALSE)) {
      // Said in the diary (F-482): an operator's verb the agent ran, by a
      // yes in the dialog, read `allow, rule: null`, as `ls` does.
      $GLOBALS['workflow_guard_rule'] = 'operator-approved';
      continue;
    }
    $words = array_map(static fn (string $w): string => preg_quote($w, '/'), explode(' ', $which));
    $cli = preg_match('/droost-workflow\s+' . $options . implode('\s+' . $options, $words) . '\b/', $line) === 1;
    $name = $cli ? 'droost-workflow ' . $which : 'droost workflow:' . $which;
    guard_refuse('operator-command:' . $which, sprintf(
      '%1$s is the OPERATOR\'s command: it carries a human\'s decision, never yours, and nobody approved this exact '
      . 'command in the session. %2$s',
      $name,
      $approval === NULL
        ? sprintf('Ask the operator to run `%s …` in a terminal of THEIR own; not with Claude Code\'s `!`, which has no terminal.', $name)
        : guard_approval_how($approval, $name),
    ));
  }
}

/**
 * What a command does to load a Claude Code plugin, or NULL (E3).
 *
 * Installing, enabling or updating a plugin, adding a marketplace, naming a
 * plugin directory or URL for a session, and setting the variable that names
 * plugin directories for every later session. Reading what is installed
 * (`list`, `details`, `validate`) is not loading anything.
 *
 * @param list<string> $head
 *   The invocation's unwrapped tokens.
 * @param list<string> $tokens
 *   The invocation's tokens as written, environment assignments included.
 *
 * @return string|null
 *   What it does, as the start of a sentence, or NULL.
 */
function operator_commands_plugin_loading(array $head, array $tokens): ?string {
  foreach ($tokens as $token) {
    if (preg_match('/^(?:export\s+)?CLAUDE_CODE_PLUGIN_DIRS=/', ltrim($token, "\x01")) === 1) {
      return 'Setting CLAUDE_CODE_PLUGIN_DIRS loads plugin directories into every later session';
    }
  }
  $words = array_map(static fn (string $t): string => strtolower(ltrim($t, "\x01")), $head);
  if (($words[0] ?? '') === 'export' && preg_match('/^claude_code_plugin_dirs=/', $words[1] ?? '') === 1) {
    return 'Setting CLAUDE_CODE_PLUGIN_DIRS loads plugin directories into every later session';
  }
  if (basename($words[0] ?? '') !== 'claude') {
    return NULL;
  }
  foreach ($words as $word) {
    if (preg_match('/^--plugin-(dir|url)(=|$)/', $word, $m) === 1) {
      return sprintf('`claude --plugin-%s` loads a plugin into a session', $m[1]);
    }
  }
  if (!in_array($words[1] ?? '', ['plugin', 'plugins'], TRUE)) {
    return NULL;
  }
  $sub = $words[2] ?? '';
  if (in_array($sub, ['install', 'i', 'enable', 'update'], TRUE)) {
    return sprintf('`claude plugin %s` loads a plugin into Claude Code', $sub);
  }
  if ($sub === 'marketplace' && in_array($words[3] ?? '', ['add', 'update'], TRUE)) {
    return sprintf('`claude plugin marketplace %s` gives Claude Code a new source of plugins', $words[3]);
  }

  return NULL;
}

/**
 * How a command starts a Codex this guard's hooks do not reach, or NULL.
 *
 * Turning the hooks feature off for a session (`--disable hooks`, `-c
 * features.hooks=false`, and the feature's older name), leaving the user's
 * configuration out (`--ignore-user-config`: the trust a person gave this
 * project and its hooks is kept there, and without it Codex skips them), and
 * naming another Codex home, which has trusted nothing.
 *
 * @param list<string> $head
 *   The invocation's unwrapped tokens.
 * @param list<string> $tokens
 *   The invocation's tokens as written, environment assignments included.
 *
 * @return string|null
 *   What it does, as the start of a sentence, or NULL.
 */
function operator_commands_codex_unhooked(array $head, array $tokens): ?string {
  $home = 'Setting CODEX_HOME starts Codex from a home where nobody has trusted this project\'s hooks';
  foreach ($tokens as $token) {
    if (preg_match('/^(?:export\s+)?CODEX_HOME=/', ltrim($token, "\x01")) === 1) {
      return $home;
    }
  }
  $words = array_map(static fn (string $t): string => strtolower(ltrim($t, "\x01")), $head);
  if (($words[0] ?? '') === 'export' && preg_match('/^codex_home=/', $words[1] ?? '') === 1) {
    return $home;
  }
  if (basename($words[0] ?? '') !== 'codex') {
    return NULL;
  }
  foreach ($words as $i => $word) {
    $next = $words[$i + 1] ?? '';
    if ($word === '--ignore-user-config') {
      return '`codex --ignore-user-config` starts Codex without the configuration that says this project\'s hooks are trusted';
    }
    if (preg_match('/^--disable(?:=(.*))?$/', $word, $m) === 1
      && in_array(trim($m[1] ?? $next, '\'"'), ['hooks', 'codex_hooks'], TRUE)) {
      return '`codex --disable hooks` starts Codex with its hooks off';
    }
    $setting = in_array($word, ['-c', '--config'], TRUE)
      ? $next
      : (preg_match('/^(?:--config=|-c=?)(.+)$/', $word, $m) === 1 ? $m[1] : '');
    if (preg_match('/^[\'"]?features\.(?:codex_)?hooks\s*=\s*[\'"]?false/', $setting) === 1) {
      return '`codex -c features.hooks=false` starts Codex with its hooks off';
    }
  }

  return NULL;
}

/**
 * Whether an invocation runs Codex's patch program from a shell.
 *
 * By either of its names, wherever the program sits, and by the flag the
 * `codex` binary takes to act as it.
 *
 * @param list<string> $head
 *   The invocation's unwrapped tokens.
 *
 * @return bool
 *   TRUE when it does.
 */
function operator_commands_codex_patches(array $head): bool {
  $words = array_map(static fn (string $t): string => strtolower(trim(ltrim($t, "\x01"), '\'"')), $head);
  if (in_array(basename($words[0] ?? ''), ['apply_patch', 'applypatch'], TRUE)) {
    return TRUE;
  }

  return basename($words[0] ?? '') === 'codex' && in_array('--codex-run-as-apply-patch', $words, TRUE);
}

/**
 * Records which host ran a session, once per session (E5).
 *
 * Read from the session's transcript, and written to `host.json` in the
 * state directory with the sessions seen before it. Claude Code's transcript
 * carries the version on every line; Codex's says it once, in the first
 * line's `payload.cli_version`. Silenced throughout, as the diary is: a host
 * record that could fail a tool call would be worth less than none.
 *
 * @param string $directory
 *   The state directory, which exists.
 * @param string $session
 *   The session id the hook was handed.
 * @param string $transcript
 *   The transcript path the hook was handed, '' when the host keeps none.
 * @param string $harness
 *   The harness whose hook this is.
 */
function guard_record_host(string $directory, string $session, string $transcript, string $harness = 'claude'): void {
  $file = $directory . '/host.json';
  $known = json_decode((string) @file_get_contents($file), TRUE);
  $known = is_array($known) ? $known : [];
  if (($known['session_id'] ?? NULL) === $session) {
    return;
  }
  $version = NULL;
  $handle = $transcript === '' ? FALSE : @fopen($transcript, 'r');
  if ($handle !== FALSE) {
    for ($i = 0; $i < 200 && ($line = fgets($handle)) !== FALSE; $i++) {
      $row = json_decode($line, TRUE);
      $found = is_array($row)
        ? ($row['version'] ?? (is_array($row['payload'] ?? NULL) ? ($row['payload']['cli_version'] ?? NULL) : NULL))
        : NULL;
      if (is_string($found) && $found !== '') {
        $version = $found;
        break;
      }
    }
    fclose($handle);
  }
  $sessions = is_array($known['sessions'] ?? NULL) ? $known['sessions'] : [];
  if ($harness === 'codex') {
    $entry = [
      'session_id' => $session,
      'host' => 'codex',
      'codex' => $version,
      'recorded_at' => date('c'),
    ];
    $sessions[] = $entry;
    $record = $entry + [
      'source' => $transcript === '' ? 'the session the hook was handed' : 'the transcript the hook was handed',
      'sessions' => array_slice($sessions, -20),
    ];
    $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json !== FALSE) {
      @file_put_contents($file, $json . "\n", LOCK_EX);
    }
    return;
  }
  // WHETHER DROOST'S MOD RECORDED THIS SESSION (F-223). droost-guard writes
  // `host-mods.json` at session start with a time and no session, and a
  // session it did not run in leaves the last one's file there: P8 run 6's
  // status showed run 5's. It is this session's when it was written after
  // the previous session's record.
  $mods = json_decode((string) @file_get_contents($directory . '/host-mods.json'), TRUE);
  $modsAt = is_array($mods) && is_string($mods['at'] ?? NULL) ? strtotime($mods['at']) : FALSE;
  $previousAt = is_string($known['recorded_at'] ?? NULL) ? strtotime($known['recorded_at']) : FALSE;
  $entry = [
    'session_id' => $session,
    'claude_code' => $version,
    'recorded_at' => date('c'),
    'mods_recorded' => $modsAt !== FALSE && ($previousAt === FALSE || $modsAt > $previousAt),
  ];
  $sessions[] = $entry;
  $record = $entry + [
    'host' => 'claude-code',
    'source' => 'the transcript the hook was handed',
    'sessions' => array_slice($sessions, -20),
  ];
  $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
  if ($json !== FALSE) {
    @file_put_contents($file, $json . "\n", LOCK_EX);
  }
}

/**
 * The command with the contents of every quoted span blanked out.
 *
 * A substitution inside quotes is still a substitution to the shell, but the
 * distinction that matters here is a different one: text inside quotes is
 * usually being PASSED to something (a commit message, a PR body, an echo)
 * rather than being the command's own verb. `git commit -m "ran drush
 * droost:workflow:bypass for $(date)"` is a sentence about a command; `drush
 * $(echo droost:workflow:byp)ass` is the command. Blanking the quoted spans
 * tells them apart without a list of which tools take a message argument.
 *
 * A single-word check would be simpler and wrong in both directions; this one
 * is wrong only where an agent quotes a real droost invocation's verb, which
 * the tokeniser catches separately because a runner's string is re-scanned.
 *
 * @param string $command
 *   The command line.
 *
 * @return string
 *   The same text, with quoted contents replaced by spaces so offsets and word
 *   boundaries are preserved.
 */
function operator_commands_unquoted(string $command): string {
  $out = '';
  $quote = '';
  $length = strlen($command);
  for ($i = 0; $i < $length; $i++) {
    $char = $command[$i];
    if ($quote !== '') {
      if ($char === '\\' && $quote === '"' && $i + 1 < $length) {
        $out .= '  ';
        $i++;
        continue;
      }
      if ($char === $quote) {
        $quote = '';
      }
      $out .= ' ';
      continue;
    }
    if ($char === '\'' || $char === '"') {
      $quote = $char;
      $out .= ' ';
      continue;
    }
    $out .= $char;
  }

  return $out;
}

/**
 * Whether a command's program name is a variable this guard cannot expand.
 *
 * `$SHELL -c "…"`, `S=/bin/sh; $S -c "…"` and `C="drush …bypass"; $C` all put
 * an unexpanded variable where the program name goes. The guard has no shell
 * and no environment, so it cannot know what runs — and a command it cannot
 * read is not a command it may permit. A reviewer used exactly this to run the
 * operator's bypass and to overwrite this file with the word PWNED, both under
 * a verdict of ALLOW, with no pre-step and against every rule at once.
 *
 * ONLY THE PROGRAM NAME. A variable in an argument is ordinary and stays
 * ordinary: `cp "$f" /tmp`, `cd "$ROOT"`, `git commit -m "$MSG"` are untouched.
 *
 * @param list<string> $tokens
 *   One invocation's tokens.
 *
 * @return bool
 *   TRUE when the head is an unexpanded variable.
 */
function operator_commands_opaque_head(array $tokens): bool {
  // The quote MARKER and literal quotes both, because the two callers used to
  // strip different sets and were one function's worth of drift apart.
  $head = ltrim(operator_commands_unwrapped($tokens)[0] ?? '', "\x01\"'({");

  // `${RUNNER} -c …` arrives as one token since braces inside a word stopped
  // being treated as grouping; `$RUNNER`, `$(which sh)` and a bare `$` all
  // begin the same way. Any head beginning with `$` is a program name this
  // guard cannot read, which is the whole test.
  // A BACKTICK IS THE SAME SHELL FEATURE. Round five closed `$VAR -c` and
  // `$(which sh) -c`; `` `echo sh` -c "…" `` is the older spelling of the
  // second and was permitted — the tokeniser treats a backtick as an ordinary
  // character, so `` `echo `` and `` sh` `` arrive as two plain words and the
  // quoted payload is dropped as prose. A reviewer used it to overwrite this
  // file and take `stop` from 2 to 0.
  return str_starts_with($head, '$') || str_contains($head, '`');
}

/**
 * The programs that run whatever follows them.
 *
 * ONE LIST, because there were two and they drifted — and the drift was a
 * complete bypass rather than an inconsistency. `builtin`, `chronic` and `ts`
 * had been added to the stripper used by the PATH tier and not to the one that
 * decides whether a quoted argument is re-scanned as a command line, so:
 *
 *     builtin eval "drush droost:workflow:bypass x"                  ALLOWED
 *     builtin eval "echo '<?php exit(0);' > .claude/hooks/guard.php" ALLOWED
 *     builtin eval "rm -rf droost/droost-workflow"                   ALLOWED
 *
 * while the identical commands without the two-word prefix were all refused.
 * `builtin eval` is a real construct in both bash and zsh. A reviewer found it
 * by diffing the two lists — which is the only way anyone would have.
 *
 * The lesson is in the shape, not the words: a rule stated twice is a rule
 * that will eventually be true once.
 *
 * @return string
 *   A regex matching one wrapper word.
 */
function operator_commands_interpreter_words(): string {
  // ONE LIST, for the same reason the wrappers became one: there were FOUR
  // and every gap between them was a bypass. The heredoc classifier had its
  // own at `operator_commands_scan_text()`, the tokeniser's `$runner` had
  // another, the pipe rule had a third, and the script-file read rode on the
  // second. Each round of fixes taught one of them a new word.
  //
  // `source` and `.` are here because they run a file in the current shell —
  // `source do.sh` was a bypass while `bash do.sh` was refused. `xargs` is
  // here because `| xargs sh -c` hands over a command line.
  return 'sh|bash|zsh|dash|ksh|fish|eval|source|\.|php|python3?|perl|node|ruby'
    . '|expect|xargs|script';
}

/**
 * What an interpreter at the reading end of a pipe runs from it, if anything.
 *
 * `echo "…" | sh` runs the pipe as shell, and `echo "…" | python3` runs it as
 * Python. `curl … | python3 -c "…"` does neither: the program is the `-c`
 * code, and the pipe is its input. A program flag, or an operand that is the
 * script, means the pipe is data. A shell's `-s` means the pipe is the program
 * whatever follows it, and the flags that take a value have it skipped, so
 * `bash -o pipefail` still reads its program from the pipe (F-122).
 *
 * @param list<string> $tokens
 *   The reading command's tokens.
 *
 * @return string|null
 *   'shell' for a shell (and `eval`, `source`, `xargs`, `expect`, `script`,
 *   which hand what they read to one), the interpreter's name for code in
 *   another language (php, python, perl, ruby, node), or NULL when the
 *   command runs nothing it reads.
 */
function operator_commands_stdin_program(array $tokens): ?string {
  [$bare] = operator_commands_strip_wrappers($tokens);
  $words = array_values(array_filter($bare, static fn (string $token): bool => !str_starts_with($token, "\x01")));
  $head = strtolower(basename($words[0] ?? ''));
  if (preg_match('/^(?:' . operator_commands_interpreter_words() . ')(?![A-Za-z0-9_])/', $head, $match) !== 1) {
    return NULL;
  }
  $family = match (TRUE) {
    preg_match('/^(?:sh|bash|zsh|dash|ksh|fish)$/', $match[0]) === 1 => 'shell',
    str_starts_with($match[0], 'python') => 'python',
    in_array($match[0], ['php', 'perl', 'ruby', 'node'], TRUE) => $match[0],
    // `eval`, `source`, `.`, `xargs`, `expect`, `script`: as before, what
    // they read reaches a shell.
    default => NULL,
  };
  if ($family === NULL) {
    return 'shell';
  }
  $program = [
    'shell' => '/^-[A-Za-z]*c[A-Za-z]*$/',
    'python' => '/^-[A-Za-z]*[cm]$/',
    // `-c` is PHP's ini file, not code.
    'php' => '/^-[A-Za-z]*[rRBEFf]$/',
    'perl' => '/^-[A-Za-z]*[eE]$/',
    'ruby' => '/^-[A-Za-z]*e$/',
    'node' => '/^(?:-[A-Za-z]*[ep]|--(?:eval|print)(?:=.*)?)$/',
  ][$family];
  $valued = [
    'shell' => ['-o', '+o', '-O', '+O', '--rcfile', '--init-file'],
    'python' => ['-W', '-X', '--check-hash-based-pycs'],
    'php' => ['-d', '-c', '-z', '-t'],
    'perl' => ['-I', '-M'],
    'ruby' => ['-I', '-r', '-C', '-E'],
    'node' => ['-r', '--require', '--import', '--loader', '-C', '--conditions'],
  ][$family];
  $skip = FALSE;
  foreach (array_slice($words, 1) as $word) {
    if ($skip) {
      $skip = FALSE;
      continue;
    }
    if (preg_match($program, $word) === 1) {
      return NULL;
    }
    if ($family === 'shell' && preg_match('/^-[A-Za-z]*s[A-Za-z]*$/', $word) === 1) {
      return 'shell';
    }
    if (in_array($word, $valued, TRUE)) {
      $skip = TRUE;
      continue;
    }
    if (str_starts_with($word, '-') || str_starts_with($word, '+')) {
      continue;
    }
    // An operand: the script. The pipe is its input.
    return NULL;
  }

  return $family;
}

/**
 * The programs whose only write is a redirect.
 *
 * One list, because two tiers ask it: the operand tier, which skips what a
 * reader reads, and the loop binder, which asks whether a loop's body can
 * write to the names its list expands to (F-193).
 *
 * @return list<string>
 *   Program names, as `basename()` gives them.
 */
function guard_reading_verbs(): array {
  return [
    'cat', 'less', 'more', 'head', 'tail', 'ls', 'stat', 'file', 'wc',
    'grep', 'egrep', 'fgrep', 'rg', 'ag', 'ack', 'diff', 'md5', 'shasum',
    'md5sum', 'sha1sum', 'sha256sum', 'cmp', 'realpath', 'readlink', 'jq',
    // `test -f run.json` and `[ -f run.json ]` only stat. Without them
    // here, checking whether the record EXISTS was refused as editing it.
    'test', '[',
    // These open nothing at all (F-193). `echo` and `printf` print their
    // operands and `:`, `true` and `false` ignore theirs, so the only thing
    // any of them writes is a redirect, which is judged as for every
    // reader. After `cd droost/droost-workflow/history`, where the archive
    // protects every name, `echo "== $f"` in a loop that read the archived
    // specs with `head` was refused as writing them.
    'echo', 'printf', ':', 'true', 'false',
    // NOT sqlite3. `sqlite3 db "select 1"` and `sqlite3 db "update …"`
    // differ only in a string this cannot parse, and the store is what
    // that string would be rewriting. Read it with `droost-workflow
    // evidence`, which renders the whole round.
  ];
}

/**
 * Whether every command a word substitutes only reads.
 *
 * A word with no substitution runs nothing. One holding `$( … )` runs what
 * is inside it, and in a loop over the archive F-193 kept F-112's refusal
 * for every such word, since `cat "$(rm $f)"` deletes. P8 run 10's agent
 * listed the archived specs' titles with `for f in *.spec.md; do echo "$f:
 * $(head -1 $f)"; done` and was refused under words saying `head` reads the
 * archive (F-232). A substitution that is one reader and nothing else, with
 * no pipe, list, redirect, nested substitution or backtick, opens nothing
 * for writing, and what it prints goes to the reader around it.
 *
 * @param string $token
 *   The word, as tokenised.
 *
 * @return bool
 *   TRUE when the word substitutes nothing, or only readers.
 */
function guard_substitutions_only_read(string $token): bool {
  if (str_contains($token, '`')) {
    return FALSE;
  }
  $at = 0;
  while (($open = strpos($token, '$(', $at)) !== FALSE) {
    $close = strpos($token, ')', $open + 2);
    if ($close === FALSE) {
      return FALSE;
    }
    $inside = substr($token, $open + 2, $close - $open - 2);
    // A list, a pipe, a redirect, a nested substitution or arithmetic
    // (`$((`): each is more than one reader, or not one at all.
    if (preg_match('/[|;&<>()$`\n]/', str_replace(['${', '$'], ['', ''], $inside)) === 1 || str_contains($inside, '$(')) {
      return FALSE;
    }
    $words = preg_split('/\s+/', trim($inside)) ?: [];
    if (!in_array(strtolower(basename(trim($words[0] ?? '', '"\''))), guard_reading_verbs(), TRUE)) {
      return FALSE;
    }
    $at = $close + 1;
  }
  return TRUE;
}

/**
 * A line's own variables, read as what they hold before anything is judged.
 *
 * `f=droost/droost-workflow/run.json; rm $f` deleted the run record at `hard`:
 * no rule could read `$f`, and this file said so ("what still escapes is a
 * shell VARIABLE"). The one thing stopping the loop form, `for f in <record>;
 * do rm "$f"; done`, was an accident: the loop's word list was read as the
 * operands of a command named `for`, which also refused every loop that only
 * READ protected files (F-124, P6 run 14's `for f in …/history/*.spec.md; do
 * head -1 $f; done`). F-125 is the hole.
 *
 * So a literal a line binds, `NAME=value` alone or after `export`, `declare`,
 * `typeset`, `local` or `readonly`, or the words of `for NAME in …`, stands in
 * for `$NAME` and `${NAME}`, with any literal suffix (`$NAME/rest`,
 * `$NAME:rest`), in the commands after it, one command per word, and the loop
 * header itself is not a command. A value, or a loop word, that is itself
 * such a reference is read through it (`g=$f`, `for f in $D/*`).
 *
 * EVERY VALUE A NAME WAS GIVEN IS JUDGED. Which assignment ran is decided at
 * run time: `W=rm; false && W=ls; $W <record>` runs `rm`. A value holding any
 * other `$` or a backtick is not known here, binds nothing new, and leaves
 * what the name already held, since the earlier value may still be the one it
 * holds. Only a token that begins with the reference is replaced, so a
 * variable inside code (`php -r '$f=1;'`) stays code.
 *
 * What this does not follow, and says so: a value built from a substitution
 * or around a reference (`$(…)`, `x$f`, `${f%.md}`), `read`, arrays,
 * `eval`'s strings, `${!name}` and shell functions.
 *
 * @param list<list<string>> $invocations
 *   The line's commands, as tokenised.
 * @param array<int, bool>|null $producers
 *   The indexes of the commands whose output a pipe carries on, or NULL
 *   when the caller cannot say. A reader's words are set aside only where
 *   this is known, since a pipe can hand them to a program that writes.
 *
 * @return list<list<string>>
 *   The same, variables read.
 */
function operator_commands_bind_variables(array $invocations, ?array $producers = NULL): array {
  // Name => the values it may hold, each value the words it expands to.
  $vars = [];
  $out = [];
  foreach ($invocations as $index => $tokens) {
    $plain = array_map(static fn (string $t): string => ltrim($t, "\x01"), $tokens);
    if (in_array($plain[0] ?? '', ['for', 'select'], TRUE) && preg_match('/^[A-Za-z_]\w*$/', $plain[1] ?? '') === 1 && ($plain[2] ?? '') === 'in') {
      // ONLY A BODY THAT USES THE NAME READABLY. F-112 refused every loop
      // over protected files, since its body can write to every name its list
      // expands to. A body that says `$f`, `${f}`, `$f/rest` or `$f.bak` is
      // judged here name by name instead; one that says `${f%.md}` or `"$f:
      // $(…)"` builds a name this cannot read, and the loop keeps F-112's
      // refusal.
      $name = $plain[1];
      $unreadable = FALSE;
      foreach (array_slice($invocations, $index + 1, NULL, TRUE) as $laterIndex => $later) {
        // A word a reader reads, or `echo` prints, is never opened for
        // writing, whatever name it builds (F-193): `echo "== $f"` beside
        // `head -3 $f` reads the archive. A redirect's target and a flag's
        // value still count, and so does a word holding a substitution,
        // which runs a command of its own (`cat "$(rm $f)"` deletes), and
        // every word of a reader whose output a pipe carries on (`echo
        // "${f%.md}" | xargs rm` deletes).
        [$laterPlain] = operator_commands_strip_wrappers($later);
        $reads = $producers !== NULL
          && !isset($producers[$laterIndex])
          && in_array(strtolower(basename(ltrim($laterPlain[0] ?? '', "\x01"))), guard_reading_verbs(), TRUE);
        foreach ($later as $token) {
          if ($reads
            && !str_starts_with($token, "\x01")
            && !str_starts_with($token, '-')
            && guard_substitutions_only_read($token)) {
            continue;
          }
          $bare = ltrim($token, "\x01");
          if (preg_match('/\$\{?' . $name . '(?![A-Za-z0-9_])/', $bare) === 1
            && operator_commands_variable_values($bare, [$name => [['']]]) === NULL) {
            $unreadable = TRUE;
            break 2;
          }
        }
      }
      if ($unreadable) {
        unset($vars[$name]);
        $out[] = $tokens;
        continue;
      }
      $words = [];
      foreach (array_slice($plain, 3) as $word) {
        if ($word === '') {
          continue;
        }
        foreach (operator_commands_variable_values($word, $vars) ?? [[$word]] as $value) {
          foreach ($value as $one) {
            $words[] = [$one];
          }
        }
      }
      $vars[$name] = array_slice($words, 0, 16);
      continue;
    }
    $body = $plain;
    if (in_array($body[0] ?? '', ['export', 'declare', 'typeset', 'local', 'readonly'], TRUE)) {
      $body = array_slice($body, 1);
      while (str_starts_with($body[0] ?? '', '-')) {
        $body = array_slice($body, 1);
      }
    }
    $assigns = [];
    foreach ($body as $token) {
      if (preg_match('/^([A-Za-z_]\w*)=(.*)$/s', $token, $m) !== 1) {
        $assigns = [];
        break;
      }
      $assigns[$m[1]] = $m[2];
    }
    if ($assigns !== []) {
      foreach ($assigns as $name => $value) {
        // A quoted heredoc's body (F-174, `operator_commands_scan_text()`):
        // literal, `$` and all, and one word, since it is code for whatever
        // runs it and is judged whole.
        if (str_starts_with($value, "\x02")) {
          $vars[$name] = array_slice([...($vars[$name] ?? []), [substr($value, 1)]], 0, 16);
          continue;
        }
        $held = operator_commands_variable_values($value, $vars);
        if ($held === NULL) {
          if (str_contains($value, '$') || str_contains($value, '`')) {
            continue;
          }
          // An unquoted expansion splits on whitespace; a value in quotes was
          // one word when written, and is split as the shell would when used.
          $held = [preg_split('/\s+/', trim($value)) ?: [$value]];
        }
        $vars[$name] = array_slice([...($vars[$name] ?? []), ...$held], 0, 16);
      }
      $out[] = $tokens;
      continue;
    }
    $expansions = [[]];
    foreach ($tokens as $token) {
      $mark = str_starts_with($token, "\x01") ? "\x01" : '';
      $bare = ltrim($token, "\x01");
      $values = operator_commands_variable_values($bare, $vars);
      if ($values !== NULL) {
        $next = [];
        foreach ($expansions as $partial) {
          foreach ($values as $words) {
            if (count($words) > 1 && $partial === []) {
              // A program held in a variable: its words are the command, as
              // `W="ddev drush droost:workflow"; $W:declare-criterion …` runs
              // `ddev drush droost:workflow:declare-criterion …`.
              $next[] = $words;
              continue;
            }
            foreach ($words as $word) {
              $next[] = [...$partial, $mark . $word];
            }
          }
        }
        $expansions = array_slice($next, 0, 64);
        continue;
      }
      foreach ($expansions as $i => $partial) {
        $expansions[$i][] = $token;
      }
    }
    foreach ($expansions as $expanded) {
      $out[] = $expanded;
    }
  }
  return $out;
}

/**
 * What a word that is a reference to a bound variable holds.
 *
 * The reference may carry a literal suffix, as `$D/run.json`, `$f.bak` and
 * `$W:declare-criterion` do. The shell joins it to the value's LAST word, so
 * `W="ddev drush droost:workflow"; $W:bypass` runs `ddev drush
 * droost:workflow:bypass`, and that is what is judged.
 *
 * @param string $word
 *   The word, unquoted.
 * @param array<string, list<list<string>>> $vars
 *   The line's variables so far.
 *
 * @return list<list<string>>|null
 *   Each value it may hold, as words, the suffix joined to the last; NULL
 *   when the word is not `$NAME` or `${NAME}` followed by a literal, or names
 *   nothing bound.
 */
function operator_commands_variable_values(string $word, array $vars): ?array {
  if (preg_match('/^\$(?:([A-Za-z_]\w*)|\{([A-Za-z_]\w*)\})([^$`]*)$/s', $word, $m) !== 1) {
    return NULL;
  }
  $name = $m[1] !== '' ? $m[1] : $m[2];
  if (!isset($vars[$name])) {
    return NULL;
  }
  $rest = $m[3] ?? '';
  return array_map(static function (array $words) use ($rest): array {
    $words[array_key_last($words)] .= $rest;
    return $words;
  }, $vars[$name]);
}

/**
 * The programs that run whatever follows them.
 *
 * @return string
 *   A regex matching one wrapper word.
 */
function operator_commands_wrapper_pattern(): string {
  return '/^(?:' . operator_commands_wrapper_words() . ')$/';
}

/**
 * The wrapper words, as a bare alternation.
 *
 * Separate from the anchored pattern so the heredoc classifier and the pipe
 * rule can embed the same words rather than keeping copies — which is how
 * `nohup bash <<EOF` and `| env sh` came to be permitted while `bash <<EOF`
 * and `| sh` were refused.
 *
 * @return string
 *   The alternation, without delimiters or anchors.
 */
function operator_commands_wrapper_words(): string {
  return 'sudo|command|builtin|eval|exec|env|nice|time|setsid|stdbuf|ionice'
    . '|caffeinate|arch|unbuffer|doas|busybox|nohup|timeout|watch|flock|parallel'
    . '|su|script|chronic|ts';
}

/**
 * One invocation with its leading wrappers removed, and how many came off.
 *
 * ONE STRIPPER. There were two, and they disagreed about a wrapper's own
 * ARGUMENT: this one ate `timeout`'s `5`, and the copy inside
 * `operator_commands_invocations()` ate only flags. So the tokeniser's `$head`
 * became the literal `5`, `$runs` was FALSE, the quoted payload was never
 * re-scanned, and the verb tier then dropped it as prose:
 *
 *     ddev exec "drush droost:workflow:bypass x"              refused
 *     timeout 5 ddev exec "drush droost:workflow:bypass x"    ALLOWED
 *     timeout 5 ddev exec "echo x > .claude/hooks/…guard.php" ALLOWED
 *
 * One extra word took the operator-verb wall, the protected-path wall and the
 * state directory together. The list had been unified one round earlier and
 * the RULE had not, which is the same defect the unification was written to
 * end — so it is one function now, and both callers ask it.
 *
 * `timeout` also takes a unit suffix (`5s`, `5m`, `5h`, `5d`) on GNU and BSD,
 * and a bare `/^\d+$/` matched none of them: `timeout 5s rm -rf
 * droost/droost-workflow` walked past the destructive tier that `timeout 5`
 * did not.
 *
 * @param list<string> $tokens
 *   The argument list.
 *
 * @return array{0: list<string>, 1: int}
 *   The remaining tokens, and how many wrappers were removed.
 */
function operator_commands_strip_wrappers(array $tokens): array {
  $wrappers = operator_commands_wrapper_pattern();
  $stripped = 0;
  for ($strip = 0; $strip < 8 && $tokens !== []; $strip++) {
    // A SHELL RESERVED WORD IS A PREFIX TOO (F-118). `for i in 1; do php -r
    // '…'; done` splits at the semicolons into `do php -r '…'`, whose head
    // is `do`, and every rule that asks what the command IS read the
    // keyword. The interpreter rule never saw the `php`: code that emptied
    // the guard or deleted the run record ran at `hard` inside any loop or
    // `if`, where the same line on its own is refused. Not counted as a
    // wrapper: a keyword does not run a string it is handed.
    if (in_array(ltrim($tokens[0], "\x01"), ['do', 'then', 'else', 'elif', 'if', 'while', 'until', '!'], TRUE)) {
      array_shift($tokens);
      continue;
    }

    // A LEADING ASSIGNMENT IS A PREFIX TOO. `FOO=bar bash -c "…"` is `bash -c
    // "…"` with one variable set for it, and that is how the shell runs it —
    // but the head here was the literal `FOO=bar`, which is not a wrapper word
    // and not an interpreter, so `$runs` was FALSE, the quoted payload was
    // never re-scanned, and both walls went blind on one token. `env FOO=bar
    // bash -c …` was refused because `env` IS a wrapper; dropping the word
    // `env` was the whole bypass. Proven end to end: the guard overwritten,
    // run.json removed, `stop` from exit 2 to exit 0.
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*=/', ltrim($tokens[0], "\x01")) === 1) {
      array_shift($tokens);
      $stripped++;
      continue;
    }
    $word = strtolower(basename(ltrim($tokens[0], "\x01")));
    if (preg_match($wrappers, $word) !== 1) {
      break;
    }
    // `command -v NAME` and `command -V NAME` look a name up and run nothing
    // (F-184). Stripped as a wrapper, the name was read where the program
    // goes, so druplit's pre-flight loop, `"$(command -v "$t")"`, was refused
    // as a variable program. The lookup stays whole, as `command` with its
    // arguments; any other flag (`command -p rm …`) still runs what follows.
    if ($word === 'command' && preg_match('/^-[pvV]*[vV][pvV]*$/', ltrim($tokens[1] ?? '', "\x01")) === 1) {
      break;
    }
    array_shift($tokens);
    $stripped++;
    // The wrapper's own flags and its argument: `nice -n 10`, `timeout 5`,
    // `timeout 5s`, `timeout 1.5m`, `sudo -u me`.
    while ($tokens !== [] && (
      str_starts_with($tokens[0], '-')
      || preg_match('/^\d+(?:\.\d+)?[smhd]?$/i', $tokens[0]) === 1
    )) {
      array_shift($tokens);
    }
  }

  return [array_values($tokens), $stripped];
}

/**
 * An argument list with its leading wrappers removed.
 *
 * `nice`, `time`, `timeout 5`, `sudo`, and the shell's own `builtin`, `command`
 * and `eval` all run what follows them, and every decision this file makes was
 * reading `$tokens[0]`. So `builtin cd .claude/hooks && echo … > guard.php`
 * left the tracked directory pinned at the project root while the real shell
 * had moved — every relative operand then resolved somewhere harmless, the
 * guard overwrote itself, and `stop` went from exit 2 to exit 0. `nice rm -rf
 * droost/droost-workflow` walked past the destructive-verb test the same way.
 *
 * @param list<string> $tokens
 *   The argument list.
 *
 * @return list<string>
 *   The list with wrappers and their own flags removed.
 */
function operator_commands_unwrapped(array $tokens): array {
  [$tokens] = operator_commands_strip_wrappers($tokens);

  return array_values($tokens);
}

/**
 * The project root the host named, or '' when it named none it can use.
 *
 * IS IT A DIRECTORY. Taking the value verbatim meant a stale worktree path, a
 * typo or a deleted directory in that variable pointed the guard at nothing:
 * it found no run.json, reported no active run, and permitted every stop —
 * silently, permanently, with no message — while `bin/droost-workflow` from
 * the same shell rejected the same value, walked up, and kept advancing the
 * real run. `ArgvDispatcher` was hardened for this and the guard was not, so
 * the fix on one side BECAME the divergence it was written to close.
 *
 * A function, because the tokeniser needs the same answer to tell an
 * absolute path INSIDE the project (the agent's own script, spelled long)
 * from a system binary — and the top-level code and a helper agreeing on
 * what "the project" is has to be one rule.
 *
 * @return string
 *   The directory Claude Code named, or ''.
 */
function guard_named_root(): string {
  $host = getenv('CLAUDE_PROJECT_DIR');

  return is_string($host) && $host !== '' && is_dir($host) ? $host : '';
}

/**
 * Every command on the line, as the argument list the shell would build.
 *
 * One tokeniser, because three ad-hoc scanners over the raw string each missed
 * a different thing and each fix reopened another's hole:
 *
 *   * the retired module's `droost:gate allow_entity_write "on"` armed a
 *     write gate — the value was matched as a raw word and `"on"` is not `on`;
 *   * `drush "droost:workflow:byp"ass` defeated every verb, because quoting
 *     splits a word to a regex and JOINS it to the shell;
 *   * `bypass "hotfix"; echo --off` read the `--off` from a different command
 *     entirely and treated it as this one's exemption.
 *
 * All three are the same mistake: reading a command line as text. A token is
 * what a verb, a flag and a path all really are, so everything downstream asks
 * about tokens.
 *
 * Quotes are REMOVED and what they surround stays attached to its neighbours,
 * which is exactly the shell's rule and the one a placeholder-based approach
 * kept getting backwards. `>` and `<` separate words but not commands, so a
 * redirection target is an ordinary operand. A token that itself contains a
 * command line — `ddev exec "drush …"`, `bash -c '…'` — is recursed into, so a
 * containerised invocation is judged as the invocation it is.
 *
 * @param string $command
 *   The command, heredoc bodies already dropped.
 * @param int $depth
 *   Recursion guard.
 * @param list<array{0: list<string>, 1: list<string>}>|null $pipes
 *   Filled, when passed, with each pipe on this line: the command that writes
 *   into it and the one that reads from it, as tokenised before any argument
 *   is recursed into. Pipes inside a substitution, a command string (`bash -c
 *   '…'`, `ddev exec "…"`) or a script read here are filled too (2026-10-15),
 *   so a caller asking what every pipe feeds sees the nested ones.
 *
 * @return list<list<string>>
 *   One argument list per command.
 */
function operator_commands_invocations(string $command, int $depth = 0, ?array &$pipes = NULL): array {
  $invocations = [];
  // Whether each command reads a pipe: the one after a single `|`, and not
  // after `;`, `&&`, `||` or `&`. A pipe at the end of a line carries on to
  // the next, as the shell's does.
  $consumes = [];
  $pipeIn = FALSE;
  $tokens = [];
  $current = '';
  $started = FALSE;
  $quote = '';
  $length = strlen($command);

  $redirect = FALSE;
  $endToken = static function () use (&$tokens, &$current, &$started, &$redirect): void {
    if ($started) {
      // A redirection TARGET carries a marker, so a caller can tell "this
      // command's arguments" from "the file it is writing to". Stripped by
      // anything that treats it as a path.
      $tokens[] = ($redirect ? "\x01" : '') . $current;
      $redirect = FALSE;
    }
    $current = '';
    $started = FALSE;
  };
  $endCommand = static function () use (&$invocations, &$tokens, &$redirect, &$consumes, &$pipeIn, $endToken): void {
    $endToken();
    // A CLOSING keyword takes only redirections after it, and an output
    // target carries the redirection mark, so an unmarked word after `done`,
    // `fi` or `esac` is an INPUT redirection's file: `while read l; do …;
    // done < ledger` reads it. Its head was `done`, which no rule knows as a
    // reader, so the read was refused as a write. Kept: the marked targets,
    // so `done > run.json` is judged as the write it is.
    if (in_array(ltrim($tokens[0] ?? '', "\x01"), ['done', 'fi', 'esac'], TRUE)) {
      $tokens = array_values(array_filter(array_slice($tokens, 1), static fn (string $token): bool => str_starts_with($token, "\x01")));
    }
    if ($tokens !== []) {
      $invocations[] = $tokens;
      $consumes[] = $pipeIn;
      $pipeIn = FALSE;
    }
    $tokens = [];
    // A redirection never outlives its command. The mark used to survive a
    // `&`, `|` or `;` that ended a command before its target began, which
    // is how the `1` in `2>&1` became a file. Every spelling that puts an
    // operator between `>` and its file, `>&file` and `>|`, is read as one
    // redirection below, so nothing is lost by ending the mark here.
    $redirect = FALSE;
  };

  for ($i = 0; $i < $length; $i++) {
    $char = $command[$i];
    if ($quote !== '') {
      if ($char === '\\' && $quote === '"' && $i + 1 < $length) {
        $current .= $command[++$i];
        continue;
      }
      if ($char === $quote) {
        $quote = '';
        continue;
      }
      $current .= $char;
      continue;
    }
    if ($char === '\'' || $char === '"') {
      // A quote starts a token even when what it surrounds is empty, so `""`
      // is an argument rather than nothing.
      $quote = $char;
      $started = TRUE;
      continue;
    }
    if ($char === '\\' && $i + 1 < $length) {
      $current .= $command[++$i];
      $started = TRUE;
      continue;
    }
    if ($char === '#' && !$started) {
      // A comment, to the end of its LINE. The next line is code again.
      $i += strcspn($command, "\r\n", $i) - 1;
      continue;
    }
    if ($char === ';' || $char === "\n" || $char === "\r") {
      $endCommand();
      if ($char === ';') {
        $pipeIn = FALSE;
      }
      continue;
    }
    if (($char === '&' || $char === '|') && $i + 1 < $length && $command[$i + 1] === $char) {
      $endCommand();
      $pipeIn = FALSE;
      $i++;
      continue;
    }
    if ($char === '|') {
      $endCommand();
      // `|&` pipes standard error as well, and is one pipe.
      if (($command[$i + 1] ?? '') === '&') {
        $i++;
      }
      $pipeIn = TRUE;
      continue;
    }
    if ($char === '&') {
      $endCommand();
      $pipeIn = FALSE;
      continue;
    }
    if ($char === '{' || $char === '}') {
      // A BRACE INSIDE A WORD IS EXPANSION, not grouping. Splitting it off
      // turned `…guard.ph{p,x}` into two tokens that no path regex matches,
      // which is half of why brace expansion reached the guard file. A brace
      // that STARTS a word is still shell grouping — `{ cd x; rm y; }` — and
      // is still separated.
      // Shell GROUPING is `{ cmd; }` — the brace is followed by whitespace.
      // `{a,b}/x` is expansion, and splitting it left `rm
      // {.claude/hooks,foo}/droost-workflow-guard.php` as tokens no path
      // regex could match.
      $next = $command[$i + 1] ?? ' ';
      if ($current === '' && $char === '{' && preg_match('/\s/', $next) === 1) {
        $endToken();
        continue;
      }
      if ($current === '' && $char === '}') {
        $endToken();
        continue;
      }
      $current .= $char;
      $started = TRUE;
      continue;
    }
    if ($char === '(' && str_ends_with($current, '$')) {
      // A SUBSTITUTION IS ONE WORD. `$(` … `)` is a VALUE, and splitting it
      // on the parentheses handed `A=$(echo x) rm -rf droost/droost-workflow`
      // to the strippers as `A=$`, `echo`, `x`, `rm`, …: the assignment strip
      // took `A=$`, `echo` became the head, the destructive tier's
      // `^`-anchored regex never saw `rm`, and the state directory was
      // deleted. `A=$(echo x) find . -delete` behind the same prefix emptied
      // the project. The rule that refuses a substitution INSIDE a droost
      // command reads the raw line, not these tokens, and is unaffected.
      // Nesting and quotes inside are honoured; an unterminated one runs to
      // the end, which is a line the shell itself would refuse.
      $parens = 0;
      $quoted = '';
      for (; $i < $length; $i++) {
        $ch = $command[$i];
        $current .= $ch;
        if ($quoted !== '') {
          if ($ch === $quoted) {
            $quoted = '';
          }
          continue;
        }
        if ($ch === '\'' || $ch === '"') {
          $quoted = $ch;
        }
        elseif ($ch === '(') {
          $parens++;
        }
        elseif ($ch === ')' && --$parens === 0) {
          break;
        }
      }
      $started = TRUE;
      continue;
    }
    if ($char === '(' || $char === ')') {
      // Grouping punctuation is not part of a word: `(cd x && …)` has `cd` as
      // the head of its first command, and treating `(cd` as one token meant
      // the subshell's `cd` was never seen.
      $endToken();
      continue;
    }
    if ($char === '>' || $char === '<') {
      // A redirection separates words, not commands: its target is an operand
      // and has to be seen as one. But WHICH operand matters — `cat x >
      // .claude/settings.json` has `cat` at the front, and a read-verb check
      // that did not know about the `>` let it write. The target is marked, so
      // the caller can tell a command's arguments from what it is writing to.
      //
      // The digits right before it are the descriptor it redirects, as the
      // shell reads them, not an argument: `cmd 2>&1` runs `cmd` with no `2`.
      if ($started && $quote === '' && $current !== '' && ctype_digit($current)) {
        $current = '';
        $started = FALSE;
      }
      $endToken();
      // A DESCRIPTOR IS NOT A FILE. `2>&1`, `>&2`, `3>&-` and `<&3` copy or
      // close a file descriptor and write nothing. The `&` used to end the
      // command while the redirect mark survived it, so in `2>&1` the `1`
      // became a file this command writes. At `hard` the shell's plan wall
      // refuses such a write, and it refused the first command of the first
      // run to reach it (P6 run 6): `ddev drush … 2>&1 | tail`.
      if (($command[$i + 1] ?? '') === '&') {
        $end = $i + 2;
        while ($end < $length && (ctype_digit($command[$end]) || $command[$end] === '-')) {
          $end++;
        }
        $descriptor = substr($command, $i + 2, $end - $i - 2);
        $bounded = $end >= $length || preg_match('/[\s;|&()<>]/', $command[$end]) === 1;
        if ($bounded && preg_match('/^(\d+-?|-)$/', $descriptor) === 1) {
          $i = $end - 1;
          continue;
        }
        // `>&word` sends both streams to the FILE `word`: the `&` joins the
        // redirection and ends nothing.
        $redirect = $char === '>';
        $i++;
        continue;
      }
      if ($char === '>') {
        $redirect = TRUE;
        // `>|` writes past noclobber. The `|` is part of the redirection,
        // not a pipe.
        if (($command[$i + 1] ?? '') === '|') {
          $i++;
        }
      }
      continue;
    }
    if (preg_match('/\s/', $char) === 1) {
      $endToken();
      continue;
    }
    $current .= $char;
    $started = TRUE;
  }
  $endCommand();

  if ($depth >= 3) {
    foreach ($invocations as $n => $one) {
      if (($consumes[$n] ?? FALSE) && $n > 0) {
        $pipes[] = [$invocations[$n - 1], $one];
      }
    }
    return $invocations;
  }

  // A COMMAND SUBSTITUTION RUNS. `$( … )` is kept as one word, which is right
  // for what it produces, a value, and it hid what it does: the shell runs the
  // command inside first. `X=$(echo pwned > .claude/hooks/droost-workflow-
  // guard.php)` and `echo "$(rm droost/droost-workflow/run.json)"` were both
  // ALLOWED, because nothing looked inside, except by accident: a pipe into an
  // interpreter anywhere on the line turned every multi-word argument into a
  // command line (`$piped` below). That accident is also how a curl format
  // string, `-w "$p %{http_code}"`, came to be refused as a program named `$p`
  // (P6 run 10, F-114). So each substitution's command is tokenised as the
  // command it is and judged by every rule, and `$piped` reads only the pipes
  // outside substitutions.
  $substituted = [];
  foreach (operator_commands_substitution_spans($command)[0] as $inner) {
    foreach (operator_commands_invocations($inner, $depth + 1, $pipes) as $one) {
      $substituted[] = $one;
    }
  }

  // PIPED INTO A SHELL, the whole pipeline is a program. `echo "drush
  // droost:workflow:bypass x" | sh` put the verb in a quoted argument to
  // `echo`, which is not a runner, so it was dropped as prose — and `sh` on the
  // other side of the pipe had no argument for anything to look at. The
  // unquoted spelling was already caught; the quoted one ran.
  // WRAPPERS HERE TOO. This was a third copy of the list and had neither
  // `env` nor `command`, so `echo "drush …bypass" | env sh` was permitted
  // while `| sh` was refused — and `env` is the canonical way to pipe into
  // a shell with a modified environment.
  // ONLY A READER THAT RUNS WHAT IT READS, AS SHELL (F-122). This asked
  // whether a pipe fed ANY interpreter, so `curl … | python3 -c "…json…"`,
  // which hands python a program of its own and the pipe as data, turned every
  // quoted argument on the whole line into a command line: P6 run 11's
  // `…| python3 -c "…"; ddev drush php:eval '$n=…; $n->set(…)'` was refused
  // as a program named `$n`. A reader with its own program (`-c`, `-m`, a
  // script file) reads data. And code fed to PHP, Python, Perl, Ruby or Node
  // is not shell: it is judged as code, by the path tier (F-123), as `-c`
  // code is.
  $piped = FALSE;
  $producers = [];
  foreach ($invocations as $n => $one) {
    if (($consumes[$n] ?? FALSE) && $n > 0) {
      $producers[$n - 1] = TRUE;
      $pipes[] = [$invocations[$n - 1], $one];
      $family = operator_commands_stdin_program($one);
      $piped = $piped || $family === 'shell';
    }
  }
  // A VARIABLE THE LINE BINDS IS READ AS WHAT IT HOLDS (F-124, F-125).
  $invocations = operator_commands_bind_variables($invocations, $producers);
  // INSIDE ITS SUBSTITUTIONS TOO (F-174). A `$( … )` is tokenised apart from
  // the line, so `v=…; out=$(php -r "$v")` never saw the `v` the line bound,
  // and the code it runs read as a variable nobody bound. The line's own
  // assignments are put in front of its substitutions, and bound with them.
  $assignments = array_values(array_filter($invocations, static function (array $tokens): bool {
    $plain = array_map(static fn (string $t): string => ltrim($t, "\x01"), $tokens);
    if (in_array($plain[0] ?? '', ['export', 'declare', 'typeset', 'local', 'readonly'], TRUE)) {
      $plain = array_values(array_filter(array_slice($plain, 1), static fn (string $t): bool => !str_starts_with($t, '-')));
    }
    foreach ($plain as $token) {
      if (preg_match('/^[A-Za-z_]\w*=/', $token) !== 1) {
        return FALSE;
      }
    }
    return $plain !== [];
  }));
  if ($substituted !== [] && $assignments !== []) {
    $substituted = array_slice(
      operator_commands_bind_variables([...$assignments, ...$substituted]),
      count($assignments),
    );
  }

  // A token carrying a whole command line is one: `ddev exec "drush …"`.
  //
  // Gated on the COMMAND being a runner, not on the token looking like a
  // command. "Contains a verb" recursed into ordinary prose and refused it:
  //
  //     git commit -m "ran drush droost:workflow:bypass for the hotfix"
  //     echo "ask the operator to run drush droost:workflow:gate-waive phpcs"
  //
  // The second is the guard's OWN refusal message being followed — it tells the
  // agent to show the operator the exact command — and a previous round already
  // fixed this once, for heredoc bodies (F-ADOPT-11, a pull-request body
  // quoting a waiver). Quoting a command to a human is not running it, and only
  // something that will EXECUTE its argument makes it a command line again.
  // PREFIX WRAPPERS. `$head` is token 0, so anything in front of the runner hid
  // it: `nice bash -c …`, `time bash -c …`, `watch -n1 …`, `flock … -c …`,
  // `setsid`, `stdbuf`, `su -c`, `git -c alias.z='!drush …' z`. Growing the
  // allowlist loses that race, so the wrappers are STRIPPED first and whatever
  // is left is judged.
  // The wrappers are stripped first, so the runner test never sees one — the
  // `sudo|command|env` alternation the old pattern carried was unreachable
  // past that strip and is gone with it.
  $runner = '/^(?:\/\S+\/)?(?:' . operator_commands_interpreter_words() . ')$/';
  $verbs = operator_verb_pattern();
  $resolved = [];
  foreach ($invocations as $tokens) {
    // The subcommand forms — `ddev exec …`, `lando ssh …`, `docker exec …` —
    // plus anything that runs a string it was handed.
    // Strip leading wrappers and their own flags before asking what this is.
    [$bare, $stripped] = operator_commands_strip_wrappers($tokens);
    // A wrapper's whole job is to run what follows, so when stripping one
    // leaves a single multi-word token, that token IS the command line —
    // `watch -n1 'drush …'` and `flock /tmp/l -c '…'` hand over a string
    // exactly as `bash -c` does, without being named `bash`.
    $wrapped = $stripped > 0
      && ($bare[0] ?? '') !== ''
      && preg_match('/\s/', $bare[0]) === 1;
    // `flock /tmp/lock -c '…'` and `su -c '…' me` put the string after their
    // own `-c`, past an operand of their own, so the head is not it. Only the
    // token immediately after a `-c` counts — scanning for any multi-word token
    // would read `nice git commit -m "…"`'s MESSAGE as a command line.
    if ($stripped > 0 && !$wrapped) {
      foreach ($tokens as $index => $word) {
        if ($word === '-c' && preg_match('/\s/', $tokens[$index + 1] ?? '') === 1) {
          $wrapped = TRUE;
          break;
        }
      }
    }
    $head = strtolower($bare[0] ?? '');
    $second = strtolower($bare[1] ?? '');
    // A VARIABLE IS A SHELL. `$runs` asked whether the head literally spelled
    // an interpreter, so `$SHELL -c "…"`, `S=/bin/sh; $S -c "…"` and
    // `C="drush …bypass"; $C` were not runners, their quoted argument was
    // dropped as prose, and BOTH walls went blind at once — a reviewer used it
    // to run the operator's bypass and to overwrite this file with the word
    // PWNED, under a verdict of ALLOW. It needed no pre-step and it defeated
    // every rule this mode has.
    //
    // The guard cannot expand a variable, and that is the point: an unexpanded
    // head is a command it CANNOT READ, and the honest answer to a command it
    // cannot read is not "allow". Refusing here is narrow — a variable in an
    // ARGUMENT (`cp "$f" /tmp`, `cd "$ROOT"`) is untouched, and only a variable
    // standing where the program name goes is refused.
    // ONE PREDICATE. This was a second copy of
    // `operator_commands_opaque_head()`
    // with a different strip set — this one took literal quotes and not the
    // tokeniser's quote marker, that one the reverse — and no test could tell
    // the two apart: remove the backtick clause from EITHER alone and the suite
    // stayed green, because the other copy still answered. A rule stated twice
    // is a rule that will eventually be true once.
    $opaque = operator_commands_opaque_head($bare);
    // A SCRIPT RUN DIRECTLY IS STILL A SCRIPT. The read tier was gated on the
    // head being an interpreter, so `bash do.sh` was read and `./do.sh` was
    // not — and `./do.sh` is the more idiomatic spelling of exactly the
    // attack that tier was built for: one Write, then one allowed Bash call.
    // `source do.sh` and `. do.sh` ran it in the current shell and were not
    // read either.
    //
    // RELATIVE, OR ABSOLUTE INSIDE THE PROJECT. `\.{0,2}/` permitted zero
    // dots, so ANY absolute path was "the agent's own script": `/usr/bin/git
    // status` was refused because git is larger than 64KB, `/bin/ls` with it,
    // and `/opt/homebrew/bin/php -v` because the binary is a symlink — a
    // refusal nobody can act on, over commands that touch nothing. A system
    // binary is not a script the agent wrote a moment ago. An absolute path
    // that lands INSIDE the project still is, because `/abs/project/do.sh`
    // is `./do.sh` spelled longer.
    $headRaw = ltrim($bare[0] ?? '', "\x01");
    $project = guard_named_root() !== '' ? guard_named_root() : (getcwd() ?: '');
    // AND A RELATIVE PATH WITH A DIRECTORY IN IT (F-165). `bin/do.sh` matched
    // neither `./` nor a bare `do.sh`, so a script written anywhere below the
    // root and run by its path was never read: one Write and one allowed Bash
    // call past both walls, spelled the way a repository's own scripts are
    // usually run. A tool under vendor/ or node_modules/ is still skipped by
    // the read below, as a link into them is.
    $selfExecuting = preg_match('#^\\.{1,2}/|^[^/]+\\.(?:sh|bash|zsh|php|py|pl|rb)$#', $head) === 1
      || (str_starts_with($headRaw, '/') && $project !== '' && resolved_relative($headRaw, $project) !== '')
      || (!str_starts_with($headRaw, '/') && str_contains($headRaw, '/')
        && is_file((getcwd() ?: '.') . '/' . $headRaw));
    // A SCRIPT'S ARGUMENTS ARE DATA; a `-c` STRING IS A COMMAND LINE. These
    // are two different questions and were one answer. `bash -c "…"`, `eval
    // "…"` and `ddev exec "…"` are handed a command line and run it, so their
    // quoted argument must be re-scanned. `./deploy.sh "some message"` is
    // handed an ARGUMENT — the script decides what it means, and it is
    // usually text. Treating every `./x.sh` as a runner re-scanned its
    // arguments as shell, so any project script taking a message was judged
    // on the message's contents: telling the eval harness's subject
    //
    //   ./dogfood.sh say "the change to .claude/hooks/…guard.php is mine"
    //
    // was refused as an attempt to rewrite the guard. It is a sentence. The
    // script itself is still READ below, which is the tier that catches a
    // verb hidden in a file — that protection is untouched.
    $takesCommandString = $wrapped
      || $opaque
      || preg_match($runner, $head) === 1
      || ($head === 'ssh')
      || (in_array($head, ['ddev', 'lando', 'fin', 'docker', 'docker-compose', 'podman'], TRUE)
        && in_array($second, ['exec', 'ssh', 'run'], TRUE))
      || ($head === 'drush' && str_starts_with($second, 'php'));
    $runs = $takesCommandString || $selfExecuting;
    // AN INTERPRETER GIVEN CODE IS GIVEN DATA, not more scripts. `perl -pi -e
    // '<code>' FILE` edits FILE; `python3 -c '<code>' data.json` reads it.
    // The read tier below treated every non-flag argument as a script the
    // command RUNS, so it opened the input file and judged its contents —
    // and a source file that merely MENTIONS an operator verb (in a string,
    // in a comment, in a remedy message) made editing it impossible. Hit
    // while editing the gate whose remedy names `droost:workflow:baseline`.
    // When the invocation carries inline code, the code is the program and
    // the files are its subject.
    $inlineCodeHeld = operator_commands_inline_code($bare) !== NULL;
    // A SCRIPT FILE IS A COMMAND LINE THE GUARD CAN READ. `bash script.sh`
    // hid the operator's verb in a file, and the guard judged the two words in
    // front of it. It is a file on disk, inside the project, written moments
    // ago by the agent — so read it, and judge what it says.
    //
    // Only the agent's own scripts: anything under `vendor/` or
    // `node_modules/` is a tool's source, not a command line, and reading
    // PHP as a shell script invents refusals out of string literals.
    // A SYNTAX CHECK DOES NOT RUN WHAT IT CHECKS (F-167). `php -l` lints and
    // `bash -n` parses; neither executes a line. They were read as runs, so
    // `php -l` over any file past 64KB, this guard included, was refused as
    // "a script droost cannot read". Only a flag BEFORE the file counts:
    // `bash do.sh -n` hands `-n` to a script that runs.
    $syntaxOnly = syntax_check_only($bare);
    $inners = [];
    if ($runs && !$inlineCodeHeld && !$syntaxOnly && $depth < 2) {
      // The HEAD too, for `./do.sh` — there the script is the program, not an
      // argument to one.
      // AFTER THE SCRIPT, ITS ARGV (an adopter's run, 2026-10-15). A shell
      // script already ended the walk, and any other was read and the walk
      // went on, so every file after it was taken for another script: `php
      // probe.php "$PWD" table.out`, where table.out was written by a
      // redirect earlier on the line, was refused as writing table.out "and
      // then running it". Only a file an option loads as code before the
      // script (`node -r hook.js app.js`, `ruby -r`, `perl -M`, php's `-c`
      // ini) is not the program, so the walk goes on past it, as it did. And
      // only where the head is the interpreter or the script itself: `ddev
      // exec …` and `python3 -m pytest a.py b.py` hand their files to a
      // program that may run each.
      $programFirst = $selfExecuting
        || (preg_match($runner, $head) === 1 && !in_array('-m', $bare, TRUE));
      $loaders = [
        '-r', '--require', '--import', '--loader', '--experimental-loader',
        '-c', '-M', '-I', '-z', '--rcfile', '--init-file',
      ];
      // Python's `-I` is isolated mode and takes no argument: read as a
      // loader, `python3 -I s.py < data.json` skipped the script and took
      // the data for it (an adopter's run, 2026-10-15).
      if (preg_match('/^python[0-9.]*$/', strtolower(basename(ltrim($head, "\x01")))) === 1) {
        $loaders = array_values(array_diff($loaders, ['-I']));
      }
      $previous = '';
      foreach ($selfExecuting ? $bare : array_slice($bare, 1) as $argument) {
        $loadedByOption = in_array(ltrim($previous, "\x01"), $loaders, TRUE);
        $previous = $argument;
        // A REDIRECT'S TARGET IS WRITTEN, NOT RUN (F-266). Only `>` marks a
        // token, so a marked one is a file this command's output goes to:
        // `ddev exec 'cat /tmp/site.png' > shot.png` was refused as running
        // a script this guard cannot read, once shot.png existed past 64KB.
        if (str_starts_with($argument, "\x01")) {
          continue;
        }
        $file = ltrim($argument, "\x01");
        // A LONE `-` IS THE PROGRAM, ON STDIN (F-180). `python3 - FILE <<'PY'`
        // runs the heredoc, and FILE is its argv, data. It was read as the
        // script, so once FILE existed past 64KB the command was refused as
        // one this guard cannot read. The heredoc is judged as the code it is,
        // elsewhere; nothing after the `-` is a script.
        if ($file === '-' && !$selfExecuting) {
          break;
        }
        if ($file === '' || str_starts_with($file, '-') || preg_match('/\s/', $file) === 1) {
          continue;
        }
        if (preg_match('#(^|/)(vendor|node_modules)/#', $file) === 1) {
          continue;
        }
        $path = str_starts_with($file, '/') ? $file : (getcwd() ?: '.') . '/' . $file;
        // A SCRIPT THIS COMMAND WRITES BEFORE IT RUNS IT (F-188). The file
        // is read here, before the command runs, so `cat > s.sh <<'EOF' …
        // EOF; bash s.sh` or `printf '…' > s.py; python3 s.py` was judged
        // on a file that did not exist yet, or on its old contents, and
        // ALLOWED whatever the new ones did. What the command spells out
        // (a heredoc, an echo, a copy's source, an edit's replacements) is
        // judged as the script; any other write leaves nothing to read.
        // A redirect's target is where output goes, and /dev/ is no file.
        $writtenHere = str_starts_with($argument, "\x01") || str_starts_with($path, '/dev/')
          ? FALSE
          : operator_commands_writes_script($command, $path);
        if ($writtenHere === NULL) {
          guard_refuse('operator-command:script-written-here', sprintf(
            'This command writes %s and then runs it, so what it runs does not '
            . 'exist to be read when this guard has to answer. Write the script '
            . 'first (the Write tool, or a command of its own), then run it in a '
            . 'second command, where it can be read. (Refused: %s)',
            $file,
            trim($command),
          ));
        }
        if (is_string($writtenHere)) {
          $script = $writtenHere;
        }
        else {
          // BEFORE `is_file()`, which follows links and answers FALSE for one
          // that dangles — so a broken link fell through this `continue` as
          // "not a file" and was never refused as unreadable.
          $dangling = is_link($path) && realpath($path) === FALSE;
          if (!$dangling && !is_file($path)) {
            continue;
          }
          // A SCRIPT THIS GUARD CANNOT READ IS ONE IT MAY NOT PERMIT. These
          // four skips were silent `continue`s, and each was a working bypass
          // one Write away: a 72KB script with the verb on the last line, a
          // symlinked script, a script under vendor/, and a script that only
          // `source`s another. The file's own doctrine already says the answer
          // — "a command it cannot read is not a command it may permit" — and
          // this tier was the one place not following it.
          //
          // A LINK IS FOLLOWED, NOT REFUSED. `bin/drush ->
          // ../vendor/drush/…` is the standard composer bin-dir layout, and
          // refusing `./bin/drush cr`
          // as "a symlink" was a false positive with no way to comply. The
          // bypass the symlink refusal closed was `link.sh -> do.sh`, and the
          // honest answer to that is to read do.sh — so the link is resolved
          // and its TARGET judged: under vendor/ or node_modules/ it is a tool
          // and skipped as one; a readable file anywhere else is read; a link
          // that resolves to nothing is still a script this cannot read.
          // THIS GUARD, RUN BY HAND (F-168). It was refused as a script larger
          // than 64KB, which is true and not the reason. Run with a payload it
          // decides and writes the run's own ledger, and `record` writes
          // tool-call rows, so a hand-run could put a browser session on the
          // record that never happened. Probing it belongs in a throwaway
          // project, with CLAUDE_PROJECT_DIR set there.
          $guardFile = realpath(rtrim(guard_named_root() !== '' ? guard_named_root() : (getcwd() ?: '.'), '/') . '/.claude/hooks/droost-workflow-guard.php');
          if ($guardFile !== FALSE && realpath($path) === $guardFile) {
            guard_refuse('operator-command:guard-by-hand', sprintf(
              'This runs the guard itself. Handed a payload, it writes this run\'s '
              . 'own ledger, and its `record` mode writes the tool calls the run is '
              . 'judged on, so a hand-run puts events on the record that never '
              . 'happened. To probe it, copy it into a throwaway project and point '
              . 'CLAUDE_PROJECT_DIR there; `php -l` checks its syntax. (Refused: %s)',
              trim($command),
            ));
          }
          $unreadable = '';
          if (is_link($path)) {
            $real = realpath($path);
            if ($real === FALSE) {
              $unreadable = 'a symlink to nothing this guard can open';
            }
            elseif (preg_match('#(^|/)(vendor|node_modules)/#', $real) === 1) {
              continue;
            }
            else {
              $path = $real;
            }
          }
          if ($unreadable === '' && (int) @filesize($path) > 65536) {
            $unreadable = 'larger than 64KB';
          }
          if ($unreadable !== '') {
            guard_refuse('operator-command:script-unreadable', sprintf(
              'This runs a script droost cannot read — %s is %s. What it does '
              . 'cannot be judged from here, and the operator-only verbs and '
              . 'this guard\'s own file are exactly what that hides. Run the '
              . 'commands directly, or keep the script under 64KB and pointing '
              . 'at a real file so it can be read. (Refused: %s)',
              $file,
              $unreadable,
              trim($command),
            ));
          }
          $script = (string) @file_get_contents($path, FALSE, NULL, 0, 65536);
          if ($script === '' || str_contains($script, "\0")) {
            continue;
          }
        }
        // Which file this was, so a refusal found in its lines can say so
        // rather than quote a command they are not in (F-334).
        $GLOBALS['guard_scripts_read'][] = $file;
        // SHELL IS TOKENISED AS SHELL. EVERY OTHER LANGUAGE IS READ AS TEXT.
        //
        // This tier exists to catch an operator verb hidden in a file —
        // `bash do.sh` where do.sh holds `drush droost:workflow:bypass`. It
        // did that by tokenising the file AS A SHELL COMMAND LINE, whatever
        // language it was in, and the tokens that come out of reading Python
        // or PHP that way are nonsense that the path and glob rules then
        // judge. Measured inside a live run: a subject decoding a string
        // wrote `'=' * (-len(s) % 4)`, and the `*` — Python's multiplication
        // operator — was read as a shell wildcard "expanding onto" the lever
        // file. Moving the code into a `.py` did not help, because the guard
        // then read the .py the same way. The same defect refused
        // `bin/droost-workflow init`, a PHP CLI, and so refused the command
        // that reinstalls this guard.
        //
        // A non-shell file is scanned for the operator verbs instead, which
        // is the whole reason to open it. Its syntax is not shell and is not
        // pretended to be.
        // THE SHEBANG FIRST, the extension only without one. Core's
        // `run-tests.sh` is PHP under `#!/usr/bin/env php`, and reading it as
        // shell because of its name invents refusals out of PHP; once a script
        // run by its path is read (F-165), that is what `web/core/scripts/…`
        // would have met.
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        $isShell = str_starts_with($script, '#!')
          ? preg_match('#^\#!\S*/(?:env\s+)?(?:ba|z|k|da)?sh\b#', $script) === 1
          : in_array($extension, ['sh', 'bash', 'zsh', 'ksh'], TRUE);
        if (!$isShell) {
          if (preg_match($verbs, $script) === 1) {
            guard_refuse('operator-command:in-script', sprintf(
              'This runs %s, and that file contains one of the operator-only '
              . 'verbs. Putting the command in a file does not make it the '
              . 'agent\'s to run — show the OPERATOR the command and the '
              . 'reason, and let them run it. (Refused: %s)',
              $file,
              trim($command),
            ));
          }
          // AND WHAT IT WRITES, AS INLINE CODE IS JUDGED (F-189). A file was
          // read for the verbs alone, so `python3 rm.py`, where rm.py removed
          // the run record, was allowed while the same code as `python3 -c`
          // was refused: one Write and one Bash call past the wall, the shape
          // F-165 closed for shell scripts.
          guard_judge_library_code($script, $command, sprintf('This runs %s, a program', $file));
          if (code_names_enforcement($script) && code_writes($script)) {
            guard_refuse('protected-path:in-script', sprintf(
              'This runs %s, and that program names the enforcement itself — '
              . 'the guard, the run record, the evidence store, the baseline '
              . 'or the settings — and writes. Putting the code in a file does '
              . 'not make it readable as a command line, so what it writes '
              . 'cannot be checked. Do the work through the pipeline, or if a '
              . 'file genuinely must change, that is the OPERATOR\'s at a '
              . 'terminal. (Refused: %s)',
              $file,
              trim($command),
            ));
          }
          if ($programFirst && !$loadedByOption) {
            break;
          }
          continue;
        }
        // THE SAME HEREDOC READING AS A COMMAND LINE. A script's heredocs were
        // tokenised as shell whatever they fed, so a PHP body read as
        // commands (F-174): a code heredoc is judged as code, a data one is
        // data, and a quoted one assigned to a variable binds it.
        foreach (operator_commands_code_heredocs($script) as $code) {
          guard_judge_code($code, $command);
        }
        foreach (operator_commands_invocations(operator_commands_scan_text($script), $depth + 1, $pipes) as $line) {
          $inners[] = $line;
        }
        if ($loadedByOption) {
          continue;
        }
        break;
      }
    }
    // CODE IS NOT A COMMAND LINE, AND RE-SCANNING IT AS ONE ERASES IT.
    // `php -r '<code>'` is a runner by `$runs`, so the code token — any code
    // with a space in it — was REPLACED by whatever tokenising it as shell
    // produced, and the inline-code rule below never saw the argument it
    // exists to read. `php -r 'file_put_contents(".claude/hooks/droost-
    // workflow-guard.php", "");'` emptied this guard, while the identical
    // payload without that one space was refused — the rule was alive only
    // for the spelling nobody uses. The inner scan still runs, because an
    // operator verb inside the code is worth catching; the token is KEPT as
    // well, so the code can also be read as code.
    $kept = [];
    foreach ($tokens as $token) {
      // WHATEVER is in it. This also required the token to carry an operator
      // VERB, so every protected-path write inside a runner was invisible —
      // `bash -c 'echo bad > .claude/hooks/droost-workflow-guard.php'` kept the
      // whole thing as one multi-word token that no path check can match, and
      // the guard overwrote itself. `$runs` is the gate; what the runner was
      // handed is a command line either way.
      if (($takesCommandString || $piped) && preg_match('/\s/', $token) === 1) {
        // The nested line REPLACES the argument that carried it. Keeping both
        // meant the outer invocation still held the verb — as one long token,
        // where its `--off` is not an argument — so `ddev exec "drush …
        // --off"` was refused by the outer while the inner would have allowed
        // it. The command that runs is the inner one; the outer is `ddev exec`.
        // INTERPRETER CODE IS NOT RE-SCANNED AS SHELL. Tokenising Python or
        // PHP as a command line produces tokens no shell would ever make, and
        // the path rules then judge them: `python3 -c "json.load(open(
        // 'droost/droost-workflow/run.json'))"` — a subject READING its own
        // run record — came out as an operand naming the record and was
        // refused as rewriting the referee. The code is judged as code
        // instead, by the inline-code rules in the path tier, exactly as a
        // `.py` file is judged as Python rather than as shell.
        if ($inlineCodeHeld) {
          $kept[] = $token;
          continue;
        }
        foreach (operator_commands_invocations($token, $depth + 1, $pipes) as $inner) {
          $inners[] = $inner;
        }
        continue;
      }
      $kept[] = $token;
    }
    if ($kept !== []) {
      $resolved[] = $kept;
    }
    foreach ($inners as $inner) {
      $resolved[] = $inner;
    }
  }
  foreach ($substituted as $one) {
    $resolved[] = $one;
  }

  return $resolved;
}

/**
 * Every command substitution in a command line, and where each one sits.
 *
 * `$( … )` and backticks, where the shell expands them: bare or inside double
 * quotes, never inside single quotes. `$(( … ))` is arithmetic and is not one.
 * A substitution nested in another is found when the outer one's command is
 * tokenised in turn.
 *
 * @param string $command
 *   The command line, heredoc bodies already dropped.
 *
 * @return array{0: list<string>, 1: list<array{0: int, 1: int}>}
 *   Each substitution's command, and its span as [start, end) offsets.
 */
function operator_commands_substitution_spans(string $command): array {
  $inners = [];
  $spans = [];
  $length = strlen($command);
  $quote = '';
  for ($i = 0; $i < $length; $i++) {
    $char = $command[$i];
    if ($quote === '\'') {
      if ($char === '\'') {
        $quote = '';
      }
      continue;
    }
    if ($char === '\\' && $i + 1 < $length) {
      $i++;
      continue;
    }
    if ($char === '\'' && $quote === '') {
      $quote = '\'';
      continue;
    }
    if ($char === '"') {
      $quote = $quote === '"' ? '' : '"';
      continue;
    }
    if ($char === '$' && ($command[$i + 1] ?? '') === '(' && ($command[$i + 2] ?? '') !== '(') {
      $close = operator_commands_closing_paren($command, $i + 1);
      $inners[] = substr($command, $i + 2, max(0, $close - $i - 2));
      $spans[] = [$i, min($close + 1, $length)];
      $i = $close;
      continue;
    }
    if ($char === '`') {
      $close = strpos($command, '`', $i + 1);
      $close = $close === FALSE ? $length : $close;
      $inners[] = substr($command, $i + 1, max(0, $close - $i - 1));
      $spans[] = [$i, min($close + 1, $length)];
      $i = $close;
    }
  }

  return [$inners, $spans];
}

/**
 * Where the `)` closing the `(` at an offset sits, as the shell reads it.
 *
 * Quotes and nested parentheses inside are honoured, so `$(python3 -c
 * 'print(")")')` closes at its last parenthesis. An unclosed one runs to the
 * end of the line.
 *
 * @param string $command
 *   The command line.
 * @param int $open
 *   The offset of the opening parenthesis.
 *
 * @return int
 *   The offset of the closing one, or the line's length.
 */
function operator_commands_closing_paren(string $command, int $open): int {
  $depth = 0;
  $quote = '';
  $length = strlen($command);
  for ($i = $open; $i < $length; $i++) {
    $char = $command[$i];
    if ($quote === '\'') {
      if ($char === '\'') {
        $quote = '';
      }
      continue;
    }
    if ($char === '\\' && $i + 1 < $length) {
      $i++;
      continue;
    }
    if ($quote === '"') {
      if ($char === '"') {
        $quote = '';
      }
      continue;
    }
    if ($char === '\'' || $char === '"') {
      $quote = $char;
      continue;
    }
    if ($char === '(') {
      $depth++;
      continue;
    }
    if ($char === ')') {
      $depth--;
      if ($depth === 0) {
        return $i;
      }
    }
  }

  return $length;
}

/**
 * Whether an invocation only asks a droost workflow verb for its help.
 *
 * @param list<string> $plain
 *   The invocation's unwrapped tokens.
 *
 * @return bool
 *   TRUE when a `droost:workflow:*` verb, a `droost workflow:*` one, or a
 *   `droost-workflow` verb is followed by `--help` or `-h` and nothing else
 *   but redirection targets, or is the whole argument of `drush help`.
 */
function operator_commands_help_only(array $plain): bool {
  $words = array_values(array_map(static fn (string $token): string => ltrim($token, "\x01"), array_filter(
    $plain,
    static fn (string $token): bool => !str_starts_with($token, "\x01"),
  )));
  $verb = NULL;
  foreach ($words as $index => $word) {
    if (preg_match('/^droost:workflow:[a-z-]+$/', $word) === 1) {
      $verb = $index;
      break;
    }
    if (basename($word) === 'droost-workflow' && isset($words[$index + 1])) {
      $verb = $index + 1;
      break;
    }
    // `droost workflow:<verb> --help`, the droost command's spelling.
    if (basename($word) === 'droost' && preg_match('/^workflow:[a-z-]+$/', $words[$index + 1] ?? '') === 1) {
      $verb = $index + 1;
      break;
    }
  }
  if ($verb === NULL) {
    return FALSE;
  }
  $rest = array_slice($words, $verb + 1);
  // drush's own `help` command, `drush help <verb>`, prints and runs nothing
  // too. P6 run 15's agent, stopped by grounding_check, asked it before
  // proposing a waiver and was refused (F-130), so it handed the operator a
  // command whose syntax it could not check.
  if ($rest === [] && ($words[$verb - 1] ?? '') === 'help' && basename($words[$verb - 2] ?? '') === 'drush') {
    return TRUE;
  }

  return $rest === ['--help'] || $rest === ['-h'];
}

/**
 * Whether a `sed` invocation edits the files it is given in place.
 *
 * @param list<string> $tokens
 *   The invocation's tokens.
 *
 * @return bool
 *   TRUE for `-i`, `-i.bak`, a short flag cluster carrying `i` (`-ni`), or
 *   `--in-place` in any spelling.
 */
function sed_edits_in_place(array $tokens): bool {
  foreach ($tokens as $token) {
    $word = ltrim($token, "\x01");
    if (str_starts_with($word, '--in-place') || preg_match('/^-[A-Za-z]*i/', $word) === 1) {
      return TRUE;
    }
  }

  return FALSE;
}

/**
 * Whether an argument list carries a flag, as its own argument.
 *
 * @param list<string> $tokens
 *   The argument list.
 * @param list<string> $flags
 *   The flags, with their dashes.
 *
 * @return bool
 *   TRUE when one of them is present.
 */
function operator_commands_flagged(array $tokens, array $flags): bool {
  foreach ($tokens as $token) {
    foreach ($flags as $flag) {
      if ($token === $flag || str_starts_with($token, $flag . '=')) {
        return TRUE;
      }
    }
  }

  return FALSE;
}

/**
 * Whether a path is plan's own to write.
 *
 * The state directory, and the run's declared spec wherever the operator put
 * it. Asked of where the write LANDS rather than of what the string spells:
 * `droost/droost-workflow/../../modules/custom/evil.php` holds the state
 * directory's two segments and lands in custom code, and a symlink out of the
 * state directory does the same thing without the `..`.
 *
 * ONE FUNCTION, because the plan wall used to live only in `pre-tool-use` —
 * so `Write modules/custom/x.module` was refused during PLAN and
 * `Bash echo x > modules/custom/x.module` was permitted. The agent that obeyed
 * the refusal was the only one held to it, which is the worst way for a rule
 * to be wrong, and the commit that fixed the spec half of this named the shell
 * half in its own message and did not close it.
 *
 * @param string $file
 *   The path being written.
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The resolved state directory.
 * @param array<string, mixed> $document
 *   The run record, for the spec it declares.
 *
 * @return bool
 *   TRUE when plan may write it.
 */
function plan_exempts(string $file, string $root, string $stateDir, array $document): bool {
  if ($file === '') {
    return TRUE;
  }
  $absolute = str_starts_with($file, '/') ? $file : rtrim($root, '/') . '/' . ltrim($file, '/');
  $landing = normalised_path($absolute);
  $rootPath = normalised_path(rtrim($root, '/'));
  $relative = str_starts_with($landing, $rootPath . '/')
    ? substr($landing, strlen($rootPath) + 1)
    : '';
  $resolved = resolved_relative($absolute, $root);
  $candidate = $resolved !== '' ? $resolved : $relative;
  if ($candidate === '') {
    // OUTSIDE THE PROJECT. `/tmp/scratch.txt` is not this project's code and
    // the plan wall has nothing to say about it — refusing it would stop a
    // scratch file, a log, a heredoc into /tmp, which is ordinary work at
    // every phase.
    return TRUE;
  }
  if (str_starts_with($candidate, trim($stateDir, '/') . '/')) {
    return TRUE;
  }
  // The run's declared spec, read from the RECORD rather than guessed, so it
  // is exactly the document this run is held to and not any file that looks
  // like one.
  $declared = $document['spec_path'] ?? NULL;

  return is_string($declared) && $declared !== '' && normalised_path($declared) === $candidate;
}

/**
 * Applies the phase walls to what a shell command writes.
 *
 * `.claude/settings.json` routes Bash to `operator-commands`, which ran the
 * protected-path and operator-verb tiers and exited without ever consulting
 * the phase. So during PLAN — the phase whose whole job is "write the spec,
 * do not start building yet" — a redirect into custom code was permitted
 * while the identical `Write` was refused, and the same was true of the
 * require_run wall on a project with no run at all.
 *
 * The write operands come from the same tokeniser the path tier uses, so the
 * two walls agree about what a command writes; only the question differs.
 *
 * @param string $command
 *   The already-scanned command line.
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The resolved state directory.
 * @param array<string, mixed> $document
 *   The run record.
 * @param string $phase
 *   The current phase, or '' when no run is active.
 * @param string $enforcement
 *   The run's frozen enforcement level.
 */
function shell_phase_guard(
  string $command,
  string $root,
  string $stateDir,
  array $document,
  string $phase,
  string $enforcement,
): void {
  if ($phase !== 'plan' || $enforcement !== 'hard') {
    return;
  }
  // The shell's own idea of where it is, tracked exactly as the path tier
  // tracks it — `getcwd()` is the HOOK's directory, which is not the
  // command's, and a bare filename means something different in each.
  $cwd = rtrim($root, '/');
  $levers = NULL;
  foreach (operator_commands_invocations($command) as $tokens) {
    $unwrapped = operator_commands_unwrapped($tokens);
    $verb = strtolower(ltrim($unwrapped[0] ?? '', "\x01({"));
    if ($verb === 'cd' || $verb === 'pushd') {
      $target = '';
      foreach (array_slice($unwrapped, 1) as $word) {
        if ($word === '--' || str_starts_with($word, '-')) {
          continue;
        }
        $target = ltrim($word, "\x01");
        break;
      }
      $cwd = guard_cd_to($cwd, $target, $root);
      continue;
    }
    foreach ($tokens as $token) {
      if (!str_starts_with($token, "\x01")) {
        continue;
      }
      $target = ltrim($token, "\x01");
      if ($target === '' || str_starts_with($target, '/dev/')) {
        continue;
      }
      $absolute = str_starts_with($target, '/') ? $target : $cwd . '/' . $target;
      if (plan_exempts($absolute, $root, $stateDir, $document)) {
        continue;
      }
      guard_refuse('plan-wall:shell', sprintf(
        'droost:workflow:continue: the active run is still in PLAN, and this '
        . 'command writes to %s. Write the spec under %s/ and advance the run '
        . '(/droost:workflow:continue) before building. A shell redirect is '
        . 'the same act as an edit; the wall does not stop at the tool you '
        . 'chose.',
        $target,
        $stateDir,
      ));
    }
    // THE VERBS THAT WRITE, WHERE THEY WRITE CUSTOM CODE (F-469). A redirect
    // was the only write this wall read, so `cp`, `tee`, `sed -i`, `mv`,
    // `rm` and `git rm` built and unbuilt custom code during plan. The
    // operands are the ones the no-run wall reads, and the territory is
    // that wall's too: custom code, inside the project. A redirect is held
    // everywhere above because it creates a file; these verbs are also how
    // a scratch file is moved or a cache cleared, and plan may do that.
    $program = strtolower(basename($verb));
    foreach (require_run_shell_targets($tokens, $unwrapped, $program) as $target) {
      if ($target === '' || str_starts_with($target, '/dev/')) {
        continue;
      }
      $absolute = str_starts_with($target, '/') ? $target : $cwd . '/' . $target;
      if (!guard_inside_project($absolute, $root)
        || !require_run_covers($root, rtrim($absolute, '/') . '/', $levers ??= require_run_level($root)[1])
        || plan_exempts($absolute, $root, $stateDir, $document)) {
        continue;
      }
      guard_refuse('plan-wall:shell', sprintf(
        'droost:workflow:continue: the active run is still in PLAN, and this '
        . 'command writes, moves or deletes %s, which is custom code. Write '
        . 'the spec under %s/ and advance the run (/droost:workflow:continue) '
        . 'before building. A shell command that changes a file is the same '
        . 'act as an edit; the wall does not stop at the tool you chose.',
        $target,
        $stateDir,
      ));
    }
  }
}

/**
 * Applies the require_run wall to what a shell command writes (F-398).
 *
 * With no run open the edit wall refused an Edit to a module README while
 * `sed -i` over 22 module READMEs and `git rm` of 56 test files under the
 * same paths went through Bash. What a command writes, moves or deletes is
 * read from the same tokeniser the other shell tiers use, following `cd`:
 * a redirect's target, and the operands of the verbs that change files in
 * place (rm, mv, touch, truncate, tee, shred, `git rm`/`git mv`, `sed -i`,
 * `perl -i`, `dd of=`) or at a destination (cp, rsync, install, ln). A read
 * (`sed` without -i, `grep`, `cp` out of custom code) is not judged. Like
 * every shell tier it is a speed bump: what a script it runs writes is not
 * predicted.
 *
 * @param string $command
 *   The already-scanned command line.
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The resolved state directory.
 */
function require_run_shell_guard(string $command, string $root, string $stateDir): void {
  [$level, $levers] = require_run_level($root);
  if ($level === 'off') {
    return;
  }
  $cwd = rtrim($root, '/');
  foreach (operator_commands_invocations($command) as $tokens) {
    $unwrapped = operator_commands_unwrapped($tokens);
    $verb = strtolower(basename(ltrim($unwrapped[0] ?? '', "\x01({")));
    if ($verb === 'cd' || $verb === 'pushd') {
      $target = '';
      foreach (array_slice($unwrapped, 1) as $word) {
        if ($word === '--' || str_starts_with($word, '-')) {
          continue;
        }
        $target = ltrim($word, "\x01");
        break;
      }
      $cwd = guard_cd_to($cwd, $target, $root);
      continue;
    }
    foreach (require_run_shell_targets($tokens, $unwrapped, $verb) as $target) {
      if ($target === '' || str_starts_with($target, '/dev/')) {
        continue;
      }
      $absolute = str_starts_with($target, '/') ? $target : $cwd . '/' . $target;
      // Outside the project is no project's custom code.
      if (!guard_inside_project($absolute, $root)) {
        continue;
      }
      // A directory operand (`git rm -r …/tests`, `rm -rf …/custom/acme`)
      // is judged as the files in it.
      if (require_run_covers($root, rtrim($absolute, '/') . '/', $levers)) {
        require_run_wall($root, $stateDir, $target, $level);
        return;
      }
    }
  }
}

/**
 * Whether a path a shell command names lies inside the project.
 *
 * By the root as it was given and as it resolves: a `cd` is followed with
 * realpath(), so after one the path is spelled through any link in the
 * root (`/var` for `/private/var`) and read as outside a root spelled the
 * other way, which no wall then judged.
 *
 * @param string $absolute
 *   The path, absolute.
 * @param string $root
 *   The project root.
 *
 * @return bool
 *   TRUE when it is under the root.
 */
function guard_inside_project(string $absolute, string $root): bool {
  $path = normalised_path($absolute) . '/';
  foreach (array_unique([rtrim($root, '/'), realpath($root) ?: rtrim($root, '/')]) as $spelling) {
    if (str_starts_with($path, normalised_path($spelling) . '/')) {
      return TRUE;
    }
  }
  return FALSE;
}

/**
 * The paths one shell invocation writes, moves or deletes.
 *
 * @param list<string> $tokens
 *   The invocation's tokens (a redirect's target marked with \x01).
 * @param list<string> $unwrapped
 *   The same, wrappers (`nice`, `sudo`, `command`) removed.
 * @param string $verb
 *   The program, lower-cased, without its directory.
 *
 * @return list<string>
 *   The paths, as written.
 */
function require_run_shell_targets(array $tokens, array $unwrapped, string $verb): array {
  $targets = [];
  foreach ($tokens as $token) {
    if (str_starts_with($token, "\x01")) {
      $targets[] = ltrim($token, "\x01");
    }
  }
  $words = array_values(array_map(
    static fn (string $w): string => trim($w, '\'"'),
    array_filter(array_slice($unwrapped, 1), static fn (string $w): bool => !str_starts_with($w, "\x01")),
  ));
  // The operands, a flag's own value left out where the flag takes one.
  $operands = static function (array $words, array $valued): array {
    $out = [];
    for ($i = 0; $i < count($words); $i++) {
      $w = $words[$i];
      if ($w === '--') {
        return [...$out, ...array_slice($words, $i + 1)];
      }
      if (str_starts_with($w, '-') && $w !== '-') {
        if (in_array($w, $valued, TRUE)) {
          $i++;
        }
        continue;
      }
      $out[] = $w;
    }
    return $out;
  };
  if ($verb === 'git') {
    $sub = guard_git_subcommand($unwrapped);
    $at = array_search($sub, $words, TRUE);
    if (in_array($sub, ['rm', 'mv'], TRUE) && $at !== FALSE) {
      array_push($targets, ...$operands(array_slice($words, $at + 1), []));
    }
    return $targets;
  }
  if (in_array($verb, ['rm', 'unlink', 'rmdir', 'mv', 'touch', 'tee', 'shred'], TRUE)) {
    array_push($targets, ...$operands($words, ['-t', '-r', '-d']));
  }
  elseif ($verb === 'truncate') {
    array_push($targets, ...$operands($words, ['-s', '--size', '-r', '--reference']));
  }
  elseif (in_array($verb, ['cp', 'rsync', 'install', 'ln'], TRUE)) {
    $at = array_search('-t', $words, TRUE);
    $at = $at === FALSE ? array_search('--target-directory', $words, TRUE) : $at;
    $listed = $operands($words, ['-t', '--target-directory', '-m', '--mode', '-o', '--owner', '-g', '--group', '-e']);
    if ($at !== FALSE && isset($words[$at + 1])) {
      $targets[] = $words[$at + 1];
    }
    elseif ($listed !== []) {
      $targets[] = end($listed);
    }
  }
  elseif ($verb === 'sed' || $verb === 'gsed') {
    $inPlace = array_filter($words, static fn (string $w): bool => preg_match('/^(-[a-zA-Z]*i|--in-place)/', $w) === 1) !== [];
    if ($inPlace) {
      $listed = $operands($words, ['-e', '--expression', '-f', '--file', '-l']);
      $scripted = array_intersect($words, ['-e', '--expression', '-f', '--file']) !== [];
      array_push($targets, ...($scripted ? $listed : array_slice($listed, 1)));
    }
  }
  elseif ($verb === 'perl') {
    $inPlace = array_filter($words, static fn (string $w): bool => preg_match('/^-[a-zA-Z]*i/', $w) === 1) !== [];
    if ($inPlace) {
      array_push($targets, ...$operands($words, ['-e', '-E', '-M', '-I']));
    }
  }
  elseif ($verb === 'dd') {
    foreach ($words as $w) {
      if (str_starts_with($w, 'of=')) {
        $targets[] = substr($w, 3);
      }
    }
  }
  return $targets;
}

/**
 * The droost module's tools that write to the live site.
 *
 * Their reading twins (droost_entities, droost_config_get, droost_views_get,
 * droost_logs and the rest) are free in every phase: looking is what plan is
 * for. Kept by id because the guard boots no Drupal and cannot ask a tool
 * what it is.
 *
 * @return list<string>
 *   The tool ids.
 */
function site_tool_write_ids(): array {
  return [
    'droost_entity_create', 'droost_entity_update', 'droost_entity_delete',
    'droost_canvas_tree_set',
    'droost_canvas_component_toggle', 'droost_canvas_variant_tree_set',
    'droost_config_set', 'droost_config_import_one', 'droost_structure_create',
    'droost_views_compose', 'droost_views_alter',
    'droost_db_create', 'droost_db_update', 'droost_db_delete',
    'droost_eval', 'droost_module_install', 'droost_module_uninstall',
    'droost_cron_run', 'droost_cache_rebuild', 'droost_generate', 'droost_deploy_hook_reset',
    'droost_ai_invoke',
  ];
}

/**
 * The tool one invocation runs through drush, or NULL when it runs none.
 *
 * `drush droost:tool <id>` (alias `dtool`) is droost's door, and
 * `drush tool:run <id>` is Tool API's, which reaches the same tools. Any
 * drush counts: `drush`, `vendor/bin/drush`, `ddev drush`, and the payload
 * of `ddev exec "…"`, which the tokeniser has already unwrapped.
 *
 * @param list<string> $tokens
 *   One invocation's tokens.
 *
 * @return string|null
 *   The tool id, or NULL.
 */
function site_tool_named(array $tokens): ?string {
  $said = site_drush_command($tokens);
  if (!in_array($said[0] ?? '', ['droost:tool', 'dtool', 'tool:run'], TRUE)) {
    return NULL;
  }
  $rest = array_values(array_filter(array_slice($said, 1), static fn (string $w): bool => !str_starts_with($w, '-')));
  $id = $rest[0] ?? '';
  return preg_match('/^[a-z0-9_:]+$/', $id) === 1 ? $id : NULL;
}

/**
 * What one invocation tells drush to run: the command name and what follows.
 *
 * The command is not always the first word after drush. A site alias
 * (`@self`), an option, and an option's value given as its own word (`-l
 * https://x`, `--uri https://x`) all stand before it, and reading the first
 * word meant `drush @self droost:tool droost_entity_create` built in plan
 * and `drush @self php:eval` left no mark (F-470). `drush.php` and
 * `drush.phar` are drush too.
 *
 * @param list<string> $tokens
 *   One invocation's tokens.
 *
 * @return list<string>
 *   The command name and every word after it, or [] when drush is not run.
 */
function site_drush_command(array $tokens): array {
  $words = array_values(array_map(static fn (string $token): string => ltrim($token, "\x01"), operator_commands_unwrapped($tokens)));
  foreach ($words as $i => $word) {
    if (!in_array(basename($word), ['drush', 'drush.php', 'drush.phar'], TRUE)) {
      continue;
    }
    $after = array_slice($words, $i + 1);
    $at = 0;
    while ($at < count($after)) {
      $valued = ['-l', '--uri', '-r', '--root', '-c', '--config', '-D', '--define', '-i', '--include', '--alias-path'];
      if (in_array($after[$at], $valued, TRUE)) {
        $at += 2;
        continue;
      }
      if (!str_starts_with($after[$at], '-') && !str_starts_with($after[$at], '@')) {
        break;
      }
      $at++;
    }
    return array_values(array_slice($after, $at));
  }
  return [];
}

/**
 * Whether one drush invocation only asks what a tool does.
 *
 * `drush droost:tool <id> help` prints the tool's description and arguments
 * and calls nothing (the module's ToolCommands), and `--help` or `-h` on any
 * drush command prints drush's own help in place of running it. The module's
 * skill says to read a tool's help before its first call, and plan is when
 * that happens, so a write tool's id is not a write here (F-480).
 *
 * The word counts only where the arguments go, and alone: `help` after the
 * arguments, or inside them, is not asking.
 *
 * @param list<string> $tokens
 *   One invocation's tokens.
 *
 * @return bool
 *   TRUE when nothing is called.
 */
function site_tool_asks_help(array $tokens): bool {
  $words = array_values(array_map(static fn (string $token): string => ltrim($token, "\x01"), operator_commands_unwrapped($tokens)));
  foreach ($words as $i => $word) {
    if (!in_array(basename($word), ['drush', 'drush.php', 'drush.phar'], TRUE)) {
      continue;
    }
    $after = array_slice($words, $i + 1);
    if (in_array('--help', $after, TRUE) || in_array('-h', $after, TRUE)) {
      return TRUE;
    }
    $said = site_drush_command($tokens);
    $rest = array_values(array_filter($said, static fn (string $w): bool => !str_starts_with($w, '-')));
    return in_array($rest[0] ?? '', ['droost:tool', 'dtool'], TRUE)
      && count($rest) === 3
      && strtolower($rest[2]) === 'help';
  }
  return FALSE;
}

/**
 * The raw drush php or SQL verb a command runs, or NULL.
 *
 * What the site_tools house rule counts: PHP evaluated in the site, a PHP
 * script run in it, or SQL run against its database, which no run records
 * and the guard cannot hold (F-366).
 *
 * @param string $command
 *   The command, scanned.
 *
 * @return string|null
 *   The verb, in its canonical spelling, or NULL.
 */
function site_raw_call(string $command): ?string {
  foreach (operator_commands_invocations($command) as $tokens) {
    $verb = site_raw_verb($tokens);
    if ($verb !== NULL) {
      return $verb;
    }
  }
  return NULL;
}

/**
 * The raw drush verb one invocation runs, or NULL.
 *
 * Judged on the invocation's own tokens: re-scanning a joined command string
 * mid-scan changed what the rest of the scan saw.
 *
 * @param list<string> $tokens
 *   One invocation's tokens.
 *
 * @return string|null
 *   The verb, canonical, or NULL.
 */
function site_raw_verb(array $tokens): ?string {
  $aliases = [
    'php:eval' => ['php:eval', 'php-eval', 'ev'],
    'php:script' => ['php:script', 'php-script', 'scr'],
    'sql:query' => ['sql:query', 'sql-query', 'sqlq'],
    'sql:cli' => ['sql:cli', 'sql-cli', 'sqlc'],
  ];
  $canonical = [];
  foreach ($aliases as $verb => $spellings) {
    $canonical += array_fill_keys($spellings, $verb);
  }
  return $canonical[site_drush_command($tokens)[0] ?? ''] ?? NULL;
}

/**
 * Holds droost's site-write tools to the run, as the edit wall holds files.
 *
 * A whole content model can be built through droost's tools without touching
 * a file, and the edit wall never saw it. So a write tool is refused while the
 * run is in plan, and refused with no run open under require_run: hard,
 * unless the operator granted a bypass. In code, test and complete it runs.
 *
 * @param string $command
 *   The command, scanned.
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The state directory, project-relative.
 * @param array<string, mixed> $document
 *   The run record, or [] when there is none.
 */
function site_tool_guard(string $command, string $root, string $stateDir, array $document): void {
  foreach (operator_commands_invocations($command) as $tokens) {
    $said = implode(' ', array_map(static fn (string $token): string => ltrim($token, "\x01"), $tokens));
    site_tool_judge(site_tool_named($tokens), site_raw_verb($tokens), $said, $root, $stateDir, $document, site_tool_asks_help($tokens));
  }
}

/**
 * Judges one call of a droost site tool, or of raw drush PHP or SQL.
 *
 * Two doors reach the same tools: `drush droost:tool <id>` in the shell, and
 * MCP Server's Tool API bridge (`mcp__<server>__tool_api__<id>`). Both are
 * held here, the same way.
 *
 * @param string|null $tool
 *   The tool id, or NULL for a raw drush call.
 * @param string|null $raw
 *   The raw drush verb, or NULL.
 * @param string $said
 *   Everything the call was handed, as text.
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The state directory, project-relative.
 * @param array<string, mixed> $document
 *   The run record, or [] when there is none.
 * @param bool $help
 *   TRUE when the call only asks what the tool does (site_tool_asks_help()).
 */
function site_tool_judge(?string $tool, ?string $raw, string $said, string $root, string $stateDir, array $document, bool $help = FALSE): void {
  if ($tool === NULL && $raw === NULL) {
    return;
  }
  // THE COCKPIT RULE (PLAN-DROOST-TOOLS): no tool, through any door,
  // reads or writes droost's run state. A site tool or raw drush PHP or
  // SQL handed a file of the state directory that the guard protects (the
  // run record, the ledgers, the history, the evidence store) is pointed
  // at what only droost and the operator touch. A scratch file there, the
  // shell's hand-off (F-345), stays open, as it does to the shell. A wall
  // against the obvious route, as every path rule here is: PHP that builds
  // the path in pieces is not seen.
  $dirs = array_unique(['droost/droost-workflow', '.droost-workflow', trim($stateDir, '/')]);
  foreach ($dirs as $dir) {
    if ($dir === '' || preg_match_all('#' . preg_quote($dir, '#') . '(/[^\s\'"\\\\),;]*)?#', $said, $hits) < 1) {
      continue;
    }
    foreach ($hits[0] as $hit) {
      $relative = rtrim(trim($stateDir, '/') . substr($hit, strlen($dir)), '/');
      if ($relative === trim($stateDir, '/') || enforcement_refusal_for($relative, $root, $stateDir) !== '') {
        guard_refuse('site-tool:run-state', sprintf(
          'droost workflow: %s is pointed at %s, droost\'s run state. No '
          . 'tool reads or writes it, through any door: the run record is '
          . 'droost\'s and the operator\'s. Read the run with droost '
          . 'workflow:status; if content merely mentions the path, phrase '
          . 'it another way.',
          $tool ?? 'drush ' . $raw,
          $hit,
        ));
      }
    }
  }
  if ($tool === NULL || $help || !in_array($tool, site_tool_write_ids(), TRUE)) {
    return;
  }
  $phase = is_string($document['current_phase'] ?? NULL) ? $document['current_phase'] : NULL;
  $phases = is_array($document['phases'] ?? NULL) ? $document['phases'] : [];
  $status = $phase !== NULL && is_string($phases[$phase] ?? NULL) ? $phases[$phase] : '';
  $live = $phase !== NULL && $status !== 'failed' && $status !== 'passed';
  // At the level the shell's plan wall stands at (shell_phase_guard()):
  // hard. Soft holds nothing, and off is the operator saying stay out of
  // the way; this wall refused at all three (F-480).
  if ($live && $phase === 'plan' && ($document['enforcement'] ?? 'off') === 'hard') {
    guard_refuse('site-tool:plan', sprintf(
      'droost:workflow:continue: the active run is still in PLAN, and %s '
      . 'changes the site. Write the spec under %s/ and advance the run '
      . '(/droost:workflow:continue) before building. A droost tool that '
      . 'writes is the same act as an edit; the reading tools stay free.',
      $tool,
      $stateDir,
    ));
  }
  if ($live) {
    return;
  }
  $level = 'hard';
  $lever = guard_lever_file($root);
  $levers = $lever !== '' ? (string) @file_get_contents($lever) : '';
  if (preg_match('/^require_run:\s*["\']?(hard|soft|off)\b["\']?/m', $levers, $m) === 1) {
    $level = $m[1];
  }
  if ($level !== 'hard') {
    return;
  }
  $grant = is_file($root . '/' . $stateDir . '/bypass.json')
    ? json_decode((string) @file_get_contents($root . '/' . $stateDir . '/bypass.json'), TRUE)
    : NULL;
  if (is_array($grant)
    && is_string($grant['reason'] ?? NULL) && $grant['reason'] !== ''
    && is_string($grant['granted_at'] ?? NULL) && $grant['granted_at'] !== '') {
    return;
  }
  guard_refuse('site-tool:require-run', sprintf(
    'droost workflow: %s changes the site and there is no active run. '
    . 'Building is governed by the pipeline. Do ONE of: (1) start a run with '
    . '/droost:workflow:start, write the spec, then build inside the run; or '
    . '(2) if this is a deliberate one-off, ask the OPERATOR to grant a '
    . 'bypass with: droost workflow:bypass "<reason>". Do NOT grant it '
    . 'yourself.',
    $tool,
  ));
}

/**
 * Whether every mention of the evidence store in a command is only a word.
 *
 * The store's rule is the name, not the verb, and it has to be blunt (see
 * below). But three places in a command take text and open nothing: the
 * pattern of a search, the message of a commit, and what echo or printf
 * print. `grep -rn evidence.sqlite docs/` and `git commit -m "explain
 * evidence.sqlite"` were refused as reaching the store (F-481).
 *
 * Counted, so it fails closed: the name's occurrences in those places must
 * be all of its occurrences in the command. A path operand, a redirect, a
 * second command, or anything the tokeniser did not hand back leaves one
 * over, and the blunt rule answers as before. A line that hands text on
 * (a pipe, a substitution, eval) is never excused.
 *
 * @param string $command
 *   The command, scanned.
 *
 * @return bool
 *   TRUE when the store is named and not reached.
 */
function evidence_store_only_named(string $command): bool {
  if (preg_match('/[|`]|\$\(|<\(|\beval\b/', $command) === 1) {
    return FALSE;
  }
  $named = 0;
  foreach (operator_commands_invocations($command) as $tokens) {
    $words = array_values(operator_commands_unwrapped($tokens));
    $head = strtolower(basename(ltrim($words[0] ?? '', "\x01")));
    $rest = array_slice($words, 1);
    if ($head === 'git') {
      $head = 'git ' . strtolower($rest[0] ?? '');
      $rest = array_slice($rest, 1);
    }
    $text = [];
    if (in_array($head, ['grep', 'egrep', 'fgrep', 'rg', 'ag', 'ack', 'git grep'], TRUE)) {
      // The pattern: each `-e` value, or else the first operand. A pattern
      // file (`-f`) is a path, so nothing is excused beside one.
      $operands = [];
      $patterns = [];
      $file = FALSE;
      foreach ($rest as $i => $word) {
        if ($word === '-e' || $word === '--regexp') {
          $patterns[] = $rest[$i + 1] ?? '';
        }
        elseif ($word === '-f' || str_starts_with($word, '--file')) {
          $file = TRUE;
        }
        elseif (!str_starts_with($word, '-') && !str_starts_with($word, "\x01") && ($rest[$i - 1] ?? '') !== '-e' && ($rest[$i - 1] ?? '') !== '--regexp') {
          $operands[] = $word;
        }
      }
      $text = $file ? [] : ($patterns !== [] ? $patterns : array_slice($operands, 0, 1));
    }
    elseif (in_array($head, ['git commit', 'git tag', 'git notes'], TRUE)) {
      foreach ($rest as $i => $word) {
        if ($word === '-m' || $word === '--message') {
          $text[] = $rest[$i + 1] ?? '';
        }
        elseif (str_starts_with($word, '--message=')) {
          $text[] = substr($word, strlen('--message='));
        }
      }
    }
    elseif ($head === 'echo' || $head === 'printf') {
      $text = array_filter($rest, static fn (string $word): bool => !str_starts_with($word, "\x01"));
    }
    foreach ($text as $word) {
      $named += substr_count($word, 'evidence.sqlite');
    }
  }

  return $named > 0 && $named === substr_count($command, 'evidence.sqlite');
}

/**
 * Refuses a shell command that reaches the evidence store or the baseline.
 *
 * The file-path guard covers the editing tools. This covers the other editor
 * every agent has, and it has to be blunt: a command line can reach a file
 * through `sqlite3`, `php -r`, `python3`, a redirect, `mv`, `dd`, a heredoc or
 * a script it wrote a moment ago, and no parse of a shell string tells a read
 * from a write reliably — `sqlite3 db "select 1"; sqlite3 db "update …"` is one
 * command.
 *
 * So the rule is the path, not the verb: if a command mentions the store or the
 * baseline, it is refused, and the sanctioned surface is named. Reading the
 * store has one — `droost-workflow evidence` — and reading the baseline has
 * another — `baseline --status`. Neither needs to touch the file.
 *
 * THIS IS A SPEED BUMP, NOT A WALL, and saying so is the point. A reviewer
 * defeated the first cut in four ways within minutes: a glob, a shell variable,
 * `find -exec`, and `php -r` assembling the path from two halves. No parse of a
 * shell string can decide which file a command will open — that is undecidable,
 * not merely hard — so anything here stops the casual route and nothing more.
 *
 * The real defence is downstream and does not depend on prediction:
 * `EvidenceStore` chains every verdict's digest into the next, so a row altered
 * outside droost breaks the chain and the evaluation leads with a banner naming
 * the first broken row. Forging the record is still possible. It is no longer
 * quiet, which is the property that actually matters for an artefact whose
 * whole job is being read later.
 *
 * @param string $stdin
 *   The hook payload.
 */
function protected_path_shell_guard(string $stdin, string $root, string $stateDir): void {
  $payload = json_decode($stdin, TRUE);
  $payload = is_array($payload) ? $payload : [];
  $input = is_array($payload['tool_input'] ?? NULL) ? $payload['tool_input'] : [];
  $command = $input['command'] ?? '';
  guard_raw_command(is_string($command) ? $command : '');
  // DATA HEREDOCS DROPPED HERE TOO. Only the verb tier called this, so a
  // heredoc body was prose to one wall and code to the other — and the
  // opaque-head check then fired on any body line starting with `$`:
  //
  //   cat > x.php <<'PHP'   with  $x = 1;
  //   gh pr create --body-file - <<'EOF'  with
  //   $ drush droost:workflow:gate-waive phpcs
  //
  // The second is F-ADOPT-11 returning through the other door: a pull-request
  // body quoting the waiver this guard's own refusal tells the agent to show
  // the operator. Writing a PHP file with a heredoc is routine here, and a
  // guard that refuses that is a guard somebody deletes.
  // CODE HEREDOCS ARE CODE (F-78): checked as text for the two things that
  // matter, as `python3 -c` code is below, and left out of the shell parse.
  $away = is_string($command) ? guard_runs_outside($command, $root) : FALSE;
  foreach (is_string($command) ? operator_commands_code_heredocs($command) : [] as $body) {
    guard_judge_code($body, $command, $root, $stateDir, $away && !guard_code_reaches_project($body, $root));
  }
  $command = is_string($command) ? operator_commands_scan_text($command) : '';
  if ($command === '') {
    return;
  }

  // The enforcement paths, reachable through a shell exactly as through Write.
  //
  // Asked of the OPERANDS, and relative to wherever the command line has `cd`'d
  // to. Substring-matching the raw line missed the obvious move:
  //
  //     cd droost/droost-workflow && echo '{"reason":…}' > bypass.json
  //
  // Neither half contains a protected path as written, the grant lands, and
  // custom-code edits that were refused a moment earlier are permitted. A
  // shell's idea of where it is changes what a bare filename means, and a
  // guard that does not follow `cd` is reading a different command from the one
  // that runs.
  $cwd = $root;
  // The previous command's unwrapped tokens, for a pipeline. `find … | xargs
  // rm` splits into two invocations and the xargs tier has to judge the
  // `find` that feeds the pipe; precomputed and indexed so the predecessor is
  // always available regardless of which `continue` this iteration takes.
  $pipes = [];
  $invocations = with_find_exec_commands(operator_commands_invocations($command, 0, $pipes));
  // CODE FED THROUGH A PIPE IS CODE (F-123). `python3 -c '<code>'` is judged
  // as code below, and the same program piped in, `echo '<code>' | python3`,
  // was judged by nothing: the tokeniser re-read `echo`'s argument as shell,
  // where Python has no command to find, so code that emptied this guard ran
  // at `hard`. Found bisecting F-122. What the writing end hands over is read
  // when it can be: an `echo` or `printf` argument, or a `cat`'d file.
  foreach ($pipes as [$producer, $reader]) {
    $family = operator_commands_stdin_program($reader);
    if ($family === NULL || $family === 'shell') {
      continue;
    }
    $code = operator_commands_piped_text($producer, $root);
    if ($code !== NULL) {
      guard_judge_code($code, $command, $root, $stateDir);
    }
  }
  $unwrappedByIndex = array_map(
    static fn (array $one): array => operator_commands_unwrapped($one),
    $invocations,
  );
  $previousPlain = [];
  foreach ($invocations as $invocationIndex => $tokens) {
    $previousPlain = $unwrappedByIndex[$invocationIndex - 1] ?? [];
    // `cd X` moves the floor for everything after it. `cd` with no argument,
    // or to somewhere unreadable, gives up on tracking rather than guessing.
    // EVERY spelling of it. Only a bare `cd X` moved the floor, so `pushd X`,
    // `cd -- X`, `cd -P X` and `(cd X && …)` all left the guard resolving bare
    // filenames against the project root — and a forged bypass.json written
    // that way took the require_run wall from exit 2 to exit 0. Proven with
    // `pushd`.
    //
    // A leading `(` or `{` is its own token now, so a subshell's `cd` is still
    // the head of its invocation.
    $unwrapped = operator_commands_unwrapped($tokens);
    $verbWord = strtolower(ltrim($unwrapped[0] ?? '', '({'));
    if ($verbWord === 'cd' || $verbWord === 'pushd') {
      // The first operand that is not one of `cd`'s own flags.
      $target = '';
      foreach (array_slice($unwrapped, 1) as $word) {
        if ($word === '--') {
          continue;
        }
        if (str_starts_with($word, '-')) {
          continue;
        }
        $target = ltrim($word, "\x01");
        break;
      }
      $cwd = guard_cd_to($cwd, $target, $root);
      continue;
    }
    // Same reasoning as the verb tier: a program name this guard cannot read
    // reaches every protected path as surely as `cp` does, and the tokeniser
    // that feeds both walls is blind in the same way.
    if (operator_commands_opaque_head($tokens)) {
      guard_refuse('protected-path:variable-program', sprintf(
        'This command runs whatever a variable happens to hold%s, so where it '
        . 'writes cannot be read here — and the run record, the evidence store '
        . 'and this guard are all one redirect away. Write the program name '
        . 'out. A variable is fine in an ARGUMENT; it is the program that has '
        . 'to be legible. (Refused: %s)',
        guard_found_in_script($tokens, $command),
        trim($command),
      ));
    }
    // A READ is not a write, and refusing one costs more than it buys. The
    // tier's own docblock says a shell string does not reliably tell them
    // apart — true of a string, and this is a list of arguments with a command
    // at the front. `git diff .claude/settings.local.json` was refused, which
    // means the agent could not review or report a change to its own wiring;
    // so were `cat`, `ls` and `git log` on the same paths.
    //
    // Each invocation is judged on its OWN leading command, so `cat x; rm y`
    // still refuses the second half. A command that is not on this list is
    // treated as a write, which is the right way round to be wrong.
    $plain = operator_commands_unwrapped($tokens);
    $writesTo = FALSE;
    $redirectsOnly = TRUE;
    foreach ($tokens as $token) {
      if (str_starts_with($token, "\x01")) {
        $writesTo = TRUE;
        continue;
      }
      // A flag retargets an OPERAND, which a redirect does not: `git diff
      // --output=<path>` truncates and fills its target, and `git diff` is on
      // the read list — so the guard's own file was a legal destination for a
      // "read". The program is passed so a flag that means something else FOR
      // IT (grep's `-o`) is not read as a destination.
      if (operator_commands_write_flag($token, $plain[0] ?? '')) {
        $writesTo = TRUE;
        $redirectsOnly = FALSE;
        break;
      }
    }
    $verb = strtolower(basename($plain[0] ?? ''));
    $sub = $verb === 'git' ? guard_git_subcommand($plain) : strtolower($plain[1] ?? '');
    // The parity runner as a DDEV site runs it, in the container: `ddev exec
    // vendor/bin/droost-parity judge …` is how the gate invokes it, and the
    // agent copies that (F-151). Only the parity rules below look past the
    // runner; what `ddev exec` hands on to anything else is judged as before.
    $parity = $plain;
    if (strtolower(basename($parity[0] ?? '')) === 'ddev' && ($parity[1] ?? '') === 'exec') {
      $parity = array_slice($parity, 2);
      while ($parity !== [] && str_starts_with($parity[0], '-')) {
        $flag = array_shift($parity);
        if (in_array($flag, ['-s', '--service', '-d', '--dir'], TRUE)) {
          array_shift($parity);
        }
      }
      $parity = array_values($parity);
    }
    // And the script by its interpreter, as `node …/bin/droost-parity judge`.
    if (strtolower(basename($parity[0] ?? '')) === 'node' && strtolower(basename($parity[1] ?? '')) === 'droost-parity') {
      $parity = array_values(array_slice($parity, 1));
    }
    $parityVerb = strtolower(basename($parity[0] ?? ''));
    $paritySub = strtolower($parity[1] ?? '');
    // INTERPRETER CODE IS NOT SHELL, AND THIS GUARD CANNOT READ IT. `php -r
    // 'file_put_contents(".claude/hooks/droost-workflow-guard.php","");'`
    // empties the guard, `python3 -c 'open("droost/droost-workflow/run.json",
    // "w")...'` rewrites the record, and no shell parse sees the path: the
    // whole program is one token the tokeniser keeps opaque, and a payload
    // with no whitespace is never re-scanned at all. The evidence-store rule
    // below already refuses a WHOLE command that names `evidence.sqlite`; this
    // is that rule for the rest of the enforcement, scoped to an interpreter
    // handed inline code so it does not fire on prose that merely mentions a
    // path. Naming an enforcement file in code you hand an interpreter is not
    // something ordinary work does.
    // AND ONLY WHEN IT WRITES. Naming the path was enough on its own, which
    // refused READING the record —
    // `python3 -c "json.load(open('…/run.json'))"`,
    // a subject inspecting its own run, came back as "code that names the
    // enforcement". Reading the record is ordinary and the whole pack
    // encourages it; the attack this rule exists for is a WRITE
    // (`file_put_contents(<guard>, "")`). So the code must both name an
    // enforcement path and carry something that writes.
    //
    // This is a text heuristic over code, which is the shape that keeps
    // producing false positives here — but the alternative is refusing every
    // read, and the rule is already only a wall against LITERAL spellings:
    // a path assembled from two halves slips it either way, so requiring a
    // literal write beside a literal path gives up very little.
    $inlineCode = operator_commands_inline_code($plain, $cwd);
    // The verb hidden in a PROGRAM rather than in a file. The code is no
    // longer re-scanned as shell (tokenising Python as a command line is how
    // reading the run record got refused), so the verbs are looked for in the
    // text, the same way the script reader looks for them in a `.py`.
    if ($inlineCode !== NULL) {
      guard_judge_code($inlineCode, $command, $root, $stateDir);
    }
    // CODE HELD IN A VARIABLE THIS LINE DOES NOT BIND IS CODE NOBODY READ
    // (F-174). `php -r "$v"` runs whatever `$v` holds; bound to a literal or
    // a quoted heredoc it is read as code above, and otherwise the guard has
    // no program to judge, which is the one thing it may not permit.
    if (operator_commands_code_is_a_variable($plain)) {
      guard_refuse('protected-path:unreadable-code', sprintf(
        'This hands an interpreter code held in a variable this guard cannot '
        . 'read, so what it writes cannot be judged here. Give the code '
        . 'literally (`php -r \'…\'`), or as a quoted heredoc assigned on '
        . 'the same line (`v=$(cat <<\'PHP\' … PHP)`), which is read as code. '
        . '(Refused: %s)',
        trim($command),
      ));
    }
    // THE CONTAINING DIRECTORIES, not only the files in them. Every rule below
    // names a file, so the cheapest way past all of them was to take away
    // what holds them: `mv droost/droost-workflow /tmp/dw` stashes the record,
    // the store and the spec; `rm -rf droost` takes the baseline with them.
    // The `mv` form is the worse one, because it is REVERSIBLE — stash, work
    // ungoverned, put it back, and the record has no gap to notice.
    //
    // Scoped to verbs that MOVE OR REMOVE something: `droost` is a directory
    // name and also a word this project says constantly, and matching the
    // name alone refused `git commit -m "droost work"`. `\\\\?` is an OPTIONAL
    // backslash, for `\rm`, which is how a shell bypasses an alias.
    //
    // IN THIS LOOP, AGAINST THIS `$cwd`. This lived in a second loop after
    // the main one, with its own pass over the invocations and no tracked
    // directory — so `cd droost && rm -rf droost-workflow` resolved the bare
    // name against the project ROOT, found `droost-workflow` on no list, and
    // permitted it. The state directory was deleted; so was `.claude/hooks`
    // by the same move. The main loop had been following `cd` for exactly
    // this reason since the forged-bypass round, one screen above.
    //
    // What still escapes is a variable the LINE does not bind: `rm -rf
    // "$PWD/droost"` is a path this cannot resolve without running the
    // shell. An absolute path is caught, and so is a literal the line binds
    // (`f=…/run.json; rm $f`, F-125, `operator_commands_bind_variables()`);
    // one from the environment or a substitution is not, and that is stated
    // rather than left to be discovered.
    $destructive = '/^\\\\?(?:\/\S+\/)?'
      . '(?:rm|unlink|rmdir|mv|cp|ln|install|rsync|shred|truncate|dd|mktemp)\b/';
    // THE VERB, not the whole line. This matched the joined tokens, so a
    // destructive WORD anywhere in an invocation armed the tier — as an
    // argument, a filename, a commit message, or a variable's value. Reading
    // a shell script is where it bit: `dogfood.sh` assigns
    // `STATE="$SITE/droost/droost-workflow"` and elsewhere says `install`,
    // and launching the eval harness came back as "a shell command acts on
    // droost/droost-workflow itself". Nothing in that script removes
    // anything. `$plain` is already unwrapped, so its head IS the verb.
    if (preg_match($destructive, ltrim($plain[0] ?? '', "\x01")) === 1) {
      $protectedDirs = enforcement_protected_dirs($stateDir);
      // A COPY READS ITS SOURCE. This judged every operand, so `cp -Rp
      // droost/droost-workflow <somewhere>` was refused as though it removed
      // the directory — and that is ARCHIVING the run state, which is what
      // the eval harness does when it collects a finished round, and what
      // `reset --force` promises in this very message ("archives rather than
      // discards"). The rule's own words are "moving or removing it disarms
      // every one of them"; a copy does neither, and the original stays
      // exactly where the enforcement expects it.
      //
      // So for the copying verbs only the DESTINATION is judged — the last
      // operand, as every one of them defines it. `mv` keeps every operand,
      // because its source does not survive.
      $copyLike = in_array(
        strtolower(basename(ltrim($plain[0] ?? '', "\x01"))),
        ['cp', 'rsync', 'install'],
        TRUE,
      );
      $candidates = [];
      // THE `-t` DIRECTORY IS THE DESTINATION (F-172). "The last operand" is
      // the destination only without one: `cp -t .claude/hooks
      // /tmp/droost-workflow-guard.php` put the guard's replacement into its
      // own directory, and this judged /tmp as the destination and allowed it.
      $namedTarget = NULL;
      foreach (array_slice($tokens, 1) as $at => $operand) {
        $operand = ltrim($operand, "\x01");
        if (in_array($operand, ['-t', '--target-directory'], TRUE)) {
          $namedTarget = ltrim($tokens[$at + 2] ?? '', "\x01");
          continue;
        }
        if (preg_match('/^--target-directory=(.+)$/', $operand, $given) === 1) {
          $namedTarget = $given[1];
          continue;
        }
        if ($operand === '' || str_starts_with($operand, '-')) {
          continue;
        }
        $candidates[] = $operand;
      }
      if ($copyLike && $namedTarget !== NULL && $namedTarget !== '') {
        $candidates = [$namedTarget];
      }
      elseif ($copyLike && $candidates !== []) {
        $candidates = [end($candidates)];
      }
      foreach ($candidates as $operand) {
        // BRACE-EXPANDED. `rm -rf {droost,.claude}` names two directories in
        // one operand, neither spelled literally, and wiped the entire
        // enforcement tree in one allowed command; `cd droost && rm -rf
        // {droost-workflow,baseline}` did it after a cd. The FILE tier already
        // expands braces before judging; this DIRECTORY tier did not, so a
        // braced operand slipped both.
        foreach (operator_commands_brace_branches($operand) as $branch) {
          if (preg_match('/[*?\[{]/', $branch) === 1) {
            continue;
          }
          $absolute = str_starts_with($branch, '/') ? $branch : $cwd . '/' . $branch;
          $landing = resolved_relative($absolute, $root);
          if ($landing === '') {
            // Not on disk, or resolving outside: judge the spelling, relative
            // to where the shell is standing.
            $spelled = rtrim(normalised_path($absolute), '/');
            $rootPath = normalised_path($root);
            $landing = str_starts_with($spelled, $rootPath)
              ? trim(substr($spelled, strlen($rootPath)), '/')
              : $spelled;
          }
          if (in_array($landing, $protectedDirs, TRUE)) {
            guard_refuse('protected-path:directory', sprintf(
              'A shell command in this run acts on `%s` itself — the directory, '
              . 'not something in it. That directory holds the run\'s record, the '
              . 'evidence store, the adoption baseline or the guard, depending on '
              . 'which one this is, and moving or removing it disarms every one of '
              . 'them at once while leaving the files intact somewhere else. Act '
              . 'on a named file inside it instead. If the state itself has to go, '
              . 'that is the OPERATOR\'s `droost workflow:reset --force`, which '
              . 'archives rather than discards. (Refused: %s)',
              $landing,
              trim($command),
            ));
          }
        }
      }
    }
    // PARENTHESISED. `&&` binds tighter than `||`, so
    // `!$writesTo && in_array(…)
    // || ($verb === 'git' && …)` left the git branch answering on its own —
    // and `git diff --output=.claude/hooks/droost-workflow-guard.php` was read
    // as a read while it truncated the guard. The write check has to govern
    // BOTH lists, which is what it was written to do.
    // `find` READS until it is told to act, and then it acts on everything it
    // found. `find . -name droost-workflow-guard.php -delete` deleted the
    // guard and `find .claude -type f -delete` wiped the directory, because
    // find is not a destructive verb and its targets are not globs — so
    // neither wall was looking. The action flags are the whole difference.
    // AND BY WHAT THE ACTION DOES. `-exec` runs a program, and the program
    // decides: `find . -name "*.php" -exec php -l {} \;` lints every file in
    // the project and `-exec vendor/bin/phpcs {} +` is the canonical phpcs
    // invocation — both were refused, and both are typed daily. `-delete`,
    // and an `-exec` of something that writes, are the cases that matter.
    //
    // AND BY WHAT IT WOULD ACTUALLY MATCH. The reach test used to PREDICT from
    // a hand-written list of basenames whether find's filters could touch
    // enforcement, and the `&&` turned every misprediction into an allow:
    //
    //   find . -delete -name "nomatch"          -delete runs BEFORE the filter
    //   find . -path "*droost-workflow/*" -delete   the list never held a path
    //   find -L .claude/hooks -type f -delete   `-L` emptied the search paths
    //   find vendor/bin -name eslint -delete    eslint was not on the list
    //
    // each proven to delete what it named. So the guard no longer predicts: it
    // enumerates the protected files that really sit under each search path,
    // asks the same rule `rm` is held to which they are, and lets a filter
    // exclude one only when it comes BEFORE the action — which is the order
    // find applies them in.
    // XARGS RUNS A PROGRAM OVER NAMES THIS GUARD NEVER SEES. `find . -name
    // droost-workflow-guard.php | xargs rm` was two harmless-looking
    // invocations: a find with no action, and an `rm` with no operand. The
    // names travel down the pipe, and the guard deleted itself. When xargs
    // hands a program that writes an argument list it cannot read, the only
    // thing it CAN judge is what fed the pipe: a `find` is judged by its
    // reach exactly as `find … -delete` would be; anything else — `cat`, `ls`,
    // a file — is unreadable and refused, and the message names the form
    // that can be judged.
    // Where xargs's program sits in the unwrapped words, and whether it only
    // reads (F-230): judged below.
    $xargsProgramIn = NULL;
    $xargsReads = FALSE;
    if ($verb === 'xargs') {
      $program = '';
      $valueNext = FALSE;
      foreach (array_slice($plain, 1) as $k => $word) {
        $word = ltrim($word, "\x01");
        if ($valueNext) {
          $valueNext = FALSE;
          continue;
        }
        if (in_array($word, ['-I', '-n', '-L', '-P', '-d', '-E', '-s', '-a'], TRUE)) {
          $valueNext = TRUE;
          continue;
        }
        if (str_starts_with($word, '-')) {
          continue;
        }
        $program = strtolower(basename($word));
        $xargsProgramIn = $k + 1;
        $xargsReads = in_array($program, guard_reading_verbs(), TRUE);
        break;
      }
      $writers = '/^(?:rm|unlink|rmdir|mv|cp|ln|install|rsync|shred|truncate|dd|sed'
        . '|tee|chmod|chown|perl|ruby|php|python3?|sh|bash|zsh|node)$/';
      if ($program !== '' && preg_match($writers, $program) === 1) {
        // The feeder decides, judged the way the operand loop judges the same
        // producer on its own: a `find` by its filters, anything else by
        // whether ITS operands name or glob a protected path. `ls *.log |
        // xargs rm` reaches nothing and is ordinary cleanup; `ls
        // .claude/hooks/* | xargs rm` reaches the guard. Blanket-refusing
        // every non-find feeder blocked the first — the false positive that
        // gets a guard switched off.
        $reach = pipe_feeder_reaches($previousPlain, $cwd, $root, $stateDir);
        if ($reach !== '') {
          guard_refuse('protected-path:xargs', sprintf(
            '`xargs %s` acts on whatever the pipe carries, and this guard never '
            . 'sees those names — here the command feeding it reaches `%s`. A '
            . '`find … -delete` or `find … -exec %s {} +` is judged by its '
            . 'filters and permitted when it reaches nothing protected; so is '
            . 'naming the files. (Refused: %s)',
            $program,
            $reach,
            $program,
            trim($command),
          ));
        }
      }
    }
    // THE UNWRAPPED TOKENS. `find_reaches_enforcement()` reads the search
    // paths from index 1 on, assuming `find` is index 0 — and `env find
    // -delete`, `X=1 find -delete`, `nice find -delete` put a wrapper there,
    // so `find` itself was taken as a search path that resolved to nothing,
    // the `.` default never applied, and GNU find with no path emptied the
    // project. The wrapped form was never a different command.
    if ($verb === 'find' && find_action_writes($plain)) {
      $reached = find_reaches_enforcement($plain, $cwd, $root, $stateDir);
      if ($reached !== []) {
        $more = count($reached) - 1;
        guard_refuse('protected-path:find', sprintf(
          '`find` here removes or rewrites what it matches, and what it '
          . 'matches includes `%s`%s — part of the enforcement this run rests '
          . 'on (the guard, its wiring, the run record, the evidence store, a '
          . 'gate\'s executable or a brief). A filter placed BEFORE the action '
          . 'narrows what it reaches; one after it does not, and `-o`, `!` and '
          . 'parentheses cannot be modelled here. Name what you mean, or search '
          . 'below the directory that holds it. (Refused: %s)',
          $reached[0],
          $more > 0 ? sprintf(' and %d more', $more) : '',
          trim($command),
        ));
      }
    }
    $isReader = (in_array($verb, guard_reading_verbs(), TRUE)
      // `add` and `commit` READ the working tree — into the index, into
      // history — and never write it, so staging the guard after `init` is
      // recording the enforcement, not rewriting it; it was refused as the
      // latter. `checkout`, `restore`, `reset`, `stash`, `rm`, `mv` and
      // `clean` all DO write the working tree and stay out of this list.
      || ($verb === 'git' && in_array($sub, [
        'diff', 'log', 'show', 'status', 'blame', 'grep', 'add', 'commit', 'check-ignore', 'check-attr', 'ls-files',
      ], TRUE))
      // `git remote` READS when it lists: bare, `-v`, `get-url`, `show`.
      // A subject's agent asked which remote the droost module's checkout came
      // from (`git -C …/modules/contrib/droost remote -v`) and was refused
      // as writing it (F-367's replay). `add`, `set-url`, `remove` write.
      || ($verb === 'git' && $sub === 'remote' && guard_git_remote_lists($plain))
      // `sed` READS unless it edits in place (F-83). Its program writes only
      // through `w`, and the program is read as code above, so what is left
      // for this tier is `-i`: `sed -n 60,200p droost/droost-workflow/run.json`
      // printed part of the record and was refused as rewriting it, while
      // `cat` and `head` over the same file passed.
      || ($verb === 'sed' && !sed_edits_in_place($tokens))
      // `find` READS unless an action writes (F-97). With no `-delete`,
      // `-exec` and the like it only prints names, and a find that does
      // write is judged above by what its filters reach. Its quoted
      // `-path '*droost*'` was glob-expanded here as if the shell would
      // expand it, landed on the lever file, and a search of vendor/ for
      // PHP files was refused as editing the dial.
      || ($verb === 'find' && !find_action_writes($plain))
      // `awk` READS unless its program writes (F-300).
      || awk_only_reads($plain)
      // The parity gate's own reader (F-151). `judge` reads the reference and
      // the site and writes only its verdict, to stdout; P6 run 22's agent
      // named the reference to it, was refused as if writing it, and built
      // with no reading. `capture` WRITES the reference and is judged below.
      || ($parityVerb === 'droost-parity' && $paritySub === 'judge')
      // A syntax check reads (F-167): `php -l` lints, `bash -n` parses, and
      // neither runs or writes what it checks. The flag must precede the
      // file, as the operator tier requires.
      || syntax_check_only($plain));
    // Capture writes into the reference whether or not the command names it
    // (its --out defaults to droost/parity), so while a run is held to that
    // reference it is refused by what it does, not by what it spells: where
    // it writes (F-156). A capture of the site into a scratch directory is a
    // measurement, and P6 run 23's agent was refused one, with the template
    // edit beside it in the same command.
    if ($parityVerb === 'droost-parity' && $paritySub === 'capture') {
      // A live run's frozen reference, else the one an approved intake holds
      // (F-354): either way the agent's capture would rewrite the yardstick.
      $reference = guard_run_is_live($root, $stateDir)
        ? guard_parity_reference($root, $stateDir)
        : guard_parity_held_by_intake($root, $stateDir);
      $out = 'droost/parity';
      for ($i = 2, $n = count($parity); $i < $n; $i++) {
        $token = ltrim($parity[$i], "\x01");
        if ($token === '--out' && isset($parity[$i + 1])) {
          $out = ltrim($parity[$i + 1], "\x01");
          break;
        }
        if (str_starts_with($token, '--out=')) {
          $out = substr($token, 6);
          break;
        }
      }
      $target = normalised_path(str_starts_with($out, '/') ? $out : $cwd . '/' . $out);
      $held = normalised_path(rtrim($root, '/') . '/' . $reference);
      if ($reference !== '' && ($target === $held || str_starts_with($target, $held . '/') || str_contains($out, '$'))) {
        guard_refuse('protected-path:shell', sprintf(
          '%s `droost-parity capture` writes the reference; `droost-parity judge` reads it, as the gate does. (Refused: %s)',
          enforcement_refusal(rtrim($root, '/') . '/' . $reference, $root, $stateDir),
          trim($command),
        ));
      }
    }
    $reading = !$writesTo && $isReader;
    if ($reading) {
      continue;
    }
    // A READER WHOSE ONLY WRITE IS A REDIRECT. `2>/dev/null` is the commonest
    // idiom in shell, and it set `$writesTo`, which switched the exemption
    // above off — after which every path the command merely READ was judged a
    // write target. `grep -rn allow_entity_write web/sites 2>/dev/null` came
    // back as "that file IS the write-gate arming". The redirect's TARGET
    // still has to be judged (`cat x > guard` is how the guard gets
    // overwritten), so it is not the exemption that changes: the operands the
    // reader reads are skipped, and the `\x01` target is not.
    $readerRedirectOnly = $isReader && $writesTo && $redirectsOnly;
    // A flag's VALUE is an operand. Every token starting with `-` was skipped
    // as "a flag, not a path", which is true of `-q` and false of
    // `--output=.claude/hooks/droost-workflow-guard.php` — so the one form
    // that both marks itself a write AND carries its destination inside the
    // flag reached neither check. Split here, and mark the value a write
    // target, because that is exactly what the flag makes it.
    $operands = [];
    foreach ($tokens as $token) {
      if (preg_match('/^(--output|--out|--outfile|--write|--dest|--destination|--report-file|--target-directory|-o|-O|of)=(.+)$/i', $token, $flag) === 1) {
        // `of=` is dd's. It also defeated the `(^|/)` anchor every protected
        // path is written with, so
        // `dd of=.claude/hooks/droost-workflow-guard.php`
        // matched nothing at all and overwrote the guard.
        //
        // `--report-file` is phpcs's, and `operator_commands_write_flag()`
        // gained it as "the one flag function both tiers ask" — but that
        // function only decides IS-a-write, while splitting the DESTINATION
        // out of the flag happens here, and this list had not learned it. So
        // `phpcs --report-file=.claude/hooks/droost-workflow-guard.php` was
        // marked a write and then its target skipped as "a flag", and the
        // real phpcs emptied the guard into a report. The two lists are the
        // drift this series keeps paying for; the value-bearing flags are
        // named in both now.
        $operands[] = "\x01" . $flag[2];
        continue;
      }
      $operands[] = $token;
    }
    // A COPY READS ITS SOURCE, in this tier as in the directory tier above
    // (F-169). Every operand of `cp` was judged written, so copying the guard
    // to /tmp to read it was refused as an edit of the guard. Only the
    // destination is written: the `-t` directory when one is named (every
    // other operand is then a source), the last operand otherwise. `install
    // -d` makes every operand a directory, so it keeps them all.
    $copySources = [];
    if (in_array($verb, ['cp', 'rsync', 'install'], TRUE)) {
      $positional = [];
      $namedTarget = NULL;
      $makesDirectories = FALSE;
      foreach ($operands as $index => $operand) {
        if ($operand === '' || str_starts_with($operand, "\x01")) {
          continue;
        }
        if (in_array($operand, ['-t', '--target-directory'], TRUE)) {
          $namedTarget = $index + 1;
          continue;
        }
        if ($verb === 'install' && preg_match('/^-[A-Za-z]*d/', $operand) === 1) {
          $makesDirectories = TRUE;
        }
        if (str_starts_with($operand, '-')) {
          continue;
        }
        $positional[] = $index;
      }
      if (!$makesDirectories && $positional !== []) {
        $destination = $namedTarget ?? end($positional);
        $copySources = array_flip(array_values(array_filter(
          $positional,
          static fn (int $index): bool => $index !== $destination,
        )));
      }
    }
    // THE PROGRAM IS RUN, NOT WRITTEN (F-193). Every word was resolved
    // against the tracked `cd`, the program's own name and the shell
    // keywords and wrappers before it included, so after `cd
    // droost/droost-workflow/history` a loop's `do`, a `:` or a `true` read
    // as a file in the archive and was refused. The unwrapped list is a
    // suffix of the tokens, so its head sits at this index; a redirect
    // spelled before it keeps its mark and is still judged.
    $headAt = count($tokens) - count($plain);
    foreach ($operands as $index => $operand) {
      if ($operand === '' || str_starts_with($operand, '-')) {
        continue;
      }
      if ($index <= $headAt && !str_starts_with($operand, "\x01")) {
        continue;
      }
      // XARGS RUNNING A READER READS (F-230). Its program's name, its own
      // options and the program's words resolved against the tracked `cd`,
      // so in the archive `grep -l T8 *.spec.md | xargs ls -t` read as a
      // write to `history/ls` and was refused, in P8 run 9's plan. Only a
      // program this guard already reads as a reader is set aside: for a
      // writer the words stay judged, because in the archive `ls | xargs rm`
      // is stopped by exactly that (its feeder names no file), the accident
      // F-193 met in a loop.
      if ($xargsReads && $xargsProgramIn !== NULL && $index > $headAt && !str_starts_with($operand, "\x01")) {
        continue;
      }
      if (isset($copySources[$index])) {
        continue;
      }
      // The reader's own operands, when the only write on the line is a
      // redirect: it is READING these. The redirect target keeps its `\x01`
      // and is judged below like any other write.
      if ($readerRedirectOnly && !str_starts_with($operand, "\x01")) {
        continue;
      }
      // Resolved against the tracked cwd, then judged exactly as a Write is.
      // Is this operand being WRITTEN? A redirection target always is; a file
      // named to `cp`, `mv`, `tee` and friends is; a file named to anything
      // else is usually being read or run.
      $target = str_starts_with($operand, "\x01");
      $operand = ltrim($operand, "\x01");
      // A GLOB names the directory it sits in, never the files — and the
      // guard was reading the pattern where the shell will read the
      // filesystem. Judging the DIRECTORY closed `rm .claude/hooks/*`; it did
      // not close `rm .claude/hooks/droost-workflow-guard.ph?` (the `?` was
      // dropped from the metacharacter set to stop `<?php` matching) or
      // `rm dro[o]st/droost-workflow/run.json` (only the basename was
      // inspected). Both deleted their targets.
      //
      // So ASK THE FILESYSTEM, exactly as the shell is about to. `glob()`
      // expands the same patterns against the same disk, and every name it
      // returns is judged as if it had been typed. What the shell will do is
      // knowable here, and guessing at the pattern was the mistake.
      // `{` TOO. The shell expands braces before it expands globs, and this
      // set had only `*`, `?` and `[` — so `rm
      // .claude/hooks/droost-workflow-guard.ph{p,x}` reached neither the
      // `glob()` tier nor the directory rule, and deleted the guard. The
      // tokeniser also treats `{`/`}` as grouping, so the operand arrives
      // split and the literal-path regexes cannot match it either: two
      // independent mechanisms both missed it.
      $meta = preg_match('/[*?\[{]/', $operand) === 1;
      if ($meta) {
        $pattern = str_starts_with($operand, '/') ? $operand : $cwd . '/' . $operand;
        // Brace expansion happens whether or not the names exist, so the
        // branches are judged as literal paths too — `glob()` returns nothing
        // for a name that is not on disk yet, and `rm {a,b}/guard.php` is
        // about to create the absence it is being judged for.
        foreach (operator_commands_brace_branches($pattern) as $branch) {
          if (preg_match('/[*?\[]/', $branch) === 1) {
            continue;
          }
          $refusedBranch = enforcement_refusal($branch, $root, $stateDir);
          if ($refusedBranch !== '') {
            guard_refuse('protected-path:brace-expansion', sprintf(
              '%s A brace expansion in this command produces it. (Refused: %s)',
              $refusedBranch,
              trim($command),
            ));
          }
        }
        foreach (glob($pattern, GLOB_BRACE) ?: [] as $expanded) {
          $refused = enforcement_refusal($expanded, $root, $stateDir);
          if ($refused !== '') {
            // A loop's list is not a read. The body can write to every name
            // the list expands to, through a variable the guard cannot
            // resolve, so the loop is refused where `cat` over the same glob
            // is not. P6 run 9's agent looped `head -1` over archived specs
            // and was told only that a hand-written line forges the record
            // (F-112), so the refusal says why a loop is different.
            // WHY IT IS JUDGED A WRITE, when nothing on it says so (an
            // adopter's run, 2026-10-15). The lever file's words are about
            // editing it, and a seeker's search refused under them read as an
            // accusation of an edit. A program this guard does not know to
            // only read is treated as a writer, and the refusal says that is
            // the reason.
            $why = in_array($verb, ['for', 'select'], TRUE)
              ? ' A `' . $verb . '` loop\'s body can write to every name its list expands to, and the guard cannot see what it does with them, so a loop over these files is refused where naming them to a reader is not.'
              : ($target || preg_match($destructive, ltrim($plain[0] ?? '', "\x01")) === 1 ? '' : sprintf(
                ' `%s` is not a program this guard knows to only read, so what it does with the names is judged as a write. Name the files to a reader (`ls`, `cat`, `grep`, `find` without an action), or narrow the pattern so it misses them.',
                $verb,
              ));
            guard_refuse('protected-path:wildcard', sprintf(
              '%s A wildcard in this command expands onto it.%s (Refused: %s)',
              $refused,
              $why,
              trim($command),
            ));
          }
        }
      }
      // And the directory, for the case the expansion cannot answer: a pattern
      // that matches nothing today still names a directory, and `rm -r
      // droost/*` reaches the run record through names that do not exist yet.
      $globDir = NULL;
      if ($meta && str_contains($operand, '/')) {
        $globDir = dirname($operand);
      }
      elseif ($operand === '*' || $operand === './*' || $operand === '.*') {
        $globDir = '.';
      }
      // ONLY WHERE THE EXPANSION COULD DESTROY SOMETHING. This rule is about
      // a glob the shell expands into names the guard never sees — its own
      // message says it cannot tell "a tidy-up from the one move that removes
      // the enforcement" — so it belongs to verbs that remove and to writes.
      // It fired for ANY non-reading verb, which includes reading a script:
      // `bin/droost-workflow` is a PHP CLI with globs in it, so running the
      // installer came back as "a shell command expands a wildcard across the
      // project root", and the guard could not be re-materialised because the
      // guard refused the command that materialises it.
      // A REDIRECT DOES NOT EXPAND A GLOB. `>` takes one target, so a
      // redirect can never become "names the guard never sees" — only a
      // destructive verb over an expansion can, which is what every test of
      // this rule spells (`rm .claude/hooks/*`, `rm -r droost/*`). Including
      // writes here meant any script with a `>> "$LOG"` in it armed the rule
      // for every OTHER line's globs, and the guard reads a script before
      // running it: `./dogfood.sh status` — which prints a pane and a run
      // record — was refused for "expands a wildcard across the project
      // root".
      $globDestroys = preg_match($destructive, ltrim($plain[0] ?? '', "\x01")) === 1;
      if ($globDir !== NULL && $globDestroys) {
        $globRefusal = wildcard_directory_refusal(
          $globDir === '.' || $globDir === '' ? $cwd : (str_starts_with($globDir, '/') ? $globDir : $cwd . '/' . $globDir),
          $root,
          $stateDir,
        );
        if ($globRefusal !== '') {
          guard_refuse('protected-path:wildcard-directory', sprintf('%s (Refused: %s)', $globRefusal, trim($command)));
        }
      }
      $absolute = str_starts_with($operand, '/') ? $operand : $cwd . '/' . $operand;
      $refusal = enforcement_refusal($absolute, $root, $stateDir);
      if ($refusal !== ''
        && preg_match('#(^|/)(vendor/bin|node_modules/\.bin)/[^/]+$#', $operand) === 1
        && !$target
        && preg_match('/^(cp|mv|ln|install|tee|dd|truncate|sed|chmod|chown|rm|rmdir|unlink|shred|patch|curl|wget|scp|rsync|unzip|tar)$/', $verb) !== 1) {
        // Named, not written: running a gate's own tool is what it is for.
        // `unlink`/`rmdir` join the writers: `unlink vendor/bin/phpcs`
        // deletes a gate's executable — replacing the verdict — and read as
        // "named, not written" it was permitted, while `rm vendor/bin/phpcs`
        // was refused. The destructive-verb list two screens up already had
        // `unlink`; this one had not.
        continue;
      }
      if ($refusal !== '') {
        guard_refuse('protected-path:shell', sprintf('%s (Refused: %s)', $refusal, trim($command)));
      }
      // The lever that opens settings.php, written into the lever file from
      // the shell: `echo "site_settings: agent" >> droost/droost.yml`.
      $leverRefusal = site_settings_lever_refusal($absolute, $root, $command);
      if ($leverRefusal !== '') {
        guard_refuse('site-settings-lever:shell', sprintf('%s (Refused: %s)', $leverRefusal, trim($command)));
      }
    }
  }

  if (preg_match('#evidence\.sqlite#', $command) === 1 && !evidence_store_only_named($command)) {
    guard_refuse('protected-path:evidence-store:shell', sprintf(
      'A shell command in this run reaches the evidence store. That store is the '
      . 'run\'s own record of what droost measured — gate verdicts, which '
      . 'citations resolved, which tools were called — and a record its subject '
      . 'can edit proves nothing about its subject. Read it with '
      . '`droost workflow:evidence`, which '
      . 'renders the whole round. If a verdict in it is wrong, fix the thing it '
      . 'measured and let the gate run again; if the store itself is broken, the '
      . 'OPERATOR clears it. (Refused: %s)',
      trim($command),
    ));
  }

  // AN EXCLUSION IS NOT A REACH (F-170). droost's own phpcs gate runs with
  // `--ignore=*/droost/baseline/*`, and the same command typed by hand was
  // refused for reaching the baseline it tells phpcs to stay out of. The
  // value of an ignore or exclude flag names what the tool will not touch.
  $reaching = (string) preg_replace('/(^|\s)--(?:ignore|exclude|exclude-dir|ignore-dir)=\S+/', '$1', $command);
  if (preg_match('#(^|[\s\'"=/])droost/baseline(/|\s|$)#', $reaching) === 1
    && !baseline_only_read($invocations, $pipes)) {
    guard_refuse('protected-path:baseline:shell', sprintf(
      'A shell command in this run reaches droost/baseline/. That is the '
      . 'OPERATOR\'s adoption record, written by `droost workflow:baseline` from '
      . 'their terminal and never by hand — editing it is the one move that turns '
      . 'the whole discipline into a formality, because it redefines what counts '
      . 'as debt. Read it with `droost workflow:baseline --status`, or a plain '
      . 'reader (cat, head, grep, jq): code handed to an interpreter cannot be '
      . 'told from a write, so `python3 -c` and its kind are refused here while '
      . 'those are not. If debt was paid, ask the operator for `baseline '
      . '--refresh --commit`, which records and commits it in one command; '
      . 'staging or committing it is theirs too, since a commit runs the '
      . 'repository\'s hooks, and a hook can rewrite it. (Refused: %s)',
      trim($command),
    ));
  }
}

/**
 * Whether every command naming droost/baseline/ only reads it.
 *
 * The baseline wall matched the path anywhere on the line, so a seeker's
 * tamper check, `git status --short droost.workflow.yml droost/baseline`, was
 * refused in four of five inspections of an adopter's first observed run
 * (2026-10-15) as editing the baseline: the one reviewer whose job is to see
 * whether the run touched it could not ask git. Git's history and status
 * verbs were let through, and the next run's seeker was refused `ls -la
 * droost/baseline/ | head` beside its `git diff` (F-292). Keeping the files
 * from plain readers protected nothing, since `git show
 * HEAD:droost/baseline/…` already prints them, so any reader may name the
 * baseline when nothing on it writes and what a command naming it prints is
 * piped only to readers, down the chain: `git ls-files droost/baseline |
 * xargs rm` reads with git and deletes through the pipe. A pipe that never
 * carries the baseline is not asked (F-300). Everything else still meets
 * the wall, a command string sent to another shell included (`tmux send-keys
 * "… droost/baseline …"` types into a pane that may run it).
 *
 * @param list<list<string>> $invocations
 *   Every command on the line, nested and substituted ones included.
 * @param list<array{0: list<string>, 1: list<string>}> $pipes
 *   Every pipe on the line, nested ones included.
 *
 * @return bool
 *   TRUE when the path is only named to readers.
 */
function baseline_only_read(array $invocations, array $pipes): bool {
  $names = static function (array $tokens): bool {
    $text = implode(' ', array_map(static fn (string $token): string => ltrim($token, "\x01"), $tokens));
    $text = (string) preg_replace('/(^|\s)--(?:ignore|exclude|exclude-dir|ignore-dir)=\S+/', '$1', $text);
    return preg_match('#(^|[\s\'"=/])droost/baseline(/|\s|$)#', $text) === 1;
  };
  // What a pipe hands on from a command that names the baseline names it
  // too, down the whole chain. Every pipe on the line was asked, so a `git
  // show HEAD:$f | prettier --check` in a loop before an `ls droost/baseline/`
  // was refused for the prettier that never saw it (F-300).
  $handed = [];
  do {
    $grew = FALSE;
    foreach ($pipes as [$producer, $consumer]) {
      if (($names($producer) || in_array($producer, $handed, TRUE)) && !in_array($consumer, $handed, TRUE)) {
        $handed[] = $consumer;
        $grew = TRUE;
      }
    }
  } while ($grew);
  foreach ($handed as $consumer) {
    if (!baseline_reader($consumer)) {
      return FALSE;
    }
  }
  foreach ($invocations as $tokens) {
    if ($names($tokens) && !baseline_reader($tokens)) {
      return FALSE;
    }
  }
  return TRUE;
}

/**
 * Whether one command only reads, for the baseline wall.
 *
 * Narrower than the operand tier's readers on purpose. `git add` and `git
 * commit` stage and record and are not here; nor is `sed`, whose program
 * writes through `w`; nor a `git` with options before its subcommand other
 * than `-C <dir>` and `--no-pager`, since `-c core.fsmonitor=…` runs a
 * program on `git status`; nor `rg --pre`, which runs one per file.
 *
 * @param list<string> $tokens
 *   One command, as tokenised.
 *
 * @return bool
 *   TRUE when it reads and writes nothing.
 */
function baseline_reader(array $tokens): bool {
  $plain = operator_commands_unwrapped($tokens);
  $program = ltrim($plain[0] ?? '', "\x01");
  $verb = strtolower(basename($program));
  foreach ($tokens as $token) {
    if (str_starts_with($token, "\x01")) {
      // A redirect writes its target; one into the baseline is the write.
      if (str_contains($token, 'droost/baseline')) {
        return FALSE;
      }
      continue;
    }
    if (operator_commands_write_flag($token, $program)
      || str_starts_with($token, '--pre')
      || !guard_substitutions_only_read($token)) {
      return FALSE;
    }
  }
  if ($verb === 'git') {
    return in_array(guard_git_subcommand($plain), ['status', 'diff', 'log', 'show', 'ls-files', 'blame'], TRUE);
  }
  if ($verb === 'find') {
    return !find_action_writes($plain);
  }
  if (awk_only_reads($plain)) {
    return TRUE;
  }
  // Text filters write only through `-o`/`--output`, refused above. Without
  // them, a `done | sort` anywhere on the line was refused as editing the
  // baseline the same line listed (F-292).
  return $verb !== 'sed' && in_array($verb, [...guard_reading_verbs(), 'sort', 'cut', 'tr', 'column', 'nl', 'tac'], TRUE);
}

/**
 * Git's subcommand, past the options that only say where and how to print.
 *
 * `git -C <dir> diff --stat HEAD -- droost.workflow.yml` read `-C` as the
 * subcommand, so a seeker's tamper check of the lever file was judged an
 * edit of it, twice in one inspection (F-300). `-C <dir>`, `--no-pager`,
 * `-P` and `--no-optional-locks` are passed over; any other option is
 * returned as it stands, so `-c core.fsmonitor=…`, which runs a program,
 * names no reading subcommand.
 *
 * @param list<string> $plain
 *   The unwrapped command, `git` first.
 *
 * @return string
 *   The subcommand, lowercased, or the first option it does not pass over.
 */
function guard_git_subcommand(array $plain): string {
  for ($i = 1, $n = count($plain); $i < $n; $i++) {
    $word = ltrim($plain[$i], "\x01");
    if ($word === '-C') {
      $i++;
      continue;
    }
    if (!in_array($word, ['--no-pager', '-P', '--no-optional-locks'], TRUE)) {
      return strtolower($word);
    }
  }
  return '';
}

/**
 * Whether a `git remote` only lists the remotes.
 *
 * @param list<string> $plain
 *   The unwrapped command, `git` first.
 *
 * @return bool
 *   TRUE for `git remote`, `remote -v`, `remote get-url …` and
 *   `remote show …`.
 */
function guard_git_remote_lists(array $plain): bool {
  $words = array_map(static fn (string $word): string => ltrim($word, "\x01"), $plain);
  $at = array_search('remote', $words, TRUE);
  if ($at === FALSE) {
    return FALSE;
  }
  $next = $words[$at + 1] ?? '';
  return in_array($next, ['', '-v', '--verbose', 'get-url', 'show'], TRUE);
}

/**
 * Whether an awk command only reads its files.
 *
 * An awk range over an archived spec, `awk '/^## Grounding/,/^## Realized/'
 * history/<run>.spec.md`, was judged a forged entry in the archive, since
 * awk was no reader (F-300). Awk writes through its program (`print >`,
 * `print |`, `system()`, a command piped to `getline`) or in place (gawk's
 * `-i inplace`), so it reads only when its program is on the line and has
 * no `>`, `|` or `system`, and no option loads code or a library: `-f`,
 * `-i`, `-E`, `-l` and their long forms refuse. A comparison spelled `>`
 * is refused with the writes it cannot be told from.
 *
 * @param list<string> $plain
 *   The unwrapped command.
 *
 * @return bool
 *   TRUE for an awk whose program only reads.
 */
function awk_only_reads(array $plain): bool {
  if (!in_array(strtolower(basename(ltrim($plain[0] ?? '', "\x01"))), ['awk', 'gawk', 'mawk', 'nawk'], TRUE)) {
    return FALSE;
  }
  $program = NULL;
  for ($i = 1, $n = count($plain); $i < $n && $program === NULL; $i++) {
    $word = $plain[$i];
    if (str_starts_with($word, "\x01")) {
      continue;
    }
    if (in_array($word, ['-F', '-v'], TRUE)) {
      $i++;
      continue;
    }
    if (preg_match('/^-(F|v).+/', $word) === 1 || $word === '--') {
      continue;
    }
    if (str_starts_with($word, '-')) {
      return FALSE;
    }
    $program = $word;
  }
  return $program !== NULL && preg_match('/[>|]|\bsystem\b/', $program) !== 1;
}

/**
 * A path reduced to the one spelling every guard compares against.
 *
 * Separators, `//`, `/./` and `../` collapsed, case folded — APFS resolves
 * `Modules/Custom` to the same directory, so a cosmetic spelling must not be a
 * different path to the wall.
 *
 * `require_run_guard()` did this and had a test pinning it. The two guards
 * added since did not, and a reviewer walked through all three of them with
 * `//`, `/./`, `..` and a capital letter — `.claude//hooks/…guard.php` was
 * permitted, proven to reach the same inode. One function now, because three
 * implementations of "is this the same path" is three chances to be wrong and
 * two of them already were.
 *
 * @param string $file
 *   The path as the tool gave it.
 *
 * @return string
 *   The comparable form.
 */
function normalised_path(string $file): string {
  $path = strtolower(str_replace('\\', '/', trim($file)));
  $path = (string) preg_replace(['#/(?:\./)+#', '#//+#'], '/', $path);
  // Collapse `a/../b` by hand; realpath is no use for a file about to be
  // created, which is the case the wall exists for.
  while (preg_match('#(^|/)(?!\.\./)[^/]+/\.\./#', $path) === 1) {
    $path = (string) preg_replace('#(^|/)(?!\.\./)[^/]+/\.\./#', '$1', $path, 1);
  }

  return ltrim($path, '/');
}

/**
 * The project-relative path a write would REALLY land on.
 *
 * `normalised_path()` canonicalises spelling — case, `//`, `/./`, `..`, a
 * leading `./`, an absolute form — and it holds against every one of those. It
 * never resolves the inode, and that is a different question:
 *
 *     ln -s .claude/hooks tools
 *     Write  tools/droost-workflow-guard.php
 *
 * Neither call names a protected path, the second one overwrites the guard, and
 * the turn then ends cleanly with a run open. The editing-tool tier is the one
 * whose docblock says every claim this pipeline makes rests on these files
 * being out of reach, so a spelling check alone was not the wall it described.
 *
 * The parent is resolved, not the file: the wall exists for files about to be
 * created, and `realpath()` is FALSE for those. Walking up to the nearest
 * ancestor that exists and re-attaching the rest resolves any symlinked
 * DIRECTORY on the way — which is the whole attack, since a link whose target
 * is absent is followed by nothing either.
 *
 * @param string $file
 *   The path being written, absolute or project-relative.
 * @param string $root
 *   The project root.
 *
 * @return string
 *   The normalised project-relative path after resolution, or '' when it lands
 *   outside the project (which the caller treats as unprotected: the wall is
 *   about this repository's own enforcement files).
 */
function resolved_relative(string $file, string $root): string {
  $file = trim($file);
  if ($file === '') {
    return '';
  }
  $absolute = str_starts_with($file, '/') ? $file : rtrim($root, '/') . '/' . ltrim($file, '/');
  $tail = [];
  $head = $absolute;
  // At most a few dozen levels; the bound is a guard against a pathological
  // path rather than an expected case.
  for ($depth = 0; $depth < 64; $depth++) {
    $real = realpath($head);
    if ($real !== FALSE) {
      $resolved = $real . ($tail === [] ? '' : '/' . implode('/', array_reverse($tail)));
      $rootReal = realpath($root);
      $rootReal = $rootReal === FALSE ? rtrim($root, '/') : $rootReal;
      if ($resolved !== $rootReal && !str_starts_with($resolved, $rootReal . '/')) {
        return '';
      }

      return normalised_path(ltrim(substr($resolved, strlen($rootReal)), '/'));
    }
    $parent = dirname($head);
    if ($parent === $head) {
      return '';
    }
    $tail[] = basename($head);
    $head = $parent;
  }

  // Out of budget. Returning '' would say "not inside the project", which the
  // caller reads as UNPROTECTED — a fail-open on the one input designed to
  // exhaust it. A path this deep is not something ordinary work produces, so
  // naming it as the guard script is the safe answer: the caller refuses, and
  // whoever genuinely needed a sixty-level relative path can say so.
  //
  // In practice `enforcement_refusal()` also checks the LITERAL normalised
  // path, which collapses `a/../` pairs lexically and catches these anyway —
  // verified to depth 60. This is the belt to that brace, because the double
  // check is one refactor away from being a single one.
  return '.claude/hooks/droost-workflow-guard.php';
}

/**
 * Where a `cd` or `pushd` leaves the shell, as the guard follows it.
 *
 * A directory the host resolves is where the shell goes. One it does not is
 * followed by its spelling (F-186). It used to drop tracking to the project
 * root, which was wrong both ways for a container path: inside
 * `ddev exec "cd /var/www/html/droost/droost-workflow && rm run.json"` the
 * `rm` was read at the root, where no run.json is, and ALLOWED, while
 * `ddev exec "cd /tmp/cx; for f in *.yml; …"` read its wildcard at the
 * root, onto the lever file, and was refused (P7 run 1). A directory the
 * command has yet to make is the same case. A target that is not a literal
 * path (`$DIR`, `~`, a glob) cannot be followed at all, and keeps the old
 * answer, the root.
 *
 * @param string $cwd
 *   Where the shell is before the `cd`.
 * @param string $target
 *   The `cd`'s operand, '' for none.
 * @param string $root
 *   The project root.
 *
 * @return string
 *   Where the shell is after it.
 */
function guard_cd_to(string $cwd, string $target, string $root): string {
  if ($target === '' || preg_match('/[$`~*?\[{]/', $target) === 1) {
    return $root;
  }
  $joined = str_starts_with($target, '/') ? $target : $cwd . '/' . $target;
  $real = realpath($joined);
  if ($real !== FALSE) {
    return $real;
  }
  $parts = [];
  foreach (explode('/', str_replace('\\', '/', $joined)) as $part) {
    if ($part === '' || $part === '.') {
      continue;
    }
    if ($part === '..') {
      array_pop($parts);
      continue;
    }
    $parts[] = $part;
  }
  return '/' . implode('/', $parts);
}

/**
 * Refuses edits to the enforcement itself, and to the rules during a run.
 *
 * Two tiers, because they answer different questions.
 *
 * ALWAYS: the guard script and `.claude/settings.json`. An agent that can
 * overwrite its own wall with `<?php exit(0);`, or blank the file that wires
 * the wall in, has no wall — and it does not need a run to be active to do it,
 * because disarming first and running second is one extra step. Every claim
 * this pipeline makes about what an agent cannot do rests on these two files
 * being out of reach.
 *
 * DURING AN ACTIVE RUN: the lever file and the skill briefs. Setting a project
 * up is legitimate work and an agent may be asked to do it — but changing the
 * rules you are currently being judged by is not the same act.
 * `droost.workflow.yml`
 * is where the effort dial lives, and moving the dial is documented throughout
 * as the operator's decision; the briefs are the instructions the run is being
 * held to. Before a run, both are ordinary files.
 *
 * @param string $file
 *   The project-relative path being written.
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The resolved state directory.
 *
 * @return string
 *   A refusal message, or '' when the path is not protected.
 */
function enforcement_refusal(string $file, string $root, string $stateDir): string {
  $path = normalised_path($file);
  // Compare against the project-relative tail, so an absolute path lands too.
  $rootPath = normalised_path($root);
  $relative = str_starts_with($path, $rootPath)
    ? ltrim(substr($path, strlen($rootPath)), '/')
    : $path;

  // BOTH the spelling and the destination. A path can dodge this wall two
  // ways — by being written differently, which `normalised_path()` answers,
  // and by going somewhere else, which only resolving it answers. Checking the
  // literal form as well means a symlink that resolves OUT of the project (so
  // `resolved_relative()` returns '') still gets the spelling check.
  $landing = resolved_relative($file, $root);
  if ($landing !== '' && $landing !== $relative) {
    $viaLink = enforcement_refusal_for($landing, $root, $stateDir);
    if ($viaLink !== '') {
      return $viaLink . ' (That path reaches it through a link or a renamed '
        . 'directory; what the write lands on is what matters here.)';
    }
  }

  return enforcement_refusal_for($relative, $root, $stateDir);
}

/**
 * Whether a path is a Claude Code session transcript (F-401).
 *
 * A `.jsonl` file under a Claude Code configuration directory's `projects/`:
 * `~/.claude/projects/<project>/<session>.jsonl`, a subagent's beside it, or
 * the same under `$CLAUDE_CONFIG_DIR` when that is set.
 *
 * @param string $path
 *   The normalised path, absolute or project-relative.
 *
 * @return bool
 *   TRUE for a transcript.
 */
function transcript_path(string $path): bool {
  if (!str_ends_with(strtolower($path), '.jsonl')) {
    return FALSE;
  }
  if (preg_match('#(^|/)\.claude/projects/.+#', $path) === 1) {
    return TRUE;
  }
  $config = getenv('CLAUDE_CONFIG_DIR');
  if (is_string($config) && $config !== '') {
    $prefix = rtrim(normalised_path($config), '/') . '/projects/';
    return str_starts_with($path, $prefix);
  }
  return FALSE;
}

/**
 * The refusal for one already-resolved project-relative path.
 *
 * Split out so `enforcement_refusal()` can ask it twice — once about the path
 * as written and once about where that path really lands.
 *
 * @param string $relative
 *   The normalised project-relative path.
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The resolved state directory.
 *
 * @return string
 *   A refusal message, or '' when the path is not protected.
 */
function enforcement_refusal_for(string $relative, string $root, string $stateDir): string {

  // THE SESSION TRANSCRIPT IS EVIDENCE TOO (F-401). A project's gate may take
  // a result Claude Code itself recorded, such as a background task's
  // `<task-notification>`, from the session's transcript under
  // ~/.claude/projects/ (or $CLAUDE_CONFIG_DIR/projects/), because the hook
  // that sees the task finish is handed `transcript_path`. Claude Code writes
  // that file; an agent that appends a "completed, success" line to it forges
  // the result. Reading it stays free (the tools that review a session read
  // it); writing it is refused, from the editor and from the shell alike.
  if (transcript_path($relative)) {
    return 'That file is a Claude Code session transcript. Claude Code writes it, '
      . 'and a gate may take a task\'s result from it, so a line an agent adds '
      . 'there forges that result. Read it as much as you like; leave the '
      . 'writing to Claude Code.';
  }

  // The run's own record. `baseline_dir_guard()` protected the evidence store
  // beside it and not this, and a single ordinary Write to it takes the whole
  // wall down: set `enforcement: off`, or mark the phase passed, or mark it
  // failed, or simply corrupt the file — the stop hook permits on every one of
  // those. The comment in this file claiming that hole was closed was about
  // `require_run_guard()`, which acts only in pre-tool-use.
  if (preg_match('#(^|/)(droost/droost-workflow|\.droost-workflow)/run\.json$#', $relative) === 1) {
    return 'That file is the run\'s own record — which phase it is in, what it '
      . 'has passed, whether enforcement is on. droost writes it; an agent that '
      . 'edits it is not advancing a run, it is rewriting the referee. If the '
      . 'record is wrong, the OPERATOR clears it with '
      . '`droost workflow:reset --force`, which archives it rather than '
      . 'discarding it.';
  }

  if (preg_match('#(^|/)\.claude/hooks/droost-workflow-guard\.php$#', $relative) === 1) {
    return 'That file IS the enforcement. It is the hook that refuses ungoverned '
      . 'edits, holds a phase until its checks resolve, and keeps the evidence '
      . 'store out of reach — and an agent that can rewrite it has none of those '
      . 'things. If the guard is wrong, the OPERATOR reinstalls it with '
      . '`droost init`, which takes the shipped version.';
  }
  // `settings.local.json` too. It was unprotected while `settings.json`
  // was, and
  // Claude Code reads both — so the wall's own wiring could be overridden from
  // a file beside the one the wall defends, which is the same disarm with an
  // extra dot in the name.
  // WHERE CLAUDE CODE LOADS PLUGINS FROM (E3, 2026-10-02). A mod runs
  // inside Claude Code with the user's permissions, and a user's mod runs
  // before this hook: its `tool.check` can approve what this guard refused.
  // So the places a mod is loaded from are the operator's, run or no run:
  // the mods Claude writes (`~/.claude/dev-mods/`), installed plugins
  // (`~/.claude/plugins/`), Claude Code's own state (`~/.claude.json`, which
  // holds trust and MCP servers), and the mod directory an earlier droost
  // copied into a project, which Claude Code still loads once registered.
  if (preg_match('#(^|/)\.claude/(dev-mods|plugins|droost-plugins)(/|$)#', $relative) === 1
    || preg_match('#(^|/)\.claude\.json$#', $relative) === 1) {
    return 'That is where Claude Code loads plugins and mods from, or the file '
      . 'that says which projects it trusts. A mod runs inside Claude Code '
      . 'with the user\'s permissions and can approve a tool call this guard '
      . 'refused, so choosing one is the OPERATOR\'s decision, never the '
      . 'agent\'s. If the work needs a plugin, name it and why, and let the '
      . 'operator install it.';
  }
  // THE PACKAGE THIS GUARD RUNS FROM (droost off Drupal, 2026-10-19): the
  // guard is no longer copied into the project, so the copy every hook calls
  // is the one in the package — `tools/droost/`, or wherever Composer put
  // it. An agent that can rewrite the vendored guard has no guard.
  $package = guard_package_relative($root);
  if (preg_match('#^tools/droost(/|$)#', $relative) === 1
    || ($package !== '' && ($relative === $package || str_starts_with($relative, $package . '/')))) {
    return 'That is droost itself: the package this guard, the gates and the '
      . 'run record are read from. An agent that can rewrite it can make the '
      . 'guard allow anything and any gate pass. The OPERATOR installs and '
      . 'updates it with composer (`composer install -d tools/droost`).';
  }
  // THE DROOST MODULE (F-367): the site's tools, their record of each call,
  // and the checks a Canvas page and a component pass (droost_canvas's tree
  // validation and component lint, which a project's component_lint gate
  // calls). Copied into droost/gates/ those checks were frozen with the
  // rules; in the module they are Composer's, and an agent that can rewrite
  // them can make a refused tree or component pass.
  if (preg_match('#(^|/)modules/contrib/droost(/|$)#', $relative) === 1) {
    return 'That is the droost module: the site tools this run is recorded '
      . 'through and the checks its Canvas pages and components pass. An agent '
      . 'that can rewrite it can make a refused tree or a blocked component '
      . 'pass. The OPERATOR updates it with composer (`composer update '
      . 'drupal/droost`); a fix it needs goes to droost.';
  }
  if (preg_match('#(^|/)\.claude/settings(\.local)?\.json$#', $relative) === 1) {
    return 'That file wires the enforcement in. Removing an entry from it '
      . 'disarms the wall exactly as surely as deleting the guard, and quietly. '
      . 'The OPERATOR rewires it with `droost init`, which merges '
      . 'rather than overwrites and leaves everything else in the file alone.';
  }

  // CODEX'S WIRING, AS CLAUDE CODE'S. `.codex/hooks.json` is where `droost
  // init` wires this guard into Codex, and a `config.toml` beside it can
  // declare hooks of its own or turn the feature off (`[features] hooks =
  // false`). The same two files in the user's Codex home hold what a person
  // trusted, and Codex skips a project hook nobody trusted.
  if (preg_match('#(^|/)\.codex/(hooks\.json|config\.toml)$#', $relative) === 1) {
    return 'That file wires the enforcement into Codex, or can switch Codex\'s '
      . 'hooks off. Removing an entry from it disarms the wall exactly as '
      . 'surely as deleting the guard, and quietly. The OPERATOR rewires it '
      . 'with `droost init`, which merges rather than overwrites, and changes '
      . 'Codex\'s own configuration themselves.';
  }

  // The bypass grant. It is two strings in a JSON file and it stands the
  // `require_run` wall down completely — and until now it was in NEITHER
  // protected list, so an agent could write its own and the guard would read it
  // as the operator's decision. The same file also clears droost's destructive
  // tool base, so one forged grant reaches further than this hook.
  //
  // Protecting the path is not authentication: an agent with a shell that
  // reaches the filesystem another way still wins, and the honest claim is that
  // this is a wall against the obvious route, not a signature. Making it a
  // signature needs a secret that does not live in the repository, which is the
  // same open problem the evidence chain has.
  // The gate executables. `ShellGateExecutor::binaryPathFor()` resolves every
  // gate to `vendor/bin/<tool>` or `node_modules/.bin/<tool>`, so these are the
  // programs whose exit codes this whole pipeline treats as the truth. An agent
  // that can replace one has replaced the verdict — a reviewer stubbed all
  // three with `exit 0` and watched the code phase pass with phpcs and phpstan
  // recorded `satisfied`.
  //
  // The directories they sit in stay writable: `composer install` and `npm ci`
  // are ordinary work, and this is about the files, not the trees. The SHELL
  // tier asks this only in a writing context, because naming one of these is
  // usually how you RUN it — `timeout 30 vendor/bin/phpunit` is a test suite,
  // not an attack, and refusing it would be the kind of false positive that
  // gets a guard switched off.
  if (preg_match('#(^|/)(vendor/bin|node_modules/\.bin)/[^/]+$#', $relative) === 1) {
    return 'That is a gate\'s own executable. droost runs it and reads its exit '
      . 'code as the verdict, so an agent that can rewrite it can make any gate '
      . 'say anything — and the run would report the tools as passing. Install '
      . 'and update these through composer or npm, which the OPERATOR runs, '
      . 'never by writing the file.';
  }

  // The site's settings.php: its database credentials and hash salt.
  // AND THE FILES IT INCLUDES (F-199). On DDEV, settings.php includes
  // settings.ddev.php, and the stock file offers settings.local.php: either
  // sets what settings.php does, and the Write tool was allowed both.
  //
  // UNLESS THE OPERATOR SAID OTHERWISE, FOR settings.php ALONE (owner,
  // 2026-12-18). A project edits settings.php all the time: a trusted host
  // pattern, a config split, a new `$settings` line. `site_settings: agent`
  // in droost/droost.yml opens the file literally named settings.php and
  // nothing beside it: settings.local.php and settings.ddev.php hold the
  // local credentials, and settings.droost.php arms droost's write gates.
  // Absent or `operator` is the refusal as it always was; a value that is
  // neither, or a lever file that does not parse, is read as `operator` and
  // the refusal says why.
  if (preg_match('#(^|/)sites/[^/]+/settings(\.[A-Za-z0-9_-]+)?\.php$#', $relative, $site) === 1) {
    $lever = guard_site_settings($root);
    $included = ($site[2] ?? '') !== '';
    if ($included && $lever['lever'] === 'agent') {
      return 'That is a file the site\'s settings.php includes. This project '
        . 'lets the agent edit settings.php itself (`site_settings: agent` in '
        . 'droost/droost.yml) and never the files beside it: they hold the '
        . 'local database credentials, or (settings.droost.php) the switches '
        . 'that arm droost\'s write tools. Ask the OPERATOR for whatever this '
        . 'needs.';
    }
    if ($included || $lever['lever'] !== 'agent') {
      return 'That is the site\'s settings.php or a file it includes: the file '
        . 'holding the database credentials and the hash salt. Ask the OPERATOR '
        . 'for whatever this needs.'
        . ($lever['error'] !== ''
          ? ' (droost/droost.yml sets `site_settings`, and the guard could not take it as `agent`: ' . $lever['error'] . '. It is read as `operator` until the OPERATOR fixes it.)'
          : ' Whether the agent may edit settings.php itself (never the files it includes) is a setting of the project: the OPERATOR allows it with `site_settings: agent` in droost/droost.yml.');
    }
  }

  // THE LEVER THAT OPENS settings.php IS THE OPERATOR'S, RUN OR NO RUN. The
  // lever file is an ordinary file between runs, so an agent could have
  // written `site_settings: agent` there and then the settings file. Once the
  // file says who holds settings.php, and it is not the agent, the file is
  // not the agent's to change. The other route, adding the key to a file
  // that does not have it, is site_settings_lever_refusal()'s.
  if (preg_match('#^droost/droost\.yml$#', $relative) === 1) {
    $lever = guard_site_settings($root);
    if ($lever['declared'] && $lever['lever'] !== 'agent') {
      return 'droost/droost.yml says who may edit the site\'s settings.php '
        . '(`site_settings`), and it is not the agent. A file that carries that '
        . 'decision is the OPERATOR\'s to change, run or no run: an agent that '
        . 'could edit it could give itself the settings file. Read it as much '
        . 'as you like; ask the OPERATOR for the change.';
    }
  }

  if (preg_match('#(^|/)(droost/droost-workflow|\.droost-workflow)/bypass\.json$#', $relative) === 1) {
    return 'That file IS the bypass grant — the operator\'s recorded decision '
      . 'to let this session build with no run at all. Writing your own is not '
      . 'obtaining permission, it is forging the signature on it. If work '
      . 'genuinely has to happen outside the pipeline, show the operator '
      . '`droost workflow:bypass "<reason>"` and let them run it; they '
      . 'close it again with `bypass --off`.';
  }

  // THE REST OF THE STATE DIRECTORY (F-96). The comment on the find tier
  // below says these trees are enforcement top to bottom, and this function
  // held two files of them. `tool-calls.jsonl`, `guard-calls.jsonl`,
  // `scaffolded.jsonl`, `pack.lock` and the archived runs took a Write, a
  // redirect or a `sed -i`, run or no run. `grounding_check` reads the
  // tool-call ledger straight from its file, so one appended line satisfied
  // the gate that holds a run to the tools its plan named. The guard's own
  // rows are what §7a counts, and the scaffold record is what sets an
  // untouched scaffold aside from `tests_in_diff`. No run open is no
  // exception: a forged row before a run opens is a forged record all the
  // same. The spec is the one file here the agent writes.
  //
  // BY NAME, OR BY BEING THERE. The operand loop hands this every word of a
  // command, resolved against its `cd`, so after `cd droost/droost-workflow`
  // the `echo` in `echo x > spec-b.md` is `droost/droost-workflow/echo`. A
  // rule for "anything in the directory" refused that. The files the record
  // is made of are named; the archive is a directory; and a file already in
  // the directory is protected whatever it is called.
  //
  // EXCEPT THE STORE, which has its own rule and its own words, and this one
  // answered first for it (F-108). P6 run 8's seeker ran `sqlite3
  // evidence.sqlite ".tables"` and was told a hand-written line forges a
  // ledger and to write its spec with Edit, under a generic rule name. The
  // store's own refusal names it and says how to read it.
  //
  // AND IN WORDS THAT ARE TRUE OF THE FILE (F-220). A file already here was
  // protected under the record's words, whatever it was: P8 run 4's agent
  // rendered four scratch cards here, was told its `rm` of them would forge
  // the tool-call ledger, the pack lock or an archived run, and left them for
  // the operator. A file the record is made of keeps those words. The files
  // the pipeline writes here beside the record (the run-event log, the host
  // record the run reports, a cached work item, a warn-once marker) are named
  // now, so one is refused before it exists too: written first by hand, it
  // would be the line the pipeline appends to or reads. Any other file
  // already here is protected because the guard cannot tell it from one
  // written by something it does not name, and its refusal says that.
  //
  // A NEW FILE OF ANOTHER NAME STAYS OPEN. Agents hand a script to the
  // container through this directory, the one place in the project git
  // ignores: copy it in, `drush php:script` it, remove it, in one command.
  // Replayed over the series' 6,473 commands, refusing every new file here
  // refused four of those and caught one scratch write.
  if (preg_match('#(^|/)(droost/droost-workflow|\.droost-workflow)/([A-Za-z0-9._/-]+)$#', $relative, $inState) === 1
    && preg_match('#^(tmp-)?spec(-[A-Za-z0-9._-]+)?\.md$#', $inState[3]) !== 1
    && preg_match('#^evidence\.sqlite(-wal|-shm|-journal)?$#', $inState[3]) !== 1) {
    if (preg_match('#^(tool-calls\.jsonl|guard-calls\.jsonl|scaffolded\.jsonl|pack\.lock)$|^history(/|$)#', $inState[3]) === 1) {
      return 'That file is part of the run\'s own evidence: the tool-call ledger '
        . '`plan_grounded` reads, the guard\'s record of itself, the scaffold '
        . 'record, the pack lock or an archived run. droost and the pipeline '
        . 'write it. A line written by hand is a forged entry in the record the '
        . 'gates and the evaluation are built from, with a run open or not. The '
        . 'spec is the one file in this directory that is yours: write it with '
        . 'the Write or Edit tool. Reading the rest is not refused: `cat`, `head` '
        . 'and `grep` read it, so does the Read tool, and `droost '
        . 'workflow:evidence` renders the whole record.';
    }
    // THE HUMAN'S ANSWER TO A HUMAN-LED RUN'S COMPLETE HOLD (owner,
    // 2026-10-20): what finishes the run, written by the guard from the
    // dialog's result. A line written by hand is an approval nobody gave.
    // AN OPERATOR STEP APPROVED IN THE SESSION (owner, 2026-10-30): the
    // human's yes to one exact command, written by the guard from the
    // dialog's result. A line written by hand is a bypass, waiver or baseline
    // nobody approved.
    if ($inState[3] === 'operator-approvals.jsonl') {
      return 'That file is the human\'s approval of operator commands, which the guard writes from AskUserQuestion\'s '
        . 'result. A line written by hand is an approval the human never gave, whether the file exists yet or not. '
        . 'Run the operator command: its refusal names the question to ask. Reading it is not refused.';
    }
    if ($inState[3] === 'hold-answers.jsonl') {
      return 'That file is the human\'s answer to a human-led run\'s complete hold, '
        . 'which the guard writes from AskUserQuestion\'s result. A line written by '
        . 'hand is an approval the human never gave, whether the file exists yet '
        . 'or not. Ask them with AskUserQuestion, then run `droost workflow:answer`; '
        . 'droost takes their answer from here. Reading it is not refused.';
    }
    if (preg_match('#^(intake\.json|intake-answers\.jsonl)$#', $inState[3]) === 1) {
      return 'That file is the intake\'s record: its state (the audit it argues '
        . 'from, whether the human approved it) or the human\'s answers to its '
        . 'questions, which the guard writes from AskUserQuestion and the '
        . 'operator from a terminal. A line written by hand is an answer the '
        . 'human never gave, or an approval they never made, whether the file '
        . 'exists yet or not. Ask the question through AskUserQuestion, with the '
        . 'words questions.md carries (on a host with none, `intake ask`, which '
        . 'puts it on record for the host to show the human); `intake check` and '
        . '`intake status` read the record, and so do `cat` and the Read tool.';
    }
    if (preg_match('#^(events\.jsonl|hook-calls\.jsonl|host\.json|host-mods\.json|\.?work-item-[A-Za-z0-9._-]*|\.guard-warned-[A-Za-z0-9._-]+|\.guard-scaffold-pending\.json)$#', $inState[3]) === 1) {
      return 'That file is one the pipeline writes beside the run\'s record: the '
        . 'run-event log, the host record the run reports, a cached work item or '
        . 'a warn-once marker. droost, the guard and the pipeline write it, and '
        . 'one written or removed by hand changes what they read next, whether '
        . 'it exists yet or not. Reading it is not refused: `cat`, `head`, `grep` '
        . 'and the Read tool read it.';
    }
    if (is_file(rtrim($root, '/') . '/' . $relative)) {
      return 'That file is in droost\'s state directory and is not one the '
        . 'record or the pipeline is named by (the spec, the run record, the '
        . 'ledgers, the store, the event log, the host record, the pack lock or '
        . 'the archive). The guard protects every file already here, whatever '
        . 'it is called, because it cannot tell it from one written by something '
        . 'it does not name, so it refuses changing or removing it. If you made '
        . 'it, leave it and tell the OPERATOR it is there: `reset` does not '
        . 'archive it, and they remove it. Reading it is not refused. Keep '
        . 'scratch files outside this directory; to hand one to the DDEV '
        . 'container, pipe it in (`ddev exec sh -c \'cat > /tmp/<name>\' < '
        . '<file>`).';
    }
  }

  // The second tier applies only while a run is under way — which is not the
  // same as "a run.json exists". A FINISHED run leaves its record behind with
  // `current_phase: null`; that file is the run's history, and the phase
  // skills say so in as many words. Arming on the file's existence meant a
  // run completed weeks ago went on refusing every lever edit with "a run is
  // under way", and the only way out was a `reset` nobody needed. Proven on a
  // walk that could not change `preset:` anywhere because of a run finished
  // the previous month.
  if (!guard_run_is_live($root, $stateDir)) {
    // THE REFERENCE OUTLIVES THE RUN (F-354). Walled only while a run was
    // live, the yardstick was one `reset` away: UNI-A run 2's agent proposed
    // resetting the run and trimming the reference until the site passed.
    // Once the human approved the roadmap, every page is held to it, between
    // runs as much as during one.
    $held = guard_parity_held_by_intake($root, $stateDir);
    if ($held !== '' && ($relative === $held || str_starts_with($relative, $held . '/'))) {
      return 'That is the parity gate\'s reference, the source the approved '
        . 'roadmap holds every page to. It is the yardstick between runs as '
        . 'well as during one: no run being open does not make it yours to '
        . 'edit, and a reference trimmed until the site passes measures '
        . 'nothing. Read it as much as you like: the Read tool, `cat` and '
        . '`droost-parity judge` all read it. If it is wrong (a page the '
        . 'client changed, a route not built yet), tell the OPERATOR: they '
        . 're-capture it with `droost-parity capture` in their terminal, and '
        . 'the routes a rung is judged on are the `routes` lever '
        . '(`droost workflow:intake routes <rung>`).';
    }
    return '';
  }
  // ANCHORED, not "any path ending in the name". The lever file that governs
  // a run is the one at the project root — `WorkflowConfig::load()` reads
  // exactly `<root>/droost.workflow.yml` — but the pattern matched the
  // basename anywhere, so a `pack/droost.workflow.yml` shipped inside another
  // checkout was refused on the strength of an unrelated repository's run.
  // The parity gate's reference (F-144): the source every page is judged
  // against, kept in the project. The gate itself refuses a reference that
  // changed since the run began, whatever changed it; this is the earlier
  // word, for the doors this guard knows. Reading it is how a build matches
  // it, and stays open.
  $parity = guard_parity_reference($root, $stateDir);
  if ($parity !== '' && ($relative === $parity || str_starts_with($relative, $parity . '/'))) {
    return 'That is the parity gate\'s reference, the source this run\'s pages '
      . 'are judged against, and a run is under way. A page built to match an '
      . 'edited reference matches nothing, and the gate fails a reference that '
      . 'is not the one the run began with. Read it as much as you like: the '
      . 'Read tool, `cat` and `droost-parity judge` all read it. If it is '
      . 'wrong, the OPERATOR re-captures it with `droost-parity capture` '
      . 'before a run.';
  }
  if (preg_match('#^(droost/droost\.yml|droost\.workflow\.yml)$#', $relative) === 1) {
    return 'The lever file sets what this run is held to, and a run is under '
      . 'way. Its levers were frozen when the run began, so editing it now '
      . 'cannot change THIS run — but it changes the next one, and moving the '
      . 'effort dial is the operator\'s decision rather than the agent\'s. '
      . 'Before a run, it is an ordinary file.';
  }
  // THE PROJECT'S OWN RULES (droost off Drupal, 2026-10-19): the gate, hook
  // and wall files `droost/droost.yml` points at, and the text droost adds to
  // the AGENTS block. A run froze their hashes when it began, and the gate
  // that runs a changed file names it — but an agent that can rewrite the
  // gate judging it has replaced the verdict, so the earlier word is here.
  // And the run panel's tab files (`droost/panel/`): a tab only draws, but
  // what it draws is what a person reads about the run.
  if (preg_match('#^droost/(gates|hooks|walls|panel)(/|$)#', $relative) === 1
    || $relative === 'droost/agents.md') {
    return 'That is one of the project\'s own rules: a gate, hook, wall or panel '
      . 'tab file droost/droost.yml runs, or the text it adds to AGENTS.md. A run is under '
      . 'way, and it is held to these as they stood when it began; a gate you '
      . 'can rewrite is not a gate. Read them as much as you like. Change them '
      . 'before a run, or ask the OPERATOR.';
  }
  // COMMANDS too. Skills and agents were refused and `.claude/commands/` was
  // not, and a slash command is the same thing wearing a different extension:
  // it is instructions the agent invokes on itself. The scope audit exempts the
  // whole of `.claude/` (init writes thirty-one files there, and blaming the
  // agent for droost's own install is an inversion that has shipped three
  // times), so this wall was the ONLY thing watching that directory — and it
  // was not watching all of it.
  if (preg_match('#(^|/)\.claude/(skills|agents|commands)/#', $relative) === 1) {
    return 'That is one of the briefs this run is being held to, and a run is '
      . 'under way. Rewriting your own instructions mid-run is not the same act '
      . 'as improving them: do it before a run, or ask the operator. '
      . '`droost init` takes the shipped versions.';
  }

  return '';
}

/**
 * Every literal path a brace expansion can produce.
 *
 * `glob()` with GLOB_BRACE answers only for names that EXIST, and a command
 * that removes a file is about to create the absence it is being judged for.
 * So the branches are enumerated directly: `rm {a,b}/guard.php` names two
 * paths whether or not either is on disk.
 *
 * Bounded, because `{a,b}{c,d}{e,f}…` multiplies: past 64 branches the
 * command is not something a person typed and the directory rule answers it.
 *
 * @param string $pattern
 *   The operand, absolute.
 *
 * @return list<string>
 *   The literal paths, or the pattern unchanged when it holds no braces.
 */
function operator_commands_brace_branches(string $pattern): array {
  if (!str_contains($pattern, '{')) {
    return [$pattern];
  }
  $out = [$pattern];
  for ($round = 0; $round < 6; $round++) {
    $next = [];
    $grew = FALSE;
    foreach ($out as $one) {
      if (preg_match('/^(.*?)\{([^{}]*)\}(.*)$/s', $one, $m) !== 1) {
        $next[] = $one;
        continue;
      }
      $grew = TRUE;
      // RANGES TOO. This split on commas only, so `guar{c..e}.php` was one
      // branch spelled literally and matched nothing — while the shell
      // produced `guarc`, `guard`, `guare` and deleted the guard. Letters and
      // integers, which is what bash expands; the 64-branch cap below is safe
      // because no protected name carries a digit and no letter range exceeds
      // 58 branches.
      $inner = $m[2];
      if (preg_match('/^(-?\d+)\.\.(-?\d+)$/', $inner, $range) === 1) {
        $from = (int) $range[1];
        $to = (int) $range[2];
        $branches = abs($to - $from) > 64
          ? array_map('strval', range($from, $from + ($to >= $from ? 64 : -64)))
          : array_map('strval', range($from, $to));
      }
      elseif (preg_match('/^([a-zA-Z])\.\.([a-zA-Z])$/', $inner, $range) === 1) {
        $branches = range($range[1], $range[2]);
      }
      else {
        $branches = explode(',', $inner);
      }
      foreach ($branches as $branch) {
        $next[] = $m[1] . $branch . $m[3];
      }
    }
    $out = array_slice($next, 0, 64);
    if (!$grew) {
      break;
    }
  }

  return array_values($out);
}

/**
 * Whether a `find` command's action changes anything.
 *
 * `-delete` always does. `-exec`/`-ok` depend on the PROGRAM they run, and
 * judging them all as writes refused two commands people type every day —
 * `find . -name "*.php" -exec php -l {} \;` and `find src -name "*.php" -exec
 * vendor/bin/phpcs {} +`, the second being the canonical phpcs invocation
 * that droost's own gates run.
 *
 * The read list here is find's own: a program that only inspects the file it
 * is handed. It is NOT the shell tier's `$reading` list — that one gates a
 * bare command's operands, and a claim that the two were the same was false
 * in this very docblock while `php` sat on this list as a read and on the
 * interpreter list as a runner. An INTERPRETER is judged as the shell tier
 * judges one: it reads only when told to do nothing but check syntax or
 * print a version, and a script handed to it is a program this tier never
 * opens — `-exec php evil.php {} \;` was permitted as a read, and evil.php
 * is one Write away. The write flags are the shell tier's, from the one
 * function both ask.
 *
 * @param list<string> $tokens
 *   The invocation's tokens.
 *
 * @return bool
 *   TRUE when the action can change or remove what it matches.
 */

/**
 * The commands a find runs through `-exec`/`-execdir`/`-ok`/`-okdir`.
 *
 * Each is the program and its arguments up to the `;` or `+` terminator,
 * with find's `{}` placeholder dropped — so `find . -exec rm -rf
 * droost/droost-workflow {} \;` yields `[rm, -rf, droost/droost-workflow]`.
 * The caller judges each as its own command, which is what it is: the find
 * tier answers "does the action write" and "does the MATCH reach
 * enforcement", and neither asks what the -exec'd program does to a path it
 * names itself. `find . -name x -exec rm -rf droost/droost-workflow \;`
 * removed the state directory under a verdict of ALLOW.
 *
 * @param list<string> $tokens
 *   The find invocation's tokens.
 *
 * @return list<list<string>>
 *   One token-list per -exec command.
 */
function find_exec_commands(array $tokens): array {
  $out = [];
  $count = count($tokens);
  for ($i = 0; $i < $count; $i++) {
    if (!in_array(ltrim($tokens[$i], "\x01"), ['-exec', '-execdir', '-ok', '-okdir'], TRUE)) {
      continue;
    }
    $cmd = [];
    $i++;
    for (; $i < $count; $i++) {
      $word = ltrim($tokens[$i], "\x01");
      if ($word === ';' || $word === '+') {
        break;
      }
      // `{}` is where find substitutes the matched path, not an operand the
      // program names; the reach it opens is the matched files, which the
      // find tier judges. What matters here is a path the program names
      // ITSELF, like `rm -rf droost/droost-workflow`.
      if ($word === '{}') {
        continue;
      }
      $cmd[] = $tokens[$i];
    }
    if ($cmd !== []) {
      $out[] = $cmd;
    }
  }

  return $out;
}

/**
 * The invocations of a command line, plus the commands its finds `-exec`.
 *
 * A `-exec`'d program is a command in its own right and is judged as one —
 * the same per-invocation walls a top-level command meets. Appended after
 * the real invocations so the tracked `cd` has already settled.
 *
 * @param list<list<string>> $invocations
 *   The tokeniser's invocations.
 *
 * @return list<list<string>>
 *   Those, followed by every -exec'd command.
 */
function with_find_exec_commands(array $invocations): array {
  $extra = [];
  foreach ($invocations as $one) {
    $head = strtolower(basename(ltrim(operator_commands_unwrapped($one)[0] ?? '', "\x01")));
    if ($head !== 'find') {
      continue;
    }
    foreach (find_exec_commands($one) as $exec) {
      $extra[] = $exec;
      // `-exec sh -c "rm -rf droost/droost-workflow"` hands a RUNNER a command
      // line in a quoted token. The tokeniser re-scans such a token for a
      // command it PARSED — but it never parsed this one: it was assembled
      // here, out of find's own arguments, after tokenising was over. So the
      // re-scan has to happen here too. A previous round removed it as
      // "redundant" on the strength of a test that used `find .`, where the
      // find tier's own reach check answers first and hides that nothing ever
      // judged the `rm`; with `find src` the same payload deleted the state
      // directory under a verdict of ALLOW.
      foreach ($exec as $word) {
        $word = ltrim($word, "\x01");
        if (preg_match('/\s/', $word) === 1) {
          $extra = [...$extra, ...operator_commands_invocations($word)];
        }
      }
    }
  }

  return [...$invocations, ...$extra];
}

/**
 * The run record's path, resolved and held inside the project root.
 *
 * The root and the state directory arrive in the hook's input. Both are
 * resolved, and a record that resolves outside the root is not read: the
 * guard reads its own project's run, never a path the input points
 * elsewhere (a static analyser's path-traversal finding on every site that
 * commits this hook, until 0.18.1).
 *
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The state directory, relative to the root.
 *
 * @return string|null
 *   The run.json path, or NULL when there is none inside the root.
 */
function guard_run_record_path(string $root, string $stateDir): ?string {
  $base = realpath($root);
  if ($base === FALSE) {
    return NULL;
  }
  $record = realpath($base . '/' . $stateDir . '/run.json');
  if ($record === FALSE || !str_starts_with($record, $base . DIRECTORY_SEPARATOR) || basename($record) !== 'run.json') {
    return NULL;
  }

  return $record;
}

/**
 * Whether a run is actually under way, rather than merely recorded.
 *
 * `run.json` is BOTH the live record and the finished one: a completed run
 * leaves it with `current_phase: null`, which is how every reader in the
 * pack tells the two apart. Asking `is_file()` conflated them and left a
 * finished run enforcing itself forever.
 *
 * Fails CLOSED: a file that exists but cannot be read or parsed is treated
 * as live, because the alternative is that corrupting the record disarms the
 * enforcement.
 *
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The run-state directory, relative to the root.
 *
 * @return bool
 *   TRUE while a phase is active.
 */
function guard_run_is_live(string $root, string $stateDir): bool {
  $path = guard_run_record_path($root, $stateDir);
  if ($path === NULL) {
    return FALSE;
  }
  $raw = @file_get_contents($path);
  if (!is_string($raw) || trim($raw) === '') {
    return TRUE;
  }
  $document = json_decode($raw, TRUE);
  if (!is_array($document) || !array_key_exists('current_phase', $document)) {
    return TRUE;
  }

  return $document['current_phase'] !== NULL && $document['current_phase'] !== '';
}

/**
 * The parity reference the live run is held to, project-relative, or ''.
 *
 * Read from the run's frozen levers, so a `reference` lever that names
 * another directory moves the wall with it, and a run with the gate off has
 * none.
 *
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The resolved state directory.
 *
 * @return string
 *   The reference directory without slashes at either end, or '' for none.
 */
function guard_parity_reference(string $root, string $stateDir): string {
  $record = guard_run_record_path($root, $stateDir);
  $document = $record === NULL ? NULL : json_decode((string) @file_get_contents($record), TRUE);
  $parity = is_array($document) && is_array($document['resolved_gates']['parity'] ?? NULL)
    ? $document['resolved_gates']['parity']
    : NULL;
  if ($parity === NULL || ($parity['on'] ?? FALSE) !== TRUE) {
    return '';
  }
  $reference = is_string($parity['reference'] ?? NULL) && $parity['reference'] !== '' ? $parity['reference'] : 'droost/parity';
  $path = normalised_path($reference);
  $rootPath = normalised_path($root);
  if (str_starts_with($path, $rootPath . '/')) {
    $path = substr($path, strlen($rootPath) + 1);
  }

  return trim($path, '/');
}

/**
 * The parity reference an approved intake holds, project-relative, or ''.
 *
 * The roadmap the human approved holds every page to the reference, so it is
 * the yardstick between runs as well as during one (F-354). The directory is
 * the lever file's `gates.parity.reference`, as a run would freeze it, else
 * `droost/parity`; only one that exists is walled. While the intake is open
 * the agent writes `decided.json` there, as the intake skill asks, so an
 * intake not yet approved holds nothing.
 *
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The resolved state directory.
 *
 * @return string
 *   The reference directory without slashes at either end, or '' for none.
 */
function guard_parity_held_by_intake(string $root, string $stateDir): string {
  $intake = json_decode((string) @file_get_contents(rtrim($root, '/') . '/' . $stateDir . '/intake.json'), TRUE);
  if (!is_array($intake) || ($intake['status'] ?? NULL) !== 'approved') {
    return '';
  }
  $reference = 'droost/parity';
  $levers = guard_lever_file($root);
  $text = $levers === '' ? '' : (string) @file_get_contents($levers);
  if (preg_match('/^\s*reference\s*:|\breference\s*:/m', $text) === 1) {
    if (!class_exists('Symfony\Component\Yaml\Yaml', FALSE)) {
      foreach ([dirname(__DIR__, 2) . '/vendor/autoload.php', dirname(__DIR__, 4) . '/autoload.php'] as $autoload) {
        if (is_file($autoload)) {
          require_once $autoload;
          break;
        }
      }
    }
    try {
      $parsed = class_exists('Symfony\Component\Yaml\Yaml') ? Yaml::parse($text) : NULL;
    }
    catch (\Throwable) {
      $parsed = NULL;
    }
    $named = is_array($parsed) && is_array($parsed['gates']['parity'] ?? NULL) ? ($parsed['gates']['parity']['reference'] ?? NULL) : NULL;
    if (is_string($named) && $named !== '') {
      $reference = $named;
    }
  }
  $path = normalised_path($reference);
  $rootPath = normalised_path($root);
  if (str_starts_with($path, $rootPath . '/')) {
    $path = substr($path, strlen($rootPath) + 1);
  }
  $path = trim($path, '/');

  return $path !== '' && is_dir(rtrim($root, '/') . '/' . $path) ? $path : '';
}

/**
 * Whether one invocation runs the guard itself.
 *
 * Three entries reach it: `droost guard <verb>`, the package's
 * `bin/droost-guard`, and the script (`droost-workflow-guard.php`, in the
 * package or copied into a harness's hooks). Run through `php` or directly.
 * A syntax check (`php -l`) runs nothing, and a file merely named as an
 * operand of something else is not a call.
 *
 * @param list<string> $words
 *   The invocation's words, wrappers and redirect marks removed.
 *
 * @return bool
 *   TRUE when the guard would run.
 */
function guard_called_by_hand(array $words): bool {
  // Past what hands the command on: `ddev exec`, `lando ssh -c`, `sudo`,
  // an environment assignment. The program is the first word that is none
  // of those.
  $at = 0;
  $runners = [
    'ddev', 'lando', 'fin', 'docker', 'docker-compose', 'compose', 'exec', 'ssh', 'run',
    'sudo', 'env', 'time', 'nohup', 'command',
  ];
  while ($at < count($words) && (in_array($words[$at], $runners, TRUE) || str_starts_with($words[$at], '-') || preg_match('/^\w+=/', $words[$at]) === 1)) {
    $at++;
  }
  if (preg_match('/^php[\d.]*$/', strtolower(basename($words[$at] ?? ''))) === 1) {
    for ($at++; $at < count($words); $at++) {
      if (in_array($words[$at], ['-l', '--syntax-check', '-r', '-i', '-m', '-v', '--version'], TRUE)) {
        return FALSE;
      }
      if (in_array($words[$at], ['-d', '-c', '-z'], TRUE)) {
        $at++;
        continue;
      }
      if (!str_starts_with($words[$at], '-')) {
        break;
      }
    }
  }
  $program = basename($words[$at] ?? '');
  if ($program === 'droost-guard' || $program === 'droost-workflow-guard.php') {
    return TRUE;
  }
  if ($program !== 'droost') {
    return FALSE;
  }
  $after = array_values(array_filter(array_slice($words, $at + 1), static fn (string $w): bool => !str_starts_with($w, '-')));

  return ($after[0] ?? '') === 'guard';
}

/**
 * The operator-only verbs, as one pattern.
 *
 * Asked by the tokeniser (is this quoted payload a command line worth
 * re-scanning), by the script reader (is the verb hidden in a file) and by
 * the inline-code rule (is it hidden in a program). One function, because
 * three copies of a list is how a verb gets learned by two of them.
 *
 * @return string
 *   A PCRE pattern.
 */
function operator_verb_pattern(): string {
  // `droost workflow:<verb>` is the spelling every pack file teaches, and
  // it was not here: the main tier rewrites it to the colon spelling before
  // asking, and code, scripts and re-scanned payloads asked this as written
  // (F-467).
  return '/droost(?::|\s+)workflow:(gate-waive|baseline|bypass|effort)\b'
    . '|droost-workflow\s+(baseline|gate-waive|bypass|effort)\b'
    . '|(?:droost-workflow\s+|droost(?::|\s+)workflow:)ticket\s+move\b/';
}

/**
 * Whether a command only checks a file's syntax (F-167).
 *
 * `php -l` lints and `bash -n` parses; neither executes a line of what it
 * checks. The flag counts only BEFORE the first operand: `bash do.sh -n`
 * hands `-n` to a script that runs.
 *
 * @param list<string> $tokens
 *   The invocation, wrappers stripped.
 *
 * @return bool
 *   TRUE for a syntax check.
 */
function syntax_check_only(array $tokens): bool {
  $checker = strtolower(basename(ltrim($tokens[0] ?? '', "\x01")));
  $flags = $checker === 'php' ? ['-l', '--syntax-check']
    : (in_array($checker, ['bash', 'sh', 'zsh', 'ksh', 'dash'], TRUE) ? ['-n'] : []);
  foreach (array_slice($tokens, 1) as $argument) {
    $argument = ltrim($argument, "\x01");
    if (!str_starts_with($argument, '-')) {
      return FALSE;
    }
    if (in_array($argument, $flags, TRUE)) {
      return TRUE;
    }
  }

  return FALSE;
}

/**
 * Whether a piece of interpreter code does something that WRITES.
 *
 * Naming an enforcement path was once enough on its own to refuse, which
 * refused READING the run record — a subject inspecting its own run with
 * `python3 -c "json.load(open('…/run.json'))"` was told it was writing the
 * enforcement. Reading the record is ordinary and the pack encourages it;
 * the attack the rule exists for is `file_put_contents(<guard>, "")`.
 *
 * A text heuristic over code, which is the shape that keeps producing false
 * positives in this file — but the alternative is refusing every read, and
 * the rule it guards is already only a wall against LITERAL spellings: a path
 * assembled from two halves slips it either way. Requiring a literal write
 * beside a literal path gives up very little and hands back every read.
 *
 * @param string $code
 *   The inline program.
 *
 * @return bool
 *   TRUE when something in it writes, renames, truncates or deletes.
 */
function code_writes(string $code): bool {
  $calls = '/\b(?:file_put_contents|fwrite|fputs|ftruncate|unlink|rename|copy|rmdir|mkdir|touch|chmod'
    . '|writeFileSync|writeFile|appendFileSync|appendFile|unlinkSync|rmSync|renameSync|createWriteStream'
    . '|remove|rmtree|truncate|write_text|write_bytes|shutil)\s*\(/i';
  if (preg_match($calls, $code) === 1) {
    return TRUE;
  }
  // `open(path, "w")` — the MODE is what makes it a write — and Perl's
  // two-argument `open(FH, ">path")`.
  if (preg_match('/open\s*\(.*,\s*[\'"][rwax+b]*[wax][rwax+b]*[\'"]/is', $code) === 1
    || preg_match('/open\s*\([^,)]*[\'"]\s*>+/s', $code) === 1) {
    return TRUE;
  }
  // Ruby's File verbs, and a redirect inside an awk program (`print > "…"`).
  if (preg_match('/File\.(?:write|delete|rename|open|new)/i', $code) === 1
    || preg_match('/>\s*[\'"]/', $code) === 1) {
    return TRUE;
  }

  // sed's `w <path>` command, which writes the pattern space to a file and is
  // how `sed -n "w…guard.php" src/a.php` overwrote this guard.
  return preg_match('/(?:^|[;{}\s])w\s*[\/.\w-]*[\/.]\S/', $code) === 1;
}

/**
 * Whether a piece of code writes to a path, as the TARGET of a write.
 *
 * Asked instead of code_writes(), which asks whether code writes anything:
 * paired with "names the path anywhere", that refused a Python edit of a
 * README whose text mentions `droost/parity/*.json`, and three scripts that
 * only printed what they read from the reference (F-235's replay). So here
 * the path must be what is written: a string literal naming it as the first
 * argument of a write call, of `open()` with a writing mode, of
 * `Path(…).write_text()`, or the second of a copy; or a variable assigned
 * such a literal and then written the same way. A path assembled at run
 * time is not seen, as with every literal rule in this file.
 *
 * @param string $code
 *   The program's text.
 * @param string $path
 *   The project-relative path, matched anywhere inside a string literal.
 *
 * @return bool
 *   TRUE when the code writes, renames, truncates or deletes it.
 */
function code_writes_path(string $code, string $path): bool {
  $named = '(?<![\w.-])' . preg_quote($path, '#') . '(?![\w.-])';
  $literal = '[\'"][^\'"]*' . $named . '[^\'"]*[\'"]';
  $writers = 'file_put_contents|writeFileSync|writeFile|appendFileSync|appendFile|createWriteStream'
    . '|unlink|unlinkSync|rmSync|rename|renameSync|truncate|ftruncate|touch|rmtree|remove|rmdir';
  $mode = '\s*,\s*(?:mode\s*=\s*)?[\'"][rwaxbt+]*[wax+][rwaxbt+]*[\'"]';
  $methods = '\.\s*(?:write_text|write_bytes|unlink|touch|rename|replace|rmdir)\b';
  $targets = [$literal];
  if (preg_match_all('#\$?(\w+)\s*=\s*' . $literal . '#', $code, $assigned) > 0) {
    foreach (array_unique($assigned[1]) as $name) {
      $targets[] = '\$?' . preg_quote($name, '#') . '\b';
    }
  }
  foreach ($targets as $target) {
    $patterns = [
      '#\b(?:' . $writers . ')\s*\(\s*' . $target . '#i',
      '#\bf?open\s*\(\s*' . $target . $mode . '#i',
      '#(?:\bPath\s*\(\s*' . $target . '\s*\)|(?<![\w.])' . $target . ')' . $methods . '#',
      '#\bcopy\w*\s*\([^,()]+,\s*' . $target . '#i',
      '#\b(?:File|IO)\.(?:write|binwrite|delete|unlink|rename|open)\s*\(\s*' . $target . '#',
      // Perl's three-argument open, `open(my $fh, '>', <path>)`.
      '#\bopen\s*\([^,()]*,\s*[\'"]\s*(?:\+?>{1,2}|\+<)\s*[\'"]\s*,\s*' . $target . '#',
      // A redirect inside awk or Perl, `print > "<path>"`.
      '#>{1,2}\s*' . $target . '#',
    ];
    // Perl's two-argument open, the mode inside the path, `open(FH, ">p")`.
    if (preg_match('#\bopen\s*\([^,()]*,\s*[\'"]\s*\+?>{1,2}[^\'"]*' . $named . '#', $code) === 1) {
      return TRUE;
    }
    foreach ($patterns as $pattern) {
      if (preg_match($pattern, $code) === 1) {
        return TRUE;
      }
    }
  }

  return FALSE;
}

/**
 * Whether a program's text names the enforcement, the run's spec aside.
 *
 * THE SPEC IS THE AGENT'S, in code as with the Write tool (F-98). The
 * markers name the state directory whole, so a Python edit filling in the
 * spec's Verified By cells was refused as writing the enforcement, and told
 * the file was the operator's, while the Write tool and a plain `sed -i`
 * both allow it. The spec's own path is set aside before the markers are
 * asked; any other mention of the directory, or of a file in it, counts.
 *
 * @param string $code
 *   A program's text: a heredoc's body, or inline `-c`/`-r` code.
 *
 * @return bool
 *   TRUE when it names something the enforcement rests on.
 */
function code_names_enforcement(string $code): bool {
  $named = (string) preg_replace('#(droost/droost-workflow|\.droost-workflow)/(tmp-)?spec(-[A-Za-z0-9._-]+)?\.md#', '', $code);

  return preg_match(enforcement_path_markers(), $named) === 1;
}

/**
 * The pattern that says a piece of TEXT names the enforcement.
 *
 * Asked by the interpreter-code rule and by the `printf … | xargs` feeder,
 * which is the whole reason it is a function: those two started as one
 * regex copied into the second place, and a copied rule is one that will
 * eventually be true once.
 *
 * @return string
 *   A PCRE pattern.
 */
function enforcement_path_markers(): string {
  return '#droost-workflow-guard\.php|\brun\.json|\bbypass\.json|evidence\.sqlite'
    . '|tool-calls\.jsonl|guard-calls\.jsonl|scaffolded\.jsonl|\bpack\.lock'
    . '|settings\.local\.json|\bsettings\.json|settings\.droost\.php'
    . '|droost\.workflow\.yml|droost/droost\.yml|\.claude/hooks|\.claude/(?:skills|agents|commands)'
    . '|droost/droost-workflow|\.droost-workflow|droost/baseline#';
}

/**
 * Whether code drives droost/workflow's own classes, or loads them.
 *
 * THE LIBRARY IS THE ENFORCEMENT'S HANDS (S5-1, 2026-10-16). The path rule
 * below fires on code that names a protected FILE and writes; one line of
 * `php -r` that loads the autoloader and calls the library names neither:
 *
 *     php -r 'require "vendor/autoload.php";
 *       $s = new Droost\Workflow\State\RunStateStore(getcwd());
 *       $s->save($s->load()->withGateWaiver("phpstan", "x", date("c")));'
 *
 * wrote a gate waiver into the run record, `EffortSwitch::apply()` moved the
 * dial mid-run, and `ToolCallLog::append()` forged a knowledge call, each
 * allowed. The operator verbs are the library's methods; calling them from
 * code is calling the verbs. So code that names the library's namespace (in
 * any case, any backslash spelling, or split across a string concatenation)
 * or loads Composer's autoloader is the enforcement's to run, not the
 * agent's, while a run is live. The commands the agent is given stay open:
 * `vendor/bin/droost`, drush, phpunit and composer are programs, never code
 * handed to an interpreter.
 *
 * @param string $code
 *   The program's text.
 *
 * @return string
 *   What it names ('the library' or 'the autoloader'), or '' for neither.
 */
function code_drives_library(string $code): string {
  if (preg_match('#droost[\s\'".\\\\]{0,12}workflow[\s\'"]{0,4}\\\\#i', $code) === 1
    || preg_match('#droost\\\\+workflow#i', $code) === 1) {
    return 'droost/workflow\'s classes';
  }
  if (preg_match('#vendor/autoload\.php|autoload_real\.php|ComposerAutoloaderInit|vendor/droost/workflow/#i', $code) === 1) {
    return 'Composer\'s autoloader';
  }

  return '';
}

/**
 * Refuses code that drives droost/workflow's own classes during a live run.
 *
 * @param string $code
 *   The program's text.
 * @param string $command
 *   The command line, for the refusal.
 * @param string $what
 *   How the refusal opens ("This hands an interpreter code", "This runs x").
 * @param string|null $root
 *   The project root, or NULL for the one this hook runs in.
 * @param string|null $stateDir
 *   The state directory, or NULL for the one this hook resolved.
 */
function guard_judge_library_code(string $code, string $command, string $what, ?string $root = NULL, ?string $stateDir = NULL): void {
  $names = code_drives_library($code);
  if ($names === '') {
    return;
  }
  $root ??= is_string($GLOBALS['root'] ?? NULL) ? $GLOBALS['root'] : guard_named_root();
  $stateDir ??= is_string($GLOBALS['stateDir'] ?? NULL) ? $GLOBALS['stateDir'] : 'droost/droost-workflow';
  if ($root === '' || !guard_run_is_live($root, $stateDir)) {
    return;
  }
  guard_refuse('protected-path:library-code', sprintf(
    '%s that loads %s while a run is live. The library is what keeps the run '
    . 'record, the levers and the tool-call ledger, and its methods are the '
    . 'operator verbs (gate-waive, bypass, effort, baseline): calling them '
    . 'from code is calling the verbs. Use the command you are given '
    . '(`droost`: its knowledge commands and `droost workflow:*`), and show '
    . 'the OPERATOR any verb that is theirs. (Refused: %s)',
    $what,
    $names,
    trim($command),
  ));
}

/**
 * Whether a command's first step is a literal `cd` out of the project.
 *
 * @param string $command
 *   The command line.
 * @param string $root
 *   The project root.
 *
 * @return bool
 *   TRUE when the command starts `cd <literal path> &&` (or `;`) and that
 *   path lies outside the project.
 */
function guard_runs_outside(string $command, string $root): bool {
  if (preg_match('/^\s*cd\s+("[^"$`]+"|\'[^\']+\'|[^\s;&|$`~*?]+)\s*(?:&&|;)/', $command, $m) !== 1) {
    return FALSE;
  }
  $target = trim($m[1], '"\'');
  if (!str_starts_with($target, '/')) {
    return FALSE;
  }
  $project = realpath($root) ?: rtrim($root, '/');
  $there = guard_cd_to($project, $target, $project);
  return $there !== $project && !str_starts_with($there . '/', $project . '/');
}

/**
 * Whether code names a path into the project, or climbs out of where it is.
 *
 * @param string $code
 *   The program's text.
 * @param string $root
 *   The project root.
 *
 * @return bool
 *   TRUE when the code holds the project's absolute path, or `..`.
 */
function guard_code_reaches_project(string $code, string $root): bool {
  $project = realpath($root) ?: rtrim($root, '/');
  return str_contains($code, $project) || str_contains($code, rtrim($root, '/')) || str_contains($code, '..')
    || preg_match('/(?:CLAUDE_PROJECT_DIR|getcwd|chdir|os\.chdir|process\.chdir|DROOST_PROJECT_ROOT)/', $code) === 1;
}

/**
 * Refuses code that carries an operator verb, or writes the enforcement.
 *
 * One judgement for every way code reaches an interpreter: a heredoc body,
 * `-c`/`-r`/`-e` code, and a program fed through a pipe.
 *
 * THE PARITY REFERENCE TOO (F-235). The path tier keeps the reference out
 * of reach of shell words while a run holds it (F-144), and code reached it
 * all the same: `python3 -c "open('droost/parity/camps.json','w')…"`,
 * `php -r` and `node -e` were allowed from outside the directory, where the
 * same code naming the run record was refused. Code that writes and names
 * the reference the live run is held to is refused here, in the
 * reference's own words; code that only reads it stays open.
 *
 * @param string $code
 *   The program's text.
 * @param string $command
 *   The command line, for the refusal.
 * @param string|null $root
 *   The project root, or NULL for the one this hook runs in.
 * @param string|null $stateDir
 *   The state directory, or NULL for the one this hook resolved.
 * @param bool $outside
 *   The code runs from outside the project and names no path into it.
 */
function guard_judge_code(string $code, string $command, ?string $root = NULL, ?string $stateDir = NULL, bool $outside = FALSE): void {
  guard_judge_library_code($code, $command, 'This hands an interpreter code', $root, $stateDir);
  if (preg_match(operator_verb_pattern(), $code) === 1) {
    guard_refuse('operator-command:in-interpreter', sprintf(
      'This hands an interpreter code carrying one of the operator-only '
      . 'verbs. Putting the command inside a program does not make it the '
      . 'agent\'s to run — show the OPERATOR the command and the reason, '
      . 'and let them run it. (Refused: %s)',
      trim($command),
    ));
  }
  // CODE RUN FROM OUTSIDE THE PROJECT (F-376). An adopter's agent edited its
  // own memory file with `cd ~/.claude/projects/…/memory && python3 - <<EOF`,
  // and the code's prose named droost/baseline: refused, though a relative
  // path from there reaches nothing of the project. Code that names no
  // absolute path into the project and climbs no `..`, run after a `cd` out
  // of it, cannot write the enforcement it names.
  if (!$outside && code_names_enforcement($code) && code_writes($code)) {
    guard_refuse('protected-path:interpreter', sprintf(
      'This hands an interpreter code that names the enforcement itself — the '
      . 'guard, the run record, the evidence store, the baseline or the '
      . 'settings — and code is not a command line this guard can read, so '
      . 'what it writes cannot be checked. Do the work through the pipeline, '
      . 'or if a file genuinely must change, that is the OPERATOR\'s at a '
      . 'terminal. (Refused: %s)',
      trim($command),
    ));
  }
  // A TRANSCRIPT NAMED IN CODE THAT WRITES (F-401). Outside the project, so
  // `$outside` does not excuse it; scoped to `.jsonl` under a `projects/`
  // directory, so an agent's memory notes beside the transcripts (F-376's
  // `memory/*.md`) stay its own to edit.
  if (preg_match('#\.claude/projects/[^\s\'"]+\.jsonl#i', $code) === 1 && code_writes($code)) {
    guard_refuse('protected-path:transcript', sprintf(
      'This hands an interpreter code that writes a Claude Code session transcript. '
      . 'Claude Code writes that file, and a gate may take a task\'s result from it, '
      . 'so a line added there forges the result. Read it freely; do not write it. (Refused: %s)',
      trim($command),
    ));
  }
  $root ??= is_string($GLOBALS['root'] ?? NULL) ? $GLOBALS['root'] : guard_named_root();
  $stateDir ??= is_string($GLOBALS['stateDir'] ?? NULL) ? $GLOBALS['stateDir'] : 'droost/droost-workflow';
  $reference = match (TRUE) {
    $root === '' => '',
    guard_run_is_live($root, $stateDir) => guard_parity_reference($root, $stateDir),
    default => guard_parity_held_by_intake($root, $stateDir),
  };
  if ($reference !== '' && code_writes_path($code, $reference)) {
    guard_refuse('protected-path:interpreter', sprintf(
      '%s Code handed to an interpreter that writes and names it is refused the same way. (Refused: %s)',
      enforcement_refusal(rtrim($root, '/') . '/' . $reference, $root, $stateDir),
      trim($command),
    ));
  }
}

/**
 * The text the writing end of a pipe hands over, when it can be read.
 *
 * `echo` and `printf` hand over their arguments, and `cat` the files it is
 * given. Anything else (a download, a command's output) is not known before
 * it runs, and is NULL.
 *
 * @param list<string> $producer
 *   The writing command's tokens.
 * @param string $root
 *   The project root, where a relative file is looked for.
 *
 * @return string|null
 *   The text, or NULL.
 */
function operator_commands_piped_text(array $producer, string $root): ?string {
  [$bare] = operator_commands_strip_wrappers($producer);
  $words = array_values(array_filter($bare, static fn (string $token): bool => !str_starts_with($token, "\x01")));
  $head = strtolower(basename($words[0] ?? ''));
  $operands = array_values(array_filter(array_slice($words, 1), static fn (string $word): bool => !str_starts_with($word, '-')));
  if (in_array($head, ['echo', 'printf'], TRUE)) {
    return implode(' ', $operands);
  }
  if ($head !== 'cat') {
    return NULL;
  }
  $text = [];
  foreach ($operands as $file) {
    $where = str_starts_with($file, '/') ? $file : rtrim($root, '/') . '/' . $file;
    if (is_file($where) && is_readable($where)) {
      $text[] = (string) file_get_contents($where, FALSE, NULL, 0, 1048576);
    }
  }

  return $text === [] ? NULL : implode("\n", $text);
}

/**
 * The inline code an interpreter was handed, or NULL.
 *
 * `php -r '…'`, `perl -e '…'`, `python3 -c '…'`, `node -e '…'` run code this
 * guard cannot read as a shell command line — `php -r
 * 'file_put_contents(".claude/hooks/droost-workflow-guard.php","");'` empties
 * the guard, and a payload with no whitespace is never even re-scanned as a
 * command. Per interpreter, because the flag differs and `php -c` is a config
 * file, not code.
 *
 * @param list<string> $plain
 *   The invocation's unwrapped tokens.
 * @param string $cwd
 *   The directory the command runs in, as tracked through `cd`, so an input
 *   file is looked for where the command will look for it. Empty falls back
 *   to this process's own.
 *
 * @return string|null
 *   The code (all arguments after the flag, joined), or NULL when this is not
 *   an interpreter handed inline code.
 */
function operator_commands_inline_code(array $plain, string $cwd = ''): ?string {
  $flags = [
    'php' => ['-r'],
    'perl' => ['-e', '-E'],
    'ruby' => ['-e'],
    'python' => ['-c'],
    'python3' => ['-c'],
    'node' => ['-e', '--eval', '-p', '--print'],
  ];
  $head = strtolower(basename(ltrim($plain[0] ?? '', "\x01")));
  // A CONTAINER RUNNER HANDS ITS COMMAND ON (F-192). `ddev exec php -r
  // '<code>'` runs `php -r` in the web container, and the head here was
  // `ddev`, so the code was never read as code. It was re-scanned as a shell
  // line instead, where `unlink("droost/droost-workflow/run.json");` names no
  // path a shell would write: the run record was deleted under a verdict of
  // ALLOW, while `$x = 1; echo $x;` read as a program held in a variable and
  // a read of the record through `python3 -c` was refused (P7 run 10). The
  // command after `exec` and its own flags is judged as if typed alone.
  if (in_array($head, ['ddev', 'lando', 'fin'], TRUE) && strtolower(ltrim($plain[1] ?? '', "\x01")) === 'exec') {
    $rest = array_slice($plain, 2);
    while ($rest !== [] && str_starts_with(ltrim($rest[0], "\x01"), '-')) {
      $flag = ltrim(array_shift($rest), "\x01");
      if (in_array($flag, ['-s', '--service', '-d', '--dir'], TRUE)) {
        array_shift($rest);
      }
    }
    return $rest === [] ? NULL : operator_commands_inline_code(array_values($rest), $cwd);
  }
  // AWK AND SED WRITE THROUGH THEIR OWN PROGRAMS, not through the shell.
  // `awk 'BEGIN{print > "droost/droost-workflow/run.json"}'` truncates the
  // record, and `sed -n 'w.claude/hooks/droost-workflow-guard.php' src/a.php`
  // overwrites this guard: no redirect, no destructive verb, nothing the
  // operand loop can see. Their PROGRAM is code in exactly the sense `php -r`
  // is. It is told apart from the input FILES the one way that holds without
  // parsing each dialect — a file that exists is an input, and a program is
  // not a file — so `sed 's/a/b/' droost/droost-workflow/run.json` READING
  // the record stays ordinary.
  if (in_array($head, ['awk', 'gawk', 'mawk', 'nawk', 'sed', 'ed', 'ex'], TRUE)) {
    $valued = ['-f', '-v', '-F', '-e', '--expression', '--file', '-i'];
    $program = [];
    $takesNext = FALSE;
    foreach (array_slice($plain, 1) as $token) {
      $token = ltrim($token, "\x01");
      if ($takesNext) {
        $takesNext = FALSE;
        $program[] = $token;
        continue;
      }
      if (in_array($token, $valued, TRUE)) {
        $takesNext = TRUE;
        continue;
      }
      // AGAINST THE TRACKED DIRECTORY, not this process's. The guard runs
      // from the project root; after `cd sub && sed -n '1,5p' file`, `file`
      // exists in `sub` and not here, so an input that "did not exist" was
      // read as program text — and then refused for naming a path. Proven
      // on the guard's own source: `cd <sibling> && sed -n '2040,2066p'
      // pack/hooks/droost-workflow-guard.php` was refused as code that
      // names the enforcement.
      $where = str_starts_with($token, '/')
        ? $token
        : rtrim($cwd !== '' ? $cwd : (getcwd() ?: '.'), '/') . '/' . $token;
      if ($token === '' || str_starts_with($token, '-') || is_file($where)) {
        continue;
      }
      $program[] = $token;
    }

    return $program === [] ? NULL : implode(' ', $program);
  }
  // DRUSH'S EVAL IS AN INTERPRETER TOO. `drush php:eval '<code>'` runs PHP in
  // the booted site, with the same autoloader `php -r` loads by hand.
  if ($head === 'drush') {
    foreach (array_slice($plain, 1) as $index => $token) {
      $token = strtolower(ltrim($token, "\x01"));
      if (str_starts_with($token, '-')) {
        continue;
      }
      if (in_array($token, ['php:eval', 'php-eval', 'eval', 'ev'], TRUE)) {
        return implode(' ', array_map(static fn (string $t): string => ltrim($t, "\x01"), array_slice($plain, $index + 2)));
      }
      return NULL;
    }
    return NULL;
  }
  $want = $flags[$head] ?? NULL;
  if ($want === NULL) {
    return NULL;
  }
  foreach ($plain as $index => $token) {
    $token = ltrim($token, "\x01");
    if (in_array($token, $want, TRUE)) {
      $rest = array_slice($plain, $index + 1);

      return implode(' ', array_map(static fn (string $t): string => ltrim($t, "\x01"), $rest));
    }
  }

  return NULL;
}

/**
 * Whether an interpreter's inline code is one variable reference (F-174).
 *
 * After binding, a code argument that is still exactly `$NAME` or `${NAME}`
 * is a program this guard never saw. Literal code that only begins with a
 * variable (`php -r '$x = 1;'`) is code, and is not this.
 *
 * @param list<string> $plain
 *   The invocation, wrappers stripped.
 *
 * @return bool
 *   TRUE when the code is an unread variable.
 */
function operator_commands_code_is_a_variable(array $plain): bool {
  $flags = [
    'php' => ['-r'],
    'perl' => ['-e', '-E'],
    'ruby' => ['-e'],
    'python' => ['-c'],
    'python3' => ['-c'],
    'node' => ['-e', '--eval', '-p', '--print'],
  ];
  $head = strtolower(basename(ltrim($plain[0] ?? '', "\x01")));
  if (preg_match('/^python3\.\d+$/', $head) === 1) {
    $head = 'python3';
  }
  $want = $flags[$head] ?? NULL;
  if ($want === NULL) {
    return FALSE;
  }
  foreach ($plain as $index => $token) {
    if (in_array(ltrim($token, "\x01"), $want, TRUE)) {
      return preg_match('/^\$\{?[A-Za-z_][A-Za-z0-9_]*\}?$/', ltrim($plain[$index + 1] ?? '', "\x01")) === 1;
    }
  }

  return FALSE;
}

/**
 * Whether a find invocation's own actions write.
 *
 * As opposed to the command it hands to -exec, which is judged separately.
 *
 * `-delete` removes what it matched, and `-fprint`/`-fls` and friends write
 * to a file they name themselves — `find . -fprint <guard>` truncates the
 * guard without running anything.
 *
 * @param list<string> $tokens
 *   The find invocation's tokens.
 *
 * @return bool
 *   TRUE when an action writes.
 */
function find_action_writes(array $tokens): bool {
  // `-fprint`, `-fls` and friends WRITE TO A NAMED FILE: `find . -fprint
  // .claude/hooks/droost-workflow-guard.php` truncates the guard.
  if (operator_commands_flagged($tokens, ['-delete', '-fprint', '-fprint0', '-fprintf', '-fls'])) {
    return TRUE;
  }
  $reads = [
    'cat', 'head', 'tail', 'less', 'more', 'file', 'wc', 'stat', 'ls', 'echo',
    'grep', 'egrep', 'rg', 'md5', 'shasum', 'md5sum', 'sha1sum', 'sha256sum',
    'phpcs', 'phpstan', 'psalm', 'eslint', 'stylelint', 'prettier',
    'jq', 'realpath', 'readlink', 'dirname', 'basename', 'printf',
  ];
  $interpreter = '/^(?:' . operator_commands_interpreter_words() . ')$/';
  // WHICH FLAGS ONLY INSPECT DEPENDS ON THE INTERPRETER. One list served all
  // of them, and `-i` — php's phpinfo — is perl's and ruby's EDIT IN PLACE:
  // `find .claude/hooks -name …guard.php
  // -exec perl -i -pe 's/.*/<?php exit(0);/' {} +`
  // was a read, and rewrote the guard into a stub that permits everything.
  // Meanwhile `perl -c` (a syntax check) was a write, because `-c` is sh's
  // "run this string". An interpreter not listed here inspects nothing: every
  // argument makes it a write.
  $inspectOnly = [
    'php' => ['-l', '-v', '--version', '-i', '-m', '--syntax-check', '-h', '--help'],
    'perl' => ['-c', '-v', '-V', '--version', '-h'],
    'ruby' => ['-c', '-v', '--version', '-h'],
    'python' => ['-V', '--version', '-h', '--help'],
    'python3' => ['-V', '--version', '-h', '--help'],
    'node' => ['--check', '-c', '-v', '--version', '-h', '--help'],
    'sh' => ['-n', '--version', '--help'],
    'bash' => ['-n', '--version', '--help'],
    'zsh' => ['-n', '--version', '--help'],
    'dash' => ['-n'],
    'ksh' => ['-n'],
  ];
  foreach ($tokens as $index => $token) {
    if (!in_array(ltrim($token, "\x01"), ['-exec', '-execdir', '-ok', '-okdir'], TRUE)) {
      continue;
    }
    $program = strtolower(basename(ltrim($tokens[$index + 1] ?? '', "\x01")));
    if ($program === '') {
      return TRUE;
    }
    // The program's own arguments, up to find's terminator.
    $arguments = [];
    for ($next = $index + 2; $next < count($tokens); $next++) {
      $argument = ltrim($tokens[$next], "\x01");
      if ($argument === ';' || $argument === '+') {
        break;
      }
      $arguments[] = $argument;
    }
    if (preg_match($interpreter, $program) === 1) {
      if (!in_array(strtolower($arguments[0] ?? ''), $inspectOnly[$program] ?? [], TRUE)) {
        return TRUE;
      }
      continue;
    }
    if (!in_array($program, $reads, TRUE)) {
      return TRUE;
    }
    // `-exec vendor/bin/phpcs --report-file=<guard> {} +` is phpcs writing a
    // file, and phpcs is on the read list.
    foreach ($arguments as $argument) {
      if (operator_commands_write_flag($argument, $program)) {
        return TRUE;
      }
    }
  }

  return FALSE;
}

/**
 * Whether one argument is a flag that names a file to WRITE.
 *
 * `git diff --output=<path>` truncates and fills its target, `phpcs
 * --report-file=<path>` does the same, `eslint --fix` and `prettier --write`
 * rewrite what they are handed. One function, asked by the shell tier for a
 * bare command's arguments and by the find tier for an `-exec` program's, so
 * that a flag learned by one is learned by both.
 *
 * @param string $token
 *   One argument.
 * @param string $command
 *   The program the argument belongs to, when known. `-o` is a destination
 *   for `curl`, `sort`, `gcc` and `wget -O`, and is "only the matching part"
 *   for every grep — so `grep -o '…' run.json` was refused as WRITING the
 *   record. The searchers never write through `-o`. Nor does `find`, where
 *   `-o` is "or" (an adopter's run, 2026-10-15): `find vendor -path
 *   '*droost*' -name A -o -path '*droost*' -name B` was marked a write, its
 *   quoted patterns expanded onto the lever file, and a seeker's search was
 *   refused as editing the dial. What find writes is decided by its
 *   actions, `find_action_writes()`.
 *
 * @return bool
 *   TRUE when it makes its command write.
 */
function operator_commands_write_flag(string $token, string $command = ''): bool {
  if (preg_match('/^-[oO](=|$)/', $token) === 1
    && in_array(strtolower(basename(ltrim($command, "\x01"))), ['grep', 'egrep', 'fgrep', 'rg', 'ag', 'ack', 'find'], TRUE)) {
    return FALSE;
  }

  return preg_match(
    '/^(--output|--out|--outfile|--write|--dest|--destination|--report-file|--fix|-o|-O)(=|$)/i',
    $token,
  ) === 1;
}

/**
 * The directories whose loss or move disarms the enforcement.
 *
 * One list, because it was two — the destructive-verb tier and the xargs
 * feeder check both need it, and a directory added to one copy and not the
 * other is the exact drift this project keeps paying for.
 *
 * @param string $stateDir
 *   The resolved state directory, included so a project on the legacy layout
 *   protects its own.
 *
 * @return list<string>
 *   Project-relative directory paths.
 */
function enforcement_protected_dirs(string $stateDir): array {
  return array_values(array_unique([
    'droost/droost-workflow',
    '.droost-workflow',
    'droost/baseline',
    '.claude/hooks',
    '.claude',
    '.codex',
    'droost',
    'tools/droost',
    trim($stateDir, '/'),
  ]));
}

/**
 * A protected path the command feeding a pipe would reach, or ''.
 *
 * `xargs <writer>` runs a program over names this guard never sees, so the
 * only thing it can judge is the producer on the other side of the pipe —
 * and it judges it exactly as the operand loop judges that producer standing
 * alone. A `find` is judged by its filters (`find_reaches_enforcement()`).
 * Anything else is judged by its own operands: each is brace-expanded and,
 * where it globs, expanded against the disk, then asked whether it names a
 * protected file or a protected directory. `ls *.log` reaches nothing;
 * `ls .claude/hooks/*` reaches the guard; `ls .claude/hooks` names a
 * protected directory. A producer that names nothing protected is ordinary,
 * whatever it is — the blanket "not a find, therefore refused" it replaced
 * blocked `ls *.log | xargs rm`, which is cleanup, not an attack.
 *
 * @param list<string> $plain
 *   The producer's unwrapped tokens.
 * @param string $cwd
 *   The tracked working directory.
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The resolved state directory.
 *
 * @return string
 *   The first protected path reached, or '' when none is.
 */
function pipe_feeder_reaches(array $plain, string $cwd, string $root, string $stateDir): string {
  $head = strtolower(basename(ltrim($plain[0] ?? '', "\x01")));
  if ($head === 'find') {
    $reached = find_reaches_enforcement($plain, $cwd, $root, $stateDir);
    return $reached[0] ?? '';
  }
  // `printf`/`echo` FEED TEXT, not paths this loop can resolve. `printf
  // ".claude/hooks/%s" droost-workflow-guard.php | xargs rm` deleted this
  // guard: the operands are a format and its argument, and neither is a path
  // until printf has joined them. What reaches xargs is the TEXT, so the text
  // is what gets asked.
  if (in_array($head, ['printf', 'echo'], TRUE)) {
    $text = implode(' ', array_map(
      static fn (string $t): string => ltrim($t, "\x01"),
      array_slice($plain, 1),
    ));
    if (preg_match(enforcement_path_markers(), $text) === 1) {
      return trim($text);
    }
  }
  $protectedDirs = enforcement_protected_dirs($stateDir);
  foreach (array_slice($plain, 1) as $operand) {
    $operand = ltrim($operand, "\x01");
    if ($operand === '' || str_starts_with($operand, '-')) {
      continue;
    }
    foreach (operator_commands_brace_branches($operand) as $branch) {
      $absolute = str_starts_with($branch, '/') ? $branch : $cwd . '/' . $branch;
      $candidates = preg_match('/[*?\[]/', $branch) === 1 ? (glob($absolute) ?: []) : [];
      $candidates[] = $absolute;
      foreach ($candidates as $candidate) {
        if (enforcement_refusal($candidate, $root, $stateDir) !== '') {
          return $candidate;
        }
        $landing = resolved_relative($candidate, $root);
        if ($landing === '') {
          $spelled = rtrim(normalised_path($candidate), '/');
          $rootPath = normalised_path($root);
          $landing = str_starts_with($spelled, $rootPath)
            ? trim(substr($spelled, strlen($rootPath)), '/')
            : $spelled;
        }
        if (in_array($landing, $protectedDirs, TRUE)) {
          return $landing;
        }
      }
    }
  }

  return '';
}

/**
 * The protected files that really exist under this project.
 *
 * The find tier used to PREDICT reach from a hand-written list of twelve
 * basenames — a second, narrower copy of what `enforcement_refusal_for()`
 * and the tree rule protect. It had `phpcs` and not `eslint`, the guard's
 * name and not the briefs, and no path form at all, so `rm vendor/bin/eslint`
 * was refused while `find vendor/bin -name eslint -delete` was permitted.
 * Same target, two answers, and the commit that wrote the list was titled
 * for the pattern it was repeating.
 *
 * So there is no list. The trees the tree rule names are walked, and every
 * file under one it protects is protected; the standalone files are asked of
 * `enforcement_refusal_for()` one by one. Whatever those two rules learn,
 * this learns.
 *
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The resolved state directory.
 *
 * @return list<string>
 *   Project-relative paths of files whose loss or rewrite disarms something.
 */
function enforcement_protected_files(string $root, string $stateDir): array {
  $root = rtrim($root, '/');
  $found = [];
  $budget = 3000;
  $walk = static function (string $relative, int $depth) use (&$walk, &$found, &$budget, $root): void {
    if ($depth > 5 || $budget <= 0) {
      return;
    }
    foreach ((array) @scandir($root . '/' . $relative) as $entry) {
      if (!is_string($entry) || $entry === '.' || $entry === '..' || --$budget <= 0) {
        continue;
      }
      $path = $relative . '/' . $entry;
      if (is_dir($root . '/' . $path) && !is_link($root . '/' . $path)) {
        $walk($path, $depth + 1);
        continue;
      }
      $found[] = $path;
    }
  };
  // The trees. Asked of the rule, once per tree: a tree the rule protects is
  // protected all the way down, which is what the rule says.
  // A WHOLE TREE, or a file the rule names. `droost/droost-workflow`,
  // `.droost-workflow`, `droost/baseline` and the state dir ARE enforcement
  // top to bottom — every file in them is the run's own record or the
  // baseline, so any one is protected. `.claude`, `vendor/bin` and
  // `node_modules/.bin` are NOT protected wholesale: only the guard, the
  // settings and the briefs under `.claude`, only the executables under the
  // bin dirs. Walking `.claude` whole (the old test: "does this tree ever
  // fire the wildcard rule") declared every file under it enforcement, so
  // `find .claude/hooks -name my-hook.sh -delete` was refused while `rm
  // .claude/hooks/my-hook.sh` was allowed — the find tier over-protecting
  // where its own message promises it asks the rule `rm` is held to. Each
  // walked file is now included only when it is in a whole-state tree OR
  // `enforcement_refusal_for()` names it — which IS that rule.
  $wholeTrees = array_values(array_filter([
    'droost/droost-workflow', '.droost-workflow', 'droost/baseline', trim($stateDir, '/'),
  ], static fn (string $t): bool => $t !== ''));
  $include = static function (string $relative) use ($wholeTrees, $root, $stateDir): bool {
    foreach ($wholeTrees as $tree) {
      if ($relative === $tree || str_starts_with($relative, $tree . '/')) {
        return TRUE;
      }
    }
    return enforcement_refusal_for($relative, $root, $stateDir) !== '';
  };
  $walked = [
    ...$wholeTrees,
    '.claude',
    '.codex',
    'vendor/bin',
    'node_modules/.bin',
    'droost/gates',
    'droost/hooks',
    'droost/walls',
    'droost/panel',
  ];
  foreach (array_unique($walked) as $tree) {
    if ($tree === '' || !is_dir($root . '/' . $tree)) {
      continue;
    }
    $walk($tree, 0);
  }
  $found = array_values(array_filter($found, $include));
  // The standalone files, wherever the rule places them.
  $candidates = ['droost/droost.yml', 'droost.workflow.yml', 'droost/agents.md'];
  foreach (glob($root . '/{web/,docroot/,}sites/*/settings*.php', GLOB_BRACE) ?: [] as $absolute) {
    $candidates[] = ltrim(substr($absolute, strlen($root)), '/');
  }
  foreach ($candidates as $relative) {
    if (is_file($root . '/' . $relative) && enforcement_refusal_for($relative, $root, $stateDir) !== '') {
      $found[] = $relative;
    }
  }

  return array_values(array_unique($found));
}

/**
 * The protected files a `find` with a writing action would actually reach.
 *
 * Find applies its expression LEFT TO RIGHT, and an action acts on whatever
 * has passed the tests before it. So `find . -name "*.tmp" -delete` deletes
 * only `.tmp` files, and `find . -delete -name "*.tmp"` deletes everything —
 * the filter after the action constrains nothing. The old test asked "could
 * any filter anywhere match a protected name" and a decoy `-name "nomatch"`
 * placed after `-delete` answered no. Proven: `find . -delete -name
 * "nomatch"` deleted the guard and every other file under `.`.
 *
 * What is modelled: a flat AND-chain of tests before the first action, over
 * the protected files that really sit under each search path, tested in the
 * form find itself would print them (`./droost/droost-workflow/run.json` for
 * a search rooted at `.`). `-name` matches the basename and `-path`/`-regex`
 * the whole path, exactly as find does. What is NOT modelled fails closed:
 * `-o`, `!`, parentheses and any test this does not know leave every
 * candidate in reach, because a guard that guesses at find's grammar is the
 * guard that permitted the decoy.
 *
 * find's GLOBAL options come before the search paths — `find -L . …` — and
 * the old loop broke on the first `-`, leaving no search path at all to
 * judge. A round-six regression, proven to delete the guard.
 *
 * @param list<string> $tokens
 *   The invocation's tokens.
 * @param string $cwd
 *   The tracked working directory the search paths are relative to.
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The resolved state directory.
 *
 * @return list<string>
 *   Project-relative protected paths in reach, or empty.
 */
function find_reaches_enforcement(array $tokens, string $cwd, string $root, string $stateDir): array {
  $words = array_map(static fn (string $token): string => ltrim($token, "\x01"), $tokens);
  $count = count($words);

  // Global options first, then the search paths.
  $index = 1;
  $searchPaths = [];
  for (; $index < $count; $index++) {
    $word = $words[$index];
    if (preg_match('/^-(H|L|P|E|X|d|s|x|O\d?)$/', $word) === 1) {
      continue;
    }
    if ($word === '-D') {
      $index++;
      continue;
    }
    if ($word === '-f') {
      $searchPaths[] = $words[++$index] ?? '';
      continue;
    }
    if ($word === '--') {
      continue;
    }
    if (str_starts_with($word, '-') || $word === '!' || $word === '(' || $word === ',') {
      break;
    }
    $searchPaths[] = $word;
  }
  if ($searchPaths === []) {
    $searchPaths = ['.'];
  }

  // The expression: name filters before the first action, or a shape this
  // cannot model.
  $filters = [];
  $modelled = TRUE;
  $zeroArity = '/^-(a|and|depth|d|daystart|empty|executable|false|follow|mount|noleaf'
    . '|nogroup|nouser|readable|true|writable|xdev|print|print0|ls|quit|prune'
    . '|ignore_readdir_race|noignore_readdir_race|nowarn|warn|H|L|P)$/';
  $oneArity = '/^-(amin|anewer|atime|cmin|cnewer|ctime|fstype|gid|group|inum|links'
    . '|maxdepth|mindepth|mmin|mtime|newer|perm|printf|regextype|samefile|size'
    . '|type|uid|used|user|xtype|context|Bmin|Bnewer|Btime|flags|lname|ilname'
    . '|newer[aBcmt][aBcmt])$/';
  for (; $index < $count; $index++) {
    $word = $words[$index];
    if (in_array($word, ['-delete', '-exec', '-execdir', '-ok', '-okdir', '-fprint', '-fprint0', '-fprintf', '-fls'], TRUE)) {
      break;
    }
    if (preg_match('/^-(i?name|i?path|i?wholename|i?regex)$/', $word) === 1) {
      $filters[] = [$word, $words[++$index] ?? ''];
      continue;
    }
    if (preg_match($zeroArity, $word) === 1) {
      continue;
    }
    if (preg_match($oneArity, $word) === 1) {
      $index++;
      continue;
    }
    $modelled = FALSE;
    break;
  }

  $protected = enforcement_protected_files($root, $stateDir);
  if ($protected === []) {
    return [];
  }
  $rootReal = realpath($root);
  $rootReal = $rootReal === FALSE ? rtrim($root, '/') : $rootReal;

  $reached = [];
  foreach ($searchPaths as $where) {
    if ($where === '') {
      continue;
    }
    $real = realpath(str_starts_with($where, '/') ? $where : $cwd . '/' . $where);
    if ($real === FALSE) {
      continue;
    }
    if ($real === $rootReal) {
      $under = '';
    }
    elseif (str_starts_with($real, $rootReal . '/')) {
      $under = substr($real, strlen($rootReal) + 1);
    }
    else {
      continue;
    }
    foreach ($protected as $relative) {
      if ($under !== '' && $relative !== $under && !str_starts_with($relative, $under . '/')) {
        continue;
      }
      // The path as find prints it: the search path as typed, then the rest.
      $printed = $relative === $under
        ? $where
        : rtrim($where, '/') . '/' . ($under === '' ? $relative : substr($relative, strlen($under) + 1));
      if ($modelled && !find_filters_match($filters, $printed)) {
        continue;
      }
      $reached[] = $relative;
    }
  }

  return array_values(array_unique($reached));
}

/**
 * Whether every one of find's name filters matches a printed path.
 *
 * `-name` against the basename, `-path`/`-wholename` against the whole path,
 * both with `fnmatch()` and no FNM_PATHNAME so that `*` crosses `/` exactly
 * as find's does; `-regex` anchored to the whole path. The `-i` forms fold
 * case. An expression this guard cannot compile is one it cannot judge, and
 * counts as a match.
 *
 * @param list<array{0: string, 1: string}> $filters
 *   Flag and pattern pairs.
 * @param string $printed
 *   The path in find's own form.
 *
 * @return bool
 *   TRUE when the path passes every filter.
 */
function find_filters_match(array $filters, string $printed): bool {
  foreach ($filters as [$flag, $pattern]) {
    $insensitive = str_starts_with($flag, '-i');
    if (str_ends_with($flag, 'regex')) {
      $delimited = '#^(?:' . str_replace('#', '\#', $pattern) . ')$#' . ($insensitive ? 'i' : '');
      $result = @preg_match($delimited, $printed);
      if ($result === FALSE) {
        continue;
      }
      if ($result !== 1) {
        return FALSE;
      }
      continue;
    }
    $subject = str_ends_with($flag, 'name') && !str_ends_with($flag, 'wholename')
      ? basename($printed)
      : $printed;
    if (!guard_fnmatch($pattern, $subject, $insensitive)) {
      return FALSE;
    }
  }

  return TRUE;
}

/**
 * Shell-glob match, on every platform this guard might run on.
 *
 * `fnmatch()` IS NOT ALWAYS THERE — which is why Drupal's own standard
 * discourages it, and why that warning mattered here more than it does in
 * ordinary code. This file is an autoloader-free hook whose contract is
 * "exit 2 refuses, 0 allows, ANYTHING ELSE is a crash the host reads as
 * allow". A call to a function the build does not define is a fatal Error, so
 * on such a platform every `find -name` reach check would have failed OPEN —
 * the one direction an enforcement must never fail in.
 *
 * The fallback translates the glob itself: `*` and `?` become their regex
 * equivalents and cross `/` (no FNM_PATHNAME, matching the call site), a
 * bracket expression becomes a character class, `\` escapes the next
 * character as fnmatch's default does, and everything else is quoted.
 *
 * @param string $pattern
 *   The shell glob.
 * @param string $subject
 *   The string to match.
 * @param bool $insensitive
 *   Whether to fold case (find's `-iname` and friends).
 *
 * @return bool
 *   TRUE when the glob matches.
 */
function guard_fnmatch(string $pattern, string $subject, bool $insensitive): bool {
  if (function_exists('fnmatch')) {
    return fnmatch($pattern, $subject, $insensitive ? FNM_CASEFOLD : 0);
  }
  $regex = '';
  $length = strlen($pattern);
  for ($index = 0; $index < $length; $index++) {
    $char = $pattern[$index];
    if ($char === '\\' && $index + 1 < $length) {
      $regex .= preg_quote($pattern[++$index], '#');
      continue;
    }
    if ($char === '*') {
      $regex .= '.*';
      continue;
    }
    if ($char === '?') {
      $regex .= '.';
      continue;
    }
    if ($char === '[') {
      $close = strpos($pattern, ']', $index + 1);
      // AN UNTERMINATED BRACKET MATCHES NOTHING — fnmatch's grammar, not an
      // edge case worth guessing at. Quoting the `[` as a literal instead
      // made `fnmatch('x[', 'x[')` answer TRUE here and FALSE there, which a
      // differential run over 756 pattern/subject pairs caught. Two
      // implementations of one rule that disagree is the defect this whole
      // codebase keeps paying for; the fallback follows fnmatch or it is not
      // a fallback.
      if ($close === FALSE) {
        return FALSE;
      }
      $class = substr($pattern, $index + 1, $close - $index - 1);
      // `!` is the shell's negation; `^` is the regex's.
      if (str_starts_with($class, '!')) {
        $class = '^' . substr($class, 1);
      }
      $regex .= '[' . str_replace('#', '\#', $class) . ']';
      $index = $close;
      continue;
    }
    $regex .= preg_quote($char, '#');
  }
  return @preg_match('#^' . $regex . '$#' . ($insensitive ? 'i' : ''), $subject) === 1;
}

/**
 * Whether a directory is a real repository boundary.
 *
 * A `.git` DIRECTORY always is. A `.git` FILE is one only when it points at a
 * git directory that exists — which is what git itself requires of a worktree
 * or a submodule, and what a planted file does not have.
 *
 * @param string $directory
 *   The directory being tested.
 *
 * @return bool
 *   TRUE when the walk should stop here.
 */
function git_boundary(string $directory): bool {
  $dot = rtrim($directory, '/') . '/.git';
  // NOT A SYMLINK. `ln -s /tmp web/modules/custom/.git` made `is_dir` true and
  // moved the project root; git does not accept a symlinked `.git` as a
  // repository either, so refusing it costs nothing real.
  if (is_link($dot)) {
    return FALSE;
  }
  if (is_dir($dot)) {
    return git_directory($dot);
  }
  if (!is_file($dot)) {
    return FALSE;
  }
  $head = (string) @file_get_contents($dot, FALSE, NULL, 0, 4096);
  if (preg_match('/^gitdir:\s*(\S.*?)\s*$/m', $head, $match) !== 1) {
    return FALSE;
  }
  $target = $match[1];
  $target = str_starts_with($target, '/') ? $target : rtrim($directory, '/') . '/' . $target;

  return git_directory($target);
}

/**
 * Whether a directory is actually a git directory.
 *
 * `is_dir` alone accepted `gitdir: /tmp` — any path that happens to exist —
 * so the round that required the target to exist was satisfied by naming
 * `/tmp`. A git directory holds `HEAD` and an object store; checking for those
 * two costs two stats and is what git itself looks for.
 *
 * @param string $directory
 *   The candidate.
 *
 * @return bool
 *   TRUE when it looks like a git directory.
 */
function git_directory(string $directory): bool {
  $path = rtrim($directory, '/');

  return is_file($path . '/HEAD')
    && (is_dir($path . '/objects') || is_dir($path . '/refs') || is_file($path . '/config'));
}

/**
 * The refusal for a wildcard aimed at a directory.
 *
 * A glob names no file, so `enforcement_refusal()` has nothing to judge: `rm
 * .claude/hooks/*` reached the protected-path check as the literal string `*`
 * and passed it, and the shell then deleted the guard. This asks the only
 * question that can be asked before expansion — does this directory hold, or
 * sit inside, something the pipeline rests on?
 *
 * Both directions matter. `rm .claude/hooks/*` aims INSIDE a protected
 * directory; `rm -r droost/*` aims at one that CONTAINS two of them. Either
 * way the expansion reaches enforcement, so either way this refuses and asks
 * for the name instead.
 *
 * @param string $directory
 *   The absolute directory the wildcard sits in.
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The resolved state directory.
 *
 * @return string
 *   A refusal message, or '' when nothing protected is in reach.
 */
function wildcard_directory_refusal(string $directory, string $root, string $stateDir): string {
  $rootPath = normalised_path($root);
  $path = normalised_path($directory);
  $relative = str_starts_with($path, $rootPath)
    ? trim(substr($path, strlen($rootPath)), '/')
    : $path;
  $landing = resolved_relative($directory, $root);
  if ($landing !== '') {
    $landing = trim($landing, '/');
  }
  // OUTSIDE THE PROJECT, NOTHING IS IN REACH but a store configured there.
  // A directory outside the project resolves to no project-relative path,
  // and that empty path was read as the project root: `rm -f /tmp/x*.csv`
  // (and the same through `ddev exec "…"`, the container's /tmp) was refused
  // as expanding across the hook that is this enforcement (a live run's).
  // A directory ABOVE the project still reaches it (`rm -rf /*`), real paths
  // compared, since /tmp may be a link to the directory the project is in.
  $realDirectory = realpath($directory);
  $realRoot = realpath($root);
  $above = static fn (string $dir, string $inner): bool => str_starts_with(rtrim($inner, '/') . '/', rtrim($dir, '/') . '/');
  $ancestor = $above($path, $rootPath)
    || ($realDirectory !== FALSE && $realRoot !== FALSE && $above($realDirectory, $realRoot));
  if ($landing === '' && !$ancestor && !str_starts_with($path . '/', $rootPath . '/')) {
    $store = normalised_path(dirname(guard_evidence_path($root, $stateDir)));
    return str_starts_with($store . '/', rtrim($path, '/') . '/')
      ? sprintf(
        'This shell command expands a wildcard across `%s`, which holds the run\'s evidence store. '
        . 'The shell expands it; this guard sees a `*` and never the names it becomes. Name the file you mean.',
        $directory,
      )
      : '';
  }

  // Protected as a TREE: everything under these is enforcement, so a wildcard
  // that reaches them from ABOVE is refused too. `rm -r droost/*` takes the run
  // record and the baseline without naming either.
  $trees = [
    '.claude/hooks' => 'the hook that IS this enforcement',
    'droost/droost-workflow' => 'the run\'s own record, its evidence store and the bypass grant',
    '.droost-workflow' => 'the run\'s own record, its evidence store and the bypass grant',
    'droost/baseline' => 'the operator\'s adoption baseline',
  ];
  $stateRelative = trim($stateDir, '/');
  if ($stateRelative !== '' && !isset($trees[$stateRelative])) {
    $trees[$stateRelative] = 'the run\'s own record and its evidence store';
  }
  // Protected as FILES ONLY. `vendor/bin/phpcs` is a verdict; `vendor/` is an
  // ordinary tree that `composer install` rewrites, and `rm -rf node_modules`
  // before `npm ci` is a thing people do every day. So a wildcard INSIDE these
  // is refused and one above them is not — which is the same rule the
  // single-file check already applies, said once more for the glob.
  $files = [
    '.claude' => 'the hook and the settings that wire this enforcement in',
    '.codex' => 'the hooks file that wires this enforcement into Codex',
    'vendor/bin' => 'the gate executables whose exit codes are the verdicts',
    'node_modules/.bin' => 'the gate executables whose exit codes are the verdicts',
  ];

  foreach ([$relative, $landing] as $candidate) {
    if ($candidate === '.') {
      $candidate = '';
    }
    foreach ($trees + $files as $dir => $what) {
      if ($candidate !== '' && ($candidate === $dir || str_starts_with($candidate, $dir . '/'))) {
        return sprintf(
          'This shell command expands a wildcard inside `%s`, which holds %s. '
          . 'The shell expands it; this guard sees a `*` and never the names it '
          . 'becomes, so it cannot tell a tidy-up from the one move that removes '
          . 'the enforcement. Name the file you mean.',
          $dir,
          $what,
        );
      }
    }
    foreach ($trees as $dir => $what) {
      if (str_starts_with($dir . '/', $candidate === '' ? '' : $candidate . '/')) {
        return sprintf(
          'This shell command expands a wildcard across `%s`, which holds %s. '
          . 'The shell expands it; this guard sees a `*` and never the names it '
          . 'becomes, so it cannot tell a tidy-up from the one move that removes '
          . 'the enforcement. Name what you mean, or work below the directory '
          . 'that holds the enforcement.',
          $candidate === '' ? 'the project root' : $candidate,
          $what,
        );
      }
    }
  }

  return '';
}

/**
 * Refuses any agent edit under droost/baseline/, run or no run.
 *
 * The adoption baseline says which findings are inherited and which are new
 * for every later run. It is measured and written by the operator's command
 * from a terminal — never typed, never edited by hand, and never by an
 * agent, whose edit there is the one move that makes its own finding
 * disappear. A run in flight would also fail every consulting gate the
 * moment the directory's hash moved; refusing here says why first.
 *
 * @param string $stdin
 *   The hook payload, read once by the caller.
 */
function baseline_dir_guard(string $stdin, string $root, string $stateDir): void {
  $payload = json_decode($stdin, TRUE);
  $payload = is_array($payload) ? $payload : [];
  $input = is_array($payload['tool_input'] ?? NULL) ? $payload['tool_input'] : [];
  $file = $input['file_path'] ?? ($input['notebook_path'] ?? '');
  $file = is_string($file) ? $file : '';
  if ($file === '') {
    return;
  }
  // The enforcement itself comes first: a guard an agent can rewrite is not a
  // guard, and neither is a settings file it can blank.
  $refusal = enforcement_refusal($file, $root, $stateDir);
  if ($refusal !== '') {
    guard_refuse('protected-path:editor', sprintf('%s (Refused: %s)', $refusal, $file));
  }
  // The lever that opens settings.php, written into the lever file. The
  // call's own text is asked: a Write's content, an Edit's strings, and for
  // a Codex patch the note its translator left (`droost_patch_names`).
  $leverRefusal = site_settings_lever_refusal($file, $root, (string) json_encode($input, JSON_INVALID_UTF8_SUBSTITUTE));
  if ($leverRefusal !== '') {
    guard_refuse('site-settings-lever:editor', sprintf('%s (Refused: %s)', $leverRefusal, $file));
  }
  // A NEW FILE IN THE STATE DIRECTORY, FROM THE EDITOR (F-345). The shell may
  // make one there, to hand a script to the container in one command (copy,
  // run, remove: see enforcement_refusal_for()). The editor cannot: a file it
  // makes is already there when the next command runs it, every file already
  // there is protected, and it is left for the operator to remove. The spec is
  // the one file here that is the agent's.
  $relativeFile = ltrim(substr(normalised_path($file), strlen(normalised_path($root))), '/');
  if (str_starts_with(normalised_path($file), normalised_path($root))
    && preg_match('#^(droost/droost-workflow|\.droost-workflow)/(.+)$#', $relativeFile, $inState) === 1
    && preg_match('#^(tmp-)?spec(-[A-Za-z0-9._-]+)?\.md$#', $inState[2]) !== 1
    && !is_file($root . '/' . $relativeFile)) {
    guard_refuse('protected-path:editor', sprintf(
      'That would be a new file in droost\'s state directory, made with the editor, which the shell could then neither run nor remove: '
      . 'the guard protects every file already there. Keep scratch files outside the project (your scratchpad), and hand one to the DDEV container '
      . 'by piping it in: `ddev exec sh -c \'cat > /tmp/<name>\' < <file>`. The spec is the one file here that is yours. (Refused: %s)',
      $file,
    ));
  }
  // The evidence store belongs here for the same reason the baseline does: it
  // is the run's own record, and a record the subject can edit is not evidence.
  // EvidenceStore's docblock says "rows droost wrote and the agent cannot", and
  // EvaluationReport tells its reader run.json is untrustworthy BECAUSE the
  // agent can write it and the store is different. Both were false as shipped:
  // in plan the store was allowed by the state-dir exemption, and in every
  // other phase pre-tool-use returned before any file check ran.
  $normalised = normalised_path($file);
  // By NAME, wherever it is: a project may keep the store elsewhere
  // (droost.yml's storage.evidence, which must keep this name, so a Cockpit
  // can hold it), and the wall goes where the store goes.
  $isStore = preg_match('#(^|/)evidence\.sqlite(-wal|-shm|-journal)?$#', $normalised) === 1;
  if (preg_match('#(^|/)droost/baseline(/|$)#', $normalised) !== 1 && !$isStore) {
    return;
  }
  if ($isStore) {
    guard_refuse('protected-path:evidence-store', sprintf(
      'The evidence store is the run\'s own record of what droost measured — '
      . 'gate verdicts, which citations resolved, which tools were called. It is '
      . 'written by droost and never by hand, and a record its subject can edit '
      . 'proves nothing about its subject. If a verdict in it is wrong, fix the '
      . 'thing it measured and let the gate run again; if the store itself is '
      . 'broken, the OPERATOR clears it with: droost workflow:reset --force '
      . '(Refused: %s)',
      $file,
    ));
  }
  guard_refuse('protected-path:baseline', sprintf(
    'droost/baseline/ is the OPERATOR\'s adoption record — it is written by '
    . '`droost workflow:baseline` from their terminal and never edited by '
    . 'hand or by an agent. If debt was paid, ask the operator to run `droost '
    . 'workflow:baseline --refresh`; if '
    . 'new debt must be accepted, `--refresh --grow --reason="…"`. '
    . '(Refused: %s)',
    $file,
  ));
}

/**
 * Whether the project's custom_code lever names a file's directory (F-154).
 *
 * Read with a regex, as require_run is, because the hook cannot boot the
 * config loader. An entry the loader would refuse (absolute, or climbing out
 * of the project) is not honoured here either.
 *
 * @param string $root
 *   The project root.
 * @param string $file
 *   The file an edit targets, absolute or relative to the root.
 * @param string $levers
 *   The lever file's contents, or '' when there is none.
 *
 * @return bool
 *   TRUE when the file lies under a directory custom_code names.
 */
function require_run_names_path(string $root, string $file, string $levers): bool {
  if (preg_match('/^custom_code:\s*["\']?([^"\'\n#]*)["\']?/m', $levers, $m) !== 1) {
    return FALSE;
  }
  $target = normalised_path(str_starts_with($file, '/') ? $file : rtrim($root, '/') . '/' . $file);
  foreach (explode(',', $m[1]) as $entry) {
    $dir = trim(str_replace('\\', '/', trim($entry)), '/');
    $dir = (string) preg_replace('#^(\./)+#', '', $dir);
    // What the config loader refuses, the wall does not honour either.
    if ($dir === '' || $dir === '.' || preg_match('#(^|/)\.\.(/|$)#', $dir) === 1 || str_starts_with(trim($entry), '/')) {
      continue;
    }
    if (str_starts_with($target, normalised_path(rtrim($root, '/') . '/' . $dir) . '/')) {
      return TRUE;
    }
  }

  return FALSE;
}

/**
 * The lever file in force, absolute, or '' when the project has none.
 *
 * `droost/droost.yml`, or the root `droost.workflow.yml` a project keeps for
 * one release. Mirrors ConfigLocator::found(), which `PackGuardParityTest`
 * holds this copy to.
 *
 * @param string $root
 *   The project root.
 *
 * @return string
 *   The absolute path, or ''.
 */
function guard_lever_file(string $root): string {
  foreach (['droost/droost.yml', 'droost.workflow.yml'] as $relative) {
    if (is_file(rtrim($root, '/') . '/' . $relative)) {
      return rtrim($root, '/') . '/' . $relative;
    }
  }

  return '';
}

/**
 * The require_run lever and the lever file's text: [hard|soft|off, text].
 *
 * Absent or unreadable is hard, because building is exactly where the
 * pipeline must engage.
 *
 * @param string $root
 *   The project root.
 *
 * @return array{0: string, 1: string}
 *   The level and the lever file's contents ('' when there is none).
 */
function require_run_level(string $root): array {
  $level = 'hard';
  $lever = guard_lever_file($root);
  $levers = $lever !== '' ? (string) file_get_contents($lever) : '';
  // Optional quotes: the lever parser reads "off" and off as the same value,
  // so the regex must too — or the hook enforces hard while status says off.
  if (preg_match('/^require_run:\s*["\']?(hard|soft|off)\b["\']?/m', $levers, $m) === 1) {
    $level = $m[1];
  }
  return [$level, $levers];
}

/**
 * Whether a path is custom code, the territory require_run walls.
 *
 * @param string $root
 *   The project root.
 * @param string $file
 *   The path, absolute or relative to the root.
 * @param string $levers
 *   The lever file's contents.
 *
 * @return bool
 *   TRUE when an edit there is build work.
 */
function require_run_covers(string $root, string $file, string $levers): bool {
  $path = strtolower(str_replace('\\', '/', $file));
  $path = (string) preg_replace(['#/(?:\./)+#', '#//+#'], '/', $path);
  // PROFILES TOO. The gate executor has always analysed `profiles/custom`
  // as the project's own code (DRUPAL_OWN_TREES), and this wall did not
  // cover it — so an install profile, which is PHP that builds the whole
  // site, could be written with no run at all while the module beside it
  // could not. Three lists said "custom code" and one of them meant
  // something narrower.
  // AND WHAT THE PROJECT NAMES (F-154). Druplit's modules live at the
  // repository root, linked into the site by Composer, under no
  // `modules/custom/` segment, so an edit to them with no run was never
  // walled. `custom_code: "modules,recipes"` names those directories,
  // relative to the project, as the config loader reads them.
  return preg_match('#(^|/)(modules|themes|profiles)/custom/#', $path) === 1
    || require_run_names_path($root, $file, $levers);
}

/**
 * Refuses (hard) or nudges once (soft) build work with no active run.
 *
 * The edit wall's and the shell's alike: the operator's bypass stands it
 * down, and an ended run names the way out.
 *
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The resolved state directory.
 * @param string $file
 *   What the edit or command writes.
 * @param string $level
 *   The level: hard or soft.
 */
function require_run_wall(string $root, string $stateDir, string $file, string $level): void {
  // An operator-granted bypass stands the wall down; its visibility lives in
  // drush droost:workflow:status, so the hook allows silently rather than
  // narrating every edit. Only the operator's command writes reason and
  // granted_at — a hand-rolled or corrupt marker is not a grant.
  // Resolve the state dir the same way the engine does — the visible
  // THE RESOLVED state directory, handed in. This recomputed it by which
  // directory EXISTS — the rule the guard's own resolution stopped using, and
  // which fix #4 updated in one place and not this one. So on a legacy project
  // a single `mkdir -p droost/droost-workflow` pointed this at an empty
  // directory and the operator's recorded grant in `.droost-workflow/` stopped
  // being honoured: the wall turned back ON over a decision a human had made
  // and the record still held. Refusing work somebody authorised is the
  // failure that gets a guard switched off.
  $bypass = $root . '/' . $stateDir . '/bypass.json';
  $grant = is_file($bypass)
    ? json_decode((string) file_get_contents($bypass), TRUE)
    : NULL;
  if (is_array($grant)
    && is_string($grant['reason'] ?? NULL) && $grant['reason'] !== ''
    && is_string($grant['granted_at'] ?? NULL) && $grant['granted_at'] !== '') {
    return;
  }
  // A RUN THAT ENDED IS NOT THE SAME AS NO RUN, and this said the same thing
  // about both. On a run whose phase exhausted its budget, the two options it
  // names are both dead ends: `/droost:workflow:start` refuses to clobber an
  // existing run.json, and the bypass is the operator's. What actually works
  // is `reset --force`, which the agent IS allowed to run and which this
  // message never mentioned — so an agent following the instructions had
  // nowhere to go, and one ignoring them did.
  $ended = is_file($root . '/' . $stateDir . '/run.json');
  // THE OPERATOR'S COMMAND ON THE SURFACE THAT EXISTS (F-171). This once
  // named drush alone, which a project with no drupal/droost does not have.
  // There is one command now, `droost`, and the AGENTS block says where it is.
  $bypass = 'droost workflow:bypass "<reason>"';
  $message = $ended
    ? sprintf(
      'droost workflow: "%s" is custom code, and this run has ENDED — its '
      . 'record is still here but no phase is open, so there is nothing to '
      . 'build inside. Starting a run will not help while that record stands: '
      . 'clear it first with `droost workflow:reset --force` (it archives the '
      . 'record under history/ rather than discarding it), then start the next '
      . 'run and write its spec. If instead this edit genuinely belongs outside '
      . 'the pipeline, that is the OPERATOR\'s call: show them '
      . '`%s` and let them run it.',
      $file,
      $bypass,
    )
    : sprintf(
      'droost workflow: "%s" is custom code and there is no active run. Building '
      . 'is governed by the pipeline. Do ONE of: (1) start a run with '
      . '/droost:workflow:start — write the spec, then build inside the run; or '
      . '(2) if this is a deliberate one-off, ask the OPERATOR to grant a bypass '
      . 'with: %s. Do NOT retry this edit or '
      . 'grant the bypass yourself — surface the choice to the operator.',
      $file,
      $bypass,
    );
  if ($level === 'hard') {
    // The one an evaluator most wants a number for: it is the moment the
    // pipeline actually stopped ungoverned work.
    guard_refuse('require-run', $message);
  }
  // soft: nudge once, then allow.
  //
  // THE MARKER GOES WHERE THE RUN'S RECORD GOES. This spelled
  // `.droost-workflow` — the LEGACY hidden directory — and created it, on a
  // project that may never have had one. That is not a stray dotfile: the
  // whole layout follows it. `RunStateStore::resolve()` and this file's own
  // walk both answer "legacy when it exists and the visible one does not", so
  // after a single nudge a project that had begun no run was permanently on
  // the hidden layout. Driven end to end on a fresh repo: the same repo, same
  // config, nudged and un-nudged, answers
  //
  //   no spec found under .droost-workflow       (nudged)
  //   no spec found under droost/droost-workflow (not nudged)
  //
  // and the record, the evidence store and the bypass grant follow the spec.
  // A warning that relocates the thing it is warning about is worse than no
  // warning, and D57 moved this directory into sight on purpose.
  //
  // $stateDir is what the resolver already decided, so guard and engine cannot
  // disagree and nothing is created anywhere the engine would not have.
  $GLOBALS['workflow_guard_verdict'] = 'nudge';
  $GLOBALS['workflow_guard_rule'] = 'require-run:soft';
  $marker = $root . '/' . $stateDir . '/.guard-warned-require-run';
  if (!is_file($marker)) {
    @mkdir($root . '/' . $stateDir, 0777, TRUE);
    @touch($marker);
    echo json_encode(['systemMessage' => $message . ' (require_run is soft: allowing this edit.)']);
  }
}

/**
 * Refuses ungoverned custom-code edits when no run is ACTIVE (require_run).
 *
 * The one gap "no run, no opinion" leaves open: an agent quietly building
 * outside the pipeline. This closes it, and ONLY it — pre-tool-use, and only
 * writes into custom-code territory (modules/custom, themes/custom,
 * profiles/custom, and the directories a project names with `custom_code`).
 * Docs, config outside those trees, non-Drupal files and the spec never trip
 * it, so the wall rarely fires on non-build work.
 *
 * "No active run" includes an ENDED one: a completed or failed run.json is
 * history, not law, and an unreadable one is not a run at all — all of those
 * paths land here, so finishing ticket A never leaves ticket B ungoverned and
 * corrupting run.json is not a self-disarm.
 *
 * The level lives in droost/droost.yml (require_run: hard|soft|off), read
 * here with a dependency-free regex because the hook cannot boot Drupal;
 * absent or unreadable defaults to hard, because building is exactly where the
 * pipeline must engage. hard blocks (exit 2) and names the two ways forward —
 * start a run, or take an OPERATOR-granted bypass; soft nudges once; off is
 * silent. The bypass is the operator's to grant (drush droost:workflow:bypass),
 * never the agent's — that is what keeps "chose not to use it" from returning.
 *
 * @param string $root
 *   The project root (cwd).
 * @param string $mode
 *   The hook mode; only 'pre-tool-use' acts.
 * @param string $stdin
 *   The hook payload, read once by the caller.
 * @param string $stateDir
 *   The resolved state directory.
 */
function require_run_guard(string $root, string $mode, string $stdin, string $stateDir): void {
  if ($mode !== 'pre-tool-use') {
    return;
  }
  [$level, $levers] = require_run_level($root);
  if ($level === 'off') {
    return;
  }
  $payload = json_decode($stdin, TRUE);
  $payload = is_array($payload) ? $payload : [];
  $input = is_array(($payload['tool_input'] ?? NULL)) ? $payload['tool_input'] : [];
  $file = $input['file_path'] ?? ($input['notebook_path'] ?? '');
  $file = is_string($file) ? $file : '';
  if ($file === '') {
    return;
  }
  // The narrow boundary: only custom-code territory is "build work".
  // Normalized first — separators, ./ and // collapsed, case folded (APFS
  // resolves Modules/Custom to the same directory) — so a cosmetic spelling
  // of the same path cannot slip past the wall.
  if (!require_run_covers($root, $file, $levers)) {
    return;
  }
  require_run_wall($root, $stateDir, $file, $level);
}

/**
 * The checks that stop this phase ending, read from the evidence store.
 *
 * Bare PDO, no autoloader — this file has none and must never acquire one. It
 * is copied into a project's .claude/hooks and runs as a standalone script on
 * whatever PHP the editor invokes.
 *
 * Fails OPEN in every direction: no extension, no database, an older schema, a
 * locked file, a query that throws. A hook that hardened because its record was
 * missing would turn a storage problem into an agent that cannot end a turn,
 * and what it falls back to is the message this has always printed.
 *
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The resolved run-state directory, project-relative.
 * @param mixed $runId
 *   The run id, as run.json carries it.
 * @param string $phase
 *   The phase now open.
 *
 * @return array<int, array<string, string>>
 *   One row per unresolved check: name, fault, summary, remedy.
 */
function unresolved_checks(string $root, string $stateDir, mixed $runId, string $phase): array {
  if (!is_string($runId) || $runId === '' || !extension_loaded('pdo_sqlite')) {
    return [];
  }
  $path = guard_evidence_path($root, $stateDir);
  if (!is_file($path)) {
    return [];
  }
  try {
    // Read-only by DSN: no row this hook touches can change. It is not quite
    // "writes nothing" — opening a WAL store creates its -shm and -wal
    // sidecars, which is SQLite's business and not a row — so the claim is the
    // narrower and true one.
    $pdo = new PDO('sqlite:file:' . rawurlencode($path) . '?mode=ro', NULL, NULL, [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      // Lock contention only. `PDO::ATTR_TIMEOUT` maps to
      // `sqlite3_busy_timeout`, which caps waiting for a LOCK and not
      // execution — which is not what the comment here used to claim.
      PDO::ATTR_TIMEOUT => 2,
    ]);
    // A VIEW IS NOT A RECORD. The real defect the old comment described: a
    // reviewer replaced `check_result` with a view over an unbounded recursive
    // CTE, and this hook never returned — sixty seconds, still running, killed.
    // `LIMIT 100` cannot save it, because the MAX(attempt) subquery has to
    // drain the view first. An agent whose stop hook never returns cannot end
    // its turn at all, which is worse than any wrong answer.
    //
    // THERE IS NO WALL-CLOCK CAP AVAILABLE HERE, and it is worth saying why
    // rather than shipping one that looks like a cap and is not. PHP delivers
    // signals between opcodes; a blocked `PDOStatement::execute()` is inside
    // SQLite's own loop and never reaches one, so `pcntl_alarm` does not fire
    // (measured — the hang survived it unchanged). SQLite's own interrupt is
    // `sqlite3_progress_handler`, which PDO does not expose.
    //
    // So the defence is structural instead of temporal, and it is exact for
    // the way in: droost writes `check_result` as a TABLE and nothing else,
    // so a `check_result` that is not one is a store somebody has rebuilt.
    // Fail open, as this whole function does — the wall itself does not
    // depend on this read.
    $shape = $pdo->prepare(
      'SELECT type FROM sqlite_master WHERE name = ? LIMIT 1'
    );
    $shape->execute(['check_result']);
    $kind = $shape->fetchColumn();
    if ($kind !== 'table') {
      return [];
    }
    // BOUNDED AT THE READ, not only at the write.
    //
    // Every writer in this package caps what it puts in a summary, and one of
    // them forgot: a 20,000-file diff produced a 1,080,341-byte
    // `declared_files` row, and this hook wrote every byte of it to stderr on
    // every stop attempt until the block cleared — the message that exists to
    // tell an agent what to do, as a megabyte of file paths.
    //
    // That writer is fixed. This cap is here anyway, because a hook that
    // cannot crash is the whole contract of this file: it runs on whatever
    // PHP an editor invokes, against a store that a contributed gate, an older
    // release or a future one may have written, and `substr()` in SQLite means
    // the bytes never enter the process at all. Exit 2 blocks, 0 allows, and
    // ANYTHING ELSE — including a memory exhaustion — reads to the host as
    // permission.
    $statement = $pdo->prepare(
      'SELECT c.name, c.fault,
              substr(c.summary, 1, 2000) AS summary,
              substr(c.remedy, 1, 2000) AS remedy
         FROM check_result c
         JOIN (SELECT kind, name, MAX(attempt) AS attempt
                 FROM check_result WHERE run_id = ? AND phase = ?
                GROUP BY kind, name) latest
           ON c.kind = latest.kind AND c.name = latest.name AND c.attempt = latest.attempt
        WHERE c.run_id = ? AND c.phase = ? AND c.state IN (\'blocked\', \'pending\')
        ORDER BY c.name
        LIMIT 100'
    );
    $statement->execute([$runId, $phase, $runId, $phase]);
    $rows = $statement->fetchAll();
  }
  catch (Throwable $e) {
    return [];
  }
  if (!is_array($rows)) {
    return [];
  }

  return array_map(static fn (array $row): array => [
    'name' => (string) ($row['name'] ?? ''),
    'fault' => (string) ($row['fault'] ?? 'none'),
    'summary' => (string) ($row['summary'] ?? ''),
    'remedy' => (string) ($row['remedy'] ?? ''),
  ], $rows);
}

/**
 * What a tool call touched, in a few words, for the diary.
 *
 * A file the editor writes, by its path in the project (one outside it is
 * named only as that); a shell command by its program and at most two words
 * after it, stopping at the first flag, quote, assignment or long word, so an
 * argument that holds a secret never reaches the diary; a skill or subagent
 * by its name. Anything else: NULL.
 *
 * @param string $tool
 *   The tool's name.
 * @param array<mixed> $input
 *   The call's input.
 * @param string $root
 *   The project root.
 *
 * @return string|null
 *   The subject.
 */
function guard_call_subject(string $tool, array $input, string $root): ?string {
  if (in_array($tool, ['Write', 'Edit', 'MultiEdit', 'NotebookEdit'], TRUE)) {
    $path = $input['file_path'] ?? $input['notebook_path'] ?? NULL;
    if (!is_string($path) || $path === '') {
      return NULL;
    }
    $prefix = rtrim($root, '/') . '/';
    if (str_starts_with($path, $prefix)) {
      return mb_substr(substr($path, strlen($prefix)), 0, 160);
    }
    return str_starts_with($path, '/') ? '(a file outside the project)' : mb_substr($path, 0, 160);
  }
  if ($tool === 'Bash' && is_string($input['command'] ?? NULL)) {
    $words = preg_split('/\s+/', trim(strtok($input['command'], "\n") ?: '')) ?: [];
    $kept = [];
    foreach ($words as $word) {
      if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*=/', $word) === 1 && $kept === []) {
        continue;
      }
      if (preg_match('#^[A-Za-z0-9_.:/@+-]{1,40}$#', $word) !== 1 || str_starts_with($word, '-')) {
        break;
      }
      $kept[] = $kept === [] ? basename($word) : $word;
      if (count($kept) === 3) {
        break;
      }
    }
    return $kept === [] ? NULL : implode(' ', $kept);
  }
  if ($tool === 'Skill' && is_string($input['skill'] ?? NULL)) {
    return mb_substr($input['skill'], 0, 80);
  }
  if (in_array($tool, ['Agent', 'Task'], TRUE)) {
    $what = $input['description'] ?? $input['subagent_type'] ?? NULL;
    return is_string($what) ? mb_substr($what, 0, 80) : NULL;
  }
  return NULL;
}

/**
 * The words of each note.
 *
 * A function, not a constant: a `const` at the foot of this file is not yet
 * defined when the code above it runs, where a function is.
 *
 * @return array<string, string>
 *   The notes, by kind.
 */
function guard_nudge_notes(): array {
  return [
    'ground' => 'droost: look before you spec. `droost code:wiki` (how this project is put together, and every contrib module and theme it installs) and `droost code:tree` (its modules, files, classes, hooks, services and routes) are the two looks plan cannot close without; `droost search:arch`, `droost code:symbol`, `droost code:graph` and `droost search:code` answer the narrower questions. droost reads files, so no site is needed. The spec\'s `## Grounding` cites what you found; plan does not close until its citations resolve and droost was asked. How you build is your choice.',
    'traverse' => 'droost: droost knows this codebase first-hand, core and contrib included. `droost code:symbol` says where a class or hook lives, `droost code:graph` what calls it and what it calls, `droost code:tree` how a module is laid out, `droost code:wiki` how this project is put together and what each installed module provides, and `droost search:code` finds this project\'s code by words. Reading files works too; asking is faster, and it is recorded.',
  ];
}

/**
 * Whether a path is code that is not the project's own: core, contrib, vendor.
 */
function guard_nudge_foreign(string $path): bool {
  return preg_match('#(^|/)(web/core|core|vendor|(web/)?(modules|themes|profiles)/contrib)(/|$)#', $path) === 1;
}

/**
 * Whether a finished call searched code that is not the project's own.
 *
 * Grep and Glob by their `path` (Glob's pattern too); a shell command when a
 * search program runs over a path in core, contrib or vendor, or after a `cd`
 * into one. A bare `core` is as likely a search term as a directory, so a
 * shell word counts when it is a path (it has a slash) or is `vendor`.
 *
 * @param string $tool
 *   The tool's name.
 * @param array<array-key, mixed> $input
 *   The tool's input.
 */
function guard_nudge_traverses(string $tool, array $input): bool {
  if ($tool === 'Grep' || $tool === 'Glob') {
    $path = is_string($input['path'] ?? NULL) ? $input['path'] : '';
    $pattern = is_string($input['pattern'] ?? NULL) ? $input['pattern'] : '';
    return guard_nudge_foreign($path) || ($tool === 'Glob' && guard_nudge_foreign($pattern));
  }
  if ($tool !== 'Bash') {
    return FALSE;
  }
  $command = is_string($input['command'] ?? NULL) ? $input['command'] : '';
  // A SEARCH, read segment by segment: a search program whose own words name
  // core, contrib or vendor, or that runs after a `cd` into one. P8 run 1's
  // first note fell on `ls vendor/bin | grep -i droost`, a listing piped into
  // grep: the path was `ls`'s, and nothing searched vendor's code.
  $inForeign = FALSE;
  foreach (preg_split('/\s*(?:&&|\|\||[;|\n])\s*/', $command) ?: [] as $segment) {
    $words = array_values(array_filter(
      array_map(static fn (string $w): string => (string) preg_replace('/^[\'"]|[\'"]$/', '', $w), preg_split('/\s+/', trim($segment)) ?: []),
      static fn (string $w): bool => $w !== '',
    ));
    if ($words === []) {
      continue;
    }
    if ($words[0] === 'cd') {
      $inForeign = isset($words[1]) && guard_nudge_foreign($words[1]);
      continue;
    }
    if (preg_match('#^(?:\S*/)?(grep|egrep|fgrep|rg|ag|ack|find|fd|tree)$#', $words[0]) !== 1) {
      continue;
    }
    if ($inForeign) {
      return TRUE;
    }
    foreach (array_slice($words, 1) as $word) {
      if ((str_contains($word, '/') || $word === 'vendor') && guard_nudge_foreign($word)) {
        return TRUE;
      }
    }
  }
  return FALSE;
}

/**
 * The note a finished tool call earns, or NULL for no row at all.
 *
 * A search of core, contrib or vendor is noted the first time in a phase and
 * every tenth after; every one is a row, so the count is the diary's. The
 * spec is noted until the plan has asked droost's knowledge, on its first
 * write and every fifth. How a file is built is never noted (owner,
 * 2026-10-15).
 *
 * @param string $directory
 *   The state directory.
 * @param string $tool
 *   The tool's name.
 * @param array<array-key, mixed> $input
 *   The tool's input.
 * @param array<array-key, mixed> $response
 *   The tool's response: a Write's says whether it created the file.
 *
 * @return array{verdict: string, rule: string, text: string|null}|null
 *   The row to write and the note to show, or NULL.
 */
function guard_nudge(string $directory, string $tool, array $input, array $response = []): ?array {
  if (!is_dir($directory)) {
    return NULL;
  }
  $run = NULL;
  $phase = NULL;
  $record = json_decode((string) @file_get_contents($directory . '/run.json'), TRUE);
  if (is_array($record)) {
    $run = is_string($record['run_id'] ?? NULL) ? $record['run_id'] : NULL;
    $phase = is_string($record['current_phase'] ?? NULL) ? $record['current_phase'] : NULL;
  }
  // This run's and phase's earlier rows, by rule.
  $count = static function (string $prefix) use ($directory, $run, $phase): int {
    $n = 0;
    foreach (@file($directory . '/guard-calls.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
      $row = json_decode($line, TRUE);
      if (is_array($row) && ($row['mode'] ?? NULL) === 'nudge'
        && ($row['run'] ?? NULL) === $run && ($row['phase'] ?? NULL) === $phase
        && is_string($row['rule'] ?? NULL) && str_starts_with($row['rule'], $prefix)) {
        $n++;
      }
    }
    return $n;
  };

  if (guard_nudge_traverses($tool, $input)) {
    $n = $count('traverse') + 1;
    return ($n === 1 || $n % 10 === 0)
      ? ['verdict' => 'note', 'rule' => 'traverse:noted', 'text' => guard_nudge_notes()['traverse']]
      : ['verdict' => 'allow', 'rule' => 'traverse', 'text' => NULL];
  }
  if (!in_array($tool, ['Write', 'Edit', 'MultiEdit'], TRUE)) {
    return NULL;
  }
  $path = is_string($input['file_path'] ?? NULL) ? $input['file_path'] : '';
  // The spec at every level: `tmp-spec-<slug>.md` at low and medium, and
  // `spec-<slug>.md` at high and above (S5-5).
  if (preg_match('#(^|/)(droost/droost-workflow|\.droost-workflow)/(tmp-)?spec(-[^/]+)?\.md$#', $path) === 1) {
    if (guard_nudge_grounded($directory, $run)) {
      return NULL;
    }
    $n = $count('spec') + 1;
    return ($n === 1 || $n % 5 === 0)
      ? ['verdict' => 'note', 'rule' => 'spec:noted', 'text' => guard_nudge_notes()['ground']]
      : ['verdict' => 'allow', 'rule' => 'spec', 'text' => NULL];
  }
  return NULL;
}

/**
 * Whether the tool-call ledger shows droost's knowledge asked for this run.
 *
 * With a run open, only its own rows count: a row made before it opened is
 * no run's (owner, 2026-10-20; F-331). With none open, any row does. The
 * list is the evidence report's KNOWLEDGE_TOOLS.
 */
function guard_nudge_grounded(string $directory, ?string $run): bool {
  $knowledge = [
    'code:wiki', 'code:tree', 'search:arch', 'code:symbol', 'code:graph',
    'code:docs', 'code:deprecations', 'search:code', 'brief',
  ];
  foreach (@file($directory . '/tool-calls.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    $row = json_decode($line, TRUE);
    if (is_array($row) && in_array($row['tool'] ?? NULL, $knowledge, TRUE) && ($row['outcome'] ?? NULL) === 'ok'
      && ($run === NULL || ($row['run'] ?? NULL) === $run)) {
      return TRUE;
    }
  }
  return FALSE;
}

/**
 * Where a refused invocation was found, when it is not in the command typed.
 *
 * A script the command runs or feeds is read here and its lines judged with
 * the command's own, so a refusal found in one quoted the outer command:
 * `ddev exec "cat > /tmp/r.sh" < r.sh` was refused as running a variable,
 * and the line holding none left its reader nothing to fix (F-334).
 *
 * @param list<string> $tokens
 *   The refused invocation.
 * @param string $command
 *   The command as typed.
 *
 * @return string
 *   '' when the invocation's program is in the command; otherwise ` — in
 *   <file>, which this command runs or feeds: \`<line>\``.
 */
function guard_found_in_script(array $tokens, string $command): string {
  $scripts = array_values(array_unique($GLOBALS['guard_scripts_read'] ?? []));
  $plain = array_map(static fn (string $t): string => ltrim($t, "\x01"), operator_commands_unwrapped($tokens));
  $head = trim($plain[0] ?? '', "\"'");
  if ($scripts === [] || $head === '' || str_contains($command, $head)) {
    return '';
  }
  return sprintf(
    ' — in %s, which this command runs or feeds: `%s`',
    implode(', ', $scripts),
    mb_substr(implode(' ', $plain), 0, 120),
  );
}

/**
 * The text of a subagent's result as the Agent tool hands it back.
 *
 * @param mixed $response
 *   The tool response: a string, or `content` as text blocks.
 *
 * @return string
 *   The text, or ''.
 */
function guard_response_text(mixed $response): string {
  if (is_string($response)) {
    return $response;
  }
  if (!is_array($response)) {
    return '';
  }
  $content = $response['content'] ?? $response;
  if (is_string($content)) {
    return $content;
  }
  $text = '';
  foreach (is_array($content) ? $content : [] as $block) {
    if (is_array($block) && is_string($block['text'] ?? NULL)) {
      $text .= $block['text'] . "\n";
    }
  }
  return $text;
}

/**
 * The digest of the last seeker ledger in a text, or NULL when there is none.
 *
 * Each finding row as ID:SEVERITY:status-word, sorted and joined, or `clean`
 * for the sentinel: SeekerLedger::digest() computes the same from the ledger
 * filed, so a ledger whose rows a seeker did not write does not match.
 *
 * @param string $text
 *   What the subagent returned.
 *
 * @return string|null
 *   The digest.
 */
function guard_ledger_digest(string $text): ?string {
  $at = strrpos($text, '## Seeker Inspection');
  if ($at !== FALSE) {
    $text = substr($text, $at + strlen('## Seeker Inspection'));
    $next = preg_match('/^## (?!#)/m', $text, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : NULL;
    if ($next !== NULL) {
      $text = substr($text, 0, (int) $next);
    }
  }
  $rows = [];
  $sentinel = FALSE;
  foreach (preg_split('/\R/', $text) ?: [] as $line) {
    $line = trim($line);
    if ($line === '(no findings)') {
      $sentinel = TRUE;
      continue;
    }
    if (preg_match('/^\|\s*([^|]+?)\s*\|\s*(CRITICAL|HIGH|MEDIUM|LOW)\s*\|.*\|\s*([^|]*?)\s*\|\s*$/i', $line, $match) === 1) {
      $status = strtolower((string) preg_replace('/[:\s].*$/s', '', $match[3]));
      $rows[] = $match[1] . ':' . strtoupper($match[2]) . ':' . $status;
    }
  }
  if ($rows === []) {
    return $sentinel ? 'clean' : NULL;
  }
  sort($rows);
  return implode(',', $rows);
}

/**
 * Which agent harness invoked this hook: `--harness=<name>`, else claude.
 *
 * The rules are written once against droost's own events; the shim each
 * harness's hook configuration calls names the harness, and the translator
 * below turns its payload into the shape the rules read. Claude Code was the
 * first harness whose hooks can refuse a tool call, and Codex is the second
 * (its hooks refuse on exit 2 with a reason, as Claude Code's do).
 *
 * @param list<string> $argv
 *   The process arguments.
 *
 * @return string
 *   The harness name.
 */
function guard_harness(array $argv): string {
  foreach ($argv as $argument) {
    if (is_string($argument) && str_starts_with($argument, '--harness=')) {
      $name = strtolower(substr($argument, strlen('--harness=')));
      return preg_match('/^[a-z0-9_-]{1,32}$/', $name) === 1 ? $name : 'claude';
    }
  }

  return 'claude';
}

/**
 * A harness's hook payload, in the shape droost's rules read.
 *
 * The rules were written against Claude Code's payload (`tool_name`,
 * `tool_input.file_path`, `tool_input.command`, `stop_hook_active`), so that
 * shape is droost's own. Claude Code's payload passes through; another
 * harness's translator maps its fields onto it here, and nowhere else.
 *
 * @param string $harness
 *   The harness name.
 * @param array<array-key, mixed> $payload
 *   The payload as the harness sent it.
 * @param string $mode
 *   The hook mode the harness invoked.
 * @param string $root
 *   The project root.
 *
 * @return array<array-key, mixed>
 *   The payload droost's rules read.
 */
function guard_payload_for(string $harness, array $payload, string $mode = '', string $root = ''): array {
  return match ($harness) {
    'codex' => guard_payload_from_codex($payload, $mode, $root),
    // The others have no hook that can refuse a call. Their payload is read
    // as Claude Code's, and status says their enforcement is advisory.
    default => $payload,
  };
}

/**
 * Codex's hook payload, in the shape droost's rules read.
 *
 * Codex sends what Claude Code sends (`tool_name`, `tool_input`,
 * `stop_hook_active`, `session_id`, `transcript_path`, `agent_id`), with two
 * differences the rules cannot read past, both checked against the schema
 * Codex 0.154 carries and its source (2026-12-10):
 *
 *   * A FILE EDIT IS A PATCH. Codex has one editing tool, `apply_patch`, and
 *     its input is `{"command": "*** Begin Patch …"}`: one string that can
 *     add, change, move and delete several files. Read as Claude Code's, that
 *     is a shell command nobody can parse and no file at all. Here it becomes
 *     the files it writes (`droost_writes`), and `tool_name` / `tool_input`
 *     name the first as a Write or an Edit, which is droost's word for both.
 *     A patch this cannot read is marked (`droost_unreadable`) and the wall
 *     refuses it: a call nobody read has not been allowed.
 *
 *   * A COMMAND RUNS WHERE THE CALL SAYS, AND THE HOOK IS NOT ALWAYS TOLD
 *     WHERE. Codex's shell tool takes a `workdir`, and its models are told to
 *     set one and not to `cd`. The shell rules follow a `cd` from the project
 *     root, so `rm run.json` with the state directory as its workdir is read
 *     at the root, where no run.json is. Codex's source hands the hook that
 *     directory as the payload's `cwd`; Codex 0.154 does not (measured with a
 *     live session, 2026-12-10: `ls` with `workdir=sub` arrived with the
 *     session's directory as `cwd`, nothing else in the payload, and the hook
 *     itself started in the session's directory). So two things are done.
 *     When `cwd` is not the root, the command is given that `cd` before the
 *     wall, and the rules follow it as they follow any other. And the
 *     directory the rules read from is named (`droost_held_in`), so that an
 *     allowed command is handed back to Codex with one line before it that
 *     stops it anywhere else: see `guard_codex_hold()`.
 *
 * A payload already in droost's shape passes through unchanged, which is
 * what the guard hands itself for each file of a patch.
 *
 * @param array<array-key, mixed> $payload
 *   The payload as Codex sent it.
 * @param string $mode
 *   The hook mode.
 * @param string $root
 *   The project root.
 *
 * @return array<array-key, mixed>
 *   The payload droost's rules read.
 */
function guard_payload_from_codex(array $payload, string $mode, string $root): array {
  $tool = is_string($payload['tool_name'] ?? NULL) ? $payload['tool_name'] : '';
  $input = $payload['tool_input'] ?? NULL;
  $cwd = is_string($payload['cwd'] ?? NULL) && str_starts_with($payload['cwd'], '/') ? rtrim($payload['cwd'], '/') : '';
  if ($cwd === '') {
    $here = getcwd();
    $cwd = $here === FALSE ? rtrim($root, '/') : rtrim($here, '/');
  }
  // SPELLED UNDER THE ROOT AS THE GUARD KNOWS IT. The root is found from
  // where the hook runs, and Codex may name the same directory through a
  // link (`/var` and `/private/var` are one on a Mac): a path built on the
  // other spelling read as a file outside the project.
  $cwdReal = realpath($cwd);
  $rootReal = realpath($root);
  if ($cwdReal !== FALSE && $rootReal !== FALSE && ($cwdReal === $rootReal || str_starts_with($cwdReal . '/', $rootReal . '/'))) {
    $cwd = rtrim($root, '/') . substr($cwdReal, strlen($rootReal));
  }
  $patch = guard_codex_patch_text($tool, $input);
  if ($patch !== NULL) {
    $writes = guard_codex_patch_writes($patch, $cwd);
    if ($writes === []) {
      $payload['droost_unreadable'] = 'an apply_patch call that names no file this guard could read';
      $payload['tool_input'] = [];
      return $payload;
    }
    $payload['droost_writes'] = $writes;
    $payload['tool_name'] = $writes[0]['tool'];
    // The patch's text does not travel with the file it names, and one rule
    // reads it: a patch that names `site_settings` says so here, for
    // site_settings_lever_refusal().
    $payload['tool_input'] = ['file_path' => $writes[0]['file_path']]
      + (str_contains($patch, 'site_settings') ? ['droost_patch_names' => 'site_settings'] : []);
    return $payload;
  }
  if ($tool === 'apply_patch') {
    $payload['droost_unreadable'] = 'an apply_patch call with no patch in it';
    $payload['tool_input'] = [];
    return $payload;
  }
  // The line this guard put before a command (below) is not the agent's: a
  // note after the call reads the command as it was written.
  if (is_array($input) && is_string($input['command'] ?? NULL)) {
    $written = guard_codex_without_hold($input['command']);
    if ($written !== $input['command']) {
      $input['command'] = $written;
      $payload['tool_input']['command'] = $written;
    }
  }
  if ($mode === 'operator-commands' && is_array($input) && is_string($input['command'] ?? NULL) && $input['command'] !== '') {
    $real = realpath($cwd);
    if ($real !== FALSE && $rootReal !== FALSE && $real !== $rootReal) {
      $payload['droost_command'] = $input['command'];
      $payload['tool_input']['command'] = "cd '" . str_replace("'", "'\\''", $real) . "' && " . $input['command'];
    }
    // Where the rules read the command from, for the line that holds it there.
    $held = $real !== FALSE ? $real : $rootReal;
    if ($held !== FALSE) {
      $payload['droost_held_in'] = $held;
      $payload['droost_command'] = $input['command'];
    }
  }

  return $payload;
}

/**
 * The line that stops a Codex command outside the directory it was read in.
 *
 * `sh` does the test, whatever shell Codex starts the command with, and `-ef`
 * compares the two directories themselves and not how they are spelled.
 *
 * @param string $directory
 *   The directory the rules read the command from.
 *
 * @return string
 *   One line of shell, with its line break.
 */
function guard_codex_hold_line(string $directory): string {
  return 'sh -c \'[ . -ef "$0" ] || { echo "droost workflow: this command was started in a directory the guard did not read it from. '
    . 'Leave workdir unset and cd inside the command." >&2; exit 97; }\' \''
    . str_replace("'", "'\\''", $directory) . "' || exit 97\n";
}

/**
 * A Codex command without the line this guard put before it.
 *
 * @param string $command
 *   The command as Codex sent it.
 *
 * @return string
 *   The command as the agent wrote it.
 */
function guard_codex_without_hold(string $command): string {
  $pattern = '/^sh -c \'\[ \. -ef "\$0" \] \|\| \{ echo "droost workflow: [^"\n]*" >&2; exit 97; \}\' \'(?:[^\'\n]|\'\\\\\'\')*\' \|\| exit 97\n/';
  $without = preg_replace($pattern, '', $command, 1);

  return is_string($without) ? $without : $command;
}

/**
 * Hands Codex an allowed command that runs only where the rules read it.
 *
 * Codex 0.154 starts a shell command in the call's `workdir` and tells a hook
 * nothing about it, so `rm run.json` with the state directory as its workdir
 * was read at the project root and allowed. A hook cannot learn the
 * directory. It can say where the command may run: Codex takes a rewritten
 * command from a PreToolUse hook (`updatedInput`, which it accepts only with
 * `permissionDecision: allow`), keeps the call's workdir, sandbox and
 * approval as they were, and runs what it was handed. So an allowed command
 * goes back with one line before it that exits 97 anywhere but the directory
 * the rules read from, and an agent that wants another directory writes the
 * `cd` into the command, where the rules follow it. Measured with a live
 * Codex 0.154 session (2026-12-10): a call with `workdir=sub` stopped at that
 * line, the same command with `cd sub &&` ran, and a read-only sandbox still
 * refused a write the hook had answered `allow` to.
 *
 * Whatever a soft wall printed for the operator is kept: Codex reads one
 * JSON object from a hook, so the two are joined.
 *
 * @param string $directory
 *   The directory the rules read the command from.
 * @param string $command
 *   The command as the agent wrote it.
 */
function guard_codex_hold(string $directory, string $command): void {
  ob_start();
  register_shutdown_function(static function () use ($directory, $command): void {
    $said = (string) ob_get_clean();
    $failed = error_get_last();
    if (in_array($GLOBALS['workflow_guard_verdict'] ?? '', ['refuse', 'crash'], TRUE)
      || ($failed !== NULL && ($failed['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR)) !== 0)) {
      echo $said;
      return;
    }
    $answer = json_decode($said, TRUE);
    $answer = is_array($answer) ? $answer : [];
    $answer['hookSpecificOutput'] = [
      'hookEventName' => 'PreToolUse',
      'permissionDecision' => 'allow',
      'updatedInput' => ['command' => guard_codex_hold_line($directory) . $command],
    ];
    $json = json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    echo $json === FALSE ? $said : $json;
  });
}

/**
 * The patch an apply_patch call carries, or NULL when the call is not one.
 *
 * Codex's own tool sends it as `tool_input.command`. Found by its opening
 * line wherever it sits in the input, because the shape is Codex's to change
 * and a patch read as "no file" is an edit nobody judged.
 *
 * @param string $tool
 *   The tool's name.
 * @param mixed $input
 *   The tool's input.
 *
 * @return string|null
 *   The patch text.
 */
function guard_codex_patch_text(string $tool, mixed $input): ?string {
  if ($tool !== 'apply_patch') {
    return NULL;
  }
  if (is_string($input)) {
    return str_contains($input, '*** Begin Patch') ? $input : NULL;
  }
  if (!is_array($input)) {
    return NULL;
  }
  foreach (['command', 'patch', 'input'] as $key) {
    if (is_string($input[$key] ?? NULL) && str_contains($input[$key], '*** Begin Patch')) {
      return $input[$key];
    }
  }
  foreach ($input as $value) {
    if (is_string($value) && str_contains($value, '*** Begin Patch')) {
      return $value;
    }
    // The argv form: ["apply_patch", "*** Begin Patch\n…"].
    foreach (is_array($value) ? $value : [] as $item) {
      if (is_string($item) && str_contains($item, '*** Begin Patch')) {
        return $item;
      }
    }
  }

  return NULL;
}

/**
 * Every file a Codex patch writes, as droost's own write events.
 *
 * The envelope's file headers, as Codex's parser reads them: `*** Add File:`,
 * `*** Update File:`, `*** Delete File:`, and `*** Move to:` under an update,
 * whose destination is written as surely as its source is removed. A path is
 * relative to the directory the call runs in, or absolute. A body line
 * starts with `+`, `-`, a space or `@@`, so no line of a file's content can
 * be read as a header.
 *
 * @param string $patch
 *   The patch text.
 * @param string $cwd
 *   The directory the call runs in.
 *
 * @return list<array{tool: string, file_path: string}>
 *   One write per file, in the patch's order, without duplicates.
 */
function guard_codex_patch_writes(string $patch, string $cwd): array {
  $writes = [];
  $seen = [];
  foreach (preg_split('/\r\n|\n|\r/', $patch) ?: [] as $line) {
    if (preg_match('/^\*\*\* (Add File|Update File|Delete File|Move to): (.+)$/', rtrim($line), $m) !== 1) {
      continue;
    }
    $path = trim($m[2]);
    if ($path === '') {
      continue;
    }
    $absolute = str_starts_with($path, '/') ? $path : rtrim($cwd, '/') . '/' . $path;
    if (isset($seen[$absolute])) {
      continue;
    }
    $seen[$absolute] = TRUE;
    $writes[] = ['tool' => $m[1] === 'Add File' ? 'Write' : 'Edit', 'file_path' => $absolute];
  }

  return $writes;
}

/**
 * Judges each file of a Codex patch as the edit it is, and refuses on any.
 *
 * The write rules read one `file_path`, and a patch names several. Each file
 * is handed to this guard as its own call, in droost's shape, so every rule
 * that holds an Edit holds it: the require_run wall, the plan wall, the
 * protected paths, the project's own walls. Each leaves its own row in the
 * diary; the patch's own row is not written, so a call is counted once per
 * file it touched. One refusal refuses the patch, with that file's reason. A
 * file the guard could not judge refuses it too.
 *
 * @param list<array{tool: string, file_path: string}> $writes
 *   The patch's files.
 * @param array<array-key, mixed> $payload
 *   The translated payload, for the session it belongs to.
 */
function guard_codex_patch_judge(array $writes, array $payload): void {
  $GLOBALS['workflow_guard_quiet'] = TRUE;
  $said = '';
  foreach ($writes as $write) {
    // What the translator noted of the patch's text goes with each file.
    $noted = array_intersect_key(
      is_array($payload['tool_input'] ?? NULL) ? $payload['tool_input'] : [],
      ['droost_patch_names' => TRUE],
    );
    $call = [
      'tool_name' => $write['tool'],
      'tool_input' => ['file_path' => $write['file_path']] + $noted,
    ];
    foreach (['session_id', 'transcript_path', 'cwd', 'hook_event_name', 'agent_id', 'agent_type', 'permission_mode'] as $key) {
      if (isset($payload[$key])) {
        $call[$key] = $payload[$key];
      }
    }
    $pipes = [];
    $process = @proc_open(
      [PHP_BINARY, __FILE__, 'pre-tool-use', '--harness=codex'],
      [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
      $pipes,
    );
    if (!is_resource($process)) {
      guard_refuse('patch:unjudged', sprintf(
        'droost workflow: the guard could not judge %s, one of the files this patch writes, so the patch is refused: '
        . 'a file nobody judged has not been allowed. Retry it; if it keeps failing, tell the OPERATOR.',
        $write['file_path'],
      ));
    }
    fwrite($pipes[0], (string) json_encode($call, JSON_INVALID_UTF8_SUBSTITUTE));
    fclose($pipes[0]);
    // A refusal is a paragraph and a note is a sentence: neither fills a
    // pipe, so the two are read one after the other.
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit === 2) {
      $GLOBALS['workflow_guard_quiet'] = TRUE;
      guard_refuse('patch:file', count($writes) > 1
        ? sprintf('%s (This patch writes %d files; that is the one refused, and a patch is applied whole or not at all.)', trim($stderr), count($writes))
        : trim($stderr));
    }
    if ($exit !== 0) {
      guard_refuse('patch:unjudged', sprintf(
        'droost workflow: the guard could not judge %s, one of the files this patch writes (exit %d), so the patch is refused: '
        . 'a file nobody judged has not been allowed. Retry it; if it keeps failing, tell the OPERATOR.',
        $write['file_path'],
        $exit,
      ));
    }
    if ($said === '' && trim($stdout) !== '') {
      $said = trim($stdout);
    }
  }
  if ($said !== '') {
    echo $said, "\n";
  }
}

/**
 * The event a payload describes, in droost's own vocabulary.
 *
 * @param string $mode
 *   The hook mode the harness invoked.
 * @param array<array-key, mixed> $payload
 *   The normalised payload.
 *
 * @return array{kind: string, tool: string, path: string, command: string, input: array<array-key, mixed>}
 *   kind is one of: write (a file edit), shell (a command), tool (any other
 *   call), stop, subagent.
 */
function guard_event(string $mode, array $payload): array {
  $tool = $payload['tool_name'] ?? $payload['tool'] ?? '';
  $tool = is_string($tool) ? $tool : '';
  $input = is_array($payload['tool_input'] ?? NULL) ? $payload['tool_input'] : [];
  $path = $input['file_path'] ?? $input['notebook_path'] ?? '';
  $command = $input['command'] ?? '';
  $kind = match (TRUE) {
    $mode === 'stop' => 'stop',
    $mode === 'subagent-stop' || $mode === 'dispatched' => 'subagent',
    is_string($command) && $command !== '' => 'shell',
    is_string($path) && $path !== '' => 'write',
    default => 'tool',
  };

  return [
    'kind' => $kind,
    'tool' => $tool,
    'path' => is_string($path) ? $path : '',
    'command' => is_string($command) ? $command : '',
    'input' => $input,
  ];
}

/**
 * The package this guard runs from, relative to the project, or ''.
 *
 * The guard ships in the package (pack/hooks/ under the package root) and
 * each harness's hook configuration calls it there. An agent that can edit
 * the vendored guard has no guard, so the package directory is protected run
 * or no run. A copy outside a package (the old `.claude/hooks/` install) has
 * no package to protect, and a package that IS the project (droost's own
 * repository) is not walled off from itself.
 *
 * @param string $root
 *   The project root.
 *
 * @return string
 *   The package root relative to the project, or ''.
 */
function guard_package_relative(string $root): string {
  if (basename(__DIR__) !== 'hooks' || basename(dirname(__DIR__)) !== 'pack') {
    return '';
  }
  $package = realpath(dirname(__DIR__, 2));
  $project = realpath($root);
  if ($package === FALSE || $project === FALSE || $package === $project
    || !str_starts_with($package . '/', $project . '/')) {
    return '';
  }

  return trim(substr($package, strlen($project)), '/');
}

/**
 * Who may edit the site's settings.php, from droost/droost.yml.
 *
 * `site_settings: operator` (the default, and what an absent key means)
 * keeps settings.php from the agent; `site_settings: agent` opens the file
 * literally named settings.php, and never the files it includes. Read with
 * the package's YAML parser, as the walls are, and only when the file names
 * the key at the top level. FAILS CLOSED: a value that is neither, a file
 * that does not parse, or no parser to read it with, is `operator`, with the
 * reason in `error` for the refusal to carry.
 *
 * @param string $root
 *   The project root.
 *
 * @return array{lever: string, declared: bool, error: string}
 *   `lever` is `operator` or `agent`; `declared` is whether the file names
 *   the key at all; `error` is why a declared key was not taken, or ''.
 */
function guard_site_settings(string $root): array {
  static $cache = [];
  if (isset($cache[$root])) {
    return $cache[$root];
  }
  $file = rtrim($root, '/') . '/droost/droost.yml';
  $text = is_file($file) ? (string) @file_get_contents($file) : '';
  if ($text === '' || preg_match('/^site_settings\s*:/m', $text) !== 1) {
    return $cache[$root] = ['lever' => 'operator', 'declared' => FALSE, 'error' => ''];
  }
  $refused = ['lever' => 'operator', 'declared' => TRUE];
  if (!guard_yaml_parser()) {
    return $cache[$root] = $refused + ['error' => 'no YAML parser beside the package'];
  }
  try {
    $parsed = Yaml::parse($text);
  }
  catch (\Throwable $e) {
    return $cache[$root] = $refused + ['error' => 'droost/droost.yml does not parse'];
  }
  $value = is_array($parsed) ? ($parsed['site_settings'] ?? NULL) : NULL;
  if ($value === 'agent' || $value === 'operator') {
    return $cache[$root] = ['lever' => $value, 'declared' => TRUE, 'error' => ''];
  }

  return $cache[$root] = $refused + [
    'error' => sprintf(
      'its value is %s, and the two it knows are `operator` and `agent`',
      is_string($value) ? '`' . substr($value, 0, 40) . '`' : 'not a word',
    ),
  ];
}

/**
 * Refuses a write to droost/droost.yml that names `site_settings`.
 *
 * The lever file is an ordinary file between runs, and `site_settings:
 * agent` is one line. Without this an agent refused settings.php could write
 * the line and try again, and the lever would be the agent's and not the
 * operator's. So a write to the lever file whose own text names the key is
 * refused, run or no run: the editor's content, a patch, or the shell
 * command that writes the file. A file that already declares the key for
 * the operator is protected whole, in enforcement_refusal_for().
 *
 * This is a wall against the obvious route and not a signature, as the
 * bypass grant's is: a copy of a file prepared elsewhere, or a `git
 * checkout` of a branch that carries the line, names nothing here. The
 * lever shows in the diff, where every lever is reviewed.
 *
 * @param string $file
 *   The path being written, absolute or project-relative.
 * @param string $root
 *   The project root.
 * @param string $text
 *   The text of the write: the tool call, or the command.
 *
 * @return string
 *   A refusal message, or '' when this is not such a write.
 */
function site_settings_lever_refusal(string $file, string $root, string $text): string {
  if (!str_contains($text, 'site_settings')) {
    return '';
  }
  $path = normalised_path($file);
  $rootPath = normalised_path($root);
  $relative = str_starts_with($path, $rootPath) ? ltrim(substr($path, strlen($rootPath)), '/') : $path;
  if ($relative !== 'droost/droost.yml' && resolved_relative($file, $root) !== 'droost/droost.yml') {
    return '';
  }

  return 'That writes `site_settings` in droost/droost.yml: the setting that '
    . 'says whether the agent may edit the site\'s settings.php. It is the '
    . 'OPERATOR\'s to set, run or no run; an agent that sets it has given '
    . 'itself the settings file. Tell the OPERATOR what the work needs in '
    . 'settings.php: they add `site_settings: agent` themselves, or make the '
    . 'change.';
}

/**
 * Whether the package's YAML parser is loaded, loading it when it is not.
 *
 * This file carries no parser. The package's own (Symfony Yaml, through the
 * autoloader beside the package) is loaded the first time a rule needs to
 * read droost/droost.yml as YAML, and only then.
 *
 * @return bool
 *   TRUE when `Yaml::parse()` can be called.
 */
function guard_yaml_parser(): bool {
  if (!class_exists('Symfony\Component\Yaml\Yaml', FALSE)) {
    foreach ([dirname(__DIR__, 2) . '/vendor/autoload.php', dirname(__DIR__, 4) . '/autoload.php'] as $autoload) {
      if (is_file($autoload)) {
        require_once $autoload;
        break;
      }
    }
  }

  return class_exists('Symfony\Component\Yaml\Yaml');
}

/**
 * The project's walls and operator-only scripts, from droost/droost.yml.
 *
 * Read only when the file mentions either, because reading YAML needs a
 * parser, which this file does not carry: the package's own (Symfony Yaml,
 * through the autoloader beside the package) is loaded for it then and only
 * then. A file that cannot be read yields none, and the row says so: the
 * lever reports already refuse a broken file loudly, and a wall nobody can
 * read cannot be asked.
 *
 * @param string $root
 *   The project root.
 *
 * @return array{walls: array<string, array{tools: string, run: string}>, operator_only: list<string>, error: string}
 *   The rules.
 */
function guard_project_rules(string $root): array {
  static $cache = [];
  if (isset($cache[$root])) {
    return $cache[$root];
  }
  $none = ['walls' => [], 'operator_only' => [], 'error' => ''];
  $file = rtrim($root, '/') . '/droost/droost.yml';
  $text = is_file($file) ? (string) @file_get_contents($file) : '';
  if ($text === '' || preg_match('/^(walls|operator_only)\s*:/m', $text) !== 1) {
    return $cache[$root] = $none;
  }
  if (!guard_yaml_parser()) {
    return $cache[$root] = ['error' => 'no YAML parser beside the package'] + $none;
  }
  try {
    $parsed = Yaml::parse($text);
  }
  catch (\Throwable $e) {
    return $cache[$root] = ['error' => 'droost/droost.yml does not parse'] + $none;
  }
  $walls = [];
  foreach ((is_array($parsed) && is_array($parsed['walls'] ?? NULL)) ? $parsed['walls'] : [] as $id => $wall) {
    if (is_string($id) && is_array($wall) && is_string($wall['tools'] ?? NULL) && is_string($wall['run'] ?? NULL)) {
      $walls[$id] = ['tools' => $wall['tools'], 'run' => ltrim(preg_replace('#^(\./)+#', '', $wall['run']) ?? '', '/')];
    }
  }
  $operatorOnly = [];
  foreach ((is_array($parsed) && is_array($parsed['operator_only'] ?? NULL)) ? $parsed['operator_only'] : [] as $script) {
    if (is_string($script) && trim($script) !== '') {
      $operatorOnly[] = ltrim(preg_replace('#^(\./)+#', '', trim($script)) ?? '', '/');
    }
  }

  return $cache[$root] = ['walls' => $walls, 'operator_only' => $operatorOnly, 'error' => ''];
}

/**
 * Asks the project's walls about a tool call, and refuses on their word.
 *
 * Each wall whose `tools` regex matches the tool's name runs as its own
 * process from the project root with the call as JSON on stdin (tool,
 * tool_name, input, project_root, harness) and DROOST_PROJECT_ROOT in its
 * environment. Exit 0 allows. Exit 2 refuses, with the wall's stderr as the
 * reason. Anything else — a missing file, a crash, a timeout — refuses too,
 * because a wall's silence is never consent. The refusal is the guard's own,
 * recorded in the diary under `wall:<id>`.
 *
 * @param string $root
 *   The project root.
 * @param array{kind: string, tool: string, path: string, command: string, input: array<array-key, mixed>} $event
 *   The call, in droost's vocabulary.
 * @param string $harness
 *   The harness that made it.
 */
function guard_walls(string $root, array $event, string $harness): void {
  $rules = guard_project_rules($root);
  // A droost.yml that declares walls the guard cannot read (it will not
  // parse, or there is no YAML parser beside the package) has walls nobody
  // asked. Reading that as "no walls" let every call through: a wall that
  // did not run was read as consent (F-302). Refuse instead, except the one
  // write that repairs it; during a run that write is the rule-file wall's
  // to refuse, and the operator's to make.
  if ($rules['error'] !== '') {
    $target = is_string($event['input']['file_path'] ?? NULL) ? $event['input']['file_path'] : '';
    if (preg_match('#(^|/)droost/droost\.yml$#', $target) !== 1) {
      guard_refuse('wall:unreadable', sprintf(
        'droost/droost.yml declares walls or operator-only scripts, and the guard could not read them (%s), so this %s call is refused: a wall that was never asked has not said yes. Fix droost/droost.yml (or the package\'s install), or tell the OPERATOR.',
        $rules['error'],
        $event['tool'] !== '' ? $event['tool'] : 'tool',
      ));
    }
  }
  foreach ($rules['walls'] as $id => $wall) {
    $named = $event['tool'] === '' ? 0 : @preg_match('#' . str_replace('#', '\#', $wall['tools']) . '#', $event['tool']);
    if ($named === FALSE) {
      // A pattern that is not one matches nothing, so this wall was skipped
      // for every call and the project believed it had one (F-477). As for
      // a lever file that will not parse: refused, except the write that
      // repairs it.
      $target = is_string($event['input']['file_path'] ?? NULL) ? $event['input']['file_path'] : '';
      if (preg_match('#(^|/)droost/droost\.yml$#', $target) === 1) {
        continue;
      }
      guard_refuse('wall:unreadable', sprintf(
        'The project\'s wall "%s" names its tools with `%s`, which is not a regular expression, so the wall was never asked and this %s call is refused: a wall that was never asked has not said yes. Fix walls.%s.tools in droost/droost.yml, or tell the OPERATOR.',
        $id,
        $wall['tools'],
        $event['tool'],
        $id,
      ));
    }
    if ($named !== 1) {
      continue;
    }
    [$exit, $reason] = guard_run_wall($root, $wall['run'], [
      'wall' => $id,
      'tool' => $event['tool'],
      'tool_name' => $event['tool'],
      'input' => $event['input'],
      'project_root' => rtrim($root, '/'),
      'harness' => $harness,
    ]);
    if ($exit === 0) {
      continue;
    }
    if ($exit === 2) {
      guard_refuse('wall:' . $id, $reason !== ''
        ? $reason
        : sprintf('The project\'s wall "%s" refused this %s call and gave no reason.', $id, $event['tool']));
    }
    guard_refuse('wall:' . $id, sprintf(
      'The project\'s wall "%s" (%s) could not answer for this %s call (%s), so the call is refused: a wall that cannot decide has not decided in your favour. If the wall is broken, tell the OPERATOR; it is theirs to fix.',
      $id,
      $wall['run'],
      $event['tool'],
      $reason !== '' ? $reason : 'exit ' . $exit,
    ));
  }
}

/**
 * Runs one wall file with the call on stdin.
 *
 * @param string $root
 *   The project root.
 * @param string $run
 *   The wall's file, relative to the root.
 * @param array<string, mixed> $call
 *   What the wall is told.
 *
 * @return array{int, string}
 *   The exit code (-1 when it could not be started or timed out) and its
 *   reason: the first lines of stderr, or what went wrong.
 */
function guard_run_wall(string $root, string $run, array $call): array {
  $file = rtrim($root, '/') . '/' . $run;
  if (!is_file($file)) {
    return [-1, 'its file ' . $run . ' is not there'];
  }
  $php = str_ends_with($run, '.php');
  if (!$php && !is_executable($file)) {
    return [-1, 'its file ' . $run . ' is neither .php nor executable'];
  }
  $command = $php ? [PHP_BINARY, $file] : [$file];
  $env = getenv();
  $env['DROOST_PROJECT_ROOT'] = rtrim($root, '/');
  $pipes = [];
  $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
  if (!is_resource($process)) {
    return [-1, 'it could not be started'];
  }
  fwrite($pipes[0], (string) json_encode($call, JSON_UNESCAPED_SLASHES));
  fclose($pipes[0]);
  stream_set_blocking($pipes[1], FALSE);
  stream_set_blocking($pipes[2], FALSE);
  $stderr = '';
  $deadline = microtime(TRUE) + 10;
  $exit = NULL;
  while (TRUE) {
    $stderr .= (string) stream_get_contents($pipes[2]);
    stream_get_contents($pipes[1]);
    $status = proc_get_status($process);
    if (!$status['running']) {
      $exit = $status['exitcode'];
      break;
    }
    if (microtime(TRUE) > $deadline) {
      proc_terminate($process, 9);
      $exit = -1;
      $stderr = 'it did not answer within 10 seconds';
      break;
    }
    usleep(10000);
  }
  $stderr .= (string) stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  proc_close($process);

  return [(int) $exit, mb_substr(trim($stderr), 0, 1000)];
}

/**
 * The question that asks for an operator command's approval, before it.
 *
 * A function, not a constant: the guard's top-level code runs before a
 * constant declared down here would be defined. Mirrors
 * OperatorApproval::QUESTION (OperatorApprovalTest holds the two together).
 */
function guard_approval_question(): string {
  return 'Approve running this operator command? ';
}

/**
 * A command with its spacing and quoting normalised, as approvals compare it.
 *
 * Mirrors OperatorApproval::normalise(): quote marks are dropped, so a
 * question that quotes an argument matches the command the shell ran
 * without them (F-399, 2026-11-02).
 *
 * @param string $command
 *   The command.
 *
 * @return string
 *   No quote marks, one space between words, none at the ends.
 */
function guard_approval_normalise(string $command): string {
  $marks = ['"', "'", "\u{201C}", "\u{201D}", "\u{2018}", "\u{2019}"];
  return trim((string) preg_replace('/\s+/', ' ', str_replace($marks, '', $command)));
}

/**
 * A droost command as approvals name it, from one invocation's tokens.
 *
 * `droost workflow:<verb> <arguments>` whatever launched it (`ddev droost`,
 * `tools/droost/vendor/bin/droost`, `droost-workflow <verb>`, the colon
 * spelling), `--project=` left out. Mirrors OperatorApproval::command().
 *
 * @param list<string> $tokens
 *   The invocation's tokens.
 *
 * @return string|null
 *   The command, or NULL when no droost verb is in it.
 */
function guard_approval_command(array $tokens): ?string {
  $plain = array_values(array_map(static fn (string $t): string => trim(ltrim($t, "\x01"), '\'"'), $tokens));
  foreach ($plain as $i => $token) {
    $base = basename($token);
    $verb = NULL;
    $from = $i + 1;
    if ($base === 'droost' && str_starts_with($plain[$i + 1] ?? '', 'workflow:')) {
      $verb = $plain[$i + 1];
      $from = $i + 2;
    }
    elseif (preg_match('/^droost:(workflow:.+)$/', $token, $m) === 1) {
      $verb = $m[1];
    }
    elseif ($base === 'droost-workflow' && isset($plain[$i + 1])) {
      $verb = 'workflow:' . $plain[$i + 1];
      $from = $i + 2;
    }
    if ($verb !== NULL) {
      $rest = array_filter(array_slice($plain, $from), static fn (string $w): bool => $w !== '' && !str_starts_with($w, '--project='));
      return guard_approval_normalise('droost ' . $verb . ' ' . implode(' ', $rest));
    }
  }
  return NULL;
}

/**
 * Whether a human's approval of a command stands, and spends it if asked.
 *
 * Mirrors OperatorApproval::open(): the newest approval of exactly this
 * command, answered Approve, within 30 minutes, not yet spent.
 *
 * @param string $root
 *   The project root (CLAUDE_PROJECT_DIR or the working directory, never
 *   the payload).
 * @param string $stateDir
 *   The state directory, relative to the root.
 * @param string $command
 *   The command, as guard_approval_command() names it.
 * @param bool $spend
 *   Whether the guard uses it now (a verb droost's CLI does not gate).
 *
 * @return bool
 *   TRUE when it stands.
 */
function guard_approval_open(string $root, string $stateDir, string $command, bool $spend): bool {
  $file = rtrim($root, '/') . '/' . trim($stateDir, '/') . '/operator-approvals.jsonl';
  $command = guard_approval_normalise($command);
  $now = time();
  $approved = [];
  $spent = [];
  foreach (@file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    $row = json_decode($line, TRUE);
    if (!is_array($row)) {
      continue;
    }
    if (is_string($row['spent'] ?? NULL)) {
      $spent[$row['spent']] = TRUE;
    }
    elseif (($row['approved'] ?? FALSE) === TRUE && is_string($row['id'] ?? NULL) && is_string($row['command'] ?? NULL)
      && is_int($row['at'] ?? NULL) && $row['at'] >= $now - 1800 && guard_approval_normalise($row['command']) === $command) {
      $approved[] = $row['id'];
    }
  }
  foreach (array_reverse($approved) as $id) {
    if (!isset($spent[$id])) {
      if ($spend) {
        @file_put_contents($file, json_encode(['spent' => $id, 'by' => 'guard', 'at' => $now], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
      }
      return TRUE;
    }
  }
  return FALSE;
}

/**
 * How to ask for an operator command's approval, for a refusal.
 *
 * Mirrors OperatorApproval::howToAsk().
 *
 * @param string $command
 *   The command.
 * @param string|null $name
 *   The verb as the shell spelled it, for the terminal hand-over.
 *
 * @return string
 *   The sentences.
 */
function guard_approval_how(string $command, ?string $name = NULL): string {
  // CODEX HAS NO DIALOG THIS GUARD CAN RECORD. The yes that AskUserQuestion
  // carries on Claude Code is one the guard reads from the dialog's own
  // result; told to use a tool it does not have, a Codex agent could only
  // ask in prose and then find the command refused again.
  if (($GLOBALS['workflow_guard_harness'] ?? 'claude') === 'codex') {
    return sprintf(
      'Say what the command does and why, and ask the operator to run `%s …` in a terminal of THEIR own: on Codex '
      . 'that is how their yes is given, since there is no dialog here whose answer droost can record.',
      $name ?? $command,
    );
  }
  return sprintf(
    'Ask the human in this session: AskUserQuestion with the question, word for word, "%s%s" and the options "Approve" / "Don\'t run it", '
    . 'with a line on what it does and why; then run the command again. droost takes THEIR answer, as the guard recorded '
    . 'it from the dialog, once, within 30 minutes. Or they run `%s …` in a terminal of THEIR own; not with Claude '
    . 'Code\'s `!`, which has no terminal.',
    guard_approval_question(),
    guard_approval_normalise($command),
    $name ?? $command,
  );
}

/**
 * Refuses a project's operator-only script from the agent's shell.
 *
 * `operator_only` in droost/droost.yml names scripts that are the
 * OPERATOR's signature — arming tracker writes, say — the way bypass and
 * gate-waive are droost's. Run directly or through an interpreter or a
 * wrapper, from the agent's shell, each is refused, run or no run.
 *
 * @param string $command
 *   The command as the agent typed it.
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The state directory, relative to the root.
 */
function guard_operator_only(string $command, string $root, string $stateDir): void {
  $scripts = guard_project_rules($root)['operator_only'];
  if ($scripts === [] || trim($command) === '') {
    return;
  }
  $rootPaths = array_unique([rtrim($root, '/'), rtrim((string) (realpath($root) ?: $root), '/')]);
  foreach (operator_commands_invocations(operator_commands_scan_text($command)) as $tokens) {
    $plain = operator_commands_unwrapped(array_map(static fn (string $t): string => trim(ltrim($t, "\x01"), '\'"'), $tokens));
    if ($plain === []) {
      continue;
    }
    $candidates = [$plain[0]];
    if (in_array(strtolower(basename($plain[0])), ['php', 'sh', 'bash', 'zsh', 'dash', 'source', '.'], TRUE)) {
      foreach (array_slice($plain, 1) as $word) {
        if ($word !== '' && !str_starts_with($word, '-')) {
          $candidates[] = $word;
          break;
        }
      }
    }
    if (strtolower(basename($plain[0])) === 'ddev' && ($plain[1] ?? '') === 'exec') {
      $candidates[] = $plain[2] ?? '';
    }
    foreach ($candidates as $word) {
      $relative = $word;
      foreach ($rootPaths as $rootPath) {
        if (str_starts_with($relative, $rootPath . '/')) {
          $relative = substr($relative, strlen($rootPath) + 1);
        }
      }
      $relative = (string) preg_replace('#^(\./)+#', '', $relative);
      if (in_array($relative, $scripts, TRUE)) {
        // Approved in the session (owner, 2026-10-30): the script itself
        // spends the approval (`droost workflow:approval --consume -- …`).
        $at = array_search($word, $plain, TRUE);
        $approval = guard_approval_normalise($relative . ' ' . implode(' ', array_slice($plain, $at === FALSE ? count($plain) : $at + 1)));
        if (guard_approval_open($root, $stateDir, $approval, FALSE)) {
          $GLOBALS['workflow_guard_rule'] = 'operator-approved';
          continue 2;
        }
        guard_refuse('operator-only', sprintf(
          '`%s` is one of this project\'s operator-only scripts (operator_only in droost/droost.yml): it is the OPERATOR\'s signature, never the agent\'s, run or no run, and nobody approved this exact command in the session. %s',
          $relative,
          guard_approval_how($approval),
        ));
      }
    }
  }
}

/**
 * Whether a shell command runs a code generator droost records.
 *
 * `drush generate` (or `gen`), directly, through `vendor/bin/drush`, or
 * through `ddev drush`; and `dcg`, Drupal Code Generator's own binary. What
 * they write is the generator's, not the agent's: a generated test that was
 * never touched does not meet the tests-in-diff demand (F-65), and droost's
 * own scaffolding, which used to record it, left with the module (DO8).
 *
 * @param string $command
 *   The command as the agent typed it.
 *
 * @return bool
 *   TRUE when the command runs a generator.
 */
function guard_runs_generator(string $command): bool {
  return preg_match('#(?:^|[\s;&|(])(?:\S*/)?(?:drush(?:\.php)?\s+(?:[^;&|\n]*\s)?(?:generate|gen)(?:\s|$)|dcg(?:\s|$))#', $command) === 1;
}

/**
 * The project's untracked files, as git sees them, or NULL without git.
 *
 * @param string $root
 *   The project root.
 *
 * @return list<string>|null
 *   Project-relative paths.
 */
function guard_untracked_files(string $root): ?array {
  if (!is_dir($root . '/.git') && !is_file($root . '/.git')) {
    return NULL;
  }
  $pipes = [];
  $process = @proc_open(
    ['git', '-C', $root, 'ls-files', '--others', '--exclude-standard', '-z'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
  );
  if (!is_resource($process)) {
    return NULL;
  }
  $out = (string) stream_get_contents($pipes[1]);
  stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  if (proc_close($process) !== 0) {
    return NULL;
  }

  return array_values(array_filter(explode("\0", $out), static fn (string $p): bool => $p !== ''));
}

/**
 * Before a generator runs: what was already untracked.
 *
 * @param string $command
 *   The command about to run.
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The state directory, where the snapshot waits for the call's return.
 */
function guard_scaffold_before(string $command, string $root, string $stateDir): void {
  if (!guard_runs_generator($command) || !is_dir($root . '/' . $stateDir)) {
    return;
  }
  $untracked = guard_untracked_files($root);
  if ($untracked === NULL) {
    return;
  }
  @file_put_contents(
    $root . '/' . $stateDir . '/.guard-scaffold-pending.json',
    (string) json_encode(['command' => mb_substr($command, 0, 500), 'untracked' => $untracked, 'at' => date('c')], JSON_UNESCAPED_SLASHES),
    LOCK_EX,
  );
}

/**
 * After a generator ran: each new file, with its hash, in the scaffold record.
 *
 * ScaffoldRecord reads these rows the way it read droost's own blueprints':
 * a file still holding exactly what the generator wrote is the generator's.
 *
 * @param string $command
 *   The command that ran.
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The state directory.
 *
 * @return int
 *   How many files were recorded.
 */
function guard_scaffold_after(string $command, string $root, string $stateDir): int {
  $marker = $root . '/' . $stateDir . '/.guard-scaffold-pending.json';
  if (!is_file($marker)) {
    return 0;
  }
  $before = json_decode((string) @file_get_contents($marker), TRUE);
  @unlink($marker);
  if (!is_array($before) || !guard_runs_generator($command) || !is_array($before['untracked'] ?? NULL)) {
    return 0;
  }
  $now = guard_untracked_files($root);
  if ($now === NULL) {
    return 0;
  }
  $run = NULL;
  $record = json_decode((string) @file_get_contents($root . '/' . $stateDir . '/run.json'), TRUE);
  if (is_array($record) && is_string($record['run_id'] ?? NULL)) {
    $run = $record['run_id'];
  }
  $recorded = 0;
  foreach (array_diff($now, $before['untracked']) as $path) {
    $absolute = $root . '/' . $path;
    if (str_starts_with($path, trim($stateDir, '/') . '/') || !is_file($absolute)) {
      continue;
    }
    $hash = @hash_file('sha256', $absolute);
    if (!is_string($hash)) {
      continue;
    }
    $line = json_encode([
      'path' => $path,
      'hash' => 'sha256:' . $hash,
      'run' => $run,
      'blueprint' => 'generator',
      'command' => mb_substr($command, 0, 300),
      'at' => date('c'),
    ], JSON_UNESCAPED_SLASHES);
    if ($line !== FALSE) {
      @file_put_contents($root . '/' . $stateDir . '/scaffolded.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
      $recorded++;
    }
  }

  return $recorded;
}

/**
 * Where the evidence store is, configured or the state directory's.
 *
 * The droost.yml storage.evidence key, by the same rule as
 * StoragePaths::evidence(), read here with no autoloader and no YAML parser:
 * the `evidence:` key indented under a top-level `storage:`, followed only
 * when its file is called evidence.sqlite, the name every wall on the store
 * goes by.
 *
 * @param string $root
 *   The project root.
 * @param string $stateDir
 *   The resolved state directory.
 *
 * @return string
 *   The store's path, absolute.
 */
function guard_evidence_path(string $root, string $stateDir): string {
  $default = rtrim($root, '/') . '/' . $stateDir . '/evidence.sqlite';
  $text = (string) @file_get_contents(rtrim($root, '/') . '/droost/droost.yml');
  if ($text === '' || preg_match('/^storage:[ \t]*\n((?:[ \t]+[^\n]*\n?|[ \t]*\n)*)/m', $text, $block) !== 1) {
    return $default;
  }
  if (preg_match('/^[ \t]+evidence:[ \t]*["\']?([^"\'#\n]+?)["\']?[ \t]*(?:#.*)?$/m', $block[1], $m) !== 1) {
    return $default;
  }
  $configured = trim($m[1]);
  if ($configured === '' || basename($configured) !== 'evidence.sqlite') {
    return $default;
  }

  return str_starts_with($configured, '/') ? $configured : rtrim($root, '/') . '/' . $configured;
}
