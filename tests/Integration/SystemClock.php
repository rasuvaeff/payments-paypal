<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests\Integration;

use Psr\Clock\ClockInterface;

final readonly class SystemClock implements ClockInterface
{
    #[\Override]
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(timezone: new \DateTimeZone('UTC'));
    }
}
