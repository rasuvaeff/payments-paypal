<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Rasuvaeff\Payments\WebhookEventTypeExtractorInterface;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalPayload;

/** @api */
final readonly class PayPalWebhookEventTypeExtractor implements WebhookEventTypeExtractorInterface
{
    #[\Override]
    public function extract(WebhookInput $input): ?string
    {
        try {
            $decoded = json_decode($input->rawBody, associative: false, depth: 512, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!$decoded instanceof \stdClass) {
            return null;
        }
        $payload = PayPalPayload::fields(object: $decoded);
        if (!isset($payload['event_type']) || !is_string($payload['event_type']) || $payload['event_type'] === '') {
            return null;
        }

        return $payload['event_type'];
    }
}
