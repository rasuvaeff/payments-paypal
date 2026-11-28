<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Response;
use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\Payments\ProviderRequestInfo;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalResponseMapper;
use Rasuvaeff\PaymentsPayPal\Tests\Support\PayPalGenerators;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(PayPalResponseMapper::class)]
final class PayPalResponseMapperTest
{
    private const array SUCCEEDED = ['COMPLETED', 'PARTIALLY_REFUNDED', 'REFUNDED'];
    private const array FAILED = ['DECLINED', 'DENIED', 'FAILED'];

    /**
     * The gross captured amount of a capture in this status (owner decision,
     * Stripe `amount_received` semantics): refunds never reduce it, a pending
     * or unsuccessful capture has taken nothing, and an undocumented status
     * does not say.
     */
    public static function expectedCapturedMinorUnits(string $status): ?int
    {
        return match (true) {
            in_array($status, self::SUCCEEDED, strict: true) => 2599,
            $status === 'PENDING', in_array($status, self::FAILED, strict: true) => 0,
            default => null,
        };
    }

    private function capturedAs(?Money $captured, ?int $minorUnits): bool
    {
        return $minorUnits === null
            ? !$captured instanceof \Rasuvaeff\Payments\Money
            : $captured?->equals(new Money(minorUnits: $minorUnits, currency: 'USD')) ?? false;
    }

