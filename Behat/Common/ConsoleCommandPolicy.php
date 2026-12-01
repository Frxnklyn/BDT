<?php
namespace axenox\BDT\Behat\Common;

/**
 * Every command allow-list of the BDT - the single, tested definition of all of them.
 *
 * THE THREE LISTS AND THEIR USERS:
 * - rerunPatterns() / isAllowedByRerunConsole(): the Test Runs rerun console
 *   (Model/axenox.BDT.run/08_OBJECT_ACTION.json) - the run command and `Behat init`. RunScope::assertRerunnable()
 *   asks the same question at run start, so a run that could not be repeated is never started.
 * - featureConsolePatterns() / isAllowedByFeatureConsole(): the feature-files page console "test_cli"
 *   (Model/99_PAGE/axenox.bdt.feature-files.json) - additionally `Behat init --addApp=<alias>` and the dry run
 *   of one feature file.
 * - queuePatterns() / isAllowedByQueue(): the CLI task queue BEHAT_TASKS (Model/17_QUEUE.json) - the run
 *   command and `Behat init` (exact form), which the scheduled task runs before RunParallel.
 *
 * WHY FULL-MATCH WHITELISTS: core accepts a command as soon as ONE pattern gives a non-zero preg_match() on it -
 * a search, not a full match - and every queue command and every console command that is not
 * `vendor/bin/action` runs in a shell. So every pattern is anchored (`^...$`, flag `D`) and is a whitelist of
 * characters: a character nobody thought of is refused, not accepted. The queue matches after replacing `\`
 * with `/` (see QUOTE_CLOSE and isAllowedByQueue()).
 *
 * WHY ONE DEFINITION: all lists are built from the same character constants, and isBareValue() and
 * describeAllowedCharacters() derive from them too, so the consoles, the queue, the recorded rerun command and
 * the error message can never disagree. Do not write a second character list anywhere else.
 *
 * KEEP THE MODEL IN SYNC: each model file carries a JSON-escaped COPY of its list, because a model file cannot
 * reference a PHP constant. Whenever a constant here changes, update every copy and re-export the model;
 * ConsoleAllowListTest fails while a copy differs from its method.
 *
 * Full story (symptoms, causes, how to recognize a refusal): .github/troubleshooting/run-parallel-troubleshooting.md,
 * section "Consoles and the test queue only accept the BDT's own commands".
 */
final class ConsoleCommandPolicy
{
    /**
     * Characters of a BARE (unquoted) option value, as the inside of a regex character class.
     *
     * Letters of ANY script (`\p{L}`, which needs the pattern's `u` flag) and ASCII digits; `@` (tags),
     * `_ . - ,` (names, lists), `:` (Status::Ready), `/` and `\` (paths, either separator), `~` (tag
     * negation), `=` (a value that contains one) and `+` (a legal character of a tag). Deliberately absent:
     * whitespace and every character a shell acts on - `& | ^ < > ( ) ; $ ` plus quotes, `%`, `!` and `?`.
     *
     * WHY NO `?`: no option of the run actions needs it, and in a shell - which runs every queue command and
     * every console command that is not `vendor/bin/action` - `?` is a glob character that expands to
     * matching file names.
     *
     * WHY ANY LETTER AND NOT A-Z: this installation's tags and feature names are German (`@Flächensicherung`,
     * `@Alle_Maßnahmen_filter`); an ASCII-only class refused every such run at start and every such rerun.
     * No letter of any script is a shell or cmd metacharacter, so widening the letters adds no risk.
     *
     * Escapes inside the class: `\/` is a slash, `\\` a backslash and `\-` a literal hyphen (escaped so that
     * the characters after it cannot turn it into a range).
     */
    public const BARE_VALUE_CHARS = '\p{L}0-9@_.:\/\\\\,~=\-+';

    /**
     * What a QUOTED value may contain on top of a bare one: space and the boolean/grouping characters of a
     * tag expression - `&` `|` `(` `)`.
     *
     * RunScope::cliOption() puts a value in quotes exactly when isBareValue() refuses it, i.e. when it contains
     * any character outside BARE_VALUE_CHARS. Of the characters cmd acts on, only these extras are accepted
     * inside the quotes; `<`, `>` and `^` are not valid in a Behat tag expression and are refused on purpose.
     * Still forbidden inside quotes: `"` (would end the value), `%` and `!` (cmd expands
     * them even inside quotes), `;`, `$` and the backtick (live inside double quotes on POSIX shells), tab
     * and line breaks.
     */
    public const QUOTED_EXTRA_CHARS = ' &|()';

