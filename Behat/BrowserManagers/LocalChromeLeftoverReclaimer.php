<?php
namespace axenox\BDT\Behat\BrowserManagers;

use axenox\BDT\Behat\BrowserManagers\ProcessHosts\ProcessHostInterface;
use axenox\BDT\Behat\Common\Traits\ChromeProfileReaperTrait;
use axenox\BDT\Behat\Common\Traits\PortProbingTrait;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * Reclaims what dead BDT runs of THIS installation left behind on the ports and in the profile root a local
 * browser is about to use: a leftover browser on a port whose lock was won, and the interactive<port> dirs of
 * dead RunTest sessions.
 *
 * WHY A CLASS OF ITS OWN: the same rules serve the interactive session (LocalChromeManager::reserveSession()),
 * the lanes (LocalChromeLaneSet::reserveLane()) and the launch leftover check (LocalChromeManager::doStart()).
 * One object that both the manager and the lane set use directly keeps one copy of each rule.
 *
 * WHAT COUNTS AS OURS: only a browser whose profile dir belongs to THIS installation
 * (ChromeProfileReaperTrait::isProfileOfThisInstallation()). Other installations on the same server use the
 * same port bands and profile names, and their live browsers must never be killed.
 *
 * WHAT IT RELIES ON: every LIVE BDT browser of this installation is owned by a session or lane that holds its
 * port lock. A Chrome started by hand with a profile dir from this installation's chrome_profiles folder holds
 * no lock, so the reclaim cannot tell it from a dead run's leftover and may kill it. Do not debug with BDT
 * profile dirs - use a profile dir outside this installation's chrome_profiles folder
 * (BdtPaths::FOLDER_CHROME_PROFILES).
 */
final class LocalChromeLeftoverReclaimer
{
    use ChromeProfileReaperTrait;
    use PortProbingTrait;

    /**
     * Prefix of an interactive session's profile dir "interactive<port>".
     *
     * WHY HERE AND PUBLIC: reclaimDeadInteractiveProfiles() parses the port back out of the dir name, and
     * LocalChromeManager::interactiveProfileDirName() builds the name. One constant for both keeps the created
     * name and the parsed name from drifting apart; it lives with the parser so the manager depends on the
     * reclaimer and not the other way round.
     */
    public const INTERACTIVE_PROFILE_DIR_PREFIX = 'interactive';

    /**
     * Log label of every reap of an interactive profile dir.
     *
     * WHY SHARED: the manager's session release and this class's dead-session sweep reap the same kind of dir;
     * one label lets an operator find both in the log with one search.
     */
    public const INTERACTIVE_CLEANUP_LOG_LABEL = 'BDT interactive cleanup';

    /**
     * Pause between killing an interactive browser and removing its profile dir.
     *
     * WHY SHARED AND THIS LONG: both reaps of an interactive dir run once per RunTest, not inside a drain loop,
     * so they can afford a full second for Chrome to release its profile files before the dir is removed.
     */
    public const INTERACTIVE_CLEANUP_SETTLE_MICROSECONDS = 1_000_000;

    // Log label of a reclaimed leftover browser, and the pause between killing it and removing its profile dir
    // (shorter than the interactive close-out's: it runs inside a port scan, and the port wait below already
    // gave Chrome time to let go of its files).
    private const LEFTOVER_RECLAIM_LOG_LABEL = 'BDT leftover reclaim';
    private const LEFTOVER_RECLAIM_SETTLE_MICROSECONDS = 500_000;

    // How long one reclaim waits for a killed leftover to release its port, and how often it looks. Bounded:
    // the reclaim runs inside the port scan, which also caps the total of all reclaims per scan
    // (PortProbingTrait::getLeftoverReclaimBudgetSeconds()).
    private const LEFTOVER_PORT_WAIT_MICROSECONDS = 2_000_000;
    private const LEFTOVER_PORT_POLL_MICROSECONDS = 100_000;

