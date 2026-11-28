<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests\Support;

use Rasuvaeff\Payments\Money;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;

/**
 * What PayPal expects in `value`, computed from `fixtures/currencies/paypal-amounts.json`
 * — the ISO 4217 exponents and PayPal's currency-codes page copied as data —
 * and never from the adapter's own tables.
 */
final class PayPalCurrencyOracle
{
    /**
     * @var array{isoExponents: array<string, int>, paypalCurrencies: list<string>, paypalNoDecimals: list<string>}|null
     */
    private static ?array $data = null;

    /**
     * @return array{isoExponents: array<string, int>, paypalCurrencies: list<string>, paypalNoDecimals: list<string>}
     */
    public static function data(): array
    {
        if (self::$data === null) {
            $contents = file_get_contents(__DIR__ . '/../../fixtures/currencies/paypal-amounts.json');
            \assert(is_string($contents));
            /** @var array{isoExponents: array<string, int>, paypalCurrencies: list<string>, paypalNoDecimals: list<string>} $decoded */
            $decoded = json_decode($contents, associative: true, flags: JSON_THROW_ON_ERROR);
            self::$data = $decoded;
        }

        return self::$data;
    }

    /** Decimal places PayPal's `value` carries for the currency. */
    public static function wireDecimals(string $currency): int
    {
        return in_array($currency, self::data()['paypalNoDecimals'], strict: true) ? 0 : self::isoExponent(currency: $currency);
    }

    public static function isoExponent(string $currency): int
    {
        return self::data()['isoExponents'][$currency] ?? throw new \LogicException('No ISO exponent for ' . $currency);
    }

    /** The `value` PayPal must receive for this money, or null when it cannot be sent exactly. */
    public static function expectedValue(Money $money): ?string
    {
        $decimals = self::wireDecimals(currency: $money->currency);
        $drop = 10 ** (self::isoExponent(currency: $money->currency) - $decimals);

        if ($money->minorUnits % $drop !== 0) {
            return null;
        }

        $units = intdiv($money->minorUnits, $drop);

        if ($decimals === 0) {
            return (string) $units;
        }

        $scale = 10 ** $decimals;

        return intdiv($units, $scale) . '.' . str_pad((string) ($units % $scale), $decimals, '0', STR_PAD_LEFT);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function moneyProperty(): array
    {
        $data = self::data();
        $currency = Gen::frequency([
            [3, Gen::elements($data['paypalCurrencies'])],
            [2, Gen::elements($data['paypalNoDecimals'])],
        ]);
        $minorUnits = Gen::frequency([
            [1, Gen::intBetween(0, 1_000_000_000_000)],
            [1, Gen::map(Gen::intBetween(0, 10_000_000_000), static fn(int $whole): int => $whole * 100)],
        ]);

        return [
            'money' => Gen::map(
                Gen::tuple($minorUnits, $currency),
                static function (array $drawn): Money {
                    [$minor, $code] = $drawn;
                    \assert(is_int($minor) && is_string($code));

                    return new Money(minorUnits: $minor, currency: $code);
                },
            ),
        ];
    }

    private function __construct() {}
}
