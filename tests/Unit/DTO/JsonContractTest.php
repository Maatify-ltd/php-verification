<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\DTO;

use DateTimeImmutable;
use DateTimeZone;
use JsonSerializable;
use Maatify\Verification\DTO\AlreadyActiveDTO;
use Maatify\Verification\DTO\CodeRowDTO;
use Maatify\Verification\DTO\CooldownActiveDTO;
use Maatify\Verification\DTO\ErasureReportDTO;
use Maatify\Verification\DTO\FlowRowDTO;
use Maatify\Verification\DTO\FlowViewDTO;
use Maatify\Verification\DTO\InvalidationReportDTO;
use Maatify\Verification\DTO\IssuedDTO;
use Maatify\Verification\DTO\LatestFlowDTO;
use Maatify\Verification\DTO\LedgerEntryDTO;
use Maatify\Verification\DTO\LiveFlowDTO;
use Maatify\Verification\DTO\PurgeReportDTO;
use Maatify\Verification\DTO\ScopeRowDTO;
use Maatify\Verification\DTO\StartedDTO;
use Maatify\Verification\DTO\VerificationSuccessDTO;
use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Enum\ErasureStatusEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\ValueObject\ConsumeReservation;
use Maatify\Verification\ValueObject\FlowId;
use Maatify\Verification\ValueObject\IssuedCode;
use PHPUnit\Framework\TestCase;
use Maatify\Verification\Management\DTO\FlowListItemDTO;
use Maatify\Verification\Management\DTO\ScopeListItemDTO;
use Maatify\Verification\Management\Enum\FlowStatusEnum;
use Maatify\Verification\ValueObject\ActorKey;
use Maatify\Verification\ValueObject\ActorType;
use Maatify\Verification\ValueObject\VerificationPurpose;

/**
 * The public JSON of every result is a contract (B5, D3 decision 3): the shape the results have always encoded to is
 * pinned by a fixture captured before the restructure, `JsonSerializable` only makes it explicit, and no secret
 * (raw code, fingerprint, reservation token) can appear in it, directly or inside a composite result.
 */
final class JsonContractTest extends TestCase
{
    private const string CODE = 'SECRET-CODE-4711';

    private const string FINGERPRINT = 'SECRET-FINGERPRINT-4711';

    private const string TOKEN = 'SECRET-TOKEN-4711';

    private static function at(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-06-01 10:00:00.250000', new DateTimeZone('UTC'));
    }

    private static function issued(): IssuedCode
    {
        return new IssuedCode(new FlowId(7), self::CODE, CodeKindEnum::Otp, self::at()->modify('+600 seconds'), self::FINGERPRINT);
    }

    private static function reservation(): ConsumeReservation
    {
        return new ConsumeReservation(new FlowId(7), self::TOKEN, self::at()->modify('+600 seconds'));
    }

    private static function actor(): ActorKey
    {
        return new ActorKey(new ActorType('customer'), '42');
    }

    private static function purpose(): VerificationPurpose
    {
        return new VerificationPurpose('email_verification');
    }

    /** @return array<string, JsonSerializable> */
    private static function results(): array
    {
        $flow = new FlowId(7);
        $until = self::at()->modify('+600 seconds');
        $live = new LiveFlowDTO($flow, $until, 2);

        return [
            'Started' => new StartedDTO($flow, $until),
            'AlreadyActive' => new AlreadyActiveDTO($flow),
            'AlreadyActiveNull' => new AlreadyActiveDTO(),
            'CooldownActive' => new CooldownActiveDTO(30, $flow),
            'CooldownActiveNull' => new CooldownActiveDTO(5),
            'Issued' => new IssuedDTO(self::issued()),
            'IssuedCode' => self::issued(),
            'VerificationSuccess' => new VerificationSuccessDTO($flow),
            'VerificationSuccessReserved' => new VerificationSuccessDTO($flow, self::reservation()),
            'ConsumeReservation' => self::reservation(),
            'FlowView' => new FlowViewDTO([$live], false, $until),
            'FlowViewEmpty' => new FlowViewDTO([], true, null),
            'LiveFlow' => $live,
            'LatestFlow' => new LatestFlowDTO($flow, self::at(), $until, 2, true),
            'LatestFlowExhausted' => new LatestFlowDTO($flow, self::at(), $until, 0, false),
            'ErasureReport' => new ErasureReportDTO(ErasureStatusEnum::Erased, ErasureStatusEnum::Failed, ErasureStatusEnum::NotApplicable),
            'InvalidationReport' => new InvalidationReportDTO(3, true),
            'PurgeReport' => new PurgeReportDTO(1, 2, 3, 4, 5),
            'FlowListItem' => new FlowListItemDTO($flow, self::actor(), self::purpose(), FlowStatusEnum::Consumed, self::at(), $until, self::at()->modify('+5 seconds'), 1, 3),
            'FlowListItemNoEnd' => new FlowListItemDTO($flow, self::actor(), self::purpose(), FlowStatusEnum::Pending, self::at(), $until, null, 0, 3),
            'ScopeListItem' => new ScopeListItemDTO(self::actor(), self::purpose(), self::at(), $flow, true, 2, 5, false, $until),
            'ScopeListItemNoPolicy' => new ScopeListItemDTO(self::actor(), self::purpose(), self::at(), null, false, null, null, null, null),
        ];
    }

