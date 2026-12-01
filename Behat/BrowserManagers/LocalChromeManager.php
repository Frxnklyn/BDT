<?php
namespace axenox\BDT\Behat\BrowserManagers;

use axenox\BDT\Behat\Common\BdtPaths;
use axenox\BDT\Behat\Common\Traits\ChromeProfileReaperTrait;
use axenox\BDT\Behat\Common\Traits\PortProbingTrait;
use axenox\BDT\Behat\Common\XdebugState;
use axenox\BDT\Exceptions\ConfigException;
use exface\Core\DataTypes\FilePathDataType;
use exface\Core\Exceptions\RuntimeException;

/**
 * Starts and supervises a Chrome process on the machine that runs the tests.
 * 
 * Use this manager when Chrome should be launched by BDT itself, either headless or as a visible window.
 * Select it with the "manager" of an entry of the app-config key `BROWSER.DEFINITIONS` and configure it in
 * that entry's "config" (the example below).
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "executable": "data\\axenox\\BDT\\GoogleChromePortable\\App\\Chrome-bin\\chrome.exe",
 *     "headless": true,
 *     "port_band_interactive": "9201-9251",
 *     "port_band_scheduled": "9251-9300"
 * }
 *  
 * ```
 *  
 * Do not put `port` or `user_data_dir` into static configuration: BDT sets them per run when a test is
 * started interactively or in parallel lanes, so every run gets its own debugging port and profile.
 * 
 * @see BrowserManagerFactory
 *
 * WHY IT EXISTS: it is the former ChromeManager reduced to what is local-only. Operating-system
 * specifics (launching, killing, port lookup) moved to the process hosts, and the shared health policy
 * to AbstractBrowserManager, so this class holds only the Chrome-specific launch and recovery logic.
 *
 * LIFECYCLE: created by BrowserManagerFactory; start() launches Chrome (or reuses a healthy one),
 * stop() kills the owned process tree and sweeps the profile directory for survivors. The coordinator's
 * manager (never started) reserves the run's browser resources - reserveSession() for RunTest,
 * openLaneSet() (a LocalChromeLaneSet) for RunParallel - and writes `port` and `user_data_dir` into the
 * generated config, from which the manager inside the Behat child is built.
 */
class LocalChromeManager extends AbstractBrowserManager implements BrowserTabControlInterface, OwnsBrowserProcessInterface, SupportsParallelLanesInterface
{
    use ChromeProfileReaperTrait;
    use PortProbingTrait;

    /**
     * Profiles untouched for longer than this are abandoned and reclaimed by the lane set's age-based sweep.
     *
     * WHY A MINIMUM AND NOT THE THRESHOLD ITSELF: a profile of a live run must never look abandoned, so the
     * lane set uses at least the longest a run may last (see BrowserLaneSetInterface::sweepLeftovers()); this
     * value covers runs whose lifetime is unknown. Interactive profiles are not judged by age at all - RunTest
     * reclaims one only when its port lock proves the owner gone (see reserveSession()).
     */
    public const STALE_PROFILE_MAX_AGE_SECONDS = 6 * 3600;

    private const DEFAULT_PORT = 9222;
    private const DEFAULT_PORT_BAND_INTERACTIVE = '9201-9251';
    private const DEFAULT_PORT_BAND_SCHEDULED = '9251-9300';

    // The interactive port band lives in this manager's configuration (port_band_interactive)
    // and is DELIBERATELY separate from the scheduled band: a tester pressing the button while the
    // nightly fleet is running must be steered into a disjoint port window, so even a probe race can
    // only hit another interactive run - which the foreign-Chrome guard in doStart() then fails loudly.

    // Per-project bdt_parallel.yml key for the interactive band. Lives NEXT TO the scheduled
    // "port_band" key in the same override file; either may be present independently.
    private const OVERRIDE_KEY_INTERACTIVE = 'port_band_interactive';

    private ?int $pid = null;
    private ?int $port = null;
    private ?int $configuredPort = null;
    private ?string $executable = null;
    private ?string $userDataDir = null;
    private ?string $configuredUserDataDir = null;
    private ?bool $headless = null;
    private ?string $portBandInteractive = null;
    private ?string $portBandScheduled = null;

    /**
     * Resolves the local-only executable requirement before process operations begin.
     *
     * {@inheritDoc}
     *
     * @see AbstractBrowserManager::validateConfig()
     */
    public function validateConfig(): void
    {
        $missing = [];
        if ($this->executable === null || $this->executable === '') {
            $missing[] = 'executable';
        }
        if ($missing !== []) {
            throw new ConfigException(
                'Local Chrome requires the following configuration properties: ' . implode(', ', $missing) . '.'
            );
        }
    }

