<?php
namespace axenox\BDT\Actions;

use axenox\BDT\BDTApp;
use axenox\BDT\Behat\BrowserManagers\BrowserManagerFactory;
use axenox\BDT\Behat\BrowserManagers\BrowserManagerInterface;
use axenox\BDT\Behat\BrowserManagers\SupportsParallelLanesInterface;
use axenox\BDT\Behat\Common\BdtConfig;
use axenox\BDT\Behat\Common\BdtPaths;
use axenox\BDT\Behat\Common\BehatCommandBuilder;
use axenox\BDT\Behat\Common\GeneratedBehatConfig;
use axenox\BDT\Behat\Common\LaneNaming;
use axenox\BDT\Behat\Common\ProcessOutputDrain;
use axenox\BDT\Behat\Common\RunOptions;
use axenox\BDT\Behat\Common\XdebugState;
use exface\Core\CommonLogic\UxonObject;
use axenox\BDT\Behat\Common\Traits\ChromeProfileReaperTrait;
use axenox\BDT\Behat\Common\Traits\FeaturePathResolverTrait;
use axenox\BDT\Behat\Common\Traits\PortProbingTrait;
use axenox\BDT\Behat\Common\RunConstraintPresenter;
use axenox\BDT\Behat\Common\RunLifecycle;
use axenox\BDT\Behat\Common\RunLogDigest;
use axenox\BDT\Behat\Common\RunScope;
use axenox\BDT\Exceptions\RunConstraintException;
use exface\Core\CommonLogic\AbstractAction;
use exface\Core\CommonLogic\Actions\ServiceParameter;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\DataTypes\FilePathDataType;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\CommonLogic\Queue\CliTaskQueue;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\ResultFactory;
use exface\Core\Interfaces\Actions\iCanBeCalledFromCLI;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Interfaces\Tasks\ResultInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use Symfony\Component\Process\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use exface\Core\CommonLogic\Debugger\LogBooks\MarkdownLogBook;

/**
 * Coordinator action for parallel BDT test execution, driven by a DYNAMIC WORK QUEUE.
 *
 * WHY A QUEUE INSTEAD OF STATIC BUCKETS:
 * Features used to be split into N disjoint buckets up front, one long-lived Behat process per
 * bucket. That distribution had two structural defects. First, when a lane was killed (idle hang or
 * wall-clock ceiling) every remaining feature in its bucket was simply never executed - it produced
 * no child row at all, so the run's shortfall showed up only as "expected > actual", the silent
 * outcome this framework exists to prevent. Second, buckets never rebalance: a lane that drew light
 * features finished early and then sat idle while a lane with heavy features still ran, so
 * wall-clock was dictated by the unluckiest bucket rather than by the total workload.
 *
 * The queue fixes both. All matched features go into ONE ordered queue owned by the coordinator.
 * Each lane is a SLOT (fixed port, fixed lane config, fixed profile dir) that executes exactly ONE
 * feature per Behat process; when that process exits, the slot takes the next feature from the
 * queue. Work therefore flows to whichever lane is free, so no lane idles while work remains.
 *
 * WHY THE QUEUE IS COORDINATOR-OWNED AND IN-MEMORY: the obvious alternative - a shared queue table
 * that workers claim rows from - would need atomic claim logic (row locks, in-flight vs. unstarted
 * bookkeeping, stale-claim recovery) and would add a fresh contention point to a system that already
 * fights optimistic-locking conflicts. Here the coordinator is the only process that ever touches
 * the queue, so there is no concurrency to arbitrate: no claim protocol, no lock, no new table.
 *
 * WHY ONE FEATURE PER PROCESS: it makes the process boundary carry the bookkeeping. The feature a
 * lane was executing when it timed out is unambiguous (there is exactly one), so it can be recorded
 * as failed instead of vanishing, and the untouched remainder of the queue keeps flowing to other
 * lanes. It also bounds the timeouts to a single feature rather than to a whole bucket, which turns
 * them from a blunt ceiling into a precise "this feature hung" signal.
 *
 * POISON-FEATURE POLICY: a feature killed by a timeout is NEVER requeued. Re-serving it to the next
 * free lane would let one pathological feature hang every lane in turn and consume the whole run.
 * It is recorded as a worker failure exactly once and the run continues without it.
 *
 * Why the coordinator owns the run-row lifecycle: in attach-mode the worker's
 * DatabaseFormatter binds to an existing run_uid and deliberately skips run creation,
 * expected-count computation and finalization. So the only process that touches the run
 * row itself is this coordinator - it creates it, writes the expected scope, and finalizes
 * it. The worker only inserts run_feature / run_scenario / run_step children under the UID.
 */
class RunParallel extends AbstractAction implements iCanBeCalledFromCLI
{
    // Port-band resolution and free-port probing shared with the interactive RunTest action,
    // so the two execution paths can never drift apart in how they allocate Chrome ports.
    use PortProbingTrait;
    use ChromeProfileReaperTrait;
    use FeaturePathResolverTrait;

    // NOTE ON THE TOTAL (wall-clock) TIMEOUT PER FEATURE RUN: it is PARALLEL.WORKER_TIMEOUT_SECONDS, resolved
    // by BdtConfig::resolveWorkerTimeout() - the one resolver RunTest uses as well (default 1800 s, 0 or a
    // negative value disables it). We never use runCliCommand's 60s default - a Behat run needs far longer.
    // Symfony Process enforces it per worker process and throws on exceedance; that throw is caught
    // per-lane in the drain phase, so a hung worker is a recorded failure, not a stall. Since the queue, a
    // worker process executes exactly ONE feature, so the ceiling bounds a single feature and names the one
    // that hung. It fires even while the worker is still making progress; disable it to rely purely on the
    // idle timeout below.

    // Idle (inactivity) ceiling per worker, used as the FALLBACK when
    // PARALLEL.WORKER_IDLE_TIMEOUT_SECONDS is not set in app config. In contrast to the TOTAL
    // timeout above, the idle timer RESETS whenever the lane shows PROGRESS - and progress here means
    // EITHER new console output OR a  growing run_step count for this lane's own featuresin the DB (the coordinator
    // polls that count during the drain). This DB-aware definition is deliberate: a long
    // works-as-expected step emits NO stdout while it runs, it only keeps INSERTing run_step rows per
    // substep, so an output-only idle timeout would wrongly kill a lane that is actually progressing.
    // Only a lane that has produced neither signal for this many seconds (a genuine hang) times out.
    // Since the queue landed, the DB half of that signal is scoped to the ONE feature the lane is
    // currently executing, which is strictly more precise than the old whole-bucket sum.
    // Set to 0 in app config to disable.
    private const WORKER_IDLE_TIMEOUT_SECONDS = 600;

    // How many CONSECUTIVE timeouts a lane may suffer before it is retired from the queue rotation.
    //
    // WHY A LANE CAN BE RETIRED AT ALL: after a timeout we cannot tell whether the FEATURE hung or
    // the LANE itself is broken (a Chrome that never comes up on that port, a profile dir we cannot
    // clear). The poison-feature policy handles the first case by never requeuing the feature, but
    // if the lane is the broken party it would keep accepting features and time out on each one,
    // burning the entire queue at one timeout per feature. Requiring several consecutive timeouts
    // before retiring the lane distinguishes the two: an isolated bad feature leaves the lane usable
    // (the next feature completes and resets the counter), while a genuinely broken lane trips the
    // limit quickly and steps out so the remaining work goes to lanes that still function.
    private const LANE_MAX_CONSECUTIVE_TIMEOUTS = 2;

    // Pause between killing a lane's orphan Chrome and removing its profile dir (see
    // ChromeProfileReaperTrait::reapProfileDirQuietly()). Shorter than the interactive close-out's because a
    // lane reap runs inside the drain loop between two features and must not hold the lane longer than needed.
    private const LANE_REAP_SETTLE_MICROSECONDS = 500_000;

    // App-config keys for the parallel orchestration layer. Kept as constants so the reads in
    // resolveMaxWorkers()/resolveWorkerIdleTimeout() can never drift from config. Browser settings
    // (executable, headless, port bands) are NOT here: they belong to the browser manager and are read
    // through the coordinator manager created by BrowserManagerFactory.
    private const CFG_MAX_WORKERS = 'PARALLEL.MAX_WORKERS';
    private const CFG_WORKER_IDLE_TIMEOUT = 'PARALLEL.WORKER_IDLE_TIMEOUT_SECONDS';

    // Per-project bdt_parallel.yml key for the SCHEDULED band. The override file itself (name,
    // location, rationale) is owned by PortProbingTrait, shared with the interactive RunTest
    // action - only the key differs per execution path.
    private const OVERRIDE_KEY_SCHEDULED = 'port_band';

    private ?RunLifecycle $lifecycle = null;
    private ?RunScope $scope = null;
    private (BrowserManagerInterface&SupportsParallelLanesInterface)|null $coordinatorManager = null;
    private ?string $browserExecutable = null;

    /**
     * Seconds reserved before the granted lifetime for the close-out, so the coordinator ends the run
     * ITSELF instead of being hard-killed by the launcher.
     *
     * WHY A RESERVE AT ALL: a queue kill lands wherever it lands - for a long run, inside the fleet
     * drain - leaving the run row with finished_on NULL, no duration and no log even though hours of
     * results were produced, which is indistinguishable from a traceless crash. By stopping dispatch
     * and killing the lanes this many seconds BEFORE the deadline, the coordinator runs its normal
     * close-out (stage log digest, finalize the run row) in the clear, and the hard kill can no longer
     * land inside it.
     *
     * WHY THIS SIZE: the close-out stops up to N lanes, reaps their Chrome trees and profile dirs,
     * stages the (byte-capped) on-disk worker-log digest and issues one DB finalize update. 120 s is
     * generous headroom for that even on a loaded host, while staying negligible next to any realistic
     * lifetime. It is NOT a lifetime and does not duplicate PARALLEL.WORKER_TIMEOUT_SECONDS - it bounds the
     * close-out, not a feature.
     */
    private const CLOSEOUT_BUDGET_SECONDS = 120.0;

    // How often (seconds) the drain loop queries the DB for the run's run_step count to detect
    // progress. Kept much coarser than ProcessOutputDrain::POLL_MICROSECONDS because a COUNT round-trip is far
    // heavier than reading a pipe: a long works-as-expected step inserts a run_step per substep, so
    // polling every 60 seconds is more than enough to prove the fleet is alive without hammering
    // the DB while N workers run for minutes.
    private const DB_PROGRESS_POLL_SECONDS = 60.0;

    /**
     * Hard row ceilings for the two coordinator-side reads whose truncation would be DESTRUCTIVE or
     * BLINDING, rather than merely incomplete.
     *
     * WHY AN EXPLICIT LIMIT INSTEAD OF NONE: an unlimited dataRead() is silently truncated by whatever
     * default page size the meta object carries. For the run read that means an active run falls off the
     * end and has its live browser killed; for the run_feature read it means a lane's own feature is
     * missing from the heartbeat, so the lane reads as permanently idle and is killed although it is
     * progressing. Both failures are invisible. Asking for a bounded number of rows on purpose turns
     * them into a condition we can DETECT: a result that fills the limit exactly cannot be proven
     * complete, so the caller refuses to act on it instead of acting on half the truth.
     */
    private const ACTIVE_RUN_READ_LIMIT = 500;
    private const RUN_FEATURE_READ_LIMIT = 5000;

    /**
     * Safety margin (seconds) added to the granted lifetime before an unfinished run is judged dead.
     *
     * WHY: another run's started_on is written only AFTER its own setup (input checks, scope resolution,
     * browser manager creation), whereas the launcher's
     * lifetime clock started earlier - at the moment the queue spawned that run. Its real wall-clock
     * ceiling is therefore reached slightly LATER than "started_on + lifetime" suggests. Comparing
     * against started_on alone would round that gap down and could declare a run dead while it is in
     * its final legitimate minutes, killing its live browser. The margin covers the setup gap so the
     * judgement only ever errs in the safe direction (leaving a profile the mtime sweep reclaims later).
     */
    private const RUN_START_MARGIN_SECONDS = 600.0;

    // Environment overrides applied to every worker process. The key one is XDEBUG_MODE=off: it
    // disables the Xdebug debugger in the worker regardless of the inherited xdebug.mode/trigger, so
    // workers never connect back to the IDE's single debug client (port 9003). Without this, a
    // coordinator launched under a debugger makes every worker inherit the Xdebug trigger; the IDE
    // serializes those debug sessions, blocking the 3rd/4th worker at startup and capping real
    // concurrency at ~2. XDEBUG_SESSION/XDEBUG_TRIGGER are set to false so Symfony Process REMOVES
    // them from the inherited environment, neutralizing any trigger that XDEBUG_MODE alone might miss.
    // All other parent env vars (PATH, etc.) are inherited unchanged.
    private const WORKER_ENV = [
        'XDEBUG_MODE'         => 'off',
        'XDEBUG_SESSION'      => false,
        'XDEBUG_TRIGGER'      => false
    ];

    /**
     * Captured at the very TOP of perform() - the instant the coordinator process really began work.
     *
     * WHY NOT $runStart: the run row (and $runStart) is created only after the input checks and scope
     * resolution, and the launcher's lifetime clock started when the process was spawned. The
     * self-imposed deadline must therefore be measured from here, not from $runStart - measuring from
     * $runStart would hand the coordinator time it does not actually have and let a hard kill land inside
     * the close-out anyway.
     */
    private float $performStart = 0.0;

    /**
     * The wall-clock lifetime (seconds) granted by the launcher, resolved once from the launcher env var
     * CliTaskQueue::ENV_TASK_TIMEOUT_SECONDS - the single place that enforces it. NULL means the env var
     * was absent, i.e. nothing bounds this process (unbounded in practice); every consumer must treat
     * NULL as "cannot conclude anything" and neither impose a deadline nor declare another run dead.
     */
    private ?float $maxRuntimeSeconds = null;

    /**
     * Copy of the run row's creation time, kept here because the drain loops measure many elapsed times
     * against it. It is the microtime delta basis of the run duration (seconds - the duration_ms column
     * historically stores seconds in this codebase).
     */
    private float $runStart = 0.0;

    /**
     * The human-readable startup banner (worker count, headless state, debugger state), built once
     * before the fleet launches and reused in the final CLI message so the same expectation the user
     * saw at the start is echoed back at the end.
     */
    private string $startupBanner = '';

