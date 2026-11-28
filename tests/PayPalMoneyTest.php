<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalMoney;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalPayload;
use Rasuvaeff\PaymentsPayPal\Tests\Support\PayPalCurrencyOracle;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

/**
 * `Money::$minorUnits` is the ISO 4217 minor unit (core 0.3 contract); PayPal
 * writes HUF and TWD without decimals
 * (https://developer.paypal.com/reference/currency-codes/).
 */
#[Test]
#[Covers(PayPalMoney::class)]
#[Covers(PayPalPayload::class)]
final class PayPalMoneyTest
{
    #[DataProvider('wireProvider')]
    public function convertsToPayPalsValue(Money $money, string $value): void
    {
        Assert::same(PayPalMoney::encode(money: $money), $value);
        Assert::true(PayPalMoney::decode(payload: ['currency_code' => $money->currency, 'value' => $value])->equals($money));
    }

    /** @return iterable<string, array{Money, string}> */
    public static function wireProvider(): iterable
    {
        yield 'USD' => [new Money(minorUnits: 2599, currency: 'USD'), '25.99'];
        yield 'USD under one dollar' => [new Money(minorUnits: 5, currency: 'USD'), '0.05'];
        yield 'JPY' => [new Money(minorUnits: 500, currency: 'JPY'), '500'];
        yield 'KWD' => [new Money(minorUnits: 5124, currency: 'KWD'), '5.124'];
        yield 'HUF is whole forints' => [new Money(minorUnits: 100_000, currency: 'HUF'), '1000'];
        yield 'TWD is whole dollars' => [new Money(minorUnits: 80_000, currency: 'TWD'), '800'];
        yield 'zero HUF' => [new Money(minorUnits: 0, currency: 'HUF'), '0'];
    }

    #[DataProvider('fractionalProvider')]
    public function refusesAFractionalHufOrTwdAmount(string $currency): void
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('PayPal accepts ' . $currency . ' only in whole units (minor units divisible by 100)');
        PayPalMoney::encode(money: new Money(minorUnits: 1045, currency: $currency));
    }

    /** @return iterable<string, array{string}> */
    public static function fractionalProvider(): iterable
    {
        yield 'HUF' => ['HUF'];
        yield 'TWD' => ['TWD'];
    }

    public function refusesADecimalHufValueFromPayPal(): void
    {
        Expect::exception(MalformedResponseException::class)->withMessage('PayPal amount has invalid precision for HUF');
        PayPalMoney::decode(payload: ['currency_code' => 'HUF', 'value' => '1000.00']);
    }

    public function refusesAHufValueThatOverflowsMinorUnits(): void
    {
        Expect::exception(MalformedResponseException::class)->withMessage('PayPal amount is outside the supported integer range');
        PayPalMoney::decode(payload: ['currency_code' => 'HUF', 'value' => (string) (intdiv(PHP_INT_MAX, 100) + 1)]);
    }

    public function wrapsAnInvalidCurrencyAsMalformed(): void
    {
        Expect::exception(MalformedResponseException::class)->withMessage('PayPal response contains invalid money');
        PayPalMoney::decode(payload: ['currency_code' => 'usd', 'value' => '1.00']);
    }

    /**
     * Any amount either reaches PayPal as exactly the `value` its currency
     * page calls for, or is refused before a request, and reads back as the
     * same money. The expectation comes from
     * `fixtures/currencies/paypal-amounts.json` (ISO 4217 exponents and
     * PayPal's currency-codes page), not from the adapter's tables.
     */
    #[Property(runs: 300, generators: [PayPalCurrencyOracle::class, 'moneyProperty'])]
    public function sendsWhatPayPalsCurrencyPageCallsFor(Money $money): void
    {
        $expected = PayPalCurrencyOracle::expectedValue(money: $money);
        $scaled = PayPalCurrencyOracle::wireDecimals(currency: $money->currency) !== PayPalCurrencyOracle::isoExponent(currency: $money->currency);
        Classify::cover($scaled && $expected !== null, 'whole units (HUF, TWD)', 3.0);
        Classify::cover($expected === null, 'fraction refused', 5.0);
        Classify::cover(!$scaled, 'ISO exponent', 30.0);

        try {
            $value = PayPalMoney::encode(money: $money);
        } catch (\InvalidArgumentException) {
            Assert::null($expected);

            return;
        }

        Assert::same($value, $expected);
        Assert::true(PayPalMoney::decode(payload: ['currency_code' => $money->currency, 'value' => $value])->equals($money));
    }

    /** @return iterable<string, array{Money}> */
    public static function sendsWhatPayPalsCurrencyPageCallsForExamples(): iterable
    {
        yield 'HUF whole' => [new Money(minorUnits: 100_000, currency: 'HUF')];
        yield 'HUF fraction' => [new Money(minorUnits: 100_045, currency: 'HUF')];
        yield 'TWD whole' => [new Money(minorUnits: 80_000, currency: 'TWD')];
        yield 'JPY' => [new Money(minorUnits: 500, currency: 'JPY')];
        yield 'USD cents' => [new Money(minorUnits: 5, currency: 'USD')];
    }

    /**
     * Pins the currencies whose PayPal `value` differs from the ISO minor
     * unit, computed from the copied sources: a change on PayPal's page or in
     * ISO 4217 fails here first.
     */
    public function knowsEveryCurrencyWhosePayPalValueDiffersFromIso(): void
    {
        $differing = array_values(array_filter(
            PayPalCurrencyOracle::data()['paypalCurrencies'],
            static fn(string $currency): bool => PayPalCurrencyOracle::wireDecimals(currency: $currency) !== PayPalCurrencyOracle::isoExponent(currency: $currency),
        ));

        Assert::same($differing, ['HUF', 'TWD']);
    }

    /**
     * Currencies off PayPal's list keep their ISO exponent (the adapter does
     * not refuse them; PayPal does): three-exponent KWD round-trips.
     */
    public function keepsTheIsoExponentOffPayPalsList(): void
    {
        $money = new Money(minorUnits: 5124, currency: 'KWD');

        Assert::same(PayPalMoney::encode(money: $money), '5.124');
        Assert::true(PayPalMoney::decode(payload: ['currency_code' => 'KWD', 'value' => '5.124'])->equals($money));
    }

    public function readsDecodedJsonObjectsAndRefusesOtherShapes(): void
    {
        $object = new \stdClass();
        $object->value = '1.00';

        Assert::same(PayPalPayload::fields(object: $object), ['value' => '1.00']);
        Assert::same(PayPalPayload::object(payload: ['amount' => $object], key: 'amount'), ['value' => '1.00']);
        Assert::same(PayPalPayload::objectList(payload: ['links' => [$object]], key: 'links'), [['value' => '1.00']]);

        foreach ([
            'PayPal response field "id" must be a non-empty string' => static fn(): mixed => PayPalPayload::string(payload: ['id' => ''], key: 'id'),
            'PayPal response field "amount" must be an object' => static fn(): mixed => PayPalPayload::object(payload: ['amount' => []], key: 'amount'),
            'PayPal response field "links" must be a list' => static fn(): mixed => PayPalPayload::objectList(payload: ['links' => ['a' => $object]], key: 'links'),
            'PayPal response field "links" must contain objects' => static fn(): mixed => PayPalPayload::objectList(payload: ['links' => ['x']], key: 'links'),
        ] as $message => $call) {
            try {
                $call();
                Assert::fail('Expected a malformed shape to be refused');
            } catch (MalformedResponseException $exception) {
                Assert::same($exception->getMessage(), $message);
            }
        }
    }
}
