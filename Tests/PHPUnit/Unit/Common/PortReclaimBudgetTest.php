<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\Common;

use axenox\BDT\Behat\Common\Traits\PortProbingTrait;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\TestCase;

/**
 * Pins the total waiting budget of leftover reclaims in one PortProbingTrait::reserveFreePort() call.
 *
 * WHY: each reclaim may wait for its port; a band full of stubborn leftovers would add those waits up and stall
 * a run's start for minutes. Once the budget is spent, bound ports are skipped as without a reclaim.
 *
 * ISOLATION: the ports are bound by real sockets of the test, the lock folder lies below a throwaway
 * installation root, and the budget is shortened by the probe class so the test runs in about a second.
 */
class PortReclaimBudgetTest extends TestCase
{
    private const BAND_START = 59140;
    private const BAND_END = 59143;

    private string $root;

    /** @var resource[] */
    private array $sockets = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bdt_reclaim_budget_' . bin2hex(random_bytes(6));
        mkdir($this->root, 0777, true);
        for ($port = self::BAND_START; $port <= self::BAND_END; $port++) {
            $socket = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
            $this->assertNotFalse($socket, 'Test could not bind port ' . $port . ': ' . $errstr);
            $this->sockets[] = $socket;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            @fclose($socket);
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
     * Every port is bound and no reclaim frees one. With a 0.5 s budget and 0.3 s per reclaim, the second
     * reclaim exhausts the budget: the remaining two bound ports are skipped without a reclaim, and the band is
     * reported exhausted.
     */
    public function testReclaimsStopOnceTheBudgetIsSpent(): void
    {
        $workbench = $this->createStub(WorkbenchInterface::class);
        $workbench->method('getInstallationPath')->willReturn($this->root);
        $probe = new ShortBudgetPortProbe($workbench);
        $reclaimed = [];

        try {
            $probe->reserve(self::BAND_START, self::BAND_END, function (int $port) use (&$reclaimed): bool {
                $reclaimed[] = $port;
                usleep(300_000);
                return false;
            });
            $this->fail('The band must be reported exhausted');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('exhausted', $e->getMessage());
        }

        $this->assertSame([self::BAND_START, self::BAND_START + 1], $reclaimed);
    }
}

/**
 * Uses PortProbingTrait with a 0.5 s reclaim budget instead of the production 10 s.
 */
class ShortBudgetPortProbe
{
    use PortProbingTrait;

    public function __construct(private WorkbenchInterface $workbench)
    {
    }

    private function getWorkbench(): WorkbenchInterface
    {
        return $this->workbench;
    }

    private function getLeftoverReclaimBudgetSeconds(): float
    {
        return 0.5;
    }

    /**
     * Exposes the private reserveFreePort() and gives the lock back at once.
     */
    public function reserve(int $start, int $end, callable $reclaim): int
    {
        $reservation = $this->reserveFreePort($start, $end, [], $reclaim);
        $this->releaseReservation($reservation);
        return $reservation['port'];
    }
}
