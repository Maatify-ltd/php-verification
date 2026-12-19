<?php

declare(strict_types=1);

// A stand-in for an UNRELATED Redis on loopback (what a developer's own Redis would look like to the guard): it holds
// no marker, answers every GET with nil and every other command with +OK, and records the command names it
// received, one per line, in the file named by argv[1]. Prints its port. Test support only.

$arguments = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
$log = is_string($arguments[1] ?? null) ? $arguments[1] : '';
$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

if ($server === false || $log === '') {
    fwrite(STDERR, 'Cannot start the stand-in.' . PHP_EOL);
    exit(1);
}

$name = (string) stream_socket_get_name($server, false);
echo substr($name, (int) strrpos($name, ':') + 1), PHP_EOL;
flush();

while (is_resource($server)) {
    $client = @stream_socket_accept($server, 3600);

    if ($client === false) {
        continue;
    }

    while (($line = fgets($client)) !== false) {
        if ($line[0] !== '*') {
            continue;
        }

        $count = (int) substr($line, 1);
        $parts = [];

        for ($i = 0; $i < $count; ++$i) {
            $length = (int) substr((string) fgets($client), 1);
            $parts[] = (string) fread($client, max(1, $length + 2));
        }

        $command = strtoupper(rtrim($parts[0] ?? '', "\r\n"));
        file_put_contents($log, $command . PHP_EOL, FILE_APPEND);
        fwrite($client, $command === 'GET' ? "\$-1\r\n" : "+OK\r\n");
    }

    fclose($client);
}