    /**
     * Path to the Chrome executable that BDT should launch.
     * 
     * Relative paths are resolved against the installation folder.
     * 
     * @uxon-property executable
     * @uxon-type string
     * @uxon-required true
     * 
     * WHY A SETTER: receives the executable (from the browser definition's config or a CLI override) through
     * UXON without coupling the manager to app config.
     */
    public function setExecutable(string $executable): void
    {
        $this->executable = $executable;
    }

    /**
     * Folder for the Chrome profile of this run.
     * 
     * This value is set by BDT at run time (one profile per interactive run or parallel lane) - do not
     * put it into static configuration. Relative paths are resolved against the installation folder.
     * 
     * @uxon-property user_data_dir
     * @uxon-type string
     * 
     * WHY SEPARATE FROM $userDataDir: configuring a manager does not claim runtime ownership of a
     * profile; the owned directory is only recorded once Chrome was actually launched with it.
     */
    public function setUserDataDir(string $userDataDir): void
    {
        $this->configuredUserDataDir = $userDataDir;
    }

    /**
     * TCP port for the Chrome remote debugging API of this run.
     * 
     * This value is set by BDT at run time (a free port from the configured port band) - do not put it
     * into static configuration, or concurrent runs would collide on it.
     * 
     * @uxon-property port
     * @uxon-type integer
     * @uxon-default 9222
     * 
     * WHY int: Symfony/YAML configuration may deliver numeric strings, which PHP coerces here.
     */
    public function setPort(int $port): void
    {
        $this->configuredPort = $port;
    }

    /**
     * Set to `false` to show the Chrome window, e.g. while stepping through a test in a debugger.
     * 
     * If omitted, Chrome runs headless unless a PHP debugger (Xdebug) is attached.
     * 
     * @uxon-property headless
     * @uxon-type boolean
     * @uxon-default true
     * 
     * WHY EXPLICIT OVERRIDE: the Xdebug-based fallback guesses; operators must be able to decide.
     */
    public function setHeadless(bool $headless): void
    {
        $this->headless = $headless;
    }

    /**
     * Range of debugging ports for tests started interactively (from the UI), e.g. `9201-9251`.
     * 
     * Keep it disjoint from `port_band_scheduled` so a tester starting a run never collides with the
     * scheduled parallel fleet.
     * 
     * @uxon-property port_band_interactive
     * @uxon-type string
     * @uxon-default 9201-9251
     * 
     * WHY RETAINED HERE: the interactive band belongs to the local manager's configuration; reserveSession()
     * reads it through getPortBandInteractive() to pick the port of a RunTest session.
     */
    public function setPortBandInteractive(string $portBand): void
    {
        $this->portBandInteractive = $portBand;
    }

    /**
     * Range of debugging ports for scheduled parallel runs, e.g. `9251-9300`.
     * 
     * Keep it disjoint from `port_band_interactive`.
     * 
     * @uxon-property port_band_scheduled
     * @uxon-type string
     * @uxon-default 9251-9300
     * 
     * WHY RETAINED HERE: the scheduled band belongs to the local manager's configuration; openLaneSet()
     * hands it to the run's lane set through getPortBandScheduled().
     */
    public function setPortBandScheduled(string $portBand): void
    {
        $this->portBandScheduled = $portBand;
    }

