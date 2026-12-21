<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Unit\Docs;

use Maatify\Verification\Enum\CodeKindEnum;
use Maatify\Verification\Enum\FlowStateEnum;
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

        foreach (FlowStateEnum::cases() as $state) {
            self::assertStringContainsString('| `' . $state->value . '` |', $readme, $state->value);
        }
    }

    public function testTheDocumentedLiveAndSlotColumnsMatchTheEnum(): void
    {
        $rows = [];
        preg_match_all('/^\| `([a-z_]+)` \| (yes|no) \| (yes|no) \| (yes|no) \|/m', self::readme(), $rows, PREG_SET_ORDER);
        self::assertCount(count(FlowStateEnum::cases()), $rows);

        foreach ($rows as [, $value, $live, $slot, $terminal]) {
            $state = FlowStateEnum::from($value);
            self::assertSame($state->isLive(), $live === 'yes', $value . ' live');
            self::assertSame($state->holdsActiveSlot(), $slot === 'yes', $value . ' slot');
            self::assertSame($state->isTerminal(), $terminal === 'yes', $value . ' terminal');
        }
    }

    public function testCodeKindsAreDocumented(): void
    {
        foreach (CodeKindEnum::cases() as $kind) {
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

    public function testTheShippedDdlUsesEveryDocumentedColumn(): void
    {
        $sql = self::ddl();
        $columns = [];
        foreach (explode("\n", self::readme()) as $line) {
            if (preg_match('/^\| ((?:`[a-z_]+`(?:, )?)+) \|/', $line, $match) === 1) {
                preg_match_all('/`([a-z_]+)`/', $match[1], $names);
                foreach ($names[1] as $name) {
                    $columns[$name] = true;
                }
            }
        }

        foreach (array_keys($columns) as $column) {
            if (in_array($column, ['otp', 'token'], true) || FlowStateEnum::tryFrom($column) !== null) {
                continue;
            }

            self::assertStringContainsString('`' . $column . '`', $sql, $column);
        }

        foreach (['id', 'scope_id', 'actor_type', 'actor_id', 'purpose', 'created_at', 'expires_at', 'flow_id'] as $column) {
            self::assertStringContainsString('`' . $column . '`', $sql, $column);
        }
    }

    public function testTheDdlStateListEqualsTheEnumAndItsLiveSetEqualsTheLiveStates(): void
    {
        $sql = self::ddl();

        $expected = array_map(static fn(FlowStateEnum $s): string => $s->value, FlowStateEnum::cases());
        $liveExpected = array_values(array_map(
            static fn(FlowStateEnum $s): string => $s->value,
            array_filter(FlowStateEnum::cases(), static fn(FlowStateEnum $s): bool => $s->isLive()),
        ));
        sort($expected);
        sort($liveExpected);

        self::assertSame($expected, self::sqlList($sql, "/chk_maa_verification_ledger_state` CHECK \\(\\s*`state` IN \\(([^)]*)\\)/"));
        self::assertSame($liveExpected, self::sqlList($sql, "/live_holds_slot` CHECK \\(\\s*\\(`state` IN \\(([^)]*)\\)\\)/"));
        self::assertSame(['otp', 'token'], self::sqlList($sql, "/codes_kind` CHECK \\(`kind` IN \\(([^)]*)\\)/"));
    }

    /**
     * @return list<string> The sorted quoted values of the first capture group.
     */
    private static function sqlList(string $sql, string $pattern): array
    {
        $match = [];
        self::assertSame(1, preg_match($pattern, $sql, $match), $pattern);
        $values = array_map(static fn(string $v): string => trim($v, " '\n"), explode(',', $match[1] ?? ''));
        sort($values);

        return $values;
    }

    public function testTheReadmeIndexesTheShippedFileAndStaysFreeOfDdl(): void
    {
        self::assertFileExists(dirname(__DIR__, 3) . '/schema/001_verification_tables.sql');
        self::assertStringContainsString('001_verification_tables.sql', self::readme());
        self::assertStringNotContainsString('CREATE TABLE', self::readme());
    }

    private static function ddl(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/schema/001_verification_tables.sql');
    }
}
