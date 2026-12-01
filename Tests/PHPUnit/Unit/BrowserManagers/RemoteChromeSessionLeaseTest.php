<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\BrowserManagers;

use axenox\BDT\Behat\BrowserManagers\BrowserLeaseInterface;
use axenox\BDT\Behat\BrowserManagers\BrowserStartResult;
use axenox\BDT\Behat\BrowserManagers\RemoteChromeManager;
use axenox\BDT\Behat\Common\BdtPaths;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\TestCase;

/**
 * Covers the interactive session an attached browser reserves for RunTest: the endpoint lock, the refusal of
 * a second run on the same browser, and the release order.
 *
 * WHY: this logic moved out of RunTest into RemoteChromeManager::reserveSession(). The lock name must stay
 * the same, or a process started before the move and one started after it would both get the browser; the
 * refusal text is what operators know; and the lock must be given back even when detaching fails, or the
 * browser stays blocked for the rest of the process.
 *
 * ISOLATION: the workbench is a stub whose installation path is a throwaway temp dir, so the lock files never
 * touch the real installation. Attach and detach are scripted, so no browser has to be reachable.
 */
class RemoteChromeSessionLeaseTest extends TestCase
{
    private const ENDPOINT = 'http://localhost:9405';

    private string $root;

    /** @var BrowserLeaseInterface[] Leases released in tearDown, so no lock handle outlives a test */
    private array $leases = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bdt_remote_lease_' . bin2hex(random_bytes(6));
        mkdir($this->root, 0777, true);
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
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($this->root);
    }

    private function manager(): ScriptedRemoteChromeManager
    {
        $workbench = $this->createStub(WorkbenchInterface::class);
        $workbench->method('getInstallationPath')->willReturn($this->root);
        $manager = new ScriptedRemoteChromeManager($workbench, 'azure-chrome');
        // Spelled with a trailing slash on purpose: lock and file names must use the normalized endpoint.
        $manager->setEndpoint(self::ENDPOINT . '/');
        $manager->setBaseUrl('http://app');
        return $manager;
    }

    private function reserve(RemoteChromeManager $manager): BrowserLeaseInterface
    {
        $lease = $manager->reserveSession($this->root, $this->root . DIRECTORY_SEPARATOR . 'behat.yml');
        $this->leases[] = $lease;
        return $lease;
    }

    private function endpointHash(): string
    {
        return hash('sha256', self::ENDPOINT);
    }

    /**
     * The endpoint is locked under the name RunTest used ("chrome_endpoint_<sha256>"), and the lease carries
     * the former config file key, allocation line and fragment.
     */
    public function testEndpointLockKeepsItsNameAndTheLeaseDescribesTheSessionAsBefore(): void
    {
        $manager = $this->manager();
        $lease = $this->reserve($manager);
        $lockPath = BdtPaths::absolute($this->root, BdtPaths::FOLDER_PORT_LOCKS)
            . DIRECTORY_SEPARATOR . 'chrome_endpoint_' . $this->endpointHash() . '.lock';

        $this->assertFileExists($lockPath);
        $probe = fopen($lockPath, 'c');
        $this->assertFalse(flock($probe, LOCK_EX | LOCK_NB), 'The endpoint lock must be held by the lease');
        fclose($probe);
        $this->assertSame(1, $manager->starts);
        $this->assertSame('remote_' . $this->endpointHash(), $lease->getConfigFileKey());
        $this->assertSame('Reserved external Chrome at ' . self::ENDPOINT, $lease->describe());
        $fragment = $lease->getConfigFragment();
        $this->assertSame(self::ENDPOINT, $fragment->getApiUrl());
        $this->assertSame('http://app/', $fragment->getBaseUrl());
        $this->assertSame('azure-chrome', $fragment->getBrowserName());
        $this->assertSame([], $fragment->getBrowserConfig());
    }

    /**
     * A second session on the same endpoint is refused with the message RunTest gave before.
     */
    public function testSecondReservationOfTheSameEndpointIsRefusedWithTheSameMessage(): void
    {
        $this->reserve($this->manager());
        $second = $this->manager();

        try {
            $this->reserve($second);
            $this->fail('A second session on the same endpoint must be refused');
        } catch (RuntimeException $e) {
            $this->assertSame(
                'Remote Chrome endpoint ' . self::ENDPOINT . ' could not be reserved: it is already reserved by another '
                . 'BDT run, or its lock file "chrome_endpoint_' . $this->endpointHash() . '.lock" in '
                . BdtPaths::relative(BdtPaths::FOLDER_PORT_LOCKS) . ' cannot be opened.',
                $e->getMessage()
            );
        }
        $this->assertSame(0, $second->starts, 'A refused session must not attach');
    }

    /**
     * release() detaches first and then unlocks - and still unlocks when detaching throws; the failure is
     * rethrown.
     */
    public function testReleaseUnlocksTheEndpointEvenWhenStopThrows(): void
    {
        $manager = $this->manager();
        $lease = $this->reserve($manager);
        $manager->stopFailure = new RuntimeException('Simulated detach failure');

        try {
            $lease->release();
            $this->fail('The stop() failure must be rethrown');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated detach failure', $e->getMessage());
        }

        $this->assertSame(1, $manager->stops);
        $this->assertSame('remote_' . $this->endpointHash(), $this->reserve($this->manager())->getConfigFileKey());
    }

    /**
     * A failed attach gives the endpoint back, after detaching: the caller gets no lease it could release.
     */
    public function testFailedAttachGivesBackTheEndpoint(): void
    {
        $manager = $this->manager();
        $manager->startFailure = new RuntimeException('Simulated unreachable browser');

        try {
            $this->reserve($manager);
            $this->fail('The start() failure must be thrown');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated unreachable browser', $e->getMessage());
        }

        $this->assertSame(1, $manager->stops);
        $this->assertSame('remote_' . $this->endpointHash(), $this->reserve($this->manager())->getConfigFileKey());
    }
}

/**
 * Remote manager whose attach and detach are scripted, so the reservation runs without a reachable browser.
 */
class ScriptedRemoteChromeManager extends RemoteChromeManager
{
    public int $starts = 0;
    public int $stops = 0;
    public ?\Throwable $startFailure = null;
    public ?\Throwable $stopFailure = null;

    /**
     * Counts the attach and fails it when scripted to.
     */
    protected function doStart(): BrowserStartResult
    {
        $this->starts++;
        if ($this->startFailure !== null) {
            throw $this->startFailure;
        }
        return new BrowserStartResult(9405, null, 0.0);
    }

    /**
     * Counts the detach and fails it when scripted to.
     */
    public function stop(): void
    {
        $this->stops++;
        if ($this->stopFailure !== null) {
            throw $this->stopFailure;
        }
    }
}