    /**
     * Launches Chrome, reclaiming only a BDT-owned leftover if the selected port is occupied.
     *
     * Healthy runtime state is reused to prevent a second process tree on the same profile.
     *
     * {@inheritDoc}
     *
     * @see AbstractBrowserManager::doStart()
     */
    protected function doStart(): BrowserStartResult
    {
        $this->getLogbook()->addLine('LocalChromeManager::start() called');
        $this->getLogbook()->addIndent(+1);
        if ($this->hasActiveSession() && $this->isAlive()) {
            $this->getLogbook()->addLine('start(): a healthy Chrome is already running on port ' . $this->port . ' - reusing it');
            // Balance the addIndent(+1) at the top of doStart(); this branch used to leave the logbook indented.
            $this->getLogbook()->addIndent(-1);
            $result = new BrowserStartResult($this->port, $this->pid, 0.0);
            // Not a new start: AbstractBrowserManager::start() keeps it out of the start history.
            $result->reused = true;
            return $result;
        }

        $this->getWorkbench()->getLogger()->info('Using Chrome for BDT', [], $this->getLogbook());
        $startTime = microtime(true);
        $executable = $this->executable;
        if ($executable !== null && FilePathDataType::isRelative($executable)) {
            $executable = getcwd() . DIRECTORY_SEPARATOR . $executable;
        }
        $userDataDir = null;
        if ($this->configuredUserDataDir !== null) {
            $userDataDir = FilePathDataType::isRelative($this->configuredUserDataDir)
                ? getcwd() . DIRECTORY_SEPARATOR . $this->configuredUserDataDir
                : $this->configuredUserDataDir;
        }
        $port = $this->configuredPort ?? self::DEFAULT_PORT;
        $this->getLogbook()->addLine("Config resolved — executable: {$executable}, userDataDir: {$userDataDir}, port: {$port}");

        if ($executable === null || $userDataDir === null) {
            $msg = '**ERROR** Local Chrome requires "executable" and "user_data_dir". '
                . 'Please set "executable" in ' . BrowserManagerFactory::describeSetting($this->getBrowserName(), 'executable')
                . ' and "user_data_dir" under DatabaseFormatterExtension > browser > config in your behat.yml.';
            $this->getLogbook()->addLine($msg);
            $this->getLogbook()->addIndent(-1);
            throw new ConfigException($msg, null, null);
        }
        $this->userDataDir = $userDataDir;
        $this->markStartBeenAttempted();

        $this->getLogbook()->addLine("Checking for an existing process on port {$port}...");
        $this->getLogbook()->addIndent(+1);
        $existingPid = $this->findPidByPort($port);
        if ($existingPid !== null) {
            $commandLine = $this->getProcessCommandLine($existingPid);
            if ($commandLine !== null && $this->createLeftoverReclaimer(dirname($userDataDir))->isOwnLeftover($commandLine)) {
                $this->getLogbook()->addLine("Found OUR leftover process PID {$existingPid} (command line matches our user_data_dir) — stopping it before launching a new instance");
                $this->pid = $existingPid;
                $this->stop();
                $this->getLogbook()->addLine("Waiting 500 ms for the old process to fully exit...");
                usleep(500_000);
            } elseif ($commandLine === null && $this->findPidByPort($port) === null) {
                $this->getLogbook()->addLine("Process PID {$existingPid} vanished before it could be inspected — port {$port} is free now");
            } else {
                $shownCommandLine = $commandLine === null ? '(command line not retrievable)' : $commandLine;
                $msg = "**ERROR** Port {$port} is occupied by a FOREIGN process (PID {$existingPid}): {$shownCommandLine}. "
                    . 'Refusing to kill it. This usually indicates a port-band collision between projects or runs — '
                    . 'check the port_band / port_band_interactive settings in bdt_parallel.yml and '
                    . BrowserManagerFactory::describeSetting($this->getBrowserName(), 'port_band_interactive / port_band_scheduled') . '.';
                $this->getLogbook()->addLine($msg);
                $this->getLogbook()->addIndent(-1);
                $this->getLogbook()->addIndent(-1);
                throw new RuntimeException($msg);
            }
        } else {
            $this->getLogbook()->addLine("No existing process found on port {$port}");
        }
        $this->getLogbook()->addIndent(-1);

        $headless = $this->resolveHeadless();
        $arguments = [];
        if ($headless) {
            $arguments[] = '--headless';
            $arguments[] = '--no-sandbox';
        }
        $arguments[] = '--window-size=1920,1080';
        $arguments[] = '--disable-extensions';
        $arguments[] = '--disable-gpu';
        $arguments[] = '--disable-dev-shm-usage';
        $arguments[] = '--disable-background-networking';
        $arguments[] = '--disable-sync';
        $arguments[] = '--disable-component-update';
        $arguments[] = '--disable-default-apps';
        $arguments[] = '--log-level=3';
        $arguments[] = '--remote-debugging-port=' . $port;
        $arguments[] = '--remote-debugging-address=127.0.0.1';
        $arguments[] = '--hide-crash-restore-bubble';
        $arguments[] = '--no-first-run';
        $arguments[] = '--no-default-browser-check';
        $arguments[] = '--user-data-dir=' . $userDataDir;

        $headlessLabel = $headless ? 'headless' : 'visible';
        $commandLine = $this->getProcessHost()->launchDetached($executable, $arguments);
        $this->getLogbook()->addLine('Launching Chrome (' . $headlessLabel . ') with command: ' . $commandLine);
        $this->getLogbook()->addLine("Launch command returned — Chrome process spawned, waiting for debug API to become ready...");
        $this->waitUntilReady($port);

        $this->getLogbook()->addLine("Chrome is ready — looking up the port owner to resolve the PID...");
        $pid = $this->findPidByPort($port);
        $this->getLogbook()->addIndent(-1);
        $this->pid = $pid;
        $this->port = $port;

        $elapsedMs = round((microtime(true) - $startTime) * 1000, 1);
        $this->getLogbook()->addLine("Chrome started successfully — PID: {$pid}, port: {$port}, startup time: {$elapsedMs} ms");
        $this->getLogbook()->addIndent(-1);

        return new BrowserStartResult($port, $pid, $elapsedMs);
    }

