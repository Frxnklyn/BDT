<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\BrowserManagers;

use axenox\BDT\Behat\BrowserManagers\BrowserLaneLeaseInterface;
use axenox\BDT\Behat\BrowserManagers\BrowserLaneSetInterface;
use axenox\BDT\Behat\BrowserManagers\BrowserManagerFactory;
use axenox\BDT\Behat\BrowserManagers\LocalChromeManager;
use axenox\BDT\Behat\BrowserManagers\ProcessHosts\ProcessHostFactory;
use axenox\BDT\Behat\BrowserManagers\ProcessHosts\ProcessHostInterface;
use axenox\BDT\Behat\Common\BdtPaths;
use axenox\BDT\Behat\Common\LaneNaming;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\RuntimeException;
use PHPUnit\Framework\TestCase;

/**
 * Covers the lanes a local browser reserves for RunParallel: ports, port locks, profile dirs, the per-feature
 * reset, the startup sweeps and the end-of-run close.
 *
 * WHY: this logic moved out of RunParallel into LocalChromeLaneSet. The names must stay as they were (port
 * locks, <run_uid>_lane<N> profile dirs), every lane Chrome of the run must be gone before any lane port is
 * unlocked - otherwise another run takes the port and meets our dying browser - and a lane that fails or is
 * given back early must not keep its port locked.
 *
 * ISOLATION: the workbench is a real, unstarted one and the manager comes from BrowserManagerFactory with the
 * installation's own BROWSER.DEFAULT - no browser settings are set by hand, so the scheduled band is the one
 * the fleet really uses. Port locks therefore live in the installation's lock dir, exactly where the fleet
 * takes them; the run UID is unique per test, and every set is closed in tearDown. Lane profile dirs live
 * below a throwaway working dir. The manager's process host is replaced by a recording one that reports a
 * scripted process list and records kills instead of executing them, so no process of the machine running
 * the test is enumerated or killed; dir removal is delegated to the real host.
 */
class LocalChromeLaneSetTest extends TestCase
{
    private string $root;
    private string $behatConfig;
    private string $runUid;
    private ?Workbench $workbench = null;
    private ?RecordingProcessHost $processHost = null;

