<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Rasuvaeff\Payments\WebhookEventRecognizerInterface;
use Rasuvaeff\PaymentsContracts\ProviderEventType;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalProvider;

/** @api */
final readonly class PayPalWebhookEventRecognizer implements WebhookEventRecognizerInterface
{
    private const array SUPPORTED = [
        'CHECKOUT.ORDER.APPROVED',
        'CHECKOUT.ORDER.COMPLETED',
        'PAYMENT.CAPTURE.COMPLETED',
        'PAYMENT.CAPTURE.DENIED',
        'PAYMENT.CAPTURE.PENDING',
    ];

    #[\Override]
    public function recognize(string $providerEventType): ?ProviderEventType
    {
        if (!in_array($providerEventType, self::SUPPORTED, true)) {
            return null;
        }

        return new ProviderEventType(provider: PayPalProvider::get(), name: $providerEventType);
    }
}
