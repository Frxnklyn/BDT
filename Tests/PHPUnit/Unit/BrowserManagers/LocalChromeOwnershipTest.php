<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\BrowserManagers;

use axenox\BDT\Behat\BrowserManagers\BrowserLaneSetInterface;
use axenox\BDT\Behat\BrowserManagers\BrowserLeaseInterface;
use axenox\BDT\Behat\BrowserManagers\LocalChromeLeftoverReclaimer;
use axenox\BDT\Behat\BrowserManagers\LocalChromeManager;
use axenox\BDT\Behat\BrowserManagers\ProcessHosts\ProcessHostFactory;
use axenox\BDT\Behat\Common\BdtPaths;
use axenox\BDT\Behat\Common\LaneNaming;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\TestCase;

/**
 * Pins that BDT kills only browsers of THIS installation - the one ownership rule
 * (ChromeProfileReaperTrait::isProfileOfThisInstallation()) behind the port reclaim, the interactive sweep, the
 * age sweep and doStart()'s leftover check.
 *
 * WHY: installations on one server ship the same port bands and the same profile names ("interactive<port>"),
 * and each has its own lock folder. A port whose lock THIS installation wins can therefore be bound by a LIVE
 * browser of another installation. Killing it because its path also contains "\chrome_profiles\interactive<port>"
 * breaks a tester's run in a different installation.
 *
 * ISOLATION: two throwaway installation roots side by side ("ours" and "other"), each with its own
 * chrome_profiles folder. The managers are built directly with explicit UXON and private bands; the process
 * host is a recording one, so the "browsers" are scripted command lines on real listening sockets and nothing
 * of the machine running the test is enumerated or killed.
 */
class LocalChromeOwnershipTest extends TestCase
{
    private const INTERACTIVE_PORT = 59130;
    private const LANE_PORT = 59132;

    private string $base;
    private string $ours;
    private string $other;
    private string $executable;
    private ?RecordingProcessHost $host = null;
    private ?string $junction = null;

    /** @var BrowserLeaseInterface[] */
    private array $leases = [];

