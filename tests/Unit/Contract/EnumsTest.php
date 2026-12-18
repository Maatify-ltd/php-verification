<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Contract;

use Maatify\Verification\Enum\ConsumeMode;
use Maatify\Verification\Enum\ErasureStatus;
use Maatify\Verification\Enum\FlowState;
use Maatify\Verification\Enum\IssueMode;
use Maatify\Verification\Enum\TransactionOwnership;
use PHPUnit\Framework\TestCase;

/**
 * The flow lifecycle is closed and shared with the schema: ten states, three live, one slot rule.
 */
final class EnumsTest extends TestCase
{
    public function testFlowStateHasExactlyTheTenDesignedStatesWithStorageSpelling(): void
    {
        $values = array_map(static fn(FlowState $state): string => $state->value, FlowState::cases());

        self::assertSame([
            'open', 'active', 'consuming', 'consumed', 'expired',
            'exhausted', 'superseded', 'invalidated', 'released', 'consume_unconfirmed',
        ], $values);
    }

    public function testLiveStatesAreOpenActiveAndConsumingOnly(): void
    {
        $live = array_values(array_map(
            static fn(FlowState $state): string => $state->value,
            array_filter(FlowState::cases(), static fn(FlowState $state): bool => $state->isLive()),
        ));

        self::assertSame(['open', 'active', 'consuming'], $live);
    }

    public function testTerminalIsTheExactComplementOfLive(): void
    {
        foreach (FlowState::cases() as $state) {
            self::assertNotSame($state->isLive(), $state->isTerminal(), $state->value);
        }

        self::assertTrue(FlowState::ConsumeUnconfirmed->isTerminal());
        self::assertTrue(FlowState::Released->isTerminal());
    }

    public function testSlotHolderEqualsLiveAsTheDatabaseInvariantRequires(): void
    {
        foreach (FlowState::cases() as $state) {
            self::assertSame($state->isLive(), $state->holdsActiveSlot(), $state->value);
        }
    }

    public function testErasureStatusClearness(): void
    {
        self::assertTrue(ErasureStatus::Erased->isClear());
        self::assertTrue(ErasureStatus::NotApplicable->isClear());
        self::assertFalse(ErasureStatus::NotErasable->isClear());
        self::assertFalse(ErasureStatus::Failed->isClear());
    }

    public function testModeEnumsExposeOnlyTheDesignedChoices(): void
    {
        self::assertSame(['immediate_consume', 'transactional_consume'], array_column(ConsumeMode::cases(), 'value'));
        self::assertSame(['library', 'consumer'], array_column(TransactionOwnership::cases(), 'value'));
        self::assertSame(['replace_active', 'only_if_no_active'], array_column(IssueMode::cases(), 'value'));
    }
}
