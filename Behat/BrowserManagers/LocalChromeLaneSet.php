<?php
namespace axenox\BDT\Behat\BrowserManagers;

use axenox\BDT\Behat\BrowserManagers\ProcessHosts\ProcessHostInterface;
use axenox\BDT\Behat\Common\BdtPaths;
use axenox\BDT\Behat\Common\LaneNaming;
use axenox\BDT\Behat\Common\Traits\ChromeProfileReaperTrait;
use axenox\BDT\Behat\Common\Traits\PortProbingTrait;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * The lanes of one RunParallel run on locally launched Chrome: scheduled-band ports locked across processes,
 * run-scoped profile dirs "<run_uid>_lane<N>", the per-feature reap, the startup sweeps and the end-of-run
 * cleanup.
 *
 * WHY A CLASS OF ITS OWN: this is the lane half of the former RunParallel, moved here unchanged so the action
 * knows no browser (see BrowserLaneSetInterface). It is not part of LocalChromeManager because that class is
 * already the launch and recovery logic of ONE browser; the lane set is about many browsers of one run and
 * carries its own state (held ports, lane reservations). LocalChromeManager creates it in openLaneSet() and
 * hands over what only the manager knows: its configured band, executable, browser description and the one
 * config fragment builder it shares with its interactive session.
 *
 * NAMES ARE UNCHANGED from the RunParallel implementation (port locks "port_<n>", profile dirs via LaneNaming
 * and BdtPaths), so the identity sweep of a run started before this move still recognizes the dirs of a run
 * started after it, and vice versa.
 */
final class LocalChromeLaneSet implements BrowserLaneSetInterface
{
    use PortProbingTrait;
    use ChromeProfileReaperTrait;

    // Per-project bdt_parallel.yml key for the SCHEDULED band. The override file itself (name,
    // location, rationale) is owned by PortProbingTrait, shared with LocalChromeManager's interactive
    // session (key port_band_interactive) - only the key differs per execution path.
    private const OVERRIDE_KEY_SCHEDULED = 'port_band';

    // Pause between killing a lane's orphan Chrome and removing its profile dir (see
    // ChromeProfileReaperTrait::reapProfileDirQuietly()). Shorter than the interactive close-out's because a
    // lane reap runs inside the drain loop between two features and must not hold the lane longer than needed.
    private const LANE_REAP_SETTLE_MICROSECONDS = 500_000;

    // Logger prefixes of the two startup sweeps, returned with every line of sweepLeftovers().
    private const SWEEP_INACTIVE_RUNS = 'BDT orphan run sweep';
    private const SWEEP_STALE_PROFILES = 'BDT stale profile sweep';

    /**
     * The resolved [start, end] scheduled band, NULL until first needed.
     *
     * WHY LAZY: the band used to be resolved by RunParallel only once the scope was known to be non-empty,
     * right before the banner. Resolving it when the set is opened would move the override-file read, its
     * log line and a malformed-override failure in front of the sweeps and into empty-scope runs.
     *
     * @var int[]|null
     */
    private ?array $portBand = null;

    /**
     * Ports this set reserved at any time during the run, including those of lanes already given back.
     *
     * WHY A RELEASED PORT STAYS HERE: a port whose lane setup just proved problematic must not be handed to the
     * next lane of the same run at once.
     *
     * @var int[]
     */
    private array $heldPorts = [];

    /**
     * Cross-process Chrome port reservations held for the whole fleet run, keyed by lane number.
     *
     * WHY ON THE SET AND NOT ON THE LANE LEASE ALONE: a reservation must stay held from the moment the lane
     * picks its port until every lane Chrome of the run is gone, and the end-of-run cleanup kills those
     * Chromes for ALL lanes at once (one process snapshot). Only the set sees all lanes, so only the set can
     * give back the reservations after that cleanup (see close()).
     *
     * Each entry is the array returned by PortProbingTrait::reserveFreePort(); its 'handle' must stay
     * OPEN, because closing it is exactly what drops the flock.
     *
     * @var array<int,array{port:int,handle:resource,lockPath:string}>
     */
    private array $portReservations = [];

