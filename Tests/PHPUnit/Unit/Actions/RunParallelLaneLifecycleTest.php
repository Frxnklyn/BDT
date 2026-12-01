<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\Actions;

use axenox\BDT\BDTApp;
use axenox\BDT\Actions\RunParallel;
use axenox\BDT\Behat\BrowserManagers\BrowserConfigFragment;
use axenox\BDT\Behat\BrowserManagers\BrowserLaneLeaseInterface;
use axenox\BDT\Behat\BrowserManagers\BrowserLaneSetInterface;
use axenox\BDT\Behat\BrowserManagers\LocalChromeManager;
use axenox\BDT\Behat\BrowserManagers\ProcessHosts\ProcessHostFactory;
use axenox\BDT\Behat\Common\RunLifecycle;
use axenox\BDT\Tests\PHPUnit\Unit\BrowserManagers\RecordingProcessHost;
use exface\Core\CommonLogic\AbstractAction;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * Pins how RunParallel drives its lanes through the lane set, which holds every browser resource of the lanes.
 *
 * WHY: what stays in the action is WHEN it calls the set - and those moments decide whether browsers and ports
 * leak: a
 * lane whose setup fails must be given back at once and the run must go on (or record every feature as never
 * started), and a hung lane's browser must be freed before anything is written to the DB-backed logger.
 *
 * The lane set and its leases are fakes that record the calls; no browser, port or Behat process is involved.
 * The workbench is a real, unstarted one where the action reads app config, and a stub where the test must
 * see the logger calls.
 */