    /**
     * The living run-log for the DB "log" column, owned by the RunLifecycle and aliased here because the
     * fleet appends to it all the time. It is a MarkdownLogBook (the framework's existing
     * structured-log type, also used by DatabaseFormatter for step logbooks) that the coordinator
     * appends to AS THE RUN HAPPENS: run facts up front, then one section per FEATURE RUN, created when that
     * feature is dispatched to a lane and filled in when its worker finishes, times out or fails. Building
     * it live means the events the coordinator observes firsthand (launch, exit, timeout, worker failure)
     * are recorded without re-parsing, and each feature's Behat summary is parsed once from its own
     * now-closed worker log at the moment it ends.
     * Persisted (capped) onto the run row in the single close-out. Nullable so a very early failure
     * before it is initialised still finalises cleanly.
     */
    private ?MarkdownLogBook $runLog = null;

    // Coordinator diagnostic log handle, held on the instance rather than local to runFleet() so the
    // close-out phase (cleanup, log staging, finalization) can still write to it. WHY THIS MATTERS:
    // a run once ended with no finished_on and no run log, and the diagnostic file gave no clue -
    // because it had already been closed one statement before the phase that failed. Everything that
    // happens after the fleet drains was, by construction, invisible.
    /**
     * @var resource|null
     */
    private $diagLog = null;

    /**
     * Cross-process Chrome port reservations held for the whole fleet run, keyed by lane number.
     *
     * WHY ON THE INSTANCE AND NOT LOCAL TO runFleet(): a reservation must stay held from the moment the
     * lane picks its port until every lane Chrome is gone, and it must be released on EVERY exit path of
     * the fleet - the early abort when no lane could be set up, the normal end of the drain, and a throw
     * from anywhere inside it. Only perform()'s finally sees all three, and it already owns the Chrome
     * cleanup that must happen first. Keeping the handles here is what lets that one place release them.
     *
     * Each entry is the array returned by PortProbingTrait::reserveFreePort(); its 'handle' must stay
     * OPEN, because closing it is exactly what drops the flock.
     *
     * @var array<int,array{port:int,handle:resource,lockPath:string}>
     */
    private array $portReservations = [];

    /**
     * Entry point: runs the coordinator (runCoordinator()) and presents a constraint as NOT RUN.
     *
     * WHY A WRAPPER: a constraint can surface before the run row exists (no scope, unknown --browser, a
     * browser without parallel lanes) or after it (an empty scope, then wrapped with the run UID). Catching
     * it once around the whole coordinator is the only place that sees all of them; RunConstraintPresenter
     * decides whether it becomes a message result (web console) or stays an exception (command line, so the
     * exit code is non-zero). Run-row semantics are untouched: an empty scope has already been finalized as
     * failed by runCoordinator() when it arrives here.
     *
     * {@inheritDoc}
     * @see AbstractAction::perform()
     */
    protected function perform(TaskInterface $task, DataTransactionInterface $transaction): ResultInterface
    {
        try {
            return $this->runCoordinator($task);
        } catch (\Throwable $e) {
            // Not a suppression: anything that is not a constraint, and every constraint on the command
            // line, is re-thrown unchanged by the presenter.
            $runUid = $this->lifecycle !== null ? $this->lifecycle->getRunUid() : null;
            return ResultFactory::createMessageResult($task, RunConstraintPresenter::presentForCurrentChannel($e, $runUid));
        }
    }

    /**
     * Drives the run lifecycle once, fanning the matched features out to N workers.
     *
     * The Phase 3 lifecycle is preserved verbatim - create run -> compute expected scope over
     * ALL features -> finalize exactly once. The only Phase 4 change is additive: instead of one
     * worker, we split the matched features into buckets and run a fleet concurrently. The
     * coordinator stays the sole writer of the run row; every worker attaches to the same UID.
     *
     * WHY THE LIFECYCLE IS CLEARED FIRST: perform() reads it to name the run UID in a NOT RUN message, and the
     * action object may handle more than one task; a constraint raised before this task's row exists must not
     * be reported with the previous task's UID.
     *
     * @throws RunConstraintException if the request cannot be run as asked (presented by perform())
     */
    private function runCoordinator(TaskInterface $task): ResultInterface
    {
        // Cleared so a NOT RUN message of this task never names the run UID of a previous task on this object.
        $this->lifecycle = null;
        // Anchor the self-imposed deadline to the process START, not to $runStart. WHY HERE AND NOT
        // LATER: the run row is only created after the input checks, browser manager setup and scope
        // resolution, so a deadline measured from $runStart would over-count the time this coordinator
        // actually has and let the launcher's hard kill land inside the close-out. This is the earliest
        // point our code runs.
        $this->performStart = microtime(true);

        // --- Read inputs. None carries a default here; the path/scope inputs are resolved right below from
        // their authoritative sources, so the common case is a bare `RunParallel --tags=...`. The shared
        // reader TRIMS: a whitespace-only --tags=" " used to pass the scope guard below as "given" and was then
        // dropped from the worker command as "empty", so the run went ahead unscoped. ---
        $tags           = RunOptions::read($task, RunOptions::TAGS);
        $behatConfigArg = RunOptions::read($task, RunOptions::BEHAT_CONFIG);
        $chromePathArg  = RunOptions::read($task, RunOptions::CHROME_PATH);
        $featureArg     = RunOptions::read($task, RunOptions::FEATURE);
        $suiteArg       = RunOptions::read($task, RunOptions::SUITE);
        $browserName    = RunOptions::read($task, RunOptions::BROWSER);

        // Resolve the launcher-granted lifetime once, up front, so BOTH consumers see the same value:
        // the self-imposed deadline below and the identity-based orphan sweep further down. Refuses a
        // present-but-invalid value loudly; resolves to NULL when unknown (see resolveMaxRuntime).
        $this->maxRuntimeSeconds = $this->resolveMaxRuntime();
        // Log the lifetime we were handed at startup, unconditionally - so the granted number (or its
        // absence) is readable from the log even on a run that matches no feature and never builds a
        // banner.
        $this->getWorkbench()->getLogger()->info(
            'BDT parallel: coordinator lifetime ' . ($this->maxRuntimeSeconds === null
                ? 'UNKNOWN - no self-imposed deadline, relying on the external launcher timeout'
                : $this->maxRuntimeSeconds . ' s granted (close-out reserve ' . self::CLOSEOUT_BUDGET_SECONDS . ' s)')
        );

        // At least one scope selector must be present. tags no longer has a baked-in default, so a bare
        // invocation with no --tags, --feature or --suite would run the ENTIRE test base with no filter -
        // the "looks green but ran the wrong thing" footgun this framework exists to prevent. The guard and
        // its wording are shared with RunTest.
        RunScope::assertScopeGiven($tags, $featureArg, $suiteArg);
        // Validate the caller-supplied selectors before they are used, persisted or rendered anywhere.
        // HTML-encoded values first: they would otherwise end as a silent "nothing to run".
        RunScope::assertNotHtmlEncoded($tags, $suiteArg, $featureArg);
        BehatCommandBuilder::assertSelectorsSafe($tags, $featureArg, $suiteArg);
        $cwd = $this->getWorkbench()->getInstallationPath();

        // --- Resolve the base config and the scope FIRST, before any browser, port, run row or Chrome work.
        // Each validates and fails loudly, so defaulting never degrades into a silently-wrong path
        // (never-guess is preserved). A missing root behat.yml stops the run here with the instruction to
        // run `Behat init` - the caller's step, which this action deliberately does not repeat. Refusing a
        // feature that lies outside the selected suite happens here too, so it never leaves a run row. ---
        $this->scope = new RunScope($this->getWorkbench());
        $behatConfig = $this->scope->resolveBehatConfig($behatConfigArg, $cwd);
        $chromePath  = (string) $chromePathArg;
        $scanRoots   = $this->scope->resolveScanRoots($behatConfig, $featureArg, $suiteArg);

        // A command the Test Runs console would refuse to re-run must not start a run (the rerun button would
        // answer "Command not allowed!" with no hint why), so it is refused here with the other input
        // checks - before any browser, port or run row exists. Judged on the exact command recorded below.
        $recordedFeature = $featureArg === null || $featureArg === '' ? null : $scanRoots[0];
        $this->scope->assertRerunnable('axenox.BDT:RunParallel', $tags, $recordedFeature, $suiteArg, [RunOptions::BROWSER => $browserName ?? '']);

        // --- Create the coordinator browser manager BEFORE anything expensive or persistent happens.
        // It is never started: it only tells the coordinator which kind of browser the lanes will get, and
        // it is the one place the browser name is resolved for the run (--browser, else BROWSER.DEFAULT);
        // every lane config hands exactly that name to its Behat child. A browser without parallel lanes is
        // refused there, before the run row exists (see createCoordinatorManager()). ---
        $coordinator = $this->createCoordinatorManager($chromePathArg, $browserName);
        $this->coordinatorManager = $coordinator;
        $this->browserExecutable = $coordinator->getExecutable();
        self::validateCoordinatorExecutable($this->browserExecutable, $cwd);

        // --- Step 1: open the run record (sole creator, so the workers can attach to its UID) ---
        // behat_command records WHAT this run executed. We store the coordinator's own resolved invocation
        // (action + scope selectors), NOT the tag string: passing $tags mislabels the column, and a parallel
        // run has no single behat command anyway - it fans out to N lane commands. The reconstructed action
        // command is the one reproducible truth for the whole run. --browser is recorded only when given, so
        // a run on the default keeps its former command.
        $behatCommand = $this->scope->describeInvocation(
            'axenox.BDT:RunParallel',
            $tags,
            $recordedFeature,
            $suiteArg,
            [RunOptions::BROWSER => $browserName ?? '']
        );
        // The run log is opened by the lifecycle right after the row exists, so that even a coordinator
        // error BEFORE the fleet launches (e.g. a feature-file parse error) is captured under "Run summary"
        // and still reaches the DB via the close-out. Lane sections are added later, as lanes launch.
        $this->lifecycle = new RunLifecycle($this->getWorkbench(), 'BDT parallel run');
        $runUid = $this->lifecycle->open($behatCommand);
        $this->runStart = $this->lifecycle->getStartedAt();
        $this->runLog = $this->lifecycle->getRunLog();

        // Hoisted so the single close-out below can log AND finalize on BOTH the normal path and a
        // coordinator-level failure. $failures stays empty unless runFleet() assigns it; a coordinator
        // error is recorded and re-thrown only AFTER the run row is logged and finalized, so a failure
        // that aborts the fleet still pulls whatever lane output exists into the DB.
        $failures = [];
        $coordinatorError = null;
        // Set when the resolved scope matched no feature at all. This path deliberately does NOT return
        // early any more: it used to call finalize() directly and return, which closed the run row with
        // an EMPTY log column - byte for byte the same fingerprint a coordinator that died without a
        // trace leaves behind. Routing it through the single close-out below means every run, including
        // an empty one, states in its own log why it did nothing.
        $nothingToRun = false;
        try {
            // Reclaim Chrome processes and profile dirs of runs that are provably no longer active. This is
            // identity-based (the profile dir name carries its owning run UID), so it reclaims a fleet that
            // crashed minutes ago - unlike the age-based sweep below, which cannot touch anything recent
            // without risking a live run's browser. Both are needed: identity for lane profiles, age for
            // everything we cannot attribute (interactive profiles, half-deleted leftovers).
            //
            // WHY INSIDE THE TRY: the run row already exists here. A throw from a sweep outside the try
            // would leave the row open and escape without the run UID; inside, it becomes a coordinator
            // error that is logged, finalized and reported with the UID like every other failure.
            $activeRunUids = $this->findActiveRunUids($runUid);
            if ($activeRunUids !== null) {
                foreach ($this->reapProfilesOfInactiveRuns($this->chromeProfilesRoot($cwd), $activeRunUids) as $line) {
                    $this->getWorkbench()->getLogger()->info('BDT orphan run sweep: ' . $line);
                    $this->runLog->addLine($line, 1, 'Run summary');
                }
            }
            foreach ($this->reapStaleChromeProfiles($this->chromeProfilesRoot($cwd), 6 * 3600) as $line) {
                $this->getWorkbench()->getLogger()->info('BDT stale profile sweep: ' . $line);
                $this->runLog->addLine($line, 1, 'Run summary');
            }

            // --- Step 2: compute the full expected scope up front over ALL matched features ---
            // Done here, not in the workers, because attach-mode workers skip this, and because
            // the expected totals must reflect ALL matched features even if a worker dies partway
            // through (otherwise silent-stop detection is impossible). The shared calculation applies the
            // tag filter exactly as Behat does (--tags, else the suite's own filters.tags) and throws on a
            // feature file that fails to parse, instead of letting a worker crash opaquely with exit 255.
            $expected = $this->scope->calculateExpectedScope($behatConfig, $featureArg, $suiteArg, $tags);

            // --- Step 3: persist the expected counts onto the run row (once, for the whole run) ---
            $this->lifecycle->setExpectedCounts($expected->featureCount, $expected->scenarioCount);

            // --- Step 4: decide the fleet size. NO user pool exists - users are provisioned per
            // role at run-time by UI5Browser::setupUser(), so the only ceiling is "do not start
            // more workers than there are features to test". ---
            $matchedFiles = $expected->matchedFiles;
            // An empty scope must not fall through to a lane with no feature to run: a worker command
            // (BehatCommandBuilder::build()) with no positional path makes Behat run the ENTIRE suite,
            // contradicting an expected count of 0 and producing a wildly wrong run. Finalize cleanly (the
            // failure is recorded) and fail the action below.
            if (RunScope::isEmptyScope($expected)) {
                $nothingToRun = true;
                $this->runLog->addLine(
                    RunScope::EMPTY_SCOPE_MESSAGE,
                    1,
                    'Run summary'
                );
            } else {
                // Lane count is still capped by the number of matched features - starting more lanes than
                // there is work for would only allocate ports and profile dirs that never run anything.
                // Beyond that cap the features are NOT pre-assigned: they form one queue that the lanes
                // pull from as they become free (see runFleet).
                $maxWorkers   = $this->resolveMaxWorkers();
                $workerCount  = max(1, min($maxWorkers, count($matchedFiles)));

                // Resolve once before the banner: the YAML override is the same band the fleet uses.
                $portBand = $this->resolvePortBand(
                    $behatConfig,
                    self::OVERRIDE_KEY_SCHEDULED,
                    $coordinator->getPortBandScheduled(),
                    BrowserManagerFactory::describeSetting($coordinator->getBrowserName(), 'port_band_scheduled')
                );
                // --- Step 4b: announce the resolved run configuration BEFORE any worker starts, so the
                // user knows what to expect (how many workers will run, whether Chrome will be visible,
                // and whether a debugger is in play). Purely informational - it changes no behaviour. ---
                $banner = $this->buildStartupBanner($workerCount, $maxWorkers, count($matchedFiles), $portBand);
                $this->startupBanner = $banner;
                $this->getWorkbench()->getLogger()->info($banner);
                // Mirror the resolved configuration into the run-log so the DB record opens with the same
                // expectation the console showed (worker count, headless state, debugger state).
                $this->runLog->addLine('Configuration:', 1, 'Run summary');
                $this->runLog->addCodeBlock($banner, '', 'Run summary');

                // --- Step 5: run the fleet. Wrapped so a worker failure still reaches finalize. ---
                // Kept INSIDE this else branch: on the nothingToRun path $workerCount and $banner are
                // never assigned, so calling runFleet() there would pass undefined values into a typed
                // signature and TypeError before the clean "nothing to run" close-out could report.
                // Self-imposed deadline (absolute microtime): the granted lifetime, measured from the
                // process start, minus the close-out reserve. NULL when the lifetime is unknown - then the
                // fleet imposes no deadline of its own and relies solely on the external launcher timeout.
                $dispatchDeadline = $this->maxRuntimeSeconds === null
                    ? null
                    : $this->performStart + $this->maxRuntimeSeconds - self::CLOSEOUT_BUDGET_SECONDS;
                $failures = $this->runFleet($cwd, $behatConfig, $runUid, $chromePath, $portBand, $tags, $suiteArg, $matchedFiles, $workerCount, $banner, $dispatchDeadline);
            }

        } catch (\Throwable $e) {
            // Record the coordinator failure but do NOT finalize/throw yet: the single close-out below
            // must run first so the run row is logged AND finalized on this path too. Re-thrown after.
            $coordinatorError = $e;
        } finally {
            // WHY THE GUARD: this is the last line of defence against leaked Chrome trees. It must be
            // impossible for it to be skipped - including by an exception from the logger it uses, which
            // writes to a database that may be exactly what is broken. Housekeeping never propagates.
            try {
                $this->cleanupLaneChromes($cwd, $runUid);
            } catch (\Throwable $e) {
                $this->getWorkbench()->getLogger()->logException($e);
            }
            // Release the lane port reservations LAST - deliberately AFTER the lane Chromes are reaped.
            // Releasing them first would let another run claim a port whose Chrome we are still killing;
            // that run would then meet our dying browser on its port, refuse to kill a foreign process
            // and fail - trading our clean shutdown for someone else's lost lane. This is the ONLY place
            // reservations are released for a completed fleet, which is why it sits in the finally: an
            // early abort inside runFleet() and a coordinator throw both pass through here.
            try {
                $this->releaseLanePortReservations();
            } catch (\Throwable $e) {
                $this->getWorkbench()->getLogger()->logException($e);
            }
        }

        // --- Single close-out: stage the run-log digest, then finalize exactly once. ---
        // Runs on BOTH the normal path and the coordinator-error path, so a run that failed at
        // coordinator level still pulls whatever worker logs exist on disk into the DB. The digest is
        // staged onto the run sheet and persisted by finalize()'s single dataUpdate - no extra
        // optimistic-lock round-trip.
        //
        // Every step is traced into the coordinator log, which is deliberately still open here: this
        // is the phase in which a run once died leaving finished_on NULL, an empty run log and no
        // diagnostic trace whatsoever. A silent close-out is not debuggable, so each stage announces
        // itself before it runs - if the process is killed mid-phase, the last line written names the
        // phase that was in progress.
        try {
            $this->writeRunLog($this->diagLog, 'DIAG close-out: staging run log');
            $this->lifecycle->stageRunLog($coordinatorError);

            // The run-level failure goes into the SAME finalize update. The status derivation reads child
            // rows only, so a coordinator error, a failed worker or an empty scope would otherwise leave a
            // run that reads as passed.
            $failureParts = [];
            if ($coordinatorError !== null) {
                $failureParts[] = 'Coordinator error: ' . $coordinatorError->getMessage();
            }
            if ($failures !== []) {
                $failureParts[] = sprintf('%d worker error(s):', count($failures)) . "\n"
                    . implode("\n", $this->describeWorkerFailures($failures));
            }
            if ($nothingToRun) {
                $failureParts[] = RunScope::EMPTY_SCOPE_MESSAGE;
            }
            $this->lifecycle->stageFailure(implode("\n", $failureParts));
            $this->writeRunLog($this->diagLog, 'DIAG close-out: finalizing run row');
            $this->lifecycle->finalize();

            $this->writeRunLog($this->diagLog, 'DIAG close-out: run row finalized');
        } catch (\Throwable $e) {
            // Caught so the reason lands in the diagnostic file before the handle closes - otherwise a
            // failure of the very write that persists the run log destroys the evidence of its own
            // failure - and so the failure can be re-thrown WITH the run UID: the row exists, so the
            // reader needs its UID to find what the run recorded before the close-out failed.
            $this->writeRunLog($this->diagLog, 'DIAG close-out: FAILED - ' . get_class($e) . ': ' . $e->getMessage());
            $this->closeCoordinatorLog();
            throw new RuntimeException(
                $this->lifecycle->appendRunUid(
                    'Parallel run close-out failed: ' . $e->getMessage()
                    . ($coordinatorError !== null ? ' (after coordinator error: ' . $coordinatorError->getMessage() . ')' : '')
                ),
                null,
                $e
            );
        }
        $this->closeCoordinatorLog();

        // A coordinator-level failure is re-thrown now that the run row is closed AND logged.
        if ($coordinatorError !== null) {
            throw new RuntimeException(
                $this->lifecycle->appendRunUid('Parallel run coordinator failed: ' . $coordinatorError->getMessage()),
                null,
                $coordinatorError
            );
        }

        // Thrown only now, after the run row has been logged AND finalized with the same text in error_message.
        // WHY A THROW AND NOT A MESSAGE: a run that executed nothing is a failure. A success result made the CLI
        // report green while the DB said failed, and a scheduler would have turned green too. There is no log
        // directory to point at: runFleet never ran, so none was created. It is a constraint wrapped with the
        // run UID, so perform() shows it as a NOT RUN message in the web console and re-throws it on the CLI.
        if ($nothingToRun) {
            throw $this->lifecycle->withRunUid(new RunConstraintException(RunScope::EMPTY_SCOPE_MESSAGE));
        }

        // Worker output lives in one directory per run:
        // data/axenox/BDT/Logs/<run_uid>/, holding coordinator.log plus one
        // lane<N>_<seq>_<feature>.log per feature run. Grouping by run keeps a run's logs a single unit
        // and stops hundreds of per-feature files from burying each other in one flat directory.
        //
        // A failure here means the WORKER ITSELF failed (crash, signal/timeout termination, a launch
        // failure, or a feature that never got a lane) - NOT that some of its tests failed. Behat's
        // exit 1 is treated as a normal completion because per-scenario pass/fail is recorded
        // authoritatively in the attach-mode child rows. When a worker fails fatally, the whole run
        // must fail so a scheduled task/queue marks it red. We therefore THROW when $failures is
        // non-empty - AFTER finalize above, so the run row is always closed. The exception message
        // names each failing feature and points at its own log. If no worker failed fatally, we return
        // a terse success message referencing the run's log directory (individual test failures are
        // still visible in the child rows).
        //
        // The directory is resolved by runFleet; if the run failed before that, fall back to the base
        // Logs path so the message still points somewhere real instead of at an empty string.
        $logDirRel = $this->lifecycle->getLogDirRelative() !== '' ? $this->lifecycle->getLogDirRelative() : BdtPaths::relative(BdtPaths::FOLDER_LOGS);
        if (! empty($failures)) {
            throw new RuntimeException(
                $this->lifecycle->appendRunUid(
                    $this->startupBanner . "\n"
                    . sprintf('Parallel run finished with %d worker error(s):', count($failures))
                    . "\n" . implode("\n", $this->describeWorkerFailures($failures))
                    . "\nRun logs: " . $logDirRel
                )
            );
        }

        return ResultFactory::createMessageResult($task, $this->lifecycle->appendRunUid(
            $this->startupBanner . "\n" . 'Parallel run finished, no worker errors. Run logs: ' . $logDirRel
        ));
    }