    /**
     * Characters of a QUOTED option value: a bare value's characters plus QUOTED_EXTRA_CHARS.
     *
     * Built from the bare definition so the two can never drift apart.
     */
    public const QUOTED_VALUE_CHARS = self::BARE_VALUE_CHARS . self::QUOTED_EXTRA_CHARS;

    /**
     * The closing double quote of a quoted value, as a regex fragment: a `"` that has neither a backslash
     * nor a slash right before it.
     *
     * WHY A BACKSLASH IS REFUSED: Symfony's StringInput (which executes a console `vendor/bin/action` command)
     * and a POSIX shell both read `\"` as an escaped quote, while a regex sees the end of the value - the two
     * would disagree about where the value stops.
     *
     * WHY A SLASH IS REFUSED TOO: the queue matches AFTER replacing every `\` with `/`
     * (CliTaskQueue::assertCommandAllowed()) but executes the original. `--a="x\" --b=" & whoami & "` is
     * matched as `--a="x/" --b=" & whoami & "` - two harmless quoted values - while a POSIX shell reads `\"`
     * as an escaped quote, so `x" --b=` becomes one value and `& whoami &` runs. Refusing the slash as well is
     * the only way a pattern can see the backslash on the queue. A value that would end in a separator is a
     * folder path; RunScope::describeInvocation() strips that separator before recording.
     *
     * Escapes: in the regex the class is `[\\/]` - an escaped backslash and a slash (`#` is the delimiter).
     */
    private const QUOTE_CLOSE = '(?<![\\\\/])"';

    /**
     * One ` --name=value` option of a run action: `NAME` is `[a-z][a-z0-9_-]*`, `VALUE` either a double-quoted
     * string of QUOTED_VALUE_CHARS (possibly empty, closed by QUOTE_CLOSE) or one or more BARE_VALUE_CHARS.
     *
     * WHY A SEPARATE FRAGMENT: it is the only variable part of RUN_ACTION_PATTERN, and naming it keeps that
     * pattern readable without a second definition of the value syntax.
     */
    private const RUN_OPTION = ' --[a-z][a-z0-9_-]*=(?:"[' . self::QUOTED_VALUE_CHARS . ']*' . self::QUOTE_CLOSE
        . '|[' . self::BARE_VALUE_CHARS . ']+)';

    /**
     * A recorded run command: `vendor/bin/action axenox.BDT:RunTest|RunParallel` followed only by
     * ` --name=value` options.
     *
     * Parts, in order:
     * - `#...#iDu`: delimiter `#` (it appears nowhere in the pattern); `i` because the console matches
     *   case-insensitively on Windows paths; `D` so that `$` does not accept a trailing line break; `u` so the
     *   subject is read as UTF-8 and `\p{L}` matches whole letters such as `ä` - without it the class would
     *   test single bytes. A subject that is not valid UTF-8 makes preg_match() fail, which both this class
     *   and the console treat as "not allowed".
     * - `^vendor[/\\]bin[/\\]action `: the executable, with either separator (the console converts `/` to the
     *   platform separator before execution; the scheduler writes `vendor\bin\action`, which the queue
     *   matches as `vendor/bin/action`).
     * - `axenox\.BDT:(?:RunTest|RunParallel)`: exactly these two actions - nothing else the console could
     *   reach, no suffix (`RunTestX` fails because the next character must be a space or the end).
     * - `(?: --NAME=VALUE)*` (RUN_OPTION): zero or more options, each introduced by exactly ONE space. `NAME`
     *   is `[a-z][a-z0-9_-]*`. `VALUE` is either a double-quoted string or one or more BARE_VALUE_CHARS.
     * - `"[QUOTED_VALUE_CHARS]*(?<![\\/])"`: the quoted form, possibly empty, closed by QUOTE_CLOSE - neither a
     *   backslash nor a slash may stand right before the closing quote (see QUOTE_CLOSE for why).
     * - `$`: nothing may follow, so an unquoted `& whoami` after a value has nowhere to match.
     */
    public const RUN_ACTION_PATTERN = '#^vendor[/\\\\]bin[/\\\\]action axenox\.BDT:(?:RunTest|RunParallel)'
        . '(?:' . self::RUN_OPTION . ')*$#iDu';

    /**
     * The console's start command: `Behat init`, as an exact command without options.
     *
     * WHY ALLOWED AT ALL: both consoles and the scheduled task (through the BEHAT_TASKS queue) run it first, so
     * the root behat.yml exists before a run (the actions do not run init themselves). WHY EXACT: init rewrites
     * the root configuration; no option or trailing text is needed or accepted - which is also what makes it
     * safe in the queue's shell: the pattern contains no character a shell acts on and `$` with `D` refuses
     * anything appended.
     */
    public const BEHAT_INIT_PATTERN = '#^vendor[/\\\\]bin[/\\\\]action axenox\.BDT:Behat init$#iD';