    /** @var BrowserLaneSetInterface[] */
    private array $sets = [];

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bdt_ownership_' . bin2hex(random_bytes(6));
        $this->ours = $this->base . DIRECTORY_SEPARATOR . 'ours';
        $this->other = $this->base . DIRECTORY_SEPARATOR . 'other';
        BdtPaths::ensure($this->ours, BdtPaths::FOLDER_CHROME_PROFILES);
        BdtPaths::ensure($this->other, BdtPaths::FOLDER_CHROME_PROFILES);
        $this->executable = $this->ours . DIRECTORY_SEPARATOR . 'chrome.exe';
        file_put_contents($this->executable, '');
        $this->host = new RecordingProcessHost(ProcessHostFactory::createForCurrentOs());
    }

    protected function tearDown(): void
    {
        foreach ($this->leases as $lease) {
            try {
                $lease->release();
            } catch (\Throwable $ignored) {
                // Test cleanup only.
            }
        }
        foreach ($this->sets as $set) {
            $set->close();
        }
        $this->host->closeAll();
        // The junction is removed FIRST, so the recursive delete below never walks into the folder it points to.
        if ($this->junction !== null) {
            @rmdir($this->junction);
            @unlink($this->junction);
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($this->base);
    }

    /**
     * Our local manager: explicit UXON, private bands, the recording process host.
     *
     * @param array<string,mixed> $uxon Additional UXON properties
     */
    private function manager(array $uxon = []): LocalChromeManager
    {
        $workbench = $this->createStub(WorkbenchInterface::class);
        $workbench->method('getInstallationPath')->willReturn($this->ours);
        $manager = new LocalChromeManager($workbench, 'local-chrome');
        $manager->importUxonObject(new UxonObject($uxon + [
            'executable' => $this->executable,
            'headless' => true,
            'port_band_interactive' => self::INTERACTIVE_PORT . '-' . (self::INTERACTIVE_PORT + 1),
            'port_band_scheduled' => self::LANE_PORT . '-' . (self::LANE_PORT + 1)
        ]));
        (new \ReflectionProperty(LocalChromeManager::class, 'chromeProfileProcessHost'))->setValue($manager, $this->host);
        return $manager;
    }

    private function profileDir(string $root, string $name): string
    {
        return BdtPaths::ensure($root, BdtPaths::FOLDER_CHROME_PROFILES, $name);
    }

    private function chromeOn(string $dir): string
    {
        return 'chrome.exe --remote-debugging-port=1 --user-data-dir="' . $dir . '"';
    }

    /**
     * @return string[] PIDs the recording host was asked to kill
     */
    private function killed(): array
    {
        return array_values(array_map(fn(array $e) => $e[1], array_filter($this->host->events, fn(array $e) => $e[0] === 'kill')));
    }

    private function reserveSession(LocalChromeManager $manager): BrowserLeaseInterface
    {
        $lease = $manager->reserveSession($this->ours, $this->ours . DIRECTORY_SEPARATOR . 'behat.yml');
        $this->leases[] = $lease;
        return $lease;
    }

    /**
     * Another installation's tester runs on OUR first interactive port with the same profile name
     * "interactive<port>", and our root has a stale dir of that name. RunTest reaps our stale dir (its lock is
     * free) and takes the next port - the other installation's browser is never killed, neither by the
     * interactive sweep nor by the port reclaim.
     */
    public function testRunTestNeverKillsALiveBrowserOfAnotherInstallationOnItsPort(): void
    {
        $name = 'interactive' . self::INTERACTIVE_PORT;
        $ourStale = $this->profileDir($this->ours, $name);
        touch($ourStale, time() - 30 * 24 * 3600);
        $this->host->listen(self::INTERACTIVE_PORT, 7001, $this->chromeOn($this->profileDir($this->other, $name)));

        $lease = $this->reserveSession($this->manager());

        $this->assertSame((string) (self::INTERACTIVE_PORT + 1), $lease->getConfigFileKey());
        $this->assertSame([], $this->killed());
        $this->assertContains(['remove', $name, null], $this->host->events, 'Our own stale dir is still reaped');
    }

    /**
     * The lane set's age sweep removes our stale interactive dir but kills neither the other installation's
     * browser of the same name nor its lane browser.
     */
    public function testTheAgeSweepNeverKillsAnotherInstallationsBrowsers(): void
    {
        $name = 'interactive' . self::INTERACTIVE_PORT;
        $ourStale = $this->profileDir($this->ours, $name);
        touch($ourStale, time() - LocalChromeManager::STALE_PROFILE_MAX_AGE_SECONDS - 3600);
        $this->host->processes = [
            7002 => $this->chromeOn($this->profileDir($this->other, $name)),
            7003 => $this->chromeOn($this->profileDir($this->other, LaneNaming::laneId('0xother', 1)))
        ];
        $set = $this->manager()->openLaneSet($this->ours, $this->ours . DIRECTORY_SEPARATOR . 'behat.yml', '0xours');
        $this->sets[] = $set;

        $set->sweepLeftovers(null, null);

        $this->assertSame([], $this->killed());
        $this->assertDirectoryDoesNotExist($ourStale);
    }

    /**
     * doStart() finds another installation's live browser on its configured port: it refuses to kill it and fails
     * loudly as for any foreign process, although our root has a profile of the same name.
     */
    public function testDoStartTreatsAnotherInstallationsBrowserAsForeign(): void
    {
        $name = 'interactive' . self::INTERACTIVE_PORT;
        $manager = $this->manager(['port' => self::INTERACTIVE_PORT, 'user_data_dir' => $this->profileDir($this->ours, $name)]);
        $this->host->listen(self::INTERACTIVE_PORT, 7004, $this->chromeOn($this->profileDir($this->other, $name)));

        try {
            $manager->start();
            $this->fail('A foreign browser on the port must stop the start');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('FOREIGN process (PID 7004)', $e->getMessage());
        }
        $this->assertSame([], $this->killed());
    }

    /**
     * A lane browser of another installation on our first lane port is skipped, not killed.
     */
    public function testALaneBrowserOfAnotherInstallationIsNotKilled(): void
    {
        $this->host->listen(self::LANE_PORT, 7005, $this->chromeOn($this->profileDir($this->other, LaneNaming::laneId('0xother', 1))));
        $set = $this->manager()->openLaneSet($this->ours, $this->ours . DIRECTORY_SEPARATOR . 'behat.yml', '0xours');
        $this->sets[] = $set;

        $lease = $set->reserveLane(1);

        $this->assertSame((string) (self::LANE_PORT + 1), $lease->getConfigFileKey());
        $this->assertSame([], $this->killed());
    }

    /**
     * Our own leftovers are still reclaimed on their port: an interactive browser whose dir is already gone from
     * our root (only the port reclaim can find it) and a lane browser of a dead run of ours.
     */
    public function testOurOwnInteractiveAndLaneLeftoversAreStillReclaimed(): void
    {
        $goneDir = BdtPaths::absolute($this->ours, BdtPaths::FOLDER_CHROME_PROFILES, 'interactive' . self::INTERACTIVE_PORT);
        $this->host->listen(self::INTERACTIVE_PORT, 7006, $this->chromeOn($goneDir));
        $this->host->listen(self::LANE_PORT, 7007, $this->chromeOn($this->profileDir($this->ours, LaneNaming::laneId('0xdead', 1))));
        $manager = $this->manager();

        $session = $this->reserveSession($manager);
        $set = $manager->openLaneSet($this->ours, $this->ours . DIRECTORY_SEPARATOR . 'behat.yml', '0xours');
        $this->sets[] = $set;
        $lane = $set->reserveLane(1);

        $this->assertSame((string) self::INTERACTIVE_PORT, $session->getConfigFileKey());
        $this->assertSame((string) self::LANE_PORT, $lane->getConfigFileKey());
        $this->assertSame(['7006', '7007'], $this->killed());
    }

    /**
     * The rule itself, for the cases the scenarios above do not reach: a lane dir name is ours when our root has
     * it, even from a deleted release path; an interactive dir from a deleted release path, a lane name our root
     * does not have, a path without a separator and a command line without a profile are not. OS-neutral: the
     * paths are built with DIRECTORY_SEPARATOR and parsed by the current OS's process host.
     */
    public function testTheOwnershipRuleCoversDeletedReleasesAndUnresolvablePaths(): void
    {
        $reclaimer = $this->reclaimer();
        $deleted = $this->base . DIRECTORY_SEPARATOR . 'deleted_release';
        $ourLane = LaneNaming::laneId('0xmine', 1);
        $this->profileDir($this->ours, $ourLane);

        $this->assertFalse($reclaimer->isOwnLeftover($this->chromeOn(BdtPaths::absolute($deleted, BdtPaths::FOLDER_CHROME_PROFILES, 'interactive9201'))));
        $this->assertTrue($reclaimer->isOwnLeftover($this->chromeOn(BdtPaths::absolute($deleted, BdtPaths::FOLDER_CHROME_PROFILES, $ourLane))));
        $this->assertFalse($reclaimer->isOwnLeftover($this->chromeOn(BdtPaths::absolute($deleted, BdtPaths::FOLDER_CHROME_PROFILES, LaneNaming::laneId('0xnotmine', 1)))));
        $this->assertFalse($reclaimer->isOwnLeftover('chrome.exe --user-data-dir=nodir'));
        $this->assertFalse($reclaimer->isOwnLeftover('chrome.exe --headless'));
    }

    /**
     * A browser launched through a deploy junction (an older release folder whose "data" is a junction into the
     * shared data folder) is ours, although its path string differs from our root.
     *
     * WHY WINDOWS ONLY: deploy junctions (mklink /J) are a Windows layout; on other systems the same case is a
     * symlink, which this test does not model.
     */
    public function testABrowserLaunchedThroughADeployJunctionIsOurs(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Deploy junctions (mklink /J) exist only on Windows.');
        }
        $release = $this->base . DIRECTORY_SEPARATOR . 'release_old';
        mkdir($release);
        $this->junction = $release . DIRECTORY_SEPARATOR . 'data';
        exec('cmd /c mklink /J "' . $this->junction . '" "' . $this->ours . DIRECTORY_SEPARATOR . 'data" 2>nul', $output, $exitCode);
        $this->assertSame(0, $exitCode, 'Could not create the junction');

        $this->assertTrue($this->reclaimer()->isOwnLeftover($this->chromeOn(BdtPaths::absolute($release, BdtPaths::FOLDER_CHROME_PROFILES, 'interactive9201'))));
    }

    /**
     * A reclaimer for our root with the recording process host; it judges ownership only.
     */
    private function reclaimer(): LocalChromeLeftoverReclaimer
    {
        return new LocalChromeLeftoverReclaimer(
            $this->createStub(WorkbenchInterface::class),
            $this->host,
            BdtPaths::absolute($this->ours, BdtPaths::FOLDER_CHROME_PROFILES),
            $this->executable
        );
    }
}
