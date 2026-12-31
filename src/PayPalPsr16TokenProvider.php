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
 * trusts with credentials.
 *
 * The cache key must differ for every client id and environment that share a
 * cache. Two providers with different credentials under one key read each
 * other's token, and a gateway then acts on the other PayPal account. The
 * default key is one constant: pass your own when more than one set of
 * credentials can reach the cache, or build the gateway with
 * {@see PayPalGatewayFactory::withSharedCachedOAuth()}, which derives the key
 * from the client id and the API base URI.
 *
 * Concurrent misses may exchange more than one token — PayPal allows this and
 * every caller still receives a valid token. Locking would cost more than the
 * duplicate exchange.
 *
 * @api
 */
final readonly class PayPalPsr16TokenProvider implements PayPalInvalidatableAccessTokenProviderInterface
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
        try {
            $cached = $this->nonEmptyString(value: $this->cache->get($this->cacheKey));
        } catch (\Throwable) {
            $cached = null;
        }

        if ($cached !== null) {
            return AuthContext::bearer(token: $cached);
        }

        $token = $this->provider->accessToken();
        $lifetime = $token->expiresAt->getTimestamp() - $this->clock->now()->getTimestamp() - $this->safetyMarginSeconds;

        if ($lifetime > 0) {
            try {
                $this->cache->set($this->cacheKey, $token->token(), $lifetime);
            } catch (\Throwable) {
                // The token is good without the cache; the next call exchanges another one.
            }
        }

        return $token->authentication();
    }

    #[\Override]
    public function invalidate(): void
    {
        $this->cache->delete($this->cacheKey);
    }

    /**
     * A PSR-16 pool hands back whatever was stored under the key — another
     * writer, a serializer or a cache flush can leave anything there — so a
     * hit counts only when it is a non-empty string.
     *
     * @return non-empty-string|null
     */
    private function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