    /**
     * The feature-files console's "Add app" command: `Behat init --addApp=<app alias>`, nothing else.
     *
     * WHY THIS ONE FORM: the Behat action reads the operation as its positional argument and `addApp` as an
     * option. With `init` it initializes and then includes the app; without an operation it only includes
     * the app; `addApp=x` without dashes is just an unknown operation and does nothing. The preset uses the
     * init form, so exactly that one is allowed - one command, one way to write it.
     *
     * WHY THE ALIAS IS SO NARROW: `[a-z0-9_]+(?:\.[a-z0-9_]+)+` (case-insensitive) is the shape of an app
     * alias - at least two dot-separated parts of letters, digits and `_`. Nothing that a shell or StringInput
     * would act on can appear in it, so it needs no quotes.
     */
    public const BEHAT_ADD_APP_PATTERN = '#^vendor[/\\\\]bin[/\\\\]action axenox\.BDT:Behat init'
        . ' --addApp=[a-z0-9_]+(?:\.[a-z0-9_]+)+$#iD';

    /**
     * A regex lookahead that refuses a `..` path segment anywhere in a quoted path: a `/` or `\` followed by
     * exactly `..` and then another separator or the closing quote.
     *
     * WHY: the dry-run path must stay below `vendor`. `vendor/../x.feature` would let the console parse any
     * `.feature` file outside it. Only a WHOLE segment `..` is refused - dots inside a name (`a..b`) are
     * harmless. The path starts with `vendor` and a separator, so every segment after it is preceded by one;
     * `[^"]*` cannot run past the closing quote because a quoted value contains no `"`.
     */
    private const NO_PARENT_SEGMENT = '(?![^"]*[/\\\\]\.\.[/\\\\"])';

    /**
     * The feature-files console's "Validate file" command: `vendor/bin/behat "vendor/<path>.feature" --colors
     * --dry-run`.
     *
     * WHY SO STRICT: this is NOT a `vendor/bin/action` command, so the console runs it through a SHELL. The
     * path therefore always stands in double quotes, may contain only QUOTED_VALUE_CHARS (either separator),
     * must start with `vendor`, may not contain a `..` segment (NO_PARENT_SEGMENT) and must end in `.feature`.
     * The options are fixed: a free option list would let `--init`, `--config` or `--out` write files.
     *
     * WHY A PLAIN CLOSING QUOTE AND NOT QUOTE_CLOSE: the character before it is always the `e` of `.feature`,
     * so a lookbehind for a separator could never fail there and would only suggest a check that does not
     * happen.
     *
     * WHY CASE-SENSITIVE (no `i`): Linux file names are case-sensitive, so `vendor/bin/Behat` does not exist
     * there; refusing that spelling surfaces the mistake on Windows as well instead of on the first Linux host.
     * `u` makes `\p{L}` match whole letters such as `ä`, `D` keeps `$` from accepting a trailing line break.
     */
    public const BEHAT_DRY_RUN_PATTERN = '#^vendor[/\\\\]bin[/\\\\]behat "' . self::NO_PARENT_SEGMENT
        . 'vendor[/\\\\][' . self::QUOTED_VALUE_CHARS . ']*\.feature" --colors --dry-run$#Du';

    /**
     * Returns the patterns of the Test Runs rerun console, in the order of its allowed_commands.
     *
     * WHY A LIST: it is what the facade iterates, and the model copy has the same shape.
     *
     * @return string[]
     */
    public static function rerunPatterns(): array
    {
        return [self::RUN_ACTION_PATTERN, self::BEHAT_INIT_PATTERN];
    }

    /**
     * Returns the patterns of the feature-files page console "test_cli", in the order of its allowed_commands.
     *
     * WHY A SEPARATE LIST: that console has buttons and presets the rerun console does not have (validate a
     * file, add an app); it allows exactly the commands those buttons and presets produce - nothing else, so
     * the page never offers a general command line.
     *
     * @return string[]
     */
    public static function featureConsolePatterns(): array
    {
        return [self::RUN_ACTION_PATTERN, self::BEHAT_INIT_PATTERN, self::BEHAT_ADD_APP_PATTERN, self::BEHAT_DRY_RUN_PATTERN];
    }

