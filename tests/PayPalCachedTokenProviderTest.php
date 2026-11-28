<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Rasuvaeff\Payments\FormRequestBuilder;
use Rasuvaeff\Payments\TransportInterface;
use Rasuvaeff\PaymentsPayPal\PayPalCachedTokenProvider;
use Rasuvaeff\PaymentsPayPal\PayPalCredentials;
use Rasuvaeff\PaymentsPayPal\PayPalOAuthTokenProvider;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

use function Rasuvaeff\Understudy\verify;
use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(PayPalCachedTokenProvider::class)]
final class PayPalCachedTokenProviderTest
{
    public function reusesTheTokenUntilTheSafetyMargin(): void
    {
        $clock = new MutableClock(timestamp: FixedClock::NOW);
        $transport = $this->transportReturning(
            new Response(status: 200, body: '{"access_token":"token-1","expires_in":3600}'),
            new Response(status: 200, body: '{"access_token":"token-2","expires_in":3600}'),
        );
        $cache = new PayPalCachedTokenProvider(
            provider: $this->provider(transport: $transport, clock: $clock),
            clock: $clock,
            safetyMarginSeconds: 60,
        );

        Assert::same($cache->authentication()->headers(), ['Authorization' => 'Bearer token-1']);
        Assert::same($cache->authentication()->headers(), ['Authorization' => 'Bearer token-1']);

        $clock->advanceTo(timestamp: FixedClock::NOW + 3539);
        Assert::same($cache->authentication()->headers(), ['Authorization' => 'Bearer token-1']);

        $clock->advanceTo(timestamp: FixedClock::NOW + 3540);
        Assert::same($cache->authentication()->headers(), ['Authorization' => 'Bearer token-2']);
        verify(fn() => $transport->send(Arg::any()), times: 2);
    }

    /**
     * After a 401 (a rotated secret, a revoked token) the gateway invalidates
     * the cache, and the next call exchanges a fresh token instead of
     * replaying the rejected one until it expires.
     */
    public function exchangesAFreshTokenAfterInvalidation(): void
    {
        $clock = new MutableClock(timestamp: FixedClock::NOW);
        $transport = $this->transportReturning(
            new Response(status: 200, body: '{"access_token":"token-1","expires_in":3600}'),
            new Response(status: 200, body: '{"access_token":"token-2","expires_in":3600}'),
        );
        $cache = new PayPalCachedTokenProvider(provider: $this->provider(transport: $transport, clock: $clock), clock: $clock);

        Assert::same($cache->authentication()->headers(), ['Authorization' => 'Bearer token-1']);
        $cache->invalidate();
        Assert::same($cache->authentication()->headers(), ['Authorization' => 'Bearer token-2']);
        Assert::same($cache->authentication()->headers(), ['Authorization' => 'Bearer token-2']);
        verify(fn() => $transport->send(Arg::any()), times: 2);
    }

    public function exchangesOncePerFreshTokenWithZeroMargin(): void
    {
        $clock = new MutableClock(timestamp: FixedClock::NOW);
        $transport = $this->transportReturning(
            new Response(status: 200, body: '{"access_token":"token-1","expires_in":60}'),
            new Response(status: 200, body: '{"access_token":"token-2","expires_in":60}'),
        );
        $cache = new PayPalCachedTokenProvider(
            provider: $this->provider(transport: $transport, clock: $clock),
            clock: $clock,
            safetyMarginSeconds: 0,
        );

        Assert::same($cache->authentication()->headers(), ['Authorization' => 'Bearer token-1']);

        $clock->advanceTo(timestamp: FixedClock::NOW + 59);
        Assert::same($cache->authentication()->headers(), ['Authorization' => 'Bearer token-1']);

        $clock->advanceTo(timestamp: FixedClock::NOW + 60);
        Assert::same($cache->authentication()->headers(), ['Authorization' => 'Bearer token-2']);
        verify(fn() => $transport->send(Arg::any()), times: 2);
    }

    public function rejectsANegativeSafetyMargin(): void
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('PayPal token cache safety margin cannot be negative');
        new PayPalCachedTokenProvider(
            provider: $this->provider(transport: Understudy::for(TransportInterface::class), clock: new FixedClock()),
            clock: new FixedClock(),
            safetyMarginSeconds: -1,
        );
    }

    private function provider(TransportInterface $transport, \Psr\Clock\ClockInterface $clock): PayPalOAuthTokenProvider
    {
        $factory = new Psr17Factory();

        return new PayPalOAuthTokenProvider(
            credentials: new PayPalCredentials(clientId: 'client', clientSecret: 'secret'),
            transport: $transport,
            formRequestBuilder: new FormRequestBuilder(requestFactory: $factory, streamFactory: $factory),
            responseDecoder: new PayPalResponseDecoder(),
            clock: $clock,
        );
    }

    private function transportReturning(Response ...$responses): TransportInterface
    {
        $transport = Understudy::for(TransportInterface::class);
        when(fn() => $transport->send(Arg::any()))->returns(...$responses);

        return $transport;
    }
}
