<?php

declare(strict_types=1);

// A TCP proxy for the ambiguous-failure test of the Redis bridges: it forwards every command to the real Redis,
// but for the FIRST command that contains `EVAL` it closes the client connection WITHOUT relaying the reply. The
// script has therefore run on the server while the client sees a failure after the send: exactly the situation in
// which a client that re-ran the command would run a state-changing script twice.
//
//   php redis-fault-proxy.php <redisHost> <redisPort>   prints `<listenPort>` once ready, then serves until killed

$arguments = array_map(static fn(mixed $value): string => is_string($value) ? $value : '', is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : []);
$target = 'tcp://' . ($arguments[1] ?? '127.0.0.1') . ':' . ($arguments[2] ?? '6379');

$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

if ($server === false) {
    fwrite(STDERR, 'Cannot listen: ' . (is_string($errorMessage) ? $errorMessage : '') . PHP_EOL);
    exit(1);
}

$name = stream_socket_get_name($server, false);
echo substr((string) $name, (int) strrpos((string) $name, ':') + 1), PHP_EOL;
flush();

$dropped = false;

while (is_resource($server)) {
    $client = @stream_socket_accept($server, 3600);

    if ($client === false) {
        continue;
    }

    $upstream = @stream_socket_client($target, $errorCode, $errorMessage, 2.0);

    if ($upstream === false) {
        fclose($client);

        continue;
    }

    while (true) {
        $read = [$client];
        $write = null;
        $except = null;

        if (stream_select($read, $write, $except, 10) < 1) {
            break;
        }

        $data = fread($client, 65536);

        if ($data === '' || $data === false) {
            break;
        }

        fwrite($upstream, $data);
        $reply = fread($upstream, 65536);

        if (!$dropped && str_contains($data, 'EVAL')) {
            $dropped = true;

            break;
        }

        fwrite($client, is_string($reply) ? $reply : '');
    }

    fclose($client);
    fclose($upstream);
}
