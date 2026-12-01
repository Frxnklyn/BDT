<?php
namespace axenox\BDT\Behat\Common\Traits;

use axenox\BDT\Behat\Common\BdtPaths;
use exface\Core\Exceptions\RuntimeException;

/**
 * Cross-process reservations through named flock files - the one locking protocol behind every BDT
 * reservation (ports, test-user slots, attached-browser endpoints).
 *
 * WHY A TRAIT OF ITS OWN: the protocol used to live in PortProbingTrait, mixed with port-band parsing and
 * socket probing. Users that need a lock but have no port at all - RunTest for its test-user slot, the
 * remote browser manager for its endpoint - then had to pull in the whole port machinery. Splitting the
 * generic part out keeps one implementation of the subtle details (non-blocking, never unlinked, handle
 * kept open) while every user takes only what it needs. Lock directory and lock file names are unchanged,
 * so locks held by processes started before the split stay valid.
 *
 * The trait expects the using class to provide getWorkbench() (actions and browser managers do).
 */
trait CrossProcessLockTrait
{
    /**
     * Atomically reserves the first free slot number 1..$count ACROSS PROCESSES, or returns NULL when
     * every slot is taken.
     *
     * WHY IT EXISTS: a RunTest run needs a small, bounded identity that is unique among CONCURRENT runs
     * and independent of how its browser is attached - it names the run's test user. A port cannot serve
     * (a remote browser has none, and a wide band would allow hundreds of users), and an endpoint URL
     * cannot either (many share port 443). A numbered slot is exactly what the fleet's laneN is for the
     * scheduled run: the count caps the number of distinct test users.
     *
     * WHY IT REUSES reserveNumberedLock(): the cross-process flock protocol (non-blocking, released by
     * the OS when the owner dies, never unlinked) is the same one that keeps ports unique; a second
     * implementation would have to get those subtleties right again.
     *
     * WHY NULL AND NOT AN EXCEPTION: only the caller knows which setting sizes the pool, and the message
     * must name it.
     *
     * Release via releaseReservation(); the handle must stay OPEN for the life of the run.
     *
     * @param string $lockPrefix Lock-file name prefix; separate pools must use separate prefixes
     * @param int    $count      Number of slots in the pool (>= 1)
     * @return array{slot:int,handle:resource,lockPath:string}|null
     */
    private function reserveFreeSlot(string $lockPrefix, int $count): ?array
    {
        $reservation = $this->reserveNumberedLock($lockPrefix, 1, $count);
        if ($reservation === null) {
            return null;
        }
        return ['slot' => $reservation['number'], 'handle' => $reservation['handle'], 'lockPath' => $reservation['lockPath']];
    }

    /**
     * Takes the first free numbered lock of a range, ACROSS PROCESSES - the scan behind both port and slot
     * reservation.
     *
     * WHY A SCAN OVER reserveNamedLock(): each number is one named lock "<prefix>_<number>"; the flock
     * protocol itself (released by the OS when the owner dies, never unlinked, handle kept open) lives
     * there once. This method only adds the range, the same-process skip list and the per-number check.
     *
     * WHY A CALLBACK FOR EXTRA CHECKS: a port must also be unbound at OS level, a slot has no such
     * condition.
     *
     * @param string        $lockPrefix Lock-file name prefix: "<prefix>_<number>.lock"
     * @param int           $start      First number (inclusive)
     * @param int           $end        Last number (inclusive)
     * @param int[]         $held       Numbers already reserved earlier in THIS process (same-process fast skip)
     * @param callable|null $isUsable   fn(int $number): bool, evaluated once the lock is held; FALSE = skip the number
     * @return array{number:int,handle:resource,lockPath:string}|null NULL when every number is taken
     */
    private function reserveNumberedLock(string $lockPrefix, int $start, int $end, array $held = [], ?callable $isUsable = null): ?array
    {
        for ($number = $start; $number <= $end; $number++) {
            if (in_array($number, $held, true)) {
                continue;
            }
            $reservation = $this->reserveNamedLock(
                $lockPrefix . '_' . $number,
                $isUsable === null ? null : fn(): bool => $isUsable($number)
            );
            if ($reservation === null) {
                continue;
            }
            return ['number' => $number, 'handle' => $reservation['handle'], 'lockPath' => $reservation['lockPath']];
        }
        return null;
    }

