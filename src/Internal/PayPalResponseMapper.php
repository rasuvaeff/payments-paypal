<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Internal;

use Psr\Http\Message\ResponseInterface;
use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\PaymentsContracts\Money;
use Rasuvaeff\PaymentsContracts\OperationId;
use Rasuvaeff\PaymentsContracts\PaymentAttempt;
use Rasuvaeff\PaymentsContracts\PaymentFailure;
use Rasuvaeff\PaymentsContracts\PaymentReference;
use Rasuvaeff\PaymentsContracts\PaymentState;
use Rasuvaeff\PaymentsContracts\ProviderRequestInfo;
use Rasuvaeff\PaymentsContracts\RedirectToUrl;
use Rasuvaeff\PaymentsContracts\RefundAttempt;
use Rasuvaeff\PaymentsContracts\RefundReference;
use Rasuvaeff\PaymentsContracts\RefundState;

/** @internal */
final readonly class PayPalResponseMapper
{
    /**
     * @param array<string, mixed> $payload
     */
    public function orderAttempt(array $payload, OperationId $operationId, ProviderRequestInfo $requestInfo): PaymentAttempt
    {
        $id = $this->id(value: PayPalPayload::string(payload: $payload, key: 'id'), name: 'PayPal order id');
        $status = PayPalPayload::string(payload: $payload, key: 'status');
        $units = PayPalPayload::objectList(payload: $payload, key: 'purchase_units');
        $first = $units[0] ?? throw new MalformedResponseException('PayPal order requires a purchase unit');
        $amount = PayPalMoney::decode(payload: PayPalPayload::object(payload: $first, key: 'amount'));
        [$createdAt, $updatedAt] = $this->times(payload: $payload, receivedAt: $requestInfo->receivedAt);

        return new PaymentAttempt(
            operationId: $operationId,
            provider: PayPalProvider::get(),
            payment: new PaymentReference(provider: PayPalProvider::get(), id: $id, kind: 'order'),
            amount: $amount,
            state: self::paymentState(status: $status),
            rawStatus: $status,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            requestInfo: $requestInfo,
            failure: $this->failure(payload: $payload, status: $status),
            nextAction: $this->approvalLink(payload: $payload),
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function capturedOrderAttempt(array $payload, OperationId $operationId, ProviderRequestInfo $requestInfo): PaymentAttempt
    {
        $units = PayPalPayload::objectList(payload: $payload, key: 'purchase_units');
        $first = $units[0] ?? throw new MalformedResponseException('PayPal captured order requires a purchase unit');
        $payments = PayPalPayload::object(payload: $first, key: 'payments');
        $captures = PayPalPayload::objectList(payload: $payments, key: 'captures');
        $capture = $captures[0] ?? throw new MalformedResponseException('PayPal captured order requires a capture');

        return $this->captureAttempt(payload: $capture, operationId: $operationId, requestInfo: $requestInfo);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function captureAttempt(array $payload, OperationId $operationId, ProviderRequestInfo $requestInfo): PaymentAttempt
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
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function refundAttempt(array $payload, OperationId $operationId, ProviderRequestInfo $requestInfo, ?PaymentReference $fallbackPayment = null, ?Money $requestedAmount = null): RefundAttempt
    {
        $id = $this->id(value: PayPalPayload::string(payload: $payload, key: 'id'), name: 'PayPal refund id');
        $status = PayPalPayload::string(payload: $payload, key: 'status');
        $amount = PayPalMoney::decode(payload: PayPalPayload::object(payload: $payload, key: 'amount'));
        $payment = $fallbackPayment ?? $this->captureReference(payload: $payload);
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

    public function requestInfo(ResponseInterface $response, \DateTimeImmutable $receivedAt): ProviderRequestInfo
    {
        $requestId = trim($response->getHeaderLine('PayPal-Debug-Id'));
        $retry = trim($response->getHeaderLine('Retry-After'));
        $retryAfter = preg_match('/^[0-9]+\z/', $retry) === 1 ? filter_var($retry, FILTER_VALIDATE_INT) : null;

        return new ProviderRequestInfo(receivedAt: $receivedAt, requestId: $requestId !== '' ? $requestId : null, retryAfterSeconds: is_int($retryAfter) && $retryAfter >= 0 ? $retryAfter : null);
    }

    public static function paymentState(string $status): PaymentState
    {
        return match ($status) {
            'PAYER_ACTION_REQUIRED' => PaymentState::RequiresAction,
            'APPROVED' => PaymentState::RequiresCapture,
            'COMPLETED' => PaymentState::Succeeded,
            'DECLINED', 'DENIED' => PaymentState::Failed,
            'VOIDED' => PaymentState::Canceled,
            'PENDING' => PaymentState::Processing,
            default => PaymentState::Pending,
        };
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
            if (($link['rel'] ?? null) === 'approve' && is_string($link['href'] ?? null)) {
                return new RedirectToUrl(url: PayPalPayload::string(payload: $link, key: 'href'));
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function captureReference(array $payload): PaymentReference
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

        throw new MalformedResponseException('PayPal refund response does not identify its capture');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function failure(array $payload, string $status): ?PaymentFailure
    {
        if (!in_array($status, ['DECLINED', 'DENIED', 'FAILED'], true)) {
            return null;
        }
        /** @var array<string, scalar|null> $details */
        $details = [];
        $reason = isset($payload['status_details']) && $payload['status_details'] instanceof \stdClass
            ? get_object_vars($payload['status_details'])
            : [];
        if (isset($reason['reason']) && is_string($reason['reason']) && $reason['reason'] !== '') {
            $details['reason'] = $reason['reason'];
        }

        return new PaymentFailure(code: strtolower($status), message: 'PayPal operation ' . strtolower($status), details: $details);
    }
}
