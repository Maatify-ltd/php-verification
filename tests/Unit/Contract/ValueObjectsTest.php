<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Contract;

use Maatify\Verification\Exception\InvalidIdentifierException;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\VerificationPurpose;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Byte-exact identity rules of design section 3.5: no silent normalization, one format everywhere.
 */
final class ValueObjectsTest extends TestCase
{
    private static function refuses(callable $build): bool
    {
        try {
            $build();
        } catch (InvalidIdentifierException) {
            return true;
        }

        return false;
    }

    /** @return iterable<string, array{string}> */
    public static function invalidTypeOrPurpose(): iterable
    {
        yield 'empty' => [''];
        yield 'upper case' => ['Customer'];
        yield 'leading digit' => ['1customer'];
        yield 'leading underscore' => ['_customer'];
        yield 'hyphen' => ['cust-omer'];
        yield 'space' => ['cust omer'];
        yield 'trailing newline' => ["customer\n"];
        yield 'non ascii' => ["cust\u{00F6}mer"];
        yield 'nul byte' => ["cust\0omer"];
    }

    #[DataProvider('invalidTypeOrPurpose')]
    public function testActorTypeRejectsInvalidSpelling(string $value): void
    {
        $this->expectException(InvalidIdentifierException::class);
        new ActorType($value);
    }

    #[DataProvider('invalidTypeOrPurpose')]
    public function testPurposeRejectsInvalidSpelling(string $value): void
    {
        $this->expectException(InvalidIdentifierException::class);
        new VerificationPurpose($value);
    }

    public function testLengthBoundaries(): void
    {
        self::assertSame(32, strlen((new ActorType('a' . str_repeat('b', 31)))->value));
        self::assertSame(64, strlen((new VerificationPurpose('a' . str_repeat('b', 63)))->value));
        self::assertSame(64, strlen((new ActorKey(new ActorType('customer'), str_repeat('A', 64)))->id));

        foreach ([
            static fn() => new ActorType('a' . str_repeat('b', 32)),
            static fn() => new VerificationPurpose('a' . str_repeat('b', 64)),
            static fn() => new ActorKey(new ActorType('customer'), str_repeat('A', 65)),
        ] as $tooLong) {
            self::assertTrue(self::refuses($tooLong), 'A value over the maximum length was accepted.');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function invalidActorIds(): iterable
    {
        yield 'empty' => [''];
        yield 'space' => ['a b'];
        yield 'at sign' => ['user@example.com'];
        yield 'plus' => ['a+b'];
        yield 'slash' => ['a/b'];
        yield 'trailing newline' => ["abc\n"];
        yield 'non ascii' => ["abc\u{00F6}"];
    }

    #[DataProvider('invalidActorIds')]
    public function testActorKeyRejectsInvalidIds(string $id): void
    {
        $this->expectException(InvalidIdentifierException::class);
        new ActorKey(new ActorType('customer'), $id);
    }

    public function testActorIdKeepsItsDocumentedAlphabetAndCase(): void
    {
        $id = 'Az09._:-';

        self::assertSame($id, (new ActorKey(new ActorType('customer'), $id))->id);
    }

    public function testComparisonIsByteExactAndCaseSensitive(): void
    {
        $type = new ActorType('customer');

        self::assertFalse((new ActorKey($type, '5'))->equals(new ActorKey($type, '005')));
        self::assertFalse((new ActorKey($type, 'ABC'))->equals(new ActorKey($type, 'abc')));
        self::assertTrue((new ActorKey($type, 'abc'))->equals(new ActorKey(new ActorType('customer'), 'abc')));
        self::assertFalse((new ActorKey($type, 'abc'))->equals(new ActorKey(new ActorType('operator'), 'abc')));
        self::assertFalse((new ActorType('customer'))->equals(new ActorType('operator')));
        self::assertTrue((new VerificationPurpose('password_reset'))->equals(new VerificationPurpose('password_reset')));
        self::assertFalse((new VerificationPurpose('password_reset'))->equals(new VerificationPurpose('email_verification')));
    }

    public function testCanonicalFormIsLengthPrefixed(): void
    {
        self::assertSame('v1:8:customer:2:42', (new ActorKey(new ActorType('customer'), '42'))->canonical());
    }

    public function testCanonicalFormNeverCollidesAcrossDifferentActors(): void
    {
        $keys = [
            new ActorKey(new ActorType('type_a'), '12'),
            new ActorKey(new ActorType('type_b'), '12'),
            new ActorKey(new ActorType('type_a'), '123'),
            new ActorKey(new ActorType('type_a'), '1:2'),
            new ActorKey(new ActorType('type_a1'), '2'),
            new ActorKey(new ActorType('a'), '6:type_a:2:12'),
        ];

        $canonical = array_map(static fn(ActorKey $key): string => $key->canonical(), $keys);

        self::assertCount(count($canonical), array_unique($canonical));
    }

    public function testFlowIdIsPositive(): void
    {
        self::assertSame(1, (new FlowId(1))->value);
        self::assertTrue((new FlowId(7))->equals(new FlowId(7)));
        self::assertFalse((new FlowId(7))->equals(new FlowId(8)));

        foreach ([0, -1, PHP_INT_MIN] as $invalid) {
            self::assertTrue(self::refuses(static fn() => new FlowId($invalid)), 'A non-positive flow id was accepted.');
        }
    }
}