    private bool $closed = false;

    /**
     * Takes everything the lanes need from the manager that opens the set.
     *
     * WHY THE PROCESS HOST IS PASSED IN: the set kills and enumerates the same browser image the manager
     * launches; sharing the manager's host keeps one OS abstraction per manager.
     *
     * @param WorkbenchInterface   $workbench          For the logger and the lock directory
     * @param ProcessHostInterface $processHost        The manager's process host
     * @param string               $workingDir         Installation root (base of the lane profile dirs)
     * @param string               $behatConfigPath    Absolute base behat.yml (locates bdt_parallel.yml)
     * @param string               $runUid             UID of the run owning the lanes
     * @param string               $fallbackBand       The manager's configured scheduled band, e.g. "9251-9300"
     * @param string               $fallbackBandSource Where that band is configured, for the log line
     * @param string|null          $executable         Configured browser executable (decides the image to enumerate)
     * @param string               $browserDescription Browser part of describe(), e.g. "local Chrome, headless"
     * @param \Closure             $fragmentBuilder    fn(int $port, string $userDataDirRelative): BrowserConfigFragment
     */
    public function __construct(
        private WorkbenchInterface $workbench,
        ProcessHostInterface $processHost,
        private string $workingDir,
        private string $behatConfigPath,
        private string $runUid,
        private string $fallbackBand,
        private string $fallbackBandSource,
        private ?string $executable,
        private string $browserDescription,
        private \Closure $fragmentBuilder
    ) {
        $this->chromeProfileProcessHost = $processHost;
    }

    /**
     * Gives the traits the workbench they log through and lock under.
     */
    private function getWorkbench(): WorkbenchInterface
    {
        return $this->workbench;
    }

    /**
     * Supplies the configured executable so image enumeration matches what the lanes launch.
     *
     * WHY STORED: sweeps run before workers launch, so they cannot infer the image name from a live Chrome
     * process or a worker config file that has not yet been written.
     *
     * @see ChromeProfileReaperTrait::getBrowserExecutable()
     */
    protected function getBrowserExecutable(): ?string
    {
        return $this->executable;
    }

    /**
     * Describes the browser mode and the scheduled port band the lanes are taken from.
     *
     * WHY THE BAND IS RESOLVED HERE: the banner must show the band the fleet really uses, including a project
     * override, so both read resolvePortBandOnce().
     *
     * {@inheritDoc}
     * @see BrowserLaneSetInterface::describe()
     */
    public function describe(): string
    {
        [$start, $end] = $this->resolvePortBandOnce();
        return $this->browserDescription . ', lanes on ports ' . $start . '-' . $end;
    }

    /**
     * Runs the identity sweep (only with a list of active runs), then the age sweep, and returns their lines.
     *
     * WHY BOTH: the identity sweep reclaims Chrome processes and profile dirs of runs that are provably no
     * longer active (the profile dir name carries its owning run UID), so it reclaims a fleet that crashed
     * minutes ago - unlike the age-based sweep, which cannot touch anything recent without risking a live run's
     * browser. Identity for lane profiles, age for everything we cannot attribute (interactive profiles,
     * half-deleted leftovers).
     *
     * WHY THE IDENTITY SWEEP NEEDS THE LIST: without the set of active runs nothing can be proven dead, so a
     * NULL list skips it entirely.
     *
     * {@inheritDoc}
     * @see BrowserLaneSetInterface::sweepLeftovers()
     */
    public function sweepLeftovers(?array $activeRunUids): array
    {
        $entries = [];
        if ($activeRunUids !== null) {
            foreach ($this->reapProfilesOfInactiveRuns($this->chromeProfilesRoot(), $activeRunUids) as $line) {
                $entries[] = ['sweep' => self::SWEEP_INACTIVE_RUNS, 'line' => $line];
            }
        }
        foreach ($this->reapStaleChromeProfiles($this->chromeProfilesRoot(), LocalChromeManager::STALE_PROFILE_MAX_AGE_SECONDS) as $line) {
            $entries[] = ['sweep' => self::SWEEP_STALE_PROFILES, 'line' => $line];
        }
        return $entries;
    }

