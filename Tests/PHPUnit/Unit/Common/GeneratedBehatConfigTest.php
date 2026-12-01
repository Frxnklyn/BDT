<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\Common;

use axenox\BDT\BDTApp;
use axenox\BDT\Behat\BrowserManagers\BrowserConfigFragment;
use axenox\BDT\Behat\BrowserManagers\BrowserManagerFactory;
use axenox\BDT\Behat\BrowserManagers\LocalChromeManager;
use axenox\BDT\Behat\Common\GeneratedBehatConfig;
use axenox\BDT\Behat\Common\LaneNaming;
use axenox\BDT\Behat\DatabaseFormatter\DatabaseFormatterExtension;
use axenox\BDT\Tests\PHPUnit\Unit\BrowserManagers\ScriptedRemoteChromeManager;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Yaml\Yaml;

/**
 * Pins the shared config contract so interactive and scheduled browser settings cannot drift.
 */
class GeneratedBehatConfigTest extends TestCase
{
    private const MINK = 'Behat\\MinkExtension';
    private const FORMATTER = DatabaseFormatterExtension::class;

    /**
     * Supplies the attached browser "azure-chrome" from an isolated configuration without reaching a browser.
     *
     * The workbench is a real, unstarted one; the browser definitions are set in memory on its BDT app config,
     * which replaces whatever the machine running the test has configured. The definition selects the scripted
     * remote manager, so reserveSession() attaches without a reachable browser.
     */
    private function workbench(): WorkbenchInterface
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'bdt-generated-config-unit-test',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
        $config = $workbench->getApp(BDTApp::APP_ALIAS)->getConfig();
        $config->setOption('BROWSER.DEFAULT', 'azure-chrome');
        $config->setOption('BROWSER.DEFINITIONS', [
            'azure-chrome' => [
                'manager' => ScriptedRemoteChromeManager::class,
                'config' => ['endpoint' => 'http://localhost:9405/', 'base_url' => 'http://localhost/exface/exface']
            ]
        ]);
        return $workbench;
    }

    /**
     * A local browser's fragment as LocalChromeManager builds it for a session on the given port and profile.
     *
     * WHY BUILT HERE AND NOT BY THE MANAGER: the manager's builder is private and only reachable through a
     * reservation, which cannot produce the arbitrary profile values these writer tests need (e.g. a quote in
     * the name). What the manager really puts into the fragment is pinned by LocalChromeSessionLeaseTest and
     * LocalChromeLaneSetTest; this class pins what the writer makes of it.
     */
    private function localFragment(int $port, string $userDataDirRelative): BrowserConfigFragment
    {
        return new BrowserConfigFragment(
            LocalChromeManager::buildApiUrl($port),
            null,
            'local-chrome',
            ['port' => $port, 'user_data_dir' => $userDataDirRelative]
        );
    }

    /**
     * The fragment of the attached browser selected by name (--browser azure-chrome), read from a reserved lease.
     *
     * WHY THROUGH reserveSession(): the remote manager's builder is private; a reservation is the only way an
     * action gets the fragment, so it is the way the test gets it too. The lease is released at once - the
     * fragment is immutable and stays valid.
     */
    private function remoteFragment(): BrowserConfigFragment
    {
        $manager = BrowserManagerFactory::create($this->workbench(), null, null, 'azure-chrome');
        $lease = $manager->reserveSession(sys_get_temp_dir(), sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'behat.yml');
        try {
            return $lease->getConfigFragment();
        } finally {
            $lease->release();
        }
    }

    /**
     * A local browser gets only its per-run values; the Mink base_url and the executable stay with the base
     * config and the definition.
     */
    public function testLocalBrowserWritesOnlyPortProfileAndName(): void
    {
        $extensions = GeneratedBehatConfig::buildExtensions($this->localFragment(9201, 'profile\\interactive9201'));

        $this->assertSame([
            self::MINK => [
                'sessions' => ['CHROME_DEBUG_API' => ['chrome' => ['api_url' => 'http://127.0.0.1:9201']]]
            ],
            self::FORMATTER => [
                'browser' => [
                    'name' => 'local-chrome',
                    'config' => ['port' => 9201, 'user_data_dir' => 'profile\\interactive9201']
                ]
            ]
        ], $extensions);
    }

    /**
     * A configured attached browser: only its name and an EMPTY config go into the browser node - no class,
     * no endpoint, no base_url - so the child builds exactly the definition the coordinator resolved, while
     * Mink gets the manager's application URL. The empty config is required, see the merge test below.
     */
    public function testAttachedBrowserFromConfigWritesOnlyItsNameAnEmptyConfigAndNoManager(): void
    {
        $extensions = GeneratedBehatConfig::buildExtensions($this->remoteFragment());

        $this->assertSame(['name' => 'azure-chrome', 'config' => []], $extensions[self::FORMATTER]['browser']);
        $this->assertArrayNotHasKey('manager', $extensions[self::FORMATTER]['browser']);
        $this->assertSame('http://localhost:9405', $extensions[self::MINK]['sessions']['CHROME_DEBUG_API']['chrome']['api_url']);
        $this->assertSame('http://localhost/exface/exface/', $extensions[self::MINK]['base_url']);
        $this->assertArrayNotHasKey('run_uid', $extensions[self::FORMATTER]);
        $this->assertArrayNotHasKey('lane_id', $extensions[self::FORMATTER]);
    }

    /**
     * The complete attached-browser extensions, key order included: building them from the manager's fragment
     * must give exactly what the manager-based builder wrote (sessions before base_url, browser before
     * run_uid and lane_id), so the generated YAML does not change.
     */
    public function testAttachedBrowserExtensionsKeepTheirExactShape(): void
    {
        $extensions = GeneratedBehatConfig::buildExtensions(
            $this->remoteFragment(), 'run-uid', 'run-uid_interactive1'
        );

        $this->assertSame([
            self::MINK => [
                'sessions' => ['CHROME_DEBUG_API' => ['chrome' => ['api_url' => 'http://localhost:9405']]],
                'base_url' => 'http://localhost/exface/exface/'
            ],
            self::FORMATTER => [
                'browser' => ['name' => 'azure-chrome', 'config' => []],
                'run_uid' => 'run-uid',
                'lane_id' => 'run-uid_interactive1'
            ]
        ], $extensions);
    }

    /**
     * The generated attached-browser node, after the YAML round trip, merged over the shipped BaseConfig.yml
     * the way Behat merges imports: one Processor run over the extension's configuration tree with the base
     * config first. The base config's per-run defaults (port, user_data_dir) must not survive - an attached
     * manager rejects them as unknown settings ('No setter method found for UXON property "port"').
     *
     * The resolved settings are checked too: the remote manager is selected by its name alone and receives
     * no settings at all.
     */
    public function testGeneratedAttachedBrowserNodeReplacesTheBaseConfigsPerRunDefaults(): void
    {
        $baseFile = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'Behat' . DIRECTORY_SEPARATOR . 'BaseConfig.yml';
        $base = Yaml::parseFile($baseFile)['default']['extensions'][self::FORMATTER];
        $this->assertNotEmpty($base['browser']['config'], 'The test needs base defaults that could survive the merge');

        $path = tempnam(sys_get_temp_dir(), 'bdt_config_');
        $this->assertNotFalse($path);
        try {
            GeneratedBehatConfig::write($path, $baseFile, 'merge test', GeneratedBehatConfig::buildExtensions($this->remoteFragment(), 'run-uid', 'run-uid_interactive1'));
            $generated = Yaml::parse((string) file_get_contents($path))['default']['extensions'][self::FORMATTER];
        } finally {
            unlink($path);
        }

        $tree = new TreeBuilder('database_formatter');
        (new DatabaseFormatterExtension())->configure($tree->getRootNode());
        $merged = (new Processor())->process($tree->buildTree(), [$base, $generated]);

        $this->assertSame([], $merged['browser']['config']);
        $this->assertSame('azure-chrome', $merged['browser']['name']);
        [$manager, $config, , $name] = DatabaseFormatterExtension::resolveBrowserSettings($merged);
        $this->assertNull($manager);
        $this->assertSame([], $config);
        $this->assertSame('azure-chrome', $name);
    }

    /**
     * Detects serialization changes that would alter lane identities or Windows paths after parsing.
     */
    public function testLaneConfigRoundTripPreservesAllValues(): void
    {
        $profile = "data\\axenox\\BDT\\chrome_profiles\\run's-id_lane2";
        $extensions = GeneratedBehatConfig::buildExtensions(
            $this->localFragment(9252, $profile), 'run-uid', 'run-uid_lane2'
        );
        $expected = [
            'imports' => ['Custom Behat.yml'],
            'default' => ['extensions' => [
                self::MINK => [
                    'sessions' => ['CHROME_DEBUG_API' => ['chrome' => ['api_url' => 'http://127.0.0.1:9252']]]
                ],
                DatabaseFormatterExtension::class => [
                    'browser' => ['name' => 'local-chrome', 'config' => ['port' => 9252, 'user_data_dir' => $profile]],
                    'run_uid' => 'run-uid',
                    'lane_id' => 'run-uid_lane2'
                ]
            ]]
        ];
        $path = tempnam(sys_get_temp_dir(), 'bdt_config_');
        $this->assertNotFalse($path);
        try {
            $header = 'AUTO-GENERATED lane config - overwritten every run. Do not edit by hand.';
            $this->assertSame($path, GeneratedBehatConfig::write($path, 'Custom Behat.yml', $header, $extensions));
            $yaml = file_get_contents($path);
            $this->assertStringStartsWith('# ' . $header . "\n", $yaml);
            $this->assertSame($expected, Yaml::parse($yaml));
        } finally {
            unlink($path);
        }
    }

    /**
     * Ensures each attach-mode identity is emitted only when that parameter was supplied.
     */
    public function testRunAndLaneIdentitiesAreIndependentlyOptional(): void
    {
        $runOnly = GeneratedBehatConfig::buildExtensions($this->localFragment(9252, 'profile'), 'run-uid');
        $laneOnly = GeneratedBehatConfig::buildExtensions($this->localFragment(9252, 'profile'), null, 'lane2');

        $this->assertSame('run-uid', $runOnly[DatabaseFormatterExtension::class]['run_uid']);
        $this->assertArrayNotHasKey('lane_id', $runOnly[DatabaseFormatterExtension::class]);
        $this->assertSame('lane2', $laneOnly[DatabaseFormatterExtension::class]['lane_id']);
        $this->assertArrayNotHasKey('run_uid', $laneOnly[DatabaseFormatterExtension::class]);
    }

    /**
     * A RunTest run is an attach-mode child: run_uid and lane_id are always written together, under the
     * same extension key the base behat.yml uses (no leading backslash), so the keys merge textually.
     */
    public function testInteractiveRunWritesRunAndLaneIdentityUnderTheBaseConfigKey(): void
    {
        $extensions = GeneratedBehatConfig::buildExtensions(
            $this->localFragment(9201, 'profile\\interactive9201'), 'run-uid', LaneNaming::interactiveLaneId('run-uid', 3)
        );

        $this->assertArrayHasKey(DatabaseFormatterExtension::class, $extensions);
        $this->assertArrayNotHasKey('\\' . DatabaseFormatterExtension::class, $extensions);
        $this->assertSame('run-uid', $extensions[DatabaseFormatterExtension::class]['run_uid']);
        $this->assertSame('run-uid_interactive3', $extensions[DatabaseFormatterExtension::class]['lane_id']);
    }

    /**
     * Without a reserved slot the lane_id would not separate concurrent runs, so it is refused.
     */
    public function testInteractiveLaneIdRequiresASlot(): void
    {
        $this->expectException(\exface\Core\Exceptions\RuntimeException::class);
        LaneNaming::interactiveLaneId('run-uid', 0);
    }

    /**
     * Keeps interactive headers, imports and extension values unchanged through the shared writer.
     */
    public function testInteractiveConfigRoundTripPreservesAllValues(): void
    {
        $extensions = GeneratedBehatConfig::buildExtensions($this->localFragment(9201, 'profile\\interactive9201'));
        $path = tempnam(sys_get_temp_dir(), 'bdt_config_');
        $this->assertNotFalse($path);
        try {
            $header = 'AUTO-GENERATED interactive run config - overwritten per run. Do not edit by hand.';
            GeneratedBehatConfig::write($path, __DIR__ . DIRECTORY_SEPARATOR . 'Behat.yml', $header, $extensions);
            $yaml = file_get_contents($path);
            $this->assertStringStartsWith('# ' . $header . "\n", $yaml);
            $this->assertSame([
                'imports' => ['Behat.yml'],
                'default' => ['extensions' => $extensions]
            ], Yaml::parse($yaml));
        } finally {
            unlink($path);
        }
    }
}