    /**
     * Stops the owned process tree and verifies profile-based cleanup catches stale or child PIDs.
     *
     * {@inheritDoc}
     *
     * @see BrowserManagerInterface::stop()
     */
    public function stop(): void
    {
        $this->getLogbook()->addLine("LocalChromeManager::stop() called");
        $this->getLogbook()->addIndent(+1);
        if ($this->pid === null && $this->userDataDir === null) {
            $this->getLogbook()->addLine("No Chrome process is being managed — nothing to do");
            $this->getLogbook()->addIndent(-1);
            return;
        }

        if ($this->pid !== null) {
            $this->getLogbook()->addLine("Stopping Chrome process tree of PID {$this->pid}...");
            $this->getProcessHost()->killTree($this->pid);
        } else {
            $this->getLogbook()->addLine("No PID recorded — relying on the profile-dir sweep below");
        }

        if ($this->userDataDir !== null) {
            try {
                $chromeProcesses = $this->listChromeProcessCommandLines();
                if ($chromeProcesses === null) {
                    $this->getLogbook()->addLine(
                        '**WARNING** Could not enumerate Chrome processes - the profile verification sweep was '
                        . 'SKIPPED, not completed. A leftover browser may still be bound to ' . $this->userDataDir
                        . '. The next run\'s startup sweep will reclaim it.'
                    );
                } else {
                    $survivors = $this->reapChromeProfileDir($this->userDataDir, $chromeProcesses);
                    if ($survivors !== []) {
                        $this->getLogbook()->addLine(
                            'Profile sweep killed ' . count($survivors) . ' Chrome process(es) the PID kill missed: '
                            . implode(', ', $survivors)
                        );
                    }
                }
            } catch (\Throwable $e) {
                $this->getLogbook()->addLine(
                    '**WARNING** Profile-dir sweep failed: ' . get_class($e) . ' — ' . $e->getMessage()
                );
            }
        }

        $this->pid = null;
        $this->port = null;
        $this->getLogbook()->addLine("Process tree killed — PID and port state reset");
        $this->getLogbook()->addIndent(-1);
    }

    /**
     * Waits for Windows and Chrome to release process handles before the next local launch.
     *
     * {@inheritDoc}
     *
     * @see AbstractBrowserManager::waitBeforeRestart()
     */
    protected function waitBeforeRestart(): void
    {
        $this->getLogbook()->addLine("Sleeping 2 s to allow the OS to fully release the port...");
        sleep(2);
    }

    /**
     * Supplies the local PID required by diagnostics.
     *
     * {@inheritDoc}
     *
     * @see OwnsBrowserProcessInterface::getPid()
     */
    public function getPid(): ?int
    {
        return $this->pid;
    }

    /**
     * Supplies the local debugging port required by diagnostics.
     *
     * {@inheritDoc}
     *
     * @see OwnsBrowserProcessInterface::getPort()
     */
    public function getPort(): ?int
    {
        return $this->port;
    }

    /**
     * Uses the managed local port or configured default so drivers can connect before the first start.
     *
     * {@inheritDoc}
     *
     * @see BrowserManagerInterface::getApiUrl()
     */
    public function getApiUrl(): string
    {
        return self::buildApiUrl($this->port ?? $this->configuredPort ?? self::DEFAULT_PORT);
    }

    /**
     * Builds the DevTools URL of a local Chrome on the given port - the single source of truth for it.
     *
     * WHY STATIC: the URL is needed for ports this instance does not run Chrome on. The coordinator's
     * manager describes lane and interactive sessions (buildConfigFragment()) whose Chrome is launched
     * later by another manager instance inside the Behat child, which then needs the same URL at run time
     * (getApiUrl(), waitUntilReady()). Deriving it from instance state would tie it to the wrong port, and
     * two hand-built strings would drift apart. The literal 127.0.0.1 (not "localhost") avoids the IPv6
     * lookup delay on Windows.
     *
     * @param int $port Remote debugging port
     * @return string e.g. http://127.0.0.1:9222
     */
    public static function buildApiUrl(int $port): string
    {
        return 'http://127.0.0.1:' . $port;
    }

