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
        return new DateTimeZone('UTC');
    }

    /**
     * @param string $interval A relative modifier for `DateTimeImmutable::modify()`, such as `+61 seconds`.
     */
    public function advance(string $interval): void
    {
        $this->now = $this->now->modify($interval);
    }
}
