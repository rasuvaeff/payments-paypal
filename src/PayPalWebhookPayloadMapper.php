<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\ObservedPaymentEvent;
use Rasuvaeff\Payments\PaymentReference;
use Rasuvaeff\Payments\ProviderEventType;
use Rasuvaeff\Payments\UnsupportedWebhookEventException;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\Payments\WebhookPayloadMapperInterface;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalPayload;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalProvider;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalResponseMapper;

/** @api */
final readonly class PayPalWebhookPayloadMapper implements WebhookPayloadMapperInterface
{
    #[\Override]
    public function map(WebhookInput $input, ProviderEventType $type): ObservedPaymentEvent
    {
        if ($type->provider->value !== PayPalProvider::get()->value) {
            throw new \InvalidArgumentException('PayPal webhook mapper requires the paypal provider');
        }

        try {
            $decoded = json_decode($input->rawBody, associative: false, depth: 512, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new MalformedResponseException('PayPal webhook body is not valid JSON', previous: $exception);
        }
        if (!$decoded instanceof \stdClass) {
            throw new MalformedResponseException('PayPal webhook body must be a JSON object');
        }
        $payload = get_object_vars($decoded);
        $id = $this->id(value: PayPalPayload::string(payload: $payload, key: 'id'), name: 'PayPal event id');
        if (PayPalPayload::string(payload: $payload, key: 'event_type') !== $type->name) {
            throw new MalformedResponseException('PayPal webhook type does not match the recognized event type');
        }
        $occurredAt = $this->date(value: PayPalPayload::string(payload: $payload, key: 'create_time'));
        $resource = PayPalPayload::object(payload: $payload, key: 'resource');

        if (str_starts_with($type->name, 'CHECKOUT.ORDER.')) {
            return $this->orderEvent(id: $id, type: $type, resource: $resource, occurredAt: $occurredAt);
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
