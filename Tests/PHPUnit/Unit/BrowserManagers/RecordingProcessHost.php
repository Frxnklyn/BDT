<?php
namespace axenox\BDT\Tests\PHPUnit\Unit\BrowserManagers;

use axenox\BDT\Behat\BrowserManagers\ProcessHosts\ProcessHostInterface;
use exface\Core\Exceptions\RuntimeException;

/**
 * Process host that reports a scripted process list and scripted port listeners, and records kills and dir
 * removals - each with whether the probed port locks were held at that moment - instead of touching the
 * processes of the machine.
 *
 * WHY THE REAL HOST BEHIND IT: path normalization and dir removal must behave as in production, or the
 * identity match and the removal would be tested against a fake.
 *
 * WHY REAL SOCKETS FOR LISTENERS: the port scan decides "bound" with a real connect (isPortBound()), so a
 * scripted leftover listens on a real socket; killTree() closes it, exactly as killing the browser frees the
 * port.
 *
 * WHY ITS OWN FILE: both LocalChromeLaneSetTest and RunParallelLaneLifecycleTest drive real lane sets with it;
 * a class declared inside another test file is not autoloadable.
 */
class RecordingProcessHost implements ProcessHostInterface
{
    /** @var array<int,string> PID => command line reported by listCommandLines() and getCommandLine() */
    public array $processes = [];

    /** Thrown by listCommandLines() when set */
    public ?\Throwable $listFailure = null;

    /** fn(): bool - TRUE when every port lock under test is held; recorded with each event */
    public ?\Closure $lockProbe = null;

    /** @var array<int,array{0:string,1:string,2:?bool}> [kind, PID or dir name, locks held] */
    public array $events = [];

    public int $listCalls = 0;

    /** @var int[] Ports findPidListeningOn() was asked about, in order */
    public array $inspectedPorts = [];

    /** @var array<int,int> port => PID listening on it */
    private array $listeners = [];

    /** @var array<int,resource[]> PID => server sockets closed by killTree() */
    private array $sockets = [];

    public function __construct(private ProcessHostInterface $real)
    {
    }

    /**
     * Opens a real listening socket on the port and reports it as owned by the PID with the given command line
     * (NULL: the command line cannot be read).
     */
    public function listen(int $port, int $pid, ?string $commandLine): void
    {
        $server = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
        if ($server === false) {
            throw new RuntimeException('Test could not listen on port ' . $port . ': ' . $errstr);
        }
        $this->sockets[$pid][] = $server;
        $this->listeners[$port] = $pid;
        if ($commandLine !== null) {
            $this->processes[$pid] = $commandLine;
        }
    }

    /**
     * Closes every socket the test opened, so no port stays bound after a test.
     */
    public function closeAll(): void
    {
        foreach ($this->sockets as $sockets) {
            foreach ($sockets as $socket) {
                @fclose($socket);
            }
        }
        $this->sockets = [];
        $this->listeners = [];
    }

    public function launchDetached(string $executable, array $arguments): string
    {
        throw new RuntimeException('No browser may be launched in this test');
    }

    public function getLastCommandExitCode(): ?int
    {
        return null;
    }

    public function getImageNameForExecutable(?string $executable): string
    {
        return $this->real->getImageNameForExecutable($executable);
    }

    public function findPidListeningOn(int $port): ?int
    {
        $this->inspectedPorts[] = $port;
        return $this->listeners[$port] ?? null;
    }

    public function getCommandLine(int $pid): ?string
    {
        return $this->processes[$pid] ?? null;
    }

    public function listCommandLines(string $imageName): ?array
    {
        $this->listCalls++;
        if ($this->listFailure !== null) {
            throw $this->listFailure;
        }
        return $this->processes;
    }

    public function killTree(int $pid): void
    {
        $this->events[] = ['kill', (string) $pid, $this->lockProbe === null ? null : ($this->lockProbe)()];
        foreach ($this->sockets[$pid] ?? [] as $socket) {
            @fclose($socket);
        }
        unset($this->sockets[$pid], $this->processes[$pid]);
        $this->listeners = array_filter($this->listeners, fn(int $owner) => $owner !== $pid);
    }

    public function removeDirectoryTree(string $dir): bool
    {
        $this->events[] = ['remove', basename($dir), $this->lockProbe === null ? null : ($this->lockProbe)()];
        return $this->real->removeDirectoryTree($dir);
    }

    public function normalizePath(string $path): string
    {
        return $this->real->normalizePath($path);
    }

    public function getDirectorySeparator(): string
    {
        return $this->real->getDirectorySeparator();
    }
}