    /**
     * Takes ONE named cross-process lock - the flock primitive behind every BDT reservation (ports, test-user
     * slots, attached-browser endpoints).
     *
     * WHY IT EXISTS: RunTest reserved a remote Chrome endpoint with its own fopen/flock copy of the protocol
     * that reserveNumberedLock() implements for ports and slots. Two copies of a cross-process locking
     * protocol drift in exactly the details that matter (non-blocking, never unlinked, handle kept open).
     * Numbered and named reservations now share this one implementation.
     *
     * WHY flock AND NOT MERE FILE EXISTENCE: an flock is released automatically when its owning process
     * dies, so a lock file left behind by a crashed run never permanently blocks anything - the next run
     * simply re-locks the stale file. Testing existence instead would strand reservations on every crash.
     *
     * WHY NULL FOR BOTH "HELD" AND "CANNOT OPEN": neither case may ever be claimed blindly, and for the
     * numbered scan both simply mean "try the next number". A caller that reserves one specific name names
     * both causes in its own message.
     *
     * WHY A CALLBACK FOR EXTRA CHECKS: a port must also be unbound at OS level. The check runs AFTER the lock
     * is won, so two racing processes never both pass it for the same lock, and BEFORE the diagnostic stamp,
     * so a lock that is given back again does not claim an owner.
     *
     * The returned handle must stay OPEN for as long as the reservation is needed; release it via
     * releaseReservation().
     *
     * @param string        $lockName File name of the lock without extension; must be a valid file name
     * @param callable|null $isUsable fn(): bool, evaluated once the lock is held; FALSE = give the lock back and return NULL
     * @return array{handle:resource,lockPath:string}|null NULL when another live process holds the lock, the file cannot be opened or $isUsable refused
     */
    private function reserveNamedLock(string $lockName, ?callable $isUsable = null): ?array
    {
        $lockPath = $this->getLockDir() . DIRECTORY_SEPARATOR . $lockName . '.lock';
        // 'c' opens for writing and creates the file if missing WITHOUT truncating it: the file
        // is only a cross-process mutex, its bytes are diagnostic (the owner PID).
        $handle = @fopen($lockPath, 'c');
        if ($handle === false) {
            // Cannot even open the lock file (permissions/disk) - never claim the lock blindly.
            return null;
        }
        // LOCK_EX|LOCK_NB: take the lock only if no LIVE process holds it; return immediately
        // otherwise instead of blocking the caller on one contended lock.
        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        if ($isUsable !== null && ! $isUsable()) {
            flock($handle, LOCK_UN);
            fclose($handle);
            return null;
        }
        // Stamp a human-readable, log-style line so a leftover lock file tells you WHO reserved it and
        // WHEN - handy when one looks stuck. Purely diagnostic: the flock above, not this text, is what
        // actually enforces mutual exclusion. A write failure must never void an already-won
        // reservation, hence the silenced calls.
        @ftruncate($handle, 0);
        @fwrite($handle, sprintf('pid=%d lock=%s reserved_at=%s%s', getmypid(), $lockName, date('Y-m-d H:i:s'), PHP_EOL));
        @fflush($handle);
        // IMPORTANT: return with $handle still OPEN - closing it would drop the flock and
        // reopen the very race this method exists to prevent.
        return ['handle' => $handle, 'lockPath' => $lockPath];
    }

    /**
     * Releases a reservation returned by reserveFreePort(), reserveFreeSlot() or reserveNamedLock() so the next run can claim it.
     *
     * WHY UNLOCK-THEN-CLOSE AND NEVER UNLINK: dropping the flock and closing the handle is enough
     * to free the port, slot or endpoint for the next reserver. We deliberately do NOT delete the file: a
     * concurrent reserver may already hold it open, and unlinking a locked file out from under it is racy on
     * Windows. The stub files are bounded (one per port of a band, per slot of the pool, per endpoint), so
     * leaving them is far cheaper than fighting that race. Safe to call with an already-released or malformed
     * reservation - it simply does nothing.
     */
    private function releaseReservation(array $reservation): void
    {
        $handle = $reservation['handle'] ?? null;
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /**
     * Returns the directory holding every cross-process lock file (ports, slots, endpoints), creating it on
     * first use.
     *
     * WHY A DEDICATED DIR UNDER THE INSTALLATION: the locks must live on a path shared by every
     * BDT run on this server (so the flocks actually contend) yet outside behat.yml/profile trees
     * that get regenerated per run. A stable installation-relative folder gives all coordinator
     * processes the same lock namespace without touching worker config.
     *
     * WHY THE FOLDER IS STILL BdtPaths::FOLDER_PORT_LOCKS ("portlocks"): it held only port locks once.
     * Renaming the folder would put a process started after the rename on other lock files than one
     * started before it, and both would get the same port, slot or endpoint.
     *
     * @throws RuntimeException if the directory cannot be created
     */
    private function getLockDir(): string
    {
        return BdtPaths::ensure($this->getWorkbench()->getInstallationPath(), BdtPaths::FOLDER_PORT_LOCKS);
    }
}
