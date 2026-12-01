<?php
namespace axenox\BDT\Behat\BrowserManagers;

/**
 * Optional capability: the manager can run the lanes of RunParallel.
 *
 * WHAT IT GIVES THE COORDINATOR: an up-front check of the configuration (validateForLanes()) and the run's lane
 * set (openLaneSet()), which owns every browser resource of every lane - ports, profile dirs, reaping, the
 * startup sweeps and the end-of-run cleanup. RunParallel needs nothing else from the browser, so it knows no
 * kind of browser.
 *
 * WHY A SEPARATE INTERFACE: not every browser can serve lanes - a remote browser is ONE browser, and lanes
 * sharing it would close each other's tabs and log each other out. RunParallel refuses a manager without this
 * capability before the run row exists, and BrowserManagerFactory::listParallelBrowserNames() reads it from
 * the class to suggest alternatives. Process ownership (PID, port) is a different question and lives in
 * OwnsBrowserProcessInterface.
 *
 * LIFECYCLE: both methods work on a manager that was never started (the coordinator's manager).
 */
interface SupportsParallelLanesInterface
{
    /**
     * Refuses a configuration the lanes could not launch with, before the run row exists.
     *
     * WHY UP FRONT: every lane would otherwise fail on the same configuration error separately, one launch
     * failure per lane and feature, after a run row was created that then has to be closed as failed.
     *
     * @param string $workingDir Installation root (base of relative paths in the configuration)
     * @throws \exface\Core\Exceptions\RuntimeException if the configuration cannot launch a lane browser
     */
    public function validateForLanes(string $workingDir): void;

    /**
     * Opens the browser side of one parallel run.
     *
     * WHY THE RUN UID: lane resources are named after the run that owns them, so a later run can tell the
     * leftovers of a dead run from those of a live one, and the end-of-run cleanup touches nothing of another
     * run. May throw if the run's browser configuration cannot be used.
     *
     * @param string $workingDir      Installation root (base of profile dirs and the like)
     * @param string $behatConfigPath Absolute path of the base behat.yml (locates per-project overrides)
     * @param string $runUid          UID of the run owning the lanes
     * @return BrowserLaneSetInterface Set whose close() the caller must call on every exit path
     */
    public function openLaneSet(string $workingDir, string $behatConfigPath, string $runUid): BrowserLaneSetInterface;
}
