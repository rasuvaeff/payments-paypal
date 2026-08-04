<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

/**
 * @api
 */
final readonly class PayPalGatewayConfig
{
    /** @var non-empty-string */
    public string $apiBaseUri;

    public function __construct(
        string $apiBaseUri = 'https://api-m.paypal.com',
        public bool $sandbox = false,
    ) {
        $parts = parse_url($apiBaseUri);

        if ($apiBaseUri === '' || $parts === false || ($parts['scheme'] ?? null) !== 'https' || ($parts['host'] ?? null) === null || isset($parts['query'], $parts['fragment']) || str_ends_with($apiBaseUri, '/')) {
            throw new \InvalidArgumentException('PayPal API base URI must be an absolute HTTPS URI without a trailing slash');
        }

        $this->apiBaseUri = $apiBaseUri;
    }
}
