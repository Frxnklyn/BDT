<?php
namespace axenox\BDT\Behat\BrowserManagers;

/**
 * Optional capability: the manager owns a local browser process that parallel lanes must track.
 *
 * WHY A SEPARATE INTERFACE: PID and debugging port only exist for a browser BDT launched itself. A
 * remote browser has neither, and exposing them there would invite callers to kill or probe a process
 * that belongs to someone else. Diagnostics and lane code therefore check for this interface
 * explicitly (e.g. BrowserDriverException when reporting the PID of a hung browser).
 *
 * Implementations also expose lane allocation configuration through BrowserLaneConfigurationInterface,
 * so a coordinator can reserve ports and clean up the correct browser image.
 *
 * LIFECYCLE: PID and port are NULL until start() succeeds and are reset by stop(); lane configuration
 * remains available before startup.
 */
interface SupportsParallelLanesInterface extends BrowserLaneConfigurationInterface
{
    /**
     * Supplies a process ID only for managers that own a local browser process.
     */
    public function getPid(): ?int;

    /**
     * Supplies a debugging port only for managers that own a local browser process.
     */
    public function getPort(): ?int;

    /**
     * Builds the generated-config fragment of one local session on the given port and profile dir.
     *
     * WHY ONE METHOD FOR LANES AND THE INTERACTIVE SESSION: the interactive session lease and RunParallel's
     * lane config writer both describe a local browser by port and profile dir. Building that description in
     * one place keeps the api_url spelling and the browser.config layout identical for both - two copies are
     * how localhost and 127.0.0.1 drifted apart before.
     *
     * @param int    $port                Remote debugging port of the session
     * @param string $userDataDirRelative Profile dir relative to the installation root (the manager prepends getcwd())
     */
    public function buildLaneConfigFragment(int $port, string $userDataDirRelative): BrowserConfigFragment;
}