    /**
     * Adapter property: a capture's state is the documented table's, and a
     * capture that is pending, declined, failed or unknown is never
     * `Succeeded`. What it has taken is its gross amount once it completed —
     * refunds do not reduce it — zero while pending or after a decline, and
     * unknown for an undocumented status. A succeeded capture has always
     * taken its full amount.
     */
    #[Property(runs: 300, generators: [PayPalGenerators::class, 'captureStatus'])]
    public function mapsEveryCaptureStatusPerTheTable(string $status): void
    {
        $expected = match (true) {
            in_array($status, self::SUCCEEDED, strict: true) => PaymentState::Succeeded,
            in_array($status, self::FAILED, strict: true) => PaymentState::Failed,
            $status === 'PENDING' => PaymentState::Processing,
            default => null,
        };
        Classify::cover($expected === PaymentState::Succeeded, 'succeeded', 10.0);
        Classify::cover($expected === PaymentState::Failed, 'failed', 10.0);
        Classify::cover($status === 'PENDING', 'pending', 5.0);
        Classify::cover($expected === null, 'undocumented', 5.0);
        Classify::cover(in_array($status, ['PARTIALLY_REFUNDED', 'REFUNDED'], strict: true), 'refunded', 3.0);

        $attempt = (new PayPalResponseMapper())->captureAttempt(
            payload: $this->capture(status: $status),
            operationId: new OperationId(value: 'op_property'),
            requestInfo: $this->requestInfo(),
        );

        Assert::same($attempt->state, $expected ?? PaymentState::Pending);
        Assert::same($attempt->rawStatus, $status);
        Assert::same($attempt->failure instanceof \Rasuvaeff\Payments\PaymentFailure, $expected === PaymentState::Failed);
        Assert::true($this->capturedAs($attempt->capturedAmount, self::expectedCapturedMinorUnits(status: $status)));

        if ($attempt->state === PaymentState::Succeeded) {
            Assert::true($attempt->capturedAmount?->equals($attempt->amount) ?? false);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function mapsEveryCaptureStatusPerTheTableExamples(): iterable
    {
        yield 'partially refunded keeps its gross amount' => ['PARTIALLY_REFUNDED'];
        yield 'refunded keeps its gross amount' => ['REFUNDED'];
        yield 'pending has taken nothing' => ['PENDING'];
        yield 'declined has taken nothing' => ['DECLINED'];
        yield 'denied (v1 name) has taken nothing' => ['DENIED'];
        yield 'failed has taken nothing' => ['FAILED'];
        yield 'undocumented does not say' => ['ON_HOLD'];
    }

    /**
     * A completed order takes its capture's state; without a visible capture
     * it is `Processing`, never `Succeeded` (review P-A1). Any other order
     * status follows the order table and has captured nothing.
     */
    #[Property(runs: 300, generators: [PayPalGenerators::class, 'orderWithCapture'])]
    public function mapsAnOrderByItsCaptureOnceCompleted(string $orderStatus, ?string $captureStatus): void
    {
        $completed = $orderStatus === 'COMPLETED';
        Classify::cover($completed && $captureStatus !== null, 'completed with capture', 1.5);
        Classify::cover($completed && $captureStatus === null, 'completed without capture', 1.0);
        Classify::cover(!$completed, 'not completed', 30.0);

        $unit = ['amount' => (object) ['currency_code' => 'USD', 'value' => '25.99']];

        if ($completed && $captureStatus !== null) {
            $unit['payments'] = (object) ['captures' => [(object) $this->capture(status: $captureStatus)]];
        }

        $attempt = (new PayPalResponseMapper())->orderAttempt(
            payload: [
                'id' => 'ORDER_1',
                'status' => $orderStatus,
                'purchase_units' => [(object) $unit],
                'create_time' => '2026-08-04T10:00:00Z',
            ],
            operationId: new OperationId(value: 'op_property'),
            requestInfo: $this->requestInfo(),
        );

        Assert::same($attempt->state, PayPalResponseMapper::orderState(status: $orderStatus, captureStatus: $completed ? $captureStatus : null));

        if ($completed) {
            Assert::same($attempt->state === PaymentState::Succeeded, in_array($captureStatus, self::SUCCEEDED, strict: true));
            Assert::true($this->capturedAs($attempt->capturedAmount, $captureStatus === null ? null : self::expectedCapturedMinorUnits(status: $captureStatus)));
        } else {
            Assert::true($attempt->capturedAmount?->equals(new Money(minorUnits: 0, currency: 'USD')) ?? false);
        }
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function mapsAnOrderByItsCaptureOnceCompletedExamples(): iterable
    {
        yield 'completed, capture pending (eCheck)' => ['COMPLETED', 'PENDING'];
        yield 'completed, capture declined' => ['COMPLETED', 'DECLINED'];
        yield 'completed, no capture shown' => ['COMPLETED', null];
        yield 'completed, capture partially refunded' => ['COMPLETED', 'PARTIALLY_REFUNDED'];
        yield 'completed, capture refunded' => ['COMPLETED', 'REFUNDED'];
        yield 'approved' => ['APPROVED', null];
    }

    public function wrapsAValueObjectRefusalAsMalformed(): void
    {
        Expect::exception(MalformedResponseException::class)
            ->withMessage('PayPal response contains a value the payment contract rejects: Redirect URL must be an absolute HTTPS URL');
        (new PayPalResponseMapper())->orderAttempt(
            payload: [
                'id' => 'ORDER_1',
                'status' => 'CREATED',
                'purchase_units' => [(object) ['amount' => (object) ['currency_code' => 'USD', 'value' => '1.00']]],
                'create_time' => '2026-08-04T10:00:00Z',
                'links' => [(object) ['rel' => 'approve', 'href' => 'http://insecure.test/approve']],
            ],
            operationId: new OperationId(value: 'op_vo'),
            requestInfo: $this->requestInfo(),
        );
    }

    /**
     * Orders created with payment_source answer `payer-action` instead of
     * `approve` (review P-C6).
     */
    public function followsThePayerActionLink(): void
    {
        $attempt = (new PayPalResponseMapper())->orderAttempt(
            payload: [
                'id' => 'ORDER_1',
                'status' => 'PAYER_ACTION_REQUIRED',
                'purchase_units' => [(object) ['amount' => (object) ['currency_code' => 'USD', 'value' => '1.00']]],
                'create_time' => '2026-08-04T10:00:00Z',
                'links' => [(object) ['rel' => 'payer-action', 'href' => 'https://www.paypal.com/checkoutnow?token=ORDER_1']],
            ],
            operationId: new OperationId(value: 'op_payer_action'),
            requestInfo: $this->requestInfo(),
        );

        Assert::same($attempt->state, PaymentState::RequiresAction);
        Assert::same($attempt->nextAction?->type(), 'redirect_to_url');
    }

    #[DataProvider('requestInfoProvider')]
    public function readsTheDebugIdAndRetryAfter(array $headers, ?string $requestId, ?int $retryAfter): void
    {
        $info = (new PayPalResponseMapper())->requestInfo(
            response: new Response(status: 200, headers: $headers),
            receivedAt: new \DateTimeImmutable('2026-08-04T10:05:00Z'),
        );

        Assert::same($info->requestId, $requestId);
        Assert::same($info->retryAfterSeconds, $retryAfter);
    }

    /** @return iterable<string, array{array<string, string>, ?string, ?int}> */
    public static function requestInfoProvider(): iterable
    {
        yield 'both' => [['PayPal-Debug-Id' => ' debug-1 ', 'Retry-After' => ' 5 '], 'debug-1', 5];
        yield 'zero retry' => [['Retry-After' => '0'], null, 0];
        yield 'blank debug id' => [['PayPal-Debug-Id' => '  '], null, null];
        yield 'date retry' => [['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT'], null, null];
        yield 'negative retry' => [['Retry-After' => '-1'], null, null];
    }

    public function mapsAnOversizedDebugIdToAMalformedResponse(): void
    {
        // The provider debug id is untrusted header data like any response
        // field: the VO refusal surfaces as the terminal MalformedResponseException
        // (adapter contract), not as a raw InvalidArgumentException.
        Expect::exception(MalformedResponseException::class)->withMessage(
            'PayPal response contains a value the payment contract rejects: Provider request id must not exceed 255 bytes',
        );
        (new PayPalResponseMapper())->requestInfo(
            response: new Response(status: 200, headers: ['PayPal-Debug-Id' => str_repeat('d', 256)]),
            receivedAt: new \DateTimeImmutable('2026-08-04T10:05:00Z'),
        );
    }

    #[DataProvider('timesProvider')]
    public function takesUpdateTimeNeverBeforeCreateTime(array $extra, string $updated): void
    {
        $attempt = (new PayPalResponseMapper())->captureAttempt(
            payload: $extra + $this->capture(status: 'COMPLETED'),
            operationId: new OperationId(value: 'op_times'),
            requestInfo: $this->requestInfo(),
        );

        Assert::same($attempt->createdAt->format(\DATE_ATOM), '2026-08-04T10:01:00+00:00');
        Assert::same($attempt->updatedAt->format(\DATE_ATOM), $updated);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function timesProvider(): iterable
    {
        yield 'absent: received time' => [[], '2026-08-04T10:05:00+00:00'];
        yield 'empty: received time' => [['update_time' => ''], '2026-08-04T10:05:00+00:00'];
        yield 'later update' => [['update_time' => '2026-08-04T10:02:00Z'], '2026-08-04T10:02:00+00:00'];
        yield 'update before create' => [['update_time' => '2026-08-04T09:00:00Z'], '2026-08-04T10:01:00+00:00'];
    }

    public function refusesAnUnreadableTimestamp(): void
    {
        Expect::exception(MalformedResponseException::class)->withMessage('PayPal timestamp has invalid format');
        (new PayPalResponseMapper())->captureAttempt(
            payload: ['create_time' => 'yesterday-ish'] + $this->capture(status: 'COMPLETED'),
            operationId: new OperationId(value: 'op_times'),
            requestInfo: $this->requestInfo(),
        );
    }

    public function keepsTheDeclineReason(): void
    {
        $attempt = (new PayPalResponseMapper())->captureAttempt(
            payload: ['status_details' => (object) ['reason' => 'BUYER_COMPLAINT']] + $this->capture(status: 'DECLINED'),
            operationId: new OperationId(value: 'op_reason'),
            requestInfo: $this->requestInfo(),
        );

        Assert::same($attempt->failure?->code, 'declined');
        Assert::same($attempt->failure?->message, 'PayPal operation declined');
        Assert::same($attempt->failure?->details, ['reason' => 'BUYER_COMPLAINT']);

        $empty = (new PayPalResponseMapper())->captureAttempt(
            payload: ['status_details' => (object) ['reason' => '']] + $this->capture(status: 'FAILED'),
            operationId: new OperationId(value: 'op_reason'),
            requestInfo: $this->requestInfo(),
        );

        Assert::same($empty->failure?->details, []);
    }

    /** @return array<string, mixed> */
    private function capture(string $status): array
    {
        return [
            'id' => 'CAPTURE_1',
            'status' => $status,
            'amount' => (object) ['currency_code' => 'USD', 'value' => '25.99'],
            'create_time' => '2026-08-04T10:01:00Z',
        ];
    }

    private function requestInfo(): ProviderRequestInfo
    {
        return new ProviderRequestInfo(receivedAt: new \DateTimeImmutable('2026-08-04T10:05:00Z'));
    }
}
