<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Rasuvaeff\Payments\CaptureMethod;
use Rasuvaeff\Payments\CapturePaymentRequest;
use Rasuvaeff\Payments\CreatePaymentRequest;
use Rasuvaeff\Payments\JsonRequestBuilder;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentMethodReference;
use Rasuvaeff\Payments\PaymentReference;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\Payments\RetrievePaymentRequest;
use Rasuvaeff\Payments\TransportInterface;
use Rasuvaeff\PaymentsPayPal\PayPalGateway;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookEventRecognizer;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

use function Rasuvaeff\Understudy\verify;
use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(PayPalGateway::class)]
#[Covers(PayPalWebhookEventRecognizer::class)]
final class PayPalSemanticsTest
{
    public function rejectsUnsupportedManualAuthorizationBeforeNetworkIo(): void
    {
        $transport = Understudy::for(TransportInterface::class);
        Understudy::strict($transport);
        $gateway = $this->gateway(transport: $transport);

        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('PayPal manual authorization is not supported');
        $gateway->createPayment(request: $this->createRequest(captureMethod: CaptureMethod::Manual));
    }

    public function rejectsPartialOrderCaptureBeforeNetworkIo(): void
    {
        $transport = Understudy::for(TransportInterface::class);
        Understudy::strict($transport);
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
        $transport = $this->transportReturning(new Response(status: 200, body: Fixture::read(name: 'order-captured')));
        $gateway = $this->gateway(transport: $transport);
        $gateway->capturePayment(request: new CapturePaymentRequest(
            operationId: new OperationId(value: 'capture-full'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'ORDER_1', kind: 'order'),
        ));

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);

        Assert::same((string) $sent->last()->getBody(), '{}');
    }

    public function mapsApprovedOrderToRequiresCapture(): void
    {
        $response = new Response(status: 200, body: '{"id":"ORDER_1","status":"APPROVED","purchase_units":[{"amount":{"currency_code":"USD","value":"25.99"}}],"create_time":"2026-08-04T10:00:00Z","update_time":"2026-08-04T10:01:00Z"}');
        $gateway = $this->gateway(transport: $this->transportReturning($response));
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

    private function gateway(TransportInterface $transport): PayPalGateway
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

    private function transportReturning(Response ...$responses): TransportInterface
    {
        $transport = Understudy::for(TransportInterface::class);
        when(fn() => $transport->send(Arg::any()))->returns(...$responses);

        return $transport;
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
