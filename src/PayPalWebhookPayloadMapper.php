<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\ObservedPaymentEvent;
use Rasuvaeff\Payments\PaymentReference;
use Rasuvaeff\Payments\ProviderEventType;
use Rasuvaeff\Payments\RefundReference;
use Rasuvaeff\Payments\UnsupportedWebhookEventException;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\Payments\WebhookPayloadMapperInterface;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalPayload;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalProvider;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalResponseMapper;

/** @api */
final readonly class PayPalWebhookPayloadMapper implements WebhookPayloadMapperInterface
{
    private const string REVERSED = 'PAYMENT.CAPTURE.REVERSED';
    private const array REFUND_EVENTS = ['PAYMENT.CAPTURE.REFUNDED', self::REVERSED, 'PAYMENT.REFUND.PENDING', 'PAYMENT.REFUND.FAILED'];

    #[\Override]
    public function map(WebhookInput $input, ProviderEventType $type): ObservedPaymentEvent
    {
        if ($type->provider->value !== PayPalProvider::get()->value) {
            throw new \InvalidArgumentException('PayPal webhook mapper requires the paypal provider');
        }

        return PayPalResponseMapper::guard(fn(): ObservedPaymentEvent => $this->mapBody(input: $input, type: $type));
    }

    private function mapBody(WebhookInput $input, ProviderEventType $type): ObservedPaymentEvent
    {
        try {
            $decoded = json_decode($input->rawBody, associative: false, depth: 512, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new MalformedResponseException('PayPal webhook body is not valid JSON', previous: $exception);
        }
        if (!$decoded instanceof \stdClass) {
            throw new MalformedResponseException('PayPal webhook body must be a JSON object');
        }
        $payload = PayPalPayload::fields(object: $decoded);
        $id = $this->id(value: PayPalPayload::string(payload: $payload, key: 'id'), name: 'PayPal event id');
        if (PayPalPayload::string(payload: $payload, key: 'event_type') !== $type->name) {
            throw new MalformedResponseException('PayPal webhook type does not match the recognized event type');
        }
        $occurredAt = $this->date(value: PayPalPayload::string(payload: $payload, key: 'create_time'));
        $resource = PayPalPayload::object(payload: $payload, key: 'resource');

        if (str_starts_with($type->name, 'CHECKOUT.ORDER.')) {
            return $this->orderEvent(id: $id, type: $type, resource: $resource, occurredAt: $occurredAt);
        }
        if (in_array($type->name, self::REFUND_EVENTS, strict: true)) {
            return $this->refundEvent(id: $id, type: $type, resource: $resource, occurredAt: $occurredAt);
        }
        if (str_starts_with($type->name, 'PAYMENT.CAPTURE.')) {
            return $this->captureEvent(id: $id, type: $type, resource: $resource, occurredAt: $occurredAt);
        }

        throw new UnsupportedWebhookEventException('PayPal webhook event "' . $type->name . '" is unsupported');
    }

    /**
     * @param array<string, mixed> $resource
     */
    private function orderEvent(string $id, ProviderEventType $type, array $resource, \DateTimeImmutable $occurredAt): ObservedPaymentEvent
    {
        $orderId = $this->id(value: PayPalPayload::string(payload: $resource, key: 'id'), name: 'PayPal order id');
        $status = PayPalPayload::string(payload: $resource, key: 'status');
        $captureStatus = $status === PayPalResponseMapper::ORDER_COMPLETED ? $this->completedOrderCaptureStatus(order: $resource) : null;

        return new ObservedPaymentEvent(providerEventId: $id, type: $type, payment: new PaymentReference(provider: PayPalProvider::get(), id: $orderId, kind: 'order'), state: PayPalResponseMapper::orderState(status: $status, captureStatus: $captureStatus), rawStatus: $captureStatus ?? $status, occurredAt: $occurredAt);
    }

    /**
     * A completed order takes the state of its capture (see
     * {@see PayPalResponseMapper::orderState()}). The event resource may omit
     * the purchase units; the order then stays `Processing` until a capture
     * event or a re-fetch says more.
     *
     * @param array<string, mixed> $order
     */
    private function completedOrderCaptureStatus(array $order): ?string
    {
        if (!isset($order['purchase_units'])) {
            return null;
        }

        $units = PayPalPayload::objectList(payload: $order, key: 'purchase_units');

        if (count($units) !== 1) {
            throw new MalformedResponseException(
                'PayPal order carries ' . count($units) . ' purchase units; only a single purchase unit is supported',
            );
        }

        $capture = PayPalResponseMapper::completedOrderCapture(unit: $units[0]);

        return $capture === null ? null : PayPalPayload::string(payload: $capture, key: 'status');
    }

    /**
     * @param array<string, mixed> $resource
     */
    private function captureEvent(string $id, ProviderEventType $type, array $resource, \DateTimeImmutable $occurredAt): ObservedPaymentEvent
    {
        $captureId = $this->id(value: PayPalPayload::string(payload: $resource, key: 'id'), name: 'PayPal capture id');
        $status = PayPalPayload::string(payload: $resource, key: 'status');

        return new ObservedPaymentEvent(providerEventId: $id, type: $type, payment: new PaymentReference(provider: PayPalProvider::get(), id: $captureId, kind: 'capture'), state: PayPalResponseMapper::paymentState(status: $status), rawStatus: $status, occurredAt: $occurredAt);
    }

    /**
     * `PAYMENT.CAPTURE.REFUNDED`, `PAYMENT.REFUND.PENDING` and
     * `PAYMENT.REFUND.FAILED` carry the refund resource; its `up` link names
     * the capture it returns money from. PayPal publishes no example of the
     * `PAYMENT.CAPTURE.REVERSED` resource: it is read the same way, and one
     * that does not link a capture is refused with a message naming the
     * chargeback, so it is not lost behind a generic refund error.
     *
     * @param array<string, mixed> $resource
     */
    private function refundEvent(string $id, ProviderEventType $type, array $resource, \DateTimeImmutable $occurredAt): ObservedPaymentEvent
    {
        $refundId = $this->id(value: PayPalPayload::string(payload: $resource, key: 'id'), name: 'PayPal refund id');
        $status = PayPalPayload::string(payload: $resource, key: 'status');
        $capture = isset($resource['links']) ? (new PayPalResponseMapper())->captureReference(payload: $resource) : null;

        if (!$capture instanceof \Rasuvaeff\Payments\PaymentReference) {
            throw new MalformedResponseException($type->name === self::REVERSED
                ? 'PayPal ' . self::REVERSED . ' resource does not link a capture; a chargeback on resource ' . $refundId . ' needs a capture read to reconcile'
                : 'PayPal refund webhook must link the refunded capture');
        }

        return new ObservedPaymentEvent(
            providerEventId: $id,
            type: $type,
            payment: $capture,
            state: PayPalResponseMapper::refundState(status: $status),
            rawStatus: $status,
            occurredAt: $occurredAt,
            refund: new RefundReference(provider: PayPalProvider::get(), id: $refundId, kind: 'refund'),
        );
    }

    /** @return non-empty-string */
    private function id(string $value, string $name): string
    {
        if ($value === '' || strlen($value) > 255 || preg_match('/^[A-Za-z0-9_-]+\z/', $value) !== 1) {
            throw new MalformedResponseException($name . ' has invalid format');
        }

        return $value;
    }

    private function date(string $value): \DateTimeImmutable
    {
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception $exception) {
            throw new MalformedResponseException('PayPal webhook timestamp has invalid format', previous: $exception);
        }
    }
}
