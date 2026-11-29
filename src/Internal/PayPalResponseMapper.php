<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Internal;

use Psr\Http\Message\ResponseInterface;
use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentAttempt;
use Rasuvaeff\Payments\PaymentFailure;
use Rasuvaeff\Payments\PaymentReference;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\Payments\ProviderRequestInfo;
use Rasuvaeff\Payments\RedirectToUrl;
use Rasuvaeff\Payments\RefundAttempt;
use Rasuvaeff\Payments\RefundReference;
use Rasuvaeff\Payments\RefundState;

/** @internal */
final readonly class PayPalResponseMapper
{
    public const string ORDER_COMPLETED = 'COMPLETED';

    /**
     * Returns the order's only purchase unit.
     *
     * A unit's amount becomes `PaymentAttempt::$amount` — the authoritative
     * figure reconciliation compares against the order total. Silently reading
     * the first of several would under-report the payment, so a multi-unit
     * order is refused instead: a loud failure beats a quietly wrong amount.
     * Orders this package creates always carry exactly one unit; more than one
     * means the order was built elsewhere.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function singlePurchaseUnit(array $payload): array
    {
        $units = PayPalPayload::objectList(payload: $payload, key: 'purchase_units');

        if ($units === []) {
            throw new MalformedResponseException('PayPal order requires a purchase unit');
        }

        if (count($units) > 1) {
            throw new MalformedResponseException(
                'PayPal order carries ' . count($units) . ' purchase units; only a single purchase unit is supported',
            );
        }

        return $units[0];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function buildOrderAttempt(array $payload, OperationId $operationId, ProviderRequestInfo $requestInfo): PaymentAttempt
    {
        $id = $this->id(value: PayPalPayload::string(payload: $payload, key: 'id'), name: 'PayPal order id');
        $status = PayPalPayload::string(payload: $payload, key: 'status');
        $unit = $this->singlePurchaseUnit(payload: $payload);
        $amount = PayPalMoney::decode(payload: PayPalPayload::object(payload: $unit, key: 'amount'));
        [$createdAt, $updatedAt] = $this->times(payload: $payload, receivedAt: $requestInfo->receivedAt);
        $capture = $status === self::ORDER_COMPLETED ? self::completedOrderCapture(unit: $unit) : null;
        $source = $capture ?? $payload;
        $rawStatus = $capture === null ? $status : PayPalPayload::string(payload: $capture, key: 'status');

        return new PaymentAttempt(
            operationId: $operationId,
            provider: PayPalProvider::get(),
            payment: new PaymentReference(provider: PayPalProvider::get(), id: $id, kind: 'order'),
            amount: $amount,
            state: self::orderState(status: $status, captureStatus: $capture === null ? null : $rawStatus),
            rawStatus: $rawStatus,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            requestInfo: $requestInfo,
            failure: $this->failure(payload: $source, status: $rawStatus),
            nextAction: $this->approvalLink(payload: $payload),
            capturedAmount: match (true) {
                $capture !== null => $this->capturedAmount(capture: $capture, status: $rawStatus),
                // A completed order whose capture the response does not show
                // has taken something this response does not say.
                $status === self::ORDER_COMPLETED => null,
                default => new Money(minorUnits: 0, currency: $amount->currency),
            },
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function buildCapturedOrderAttempt(array $payload, OperationId $operationId, ProviderRequestInfo $requestInfo): PaymentAttempt
    {
        $unit = $this->singlePurchaseUnit(payload: $payload);
        $payments = PayPalPayload::object(payload: $unit, key: 'payments');
        $captures = PayPalPayload::objectList(payload: $payments, key: 'captures');

        if ($captures === []) {
            throw new MalformedResponseException('PayPal captured order requires a capture');
        }

        if (count($captures) > 1) {
            throw new MalformedResponseException(
                'PayPal captured order carries ' . count($captures) . ' captures; only a single capture per order is supported',
            );
        }

        return $this->buildCaptureAttempt(payload: $captures[0], operationId: $operationId, requestInfo: $requestInfo);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function buildCaptureAttempt(array $payload, OperationId $operationId, ProviderRequestInfo $requestInfo): PaymentAttempt
    {
        $id = $this->id(value: PayPalPayload::string(payload: $payload, key: 'id'), name: 'PayPal capture id');
        $status = PayPalPayload::string(payload: $payload, key: 'status');
        $amount = PayPalMoney::decode(payload: PayPalPayload::object(payload: $payload, key: 'amount'));
        [$createdAt, $updatedAt] = $this->times(payload: $payload, receivedAt: $requestInfo->receivedAt);

        return new PaymentAttempt(
            operationId: $operationId,
            provider: PayPalProvider::get(),
            payment: new PaymentReference(provider: PayPalProvider::get(), id: $id, kind: 'capture'),
            amount: $amount,
            state: self::paymentState(status: $status),
            rawStatus: $status,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            requestInfo: $requestInfo,
            failure: $this->failure(payload: $payload, status: $status),
            capturedAmount: $this->capturedAmount(capture: $payload, status: $status),
        );
    }

    /**
     * The gross amount a capture has taken, as Stripe's `amount_received`:
     * refunds never reduce it, so a `PARTIALLY_REFUNDED` or `REFUNDED`
     * capture still counts its amount — the refund is its own resource and
     * reconciles through `RefundAttempt`. `PENDING`, `DECLINED`, `DENIED` and
     * `FAILED` have taken nothing; an undocumented status does not say.
     *
     * @param array<string, mixed> $capture
     */
    private function capturedAmount(array $capture, string $status): ?Money
    {
        $amount = PayPalMoney::decode(payload: PayPalPayload::object(payload: $capture, key: 'amount'));

        return match ($status) {
            'COMPLETED', 'PARTIALLY_REFUNDED', 'REFUNDED' => $amount,
            'PENDING', 'DECLINED', 'DENIED', 'FAILED' => new Money(minorUnits: 0, currency: $amount->currency),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function buildRefundAttempt(array $payload, OperationId $operationId, ProviderRequestInfo $requestInfo, ?PaymentReference $fallbackPayment = null, ?Money $requestedAmount = null): RefundAttempt
    {
        $id = $this->id(value: PayPalPayload::string(payload: $payload, key: 'id'), name: 'PayPal refund id');
        $status = PayPalPayload::string(payload: $payload, key: 'status');
        $amount = PayPalMoney::decode(payload: PayPalPayload::object(payload: $payload, key: 'amount'));
        $payment = $this->captureReference(payload: $payload) ?? $fallbackPayment
            ?? throw new MalformedResponseException('PayPal refund response must reference a capture');
        [$createdAt, $updatedAt] = $this->times(payload: $payload, receivedAt: $requestInfo->receivedAt);
        $state = self::refundState(status: $status);

        return new RefundAttempt(
            operationId: $operationId,
            provider: PayPalProvider::get(),
            refund: new RefundReference(provider: PayPalProvider::get(), id: $id, kind: 'refund'),
            payment: $payment,
            requestedAmount: $requestedAmount ?? $amount,
            actualAmount: $state === RefundState::Succeeded ? $amount : null,
            state: $state,
            rawStatus: $status,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            requestInfo: $requestInfo,
            failure: $this->failure(payload: $payload, status: $status),
        );
    }

    /**
     * The id of a refund PayPal answered with `return=minimal` (id, status
     * and links, no amount or `create_time`), or null for a full
     * representation. The id is checked here, so a follow-up read never
     * goes to a path built from an unchecked value.
     *
     * @param array<string, mixed> $payload
     * @return non-empty-string|null
     */
    public function minimalRefundId(array $payload): ?string
    {
        if (isset($payload['amount'], $payload['create_time'])) {
            return null;
        }

        return $this->id(value: PayPalPayload::string(payload: $payload, key: 'id'), name: 'PayPal refund id');
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function orderAttempt(array $payload, OperationId $operationId, ProviderRequestInfo $requestInfo): PaymentAttempt
    {
        return self::guard(fn(): PaymentAttempt => $this->buildOrderAttempt(payload: $payload, operationId: $operationId, requestInfo: $requestInfo));
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function capturedOrderAttempt(array $payload, OperationId $operationId, ProviderRequestInfo $requestInfo): PaymentAttempt
    {
        return self::guard(fn(): PaymentAttempt => $this->buildCapturedOrderAttempt(payload: $payload, operationId: $operationId, requestInfo: $requestInfo));
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function captureAttempt(array $payload, OperationId $operationId, ProviderRequestInfo $requestInfo): PaymentAttempt
    {
        return self::guard(fn(): PaymentAttempt => $this->buildCaptureAttempt(payload: $payload, operationId: $operationId, requestInfo: $requestInfo));
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function refundAttempt(array $payload, OperationId $operationId, ProviderRequestInfo $requestInfo, ?PaymentReference $fallbackPayment = null, ?Money $requestedAmount = null): RefundAttempt
    {
        return self::guard(fn(): RefundAttempt => $this->buildRefundAttempt(
            payload: $payload,
            operationId: $operationId,
            requestInfo: $requestInfo,
            fallbackPayment: $fallbackPayment,
            requestedAmount: $requestedAmount,
        ));
    }

    /**
     * A core value object refused a provider value (an oversized id, a
     * malformed URL). Only MalformedResponseException is terminal for the
     * webhook pipeline and tells a caller the provider answered something the
     * adapter cannot represent (core contract).
     *
     * @template T
     * @param \Closure(): T $map
     * @return T
     */
    public static function guard(\Closure $map): mixed
    {
        try {
            return $map();
        } catch (\InvalidArgumentException $exception) {
            throw new MalformedResponseException(
                'PayPal response contains a value the payment contract rejects: ' . $exception->getMessage(),
                previous: $exception,
            );
        }
    }

    public function requestInfo(ResponseInterface $response, \DateTimeImmutable $receivedAt): ProviderRequestInfo
    {
        $requestId = trim($response->getHeaderLine('PayPal-Debug-Id'));
        $retry = trim($response->getHeaderLine('Retry-After'));
        $retryAfter = preg_match('/^[0-9]+\z/', $retry) === 1 ? filter_var($retry, FILTER_VALIDATE_INT) : null;

        try {
            return new ProviderRequestInfo(receivedAt: $receivedAt, requestId: $requestId !== '' ? $requestId : null, retryAfterSeconds: is_int($retryAfter) && $retryAfter >= 0 ? $retryAfter : null);
        } catch (\InvalidArgumentException $exception) {
            // A diagnostic header the core VO refuses (a request id above its
            // byte cap) is a provider answer the contract rejects — the same
            // translation the payload mappers do, not a raw TypeError-grade
            // escape from the mapper.
            throw new MalformedResponseException(
                'PayPal response contains a value the payment contract rejects: ' . $exception->getMessage(),
                previous: $exception,
            );
        }
    }

    /**
     * Maps an order or capture status. Capture `REFUNDED` and
     * `PARTIALLY_REFUNDED` are a payment that succeeded — the refund is a
     * separate resource — and capture `FAILED` is terminal; all three fell to
     * `Pending` before, which also made a completed order whose capture was
     * refunded look unpaid once its state comes from the capture.
     */
    public static function paymentState(string $status): PaymentState
    {
        return match ($status) {
            'PAYER_ACTION_REQUIRED' => PaymentState::RequiresAction,
            'APPROVED' => PaymentState::RequiresCapture,
            'COMPLETED', 'PARTIALLY_REFUNDED', 'REFUNDED' => PaymentState::Succeeded,
            'DECLINED', 'DENIED', 'FAILED' => PaymentState::Failed,
            'VOIDED' => PaymentState::Canceled,
            'PENDING' => PaymentState::Processing,
            default => PaymentState::Pending,
        };
    }

    /**
     * An order is `COMPLETED` once it is captured, whatever became of the
     * capture: `order_status` has no pending or declined value — those live
     * in `purchase_units[].payments.captures[].status` (PayPal
     * paypal-rest-api-specifications, checkout_orders_v2.json, schemas
     * `order_status` and `capture_status`). So a completed order takes the
     * state of its capture, and one that does not show its capture is
     * `Processing`, never `Succeeded`: an eCheck in review or a declined
     * capture must not read as paid.
     */
    public static function orderState(string $status, ?string $captureStatus): PaymentState
    {
        if ($status !== self::ORDER_COMPLETED) {
            return self::paymentState(status: $status);
        }

        return $captureStatus === null ? PaymentState::Processing : self::paymentState(status: $captureStatus);
    }

    /**
     * Returns the only capture of a completed order's purchase unit, or null
     * when the unit shows none. Several captures are refused for the same
     * reason several purchase units are: picking one would misreport the
     * payment.
     *
     * @param array<string, mixed> $unit
     * @return array<string, mixed>|null
     */
    public static function completedOrderCapture(array $unit): ?array
    {
        if (!isset($unit['payments'])) {
            return null;
        }

        $payments = PayPalPayload::object(payload: $unit, key: 'payments');

        if (!isset($payments['captures'])) {
            return null;
        }

        $captures = PayPalPayload::objectList(payload: $payments, key: 'captures');

        if (count($captures) > 1) {
            throw new MalformedResponseException(
                'PayPal order carries ' . count($captures) . ' captures; only a single capture per order is supported',
            );
        }

        return $captures[0] ?? null;
    }

    public static function refundState(string $status): RefundState
    {
        return match ($status) {
            'COMPLETED' => RefundState::Succeeded,
            'FAILED' => RefundState::Failed,
            'CANCELLED' => RefundState::Canceled,
            default => RefundState::Pending,
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    private function times(array $payload, \DateTimeImmutable $receivedAt): array
    {
        $created = $this->date(value: PayPalPayload::string(payload: $payload, key: 'create_time'));
        $updated = isset($payload['update_time']) && is_string($payload['update_time']) && $payload['update_time'] !== ''
            ? $this->date(value: $payload['update_time'])
            : $receivedAt;

        return [$created, $updated < $created ? $created : $updated];
    }

    private function date(string $value): \DateTimeImmutable
    {
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception $exception) {
            throw new MalformedResponseException('PayPal timestamp has invalid format', previous: $exception);
        }
    }

    /** @return non-empty-string */
    private function id(string $value, string $name): string
    {
        if ($value === '' || strlen($value) > 255 || preg_match('/^[A-Za-z0-9_-]+\z/', $value) !== 1) {
            throw new MalformedResponseException($name . ' has invalid format');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function approvalLink(array $payload): ?RedirectToUrl
    {
        if (!isset($payload['links'])) {
            return null;
        }
        foreach (PayPalPayload::objectList(payload: $payload, key: 'links') as $link) {
            // `approve` in the classic flow, `payer-action` when the order is
            // created with payment_source (review 2026-11-28, P-C6).
            if (in_array($link['rel'] ?? null, ['approve', 'payer-action'], strict: true) && is_string($link['href'] ?? null)) {
                return new RedirectToUrl(url: PayPalPayload::string(payload: $link, key: 'href'));
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function captureReference(array $payload): ?PaymentReference
    {
        foreach (PayPalPayload::objectList(payload: $payload, key: 'links') as $link) {
            if (($link['rel'] ?? null) !== 'up' || !is_string($link['href'] ?? null)) {
                continue;
            }
            $path = parse_url(PayPalPayload::string(payload: $link, key: 'href'), PHP_URL_PATH);
            if (is_string($path) && preg_match('~/v2/payments/captures/([A-Za-z0-9_-]+)\z~', $path, $matches) === 1) {
                return new PaymentReference(provider: PayPalProvider::get(), id: $this->id(value: $matches[1], name: 'PayPal capture id'), kind: 'capture');
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function failure(array $payload, string $status): ?PaymentFailure
    {
        if (!in_array($status, ['DECLINED', 'DENIED', 'FAILED'], strict: true)) {
            return null;
        }
        /** @var array<string, scalar|null> $details */
        $details = [];
        $reason = isset($payload['status_details']) && $payload['status_details'] instanceof \stdClass
            ? PayPalPayload::fields(object: $payload['status_details'])
            : [];
        if (isset($reason['reason']) && is_string($reason['reason']) && $reason['reason'] !== '') {
            $details['reason'] = $reason['reason'];
        }

        return new PaymentFailure(code: strtolower($status), message: 'PayPal operation ' . strtolower($status), details: $details);
    }
}
