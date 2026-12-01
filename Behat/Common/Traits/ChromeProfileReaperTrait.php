<?php
namespace axenox\BDT\Behat\Common\Traits;

use axenox\BDT\Behat\BrowserManagers\ProcessHosts\ProcessHostInterface;
use axenox\BDT\Behat\BrowserManagers\ProcessHosts\ProcessHostFactory;
use axenox\BDT\Behat\Common\LaneNaming;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * Shared reaper for orphaned Chrome process trees and their profile directories.
 *
 * WHY A TRAIT: both LocalChromeLaneSet (RunParallel's scheduled fleet, <run_uid>_lane<N> profiles) and
 * LocalChromeManager (the interactive session of a RunTest run, interactive<port> profile) launch Chrome
 * DETACHED. A worker/child
 * that is hard-killed on timeout leaves its Chrome tree alive, still holding a locked profile
 * dir. Both paths therefore need the identical end-of-run cleanup: find every Chrome bound to a
 * given profile dir, kill the tree, then remove the dir. Keeping one implementation guarantees the
 * two paths can never drift in HOW they match a Chrome to its profile (the lane1/lane10 prefix trap
 * is easy to reintroduce) or how they remove a locked profile tree.
 *
 * The process host owns operating-system-specific process and directory operations. None of these
 * cleanup methods throw - a leftover browser is a nuisance to log, never a reason to abort an
 * otherwise-finished run - so callers invoke them from finally blocks.
 *
 * Only reapProfileDirQuietly() needs the using class to provide getWorkbench() (for its log lines;
 * LocalChromeLaneSet and LocalChromeManager have it). Every other method returns its findings and leaves the
 * logging to the caller.
 *
 * @method WorkbenchInterface getWorkbench()
 */
trait ChromeProfileReaperTrait
{
    private ?ProcessHostInterface $chromeProfileProcessHost = null;

    /**
     * Shares one lazily selected process host across launch, discovery, and profile cleanup.
     */
    protected function getProcessHost(): ProcessHostInterface
    {
        if ($this->chromeProfileProcessHost === null) {
            $this->chromeProfileProcessHost = ProcessHostFactory::createForCurrentOs();
        }
        return $this->chromeProfileProcessHost;
    }

    /**
     * Supplies the configured browser executable from which the image name to enumerate is derived.
     *
     * WHY ABSTRACT: only the using class knows where its executable comes from (manager config,
     * app config, CLI argument); NULL means "not known" and yields the host's default image name.
     */
    abstract protected function getBrowserExecutable(): ?string;

    /**
     * Returns the process image name used to enumerate this class's browser processes.
     *
     * WHY ONE IMPLEMENTATION HERE: three classes each derived the name with their own copy of the
     * rule, which was Windows-only and could not be fixed for Linux in one place. The OS-specific
     * derivation now lives in the process host; this method only connects it to the executable.
     */
    protected function getBrowserImageName(): string
    {
        return $this->getProcessHost()->getImageNameForExecutable($this->getBrowserExecutable());
    }

    /**
     * Returns a single process snapshot so multiple profile sweeps scan the browser image only once.
     *
     * WHY A THIN WRAPPER: enumeration is OS-specific, but all reaper paths need the same command-line
     * snapshot and the same NULL-means-failure contract.
     *
     * @return array<int,string>|null PID => full command line, or NULL if enumeration failed
     */
    protected function listChromeProcessCommandLines(): ?array
    {
        return $this->getProcessHost()->listCommandLines($this->getBrowserImageName());
    }

    /**
     * Extracts the value of the --user-data-dir switch from a Chrome command line.
     *
     * WHY THIS EXISTS: matching the profile dir with a plain substring search was unreliable in two
     * ways. (1) Our launch command writes --user-data-dir="<dir>" with quotes, but Chrome re-serializes
     * the switch for its own renderer/gpu/utility children WITHOUT quotes when the path has no spaces -
     * so a quoted-only needle matched the browser process and never its children. That was invisible
     * while the browser was alive (tree cleanup took the children down), but any child orphaned by a crashed
     * or separately-killed parent could never be matched again and lingered forever. (2) A substring
     * match has the prefix trap (...\lane1 is a substring of ...\lane10). Parsing the value out and
     * comparing it for EQUALITY removes both problems by construction.
     *
     * @param string $commandLine Full command line of a chrome.exe process
     * @return string|null Normalized path, or NULL if the switch is absent
     */
    protected function extractUserDataDir(string $commandLine): ?string
    {
        $prefix = '--user-data-dir=';
        $pos = strpos($commandLine, $prefix);
        if ($pos === false) {
            return null;
        }
        $value = substr($commandLine, $pos + strlen($prefix));
        if (str_starts_with($value, '"')) {
            $end = strpos($value, '"', 1);
            $value = $end === false ? substr($value, 1) : substr($value, 1, $end - 1);
        } else {
            $value = substr($value, 0, strcspn($value, " \t"));
        }
        return $this->normalizeProcessPath($value);
    }

    /**
     * Normalizes a process path for comparison with the configured profile directory.
     *
     * WHY: process command lines and PHP may disagree on separator style, and a trailing separator
     * would break an otherwise-correct equality check. The process host owns OS-specific normalization.
     *
     * @param string $path Any absolute or relative process path
     * @return string Normalized path without a trailing separator
     */
    protected function normalizeProcessPath(string $path): string
    {
        return $this->getProcessHost()->normalizePath($path);
    }

    /**
     * Returns the "\<profiles-root-folder>\" marker used to recognize any BDT Chrome profile path,
     * regardless of which installation path it was launched from.
     *
     * WHY THIS EXISTS: the absolute profiles root contains the deployment release folder
     * (…\releases\<version>\data\…), and "data" is a junction into the SHARED data tree. So the same
     * physical profile is reachable under a different absolute path after every deployment. Matching
     * on the absolute root therefore made every Chrome started by a PREVIOUS release invisible to all
     * sweeps forever, while the shared profile dir itself was still deleted by the next run - the exact
     * fingerprint of "many un-killable chrome.exe, but no profile dirs on disk". The marker is derived
     * from the caller's own root (never hardcoded), so it stays correct if the folder is ever renamed.
     *
     * @param string $profilesRoot Absolute path of the chrome_profiles root
     * @return string|null Normalized marker like "<separator>chrome_profiles<separator>", or NULL if unusable
     */
    protected function profilesRootMarker(string $profilesRoot): ?string
    {
        $separator = $this->getProcessHost()->getDirectorySeparator();
        $root = $this->normalizeProcessPath($profilesRoot);
        $sepPos = strrpos($root, $separator);
        $rootName = $sepPos === false ? $root : substr($root, $sepPos + 1);
        if ($rootName === '') {
            return null;
        }
        return $separator . $rootName . $separator;
    }

    /**
     * Returns the release-independent identity of a Chrome profile path: everything from the
     * profiles-root folder name onwards, e.g. "chrome_profiles\a1b2c3_lane4".
     *
     * WHY AN IDENTITY INSTEAD OF THE ABSOLUTE PATH: see profilesRootMarker(). Comparing identities
     * lets a sweep started from release N recognize and reap a Chrome launched by release N-1, which
     * absolute-path equality could never do.
     *
     * WHY IT IS STILL SAFE: the identity always carries the profile dir NAME, which is either
     * "<run_uid>_laneN" (globally unique per run) or "interactive<port>" (unique per bound port), so a
     * genuinely foreign browser cannot collide with it. A path that does not contain the marker at all
     * returns NULL and is treated as foreign - the safe default of "never kill what we cannot claim".
     *
     * @param string $path         Any profile dir path, ours or from a foreign command line
     * @param string $profilesRoot Absolute path of the chrome_profiles root the caller works with
     * @return string|null Normalized identity, or NULL if the path is not under a BDT profiles root
     */
    protected function profileIdentity(string $path, string $profilesRoot): ?string
    {
        $marker = $this->profilesRootMarker($profilesRoot);
        if ($marker === null) {
            return null;
        }
        $normalized = $this->normalizeProcessPath($path);
        $pos = strrpos($normalized, $marker);
        if ($pos === false) {
            return null;
        }
        // +1 drops the leading separator so the identity starts at the root folder name itself.
        return substr($normalized, $pos + 1);
    }

    /**
     * Tells whether a browser's profile dir belongs to THIS installation - the one ownership rule of every
     * kill decision (port reclaim, launch leftover check, per-dir reap, both sweeps).
     *
     * WHY A NAME OR A MARKER IS NOT ENOUGH: several installations on one server ship the same port bands and
     * the same profile names ("interactive<port>"), and each has its own lock folder. A port whose lock THIS
     * installation wins can therefore be bound by a LIVE browser of another installation whose profile path
     * also contains "\chrome_profiles\interactive<port>". Matching on that text killed it.
     *
     * THE RULE:
     * 1. The process's profile dir lies in THIS profiles root: dirname($processUserDataDir) is the same directory
     *    as $profilesRoot (isSameDirectory(): file identity, following junctions and symlinks). So a browser
     *    launched through an older release path whose data folder is the same shared folder still counts as ours.
     * 2. Or the dir name is a lane dir name (LaneNaming: "<run_uid>_lane<N>", globally unique by its run UID)
     *    and a dir with that name exists below THIS profiles root - which covers a lane browser launched from
     *    a release folder that has been deleted since.
     * 3. Anything else - no resolvable path, another root - is NOT ours: never kill what cannot be proven ours.
     *
     * KNOWN LIMIT: an interactive browser launched from a release folder that has since been deleted cannot be
     * resolved any more and is not reclaimed; it holds its port until it is stopped by hand or the machine
     * restarts. That is preferred to killing another installation's live browser.
     *
     * @param string $processUserDataDir --user-data-dir of a process (as extractUserDataDir() returns it)
     * @param string $profilesRoot       Absolute chrome_profiles root of this installation
     */
    protected function isProfileOfThisInstallation(string $processUserDataDir, string $profilesRoot): bool
    {
        if (! is_dir($profilesRoot)) {
            return false;
        }
        $separator = $this->getProcessHost()->getDirectorySeparator();
        $normalized = $this->normalizeProcessPath($processUserDataDir);
        $sepPos = strrpos($normalized, $separator);
        if ($sepPos === false) {
            return false;
        }
        if ($this->isSameDirectory(substr($normalized, 0, $sepPos), $profilesRoot)) {
            return true;
        }
        $name = substr($normalized, $sepPos + 1);
        return $name !== ''
            && LaneNaming::ownerRunUidOfLaneDir($name) !== null
            && is_dir($profilesRoot . DIRECTORY_SEPARATOR . $name);
    }

    /**
     * Tells whether two paths name the same existing directory, following junctions and symlinks.
     *
     * WHY FILE IDENTITY AND NOT realpath() STRINGS: on Windows realpath() resolves a junction but keeps the
     * spelling stored in it - e.g. an 8.3 short name ("GIZEM~1.BIC") where the other path has the long one - so
     * two spellings of the same folder compare unequal. stat() follows the link and reports the volume and file
     * index (dev + ino), which identify the folder whatever the spelling. Only where a platform reports no
     * inode (0) are the normalized realpath() strings compared instead. A path that does not exist is never the
     * same directory.
     */
    private function isSameDirectory(string $a, string $b): bool
    {
        $statA = @stat($a);
        $statB = @stat($b);
        if ($statA === false || $statB === false) {
            return false;
        }
        if ($statA['ino'] !== 0 && $statB['ino'] !== 0) {
            return $statA['dev'] === $statB['dev'] && $statA['ino'] === $statB['ino'];
        }
        $realA = @realpath($a);
        $realB = @realpath($b);
        return $realA !== false && $realB !== false && $this->normalizeProcessPath($realA) === $this->normalizeProcessPath($realB);
    }

    /**
     * Kills every Chrome process tree bound to the given profile dir; returns the killed PIDs.
     *
     * WHY IDENTITY AND NOT ABSOLUTE-PATH EQUALITY: the absolute path embeds the deployment release
     * folder, so a Chrome launched before the last deployment carries a different string for the very
     * same physical profile and was never matched. profileIdentity() compares the release-independent
     * tail instead, so leftovers survive neither a deployment nor a coordinator restart.
     *
     * WHY THE OWNERSHIP CHECK ON TOP: the identity tail is the same in every installation of the server
     * ("chrome_profiles\interactive<port>"); a process is only killed when isProfileOfThisInstallation()
     * proves it ours.
     *
     * This matches Chrome's own children as well as the browser process, so an orphaned renderer whose
     * parent already died is still reaped. The host additionally tears down any tree that is still
     * intact, so a live browser and its children are killed in one call.
     *
     * @param string             $absProfileDir   Absolute profile dir whose Chrome tree(s) to kill
     * @param array<int,string>  $chromeProcesses Snapshot from listChromeProcessCommandLines()
     * @return int[] PIDs that were sent a kill (empty if none matched)
     */
    protected function reapChromeProfileDir(string $absProfileDir, array $chromeProcesses): array
    {
        // The profiles root is the parent of every lane/interactive profile dir, so it can be derived
        // here instead of being threaded through every call site.
        $profilesRoot = dirname($absProfileDir);
        $targetIdentity = $this->profileIdentity($absProfileDir, $profilesRoot);
        if ($targetIdentity === null) {
            // Not a path under a profiles root - claiming anything for it would be a guess.
            return [];
        }

        $killed = [];
        foreach ($chromeProcesses as $pid => $commandLine) {
            $dir = $this->extractUserDataDir($commandLine);
            if ($dir === null) {
                continue;
            }
            // Same name is not enough: another installation uses the same names (isProfileOfThisInstallation()).
            if ($this->profileIdentity($dir, $profilesRoot) === $targetIdentity
                && $this->isProfileOfThisInstallation($dir, $profilesRoot)) {
                $this->getProcessHost()->killTree((int) $pid);
                $killed[] = (int) $pid;
            }
        }
        return $killed;
    }

    /**
     * Recursively removes a directory and its contents through the process host.
     *
     * WHY DELEGATE: native deletion is required for locked browser files, and the host preserves the
     * platform-specific removal behavior while this trait keeps the cleanup flow shared.
     *
     * @param string $dir Absolute path of the directory to remove
     * @return bool TRUE if the directory no longer exists after the attempt
     */
    protected function removeDirectoryTree(string $dir): bool
    {
        return $this->getProcessHost()->removeDirectoryTree($dir);
    }

    /**
     * Kills every Chrome bound to ONE profile dir and removes the dir - logging what happened, never throwing.
     *
     * WHY ONE METHOD: the interactive close-out (today LocalChromeManager's session lease release, for the
     * interactive<port> profile) and the lane set (LocalChromeLaneSet::reapLaneProfile(), for one lane after
     * each feature or kill)
     * carried the same snapshot -> kill -> settle ->
     * remove sequence, including the same NULL-snapshot rule, in two copies. A fix to one (e.g. the rule that a
     * dir must not be removed when the process list could not be read) would not have reached the other.
     *
     * WHY THE DIR IS SKIPPED WHEN THE PROCESS LIST IS UNAVAILABLE: we then cannot know whether a browser is still
     * attached. Removing the dir anyway would leave a live Chrome with a deleted profile - an orphan no sweep
     * can attribute later. The skip is logged; the end-of-run cleanup and the next run's startup sweeps reclaim
     * the dir.
     *
     * WHY A SETTLE PAUSE: Chrome releases its profile file handles (ProcessSingleton lock, etc.) asynchronously
     * after the kill returns; removing the dir at once would race those handles into a half-deleted profile.
     * The caller chooses the length because the trade-off differs: a lane reap runs inside the fleet's drain
     * loop between two features and must not hold the lane longer than needed, an interactive close-out runs
     * once at the end.
     *
     * WHY IT NEVER THROWS: callers run it in finally blocks and inside the drain loop, where a throw would mask
     * the real run outcome or strand the other lanes. Resources are freed BEFORE anything is logged, because
     * the workbench logger writes to a database that may be exactly what is broken.
     *
     * @param string $absProfileDir      Absolute profile dir whose Chrome tree(s) to kill and which to remove
     * @param string $logLabel           Prefix of every log line, naming the caller (e.g. "BDT parallel cleanup: lane 3")
     * @param int    $settleMicroseconds Pause between a kill and the removal
     */
    protected function reapProfileDirQuietly(string $absProfileDir, string $logLabel, int $settleMicroseconds): void
    {
        try {
            $chromeProcesses = $this->listChromeProcessCommandLines();
            if ($chromeProcesses === null) {
                $this->getWorkbench()->getLogger()->warning($logLabel . ': could not enumerate browser processes - the '
                    . 'Chrome reap was SKIPPED (not completed). Profile dir ' . $absProfileDir . ' was left in place.');
                return;
            }

            $killed = $this->reapChromeProfileDir($absProfileDir, $chromeProcesses);
            if ($killed !== []) {
                usleep($settleMicroseconds);
            }
            $removed = $this->removeDirectoryTree($absProfileDir);

            $logger = $this->getWorkbench()->getLogger();
            foreach ($killed as $pid) {
                $logger->info($logLabel . ': killed orphan Chrome PID ' . $pid . ' bound to ' . $absProfileDir);
            }
            if (! $removed) {
                $logger->warning($logLabel . ': could not fully remove profile dir ' . $absProfileDir
                    . ' - a Chrome handle may still be open. A later run or the startup sweep reclaims it.');
            }
        } catch (\Throwable $e) {
            // Documented boundary (see docblock): cleanup must never break the caller's finally chain or drain loop.
            try {
                $this->getWorkbench()->getLogger()->logException($e);
            } catch (\Throwable $ignored) {
                // Logging itself failed (e.g. workbench already torn down) - nothing safe left to do.
            }
        }
    }

    /**
     * Kills Chromes bound to stale/vanished profile dirs under our profiles root and removes those dirs.
     *
     * WHY THIS EXISTS: the per-run cleanup in the coordinator's finally block only runs if the
     * coordinator survives. A hard kill (IIS app-pool recycle, scheduler budget, fatal error) skips it,
     * and because profile dirs are run-scoped the NEXT run does not know the previous run's dir names -
     * so nothing ever reclaims them. Chrome trees and profile dirs then accumulate without bound. This
     * sweep is age-based instead of identity-based, so it reclaims artefacts of runs it knows nothing
     * about. It is meant to be called at the START of a run, before any lane profile is created.
     *
     * WHY IT ALSO KILLS CHROMES WHOSE DIR NO LONGER EXISTS: a partially-removed profile leaves the
     * browser alive with a user-data-dir that is gone from disk; such a process can never be matched by
     * dir age again and would survive forever. Like every kill, it is limited to browsers of THIS
     * installation (isProfileOfThisInstallation()).
     *
     * WHY AGE-BASED AND NOT "not my run_uid": a concurrent run's freshly created profile must never be
     * reaped. The age threshold must comfortably exceed the longest expected run duration.
     *
     * WHY IT NEVER THROWS: callers invoke it as a housekeeping step; a leftover browser must never be
     * the reason a run refuses to start. Failures are returned as log lines for the caller to record.
     *
     * @param string $profilesRoot   Absolute path of the chrome_profiles root
     * @param int    $maxAgeSeconds  Profiles untouched for longer than this are considered abandoned
     * @return string[] Human-readable log lines describing what was reaped
     */
    protected function reapStaleChromeProfiles(string $profilesRoot, int $maxAgeSeconds): array
    {
        $lines = [];
        try {
            if (! is_dir($profilesRoot)) {
                return $lines;
            }
            $now = time();

            // Decide per directory whether it is abandoned. mtime (not creation time) is used so a
            // long-running but still-active profile is never reaped. Keyed by identity, so a process
            // launched from another release path still resolves to the same entry.
            $stale = [];
            foreach (glob($profilesRoot . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $dir) {
                $mtime = @filemtime($dir);
                if ($mtime === false || ($now - $mtime) <= $maxAgeSeconds) {
                    continue;
                }
                $identity = $this->profileIdentity($dir, $profilesRoot);
                if ($identity !== null) {
                    $stale[$identity] = $dir;
                }
            }

            // WHY THE WHOLE SWEEP IS ABANDONED WHEN THE PROCESS LIST IS UNAVAILABLE: without it we
            // cannot know which Chromes are still bound to these dirs. Deleting a profile dir out from
            // under a LIVE browser is what creates a process nothing can attribute afterwards, so
            // proceeding blind would manufacture the exact orphan this sweep exists to remove. Reporting
            // and doing nothing is the only honest option.
            $chromeProcesses = $this->listChromeProcessCommandLines();
            if ($chromeProcesses === null) {
                $lines[] = 'WARNING: could not enumerate chrome.exe processes - the stale profile sweep was '
                    . 'SKIPPED (not completed). ' . count($stale) . ' stale profile dir(s) were left in place '
                    . 'because removing them without killing their browsers first would orphan those processes.';
                return $lines;
            }

            // Kill every Chrome whose profile is one of ours and is either stale or already gone from
            // disk. Chromes of a live concurrent run are untouched: their dir exists and is fresh.
            $killedAny = false;
            foreach ($chromeProcesses as $pid => $commandLine) {
                $dir = $this->extractUserDataDir($commandLine);
                if ($dir === null) {
                    continue;
                }
                $identity = $this->profileIdentity($dir, $profilesRoot);
                // Only browsers of THIS installation (isProfileOfThisInstallation()); a dir that is gone from
                // our root still counts, because the rule resolves its parent, the root itself.
                if ($identity === null || ! $this->isProfileOfThisInstallation($dir, $profilesRoot)) {
                    continue;
                }
                if (isset($stale[$identity]) || ! is_dir($dir)) {
                    $this->getProcessHost()->killTree((int) $pid);
                    $lines[] = 'Reaped abandoned Chrome PID ' . (int) $pid . ' bound to ' . $dir;
                    $killedAny = true;
                }
            }

            // Chrome releases its profile handles asynchronously after tree cleanup returns; removing the
            // dirs immediately would race those handles and leave half-deleted trees behind.
            if ($killedAny) {
                usleep(1_000_000);
            }

            foreach ($stale as $dir) {
                if ($this->removeDirectoryTree($dir)) {
                    $lines[] = 'Removed abandoned profile dir ' . $dir;
                } else {
                    $lines[] = 'WARNING: could not remove abandoned profile dir ' . $dir . ' - a Chrome handle may still be open';
                }
            }
        } catch (\Throwable $e) {
            $lines[] = 'WARNING: stale profile sweep failed: ' . $e->getMessage();
        }
        return $lines;
    }

    /**
     * Kills Chromes and removes profile dirs that belong to runs which are provably no longer active.
     *
     * WHY THIS EXISTS ALONGSIDE reapStaleChromeProfiles(): the age-based sweep only reclaims artefacts
     * that have been untouched for many hours, because age is the only safety signal it has - a fresh
     * profile might belong to a run that is still executing. That leaves the common case uncovered: a
     * fleet that crashed twenty minutes ago has fresh profile dirs, so the age sweep skips it and its
     * Chrome trees keep burning CPU and memory until the threshold expires. But a lane profile dir is
     * named "<run_uid>_laneN", so it CARRIES the identity of its owning run. If that run is not the
     * current one and is not still active, every Chrome bound to it is an orphan regardless of age.
     * Identity is the correct criterion here; age is only the fallback for artefacts we cannot identify.
     *
     * WHY THE CALLER DECIDES WHAT "ACTIVE" MEANS: this trait must not know about the run data source.
     * The caller passes the set of run UIDs it considers live (its own, plus any other coordinator run
     * that has not finished yet), and everything else under the root is fair game.
     *
     * WHY NON-LANE DIRS ARE NEVER TOUCHED HERE: the interactive RunTest action uses
     * "interactive<port>" profile dirs, which carry no run UID and may belong to a tester working right
     * now. Those stay the exclusive business of the age-based sweep.
     *
     * WHY IT NEVER THROWS: housekeeping must never be the reason a run refuses to start.
     *
     * @param string   $profilesRoot Absolute path of the chrome_profiles root
     * @param string[] $activeRunUids Run UIDs whose lane profiles must be left alone (including the current run)
     * @return string[] Human-readable log lines describing what was reaped
     */
    protected function reapProfilesOfInactiveRuns(string $profilesRoot, array $activeRunUids): array
    {
        $lines = [];
        try {
            if (! is_dir($profilesRoot)) {
                return $lines;
            }
            $active = [];
            foreach ($activeRunUids as $uid) {
                $active[strtolower($uid)] = true;
            }

            // Collect the lane profile dirs whose owning run is not active any more. The dir name is
            // "<run_uid>_lane<N>"; LaneNaming owns how the UID is taken back out of it.
            $orphanDirs = [];
            foreach (glob($profilesRoot . DIRECTORY_SEPARATOR . LaneNaming::laneDirGlob(), GLOB_ONLYDIR) ?: [] as $dir) {
                $ownerUid = LaneNaming::ownerRunUidOfLaneDir(basename($dir));
                if ($ownerUid === null) {
                    continue;
                }
                $ownerUid = strtolower($ownerUid);
                if (! isset($active[$ownerUid])) {
                    // Keyed by release-independent identity, so a Chrome launched by a previous
                    // deployment still matches the very same physical lane profile.
                    $identity = $this->profileIdentity($dir, $profilesRoot);
                    if ($identity !== null) {
                        $orphanDirs[$identity] = $dir;
                    }
                }
            }
            if ($orphanDirs === []) {
                return $lines;
            }

            // Same reasoning as in reapStaleChromeProfiles(): with no process list we cannot tell which
            // of these dirs still has a live browser attached, and deleting one that does would create
            // an unattributable orphan. Report and leave everything untouched.
            $chromeProcesses = $this->listChromeProcessCommandLines();
            if ($chromeProcesses === null) {
                $lines[] = 'WARNING: could not enumerate chrome.exe processes - the inactive-run profile sweep was '
                    . 'SKIPPED (not completed). ' . count($orphanDirs) . ' orphan lane profile dir(s) were left in place.';
                return $lines;
            }

            $killedAny = false;
            foreach ($chromeProcesses as $pid => $commandLine) {
                $dir = $this->extractUserDataDir($commandLine);
                $identity = $dir === null ? null : $this->profileIdentity($dir, $profilesRoot);
                if ($identity !== null && isset($orphanDirs[$identity]) && $this->isProfileOfThisInstallation($dir, $profilesRoot)) {
                    $this->getProcessHost()->killTree((int) $pid);
                    $lines[] = 'Reaped orphan Chrome PID ' . (int) $pid . ' of inactive run, profile ' . $dir;
                    $killedAny = true;
                }
            }

            // Chrome releases its profile file handles asynchronously after tree cleanup returns; deleting
            // immediately would race those handles and leave half-removed trees behind.
            if ($killedAny) {
                usleep(1_000_000);
            }

            foreach ($orphanDirs as $dir) {
                if ($this->removeDirectoryTree($dir)) {
                    $lines[] = 'Removed profile dir of inactive run: ' . $dir;
                } else {
                    $lines[] = 'WARNING: could not fully remove profile dir ' . $dir
                        . ' - a Chrome file handle may still be open';
                }
            }
        } catch (\Throwable $e) {
            $lines[] = 'WARNING: inactive-run profile sweep failed: ' . $e->getMessage();
        }
        return $lines;
    }
}