    /**
     * Locks a free port of the scheduled band for the lane, creates its profile dir and returns the lane lease.
     *
     * WHY THE PORT IS RESERVED ACROSS PROCESSES, NOT JUST PROBED: a bare probe only deconflicts lanes inside
     * THIS coordinator (the in-memory $heldPorts list): between picking a port here and the worker's Chrome
     * actually binding it there are seconds (lane config write, worker spawn, Behat container boot, local
     * Chrome launch). In that window any independent run sharing the band - a second coordinator, or an
     * interactive RunTest if the bands were ever aligned - probes the same port, sees it free and takes it
     * too. Both then launch Chrome on it: the loser is not silent, but it costs a lane, because the local
     * manager refuses to kill the foreign browser and fails the run instead. The flock taken here keeps the
     * port ours from selection until the set is closed, which is well past the moment Chrome binds it.
     *
     * WHY A RUN-SCOPED PROFILE DIR: the name is prefixed with the run UID so no two runs ever share a profile
     * directory. A fixed "laneN" was reused across runs, and because the scheduled fleet runs as NT
     * AUTHORITY\SYSTEM while interactive/web runs run as a different account (e.g. SDREXF2\wampuser), a later
     * run would open a laneN profile that an earlier run of a DIFFERENT Windows account had created. Chrome
     * then could not decrypt that profile's DPAPI-protected state (encrypted under the other account's key)
     * and could not acquire the per-profile ProcessSingleton lock (Windows sharing violation, error 32), so it
     * aborted on launch and every login failed. A run-scoped directory guarantees each launch gets a clean
     * profile created and owned by the account actually running the fleet.
     *
     * WHY THE PORT IS GIVEN BACK AT ONCE WHEN THE PROFILE DIR FAILS: the caller gets no lease from a failed
     * reservation and so could never release it; a lane that will never run must not keep a port locked away
     * from other runs for the rest of the fleet's lifetime. The port stays in $heldPorts so this set does not
     * immediately reuse it.
     *
     * WHY THE LEASE RELEASE REAPS BEFORE IT UNLOCKS: as for the interactive session - a released port must not
     * be reclaimed by another run while our Chrome may still be bound to it.
     *
     * {@inheritDoc}
     * @see BrowserLaneSetInterface::reserveLane()
     */
    public function reserveLane(int $lane): BrowserLaneLeaseInterface
    {
        if ($this->closed) {
            throw new RuntimeException('Cannot reserve lane ' . $lane . ' of run ' . $this->runUid . ': its lane set is already closed.');
        }
        if (isset($this->portReservations[$lane])) {
            throw new RuntimeException('Lane ' . $lane . ' of run ' . $this->runUid . ' is already reserved.');
        }
        [$portStart, $portEnd] = $this->resolvePortBandOnce();
        $reservation = $this->reserveFreePort($portStart, $portEnd, $this->heldPorts);
        $port = $reservation['port'];
        // Recorded BEFORE anything else can throw, so no reservation can ever be won and then leaked without a
        // release.
        $this->portReservations[$lane] = $reservation;
        $this->heldPorts[] = $port;
        try {
            // IMPORTANT: the config value must stay RELATIVE - the local manager prepends getcwd().
            // An absolute path would be double-prepended and make Chrome fall back to the real default
            // profile. It is DERIVED from the absolute path rather than rebuilt by hand: two independent
            // constructions of the same path are exactly how the reapers drifted away from the profile
            // dir they were supposed to clean up.
            $profileDirAbsolute = $this->laneProfileDir($lane);
            $profileDirRelative = ltrim(substr($profileDirAbsolute, strlen($this->workingDir)), DIRECTORY_SEPARATOR);
            $this->ensureLaneProfileDir($lane);
            $fragment = ($this->fragmentBuilder)($port, $profileDirRelative);
        } catch (\Throwable $e) {
            // Not a suppression: rethrown at once, after giving back the port (see docblock).
            $this->releaseLanePortReservation($lane);
            throw $e;
        }

        $logger = $this->getWorkbench()->getLogger();
        $session = new BrowserSessionLease(
            $fragment,
            (string) $port,
            'port ' . $port,
            [
                'reap profile dir' => fn() => $this->reapLaneProfile($lane, $profileDirAbsolute),
                'release port lock' => fn() => $this->releaseLanePortReservation($lane)
            ],
            $logger
        );
        return new BrowserLaneLease(
            $session,
            fn() => $this->ensureLaneProfileDir($lane),
            fn() => $this->reapLaneProfile($lane, $profileDirAbsolute),
            $logger
        );
    }