    /**
     * Takes what every reclaim needs: the logger and lock dir (workbench), the manager's process host and the
     * profiles root of this installation.
     *
     * WHY THE MANAGER'S PROCESS HOST: the reclaimer kills and enumerates the same browser image the manager
     * launches, through the same OS abstraction.
     *
     * @param WorkbenchInterface   $workbench    For the logger and the lock directory
     * @param ProcessHostInterface $processHost  The manager's process host
     * @param string               $profilesRoot Absolute chrome_profiles root of this installation
     * @param string|null          $executable   Configured browser executable (decides the image to enumerate)
     */
    public function __construct(
        private WorkbenchInterface $workbench,
        ProcessHostInterface $processHost,
        private string $profilesRoot,
        private ?string $executable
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
     * Supplies the configured executable so image enumeration matches what the manager launches.
     *
     * @see ChromeProfileReaperTrait::getBrowserExecutable()
     */
    protected function getBrowserExecutable(): ?string
    {
        return $this->executable;
    }

    /**
     * Tells whether a process command line belongs to a browser of THIS installation.
     *
     * WHY PUBLIC: LocalChromeManager::doStart() decides with it whether the process on its port is its own
     * leftover (stop it) or foreign (fail loudly) - the same rule the port reclaim uses.
     *
     * @param string $commandLine Full command line of the process listening on a port
     */
    public function isOwnLeftover(string $commandLine): bool
    {
        $dir = $this->extractUserDataDir($commandLine);
        return $dir !== null && $this->isProfileOfThisInstallation($dir, $this->profilesRoot);
    }

    /**
     * Frees a port that a dead owner's browser still listens on - the reclaim callback of reserveFreePort().
     *
     * THE RULE: a port lock is held by its owner for the whole session - a RunTest until its lease is released,
     * a lane until its lane set is closed - and both reap their browser BEFORE they unlock. reserveFreePort()
     * calls this only after it WON the lock, so the owner is gone. If the port is then bound by a browser of
     * THIS installation (isOwnLeftover()), that browser is the dead owner's orphan: it is killed, its profile dir
     * removed, and the port used.
     *
     * WHY IT DOES NOT WAIT FOR A TIMEOUT OR AGE: the orphan of a hard-killed run keeps listening for hours; a
     * scan that treats it as busy moves every later run to the next port until some age sweep runs.
     *
     * WHAT IS NEVER TOUCHED: no PID on the port, a command line that cannot be read, and any process whose
     * profile is not in this installation's profiles root - in particular a live browser of another
     * installation, whose lock lives in another folder. Such a port is skipped exactly as a bound port always
     * was. A port whose lock is held elsewhere never reaches this method.
     *
     * WHY IT NEVER THROWS: it runs inside the scan while the lock is held; a throw would leave the lock handle
     * open for the rest of the process. Errors are logged and the port is skipped.
     *
     * ORDER: kill, wait for the port, remove the dir - then log (resources before logging).
     *
     * @param int $port Port whose lock the caller holds and which is bound
     * @return bool TRUE when our leftover was killed and the port is unbound now
     */
    public function reclaimOwnLeftoverOnPort(int $port): bool
    {
        try {
            $processHost = $this->getProcessHost();
            $pid = $processHost->findPidListeningOn($port);
            if ($pid === null) {
                return false;
            }
            $commandLine = $processHost->getCommandLine($pid);
            if ($commandLine === null || ! $this->isOwnLeftover($commandLine)) {
                return false;
            }
            $leftoverDir = (string) $this->extractUserDataDir($commandLine);
            $processHost->killTree($pid);
            $freed = $this->waitUntilPortUnbound($port);
            // Also kills children of the tree that outlived it, and removes the dir; never throws.
            $this->reapProfileDirQuietly(
                $leftoverDir,
                self::LEFTOVER_RECLAIM_LOG_LABEL . ' on port ' . $port,
                self::LEFTOVER_RECLAIM_SETTLE_MICROSECONDS
            );
            $this->getWorkbench()->getLogger()->info(
                self::LEFTOVER_RECLAIM_LOG_LABEL . ': killed orphan Chrome PID ' . $pid . ' on port ' . $port
                . ' (profile dir ' . $leftoverDir . ')' . ($freed ? '' : ' - the port is STILL bound and was skipped')
            );
            return $freed;
        } catch (\Throwable $e) {
            // Documented boundary (see docblock): the port is skipped, as a bound port always was.
            $this->logQuietly($e);
            return false;
        }
    }

    /**
     * Reaps every interactive<port> dir whose port lock can be taken at this moment, and leaves all others.
     *
     * WHY THE LOCK DECIDES AND NOT THE AGE: an interactive session holds its port lock until its lease is
     * released, and the release reaps the dir before it unlocks. A dir whose lock is free therefore belongs to a
     * session that died without releasing - however young it is. A dir whose lock is held belongs to a live
     * tester and is never touched, however old it is (a debugging session may last a day).
     *
     * WHY TAKE, REAP, RELEASE: holding the lock while reaping keeps a new session from claiming the port and
     * creating a fresh interactive<port> dir that this reap would delete. Never waits: a held lock is skipped.
     *
     * WHY ANOTHER INSTALLATION'S BROWSER IS SAFE: its "interactive<port>" has the same name, but the reap kills
     * only browsers whose profile is in THIS root (ChromeProfileReaperTrait::reapChromeProfileDir()).
     *
     * WHY LANE DIRS ARE NEVER TOUCHED: their owner is a coordinator run whose liveness only RunParallel can
     * judge (run table, lifetime); only interactive<port> names are considered.
     *
     * WHY IT NEVER THROWS: housekeeping must not be the reason a RunTest refuses to start.
     */
    public function reclaimDeadInteractiveProfiles(): void
    {
        try {
            $prefix = self::INTERACTIVE_PROFILE_DIR_PREFIX;
            $pattern = '/^' . preg_quote($prefix, '/') . '(\d+)$/D';
            $reaped = [];
            foreach (glob($this->profilesRoot . DIRECTORY_SEPARATOR . $prefix . '*', GLOB_ONLYDIR) ?: [] as $dir) {
                if (preg_match($pattern, basename($dir), $match) !== 1) {
                    continue;
                }
                $lock = $this->reservePortLockIfFree((int) $match[1]);
                if ($lock === null) {
                    continue;
                }
                try {
                    $this->reapProfileDirQuietly(
                        $dir,
                        self::INTERACTIVE_CLEANUP_LOG_LABEL,
                        self::INTERACTIVE_CLEANUP_SETTLE_MICROSECONDS
                    );
                } finally {
                    $this->releaseReservation($lock);
                }
                $reaped[] = $dir;
            }
            $logger = $this->getWorkbench()->getLogger();
            foreach ($reaped as $dir) {
                $logger->info('BDT interactive leftover sweep: reaped ' . $dir . ' (its port lock was free)');
            }
        } catch (\Throwable $e) {
            // Documented boundary (see docblock).
            $this->logQuietly($e);
        }
    }

    /**
     * Waits until nothing listens on the port any more, at most LEFTOVER_PORT_WAIT_MICROSECONDS.
     *
     * WHY: a killed Chrome releases its listening socket asynchronously. Checking once right after the kill
     * would skip a port that is free a moment later; waiting without a bound would stall the whole port scan.
     */
    private function waitUntilPortUnbound(int $port): bool
    {
        $waited = 0;
        while ($this->isPortBound($port)) {
            if ($waited >= self::LEFTOVER_PORT_WAIT_MICROSECONDS) {
                return false;
            }
            usleep(self::LEFTOVER_PORT_POLL_MICROSECONDS);
            $waited += self::LEFTOVER_PORT_POLL_MICROSECONDS;
        }
        return true;
    }

    /**
     * Logs an exception of a housekeeping step and swallows a failure of the logger itself.
     *
     * WHY: both public reclaims promise never to throw; the logger writes to a database that may be exactly
     * what is broken, and then nothing safe is left to do.
     */
    private function logQuietly(\Throwable $e): void
    {
        try {
            $this->getWorkbench()->getLogger()->logException($e);
        } catch (\Throwable $ignored) {
            // The logger itself failed (e.g. its database is down); nothing safe is left to do.
        }
    }
}
