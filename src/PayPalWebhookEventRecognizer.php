<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Rasuvaeff\Payments\ProviderEventType;
use Rasuvaeff\Payments\WebhookEventRecognizerInterface;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalProvider;

/** @api */
final readonly class PayPalWebhookEventRecognizer implements WebhookEventRecognizerInterface
{
    private const array SUPPORTED = [
        'CHECKOUT.ORDER.APPROVED',
        'CHECKOUT.ORDER.COMPLETED',
        'PAYMENT.CAPTURE.COMPLETED',
        // Payments v2 names a declined capture DECLINED; DENIED is the v1 name,
        // kept for endpoints still subscribed to it
        // (https://developer.paypal.com/api/rest/webhooks/event-names/).
        'PAYMENT.CAPTURE.DECLINED',
        'PAYMENT.CAPTURE.DENIED',
        'PAYMENT.CAPTURE.PENDING',
        // The resource of these two is a refund of the capture: a merchant
        // refund (also from the dashboard) and a reversal (chargeback).
        'PAYMENT.CAPTURE.REFUNDED',
        'PAYMENT.CAPTURE.REVERSED',
        // A refund still pending (eCheck) and one that failed; the resource is
        // the refund (Payments v2 event names).
        'PAYMENT.REFUND.PENDING',
        'PAYMENT.REFUND.FAILED',
    ];

    #[\Override]
    public function recognize(string $providerEventType): ?ProviderEventType
    {
        if (!in_array($providerEventType, self::SUPPORTED, strict: true)) {
            return null;
        }

        return new ProviderEventType(provider: PayPalProvider::get(), name: $providerEventType);
    }
}