    /**
     * Kills every Chrome of this run's lanes, removes their profile dirs, THEN releases every lane's port lock.
     *
     * WHY THIS ORDER: releasing the reservations first would let another run claim a port whose Chrome we are
     * still killing; that run would then meet our dying browser on its port, refuse to kill a foreign process
     * and fail - trading our clean shutdown for someone else's lost lane.
     *
     * WHY EACH STEP HAS ITS OWN GUARD: this is the last line of defence against leaked Chrome trees and locked
     * ports. A failure of the cleanup - including from the logger it uses, which writes to a database that may
     * be exactly what is broken - must never keep the locks; housekeeping never propagates.
     *
     * {@inheritDoc}
     * @see BrowserLaneSetInterface::close()
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        try {
            $this->cleanupLaneChromes();
        } catch (\Throwable $e) {
            $this->logQuietly($e);
        }
        try {
            $this->releaseLanePortReservations();
        } catch (\Throwable $e) {
            $this->logQuietly($e);
        }
    }

    /**
     * Resolves the scheduled band once per set: the bdt_parallel.yml key "port_band", else the manager's band.
     *
     * WHY MEMOIZED: the banner and every lane must use the same band, and the override file is read (and its
     * absence logged) once per run as before.
     *
     * @return int[] [startPort, endPort]
     */
    private function resolvePortBandOnce(): array
    {
        if ($this->portBand === null) {
            $this->portBand = $this->resolvePortBand(
                $this->behatConfigPath,
                self::OVERRIDE_KEY_SCHEDULED,
                $this->fallbackBand,
                $this->fallbackBandSource
            );
        }
        return $this->portBand;
    }

    /**
     * Makes sure a lane's Chrome profile dir exists immediately before a worker is launched into it.
     *
     * WHY IT IS NEEDED PER FEATURE AND NOT ONLY PER LANE: reserveLane() creates the dir once when the lane is
     * set up (through this method), but the lane reap DELETES it after every feature run - deliberately, so
     * the next feature in that lane cannot inherit a locked ProcessSingleton file or a half-written profile
     * from the previous one. Without recreating it before every feature, every feature after the first in a
     * lane would launch Chrome against a missing directory.
     *
     * @throws RuntimeException if the directory cannot be created
     */
    private function ensureLaneProfileDir(int $lane): void
    {
        // BdtPaths::ensure() is the one "create, tolerate a concurrent creator, fail loudly" implementation.
        BdtPaths::ensure($this->workingDir, ...$this->laneProfileSegments($lane));
    }

    /**
     * Reaps the orphaned Chrome tree of ONE lane and removes its profile dir, right after a feature ends or
     * the lane is killed.
     *
     * WHY INLINE, NOT ONLY AT END-OF-RUN: fleet workers launch Chrome detached, so Process::stop() on a
     * timed-out worker kills the worker but leaves its Chrome tree alive. When EVERY lane runs to the
     * wall-clock ceiling the coordinator itself may be killed by its launcher at that same moment, so a final
     * cleanup step might never execute. Reaping the instant we give up on a lane - while the coordinator is
     * provably still alive - frees the orphan regardless of what happens afterwards.
     *
     * WHY A WRAPPER: the reap itself is ChromeProfileReaperTrait::reapProfileDirQuietly(), shared with the
     * interactive session. This only fixes what every lane call needs - the lane's dir, its log label and the
     * lane settle time - so the callers (feature end, kill, early lane release) cannot pass different values.
     *
     * WHY THE PATH IS PASSED IN: it is built once in reserveLane(); building it again here could throw
     * (BdtPaths refuses an invalid segment), and this method must never throw.
     *
     * @param int    $lane               Lane number whose Chrome/profile to reap
     * @param string $profileDirAbsolute The lane's profile dir as built in reserveLane()
     */
    private function reapLaneProfile(int $lane, string $profileDirAbsolute): void
    {
        $this->reapProfileDirQuietly(
            $profileDirAbsolute,
            'BDT parallel cleanup: lane ' . $lane,
            self::LANE_REAP_SETTLE_MICROSECONDS
        );
    }

