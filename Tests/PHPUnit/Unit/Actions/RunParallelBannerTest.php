<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\Actions;

use axenox\BDT\Actions\RunParallel;
use axenox\BDT\Behat\BrowserManagers\LocalChromeManager;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\TestCase;

/**
 * Keeps the coordinator banner aligned with the actual scheduled lane range.
 *
 * WHY THROUGH A LANE SET: RunParallel no longer resolves the band itself; its banner prints whatever the run's
 * lane set describes. The test therefore opens a real lane set next to a project override, exactly as
 * runCoordinator() does, and checks the line the banner shows.
 */
class RunParallelBannerTest extends TestCase
{
    /**
     * The banner must use the resolved override band instead of the manager's default driver port.
     */
    public function testBannerShowsResolvedLaneRangeWithoutCoordinatorPort(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bdt_banner_' . bin2hex(random_bytes(6));
        mkdir($root, 0777, true);
        $behatConfig = $root . DIRECTORY_SEPARATOR . 'behat.yml';
        file_put_contents($root . DIRECTORY_SEPARATOR . 'bdt_parallel.yml', "port_band: '9401-9410'\n");
        try {
            $manager = new LocalChromeManager($this->createStub(WorkbenchInterface::class));
            $manager->importUxonObject(new UxonObject(['executable' => 'chrome.exe', 'headless' => true, 'port' => 9999]));
            $laneSet = $manager->openLaneSet($root, $behatConfig, 'run-uid');
            $action = (new \ReflectionClass(RunParallel::class))->newInstanceWithoutConstructor();
            $property = new \ReflectionProperty(RunParallel::class, 'coordinatorManager');
            $property->setValue($action, $manager);
            $method = new \ReflectionMethod(RunParallel::class, 'buildStartupBanner');

            $banner = $method->invoke($action, 1, 2, 1, $laneSet->describe());
        } finally {
            @unlink($root . DIRECTORY_SEPARATOR . 'bdt_parallel.yml');
            @rmdir($root);
        }

        $this->assertStringContainsString("\nBrowser:  local Chrome, headless, lanes on ports 9401-9410\n", $banner);
        $this->assertStringNotContainsString('port 9222', $banner);
        $this->assertStringNotContainsString('port 9999', $banner);
    }
}
