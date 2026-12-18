<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Docs;

use Maatify\Verification\Enum\CodeKind;
use Maatify\Verification\Enum\FlowState;
use PHPUnit\Framework\TestCase;

/**
 * `schema/README.md` is the single record of the logical schema names and the stored state spelling, so it must
 * agree with the code that will be bound to it (build plan P1: reconcile naming and `consume_unconfirmed`).
 */
final class SchemaNamingDocTest extends TestCase
{
    private static function readme(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/schema/README.md');
    }

    public function testEveryFlowStateIsDocumentedWithItsStorageSpelling(): void
    {
        $readme = self::readme();

        foreach (FlowState::cases() as $state) {
            self::assertStringContainsString('| `' . $state->value . '` |', $readme, $state->value);
        }
    }

    public function testTheDocumentedLiveAndSlotColumnsMatchTheEnum(): void
    {
        $rows = [];
        preg_match_all('/^\| `([a-z_]+)` \| (yes|no) \| (yes|no) \| (yes|no) \|/m', self::readme(), $rows, PREG_SET_ORDER);
        self::assertCount(count(FlowState::cases()), $rows);

        foreach ($rows as [, $value, $live, $slot, $terminal]) {
            $state = FlowState::from($value);
            self::assertSame($state->isLive(), $live === 'yes', $value . ' live');
            self::assertSame($state->holdsActiveSlot(), $slot === 'yes', $value . ' slot');
            self::assertSame($state->isTerminal(), $terminal === 'yes', $value . ' terminal');
        }
    }

    public function testCodeKindsAreDocumented(): void
    {
        foreach (CodeKind::cases() as $kind) {
            self::assertStringContainsString('`' . $kind->value . '`', self::readme());
        }
    }

    public function testTheDesignedColumnNamesAreAllRecorded(): void
    {
        $readme = self::readme();

        foreach ([
            'latest_flow_id', 'failure_total', 'failure_base', 'failure_window_started_at',
            'active_slot', 'flow_attempts', 'max_attempts', 'code_id', 'consume_token', 'consume_until',
            'budget_mark', 'ended_at', 'key_version', 'fingerprint',
        ] as $column) {
            self::assertStringContainsString('`' . $column . '`', $readme, $column);
        }
    }

    public function testNoDdlShipsInThisStage(): void
    {
        self::assertSame([], glob(dirname(__DIR__, 3) . '/schema/*.sql') ?: []);
        self::assertStringNotContainsString('CREATE TABLE', self::readme());
    }
}