    /** @var BrowserLaneSetInterface[] Sets closed in tearDown, so no lock handle outlives a test */
    private array $sets = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bdt_lane_set_' . bin2hex(random_bytes(6));
        mkdir($this->root, 0777, true);
        $this->behatConfig = $this->root . DIRECTORY_SEPARATOR . 'behat.yml';
        file_put_contents($this->behatConfig, "default: ~\n");
        $this->runUid = '0x' . bin2hex(random_bytes(16));
    }

    protected function tearDown(): void
    {
        foreach ($this->sets as $set) {
            $set->close();
        }
        if (! is_dir($this->root)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($this->root);
    }

    /**
     * The installation's default browser, built by the factory, with the recording process host.
     */
    private function manager(): LocalChromeManager
    {
        $this->workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'bdt-lane-set-unit-test',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
        $manager = BrowserManagerFactory::create($this->workbench);
        if (! $manager instanceof LocalChromeManager) {
            $this->markTestSkipped('BROWSER.DEFAULT of this installation is not a local browser: ' . get_class($manager));
        }
        $this->processHost = new RecordingProcessHost(ProcessHostFactory::createForCurrentOs());
        (new \ReflectionProperty(LocalChromeManager::class, 'chromeProfileProcessHost'))->setValue($manager, $this->processHost);
        return $manager;
    }

    private function openSet(LocalChromeManager $manager, ?string $workingDir = null): BrowserLaneSetInterface
    {
        $set = $manager->openLaneSet($workingDir ?? $this->root, $this->behatConfig, $this->runUid);
        $this->sets[] = $set;
        return $set;
    }

    private function port(BrowserLaneLeaseInterface $lease): int
    {
        return $lease->getConfigFragment()->getBrowserConfig()['port'];
    }

    private function laneDir(int $lane): string
    {
        return BdtPaths::absolute($this->root, BdtPaths::FOLDER_CHROME_PROFILES, LaneNaming::laneId($this->runUid, $lane));
    }

    /**
     * Tries the port lock through a handle of its own: on every OS a second handle cannot take a held flock.
     */
    private function isLocked(int $port): bool
    {
        $path = BdtPaths::absolute($this->workbench->getInstallationPath(), BdtPaths::FOLDER_PORT_LOCKS)
            . DIRECTORY_SEPARATOR . 'port_' . $port . '.lock';
        if (! is_file($path)) {
            return false;
        }
        $handle = fopen($path, 'c');
        $won = flock($handle, LOCK_EX | LOCK_NB);
        if ($won) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
        return ! $won;
    }

    /**
     * Ports of the scheduled band whose lock is held right now, by anyone.
     *
     * @return int[]
     */
    private function lockedPortsOfBand(LocalChromeManager $manager): array
    {
        [$start, $end] = array_map('intval', explode('-', $manager->getPortBandScheduled()));
        return array_values(array_filter(range($start, $end), fn(int $port) => $this->isLocked($port)));
    }

    /**
     * Two lanes get two different ports of the configured scheduled band, both locked, each with its own
     * <run_uid>_lane<N> profile dir - and the fragment, file key and description RunParallel used before.
     */
    public function testTwoLanesGetDifferentPortsInTheBandBothLockedWithTheirOwnProfileDirs(): void
    {
        $manager = $this->manager();
        $set = $this->openSet($manager);
        $first = $set->reserveLane(1);
        $second = $set->reserveLane(2);
        [$start, $end] = array_map('intval', explode('-', $manager->getPortBandScheduled()));

        $this->assertNotSame($this->port($first), $this->port($second));
        foreach ([1 => $first, 2 => $second] as $lane => $lease) {
            $port = $this->port($lease);
            $this->assertGreaterThanOrEqual($start, $port);
            $this->assertLessThanOrEqual($end, $port);
            $this->assertTrue($this->isLocked($port), 'Lane ' . $lane . ' must hold its port lock');
            $this->assertDirectoryExists($this->laneDir($lane));
            $this->assertSame(LocalChromeManager::buildApiUrl($port), $lease->getConfigFragment()->getApiUrl());
            $this->assertNull($lease->getConfigFragment()->getBaseUrl());
            $this->assertSame($manager->getBrowserName(), $lease->getConfigFragment()->getBrowserName());
            $this->assertSame(
                BdtPaths::relative(BdtPaths::FOLDER_CHROME_PROFILES, LaneNaming::laneId($this->runUid, $lane)),
                $lease->getConfigFragment()->getBrowserConfig()['user_data_dir']
            );
            $this->assertSame((string) $port, $lease->getConfigFileKey());
            $this->assertSame('port ' . $port, $lease->describe());
        }
        $this->assertStringEndsWith(', lanes on ports ' . $start . '-' . $end, $set->describe());
    }

    /**
     * close() kills every Chrome bound to a lane dir of this run and removes those dirs while EVERY lane port
     * is still locked, and only then unlocks them. Another run's lane dir is not touched.
     */
    public function testCloseKillsAndRemovesEveryLaneOfTheRunBeforeItUnlocksAnyPort(): void
    {
        $manager = $this->manager();
        $set = $this->openSet($manager);
        $ports = [$this->port($set->reserveLane(1)), $this->port($set->reserveLane(2))];
        $foreignDir = BdtPaths::ensure($this->root, BdtPaths::FOLDER_CHROME_PROFILES, LaneNaming::laneId('0xother', 1));
        $this->processHost->processes = [424242 => 'chrome.exe --type=renderer --user-data-dir="' . $this->laneDir(1) . '"'];
        $this->processHost->lockProbe = fn(): bool => $this->isLocked($ports[0]) && $this->isLocked($ports[1]);

        $set->close();

        $this->assertSame([
            ['kill', '424242', true],
            ['remove', LaneNaming::laneId($this->runUid, 1), true],
            ['remove', LaneNaming::laneId($this->runUid, 2), true]
        ], $this->processHost->events);
        $this->assertFalse($this->isLocked($ports[0]));
        $this->assertFalse($this->isLocked($ports[1]));
        $this->assertDirectoryDoesNotExist($this->laneDir(1));
        $this->assertDirectoryDoesNotExist($this->laneDir(2));
        $this->assertDirectoryExists($foreignDir);
    }

    /**
     * A failing cleanup in close() is logged, not thrown, and does not keep a single lock. A second close()
     * does nothing.
     */
    public function testCloseNeverThrowsAndStillUnlocksEveryPortWhenTheCleanupFails(): void
    {
        $manager = $this->manager();
        $set = $this->openSet($manager);
        $ports = [$this->port($set->reserveLane(1)), $this->port($set->reserveLane(2))];
        $this->processHost->listFailure = new RuntimeException('Simulated process enumeration failure');

        $set->close();
        $set->close();

        $this->assertFalse($this->isLocked($ports[0]));
        $this->assertFalse($this->isLocked($ports[1]));
        $this->assertSame(1, $this->processHost->listCalls, 'A second close() must not clean up again');
    }

    /**
     * After a feature the lane's Chrome is reaped and its dir removed while the lane keeps its port; before the
     * next feature the dir is created again.
     */
    public function testResetAfterFeatureReapsTheLaneKeepingItsPortAndPrepareForFeatureRecreatesIt(): void
    {
        $manager = $this->manager();
        $lease = $this->openSet($manager)->reserveLane(1);
        $port = $this->port($lease);
        $this->processHost->lockProbe = fn(): bool => $this->isLocked($port);

        $lease->resetAfterFeature();

        $this->assertSame([['remove', LaneNaming::laneId($this->runUid, 1), true]], $this->processHost->events);
        $this->assertDirectoryDoesNotExist($this->laneDir(1));
        $this->assertTrue($this->isLocked($port));

        $lease->prepareForFeature();

        $this->assertDirectoryExists($this->laneDir(1));
        $this->assertTrue($this->isLocked($port));
    }

    /**
     * A lane given back early (its setup failed after the reservation) is reaped while its port is still
     * locked, then unlocked - and only its own port: the other lanes keep theirs.
     */
    public function testReleasingOneLaneEarlyReapsItThenFreesOnlyItsPort(): void
    {
        $manager = $this->manager();
        $set = $this->openSet($manager);
        $first = $set->reserveLane(1);
        $second = $set->reserveLane(2);
        $this->processHost->lockProbe = fn(): bool => $this->isLocked($this->port($first));

        $first->release();

        $this->assertSame([['remove', LaneNaming::laneId($this->runUid, 1), true]], $this->processHost->events);
        $this->assertFalse($this->isLocked($this->port($first)));
        $this->assertTrue($this->isLocked($this->port($second)));
    }

    /**
     * A lane whose profile dir cannot be created fails, and the port it had locked for it is free again at
     * once: the caller has no lease that could release it.
     */
    public function testALaneWhoseProfileDirCannotBeCreatedKeepsNoPortLocked(): void
    {
        $manager = $this->manager();
        // A FILE where the data folder must be makes every directory below it impossible to create.
        $blocked = $this->root . DIRECTORY_SEPARATOR . 'blocked';
        mkdir($blocked);
        file_put_contents($blocked . DIRECTORY_SEPARATOR . 'data', 'not a directory');
        $set = $this->openSet($manager, $blocked);
        $lockedBefore = $this->lockedPortsOfBand($manager);

        try {
            $set->reserveLane(1);
            $this->fail('The lane must fail when its profile dir cannot be created');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Could not create BDT directory', $e->getMessage());
        }

        $this->assertSame($lockedBefore, $this->lockedPortsOfBand($manager));
    }

    /**
     * Without a list of active runs only the age sweep runs; with one, the identity sweep reclaims the lane
     * dirs of every run not on it and leaves the others. Every line names the sweep that produced it.
     */
    public function testIdentitySweepRunsOnlyWithAListOfActiveRunsAndTheAgeSweepAlways(): void
    {
        $manager = $this->manager();
        $set = $this->openSet($manager);
        $profiles = BdtPaths::ensure($this->root, BdtPaths::FOLDER_CHROME_PROFILES);
        $deadRunDir = BdtPaths::ensure($this->root, BdtPaths::FOLDER_CHROME_PROFILES, LaneNaming::laneId('0xdead', 1));
        $liveRunDir = BdtPaths::ensure($this->root, BdtPaths::FOLDER_CHROME_PROFILES, LaneNaming::laneId('0xlive', 1));
        $abandoned = $profiles . DIRECTORY_SEPARATOR . 'interactive9999';
        mkdir($abandoned);
        touch($abandoned, time() - LocalChromeManager::STALE_PROFILE_MAX_AGE_SECONDS - 60);

        $withoutList = $set->sweepLeftovers(null);

        $this->assertSame([['sweep' => 'BDT stale profile sweep', 'line' => 'Removed abandoned profile dir ' . $abandoned]], $withoutList);
        $this->assertDirectoryExists($deadRunDir);

        $withList = $set->sweepLeftovers([$this->runUid, '0xlive']);

        $this->assertSame([['sweep' => 'BDT orphan run sweep', 'line' => 'Removed profile dir of inactive run: ' . $deadRunDir]], $withList);
        $this->assertDirectoryDoesNotExist($deadRunDir);
        $this->assertDirectoryExists($liveRunDir);
    }
}

