<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Rasuvaeff\Payments\FormRequestBuilder;
use Rasuvaeff\Payments\TransportInterface;
use Rasuvaeff\PaymentsPayPal\PayPalCredentials;
use Rasuvaeff\PaymentsPayPal\PayPalOAuthTokenProvider;
use Rasuvaeff\PaymentsPayPal\PayPalPsr16TokenProvider;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

use function Rasuvaeff\Understudy\verify;
use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(PayPalPsr16TokenProvider::class)]
final class PayPalPsr16TokenProviderTest
{
    /**
     * The point of a shared cache: the token survives the process that
     * fetched it, which is what an in-memory cache cannot do under php-fpm.
     */
    public function servesASecondProcessFromTheCacheWithoutAnExchange(): void
    {
        $clock = new MutableClock(timestamp: FixedClock::NOW);
        $cache = new ArrayCache();
        $transport = $this->transportReturning(
            new Response(status: 200, body: '{"access_token":"token-1","expires_in":3600}'),
        );

        $first = $this->provider(cache: $cache, transport: $transport, clock: $clock);
        Assert::same($first->authentication()->headers(), ['Authorization' => 'Bearer token-1']);

        // A brand new provider object stands in for the next request's container.
        $second = $this->provider(cache: $cache, transport: $transport, clock: $clock);
        Assert::same($second->authentication()->headers(), ['Authorization' => 'Bearer token-1']);
        verify(fn() => $transport->send(Arg::any()), times: 1);
        Assert::same($cache->writes, 1);
    }

    /**
     * Invalidation drops the shared entry, so every process exchanges a
     * fresh token after a 401 instead of replaying the rejected one.
     */
    public function dropsTheSharedEntryOnInvalidation(): void
    {
        $cache = new ArrayCache();
        $transport = $this->transportReturning(
            new Response(status: 200, body: '{"access_token":"token-1","expires_in":3600}'),
            new Response(status: 200, body: '{"access_token":"token-2","expires_in":3600}'),
        );
        $provider = $this->provider(cache: $cache, transport: $transport);

        Assert::same($provider->authentication()->headers(), ['Authorization' => 'Bearer token-1']);
        $provider->invalidate();
        Assert::same($cache->values, []);
        Assert::same($provider->authentication()->headers(), ['Authorization' => 'Bearer token-2']);
        verify(fn() => $transport->send(Arg::any()), times: 2);
    }

    /**
     * The stored TTL already subtracts the margin, so an entry that is still
     * in the cache is a token PayPal will still accept even if the two clocks
     * disagree by up to that margin.
     */
    public function storesTheTokenWithATtlThatSubtractsTheSafetyMargin(): void
    {
        $cache = new ArrayCache();
        $transport = $this->transportReturning(
            new Response(status: 200, body: '{"access_token":"token-1","expires_in":3600}'),
        );

        $this->provider(cache: $cache, transport: $transport)->authentication();

        Assert::same($cache->values[PayPalPsr16TokenProvider::DEFAULT_CACHE_KEY], 'token-1');
        Assert::same($cache->ttls[PayPalPsr16TokenProvider::DEFAULT_CACHE_KEY], 3540);
    }

    public function honoursACustomCacheKey(): void
    {
        $cache = new ArrayCache();
        $transport = $this->transportReturning(
            new Response(status: 200, body: '{"access_token":"token-1","expires_in":3600}'),
        );

        $this->provider(cache: $cache, transport: $transport, cacheKey: 'tenant-7.paypal')->authentication();

        Assert::same($cache->values['tenant-7.paypal'] ?? null, 'token-1');
        Assert::false(isset($cache->values[PayPalPsr16TokenProvider::DEFAULT_CACHE_KEY]));
    }

    /**
     * A token that is already inside its safety margin is used once and not
     * stored: caching it would hand the next caller a token about to expire.
     */
    public function doesNotStoreATokenThatIsAlreadyInsideItsMargin(): void
    {
        $cache = new ArrayCache();
        $transport = $this->transportReturning(
            new Response(status: 200, body: '{"access_token":"token-1","expires_in":60}'),
            new Response(status: 200, body: '{"access_token":"token-2","expires_in":60}'),
        );
        $provider = $this->provider(cache: $cache, transport: $transport);

        Assert::same($provider->authentication()->headers(), ['Authorization' => 'Bearer token-1']);
        Assert::same($cache->writes, 0);
        Assert::same($provider->authentication()->headers(), ['Authorization' => 'Bearer token-2']);
        verify(fn() => $transport->send(Arg::any()), times: 2);
    }

