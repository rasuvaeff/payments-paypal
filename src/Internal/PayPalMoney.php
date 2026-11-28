<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Internal;

use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\Money;

/**
 * Converts between the core's ISO 4217 minor units and PayPal's decimal
 * `value` string.
 *
 * PayPal writes most currencies with their ISO exponent, but HUF and TWD
 * (ISO exponent 2) are zero-decimal at PayPal: "no decimal places or
 * fractions" (https://developer.paypal.com/reference/currency-codes/). The
 * core counts fillér and cents for them, so an amount must be a whole forint
 * or dollar — divisible by 100 — and goes out as `minorUnits / 100`.
 *
 * @internal
 */
final class PayPalMoney
{
    private const array ZERO_EXPONENT = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    private const array THREE_EXPONENT = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];
    private const array ZERO_DECIMAL_AT_PAYPAL = ['HUF', 'TWD'];
    private const int WHOLE_UNIT = 100;

    /**
     * @throws \InvalidArgumentException when PayPal cannot represent the amount exactly
     */
    public static function encode(Money $money): string
    {
        if (in_array($money->currency, self::ZERO_DECIMAL_AT_PAYPAL, strict: true)) {
            if ($money->minorUnits % self::WHOLE_UNIT !== 0) {
                throw new \InvalidArgumentException(
                    'PayPal accepts ' . $money->currency . ' only in whole units (minor units divisible by 100)',
                );
            }

            return (string) intdiv($money->minorUnits, self::WHOLE_UNIT);
        }

        $exponent = self::exponent(currency: $money->currency);

        if ($exponent === 0) {
            return (string) $money->minorUnits;
        }

        $factor = $exponent === 3 ? 1000 : 100;

        return intdiv($money->minorUnits, $factor) . '.' . str_pad((string) ($money->minorUnits % $factor), $exponent, '0', STR_PAD_LEFT);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function decode(array $payload): Money
    {
        $currency = PayPalPayload::string(payload: $payload, key: 'currency_code');
        $value = PayPalPayload::string(payload: $payload, key: 'value');
        $wholeUnits = in_array($currency, self::ZERO_DECIMAL_AT_PAYPAL, strict: true);
        $exponent = $wholeUnits ? 0 : self::exponent(currency: $currency);
        $pattern = $exponent === 0 ? '/^[0-9]+\z/' : '/^[0-9]+\.[0-9]{' . $exponent . '}\z/';

        if (preg_match($pattern, $value) !== 1) {
            throw new MalformedResponseException('PayPal amount has invalid precision for ' . $currency);
        }

        // FILTER_VALIDATE_INT refuses leading zeros, so "0.05" and "0.00"
        // must lose them first.
        $digits = ltrim(str_replace('.', '', $value), '0');
        $minor = filter_var($digits === '' ? '0' : $digits, FILTER_VALIDATE_INT);

        if (!is_int($minor) || ($wholeUnits && $minor > intdiv(PHP_INT_MAX, self::WHOLE_UNIT))) {
            throw new MalformedResponseException('PayPal amount is outside the supported integer range');
        }

        try {
            return new Money(minorUnits: $wholeUnits ? $minor * self::WHOLE_UNIT : $minor, currency: $currency);
        } catch (\InvalidArgumentException $exception) {
            throw new MalformedResponseException('PayPal response contains invalid money', previous: $exception);
        }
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
