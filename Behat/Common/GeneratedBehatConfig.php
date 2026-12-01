<?php
namespace axenox\BDT\Behat\Common;

use axenox\BDT\Behat\BrowserManagers\BrowserConfigFragment;
use axenox\BDT\Behat\DatabaseFormatter\DatabaseFormatterExtension;
use exface\Core\Exceptions\RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Keeps interactive and lane configs on one serialization path so browser settings cannot drift.
 */
final class GeneratedBehatConfig
{
    /**
     * Keeps the coordinator and Behat child on the same browser settings without file or process access.
     *
     * Only per-run values are written: the browser manager describes them in the fragment (a local browser
     * its port and isolated profile dir, an attached browser an empty config next to its name plus the Mink
     * application URL). Every other setting (executable, endpoint, base_url, ...) lives in the browser's
     * definition, which the child reads itself.
     *
     * WHY A FRAGMENT AND NOT THE MANAGER: this class used to branch on the kind of manager and build the
     * api_url and browser.config itself, so it had to know the local Chrome session layout and the DevTools
     * endpoint normalization. The manager that owns that knowledge now builds the fragment; this method only
     * places it, so a new kind of browser needs no change here.
     *
     * WHY browser.config IS ALWAYS WRITTEN: the generated config imports the base behat.yml, whose
     * browser.config carries per-run defaults for direct behat runs (port 9222, a profile dir). Behat merges
     * imports through the extension's configuration tree, where a variable node is replaced as a whole only
     * if the later config has the key. Omitting it for an attached browser let those local defaults reach
     * RemoteChromeManager, which failed with 'No setter method found for UXON property "port"'.
     *
     * WHY browser.name IS ALWAYS WRITTEN: the coordinator resolved the browser (--browser or
     * BROWSER.DEFAULT) once; the child must build its manager from exactly that definition and never
     * re-decide it. NULL (legacy configuration) lets the child resolve it the same way the coordinator did.
     *
     * WHY browser.manager IS NOT WRITTEN: the class is part of the definition the name selects. A class in
     * the generated config would be a second way of selecting a browser - the removed --chrome_endpoint used
     * it to force an ad-hoc browser that no definition described.
     *
     * WHY THE Mink base_url ONLY WHEN SET: without it the base config's base_url stays in force, which is
     * right for a browser that reaches the application the way the server does.
     *
     * @return array<string,mixed>
     */
    public static function buildExtensions(
        BrowserConfigFragment $browser,
        ?string $runUid = null,
        ?string $laneId = null
    ): array {
        $minkExtension = 'Behat\\MinkExtension';
        // One spelling for every generated config, WITHOUT a leading backslash: that is how the base
        // behat.yml names the extension, so the generated key is textually the same one it overrides.
        // Behat itself would resolve both spellings to the same extension (it instantiates the locator
        // with class_exists() and re-keys the config by the extension's own config key), but a
        // textually different key is still instantiated a second time and makes a failed merge look
        // like Behat's fault instead of ours - see the lane_id check in DatabaseFormatter.
        $formatterExtension = DatabaseFormatterExtension::class;

        $extensions = [
            $minkExtension => [
                'sessions' => ['CHROME_DEBUG_API' => ['chrome' => ['api_url' => $browser->getApiUrl()]]]
            ],
            $formatterExtension => [
                // Present even when empty, so it replaces the base config's per-run defaults (see docblock).
                'browser' => ['name' => $browser->getBrowserName(), 'config' => $browser->getBrowserConfig()]
            ]
        ];
        if ($browser->getBaseUrl() !== null) {
            $extensions[$minkExtension]['base_url'] = $browser->getBaseUrl();
        }
        if ($runUid !== null) {
            $extensions[$formatterExtension]['run_uid'] = $runUid;
        }
        if ($laneId !== null) {
            $extensions[$formatterExtension]['lane_id'] = $laneId;
        }
        return $extensions;
    }

    /**
     * Imports the real base filename and uses YAML serialization so Windows paths retain their values.
     *
     * Write failures must stop the caller rather than let Behat consume a stale config from another run.
     *
     * @param array<string,mixed> $extensions
     */
    public static function write(string $configPath, string $behatConfig, string $header, array $extensions): string
    {
        $yaml = '# ' . $header . "\n"
            . Yaml::dump([
                'imports' => [basename($behatConfig)],
                'default' => ['extensions' => $extensions]
            ], 10, 2);
        if (file_put_contents($configPath, $yaml) === false) {
            throw new RuntimeException('Failed to write generated Behat config: ' . $configPath);
        }
        return $configPath;
    }
}