    /**
     * Reserves a free port of the interactive band and the session's profile dir, for one RunTest run.
     *
     * WHY THE PORT IS RESERVED ACROSS PROCESSES, NOT JUST PROBED: independent concurrent interactive runs each
     * pick a port seconds before Chrome binds it, so a bare probe hands the same port to all of them (and,
     * because the port also names the profile dir, collapses their Chrome profiles into one). The
     * cross-process lock keeps the port this run's from here until release(), so the next tester can only
     * claim it afterwards.
     *
     * WHY A PORT-BASED PROFILE DIR AND CONFIG KEY: the port is unique among concurrently running BDT
     * instances by construction (it is locked, and the probe skipped bound ports), so
     * behat_interactive_<port>.yml and chrome_profiles\interactive<port> can never be shared by two live
     * runs - and both are bounded by the band width, so nothing accumulates across runs; a later run on the
     * same port reuses/overwrites them.
     *
     * WHY THE LOCK IS GIVEN BACK WHEN THE PROFILE DIR FAILS: the caller gets no lease from a failed
     * reservation and so could never release the port; it would stay locked until the process ends.
     *
     * WHY RELEASE REAPS BEFORE IT UNLOCKS: the Behat child launches Chrome detached, so a timed-out or crashed
     * run can leave the browser alive holding the profile - hence an explicit reap, not a bare rmdir. Doing it
     * before the port is unlocked means the freed port cannot be reclaimed by another interactive run whose
     * fresh interactive<port> dir this reap would then delete. reapProfileDirQuietly() never throws.
     *
     * WHY THE EXECUTABLE IS CHECKED FIRST: otherwise a wrong path would surface only inside the Behat child, as
     * a launch failure after config, log and child process existed. It is the same check RunParallel runs before
     * its run row (validateForLanes()), so both actions refuse the same configurations with the same message.
     *
     * WHY THE INTERACTIVE LEFTOVERS ARE RECLAIMED HERE: a hard-killed RunTest never releases its lease, so its
     * browser and its interactive<port> dir stay behind; installations that never run RunParallel have no other
     * sweep. Only provably dead sessions of THIS installation are touched
     * (LocalChromeLeftoverReclaimer::reclaimDeadInteractiveProfiles()), and it runs before this session's own
     * port is reserved.
     *
     * WHY THE PORT SCAN MAY RECLAIM A BOUND PORT: a dead session's browser may still listen on its port, which
     * would otherwise push every later RunTest to the next port for hours
     * (LocalChromeLeftoverReclaimer::reclaimOwnLeftoverOnPort()).
     *
     * {@inheritDoc}
     * @see BrowserManagerInterface::reserveSession()
     */
    public function reserveSession(string $workingDir, string $behatConfigPath): BrowserLeaseInterface
    {
        $this->assertExecutableIsFile($workingDir);
        $reclaimer = $this->createLeftoverReclaimer(BdtPaths::absolute($workingDir, BdtPaths::FOLDER_CHROME_PROFILES));
        $reclaimer->reclaimDeadInteractiveProfiles();
        $logger = $this->getWorkbench()->getLogger();

        [$portStart, $portEnd] = $this->resolvePortBand(
            $behatConfigPath,
            self::OVERRIDE_KEY_INTERACTIVE,
            $this->getPortBandInteractive(),
            BrowserManagerFactory::describeSetting($this->getBrowserName(), 'port_band_interactive')
        );
        $reservation = $this->reserveFreePort($portStart, $portEnd, [], $reclaimer->reclaimOwnLeftoverOnPort(...));
        $port = $reservation['port'];
        try {
            // ensure() creates the dir or throws; the name comes from the same method the release step uses.
            BdtPaths::ensure($workingDir, BdtPaths::FOLDER_CHROME_PROFILES, $this->interactiveProfileDirName($port));
            $fragment = $this->buildConfigFragment($port, $this->interactiveProfileDirRelative($port));
        } catch (\Throwable $e) {
            // Not a suppression: rethrown at once, after giving back the port (see docblock).
            $this->releaseReservation($reservation);
            throw $e;
        }

        $profileDirAbsolute = $workingDir . DIRECTORY_SEPARATOR . $this->interactiveProfileDirRelative($port);
        return new BrowserSessionLease(
            $fragment,
            (string) $port,
            'Allocated port ' . $port . ' (band ' . $portStart . '-' . $portEnd . ')',
            [
                'reap profile dir' => fn() => $this->reapProfileDirQuietly(
                    $profileDirAbsolute,
                    LocalChromeLeftoverReclaimer::INTERACTIVE_CLEANUP_LOG_LABEL,
                    LocalChromeLeftoverReclaimer::INTERACTIVE_CLEANUP_SETTLE_MICROSECONDS
                ),
                'release port lock' => fn() => $this->releaseReservation($reservation)
            ],
            $logger
        );
    }

    /**
     * Refuses an executable that is not a file, so RunParallel fails before its run row and lanes exist.
     *
     * {@inheritDoc}
     * @see SupportsParallelLanesInterface::validateForLanes()
     */
    public function validateForLanes(string $workingDir): void
    {
        $this->assertExecutableIsFile($workingDir);
    }

