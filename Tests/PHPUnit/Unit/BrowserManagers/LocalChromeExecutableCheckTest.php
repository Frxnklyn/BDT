<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\BrowserManagers;

use axenox\BDT\Behat\BrowserManagers\LocalChromeManager;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\TestCase;

/**
 * Protects the up-front executable check of the local browser without starting browsers or lanes.
 *
 * WHY HERE: the check moved from RunParallel (validateCoordinatorExecutable()) into LocalChromeManager, where
 * RunParallel reaches it through validateForLanes() and RunTest through reserveSession(). The path cases are
 * the ones RunParallel's check was tested with; the reserveSession() case pins that RunTest now refuses a bad
 * path before any port is reserved.
 */
class LocalChromeExecutableCheckTest extends TestCase
{
    /**
     * A local manager configured with the given executable; the workbench is a stub because the check reads
     * nothing else.
     */
    private function manager(?string $executable): LocalChromeManager
    {
        $manager = new LocalChromeManager($this->createStub(WorkbenchInterface::class));
        if ($executable !== null) {
            $manager->importUxonObject(new UxonObject(['executable' => $executable]));
        }
        return $manager;
    }

    /**
     * Absolute paths must not be resolved against the installation root.
     */
    public function testAbsoluteExistingFilePasses(): void
    {
        $this->manager(__FILE__)->validateForLanes(dirname(__DIR__));
        $this->addToAssertionCount(1);
    }

    /**
     * Relative paths must resolve against the installation root, not the test process directory.
     */
    public function testRelativeExistingFileUsesInstallationRoot(): void
    {
        $this->manager(basename(__FILE__))->validateForLanes(__DIR__);
        $this->addToAssertionCount(1);
    }

    /**
     * A missing file must fail before any lane or run record is created.
     */
    public function testMissingExecutableFails(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Browser executable is not a file');
        $this->manager('missing-browser.exe')->validateForLanes(__DIR__);
    }

    /**
     * A directory is not a browser executable even when it exists.
     */
    public function testDirectoryFails(): void
    {
        $this->expectException(RuntimeException::class);
        $this->manager(__DIR__)->validateForLanes(__DIR__);
    }

    /**
     * A manager without an executable must not pass the check by returning none.
     */
    public function testNullExecutableFails(): void
    {
        $this->expectException(RuntimeException::class);
        $this->manager(null)->validateForLanes(__DIR__);
    }

    /**
     * RunTest's reservation runs the same check first: a missing executable is refused with the same message
     * before a port, a profile dir or a sweep is touched. Working dir and installation path are a dir that
     * does not exist; a port lock or a profile dir would have created it.
     */
    public function testReserveSessionRefusesAMissingExecutableBeforeReservingAnything(): void
    {
        $workingDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bdt_no_such_dir_' . bin2hex(random_bytes(6));
        $workbench = $this->createStub(WorkbenchInterface::class);
        $workbench->method('getInstallationPath')->willReturn($workingDir);
        $manager = new LocalChromeManager($workbench);
        $manager->importUxonObject(new UxonObject(['executable' => 'missing-browser.exe']));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Browser executable is not a file: \'missing-browser.exe\'');
        try {
            $manager->reserveSession($workingDir, $workingDir . DIRECTORY_SEPARATOR . 'behat.yml');
        } finally {
            $this->assertDirectoryDoesNotExist($workingDir);
        }
    }
}
