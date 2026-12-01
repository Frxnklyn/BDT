<?php
namespace axenox\BDT\Actions;

use axenox\BDT\BDTApp;
use axenox\BDT\Behat\Common\BdtConfig;
use axenox\BDT\Behat\Common\BehatCommandBuilder;
use axenox\BDT\Behat\Common\GeneratedBehatConfig;
use axenox\BDT\Behat\Common\LaneNaming;
use axenox\BDT\Behat\Common\ProcessOutputDrain;
use axenox\BDT\Behat\Common\RunConstraintPresenter;
use axenox\BDT\Behat\Common\RunLifecycle;
use axenox\BDT\Behat\Common\RunLogDigest;
use axenox\BDT\Behat\Common\RunOptions;
use axenox\BDT\Behat\Common\RunScope;
use axenox\BDT\Behat\Common\Traits\CrossProcessLockTrait;
use axenox\BDT\Behat\Common\Traits\FeaturePathResolverTrait;
use axenox\BDT\Behat\BrowserManagers\BrowserLeaseInterface;
use axenox\BDT\Behat\BrowserManagers\BrowserManagerFactory;
use axenox\BDT\Exceptions\RunConstraintException;
use exface\Core\CommonLogic\AbstractActionDeferred;
use exface\Core\CommonLogic\Actions\ServiceParameter;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\Actions\iCanBeCalledFromCLI;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Interfaces\Tasks\ResultMessageStreamInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use Symfony\Component\Process\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * Wrapper action for a single INTERACTIVE Behat run with dynamic Chrome-port allocation.
 *
 * WHY THIS ACTION EXISTS: testers start BDT via UI buttons that used to invoke plain
 * `vendor\bin\behat` against a behat.yml with a FIXED remote-debugging port. On a shared
 * server that fixed port collides with the scheduled parallel fleet and with other testers.
 * The port cannot be reassigned at runtime inside the Behat process, because MinkExtension's
 * api_url freezes when the Behat container is built - so the free-port probe must run HERE,
 * before Behat boots, and flow into Behat through a generated config file (the same channel
 * the scheduled fleet's lane configs use).
 *
 * WHO KNOWS THE BROWSER: not this action. It asks the selected browser manager for a session
 * (BrowserManagerInterface::reserveSession()) and works only with the returned lease - its config
 * fragment, its file key, its description and its release(). Port band, port and endpoint locks,
 * profile dirs and attaching belong to the manager, so a new kind of browser needs no change here.
 *
 * WHO OWNS THE RUN ROW: this action does, exactly like the RunParallel coordinator - with one Behat
 * process instead of a fleet. It creates the run row, writes the expected counts,
 * starts Behat in ATTACH-MODE (the generated config carries run_uid and lane_id, so DatabaseFormatter
 * only writes children under the UID) and finalizes the row on every exit path. WHY: the action must
 * know the run UID, because the AI agents that start a run through this action read its results from
 * the DB by that UID. While the formatter created the row inside the Behat child, the action could
 * never learn it. The UID is reported on a line of its own ("Run UID: <uid>") right after the row
 * exists and again in the closing banner. The formatter's owner mode remains only for a plain
 * `vendor\bin\behat` call.
 *
 * OUTPUT IS STREAMED LIVE: the server console is attended during interactive runs, so the
 * action returns a message-STREAM result and drives Behat through a generator, forwarding
 * output as it arrives instead of returning one block at the end. That lets a tester watch a
 * long run progress in real time. The same output is written to Logs/<run_uid>/interactive.log,
 * from which the run log digest is built at close-out.
 */
class RunTest extends AbstractActionDeferred implements iCanBeCalledFromCLI
{
    use CrossProcessLockTrait;
    use FeaturePathResolverTrait;

    // Name of the file in the run's log directory that receives the Behat output, and the run-log section
    // that describes the Behat process.
    private const LOG_FILE_NAME = 'interactive.log';
    private const LOG_SECTION   = 'Interactive run';

    // Default size of the pool of interactive test-user slots (see LaneNaming::interactiveLaneId()). The lock
    // prefix names the pool's lock files; it must differ from the port locks' prefix.
    private const DEFAULT_INTERACTIVE_USER_SLOTS = 10;
    private const USER_SLOT_LOCK_PREFIX = 'interactive_user_slot';

    /**
     * A constraint found in performImmediately(), handed to performDeferred() to be presented there.
     *
     * WHY: see performImmediately().
     */
    private ?RunConstraintException $deferredConstraint = null;

    /**
     * The lifecycle of the current run, kept so performDeferred() can name the run UID in a NOT RUN message.
     */
    private ?RunLifecycle $lifecycle = null;

    /**
     * Immediate phase: resolves and validates the inputs (see resolveRunInputs()) and hands them to the
     * deferred phase as its call arguments.
     *
     * WHY A CONSTRAINT IS DEFERRED INSTEAD OF THROWN: this method runs inside handle(), before the message
     * stream exists, so an exception here escapes to the facade - the web console renders it as a full stack
     * trace although the answer (e.g. "no scope given") is one sentence. The simplest way to present it like
     * every other constraint is to remember it and throw it as the first step of performDeferred(), where the
     * single presentation point (RunConstraintPresenter) turns it into a NOT RUN message in the web console
     * and re-throws it on the command line. The stream is drained right away by both facades, so nothing
     * runs in between. Every other exception is still thrown here, immediately.
     *
     * WHY THE STATE IS CLEARED FIRST: the constraint and the lifecycle live on the action object, which may
     * handle more than one task; a leftover from the previous task would be re-thrown or named here.
     *
     * {@inheritDoc}
     * @see AbstractActionDeferred::performImmediately()
     * @return mixed[] arguments for performDeferred(); empty when a constraint was deferred
     */
    protected function performImmediately(TaskInterface $task, DataTransactionInterface $transaction, ResultMessageStreamInterface $result): array
    {
        // Cleared so a reused action object never re-throws the previous task's deferred constraint.
        $this->deferredConstraint = null;
        // Cleared so a NOT RUN message of this task never names the previous task's run UID.
        $this->lifecycle = null;
        try {
            return $this->resolveRunInputs($task);
        } catch (RunConstraintException $e) {
            $this->deferredConstraint = $e;
            return [];
        }
    }

    /**
     * Resolves and validates every input up front and returns them as the arguments of performDeferred().
     *
     * WHY THIS RUNS IN performImmediately AND NOT IN THE GENERATOR: this action streams its output,
     * so its body must be deferred (AbstractActionDeferred wraps performDeferred() in the result's
     * generator, which the facade drains later). But cheap input checks - path resolution and file
     * existence - must still fail immediately and obviously at handle() time, before any streaming
     * starts, rather than mid-stream. So resolution/validation lives here; port allocation, config
     * writing and the Behat run itself stay deferred (see performDeferred).
     *
     * WHY DEFERRED AT ALL (not a plain AbstractAction returning a stream): the previous version
     * built the stream result via ResultFactory::createMessageStreamResult() from AbstractAction.
     * That is wrong for this core: the factory feeds a bare Generator into a stream that expects a
     * CALLABLE, and - just as this class's docblock warns - action postprocessing and autocommit
     * would fire before the generator ran. AbstractActionDeferred is the supported base for
     * streaming actions and wires all of that correctly.
     *
     * WHY VALIDATE HERE BUT ALLOCATE THE PORT LATER: a free port must be bound as close as possible
     * to launching Chrome to keep the probe->bind race window small, so it stays in performDeferred.
     *
     * WHY THE RUN SCOPE IS READ AND CHECKED FIRST: an unscoped invocation is the tester's own
     * mistake and the cheapest thing to detect, so it must be the first thing reported. Resolving
     * behat_config first would answer a mis-clicked, empty console preset with an
     * infrastructure error about a path the tester never typed, hiding what actually went wrong.
     *
     * WHY --browser IS RESOLVED HERE ALREADY: an unknown name, or --browser on an installation that still
     * uses legacy keys, is refused at handle() time like every other input mistake, before anything is
     * streamed or persisted. The deferred phase resolves the same name again from the same configuration.
     *
     * @return mixed[] arguments for performDeferred()
     * @throws RunConstraintException if the request cannot be run as asked (see performImmediately())
     */
    private function resolveRunInputs(TaskInterface $task): array
    {
        // --- Run scope first: read the three pass-through selectors and refuse an unscoped run ---
        // The guard and its wording are shared with RunParallel (RunScope::assertScopeGiven()).
        $suite       = RunOptions::read($task, RunOptions::SUITE) ?? '';
        $tags        = RunOptions::read($task, RunOptions::TAGS) ?? '';
        $feature     = RunOptions::read($task, RunOptions::FEATURE) ?? '';

        RunScope::assertScopeGiven($tags, $feature, $suite);
        // An HTML-encoded selector would match nothing and end as a silent "nothing to run"; refuse it
        // here, at handle() time, with the cause named (shared with RunParallel).
        RunScope::assertNotHtmlEncoded($tags, $suite, $feature);
        $browserName = RunOptions::read($task, RunOptions::BROWSER);
        // --- Resolve inputs ---
        // The base config comes first among the infrastructure inputs: it is read from the existing
        // root behat.yml (written by the caller's `Behat init`, which this action does not repeat), and
        // everything after it - port, run row, Chrome - depends on it. A missing file therefore fails
        // right here, at handle() time, with the instruction to run init. The browser itself is selected
        // by name only: the BrowserManagerFactory owns the app-config keys (BROWSER.DEFAULT /
        // BROWSER.DEFINITIONS and the legacy ones), so there is one reader.
        $cwd = $this->getWorkbench()->getInstallationPath();
        $scope = new RunScope($this->getWorkbench());
        $behatConfig = $scope->resolveBehatConfig(RunOptions::read($task, RunOptions::BEHAT_CONFIG), $cwd);
        if ($browserName !== null) {
            // Called only for its refusal of an unknown or unusable --browser; the class is not needed yet.
            BrowserManagerFactory::resolveClass($this->getWorkbench(), null, null, $browserName);
        }

        // The feature path is resolved through the SAME resolver RunParallel uses: vendor folder first,
        // then the installation root. The vendor-relative form is what this framework itself prints
        // (run log, run_feature.filename, recorded rerun command), so it is the form a tester copies
        // back in - and checking it only against the installation root rejected every such path.
        // The RESOLVED absolute path is handed on to Behat, not the raw value: Behat runs with the
        // installation root as CWD, so a vendor-relative value would not resolve there either.
        if ($feature !== '') {
            $feature = $this->resolveFeatureScanRoot($feature);
        }
        // A feature outside --suite would run nothing and report green, so the combination is refused
        // here, before any streaming, port or run row. It only reads the existing behat.yml and its imports.
        if ($feature !== '' && $suite !== '') {
            $scope->resolveScanRoots($behatConfig, $feature, $suite);
        }
        // A value the Test Runs console would refuse to re-run must not start a run: the rerun button would
        // answer "Command not allowed!" with no hint why. Judged on the EXACT command performDeferred()
        // records (same inputs), and last, so infrastructure errors above keep their own messages.
        $scope->assertRerunnable(
            'axenox.BDT:RunTest',
            $tags,
            $feature,
            $suite,
            [RunOptions::BROWSER => $browserName ?? '']
        );

        // These become the positional arguments of performDeferred() - order MUST match its
        // signature. The deferred generator only starts when the facade drains the result, so the
        // port/config/run work is still lazy; we merely resolved its inputs eagerly.
        return [$cwd, $behatConfig, $suite, $tags, $feature, $browserName];
    }

    /**
     * Deferred phase: runs the interactive run (runInteractive()) and presents a constraint as NOT RUN.
     *
     * WHY A WRAPPER: a constraint can surface at any point of the run - deferred from performImmediately(),
     * from the browser selection, or as an empty scope after the run row exists (then wrapped with the run
     * UID). Catching it once around the whole generator is the only place that sees all of them, and
     * RunConstraintPresenter decides there whether it becomes a message (web console) or stays an exception
     * (command line, non-zero exit code). Run-row semantics are untouched: an empty scope has already been
     * finalized as failed by runInteractive() when it arrives here.
     *
     * WHY EVERY PARAMETER IS OPTIONAL: AbstractActionDeferred declares performDeferred() abstract,
     * and PHP forbids an override from adding required parameters an abstract signature lacks. The
     * real values always arrive (performImmediately() supplies all of them), so the defaults are never
     * used in practice - they exist purely to satisfy that language constraint.
     *
     * {@inheritDoc}
     * @see AbstractActionDeferred::performDeferred()
     */
    protected function performDeferred(
        string $cwd = '',
        string $behatConfig = '',
        string $suite = '',
        string $tags = '',
        string $feature = '',
        ?string $browserName = null
    ): \Generator {
        try {
            if ($this->deferredConstraint !== null) {
                throw $this->deferredConstraint;
            }
            yield from $this->runInteractive($cwd, $behatConfig, $suite, $tags, $feature, $browserName);
        } catch (\Throwable $e) {
            // Not a suppression: anything that is not a constraint, and every constraint on the command
            // line, is re-thrown unchanged by the presenter.
            $runUid = $this->lifecycle !== null ? $this->lifecycle->getRunUid() : null;
            yield RunConstraintPresenter::presentForCurrentChannel($e, $runUid);
        }
    }

    /**
     * The streamed generator that owns the whole run - run row, expected counts,
     * port, config, Behat, close-out - and yields Behat's output as it arrives. Driven by
     * performDeferred() with the arguments performImmediately() returned, only once the facade drains
     * the result.
     *
     * It does NOT run `Behat init`: init is a setup step of its own that the caller runs beforehand
     * (scheduler step, console start command, agent setup). Running it here would duplicate that step and
     * rewrite the root behat.yml while other Behat processes may be reading it.
     *
     * ORDER (each step depends on the previous one):
     *  1. resolve the scope against the existing behat.yml - the base config itself was already resolved
     *     in performImmediately(); a feature outside --suite is refused BEFORE any row exists;
     *  2. reserve this run's test-user slot (all slots taken fails here) and create the run row
     *     (describeInvocation() is recorded as behat_command);
     *  3. yield "Run UID: <uid>" immediately, so even a run that dies later can be found in the DB;
     *  4. write the expected counts - attach-mode Behat skips this;
     *  5. reserve the browser session (for a local browser: the port) - as late as possible, to keep the
     *     probe->bind race window small;
     *  6. write the interactive config, carrying run_uid and lane_id;
     *  7. run Behat, teeing its output into the console stream and Logs/<run_uid>/interactive.log;
     *  8. finalize the row in the generator's finally, on EVERY exit path.
     *
     * WHY A GENERATOR DRIVING Symfony Process DIRECTLY: two requirements meet here. First, we
     * want LIVE output on the attended server console, which means yielding chunks as they are
     * produced. Second, we must classify the Behat EXIT CODE ourselves - exit 1 ("some tests
     * failed") is a NORMAL interactive outcome that must not be treated as a crash, while a real
     * crash (2/255/terminated) must be reported loudly. CliCommandRunner's own generator cannot
     * give us both: silent=false would throw on Behat's exit 1, and silent=true would swallow a
     * genuine crash. So we start the Process, poll getIncrementalOutput() into the stream, and
     * read getExitCode() at the end to decide the closing message.
     *
     * WHY A CRASH YIELDS A BANNER INSTEAD OF THROWING: by the time Behat has run, its per-scenario
     * rows already exist in the DB. Throwing after streaming would abort the stream mid-flight with a
     * stack trace on top of already-printed output. A bold CRASHED banner on the live console is the
     * loud, legible failure signal for the interactive path; the authoritative outcome remains in the
     * DB rows. A TIMEOUT, by contrast, is an abort we cannot complete, so it yields its banner and then
     * throws (after the run row is finalized) to fail the action.
     *
     * WHY THE CLOSING BANNER REPEATS THE RUN UID FOR EVERY OUTCOME: agents parse that line to find the
     * run, and the opening line may have scrolled out of whatever they keep of a long output.
     *
     * WHY AN EMPTY SCOPE IS A RunConstraintException: nothing is broken, the request matched nothing. It is
     * still recorded and finalized like every failure (error_message set, so the run status is failed), and
     * performDeferred() decides how it is shown.
     *
     * @param string|null $browserName --browser value, NULL for BROWSER.DEFAULT
     */
    private function runInteractive(
        string $cwd,
        string $behatConfig,
        string $suite,
        string $tags,
        string $feature,
        ?string $browserName
    ): \Generator {
        yield "===== BDT interactive run =====\n";

        // Validate the caller-supplied selectors before anything is persisted. WHY HERE:
        // the run row stores the recorded rerun command, which the Test Runs console renders into its
        // start_commands JSON - an unvalidated value would be saved and shipped to the browser. Until the
        // run row became this action's job, the command build ran before anything was stored and
        // refused such values in time; now the row is created first, so the same check must come first.
        BehatCommandBuilder::assertSelectorsSafe($tags, $feature, $suite);
        // The coordinator manager is created from the app config and the browser name only, and never
        // started for a local browser: it only tells this action WHAT kind of browser the run uses. This is
        // the one place the browser name is resolved for the run (--browser, else BROWSER.DEFAULT); the
        // generated config hands exactly that name to the Behat child. It is created BEFORE the run row for
        // the same reason RunParallel does it: a misconfigured browser must stop the run before a run record
        // exists that would have to be closed as failed.
        $coordinator = BrowserManagerFactory::create($this->getWorkbench(), null, null, $browserName);

        // --- Step 1: resolve the scope against the existing behat.yml ---
        // The base config itself was resolved in performImmediately(). Still before any persistent state:
        // a feature outside --suite is refused here, so it never leaves a run row behind and never
        // reports green for a run that executes nothing.
        $scope = new RunScope($this->getWorkbench());
        $scope->resolveScanRoots($behatConfig, $feature, $suite);

        // --- Step 2: reserve this run's test-user slot, then create the run row ---
        // The slot decides which test user the run logs in with (see LaneNaming::interactiveLaneId()),
        // so it is taken BEFORE the row exists: when every slot is in use the run is refused loudly here,
        // leaving no row behind. There is deliberately no fallback to the base user or to a shared slot -
        // that would bring back the optimistic-locking collision the slots exist to prevent.
        $userSlots = $this->resolveInteractiveUserSlots();
        $slotReservation = $this->reserveFreeSlot(self::USER_SLOT_LOCK_PREFIX, $userSlots);
        if ($slotReservation === null) {
            throw new RuntimeException(
                'All ' . $userSlots . ' interactive test-user slots are in use by concurrent RunTest runs. '
                . 'Wait for one of them to finish or raise ' . BdtConfig::TEST_USER_INTERACTIVE_SLOTS . '.'
            );
        }
        $userSlot = $slotReservation['slot'];

        // The run row is this action's to own; Behat only attaches to it. Kept on the instance as well, so
        // performDeferred() can name the run UID when it presents a constraint.
        $lifecycle = $this->createLifecycle();
        $this->lifecycle = $lifecycle;
        try {
            $runUid = $lifecycle->open($scope->describeInvocation(
                'axenox.BDT:RunTest',
                $tags,
                $feature,
                $suite,
                [RunOptions::BROWSER => $browserName ?? '']
            ));
        } catch (\Throwable $e) {
            // Not a suppression: re-thrown at once. The outer finally below does not exist yet, so the slot
            // has to be given back here or a failed row creation would keep it locked.
            $this->releaseReservation($slotReservation);
            throw $e;
        }

        $lease = null;
        $configPath = null;
        $process = null;
        $logDir = null;
        $logHandle = null;
        $processStarted = false;
        $workerError = null;
        $runError = null;

        try {
            // --- Step 3: report the UID IMMEDIATELY - before the scope calculation, the expected counts,
            // the port reservation or the config, any of which can fail - so even a run that dies right
            // here can be found in the DB (its error is recorded under this UID). ---
            yield RunLifecycle::runUidLine($runUid) . "\n";

            // --- Step 4: expected counts. Attach-mode Behat skips this, and the totals must exist even
            // when the child dies partway through - otherwise silent-stop detection is impossible. ---
            $expected = $scope->calculateExpectedScope($behatConfig, $feature, $suite, $tags);
            $lifecycle->setExpectedCounts($expected->featureCount, $expected->scenarioCount);

            // --- Step 4b: a scope that matches nothing is a FAILURE, decided before Behat starts. Behat
            // would exit 0 on it and the closing banner would say "all scenarios passed" for a run that
            // executed nothing - to an agent that reads as green. Thrown inside this try, so the close-out
            // records it in error_message, finalizes the row and the caller gets it with the UID line. It is a
            // constraint, so the web console shows it as a NOT RUN message (see performDeferred()). ---
            if (RunScope::isEmptyScope($expected)) {
                throw new RunConstraintException(RunScope::EMPTY_SCOPE_MESSAGE);
            }

            // --- Step 5: reserve the browser session (late, on purpose) ---
            // The manager reserves whatever a session of its browser needs - for a local browser a port of
            // the INTERACTIVE band, locked across processes, and its profile dir (after checking the
            // executable and sweeping abandoned profiles by age); for an attached browser the endpoint lock and
            // the tab snapshot. Late, to keep the probe->bind race window small. The
            // lease holds it all until it is released in the resource cleanup below, so the next tester can
            // claim it.
            $lease = $coordinator->reserveSession($cwd, $behatConfig);
            $allocationMessage = $lease->describe() . "\n";

            // The run's log directory and the file that receives Behat's output. Opened only once the
            // session is ours, so a run that never got to start Behat leaves no empty log behind.
            $logDir = $lifecycle->ensureLogDir($cwd);
            $logHandle = $lifecycle->openLogFile($logDir, self::LOG_FILE_NAME);
            $runLog = $lifecycle->getRunLog();
            $runLog->addLine(
                'Log directory: ' . MarkdownDataType::escapeCodeInline($lifecycle->getLogDirRelative()),
                1,
                'Run summary'
            );

            try {
                yield $allocationMessage;
                // --- Step 6: generate the per-run config carrying the browser session and the run identity into Behat ---
                $configPath = $this->writeInteractiveConfig($behatConfig, $lease, $runUid, $userSlot);
                yield 'Config: ' . basename($configPath) . "\n\n";

                // --- Step 7: run Behat, streaming output; classify the exit code at the end ---
                // NULL = the ceiling is disabled (PARALLEL.WORKER_TIMEOUT_SECONDS <= 0); Symfony then never times out.
                $timeout = BdtConfig::resolveWorkerTimeout($this->getWorkbench());
                $cmd     = BehatCommandBuilder::build($configPath, $suite, $tags, $feature);

                $runLog->addLine('Configuration:', 1, 'Run summary');
                $runLog->addCodeBlock(implode("\n", [
                    trim($allocationMessage),
                    'Test user slot: ' . $userSlot . ' of ' . $userSlots . ' (lane_id ' . LaneNaming::interactiveLaneId($runUid, $userSlot) . ')',
                    'Browser: ' . $coordinator->describe(),
                    'Base config: ' . basename($behatConfig),
                    'Generated config: ' . basename($configPath),
                    'Timeout: ' . ($timeout === null ? 'disabled (' . BdtConfig::PARALLEL_WORKER_TIMEOUT_SECONDS . ' <= 0)' : $timeout . ' s')
                ]), '', 'Run summary');
                $runLog->addSection(self::LOG_SECTION);

                // The environment is inherited UNCHANGED: unlike fleet workers there is exactly one child
                // here, so a developer running this under a debugger keeps normal single-session
                // debugging (the Xdebug env stays intact).
                $process = Process::fromShellCommandline($cmd, $cwd, null, null, $timeout);
                $process->start();
                $processStarted = true;

                $timedOut = false;
                while ($process->isRunning()) {
                    $chunk = ProcessOutputDrain::drain($process, $logHandle);
                    if ($chunk !== '') {
                        yield $chunk;
                    }
                    // In async mode Symfony only enforces the timeout when asked, so a hung run would
                    // otherwise never time out.
                    try {
                        $process->checkTimeout();
                    } catch (ProcessTimedOutException $e) {
                        // Not a suppression: the timeout is classified below, reported in the closing
                        // banner and re-thrown AFTER the run row is closed. Kill the child now so its
                        // tail can be flushed.
                        $process->stop(0);
                        $timedOut = true;
                        break;
                    }
                    usleep(ProcessOutputDrain::POLL_MICROSECONDS);
                }
                // Flush whatever arrived after the last read inside the loop (and after a kill).
                $tail = ProcessOutputDrain::drain($process, $logHandle);
                if ($tail !== '') {
                    yield $tail;
                }

                // Exit-code classification: 0 (all passed) and 1 (ran to completion, some tests
                // failed) both mean Behat itself did its job - authoritative per-scenario pass/fail
                // lives in the DB rows written by DatabaseFormatter. Anything else is a crash.
                $uidLine = RunLifecycle::runUidLine($runUid) . "\n";
                if ($timedOut) {
                    $workerError = 'Behat timed out after ' . $timeout . ' s and was killed';
                    $closing = "\n***** Behat TIMED OUT after " . $timeout . " s - the run was aborted and is NOT complete. *****\n" . $uidLine;
                } else {
                    $exitCode = $process->getExitCode(); // null if terminated by a signal
                    $runLog->addLine('Exit code: ' . ($exitCode ?? 'n/a (terminated)'), 1, self::LOG_SECTION);
                    if ($exitCode === 0) {
                        $closing = "\n===== Behat finished: all scenarios passed. =====\n" . $uidLine;
                    } elseif ($exitCode === 1) {
                        $closing = "\n===== Behat finished: some scenarios FAILED (see run results). =====\n" . $uidLine;
                    } else {
                        $workerError = 'Behat CRASHED with exit code ' . ($exitCode === null ? 'n/a (terminated)' : $exitCode);
                        $closing = "\n***** Behat CRASHED with exit code "
                            . ($exitCode === null ? 'n/a (terminated)' : $exitCode)
                            . " - this is NOT a normal test failure. Check the output above and the run record. *****\n" . $uidLine;
                    }
                }
                yield $closing;

                // A timeout is an abort we cannot complete, so it fails the action - but only after the
                // banner above, and the run row is finalized in the finally below before this propagates.
                if ($timedOut) {
                    throw new RuntimeException(
                        'Interactive Behat run timed out after ' . $timeout . ' s. Adjust '
                        . BdtConfig::PARALLEL_WORKER_TIMEOUT_SECONDS . ' if the selection legitimately needs longer.'
                    );
                }
            } finally {
                // OS resources first, DB-backed logging last (see closeOutRun()).
                // WHY A NESTED FINALLY AROUND THE LEASE RELEASE: the steps before it can throw (Symfony's
                // Process::stop() does when Windows refuses to kill the child), and a throw there used to skip
                // the reap while the outer finally still released the port - handing another run a port whose
                // Chrome may still be alive. The nested finally makes the release run whatever happens above
                // it; the exception itself still propagates. Released HERE, inside the run's catch, so a failing
                // release (e.g. an attached browser's stop()) is recorded as the run's error like before.
                try {
                    if ($process !== null && $process->isRunning()) {
                        $process->stop(0);
                    }
                    // Delete the generated config regardless of how the run ended. The lease-keyed
                    // filename means the next run on this session key simply overwrites it, so a leftover on
                    // a hard failure is harmless - but tidy up on the normal path.
                    if ($configPath !== null) {
                        @unlink($configPath);
                    }
                } finally {
                    // The lease gives back the browser session in its own safe order: a local browser reaps any
                    // orphaned Chrome bound to the session's profile and removes the profile dir BEFORE it
                    // unlocks the port, so the freed port cannot be reclaimed by another interactive run whose
                    // fresh interactive<port> dir would then be deleted; an attached browser closes this run's
                    // tabs BEFORE it unlocks the endpoint.
                    $lease->release();
                }
            }
        } catch (\Throwable $e) {
            // Remembered ONLY so closeOutRun() can tell a failed run (whose outcome must never be hidden)
            // from a successful one, and so the run log and error_message record the ORIGINAL message.
            // What is thrown is the same failure WITH the run UID line (RunLifecycle::withRunUid()): the
            // row exists, so every exception from here on must say which run it belongs to - an agent finds
            // the reason for a broken feature in the DB through that UID, and a generator that throws shows
            // the caller only this message, not the lines it yielded before.
            $runError = $e;
            throw $lifecycle->withRunUid($e);
        } finally {
            // Release the cross-process reservations - the browser session, and the test-user slot - no
            // matter how the run ended. WHY HERE AS WELL AS IN THE INNER FINALLY: that one is only entered once
            // Behat is about to start, but both reservations are taken earlier (the session, then the log
            // directory and file, can still throw in between). The lease release is idempotent, so on the
            // normal path this call does nothing. Releasing comes BEFORE the DB-backed close-out: freeing OS
            // resources must never wait for the database.
            //
            // WHY THE RELEASE ERROR IS CAUGHT AND NOT LEFT TO A NESTED FINALLY: a throw inside a finally
            // replaces the exception already in flight. When this safety-net release does real work, an
            // earlier step HAS failed - and letting the release error escape would hide that original failure
            // from the caller and from error_message, which is the reason the run is broken. So the release
            // error is held here: the slot release and closeOutRun() always run after it, and the release error
            // becomes the run's error only when there was none; otherwise it is logged once the row is closed.
            $leaseReleaseError = null;
            try {
                if ($lease !== null) {
                    $lease->release();
                }
            } catch (\Throwable $releaseFailure) {
                // Not a suppression: rethrown below when it is the run's only error, logged otherwise.
                $leaseReleaseError = $releaseFailure;
            }
            $releaseErrorIsTheRunError = $leaseReleaseError !== null && $runError === null;
            if ($releaseErrorIsTheRunError) {
                $runError = $leaseReleaseError;
            }
            $this->releaseReservation($slotReservation);
            $this->closeOutRun($lifecycle, $logDir, $logHandle, $processStarted, $workerError, $runError);
            if ($releaseErrorIsTheRunError) {
                throw $lifecycle->withRunUid($leaseReleaseError);
            }
            if ($leaseReleaseError !== null) {
                // DB-backed logging last and guarded (logQuietly() never throws); the original run error, already
                // in flight from the catch above, keeps propagating.
                $lifecycle->logQuietly($leaseReleaseError);
            }
        }
    }

    /**
     * Creates the lifecycle that owns this run's row.
     *
     * WHY A FACTORY METHOD: the lifecycle is the only part of the run that needs a database to start, so
     * a test can hand the action a lifecycle with a stand-in row and exercise everything that happens after
     * the row exists - the UID report, the error recording, the finalize - without one.
     */
    protected function createLifecycle(): RunLifecycle
    {
        return new RunLifecycle($this->getWorkbench(), 'BDT interactive run');
    }

    /**
     * Closes the run row on every exit path of performDeferred(): digest, finalize, then the log handle.
     *
     * WHY IT IS A FINALLY-SIDE CLOSE-OUT: the row exists from the moment the UID is yielded. Any way out
     * of the generator - normal end, crash, timeout, an exception from any later step - that skipped the
     * finalize would leave a row with no finished_on and no log, which looks exactly like a run that was
     * killed without a trace. Agents then wait for a run that has long ended.
     *
     * WHY THE DIGEST IS GUARDED SEPARATELY: it is diagnostics. A failure to build it must not stop the
     * finalize that follows, so it is a documented boundary: the failure is written to the output file
     * and the close-out goes on.
     *
     * WHY A FINALIZE FAILURE IS THROWN ONLY WHEN NOTHING ELSE FAILED: a throw from a finally block
     * replaces the exception that is already propagating, so a broken DB write at close-out would hide the
     * real reason the run failed (a timeout, a crash in an earlier step). When the run itself failed, the
     * close-out failure is logged and the original exception survives; when the run was otherwise
     * healthy, the failure is thrown, because a row that stays open must not go unnoticed.
     *
     * WHY THE LOG HANDLE IS CLOSED LAST: the digest reads the file and a close-out failure is written
     * into it; anything written after fclose() would be invisible by construction. The run row is
     * finalized AFTER the browser and port were released by the caller, because the workbench logger and
     * the DB write may be exactly what is broken, and freeing OS resources must never wait for them.
     *
     * @param resource|null $logHandle Open handle of interactive.log, or NULL if it was never opened
     * @throws RuntimeException if the finalize failed and the run itself had no other failure
     */
    private function closeOutRun(
        RunLifecycle $lifecycle,
        ?string $logDir,
        $logHandle,
        bool $processStarted,
        ?string $workerError,
        ?\Throwable $runError
    ): void {
        $finalizeError = null;
        try {
            if (is_resource($logHandle)) {
                @fflush($logHandle);
            }
            // Only a started process has an outcome to digest; a run that failed before Behat started
            // is described by the error recorded below.
            if ($processStarted && $logDir !== null) {
                try {
                    RunLogDigest::appendWorkerOutcome(
                        $lifecycle->getRunLog(),
                        $logDir,
                        self::LOG_SECTION,
                        self::LOG_FILE_NAME,
                        $workerError
                    );
                } catch (\Throwable $e) {
                    // Documented boundary: the digest is diagnostics and must never block the finalize. The
                    // cause goes to the interactive.log AND the workbench log, so it is not lost if the log
                    // file is never read.
                    $lifecycle->logQuietly($e);
                    if (is_resource($logHandle)) {
                        @fwrite($logHandle, 'DIAG close-out: run log digest failed - ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL);
                    }
                }
            }
            $lifecycle->stageRunLog($runError);
            // The failure goes into the same finalize update. A crash or timeout is no exception here
            // (the generator reports it in a banner), so $workerError must be recorded as well: a Behat
            // process that died between scenarios leaves only passed children, which the status
            // derivation alone would read as passed.
            $failure = $runError !== null ? $runError->getMessage() : ($workerError ?? '');
            $lifecycle->stageFailure($failure);
            $lifecycle->finalize();
        } catch (\Throwable $e) {
            $finalizeError = $e;
            if (is_resource($logHandle)) {
                @fwrite($logHandle, 'DIAG close-out: FAILED - ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL);
            }
        }
        if (is_resource($logHandle)) {
            @fclose($logHandle);
        }

        if ($finalizeError === null) {
            return;
        }
        if ($runError === null) {
            throw new RuntimeException(
                $lifecycle->appendRunUid('Interactive run close-out failed: ' . $finalizeError->getMessage()),
                null,
                $finalizeError
            );
        }
        // Documented boundary: the run already failed, and that failure is what the caller must see.
        try {
            $this->getWorkbench()->getLogger()->logException($finalizeError);
        } catch (\Throwable $ignored) {
            // The logger writes to the same DB that just failed; the failure is already in interactive.log.
        }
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
     * WHY DECLARED EXPLICITLY: Symfony Console rejects unknown options. All of them are optional at
     * the CLI layer - behat_config resolves via option, then app-config, then the installation-root
     * behat.yml (see resolveBehatConfig); browser selects an entry of BROWSER.DEFINITIONS (BROWSER.DEFAULT
     * when omitted); while suite/tags/feature are genuine pass-throughs a tester may combine freely and are
     * omitted from the Behat command when unset.
     *
     * WHY NO OPTION DESCRIBES A BROWSER: every browser, local or remote, is a named definition. The former
     * --chrome_path, --chrome_endpoint and --base_url were a second way of selecting a browser that
     * bypassed the definitions; a different browser is now a different definition.
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Actions\iCanBeCalledFromCLI::getCliOptions()
     */
    public function getCliOptions(): array
    {
        return [
            (new ServiceParameter($this))
                ->setName(RunOptions::BEHAT_CONFIG)
                ->setDescription('Path to the base behat.yml the generated config imports; must be in the installation root. Falls back to app-config ' . RunScope::CFG_BEHAT_CONFIG . ', then to the installation-root behat.yml, when omitted. That file is written by `Behat init`, which must have been run before this action.')
                ->setDefaultValue(''),
            (new ServiceParameter($this))
                ->setName(RunOptions::BROWSER)
                ->setDescription(RunOptions::BROWSER_DESCRIPTION)
                ->setDefaultValue(''),
            (new ServiceParameter($this))
                ->setName(RunOptions::SUITE)
                ->setDescription('Optional Behat suite name, passed through as --suite')
                ->setDefaultValue(''),
            (new ServiceParameter($this))
                ->setName(RunOptions::TAGS)
                ->setDescription('Optional Behat tag filter, passed through as --tags')
                ->setDefaultValue(''),
            (new ServiceParameter($this))
                ->setName(RunOptions::FEATURE)
                ->setDescription('Optional feature file or directory, passed through as a positional argument')
                ->setDefaultValue('')
        ];
    }

    /**
     * Writes the per-run interactive config next to the base behat.yml and returns its path.
     *
     * WHY IMPORTS THE BASE INSTEAD OF DUPLICATING IT: the generated file sits in the same
     * directory as the base config, so "imports: [<base>]" resolves relatively and %paths.base%
     * stays identical to a plain run - exactly the lane-config pattern proven in RunParallel.
     * It only ADDS the per-run overrides: the browser session's config fragment and the run identity.
     * The identity is run_uid plus lane_id ("<run_uid>_interactive<slot>", the slot being the run's
     * reserved test-user slot, independent of how the browser is attached): that makes the Behat child run in
     * ATTACH-MODE, binding to the run row this action created instead of creating one itself, exactly as
     * a RunParallel lane does. DatabaseFormatter refuses a run_uid without a lane_id on purpose, so both
     * are always written together. The lane_id also selects the test user (see
     * LaneNaming::slotToken()), so concurrent interactive runs never share a user row.
     *
     * WHY THE BROWSER PART COMES FROM THE LEASE: what goes into the Mink session and the browser node
     * (api_url, base_url, browser name, per-run values such as port and profile dir) is browser knowledge.
     * This action used to branch on the kind of browser to build it; the manager that reserved the session
     * now describes it, so a new kind of browser needs no change here.
     *
     * WHY THE LEASE NAMES THE FILE: its key is unique among concurrently running BDT instances by
     * construction (a locked port or a locked endpoint), so behat_interactive_<key>.yml can never be
     * shared by two live runs, and a later run on the same key overwrites it instead of accumulating files.
     */
    private function writeInteractiveConfig(
        string $behatConfig,
        BrowserLeaseInterface $lease,
        string $runUid,
        int $userSlot
    ): string {
        $configPath = dirname($behatConfig) . DIRECTORY_SEPARATOR . 'behat_interactive_' . $lease->getConfigFileKey() . '.yml';
        $extensions = GeneratedBehatConfig::buildExtensions(
            $lease->getConfigFragment(),
            $runUid,
            LaneNaming::interactiveLaneId($runUid, $userSlot)
        );

        return GeneratedBehatConfig::write(
            $configPath,
            $behatConfig,
            'AUTO-GENERATED interactive run config - overwritten per run. Do not edit by hand.',
            $extensions
        );
    }

    /**
     * Resolves how many interactive test-user slots exist (the size of the slot pool).
     *
     * WHY A SETTING: the number caps how many distinct interactive test users can ever exist, and how
     * many RunTest runs may be active at once. Both depend on the installation (how many agents and testers
     * run concurrently, how much user clutter is acceptable), so ops tune it without a code change.
     *
     * WHY A PRESENT BUT INVALID VALUE FAILS: a typo must never silently shrink the pool to one slot or
     * widen it to hundreds. A missing key falls back to the default, which the shipped config also sets.
     *
     * @return int Number of slots, at least 1
     * @throws RuntimeException if the configured value is not an integer >= 1
     */
    private function resolveInteractiveUserSlots(): int
    {
        $cfg = $this->getWorkbench()->getApp(BDTApp::APP_ALIAS)->getConfig();
        if (! $cfg->hasOption(BdtConfig::TEST_USER_INTERACTIVE_SLOTS)) {
            return self::DEFAULT_INTERACTIVE_USER_SLOTS;
        }
        $raw = $cfg->getOption(BdtConfig::TEST_USER_INTERACTIVE_SLOTS);
        $slots = filter_var($raw, FILTER_VALIDATE_INT);
        if ($slots === false || $slots < 1) {
            throw new RuntimeException(
                BdtConfig::TEST_USER_INTERACTIVE_SLOTS . ' must be an integer >= 1, got ' . var_export($raw, true)
            );
        }
        return $slots;
    }
}
