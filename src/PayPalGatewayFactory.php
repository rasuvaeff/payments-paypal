<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Rasuvaeff\Payments\FormRequestBuilder;
use Rasuvaeff\Payments\JsonRequestBuilder;
use Rasuvaeff\Payments\Psr18Transport;

/**
 * Wires the default PayPal gateway composition from PSR implementations: a
 * PSR-18 client behind {@see Psr18Transport}, the JSON request builder the
 * Orders API expects and the PayPal error-envelope decoder.
 *
 * The token provider is passed in because it is the application's caching
 * decision: use {@see PayPalOAuthTokenProvider} directly for one exchange per
 * call, or wrap it in {@see PayPalCachedTokenProvider} to reuse tokens.
 *
 * ```php
 * $gateway = PayPalGatewayFactory::create(
 *     accessTokenProvider: PayPalCachedTokenProvider(...),
 *     client: $psr18Client,
 *     requestFactory: $psr17Factory,
 *     clock: $clock,
 * );
 * ```
 *
 * @api
 */
final readonly class PayPalGatewayFactory
{
    public static function create(
        PayPalAccessTokenProviderInterface $accessTokenProvider,
        ClientInterface $client,
        RequestFactoryInterface&StreamFactoryInterface $requestFactory,
        ClockInterface $clock,
        ?PayPalGatewayConfig $config = null,
    ): PayPalGateway {
        $config ??= new PayPalGatewayConfig();
        $decoder = new PayPalResponseDecoder();

        return new PayPalGateway(
            accessTokenProvider: $accessTokenProvider,
            transport: new Psr18Transport(client: $client),
            requestBuilder: new JsonRequestBuilder(requestFactory: $requestFactory, streamFactory: $requestFactory),
            responseDecoder: $decoder,
            clock: $clock,
            config: $config,
        );
    }

    /**
     * The full production stack in one call: OAuth exchange behind a token
     * cache, sharing the transport with the gateway.
     */
    public static function withCachedOAuth(
        PayPalCredentials $credentials,
        ClientInterface $client,
        RequestFactoryInterface&StreamFactoryInterface $requestFactory,
        ClockInterface $clock,
        int $safetyMarginSeconds = 60,
        ?PayPalGatewayConfig $config = null,
    ): PayPalGateway {
        $config ??= new PayPalGatewayConfig();
        $transport = new Psr18Transport(client: $client);
        $decoder = new PayPalResponseDecoder();

        return new PayPalGateway(
            accessTokenProvider: new PayPalCachedTokenProvider(
                provider: new PayPalOAuthTokenProvider(
                    credentials: $credentials,
                    transport: $transport,
                    formRequestBuilder: new FormRequestBuilder(requestFactory: $requestFactory, streamFactory: $requestFactory),
                    responseDecoder: $decoder,
                    clock: $clock,
                    config: $config,
                ),
                clock: $clock,
                safetyMarginSeconds: $safetyMarginSeconds,
            ),
            transport: $transport,
            requestBuilder: new JsonRequestBuilder(requestFactory: $requestFactory, streamFactory: $requestFactory),
            responseDecoder: $decoder,
            clock: $clock,
            config: $config,
        );
    }
}
