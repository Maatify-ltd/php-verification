<?php

declare(strict_types=1);

namespace Maatify\Verification\Adapter\Redis\Client;

use Maatify\Verification\Exception\CapabilityUnavailableException;
use Maatify\Verification\Exception\VerificationInfrastructureException;
use Maatify\Verification\Exception\InvalidValueException;
use Maatify\Verification\Adapter\Redis\ScriptClientInterface;
use Predis\ClientInterface;
use Predis\Connection\AggregateConnectionInterface;
use Predis\Connection\NodeConnectionInterface;
use Predis\PredisException;
use Predis\Response\ErrorInterface;
use Predis\Retry\Retry;

/**
 * The bridge from a Predis client to {@see ScriptClientInterface}: transport normalization only. Nothing of the
 * client library is loaded until an instance exists, and an instance needs the client object itself.
 *
 * The consumer owns the connection: AUTH, TLS, the database, reconnection and closing. The bridge refuses at
 * construction what the client reports reliably as unsafe for the adapters: a client-side key prefix (the scripts
 * derive keys inside, so a prefix would split them), an aggregate (cluster, sentinel or replication) connection,
 * a connect or read/write timeout that is not set explicitly to a positive finite number, and automatic retries. A
 * script that changes state may already have run when a call ends ambiguously and must never run twice, and Predis
 * runs a command again when its `retry` connection parameter asks for it (it does not by default). The configuration
 * is read once, at construction: changing the client's options while it is wired is outside what the bridge can see
 * and is not supported.
 */
final readonly class PredisScriptClient implements ScriptClientInterface
{
    private ClientInterface $client;

    /**
     * @param object $client A `Predis\ClientInterface`.
     *
     * @throws CapabilityUnavailableException When `predis/predis` is not installed (it is an optional prerequisite).
     * @throws InvalidValueException When the object is not a Predis client, or is configured in a way the adapters cannot use (see the class description).
     */
    public function __construct(object $client)
    {
        if (!interface_exists(ClientInterface::class)) {
            throw new CapabilityUnavailableException('The Predis bridge needs predis/predis, which is not installed.');
        }

        if (!$client instanceof ClientInterface) {
            throw new InvalidValueException('The Predis bridge needs a Predis\\ClientInterface.');
        }

        $this->client = $client;
        $options = $client->getOptions();
        $prefix = $options->prefix ?? null;

        if ($prefix !== null) {
            throw new InvalidValueException('A client-side key prefix is not supported: pass the prefix to the adapter instead.');
        }

        $connection = $client->getConnection();

        if ($connection instanceof AggregateConnectionInterface || !$connection instanceof NodeConnectionInterface) {
            throw new InvalidValueException('Only a single-node connection is supported.');
        }

        $parameters = $connection->getParameters();

        foreach (['timeout', 'read_write_timeout'] as $name) {
            $value = self::parameter($parameters, $name);

            // Explicit and finite: an absent value falls back to the PHP default socket timeout, which the
            // consumer's ini controls, so no bound the adapters could rely on is proven.
            if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
                throw new InvalidValueException('Set the connection parameters "timeout" and "read_write_timeout" explicitly, as positive seconds.');
            }

            $seconds = (float) $value;

            if (!is_finite($seconds) || $seconds <= 0.0) {
                throw new InvalidValueException('The connection timeouts must be positive and finite.');
            }
        }

        $retry = self::parameter($parameters, 'retry');

        // Unset on a Predis version without the setting. A negative count means "without a limit".
        if ($retry !== null && (!$retry instanceof Retry || $retry->getRetries() !== 0)) {
            throw new InvalidValueException('Automatic retries on the client are not supported: a script that already ran must not run again.');
        }
    }

    /** One connection parameter as it was configured, or `null` when unset (the library's stubs type it by version). */
    private static function parameter(object $parameters, string $name): mixed
    {
        return $parameters->{$name} ?? null;
    }

    /**
     * Runs the script and normalizes the reply. The scripts of the adapters return no status reply; Predis hands over
     * a common one (`OK`) as an object, which is refused as an unsupported type, and any other as its text.
     *
     * @throws VerificationInfrastructureException When the command failed, the server rejected the script, or the
     *     reply has an unsupported type; not retryable.
     */
    public function eval(string $script, array $keys, array $arguments): int|string|array|null
    {
        try {
            $reply = $this->client->executeCommand(
                $this->client->createCommand('EVAL', [$script, count($keys), ...$keys, ...$arguments]),
            );
        } catch (PredisException $exception) {
            throw VerificationInfrastructureException::permanent('The Redis command failed.', $exception);
        }

        if ($reply instanceof ErrorInterface) {
            throw VerificationInfrastructureException::permanent('The Redis server rejected the script.');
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

        throw VerificationInfrastructureException::permanent('The Redis client returned a reply of an unsupported type.');
    }
}
