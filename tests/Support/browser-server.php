<?php

/**
 * The web server of a browser test (Tests\BrowserTestCase): PHP's built-in ones, one request at a
 * time each, behind a port that gives every connection a server of its own. (One built-in server
 * with PHP_CLI_SERVER_WORKERS isn't enough: a worker takes connections while it serves another, and
 * the app's push keeps one open for minutes.)
 *
 * Prints the port it listens on, and ends when its input closes (the test ended, or was killed).
 * The servers run browser-site.php with this process's environment, and APP_URL set to the port.
 *
 * Each request answered is a line in log-file.requests: what it asked, the answer's status,
 * and when (seconds since the start).
 *
 * Usage: php browser-server.php log-file opcache-folder
 */
[, $log, $opcache] = $argv;
$started = microtime(true);
$now = fn () => number_format(microtime(true) - $started, 3);
$listen = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$listen) {
    fwrite(STDERR, $errstr."\n");
    exit(1);
}
$port = explode(':', stream_socket_get_name($listen, false))[1];
putenv('APP_URL=http://127.0.0.1:'.$port);

$servers = [];
$start = function () use (&$servers, $log, $opcache) {
    // A free port, as the system gives one.
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($probe, false);
    fclose($probe);
    $command = [PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.file_cache='.$opcache, '-d', 'display_errors=0', '-d', 'log_errors=1',
        '-S', $address, '-t', dirname(__DIR__, 2).'/public', __DIR__.'/browser-site.php'];
    $process = proc_open($command, [['file', '/dev/null', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes);
    $servers[$address] = ['process' => $process, 'busy' => false];

    return $address;
};
$stop = function ($address) use (&$servers) {
    proc_terminate($servers[$address]['process'], 9);
    proc_close($servers[$address]['process']);
    unset($servers[$address]);
};
/** A connection to a server that's free, or a new one. */
$connect = function () use (&$servers, $start) {
    $address = array_find_key($servers, fn ($server) => !$server['busy']) ?? $start();
    $servers[$address]['busy'] = true;
    for ($tries = 0; $tries < 500; $tries++) {
        if ($socket = @stream_socket_client('tcp://'.$address, $errno, $errstr, 1)) {
            return [$address, $socket];
        }
        usleep(10000);
    }
    fwrite(STDERR, 'No server at '.$address.': '.$errstr."\n");
    exit(1);
};
$write = function ($socket, $data) {
    while ($data !== '' && ($written = @fwrite($socket, $data))) {
        $data = substr($data, $written);
    }
};

/** A connection's end. A server started since has the socket too, so closing it here isn't enough. */
$close = function ($socket) {
    @stream_socket_shutdown($socket, STREAM_SHUT_RDWR);
    fclose($socket);
};
$logRequest = function ($connection) use ($log, $now) {
    preg_match_all('#\["([A-Z]\w+/\w+)"#', $connection['asked'], $calls);
    file_put_contents($log.'.requests', implode(' ', array_filter([
        $connection['from'].'-'.$now(), preg_replace('# HTTP/.*#s', '', $connection['asked']), implode(' ', $calls[1]),
        '['.explode(' ', $connection['answer'])[1].']', $connection['client'] ? '' : '(the browser left)',
    ]))."\n", FILE_APPEND);
};

// Some ready for the first page's requests.
for ($i = 0; $i < 6; $i++) {
    $start();
}
echo $port."\n";

// The open connections: the browser's end (null: it left), its server's (null: nothing asked yet),
// what was asked and since when, the answer's first line, and whether it's a stream, which its
// server only ends when told.
$connections = [];
while (true) {
    $read = [STDIN, $listen];
    foreach ($connections as $connection) {
        array_push($read, ...array_filter([$connection['client'], $connection['server']]));
    }
    $none = null;
    if (!stream_select($read, $none, $none, null)) {
        continue;
    }
    foreach ($read as $socket) {
        if ($socket === STDIN) {
            if (fread(STDIN, 1024) === '' || feof(STDIN)) {
                break 2;
            }
        } elseif ($socket === $listen) {
            if ($client = @stream_socket_accept($listen, 0)) {
                $connections[] = ['client' => $client, 'server' => null, 'address' => null, 'stream' => false, 'asked' => '', 'from' => '', 'answer' => ' none'];
            }
        } else {
            $key = array_find_key($connections, fn ($connection) => $socket === $connection['client'] || $socket === $connection['server']);
            if ($key === null) {
                continue;
            }
            $connection = &$connections[$key];
            $data = (string) fread($socket, 65536);
            if ($socket === $connection['client']) {
                if ($data !== '') {
                    if (!$connection['server']) {
                        [$connection['address'], $connection['server']] = $connect();
                        $connection['from'] = $now();
                    }
                    $connection['asked'] .= $data;
                    $write($connection['server'], $data);
                } else {
                    // It left. A request it made is still finished, as behind nginx; a stream isn't.
                    $close($connection['client']);
                    $connection['client'] = null;
                    if ($connection['stream']) {
                        $close($connection['server']);
                        $stop($connection['address']);
                    }
                    if (!$connection['server'] || $connection['stream']) {
                        unset($connections[$key]);
                    }
                }
            } elseif ($data !== '') {
                if ($connection['answer'] === ' none') {
                    $connection['answer'] = strtok($data, "\r\n");
                    $connection['stream'] = stripos($data, 'content-type: text/event-stream') !== false;
                }
                if ($connection['client']) {
                    $write($connection['client'], $data);
                }
            } else {
                // Answered.
                $logRequest($connection);
                $close($connection['server']);
                if ($connection['client']) {
                    $close($connection['client']);
                }
                $servers[$connection['address']]['busy'] = false;
                unset($connections[$key]);
            }
            unset($connection);
        }
    }
}
foreach (array_keys($servers) as $address) {
    $stop($address);
}
