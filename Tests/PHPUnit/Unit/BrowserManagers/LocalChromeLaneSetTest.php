<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\BrowserManagers;

use axenox\BDT\Behat\BrowserManagers\BrowserLaneLeaseInterface;
use axenox\BDT\Behat\BrowserManagers\BrowserLaneSetInterface;
use axenox\BDT\Behat\BrowserManagers\LocalChromeManager;
use axenox\BDT\Behat\BrowserManagers\ProcessHosts\ProcessHostFactory;
use axenox\BDT\Behat\Common\BdtPaths;
use axenox\BDT\Behat\Common\LaneNaming;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\TestCase;

/**
 * Covers the lanes a local browser reserves for RunParallel: ports, port locks, profile dirs, the per-feature
 * reset, the startup sweeps and the end-of-run close.
 *
 * WHY: the names are a contract between runs (port locks, <run_uid>_lane<N> profile dirs), every lane Chrome of
 * the run must be gone before any lane port is unlocked - otherwise another run takes the port and meets our
 * dying browser - and a lane that fails or is given back early must not keep its port locked.
 *
 * ISOLATION: the manager is built directly with explicit UXON and a private scheduled band (BAND) far from the
 * shipped bands and from Chrome's default 9222, so the test neither depends on this installation's browser
 * configuration nor competes with a real fleet for ports. The workbench is a stub whose installation path is a
 * throwaway dir, so port locks and lane profile dirs never touch the real installation; every set is closed in
 * tearDown. The manager's process host is replaced by a recording one that reports a scripted process list and
 * records kills instead of executing them, so no process of the machine running the test is enumerated or
 * killed; dir removal is delegated to the real host.
 */
class LocalChromeLaneSetTest extends TestCase
{
    private const BAND_START = 59100;
    private const BAND_END = 59109;

