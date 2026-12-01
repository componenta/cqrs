<?php

declare(strict_types=1);

namespace Componenta\CQRS\Clock;

use Componenta\Clock\Clock;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/** System wall clock returning the current time in UTC. */
final readonly class UtcClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return Clock::utc()->now();
    }
}
