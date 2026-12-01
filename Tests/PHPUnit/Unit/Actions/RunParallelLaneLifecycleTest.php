<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\Actions;

use axenox\BDT\BDTApp;
use axenox\BDT\Actions\RunParallel;
use axenox\BDT\Behat\BrowserManagers\BrowserConfigFragment;
use axenox\BDT\Behat\BrowserManagers\BrowserLaneLeaseInterface;
use axenox\BDT\Behat\BrowserManagers\BrowserLaneSetInterface;
use axenox\BDT\Behat\Common\RunLifecycle;
use exface\Core\CommonLogic\AbstractAction;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Pins how RunParallel drives its lanes through the lane set, now that it holds no browser resources itself.
 *
 * WHY: the lane ports, profile dirs and reaps moved into the browser manager's lane set; what stays in the
 * action is WHEN it calls the set - and those moments are the ones that used to leak browsers and ports: a
 * lane whose setup fails must be given back at once and the run must go on (or record every feature as never
 * started), and a hung lane's browser must be freed before anything is written to the DB-backed logger.
 *
 * The lane set and its leases are fakes that record the calls; no browser, port or Behat process is involved.
 * The workbench is a real, unstarted one where the action reads app config, and a stub where the test must
 * see the logger calls.
 */
class RunParallelLaneLifecycleTest extends TestCase
{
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

    public function sweepLeftovers(?array $activeRunUids): array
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
