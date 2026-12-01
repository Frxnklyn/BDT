<?php
namespace axenox\BDT\Behat\BrowserManagers;

/**
 * The browser side of ONE parallel run: every lane's browser resources, the startup sweeps and the end-of-run
 * cleanup - what SupportsParallelLanesInterface::openLaneSet() hands to RunParallel.
 *
 * WHY IT EXISTS: lane ports (band, cross-process locks, the in-process "held" list), lane profile dirs, the
 * per-feature reap, the end-of-run cleanup and the startup sweeps are knowledge of one kind of browser, while
 * RunParallel's job is the feature queue. Keeping that knowledge with the browser manager lets the action ask
 * only generic questions: what to print, what the sweeps found, give me a lane, and clean everything up - so
 * a new kind of browser needs no change in the action.
 *
 * WHY A SET AND NOT ONLY LANE LEASES: some cleanup is about the whole run, not one lane - the end-of-run
 * cleanup takes ONE process snapshot for all lanes, and it must finish for every lane before the first lane
 * lock is given back (see close()). Only an object that knows all lanes of the run can keep that order.
 *
 * LIFECYCLE: opened once per run after the run row exists; lanes are reserved while the fleet is set up;
 * close() runs exactly once in the coordinator's finally (it is idempotent, so a second call is harmless).
 */
interface BrowserLaneSetInterface
{
    /**
     * Returns the browser value of the startup banner, e.g. "local Chrome, headless, lanes on ports 9251-9300".
     *
     * WHY THE SET DESCRIBES ITSELF: only the manager knows what is worth telling about its lanes (a local
     * browser has a port band, another kind of browser may not). It may resolve configuration on first use
     * and throw if that configuration is broken.
     */
    public function describe(): string;

    /**
     * Reclaims what earlier runs left behind and returns what it did, for the run log and the logger.
     *
     * WHY THE CALLER PASSES THE ACTIVE RUNS: which runs are still alive is a question for the run data source,
     * which the browser layer must not know. NULL means "could not be determined" - then only what can be
     * reclaimed without that knowledge is touched (e.g. by age).
     *
     * WHY THE RESULT NAMES THE SWEEP: the same line goes into the run log as is and into the logger prefixed
     * with the sweep that produced it, so the two sources stay distinguishable in the log.
     *
     * WHY THE CALLER PASSES THE LONGEST RUN: an age-based reclaim must never judge a live run's resources
     * abandoned, and only the caller knows how long a run may last (its granted lifetime). The set uses at
     * least that age; NULL means unknown, and the set falls back to its own minimum.
     *
     * @param string[]|null $activeRunUids Run UIDs whose lane resources must be left alone (incl. the current run), NULL if unknown
     * @param int|null      $longestRunSeconds Longest time a run may own its resources, NULL if unknown
     * @return array<int,array{sweep:string,line:string}> One entry per line, in the order the sweeps produced them
     */
    public function sweepLeftovers(?array $activeRunUids, ?int $longestRunSeconds = null): array;

    /**
     * Reserves the browser resources of one lane and returns them as a lane lease.
     *
     * WHY ALL OR NOTHING: if a step fails partway, whatever was already taken for this lane is given back
     * before the exception leaves this method - the caller has no lease yet and could not release it.
     *
     * @param int $lane Lane number (1-based), unique within the set
     */
    public function reserveLane(int $lane): BrowserLaneLeaseInterface;

    /**
     * Ends the run's browser side: frees every lane's browser resources FIRST, then gives back every lane's
     * reservation.
     *
     * WHY THIS ORDER: a reservation given back while its browser is still being cleaned up lets another run
     * claim it and meet our dying browser (or have its fresh resources removed by our cleanup).
     *
     * WHY IT NEVER THROWS: it runs in the coordinator's finally, where a throw would mask the run's real
     * outcome. Failures are logged. Idempotent: a second call does nothing.
     */
    public function close(): void;
}
