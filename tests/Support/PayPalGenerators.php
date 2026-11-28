<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests\Support;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;

/**
 * PayPal capture and order statuses: every documented value of
 * `capture_status` / `order_status` (paypal-rest-api-specifications) plus
 * undocumented ones, so the whole status table is exercised.
 */
final class PayPalGenerators
{
    public const array CAPTURE_STATUSES = ['COMPLETED', 'DECLINED', 'PARTIALLY_REFUNDED', 'PENDING', 'REFUNDED', 'FAILED'];
    public const array ORDER_STATUSES = ['CREATED', 'SAVED', 'APPROVED', 'VOIDED', 'COMPLETED', 'PAYER_ACTION_REQUIRED'];

    /** @return array<string, ArbitraryInterface> */
    public static function captureStatus(): array
    {
        return ['status' => self::status(known: self::CAPTURE_STATUSES)];
    }

    /** @return array<string, ArbitraryInterface> */
    public static function orderWithCapture(): array
    {
        return [
            'orderStatus' => self::status(known: self::ORDER_STATUSES),
            'captureStatus' => Gen::nullable(self::status(known: self::CAPTURE_STATUSES)),
        ];
    }

    /** @return array<string, ArbitraryInterface> */
    public static function requestId(): array
    {
        return [
            'key' => Gen::stringFrom('abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-_.:', 1, 255),
            'operation' => Gen::elements(['create', 'capture', 'refund']),
        ];
    }

    /**
     * @param list<string> $known
     * @return ArbitraryInterface<string>
     */
    private static function status(array $known): ArbitraryInterface
    {
        return Gen::frequency([
            [5, Gen::elements($known)],
            [1, Gen::stringFrom('ABCDEFGHIJKLMNOPQRSTUVWXYZ_', 1, 30)],
        ]);
    }

    private function __construct() {}
}