class RunParallelLaneLifecycleTest extends TestCase
{
    private const FORMATTER = 'axenox\\BDT\\Behat\\DatabaseFormatter\\DatabaseFormatterExtension';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bdt_parallel_lanes_' . bin2hex(random_bytes(6));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($this->root);
    }

    /**
     * Lane 1 is reserved but its lane config cannot be written, lane 2 cannot be reserved at all: lane 1 is
     * given back before lane 2 is even tried, and with no lane left every feature is recorded as never started.
     */
    public function testALaneWhoseSetupFailsIsGivenBackAtOnceAndNoLaneRecordsEveryFeatureAsNeverStarted(): void
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'bdt-parallel-lanes-unit-test',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
        $action = new RunParallel($workbench->getApp(BDTApp::APP_ALIAS));
        $runUid = '0x' . bin2hex(random_bytes(16));
        $lifecycle = new RunLifecycle($workbench, 'phpunit run');
        // The run row needs a database; the fleet only needs the UID to name its log directory.
        (new \ReflectionProperty(RunLifecycle::class, 'runUid'))->setValue($lifecycle, $runUid);
        (new \ReflectionProperty(RunParallel::class, 'lifecycle'))->setValue($action, $lifecycle);
        $laneSet = new RecordingLaneSet([1]);
        // Lane 1's lane config cannot be written: its lease fails while the config is being built.
        $laneSet->brokenFragmentLanes = [1];

        $failures = (new \ReflectionMethod(RunParallel::class, 'runFleet'))->invoke(
            $action,
            $this->root,
            $this->root . DIRECTORY_SEPARATOR . 'behat.yml',
            $runUid,
            $laneSet,
            '@phpunit',
            null,
            ['a.feature', 'b.feature'],
            2
        );

        $this->assertSame(['reserve 1', 'release 1', 'reserve 2'], $laneSet->events);
        $reason = 'never started - no lane could be set up (port band exhausted or lane config unwritable)';
        $this->assertSame([
            ['lane' => 0, 'feature' => 'a.feature', 'log' => null, 'error' => $reason],
            ['lane' => 0, 'feature' => 'b.feature', 'log' => null, 'error' => $reason]
        ], $failures);
    }

    /**
     * killHungLane() stops the worker and resets the lane (frees its browser) before the DB-backed logger is
     * called, and closes the lane log.
     */
    public function testKillHungLaneStopsTheWorkerAndResetsTheLaneBeforeAnythingReachesTheLogger(): void
    {
        $events = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(function () use (&$events): void {
            $events[] = 'logger';
        });
        $workbench = $this->createStub(WorkbenchInterface::class);
        $workbench->method('getLogger')->willReturn($logger);
        $action = (new \ReflectionClass(RunParallel::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(AbstractAction::class, 'exface'))->setValue($action, $workbench);

        $process = new Process([PHP_BINARY, '-r', 'sleep(30);']);
        $process->start();
        $lease = new RecordingLaneLease(1, $events);
        $lease->onReset = function () use (&$events, $process): void {
            $events[] = 'reset (worker running: ' . var_export($process->isRunning(), true) . ')';
        };
        $laneLog = fopen($this->root . DIRECTORY_SEPARATOR . 'lane.log', 'a');

        (new \ReflectionMethod(RunParallel::class, 'killHungLane'))->invoke($action, 1, $process, $laneLog, null, 'idle timed out', $lease);

        $this->assertSame(['reset (worker running: false)', 'logger'], $events);
        $this->assertFalse(is_resource($laneLog), 'The lane log must be closed');
    }

    /**
     * Two runs at the same time each write a config for their lane 1: the files differ (each carries its lane's
     * locked port), so neither run can read the other's run_uid or port. The close-out deletes exactly this
     * run's files.
     *
     * The lane sets are real ones of a local manager on a private band below a throwaway installation root;
     * the recording process host keeps the test away from the machine's processes.
     */
    public function testConcurrentRunsWriteDifferentLaneConfigsAndTheCloseOutDeletesThem(): void
    {
        $workbench = $this->createStub(WorkbenchInterface::class);
        $workbench->method('getInstallationPath')->willReturn($this->root);
        $manager = new LocalChromeManager($workbench, 'local-chrome');
        $manager->importUxonObject(new UxonObject(['executable' => 'chrome.exe', 'port_band_scheduled' => '59110-59119']));
        (new \ReflectionProperty(LocalChromeManager::class, 'chromeProfileProcessHost'))
            ->setValue($manager, new RecordingProcessHost(ProcessHostFactory::createForCurrentOs()));
        $behatConfig = $this->root . DIRECTORY_SEPARATOR . 'behat.yml';
        $write = new \ReflectionMethod(RunParallel::class, 'writeLaneConfig');
        $runs = [];
        $sets = [];
        try {
            foreach (['0xrun_a', '0xrun_b'] as $runUid) {
                $action = (new \ReflectionClass(RunParallel::class))->newInstanceWithoutConstructor();
                $sets[] = $set = $manager->openLaneSet($this->root, $behatConfig, $runUid);
                $lease = $set->reserveLane(1);
                $path = $write->invoke($action, $this->root, 1, $runUid, $lease);
                $runs[] = [$action, $path, $lease];
            }

            [[$actionA, $pathA, $leaseA], [, $pathB]] = $runs;
            $this->assertNotSame($pathA, $pathB);
            $this->assertSame('behat_scheduled_lane1_' . $leaseA->getConfigFileKey() . '.yml', basename($pathA));
            $this->assertFileExists($pathA);
            $this->assertFileExists($pathB);
            $this->assertSame('0xrun_a', Yaml::parseFile($pathA)['default']['extensions'][self::FORMATTER]['run_uid']);

            (new \ReflectionMethod(RunParallel::class, 'deleteLaneConfigs'))->invoke($actionA);

            $this->assertFileDoesNotExist($pathA);
            $this->assertFileExists($pathB, 'Another run\'s lane config is not this run\'s to delete');
        } finally {
            foreach ($sets as $set) {
                $set->close();
            }
        }
    }

    /**
     * A coordinator killed before its close-out leaves its lane configs behind. At the next start, files older
     * than the threshold are deleted - also the old names without a port - while a young file (a live
     * concurrent run), other files and hand-written look-alikes are kept. Each deletion is a sweep line for
     * the logger and run log.
     */
    public function testStaleLaneConfigsOfKilledRunsAreDeletedAtStartAndYoungOnesKept(): void
    {
        $old = $this->root . DIRECTORY_SEPARATOR . 'behat_scheduled_lane1_59251.yml';
        $oldName = $this->root . DIRECTORY_SEPARATOR . 'behat_scheduled_lane2.yml';
        $young = $this->root . DIRECTORY_SEPARATOR . 'behat_scheduled_lane1_59252.yml';
        $other = $this->root . DIRECTORY_SEPARATOR . 'behat.yml';
        $handWritten = $this->root . DIRECTORY_SEPARATOR . 'behat_scheduled_lane_debug.yml';
        foreach ([$old, $oldName, $young, $other, $handWritten] as $file) {
            file_put_contents($file, "default: ~\n");
        }
        foreach ([$old, $oldName, $other, $handWritten] as $file) {
            touch($file, time() - 7200);
        }
        touch($young, time() - 60);
        $action = (new \ReflectionClass(RunParallel::class))->newInstanceWithoutConstructor();

        $entries = (new \ReflectionMethod(RunParallel::class, 'deleteStaleLaneConfigs'))->invoke($action, $this->root, 3600);

        $this->assertFileDoesNotExist($old);
        $this->assertFileDoesNotExist($oldName);
        $this->assertFileExists($young, 'A concurrent run may still read it');
        $this->assertFileExists($other);
        $this->assertFileExists($handWritten, 'Not a name this code writes');
        $this->assertEqualsCanonicalizing([
            ['sweep' => 'BDT lane config sweep', 'line' => 'Removed abandoned lane config ' . $old],
            ['sweep' => 'BDT lane config sweep', 'line' => 'Removed abandoned lane config ' . $oldName]
        ], $entries);
    }

    /**
     * The longest a run may own resources is its granted lifetime plus the start margin - the age below which
     * the lane set's age sweep must not reap, and past which the identity sweep judges a run dead. Unknown
     * lifetime: NULL, and the lane set keeps its own minimum.
     */
    public function testTheLongestRunIsTheLifetimePlusTheStartMargin(): void
    {
        $action = (new \ReflectionClass(RunParallel::class))->newInstanceWithoutConstructor();
        $lifetime = new \ReflectionProperty(RunParallel::class, 'maxRuntimeSeconds');
        $resolve = new \ReflectionMethod(RunParallel::class, 'resolveLongestRunSeconds');
        $margin = (new \ReflectionClassConstant(RunParallel::class, 'RUN_START_MARGIN_SECONDS'))->getValue();

        $lifetime->setValue($action, 18000.5);
        $this->assertSame((int) ceil(18000.5 + $margin), $resolve->invoke($action));

        $lifetime->setValue($action, null);
        $this->assertNull($resolve->invoke($action));
    }
}