    /**
     * Describes each worker failure as one line, naming lane, feature, log file and reason.
     *
     * WHY ONE METHOD: the same lines go into the exception message the scheduler shows AND into the run
     * row's error_message that agents read from the DB. Built twice, the two would drift and the stored
     * failure would say something different from what the scheduler reported.
     *
     * @param array<int,array> $failures Failure list built by recordFailure()
     * @return string[]
     */
    private function describeWorkerFailures(array $failures): array
    {
        $lines = [];
        foreach ($failures as $failure) {
            // A feature that never started has no log file of its own - say so instead of naming a
            // file that does not exist and sending the reader on a hunt for it.
            $where = $failure['log'] !== null
                ? ' (' . $failure['log'] . ')'
                : ' (no log - never started)';
            $lines[] = 'Lane ' . $failure['lane'] . ' feature ' . $failure['feature'] . $where . ': ' . $failure['error'];
        }
        return $lines;
    }

    /**
     * Creates the coordinator browser manager and refuses a browser that cannot serve parallel lanes.
     *
     * WHY BEFORE THE RUN ROW: a remote browser cannot serve parallel lanes (all lanes would share one
     * browser, close each other's tabs and log each other out), and that must stop the run before a run
     * record exists that would have to be closed as failed. Capability, not class name, decides: only a
     * manager that owns its browser process supports lanes.
     *
     * WHY A CONSTRAINT AND NOT AN ERROR: nothing is broken - this browser simply cannot run what was asked.
     * The message names the alternatives (RunTest, or the configured browsers that do support lanes), and
     * the web console shows it as a NOT RUN message instead of a stack trace.
     *
     * @param string|null $chromePathArg --chrome_path value, overrides the executable of the selected browser
     * @param string|null $browserName   --browser value, NULL for BROWSER.DEFAULT
     * @return BrowserManagerInterface&SupportsParallelLanesInterface
     * @throws RunConstraintException if the selected browser does not support parallel lanes, or --browser is unusable
     */
    private function createCoordinatorManager(?string $chromePathArg, ?string $browserName): BrowserManagerInterface&SupportsParallelLanesInterface
    {
        $cliOverrides = $chromePathArg === null || $chromePathArg === ''
            ? []
            : ['executable' => $chromePathArg];
        $coordinator = BrowserManagerFactory::create($this->getWorkbench(), new UxonObject($cliOverrides), null, $browserName);
        if ($coordinator instanceof SupportsParallelLanesInterface) {
            return $coordinator;
        }

        $name = $coordinator->getBrowserName();
        if ($name === null) {
            // Legacy configuration: there are no named browsers to switch to.
            throw new RunConstraintException(
                'The configured browser (' . get_class($coordinator) . ') does not support parallel runs. Use RunTest for this browser.'
            );
        }
        $parallelNames = BrowserManagerFactory::listParallelBrowserNames($this->getWorkbench());
        throw new RunConstraintException(
            'The selected browser "' . $name . '" (' . get_class($coordinator) . ') does not support parallel runs. '
            . ($parallelNames === []
                ? 'Use RunTest for this browser; none of the configured browsers supports parallel runs.'
                : 'Use RunTest for this browser, or select one that does with --browser: ' . implode(', ', $parallelNames) . '.')
        );
    }

    /**
     * No positional CLI arguments - all inputs are passed as named options (see getCliOptions()).
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Actions\iCanBeCalledFromCLI::getCliArguments()
     */
    public function getCliArguments(): array
    {
        return [];
    }

    /**
     * Declares the named CLI options so the ConsoleFacade accepts them.
     *
     * Without this declaration Symfony Console rejects unknown options (e.g. "--tags option
     * does not exist"). The names come from RunOptions, shared with RunTest and the recorded rerun command.
     * All options are optional at the CLI layer: at least one scope selector is enforced in perform(), and the
     * path options are resolved and validated loudly there - we never guess paths.
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Actions\iCanBeCalledFromCLI::getCliOptions()
     */
    public function getCliOptions(): array
    {
        return [
            (new ServiceParameter($this))
                ->setName(RunOptions::TAGS)
                ->setDescription('Behat tag filter, e.g. "@Status::Ready". Optional - but at least one of --tags, --feature or --suite is required.')
                ->setDefaultValue(null),
            (new ServiceParameter($this))
                ->setName(RunOptions::BEHAT_CONFIG)
                ->setDescription('Base behat.yml the lanes import. Optional - defaults to PARALLEL.BEHAT_CONFIG, then the installation-root behat.yml. That file is written by `Behat init`, which must have been run before this action.')
                ->setDefaultValue(null),
            (new ServiceParameter($this))
                ->setName(RunOptions::BROWSER)
                ->setDescription(RunOptions::BROWSER_DESCRIPTION)
                ->setDefaultValue(null),
            (new ServiceParameter($this))
                ->setName(RunOptions::CHROME_PATH)
                ->setDescription('Path to chrome.exe (NOT GoogleChromePortable.exe). Optional - overrides "executable" of the selected browser\'s config for this run.')
                ->setDefaultValue(null),
            (new ServiceParameter($this))
                ->setName(RunOptions::FEATURE)
                ->setDescription('Restrict the run to a single feature file or directory. Optional - defaults to all suites in behat.yml. May be combined with --suite; the feature must then lie inside that suite.')
                ->setDefaultValue(null),
            (new ServiceParameter($this))
                ->setName(RunOptions::SUITE)
                ->setDescription('Restrict the run to a named Behat suite. Optional. May be combined with --feature.')
                ->setDefaultValue(null),
        ];
    }

