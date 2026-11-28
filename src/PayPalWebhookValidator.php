<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Rasuvaeff\Payments\InvalidWebhook;
use Rasuvaeff\Payments\PaymentProvider;
use Rasuvaeff\Payments\ValidWebhook;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\Payments\WebhookValidatorInterface;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalPayload;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalProvider;

/** @api */
final readonly class PayPalWebhookValidator implements WebhookValidatorInterface
{
    public function __construct(private PayPalWebhookVerifierInterface $verifier) {}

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
}
