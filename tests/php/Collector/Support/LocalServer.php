<?php
/**
 * Starts and stops a throw-away PHP built-in web server on 127.0.0.1 for transport tests.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector\Support;

use RuntimeException;

/**
 * Wraps `php -S` (https://www.php.net/manual/en/features.commandline.webserver.php). Only the process this class
 * started is ever stopped, by its own process id.
 */
final class LocalServer
{
    /**
     * @var resource|null The process handle from proc_open.
     */
    private $process = null;

    /**
     * @var int The port the server listens on.
     */
    public int $port = 0;

    /**
     * @var string The file the router appends request lines to.
     */
    public string $logFile = '';

    /**
     * @var string The file that receives the server's own console output.
     */
    private string $consoleFile = '';

    /**
     * @return bool True when this machine can start the server (proc_open present).
     */
    public static function isAvailable(): bool
    {
        // proc_open may be disabled by php.ini.
        return function_exists('proc_open');
    }

    /**
     * Starts the server and waits until it accepts connections.
     *
     * @param string $routerPath Absolute path of the router script.
     * @throws RuntimeException When it cannot be started.
     */
    public function start(string $routerPath): void
    {
        // Find a free port by opening and closing a listener on port 0.
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        // No listener, no port.
        if ($probe === false) {
            throw new RuntimeException('Could not find a free local port.');
        }
        // The name looks like "127.0.0.1:54321".
        $name = (string) stream_socket_get_name($probe, false);
        // Take the part after the last colon.
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
        // Free the port again.
        fclose($probe);
        // Temporary files for the log and console output.
        $this->logFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'npe-transport-' . bin2hex(random_bytes(6)) . '.log';
        $this->consoleFile = $this->logFile . '.console';
        // The router reads the log path from its environment.
        $environment = ['NPE_TEST_REQUEST_LOG' => $this->logFile, 'PATH' => (string) getenv('PATH')];
        // An array command starts php directly, with no shell in between, so the process id is php's own.
        $command = [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, '-t', dirname($routerPath), $routerPath];
        // Output goes to files, never to pipes that could fill up.
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->consoleFile, 'w'], 2 => ['file', $this->consoleFile, 'a']];
        // Start it.
        $process = proc_open($command, $descriptors, $pipes, null, $environment);
        // Failure to start.
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the local test server.');
        }
        // Remember the handle; it identifies exactly the process we started.
        $this->process = $process;
        // Wait up to five seconds for the port to accept connections.
        for ($i = 0; $i < 50; $i++) {
            // Try to connect.
            $socket = @fsockopen('127.0.0.1', $this->port, $connectErrno, $connectErrstr, 0.2);
            // Connected: ready.
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            // Wait 100 ms before trying again.
            usleep(100_000);
        }
        // Never became ready: clean up and report.
        $this->stop();
        throw new RuntimeException('The local test server did not become ready.');
    }

    /**
     * Stops the server this object started, by its process id, and removes the temporary files.
     */
    public function stop(): void
    {
        // Only act when a process was started.
        if ($this->process !== null) {
            // Ask this one process to stop (terminate sends SIGTERM to the stored handle's process).
            proc_terminate($this->process); // signals only this handle's own process
            // Release the handle.
            proc_close($this->process);
            // Forget it.
            $this->process = null;
        }
        // Remove temporary files.
        foreach ([$this->logFile, $this->consoleFile] as $file) {
            // Only files that exist.
            if ($file !== '' && is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * @return list<string> The request lines the router has logged so far.
     */
    public function requestLog(): array
    {
        // No log file yet means no requests.
        if ($this->logFile === '' || !is_file($this->logFile)) {
            return [];
        }
        // One entry per line.
        $lines = file($this->logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        // Unreadable: treat as empty.
        if ($lines === false) {
            return [];
        }
        // The lines.
        return $lines;
    }
}