/**
 * Process host that reports a scripted process list and records kills and dir removals - each with whether
 * the probed port locks were held at that moment - instead of touching the processes of the machine.
 *
 * WHY THE REAL HOST BEHIND IT: path normalization and dir removal must behave as in production, or the
 * identity match and the removal would be tested against a fake.
 */
class RecordingProcessHost implements ProcessHostInterface
{
    /** @var array<int,string> PID => command line reported by listCommandLines() */
    public array $processes = [];

    /** Thrown by listCommandLines() when set */
    public ?\Throwable $listFailure = null;

    /** fn(): bool - TRUE when every port lock under test is held; recorded with each event */
    public ?\Closure $lockProbe = null;

    /** @var array<int,array{0:string,1:string,2:?bool}> [kind, PID or dir name, locks held] */
    public array $events = [];

    public int $listCalls = 0;

    public function __construct(private ProcessHostInterface $real)
    {
    }

    public function launchDetached(string $executable, array $arguments): string
    {
        throw new RuntimeException('No browser may be launched in this test');
    }

    public function getLastCommandExitCode(): ?int
    {
        return null;
    }

    public function getImageNameForExecutable(?string $executable): string
    {
        return $this->real->getImageNameForExecutable($executable);
    }

    public function findPidListeningOn(int $port): ?int
    {
        return null;
    }

    public function getCommandLine(int $pid): ?string
    {
        return $this->processes[$pid] ?? null;
    }

    public function listCommandLines(string $imageName): ?array
    {
        $this->listCalls++;
        if ($this->listFailure !== null) {
            throw $this->listFailure;
        }
        return $this->processes;
    }

    public function killTree(int $pid): void
    {
        $this->events[] = ['kill', (string) $pid, $this->lockProbe === null ? null : ($this->lockProbe)()];
    }

    public function removeDirectoryTree(string $dir): bool
    {
        $this->events[] = ['remove', basename($dir), $this->lockProbe === null ? null : ($this->lockProbe)()];
        return $this->real->removeDirectoryTree($dir);
    }

    public function normalizePath(string $path): string
    {
        return $this->real->normalizePath($path);
    }

    public function getDirectorySeparator(): string
    {
        return $this->real->getDirectorySeparator();
    }
}
