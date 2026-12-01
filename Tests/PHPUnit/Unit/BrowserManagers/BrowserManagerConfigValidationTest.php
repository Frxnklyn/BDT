<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\BrowserManagers;

use axenox\BDT\Behat\BrowserManagers\LocalChromeManager;
use axenox\BDT\Behat\BrowserManagers\RemoteChromeManager;
use axenox\BDT\Exceptions\ConfigException;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\UxonMapError;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\TestCase;

/**
 * Covers configuration validation of the managers, which runs before any process or network access.
 *
 * WHY: a misconfigured run must fail at startup with one message naming every missing key, instead of
 * surfacing one key at a time or as an obscure error in the middle of a run.
 */
class BrowserManagerConfigValidationTest extends TestCase
{
    private function remote(array $config): RemoteChromeManager
    {
        $manager = new RemoteChromeManager($this->createStub(WorkbenchInterface::class));
        $manager->importUxonObject(new UxonObject($config));
        return $manager;
    }

    private function local(array $config): LocalChromeManager
    {
        $manager = new LocalChromeManager($this->createStub(WorkbenchInterface::class));
        $manager->importUxonObject(new UxonObject($config));
        return $manager;
    }

    public function testRemoteWithoutAnyKeyNamesBothMissingKeysInOneException(): void
    {
        $manager = $this->remote([]);

        try {
            $manager->validateConfig();
            $this->fail('Expected a ConfigException');
        } catch (ConfigException $e) {
            $this->assertStringContainsString('endpoint', $e->getMessage());
            $this->assertStringContainsString('base_url', $e->getMessage());
        }
    }

    public function testRemoteWithoutBaseUrlNamesOnlyBaseUrl(): void
    {
        $manager = $this->remote(['endpoint' => 'http://bdt-chrome.internal:9222']);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageMatches('/base_url/');
        $manager->validateConfig();
    }

    public function testRemoteWithEmptyValuesCountsThemAsMissing(): void
    {
        $manager = $this->remote(['endpoint' => '', 'base_url' => '']);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageMatches('/endpoint, base_url/');
        $manager->validateConfig();
    }

    public function testCompleteRemoteConfigPassesAndNormalizesUrls(): void
    {
        $manager = $this->remote([
            'endpoint' => 'http://Bdt-Chrome.internal:9222/',
            'base_url' => 'http://app-under-test.internal'
        ]);

        $manager->validateConfig();
        $this->assertSame('http://bdt-chrome.internal:9222', $manager->getApiUrl());
        $this->assertSame('http://app-under-test.internal/', $manager->getBaseUrl());
    }

    public function testLocalWithoutExecutableIsRejected(): void
    {
        $manager = $this->local(['headless' => true]);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageMatches('/executable/');
        $manager->validateConfig();
    }

    public function testLocalWithExecutablePasses(): void
    {
        $manager = $this->local(['executable' => 'chrome.exe']);

        $manager->validateConfig();
        $this->assertSame('http://127.0.0.1:9222', $manager->getApiUrl());
    }

    /**
     * A lane set describes the browser mode and the lane band without any driver port, while the normal
     * description retains its existing port behavior.
     */
    public function testLocalLaneDescriptionOmitsPortWithoutChangingNormalDescription(): void
    {
        $coordinator = $this->local(['executable' => 'chrome.exe', 'headless' => true]);
        $lane = $this->local(['executable' => 'chrome.exe', 'headless' => true, 'port' => 9251]);
        // No bdt_parallel.yml next to this path, so the configured (default) scheduled band applies.
        $behatConfig = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bdt_no_override_' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR . 'behat.yml';

        $this->assertSame('local Chrome, headless, lanes on ports 9251-9300', $coordinator->openLaneSet(sys_get_temp_dir(), $behatConfig, 'run-uid')->describe());
        $this->assertSame('local Chrome, headless, lanes on ports 9251-9300', $lane->openLaneSet(sys_get_temp_dir(), $behatConfig, 'run-uid')->describe());
        $this->assertSame('local Chrome, headless, port 9222', $coordinator->describe());
        $this->assertSame('local Chrome, headless, port 9251', $lane->describe());
    }

    public function testUnknownPropertyOnRemoteManagerFails(): void
    {
        $this->expectException(UxonMapError::class);
        $this->remote(['endpoint' => 'http://host:9222', 'no_such_property' => 1]);
    }

    public function testUnknownPropertyOnLocalManagerFails(): void
    {
        $this->expectException(UxonMapError::class);
        $this->local(['executable' => 'chrome.exe', 'endpoint' => 'http://host:9222']);
    }
}
