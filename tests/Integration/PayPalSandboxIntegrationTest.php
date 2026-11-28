<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests\Integration;

use GuzzleHttp\Client;
use Nyholm\Psr7\Factory\Psr17Factory;
use Rasuvaeff\Payments\CapturePaymentRequest;
use Rasuvaeff\Payments\CreatePaymentRequest;
use Rasuvaeff\Payments\CreateRefundRequest;
use Rasuvaeff\Payments\FormRequestBuilder;
use Rasuvaeff\Payments\JsonRequestBuilder;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentMethodReference;
use Rasuvaeff\Payments\PaymentProvider;
use Rasuvaeff\Payments\PaymentReference;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\Payments\Psr18Transport;
use Rasuvaeff\Payments\RedirectToUrl;
use Rasuvaeff\Payments\RefundState;
use Rasuvaeff\Payments\RetrievePaymentRequest;
use Rasuvaeff\Payments\RetrieveRefundRequest;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\PaymentsPayPal\PayPalApiWebhookVerifier;
use Rasuvaeff\PaymentsPayPal\PayPalCachedTokenProvider;
use Rasuvaeff\PaymentsPayPal\PayPalCredentials;
use Rasuvaeff\PaymentsPayPal\PayPalGateway;
use Rasuvaeff\PaymentsPayPal\PayPalGatewayConfig;
use Rasuvaeff\PaymentsPayPal\PayPalOAuthTokenProvider;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookEventRecognizer;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookEventTypeExtractor;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookPayloadMapper;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Core\Exception\SkipTest;
use Testo\Test;

/**
 * Live PayPal sandbox checks of what the unit suite takes from the
 * specification alone. Every step skips cleanly without its inputs:
 *
 * 1. `PAYPAL_CLIENT_ID` / `PAYPAL_CLIENT_SECRET` (sandbox app): create and
 *    retrieve an order (`Prefer: return=representation` on create). The
 *    approve link is written to `build/paypal-sandbox-approve-url.txt`.
 * 2. Open that link as a sandbox buyer, approve, and set
 *    `PAYPAL_APPROVED_ORDER_ID`: capture (`Prefer` on capture), refund part
 *    and then the rest (refund representation), read the refund back, and
 *    check the refunded capture keeps its gross `capturedAmount`.
 * 3. `PAYPAL_WEBHOOK_ID` plus `PAYPAL_WEBHOOK_DELIVERY` (a JSON file
 *    `{"headers": {...}, "body": "<raw body>"}` recorded from a delivery, for
 *    example the webhooks simulator): verify the exact bytes and map the
 *    event — the way to record the real `PAYMENT.CAPTURE.REVERSED` resource.
 *
 * Only the sandbox base URI is ever used.
 */
#[Test]
#[CoversNothing]
final class PayPalSandboxIntegrationTest
{
    private const string SANDBOX = 'https://api-m.sandbox.paypal.com';

    public function createsAndRetrievesASandboxOrder(): void
    {
        $gateway = $this->gateway();
        $suffix = bin2hex(random_bytes(6));
        $created = $gateway->createPayment(new CreatePaymentRequest(
            operationId: new OperationId(value: 'it-order-' . $suffix),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: 'paypal', kind: 'paypal'),
            idempotencyKey: 'it-' . $suffix,
        ));

        Assert::same($created->state, PaymentState::Pending);
        Assert::same($created->payment->kind, 'order');
        Assert::same($created->payment->provider->value, 'paypal');
        Assert::instanceOf($created->nextAction, RedirectToUrl::class);

        $retrieved = $gateway->retrievePayment(new RetrievePaymentRequest(
            operationId: new OperationId(value: 'it-order-get-' . $suffix),
            payment: $created->payment,
        ));

        Assert::same($retrieved->payment->id, $created->payment->id);
        Assert::same($retrieved->payment->kind, 'order');