    private string $root;
    private string $behatConfig;
    private string $runUid;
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
        $this->processHost?->closeAll();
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
     * A local manager with explicit UXON and the test band, using the recording process host.
     */
    private function manager(): LocalChromeManager
    {
        $workbench = $this->createStub(WorkbenchInterface::class);
        $workbench->method('getInstallationPath')->willReturn($this->root);
        $manager = new LocalChromeManager($workbench, 'local-chrome');
        $manager->importUxonObject(new UxonObject([
            'executable' => 'chrome.exe',
            'headless' => true,
            'port_band_scheduled' => self::BAND_START . '-' . self::BAND_END
        ]));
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
        $path = BdtPaths::absolute($this->root, BdtPaths::FOLDER_PORT_LOCKS)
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
    private function lockedPortsOfBand(): array
    {
        return array_values(array_filter(range(self::BAND_START, self::BAND_END), fn(int $port) => $this->isLocked($port)));
    }

    /**
     * Two lanes get two different ports of the configured scheduled band, both locked, each with its own
     * <run_uid>_lane<N> profile dir - with the local fragment, the port as file key and the port as description.
     */
    public function testTwoLanesGetDifferentPortsInTheBandBothLockedWithTheirOwnProfileDirs(): void
    {
        $manager = $this->manager();
        $set = $this->openSet($manager);
        $first = $set->reserveLane(1);
        $second = $set->reserveLane(2);
        [$start, $end] = [self::BAND_START, self::BAND_END];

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
        $lockedBefore = $this->lockedPortsOfBand();

        try {
            $set->reserveLane(1);
            $this->fail('The lane must fail when its profile dir cannot be created');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Could not create BDT directory', $e->getMessage());
        }

        $this->assertSame($lockedBefore, $this->lockedPortsOfBand());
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

        $withoutList = $set->sweepLeftovers(null, null);

        $this->assertSame([['sweep' => 'BDT stale profile sweep', 'line' => 'Removed abandoned profile dir ' . $abandoned]], $withoutList);
        $this->assertDirectoryExists($deadRunDir);

        $withList = $set->sweepLeftovers([$this->runUid, '0xlive'], null);

        $this->assertSame([['sweep' => 'BDT orphan run sweep', 'line' => 'Removed profile dir of inactive run: ' . $deadRunDir]], $withList);
        $this->assertDirectoryDoesNotExist($deadRunDir);
        $this->assertDirectoryExists($liveRunDir);
    }

    /**
     * The age sweep never treats a profile as abandoned before the longest a run may last: a dir older than the
     * fixed minimum but younger than the longest run is kept; once older than both, it is reaped. Unknown
     * (NULL) and a shorter longest run fall back to the minimum.
     */
    public function testTheAgeSweepWaitsAtLeastAsLongAsTheLongestRun(): void
    {
        $set = $this->openSet($this->manager());
        $minimum = LocalChromeManager::STALE_PROFILE_MAX_AGE_SECONDS;
        $dir = BdtPaths::ensure($this->root, BdtPaths::FOLDER_CHROME_PROFILES, LaneNaming::laneId('0xlong', 1));
        touch($dir, time() - $minimum - 3600);

        $this->assertSame([], $set->sweepLeftovers(null, $minimum + 7200), 'A run may still own it');
        $this->assertDirectoryExists($dir);

        $this->assertSame([['sweep' => 'BDT stale profile sweep', 'line' => 'Removed abandoned profile dir ' . $dir]], $set->sweepLeftovers(null, 60));
        $this->assertDirectoryDoesNotExist($dir);

        $unknown = BdtPaths::ensure($this->root, BdtPaths::FOLDER_CHROME_PROFILES, LaneNaming::laneId('0xunknown', 1));
        touch($unknown, time() - $minimum - 60);
        $set->sweepLeftovers(null, null);
        $this->assertDirectoryDoesNotExist($unknown);
    }

    /**
     * A browser of a dead BDT run still listens on the first port of the band. Its lock is free (the owner is
     * gone), so the lane gets THAT port: the orphan is killed while the lock is held, its profile dir removed,
     * and only then the lane's own dir is created.
     */
    public function testAnOwnLeftoverOnAPortWithAFreeLockIsReclaimedAndTheSamePortIsUsed(): void
    {
        $manager = $this->manager();
        $leftoverDir = BdtPaths::ensure($this->root, BdtPaths::FOLDER_CHROME_PROFILES, LaneNaming::laneId('0xdead', 1));
        $this->processHost->listen(self::BAND_START, 4242, 'chrome.exe --remote-debugging-port=' . self::BAND_START
            . ' --user-data-dir="' . $leftoverDir . '"');
        $this->processHost->lockProbe = fn(): bool => $this->isLocked(self::BAND_START);

        $lease = $this->openSet($manager)->reserveLane(1);

        $this->assertSame(self::BAND_START, $this->port($lease));
        $this->assertSame([['kill', '4242', true], ['remove', '0xdead_lane1', true]], $this->processHost->events);
        $this->assertDirectoryDoesNotExist($leftoverDir);
        $this->assertDirectoryExists($this->laneDir(1));
    }

    /**
     * A process whose profile is not a BDT one is never killed: the port is skipped, as a bound port always was.
     */
    public function testAForeignProcessOnAPortIsSkipped(): void
    {
        $manager = $this->manager();
        $this->processHost->listen(self::BAND_START, 4243, 'chrome.exe --user-data-dir="C:\\Users\\someone\\AppData\\Local\\Google\\Chrome\\User Data"');

        $lease = $this->openSet($manager)->reserveLane(1);

        $this->assertSame(self::BAND_START + 1, $this->port($lease));
        $this->assertSame([], $this->processHost->events);
    }

    /**
     * A listener whose command line cannot be read is never killed either.
     */
    public function testAListenerWithAnUnreadableCommandLineIsSkipped(): void
    {
        $manager = $this->manager();
        $this->processHost->listen(self::BAND_START, 4244, null);

        $lease = $this->openSet($manager)->reserveLane(1);

        $this->assertSame(self::BAND_START + 1, $this->port($lease));
        $this->assertSame([], $this->processHost->events);
    }

    /**
     * A port whose lock another process holds is live by definition: it is not even inspected, although a BDT
     * browser listens on it.
     */
    public function testAPortWhoseLockIsHeldElsewhereIsNeverInspected(): void
    {
        $manager = $this->manager();
        $liveDir = BdtPaths::ensure($this->root, BdtPaths::FOLDER_CHROME_PROFILES, LaneNaming::laneId('0xlive', 1));
        $this->processHost->listen(self::BAND_START, 4245, 'chrome.exe --user-data-dir="' . $liveDir . '"');
        $lockDir = BdtPaths::ensure($this->root, BdtPaths::FOLDER_PORT_LOCKS);
        $foreignLock = fopen($lockDir . DIRECTORY_SEPARATOR . 'port_' . self::BAND_START . '.lock', 'c');
        $this->assertTrue(flock($foreignLock, LOCK_EX | LOCK_NB));
        try {
            $lease = $this->openSet($manager)->reserveLane(1);
        } finally {
            flock($foreignLock, LOCK_UN);
            fclose($foreignLock);
        }

        $this->assertSame(self::BAND_START + 1, $this->port($lease));
        $this->assertNotContains(self::BAND_START, $this->processHost->inspectedPorts);
        $this->assertSame([], $this->processHost->events);
        $this->assertDirectoryExists($liveDir);
    }

    /**
     * Two runs at the same time both have a lane 1: their leases carry different ports and therefore different
     * config file keys, so their lane configs can never share a file.
     */
    public function testLaneOneOfTwoConcurrentRunsGetsDifferentConfigFileKeys(): void
    {
        $manager = $this->manager();
        $first = $this->openSet($manager)->reserveLane(1);
        $other = $manager->openLaneSet($this->root, $this->behatConfig, '0x' . bin2hex(random_bytes(16)));
        $this->sets[] = $other;
        $second = $other->reserveLane(1);

        $this->assertNotSame($first->getConfigFileKey(), $second->getConfigFileKey());
    }
}
