<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Rasuvaeff\Payments\ObservedPaymentEvent;
use Rasuvaeff\Payments\PaymentProvider;
use Rasuvaeff\Payments\ProcessedWebhook;
use Rasuvaeff\Payments\WebhookAcknowledgementPolicy;
use Rasuvaeff\Payments\WebhookClaimState;
use Rasuvaeff\Payments\WebhookClaimToken;
use Rasuvaeff\Payments\WebhookEventAcceptanceInterface;
use Rasuvaeff\Payments\WebhookEventQueueInterface;
use Rasuvaeff\Payments\WebhookEventStoreInterface;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\Payments\WebhookValidationFailed;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalMoney;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalPayload;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalResponseMapper;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookProcessorFactory;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

use function Rasuvaeff\Understudy\verify;
use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(PayPalWebhookProcessorFactory::class)]
#[Covers(PayPalPayload::class)]
#[Covers(PayPalMoney::class)]
#[Covers(PayPalResponseMapper::class)]
final class PayPalWebhookProcessorFactoryTest
{
    public function assemblesAWorkingWebhookPipeline(): void
    {
        $factory = new Psr17Factory();
        $client = Understudy::for(ClientInterface::class);
        when(fn() => $client->sendRequest(Arg::any()))->returns(new Response(status: 200, body: '{"verification_status":"SUCCESS"}'));
        $eventStore = new InMemoryEventStore();
        $queue = new RecordingQueue();
        $processor = PayPalWebhookProcessorFactory::create(
            webhookId: '8PT597110X687430LKGECATA',
            accessTokenProvider: new FixedTokenProvider(),
            client: $client,
            requestFactory: $factory,
            clock: new FixedClock(),
            eventStore: $eventStore,
            eventAcceptance: new QueuedAcceptance(queue: $queue),
        );

        $result = $processor->process(input: $this->input());
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $client->sendRequest($sent->capture()), times: 1);
        $request = $sent->last();

        Assert::instanceOf($result, ProcessedWebhook::class);
        Assert::same($result->event->providerEventId, 'WH_EVENT_1');
        Assert::same($queue->accepted?->providerEventId, 'WH_EVENT_1');
        Assert::same((string) $request->getUri(), 'https://api-m.paypal.com/v1/notifications/verify-webhook-signature');
        Assert::same($request->getHeaderLine('Authorization'), 'Bearer test-access-token');
    }

    /**
     * The opt-in transmission window reaches the validator: two minutes after
     * the transmission a 60-second window refuses the delivery without a
     * verification call, a 300-second one lets it through.
     */
    public function passesTheOptInTransmissionWindowToTheValidator(): void
    {
        foreach ([60 => false, 300 => true] as $window => $accepted) {
            $client = Understudy::for(ClientInterface::class);
            when(fn() => $client->sendRequest(Arg::any()))->returns(new Response(status: 200, body: '{"verification_status":"SUCCESS"}'));
            $factory = new Psr17Factory();
            $processor = PayPalWebhookProcessorFactory::create(
                webhookId: '8PT597110X687430LKGECATA',
                accessTokenProvider: new FixedTokenProvider(),
                client: $client,
                requestFactory: $factory,
                clock: new FixedClock(),
                eventStore: new InMemoryEventStore(),
                eventAcceptance: new QueuedAcceptance(queue: new RecordingQueue()),
                maximumTransmissionAgeSeconds: $window,
            );

            $result = $processor->process(input: $this->input());

            Assert::same($result instanceof ProcessedWebhook, $accepted);
            Assert::same($result instanceof WebhookValidationFailed, !$accepted);
            verify(fn() => $client->sendRequest(Arg::any()), times: $accepted ? 1 : 0);
        }
    }

    public function honorsThePassedConfiguration(): void
    {
        $factory = new Psr17Factory();
        $client = Understudy::for(ClientInterface::class);
        when(fn() => $client->sendRequest(Arg::any()))->returns(new Response(status: 200, body: '{"verification_status":"SUCCESS"}'));
        $processor = PayPalWebhookProcessorFactory::create(
            webhookId: '8PT597110X687430LKGECATA',
            accessTokenProvider: new FixedTokenProvider(),
            client: $client,
            requestFactory: $factory,
            clock: new FixedClock(),
            eventStore: new InMemoryEventStore(),
            eventAcceptance: new QueuedAcceptance(queue: new RecordingQueue()),
            config: new \Rasuvaeff\PaymentsPayPal\PayPalGatewayConfig(apiBaseUri: 'https://api-m.sandbox.paypal.com'),
        );

        $processor->process(input: $this->input());

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $client->sendRequest($sent->capture()), times: 1);

        Assert::same((string) $sent->last()->getUri(), 'https://api-m.sandbox.paypal.com/v1/notifications/verify-webhook-signature');
    }

    private function input(): WebhookInput
    {
        return new WebhookInput(
            rawBody: Fixture::read(name: 'webhook-capture-completed'),
            provider: new PaymentProvider(value: 'paypal'),
            headers: [
                'PayPal-Auth-Algo' => 'SHA256withRSA',
                'PayPal-Cert-Url' => 'https://api.paypal.com/cert.pem',
                'PayPal-Transmission-Id' => 'transmission-1',
                'PayPal-Transmission-Sig' => 'signature-1',
                'PayPal-Transmission-Time' => '2026-08-04T10:01:00Z',
            ],
        );
    }
}

final class InMemoryEventStore implements WebhookEventStoreInterface
{
    /** @var array<string, WebhookClaimToken> */
    private array $claims = [];

    /** @var array<string, true> */
    private array $completed = [];

    #[\Override]
    public function claim(PaymentProvider $provider, string $providerEventId): WebhookClaimToken|WebhookClaimState
    {
        $key = $provider->value . ':' . $providerEventId;

        if (isset($this->completed[$key])) {
            return WebhookClaimState::Completed;
        }

        if (isset($this->claims[$key])) {
            return WebhookClaimState::InFlight;
        }

        return $this->claims[$key] = WebhookClaimToken::generate();
    }

    #[\Override]
    public function complete(PaymentProvider $provider, string $providerEventId, WebhookClaimToken $token): void
    {
        $key = $provider->value . ':' . $providerEventId;

        if ($this->owns(key: $key, token: $token)) {
            unset($this->claims[$key]);
            $this->completed[$key] = true;
        }
    }

    #[\Override]
    public function release(PaymentProvider $provider, string $providerEventId, WebhookClaimToken $token): void
    {
        $key = $provider->value . ':' . $providerEventId;

        if ($this->owns(key: $key, token: $token)) {
            unset($this->claims[$key]);
        }
    }

    private function owns(string $key, WebhookClaimToken $token): bool
    {
        return isset($this->claims[$key]) && $this->claims[$key]->equals($token);
    }
}

final readonly class QueuedAcceptance implements WebhookEventAcceptanceInterface
{
    public function __construct(private WebhookEventQueueInterface $queue) {}

    #[\Override]
    public function policy(): WebhookAcknowledgementPolicy
    {
        return WebhookAcknowledgementPolicy::AfterValidation;
    }

    #[\Override]
    public function accept(ObservedPaymentEvent $event): void
    {
        $this->queue->enqueue(event: $event);
    }
}

final class RecordingQueue implements WebhookEventQueueInterface
{
    public ?ObservedPaymentEvent $accepted = null;

    #[\Override]
    public function enqueue(ObservedPaymentEvent $event): void
    {
        $this->accepted = $event;
    }
}
