<?php
namespace axenox\BDT\Behat\BrowserManagers;

/**
 * The browser resources of ONE parallel lane, reused by every feature the lane executes.
 *
 * WHY MORE THAN A SESSION LEASE: an interactive session runs one Behat process and is then released. A lane
 * runs one Behat process PER FEATURE on the same reservation, and each of those processes launches its own
 * browser. Between two features the browser of the previous one must be gone and the lane brought back to a
 * clean state, without giving the reservation itself back. These two hooks are that per-feature cycle.
 *
 * LIFECYCLE: obtained from BrowserLaneSetInterface::reserveLane(); prepareForFeature() before every feature,
 * resetAfterFeature() after every feature (normal end, crash or kill). release() gives this one lane back early
 * (e.g. its setup failed after the reservation); otherwise the set's close() frees it at the end of the run.
 */
interface BrowserLaneLeaseInterface extends BrowserLeaseInterface
{
    /**
     * Makes the lane ready for the next feature's browser (e.g. recreates the profile dir the last reset removed).
     *
     * WHY IT MAY THROW: a lane that cannot be prepared cannot run the feature; the caller records it as a launch
     * failure and retires the lane.
     */
    public function prepareForFeature(): void;

    /**
     * Removes whatever the finished feature left behind in this lane (e.g. kills its orphaned browser and
     * removes its profile dir), keeping the reservation.
     *
     * WHY IT NEVER THROWS: it runs inside the fleet's drain loop, where a throw would strand every other lane.
     * Failures are logged.
     */
    public function resetAfterFeature(): void;
}
