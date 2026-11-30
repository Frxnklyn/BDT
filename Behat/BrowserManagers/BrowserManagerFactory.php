<?php
namespace axenox\BDT\Behat\BrowserManagers;

use axenox\BDT\BDTApp;
use axenox\BDT\Exceptions\ConfigException;
use axenox\BDT\Exceptions\RunConstraintException;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\OutOfBoundsException;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Factories\ConfigurationFactory;
use exface\Core\Interfaces\AppInterface;
use exface\Core\Interfaces\ConfigurationInterface;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * Creates, validates and holds the process-wide browser manager.
 *
 * WHY IT EXISTS: formatter, browser context and run actions must share ONE manager (one browser
 * lifecycle) without knowing its concrete class, and a manager must never be handed out unvalidated.
 * The factory is the only place that turns configuration into a manager.
 *
 * CONFIGURATION: the app-config key BROWSER.DEFINITIONS holds named browsers. Each entry is
 * { "manager": <class>, "config": <that class's UXON> } - the same pattern as the metamodel connector
 * (METAMODEL.CONNECTOR / METAMODEL.CONNECTOR_CONFIG); the name never implies the class. BROWSER.DEFAULT
 * names the entry used when a run does not select one with --browser. Only the selected entry is read,
 * validated and instantiated - an unselected, half-written entry cannot break a run that does not use it.
 * An explicit manager class (RunTest's --chrome_endpoint) selects no entry at all: it is an ad-hoc browser
 * built from the runtime overrides alone, with no name.
 * Settings the class does not understand fail loudly with the UxonMapError thrown by the UXON import -
 * the factory never catches it.
 *
 * WHY A WRONG --browser IS A CONSTRAINT BUT A WRONG BROWSER.DEFAULT AN ERROR: the name given with
 * --browser is a request; an unknown one is answered with the list of valid names (RunConstraintException).
 * BROWSER.DEFAULT and the definitions are operator configuration; a broken one is a ConfigException naming
 * the key to fix.
 *
 * CONFIG LAYERS AND THE LEGACY PATH: core merges the shipped app, installation and user configs option by
 * option (a higher scope replaces a whole option, so an installation that overrides BROWSER.DEFINITIONS
 * must list every browser it uses). hasOption() with INSTALLATION or USER scope checks presence in that
 * particular file. We use those checks to distinguish an operator's choice from the shipped defaults:
 * BROWSER.DEFAULT or BROWSER.DEFINITIONS in a higher scope selects the definitions; otherwise any legacy
 * key there (BROWSER.MANAGER, BROWSER.MANAGER_CONFIG, REMOTE.*, PARALLEL.CHROME_* and PARALLEL.PORT_BAND_*)
 * keeps the pre-definitions behaviour exactly, with one deprecation warning per process; otherwise the
 * shipped definitions apply. On the legacy path the shipped default definition stands in for the former
 * shipped BROWSER.MANAGER / BROWSER.MANAGER_CONFIG when it is a LocalChromeManager; if a higher scope
 * replaced BROWSER.MANAGER_CONFIG, ConfigurationFactory loads the packaged file separately to recover those
 * local defaults. A remote manager never imports local defaults.
 *
 * LIFECYCLE: the DatabaseFormatter constructor calls initInstance() once per Behat process; everything
 * else retrieves the manager with getInstance(). RunTest and RunParallel call create() for a
 * short-lived coordinator manager that is not the shared instance; the browser name it resolved is
 * written into the generated Behat config, so the child never re-decides it. The manager's start() and
 * stop() are NOT called here.
 */
class BrowserManagerFactory
{
    /**
     * Allowed browser names. Lower-case letters, digits, "_" and "-" only, so a name is always a bare value
     * of the recorded rerun command (see RerunCommandPolicy) and a valid file-name fragment.
     */
    public const BROWSER_NAME_PATTERN = '/^[a-z0-9][a-z0-9_-]*$/D';

    private const CFG_DEFAULT = 'BROWSER.DEFAULT';
    private const CFG_DEFINITIONS = 'BROWSER.DEFINITIONS';
    private const CFG_MANAGER = 'BROWSER.MANAGER';
    private const CFG_MANAGER_CONFIG = 'BROWSER.MANAGER_CONFIG';
    private const CFG_LEGACY_ENDPOINT = 'REMOTE.CHROME_ENDPOINT';
    private const CFG_LEGACY_BASE_URL = 'REMOTE.BASE_URL';
    // Legacy keys that carry browser SETTINGS (as opposed to the legacy class selector pair). Only these
    // switch the legacy path to the endpoint/local selection rule.
    private const LEGACY_SETTING_KEYS = [
        self::CFG_LEGACY_ENDPOINT,
        self::CFG_LEGACY_BASE_URL,
        'PARALLEL.CHROME_PATH',
        'PARALLEL.CHROME_HEADLESS',
        'PARALLEL.PORT_BAND_INTERACTIVE',
        'PARALLEL.PORT_BAND_SCHEDULED'
    ];
    private const LEGACY_KEYS = [
        self::CFG_MANAGER,
        self::CFG_MANAGER_CONFIG,
        ...self::LEGACY_SETTING_KEYS
    ];

    private static ?BrowserManagerInterface $instance = null;
    private static bool $legacyWarningLogged = false;

    /**
     * Builds a validated manager from app configuration plus runtime overrides.
     *
     * WHY OVERRIDES WIN: the app config supplies installation-wide defaults, while the per-run values
     * (port, profile directory, endpoint) are only known at run time and must replace them.
     *
     * WHY AN EXPLICIT CLASS GETS NO DEFINITION (definitions path): a forced class (RunTest forces
     * RemoteChromeManager via --chrome_endpoint) is an ad-hoc browser defined only by the runtime overrides.
     * No definition is read, validated or applied - not even when its manager happens to be the same class -
     * so a broken BROWSER.DEFAULT cannot block such a run, and the manager gets no name because no definition
     * is what ran. On the legacy path an explicit class keeps the former rules.
     *
     * @param string|null $managerClass Forces a class (RunTest's --chrome_endpoint); NULL lets the configuration decide
     * @param string|null $browserName  Entry of BROWSER.DEFINITIONS (--browser); NULL means BROWSER.DEFAULT
     * @throws ConfigException if the configuration is broken or the selected class is not a concrete AbstractBrowserManager subclass
     * @throws RunConstraintException if $browserName is unknown, invalid or not available on the legacy path
     * @throws RuntimeException if both $managerClass and $browserName are given on the definitions path (a caller bug)
     */
    public static function create(
        WorkbenchInterface $workbench,
        ?UxonObject $runtimeOverrides = null,
        ?string $managerClass = null,
        ?string $browserName = null
    ): BrowserManagerInterface {
        $runtimeOverrides = $runtimeOverrides ?? new UxonObject();
        $appConfig = $workbench->getApp(BDTApp::APP_ALIAS)->getConfig();
        $selection = self::select($appConfig, $runtimeOverrides, $managerClass, $browserName);
        $resolvedClass = $selection['class'];

        if ($selection['legacy'] !== null) {
            $baseConfig = self::readLegacyPathConfig($workbench, $appConfig, $resolvedClass, $selection['legacy']);
            self::warnAboutLegacyKeys($workbench, $selection['legacy']['keys']);
        } else {
            $baseConfig = $selection['config'];
        }

        $manager = new $resolvedClass($workbench, $selection['name']);
        $manager->importUxonObject($baseConfig->extend($runtimeOverrides));
        $manager->validateConfig();
        return $manager;
    }

    /**
     * Tells which manager class create() would instantiate, without building or validating the manager.
     *
     * WHY PUBLIC: RunTest must decide which CLI values belong to the manager BEFORE it can create it
     * (--base_url is a setting of an attached browser, but only the Mink base_url for a local one), and
     * building the manager first would fail validation or reject the value as an unknown setting. This
     * is a thin wrapper over the single private selection rule, so there is still only one place that
     * decides. It also lets RunTest refuse an unknown --browser at handle() time.
     *
     * @param string|null $browserName Entry of BROWSER.DEFINITIONS (--browser); NULL means BROWSER.DEFAULT
     * @throws ConfigException if the configuration is broken or the selected class is not a concrete AbstractBrowserManager subclass
     * @throws RunConstraintException if $browserName is unknown, invalid or not available on the legacy path
     */
    public static function resolveClass(
        WorkbenchInterface $workbench,
        ?UxonObject $runtimeOverrides = null,
        ?string $managerClass = null,
        ?string $browserName = null
    ): string {
        $appConfig = $workbench->getApp(BDTApp::APP_ALIAS)->getConfig();
        return self::select($appConfig, $runtimeOverrides ?? new UxonObject(), $managerClass, $browserName)['class'];
    }

    /**
     * Lists the names of all configured browsers, for messages that tell the operator what to choose from.
     *
     * WHY IT READS ONLY THE KEYS: listing must not validate (or fail on) a definition nobody selected.
     *
     * @return string[]
     */
    public static function listBrowserNames(WorkbenchInterface $workbench): array
    {
        return array_map('strval', array_keys(self::readDefinitions($workbench->getApp(BDTApp::APP_ALIAS)->getConfig())));
    }

    /**
     * Lists the configured browsers whose manager supports parallel lanes, so RunParallel can suggest them.
     *
     * WHY is_subclass_of() AND NOT AN INSTANCE: instantiating would import and validate every definition,
     * which is exactly what an unselected definition must never be subjected to; the capability is a
     * property of the class. A definition without a usable class simply is not listed.
     *
     * @return string[]
     */
    public static function listParallelBrowserNames(WorkbenchInterface $workbench): array
    {
        $names = [];
        foreach (self::readDefinitions($workbench->getApp(BDTApp::APP_ALIAS)->getConfig()) as $name => $definition) {
            $class = is_array($definition) && is_string($definition['manager'] ?? null) ? ltrim($definition['manager'], '\\') : '';
            if ($class !== '' && is_subclass_of($class, SupportsParallelLanesInterface::class, true)) {
                $names[] = (string) $name;
            }
        }
        return $names;
    }

    /**
     * Names the place a browser setting comes from, for error messages of the run actions.
     *
     * WHY HERE: only the factory knows how settings are addressed - "BROWSER.DEFINITIONS.<name>.config
     * <setting>" for a named browser, the legacy keys otherwise. The messages used to hard-code
     * "BROWSER.MANAGER_CONFIG", which sent the operator to a key that is no longer read.
     *
     * @param string|null $browserName The manager's browser name (see BrowserManagerInterface::getBrowserName())
     * @param string      $setting     UXON property of the manager, e.g. "port_band_interactive"
     */
    public static function describeSetting(?string $browserName, string $setting): string
    {
        return $browserName === null
            ? 'the legacy browser settings (' . $setting . ')'
            : self::CFG_DEFINITIONS . '.' . $browserName . '.config ' . $setting;
    }

    /**
     * Chooses the manager class and the configuration it starts from - the single place that decides.
     *
     * WHY ONE METHOD: the choice used to be made by the DatabaseFormatter (an "endpoint" check) while
     * the factory defaulted separately, so two places had to agree. create() and resolveClass() both
     * go through here, so the coordinator and the class check can never disagree.
     *
     * Order: definitions (BROWSER.DEFAULT / BROWSER.DEFINITIONS in a higher scope, or no legacy key at all)
     * select the named entry; otherwise the legacy keys decide exactly as before the definitions existed.
     * On the definitions path an explicit class selects an ad-hoc browser without reading any definition
     * (see selectAdHoc()); on the legacy path it wins over the configured class as before.
     *
     * @return array{class: string, name: ?string, config: ?UxonObject, legacy: ?array}
     * @throws ConfigException
     * @throws RunConstraintException
     */
    private static function select(
        ConfigurationInterface $appConfig,
        UxonObject $overrides,
        ?string $explicitClass,
        ?string $browserName
    ): array {
        [$hasDefinitionKeys, $legacyKeys, $hasManagerOverride, $hasManagerConfigOverride] = self::readHigherScopeSettings($appConfig);

        if (! $hasDefinitionKeys && $legacyKeys !== []) {
            if ($browserName !== null) {
                throw new RunConstraintException(
                    'Named browsers (--browser) are not available because this installation configures the browser with legacy keys ('
                    . implode(', ', $legacyKeys) . '). Move them to ' . self::CFG_DEFAULT . ' / ' . self::CFG_DEFINITIONS . '.'
                );
            }
            $settingKeys = array_values(array_intersect($legacyKeys, self::LEGACY_SETTING_KEYS));
            $configuredClass = self::readConfiguredManagerClass($appConfig);
            $useLegacyRule = $settingKeys !== [] && (! $hasManagerOverride || $configuredClass === null);
            $class = self::resolveManagerClass(
                $explicitClass,
                $useLegacyRule ? null : $configuredClass,
                self::CFG_MANAGER,
                $overrides,
                $appConfig,
                $useLegacyRule ? $settingKeys : []
            );
            return [
                'class' => $class,
                'name' => null,
                'config' => null,
                'legacy' => [
                    'keys' => $legacyKeys,
                    'settingKeys' => $settingKeys,
                    'useLegacyRule' => $useLegacyRule,
                    'configuredClass' => $configuredClass,
                    'hasManagerConfigOverride' => $hasManagerConfigOverride
                ]
            ];
        }

        if ($explicitClass !== null && $explicitClass !== '') {
            return self::selectAdHoc($explicitClass, $browserName);
        }

        [$name, $definitionClass, $definitionConfig, $source] = self::readDefinition($appConfig, $browserName);
        return [
            'class' => self::resolveManagerClass(null, $definitionClass, $source, $overrides, $appConfig, []),
            'name' => $name,
            'config' => $definitionConfig,
            'legacy' => null
        ];
    }

    /**
     * Selects an ad-hoc browser on the definitions path: the explicit class, configured only by the runtime overrides.
     *
     * WHY NO DEFINITION IS READ: an explicit class (RunTest's --chrome_endpoint) describes a browser that is not
     * any entry of BROWSER.DEFINITIONS. Reading BROWSER.DEFAULT just to compare classes used to validate an
     * entry the run never uses, so a broken default blocked a --chrome_endpoint run - contradicting "only the
     * selected definition is validated". No definition means no base config and no browser name.
     *
     * WHY A NAME IS A PROGRAMMING ERROR HERE: a name selects a definition while an explicit class bypasses all
     * definitions, so the request contradicts itself. The actions never send both (RunTest refuses --browser
     * with --chrome_endpoint before calling the factory), so reaching this is a bug in the caller, not a
     * request the operator could correct.
     *
     * @return array{class: string, name: null, config: UxonObject, legacy: null}
     * @throws RuntimeException if a browser name is given together with the explicit class
     * @throws ConfigException if the class is not a concrete AbstractBrowserManager subclass
     */
    private static function selectAdHoc(string $explicitClass, ?string $browserName): array
    {
        if ($browserName !== null) {
            throw new RuntimeException(
                'BrowserManagerFactory called with both an explicit manager class ("' . $explicitClass
                . '") and a browser name ("' . $browserName . '"). An explicit class selects an ad-hoc browser '
                . 'without any definition, so a name cannot apply; pass only one of them.'
            );
        }
        return [
            'class' => self::assertManagerClass($explicitClass, 'the explicitly requested browser manager class'),
            'name' => null,
            'config' => new UxonObject(),
            'legacy' => null
        ];
    }

    /**
     * Picks the selected entry of BROWSER.DEFINITIONS and validates it - and only it.
     *
     * WHY THE TWO SOURCES FAIL DIFFERENTLY: --browser is a request, so an unknown or malformed name is a
     * RunConstraintException listing the valid names. BROWSER.DEFAULT and the entry itself are operator
     * configuration, so anything wrong there is a ConfigException naming the key.
     *
     * @return array{0: string, 1: string, 2: UxonObject, 3: string} Name, manager class, manager config, source key for messages
     * @throws ConfigException
     * @throws RunConstraintException
     */
    private static function readDefinition(ConfigurationInterface $appConfig, ?string $browserName): array
    {
        $definitions = self::readDefinitions($appConfig);
        $default = self::readStringOption($appConfig, self::CFG_DEFAULT);
        $names = array_map('strval', array_keys($definitions));
        $available = 'Configured browsers: ' . ($names === [] ? 'none' : implode(', ', $names))
            . ' (default: ' . ($default === '' ? 'none' : $default) . ').';

        if ($browserName === null) {
            $selectedBy = self::CFG_DEFAULT;
            if ($default === '') {
                throw new ConfigException(self::CFG_DEFAULT . ' is not set. Set it to the name of an entry of ' . self::CFG_DEFINITIONS . '. ' . $available);
            }
            if (preg_match(self::BROWSER_NAME_PATTERN, $default) !== 1) {
                throw new ConfigException(
                    'Invalid browser name in ' . self::CFG_DEFAULT . ': "' . $default . '". Browser names must match '
                    . self::describeNamePattern() . '.'
                );
            }
            if (! array_key_exists($default, $definitions)) {
                throw new ConfigException(
                    self::CFG_DEFAULT . ' names the browser "' . $default . '", but ' . self::CFG_DEFINITIONS
                    . ' has no entry with that name. ' . $available
                );
            }
            $name = $default;
        } else {
            $selectedBy = '--browser';
            if (preg_match(self::BROWSER_NAME_PATTERN, $browserName) !== 1) {
                throw new RunConstraintException(
                    'Invalid browser name "' . $browserName . '": browser names must match ' . self::describeNamePattern() . '. ' . $available
                );
            }
            if (! array_key_exists($browserName, $definitions)) {
                throw new RunConstraintException('Unknown browser "' . $browserName . '". ' . $available);
            }
            $name = $browserName;
        }

        $key = self::CFG_DEFINITIONS . '.' . $name;
        $definition = $definitions[$name];
        $manager = is_array($definition) ? ($definition['manager'] ?? null) : null;
        if (! is_string($manager) || trim($manager) === '') {
            throw new ConfigException(
                $key . ' (selected by ' . $selectedBy . ') has no "manager". Every browser definition needs "manager" '
                . '(the browser manager class) and "config" (its settings).'
            );
        }
        $class = self::assertManagerClass(trim($manager), $key . '.manager (selected by ' . $selectedBy . ')');
        $config = $definition['config'] ?? [];
        if (! is_array($config)) {
            throw new ConfigException($key . '.config (selected by ' . $selectedBy . ') must be an object of manager settings.');
        }
        return [$name, $class, new UxonObject($config), $key . '.manager'];
    }

    /**
     * Reads BROWSER.DEFINITIONS as a plain array of name => definition.
     *
     * @return array<string|int,mixed>
     * @throws ConfigException if the option is not an object
     */
    private static function readDefinitions(ConfigurationInterface $appConfig): array
    {
        if (! $appConfig->hasOption(self::CFG_DEFINITIONS)) {
            return [];
        }
        $value = $appConfig->getOption(self::CFG_DEFINITIONS);
        if ($value instanceof UxonObject) {
            return $value->toArray();
        }
        if ($value === null) {
            return [];
        }
        if (! is_array($value)) {
            throw new ConfigException(self::CFG_DEFINITIONS . ' must be an object of named browser definitions.');
        }
        return $value;
    }

    /**
     * Renders BROWSER_NAME_PATTERN without its delimiters and flags, for messages.
     *
     * WHY DERIVED: a hand-written copy in the message would drift from the pattern that is enforced.
     */
    private static function describeNamePattern(): string
    {
        return substr(self::BROWSER_NAME_PATTERN, 1, strrpos(self::BROWSER_NAME_PATTERN, '/') - 1);
    }

    /**
     * Chooses the manager class within one configuration path.
     *
     * Order: an explicit class wins, then the configured class (the definition's manager, or on the
     * legacy path the effective BROWSER.MANAGER unless legacy setting keys select the legacy rule).
     * Without a configured class, a non-empty runtime or legacy endpoint selects RemoteChromeManager,
     * otherwise LocalChromeManager.
     *
     * @param string $configuredSource Key that supplied $configuredClass, named in the error message
     * @throws ConfigException if the chosen class is not a concrete AbstractBrowserManager subclass
     */
    private static function resolveManagerClass(
        ?string $explicitClass,
        ?string $configuredClass,
        string $configuredSource,
        UxonObject $overrides,
        ConfigurationInterface $appConfig,
        array $legacyKeys
    ): string {
        if ($explicitClass !== null && $explicitClass !== '') {
            return self::assertManagerClass($explicitClass, 'the explicitly requested browser manager class');
        }
        if ($configuredClass !== null) {
            return self::assertManagerClass($configuredClass, $configuredSource);
        }

        $endpoint = $overrides->getProperty('endpoint');
        if ((!is_string($endpoint) || $endpoint === '') && in_array(self::CFG_LEGACY_ENDPOINT, $legacyKeys, true)) {
            $endpoint = self::readStringOption($appConfig, self::CFG_LEGACY_ENDPOINT);
        }
        return is_string($endpoint) && $endpoint !== '' ? RemoteChromeManager::class : LocalChromeManager::class;
    }

    /**
     * Finds operator-provided keys without mistaking packaged defaults for overrides.
     *
     * Core registers the user scope only if the app configuration is first loaded after workbench
     * startup. Its scope check throws when that scope was not registered, so only that expected
     * missing-scope exception is ignored; the installation scope must always be registered.
     *
     * @return array{0: bool, 1: string[], 2: bool, 3: bool} Definition keys present, distinct legacy keys
     *         present, BROWSER.MANAGER present, BROWSER.MANAGER_CONFIG present
     */
    private static function readHigherScopeSettings(ConfigurationInterface $appConfig): array
    {
        $hasDefinitionKeys = false;
        $legacyKeys = [];
        foreach ([AppInterface::CONFIG_SCOPE_INSTALLATION, AppInterface::CONFIG_SCOPE_USER] as $scope) {
            try {
                if ($appConfig->hasOption(self::CFG_DEFAULT, $scope) || $appConfig->hasOption(self::CFG_DEFINITIONS, $scope)) {
                    $hasDefinitionKeys = true;
                }
                foreach (self::LEGACY_KEYS as $key) {
                    if ($appConfig->hasOption($key, $scope)) {
                        $legacyKeys[$key] = $key;
                    }
                }
            } catch (OutOfBoundsException $e) {
                if ($scope !== AppInterface::CONFIG_SCOPE_USER) {
                    throw $e;
                }
                // The app config was loaded before the user scope existed; no user file was loaded.
            }
        }
        return [
            $hasDefinitionKeys,
            array_values($legacyKeys),
            isset($legacyKeys[self::CFG_MANAGER]),
            isset($legacyKeys[self::CFG_MANAGER_CONFIG])
        ];
    }

    /**
     * Computes the base config on the legacy path, exactly as it was computed before the definitions existed.
     *
     * WHY ITS OWN METHOD: the rules (legacy settings overlay local defaults; BROWSER.MANAGER_CONFIG only for
     * the configured class) belong to the legacy keys and are removed with them; keeping them apart keeps
     * create() readable for the definitions path.
     *
     * @param array $legacy The 'legacy' part of select()'s result
     */
    private static function readLegacyPathConfig(
        WorkbenchInterface $workbench,
        ConfigurationInterface $appConfig,
        string $resolvedClass,
        array $legacy
    ): UxonObject {
        if ($legacy['useLegacyRule']) {
            $legacyConfig = self::readLegacyBaseConfig($appConfig, $resolvedClass, $legacy['settingKeys']);
            if (strcasecmp($resolvedClass, LocalChromeManager::class) !== 0) {
                return $legacyConfig;
            }
            $localDefaults = $legacy['hasManagerConfigOverride']
                ? self::readShippedManagerConfig($workbench)
                : self::readManagerConfig($appConfig);
            return $localDefaults->extend($legacyConfig);
        }
        $configuredClass = $legacy['configuredClass'];
        if ($configuredClass !== null && strcasecmp($resolvedClass, $configuredClass) === 0) {
            return self::readManagerConfig($appConfig);
        }
        if ($configuredClass === null && strcasecmp($resolvedClass, LocalChromeManager::class) === 0) {
            return self::readManagerConfig($appConfig);
        }
        return new UxonObject();
    }

    /**
     * Rejects a class that cannot be configured and started as a browser manager.
     *
     * WHY ITS OWN CHECK: the class name comes from config text, and `new` on an arbitrary class would
     * either fail obscurely or instantiate something unrelated. The message names the source so the
     * operator knows which key to correct.
     *
     * @return string The class name without a leading backslash
     * @throws ConfigException
     */
    private static function assertManagerClass(string $class, string $source): string
    {
        $class = ltrim($class, '\\');
        if (!is_subclass_of($class, AbstractBrowserManager::class, true)
            || (new \ReflectionClass($class))->isAbstract()) {
            throw new ConfigException(
                'Invalid browser manager class in ' . $source . ': "' . $class . '" is not a concrete subclass of '
                . AbstractBrowserManager::class . '.'
            );
        }
        return $class;
    }

    /**
     * Reads the legacy BROWSER.MANAGER, treating an empty value as "not configured".
     *
     * WHY EMPTY COUNTS AS UNSET: an installation can explicitly clear the selector to retain the
     * legacy selection rule during migration.
     *
     * WHY A MISSING KEY FALLS BACK TO THE SHIPPED DEFAULT DEFINITION: the package used to ship
     * BROWSER.MANAGER = LocalChromeManager, and the legacy path must behave as it did then. The shipped
     * default definition is that stand-in when it is a LocalChromeManager.
     *
     * @return string|null The configured class without a leading backslash, or NULL
     */
    private static function readConfiguredManagerClass(ConfigurationInterface $appConfig): ?string
    {
        if (! $appConfig->hasOption(self::CFG_MANAGER)) {
            return self::readShippedLocalConfig($appConfig) !== null ? LocalChromeManager::class : null;
        }
        $class = self::readStringOption($appConfig, self::CFG_MANAGER);
        return $class === '' ? null : ltrim($class, '\\');
    }

    /**
     * Reads the legacy BROWSER.MANAGER_CONFIG as the UXON the configured class is initialized with.
     *
     * WHY A MISSING KEY FALLS BACK TO THE SHIPPED DEFAULT DEFINITION: the package used to ship the local
     * defaults (executable, port bands) in this key; on the legacy path the config of the shipped default
     * definition takes that role when it is a LocalChromeManager.
     */
    private static function readManagerConfig(ConfigurationInterface $appConfig): UxonObject
    {
        if (!$appConfig->hasOption(self::CFG_MANAGER_CONFIG)) {
            return self::readShippedLocalConfig($appConfig) ?? new UxonObject();
        }
        $value = $appConfig->getOption(self::CFG_MANAGER_CONFIG);
        if ($value instanceof UxonObject) {
            return $value;
        }
        return new UxonObject(is_array($value) ? $value : []);
    }

    /**
     * Returns the config of the default definition when it is a LocalChromeManager, otherwise NULL.
     *
     * WHY ONLY A LOCAL MANAGER: these are the local defaults the legacy path overlays with PARALLEL.CHROME_*
     * keys. A remote default has nothing a legacy local setup could inherit.
     *
     * WHY IT NEVER THROWS ON A BROKEN ENTRY: on the legacy path the definitions are not selected, so their
     * shape must not fail a run that does not use them; a broken entry simply provides no defaults.
     */
    private static function readShippedLocalConfig(ConfigurationInterface $config): ?UxonObject
    {
        $default = self::readStringOption($config, self::CFG_DEFAULT);
        if ($default === '' || ! $config->hasOption(self::CFG_DEFINITIONS)) {
            return null;
        }
        $definitions = $config->getOption(self::CFG_DEFINITIONS);
        $definitions = $definitions instanceof UxonObject ? $definitions->toArray() : $definitions;
        $definition = is_array($definitions) ? ($definitions[$default] ?? null) : null;
        $manager = is_array($definition) && is_string($definition['manager'] ?? null) ? ltrim(trim($definition['manager']), '\\') : '';
        if (strcasecmp($manager, LocalChromeManager::class) !== 0) {
            return null;
        }
        $localConfig = $definition['config'] ?? [];
        return new UxonObject(is_array($localConfig) ? $localConfig : []);
    }

    /**
     * Reloads packaged defaults when a higher-scope BROWSER.MANAGER_CONFIG replaced them in the core merge.
     *
     * Core merges whole options rather than nested properties; using its loader preserves the same
     * UXON parsing as ordinary app configuration without importing an unselected manager's settings.
     */
    private static function readShippedManagerConfig(WorkbenchInterface $workbench): UxonObject
    {
        $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Config' . DIRECTORY_SEPARATOR . 'axenox.BDT.config.json';
        if (! is_file($path)) {
            throw new ConfigException('Shipped BDT configuration file not found: ' . $path);
        }
        $config = ConfigurationFactory::create($workbench);
        $config->loadConfigFile($path);
        return self::readShippedLocalConfig($config) ?? new UxonObject();
    }

    /**
     * Reads a scalar option as a trimmed string, with '' for a missing or null option.
     */
    private static function readStringOption(ConfigurationInterface $appConfig, string $key): string
    {
        if (!$appConfig->hasOption($key)) {
            return '';
        }
        $value = $appConfig->getOption($key);
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * Logs ONE deprecation warning per process, however many managers are created.
     *
     * WHY ONCE: a run creates coordinator managers and a Behat child per feature; repeating the same
     * warning for every one of them would bury it. It names the new keys so the log entry alone tells
     * an operator what to do.
     *
     * @param string[] $legacyKeys Legacy options present in the installation or user scopes
     */
    private static function warnAboutLegacyKeys(WorkbenchInterface $workbench, array $legacyKeys): void
    {
        if (self::$legacyWarningLogged) {
            return;
        }
        self::$legacyWarningLogged = true;
        $workbench->getLogger()->warning(
            'DEPRECATED: BDT browser settings are read from the legacy app-config keys ' . implode(', ', $legacyKeys)
            . '. Move them to a named entry of ' . self::CFG_DEFINITIONS . ' and select it with ' . self::CFG_DEFAULT
            . ' in axenox.BDT.config.json; the legacy keys will be removed in a future release.'
        );
    }

    /**
     * Initializes the process-wide manager once so formatter and test contexts share one lifecycle.
     *
     * @param string|null $browserName Name resolved by the coordinator (generated config browser.name); NULL means BROWSER.DEFAULT
     */
    public static function initInstance(
        WorkbenchInterface $workbench,
        ?UxonObject $runtimeOverrides = null,
        ?string $managerClass = null,
        ?string $browserName = null
    ): BrowserManagerInterface {
        if (self::$instance === null) {
            self::$instance = self::create($workbench, $runtimeOverrides, $managerClass, $browserName);
        }
        return self::$instance;
    }

    /**
     * Returns the initialized manager or fails loudly when formatter setup was skipped.
     */
    public static function getInstance(): BrowserManagerInterface
    {
        if (self::$instance === null) {
            throw new ConfigException('BrowserManagerFactory::initInstance() must be called before getInstance().');
        }
        return self::$instance;
    }

    /**
     * Reads the legacy app-config keys that apply to the selected class, for installations that have
     * not yet moved to BROWSER.DEFAULT / BROWSER.DEFINITIONS.
     *
     * WHY ONE METHOD FOR BOTH CLASSES: which higher-scope keys apply depends on the selected class.
     * Shipped legacy keys, if present in an older package, must not masquerade as operator overrides.
     *
     * @param string[] $legacyKeys Keys present in installation or user scope
     */
    private static function readLegacyBaseConfig(ConfigurationInterface $appConfig, string $managerClass, array $legacyKeys): UxonObject
    {
        $base = [];
        if (strcasecmp($managerClass, RemoteChromeManager::class) === 0) {
            $options = [
                'endpoint' => self::CFG_LEGACY_ENDPOINT,
                'base_url' => self::CFG_LEGACY_BASE_URL
            ];
        } elseif (strcasecmp($managerClass, LocalChromeManager::class) === 0) {
            $options = [
                'executable' => 'PARALLEL.CHROME_PATH',
                'port_band_interactive' => 'PARALLEL.PORT_BAND_INTERACTIVE',
                'port_band_scheduled' => 'PARALLEL.PORT_BAND_SCHEDULED'
            ];
        } else {
            $options = [];
        }
        foreach ($options as $property => $option) {
            if (! in_array($option, $legacyKeys, true)) {
                continue;
            }
            $value = self::readStringOption($appConfig, $option);
            if ($value !== '') {
                $base[$property] = $value;
            }
        }
        if (strcasecmp($managerClass, LocalChromeManager::class) === 0 && in_array('PARALLEL.CHROME_HEADLESS', $legacyKeys, true)) {
            $base['headless'] = (bool) $appConfig->getOption('PARALLEL.CHROME_HEADLESS');
        }
        return new UxonObject($base);
    }
}
