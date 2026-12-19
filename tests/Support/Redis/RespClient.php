<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support\Redis;

use RuntimeException;

/**
 * A minimal Redis client over the RESP protocol, enough for the reference adapters: it needs no PHP extension, so
 * the conformance tests run wherever Docker does. It is a test double of a client library, not a product: a
 * consumer's adapter uses phpredis or predis and keeps the same scripts.
 */
final class RespClient
{
    /** @var resource|null */
    private $socket;

    /** Commands sent, so a test can prove an operation is one atomic command. */
    public int $commands = 0;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly float $timeout = 2.0,
    ) {}

    public static function fromEnvironment(): self
    {
        $host = getenv('VERIFICATION_INTEGRATION_REDIS_HOST');
        $port = getenv('VERIFICATION_INTEGRATION_REDIS_PORT');

        if ($host === false || $port === false || $host === '' || $port === '') {
            throw new RuntimeException('The Redis endpoint is not set. Run the Integration suite through `composer test:integration`.');
        }

        return new self($host, (int) $port);
    }

    /**
     * @param string|int ...$arguments The command and its arguments.
     *
     * @return mixed The reply: int, string, null or list.
     *
     * @throws RuntimeException On a connection problem or an error reply.
     */
    public function command(string|int ...$arguments): mixed
    {
        $socket = $this->socket();
        $payload = '*' . count($arguments) . "\r\n";

        foreach ($arguments as $argument) {
            $argument = (string) $argument;
            $payload .= '$' . strlen($argument) . "\r\n" . $argument . "\r\n";
        }

        ++$this->commands;

        if (@fwrite($socket, $payload) === false) {
            $this->close();

            throw new RuntimeException('Cannot write to Redis.');
        }

        return $this->reply($socket);
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }

        $this->socket = null;
    }

    /** @return resource */
    private function socket()
    {
        if (is_resource($this->socket)) {
            return $this->socket;
        }

        $error = 0;
        $message = '';
        $socket = @stream_socket_client('tcp://' . $this->host . ':' . $this->port, $error, $message, $this->timeout);

        if ($socket === false) {
            throw new RuntimeException('Cannot connect to Redis: ' . (is_string($message) ? $message : ''));
        }

        stream_set_timeout($socket, (int) ceil($this->timeout));
        $this->socket = $socket;

        return $socket;
    }

    /** @param resource $socket */
    private function reply($socket): mixed
    {
        $line = fgets($socket);

        if ($line === false) {
            $this->close();

            throw new RuntimeException('Redis closed the connection.');
        }

        $type = $line[0];
        $body = rtrim(substr($line, 1), "\r\n");

        return match ($type) {
            '+' => $body,
            '-' => throw new RuntimeException('Redis error: ' . $body),
            ':' => (int) $body,
            '$' => $this->bulk($socket, (int) $body),
            '*' => $this->items($socket, (int) $body),
            default => throw new RuntimeException('Unexpected Redis reply.'),
        };
    }

    /** @param resource $socket */
    private function bulk($socket, int $length): ?string
    {
        if ($length < 0) {
            return null;
        }

        $data = '';

        while (strlen($data) < $length + 2) {
            $chunk = fread($socket, max(1, $length + 2 - strlen($data)));

            if ($chunk === false || $chunk === '') {
                $this->close();

                throw new RuntimeException('Redis closed the connection.');
            }

            $data .= $chunk;
        }

        return substr($data, 0, $length);
    }

    /**
     * @param resource $socket
     *
     * @return list<mixed>|null
     */
    private function items($socket, int $count): ?array
    {
        if ($count < 0) {
            return null;
        }

        $items = [];

        for ($i = 0; $i < $count; ++$i) {
            $items[] = $this->reply($socket);
        }

        return $items;
    }
}
