<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\BrowserManagers;

use axenox\BDT\Behat\BrowserManagers\BrowserStartResult;
use axenox\BDT\Behat\BrowserManagers\RemoteChromeManager;

/**
 * Remote manager whose attach and detach are scripted, so the reservation runs without a reachable browser.
 *
 * WHY ITS OWN FILE: RemoteChromeManager's config fragment is private and reachable only through
 * reserveSession(). Tests outside RemoteChromeSessionLeaseTest select this class in an in-memory browser
 * definition to reserve a real lease; a class declared inside another test file is not autoloadable.
 */
class ScriptedRemoteChromeManager extends RemoteChromeManager
{
    public int $starts = 0;
    public int $stops = 0;
    public ?\Throwable $startFailure = null;
    public ?\Throwable $stopFailure = null;

    /**
     * Counts the attach and fails it when scripted to.
     */
    protected function doStart(): BrowserStartResult
    {
        $this->starts++;
        if ($this->startFailure !== null) {
            throw $this->startFailure;
        }
        return new BrowserStartResult(9405, null, 0.0);
    }

    /**
     * Counts the detach and fails it when scripted to.
     */
    public function stop(): void
    {
        $this->stops++;
        if ($this->stopFailure !== null) {
            throw $this->stopFailure;
        }
    }
}
