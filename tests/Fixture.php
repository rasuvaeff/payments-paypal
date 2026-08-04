<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

final class Fixture
{
    public static function read(string $name): string
    {
        $value = file_get_contents(__DIR__ . '/../fixtures/v1/' . $name . '.json');
        if (!is_string($value)) {
            throw new \RuntimeException('Fixture not found');
        }

        return $value;
    }

    private function __construct() {}
}
