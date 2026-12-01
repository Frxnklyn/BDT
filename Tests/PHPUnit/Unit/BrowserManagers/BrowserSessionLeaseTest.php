<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\BrowserManagers;

use axenox\BDT\Behat\BrowserManagers\BrowserConfigFragment;
use axenox\BDT\Behat\BrowserManagers\BrowserSessionLease;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Covers the release rules shared by every browser session lease.
 *
 * WHY: release() frees different resources in its steps (a browser, a profile dir, a lock). A failing step
 * must not keep the later ones - above all the lock release - from running; only the first error can be
 * rethrown, so every later one must be logged, or a second broken cleanup step goes unnoticed.
 */
class BrowserSessionLeaseTest extends TestCase
{
    /**
     * Steps 1 and 3 throw: step 2 still runs, step 1's error is rethrown, and step 3's error is logged exactly
     * once through logException(), wrapped in an exception that names the step and the session and keeps step
     * 3's error as its previous exception.
     */
    public function testEveryStepRunsTheFirstErrorIsRethrownAndLaterOnesAreLogged(): void
    {
        $first = new RuntimeException('Step one failed');
        $third = new RuntimeException('Step three failed');
        $secondRan = false;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $logger->expects($this->once())
            ->method('logException')
            ->with(
                $this->callback(fn(\Throwable $logged) => $logged instanceof RuntimeException
                    && $logged->getMessage() === 'Release step "step three" failed for phpunit session'
                    && $logged->getPrevious() === $third),
                LoggerInterface::ERROR
            );
        $lease = new BrowserSessionLease(
            new BrowserConfigFragment('http://127.0.0.1:9201', null, 'local-chrome', []),
            '9201',
            'phpunit session',
            [
                'step one' => function () use ($first) {
                    throw $first;
                },
                'step two' => function () use (&$secondRan) {
                    $secondRan = true;
                },
                'step three' => function () use ($third) {
                    throw $third;
                }
            ],
            $logger
        );

        try {
            $lease->release();
            $this->fail('The first step error must be rethrown');
        } catch (RuntimeException $e) {
            $this->assertSame($first, $e);
        }
        $this->assertTrue($secondRan, 'A failing step must not skip the next one');

        // Idempotent: a second call neither reruns the steps nor logs again (the mock expects exactly one log).
        $lease->release();
    }
}
