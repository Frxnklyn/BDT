<?php
namespace axenox\BDT\Behat\BrowserManagers;

/**
 * Optional capability: the manager owns the browser process it drives, so it can name that process.
 *
 * WHY A SEPARATE INTERFACE: PID and debugging port only exist for a browser BDT launched itself. A remote
 * browser has neither, and exposing them there would invite callers to kill or probe a process that belongs
 * to someone else. Diagnostics therefore check for this interface explicitly (e.g. BrowserDriverException
 * when reporting the PID of a hung browser).
 *
 * WHY NOT PART OF SupportsParallelLanesInterface: owning a process and serving parallel lanes are different
 * questions with different callers - diagnostics ask the first, RunParallel the second. A manager may well
 * own its process without offering lanes; one interface for both would force it to pretend otherwise.
 *
 * LIFECYCLE: PID and port are NULL until start() succeeds and are reset by stop().
 */
interface OwnsBrowserProcessInterface
{
    /**
     * Returns the process ID of the browser this manager launched, NULL while none is running.
     */
    public function getPid(): ?int;

    /**
     * Returns the remote debugging port of the browser this manager launched, NULL while none is running.
     */
    public function getPort(): ?int;
}
