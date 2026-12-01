<?php
namespace axenox\BDT\Behat\BrowserManagers;

/**
 * One reserved browser session - what BrowserManagerInterface::reserveSession() hands to a run action.
 *
 * WHY IT EXISTS: RunTest used to reserve the browser itself and branched on the kind of browser for every
 * step - port band, port lock or endpoint lock, profile dir, config file name, attach and detach, reap. Each
 * new kind of browser would have meant another branch in the action. The lease turns all of that into four
 * generic questions the action can ask without knowing which browser it is: what goes into the generated
 * config, what makes its file name unique, what to report, and how to give everything back.
 *
 * LIFECYCLE: obtained from reserveSession() with every resource already held; release() gives them back. The
 * owner must call release() on every exit path; it is idempotent, so a safety-net call is harmless.
 */
interface BrowserLeaseInterface
{
    /**
     * Returns what the generated Behat config needs from this session.
     */
    public function getConfigFragment(): BrowserConfigFragment;

    /**
     * Returns the part of the generated config file name that makes it unique among concurrent sessions.
     *
     * WHY THE LEASE DECIDES IT: only the reserved resource is guaranteed unique among live runs (a locked port,
     * a locked endpoint); a name derived from anything else could be shared by two runs that overwrite each
     * other's config.
     */
    public function getConfigFileKey(): string;

    /**
     * Returns the one-line description of the reservation that the run prints and logs, without a line break.
     */
    public function describe(): string;

    /**
     * Gives back everything the session holds.
     *
     * WHY EVERY STEP RUNS EVEN IF ONE THROWS: the steps free different resources (a browser, a profile dir, a
     * lock). A failure in one must not keep the others - above all the lock - held for the rest of the
     * process. The first error is rethrown at the end, so the failure is still seen.
     *
     * WHY IDEMPOTENT: the owner calls it in more than one finally block, so a resource is freed even when an
     * earlier cleanup path was skipped. A second call must not unlock a lock that meanwhile belongs to
     * someone else.
     */
    public function release(): void;
}
