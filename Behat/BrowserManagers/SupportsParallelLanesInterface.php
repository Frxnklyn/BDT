<?php
namespace axenox\BDT\Behat\BrowserManagers;

/**
 * Optional capability: the manager owns a local browser process that parallel lanes must track.
 *
 * WHY A SEPARATE INTERFACE: PID and debugging port only exist for a browser BDT launched itself. A
 * remote browser has neither, and exposing them there would invite callers to kill or probe a process
 * that belongs to someone else. Diagnostics and lane code therefore check for this interface
 * explicitly (e.g. BrowserDriverException when reporting the PID of a hung browser).
 *
 * The same capability hands RunParallel everything it needs for its lanes: an up-front check
 * (validateForLanes()) and the run's lane set (openLaneSet()). RunParallel used to read the port band and the
 * executable from the manager and then reserve ports, build profile dirs and reap browsers itself; all of that
 * now stays behind these two methods, so the action knows no browser.
 *
 * LIFECYCLE: PID and port are NULL until start() succeeds and are reset by stop(); validateForLanes() and
 * openLaneSet() work on a manager that was never started (the coordinator's manager).
 */
interface SupportsParallelLanesInterface
{
    /**
     * Supplies a process ID only for managers that own a local browser process.
     */
    public function getPid(): ?int;

    /**
     * Supplies a debugging port only for managers that own a local browser process.
     */
    public function getPort(): ?int;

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
