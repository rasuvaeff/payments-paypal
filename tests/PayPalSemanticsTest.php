<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Rasuvaeff\Payments\JsonRequestBuilder;
use Rasuvaeff\PaymentsContracts\CaptureMethod;
use Rasuvaeff\PaymentsContracts\CapturePaymentRequest;
use Rasuvaeff\PaymentsContracts\CreatePaymentRequest;
use Rasuvaeff\PaymentsContracts\Money;
use Rasuvaeff\PaymentsContracts\OperationId;
use Rasuvaeff\PaymentsContracts\PaymentMethodReference;
use Rasuvaeff\PaymentsContracts\PaymentReference;
use Rasuvaeff\PaymentsContracts\PaymentState;
use Rasuvaeff\PaymentsContracts\RetrievePaymentRequest;
use Rasuvaeff\PaymentsPayPal\PayPalGateway;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookEventRecognizer;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(PayPalGateway::class)]
#[Covers(PayPalWebhookEventRecognizer::class)]
final class PayPalSemanticsTest
{
    public function rejectsUnsupportedManualAuthorizationBeforeNetworkIo(): void
    {
        $transport = new QueueTransport();
        $gateway = $this->gateway(transport: $transport);

        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('PayPal manual authorization is not supported');
        $gateway->createPayment(request: $this->createRequest(captureMethod: CaptureMethod::Manual));
    }

    public function rejectsPartialOrderCaptureBeforeNetworkIo(): void
    {
        $transport = new QueueTransport();
        $gateway = $this->gateway(transport: $transport);

        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('PayPal order capture does not support a partial amount');
        $gateway->capturePayment(request: new CapturePaymentRequest(
            operationId: new OperationId(value: 'capture-partial'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'ORDER_1', kind: 'order'),
            amount: new Money(minorUnits: 100, currency: 'USD'),
        ));
    }

    public function sendsAnEmptyBodyForFullOrderCapture(): void
    {
        $transport = new QueueTransport(new Response(status: 200, body: Fixture::read(name: 'order-captured')));
        $gateway = $this->gateway(transport: $transport);
        $gateway->capturePayment(request: new CapturePaymentRequest(
            operationId: new OperationId(value: 'capture-full'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'ORDER_1', kind: 'order'),
        ));

        Assert::same((string) $transport->requests[0]->getBody(), '{}');
    }

    public function mapsApprovedOrderToRequiresCapture(): void
    {
        $response = new Response(status: 200, body: '{"id":"ORDER_1","status":"APPROVED","purchase_units":[{"amount":{"currency_code":"USD","value":"25.99"}}],"create_time":"2026-08-04T10:00:00Z","update_time":"2026-08-04T10:01:00Z"}');
        $gateway = $this->gateway(transport: new QueueTransport($response));
        $attempt = $gateway->retrievePayment(request: new RetrievePaymentRequest(
            operationId: new OperationId(value: 'retrieve-approved'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'ORDER_1', kind: 'order'),
        ));

        Assert::same($attempt->state, PaymentState::RequiresCapture);
    }

    public function doesNotRecognizeRefundedCaptureWithoutARefundIdentity(): void
    {
        Assert::null((new PayPalWebhookEventRecognizer())->recognize(
            providerEventType: 'PAYMENT.CAPTURE.REFUNDED',
        ));
    }

    private function gateway(QueueTransport $transport): PayPalGateway
    {
        $factory = new Psr17Factory();

        return new PayPalGateway(
            accessTokenProvider: new FixedTokenProvider(),
            transport: $transport,
            requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory),
            responseDecoder: new PayPalResponseDecoder(),
            clock: new FixedClock(),
        );
    }

    private function createRequest(CaptureMethod $captureMethod): CreatePaymentRequest
    {
        return new CreatePaymentRequest(
            operationId: new OperationId(value: 'create-manual'),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: 'paypal', kind: 'paypal'),
            captureMethod: $captureMethod,
        );
    }
}
