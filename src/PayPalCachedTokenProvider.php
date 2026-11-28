<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Payments\AuthContext;

/**
 * Caches an access token from an expiring provider in memory and reuses it
 * until a safety margin before its reported expiry.
 *
 * The cache lives as long as this object does. Under php-fpm that is one
 * request: it saves the second and third API call within that request — a
 * webhook verification plus a gateway call, say — and exchanges a fresh token
 * on the next request. To pay the OAuth round trip once per *token lifetime*
 * the cache has to outlive the request: run on a long-lived worker
 * (RoadRunner, Swoole), or use {@see PayPalPsr16TokenProvider}, which shares
 * one token across processes.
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
final class PayPalCachedTokenProvider implements PayPalInvalidatableAccessTokenProviderInterface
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
        return $this->currentToken()->authentication();
    }

    #[\Override]
    public function invalidate(): void
    {
        $this->cached = null;
    }

    private function currentToken(): PayPalAccessToken
    {
        if (
            !$this->cached instanceof PayPalAccessToken
            || $this->clock->now()->getTimestamp() >= $this->cached->expiresAt->getTimestamp() - $this->safetyMarginSeconds
        ) {
            $this->cached = $this->provider->accessToken();
        }

        return $this->cached;
    }
}
