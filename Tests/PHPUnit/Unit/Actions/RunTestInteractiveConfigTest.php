<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\Actions;

use axenox\BDT\BDTApp;
use axenox\BDT\Actions\RunParallel;
use axenox\BDT\Actions\RunTest;
use axenox\BDT\Behat\BrowserManagers\BrowserManagerFactory;
use axenox\BDT\Behat\BrowserManagers\LocalChromeManager;
use axenox\BDT\Behat\BrowserManagers\RemoteChromeManager;
use axenox\BDT\Behat\Common\RunConstraintPresenter;
use axenox\BDT\Behat\Common\RunScope;
use axenox\BDT\Behat\Common\Traits\ChromeProfileReaperTrait;
use axenox\BDT\Behat\Common\Traits\PortProbingTrait;
use axenox\BDT\Exceptions\RunConstraintException;
use axenox\BDT\Tests\PHPUnit\Unit\BrowserManagers\ScriptedRemoteChromeManager;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Interfaces\Tasks\ResultMessageStreamInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Covers how RunTest resolves its inputs and which browser settings it hands to the Behat child.
 *
 * WHY: every browser is a named definition selected with --browser (or BROWSER.DEFAULT). The action must
 * offer no other way of describing a browser, and the generated config must carry only the name and per-run
 * values, so the child builds exactly the definition the action resolved.
 *
 * The workbench is a real, unstarted one; the browser settings are set in memory on its BDT app config. The
 * task, transaction and result stream handed to performImmediately() are plain value objects of the action
 * contract, not workbench services, so they stay stubs.
 */
class RunTestInteractiveConfigTest extends TestCase
{
    private const FORMATTER = 'axenox\\BDT\\Behat\\DatabaseFormatter\\DatabaseFormatterExtension';

    // Unique file-name prefix of the throwaway base configs, and how old a leftover must be before the sweep in
    // setUpBeforeClass() removes it (the age keeps it away from a test running concurrently in another process).
    private const CONFIG_PREFIX = 'behat_phpunit_';
    private const LEFTOVER_MIN_AGE_SECONDS = 3600;

    private string $behatConfig = '';

    /**
     * Removes throwaway base configs that EARLIER runs left in the installation root.
     *
     * WHY: tearDown() removes this run's file after every test, failed or not - but a process that dies
     * mid-test (fatal error, killed runner) never reaches it, and the file would then stay in the real
     * installation root next to behat.yml for good. Only files with the unique prefix and a minimum age are
     * touched.
     */
    public static function setUpBeforeClass(): void
    {
        $root = self::newWorkbench()->getInstallationPath();
        foreach (glob($root . DIRECTORY_SEPARATOR . self::CONFIG_PREFIX . '*.yml') ?: [] as $leftover) {
            if (is_file($leftover) && time() - (int) @filemtime($leftover) > self::LEFTOVER_MIN_AGE_SECONDS) {
                @unlink($leftover);
            }
        }
    }

    /**
     * Creates a throwaway base config inside the REAL installation root.
     *
     * WHY: behat_config is resolved in performImmediately() and must live in the installation root (the same
     * rule as RunParallel). A test that only needs to get past that check therefore needs a config that
     * satisfies the rule - an arbitrary existing file elsewhere is refused. The unique name keeps parallel
     * test runs from sharing it, and tearDown removes it even when the test fails.
     */
    protected function setUp(): void
    {
        $this->behatConfig = self::newWorkbench()->getInstallationPath() . DIRECTORY_SEPARATOR
            . self::CONFIG_PREFIX . bin2hex(random_bytes(6)) . '.yml';
        file_put_contents($this->behatConfig, "default: ~\n");
    }

    protected function tearDown(): void
    {
        if ($this->behatConfig !== '') {
            @unlink($this->behatConfig);
        }
    }

