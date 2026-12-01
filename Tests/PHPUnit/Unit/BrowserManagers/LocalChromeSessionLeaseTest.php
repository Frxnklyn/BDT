<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\BrowserManagers;

use axenox\BDT\Behat\BrowserManagers\BrowserLeaseInterface;
use axenox\BDT\Behat\BrowserManagers\LocalChromeManager;
use axenox\BDT\Behat\BrowserManagers\ProcessHosts\ProcessHostFactory;
use axenox\BDT\Behat\Common\BdtPaths;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\TestCase;

/**
 * Covers the interactive session a local browser reserves for RunTest: port, profile dir, generated-config
 * values and the release order.
 *
 * WHY: this logic moved out of RunTest into LocalChromeManager::reserveSession(). The texts and names must
 * stay as they were (console line, config file key, profile dir), the port must stay locked until the profile
 * is reaped - otherwise another run reclaims the port and its fresh profile dir is deleted by our reap - and
 * a failed reservation must not keep the port locked, because the caller has no lease to release.
 *
 * ISOLATION: the workbench is a stub whose installation path is a throwaway temp dir, so the port locks and
 * profile dirs of these tests never touch the real installation. The band is a single port found free at
 * set-up, set through the per-project bdt_parallel.yml override next to a throwaway behat.yml. The reap
 * itself is replaced by a recording one and the process snapshot is empty: process enumeration is
 * OS-dependent and not what is tested here.
 */
class LocalChromeSessionLeaseTest extends TestCase
{
    private string $root;
    private string $behatConfig;
    private string $executable;
    private int $port;
    private ?RecordingProcessHost $host = null;

