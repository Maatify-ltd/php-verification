<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\SharedCommon\Contracts\ClockInterface;

/**
 * A clock the test moves by hand; the engine's only source of time in tests.
 */
final class MutableClock implements ClockInterface
{
    public function __construct(private DateTimeImmutable $now) {}

    /**
     * @param string $utc A date-time understood by `DateTimeImmutable`, read as UTC.
     */
    public static function at(string $utc): self
    {
        return new self(new DateTimeImmutable($utc, new DateTimeZone('UTC')));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function getTimezone(): DateTimeZone
    {
        return $this->now->getTimezone();
    }

    /**
     * Moves the clock by elapsed time: the modifier is applied in UTC and the clock keeps its timezone, so a test
     * clock in a zone with a clock change still moves by exactly the time it names.
     *
     * @param string $interval A relative modifier for `DateTimeImmutable::modify()`, such as `+61 seconds`.
     */
    public function advance(string $interval): void
    {
        $this->now = $this->now->setTimezone(new DateTimeZone('UTC'))->modify($interval)->setTimezone($this->now->getTimezone());
    }

    /** The same instant as `$utc` (read as UTC), shown in `$zone`: one moment, another representation. */
    public static function atIn(string $utc, string $zone): self
    {
        return new self((new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($zone)));
    }
}
