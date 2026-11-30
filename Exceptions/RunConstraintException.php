<?php
namespace axenox\BDT\Exceptions;

use exface\Core\Exceptions\RuntimeException;

/**
 * The request cannot be run as asked - a constraint, not an error.
 *
 * WHY A TYPE OF ITS OWN: some outcomes of RunTest and RunParallel are not failures of the framework but
 * answers to the request: no scope was given, the scope matches nothing, the selected browser cannot run
 * parallel lanes, the --browser name is unknown or cannot be combined with other options. Thrown as plain
 * exceptions they reached the web console as a full stack trace, which buries a one-line answer the tester
 * can act on. Marking them with this type lets RunConstraintPresenter show them as a plain "NOT RUN"
 * message in the web console, while the command line still fails with a non-zero exit code (a nightly run
 * that executed nothing must never look green to a scheduler).
 *
 * WHAT IS NOT A CONSTRAINT: everything else - a broken configuration (ConfigException), an HTML-encoded
 * selector, a timeout, a Behat crash, a failed close-out or DB write. Those are errors and keep their
 * stack trace.
 *
 * Constraints may be wrapped (RunLifecycle::withRunUid() adds the run UID line), so callers detect them by
 * walking the getPrevious() chain, never by the type of the outermost exception.
 */
class RunConstraintException extends RuntimeException
{
}