    /**
     * Writes the single lane config next to the base behat.yml and returns its path.
     *
     * Why imports the base instead of duplicating it: the lane sits in the same directory as
     * the base config, so "imports: [behat.yml]" resolves relatively and %paths.base% stays
     * the same as a normal run. The lane only ADDS the per-worker overrides (the browser node: port +
     * isolated user_data_dir, and the executable only when --chrome_path was given) plus the run_uid
     * binding for attach-mode.
     *
     * WHY THE SHARED BUILDER: interactive and lane configs must use the same browser settings and
     * serializer; hand-written lane YAML previously required every setting to be maintained twice.
     *
     * NOTE: the run_uid placement below must match your CURRENT DatabaseFormatterExtension
     * config schema (top-level scalars next to the browser node).
     */
    private function writeLaneConfig(
        string $workingDir,
        int $lane,
        string $runUid,
        int $port,
        string $chromePath,
        string $importConfigName = BdtPaths::BEHAT_CONFIG_FILE_NAME
    ): string {
        // Per-lane unique identity passed DOWN to the worker. Two workers may run scenarios that
        // resolve to the SAME role; setupUser() writes a shared USER_AUTHENTICATOR row, so without
        // a per-lane suffix concurrent workers sharing a role collide on optimistic locking. We
        // only GENERATE and PASS this lane_id - setupUser namespaces the provisioned user with it.
        $laneId = LaneNaming::laneId($runUid, $lane);
        // Per-run, per-lane profile dir. RATIONALE: the name is prefixed with the run UID so no two
        // runs ever share a profile directory. A fixed "laneN" was reused across runs, and because the
        // scheduled fleet runs as NT AUTHORITY\SYSTEM while interactive/web runs run as a different
        // account (e.g. SDREXF2\wampuser), a later run would open a laneN profile that an earlier run of
        // a DIFFERENT Windows account had created. Chrome then could not decrypt that profile's
        // DPAPI-protected state (encrypted under the other account's key) and could not acquire the
        // per-profile ProcessSingleton lock (Windows sharing violation, error 32), so it aborted on
        // launch and every login failed. A run-scoped directory guarantees each launch gets a clean
        // profile created and owned by the account actually running the fleet.
        //
        // IMPORTANT: the config value must stay RELATIVE - the local manager prepends getcwd().
        // An absolute path would be double-prepended and make Chrome fall back to the real default
        // profile. It is DERIVED from the absolute path rather than rebuilt by hand: two independent
        // constructions of the same path are exactly how the reapers drifted away from the profile
        // dir they were supposed to clean up.
        $userDataDirAbsolute = $this->laneProfileDir($workingDir, $runUid, $lane);
        $userDataDirRelative = ltrim(substr($userDataDirAbsolute, strlen($workingDir)), DIRECTORY_SEPARATOR);
        $this->ensureLaneProfileDir($workingDir, $runUid, $lane);

        // Lane file uses a per-lane name and is overwritten each run - durable truth lives in
        // the DB, so we deliberately do not accumulate lane files.
        $laneConfigPath = $workingDir . DIRECTORY_SEPARATOR . 'behat_scheduled_lane' . $lane . '.yml';

        $extensions = GeneratedBehatConfig::buildExtensions(
            $this->coordinatorManager,
            $port,
            $userDataDirRelative,
            $chromePath,
            '',
            '',
            $runUid,
            $laneId
        );
        return GeneratedBehatConfig::write(
            $laneConfigPath,
            $importConfigName,
            'AUTO-GENERATED lane config - overwritten every run. Do not edit by hand.',
            $extensions
        );
    }

    /**
     * Resolves the maximum worker count from app config.
     *
     * Why config-driven: the sensible parallelism level depends on the host (CPU/RAM, number of
     * Chrome instances it can host). Keeping it in app config lets ops tune it without code
     * changes. There is deliberately NO user-pool ceiling - users are provisioned per role at
     * run-time, so the real cap is simply this value vs. the number of features.
     */
    private function resolveMaxWorkers(): int
    {
        $cfg = $this->getWorkbench()->getApp(BDTApp::APP_ALIAS)->getConfig();
        $max = (int) $cfg->getOption(self::CFG_MAX_WORKERS);
        if ($max < 1) {
            throw new RuntimeException(self::CFG_MAX_WORKERS . ' must be >= 1, got ' . $max);
        }
        return $max;
    }

    /**
     * Builds the human-readable startup banner that sets the user's expectation before any worker
     * starts: how many workers will actually run (and why, vs. the configured maximum), whether
     * Chrome will be visible or headless, and whether the coordinator itself is running under a
     * debugger.
     *
     * The banner is purely informational - it changes no behaviour. Its whole job is to make an
     * unattended-looking run self-explanatory: a user who launched N=4 but sees "1 worker" instantly
     * knows there was only one matched feature, and a user debugging locally is reminded that fleet
     * workers ALWAYS run with the debugger off and (by default) headless, so they should use the
     * non-parallel single-worker path to actually step through a browser. The resolved band is shared
     * with the fleet so a project override is not misreported.
     *
     * @param int $workerCount    The fleet size that will actually run
     * @param int $maxWorkers      The configured PARALLEL.MAX_WORKERS ceiling
     * @param int $matchedFeatures The number of feature files the tag filter matched
     * @param int[] $portBand       The resolved scheduled port range
     */
    private function buildStartupBanner(int $workerCount, int $maxWorkers, int $matchedFeatures, array $portBand): string
    {
        $debuggerActive = XdebugState::isDebuggerActive();

        // Explain WHY the fleet is this size, since worker count is min(maxWorkers, matchedFeatures).
        if ($workerCount < $maxWorkers) {
            $reason = 'capped by ' . $matchedFeatures . ' matched feature(s)';
        } else {
            $reason = 'limited by ' . self::CFG_MAX_WORKERS . '=' . $maxWorkers;
        }

        $lines = [
            '===== BDT parallel run configuration =====',
            'Lanes:    ' . $workerCount . ' (' . $reason . ')',
            'Features: ' . $matchedFeatures . ' queued, dispatched one per worker process as lanes free up',
            'Chrome:   ' . $this->coordinatorManager->describeForParallelLanes() . ', lanes on ports ' . $portBand[0] . '-' . $portBand[1],
            'Lifetime: ' . $this->describeLifetimeForBanner(),
        ];
        if ($debuggerActive) {
            $lines[] = 'Debugger: ATTACHED to the coordinator - NOTE: fleet workers force the debugger OFF, '
                . 'so breakpoints do NOT hit inside tests. Use the non-parallel single-worker path to step through a browser.';
            $debugHint = $this->coordinatorManager->getDebugHint();
            if ($debugHint !== null) {
                $lines[] = $debugHint;
            }
        } else {
            $lines[] = 'Debugger: not attached';
        }
        $lines[] = '==========================================';

        return implode("\n", $lines);
    }

    /**
     * Renders the coordinator lifetime for the startup banner, making the granted number and the
     * point at which dispatch stops readable straight from the run record.
     *
     * WHY IT BELONGS IN THE BANNER: the lifetime is enforced externally by the launcher, so the run
     * itself carries no other visible trace of the number it was granted. The banner is mirrored into
     * the run log, so surfacing the lifetime here lets a reader SEE why dispatch stopped when it did,
     * instead of discovering the ceiling later as an unexplained hard kill.
     */
    private function describeLifetimeForBanner(): string
    {
        if ($this->maxRuntimeSeconds === null) {
            return 'unknown - no self-imposed deadline; relying on the external launcher timeout';
        }
        $stopAt = $this->maxRuntimeSeconds - self::CLOSEOUT_BUDGET_SECONDS;
        return $this->maxRuntimeSeconds . ' s granted (close-out reserved ' . self::CLOSEOUT_BUDGET_SECONDS
            . ' s; stop dispatching and kill lanes at +' . $stopAt . ' s from process start)';
    }

    /**
     * Makes sure a lane's Chrome profile dir exists immediately before a worker is launched into it.
     *
     * WHY IT IS NEEDED PER FEATURE AND NOT ONLY PER LANE: writeLaneConfig() creates the dir once when
     * the slot is set up (through this method), but the lane reap DELETES it after every feature run -
     * deliberately, so the next feature in that slot cannot inherit a locked ProcessSingleton file or a
     * half-written profile from the previous one. Without recreating it here, every feature after the
     * first in a lane would launch Chrome against a missing directory.
     *
     * @param string $workingDir Installation root (same base writeLaneConfig() built the profile under)
     * @param string $runUid     UID of the run owning the lane
     * @param int    $lane       Lane number
     * @throws RuntimeException if the directory cannot be created
     */
    private function ensureLaneProfileDir(string $workingDir, string $runUid, int $lane): void
    {
        // BdtPaths::ensure() is the one "create, tolerate a concurrent creator, fail loudly" implementation.
        BdtPaths::ensure($workingDir, ...$this->laneProfileSegments($runUid, $lane));
    }

    /**
     * Records one worker-level failure in the structured shape perform() reports from.
     *
     * WHY STRUCTURED RATHER THAN A lane => message MAP: a lane now runs many features, so a map keyed
     * by lane would let a later failure in the same lane overwrite an earlier one - losing failures is
     * precisely what the queue was built to stop. A flat list keeps every failure, and carrying the
     * feature and its own log file with each entry means the final message can point the reader
     * straight at the evidence.
     *
     * @param array<int,array> $failures  Failure list, appended to in place.
     * @param int              $lane      Lane the feature was assigned to.
     * @param string           $feature   Feature file that failed.
     * @param string|null      $logName   Basename of that feature run's log, or NULL if it never started.
     * @param string           $error     Human-readable worker-level failure reason.
     */
    private function recordFailure(array &$failures, int $lane, string $feature, ?string $logName, string $error): void
    {
        $failures[] = [
            'lane'    => $lane,
            'feature' => $feature,
            'log'     => $logName,
            'error'   => $error,
        ];
    }

    /**
     * Resolves the per-worker IDLE (inactivity) timeout from app config, falling back to the constant.
     *
     * The idle timer RESETS on every chunk of worker output, so a lane that keeps printing progress -
     * even for a very long time - is never killed by it; only a lane that has emitted NO output for
     * this many seconds (a genuine hang) times out. Symfony enforces it via the same checkTimeout()
     * call as the total timeout, so an idle-timed-out worker is a recorded failure, not a stall.
     *
     * A value of 0 (or negative) in PARALLEL.WORKER_IDLE_TIMEOUT_SECONDS DISABLES the idle timeout
     * (returns null). Disabling BOTH timeouts lets a truly hung worker block its lane forever, so at
     * least one should stay enabled.
     *
     * @return float|null Seconds, or null when the idle timeout is disabled.
     */
    private function resolveWorkerIdleTimeout(): ?float
    {
        $cfg = $this->getWorkbench()->getApp(BDTApp::APP_ALIAS)->getConfig();
        if (! $cfg->hasOption(self::CFG_WORKER_IDLE_TIMEOUT)) {
            return (float) self::WORKER_IDLE_TIMEOUT_SECONDS;
        }
        $seconds = (float) $cfg->getOption(self::CFG_WORKER_IDLE_TIMEOUT);
        return $seconds > 0 ? $seconds : null;
    }

    /**
     * Resolves the launcher-granted coordinator lifetime (seconds), the ONE authoritative number that
     * bounds this whole run.
     *
     * WHY THERE IS EXACTLY ONE SOURCE: the ceiling is enforced by Core - Symfony Process in
     * CliCommandRunner, fed by the scheduler/queue command_timeout - and the launcher hands that exact
     * number to this process in the env var CliTaskQueue::ENV_TASK_TIMEOUT_SECONDS. There is exactly one
     * place this number can come from because there is exactly one place that enforces it. We do NOT read
     * a CLI option or a config key: both would be a human COPY of a number owned elsewhere and would
     * silently go stale, re-creating in a new place the very drift this design removes. Worse, a run
     * started by hand has NO external ceiling at all, so a hand-written lifetime would only make the
     * coordinator cut itself short against a deadline nobody enforces - a deadline with no enforcer is
     * not a deadline.
     *
     * WHY NULL MEANS "UNBOUNDED IN PRACTICE" AND NOT "UNLIMITED-BY-DESIGN": when the env var is absent
     * nothing bounds this process - it may run as long as it wants - so we cannot prove any lifetime and
     * return NULL. Every consumer must refuse to conclude anything from NULL: no self-imposed deadline is
     * imposed, and findActiveRunUids() skips the identity sweep entirely (nothing can be proven dead). A
     * present-but-non-positive value is refused loudly instead of being coerced, because a silently-wrong
     * ceiling is exactly the failure this resolution exists to prevent.
     *
     * @return float|null Positive number of seconds, or NULL when no launcher timeout is present.
     */
    private function resolveMaxRuntime(): ?float
    {
        $envRaw = getenv(CliTaskQueue::ENV_TASK_TIMEOUT_SECONDS);
        if ($envRaw === false || $envRaw === '') {
            return null;
        }
        return $this->assertPositiveSeconds((string) $envRaw, CliTaskQueue::ENV_TASK_TIMEOUT_SECONDS);
    }

    /**
     * Validates a raw lifetime value and casts it to seconds, refusing anything non-positive LOUDLY.
     *
     * WHY A SEPARATE CHECK: the lifetime arrives as an opaque string from the launcher env var, and a
     * garbage or non-positive value must be rejected rather than coerced - a silently-wrong ceiling is
     * exactly the failure this resolution exists to prevent. Naming the source in the error makes a
     * misconfiguration point at the place to fix it.
     *
     * @param string $raw    The value as read from its source.
     * @param string $source Human-readable origin, quoted in the error message.
     * @return float Positive number of seconds.
     */
    private function assertPositiveSeconds(string $raw, string $source): float
    {
        if (! is_numeric($raw) || (float) $raw <= 0) {
            throw new RuntimeException(
                'Invalid ' . $source . ' value "' . $raw . '": the coordinator lifetime must be a positive '
                . 'number of seconds (it is the launcher timeout this run must end before).'
            );
        }
        return (float) $raw;
    }

    /**
     * Converts a feature file path into the exact key the workers store in run_feature.filename.
     *
     * Why it must mirror DatabaseFormatter::onBeforeFeature() byte for byte: that hook normalizes the
     * Gherkin file path to forward slashes and strips the vendor folder prefix before the INSERT. If the
     * coordinator built its key any other way (raw absolute path, basename), a lane's bucket would never
     * match the rows its own worker writes - silently disabling the per-lane heartbeat and letting a
     * healthy lane be killed as "idle". The normalization itself therefore lives in
     * featureRelativePath(), shared with everything that displays a feature path.
     *
     * Lower-cased because Windows paths are case-insensitive while the array lookup here is not.
     *
     * @param string $path Feature file path as handed to the worker.
     * @return string Vendor-relative, forward-slashed, lower-cased key.
     */
    private function featureKeyFromPath(string $path): string
    {
        return mb_strtolower($this->featureRelativePath($path));
    }

