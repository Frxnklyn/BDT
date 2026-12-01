<?php
namespace axenox\BDT\Behat\Common;

use axenox\BDT\Exceptions\RunConstraintException;
use exface\Core\Facades\ConsoleFacade;

/**
 * Decides how RunTest and RunParallel report a request that cannot be run as asked.
 *
 * WHY ONE PLACE: both actions end on the same constraints (no scope, empty scope, unusable --browser, a
 * browser without parallel lanes). Deciding the presentation in each action would let the two drift into
 * different wording or - worse - into one of them reporting success on the command line.
 *
 * WHY THE CHANNEL DECIDES: in the web console an escaping exception is rendered as a full stack trace,
 * which buries a one-line answer the tester can act on, so a constraint becomes a plain "NOT RUN" message
 * there. On the command line it must stay an exception: exface's SymfonyCommandAdapter::execute() returns
 * Command::SUCCESS unless an exception escapes, and schedulers (CliTaskQueue) judge a run by that exit
 * code. A nightly run that executed nothing must never look green.
 *
 * Anything that is not a constraint is always re-thrown unchanged - this class never hides an error.
 */
final class RunConstraintPresenter
{
    /**
     * Returns the NOT RUN text for a constraint in the web console; re-throws everything else.
     *
     * WHY A WRAPPER AROUND present(): the channel check reads global state (PHP_SAPI), which tests cannot
     * switch; present() takes it as a boolean so both branches are testable.
     *
     * @param \Throwable  $e      What the action caught
     * @param string|null $runUid UID of the run row, NULL or '' when no row exists
     * @return string Text to show instead of the exception
     * @throws \Throwable $e itself when it is not a constraint or the action runs on the command line
     */
    public static function presentForCurrentChannel(\Throwable $e, ?string $runUid): string
    {
        return self::present($e, $runUid, ConsoleFacade::isPhpScriptRunInCli());
    }

    /**
     * Returns the NOT RUN text for a constraint outside the command line; re-throws everything else.
     *
     * WHY THE ORIGINAL IS RE-THROWN ON THE CLI: its message is what the command line printed before
     * constraints existed (including the Run UID line RunLifecycle::withRunUid() added), so scripts and
     * agents that parse it see no change.
     *
     * @param \Throwable  $e      What the action caught
     * @param string|null $runUid UID of the run row, NULL or '' when no row exists
     * @param bool        $isCli  TRUE when the action runs on the command line
     * @return string Text to show instead of the exception
     * @throws \Throwable $e itself when it is not a constraint or $isCli is TRUE
     */
    public static function present(\Throwable $e, ?string $runUid, bool $isCli): string
    {
        $constraint = self::findConstraint($e);
        if ($isCli || $constraint === null) {
            throw $e;
        }
        return "\n===== NOT RUN: " . $constraint->getMessage() . " =====\n"
            . ($runUid !== null && $runUid !== '' ? RunLifecycle::runUidLine($runUid) . "\n" : '');
    }

    /**
     * Finds a constraint anywhere in the getPrevious() chain.
     *
     * WHY THE CHAIN: once a run row exists, RunLifecycle::withRunUid() wraps every exception in a
     * RuntimeException that adds the UID line, so the outermost type no longer tells what happened.
     */
    public static function findConstraint(\Throwable $e): ?RunConstraintException
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof RunConstraintException) {
                return $current;
            }
        }
        return null;
    }
}
