<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Internal;

use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\Money;

/** @internal */
final class PayPalMoney
{
    private const array ZERO_EXPONENT = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    private const array THREE_EXPONENT = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    public static function encode(Money $money): string
    {
        $exponent = self::exponent(currency: $money->currency);
        if ($exponent === 0) {
            return (string) $money->minorUnits;
        }
        $factor = 10 ** $exponent;

        return intdiv($money->minorUnits, $factor) . '.' . str_pad((string) ($money->minorUnits % $factor), $exponent, '0', STR_PAD_LEFT);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function decode(array $payload): Money
    {
        $currency = PayPalPayload::string(payload: $payload, key: 'currency_code');
        $value = PayPalPayload::string(payload: $payload, key: 'value');
        $exponent = self::exponent(currency: $currency);
        $pattern = $exponent === 0 ? '/^[0-9]+\z/' : '/^[0-9]+\.[0-9]{' . $exponent . '}\z/';

        if (preg_match($pattern, $value) !== 1) {
            throw new MalformedResponseException('PayPal amount has invalid precision for ' . $currency);
        }
        $digits = str_replace('.', '', $value);
        $minor = filter_var($digits, FILTER_VALIDATE_INT);
        if (!is_int($minor) || $minor < 0) {
            throw new MalformedResponseException('PayPal amount is outside the supported integer range');
        }

        return new Money(minorUnits: $minor, currency: $currency);
    }

    private static function exponent(string $currency): int
    {
        if (in_array($currency, self::ZERO_EXPONENT, strict: true)) {
            return 0;
        }

        return in_array($currency, self::THREE_EXPONENT, strict: true) ? 3 : 2;
    }

    private function __construct() {}
}