    /**
     * Opens the run's LocalChromeLaneSet with everything only this manager knows.
     *
     * WHY THE SET GETS VALUES AND A BUILDER INSTEAD OF THE MANAGER: the set needs the configured band, the
     * executable and the one config fragment builder this manager shares with its interactive session - but
     * none of the manager's launch state. Handing over exactly those keeps buildConfigFragment() private and
     * the set independent of a manager instance that might be started or stopped meanwhile.
     *
     * WHY IT DOES NOT RESOLVE THE BAND: the set resolves it on first use (see LocalChromeLaneSet::$portBand),
     * so opening the set reads no file and cannot fail on a malformed bdt_parallel.yml before the sweeps ran.
     *
     * WHY THE SET GETS THE MANAGER'S RECLAIMER: a lane port is reclaimed by exactly the rule the interactive
     * session uses (LocalChromeLeftoverReclaimer); a second copy in the set could drift from it.
     *
     * {@inheritDoc}
     * @see SupportsParallelLanesInterface::openLaneSet()
     */
    public function openLaneSet(string $workingDir, string $behatConfigPath, string $runUid): BrowserLaneSetInterface
    {
        return new LocalChromeLaneSet(
            $this->getWorkbench(),
            $this->getProcessHost(),
            $workingDir,
            $behatConfigPath,
            $runUid,
            $this->getPortBandScheduled(),
            BrowserManagerFactory::describeSetting($this->getBrowserName(), 'port_band_scheduled'),
            $this->getExecutable(),
            $this->describeBrowserMode(),
            fn(int $port, string $userDataDirRelative): BrowserConfigFragment => $this->buildConfigFragment($port, $userDataDirRelative),
            $this->createLeftoverReclaimer(BdtPaths::absolute($workingDir, BdtPaths::FOLDER_CHROME_PROFILES))
        );
    }

    /**
     * Creates the leftover reclaimer for one profiles root, with this manager's process host and executable.
     *
     * WHY ONE FACTORY: reserveSession(), openLaneSet() and doStart() must judge ownership and reclaim with the
     * same process host and browser image; building the reclaimer in three places could let them differ.
     *
     * @param string $profilesRoot Absolute chrome_profiles root of this installation
     */
    private function createLeftoverReclaimer(string $profilesRoot): LocalChromeLeftoverReclaimer
    {
        return new LocalChromeLeftoverReclaimer($this->getWorkbench(), $this->getProcessHost(), $profilesRoot, $this->getExecutable());
    }

    /**
     * Rejects a missing browser executable before a session or any lane is reserved.
     *
     * Relative paths are resolved against the installation root, just as local browser startup
     * resolves them against the worker's installation-root working directory. Checking up front avoids
     * turning one configuration error into a separate launch failure in every lane or in the Behat child.
     *
     * WHY ONE METHOD: RunParallel (validateForLanes()) and RunTest (reserveSession()) must refuse exactly the
     * same paths with the same message.
     *
     * @throws RuntimeException if the configured executable is empty or not a file
     */
    private function assertExecutableIsFile(string $workingDir): void
    {
        $executable = $this->getExecutable();
        $path = $executable;
        if ($path !== null && $path !== '' && FilePathDataType::isRelative($path)) {
            $path = rtrim($workingDir, '\\/') . DIRECTORY_SEPARATOR . $path;
        }
        if ($path === null || $path === '' || ! is_file($path)) {
            throw new RuntimeException(
                'Browser executable is not a file: ' . var_export($executable, true)
                . '. Configure "executable" in the config of the selected browser in BROWSER.DEFINITIONS.'
            );
        }
    }

    /**
     * Describes one local session: api_url from buildApiUrl(), browser.config with port and profile dir.
     *
     * WHY ONE METHOD FOR LANES AND THE INTERACTIVE SESSION: the interactive session lease and the lane set
     * both describe a local browser by port and profile dir. Building that description in one place keeps the
     * api_url spelling and the browser.config layout identical for both - two copies are how localhost and
     * 127.0.0.1 drifted apart before. Private: the lane set receives it as a closure from openLaneSet().
     *
     * WHY NO base_url: a local browser reaches the application the same way the server does, so the base
     * config's Mink base_url must stay in force.
     *
     * WHY user_data_dir IS RELATIVE: this manager prepends getcwd(); an absolute path would be
     * double-prepended into a broken "C:\...\C:\..." path and Chrome would fall back to the real default
     * profile.
     *
     * @param int    $port                Remote debugging port of the session
     * @param string $userDataDirRelative Profile dir relative to the installation root
     */
    private function buildConfigFragment(int $port, string $userDataDirRelative): BrowserConfigFragment
    {
        return new BrowserConfigFragment(
            self::buildApiUrl($port),
            null,
            $this->getBrowserName(),
            ['port' => $port, 'user_data_dir' => $userDataDirRelative]
        );
    }

