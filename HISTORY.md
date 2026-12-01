# Release history

## in development

Big points

- The web consoles and the scheduled test queue `BEHAT_TASKS` only run the BDT's own commands. Each
  accepted command is checked as a whole against a fixed list, so nothing can be appended to it.
- The scheduled test task runs `vendor\bin\action axenox.BDT:Behat init` before RunParallel, so every
  server has an up-to-date root `behat.yml`. The `BEHAT_TASKS` queue accepts exactly this command (no
  options); before, it refused it and the scheduled run did not start.
- Browsers are named definitions in `BROWSER.DEFINITIONS`, selected per run with `--browser` (default:
  `BROWSER.DEFAULT`).
- The unused `environment_vars.CHROME_API_URL` was removed from the configuration of the
  `BEHAT_TASKS` queue. Nothing read it.
- The RunParallel startup banner (console, final message and run log) names the lanes' browser in a line
  `Browser:  <description>, lanes on ports X-Y` (e.g. `Browser:  local Chrome, headless, lanes on ports
  9251-9300`); before, the same value stood in a line labelled `Chrome:`. Anything that parses the banner
  must look for `Browser:`.
- RunTest checks the configured browser executable before it reserves a port: a path that is not a file
  stops the run with `Browser executable is not a file: ...` under its run UID, the same message RunParallel
  gives before its run row. Before, the bad path surfaced only as a launch failure inside the Behat output.

BREAKING changes

- **RunTest / RunParallel options `--chrome_path`, `--chrome_endpoint` and `--base_url` were removed.**
  A browser is now a named definition in `BROWSER.DEFINITIONS` and is selected with `--browser=<name>`,
  or by `BROWSER.DEFAULT` when `--browser` is not given. Scheduler tasks and saved commands that still
  use a removed option fail with `The "--chrome_endpoint" option does not exist.` (or `--chrome_path`,
  `--base_url`).
  **Migration:** add a definition for the browser to `BROWSER.DEFINITIONS` (local Chrome with its
  `executable`, or a remote browser with `endpoint` and `base_url` - see
  [Setting up Chrome for testing](Docs/Setup/Setting_up_Chrome_for_testing.md)) and replace the removed
  options with `--browser=<name>`.
- **The feature-files console and the `BEHAT_TASKS` queue only accept the BDT's own commands.**
  Accepted forms, per consumer (either slash in `vendor/bin/...`):
  - **Rerun console** (Test Runs page):
    `vendor/bin/action axenox.BDT:RunTest|RunParallel --name=value ...` and
    `vendor/bin/action axenox.BDT:Behat init`.
  - **Feature-files console** ("Edit features" page): the two forms above, plus
    `vendor/bin/action axenox.BDT:Behat init --addApp=<app alias>` (e.g. `my.APP`) and
    `vendor/bin/behat "vendor/<path>.feature" --colors --dry-run` (path in double quotes, no `..` folder).
  - **Queue `BEHAT_TASKS`**: `vendor/bin/action axenox.BDT:RunTest|RunParallel --name=value ...` and
    `vendor/bin/action axenox.BDT:Behat init` (exact form, no options; the scheduled task runs it before
    RunParallel so the root `behat.yml` exists on every server).

  A value may contain letters (also umlauts), digits and `@ _ . : / \ , ~ = - +`; in double quotes
  additionally space, `&`, `|`, `(` and `)`.

  Now refused: any other command, and any other `vendor/bin/action` command; `git`; `whoami`; a direct
  `behat` call other than the dry-run form above (e.g. `vendor/bin/behat --init`, or `vendor/bin/Behat`
  with a capital B); `?` in a value; a quoted value ending in `/` or `\`; `"`, `%`, `!`, `;`, `$`, a
  backtick, `<`, `>`, `^` in a value; chained commands (`&`, `&&`, `|`, `;`, a line break after the
  command). A console answers `Command not allowed!`; the queue fails the task with
  `Command "..." not allowed in CLI queue "axenox.BDT.BEHAT_TASKS"!`.
  **Migration for scheduler tasks routed to `BEHAT_TASKS`:** one command per entry of `commands`, in
  exactly the form `vendor\bin\action axenox.BDT:RunTest|RunParallel --name=value ...` (put a value with
  spaces or `&&`/`||` in double quotes, e.g. `--tags="@A && @B"`) or `vendor\bin\action axenox.BDT:Behat init`.
  Anything else must move to its own
  queue. Old recorded commands on the Test Runs page that contain `?` or a removed option cannot be rerun
  from the console; start such a run again with a corrected command.
