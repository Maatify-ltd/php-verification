<?php

declare(strict_types=1);

namespace Maatify\Verification\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use Fiber;
use Maatify\SharedCommon\Contracts\ClockInterface;

/**
 * A test clock that can suspend the fiber reading it, once, so a test places another call exactly at the moment a
 * cache method reads the time. Outside a fiber, or when not armed, it is a plain clock the test moves by hand.
 */
final class SuspendingClock implements ClockInterface
{
    private bool $armed = false;

    public function __construct(private DateTimeImmutable $now) {}

    public static function at(string $utc): self
    {
        return new self(new DateTimeImmutable($utc, new DateTimeZone('UTC')));
    }

    /** The next read of the time inside a fiber suspends that fiber. */
    public function suspendNextRead(): void
    {
        $this->armed = true;
    }

    public function now(): DateTimeImmutable
    {
        if ($this->armed && Fiber::getCurrent() !== null) {
            $this->armed = false;
            Fiber::suspend();
        }

        return $this->now;
    }

    public function getTimezone(): DateTimeZone
    {
        return $this->now->getTimezone();
    }

    public function advance(int $seconds): void
    {
        $this->now = $this->now->modify('+' . $seconds . ' seconds');
    }
}