/**
 * Lane set that records reservations and releases; it hands out recording leases for the lanes given to it
 * and refuses every other lane.
 */
class RecordingLaneSet implements BrowserLaneSetInterface
{
    /** @var string[] */
    public array $events = [];

    /** @var int[] Lanes whose lease throws when its config fragment is read (a lane config that cannot be written) */
    public array $brokenFragmentLanes = [];

    /**
     * @param int[] $reservableLanes Lanes reserveLane() hands out; every other lane throws
     */
    public function __construct(private array $reservableLanes)
    {
    }

    public function describe(): string
    {
        return 'recording lanes';
    }

    public function sweepLeftovers(?array $activeRunUids, ?int $longestRunSeconds = null): array
    {
        return [];
    }

    public function reserveLane(int $lane): BrowserLaneLeaseInterface
    {
        $this->events[] = 'reserve ' . $lane;
        if (! in_array($lane, $this->reservableLanes, true)) {
            throw new RuntimeException('Simulated: no browser resource left for lane ' . $lane);
        }
        $lease = new RecordingLaneLease($lane, $this->events);
        $lease->brokenFragment = in_array($lane, $this->brokenFragmentLanes, true);
        return $lease;
    }

    public function close(): void
    {
        $this->events[] = 'close';
    }
}

/**
 * Lane lease that records its calls into a shared event list.
 */
class RecordingLaneLease implements BrowserLaneLeaseInterface
{
    /** Called by resetAfterFeature() instead of recording "reset <lane>" when set */
    public ?\Closure $onReset = null;

    /** TRUE makes getConfigFragment() throw, so the lane config cannot be built */
    public bool $brokenFragment = false;

    /**
     * @param string[] $events Shared event list, appended to by reference
     */
    public function __construct(private int $lane, private array &$events)
    {
    }

    public function getConfigFragment(): BrowserConfigFragment
    {
        if ($this->brokenFragment) {
            throw new RuntimeException('Simulated: lane config of lane ' . $this->lane . ' cannot be built');
        }
        return new BrowserConfigFragment('http://127.0.0.1:1', null, 'phpunit', []);
    }

    public function getConfigFileKey(): string
    {
        return (string) $this->lane;
    }

    public function describe(): string
    {
        return 'recording lane ' . $this->lane;
    }

    public function release(): void
    {
        $this->events[] = 'release ' . $this->lane;
    }

    public function prepareForFeature(): void
    {
        $this->events[] = 'prepare ' . $this->lane;
    }

    public function resetAfterFeature(): void
    {
        if ($this->onReset !== null) {
            ($this->onReset)();
            return;
        }
        $this->events[] = 'reset ' . $this->lane;
    }
}
