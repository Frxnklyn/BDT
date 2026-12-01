<?php
namespace axenox\BDT\Behat\Common\Traits;

use exface\Core\Exceptions\RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Shared port-band resolution and free-port probing for BDT coordinators.
 *
 * WHY A TRAIT: both LocalChromeLaneSet (RunParallel's scheduled fleet) and LocalChromeManager (the
 * interactive session of a RunTest run) must allocate collision-free Chrome remote-debugging ports on a
 * shared server. Keeping
 * one implementation guarantees the two paths can never drift apart in how they read the
 * per-project override file or how they probe for a free port. The trait expects the using
 * class to provide getWorkbench() (the browser managers and the lane set do).
 *
 * The cross-process lock protocol a port reservation is built on lives in CrossProcessLockTrait, which
 * this trait uses: a class that needs a lock but no port takes only that one.
 *
 * Collision-safety is LAYERED rather than reserved up front:
 *   1. Within one coordinator run, the $held list guarantees two lanes never receive the
 *      same port.
 *   2. Across runs/projects, separate port bands make overlap unlikely, and the probe skips
 *      any already-bound port (open socket = busy, refused = free).
 *   3. The residual probe->bind race (a port that turns busy after we picked it) is NOT
 *      silent: the local browser manager refuses to kill a live foreign Chrome on its port and fails
 *      loudly instead, so the affected run is recorded as a failure rather than sabotaging
 *      another run's browser.
 */
trait PortProbingTrait
{
    use CrossProcessLockTrait;

    /**
     * Returns the per-project orchestration override filename.
     *
     * WHY A METHOD INSTEAD OF A CONSTANT: trait constants require PHP 8.2+; a method keeps
     * the trait compatible with every PHP 8.x runtime in use. It also keeps the filename in
     * exactly one place for both coordinator actions. The file is SEPARATE from behat.yml on
     * purpose: behat.yml is worker config, the bands are coordinator config - mixing them
     * would let a worker accidentally read or break the band.
     */
    private function getPortBandOverrideFileName(): string
    {
        return 'bdt_parallel.yml';
    }

    /**
     * Resolves the [start, end] port band for one execution path (scheduled or interactive).
     *
     * WHY PARAMETERIZED: the override file may carry SEVERAL band keys side by side (e.g.
     * "port_band" for the scheduled fleet and "port_band_interactive" for tester runs), each
     * falling back to its own app-config key. Resolution order per key:
     *   1. The key in bdt_parallel.yml next to the base behat.yml, when present.
     *   2. Otherwise the fallback band the caller read from its coordinator manager (logged explicitly,
     *      never a silent guess).
     * A key that is PRESENT but malformed fails loudly - a typo must never silently fall back
     * to a default band and reintroduce the very port collision the band exists to prevent.
     * A key that is simply ABSENT is legitimate (the project may only override the other
     * path's band) and falls back to the manager's configured band.
     *
     * WHY THE FALLBACK IS PASSED IN, NOT READ HERE: the bands now belong to the local browser manager's
     * configuration (the config of the selected entry of BROWSER.DEFINITIONS); this trait must not know
     * where that lives, and the
     * precedence of the override file stays exactly as it was.
     *
     * The band is only a SEARCH WINDOW - real collision-safety comes from the runtime
     * free-port probe (allocateFreePort), so two projects with overlapping bands still never
     * clash on a port that is actually in use.
     *
     * @param string $behatConfig     Absolute path to the base behat.yml (locates the override file)
     * @param string $overrideYamlKey Key to read from bdt_parallel.yml (e.g. 'port_band_interactive')
     * @param string $fallbackBand    Band used when the override file has no such key (e.g. '9201-9251')
     * @param string $fallbackSource  Human-readable origin of the fallback, for the log line
     * @return int[] [startPort, endPort]
     */
    private function resolvePortBand(string $behatConfig, string $overrideYamlKey, string $fallbackBand, string $fallbackSource): array
    {
        $overrideFile = $this->getPortBandOverrideFileName();
        $overridePath = dirname($behatConfig) . DIRECTORY_SEPARATOR . $overrideFile;
        $band = null;
        if (is_file($overridePath)) {
            $parsed = Yaml::parseFile($overridePath);
            $band = $parsed[$overrideYamlKey] ?? null;
            if ($band !== null && (! is_string($band) || ! preg_match('/^\d+-\d+$/', $band))) {
                throw new RuntimeException(
                    'Malformed ' . $overrideFile . ': "' . $overrideYamlKey
                    . '" must be like "9301-9400", got ' . var_export($band, true)
                );
            }
        }
        if ($band === null) {
            // Explicit log line rather than a silent guess, so the source of the band is traceable.
            $this->getWorkbench()->getLogger()->info(
                'No "' . $overrideYamlKey . '" override in ' . $overrideFile . '; using ' . $fallbackSource
            );
            $band = $fallbackBand;
        }
        [$start, $end] = array_map('intval', explode('-', $band));
        if ($end < $start) {
            throw new RuntimeException('Invalid port band ' . $band . ' for ' . $overrideYamlKey);
        }
        return [$start, $end];
    }

    /**
     * Returns TRUE if something is listening on the port (successful socket connect = busy).
     *
     * WHY A SHORT TIMEOUT: 0.2 s per probe keeps a full band scan fast while still being far
     * above localhost connect latency, so the busy/free verdict stays reliable.
     */
    private function isPortBound(int $port): bool
    {
        $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($sock !== false) {
            fclose($sock);
            return true;
        }
        return false;
    }

