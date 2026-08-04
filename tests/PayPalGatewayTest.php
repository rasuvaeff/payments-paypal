<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Rasuvaeff\Payments\JsonRequestBuilder;
use Rasuvaeff\PaymentsContracts\CapturePaymentRequest;
use Rasuvaeff\PaymentsContracts\CreatePaymentRequest;
use Rasuvaeff\PaymentsContracts\CreateRefundRequest;
use Rasuvaeff\PaymentsContracts\Money;
use Rasuvaeff\PaymentsContracts\OperationId;
use Rasuvaeff\PaymentsContracts\PaymentMethodReference;
use Rasuvaeff\PaymentsContracts\PaymentReference;
use Rasuvaeff\PaymentsContracts\PaymentState;
use Rasuvaeff\PaymentsContracts\RetrievePaymentRequest;
use Rasuvaeff\PaymentsContracts\RetrieveRefundRequest;
use Rasuvaeff\PaymentsContractTests\CaptureGatewayAssertions;
use Rasuvaeff\PaymentsContractTests\PaymentGatewayAssertions;
use Rasuvaeff\PaymentsContractTests\RefundGatewayAssertions;
use Rasuvaeff\PaymentsPayPal\PayPalGateway;
use Rasuvaeff\PaymentsPayPal\PayPalGatewayConfig;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(PayPalGateway::class)]
final class PayPalGatewayTest
{
    public function createsAndRetrievesOrdersThroughTheContract(): void
    {
        $transport = new QueueTransport($this->response('order-created'), $this->response('order-created'));
        $gateway = $this->gateway(transport: $transport);
        $request = $this->createRequest();
        $created = PaymentGatewayAssertions::assertCreatePayment(gateway: $gateway, request: $request);
        $retrieved = PaymentGatewayAssertions::assertRetrievePayment(gateway: $gateway, request: new RetrievePaymentRequest(operationId: new OperationId(value: 'retrieve-1'), payment: $created->payment));

        Assert::same($created->state, PaymentState::Pending);
        Assert::same($created->payment->kind, 'order');
        Assert::same($retrieved->payment->id, $created->payment->id);
        Assert::same($retrieved->payment->kind, $created->payment->kind);
        Assert::same($transport->requests[0]->getHeaderLine('PayPal-Request-Id'), 'create-1-key');
        Assert::string((string) $transport->requests[0]->getBody())->contains('"value":"25.99"');
    }

    public function capturesAnOrderAndRefundsItsCapture(): void
    {
        $transport = new QueueTransport($this->response('order-captured'), $this->response('refund-completed'), $this->response('refund-completed'));
        $gateway = $this->gateway(transport: $transport);
        $order = new PaymentReference(provider: $gateway->provider(), id: 'ORDER_COMPLETED_1', kind: 'order');
        $capture = CaptureGatewayAssertions::assertCapturePayment(gateway: $gateway, request: new CapturePaymentRequest(operationId: new OperationId(value: 'capture-1'), payment: $order, idempotencyKey: 'capture-key'));
        $refund = RefundGatewayAssertions::assertCreateRefund(gateway: $gateway, request: new CreateRefundRequest(operationId: new OperationId(value: 'refund-1'), payment: $capture->payment, amount: new Money(minorUnits: 1000, currency: 'USD'), idempotencyKey: 'refund-key'));
        $retrieved = RefundGatewayAssertions::assertRetrieveRefund(gateway: $gateway, request: new RetrieveRefundRequest(operationId: new OperationId(value: 'refund-get'), refund: $refund->refund));

        Assert::same($capture->payment->kind, 'capture');
        Assert::same($refund->payment, $capture->payment);
        Assert::same($retrieved->refund->id, 'REFUND_1');
        Assert::same($retrieved->refund->kind, 'refund');
        Assert::string((string) $transport->requests[1]->getBody())->contains('"value":"10.00"');
    }

    public function advertisesSandboxAndRejectsForeignReferences(): void
    {
        $gateway = $this->gateway(transport: new QueueTransport(), config: new PayPalGatewayConfig(apiBaseUri: 'https://api-m.sandbox.paypal.com', sandbox: true));
        Assert::same($gateway->provider()->value, 'paypal');
        Assert::true($gateway->capabilities()->all() !== []);

        Expect::exception(\InvalidArgumentException::class);
        $gateway->retrievePayment(new RetrievePaymentRequest(operationId: new OperationId(value: 'x'), payment: new PaymentReference(provider: new \Rasuvaeff\PaymentsContracts\PaymentProvider(value: 'stripe'), id: 'ORDER_1', kind: 'order')));
    }

    private function gateway(QueueTransport $transport, ?PayPalGatewayConfig $config = null): PayPalGateway
    {
        $factory = new Psr17Factory();

        return new PayPalGateway(accessTokenProvider: new FixedTokenProvider(), transport: $transport, requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory), responseDecoder: new PayPalResponseDecoder(), clock: new FixedClock(), config: $config ?? new PayPalGatewayConfig());
    }

    private function response(string $fixture): Response
    {
        return new Response(status: 200, headers: ['PayPal-Debug-Id' => 'debug-1'], body: Fixture::read(name: $fixture));
    }

    private function createRequest(): CreatePaymentRequest
    {
        return new CreatePaymentRequest(operationId: new OperationId(value: 'create-1'), amount: new Money(minorUnits: 2599, currency: 'USD'), paymentMethod: new PaymentMethodReference(id: 'paypal', kind: 'paypal'), idempotencyKey: 'create-1-key');
    }
}
