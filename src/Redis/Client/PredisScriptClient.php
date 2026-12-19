<?php

declare(strict_types=1);

namespace Maatify\Verification\Redis\Client;

use LogicException;
use Maatify\Verification\Redis\ScriptClientInterface;
use Predis\ClientInterface;
use Predis\Connection\AggregateConnectionInterface;
use Predis\Connection\NodeConnectionInterface;
use Predis\Response\ErrorInterface;
use RuntimeException;

/**
 * The bridge from a Predis client to {@see ScriptClientInterface}: transport normalization only. Nothing of the
 * client library is loaded until an instance exists, and an instance needs the client object itself.
 *
 * The consumer owns the connection: AUTH, TLS, the database, reconnection and closing. The bridge refuses at
 * construction what the client reports reliably as unsafe for the adapters: a client-side key prefix (the scripts
 * derive keys inside, so a prefix would split them), an aggregate (cluster, sentinel or replication) connection,
 * and a non-positive connect or read/write timeout. Predis does not re-run a command by itself.
 */
final readonly class PredisScriptClient implements ScriptClientInterface
{
    /**
     * @throws LogicException When the client is configured in a way the adapters cannot use.
     */
    public function __construct(private ClientInterface $client)
    {
        $options = $client->getOptions();
        $prefix = $options->prefix ?? null;

        if ($prefix !== null) {
            throw new LogicException('A client-side key prefix is not supported: pass the prefix to the adapter instead.');
        }

        $connection = $client->getConnection();

        if ($connection instanceof AggregateConnectionInterface || !$connection instanceof NodeConnectionInterface) {
            throw new LogicException('Only a single-node connection is supported.');
        }

        $parameters = $connection->getParameters();

        foreach (['timeout', 'read_write_timeout'] as $name) {
            $value = self::parameter($parameters, $name);

            // Explicit and finite: an absent value falls back to the PHP default socket timeout, which the
            // consumer's ini controls, so no bound the adapters could rely on is proven.
            if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
                throw new LogicException('Set the connection parameters "timeout" and "read_write_timeout" explicitly, as positive seconds.');
            }

            $seconds = (float) $value;

            if (!is_finite($seconds) || $seconds <= 0.0) {
                throw new LogicException('The connection timeouts must be positive and finite.');
            }
        }
    }

    /** One connection parameter as it was configured, or `null` when unset (the library's stubs type it by version). */
    private static function parameter(object $parameters, string $name): mixed
    {
        return $parameters->{$name} ?? null;
    }

    public function eval(string $script, array $keys, array $arguments): int|string|array|null
    {
        $reply = $this->client->executeCommand(
            $this->client->createCommand('EVAL', [$script, count($keys), ...$keys, ...$arguments]),
        );

        if ($reply instanceof ErrorInterface) {
            throw new RuntimeException('The Redis server rejected the script.');
        }

        return self::normalize($reply);
    }

    /** @return int|string|list<mixed>|null */
    private static function normalize(mixed $reply): int|string|array|null
    {
        if ($reply === null) {
            return null;
        }

        if (is_int($reply) || is_string($reply)) {
            return $reply;
        }

        if (is_array($reply) && array_is_list($reply)) {
            return array_map(self::normalize(...), $reply);
        }

        throw new RuntimeException('The Redis client returned a reply of an unsupported type.');
    }
}
