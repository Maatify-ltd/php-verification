<?php

declare(strict_types=1);

namespace Maatify\Verification\Management\Criteria;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\Verification\Exception\InvalidValueException;

/**
 * The input rules that the search criteria share.
 *
 * @internal
 */
final class CriteriaRules
{
    private function __construct() {}

    /**
     * An actor id, or the beginning of one: the characters and length of an actor id.
     *
     * @throws InvalidValueException When the text could not be part of any actor id.
     */
    public static function actorId(?string $value, string $name): void
    {
        if ($value !== null && preg_match('/\A[A-Za-z0-9._:-]{1,64}\z/', $value) !== 1) {
            throw new InvalidValueException($name . ' must match [A-Za-z0-9._:-]{1,64}.');
        }
    }

    /**
     * A half-open window `[from, until)`.
     *
     * @throws InvalidValueException When a bound is outside the years 1000 to 9999 in UTC, which the database
     *     cannot hold, or when both bounds are given and `from` is not before `until`.
     */
    public static function window(?DateTimeImmutable $from, ?DateTimeImmutable $until, string $name): void
    {
        foreach ([$from, $until] as $bound) {
            $year = $bound === null ? null : (int) $bound->setTimezone(new DateTimeZone('UTC'))->format('Y');

            if ($year !== null && ($year < 1000 || $year > 9999)) {
                throw new InvalidValueException('A bound of the ' . $name . ' window must lie within the years 1000 to 9999 in UTC.');
            }
        }

        if ($from !== null && $until !== null && $from >= $until) {
            throw new InvalidValueException('The ' . $name . ' window must start before it ends.');
        }
    }
}
