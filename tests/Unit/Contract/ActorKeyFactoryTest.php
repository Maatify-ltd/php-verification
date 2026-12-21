<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Contract;

use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Exception\ActorTypeRequiredException;
use Maatify\Verification\Exception\InvalidIdentifierException;
use Maatify\Verification\Exception\InvalidPolicyException;
use Maatify\Verification\Config\VerificationPolicy;
use Maatify\Verification\Config\VerificationPolicyRegistry;
use Maatify\Verification\Factory\ActorKeyFactory;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PHPUnit\Framework\TestCase;

/**
 * D11: the default actor type is applied in one pure resolver; the stored key is always explicit; no type and no
 * default fails closed.
 */
final class ActorKeyFactoryTest extends TestCase
{
    private static function registry(string $type): VerificationPolicyRegistry
    {
        return new VerificationPolicyRegistry([new VerificationPolicy(
            new ActorType($type),
            new VerificationPurpose('email_verification'),
            CodeKindEnum::Otp,
            6,
            600,
            5,
            10,
            3600,
            [60],
            3600,
        )]);
    }

    public function testAnExplicitTypeWinsOverTheDefault(): void
    {
        $key = (new ActorKeyFactory(new ActorType('customer')))->make('42', new ActorType('operator'));

        self::assertSame('operator', $key->type->value);
        self::assertSame('42', $key->id);
    }

    public function testTheDefaultIsAppliedAndTheKeyIsExplicit(): void
    {
        $key = (new ActorKeyFactory(new ActorType('customer')))->make('42');

        self::assertSame('v1:8:customer:2:42', $key->canonical());
    }

    public function testNoTypeAndNoDefaultFailsClosed(): void
    {
        $this->expectException(ActorTypeRequiredException::class);
        (new ActorKeyFactory())->make('42');
    }

    public function testAnInvalidIdIsStillRefusedWithADefault(): void
    {
        $this->expectException(InvalidIdentifierException::class);
        (new ActorKeyFactory(new ActorType('customer')))->make('a b');
    }

    public function testAnExplicitTypeWorksWithoutADefault(): void
    {
        self::assertSame('operator', (new ActorKeyFactory())->make('7', new ActorType('operator'))->type->value);
    }

    public function testADefaultMustBeRegisteredInAPolicyWhenARegistryIsGiven(): void
    {
        self::assertSame(
            'customer',
            (new ActorKeyFactory(new ActorType('customer'), self::registry('customer')))->make('1')->type->value,
        );

        $this->expectException(InvalidPolicyException::class);
        new ActorKeyFactory(new ActorType('operator'), self::registry('customer'));
    }

    public function testTheFactoryIsAPureResolverAndDoesNotTouchStorage(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Factory/ActorKeyFactory.php');

        self::assertDoesNotMatchRegularExpression('/\bPDO\b|->query\(|->exec\(|->prepare\(/', $source);
    }
}