    /**
     * Terminates a lane the drain loop has given up on (idle hang or total-timeout), reaps its
     * detached Chrome tree and closes its log. Centralized so the idle-timeout and the wall-clock
     * timeout paths kill a lane identically instead of duplicating the stop/reap/log sequence.
     *
     * The caller is responsible for setting $failures[$lane] and removing the lane from the active
     * set - this method only performs the teardown and the accompanying log lines.
     *
     * @param int      $lane    The lane being killed.
     * @param Process  $process The lane's worker process.
     * @param resource $laneLog The lane's open log handle.
     * @param resource|null $diagLog The coordinator diagnostic log handle.
     * @param string   $reason  Human-readable reason, reused verbatim in both logs.
     * @param string   $cwd     Run working dir (base of the lane profile dir).
     */
    private function killHungLane(int $lane, Process $process, $laneLog, $diagLog, string $reason, string $cwd, string $runUid): void
    {
        // File-based logging first: it does not depend on the database and therefore cannot fail while
        // the DB is unavailable (a full PRIMARY filegroup, a lock, a dropped connection).
        $this->writeRunLog($laneLog, 'LANE ' . $lane . ' ' . strtoupper($reason));
        $this->writeRunLog($diagLog, sprintf('DIAG drain: lane %d %s at +%.1f s', $lane, $reason, microtime(true) - $this->runStart));

        // WHY RECLAMATION COMES BEFORE LOGGING: the workbench logger writes to the database. When the
        // database cannot accept writes - as happened when the PRIMARY filegroup ran full - that call
        // THROWS, and everything after it in this method is skipped. Previously that meant the detached
        // Chrome tree was never killed and its profile dir never removed, for every lane that timed out,
        // on every run. Freeing OS resources must never be gated on our ability to record that we did.
        $process->stop(0); // SIGKILL-equivalent; release the slot immediately
        try {
            // Kill the DETACHED Chrome tree this worker left behind and drop its profile dir NOW, while
            // the coordinator is still alive - an all-timeout run may never reach the end-of-run backstop.
            // The reap never throws; building the path can (BdtPaths refuses an invalid segment), and
            // that must not abort the drain loop for the other lanes - the failure goes to the diag log.
            $this->reapLaneProfile($lane, $cwd, $runUid);
        } catch (\Throwable $e) {
            $this->writeRunLog($diagLog, 'DIAG drain: lane ' . $lane . ' profile reap failed: ' . $e->getMessage());
        }
        $this->finishLaneLog($laneLog);

        // Best-effort DB logging LAST, and never fatal: by this point the lane is already killed and its
        // resources reclaimed, so a failing logger can only cost us a log line, not a leaked browser.
        try {
            $this->getWorkbench()->getLogger()->error('BDT parallel worker lane ' . $lane . ' ' . $reason);
        } catch (\Throwable $e) {
            $this->writeRunLog($diagLog, 'DIAG drain: lane ' . $lane . ' could not write the error to the log: ' . $e->getMessage());
        }
    }

