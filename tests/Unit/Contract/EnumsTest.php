<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Contract;

use Maatify\Verification\Enum\ConsumeModeEnum;
use Maatify\Verification\Enum\ErasureStatusEnum;
use Maatify\Verification\Enum\FlowStateEnum;
use Maatify\Verification\Enum\IssueModeEnum;
use Maatify\Verification\Enum\TransactionOwnershipEnum;
use PHPUnit\Framework\TestCase;

/**
 * The flow lifecycle is closed and shared with the schema: ten states, three live, one slot rule.
 */
final class EnumsTest extends TestCase
{
    public function testFlowStateHasExactlyTheTenDesignedStatesWithStorageSpelling(): void
    {
        $values = array_map(static fn(FlowStateEnum $state): string => $state->value, FlowStateEnum::cases());

        self::assertSame([
            'open', 'active', 'consuming', 'consumed', 'expired',
            'exhausted', 'superseded', 'invalidated', 'released', 'consume_unconfirmed',
        ], $values);
    }

    public function testLiveStatesAreOpenActiveAndConsumingOnly(): void
    {
        $live = array_values(array_map(
            static fn(FlowStateEnum $state): string => $state->value,
            array_filter(FlowStateEnum::cases(), static fn(FlowStateEnum $state): bool => $state->isLive()),
        ));

        self::assertSame(['open', 'active', 'consuming'], $live);
    }

    public function testTerminalIsTheExactComplementOfLive(): void
    {
        foreach (FlowStateEnum::cases() as $state) {
            self::assertNotSame($state->isLive(), $state->isTerminal(), $state->value);
        }

        self::assertTrue(FlowStateEnum::ConsumeUnconfirmed->isTerminal());
        self::assertTrue(FlowStateEnum::Released->isTerminal());
    }

    public function testSlotHolderEqualsLiveAsTheDatabaseInvariantRequires(): void
    {
        foreach (FlowStateEnum::cases() as $state) {
            self::assertSame($state->isLive(), $state->holdsActiveSlot(), $state->value);
        }
    }

    public function testErasureStatusClearness(): void
    {
        self::assertTrue(ErasureStatusEnum::Erased->isClear());
        self::assertTrue(ErasureStatusEnum::NotApplicable->isClear());
        self::assertFalse(ErasureStatusEnum::NotErasable->isClear());
        self::assertFalse(ErasureStatusEnum::Failed->isClear());
    }

    public function testModeEnumsExposeOnlyTheDesignedChoices(): void
    {
        self::assertSame(['immediate_consume', 'transactional_consume'], array_column(ConsumeModeEnum::cases(), 'value'));
        self::assertSame(['library', 'consumer'], array_column(TransactionOwnershipEnum::cases(), 'value'));
        self::assertSame(['replace_active', 'only_if_no_active'], array_column(IssueModeEnum::cases(), 'value'));
    }
}