    /**
     * Builds the absolute profile dir of one lane of this run - the single source of truth for the path.
     *
     * WHY A HELPER: the path was previously rebuilt by hand in three places of RunParallel. When the dir was
     * made run-scoped (<run_uid>_laneN, to stop cross-account DPAPI/ProcessSingleton failures), only one of
     * them was updated; the two reapers kept building the old fixed "laneN" name. They then matched nothing,
     * killed nothing and - because removeDirectoryTree() reports a non-existent dir as successfully removed -
     * reported success while silently doing nothing. Every Chrome tree and profile dir of every run leaked
     * from that point on. Routing every call site through this method makes that class of drift impossible.
     */
    private function laneProfileDir(int $lane): string
    {
        return BdtPaths::absolute($this->workingDir, ...$this->laneProfileSegments($lane));
    }

    /**
     * Returns the BdtPaths segments of one lane's profile dir: the profiles folder and the lane_id.
     *
     * WHY SEGMENTS: laneProfileDir() resolves them and ensureLaneProfileDir() creates them through
     * BdtPaths::ensure(), which takes segments. Both reading this one list is what keeps the created and the
     * reaped dir the same; the dir name itself comes from LaneNaming, which the orphan sweep parses back.
     *
     * @return string[]
     */
    private function laneProfileSegments(int $lane): array
    {
        return [BdtPaths::FOLDER_CHROME_PROFILES, LaneNaming::laneId($this->runUid, $lane)];
    }

    /**
     * Builds the absolute chrome_profiles root shared by all runs and by the interactive RunTest session.
     *
     * WHY SEPARATE FROM laneProfileDir(): the sweeps and the end-of-run cleanup operate on the root, not on a
     * single lane, and must not re-derive the path independently.
     */
    private function chromeProfilesRoot(): string
    {
        return BdtPaths::absolute($this->workingDir, BdtPaths::FOLDER_CHROME_PROFILES);
    }

    /**
     * Releases the cross-process port reservation of ONE lane, if this set still holds it.
     *
     * WHY UNSET AND NOT JUST RELEASE: leaving a released reservation in the array would let close() hand an
     * already-closed handle to releaseReservation() a second time. Removing the entry keeps "present" and
     * "held" the same thing, so the lane lease's release step and close() can never both release one lock.
     */
    private function releaseLanePortReservation(int $lane): void
    {
        if (! isset($this->portReservations[$lane])) {
            return;
        }
        $this->releaseReservation($this->portReservations[$lane]);
        unset($this->portReservations[$lane]);
    }

    /**
     * Releases every lane's port reservation still held - the last step of close().
     *
     * WHY IT NEVER THROWS: it runs in close(), which runs in the coordinator's finally; releaseReservation()
     * itself tolerates an already-released or malformed reservation.
     */
    private function releaseLanePortReservations(): void
    {
        foreach (array_keys($this->portReservations) as $lane) {
            $this->releaseLanePortReservation($lane);
        }
    }