    /**
     * Runs the whole feature queue across N lane slots, keeping every lane fed until the queue is empty.
     *
     * The verified runtime is CLI, so we drive Symfony Process directly here instead of through
     * CliCommandRunner's generator: a generator can only be drained with a blocking foreach, which
     * serializes the fleet (lane N+1 is not even read until lane N's process exits). That blocking
     * sequential drain - not workerCount, not the port band, not Process::start() - was the measured
     * cap that pinned real concurrency to a 2-wide pipeline. The structure is therefore:
     *
     *   Phase A - slot setup: allocate one port and write one lane config per lane, ONCE. A slot is
     *             durable for the whole run: same port, same lane config, same profile dir, reused by
     *             every feature that lane executes.
     *   Phase B - queue drain: fill every free slot with the next feature from the queue, then poll ALL
     *             running processes in a round-robin loop, reading each one's incremental output
     *             non-blockingly. When a process exits, its slot is released and IMMEDIATELY refilled
     *             from the queue. No lane can block another, and no lane sits idle while work remains,
     *             so wall-clock approaches total-work/lanes instead of being dictated by the unluckiest
     *             static bucket.
     *
     * WHY THE QUEUE IS SAFE WITHOUT LOCKING: this coordinator is the only process that ever reads or
     * writes it. Workers are handed a single feature on the command line and know nothing about the
     * queue, so there is no claim protocol to get wrong and no contention to arbitrate.
     *
     * FAILURE ACCOUNTING: every feature leaves a trace. One that runs produces child rows; one whose
     * worker is killed or crashes is recorded here as a worker failure naming that exact feature; one
     * that never got a lane at all (all lanes retired) is recorded as never started. Nothing is
     * dropped, which is the whole point - the old static buckets discarded a killed lane's remaining
     * features silently and left only an expected-vs-actual shortfall behind.
     *
     * Exit-code classification is unchanged: a worker fails only when the WORKER ITSELF fails - a crash
     * (exit 2/255) or a signal/timeout termination (null exit code). Behat's exit 1 ("some tests
     * failed") is NOT a worker failure, because authoritative per-scenario results live in the
     * attach-mode child rows. Failures are recorded WITHOUT aborting the run, so finalize still happens
     * once; the caller then throws if any were recorded.
     *
     * @param int[]    $portBand    Resolved scheduled port range, shared with the startup banner
     * @param string|null $suite    --suite value, passed to every worker so Behat runs the feature in that suite only
     * @param string[] $queue       All matched feature files, executed in this order as lanes free up
     * @param int      $workerCount Number of lane slots to set up
     * @param string   $banner      Startup banner echoed into the coordinator log so the run's log opens
     *                              with the same expectation the user saw on the console
     * @param float|null $dispatchDeadline Absolute microtime at which the coordinator must stop
     *                              dispatching new features and kill its running lanes so its close-out
     *                              runs before the launcher's hard kill. NULL when the lifetime is
     *                              unknown - then no deadline is imposed.
     * @return array<int,array> Worker failures; non-empty means the run must fail
     * @throws \Throwable
     */
    private function runFleet(
        string $cwd,
        string $behatConfig,
        string $runUid,
        string $chromePath,
        array $portBand,
        ?string $tags,
        ?string $suite,
        array $queue,
        int $workerCount,
        string $banner = '',
        ?float $dispatchDeadline = null
    ): array {
        [$portStart, $portEnd] = $portBand;
        $timeout = BdtConfig::resolveWorkerTimeout($this->getWorkbench());
        $idleTimeout = $this->resolveWorkerIdleTimeout();
        $heldPorts = [];
        // Import the base config by its real filename so the lane import matches even on
        // case-sensitive systems instead of assuming "behat.yml".
        $importConfigName = basename($behatConfig);

        // Coordinator-level diagnostic log. The fleet diagnostics (launch/drain timings used to
        // localize the 2-worker concurrency cap) belong in OUR OWN log file, not in the workbench
        // logger: the DB-backed log only keeps a couple of info rows and is the wrong place for
        // high-frequency orchestration traces. One coordinator log per run sits next to the per-worker
        // logs so the whole fleet's timeline is greppable in a single file.
        $logDir = $this->lifecycle->ensureLogDir($cwd);
        // Record the directory on the run row itself: the run-log is what a user opens from the DB, and
        // from there the on-disk worker logs are only findable if their location is stated.
        $this->runLog?->addLine('Log directory: ' . MarkdownDataType::escapeCodeInline($this->lifecycle->getLogDirRelative()), 1, 'Run summary');
        $diagLog = $this->diagLog = $this->lifecycle->openLogFile($logDir, 'coordinator.log');
        $this->writeRunLog($diagLog, '===== Coordinator DIAG (run ' . $runUid . ') =====');
        if ($banner !== '') {
            $this->writeRunLog($diagLog, $banner);
        }

        $queue = array_values($queue);
        $totalFeatures = count($queue);
        // Feature keys of the WHOLE run, computed once. Used only to detect a normalization mismatch
        // between the coordinator's keys and what the workers actually write into run_feature.filename.
        $allFeatureKeys = array_map(fn(string $file): string => $this->featureKeyFromPath($file), $queue);
        $failures = [];

        // --- Phase A - slot setup. A port and a lane config are allocated ONCE per lane and then reused
        // by every feature that lane runs. Doing this per feature instead would re-scan the port band
        // hundreds of times and, worse, let a lane's Chrome port drift mid-run. A lane that cannot be set
        // up (exhausted band, unwritable config) is simply not opened; the run continues on the lanes
        // that could be, and the queue redistributes itself over them automatically. ---
        $laneConfigs = [];
        $lanePorts   = [];
        for ($lane = 1; $lane <= $workerCount; $lane++) {
            try {
                // RESERVE the port across processes instead of merely probing it. A bare probe only
                // deconflicts lanes inside THIS coordinator (the in-memory $heldPorts list): between
                // picking a port here and the worker's Chrome actually binding it there are seconds
                // (lane config write, worker spawn, Behat container boot, local Chrome launch). In that window any
                // independent run sharing the band - a second coordinator, or an interactive RunTest if
                // the bands were ever aligned - probes the same port, sees it free and takes it too. Both
                // then launch Chrome on it: the loser is not silent, but it costs a lane, because
                // the local manager refuses to kill the foreign browser and fails the run instead. The flock
                // taken here keeps the port ours from selection until the close-out releases it, which is
                // well past the moment Chrome binds it.
                $reservation = $this->reserveFreePort($portStart, $portEnd, $heldPorts);
                $port = $reservation['port'];
                // Recorded on the instance BEFORE anything else can throw, so no reservation can ever be
                // won and then leaked without a release. See $portReservations for why not a local.
                $this->portReservations[$lane] = $reservation;
                $heldPorts[] = $port;
                $laneConfigs[$lane] = $this->writeLaneConfig($cwd, $lane, $runUid, $port, $chromePath, $importConfigName);
                $lanePorts[$lane]   = $port;
                $this->writeRunLog($diagLog, sprintf('DIAG setup: lane %d ready on port %d (reserved)', $lane, $port));
            } catch (\Throwable $e) {
                // Not fatal on its own: fewer lanes means a slower run, not a wrong one, because the
                // queue is not pre-assigned to lanes. Only the total loss of ALL lanes is fatal (below).
                // Release this lane's reservation right here if it had already been won (i.e. the failure
                // came from writeLaneConfig, not from the band): a lane that will never run must not keep
                // a port locked away from other runs for the rest of the fleet's lifetime. The port stays
                // in $heldPorts so THIS coordinator does not immediately reuse a port whose lane setup
                // just proved problematic.
                $this->releaseLanePortReservations($lane);
                $this->writeRunLog($diagLog, 'DIAG setup: lane ' . $lane . ' unavailable: ' . $e->getMessage());
                $this->getWorkbench()->getLogger()->warning('BDT parallel: lane ' . $lane . ' could not be set up: ' . $e->getMessage());
            }
        }

        // No lane at all means nothing can run. Record every queued feature as never started rather than
        // returning an empty failure list, which would let a run that executed NOTHING report success.
        if ($laneConfigs === []) {
            $reason = 'no lane could be set up (port band exhausted or lane config unwritable)';
            foreach ($queue as $feature) {
                $this->recordFailure($failures, 0, $feature, null, 'never started - ' . $reason);
            }
            $this->runLog?->addSection('Fleet');
            $this->runLog?->addLine('Fleet: ' . $reason, 1, 'Fleet');
            $this->runLog?->addLine('Features never started: ' . $totalFeatures, 1, 'Fleet');
            $this->writeRunLog($diagLog, 'DIAG setup: ' . $reason . ' - aborting before any worker started');
            $this->closeCoordinatorLog();
            return $failures;
        }

        // Lanes currently free to accept a feature. A lane is pushed back here when its worker finishes,
        // and deliberately NOT pushed back when it is retired (repeated timeouts or a launch failure).
        $idleLanes = array_keys($laneConfigs);

        // --- Per-slot state. All keyed by lane and valid only while that lane has a running worker. ---
        $slotProcess      = []; // lane => Process currently running in this slot
        $slotLog          = []; // lane => open log handle for the CURRENT feature run
        $slotLogName      = []; // lane => basename of that log file
        $slotFeature      = []; // lane => feature file the slot is executing
        $slotSection      = []; // lane => run-log section title of the current feature run
        $slotStart        = []; // lane => microtime the current worker started
        $slotLastActivity = []; // lane => microtime of last observed progress (output OR its OWN DB growth)
        $slotKeys         = []; // lane => run_feature.filename key(s) of the feature being executed
        $slotDbMarker     = []; // lane => marker of the newest run_step row of the feature being executed
        $slotFirstOutput  = []; // lane => TRUE once the current worker has emitted anything

        // Consecutive timeouts per lane, reset by any worker that exits normally. See
        // LANE_MAX_CONSECUTIVE_TIMEOUTS for why a lane may be retired.
        $laneTimeouts = [];
        foreach (array_keys($laneConfigs) as $lane) {
            $laneTimeouts[$lane] = 0;
        }

        $seq = 0;                 // global feature-run counter, makes every worker log name unique
        $completed = 0;           // workers that exited on their own (any exit code)
        $lastDbPollAt = 0.0;      // 0 forces an immediate poll on the first pass
        $laneKeyWarned = false;
        $launchStartWall = microtime(true);

        // Latched TRUE once the self-imposed deadline passes. From that point the coordinator dispatches
        // nothing new and kills whatever is still running, so its close-out runs in the clear before the
        // launcher's hard kill. Stays FALSE forever when no deadline was granted (unknown lifetime).
        $deadlineReached = false;

        // --- Phase B - fill and drain. The loop runs while any worker is alive OR there is still work
        // that a free lane could take AND the deadline has not passed. Once the deadline is reached we
        // stop taking new work, so the loop only continues to drain (kill) the lanes still running. ---
        while ($slotProcess !== [] || (! $deadlineReached && $queue !== [] && $idleLanes !== [])) {

            // Check the self-imposed deadline once per pass, BEFORE filling. WHY BEFORE: a feature must
            // never be dispatched past the deadline - it could not finish in the close-out budget and its
            // lane would be hard-killed mid-test. Latched so the transition is logged exactly once.
            if ($dispatchDeadline !== null && ! $deadlineReached && microtime(true) >= $dispatchDeadline) {
                $deadlineReached = true;
                $msg = sprintf(
                    'coordinator deadline reached at +%.1f s into the process (granted lifetime %.0f s, '
                    . 'close-out reserve %.0f s) - stopping dispatch and killing %d running lane(s); %d feature(s) still queued',
                    microtime(true) - $this->performStart,
                    (float) $this->maxRuntimeSeconds,
                    self::CLOSEOUT_BUDGET_SECONDS,
                    count($slotProcess),
                    count($queue)
                );
                $this->writeRunLog($diagLog, 'DIAG deadline: ' . $msg);
                $this->getWorkbench()->getLogger()->warning('BDT parallel: ' . $msg);
                $this->runLog?->addLine($msg, 1, 'Run summary');
            }

            // Fill every free lane from the head of the queue. This runs on the first pass (initial fill)
            // and again on every pass where a worker exited, so a slot is refilled in the same iteration
            // it is released - a lane never waits for the next poll tick to pick up new work. Suppressed
            // entirely once the deadline is reached.
            while (! $deadlineReached && $queue !== [] && $idleLanes !== []) {
                $lane    = array_shift($idleLanes);
                $feature = array_shift($queue);
                $seq++;
                $logHandle = null;
                try {
                    // The previous feature in this slot had its profile dir removed by reapLaneProfile(),
                    // so recreate it before Chrome is launched into it again.
                    $this->ensureLaneProfileDir($cwd, $runUid, $lane);

                    $cmd     = BehatCommandBuilder::build($laneConfigs[$lane], $suite, $tags, $feature);
                    $logName = $this->workerLogName($lane, $seq, $feature);

                    // Open the worker log BEFORE start() so a failure to open it cannot leave an orphan
                    // running worker with nowhere to stream its output.
                    $logHandle = $this->lifecycle->openLogFile($logDir, $logName);
                    $this->writeRunLog($logHandle, '===== Lane ' . $lane . ' (port ' . $lanePorts[$lane] . ') feature ' . $feature . ' =====');

                    // Drive Symfony Process directly so the drain can poll all lanes concurrently. The
                    // worker environment is the parent environment with the Xdebug DEBUGGER forced OFF
                    // (see WORKER_ENV): the coordinator is often launched under an IDE debugger, so its
                    // env carries an Xdebug trigger/session. Inherited unchanged, every worker would
                    // connect back to the single IDE debug client (port 9003) on startup; that client
                    // services only a couple of sessions at once, so the 3rd/4th worker blocks - silent,
                    // producing no output - until an earlier worker exits and frees a debug slot. THAT is
                    // the real "cap of 2". Disabling the debugger per worker restores true N-wide
                    // concurrency. Headless itself is decided by the worker's local manager from
                    // the selected browser definition (with the debugger off, its Xdebug fallback is
                    // headless too). To step through a test, use the non-parallel single-worker path.
                    $callStart = microtime(true);
                    $process = Process::fromShellCommandline($cmd, $cwd, self::WORKER_ENV, null, $timeout);
                    // NOTE: we deliberately do NOT use Symfony's own setIdleTimeout() here. Its idle timer
                    // only resets on PROCESS OUTPUT, but a long works-as-expected step emits NO stdout while
                    // it runs - it only keeps INSERTing run_step rows into the DB (one per substep). An
                    // output-based idle timeout would therefore kill a lane that is actually progressing.
                    // Instead the drain loop below detects idleness itself, treating BOTH new worker output
                    // AND a growing run_step count in the DB as "this lane made progress". Only the TOTAL
                    // wall-clock ceiling ($timeout) stays enforced by Symfony via checkTimeout().
                    $process->start();
                    $callMs = (microtime(true) - $callStart) * 1000;

                    $section = '#' . $seq . ' ' . basename($feature) . ' (lane ' . $lane . ')';

                    $slotProcess[$lane]      = $process;
                    $slotLog[$lane]          = $logHandle;
                    $slotLogName[$lane]      = $logName;
                    $slotFeature[$lane]      = $feature;
                    $slotSection[$lane]      = $section;
                    $slotStart[$lane]        = microtime(true);
                    $slotLastActivity[$lane] = microtime(true); // seed the idle clock at launch
                    $slotFirstOutput[$lane]  = false;
                    // Only the feature this slot is running right now counts as its progress, so the idle
                    // heartbeat can never be propped up by a sibling lane or by a feature already done.
                    $slotKeys[$lane]         = [$this->featureKeyFromPath($feature)];
                    // Start from zero and let the first DB poll establish the real count: a feature is
                    // executed at most once per run, so any rows under its key belong to this very worker.
                    $slotDbMarker[$lane] = '';

                    // Create this feature run's run-log section NOW, at launch, so sections appear in the
                    // order work was dispatched even though workers finish out of order. It is filled in
                    // when the worker ends (see RunLogDigest::appendWorkerOutcome).
                    $this->runLog?->addSection($section);
                    $this->runLog?->addLine('Feature: ' . MarkdownDataType::escapeCodeInline($this->featureRelativePath($feature)), 1, $section);
                    $this->runLog?->addLine('Lane: ' . $lane . ' (port ' . $lanePorts[$lane] . ')', 1, $section);

                    $this->writeRunLog($diagLog, sprintf(
                        'DIAG launch: lane %d port %d feature %s - Process::start() returned in %.1f ms (%.1f s into run, %d/%d dispatched, %d queued)',
                        $lane,
                        $lanePorts[$lane],
                        $feature,
                        $callMs,
                        microtime(true) - $launchStartWall,
                        $seq,
                        $totalFeatures,
                        count($queue)
                    ));
                } catch (\Throwable $e) {
                    // This lane could not take this feature. The feature is recorded as failed (it will
                    // NOT be retried on another lane - a launch failure here is a coordinator-side setup
                    // problem, and silently re-dispatching it could mask a systemic fault), and the lane
                    // is RETIRED by not being returned to the idle pool. Remaining queue items flow to
                    // the lanes that still work; if none do, the leftover sweep after the loop records
                    // them as never started.
                    $error = 'launch failed: ' . $e->getMessage();
                    $this->recordFailure($failures, $lane, $feature, null, $error);
                    if (is_resource($logHandle)) {
                        $this->writeRunLog($logHandle, 'LANE ' . $lane . ' LAUNCH FAILED: ' . $e->getMessage());
                        $this->finishLaneLog($logHandle);
                    }
                    $this->writeRunLog($diagLog, 'DIAG launch: lane ' . $lane . ' FAILED for ' . $feature . ': ' . $e->getMessage());
                    $this->getWorkbench()->getLogger()->error('BDT parallel worker lane ' . $lane . ' launch failed: ' . $e->getMessage());
                    // Record firsthand: a launch failure often means no worker log was ever usable, so
                    // the coordinator's own error message is the record.
                    $section = '#' . $seq . ' ' . basename($feature) . ' (lane ' . $lane . ')';
                    $this->runLog?->addSection($section);
                    $this->runLog?->addLine('Feature: ' . MarkdownDataType::escapeCodeInline($this->featureRelativePath($feature)), 1, $section);
                    $this->runLog?->addLine('Worker: failed', 1, $section);
                    $this->runLog?->addLine('Worker error: ' . $error, 1, $section);
                    $this->runLog?->addLine('Lane ' . $lane . ' retired from the queue rotation', 1, $section);
                }
            }

            // Every lane may have failed to launch, leaving nothing running. Go back to the loop
            // condition, which ends the drain when no work can be dispatched any more.
            if ($slotProcess === []) {
                continue;
            }

            $now = microtime(true);

            // Per-lane DB progress heartbeat. A long works-as-expected step produces NO console output
            // while it runs, but the attach-mode worker keeps INSERTing one run_step row per substep - so
            // a newer step row is the only proof that a silent lane is alive. The probe MUST be scoped
            // to the feature THAT lane is executing: a fleet-wide signal would be advanced by healthy
            // sibling lanes and would keep a genuinely hung lane alive forever, defeating the idle timeout.
            if ($idleTimeout !== null && ($now - $lastDbPollAt) >= self::DB_PROGRESS_POLL_SECONDS) {
                $lastDbPollAt = $now;
                // Only the features a lane is EXECUTING right now are worth a step query. The probe used
                // to run for every feature of the run, including ones that finished hours ago, so a
                // 34-feature run issued 35 queries a minute for four answers it actually read - added
                // lock pressure on exactly the tables the workers are inserting into, for nothing.
                $activeKeys = [];
                foreach ($slotKeys as $keys) {
                    foreach ($keys as $key) {
                        $activeKeys[] = $key;
                    }
                }
                $dbMarkers = $this->readLatestStepMarkers($runUid, $activeKeys);
                if ($dbMarkers !== null) {
                    // Fail loudly on a key mismatch: if the DB reports a feature that is not in this
                    // run's queue at all, our path normalization disagrees with what the workers wrote
                    // (e.g. a symlinked vendor dir resolved differently). Every lane would then look
                    // permanently idle and be killed although it is progressing, so we say so instead of
                    // failing silently.
                    if ($laneKeyWarned === false) {
                        $unknown = array_diff(array_keys($dbMarkers), $allFeatureKeys);
                        if (! empty($unknown)) {
                            $laneKeyWarned = true;
                            $msg = 'BDT parallel: run_feature rows found for features not in this run\'s queue ('
                                . implode(', ', $unknown) . ') - the per-lane idle heartbeat may be blind.';
                            $this->writeRunLog($diagLog, 'DIAG drain: ' . $msg);
                            $this->getWorkbench()->getLogger()->warning($msg);
                        }
                    }
                    foreach (array_keys($slotProcess) as $lane) {
                        $current = $this->laneMarker($dbMarkers, $slotKeys[$lane]);
                        // Any CHANGE is progress - the marker is an identity, not a magnitude, so it is
                        // compared for inequality rather than growth. An all-empty marker means the
                        // feature has produced no step yet and is deliberately not treated as progress.
                        if ($current !== $slotDbMarker[$lane] && trim($current, '#') !== '') {
                            $slotDbMarker[$lane]     = $current;
                            $slotLastActivity[$lane] = $now; // this lane itself advanced - reset ITS idle clock
                            $this->writeRunLog($diagLog, sprintf(
                                'DIAG drain: lane %d DB progress - newest step %s for %s at +%.1f s into run',
                                $lane,
                                $current,
                                $slotFeature[$lane],
                                $now - $this->runStart
                            ));
                        }
                    }
                }
            }

            foreach ($slotProcess as $lane => $process) {
                // Deadline shutdown takes precedence over every other lane outcome. Once the deadline is
                // reached the coordinator must free its lanes so its own close-out runs before the
                // launcher's hard kill. WHY IT IS NOT A TIMEOUT: the lane did nothing wrong - it was
                // still within its per-feature ceiling - so this must NOT increment its consecutive-timeout
                // strike count and the lane is NOT returned to the pool (nothing more will be dispatched).
                if ($deadlineReached) {
                    $feature = $slotFeature[$lane];
                    // Flush whatever the worker produced up to now, so the killed feature's partial output
                    // is not lost before its log is parsed into the run-log.
                    ProcessOutputDrain::drain($process, $slotLog[$lane]);
                    $reason = 'killed at coordinator deadline before the launcher timeout (feature was still running)';
                    $this->recordFailure($failures, $lane, $feature, $slotLogName[$lane], $reason);
                    $this->killHungLane($lane, $process, $slotLog[$lane], $diagLog, $reason, $cwd, $runUid);
                    RunLogDigest::appendWorkerOutcome($this->runLog, $logDir, $slotSection[$lane], $slotLogName[$lane], $reason);
                    unset(
                        $slotProcess[$lane], $slotLog[$lane], $slotLogName[$lane], $slotFeature[$lane],
                        $slotSection[$lane], $slotStart[$lane], $slotLastActivity[$lane], $slotKeys[$lane],
                        $slotDbMarker[$lane], $slotFirstOutput[$lane]
                    );
                    continue;
                }

                // Stream whatever new output arrived since the last pass.
                $wrote = ProcessOutputDrain::drain($process, $slotLog[$lane]) !== '';
                if ($wrote) {
                    // Console output is itself a progress signal - record it as this lane's activity so
                    // a chatty lane never trips the idle timeout regardless of DB polling.
                    $slotLastActivity[$lane] = microtime(true);
                }
                if ($wrote && $slotFirstOutput[$lane] === false) {
                    $slotFirstOutput[$lane] = true;
                    $this->writeRunLog($diagLog, sprintf(
                        'DIAG drain: lane %d - first output for %s at +%.1f s into run',
                        $lane,
                        $slotFeature[$lane],
                        microtime(true) - $this->runStart
                    ));
                }

                $killReason = null;

                // Idle detection (per-lane, DB-aware). $slotLastActivity[$lane] is refreshed by EITHER new
                // console output from this lane OR growth in the run_step count of the feature it is
                // running. A sibling lane's progress does not count - so a truly hung lane is caught even
                // while the rest of the fleet is healthy, and a silent-but-DB-writing lane is never killed.
                if ($idleTimeout !== null && (microtime(true) - $slotLastActivity[$lane]) > $idleTimeout) {
                    $killReason = 'idle timed out after ' . $idleTimeout . ' s with no output and no new run_step for its feature';
                } else {
                    // Enforce the per-worker TOTAL wall-clock timeout. In async mode Symfony only checks the
                    // timeout when we ask it to, so a hung worker would otherwise never time out.
                    try {
                        $process->checkTimeout();
                    } catch (ProcessTimedOutException $e) {
                        // Symfony now enforces only the TOTAL ceiling (we no longer set its output-based idle
                        // timeout), so any throw here is the wall-clock ceiling - a worker that ran too long
                        // even if it was still making progress. The DB-aware idle case is handled above.
                        $killReason = 'timed out after ' . $timeout . ' s (total wall-clock ceiling)';
                    }
                }

                if ($killReason !== null) {
                    $feature = $slotFeature[$lane];
                    $this->recordFailure($failures, $lane, $feature, $slotLogName[$lane], $killReason);
                    // Unchanged teardown: stop the worker, reap its detached Chrome tree, drop the profile
                    // dir, close the log - in that order, resources before any DB-backed logging.
                    $this->killHungLane($lane, $process, $slotLog[$lane], $diagLog, $killReason, $cwd, $runUid);
                    // killHungLane has closed the worker log, so its partial output is flushed and safe
                    // to parse into the run-log now.
                    RunLogDigest::appendWorkerOutcome($this->runLog, $logDir, $slotSection[$lane], $slotLogName[$lane], $killReason);

                    // POISON-FEATURE POLICY: the feature is NOT put back on the queue. Handing a feature
                    // that just hung a lane to the next free lane would let one pathological file hang
                    // every lane in turn and consume the entire run. It is recorded as failed, once.
                    $laneTimeouts[$lane]++;
                    if ($laneTimeouts[$lane] >= self::LANE_MAX_CONSECUTIVE_TIMEOUTS) {
                        // Repeated timeouts point at the LANE rather than at the features, so take it out
                        // of rotation instead of feeding it the rest of the queue one timeout at a time.
                        $this->writeRunLog($diagLog, sprintf(
                            'DIAG drain: lane %d retired after %d consecutive timeouts',
                            $lane,
                            $laneTimeouts[$lane]
                        ));
                        $this->getWorkbench()->getLogger()->warning(
                            'BDT parallel: lane ' . $lane . ' retired after ' . $laneTimeouts[$lane] . ' consecutive timeouts'
                        );
                    } else {
                        // An isolated bad feature does not condemn the lane - return it to the pool.
                        $idleLanes[] = $lane;
                    }

                    unset(
                        $slotProcess[$lane], $slotLog[$lane], $slotLogName[$lane], $slotFeature[$lane],
                        $slotSection[$lane], $slotStart[$lane], $slotLastActivity[$lane], $slotKeys[$lane],
                        $slotDbMarker[$lane], $slotFirstOutput[$lane]
                    );
                    continue;
                }

                if (! $process->isRunning()) {
                    // Flush the tail that arrived after the last read, then classify the exit.
                    ProcessOutputDrain::drain($process, $slotLog[$lane]);
                    $exitCode  = $process->getExitCode(); // null if the worker was terminated by a signal
                    $durationS = microtime(true) - $slotStart[$lane];
                    $feature   = $slotFeature[$lane];
                    $workerError = null;
                    // Only the worker's OWN fatal failure is a failure here - a crash (exit 2/255) or a
                    // signal termination (null exit code, e.g. taskkill). Behat's exit 1 ("some tests
                    // failed") is deliberately NOT treated as a worker failure: authoritative per-scenario
                    // pass/fail already lives in the attach-mode child rows, so a worker that completed
                    // normally must not be reported as a worker error just because some of its tests
                    // failed. Exit 0 (all passed) and exit 1 (ran to completion, some tests failed) both
                    // mean the worker itself did its job.
                    if ($exitCode !== 0 && $exitCode !== 1) {
                        $workerError = $exitCode === null ? 'terminated without exit code' : 'exit code ' . $exitCode;
                        $this->recordFailure($failures, $lane, $feature, $slotLogName[$lane], $workerError);
                        $this->writeRunLog($slotLog[$lane], 'LANE ' . $lane . ' FAILED: ' . $workerError);
                        $this->getWorkbench()->getLogger()->error(
                            'BDT parallel worker lane ' . $lane . ' failed on ' . $feature . ': ' . $workerError
                        );
                    }
                    $completed++;
                    $this->writeRunLog($diagLog, sprintf(
                        'DIAG drain: lane %d finished %s - exit %s after %.1f s (+%.1f s into run, %d/%d done, %d queued)',
                        $lane,
                        $feature,
                        $exitCode === null ? 'n/a' : (string) $exitCode,
                        $durationS,
                        microtime(true) - $this->runStart,
                        $completed,
                        $totalFeatures,
                        count($queue)
                    ));
                    $this->finishLaneLog($slotLog[$lane]);
                    // The worker log is now closed and complete - parse it once into the run-log. Pass the
                    // worker-level failure if any (crash/signal); a normal exit (0/1) passes null, so the
                    // section still records the Behat summary from the output.
                    RunLogDigest::appendWorkerOutcome($this->runLog, $logDir, $slotSection[$lane], $slotLogName[$lane], $workerError);
                    // On a clean exit the worker's own local manager already stopped Chrome, so this
                    // usually just removes the profile dir; on a crash/signal it also kills the orphan.
                    // It runs after EVERY feature, not only at the end of the lane, because the next
                    // feature reuses this same profile dir and must not inherit a live Chrome, a held
                    // ProcessSingleton lock or a half-written profile from the previous one.
                    $this->reapLaneProfile($lane, $cwd, $runUid);

                    // A worker that exited on its own proves the lane still works, so clear its timeout
                    // strike count and return it to the pool for the next queued feature.
                    $laneTimeouts[$lane] = 0;
                    $idleLanes[] = $lane;

                    unset(
                        $slotProcess[$lane], $slotLog[$lane], $slotLogName[$lane], $slotFeature[$lane],
                        $slotSection[$lane], $slotStart[$lane], $slotLastActivity[$lane], $slotKeys[$lane],
                        $slotDbMarker[$lane], $slotFirstOutput[$lane]
                    );
                }
            }

            // Yield the CPU briefly between passes; nothing to do until workers produce more output.
            // Skipped when a slot was just freed and the queue still has work, so the refill at the top
            // of the next iteration is not delayed by a poll interval.
            if ($slotProcess !== [] && ! ($queue !== [] && $idleLanes !== [])) {
                usleep(ProcessOutputDrain::POLL_MICROSECONDS);
            }
        }

        // Anything still queued here could never be dispatched. Record each one explicitly: a feature
        // that silently never ran is exactly the failure mode the queue was introduced to eliminate, so
        // it must surface as a worker error rather than as a quiet expected-vs-actual shortfall. The
        // reason distinguishes the two causes: the coordinator's own deadline (the run legitimately did
        // not fit its granted lifetime) versus every lane having been retired (a lane/setup fault).
        if ($queue !== []) {
            $reason = $deadlineReached
                ? 'never started - coordinator deadline reached before it could be dispatched'
                : 'never started - all lanes were retired before it could be dispatched';
            foreach ($queue as $feature) {
                $this->recordFailure($failures, 0, $feature, null, $reason);
            }
            $this->writeRunLog($diagLog, 'DIAG drain: ' . count($queue) . ' feature(s) never dispatched - ' . $reason);
            $this->getWorkbench()->getLogger()->error(
                'BDT parallel: ' . count($queue) . ' feature(s) never ran - ' . $reason
            );
        }

        $this->writeRunLog($diagLog, sprintf(
            'DIAG drain: queue drained - %d/%d feature runs completed, %d failure(s), %.1f s total',
            $completed,
            $totalFeatures,
            count($failures),
            microtime(true) - $this->runStart
        ));

        return $failures;
    }

