<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Payments\AuthContext;

/**
 * Caches an access token from an expiring provider and reuses it until a
 * safety margin before its reported expiry, so the OAuth round trip is paid
 * once per token lifetime instead of once per API call.
 *
 * The margin exists because the provider's clock and PayPal's may disagree:
 * with the default 60 seconds a token is treated as expired 60 seconds
 * before PayPal would actually reject it. A margin of 0 disables it.
 *
 * Not thread-safe by design: concurrent first calls may exchange more than
 * one token; each caller still receives a valid token.
 *
 * @api
 */
final class PayPalCachedTokenProvider implements PayPalAccessTokenProviderInterface
{
    private ?PayPalAccessToken $cached = null;

    public function __construct(
        private readonly PayPalExpiringAccessTokenProviderInterface $provider,
        private readonly ClockInterface $clock,
        private readonly int $safetyMarginSeconds = 60,
    ) {
        if ($this->safetyMarginSeconds < 0) {
            throw new \InvalidArgumentException('PayPal token cache safety margin cannot be negative');
        }
    }

    #[\Override]
    public function authentication(): AuthContext
    {
        return AuthContext::bearer(token: $this->currentToken()->token);
    }

    private function currentToken(): PayPalAccessToken
    {
        if (
            !$this->cached instanceof \Rasuvaeff\PaymentsPayPal\PayPalAccessToken
            || $this->clock->now()->getTimestamp() >= $this->cached->expiresAt->getTimestamp() - $this->safetyMarginSeconds
        ) {
            $this->cached = $this->provider->accessToken();
        }

        return $this->cached;
    }
}