        if ($created->nextAction instanceof RedirectToUrl) {
            @mkdir(__DIR__ . '/../../build');
            file_put_contents(
                __DIR__ . '/../../build/paypal-sandbox-approve-url.txt',
                $created->payment->id . ' ' . $created->nextAction->url . "\n",
            );
        }
    }

    public function capturesAndRefundsAnApprovedSandboxOrder(): void
    {
        $orderId = \getenv('PAYPAL_APPROVED_ORDER_ID');

        if ($orderId === false || $orderId === '') {
            throw new SkipTest('PAYPAL_APPROVED_ORDER_ID is not set; approve the order from build/paypal-sandbox-approve-url.txt as a sandbox buyer first');
        }

        $gateway = $this->gateway();
        $suffix = bin2hex(random_bytes(6));
        $captured = $gateway->capturePayment(new CapturePaymentRequest(
            operationId: new OperationId(value: 'it-capture-' . $suffix),
            payment: new PaymentReference(provider: $gateway->provider(), id: $orderId, kind: 'order'),
            idempotencyKey: 'it-capture-' . $suffix,
        ));

        Assert::same($captured->state, PaymentState::Succeeded);
        Assert::same($captured->payment->kind, 'capture');
        Assert::true($captured->capturedAmount?->equals($captured->amount) ?? false);

        $part = new Money(minorUnits: 100, currency: $captured->amount->currency);
        $partial = $gateway->createRefund(new CreateRefundRequest(
            operationId: new OperationId(value: 'it-refund-part-' . $suffix),
            payment: $captured->payment,
            amount: $part,
            idempotencyKey: 'it-refund-part-' . $suffix,
        ));

        Assert::same($partial->payment->id, $captured->payment->id);
        Assert::true($partial->requestedAmount->equals($part));

        $read = $gateway->retrieveRefund(new RetrieveRefundRequest(
            operationId: new OperationId(value: 'it-refund-get-' . $suffix),
            refund: $partial->refund,
        ));
        Assert::same($read->refund->id, $partial->refund->id);

        $afterPartial = $gateway->retrievePayment(new RetrievePaymentRequest(
            operationId: new OperationId(value: 'it-capture-get-' . $suffix),
            payment: $captured->payment,
        ));
        Assert::same($afterPartial->rawStatus, 'PARTIALLY_REFUNDED');
        Assert::same($afterPartial->state, PaymentState::Succeeded);
        Assert::true($afterPartial->capturedAmount?->equals($captured->amount) ?? false);

        $rest = $gateway->createRefund(new CreateRefundRequest(
            operationId: new OperationId(value: 'it-refund-rest-' . $suffix),
            payment: $captured->payment,
            idempotencyKey: 'it-refund-rest-' . $suffix,
        ));
        Assert::true(in_array($rest->state, [RefundState::Succeeded, RefundState::Pending], strict: true));
    }

    public function verifiesARecordedSandboxWebhookDelivery(): void
    {
        $webhookId = \getenv('PAYPAL_WEBHOOK_ID');
        $delivery = \getenv('PAYPAL_WEBHOOK_DELIVERY');

        if ($webhookId === false || $webhookId === '' || $delivery === false || $delivery === '') {
            throw new SkipTest('PAYPAL_WEBHOOK_ID / PAYPAL_WEBHOOK_DELIVERY are not set; record a sandbox delivery first');
        }

        $recorded = json_decode((string) file_get_contents($delivery), associative: true, flags: JSON_THROW_ON_ERROR);
        \assert(is_array($recorded) && is_array($recorded['headers'] ?? null) && is_string($recorded['body'] ?? null));
        /** @var array<string, string> $headers */
        $headers = $recorded['headers'];
        $input = new WebhookInput(rawBody: $recorded['body'], provider: new PaymentProvider(value: 'paypal'), headers: $headers);
        $factory = new Psr17Factory();
        $transport = new Psr18Transport(client: new Client(['timeout' => 30, 'http_errors' => false]));
        $verifier = new PayPalApiWebhookVerifier(
            webhookId: $webhookId,
            accessTokenProvider: $this->tokens(),
            transport: $transport,
            requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory),
            responseDecoder: new PayPalResponseDecoder(),
            config: $this->config(),
        );

        Assert::true($verifier->verify(input: $input));

        $type = (new PayPalWebhookEventRecognizer())->recognize(providerEventType: (new PayPalWebhookEventTypeExtractor())->extract(input: $input) ?? '');
        if ($type instanceof \Rasuvaeff\Payments\ProviderEventType) {
            $event = (new PayPalWebhookPayloadMapper())->map(input: $input, type: $type);
            Assert::same($event->payment->provider->value, 'paypal');
        }
    }

    private function gateway(): PayPalGateway
    {
        $factory = new Psr17Factory();

        return new PayPalGateway(
            accessTokenProvider: $this->tokens(),
            transport: new Psr18Transport(client: new Client(['timeout' => 30, 'http_errors' => false])),
            requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory),
            responseDecoder: new PayPalResponseDecoder(),
            clock: new SystemClock(),
            config: $this->config(),
        );
    }

    private function tokens(): PayPalCachedTokenProvider
    {
        $clientId = \getenv('PAYPAL_CLIENT_ID');
        $clientSecret = \getenv('PAYPAL_CLIENT_SECRET');

        if ($clientId === false || $clientId === '' || $clientSecret === false || $clientSecret === '') {
            throw new SkipTest('PAYPAL_CLIENT_ID / PAYPAL_CLIENT_SECRET are not set; the sandbox suite never runs without sandbox credentials');
        }

        $factory = new Psr17Factory();
        $clock = new SystemClock();

        return new PayPalCachedTokenProvider(
            provider: new PayPalOAuthTokenProvider(
                credentials: new PayPalCredentials(clientId: $clientId, clientSecret: $clientSecret),
                transport: new Psr18Transport(client: new Client(['timeout' => 30, 'http_errors' => false])),
                formRequestBuilder: new FormRequestBuilder(requestFactory: $factory, streamFactory: $factory),
                responseDecoder: new PayPalResponseDecoder(),
                clock: $clock,
                config: $this->config(),
            ),
            clock: $clock,
        );
    }

    private function config(): PayPalGatewayConfig
    {
        // Only the sandbox: this suite moves (sandbox) money and must never reach live PayPal.
        return new PayPalGatewayConfig(apiBaseUri: self::SANDBOX, sandbox: true);
    }
}
