<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Psr\Clock\ClockInterface;

final class MutableClock implements ClockInterface
{
    private \DateTimeImmutable $now;

    public function __construct(int $timestamp)
    {
        $this->now = new \DateTimeImmutable('@' . $timestamp);
    }

    public function advanceTo(int $timestamp): void
    {
        $this->now = new \DateTimeImmutable('@' . $timestamp);
    }

    #[\Override]
    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }
}
