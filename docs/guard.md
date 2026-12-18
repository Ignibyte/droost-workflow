# The guard

The hook that holds an agent to the run, which commands it keeps for the operator, and which agent harnesses it covers.

Part of the droost reference: [README](../README.md) · [all topics](README.md).

## The guard, and each harness's shim

The guard is droost's code and ships in the package; it is never copied into
the project. Each agent harness's hook configuration gets one line per
event, calling the guard from where the package is installed. For Claude
Code, `init` writes nine entries into `.claude/settings.json` (PreToolUse
on Edit/Write, on Bash, on `mcp__.*` and on AskUserQuestion; PostToolUse for
the nudge, for Agent/Task and for AskUserQuestion; Stop; SubagentStop), each running
`php <package>/bin/droost-guard <verb> --harness=claude` (`droost guard
<verb>` is the same guard). Before a tool call it applies droost's rules and
the project's walls; after an event it runs the project's hooks.

For Codex, `init` writes five entries into `.codex/hooks.json`, each running
the same guard with `--harness=codex`: PreToolUse on `apply_patch` (Codex's
one editing tool), on `Bash` (its shell) and on `mcp__.*`; PostToolUse for
the nudge; Stop. See [Codex](#codex) for what the guard does with Codex's
calls and what the operator does once.

It refuses, from the agent: out-of-phase edits while a run is open
(`enforcement`), custom-code edits with no run at all (`require_run`), edits
to the run's record, the evidence store, the baseline, the lever file and the
project's rule files during a run, and edits to its own wiring
(`.claude/settings.json`, and Codex's `.codex/hooks.json` and
`.codex/config.toml`) and to the package (`tools/droost/`) at any time,
as it refuses a new file the editor would make in the state directory (the
spec is the one file there that is the agent's). It refuses the site's
settings.php and the files it includes, unless the operator opened
settings.php ([The site's settings.php](#the-sites-settingsphp)).
And it refuses the operator's commands from the agent's shell, in every
spelling (`droost workflow:<verb>` from any install path, the retired
`droost-workflow <verb>`, and the colon spelling `droost:workflow:<verb>`),
handing back a command the operator can run:

| Refused from the agent's shell | What is still the agent's to run |
|---|---|
| `droost workflow:gate-waive` | — nothing; a waiver is always the operator's |
| `droost workflow:baseline` (writing) | `--status` and `--measure`, which only read |
| `droost workflow:bypass` | `bypass --off`, which tightens |
| `droost workflow:effort <level>` | bare `effort` (reports) and `effort <level> --preview` (prices it) |
| `droost workflow:ticket move <id> <state>` | `ticket list`, `ticket show` and `ticket new` (a follow-up, filed in backlog) |
| `droost workflow:intake abandon`, `intake answer` | `intake start`, `intake audit`, `intake check`, `intake status`, `intake ask`, and `intake approve` once the human has said yes; asking the human through AskUserQuestion, whose answers the guard records |
| a script `operator_only` names | — |

The pattern is the same in each row: the reading and the tightening are the
agent's, the loosening is not. An agent that needs one asks for it, and the
person says yes **where they are**: the refusal gives the agent a question
to put through AskUserQuestion, word for word, the guard records the answer
the dialog returned, and that one command then runs once (the approval lasts
30 minutes and is spent on use). A terminal of the operator's own is the
other proof, for a host with no dialog. Not Claude Code's `!`: it runs a
command with no terminal, so the command refuses it as it refuses the agent
(F-256).

**Three more verbs take the same two proofs, in the command itself.**
`droost workflow:uninstall` (it takes the guard's hooks out), a baseline
write, and `droost workflow:swap agentic` (it clears the question a run is
waiting on) refuse from a shell with no terminal and no approval, and say
what to ask. `swap interactive` tightens and asks for nothing.

**The guard is not for typing.** `droost guard <verb>`, the package's
`bin/droost-guard` and the script itself are what a harness calls, with its
own record of the session. Run from the agent's shell they are refused:
handed a payload, the guard writes the approvals and the tool-call record a
run is judged on. `php -l` on it is a syntax check and stays open.

**What a tool call has to be, to be read.** A substitution is refused only
in the command-name word of `drush`, `droost` or `droost-workflow`, or in a
word before it; after the verb it is an argument (`drush uli --uid=$(…)`).
What `echo` and `printf` are handed is text, unless the line pipes,
substitutes or evaluates it. Naming `evidence.sqlite` in a search pattern, a
commit message or printed text is not reaching it. A tool's `help` (`drush
droost:tool <id> help`) is reading in every phase. A call the guard cannot
parse is refused, not let through.

## Known limits

The guard reads a command before it runs, and no reading of a shell string
decides what it will do. It stops the ordinary route and makes the
deliberate one visible; the evidence store's digest chain and the seeker
are what catch the rest. These are known, and left, because each remedy
either refuses commands people type every day or makes the guard parse
more, which is where its false refusals have come from. One seen in a real
run is reopened.

- **The rule files are ordinary files while no run is open** (F-471). That
  is when a person asks their agent to change them.
- **The state directory can be removed wholesale** by `git clean -fdx`,
  `git stash -a` or an archive extracted over it (F-473). Refusing those
  would stop ordinary work.
- **Scripts the guard does not open** (F-468): three levels of one script
  calling another, a script under `vendor/`, one holding a NUL byte.
- **Writes the plan wall does not read** (F-469, the half left): `git
  checkout <rev> -- path`, `patch`, `curl -o`, `find -delete`, and code
  that builds a path in pieces.
- **A project gate file changed during a run keeps its verdict**, with a
  note on it (F-451). The guard refuses the agent's edit; the change that
  is left is a person correcting their own file.
- **An unknown `droost_*` site tool is read as a reading tool** (F-482).
  The list of writing tools is kept by id and was checked against the
  module's 54 tools on 2026-11-21.
- **The terminal check is `stream_isatty`**, which a pseudo-terminal
  satisfies (F-462), and **`guardWired()` reads the settings file**, not
  whether the guard ran this session (F-463). Both take an agent going out
  of its way, which the seeker's discipline lens is there to see.
- F-472, F-474, F-475 and F-476 in the 2026-11-21 audit are of the same
  kind and are recorded there.

**Which harnesses are forced.** A harness is forced only when its hooks can
refuse a tool call before it runs. Claude Code and Codex have a shim.
`init` writes droost's AGENTS.md block, and the pointer files of the
harnesses it finds (`--harness=all` for every one it knows: Claude Code,
Codex, opencode, Gemini, Qwen), so every host gets the doctrine, the
levers, the command and the skills as readable prose — and, for those two,
the enforcement. `declare-tasks codex|other|none` records which host is
driving, and on a host with no shim the status document says
`enforcement.effective: advisory` in as many words: the gates still hold the
run, because the engine runs them, but nothing stops an out-of-phase edit. A
report must not claim a discipline the host never had. The guard's rules are
written against droost's own events (a file write, a shell command, a tool
call, a stop, a subagent), with a translator per harness, so another shim is
a translator and its probe, not another guard.

## Codex

Codex runs a project's hooks before a tool call and refuses the call when a
hook exits 2 with a reason, which is how the guard has always answered. So
the guard that holds Claude Code holds Codex, and the four things a Codex
session could do unheld until 1.4.0 are refused as they are for Claude Code:

| What Codex could do | What refuses it now |
|---|---|
| Edit custom code with no run open | the `require_run` wall, on `apply_patch` and on the shell |
| Stop after a phase and never reach test or complete | the stop hold: the turn does not end mid-phase |
| Edit outside the phase it is in | the plan wall, on `apply_patch` and on the shell |
| Lower the preset, switch a gate off, waive a gate, run `bypass` | the protected paths and the operator's commands, kept from the agent's shell |

**What the guard does with Codex's calls.** Three things differ from Claude
Code's (checked against Codex 0.154's hook schema and source, and against a
live Codex 0.154 session, on 2026-12-10):

- **An edit is a patch.** `apply_patch` sends one string that can add,
  change, move and delete several files. The guard reads the files out of it
  and judges each as the Write or Edit it is, so one refused file refuses the
  patch. A patch it cannot read is refused.
- **A command runs only where the guard read it.** Codex's shell takes a
  working directory (`workdir`), and its models set one and do not `cd`.
  Codex 0.154 does not tell a hook that directory: the hook is handed the
  session's. Read from there, `rm run.json` with the state directory as its
  workdir names no file. So the guard hands every allowed command back to
  Codex with one line before it, which exits 97 anywhere but the directory
  the guard read the command from. A command that needs another directory
  carries its own `cd`, and the guard follows it: `cd droost/droost-workflow
  && rm run.json` is refused as `rm droost/droost-workflow/run.json` is.
  When Codex does hand the hook the call's directory (its source does), the
  guard reads the command from there and holds it there. Codex shows the
  command with that line in front. The call's sandbox and approval are
  Codex's and unchanged.
- **The patch program is not a shell command.** Codex puts `apply_patch` on
  its shell's PATH, and typed as a command it edits files with only the
  shell hook called. The guard refuses it there and says to use the
  `apply_patch` tool, where each file is judged.

A `codex` command that would start a second Codex without its hooks
(`--disable hooks`, `-c features.hooks=false`, `--ignore-user-config`, a
different `CODEX_HOME`) is the operator's, and refused from the agent's
shell.

**What the operator does, once.** Codex loads a project's hooks only when
the project is trusted, and runs each hook only after a person has reviewed
it. After `droost init`, open Codex in the project and run `/hooks`; review
them again whenever `init` changes one (it says so when it does). Nothing
droost writes can give that review for you, and Codex says nothing to an
agent it is not holding.

**How droost knows.** Every row the guard writes from a Codex hook says
`harness: codex`. `declare-tasks codex` answers with the run's enforcement:
the level the run asked for when `.codex/hooks.json` wires the guard and a
row from Codex is on record for the run, and `advisory` with what is missing
otherwise. The first row is written by the hook on that same command, so a
session whose hooks are live reads enforced from its first step.

**An operator's yes.** Codex has no question dialog the guard can record, so
an operator's command is approved the other way: they run it in a terminal
of their own.

**What is not held on Codex.** Codex's own documentation calls its tool
hooks a guardrail and not a complete boundary, and these are the gaps known
today:

- **Codex fails open.** A hook that cannot start, times out or exits with
  anything but 0 or 2 lets the call through. The guard turns its own crashes
  into a refusal; a guard that is missing (a clone before `composer
  install`, a worktree with no `vendor/`) refuses nothing. The run's record
  then holds no row from Codex, and status says advisory.
- **Tools the hooks do not see.** Codex's hosted tools (web search) raise no
  hook, and `js_repl`, off by default, can write a file the guard never
  reads as a patch.
- **Another hook that rewrites commands.** Codex keeps one rewrite per call,
  from the hook that finished last. A second PreToolUse hook on the shell
  that also rewrites the command can replace the guard's line, and the
  command then runs in whatever workdir it was given.
- **Subagents.** A seeker's ledger is marked `unverified` on Codex: the
  record of which subagent returned is Claude Code's.
- **The operator can switch hooks off**, for a session or for good. That is
  theirs to do, and a run made that way reads advisory.

## After the fact: `workflow:audit`

The guard refuses an unheld edit while it is being made, on a host whose
hooks are running. `droost workflow:audit --since=<commit>` asks the same
question afterwards, of the repository and the records, whatever host did
the work:

```
droost workflow:audit --since=$(git merge-base origin/main HEAD)
```

It lists every file of custom code changed since the commit (committed or
still in the working tree) and says, for each, whether the change belongs to
a completed run.

- **A run names a file** when it declared it (`declare-changes --files`; a
  declared directory covers what is under it) or when the guard's diary
  shows the run writing it.
- **A run completed** when its record says so. A run that failed, or was
  archived mid-phase by `reset --force`, covers nothing, and a file only
  such a run names is listed with that run.
- **A change is a run's** when the run began before the change and ended
  after the file's change before it: the run was open somewhere between the
  two. A change is a commit (at its author's time, which a rebase keeps) or
  the working tree's version (now). So a file a run finished last month and
  somebody edited by hand last week is listed, and work committed twice
  during one run is not.

A file whose last change is a run's that is still open is listed apart, as
in progress. The command exits 0 when every change is a completed run's and
1 when one is not, so a pipeline can hold a merge on it; `--json` prints the
same as data. It reads git, the run records, the event log, the guard's
diary and the evidence store, and writes none of them.

**What it cannot see.** The records hold which files a run named and when
the run was open, not the bytes it left. An edit made by hand after a run
ended, and committed in the same commit as that run's work, is one change
and reads as the run's. And `--since` has to be a commit the branch
descends from: for a branch, where it left the main line.

## The site's settings.php

By default the guard refuses the agent every write to
`sites/<site>/settings.php` and to the files it includes
(`settings.local.php`, `settings.ddev.php`, `settings.droost.php`, any
`settings.<name>.php`; F-199): they hold the database credentials and the
hash salt. It refuses from the editor, the shell (a redirect, `sed -i`,
`cp`, `rm`) and a `find` with an action, run or no run. `default.settings.php`
is core's template and is not held.

A project that edits settings.php as ordinary work says so in
`droost/droost.yml`:

```yaml
site_settings: agent    # operator (the default) | agent
```

| `site_settings` | `settings.php` | the files it includes |
|---|---|---|
| absent, or `operator` | refused | refused |
| `agent` | allowed, by every route | refused |
| anything else, or a `droost.yml` that does not parse | refused, and the refusal says why | refused |

`agent` opens the one file literally named `settings.php`. The files beside
it stay the operator's: they carry the local credentials, and
`settings.droost.php` is where the droost module's write gates are armed.
The refusal under the default names the setting, so nobody has to find it.

**The setting is the operator's.** `droost/droost.yml` is an ordinary file
between runs, so the guard holds this one key apart: a write to the file
that names `site_settings` is refused (the editor's content, a Codex patch,
the shell command that writes it), and once the file says
`site_settings: operator` the whole file is refused to the agent, run or no
run. Write `site_settings: operator` to pin it. This is a wall against the
obvious routes and not a signature: a copy of a file prepared elsewhere over
a `droost.yml` that does not have the key, or a `git checkout` of a branch
that carries it, names nothing the guard reads. The line shows in the diff,
where every lever is reviewed.

**What `agent` trusts the agent with.** settings.php can set anything the
files it includes can. An agent that may edit it can change the database
connection, the hash salt and the trusted hosts, and can write
`$settings['droost']['allow_destructive'] = TRUE;` there: the droost module
reads its write gates from `$settings['droost']` wherever it was set, so
that line arms them as `settings.droost.php` does. The guard does not read
what is written into settings.php. Set `agent` where the agent is trusted
with that and the change is reviewed in the diff; leave the default where it
is not.

**Session transcripts are protected (F-401).** A Claude Code session
transcript (`~/.claude/projects/**/*.jsonl`, or under `$CLAUDE_CONFIG_DIR`)
may be read by a project's gate for a result Claude Code recorded, such as a
background task's notification. The guard refuses writes to one from the
editor, the shell and interpreter code; reading stays free, and an agent's
memory notes beside the transcripts stay its own.
