<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Integration\Support;

// Fault-injecting TCP proxy for ONE database connection (G5 item d: a connection cut or a COMMIT delayed). It is a
// test tool: it forwards bytes unchanged and reacts only to a client COMMIT.
//
//   php fault-proxy.php <upstreamHost> <upstreamPort> <mode> <directory>
//
// modes:  cut-before  close both sides when the COMMIT arrives, without forwarding it (the server rolls back);
//         cut-after   forward the COMMIT, then close both sides when the server answers, dropping the answer (the
//                     server has committed, the client never learns);
//         hold        write <directory>/held when the COMMIT arrives, forward it only once <directory>/proceed exists.
//
// It listens on a free local port and prints `READY <port>` on its first line.

$arguments = $_SERVER['argv'] ?? [];
[, $upstreamHost, $upstreamPort, $mode, $directory] = array_map(
    static fn(mixed $argument): string => is_string($argument) ? $argument : '',
    array_pad(is_array($arguments) ? array_values($arguments) : [], 5, ''),
);

$listener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if ($listener === false) {
    fwrite(STDERR, 'cannot listen: ' . (is_string($errorMessage) ? $errorMessage : '') . "\n");
    exit(1);
}

$name = stream_socket_get_name($listener, false);
echo 'READY ' . substr((string) $name, (int) strrpos((string) $name, ':') + 1) . "\n";
flush();

$client = stream_socket_accept($listener, 60);
$upstream = stream_socket_client('tcp://' . $upstreamHost . ':' . $upstreamPort, $errorCode, $errorMessage, 10);
if ($client === false || $upstream === false) {
    exit(2);
}

$buffer = '';
$awaitingAnswer = false;

/** @return bool Whether the packet is a COM_QUERY whose statement is COMMIT (the driver sends it with a trailing space). */
$isCommit = static fn(string $payload): bool => $payload !== '' && $payload[0] === "\x03" && strcasecmp(trim(substr($payload, 1)), 'COMMIT') === 0;

$closeAll = static function () use ($client, $upstream, $listener): never {
    foreach ([$client, $upstream, $listener] as $stream) {
        if (is_resource($stream)) {
            fclose($stream);
        }
    }

    exit(0);
};

while (true) {
    $read = [$client, $upstream];
    $write = null;
    $except = null;

    if (stream_select($read, $write, $except, 0, 50_000) === false) {
        exit(3);
    }

    foreach ($read as $stream) {
        $data = fread($stream, 65536);

        if ($data === '' || $data === false) {
            $closeAll();
        }

        if ($stream === $upstream) {
            if ($awaitingAnswer) {
                $closeAll();
            }

            fwrite($client, $data);

            continue;
        }

        $buffer .= $data;

        while (strlen($buffer) >= 4) {
            $length = ord($buffer[0]) | (ord($buffer[1]) << 8) | (ord($buffer[2]) << 16);

            if (strlen($buffer) < 4 + $length) {
                break;
            }

            $packet = substr($buffer, 0, 4 + $length);
            $buffer = substr($buffer, 4 + $length);

            if ($isCommit(substr($packet, 4))) {
                if ($mode === 'cut-before') {
                    $closeAll();
                }

                if ($mode === 'hold') {
                    file_put_contents($directory . '/held', '1');

                    while (!is_file($directory . '/proceed')) {
                        usleep(10_000);
                    }
                }

                if ($mode === 'cut-after') {
                    $awaitingAnswer = true;
                }
            }

            fwrite($upstream, $packet);
        }
    }
}
