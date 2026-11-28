<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Payments\InvalidWebhook;
use Rasuvaeff\Payments\PaymentProvider;
use Rasuvaeff\Payments\ValidWebhook;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\Payments\WebhookValidatorInterface;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalPayload;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalProvider;

/**
 * Accepts a delivery only after PayPal's verification endpoint does.
 *
 * PayPal's signature does not expire, so replay protection rests on the
 * event store. `$maximumTransmissionAgeSeconds` (with a clock) additionally
 * refuses a delivery whose `PayPal-Transmission-Time` lies outside that window
 * before the verification call. It is opt-in: PayPal does not document whether
 * a retried delivery carries a fresh transmission time, and a window that
 * refused retries would lose events.
 *
 * @api
 */
final readonly class PayPalWebhookValidator implements WebhookValidatorInterface
{
    /** PayPal retries a delivery for up to three days. */
    private const int MAXIMUM_WINDOW_SECONDS = 259_200;

    /** @var int<1, 259200>|null */
    private ?int $maximumTransmissionAgeSeconds;

    public function __construct(
        private PayPalWebhookVerifierInterface $verifier,
        private ?ClockInterface $clock = null,
        ?int $maximumTransmissionAgeSeconds = null,
    ) {
        if ($maximumTransmissionAgeSeconds !== null) {
            if ($maximumTransmissionAgeSeconds < 1 || $maximumTransmissionAgeSeconds > self::MAXIMUM_WINDOW_SECONDS) {
                throw new \InvalidArgumentException('PayPal webhook transmission window must be between 1 and 259200 seconds');
            }
            if (!$clock instanceof ClockInterface) {
                throw new \InvalidArgumentException('PayPal webhook transmission window needs a clock');
            }
        }

        $this->maximumTransmissionAgeSeconds = $maximumTransmissionAgeSeconds;
    }

    #[\Override]
    public function provider(): PaymentProvider
    {
        return PayPalProvider::get();
    }

    #[\Override]
    public function validate(WebhookInput $input): ValidWebhook|InvalidWebhook
    {
        if ($input->provider->value !== PayPalProvider::get()->value) {
            return new InvalidWebhook(reason: 'Webhook provider is not PayPal');
        }
        $stale = $this->staleTransmission(input: $input);
        if ($stale instanceof InvalidWebhook) {
            return $stale;
        }
        if (!$this->verifier->verify(input: $input)) {
            return new InvalidWebhook(reason: 'PayPal webhook verification failed');
        }

        try {
            $decoded = json_decode($input->rawBody, associative: false, depth: 512, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new InvalidWebhook(reason: 'PayPal webhook body is not a JSON object');
        }
        if (!$decoded instanceof \stdClass) {
            return new InvalidWebhook(reason: 'PayPal webhook body is not a JSON object');
        }
        $payload = PayPalPayload::fields(object: $decoded);
        $id = $payload['id'] ?? null;
        if (!is_string($id) || $id === '' || preg_match('/^[A-Za-z0-9_-]+\z/', $id) !== 1 || strlen($id) > 255) {
            return new InvalidWebhook(reason: 'PayPal webhook event id is invalid');
        }

        return new ValidWebhook(providerEventId: $id);
    }

    private function staleTransmission(WebhookInput $input): ?InvalidWebhook
    {
        if ($this->maximumTransmissionAgeSeconds === null || !$this->clock instanceof ClockInterface) {
            return null;
        }

        $values = $input->header(name: 'PayPal-Transmission-Time');
        $value = count($values) === 1 ? trim($values[0]) : '';

        try {
            $sent = $value !== '' ? new \DateTimeImmutable($value) : null;
        } catch (\Exception) {
            $sent = null;
        }

        if (!$sent instanceof \DateTimeImmutable) {
            return new InvalidWebhook(reason: 'PayPal-Transmission-Time header is missing or unreadable');
        }

        if (abs($this->clock->now()->getTimestamp() - $sent->getTimestamp()) > $this->maximumTransmissionAgeSeconds) {
            return new InvalidWebhook(reason: 'PayPal webhook transmission time is outside the allowed window');
        }

        return null;
    }
}
