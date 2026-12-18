<?php

declare(strict_types=1);

$php_version = \PHP_VERSION;
$php_major = (float) \substr($php_version, 0, 3);

// Define SIGKILL if pcntl is not found
if (!\function_exists('pcntl_signal')) {
    \define('SIGKILL', 9);
}

if ($php_major < 5.4 || \stripos(\PHP_OS, 'WIN') === 0) {
    \define('WITHOUT_SERVER', true);
} else {
    // Every PHPUnit process starts its own built-in web server on a free port with its own log file.
    // Infection runs several PHPUnit processes at once: with one fixed port and one shared log file, most of them
    // failed to start their server and exited early, which Infection counted as killed mutants.
    // The free port is only reserved until the socket below is closed, so another process can take it before the
    // server binds it. The server's own log says whether it bound the port; if it did not, try another port.
    $serverIsUp = false;
    $serverLog = '';
    for ($attempt = 0; $attempt < 5 && !$serverIsUp; ++$attempt) {
        $socket = \stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            echo 'Failed to find a free port for the test server: ' . $errstr . \PHP_EOL;
            exit(1);
        }
        $socketName = (string) \stream_socket_get_name($socket, false);
        \fclose($socket);
        $port = (int) \substr($socketName, (int) \strrpos($socketName, ':') + 1);

        $serverLogFile = (string) \tempnam(\sys_get_temp_dir(), 'httpful-test-server-');
        // A watchdog stops the server once this process is gone, also when the process is killed (e.g. an Infection
        // timeout) and the shutdown function below never runs.
        /** @noinspection PhpUndefinedConstantInspection */
        $command = \sprintf(
            '%1$s -S %2$s -t %3$s > %4$s 2>&1 & SERVER_PID=$!; (while kill -0 %5$d 2>/dev/null; do sleep 1; done; kill -9 $SERVER_PID; rm -f %4$s) > /dev/null 2>&1 & echo $SERVER_PID',
            \escapeshellarg(\PHP_BINARY),
            \escapeshellarg(WEB_SERVER_HOST . ':' . $port),
            \escapeshellarg(WEB_SERVER_DOCROOT),
            \escapeshellarg($serverLogFile),
            \getmypid()
        );

        // Execute the command and store the process ID
        $output = [];
        \exec($command, $output, $exit_code);
        $pid = (int) ($output[0] ?? 0);

        \register_shutdown_function(static function () use ($pid, $serverLogFile) {
            // cleanup after ourselves -- remove log file, shut down server
            if (\file_exists($serverLogFile)) {
                \unlink($serverLogFile);
            }
            if ($pid > 0) {
                \posix_kill($pid, \SIGKILL);
            }
        });

        // wait until this server has bound the port and accepts connections (at most 10 seconds)
        for ($i = 0; $i < 200; ++$i) {
            $serverLog = (string) @\file_get_contents($serverLogFile);
            if (\strpos($serverLog, 'Failed to listen') !== false) {
                break;
            }
            if (\strpos($serverLog, 'Development Server') !== false) {
                $connection = @\fsockopen(WEB_SERVER_HOST, $port, $errno, $errstr, 0.1);
                if ($connection !== false) {
                    \fclose($connection);
                    $serverIsUp = true;

                    break;
                }
            }
            \usleep(50000);
        }
    }

    if (!$serverIsUp) {
        // server failed to start for some reason
        echo 'Failed to start server! Logs:' . \PHP_EOL . \PHP_EOL;
        /** @noinspection ForgottenDebugOutputInspection */
        \print_r($serverLog);
        exit(1);
    }

    /** @noinspection PhpUndefinedConstantInspection */
    echo \sprintf('%s - Web server started on %s:%d with PID %d', \date('r'), WEB_SERVER_HOST, $port, $pid) . \PHP_EOL;
}

\define('TEST_SERVER', WEB_SERVER_HOST . ':' . ($port ?? WEB_SERVER_PORT));
