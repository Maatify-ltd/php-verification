<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Contract;

use Maatify\Verification\Contract\ErasableIssuanceThrottleInterface;
use Maatify\Verification\Contract\HashKeyProviderInterface;
use Maatify\Verification\Contract\IssuanceThrottleInterface;
use Maatify\Verification\Contract\VerificationReadCacheInterface;
use Maatify\Verification\Adapter\Redis\ScriptClientInterface;
use Maatify\Verification\Service\VerificationServiceInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use SensitiveParameter;
use Maatify\Verification\Management\Service\VerificationManagementQueryInterface;

/**
 * Pins the exposed interfaces (gate G1). Any change to a signature below is a contract change and must be made
 * deliberately, together with `VERIFICATION_PACKAGE_REFERENCE.md`.
 */
final class PublicSurfaceTest extends TestCase
{
    /**
     * @param class-string $interface
     *
     * @return array<string, string> method name => normalized signature
     */
    private static function signatures(string $interface): array
    {
        $signatures = [];

        foreach ((new ReflectionClass($interface))->getMethods() as $method) {
            $signatures[$method->getName()] = self::signature($method);
        }

        ksort($signatures);

        return $signatures;
    }

    private static function signature(ReflectionMethod $method): string
    {
        $parameters = array_map(
            static function (ReflectionParameter $parameter): string {
                $type = $parameter->getType();
                self::assertInstanceOf(ReflectionNamedType::class, $type, 'Every parameter has one named type.');
                $text = ($type->allowsNull() && $type->getName() !== 'mixed' ? '?' : '') . self::short($type->getName())
                    . ' $' . $parameter->getName();

                if ($parameter->isDefaultValueAvailable()) {
                    $default = $parameter->getDefaultValue();
                    $text .= ' = ' . ($default instanceof \UnitEnum ? $default::class . '::' . $default->name : var_export($default, true));
                }

                if ($parameter->getAttributes(SensitiveParameter::class) !== []) {
                    $text = '#[Sensitive] ' . $text;
                }

                return $text;
            },
            $method->getParameters(),
        );
        $return = $method->getReturnType();
        self::assertInstanceOf(ReflectionNamedType::class, $return, 'Every method declares its return type.');

        return $method->getName() . '(' . implode(', ', $parameters) . '): '
            . ($return->allowsNull() && $return->getName() !== 'mixed' ? '?' : '') . self::short($return->getName());
    }

    private static function short(string $type): string
    {
        $position = strrpos($type, '\\');

        return $position === false ? $type : substr($type, $position + 1);
    }

    public function testTheServiceExposesExactlyTheElevenOperations(): void
    {
        self::assertSame([
            'eraseActor' => 'eraseActor(ActorKey $actor): ErasureReportDTO',
            'finalizeConsumption' => 'finalizeConsumption(#[Sensitive] ConsumeReservation $reservation): CacheInvalidationHandleInterface',
            'inspect' => 'inspect(ActorKey $actor, VerificationPurpose $purpose, ReadConsistencyEnum $consistency = '
                . 'Maatify\Verification\Enum\ReadConsistencyEnum::Fresh): FlowViewDTO',
            'invalidateAllFor' => 'invalidateAllFor(ActorKey $actor, ?VerificationPurpose $purpose = NULL, '
                . 'TransactionOwnershipEnum $ownership = Maatify\Verification\Enum\TransactionOwnershipEnum::Library): InvalidationReportDTO',
            'issue' => 'issue(ActorKey $actor, VerificationPurpose $purpose, IssueModeEnum $mode = '
                . 'Maatify\Verification\Enum\IssueModeEnum::ReplaceActive): IssueOutcomeInterface',
            'latestFlow' => 'latestFlow(ActorKey $actor, VerificationPurpose $purpose): ?LatestFlowDTO',
            'materialize' => 'materialize(FlowId $flowId): IssuedCode',
            'prepareWithoutCode' => 'prepareWithoutCode(FlowId $flowId): void',
            'releaseConsumption' => 'releaseConsumption(#[Sensitive] ConsumeReservation $reservation): bool',
            'releaseIssuance' => 'releaseIssuance(#[Sensitive] IssuedCode $issued, TransactionOwnershipEnum $ownership = '
                . 'Maatify\Verification\Enum\TransactionOwnershipEnum::Library): bool',
            'startFlow' => 'startFlow(ActorKey $actor, VerificationPurpose $purpose, IssueModeEnum $mode = '
                . 'Maatify\Verification\Enum\IssueModeEnum::ReplaceActive, TransactionOwnershipEnum $ownership = '
                . 'Maatify\Verification\Enum\TransactionOwnershipEnum::Library): StartOutcomeInterface',
            'verify' => 'verify(ActorKey $actor, VerificationPurpose $purpose, #[Sensitive] string $code, '
                . '?FlowId $flowId = NULL, ConsumeModeEnum $mode = Maatify\Verification\Enum\ConsumeModeEnum::ImmediateConsume): '
                . 'VerificationSuccessDTO',
        ], self::signatures(VerificationServiceInterface::class));
    }