    public function testEveryResultEncodesExactlyAsItAlwaysDid(): void
    {
        $expected = json_decode((string) file_get_contents(__DIR__ . '/fixtures/json-contract.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($expected);
        $actual = array_map(static fn(JsonSerializable $r): string|false => json_encode($r), self::results());

        self::assertSame($expected, $actual);
    }

    public function testNoSecretReachesAnyJsonDirectlyOrInsideAComposite(): void
    {
        $everything = json_encode([self::results(), new IssuedDTO(self::issued()), 'nested' => ['again' => new VerificationSuccessDTO(new FlowId(7), self::reservation())]]);
        self::assertIsString($everything);

        foreach ([self::CODE, self::FINGERPRINT, self::TOKEN] as $secret) {
            self::assertStringNotContainsString($secret, $everything);
        }
    }

    public function testASecretHolderIsNotReadableByAnyOtherWayEither(): void
    {
        foreach ([self::issued(), self::reservation()] as $holder) {
            self::assertStringNotContainsString('SECRET', print_r($holder, true));
            self::assertStringNotContainsString('SECRET', var_export(get_object_vars($holder), true));
            ob_start();
            var_dump($holder);
            self::assertStringNotContainsString('SECRET', (string) ob_get_clean());
        }
    }

    /** The internal storage rows hold the fingerprint and the reservation token; a dump of either shows neither. */
    public function testAStorageRowShowsItsSecretInNoDumpAndNoJson(): void
    {
        $until = self::at()->modify('+600 seconds');
        $flow = static fn(?string $token): FlowRowDTO => new FlowRowDTO(7, 3, FlowStateEnum::Consuming, 1, self::at(), $until, null, 1, 5, 9, $token, $token === null ? null : $until, 2);
        $rows = [$flow(self::TOKEN), new CodeRowDTO(9, 7, self::FINGERPRINT, CodeKindEnum::Otp, 1, self::at(), $until)];

        foreach ($rows as $row) {
            self::assertStringNotContainsString('SECRET', (string) json_encode($row));
            self::assertStringNotContainsString('SECRET', print_r($row, true));
            ob_start();
            var_dump($row);
            $dump = (string) ob_get_clean();
            self::assertStringNotContainsString('SECRET', $dump);
            self::assertStringContainsString('[redacted]', $dump, 'The dump says that a value is hidden.');
        }

        self::assertStringNotContainsString('[redacted]', print_r($flow(null), true), 'A flow that was never reserved hides nothing.');
    }

    public function testTheSecretHoldersCannotBeSerializedOrRestored(): void
    {
        foreach ([self::issued(), self::reservation()] as $holder) {
            $thrown = null;

            try {
                serialize($holder);
            } catch (\Throwable $e) {
                $thrown = $e::class;
            }

            self::assertSame(\Maatify\Verification\Exception\UnsupportedOperationException::class, $thrown);
        }
    }

    public function testTheViewIteratesItsLiveFlowsAndOnlyThem(): void
    {
        $until = self::at()->modify('+600 seconds');
        $live = new LiveFlowDTO(new FlowId(7), $until, 2);
        $view = new FlowViewDTO([$live], true, $until);

        self::assertSame([$live], iterator_to_array($view));
        self::assertTrue($view->exhausted, 'The rest of the view is untouched.');
        self::assertSame($until, $view->nextStartAllowedAt);
        self::assertSame([], iterator_to_array(new FlowViewDTO([], false, null)));
        self::assertCount(1, $view->liveFlows);
    }

    public function testTheInternalRowSnapshotsNeverEncodeASecret(): void
    {
        $at = self::at();
        $flow = new FlowRowDTO(1, 2, FlowStateEnum::Consuming, 1, $at, $at, null, 0, 3, 9, self::TOKEN, $at, 4);
        $code = new CodeRowDTO(9, 1, self::FINGERPRINT, CodeKindEnum::Otp, 1, $at, $at);
        $scope = new ScopeRowDTO(2, 'customer', 'actor-secret-id', 'email_verification', 1, 5, 2, $at, $at);
        $ledger = new LedgerEntryDTO(1, $at, FlowStateEnum::Open);

        $json = json_encode([$flow, $code, $scope, $ledger]);
        self::assertIsString($json);
        self::assertStringNotContainsString(self::TOKEN, $json);
        self::assertStringNotContainsString(self::FINGERPRINT, $json);
        self::assertStringNotContainsString('actor-secret-id', $json, 'The actor identity is not part of the scope snapshot JSON.');
        self::assertStringNotContainsString('consumeToken', $json);
        self::assertStringNotContainsString('fingerprint', $json);
    }
}