    /**
     * Returns the interactive session's Chrome profile dir, relative to the installation root.
     *
     * WHY IT EXISTS: the profile dir is CREATED in reserveSession() and DELETED by the reap in the lease's
     * release. Those two built the path independently once, with a comment demanding they "mirror" each
     * other - a mirror that only a human could enforce, on a path whose one use is recursive deletion.
     * Deriving both from one method makes the mirror structural instead of documented.
     *
     * WHY RELATIVE: the generated config must carry exactly this value as user_data_dir, which this manager
     * resolves against getcwd(); the cleanup simply prepends its own working dir. Returning the relative form
     * serves both without a second method.
     */
    private function interactiveProfileDirRelative(int $port): string
    {
        return BdtPaths::relative(BdtPaths::FOLDER_CHROME_PROFILES, $this->interactiveProfileDirName($port));
    }

    /**
     * Returns the name of the interactive session's profile dir: "interactive<port>".
     *
     * WHY SEPARATE FROM interactiveProfileDirRelative(): reserveSession() creates the dir through
     * BdtPaths::ensure(), which takes the segments rather than a finished path. Both reading this one method
     * keeps the created and the deleted dir the same - a create/delete pair that must never drift.
     */
    private function interactiveProfileDirName(int $port): string
    {
        return LocalChromeLeftoverReclaimer::INTERACTIVE_PROFILE_DIR_PREFIX . $port;
    }

    /**
     * Returns the configured UXON property `port_band_interactive`, or its default `9201-9251`.
     *
     * WHY A PUBLIC GETTER: it is the read accessor of a UXON property, the normal ExFace pairing with
     * setPortBandInteractive(). Inside the manager, reserveSession() reads the band through it, so the default
     * is applied in exactly one place.
     */
    public function getPortBandInteractive(): string
    {
        return $this->portBandInteractive ?? self::DEFAULT_PORT_BAND_INTERACTIVE;
    }

    /**
     * Returns the configured UXON property `port_band_scheduled`, or its default `9251-9300`.
     *
     * WHY A PUBLIC GETTER: the read accessor of a UXON property, paired with setPortBandScheduled(). openLaneSet()
     * hands it to the run's lane set as the fallback band, so the default is applied in exactly one place.
     */
    public function getPortBandScheduled(): string
    {
        return $this->portBandScheduled ?? self::DEFAULT_PORT_BAND_SCHEDULED;
    }

    /**
     * Describes local visibility and port in startup and recovery diagnostics.
     *
     * {@inheritDoc}
     *
     * @see BrowserManagerInterface::describe()
     */
    public function describe(): string
    {
        return $this->describeBrowserMode()
            . ', port ' . ($this->port ?? $this->configuredPort ?? self::DEFAULT_PORT);
    }

    /**
     * Describes the browser mode without a port - the common part of describe() and the lane set's banner value.
     *
     * WHY PRIVATE: only this manager formats its own mode; the lane set receives the finished text from
     * openLaneSet() and adds its port band, so the banner never shows a driver port no lane uses.
     */
    private function describeBrowserMode(): string
    {
        return 'local Chrome, ' . ($this->resolveHeadless() ? 'headless' : 'visible');
    }

    /**
     * Tells a developer stepping through a test whether the browser can be watched.
     *
     * WHY BUILT FROM OWN STATE: the formatter used to infer this by matching words in describe(), which
     * broke silently whenever the description was reworded. The text is unchanged from that banner.
     *
     * {@inheritDoc}
     *
     * @see BrowserManagerInterface::getDebugHint()
     */
    public function getDebugHint(): ?string
    {
        return $this->resolveHeadless()
            ? 'Chrome remains headless - set "headless": false in ' . BrowserManagerFactory::describeSetting($this->getBrowserName(), 'headless') . ' to watch the browser'
            : 'Browser visible for stepping';
    }

    /**
     * Marks every local browser tab as owned because this manager owns the whole browser process.
     *
     * {@inheritDoc}
     *
     * @see BrowserTabControlInterface::isTestOwnedTab()
     */
    public function isTestOwnedTab(string $targetId): bool
    {
        return true;
    }

    /**
     * Queries local Chrome for diagnostics and abandoned-tab cleanup.
     *
     * {@inheritDoc}
     *
     * @see BrowserTabControlInterface::getTabList()
     */
    public function getTabList(): array
    {
        return $this->createDevToolsClient()->getTabList();
    }

    /**
     * Closes an abandoned local tab through Chrome's HTTP debugging endpoint.
     *
     * {@inheritDoc}
     *
     * @see BrowserTabControlInterface::closeTab()
     */
    public function closeTab(string $targetId): void
    {
        $this->createDevToolsClient()->closeTab($targetId);
    }

    /**
     * Binds a DevTools client to the current local debugging port for every operation.
     */
    private function createDevToolsClient(): ChromeDevToolsHttpClient
    {
        return new ChromeDevToolsHttpClient($this->getApiUrl(), $this->getLogbook());
    }

    /**
     * Probes the local DevTools endpoint with the timeout selected by the shared health policy.
     *
     * {@inheritDoc}
     *
     * @see AbstractBrowserManager::probe()
     */
    protected function probe(float $timeoutSeconds): bool
    {
        return $this->createDevToolsClient()->probe($timeoutSeconds);
    }