    private static function newWorkbench(): Workbench
    {
        return new Workbench([
            'SERVER.INSTALLATION_NAME' => 'bdt-interactive-config-unit-test',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
    }

    /**
     * A real workbench whose BDT app config carries the given browser settings, in memory only.
     *
     * The default selects a locally launched browser, so a test does not depend on which browsers the
     * machine running it has configured.
     *
     * @param array<string,mixed> $options App config options to override
     */
    private function workbench(array $options = []): WorkbenchInterface
    {
        $options = $options ?: $this->localBrowser();
        $workbench = self::newWorkbench();
        $config = $workbench->getApp(BDTApp::APP_ALIAS)->getConfig();
        foreach ($options as $key => $value) {
            $config->setOption($key, $value);
        }
        // The shipped value may be overridden by the installation; an empty one means "root behat.yml".
        $config->setOption('PARALLEL.BEHAT_CONFIG', '');
        return $workbench;
    }

    /**
     * Browser settings with one local default browser "local-chrome".
     */
    private function localBrowser(): array
    {
        return [
            'BROWSER.DEFAULT' => 'local-chrome',
            'BROWSER.DEFINITIONS' => [
                'local-chrome' => ['manager' => LocalChromeManager::class, 'config' => ['executable' => 'base\\chrome.exe']]
            ]
        ];
    }

    /**
     * Browser settings with one attached default browser "azure-chrome".
     */
    private function remoteBrowser(): array
    {
        return [
            'BROWSER.DEFAULT' => 'azure-chrome',
            'BROWSER.DEFINITIONS' => ['azure-chrome' => self::remoteDefinition()]
        ];
    }

    /**
     * Browser settings with a local default "local-chrome" and an attached "azure-chrome" next to it, so a
     * test can select the remote one with --browser.
     */
    private function localAndRemoteBrowsers(): array
    {
        $options = $this->localBrowser();
        $options['BROWSER.DEFINITIONS']['azure-chrome'] = self::remoteDefinition();
        return $options;
    }

    /**
     * The definition of the attached browser "azure-chrome".
     */
    private static function remoteDefinition(): array
    {
        return [
            'manager' => RemoteChromeManager::class,
            'config' => ['endpoint' => 'http://localhost:9405', 'base_url' => 'http://app/']
        ];
    }

    /**
     * Builds a REAL RunTest around the real workbench.
     *
     * WHY NOT A MOCK OF THE ACTION: mocking the class under test only to hand it a workbench leaves a mock
     * with no expectations (PHPUnit flags it) and tests a subclass instead of the action itself.
     */
    private function action(WorkbenchInterface $workbench): RunTest
    {
        return new RunTest($workbench->getApp(BDTApp::APP_ALIAS));
    }

    /**
     * Exercises immediate validation without executing the deferred browser or Behat run.
     */
    private function validateInputs(WorkbenchInterface $workbench, array $parameters): array
    {
        $action = $this->action($workbench);
        $task = $this->createStub(TaskInterface::class);
        $task->method('hasParameter')->willReturnCallback(fn($name) => array_key_exists($name, $parameters));
        $task->method('getParameter')->willReturnCallback(fn($name) => $parameters[$name] ?? null);
        $method = new \ReflectionMethod(RunTest::class, 'performImmediately');
        $method->setAccessible(true);

        return $method->invoke(
            $action,
            $task,
            $this->createStub(DataTransactionInterface::class),
            $this->createStub(ResultMessageStreamInterface::class)
        );
    }

    // --- inputs resolved in performImmediately() ---

    /**
     * A base config outside the installation root is refused, because the generated config imports it
     * by file name only and would silently get the root behat.yml instead.
     */
    public function testBehatConfigOutsideTheInstallationRootIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('behat_config must live in the installation root');
        $this->validateInputs($this->workbench(), [
            'tags' => '@test_7',
            'behat_config' => __FILE__
        ]);
    }

    /**
     * A tag expression the rerun console would refuse is a constraint raised inside resolveRunInputs(): it is
     * deferred like every other constraint, nothing is streamed and no run row or port exists. On the command
     * line (PHPUnit's channel) the deferred phase throws it, so the exit code is non-zero; in the web console
     * the same exception becomes a NOT RUN message (the presenter's web branch, which the action reaches
     * through presentForCurrentChannel()).
     */
    public function testATagExpressionTheRerunConsoleWouldRefuseIsANotRunConstraint(): void
    {
        [$arguments, $error, $chunks] = $this->runBothPhases($this->workbench(), [
            'tags' => '@a;b',
            'behat_config' => $this->behatConfig
        ]);

        $this->assertSame([], $arguments);
        $this->assertInstanceOf(RunConstraintException::class, $error);
        $this->assertStringStartsWith('The --tags value cannot be re-run from the Test Runs console', $error->getMessage());
        $this->assertSame([], $chunks);
        $this->assertSame(
            "\n===== NOT RUN: " . $error->getMessage() . " =====\n",
            RunConstraintPresenter::present($error, null, false)
        );
    }

    /**
     * Neither action offers a way to describe a browser on the command line: a browser is selected by name
     * only. The removed options must not come back - Symfony Console then refuses them loudly instead of a
     * run silently using a browser no definition describes.
     */
    #[DataProvider('runActions')]
    public function testNoCliOptionDescribesABrowser(string $actionClass): void
    {
        $action = new $actionClass($this->workbench()->getApp(BDTApp::APP_ALIAS));
        $names = array_map(static fn($option) => $option->getName(), $action->getCliOptions());

        foreach (['chrome_path', 'chrome_endpoint', 'base_url'] as $removed) {
            $this->assertNotContains($removed, $names, $actionClass . ' must not declare --' . $removed);
        }
        $this->assertContains('browser', $names);
    }

    /**
     * The two run actions.
     */
    public static function runActions(): array
    {
        return ['RunTest' => [RunTest::class], 'RunParallel' => [RunParallel::class]];
    }

    /**
     * A remote definition selected with --browser: the generated config hands the child its name and nothing
     * else in the browser node - no class, no endpoint, no base_url - while Mink gets the definition's
     * application URL. The file is named after the lease's key.
     *
     * The coordinator is built the way runInteractive() builds it, from the configuration and the resolved
     * name only, and the session is reserved through reserveSession() as runInteractive() does. The definition
     * selects the scripted remote manager, so attaching needs no reachable browser; driving the whole deferred
     * phase would need a run row as well.
     */
    public function testARemoteDefinitionSelectedByNameGeneratesItsNameAndNoManager(): void
    {
        $options = $this->localAndRemoteBrowsers();
        $options['BROWSER.DEFINITIONS']['azure-chrome']['manager'] = ScriptedRemoteChromeManager::class;
        $workbench = $this->workbench($options);
        $arguments = $this->validateInputs($workbench, [
            'tags' => '@test_7',
            'behat_config' => $this->behatConfig,
            'browser' => 'azure-chrome'
        ]);
        $coordinator = BrowserManagerFactory::create($workbench, null, null, $arguments[5]);
        $lease = $coordinator->reserveSession($workbench->getInstallationPath(), $this->behatConfig);
        try {
            $configPath = (new \ReflectionMethod(RunTest::class, 'writeInteractiveConfig'))->invoke(
                $this->action($workbench),
                $this->behatConfig,
                $lease,
                'run-uid',
                1
            );
            try {
                $extensions = Yaml::parse((string) file_get_contents($configPath))['default']['extensions'];
            } finally {
                @unlink($configPath);
            }
        } finally {
            $lease->release();
        }

        $this->assertSame('behat_interactive_' . $lease->getConfigFileKey() . '.yml', basename($configPath));
        $this->assertSame(['name' => 'azure-chrome', 'config' => []], $extensions[self::FORMATTER]['browser']);
        $this->assertArrayNotHasKey('manager', $extensions[self::FORMATTER]['browser']);
        $this->assertSame('http://app/', $extensions['Behat\\MinkExtension']['base_url']);
    }

    /**
     * Neither run action may hold browser knowledge of its own: ports, profile dirs and Chrome reaping belong
     * to the browser manager behind the session lease (RunTest) and the lane set (RunParallel). Pulling either
     * trait back in is the first step of re-growing the per-browser branches the lease and the lane set
     * replaced.
     */
    #[DataProvider('runActions')]
    public function testRunActionsUseNoBrowserSpecificTraits(string $actionClass): void
    {
        $traits = class_uses($actionClass);

        $this->assertNotContains(PortProbingTrait::class, $traits);
        $this->assertNotContains(ChromeProfileReaperTrait::class, $traits);
    }

    // --- constraints raised while the inputs are resolved ---

    /**
     * Runs both phases on ONE action instance, as the facades do, and returns the first exception the
     * deferred phase throws (PHPUnit runs on the command line, so a constraint must escape).
     *
     * @return array{0: mixed[], 1: ?\Throwable, 2: string[]} Immediate-phase result, deferred exception, streamed chunks
     */
    private function runBothPhases(WorkbenchInterface $workbench, array $parameters): array
    {
        $action = $this->action($workbench);
        $task = $this->createStub(TaskInterface::class);
        $task->method('hasParameter')->willReturnCallback(fn($name) => array_key_exists($name, $parameters));
        $task->method('getParameter')->willReturnCallback(fn($name) => $parameters[$name] ?? null);
        $immediate = new \ReflectionMethod(RunTest::class, 'performImmediately');
        $arguments = $immediate->invoke(
            $action,
            $task,
            $this->createStub(DataTransactionInterface::class),
            $this->createStub(ResultMessageStreamInterface::class)
        );
        $chunks = [];
        $error = null;
        try {
            foreach ((new \ReflectionMethod(RunTest::class, 'performDeferred'))->invoke($action, ...$arguments) as $chunk) {
                $chunks[] = $chunk;
            }
        } catch (\Throwable $e) {
            $error = $e;
        }
        return [$arguments, $error, $chunks];
    }

    /**
     * The shared scope guard runs before the stream exists; its constraint is handed to the deferred phase,
     * which on the command line throws it before anything is streamed.
     */
    public function testMissingScopeIsDeferredToTheStreamAndThrownThereOnTheCommandLine(): void
    {
        [$arguments, $error, $chunks] = $this->runBothPhases($this->workbench(), ['behat_config' => $this->behatConfig]);

        $this->assertSame([], $arguments);
        $this->assertInstanceOf(RunConstraintException::class, $error);
        $this->assertSame(RunScope::NO_SCOPE_MESSAGE, $error->getMessage());
        $this->assertSame([], $chunks);
    }

    /**
     * An unknown --browser is refused at handle() time, before anything is streamed or persisted.
     */
    public function testUnknownBrowserIsAConstraintBeforeAnythingIsStreamed(): void
    {
        [$arguments, $error, $chunks] = $this->runBothPhases($this->workbench(), [
            'tags' => '@test_7',
            'behat_config' => $this->behatConfig,
            'browser' => 'nope'
        ]);

        $this->assertSame([], $arguments);
        $this->assertInstanceOf(RunConstraintException::class, $error);
        $this->assertStringStartsWith('Unknown browser "nope". Configured browsers: local-chrome', $error->getMessage());
        $this->assertSame([], $chunks);
    }

    /**
     * A known --browser is handed to the deferred phase; the default leaves the argument NULL.
     */
    public function testBrowserNameIsHandedToTheDeferredPhase(): void
    {
        $named = $this->validateInputs($this->workbench(), ['tags' => '@test_7', 'behat_config' => $this->behatConfig, 'browser' => 'local-chrome']);
        $default = $this->validateInputs($this->workbench(), ['tags' => '@test_7', 'behat_config' => $this->behatConfig]);

        $this->assertSame('local-chrome', $named[5]);
        $this->assertNull($default[5]);
    }

    /**
     * One action object, two tasks: the first defers a constraint (no scope), the second is valid. The second
     * deferred phase must start the run instead of re-throwing the first task's constraint.
     *
     * Only the first streamed chunk is read: it comes before any browser, port or run row, and a stale
     * constraint would be thrown before it. The configured browser is an attached one, so nothing local is
     * resolved either.
     */
    public function testASecondTaskOnTheSameActionDoesNotSeeTheFirstTasksConstraint(): void
    {
        $action = $this->action($this->workbench($this->remoteBrowser()));
        $immediate = new \ReflectionMethod(RunTest::class, 'performImmediately');
        $deferred = new \ReflectionMethod(RunTest::class, 'performDeferred');
        $runImmediate = function (array $parameters) use ($action, $immediate): array {
            $task = $this->createStub(TaskInterface::class);
            $task->method('hasParameter')->willReturnCallback(fn($name) => array_key_exists($name, $parameters));
            $task->method('getParameter')->willReturnCallback(fn($name) => $parameters[$name] ?? null);
            return $immediate->invoke(
                $action,
                $task,
                $this->createStub(DataTransactionInterface::class),
                $this->createStub(ResultMessageStreamInterface::class)
            );
        };

        $first = $runImmediate(['behat_config' => $this->behatConfig]);
        $this->assertSame([], $first);
        $this->assertNotNull((new \ReflectionProperty(RunTest::class, 'deferredConstraint'))->getValue($action));

        $second = $runImmediate(['tags' => '@test_7', 'behat_config' => $this->behatConfig]);
        $output = $deferred->invoke($action, ...$second);

        $this->assertSame("===== BDT interactive run =====\n", $output->current());
    }

}
