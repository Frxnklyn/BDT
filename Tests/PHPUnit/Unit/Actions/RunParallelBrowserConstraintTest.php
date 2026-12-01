<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\Actions;

use axenox\BDT\BDTApp;
use axenox\BDT\Actions\RunParallel;
use axenox\BDT\Behat\BrowserManagers\LocalChromeManager;
use axenox\BDT\Behat\BrowserManagers\RemoteChromeManager;
use axenox\BDT\Behat\Common\RunConstraintPresenter;
use axenox\BDT\Behat\Common\RunLifecycle;
use axenox\BDT\Exceptions\RunConstraintException;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\TestCase;

/**
 * Pins that RunParallel refuses a browser without parallel lanes as a constraint, BEFORE a run row exists.
 *
 * WHY: a remote browser is a single browser; lanes sharing it close each other's tabs and log each other out.
 * The refusal must come before the run row is created (no row to close as failed), must be a constraint (the
 * web console shows a message, the command line still fails) and must tell the tester what to use instead.
 *
 * The workbench is a real, unstarted one with the browser definitions set in memory. The base config is a
 * throwaway behat.yml in the REAL installation root (RunScope refuses one anywhere else) that imports a suite
 * from a temporary directory; nothing is ever started. PHPUnit runs on the command line, so the constraint
 * escapes perform() as it would from `vendor/bin/action`.
 */
class RunParallelBrowserConstraintTest extends TestCase
{
    private const CONFIG_PREFIX = 'behat_phpunit_parallel_';
    private const LEFTOVER_MIN_AGE_SECONDS = 3600;

    private string $behatConfig = '';
    private string $suiteDir = '';

    /**
     * Removes throwaway base configs that earlier, killed runs left in the installation root.
     *
     * WHY: tearDown() never runs in a process that dies mid-test; only files with the unique prefix and a
     * minimum age are touched, so a concurrently running test keeps its file.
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
     * Creates a suite "alpha" in a temporary directory and a base config in the installation root importing it.
     */
    protected function setUp(): void
    {
        $this->suiteDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bdt_parallel_' . bin2hex(random_bytes(6));
        mkdir($this->suiteDir . DIRECTORY_SEPARATOR . 'features', 0777, true);
        $suites = $this->suiteDir . DIRECTORY_SEPARATOR . 'suites.yml';
        file_put_contents($suites, "default:\n  suites:\n    alpha:\n      paths:\n        - '" . $this->suiteDir . DIRECTORY_SEPARATOR . "features'\n");
        $this->behatConfig = self::newWorkbench()->getInstallationPath() . DIRECTORY_SEPARATOR
            . self::CONFIG_PREFIX . bin2hex(random_bytes(6)) . '.yml';
        file_put_contents($this->behatConfig, "imports:\n  - '" . $suites . "'\n");
    }

    /**
     * Removes this test's files, failed or not.
     */
    protected function tearDown(): void
    {
        @unlink($this->behatConfig);
        @unlink($this->suiteDir . DIRECTORY_SEPARATOR . 'suites.yml');
        @rmdir($this->suiteDir . DIRECTORY_SEPARATOR . 'features');
        @rmdir($this->suiteDir);
    }

