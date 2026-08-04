<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Rasuvaeff\Payments\InvalidWebhook;
use Rasuvaeff\Payments\JsonRequestBuilder;
use Rasuvaeff\Payments\ValidWebhook;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\PaymentsContracts\PaymentProvider;
use Rasuvaeff\PaymentsContracts\PaymentState;
use Rasuvaeff\PaymentsPayPal\PayPalApiWebhookVerifier;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookEventRecognizer;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookEventTypeExtractor;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookPayloadMapper;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookValidator;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookVerifierInterface;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(PayPalApiWebhookVerifier::class)]
#[Covers(PayPalWebhookValidator::class)]
#[Covers(PayPalWebhookEventTypeExtractor::class)]
#[Covers(PayPalWebhookEventRecognizer::class)]
#[Covers(PayPalWebhookPayloadMapper::class)]
final class PayPalWebhookTest
{
    public function verifiesRecognizesAndMapsCaptureWebhook(): void
    {
        $input = $this->input();
        $validator = new PayPalWebhookValidator(verifier: new class implements PayPalWebhookVerifierInterface {
            #[\Override] public function verify(WebhookInput $input): bool
            {
                return true;
            }
        });
        $validation = $validator->validate(input: $input);
        Assert::instanceOf($validation, ValidWebhook::class);
        $extractor = new PayPalWebhookEventTypeExtractor();
        $type = (new PayPalWebhookEventRecognizer())->recognize(providerEventType: $extractor->extract(input: $input) ?? '');
        Assert::true($type !== null);
        $event = (new PayPalWebhookPayloadMapper())->map(input: $input, type: $type ?? throw new \LogicException());
        Assert::same($event->providerEventId, 'WH_EVENT_1');
        Assert::same($event->payment->kind, 'capture');
        Assert::same($event->state, PaymentState::Succeeded);
    }

    public function networkVerifierSendsTheOfficialVerificationShape(): void
    {
        $factory = new Psr17Factory();
        $transport = new QueueTransport(new Response(status: 200, body: '{"verification_status":"SUCCESS"}'));
        $verifier = new PayPalApiWebhookVerifier(webhookId: 'WH_ID_1', accessTokenProvider: new FixedTokenProvider(), transport: $transport, requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory), responseDecoder: new PayPalResponseDecoder());
        Assert::true($verifier->verify(input: $this->input()));
        Assert::string((string) $transport->requests[0]->getBody())->contains('"webhook_id":"WH_ID_1"');
        Assert::string((string) $transport->requests[0]->getBody())->contains('"webhook_event"');
    }

    public function invalidNetworkVerificationIsRejected(): void
    {
        $validator = new PayPalWebhookValidator(verifier: new class implements PayPalWebhookVerifierInterface {
            #[\Override] public function verify(WebhookInput $input): bool
            {
                return false;
            }
        });
        Assert::instanceOf($validator->validate(input: $this->input()), InvalidWebhook::class);
        Assert::null((new PayPalWebhookEventRecognizer())->recognize(providerEventType: 'CUSTOM.EVENT'));
    }

    private function input(): WebhookInput
    {
        return new WebhookInput(rawBody: Fixture::read(name: 'webhook-capture-completed'), provider: new PaymentProvider(value: 'paypal'), headers: [
            'PayPal-Auth-Algo' => 'SHA256withRSA',
            'PayPal-Cert-Url' => 'https://api.paypal.com/cert.pem',
            'PayPal-Transmission-Id' => 'transmission-1',
            'PayPal-Transmission-Sig' => 'signature-1',
            'PayPal-Transmission-Time' => '2026-08-04T10:01:00Z',
        ]);
    }
}