    /**
     * Closes the coordinator diagnostic log and forgets the handle.
     *
     * WHY A DEDICATED METHOD: the handle is now closed from two places (an early setup abort and the
     * final close-out) and must be safe to call twice - the early-abort path returns from runFleet()
     * without ever reaching perform()'s close-out, while a normal run reaches only the latter.
     * Nulling the property is what makes the second call a no-op instead of an error on a stale
     * resource.
     */
    private function closeCoordinatorLog(): void
    {
        if (is_resource($this->diagLog)) {
            @fclose($this->diagLog);
        }
        $this->diagLog = null;
    }

    /**
     * Releases the cross-process port reservations taken in runFleet()'s lane setup.
     *
     * WHY IT NEVER THROWS: it runs in perform()'s finally, so a failure here must never mask the real run
     * error. releaseReservedPort() is itself tolerant of an already-released or malformed reservation, so
     * the two call sites (per-lane on a setup failure, then the sweep at close-out) cannot conflict - the
     * second call simply finds nothing left to release.
     *
     * WHY UNSET AND NOT JUST RELEASE: leaving a released reservation in the array would let a later sweep
     * hand an already-closed handle to releaseReservedPort() and make double-release look like a bug in
     * the logs. Removing the entry keeps "present" and "held" the same thing.
     *
     * @param int|null $lane Release only this lane's reservation, or ALL of them when NULL
     */
    private function releaseLanePortReservations(?int $lane = null): void
    {
        $lanes = $lane === null ? array_keys($this->portReservations) : [$lane];
        foreach ($lanes as $laneNo) {
            if (! isset($this->portReservations[$laneNo])) {
                continue;
            }
            $this->releaseReservedPort($this->portReservations[$laneNo]);
            unset($this->portReservations[$laneNo]);
        }
    }

