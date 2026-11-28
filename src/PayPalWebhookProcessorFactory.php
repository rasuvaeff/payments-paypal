<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Rasuvaeff\Payments\JsonRequestBuilder;
use Rasuvaeff\Payments\Psr18Transport;
use Rasuvaeff\Payments\WebhookEventAcceptanceInterface;
use Rasuvaeff\Payments\WebhookEventStoreInterface;
use Rasuvaeff\Payments\WebhookProcessor;

/**
 * Assembles the PayPal side of the webhook pipeline around the official
 * network verification endpoint: verifier, validator, event-type extractor,
 * recognizer and payload mapper bound to a {@see WebhookProcessor} with the
 * application's event store and acceptance mode. The store and the acceptance
 * strategy stay application-owned because they are the durable boundary.
 *
 * @api
 */
final readonly class PayPalWebhookProcessorFactory
{
    public static function create(
        string $webhookId,
        PayPalAccessTokenProviderInterface $accessTokenProvider,
        ClientInterface $client,
        RequestFactoryInterface&StreamFactoryInterface $requestFactory,
        ClockInterface $clock,
        WebhookEventStoreInterface $eventStore,
        WebhookEventAcceptanceInterface $eventAcceptance,
        ?PayPalGatewayConfig $config = null,
        ?int $maximumTransmissionAgeSeconds = null,
    ): WebhookProcessor {
        $config ??= new PayPalGatewayConfig();
        $decoder = new PayPalResponseDecoder();

        return new WebhookProcessor(
            validator: new PayPalWebhookValidator(
                verifier: new PayPalApiWebhookVerifier(
                    webhookId: $webhookId,
                    accessTokenProvider: $accessTokenProvider,
                    transport: new Psr18Transport(client: $client),
                    requestBuilder: new JsonRequestBuilder(requestFactory: $requestFactory, streamFactory: $requestFactory),
                    responseDecoder: $decoder,
                    config: $config,
                ),
                clock: $clock,
                maximumTransmissionAgeSeconds: $maximumTransmissionAgeSeconds,
            ),
            eventTypeExtractor: new PayPalWebhookEventTypeExtractor(),
            eventRecognizer: new PayPalWebhookEventRecognizer(),
            payloadMapper: new PayPalWebhookPayloadMapper(),
            eventStore: $eventStore,
            eventAcceptance: $eventAcceptance,
        );
    }
}
