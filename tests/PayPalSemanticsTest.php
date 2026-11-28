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
use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentMethodReference;
use Rasuvaeff\Payments\PaymentReference;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\Payments\RetrievePaymentRequest;
use Rasuvaeff\Payments\TransportInterface;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalMoney;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalPayload;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalResponseMapper;
use Rasuvaeff\PaymentsPayPal\PayPalGateway;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookEventRecognizer;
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
#[Covers(PayPalGateway::class)]
#[Covers(PayPalPayload::class)]
#[Covers(PayPalMoney::class)]
#[Covers(PayPalResponseMapper::class)]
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

    /**
     * An order is `COMPLETED` once it is captured, whatever became of the
     * capture: PayPal's `order_status` has no pending or declined value, they
     * live in `purchase_units[].payments.captures[].status`
     * (https://github.com/paypal/paypal-rest-api-specifications/blob/main/openapi/checkout_orders_v2.json,
     * schemas `order_status` and `capture_status`). Mapping the order status alone
     * reported an eCheck still in review, or a declined capture, as paid.
     */
    #[DataProvider('captureOutcomeProvider')]
    public function derivesACompletedOrderStateFromItsCapture(string $captureStatus, PaymentState $state, ?string $failure): void
    {
        $gateway = $this->gateway(transport: $this->transportReturning(
            new Response(status: 200, body: $this->completedOrder(captures: '[{"id":"CAPTURE_1","status":"' . $captureStatus . '","status_details":{"reason":"PENDING_REVIEW"},"amount":{"currency_code":"USD","value":"25.99"},"create_time":"2026-08-04T10:01:00Z"}]')),
        ));
        $attempt = $gateway->retrievePayment(request: new RetrievePaymentRequest(
            operationId: new OperationId(value: 'retrieve-completed'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'ORDER_1', kind: 'order'),
        ));

        Assert::same($attempt->state, $state);
        Assert::same($attempt->rawStatus, $captureStatus);
        Assert::same($attempt->failure?->code, $failure);
        Assert::same($attempt->payment->id, 'ORDER_1');
        Assert::same($attempt->payment->kind, 'order');
        Assert::same($attempt->amount->minorUnits, 2599);
    }

    /** @return iterable<string, array{string, PaymentState, ?string}> */
    public static function captureOutcomeProvider(): iterable
    {
        yield 'capture pending' => ['PENDING', PaymentState::Processing, null];
        yield 'capture declined' => ['DECLINED', PaymentState::Failed, 'declined'];
        yield 'capture failed' => ['FAILED', PaymentState::Failed, 'failed'];
        yield 'capture completed' => ['COMPLETED', PaymentState::Succeeded, null];
        yield 'capture partially refunded' => ['PARTIALLY_REFUNDED', PaymentState::Succeeded, null];
        yield 'capture refunded' => ['REFUNDED', PaymentState::Succeeded, null];
    }

    public function treatsACompletedOrderWithoutACaptureAsStillProcessing(): void
    {
        $gateway = $this->gateway(transport: $this->transportReturning(
            new Response(status: 200, body: $this->completedOrder(captures: null)),
        ));
        $attempt = $gateway->retrievePayment(request: new RetrievePaymentRequest(
            operationId: new OperationId(value: 'retrieve-completed'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'ORDER_1', kind: 'order'),
        ));

        Assert::same($attempt->state, PaymentState::Processing);
        Assert::same($attempt->rawStatus, 'COMPLETED');
        Assert::null($attempt->failure);
    }

    public function refusesACompletedOrderWithSeveralCaptures(): void
    {
        $capture = '{"id":"CAPTURE_1","status":"COMPLETED","amount":{"currency_code":"USD","value":"25.99"},"create_time":"2026-08-04T10:01:00Z"}';
        $gateway = $this->gateway(transport: $this->transportReturning(
            new Response(status: 200, body: $this->completedOrder(captures: '[' . $capture . ',' . $capture . ']')),
        ));

        Expect::exception(MalformedResponseException::class)
            ->withMessage('PayPal order carries 2 captures; only a single capture per order is supported');
        $gateway->retrievePayment(request: new RetrievePaymentRequest(
            operationId: new OperationId(value: 'retrieve-completed'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'ORDER_1', kind: 'order'),
        ));
    }

    /**
     * The default `Prefer: return=minimal` answer carries only id, status and
     * links (https://github.com/paypal/paypal-rest-api-specifications/blob/main/openapi/checkout_orders_v2.json,
     * parameter `Prefer`); the order mapper
     * needs the purchase unit and `create_time`, and capture needs the
     * captures. Without the header the order was created at PayPal and the
     * caller got a MalformedResponseException instead of the approve link.
     */
    public function asksForTheFullRepresentationOnCreateAndCapture(): void
    {
        $transport = $this->transportReturning(
            new Response(status: 201, body: $this->completedOrder(captures: null, status: 'PAYER_ACTION_REQUIRED')),
            new Response(status: 201, body: $this->completedOrder(captures: '[{"id":"CAPTURE_1","status":"COMPLETED","amount":{"currency_code":"USD","value":"25.99"},"create_time":"2026-08-04T10:01:00Z"}]')),
            new Response(status: 200, body: $this->completedOrder(captures: null)),
        );
        $gateway = $this->gateway(transport: $transport);
        $gateway->createPayment(request: $this->createRequest(captureMethod: CaptureMethod::Automatic));
        $gateway->capturePayment(request: new CapturePaymentRequest(
            operationId: new OperationId(value: 'capture-1'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'ORDER_1', kind: 'order'),
            idempotencyKey: 'capture-key',
        ));
        $gateway->retrievePayment(request: new RetrievePaymentRequest(
            operationId: new OperationId(value: 'retrieve-1'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'ORDER_1', kind: 'order'),
        ));

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 3);
        [$create, $capture, $retrieve] = $sent->all();
        Assert::same($create->getHeaderLine('Prefer'), 'return=representation');
        Assert::same($capture->getHeaderLine('Prefer'), 'return=representation');
        Assert::same($capture->getHeaderLine('PayPal-Request-Id'), 'capture-key');
        Assert::false($retrieve->hasHeader('Prefer'));
    }

    /**
     * Payments v2 event names (review P-B1): a declined capture is
     * DECLINED (DENIED is the v1 name), and refunds and reversals arrive as
     * REFUNDED / REVERSED.
     */
    public function recognizesThePaymentsV2CaptureEvents(): void
    {
        foreach (['PAYMENT.CAPTURE.DECLINED', 'PAYMENT.CAPTURE.DENIED', 'PAYMENT.CAPTURE.REFUNDED', 'PAYMENT.CAPTURE.REVERSED'] as $name) {
            Assert::same((new PayPalWebhookEventRecognizer())->recognize(providerEventType: $name)?->name, $name);
        }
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

    private function completedOrder(?string $captures, string $status = 'COMPLETED'): string
    {
        $payments = $captures === null ? '' : ',"payments":{"captures":' . $captures . '}';

        return '{"id":"ORDER_1","status":"' . $status . '","purchase_units":[{"amount":{"currency_code":"USD","value":"25.99"}' . $payments . '}],"create_time":"2026-08-04T10:00:00Z","update_time":"2026-08-04T10:01:00Z","links":[]}';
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