    /**
     * Returns the UIDs of coordinator runs that may still legitimately own a Chrome profile dir, so
     * reapProfilesOfInactiveRuns() can reclaim every OTHER unfinished run's profiles without ever
     * touching a live one.
     *
     * WHY THE JUDGEMENT IS NOW A GUARANTEE, NOT AN ESTIMATE: every run is granted the SAME wall-clock
     * lifetime this coordinator was (the launcher timeout - see resolveMaxRuntime). Past that lifetime a
     * run has only two possible states: it finalized (and is excluded here by the finished_on filter), or
     * the launcher hard-killed it. Either way it can no longer own a live browser. So an unfinished run
     * whose started_on is older than "now - (lifetime + margin)" is provably dead - no run_step probing,
     * no derived silence window, no guessed age. Younger than that, it is still within its granted
     * lifetime and is treated as active. The margin covers the gap between the launcher's clock (which
     * starts at spawn) and started_on (written only after that run's own setup).
     *
     * WHY WE SKIP THE SWEEP ENTIRELY WHEN THE LIFETIME IS UNKNOWN: without the one authoritative number,
     * nothing bounds how long an unfinished run may run, so NOTHING can be proven dead. Rather than fall
     * back to a guessed age - the exact defect this change removes - we return NULL and let only the
     * age-based (mtime) reapStaleChromeProfiles() sweep reclaim anything. NULL never means "unlimited";
     * it means "cannot conclude anything".
     *
     * WHY A TRUNCATED READ IS REFUSED: with no explicit limit, a default page size would silently drop
     * rows off the end - and a dropped row is an active run whose browser we would then kill. A bounded
     * read makes that detectable, and a result we cannot prove complete authorizes nothing.
     *
     * WHY IT FAILS SAFE: on any error, or on a read we cannot trust, we return NULL and the caller skips
     * the identity sweep entirely, falling back to the age-based (mtime) one. Never guess in the
     * destructive direction.
     *
     * @param string $currentRunUid UID of the run being started (always considered active)
     * @return string[]|null Active run UIDs, or NULL if the state could not be determined
     */
    private function findActiveRunUids(string $currentRunUid): ?array
    {
        // Unknown lifetime: nothing bounds an unfinished run, so nothing can be proven dead. Skip the
        // identity sweep and leave reclamation to the age-based (mtime) sweep. WHY NOT A FALLBACK AGE:
        // any age we invented here would be the guessed constant this whole change exists to delete.
        if ($this->maxRuntimeSeconds === null) {
            return null;
        }

        try {
            $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'axenox.BDT.run');
            $uidCol     = $ds->getColumns()->addFromUidAttribute();
            $startedCol = $ds->getColumns()->addFromExpression('started_on');
            $ds->getFilters()->addConditionFromString('finished_on', '', ComparatorDataType::EQUALS);
            // Newest first, so the bounded read keeps the rows most likely to still be alive.
            $ds->getSorters()->addFromString('started_on', 'DESC');
            // No total-count query: the number itself is never used, only the rows are.
            $ds->setAutoCount(false);
            $ds->setRowsLimit(self::ACTIVE_RUN_READ_LIMIT);
            $ds->dataRead();

            // A result that exactly fills the limit is indistinguishable from a truncated one, and a run
            // missing from this list gets its live browser killed. Refuse rather than risk it.
            if ($ds->countRows() >= self::ACTIVE_RUN_READ_LIMIT) {
                $this->getWorkbench()->getLogger()->warning(
                    'BDT parallel: at least ' . self::ACTIVE_RUN_READ_LIMIT . ' unfinished run rows exist - skipping '
                    . 'the identity-based profile sweep, because a possibly truncated list cannot prove any run is '
                    . 'dead. Investigate why so many runs were never finalized.'
                );
                return null;
            }

            // The instant before which an unfinished run is provably dead: it has outlived the lifetime
            // every run is granted, plus the setup-gap margin. Anything at or after it is still within its
            // lifetime and stays active.
            $deadBeforeSeconds = (int) ceil($this->maxRuntimeSeconds + self::RUN_START_MARGIN_SECONDS);
            $activeSince = (new \DateTime())->sub(new \DateInterval('PT' . $deadBeforeSeconds . 'S'));

            $uids = [$currentRunUid];
            foreach (array_keys($ds->getRows()) as $i) {
                $uid = (string) $uidCol->getValue($i);
                if ($uid === '' || $uid === $currentRunUid) {
                    continue;
                }
                $startedOn = (string) $startedCol->getValue($i);
                // No parseable start time is not proof of death - keep such a run active. An empty or
                // malformed started_on tells us nothing, and "nothing" must never authorize a kill.
                if ($startedOn === '') {
                    $uids[] = $uid;
                    continue;
                }
                try {
                    $started = new \DateTimeImmutable($startedOn);
                } catch (\Exception $e) {
                    $uids[] = $uid;
                    continue;
                }
                if ($started >= $activeSince) {
                    $uids[] = $uid;
                }
            }
            return array_values(array_unique($uids));
        } catch (\Throwable $e) {
            $this->getWorkbench()->getLogger()->logException($e);
            return null;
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
     * * this run's UID touches nothing that belongs to a concurrent interactive tester run or to another
     * * coordinator. Artefacts of runs that died before reaching this backstop are NOT this method's job -
     * * they are reclaimed by the age-based reapStaleChromeProfiles() sweep at the start of the next run.
     *
     * WHY IT NEVER THROWS: it runs in perform()'s finally, so a throw would mask the real run
     * outcome (or the original exception on the failure path). Every failure is logged loudly
     * instead - a leftover Chrome is a nuisance, not a reason to fail an otherwise-finalized run.
     *
     * @param string $workingDir Installation root (the base all lane profile dirs are relative to)
     */
    private function cleanupLaneChromes(string $workingDir, string $runUid): void
    {
        try {
            // Path comes from the single source of truth, so it can no longer drift from writeLaneConfig().
            $profilesRoot = $this->chromeProfilesRoot($workingDir);
            $laneDirs = glob($profilesRoot . DIRECTORY_SEPARATOR . LaneNaming::laneDirGlob($runUid), GLOB_ONLYDIR) ?: [];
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
                    . 'Chrome cleanup was SKIPPED (not completed) for run ' . $runUid . '. ' . count($laneDirs)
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
            // Backstop for the backstop: never let cleanup break finalize.
            try {
                $this->getWorkbench()->getLogger()->logException($e);
            } catch (\Throwable $ignored) {
                // Logging itself failed (e.g. workbench already torn down) - nothing safe left to do.
            }
        }
    }

    /**
     * Rejects a missing browser executable before creating a run or starting any lanes.
     *
     * Relative paths are resolved against the installation root, just as local browser startup
     * resolves them against the worker's installation-root working directory. Checking here avoids
     * turning one configuration error into a separate launch failure in every lane.
     */
    private static function validateCoordinatorExecutable(?string $executable, string $workingDir): void
    {
        $path = $executable;
        if ($path !== null && $path !== '' && FilePathDataType::isRelative($path)) {
            $path = rtrim($workingDir, '\\/') . DIRECTORY_SEPARATOR . $path;
        }
        if ($path === null || $path === '' || ! is_file($path)) {
            throw new RuntimeException(
                'Browser executable is not a file: ' . var_export($executable, true)
                . '. Configure "executable" in the config of the selected browser in BROWSER.DEFINITIONS or pass --chrome_path.'
            );
        }
    }

    /**
     * Supplies the executable the worker launch configuration uses, so image enumeration matches it.
     *
     * WHY THIS IS STORED: sweeps run before workers launch, so they cannot infer the image name from
     * a live Chrome process or a worker config file that has not yet been written.
     */
    protected function getBrowserExecutable(): ?string
    {
        return $this->browserExecutable;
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
     * WHY A WRAPPER: the reap itself is ChromeProfileReaperTrait::reapProfileDirQuietly(), shared with RunTest.
     * This only fixes what every lane call needs - the lane's dir, its log label and the lane settle time - so
     * the two call sites (feature end, killHungLane()) cannot pass different values.
     *
     * @param int    $lane   Lane number whose Chrome/profile to reap
     * @param string $cwd    Installation root (same base writeLaneConfig() built the profile under)
     * @param string $runUid UID of the run owning the lane
     */
    private function reapLaneProfile(int $lane, string $cwd, string $runUid): void
    {
        $this->reapProfileDirQuietly(
            $this->laneProfileDir($cwd, $runUid, $lane),
            'BDT parallel cleanup: lane ' . $lane,
            self::LANE_REAP_SETTLE_MICROSECONDS
        );
    }

    /**
     * Builds the absolute profile dir of one lane of one run - the single source of truth for the path.
     *
     * WHY A HELPER: the path was previously rebuilt by hand in writeLaneConfig(), reapLaneProfile() and
     * cleanupLaneChromes(). When the dir was made run-scoped (<run_uid>_laneN, to stop cross-account
     * DPAPI/ProcessSingleton failures), only writeLaneConfig() was updated; the two reapers kept
     * building the old fixed "laneN" name. They then matched nothing, killed nothing and - because
     * removeDirectoryTree() reports a non-existent dir as successfully removed - reported success while
     * silently doing nothing. Every Chrome tree and profile dir of every run leaked from that point on.
     * Routing all three call sites through this method makes that class of drift impossible.
     *
     * @param string $workingDir Installation root
     * @param string $runUid     UID of the run owning the lane
     * @param int    $lane       Lane number
     * @return string Absolute profile dir path
     */
    private function laneProfileDir(string $workingDir, string $runUid, int $lane): string
    {
        return BdtPaths::absolute($workingDir, ...$this->laneProfileSegments($runUid, $lane));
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
    private function laneProfileSegments(string $runUid, int $lane): array
    {
        return [BdtPaths::FOLDER_CHROME_PROFILES, LaneNaming::laneId($runUid, $lane)];
    }

    /**
     * Builds the absolute chrome_profiles root shared by all runs and by the interactive RunTest action.
     *
     * WHY SEPARATE FROM laneProfileDir(): the stale-profile sweep operates on the root, not on a single
     * lane, and must not re-derive the path independently.
     *
     * @param string $workingDir Installation root
     * @return string Absolute chrome_profiles root path
     */
    private function chromeProfilesRoot(string $workingDir): string
    {
        return BdtPaths::absolute($workingDir, BdtPaths::FOLDER_CHROME_PROFILES);
    }

    /**
     * Closes a worker log handle if it is still open. Centralized so every drain exit path (normal
     * finish, timeout, failure) releases the handle exactly once.
     *
     * @param resource $logHandle
     */
    private function finishLaneLog($logHandle): void
    {
        if (is_resource($logHandle)) {
            fclose($logHandle);
        }
    }

    /**
     * Appends a line if the handle is open; ignores write failures so logging never breaks the fleet.
     *
     * @param resource|null $handle Open log handle, or NULL when the log is not (or no longer) open.
     *                               NULL is a legitimate input, not an error: the close-out phase writes
     *                               through this method after the handle may already have been closed,
     *                               and diagnostics must never be the thing that breaks a run.
     * @param string $text
     */
    private function writeRunLog($handle, string $text): void
    {
        if (is_resource($handle)) {
            @fwrite($handle, $text . PHP_EOL);
        }
    }

    /**
     * Builds the file name of one feature run's log: "lane<N>_<seq>_<feature>.log".
     *
     * WHY A FILE PER FEATURE RUN RATHER THAN PER LANE: a lane executes many features in sequence, so a
     * single per-lane file would interleave them - and the crash tail of a worker that died would sit
     * behind the output of unrelated features that ran in the same slot earlier, making it impossible
     * to attribute. One file per feature run keeps every worker's output self-contained, so a failure
     * can be read on its own. (The file itself is opened through RunLifecycle::openLogFile().)
     *
     * WHY THE FEATURE NAME IS IN THE FILE NAME: with one file per feature, the reader's first question
     * is always "which file is the feature that failed" - and the run-log answers it only if they open
     * it. Putting the feature in the name answers it from the directory listing. The lane and sequence
     * stay in front so the files sort by dispatch order rather than alphabetically by feature, which
     * keeps a lane's history readable, and the sequence guarantees uniqueness even if the same feature
     * were ever dispatched twice.
     *
     * WHY THE FEATURE PART IS SANITIZED: feature files are named by testers, so the basename can
     * legitimately contain spaces or characters Windows forbids in a filename. Replacing anything
     * outside a conservative set keeps the log openable instead of failing the whole feature run over
     * its own log name.
     */
    private function workerLogName(int $lane, int $seq, string $feature): string
    {
        // Normalize separators before basename(): feature paths arrive with Windows backslashes, and
        // basename() only treats "\" as a separator when PHP itself runs on Windows. Doing it here keeps
        // the name identical no matter where the code runs, which matters for tests and for a future
        // move off Windows.
        $name = basename(str_replace('\\', '/', $feature), '.feature');
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?? '';
        // Trim dots as well as underscores: Windows silently strips trailing dots from file names, so a
        // name ending in one would not round-trip to the file actually written.
        $name = trim($name, '._-');
        // Keep the name bounded: Windows still enforces a total path limit, and the run directory
        // already contributes a run UID to that budget.
        if (strlen($name) > 60) {
            $name = rtrim(substr($name, 0, 60), '._-');
        }
        if ($name === '') {
            $name = 'feature';
        }
        return 'lane' . $lane . '_' . $seq . '_' . $name . '.log';
    }

    /**
     * Returns, per feature of the given run, a marker identifying the most recently created run_step
     * row of that feature - WITHOUT counting or loading the step rows themselves.
     *
     * WHY A MARKER AND NOT A COUNT: the drain loop only ever asks one question of this data - "did
     * this lane produce anything new since the last poll?". A count answers that by reading every
     * step row of the run on every poll: thousands of rows, growing all run long, holding shared
     * locks on exactly the tables four workers are inserting into. A marker answers the same question
     * from ONE row per lane. The count was never used as a number anywhere.
     *
     * WHY THIS ALSO REMOVES THE ROW-LIMIT HAZARD: the previous read had no explicit limit, so a
     * default page size on the meta object would have silently truncated it - freezing the counter
     * and making every healthy lane look idle until the drain loop killed it. Reading a single row on
     * purpose makes that class of failure impossible rather than merely unlikely.
     *
     * WHY THE FAILURE DIRECTION IS BETTER: a stalled count reads as "no progress" and kills a working
     * lane. An imprecise marker reads as "still alive", and the worst case of a falsely-alive lane is
     * that the wall-clock ceiling catches it instead of the idle timeout - far cheaper than deleting a
     * healthy feature run.
     *
     * WHY THE FEATURE UID AND NOT THE FILENAME IS THE FILTER: filtering run_step by a normalized
     * filename would make a single path-normalization mismatch return an empty result SILENTLY. The
     * run_feature rows are read first (at most one per feature in the run) and supply both the UIDs to
     * filter by and the filename keys the caller matches its lanes against, so a mismatch surfaces as
     * a reported unknown key instead of a blind heartbeat.
     *
     *  WHY ONLY THE ACTIVE FEATURES ARE PROBED: the drain loop reads exactly one marker per RUNNING lane.
     *  Probing every feature of the run meant issuing a sorted run_step query per finished feature too -
     *  work whose result was discarded, growing with every feature completed, against the very tables the
     *  workers are writing to. Features that are not currently assigned to a lane are still LISTED (so the
     *  unknown-key diagnostic below still sees the full picture) but cost no query.
     *
     *  WHY THE FEATURE READ IS BOUNDED: without an explicit limit a default page size would silently drop
     *  feature rows, and a lane whose own feature was dropped reports an empty marker forever - it looks
     *  permanently idle and gets killed although it is progressing. A result that cannot be proven
     *  complete therefore returns NULL ("unknown"), which keeps the previous markers instead of
     *  manufacturing a fake standstill.
     * 
     * Never throws: a transient DB hiccup during polling must not abort an otherwise healthy fleet, so
     * a failure is logged and returned as null ("unknown"), letting the caller keep the previous
     * per-lane markers for that pass.
     *
     * @param string $runUid The run whose features to probe.
     * @param string[] $activeFeatureKeys Keys of the features currently assigned to a lane.
     * @return array<string,string>|null Map of feature key (see featureKeyFromPath) => marker, or NULL
     *                                   if the state could not be read at all.
     */
    private function readLatestStepMarkers(string $runUid, array $activeFeatureKeys): ?array
    {
        try {
            $featureSheet = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'axenox.BDT.run_feature');
            $featureSheet->getFilters()->addConditionFromString('run', $runUid, ComparatorDataType::EQUALS);
            $uidCol  = $featureSheet->getColumns()->addFromUidAttribute();
            $fileCol = $featureSheet->getColumns()->addFromExpression('filename');
            // No total-count query: it would issue a second read over the same rows on every poll for a
            // number the caller never uses.
            $featureSheet->setAutoCount(false);
            $featureSheet->setRowsLimit(self::RUN_FEATURE_READ_LIMIT);
            $featureSheet->dataRead();

            // A result that exactly fills the limit cannot be proven complete, and an absent feature reads
            // as a standstill that kills a healthy lane. Report "unknown" instead.
            if ($featureSheet->countRows() >= self::RUN_FEATURE_READ_LIMIT) {
                $this->getWorkbench()->getLogger()->warning(
                    'BDT parallel: run ' . $runUid . ' has at least ' . self::RUN_FEATURE_READ_LIMIT
                    . ' run_feature rows - the per-lane idle heartbeat cannot be computed reliably and is skipped.'
                );
                return null;
            }

            $wanted  = array_flip($activeFeatureKeys);
            $markers = [];
            foreach (array_keys($featureSheet->getRows()) as $i) {
                $file = (string) $fileCol->getValue($i);
                $featureUid = (string) $uidCol->getValue($i);
                if ($file === '' || $featureUid === '') {
                    continue;
                }
                // Normalize the same way featureKeyFromPath() does (forward slashes + lower case) so
                // these keys match the lane bucket keys byte for byte.
                $key = mb_strtolower(FilePathDataType::normalize($file, '/'));
                // Listed either way; queried only when a lane is actually accountable for it.
                $markers[$key] = isset($wanted[$key]) ? $this->readLatestStepMarkerOfFeature($featureUid) : '';
            }
            return $markers;
        } catch (\Throwable $e) {
            $this->getWorkbench()->getLogger()->logException($e);
            return null;
        }
    }

    /**
     * Reads the marker of the newest run_step row belonging to one run_feature.
     *
     * Split out from readLatestStepMarkers() so the per-feature read has its own failure boundary: one
     * feature whose probe fails must not blank out the markers of every other lane in the same pass,
     * which would reset nothing and let healthy lanes drift towards the idle timeout together.
     *
     * WHY THE UID IS PART OF THE SORT AND OF THE MARKER: created_on alone is not a deterministic sort
     * key - two rows written inside the same second have no defined order, so consecutive polls could
     * alternate between them and report progress that never happened. And because the UIDs are not
     * lexicographically ordered, the marker can only be compared for CHANGE, never for growth.
     *
     * WHY created_on IS NEVER COMPARED TO THE COORDINATOR'S CLOCK: the DB server and the test server
     * are different machines. Any "no row in the last N seconds" arithmetic would silently absorb
     * their clock skew. Only the previous DB value is compared to the current DB value.
     *
     * @param string $featureUid UID of the run_feature row to probe.
     * @return string The marker, or an empty string when the feature has no steps yet or could not be
     *                read - both mean "nothing new to report", never "this lane is dead".
     */
    private function readLatestStepMarkerOfFeature(string $featureUid): string
    {
        $row = $this->readLatestStepRow('run_scenario__run_feature', $featureUid);
        // NULL (probe failed) and [] (no step yet) both mean "nothing new to report", never "this lane
        // is dead" - the caller keeps its previous marker either way.
        if ($row === null || $row === []) {
            return '';
        }
        return $row['created_on'] . '|' . $row['uid'];
    }

    /**
     * Reads the newest run_step row reachable through a given relation, as [created_on, uid].
     *
     * WHY ONE METHOD FOR TWO CALLERS: the drain heartbeat asks for the newest step OF A FEATURE and the
     * orphan sweep asks for the newest step OF A RUN. Both are the same query with a different filter
     * alias, and writing them twice is exactly how two constructions of the same thing drift apart in
     * this codebase. Only the relation path differs, so only that is a parameter.
     *
     * WHY THE UID IS PART OF THE SORT: created_on alone is not a deterministic sort key - two rows
     * written inside the same second have no defined order, so consecutive reads could alternate between
     * them and report a change that never happened. Because UIDs are not lexicographically ordered, the
     * resulting marker can only be compared for CHANGE, never for growth.
     *
     * Never throws: it is called both while polling a live fleet and while deciding whether to reclaim
     * another run's resources, and in neither case may a transient DB hiccup escalate into an aborted run
     * or a wrongly killed browser. The three return shapes are therefore distinct on purpose.
     *
     * @param string $filterAlias Attribute alias (with relation path) to filter run_step by.
     * @param string $value       Value that alias must equal.
     * @return array|null NULL when the read failed (unknown), [] when there is no such step yet, or
     *                    ['created_on' => ..., 'uid' => ...] for the newest one.
     */
    private function readLatestStepRow(string $filterAlias, string $value): ?array
    {
        try {
            $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'axenox.BDT.run_step');
            $ds->getFilters()->addConditionFromString($filterAlias, $value, ComparatorDataType::EQUALS);
            // WHY UPPERCASE: CREATED_ON is inherited from the metamodel base object and its ALIAS is
            // upper case - "created_on" is only the SQL data address behind it. Aliases resolve
            // case-sensitively, so the lower case form matches no attribute at all and the sorter
            // rejects the sheet, no matter that the column exists in the table.
            $createdCol = $ds->getColumns()->addFromExpression('CREATED_ON');
            $stepUidCol = $ds->getColumns()->addFromUidAttribute();
            $ds->getSorters()->addFromString('CREATED_ON', 'DESC');
            $ds->getSorters()->addFromString($ds->getMetaObject()->getUidAttributeAlias(), 'DESC');
            $ds->setAutoCount(false);
            $ds->setRowsLimit(1);
            $ds->dataRead();

            if ($ds->countRows() === 0) {
                return [];
            }
            return [
                'created_on' => (string) $createdCol->getValue(0),
                'uid'        => (string) $stepUidCol->getValue(0)
            ];
        } catch (\Throwable $e) {
            $this->getWorkbench()->getLogger()->logException($e);
            return null;
        }
    }

    /**
     * Combines the markers of the feature(s) a lane is accountable for into the single value the drain
     * loop compares between polls.
     *
     * Replaces the former sum: with markers there is nothing to add up, but the multi-key form is kept
     * because the caller must not depend on a lane running exactly one feature. Concatenating in the
     * caller's key order keeps the result stable, so an unchanged fleet produces an unchanged string
     * rather than a reordering that would look like progress.
     *
     * @param array<string,string> $markersByFeature Markers from readLatestStepMarkers().
     * @param string[]             $featureKeys      Keys of the feature(s) this lane is running.
     */
    private function laneMarker(array $markersByFeature, array $featureKeys): string
    {
        $parts = [];
        foreach ($featureKeys as $key) {
            $parts[] = $markersByFeature[$key] ?? '';
        }
        return implode('#', $parts);
    }
}