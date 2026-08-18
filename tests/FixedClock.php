<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Psr\Clock\ClockInterface;

final readonly class FixedClock implements ClockInterface
{
    public const int NOW = 1_785_837_780;

    public function __construct(private \DateTimeImmutable $now = new \DateTimeImmutable('@' . self::NOW)) {}

    #[\Override]
    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }
}