    /** @var BrowserLeaseInterface[] Leases released in tearDown, so no lock handle outlives a test */
    private array $leases = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bdt_local_lease_' . bin2hex(random_bytes(6));
        mkdir($this->root, 0777, true);
        $this->behatConfig = $this->root . DIRECTORY_SEPARATOR . 'behat.yml';
        file_put_contents($this->behatConfig, "default: ~\n");
        $this->executable = $this->root . DIRECTORY_SEPARATOR . 'chrome.exe';
        file_put_contents($this->executable, '');

        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server, 'Could not find a free port: ' . $errstr);
        $name = (string) stream_socket_get_name($server, false);
        $this->port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($server);
        file_put_contents(
            $this->root . DIRECTORY_SEPARATOR . 'bdt_parallel.yml',
            "port_band_interactive: '" . $this->port . '-' . $this->port . "'\n"
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->leases as $lease) {
            try {
                $lease->release();
            } catch (\Throwable $ignored) {
                // Test cleanup only; the assertions already ran.
            }
        }
        $this->host?->closeAll();
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($this->root);
    }

    private function manager(): RecordingLocalChromeManager
    {
        if ($this->host === null) {
            $this->host = new RecordingProcessHost(ProcessHostFactory::createForCurrentOs());
        }
        $workbench = $this->createStub(WorkbenchInterface::class);
        $workbench->method('getInstallationPath')->willReturn($this->root);
        $manager = new RecordingLocalChromeManager($workbench, 'local-chrome');
        // An existing file, absolute: reserveSession() refuses an executable that is not a file, and the
        // profile-dir test passes a different working dir that a relative path would be resolved against.
        $manager->setExecutable($this->executable);
        $manager->portLockPath = BdtPaths::absolute($this->root, BdtPaths::FOLDER_PORT_LOCKS)
            . DIRECTORY_SEPARATOR . 'port_' . $this->port . '.lock';
        // No process of the machine running the test is ever enumerated or killed (see RecordingProcessHost).
        (new \ReflectionProperty(LocalChromeManager::class, 'chromeProfileProcessHost'))->setValue($manager, $this->host);
        return $manager;
    }

    private function reserve(LocalChromeManager $manager, ?string $workingDir = null): BrowserLeaseInterface
    {
        $lease = $manager->reserveSession($workingDir ?? $this->root, $this->behatConfig);
        $this->leases[] = $lease;
        return $lease;
    }

    private function profileDirRelative(): string
    {
        return BdtPaths::relative(BdtPaths::FOLDER_CHROME_PROFILES, 'interactive' . $this->port);
    }

    /**
     * The lease carries what RunTest wrote and printed before: the local fragment, the port as file key (so
     * the config stays behat_interactive_<port>.yml), the allocation line, and an existing interactive<port>
     * profile dir.
     */
    public function testLeaseDescribesTheSessionAsBefore(): void
    {
        $lease = $this->reserve($this->manager());
        $fragment = $lease->getConfigFragment();

        $this->assertSame('http://127.0.0.1:' . $this->port, $fragment->getApiUrl());
        $this->assertNull($fragment->getBaseUrl());
        $this->assertSame('local-chrome', $fragment->getBrowserName());
        $this->assertSame(['port' => $this->port, 'user_data_dir' => $this->profileDirRelative()], $fragment->getBrowserConfig());
        $this->assertSame((string) $this->port, $lease->getConfigFileKey());
        $this->assertSame('Allocated port ' . $this->port . ' (band ' . $this->port . '-' . $this->port . ')', $lease->describe());
        $this->assertDirectoryExists($this->root . DIRECTORY_SEPARATOR . $this->profileDirRelative());
    }

    /**
     * release() reaps the profile while the port is still locked, then unlocks it: the same port can be
     * reserved again afterwards.
     */
    public function testReleaseReapsTheProfileBeforeItUnlocksThePort(): void
    {
        $manager = $this->manager();
        $lease = $this->reserve($manager);

        $lease->release();

        $this->assertSame([[
            'dir' => $this->root . DIRECTORY_SEPARATOR . $this->profileDirRelative(),
            'label' => 'BDT interactive cleanup',
            'settle' => 1_000_000,
            'portLocked' => true
        ]], $manager->reaps);
        $this->assertSame((string) $this->port, $this->reserve($this->manager())->getConfigFileKey());
    }

    /**
     * A second release() does nothing: it neither reaps again nor unlocks the port that meanwhile belongs to
     * the next session.
     */
    public function testReleaseIsIdempotent(): void
    {
        $first = $this->manager();
        $lease = $this->reserve($first);
        $lease->release();
        $this->reserve($this->manager());

        $lease->release();

        $this->assertCount(1, $first->reaps);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Port band ' . $this->port . '-' . $this->port . ' exhausted');
        $this->reserve($this->manager());
    }

    /**
     * When the profile dir cannot be created after the port was locked, the reservation fails and the port
     * is free again - the caller has no lease that could release it.
     */
    public function testPortIsGivenBackWhenTheProfileDirCannotBeCreated(): void
    {
        // A FILE where the data folder must be makes every directory below it impossible to create.
        $blocked = $this->root . DIRECTORY_SEPARATOR . 'blocked';
        mkdir($blocked);
        file_put_contents($blocked . DIRECTORY_SEPARATOR . 'data', 'not a directory');

        try {
            $this->reserve($this->manager(), $blocked);
            $this->fail('The reservation must fail when the profile dir cannot be created');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Could not create BDT directory', $e->getMessage());
        }

        $this->assertSame((string) $this->port, $this->reserve($this->manager())->getConfigFileKey());
    }

    /**
     * A RunTest killed hard leaves its browser listening on its port. The next RunTest kills it while holding
     * that port's free lock, removes its profile dir and gets THE SAME port instead of moving on to the next one.
     */
    public function testAPortHeldByALeftoverOfADeadSessionIsReclaimedAndReused(): void
    {
        $leftoverDir = BdtPaths::ensure($this->root, BdtPaths::FOLDER_CHROME_PROFILES, 'interactive' . $this->port);
        $manager = $this->manager();
        $this->host->listen($this->port, 5151, 'chrome.exe --user-data-dir="' . $leftoverDir . '"');
        $this->host->lockProbe = fn(): bool => $this->isHeld($manager->portLockPath);

        $lease = $this->reserve($manager);

        $this->assertSame((string) $this->port, $lease->getConfigFileKey());
        $this->assertSame([
            ['kill', '5151', true],
            ['remove', 'interactive' . $this->port, true]
        ], $this->host->events, 'Killed and removed while this session holds the port lock');
        $this->assertDirectoryExists($leftoverDir, 'The new session recreated its own profile dir');
    }

    /**
     * Before reserving, the session reaps every interactive<port> dir whose port lock is free - its session
     * died without releasing, however young the dir is - and keeps one whose lock is held by a live session,
     * however old. A lane dir is never touched by RunTest.
     */
    public function testReserveSessionReapsOnlyInteractiveDirsWhosePortLockIsFree(): void
    {
        $profiles = BdtPaths::ensure($this->root, BdtPaths::FOLDER_CHROME_PROFILES);
        $dead = $profiles . DIRECTORY_SEPARATOR . 'interactive9999';
        $live = $profiles . DIRECTORY_SEPARATOR . 'interactive9998';
        $lane = $profiles . DIRECTORY_SEPARATOR . '0xdead_lane1';
        mkdir($dead);
        mkdir($live);
        mkdir($lane);
        touch($live, time() - 30 * 24 * 3600);
        $lockDir = BdtPaths::ensure($this->root, BdtPaths::FOLDER_PORT_LOCKS);
        $liveLock = fopen($lockDir . DIRECTORY_SEPARATOR . 'port_9998.lock', 'c');
        $this->assertTrue(flock($liveLock, LOCK_EX | LOCK_NB));
        $manager = $this->manager();
        $this->host->lockProbe = fn(): bool => $this->isHeld($lockDir . DIRECTORY_SEPARATOR . 'port_9999.lock');
        try {
            $this->reserve($manager);
        } finally {
            flock($liveLock, LOCK_UN);
            fclose($liveLock);
        }

        $this->assertSame([['remove', 'interactive9999', true]], $this->host->events, 'Only the dead session is reaped, while this process holds its port lock');
        $this->assertDirectoryDoesNotExist($dead);
        $this->assertDirectoryExists($live);
        $this->assertDirectoryExists($lane);
        $this->assertFalse($this->isHeld($lockDir . DIRECTORY_SEPARATOR . 'port_9999.lock'), 'The reap gives the lock back');
    }

    /**
     * Tries a lock through a handle of its own: on every OS a second handle cannot take a held flock.
     */
    private function isHeld(string $lockPath): bool
    {
        $handle = fopen($lockPath, 'c');
        $won = flock($handle, LOCK_EX | LOCK_NB);
        if ($won) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
        return ! $won;
    }
}

/**
 * Local manager whose OWN reap (the release step of its leases) only records its arguments and whether the
 * session's port was still locked. Reaps of the leftover reclaimer go through the recording process host.
 */
class RecordingLocalChromeManager extends LocalChromeManager
{
    /** Lock file of the port under test, probed during the reap */
    public string $portLockPath = '';

    /** @var array<int,array<string,mixed>> One entry per reap */
    public array $reaps = [];

    /**
     * Records the call instead of enumerating and killing browser processes.
     */
    protected function reapProfileDirQuietly(string $absProfileDir, string $logLabel, int $settleMicroseconds): void
    {
        $this->reaps[] = [
            'dir' => $absProfileDir,
            'label' => $logLabel,
            'settle' => $settleMicroseconds,
            'portLocked' => $this->isPortLockHeldElsewhere()
        ];
    }

    /**
     * Tries the lock through a handle of its own: on every OS a second handle cannot take a held flock.
     */
    private function isPortLockHeldElsewhere(): bool
    {
        $handle = @fopen($this->portLockPath, 'c');
        if ($handle === false) {
            return false;
        }
        $won = flock($handle, LOCK_EX | LOCK_NB);
        if ($won) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
        return ! $won;
    }
}
