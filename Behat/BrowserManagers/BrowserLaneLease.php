<?php
namespace axenox\BDT\Behat\BrowserManagers;

use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\Log\LoggerInterface;

/**
 * The lane lease implementation shared by all lane sets: a session lease for the reservation itself plus the
 * per-feature hooks supplied by the lane set that reserved the lane.
 *
 * WHY IT WRAPS A SESSION LEASE INSTEAD OF REPEATING IT: release() of a lane has exactly the rules of a session
 * release - run every labelled step even if one throws, rethrow the first error, never run twice. Those rules
 * live in BrowserSessionLease; a lane lease only adds the two per-feature hooks.
 *
 * WHY HOOKS AS CLOSURES: as with the release steps, the lane set owns its resources through private methods
 * (profile paths, reaper); closures created inside the set keep those methods private.
 *
 * @see BrowserLaneLeaseInterface
 */
final class BrowserLaneLease implements BrowserLaneLeaseInterface
{
    /**
     * Takes the reservation as a session lease, the two per-feature hooks and the logger for reset errors.
     *
     * WHY THE LOGGER IS REQUIRED: resetAfterFeature() must never throw, so its errors can only be logged; a
     * lease without a logger would drop them silently.
     *
     * @param BrowserLeaseInterface $session           Reservation: config fragment, file key, description, release steps
     * @param \Closure              $prepareForFeature fn(): void - may throw
     * @param \Closure              $resetAfterFeature fn(): void - errors are logged, never thrown
     * @param LoggerInterface       $logger            Receives every error of resetAfterFeature()
     */
    public function __construct(
        private BrowserLeaseInterface $session,
        private \Closure $prepareForFeature,
        private \Closure $resetAfterFeature,
        private LoggerInterface $logger
    ) {
    }

    /**
     * {@inheritDoc}
     * @see BrowserLeaseInterface::getConfigFragment()
     */
    public function getConfigFragment(): BrowserConfigFragment
    {
        return $this->session->getConfigFragment();
    }

    /**
     * {@inheritDoc}
     * @see BrowserLeaseInterface::getConfigFileKey()
     */
    public function getConfigFileKey(): string
    {
        return $this->session->getConfigFileKey();
    }

    /**
     * {@inheritDoc}
     * @see BrowserLeaseInterface::describe()
     */
    public function describe(): string
    {
        return $this->session->describe();
    }

    /**
     * {@inheritDoc}
     * @see BrowserLeaseInterface::release()
     */
    public function release(): void
    {
        $this->session->release();
    }

    /**
     * {@inheritDoc}
     * @see BrowserLaneLeaseInterface::prepareForFeature()
     */
    public function prepareForFeature(): void
    {
        ($this->prepareForFeature)();
    }

    /**
     * Runs the lane set's reset hook and logs - never throws - whatever it throws.
     *
     * WHY THE GUARD IS HERE AND NOT ONLY IN THE HOOK: the promise "never throws" is what the drain loop relies
     * on to keep the other lanes running. Keeping it in the one shared class means a lane set whose hook
     * forgets a catch cannot break that promise.
     *
     * WHY logException() WITH A WRAPPER: the wrapper names the lane (the description) so the operator can tell
     * which lane's reset failed; the original stays its previous exception, so its trace is kept. The logger
     * writes to a database that may be exactly what is broken - a failing logger is the one thing left that
     * cannot be reported.
     *
     * {@inheritDoc}
     * @see BrowserLaneLeaseInterface::resetAfterFeature()
     */
    public function resetAfterFeature(): void
    {
        try {
            ($this->resetAfterFeature)();
        } catch (\Throwable $e) {
            // Documented boundary (see docblock): the error is logged, not thrown.
            try {
                $this->logger->logException(
                    new RuntimeException('Lane reset after feature failed for ' . $this->describe(), null, $e),
                    LoggerInterface::ERROR
                );
            } catch (\Throwable $ignored) {
                // The logger itself failed (e.g. its database is down); nothing safe is left to do.
            }
        }
    }
}
