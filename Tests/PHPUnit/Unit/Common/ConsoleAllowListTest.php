<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\Common;

use axenox\BDT\Behat\Common\ConsoleCommandPolicy;
use axenox\BDT\Behat\Common\RunScope;
use axenox\BDT\Exceptions\RunConstraintException;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\StringDataType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins every BDT command allow-list (ConsoleCommandPolicy), its three model copies and its use at run start.
 *
 * WHY: the consoles and the BEHAT_TASKS queue run a command when ONE allowed_commands pattern matches it with
 * preg_match() - a search, not a full match. Only console commands containing `vendor/bin/action` run
 * in-process; every other console command and EVERY queue command runs in a shell, and the queue matches after
 * replacing `\` with `/`. The patterns are the only barrier between a browser or a queued task and the command
 * line of the web server account, so every character class and every anchor is pinned here, including the
 * characters that are only dangerous on POSIX shells (`$`, backtick) because the BDT also runs on Linux. The
 * reverse direction matters as much: the commands the pages offer (buttons, presets) and the commands the
 * actions record and the scheduler queues must pass - otherwise a legitimate run would be refused.
 */
class ConsoleAllowListTest extends TestCase
{
    private const SAMPLE_PATH = 'my/app/Tests/Behat/Features/Flurstücke Übersicht.feature';

    private const SAMPLE_PATH_BACKSLASHES = 'my\\app\\Tests\\Behat\\Features\\Flurstücke Übersicht.feature';

    private const SAMPLE_PATH_SIMPLE = 'my/app/Tests/Behat/Features/Example.feature';

    private const RERUN_CONSOLE_FILE = ['axenox.BDT.run', '08_OBJECT_ACTION.json'];

    private const FEATURE_PAGE_FILE = ['99_PAGE', 'axenox.bdt.feature-files.json'];

    private const QUEUE_FILE = ['17_QUEUE.json'];

    private const SCHEDULER_FILE = ['18_SCHEDULER.json'];

    /**
     * Builds a RunScope on a real, unstarted workbench.
     *
     * WHY: the tests must judge the command describeInvocation() really records, and RunScope only needs the
     * vendor folder to shorten a feature path - neither a database nor a persisted metamodel - so a real
     * workbench is cheaper and more honest than a stub.
     */
    private function scope(): RunScope
    {
        return new RunScope(new Workbench([
            'SERVER.INSTALLATION_NAME' => 'bdt-rerun-policy-unit-test',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]));
    }

    /**
     * Legitimate rerun commands - the forms the actions record and testers type - must pass the rerun console.
     */
    #[DataProvider('allowedCommands')]
    public function testRerunCommandsAreAllowed(string $command): void
    {
        $this->assertTrue(ConsoleCommandPolicy::isAllowedByRerunConsole($command), 'Must be allowed: ' . $command);
    }

    /**
     * Commands the rerun console must accept.
     *
     * WHY THIS SPREAD: every value syntax (bare, quoted, empty options, umlauts, either separator) is a
     * separate branch of the pattern; a tightening that breaks one of them would refuse real reruns.
     */
    public static function allowedCommands(): array
    {
        return [
            'quoted tag expression' => ['vendor/bin/action axenox.BDT:RunTest --tags="@Foo&&@Bar"'],
            'quoted negation and grouping' => ['vendor/bin/action axenox.BDT:RunTest --tags="~@Foo&&(@Bar||@Baz)"'],
            'suite and feature' => ['vendor/bin/action axenox.BDT:RunParallel --suite=my.APP --feature=vendor/my/app/Tests/Behat/Features/Example.feature'],
            'no options' => ['vendor/bin/action axenox.BDT:RunTest'],
            'quoted value with whitespace and bare path' => ['vendor/bin/action axenox.BDT:RunTest --tags="@Foo @Bar" --feature=vendor/my/app/Example.feature'],
            'bare tag with namespace colons' => ['vendor/bin/action axenox.BDT:RunTest --tags=@Group::Name'],
            'quoted value with an equals sign and ampersand' => ['vendor/bin/action axenox.BDT:RunTest --tags="@Foo=1&y=2"'],
            'browser name' => ['vendor/bin/action axenox.BDT:RunParallel --tags=@Foo --browser=azure-chrome'],
            'bare tag with a plus' => ['vendor/bin/action axenox.BDT:RunTest --tags=@Foo+Bar'],
            'quoted tag with a plus' => ['vendor/bin/action axenox.BDT:RunTest --tags="@Foo+Bar && @Baz"'],
            'bare tag with umlauts and sharp s' => ['vendor/bin/action axenox.BDT:RunTest --tags=@Flächen_Maßnahmen'],
            'quoted tag expression with umlauts' => ['vendor/bin/action axenox.BDT:RunTest --tags="@Übersicht && ~@Größe"'],
            'feature path with umlauts' => ['vendor/bin/action axenox.BDT:RunParallel --feature=vendor/my/app/Tests/Behat/Features/Flurstücke_Übersicht.feature'],
            'backslash separators' => ['vendor\\bin\\action axenox.BDT:RunTest --feature=vendor\\my\\app\\Example.feature'],
            'behat init, forward slashes' => ['vendor/bin/action axenox.BDT:Behat init'],
            'behat init, backslashes' => ['vendor\\bin\\action axenox.BDT:Behat init'],
        ];
    }

    /**
     * Injected, foreign and malformed commands must be refused by the rerun console.
     */
    #[DataProvider('refusedCommands')]
    public function testInjectedOrForeignCommandsAreRefused(string $command): void
    {
        $this->assertFalse(ConsoleCommandPolicy::isAllowedByRerunConsole($command), 'Must be refused: ' . json_encode($command));
    }

    /**
     * Commands the rerun console must refuse.
     *
     * WHY CHARACTER BY CHARACTER: each case pins one character or anchor of the pattern, bare and quoted,
     * so a widened class shows up as exactly the case it reopens.
     */
    public static function refusedCommands(): array
    {
        $run = 'vendor/bin/action axenox.BDT:RunTest ';
        return [
            'foreign command mentioning action' => ['whoami & echo action'],
            'unquoted & after a bare value' => [$run . '--tags=x & whoami'],
            'unquoted &&' => [$run . '--tags=x && whoami'],
            'unquoted pipe' => [$run . '--tags=x | whoami'],
            'unquoted redirect' => [$run . '--tags=x > out.txt'],
            'unquoted caret' => [$run . '--tags=a^b'],
            'unquoted & inside a bare value' => [$run . '--tags=a&b'],
            'unquoted parentheses' => [$run . '--tags=(a)'],
            'unquoted semicolon' => [$run . '--tags=a;whoami'],
            'unquoted dollar' => [$run . '--tags=$HOME'],
            'unquoted command substitution' => [$run . '--tags=$(whoami)'],
            'unquoted backtick' => [$run . '--tags=`whoami`'],
            '& after a closed quote' => [$run . '--tags="a" & whoami'],
            '& glued to a closed quote' => [$run . '--tags="a"& whoami'],
            '& after the second quoted option' => [$run . '--tags="a" --x="b" & whoami'],
            'dollar inside quotes' => [$run . '--tags="$HOME"'],
            'command substitution inside quotes' => [$run . '--tags="$(whoami)"'],
            'backtick inside quotes' => [$run . '--tags="`whoami`"'],
            'semicolon inside quotes' => [$run . '--tags="a;whoami"'],
            'redirect inside quotes' => [$run . '--tags="a>out.txt"'],
            'caret inside quotes' => [$run . '--tags="a^b"'],
            'percent expansion, bare' => [$run . '--tags=%PATH%'],
            'percent expansion, quoted' => [$run . '--tags="a%b"'],
            'delayed expansion' => [$run . '--tags=!x'],
            'delayed expansion, quoted' => [$run . '--tags="a!b"'],
            'quote inside a bare value' => [$run . '--tags=a"b'],
            'backslash before the closing quote' => [$run . '--tags="a\\"'],
            'slash before the closing quote' => [$run . '--tags="a b/"'],
            'question mark in a bare value' => [$run . '--tags=@Foo?'],
            'question mark in a quoted value' => [$run . '--tags="@Foo && @Bar?"'],
            'newline after the command' => [$run . "--tags=x\nwhoami"],
            'newline inside a quoted value' => [$run . "--tags=\"x\n\""],
            'tab inside a quoted value' => [$run . "--tags=\"x\ty\""],
            'invalid UTF-8 byte' => [$run . "--tags=@a\xC3"],
            'another action' => ['vendor/bin/action exface.Core:ShowObjectDialog'],
            'action name with a suffix' => ['vendor/bin/action axenox.BDT:RunTestX'],
            'behat init with options' => ['vendor/bin/action axenox.BDT:Behat init --x=1'],
            'another Behat action' => ['vendor/bin/action axenox.BDT:Behat run'],
            'prefix before the command' => ['whoami vendor/bin/action axenox.BDT:RunTest'],
            'option without a value' => [$run . '--tags'],
            'double space' => ['vendor/bin/action axenox.BDT:RunTest  --tags=x'],
            'trailing space' => [$run . '--tags=x '],
            'plain behat call' => ['behat --tags=x'],
        ];
    }

    /**
     * What the actions record must be accepted by the console that replays it - otherwise a legitimate
     * rerun would be refused. Typical tag expressions exercise every quoting case of RunScope::cliOption():
     * `&&`, `||`, whitespace, parentheses, `~` negation, `,` and `+`.
     */
    #[DataProvider('recordedTagExpressions')]
    public function testCommandsRecordedByTheActionsPassTheAllowList(string $tags): void
    {
        $command = $this->scope()->describeInvocation('axenox.BDT:RunTest', $tags, null, null);

        $this->assertTrue(ConsoleCommandPolicy::isAllowedByRerunConsole($command), 'Recorded command refused: ' . $command);
    }

    /**
     * Tag expressions as testers write them.
     *
     * WHY: each one hits a different quoting decision of RunScope::cliOption(); a recorder/allow-list mismatch
     * shows up as the expression that no longer round-trips.
     */
    public static function recordedTagExpressions(): array
    {
        return [
            'single tag' => ['@Foo'],
            'namespaced tag' => ['@Group::Name'],
            'AND' => ['@Foo&&@Bar'],
            'AND with whitespace' => ['@Foo && @Bar'],
            'OR' => ['@Foo||@Bar'],
            'parentheses' => ['@Foo && (@Bar || @Baz)'],
            'negation' => ['~@Foo'],
            'negation with AND' => ['@Foo&&~@Bar'],
            'comma list' => ['@Foo,@Bar'],
            'plus' => ['@Foo+Bar'],
            'plus inside a grouped expression' => ['(@Foo+Bar || ~@Baz), @Qux'],
            'umlauts and sharp s' => ['@Flächen_Maßnahmen'],
            'umlauts in a grouped expression' => ['@Übersicht && (~@Größe || @Öffnen)'],
        ];
    }

    /**
     * Every recorded option, with representative values, passes: suite, feature, and --browser, the only
     * option the actions record besides the scope selectors.
     */
    #[DataProvider('recordedOptionSets')]
    public function testEveryRecordedOptionPassesTheAllowList(string $action, ?string $tags, ?string $feature, ?string $suite, array $extra): void
    {
        $scope = $this->scope();
        $command = $scope->describeInvocation($action, $tags, $feature, $suite, $extra);

        $this->assertTrue(ConsoleCommandPolicy::isAllowedByRerunConsole($command), 'Recorded command refused: ' . $command);
        // The start-time check is the same decision, so it must not object either.
        $scope->assertRerunnable($action, $tags, $feature, $suite, $extra);
    }

    /**
     * Option combinations the actions record.
     *
     * WHY: the recorder concatenates options; a combination (quoted next to bare, an absolute Windows path, a
     * browser name) can fail where each option alone passes.
     */
    public static function recordedOptionSets(): array
    {
        $feature = 'vendor/my/app/Tests/Behat/Features/Example.feature';
        return [
            'RunParallel: suite' => ['axenox.BDT:RunParallel', null, null, 'my.APP', []],
            'RunParallel: feature and suite' => ['axenox.BDT:RunParallel', null, $feature, 'my.APP', []],
            'RunParallel: tags and feature' => ['axenox.BDT:RunParallel', '@Foo && ~@Bar', $feature, null, []],
            'RunTest: all selectors' => ['axenox.BDT:RunTest', '@Foo+Bar,@Baz', $feature, 'my.APP', []],
            'RunTest: browser' => ['axenox.BDT:RunTest', '@Foo', null, null, ['browser' => 'azure-chrome']],
            'RunParallel: browser' => ['axenox.BDT:RunParallel', '@Foo', null, null, ['browser' => 'local_chrome-2']],
            'RunTest: feature path with spaces and parentheses' => ['axenox.BDT:RunTest', null, 'C:\\Program Files (x86)\\my app\\Example.feature', null, []],
            'RunTest: tag and feature path with umlauts' => ['axenox.BDT:RunTest', '@Flächen_Maßnahmen', 'vendor/my/app/Tests/Behat/Features/Flurstücke_Übersicht.feature', null, []],
        ];
    }

    /**
     * Any value the console would refuse on a rerun is refused when the run is STARTED, with a message that
     * names the option - so a run that could not be repeated is never started. It is a RunConstraintException,
     * so the web console shows it as NOT RUN instead of a stack trace.
     */
    #[DataProvider('unrerunnableValues')]
    public function testAValueTheConsoleWouldRefuseIsRefusedAtStart(string $option, string $value): void
    {
        $scope = $this->scope();
        $tags = $option === 'tags' ? $value : null;
        $feature = $option === 'feature' ? $value : null;
        $suite = $option === 'suite' ? $value : null;
        $extra = in_array($option, ['tags', 'feature', 'suite'], true) ? [] : [$option => $value];

        // Sanity: the console really would refuse the recorded command.
        $this->assertFalse(ConsoleCommandPolicy::isAllowedByRerunConsole($scope->describeInvocation('axenox.BDT:RunTest', $tags, $feature, $suite, $extra)));

        try {
            $scope->assertRerunnable('axenox.BDT:RunTest', $tags, $feature, $suite, $extra);
            $this->fail('A value the console refuses must be refused at start: --' . $option . '=' . json_encode($value));
        } catch (RunConstraintException $e) {
            $this->assertStringContainsString('--' . $option . ' value', $e->getMessage());
            $this->assertStringContainsString('cannot be re-run from the Test Runs console', $e->getMessage());
            $this->assertStringContainsString('letters (any script', $e->getMessage());
        }
    }

    /**
     * Every option with every character the console refuses.
     *
     * WHY THE CROSS PRODUCT: the culprit search in assertRerunnable() must name the right option for each
     * character; a single option per character would not show a culprit attributed to the wrong option.
     */
    public static function unrerunnableValues(): array
    {
        $templates = [
            'tags' => '@a%s@b',
            'suite' => 'my%sAPP',
            'feature' => 'vendor/my/app/Ex%s.feature',
            'browser' => 'azure%schrome'
        ];
        $characters = [
            'semicolon' => ';', 'dollar' => '$', 'backtick' => '`', 'double quote' => '"', 'percent' => '%',
            'exclamation mark' => '!', 'less-than' => '<', 'greater-than' => '>', 'caret' => '^',
            'newline' => "\n", 'tab' => "\t", 'question mark' => '?'
        ];
        $cases = [];
        foreach ($templates as $option => $template) {
            foreach ($characters as $label => $char) {
                $cases[$option . ' with ' . $label] = [$option, sprintf($template, $char)];
            }
        }
        return $cases;
    }

    /**
     * The message lists the allowed characters, and it is derived from the policy constants - so it can only
     * mention characters the console really accepts.
     */
    public function testTheDescriptionListsTheCharactersTheConsoleAccepts(): void
    {
        $description = ConsoleCommandPolicy::describeAllowedCharacters();

        foreach (['+', '@', '~', ':', '&', '|', '(', ')', 'ä', 'may not end in / or \\'] as $char) {
            $this->assertStringContainsString($char, $description);
        }
        foreach (['"', '%', '!', ';', '$', '`', '?'] as $char) {
            $this->assertStringNotContainsString($char, $description);
        }
    }

    /**
     * Each model copy of an allow-list must equal its PHP definition.
     *
     * A model file cannot reference a PHP constant, so it carries a copy; a hand-edited constant that was not
     * copied would leave a console or the queue on the OLD patterns - refusing legitimate commands, or
     * accepting what the PHP side forbids. This compares each copy with its method; it does not freeze the
     * model.
     */
    #[DataProvider('modelCopies')]
    public function testTheModelCopyOfTheAllowListEqualsThePolicy(string $location, array $expected): void
    {
        $actual = match ($location) {
            'rerun console' => $this->findConsole($this->readModel(self::RERUN_CONSOLE_FILE))['allowed_commands'] ?? null,
            'feature-files console' => $this->findConsole($this->readModel(self::FEATURE_PAGE_FILE))['allowed_commands'] ?? null,
            'queue' => $this->behatTasksQueueConfig()['allowed_commands'] ?? null,
        };

        $this->assertSame(
            $expected,
            $actual,
            'Update allowed_commands of the ' . $location . ' from ConsoleCommandPolicy and re-export the model.'
        );
    }

    /**
     * The three model copies and the method each must equal.
     *
     * WHY A PROVIDER: a failure names the file whose copy is stale, instead of stopping at the first one.
     */
    public static function modelCopies(): array
    {
        return [
            'Model/axenox.BDT.run/08_OBJECT_ACTION.json' => ['rerun console', ConsoleCommandPolicy::rerunPatterns()],
            'Model/99_PAGE/axenox.bdt.feature-files.json' => ['feature-files console', ConsoleCommandPolicy::featureConsolePatterns()],
            'Model/17_QUEUE.json' => ['queue', ConsoleCommandPolicy::queuePatterns()],
        ];
    }

    /**
     * Every command the feature-files page offers - its start command, its presets (also the ones commented
     * out in the UXON, so uncommenting one cannot bring back a refused command) and its run_command buttons -
     * must pass its own console once the placeholders are filled in.
     *
     * The buttons go through the same steps as in production: CallWidgetFunction::setFunction() splits the
     * arguments at commas, EuiConsole::buildJsCallFunction() trims whitespace and then every `"` from both
     * ends, the browser replaces the [#...#] placeholders and WebConsoleFacade::performCommand() trims again
     * before matching. That is why the "Run file" button keeps a space after its closing quote: without it the
     * quote-trim would eat the quote that closes --feature.
     */
    public function testEveryCommandTheFeatureFilesPageOffersIsAllowed(): void
    {
        $console = $this->findConsole($this->readModel(self::FEATURE_PAGE_FILE));
        $this->assertNotNull($console, 'The feature-files page must contain the console widget "test_cli"');

        $commands = [];
        foreach ($console['start_commands'] ?? [] as $command) {
            $commands['start command ' . $command] = $command;
        }
        foreach ($console['command_presets'] ?? [] as $preset) {
            foreach ($preset['commands'] ?? [] as $i => $command) {
                $commands['preset "' . $preset['caption'] . '" #' . $i] = $this->fillPresetPlaceholders($command);
            }
        }
        $buttons = $this->findRunCommandFunctions($this->readModel(self::FEATURE_PAGE_FILE));
        $this->assertNotEmpty($buttons, 'The feature-files page must have run_command buttons');
        foreach ($buttons as $caption => $function) {
            foreach ([self::SAMPLE_PATH, self::SAMPLE_PATH_BACKSLASHES, self::SAMPLE_PATH_SIMPLE] as $i => $path) {
                $commands['button "' . $caption . '" #' . $i] = $this->commandOfButton($function, $path);
            }
        }

        foreach ($commands as $label => $command) {
            $this->assertTrue(
                ConsoleCommandPolicy::isAllowedByFeatureConsole($command),
                $label . ' must be allowed by its console: ' . json_encode($command, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
        }
    }

    /**
     * Every scheduled command must pass the queue the scheduler sends it to - exactly as the queue decides,
     * i.e. after `\` -> `/`. A stricter queue list would silently stop the nightly run. That includes the
     * `Behat init` the task runs first. Only the run commands take options, so only they are also checked
     * with a `--browser` appended.
     */
    public function testTheScheduledCommandsPassTheQueue(): void
    {
        $commands = $this->findCommands($this->readModel(self::SCHEDULER_FILE));
        $this->assertContains('vendor\\bin\\action axenox.BDT:RunParallel --tags=@Status::Ready', $commands);

        foreach ($commands as $command) {
            $this->assertTrue(ConsoleCommandPolicy::isAllowedByQueue($command), 'Scheduled command refused: ' . $command);
            if (preg_match('#axenox\.BDT:Run(?:Test|Parallel)\b#', $command) === 1) {
                $this->assertTrue(ConsoleCommandPolicy::isAllowedByQueue($command . ' --browser=azure-chrome'), 'Run command with --browser refused: ' . $command);
            }
        }
    }

    /**
     * The queue accepts `Behat init` only in its exact form, with either separator: init with options (even
     * `--addApp`, which the feature-files console allows) and other Behat operations are refused. Appended
     * commands are covered for every list by testEveryListRefusesInjectedOrForeignCommands().
     */
    #[DataProvider('queueInitCases')]
    public function testTheQueueAcceptsOnlyTheExactBehatInit(string $command, bool $allowed): void
    {
        $this->assertSame($allowed, ConsoleCommandPolicy::isAllowedByQueue($command), json_encode($command, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Init forms the queue must accept or refuse.
     */
    public static function queueInitCases(): array
    {
        return [
            'exact, slashes' => ['vendor/bin/action axenox.BDT:Behat init', true],
            'exact, backslashes' => ['vendor\\bin\\action axenox.BDT:Behat init', true],
            'with --addApp' => ['vendor/bin/action axenox.BDT:Behat init --addApp=my.APP', false],
            'with another option' => ['vendor/bin/action axenox.BDT:Behat init --x=1', false],
            'with a positional argument' => ['vendor/bin/action axenox.BDT:Behat init x', false],
            'trailing space' => ['vendor/bin/action axenox.BDT:Behat init ', false],
            'another Behat operation' => ['vendor/bin/action axenox.BDT:Behat run', false],
            'without an operation' => ['vendor/bin/action axenox.BDT:Behat', false],
        ];
    }

    /**
     * Injected, foreign and malformed commands are refused by EVERY list.
     *
     * Each injection is tried glued to every command form a list knows (run action, init, add app, dry run),
     * so a list that accepts a form must also anchor it.
     */
    #[DataProvider('commandsRefusedEverywhere')]
    public function testEveryListRefusesInjectedOrForeignCommands(string $list, string $command): void
    {
        $this->assertFalse(self::decide($list, $command), $list . ' must refuse: ' . json_encode($command, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Commands every list must refuse, with labels naming the attack.
     *
     * WHY ONE PROVIDER FOR ALL LISTS: the lists differ in what they accept, never in what they refuse; a single
     * set run against each of them shows at once which list a widening reopened.
     */
    public static function commandsRefusedEverywhere(): array
    {
        $bases = [
            'run action' => 'vendor/bin/action axenox.BDT:RunTest --tags=@Foo',
            'run action, quoted' => 'vendor/bin/action axenox.BDT:RunParallel --tags="@Foo && @Bar"',
            'init' => 'vendor/bin/action axenox.BDT:Behat init',
            'add app' => 'vendor/bin/action axenox.BDT:Behat init --addApp=my.APP',
            'dry run' => 'vendor/bin/behat "vendor/' . self::SAMPLE_PATH . '" --colors --dry-run',
        ];
        $suffixes = [
            '& whoami' => ' & whoami', '&& whoami' => ' && whoami', '| whoami' => ' | whoami',
            '; whoami' => ' ; whoami', '$(whoami)' => ' $(whoami)', 'backtick' => ' `whoami`',
            'line break' => "\nwhoami", '%PATH%' => ' %PATH%', '!x!' => ' !x!', '^&' => ' ^& whoami',
            '> file' => ' > file', '? glob' => ' ?',
        ];
        $commands = [];
        foreach ($bases as $baseLabel => $base) {
            foreach ($suffixes as $suffixLabel => $suffix) {
                $commands[$baseLabel . ' + ' . $suffixLabel] = $base . $suffix;
            }
        }
        $commands += [
            'del with action in a comment' => 'del /q x & rem action',
            'git status' => 'git status',
            'whoami' => 'whoami',
            'behat --init' => 'vendor/bin/behat --init',
            'free behat run' => 'vendor/bin/behat --suite=my.APP',
            'dry run with an extra option' => 'vendor/bin/behat "vendor/' . self::SAMPLE_PATH . '" --colors --dry-run --out=x',
            'dry run of a non-feature file' => 'vendor/bin/behat "vendor/my/app/composer.json" --colors --dry-run',
            'dry run with an unquoted path' => 'vendor/bin/behat vendor/' . self::SAMPLE_PATH_SIMPLE . ' --colors --dry-run',
            'dry run with capital Behat' => 'vendor/bin/Behat "vendor/' . self::SAMPLE_PATH . '" --colors --dry-run',
            'dry run with $ in the path' => 'vendor/bin/behat "vendor/$(whoami).feature" --colors --dry-run',
            'dry run leaving vendor with /../' => 'vendor/bin/behat "vendor/../x.feature" --colors --dry-run',
            'dry run leaving vendor with \\..\\' => 'vendor/bin/behat "vendor\\..\\x.feature" --colors --dry-run',
            'dry run with a .. segment deeper down' => 'vendor/bin/behat "vendor/my/app/../../../x.feature" --colors --dry-run',
            'another action' => 'vendor/bin/action exface.Core:ShowObjectDialog',
            'another BDT action' => 'vendor/bin/action axenox.BDT:Behat startBrowser --browser=x',
            'action name with a suffix' => 'vendor/bin/action axenox.BDT:RunTestX',
            'addApp without init' => 'vendor/bin/action axenox.BDT:Behat --addApp=my.APP',
            'addApp without dashes' => 'vendor/bin/action axenox.BDT:Behat addApp=my.APP',
            'addApp with a one-part alias' => 'vendor/bin/action axenox.BDT:Behat init --addApp=myapp',
            'addApp with a quoted alias' => 'vendor/bin/action axenox.BDT:Behat init --addApp="my.APP & whoami"',
            'question mark in a bare value' => 'vendor/bin/action axenox.BDT:RunTest --tags=@Foo?',
            'dollar glued to a value' => 'vendor/bin/action axenox.BDT:RunTest --tags=@Foo$(whoami)',
        ];

        $cases = [];
        foreach (['rerun', 'feature console', 'queue'] as $list) {
            foreach ($commands as $label => $command) {
                $cases[$list . ': ' . $label] = [$list, $command];
            }
        }
        return $cases;
    }

    /**
     * The queue matches after `\` -> `/` but runs the original in a shell. `--tags="x\"` then looks like the
     * harmless `--tags="x/"`, while a POSIX shell reads `\"` as an escaped quote, so `& whoami &` would sit
     * OUTSIDE the quotes and run. QUOTE_CLOSE refuses a slash before a closing quote for exactly this reason.
     */
    public function testTheQueueRefusesTheBackslashQuoteBypass(): void
    {
        $command = 'vendor\\bin\\action axenox.BDT:RunTest --tags="x\\" --suite=" & whoami & "';

        $this->assertFalse(ConsoleCommandPolicy::isAllowedByQueue($command));
        $this->assertFalse(ConsoleCommandPolicy::isAllowedByRerunConsole($command));
        $this->assertFalse(ConsoleCommandPolicy::isAllowedByFeatureConsole($command));
    }

    /**
     * A folder run typed with a trailing separator stays rerunnable: the separator is dropped when recording,
     * so a quoted path does not end in the slash QUOTE_CLOSE refuses.
     */
    public function testAFolderPathWithATrailingSeparatorIsRecordedRerunnable(): void
    {
        $scope = $this->scope();
        foreach (['C:\\Program Files (x86)\\my app\\Features\\', 'vendor/my app/Tests/Behat/Features/'] as $folder) {
            $command = $scope->describeInvocation('axenox.BDT:RunTest', null, $folder, null);

            $this->assertStringEndsWith('Features"', $command);
            $this->assertTrue(ConsoleCommandPolicy::isAllowedByRerunConsole($command), 'Recorded command refused: ' . $command);
            $scope->assertRerunnable('axenox.BDT:RunTest', null, $folder, null);
        }
    }

    /**
     * The dry run refuses only a WHOLE `..` segment; dots inside a name are a legitimate file or folder name
     * and must pass, otherwise NO_PARENT_SEGMENT would refuse real feature files.
     */
    public function testTheDryRunAllowsDotsInsideANameButNoParentSegment(): void
    {
        foreach (['vendor/a..b/x.feature', 'vendor/my/..hidden/x.feature', 'vendor\\my\\x..y.feature'] as $path) {
            $this->assertTrue(
                ConsoleCommandPolicy::isAllowedByFeatureConsole('vendor/bin/behat "' . $path . '" --colors --dry-run'),
                'Must be allowed: ' . $path
            );
        }
    }

    /**
     * A quoted value that ends in a separator and is NOT a path (nothing strips it) is refused at start with
     * the usual message, instead of starting a run the console would never repeat.
     */
    public function testAQuotedNonPathValueEndingInASeparatorIsRefusedAtStart(): void
    {
        $this->expectException(RunConstraintException::class);
        $this->expectExceptionMessage('--tags value cannot be re-run from the Test Runs console');

        $this->scope()->assertRerunnable('axenox.BDT:RunTest', '@Foo && @Bar/', null, null);
    }

    /**
     * Maps a list name of the data providers to its decider.
     *
     * WHY: the injection cases are run against all three lists; one mapping keeps the providers free of
     * callables and makes a failure message name the list in words.
     */
    private static function decide(string $list, string $command): bool
    {
        return match ($list) {
            'rerun' => ConsoleCommandPolicy::isAllowedByRerunConsole($command),
            'feature console' => ConsoleCommandPolicy::isAllowedByFeatureConsole($command),
            'queue' => ConsoleCommandPolicy::isAllowedByQueue($command),
        };
    }

    /**
     * Fills the `<placeholder>` parts of a console preset with sample values.
     *
     * WHY: a preset is only meaningful once a tester filled it in, so the allow-list must be asked about the
     * filled command. Samples with spaces, umlauts and tag operators exercise the quoting. An unknown
     * placeholder fails the test, so a new preset cannot slip through untested.
     */
    private function fillPresetPlaceholders(string $command): string
    {
        $samples = [
            '<Suite>' => 'my.APP',
            '<Tags>' => '@Foo && (~@Bär || @Baz)',
            '<Tags (,)>' => '@Foo,@Bar',
            '<File Path>' => 'vendor/' . self::SAMPLE_PATH,
            '<Filepath relative to vendor>' => self::SAMPLE_PATH,
            '<App alias>' => 'my.APP',
        ];
        // Same placeholder syntax as ConsoleCommandPreset::findPlaceholders().
        return preg_replace_callback('/<[^<>@]+>/', function (array $match) use ($samples) {
            $this->assertArrayHasKey($match[0], $samples, 'No sample value for preset placeholder ' . $match[0]);
            return $samples[$match[0]];
        }, $command);
    }

    /**
     * Turns a button's `run_command(...)` function into the command the console receives.
     *
     * WHY: core and the jEasyUI facade transform the argument before it reaches the allow-list (split at
     * commas, trim, strip `"` from both ends, replace placeholders, trim again). Testing the raw UXON string
     * would pass a button whose real command is refused - see testEveryCommandTheFeatureFilesPageOffersIsAllowed().
     */
    private function commandOfButton(string $function, string $path): string
    {
        $argStr = mb_substr(StringDataType::substringAfter($function, '('), 0, -1);
        $command = trim(trim(explode(',', $argStr)[0]), '"');
        $command = str_replace(['[#PATHNAME_RELATIVE#]', '[#APP__ALIAS#]'], [$path, 'my.APP'], $command);
        $this->assertStringNotContainsString('[#', $command, 'No sample value for a placeholder in ' . $function);
        return trim($command);
    }

    /**
     * Collects the `function` of every CallWidgetFunction button that calls run_command on test_cli, keyed by
     * caption.
     *
     * WHY A SEARCH AND NOT A FIXED LIST: a button added to the page later is tested automatically; a fixed
     * list in the test would silently skip it.
     *
     * @return array<string,string>
     */
    private function findRunCommandFunctions(mixed $node): array
    {
        if (! is_array($node)) {
            return [];
        }
        $found = [];
        $action = $node['action'] ?? null;
        if (is_array($action) && ($action['widget_id'] ?? null) === 'test_cli'
            && str_starts_with((string) ($action['function'] ?? ''), 'run_command(')) {
            $found[$node['caption'] ?? (string) count($found)] = $action['function'];
        }
        foreach ($node as $child) {
            $found += $this->findRunCommandFunctions($child);
        }
        return $found;
    }

    /**
     * Collects every entry of every `commands` list in a model export (the scheduler's CliScriptTask).
     *
     * WHY: the scheduled commands are what the BEHAT_TASKS queue actually receives; reading them from the
     * export means a changed or added schedule is checked against the queue list without touching the test.
     *
     * @return string[]
     */
    private function findCommands(mixed $node): array
    {
        if (! is_array($node)) {
            return [];
        }
        $found = [];
        foreach ($node as $key => $child) {
            if ($key === 'commands' && is_array($child)) {
                $found = array_merge($found, array_values($child));
            } else {
                $found = array_merge($found, $this->findCommands($child));
            }
        }
        return $found;
    }

    /**
     * Returns the CONFIG_UXON of the BEHAT_TASKS queue as an array.
     *
     * WHY: the queue's allow-list lives inside that column, not in a widget, so findConsole() cannot reach
     * it. The export stores it as a JSON object; an export that stores it as a JSON string is decoded as well,
     * so the model-copy test does not depend on that detail.
     */
    private function behatTasksQueueConfig(): array
    {
        foreach ($this->readModel(self::QUEUE_FILE)['rows'] ?? [] as $row) {
            if (($row['ALIAS'] ?? null) === 'BEHAT_TASKS') {
                $config = $row['CONFIG_UXON'] ?? null;
                if (is_string($config)) {
                    $config = json_decode($config, true);
                }
                $this->assertIsArray($config, 'CONFIG_UXON of BEHAT_TASKS must be a JSON object');
                return $config;
            }
        }
        $this->fail('Model/17_QUEUE.json must contain the queue BEHAT_TASKS');
    }

    /**
     * Reads a model export of this app as an array.
     *
     * WHY: the model files are what gets installed, so the tests must read the exported copies rather than
     * trust that someone updated them. One reader also gives every test the same "must be valid JSON" check.
     *
     * @param string[] $pathBelowModel Path segments below the Model folder
     */
    private function readModel(array $pathBelowModel): array
    {
        $file = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR
            . implode(DIRECTORY_SEPARATOR, $pathBelowModel);
        $model = json_decode((string) file_get_contents($file), true);
        $this->assertIsArray($model, $file . ' must be valid JSON');
        return $model;
    }

    /**
     * Finds the console widget "test_cli" anywhere in a model export.
     *
     * WHY A RECURSIVE SEARCH: the console is nested deep in dialogs and split panels, and its position
     * changes whenever the page layout does; matching on id and widget type survives such changes.
     */
    private function findConsole(mixed $node): ?array
    {
        if (! is_array($node)) {
            return null;
        }
        if (($node['id'] ?? null) === 'test_cli' && ($node['widget_type'] ?? null) === 'Console') {
            return $node;
        }
        foreach ($node as $child) {
            $found = $this->findConsole($child);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }
}