    private static function newWorkbench(): Workbench
    {
        return new Workbench([
            'SERVER.INSTALLATION_NAME' => 'bdt-parallel-constraint-unit-test',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
    }

    /**
     * A real workbench whose browser definitions are the given ones, in memory only.
     */
    private function workbench(string $default, array $definitions): WorkbenchInterface
    {
        $workbench = self::newWorkbench();
        $config = $workbench->getApp(BDTApp::APP_ALIAS)->getConfig();
        $config->setOption('BROWSER.DEFAULT', $default);
        $config->setOption('BROWSER.DEFINITIONS', $definitions);
        return $workbench;
    }

    private static function remote(): array
    {
        return ['manager' => RemoteChromeManager::class, 'config' => ['endpoint' => 'http://localhost:9405', 'base_url' => 'http://app/']];
    }

    private static function local(): array
    {
        return ['manager' => LocalChromeManager::class, 'config' => ['executable' => 'base\\chrome.exe']];
    }

    /**
     * Runs RunParallel::perform() for suite "alpha" and returns the action and what it threw.
     *
     * @return array{0: RunParallel, 1: ?\Throwable}
     */
    private function perform(WorkbenchInterface $workbench, array $parameters): array
    {
        $parameters += ['suite' => 'alpha', 'behat_config' => $this->behatConfig];
        $action = new RunParallel($workbench->getApp(BDTApp::APP_ALIAS));
        $task = $this->createStub(TaskInterface::class);
        $task->method('hasParameter')->willReturnCallback(fn($name) => array_key_exists($name, $parameters));
        $task->method('getParameter')->willReturnCallback(fn($name) => $parameters[$name] ?? null);
        try {
            (new \ReflectionMethod(RunParallel::class, 'perform'))->invoke($action, $task, $this->createStub(DataTransactionInterface::class));
            return [$action, null];
        } catch (\Throwable $e) {
            return [$action, $e];
        }
    }

    /**
     * The run row is created by the lifecycle; no lifecycle means no row.
     */
    private function assertNoRunRow(RunParallel $action): void
    {
        $this->assertNull((new \ReflectionProperty(RunParallel::class, 'lifecycle'))->getValue($action));
    }

    public function testRemoteDefaultIsRefusedBeforeTheRunRowAndNamesTheParallelBrowsers(): void
    {
        [$action, $error] = $this->perform(
            $this->workbench('azure-chrome', ['azure-chrome' => self::remote(), 'local-chrome' => self::local()]),
            []
        );

        $this->assertInstanceOf(RunConstraintException::class, $error);
        $this->assertSame(
            'The selected browser "azure-chrome" (' . RemoteChromeManager::class . ') does not support parallel runs. '
            . 'Use RunTest for this browser, or select one that does with --browser: local-chrome.',
            $error->getMessage()
        );
        $this->assertNoRunRow($action);
    }

    public function testRemoteBrowserSelectedByNameIsRefusedBeforeTheRunRow(): void
    {
        [$action, $error] = $this->perform(
            $this->workbench('local-chrome', ['local-chrome' => self::local(), 'azure-chrome' => self::remote()]),
            ['browser' => 'azure-chrome']
        );

        $this->assertInstanceOf(RunConstraintException::class, $error);
        $this->assertStringStartsWith('The selected browser "azure-chrome"', $error->getMessage());
        $this->assertNoRunRow($action);
    }

    public function testWithoutAnyParallelBrowserTheMessageSaysSo(): void
    {
        [$action, $error] = $this->perform($this->workbench('azure-chrome', ['azure-chrome' => self::remote()]), []);

        $this->assertInstanceOf(RunConstraintException::class, $error);
        $this->assertStringEndsWith(
            'Use RunTest for this browser; none of the configured browsers supports parallel runs.',
            $error->getMessage()
        );
        $this->assertNoRunRow($action);
    }

    /**
     * A command the rerun console would refuse is refused next to createCoordinatorManager(): as a constraint
     * (NOT RUN in the web console, an exception on the command line) and before the run row exists.
     *
     * `;` passes BehatCommandBuilder::assertSelectorsSafe(), so the refusal really comes from assertRerunnable().
     */
    public function testAValueTheRerunConsoleWouldRefuseIsANotRunConstraintBeforeTheRunRow(): void
    {
        [$action, $error] = $this->perform(
            $this->workbench('local-chrome', ['local-chrome' => self::local()]),
            ['tags' => '@a;b']
        );

        $this->assertInstanceOf(RunConstraintException::class, $error);
        $this->assertStringStartsWith('The --tags value cannot be re-run from the Test Runs console', $error->getMessage());
        $this->assertNoRunRow($action);
        $this->assertSame(
            "\n===== NOT RUN: " . $error->getMessage() . " =====\n",
            RunConstraintPresenter::present($error, null, false)
        );
    }

    /**
     * The scope guard is shared with RunTest and refuses before anything else happens.
     */
    public function testMissingScopeIsAConstraintBeforeTheRunRow(): void
    {
        $workbench = $this->workbench('local-chrome', ['local-chrome' => self::local()]);
        $action = new RunParallel($workbench->getApp(BDTApp::APP_ALIAS));
        $task = $this->createStub(TaskInterface::class);
        $task->method('hasParameter')->willReturn(false);

        $this->expectException(RunConstraintException::class);
        $this->expectExceptionMessage('Provide at least one of --tags, --feature or --suite');
        try {
            (new \ReflectionMethod(RunParallel::class, 'perform'))->invoke($action, $task, $this->createStub(DataTransactionInterface::class));
        } finally {
            $this->assertNoRunRow($action);
        }
    }

    /**
     * A lifecycle left on the action by an earlier task must be gone when the next task starts: perform()
     * reads it to name the run UID in a NOT RUN message, and this task stops before it has a row of its own.
     *
     * The leftover is set directly because creating a real run row needs a database; an unopened lifecycle
     * is enough to tell "cleared" from "stale".
     */
    public function testALifecycleOfAnEarlierTaskIsClearedWhenTheNextTaskStarts(): void
    {
        $workbench = $this->workbench('local-chrome', ['local-chrome' => self::local()]);
        $action = new RunParallel($workbench->getApp(BDTApp::APP_ALIAS));
        (new \ReflectionProperty(RunParallel::class, 'lifecycle'))->setValue($action, new RunLifecycle($workbench, 'earlier run'));
        $task = $this->createStub(TaskInterface::class);
        $task->method('hasParameter')->willReturn(false);

        try {
            (new \ReflectionMethod(RunParallel::class, 'perform'))->invoke($action, $task, $this->createStub(DataTransactionInterface::class));
            $this->fail('A run without scope must be refused.');
        } catch (RunConstraintException $e) {
            $this->assertNoRunRow($action);
        }
    }
}