    /**
     * Returns the total time (seconds) one reserveFreePort() call may spend in leftover reclaims.
     *
     * WHY A TOTAL BUDGET: a single reclaim waits a bounded time for its port, but a band full of stubborn
     * leftovers would add those waits up and stall a run's start for minutes. Once the budget is spent, bound
     * ports are skipped as without a reclaim; a reclaim already running finishes, so the budget can be
     * exceeded by at most one reclaim. A method instead of a trait constant (PHP 8.2+, see
     * getPortBandOverrideFileName()); a using class may define its own.
     */
    private function getLeftoverReclaimBudgetSeconds(): float
    {
        return 10.0;
    }

    /**
     * Returns the lock-file prefix of port reservations ("port" -> port_<n>.lock).
     *
     * WHY A METHOD: reserveFreePort() and reservePortLockIfFree() must take the SAME lock for a port, or a
     * process asking one of them would not see a port held through the other. Trait constants need PHP 8.2+
     * (see getPortBandOverrideFileName()).
     */
    private function getPortLockPrefix(): string
    {
        return 'port';
    }

    /**
     * Takes the lock of exactly ONE port if no live process holds it, without waiting and without probing the
     * port; NULL when it is held or cannot be opened.
     *
     * WHY IT EXISTS: a profile dir named after a port (e.g. interactive<port>) belongs to whoever holds that
     * port's lock. Winning the lock for a moment proves the owner is gone, so its leftovers may be reclaimed -
     * and holding it while reclaiming keeps a new owner from creating a fresh dir that the reclaim would then
     * delete. Release via releaseReservation().
     *
     * @return array{number:int,handle:resource,lockPath:string}|null
     */
    private function reservePortLockIfFree(int $port): ?array
    {
        return $this->reserveNumberedLock($this->getPortLockPrefix(), $port, $port);
    }

    /**
     * Atomically reserves the first free port in the band ACROSS PROCESSES and returns a
     * reservation the caller MUST release when the run ends.
     *
     * WHY THIS EXISTS ALONGSIDE allocateFreePort: allocateFreePort only deconflicts lanes within
     * ONE coordinator process (the in-memory $held list) and otherwise relies on isPortBound().
     * That is unsafe for INDEPENDENT concurrent runs - e.g. several interactive RunTest processes
     * started before any of them launched Chrome. There is a multi-second gap between picking a
     * port and Chrome actually binding it (Behat init, container build, local Chrome launch), so
     * every racing process sees the same port as free and all pick it. In-memory $held cannot help
     * because the racers are separate OS processes. A cross-process advisory lock closes that gap:
     * a port is only handed out once, and stays reserved from selection until the caller releases
     * it - well past the moment Chrome binds it.
     *
     * WHY flock AND NOT MERE FILE EXISTENCE: an flock is released automatically when its owning
     * process dies, so a lock file left behind by a crashed run never permanently blocks a port -
     * the next run simply re-locks the stale file. Testing existence instead would strand ports on
     * every crash.
     *
     * The caller keeps ['handle'] OPEN for the life of the run; closing it (or process exit) drops
     * the lock. Release via releaseReservation().
     *
     * WHY AN OPTIONAL RECLAIM CALLBACK: a port lock is held by its owner for its whole session, so a lock this
     * method wins proves the previous owner is gone. A port that is nevertheless bound is then held either by
     * a foreign process or by a browser the dead owner left behind. Without the callback that port is skipped -
     * and a hard-killed run's detached browser keeps its port out of the band for hours. The callback (only the
     * caller knows what "our leftover" looks like) may free such a port; it is called ONLY with the lock held
     * and the port bound, and the port is used only if it is unbound afterwards. It must never throw: it runs
     * while the lock is held, inside the scan.
     *
     * @param int   $start First port of the band (inclusive)
     * @param int   $end   Last port of the band (inclusive)
     * @param int[] $held  Ports already reserved earlier in THIS process (same-process fast skip)
     * @param callable|null $reclaimOwnLeftover fn(int $port): bool - TRUE when it freed the bound port
     * @return array{port:int,handle:resource,lockPath:string}
     * @throws RuntimeException if every port in the band is bound or reserved by another run
     */
    private function reserveFreePort(int $start, int $end, array $held = [], ?callable $reclaimOwnLeftover = null): array
    {
        // Only after winning the reservation do we ask the OS whether the port is actually free: it could
        // be bound by something outside BDT, or by a run still inside its own reservation-to-bind
        // window. If busy, the lock is released again and the scan goes on. Reclaims share one waiting budget
        // per call (see getLeftoverReclaimBudgetSeconds()); once it is spent a bound port is skipped.
        $budget = $this->getLeftoverReclaimBudgetSeconds();
        $spent = 0.0;
        $reservation = $this->reserveNumberedLock(
            $this->getPortLockPrefix(),
            $start,
            $end,
            $held,
            function (int $port) use ($reclaimOwnLeftover, $budget, &$spent): bool {
                if (! $this->isPortBound($port)) {
                    return true;
                }
                if ($reclaimOwnLeftover === null || $spent >= $budget) {
                    return false;
                }
                $startedAt = microtime(true);
                try {
                    $freed = $reclaimOwnLeftover($port);
                } finally {
                    $spent += microtime(true) - $startedAt;
                }
                return $freed && ! $this->isPortBound($port);
            }
        );
        if ($reservation === null) {
            throw new RuntimeException(
                'Port band ' . $start . '-' . $end . ' exhausted - every port is bound or reserved by another run'
            );
        }
        return ['port' => $reservation['number'], 'handle' => $reservation['handle'], 'lockPath' => $reservation['lockPath']];
    }
}