    /**
     * Returns the patterns of the CLI task queue BEHAT_TASKS, in the order of its allowed_commands.
     *
     * WHY THE RUN ACTIONS AND INIT ONLY: the queue exists for scheduled RunTest / RunParallel runs, and the
     * scheduled task runs `Behat init` before them, because the actions do not create the root behat.yml
     * themselves and a server must not depend on someone having run init by hand. Everything the queue runs
     * goes through a shell, so nothing beyond these two exact forms is allowed - in particular not init with
     * options (`--addApp` changes the installation's configuration and has no scheduled use).
     *
     * @return string[]
     */
    public static function queuePatterns(): array
    {
        return [self::RUN_ACTION_PATTERN, self::BEHAT_INIT_PATTERN];
    }

    /**
     * Decides a command exactly the way the Test Runs rerun console does: allowed when any rerun pattern
     * matches.
     *
     * WHY IT MIRRORS THE FACADE INSTEAD OF BEING A SECOND CHECK: the point is that the tests and the actions
     * ask the decision the console really makes - a stricter private rule here would test something nobody
     * runs. RunScope::assertRerunnable() relies on this meaning.
     *
     * WHY THE CONSOLE IS IN THE NAME: three lists live in this class; a bare isAllowed() did not say which
     * one it asks, and a caller could easily ask the wrong one.
     *
     * @param string $command The command as the browser sends it
     */
    public static function isAllowedByRerunConsole(string $command): bool
    {
        return self::matchesAny(self::rerunPatterns(), $command);
    }

    /**
     * Decides a command exactly the way the feature-files page console does.
     *
     * WHY: the tests must ask the decision that console really makes about its own buttons and presets.
     *
     * @param string $command The command as the browser sends it
     */
    public static function isAllowedByFeatureConsole(string $command): bool
    {
        return self::matchesAny(self::featureConsolePatterns(), $command);
    }

    /**
     * Decides a command exactly the way CliTaskQueue::assertCommandAllowed() does for BEHAT_TASKS: every `\`
     * is replaced by `/` before matching.
     *
     * WHY THE NORMALIZATION IS REPEATED HERE: the queue matches the normalized string but executes the
     * original. A check on the original would pass or refuse things the queue decides differently - the
     * backslash-quote bypass described at QUOTE_CLOSE is only visible on the normalized form.
     *
     * @param string $command The command as stored in the queued task
     */
    public static function isAllowedByQueue(string $command): bool
    {
        return self::matchesAny(self::queuePatterns(), str_replace('\\', '/', $command));
    }

    /**
     * Tells whether ANY of the patterns matches the subject - the rule both core executors apply.
     *
     * WHY ONE MATCHER: the three public deciders differ only in their list and subject; a loop per decider
     * would be three copies of the rule that could drift. preg_match() returning false (e.g. invalid UTF-8)
     * counts as "not allowed", as it does in core.
     *
     * @param string[] $patterns
     * @param string   $subject
     */
    private static function matchesAny(array $patterns, string $subject): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $subject) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Tells whether a value may stand BARE (unquoted) in a recorded command, i.e. consists only of
     * BARE_VALUE_CHARS.
     *
     * WHY IT LIVES HERE: RunScope::cliOption() needs exactly this decision to choose between `--x=value` and
     * `--x="value"`. Deciding it from the same constant the allow-list uses means the recorder can never
     * leave a value bare that the console then refuses as bare. A subject that is not valid UTF-8 makes
     * preg_match() fail and is reported as not bare (the quoted form is then refused by the console as well).
     *
     * @param string $value Option value without quotes
     */
    public static function isBareValue(string $value): bool
    {
        return preg_match('#^[' . self::BARE_VALUE_CHARS . ']+$#Du', $value) === 1;
    }

    /**
     * Describes the accepted value characters in words, for error messages.
     *
     * WHY DERIVED FROM THE CONSTANTS: a message that spelled the list out by hand would be a second copy of
     * it, and the first change to the pattern would leave the message promising characters the console then
     * refuses. The ranges are dropped and the regex escapes removed, which leaves the literal characters. The
     * QUOTE_CLOSE rule is named too: without it a refused value ending in a separator would look as if it
     * only used allowed characters.
     */
    public static function describeAllowedCharacters(): string
    {
        $bare = stripslashes(str_replace('\p{L}0-9', '', self::BARE_VALUE_CHARS));
        return 'letters (any script, e.g. ä ö ü ß), digits and the characters [' . $bare . '] - in a value that gets double quotes '
            . '(it contains whitespace, & | ( ) ...) additionally space and [' . trim(self::QUOTED_EXTRA_CHARS) . '], '
            . 'and such a value may not end in / or \\';
    }
}
