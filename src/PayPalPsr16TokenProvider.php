<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Psr\Clock\ClockInterface;
use Psr\SimpleCache\CacheInterface;
use Rasuvaeff\Payments\AuthContext;

/**
 * Caches the PayPal access token in a PSR-16 cache, so the OAuth exchange is
 * paid once per token lifetime across processes.
 *
 * This is the provider most deployments want. {@see PayPalCachedTokenProvider}
 * keeps the token in an object property, which under php-fpm lives exactly as
 * long as one request: it saves the second and third call inside that request
 * and exchanges a fresh token on the next one. Only a long-lived worker
 * (RoadRunner, Swoole) makes an in-memory cache last a token lifetime. A
 * shared cache does it everywhere.
 *
 * The entry is stored with a TTL that already subtracts the safety margin, so
 * a cache hit is a token PayPal will still accept even if the two clocks
 * disagree by up to that margin.
 *
 * The token is a credential: point this at a cache backend your application
 * trusts with credentials, and give the key its own namespace when a cache is
 * shared between tenants.
 *
 * Concurrent misses may exchange more than one token — PayPal allows this and
 * every caller still receives a valid token. Locking would cost more than the
 * duplicate exchange.
 *
 * @api
 */
final readonly class PayPalPsr16TokenProvider implements PayPalAccessTokenProviderInterface
{
    public const string DEFAULT_CACHE_KEY = 'rasuvaeff.payments.paypal.access-token';

    /** @var non-empty-string */
    private string $cacheKey;

    public function __construct(
        private PayPalExpiringAccessTokenProviderInterface $provider,
        private CacheInterface $cache,
        private ClockInterface $clock,
        string $cacheKey = self::DEFAULT_CACHE_KEY,
        private int $safetyMarginSeconds = 60,
    ) {
        if ($this->safetyMarginSeconds < 0) {
            throw new \InvalidArgumentException('PayPal token cache safety margin cannot be negative');
        }

        if ($cacheKey === '' || preg_match('/^[^{}()\/\\\\@:]{1,64}\z/', $cacheKey) !== 1) {
            throw new \InvalidArgumentException('PayPal token cache key must be a PSR-16 key of at most 64 characters');
        }

        $this->cacheKey = $cacheKey;
    }

    #[\Override]
    public function authentication(): AuthContext
    {
        /** @var mixed $cached */
        $cached = $this->cache->get($this->cacheKey);

        if (is_string($cached) && $cached !== '') {
            return AuthContext::bearer(token: $cached);
        }

        $token = $this->provider->accessToken();
        $lifetime = $token->expiresAt->getTimestamp() - $this->clock->now()->getTimestamp() - $this->safetyMarginSeconds;

        if ($lifetime > 0) {
            $this->cache->set($this->cacheKey, $token->token(), $lifetime);
        }

        return $token->authentication();
    }
}