    /**
     * Avoids probing loopback before a local port has been assigned by a successful launch.
     *
     * {@inheritDoc}
     *
     * @see BrowserManagerInterface::hasActiveSession()
     */
    public function hasActiveSession(): bool
    {
        return $this->port !== null;
    }

    /**
     * Waits for a navigable page so driver initialization does not race Chrome's CDP startup.
     */
    private function waitUntilReady(int $port, int $timeoutSeconds = 10): void
    {
        $this->getLogbook()->addLine('waitUntilReady(): polling ' . self::buildApiUrl($port) . "/json/list (timeout: {$timeoutSeconds}s)...");
        $this->getLogbook()->addIndent(+1);
        $start = time();
        $attempt = 0;
        while (time() - $start < $timeoutSeconds) {
            $attempt++;
            $pages = (new ChromeDevToolsHttpClient(self::buildApiUrl($port), $this->getLogbook()))->getTabList();
            if ($pages === []) {
                $this->getLogbook()->addLine("Attempt #{$attempt}: tab list empty or Chrome not yet reachable — retrying in 200 ms...");
            } else {
                $this->getLogbook()->addLine("Attempt #{$attempt}: received " . count($pages) . " tab(s)");
                $this->getLogbook()->addIndent(+1);
                foreach ($pages as $page) {
                    $type = $page['type'] ?? '(no type)';
                    $wsUrl = $page['webSocketDebuggerUrl'] ?? '';
                    $this->getLogbook()->addLine("tab type: {$type}, url: " . ($page['url'] ?? '(none)') . ", wsDebuggerUrl: " . ($wsUrl !== '' ? $wsUrl : '(empty)'));
                    if ($type === 'page' && $wsUrl !== '') {
                        $elapsed = round((time() - $start) * 1000);
                        $this->getLogbook()->addLine("Chrome ready after {$attempt} attempt(s) ({$elapsed} ms)");
                        return;
                    }
                }
                $this->getLogbook()->addIndent(-1);
                $this->getLogbook()->addLine("Attempt #{$attempt}: no ready page tab yet — retrying in 200 ms...");
            }
            usleep(200_000);
        }

        $msg = "**ERROR** Chrome did not become ready on port {$port} within {$timeoutSeconds} seconds.";
        $this->getLogbook()->addLine($msg . " (total attempts: {$attempt})");
        $this->getLogbook()->addIndent(-1);
        throw new RuntimeException($msg);
    }

    /**
     * Finds the listener PID while preserving startup-race diagnostics from the existing manager.
     */
    private function findPidByPort(int $port): ?int
    {
        $this->getLogbook()->addLine("findPidByPort({$port}): looking up the port owner...");
        $this->getLogbook()->addIndent(+1);
        $pid = $this->getProcessHost()->findPidListeningOn($port);
        $this->getLogbook()->addLine($pid === null
            ? "No LISTENING process found on port {$port}"
            : "Found LISTENING process with PID {$pid}");
        $this->getLogbook()->addIndent(-1);
        return $pid;
    }

    /**
     * Reads process identity needed to distinguish a BDT leftover from a foreign listener.
     */
    private function getProcessCommandLine(int $pid): ?string
    {
        $this->getLogbook()->addLine("getProcessCommandLine({$pid}): querying the process command line...");
        $processHost = $this->getProcessHost();
        $commandLine = $processHost->getCommandLine($pid);
        if ($commandLine === null) {
            $exitCode = $processHost->getLastCommandExitCode() ?? 'n/a';
            $this->getLogbook()->addLine("getProcessCommandLine({$pid}): no command line retrievable (exit {$exitCode})");
            return null;
        }
        $this->getLogbook()->addLine("getProcessCommandLine({$pid}): {$commandLine}");
        return $commandLine;
    }

    /**
     * Returns the configured UXON property `executable` as written in the configuration (relative or absolute).
     *
     * WHY A PUBLIC GETTER: the read accessor of a UXON property, paired with setExecutable(). Inside the manager
     * the executable check, the launch, the lane set and the reaper's image name all read it from here.
     */
    public function getExecutable(): ?string
    {
        return $this->executable;
    }

    /**
     * Supplies the configured executable so the shared reaper can derive the image name to enumerate.
     *
     * @see ChromeProfileReaperTrait::getBrowserExecutable()
     */
    protected function getBrowserExecutable(): ?string
    {
        return $this->getExecutable();
    }

    /**
     * Applies an explicit visibility choice or retains the existing Xdebug fallback when it is absent.
     */
    private function resolveHeadless(): bool
    {
        if ($this->headless !== null) {
            return $this->headless;
        }
        return ! XdebugState::isDebuggerActive();
    }
}