    public function refetchesWhenTheCacheHoldsSomethingUnusable(): void
    {
        $cache = new ArrayCache();
        $cache->values[PayPalPsr16TokenProvider::DEFAULT_CACHE_KEY] = '';
        $transport = $this->transportReturning(
            new Response(status: 200, body: '{"access_token":"token-1","expires_in":3600}'),
        );

        $headers = $this->provider(cache: $cache, transport: $transport)->authentication()->headers();

        Assert::same($headers, ['Authorization' => 'Bearer token-1']);
        verify(fn() => $transport->send(Arg::any()), times: 1);
    }

    public function refetchesWhenTheCacheHoldsANonString(): void
    {
        $cache = new ArrayCache();
        $cache->values[PayPalPsr16TokenProvider::DEFAULT_CACHE_KEY] = 42;
        $transport = $this->transportReturning(
            new Response(status: 200, body: '{"access_token":"token-1","expires_in":3600}'),
        );

        $headers = $this->provider(cache: $cache, transport: $transport)->authentication()->headers();

        Assert::same($headers, ['Authorization' => 'Bearer token-1']);
        verify(fn() => $transport->send(Arg::any()), times: 1);
    }

    /**
     * Zero is a legal margin — it means "trust the reported expiry exactly" —
     * so the boundary has to be accepted, not merely not-negative.
     */
    public function acceptsAZeroSafetyMargin(): void
    {
        $cache = new ArrayCache();
        $transport = $this->transportReturning(
            new Response(status: 200, body: '{"access_token":"token-1","expires_in":3600}'),
        );

        $this->provider(cache: $cache, transport: $transport, safetyMarginSeconds: 0)->authentication();

        Assert::same($cache->ttls[PayPalPsr16TokenProvider::DEFAULT_CACHE_KEY], 3600);
    }

    public function rejectsANegativeSafetyMargin(): void
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('PayPal token cache safety margin cannot be negative');
        $this->provider(cache: new ArrayCache(), transport: Understudy::for(TransportInterface::class), safetyMarginSeconds: -1);
    }

    #[DataProvider('invalidCacheKeyProvider')]
    public function rejectsKeysPsr16ReservesOrCannotHold(string $key): void
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('PayPal token cache key must be a PSR-16 key of at most 64 characters');
        $this->provider(cache: new ArrayCache(), transport: Understudy::for(TransportInterface::class), cacheKey: $key);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidCacheKeyProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'reserved brace' => ['token{1}'];
        yield 'reserved parenthesis' => ['token(1)'];
        yield 'reserved slash' => ['token/1'];
        yield 'reserved backslash' => ['token\\1'];
        yield 'reserved at' => ['token@1'];
        yield 'reserved colon' => ['token:1'];
        yield 'too long' => [str_repeat('k', 65)];
    }

    public function acceptsAKeyAtTheLengthBoundary(): void
    {
        $cache = new ArrayCache();
        $key = str_repeat('k', 64);
        $transport = $this->transportReturning(
            new Response(status: 200, body: '{"access_token":"token-1","expires_in":3600}'),
        );

        $this->provider(cache: $cache, transport: $transport, cacheKey: $key)->authentication();

        Assert::same($cache->values[$key] ?? null, 'token-1');
    }

    private function provider(
        ArrayCache $cache,
        TransportInterface $transport,
        ?MutableClock $clock = null,
        string $cacheKey = PayPalPsr16TokenProvider::DEFAULT_CACHE_KEY,
        int $safetyMarginSeconds = 60,
    ): PayPalPsr16TokenProvider {
        $factory = new Psr17Factory();
        $clock ??= new MutableClock(timestamp: FixedClock::NOW);

        return new PayPalPsr16TokenProvider(
            provider: new PayPalOAuthTokenProvider(
                credentials: new PayPalCredentials(clientId: 'client', clientSecret: 'secret'),
                transport: $transport,
                formRequestBuilder: new FormRequestBuilder(requestFactory: $factory, streamFactory: $factory),
                responseDecoder: new PayPalResponseDecoder(),
                clock: $clock,
            ),
            cache: $cache,
            clock: $clock,
            cacheKey: $cacheKey,
            safetyMarginSeconds: $safetyMarginSeconds,
        );
    }

    private function transportReturning(Response ...$responses): TransportInterface
    {
        $transport = Understudy::for(TransportInterface::class);
        when(fn() => $transport->send(Arg::any()))->returns(...$responses);

        return $transport;
    }
}