    public function testTheManagementSearchExposesExactlyItsTwoReads(): void
    {
        self::assertSame([
            'searchFlows' => 'searchFlows(FlowSearchCriteria $criteria): PageResultDTO',
            'searchScopes' => 'searchScopes(ScopeSearchCriteria $criteria): PageResultDTO',
        ], self::signatures(VerificationManagementQueryInterface::class));
    }

    public function testTheThrottleContract(): void
    {
        self::assertSame([
            'assertAllowed' => 'assertAllowed(ActorType $actorType, string $actorId, VerificationPurpose $purpose): void',
        ], self::signatures(IssuanceThrottleInterface::class));

        self::assertTrue((new ReflectionClass(ErasableIssuanceThrottleInterface::class))->implementsInterface(IssuanceThrottleInterface::class));
        self::assertSame(
            'eraseActor(ActorType $actorType, string $actorId): void',
            self::signatures(ErasableIssuanceThrottleInterface::class)['eraseActor'],
        );
    }

    public function testTheReadCacheContract(): void
    {
        self::assertSame([
            'beginRead' => 'beginRead(ActorKey $actor): ReadToken',
            'get' => 'get(ActorKey $actor, VerificationPurpose $purpose): ?FlowViewDTO',
            'invalidateActor' => 'invalidateActor(ActorKey $actor): void',
            'put' => 'put(ReadToken $token, VerificationPurpose $purpose, FlowViewDTO $view, int $ttlSeconds): bool',
        ], self::signatures(VerificationReadCacheInterface::class));
    }

    /** The one port of the optional Redis layer (design 3.2): a single method, nothing else is asked of a client. */
    public function testTheRedisScriptClientPort(): void
    {
        $methods = (new ReflectionClass(ScriptClientInterface::class))->getMethods();

        self::assertCount(1, $methods);
        self::assertSame('eval', $methods[0]->getName());
        self::assertSame(['script' => 'string', 'keys' => 'array', 'arguments' => 'array'], array_combine(
            array_map(static fn(ReflectionParameter $p): string => $p->getName(), $methods[0]->getParameters()),
            array_map(static fn(ReflectionParameter $p): string => (string) $p->getType(), $methods[0]->getParameters()),
        ));
        $return = (string) $methods[0]->getReturnType();
        $parts = explode('|', $return);
        sort($parts);
        self::assertSame(['array', 'int', 'null', 'string'], $parts, 'The reply is nil, an integer, a string or a list, nothing else.');
    }

    public function testTheKeyProviderContract(): void
    {
        self::assertSame([
            'currentKeyVersion' => 'currentKeyVersion(): int',
            'masterKey' => 'masterKey(int $keyVersion): string',
        ], self::signatures(HashKeyProviderInterface::class));
        self::assertSame(32, HashKeyProviderInterface::MIN_KEY_BYTES);
    }

    public function testThePackageDefinesNoTransactionManagerOfItsOwn(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src'));

        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                self::assertDoesNotMatchRegularExpression(
                    '/class\s+\w*Transaction(Manager|Runner)\b/',
                    (string) file_get_contents($file->getPathname()),
                    $file->getPathname() . ' defines its own transaction manager (design D18).',
                );
            }
        }
    }
}