    /**
     * End-of-run backstop that reaps orphaned lane Chrome trees and purges their profile dirs.
     *
     * WHY THIS EXISTS: fleet workers launch Chrome detached, so a worker that is
     * hard-killed on timeout (Process::stop()) leaves its Chrome process tree running - the parent
     * worker dies but the detached browser does not. Nothing else in the coordinator removes these:
     * LocalChromeManager's own-leftover check only reaps a leftover at the NEXT run's launch on the same
     * profile, so between runs the orphan tree and its locked profile dir linger (the observed
     * symptom: six chrome.exe under \lane1 surviving a timed-out lane). This runs after the fleet,
     * on every exit path, to leave the machine clean.
     *
     * WHY SCOPED TO THIS RUN'S OWN lane DIRS: profile dirs are named "<run_uid>_laneN", so globbing on
     * this run's UID touches nothing that belongs to a concurrent interactive tester run or to another
     * coordinator. Artefacts of runs that died before reaching this backstop are NOT this method's job -
     * they are reclaimed by the startup sweeps of the next run.
     *
     * WHY IT NEVER THROWS: it runs in close(), so a throw would mask the real run outcome (or the original
     * exception on the failure path) and skip the release of the port locks. Every failure is logged loudly
     * instead - a leftover Chrome is a nuisance, not a reason to fail an otherwise-finalized run.
     */
    private function cleanupLaneChromes(): void
    {
        try {
            // Path comes from the single source of truth, so it can no longer drift from reserveLane().
            $profilesRoot = $this->chromeProfilesRoot();
            $laneDirs = glob($profilesRoot . DIRECTORY_SEPARATOR . LaneNaming::laneDirGlob($this->runUid), GLOB_ONLYDIR) ?: [];
            if ($laneDirs === []) {
                return;
            }

            $logger = $this->getWorkbench()->getLogger();

            // One process snapshot for the whole cleanup, so chrome.exe is scanned exactly once.
            // NULL means the snapshot could not be taken at all - typically because the machine is out
            // of memory, which is precisely when orphans exist. Removing the lane dirs on that path
            // would strip live browsers of their profile and leave processes nothing can attribute
            // later, so the whole cleanup is abandoned loudly and left to the next run's startup sweep.
            $chromeProcesses = $this->listChromeProcessCommandLines();
            if ($chromeProcesses === null) {
                $logger->warning('BDT parallel cleanup: could not enumerate chrome.exe processes - the end-of-run '
                    . 'Chrome cleanup was SKIPPED (not completed) for run ' . $this->runUid . '. ' . count($laneDirs)
                    . ' lane profile dir(s) were left in place; the next run reclaims them at startup.');
                return;
            }

            $killedAny = false;
            foreach ($laneDirs as $laneDir) {
                // Compare in the SAME path namespace Chrome's command line uses. realpath() resolved the
                // deploy junction (releases\<ver>\data -> shared\data) and shifted the string into a
                // different namespace than the worker's getcwd()-based launch path, so the equality match
                // could never hit on a junctioned deployment layout. glob() already returns the absolute
                // dir in the launch namespace - use it as-is.
                $killed = $this->reapChromeProfileDir($laneDir, $chromeProcesses);
                foreach ($killed as $pid) {
                    $logger->info('BDT parallel cleanup: killed orphan Chrome PID ' . $pid . ' bound to ' . $laneDir);
                }
                if ($killed !== []) {
                    $killedAny = true;
                }
            }
            // Chrome releases its profile file handles (ProcessSingleton lock, etc.) asynchronously
            // after taskkill returns; removing a dir immediately would race those handles and leave a
            // half-deleted profile. A short settle avoids that without polling.
            if ($killedAny) {
                usleep(1_000_000);
            }

            foreach ($laneDirs as $laneDir) {
                if (! $this->removeDirectoryTree($laneDir)) {
                    $logger->warning('BDT parallel cleanup: could not fully remove lane profile dir ' . $laneDir
                        . ' - a Chrome handle may still be open. It will be overwritten on the next run.');
                }
            }
        } catch (\Throwable $e) {
            // Backstop for the backstop: never let cleanup break the release of the locks or finalize.
            $this->logQuietly($e);
        }
    }

    /**
     * Logs an exception of a housekeeping step and swallows a failure of the logger itself.
     *
     * WHY: close() must never throw (see there). The logger writes to a database that may be exactly what is
     * broken; when it fails too, nothing safe is left to do.
     */
    private function logQuietly(\Throwable $e): void
    {
        try {
            $this->getWorkbench()->getLogger()->logException($e);
        } catch (\Throwable $ignored) {
            // Logging itself failed (e.g. workbench already torn down) - nothing safe left to do.
        }
    }
}
