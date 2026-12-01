<?php
namespace axenox\BDT\Behat\BrowserManagers;

use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\Log\LoggerInterface;

/**
 * The lease implementation shared by all browser managers: fixed description values plus an ordered list
 * of release steps supplied by the manager that reserved the session.
 *
 * WHY ONE CLASS WITH STEPS INSTEAD OF ONE CLASS PER MANAGER: the subtle part of a lease is release() -
 * run every step even if one throws, rethrow the first error, never run twice. Each manager owns its
 * resources through private methods (lock handles, reaper); handing release steps as closures created
 * inside the manager keeps those methods private and keeps the release rules in exactly one place.
 *
 * @see BrowserLeaseInterface
 */
final class BrowserSessionLease implements BrowserLeaseInterface
{
    private bool $released = false;

    /**
     * Takes the values the manager computed while reserving, its release steps and the logger for the
     * release errors that are not rethrown.
     *
     * WHY THE STEPS ARE KEYED BY A LABEL: a release error that is only logged must tell the operator which
     * cleanup step broke (e.g. the reap or the lock release); a closure has no readable name of its own.
     *
     * WHY THE LOGGER IS REQUIRED: a lease without one would silently drop every release error after the
     * first - exactly the silenced exception the logging exists to prevent. Tests pass a mock or stub.
     *
     * @param BrowserConfigFragment     $fragment      What the generated config needs from this session
     * @param string                    $configFileKey Unique part of the generated config file name
     * @param string                    $description   Reservation line the run prints and logs
     * @param array<string,callable>    $releaseSteps  Label => fn(): void, run in this order by release()
     * @param LoggerInterface           $logger        Receives every release error after the first
     */
    public function __construct(
        private BrowserConfigFragment $fragment,
        private string $configFileKey,
        private string $description,
        private array $releaseSteps,
        private LoggerInterface $logger
    ) {
    }

    /**
     * {@inheritDoc}
     * @see BrowserLeaseInterface::getConfigFragment()
     */
    public function getConfigFragment(): BrowserConfigFragment
    {
        return $this->fragment;
    }

    /**
     * {@inheritDoc}
     * @see BrowserLeaseInterface::getConfigFileKey()
     */
    public function getConfigFileKey(): string
    {
        return $this->configFileKey;
    }

    /**
     * {@inheritDoc}
     * @see BrowserLeaseInterface::describe()
     */
    public function describe(): string
    {
        return $this->description;
    }

    /**
     * Runs every release step in order, then logs every error after the first and rethrows the first.
     *
     * WHY THE FLAG IS SET BEFORE THE STEPS RUN: a step that throws must not make a later call run the
     * remaining steps a second time - by then a lock may already belong to another run.
     *
     * WHY THE LATER ERRORS ARE LOGGED, AND ONLY AFTER ALL STEPS: only one exception can be rethrown, and a
     * silenced exception must be logged or a second broken cleanup step goes unnoticed. The logger writes to a
     * database that may be exactly what is broken, so it runs after every step - a slow or failing logger must
     * never delay or skip freeing a lock (resources before logging).
     *
     * {@inheritDoc}
     * @see BrowserLeaseInterface::release()
     */
    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;
        $firstError = null;
        $laterErrors = [];
        foreach ($this->releaseSteps as $label => $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                // Not a suppression: the first error is rethrown, every later one logged (see docblock).
                if ($firstError === null) {
                    $firstError = $e;
                } else {
                    $laterErrors[] = [$label, $e];
                }
            }
        }
        foreach ($laterErrors as [$label, $e]) {
            $this->logReleaseError((string) $label, $e);
        }
        if ($firstError !== null) {
            throw $firstError;
        }
    }

    /**
     * Logs one release error that is not rethrown, wrapped so the log names the session and the step.
     *
     * WHY logException() WITH A WRAPPER: a plain error() line carries no debug widget and no exception-based
     * Log-ID, so the operator could not open the original stack trace. The wrapper adds what the original
     * exception cannot know - which session and which cleanup step - and keeps the original as its previous
     * exception, so its trace stays in the log entry.
     *
     * WHY THE LEVEL IS PASSED: exface's RuntimeException defaults to CRITICAL; a cleanup step that failed
     * after an earlier one already failed (and is rethrown) is an error, not a critical outage.
     *
     * WHY IT NEVER THROWS: it runs inside release() before the first error is rethrown; a failing logger
     * must neither replace that error nor stop the remaining errors from being logged. Nothing safe is left
     * to do when the logger itself fails.
     */
    private function logReleaseError(string $stepLabel, \Throwable $e): void
    {
        try {
            $wrapper = new RuntimeException(
                'Release step "' . $stepLabel . '" failed for ' . $this->description,
                null,
                $e
            );
            $this->logger->logException($wrapper, LoggerInterface::ERROR);
        } catch (\Throwable $ignored) {
            // The logger itself failed (e.g. its database is down); see docblock.
        }
    }
}
