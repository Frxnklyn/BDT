<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\Common;

use axenox\BDT\Behat\Common\RunConstraintPresenter;
use axenox\BDT\Behat\Common\RunLifecycle;
use axenox\BDT\Behat\Common\RunScope;
use axenox\BDT\Exceptions\ConfigException;
use axenox\BDT\Exceptions\RunConstraintException;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\DataSheets\DataColumnInterface;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\TestCase;

/**
 * Pins how both run actions report a request that cannot be run as asked.
 *
 * WHY: in the web console a constraint must be a plain NOT RUN message instead of a stack trace, while on the
 * command line it must still escape - exface returns exit code 0 unless an exception escapes, and a scheduler
 * would then show a run that executed nothing as green. Errors must never be turned into messages.
 */
class RunConstraintPresenterTest extends TestCase
{
    private const UID = '0xtestrun';

    public function testWebConsoleShowsAConstraintAsNotRunWithTheRunUid(): void
    {
        $text = RunConstraintPresenter::present(new RunConstraintException(RunScope::EMPTY_SCOPE_MESSAGE), self::UID, false);

        $this->assertSame("\n===== NOT RUN: " . RunScope::EMPTY_SCOPE_MESSAGE . " =====\nRun UID: " . self::UID . "\n", $text);
    }

    /**
     * Before the run row exists there is no UID line - neither for NULL nor for the '' of an unopened lifecycle.
     */
    public function testWebConsoleOmitsTheRunUidLineWithoutARunRow(): void
    {
        $constraint = new RunConstraintException(RunScope::NO_SCOPE_MESSAGE);
        $expected = "\n===== NOT RUN: " . RunScope::NO_SCOPE_MESSAGE . " =====\n";

        $this->assertSame($expected, RunConstraintPresenter::present($constraint, null, false));
        $this->assertSame($expected, RunConstraintPresenter::present($constraint, '', false));
    }

    public function testCommandLineRethrowsTheConstraintUnchanged(): void
    {
        $constraint = new RunConstraintException(RunScope::NO_SCOPE_MESSAGE);

        try {
            RunConstraintPresenter::present($constraint, null, true);
            $this->fail('A constraint must escape on the command line.');
        } catch (RunConstraintException $e) {
            $this->assertSame($constraint, $e);
        }
    }

    /**
     * Errors are never turned into a message, not even in the web console.
     */
    public function testAnErrorIsRethrownInTheWebConsole(): void
    {
        $error = new ConfigException('BROWSER.DEFAULT is not set.');

        try {
            RunConstraintPresenter::present($error, self::UID, false);
            $this->fail('An error must escape.');
        } catch (ConfigException $e) {
            $this->assertSame($error, $e);
        }
    }

    /**
     * After the run row exists, RunLifecycle::withRunUid() wraps the constraint; it is still found, the NOT RUN
     * text shows the plain message, and the command line gets the wrapper with its UID line as before.
     */
    public function testAConstraintWrappedByWithRunUidIsDetected(): void
    {
        $lifecycle = $this->openedLifecycle();
        $wrapped = $lifecycle->withRunUid(new RunConstraintException(RunScope::EMPTY_SCOPE_MESSAGE));

        $this->assertNotInstanceOf(RunConstraintException::class, $wrapped);
        $this->assertInstanceOf(RunConstraintException::class, RunConstraintPresenter::findConstraint($wrapped));
        $this->assertSame(
            "\n===== NOT RUN: " . RunScope::EMPTY_SCOPE_MESSAGE . " =====\nRun UID: " . self::UID . "\n",
            RunConstraintPresenter::present($wrapped, $lifecycle->getRunUid(), false)
        );
        try {
            RunConstraintPresenter::present($wrapped, $lifecycle->getRunUid(), true);
            $this->fail('A wrapped constraint must escape on the command line.');
        } catch (RuntimeException $e) {
            $this->assertSame($wrapped, $e);
            $this->assertSame(RunScope::EMPTY_SCOPE_MESSAGE . "\nRun UID: " . self::UID, $e->getMessage());
        }
    }

    public function testFindConstraintReturnsNullForAPlainError(): void
    {
        $this->assertNull(RunConstraintPresenter::findConstraint(new RuntimeException('x', null, new \RuntimeException('y'))));
    }

    /**
     * A lifecycle whose run row is a stand-in, opened under a known UID.
     */
    private function openedLifecycle(): RunLifecycle
    {
        $workbench = $this->createStub(WorkbenchInterface::class);
        $uidColumn = $this->createStub(DataColumnInterface::class);
        $uidColumn->method('getValue')->willReturn(self::UID);
        $sheet = $this->createStub(DataSheetInterface::class);
        $sheet->method('getUidColumn')->willReturn($uidColumn);
        $lifecycle = new class($workbench, 'BDT test run', $sheet) extends RunLifecycle {
            public function __construct(WorkbenchInterface $workbench, string $title, private DataSheetInterface $stub)
            {
                parent::__construct($workbench, $title);
            }

            protected function createRunSheet(string $behatCommand): DataSheetInterface
            {
                return $this->stub;
            }
        };
        $lifecycle->open('vendor/bin/action axenox.BDT:RunTest --tags=@absent');
        return $lifecycle;
    }
}
