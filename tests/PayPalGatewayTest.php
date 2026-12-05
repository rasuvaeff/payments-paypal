<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Rasuvaeff\Payments\CaptureMethod;
use Rasuvaeff\Payments\CapturePaymentRequest;
use Rasuvaeff\Payments\CreatePaymentRequest;
use Rasuvaeff\Payments\CreateRefundRequest;
use Rasuvaeff\Payments\JsonRequestBuilder;
use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentMethodReference;
use Rasuvaeff\Payments\PaymentProvider;
use Rasuvaeff\Payments\PaymentReference;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\Payments\RefundReason;
use Rasuvaeff\Payments\RefundReference;
use Rasuvaeff\Payments\RetrievePaymentRequest;
use Rasuvaeff\Payments\RetrieveRefundRequest;
use Rasuvaeff\Payments\SandboxCapability;
use Rasuvaeff\Payments\TransportInterface;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalMoney;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalPayload;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalResponseMapper;
use Rasuvaeff\PaymentsPayPal\PayPalGateway;
use Rasuvaeff\PaymentsPayPal\PayPalGatewayConfig;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
use Rasuvaeff\PaymentsPayPal\Tests\Support\PayPalGenerators;
use Rasuvaeff\PaymentsTesting\CaptureGatewayAssertions;
use Rasuvaeff\PaymentsTesting\PaymentGatewayAssertions;
use Rasuvaeff\PaymentsTesting\RefundGatewayAssertions;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Property;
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
final class PayPalGatewayTest
{
    public function createsAndRetrievesOrdersThroughTheContract(): void
    {
        $transport = $this->transportReturning($this->response('order-created'), $this->response('order-created'));
        $gateway = $this->gateway(transport: $transport);
        $request = $this->createRequest();
        $created = PaymentGatewayAssertions::assertCreatePayment(gateway: $gateway, request: $request);
        $retrieved = PaymentGatewayAssertions::assertRetrievePayment(gateway: $gateway, request: new RetrievePaymentRequest(operationId: new OperationId(value: 'retrieve-1'), payment: $created->payment));

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 2);

        Assert::same($created->state, PaymentState::Pending);
        Assert::same($created->payment->kind, 'order');
        Assert::same($retrieved->payment->id, $created->payment->id);
        Assert::same($retrieved->payment->kind, $created->payment->kind);
        Assert::same($sent->all()[0]->getHeaderLine('PayPal-Request-Id'), 'create-1-key');
        Assert::string((string) $sent->all()[0]->getBody())->contains('"value":"25.99"');
    }

    public function buildsExactHttpRequestsForEveryOperation(): void
    {
        $transport = $this->transportReturning(
            $this->response('order-created'),
            $this->response('order-created'),
            $this->response('order-captured'),
            $this->response('refund-completed'),
            $this->response('refund-completed'),
        );
        $gateway = $this->gateway(transport: $transport);

        $gateway->createPayment($this->createRequest());
        $gateway->retrievePayment(new RetrievePaymentRequest(
            operationId: new OperationId(value: 'retrieve-1'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'ORDER_CREATED_1', kind: 'order'),
        ));
        $gateway->capturePayment(new CapturePaymentRequest(
            operationId: new OperationId(value: 'capture-1'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'ORDER_COMPLETED_1', kind: 'order'),
            idempotencyKey: 'capture-key',
        ));
        $gateway->createRefund(new CreateRefundRequest(
            operationId: new OperationId(value: 'refund-1'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'CAPTURE_1', kind: 'capture'),
            amount: new Money(minorUnits: 1000, currency: 'USD'),
            reason: new RefundReason(value: 'damaged item'),
            idempotencyKey: 'refund-key',
        ));
        $gateway->retrieveRefund(new RetrieveRefundRequest(
            operationId: new OperationId(value: 'refund-get'),
            refund: new RefundReference(provider: $gateway->provider(), id: 'REFUND_1', kind: 'refund'),
        ));

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 5);
        $requests = $sent->all();

        $this->assertSentRequest($requests[0], method: 'POST', uri: 'https://api-m.paypal.com/v2/checkout/orders', idempotencyKey: 'create-1-key', body: [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'amount' => ['currency_code' => 'USD', 'value' => '25.99'],
                'custom_id' => 'create-1',
            ]],
        ]);
        $this->assertSentRequest($requests[1], method: 'GET', uri: 'https://api-m.paypal.com/v2/checkout/orders/ORDER_CREATED_1');
        $this->assertSentRequest($requests[2], method: 'POST', uri: 'https://api-m.paypal.com/v2/checkout/orders/ORDER_COMPLETED_1/capture', idempotencyKey: 'capture-key', body: []);
        $this->assertSentRequest($requests[3], method: 'POST', uri: 'https://api-m.paypal.com/v2/payments/captures/CAPTURE_1/refund', idempotencyKey: 'refund-key', body: [
            'amount' => ['currency_code' => 'USD', 'value' => '10.00'],
            'note_to_payer' => 'damaged item',
        ]);
        $this->assertSentRequest($requests[4], method: 'GET', uri: 'https://api-m.paypal.com/v2/payments/refunds/REFUND_1');
    }

    /**
     * Without these the buyer has nowhere to go after the approval page (#10).
     *
     * @param array<string, string> $expected
     */
    #[DataProvider('experienceContextProvider')]
    public function sendsReturnAndCancelUrlsInTheExperienceContext(?string $returnUrl, ?string $cancelUrl, array $expected): void
    {
        $transport = $this->transportReturning($this->response('order-created'));
        $gateway = $this->gateway(transport: $transport);
        $gateway->createPayment(new CreatePaymentRequest(
            operationId: new OperationId(value: 'create-1'),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
            returnUrl: $returnUrl,
            cancelUrl: $cancelUrl,
        ));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);

        Assert::same($this->decodedBody($sent->last()), [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'amount' => ['currency_code' => 'USD', 'value' => '25.99'],
                'custom_id' => 'create-1',
            ]],
            'payment_source' => ['paypal' => ['experience_context' => $expected]],
        ]);
    }

    /** @return iterable<string, array{string|null, string|null, array<string, string>}> */
    public static function experienceContextProvider(): iterable
    {
        yield 'both' => [
            'https://shop.test/orders/42/return',
            'https://shop.test/orders/42/cancel',
            ['return_url' => 'https://shop.test/orders/42/return', 'cancel_url' => 'https://shop.test/orders/42/cancel'],
        ];
        yield 'return only' => ['https://shop.test/orders/42/return', null, ['return_url' => 'https://shop.test/orders/42/return']];
        yield 'cancel only' => [null, 'https://shop.test/orders/42/cancel', ['cancel_url' => 'https://shop.test/orders/42/cancel']];
    }

    public function sendsNoPaymentSourceWithoutReturnOrCancelUrl(): void
    {
        $transport = $this->transportReturning($this->response('order-created'));
        $gateway = $this->gateway(transport: $transport);
        $gateway->createPayment(new CreatePaymentRequest(
            operationId: new OperationId(value: 'create-1'),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
        ));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);

        Assert::false(array_key_exists('payment_source', $this->decodedBody($sent->last())));
    }

    public function omitsOptionalOrderFieldsAndRespectsCustomIdBoundary(): void
    {
        $transport = $this->transportReturning($this->response('order-created'), $this->response('order-created'), $this->response('order-created'));
        $gateway = $this->gateway(transport: $transport);

        $gateway->createPayment(new CreatePaymentRequest(
            operationId: new OperationId(value: str_repeat('a', 127)),
            amount: new Money(minorUnits: 1000, currency: 'EUR'),
            paymentMethod: new PaymentMethodReference(id: 'paypal'),
        ));
        $gateway->createPayment(new CreatePaymentRequest(
            operationId: new OperationId(value: str_repeat('b', 128)),
            amount: new Money(minorUnits: 1000, currency: 'EUR'),
            paymentMethod: new PaymentMethodReference(id: 'paypal'),
            description: 'Test order',
        ));
        $gateway->createPayment(new CreatePaymentRequest(
            operationId: new OperationId(value: str_repeat('c', 128)),
            amount: new Money(minorUnits: 1000, currency: 'EUR'),
            paymentMethod: new PaymentMethodReference(id: 'paypal'),
        ));

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 3);
        $requests = $sent->all();

        $first = $this->decodedBody($requests[0]);
        Assert::same($first['purchase_units'][0]['custom_id'], str_repeat('a', 127));
        Assert::false(array_key_exists('description', $first['purchase_units'][0]));
        $second = $this->decodedBody($requests[1]);
        Assert::same($second['purchase_units'][0]['description'], 'Test order');
        Assert::false(array_key_exists('custom_id', $second['purchase_units'][0]));
        Assert::false(array_key_exists('custom_id', $this->decodedBody($requests[2])['purchase_units'][0]));
    }

    public function sendsFullRefundWithoutAmountAndNote(): void
    {
        $transport = $this->transportReturning($this->response('refund-completed'));
        $gateway = $this->gateway(transport: $transport);

        $attempt = $gateway->createRefund(new CreateRefundRequest(
            operationId: new OperationId(value: 'refund-2'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'CAPTURE_1', kind: 'capture'),
        ));

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);

        Assert::same($attempt->refund->id, 'REFUND_1');
        $this->assertSentRequest($sent->last(), method: 'POST', uri: 'https://api-m.paypal.com/v2/payments/captures/CAPTURE_1/refund', body: []);
    }

    #[DataProvider('invalidPaymentReferenceProvider')]
    public function rejectsInvalidPaymentReferences(string $provider, string $id, ?string $kind): void
    {
        $gateway = $this->gateway(transport: Understudy::for(TransportInterface::class));

        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('PayPal payment reference must use provider paypal and order kind');
        $gateway->retrievePayment(new RetrievePaymentRequest(
            operationId: new OperationId(value: 'retrieve-1'),
            payment: new PaymentReference(provider: new PaymentProvider(value: $provider), id: $id, kind: $kind),
        ));
    }

    public static function invalidPaymentReferenceProvider(): iterable
    {
        yield 'foreign provider' => ['stripe', 'ORDER_1', 'order'];
        yield 'id with invalid leading character' => ['paypal', '!ORDER_1', 'order'];
        yield 'id with leading newline' => ['paypal', "\nORDER_1", 'order'];
        yield 'id with space' => ['paypal', 'ORDER 1', 'order'];
    }

    public function acceptsOrderReferenceWithoutKind(): void
    {
        $transport = $this->transport('order-created');
        $gateway = $this->gateway(transport: $transport);

        $attempt = $gateway->retrievePayment(new RetrievePaymentRequest(
            operationId: new OperationId(value: 'retrieve-1'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'ORDER_CREATED_1'),
        ));

        Assert::same($attempt->payment->id, 'ORDER_CREATED_1');
    }

    #[DataProvider('invalidRefundReferenceProvider')]
    public function rejectsInvalidRefundReferences(string $provider, string $id, ?string $kind): void
    {
        $gateway = $this->gateway(transport: Understudy::for(TransportInterface::class));

        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('PayPal refund reference must use provider paypal and refund kind');
        $gateway->retrieveRefund(new RetrieveRefundRequest(
            operationId: new OperationId(value: 'refund-get'),
            refund: new RefundReference(provider: new PaymentProvider(value: $provider), id: $id, kind: $kind),
        ));
    }

    public static function invalidRefundReferenceProvider(): iterable
    {
        yield 'foreign provider' => ['stripe', 'REFUND_1', 'refund'];
        yield 'payment kind for refund lookup' => ['paypal', 'REFUND_1', 'order'];
        yield 'id with invalid leading character' => ['paypal', '!REFUND_1', 'refund'];
        yield 'id with space' => ['paypal', 'REFUND 1', 'refund'];
    }

    #[DataProvider('invalidPaymentMethodProvider')]
    public function rejectsPaymentMethodsOtherThanPayPal(string $id, ?string $kind): void
    {
        $transport = Understudy::for(TransportInterface::class);
        Understudy::strict($transport);
        $gateway = $this->gateway(transport: $transport);

        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('PayPal payment method must use the paypal id and kind');
        $gateway->createPayment(new CreatePaymentRequest(
            operationId: new OperationId(value: 'create-1'),
            amount: new Money(minorUnits: 1000, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: $id, kind: $kind),
        ));
    }

    public static function invalidPaymentMethodProvider(): iterable
    {
        yield 'card id' => ['card', null];
        yield 'card kind' => ['paypal', 'card'];
        yield 'wrong id with kind' => ['card', 'paypal'];
    }

    public function acceptsPaymentMethodWithoutKindAndRejectsManualCapture(): void
    {
        $transport = $this->transport('order-created');
        $gateway = $this->gateway(transport: $transport);

        $attempt = $gateway->createPayment(new CreatePaymentRequest(
            operationId: new OperationId(value: 'create-1'),
            amount: new Money(minorUnits: 1000, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: 'paypal'),
        ));

        Assert::same($attempt->state, PaymentState::Pending);

        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('PayPal manual authorization is not supported');
        $gateway->createPayment(new CreatePaymentRequest(
            operationId: new OperationId(value: 'create-2'),
            amount: new Money(minorUnits: 1000, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: 'paypal'),
            captureMethod: CaptureMethod::Manual,
        ));
    }

    public function sandboxCapabilityFollowsConfiguration(): void
    {
        $sandboxTransport = Understudy::for(TransportInterface::class);
        $sandbox = $this->gateway(
            transport: $sandboxTransport,
            config: new PayPalGatewayConfig(apiBaseUri: 'https://api-m.sandbox.paypal.com', sandbox: true),
        )->capabilities();
        $liveTransport = Understudy::for(TransportInterface::class);
        $live = $this->gateway(transport: $liveTransport)->capabilities();

        Assert::true($sandbox->has(SandboxCapability::class));
        Assert::false($live->has(SandboxCapability::class));

        $webhook = $live->get(\Rasuvaeff\Payments\WebhookCapability::class);
        Assert::true($webhook instanceof \Rasuvaeff\Payments\WebhookCapability);
        Assert::true($webhook->signatureRequired);
        Assert::true($live->has(\Rasuvaeff\Payments\PartialRefundCapability::class));
        Understudy::unused($sandboxTransport);
        Understudy::unused($liveTransport);
    }

    public function validatesReferencesBeforeCapture(): void
    {
        $gateway = $this->gateway(transport: Understudy::for(TransportInterface::class));

        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('PayPal payment reference must use provider paypal and order kind');
        $gateway->capturePayment(new CapturePaymentRequest(
            operationId: new OperationId(value: 'capture-1'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'CAPTURE_1', kind: 'capture'),
        ));
    }

    public function validatesReferencesBeforeRefund(): void
    {
        $gateway = $this->gateway(transport: Understudy::for(TransportInterface::class));

        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('PayPal payment reference must use provider paypal and capture kind');
        $gateway->createRefund(new CreateRefundRequest(
            operationId: new OperationId(value: 'refund-1'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'ORDER_1', kind: 'order'),
        ));
    }

    public function capturesAnOrderAndRefundsItsCapture(): void
    {
        $transport = $this->transportReturning($this->response('order-captured'), $this->response('refund-completed'), $this->response('refund-completed'));
        $gateway = $this->gateway(transport: $transport);
        $order = new PaymentReference(provider: $gateway->provider(), id: 'ORDER_COMPLETED_1', kind: 'order');
        $capture = CaptureGatewayAssertions::assertCapturePayment(gateway: $gateway, request: new CapturePaymentRequest(operationId: new OperationId(value: 'capture-1'), payment: $order, idempotencyKey: 'capture-key'));
        $refund = RefundGatewayAssertions::assertCreateRefund(gateway: $gateway, request: new CreateRefundRequest(operationId: new OperationId(value: 'refund-1'), payment: $capture->payment, amount: new Money(minorUnits: 1000, currency: 'USD'), idempotencyKey: 'refund-key'));
        $retrieved = RefundGatewayAssertions::assertRetrieveRefund(gateway: $gateway, request: new RetrieveRefundRequest(operationId: new OperationId(value: 'refund-get'), refund: $refund->refund));

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 3);

        Assert::same($capture->payment->kind, 'capture');
        // The refund's payment reference is rebuilt from the response's `up`
        // link rather than echoed from the request, so compare by value.
        Assert::same($refund->payment->id, $capture->payment->id);
        Assert::same($refund->payment->kind, $capture->payment->kind);
        Assert::same($refund->payment->provider->value, $capture->payment->provider->value);
        Assert::same($retrieved->refund->id, 'REFUND_1');
        Assert::same($retrieved->refund->kind, 'refund');
        Assert::string((string) $sent->all()[1]->getBody())->contains('"value":"10.00"');
    }

    /**
     * The capture contract of payments-testing: a Succeeded capture reports
     * exactly the requested amount, a Pending or Failed one nothing (or does
     * not say), any other state at most the requested amount in the same
     * currency. The order's capture satisfies it in every status PayPal
     * documents for it, and in one it does not.
     */
    #[DataProvider('captureOutcomeProvider')]
    public function satisfiesTheCaptureContractInEveryOutcome(string $status, PaymentState $state, ?int $captured): void
    {
        $payload = json_decode(Fixture::read(name: 'order-captured'), associative: true);
        \assert(is_array($payload));
        $payload['purchase_units'][0]['payments']['captures'][0]['status'] = $status;
        $gateway = $this->gateway(transport: $this->transportReturning(new Response(status: 201, body: (string) json_encode($payload))));

        $attempt = CaptureGatewayAssertions::assertCapturePayment(gateway: $gateway, request: new CapturePaymentRequest(
            operationId: new OperationId(value: 'capture-' . $status),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'ORDER_COMPLETED_1', kind: 'order'),
            idempotencyKey: 'capture-key-' . $status,
        ));

        Assert::same($attempt->state, $state);
        Assert::same($attempt->capturedAmount?->minorUnits, $captured);
    }

    /** @return iterable<string, array{string, PaymentState, ?int}> */
    public static function captureOutcomeProvider(): iterable
    {
        yield 'completed' => ['COMPLETED', PaymentState::Succeeded, 2599];
        yield 'pending' => ['PENDING', PaymentState::Processing, 0];
        yield 'declined' => ['DECLINED', PaymentState::Failed, 0];
        yield 'failed' => ['FAILED', PaymentState::Failed, 0];
        yield 'undocumented' => ['UNDOCUMENTED_STATUS', PaymentState::Pending, null];
    }

    public function advertisesSandboxAndRejectsForeignReferences(): void
    {
        $transport = Understudy::for(TransportInterface::class);
        Understudy::strict($transport);
        $gateway = $this->gateway(transport: $transport, config: new PayPalGatewayConfig(apiBaseUri: 'https://api-m.sandbox.paypal.com', sandbox: true));
        Assert::same($gateway->provider()->value, 'paypal');
        Assert::true($gateway->capabilities()->all() !== []);

        Expect::exception(\InvalidArgumentException::class);
        $gateway->retrievePayment(new RetrievePaymentRequest(operationId: new OperationId(value: 'x'), payment: new PaymentReference(provider: new PaymentProvider(value: 'stripe'), id: 'ORDER_1', kind: 'order')));
    }

    /**
     * `PayPal-Request-Id` is at most 108 characters on Orders v2 (order
     * create and capture) and at most 10000 on Payments v2 (refund), per
     * paypal-rest-api-specifications; the core allows 255. Any key within the
     * operation's cap reaches PayPal verbatim, a longer one is refused before
     * any request.
     */
    #[Property(runs: 150, generators: [PayPalGenerators::class, 'requestId'])]
    public function sendsAKeyWithinTheCapVerbatimAndRefusesALongerOne(string $key, string $operation): void
    {
        $fits = $operation === 'refund' || strlen($key) <= 108;
        Classify::cover($fits, 'within the cap', 20.0);
        Classify::cover(!$fits, 'over the cap', 10.0);
        Classify::cover($operation === 'refund' && strlen($key) > 108, 'refund longer than the Orders cap', 5.0);
        $transport = $this->transport(match ($operation) {
            'create' => 'order-created',
            'capture' => 'order-captured',
            default => 'refund-completed',
        });
        $gateway = $this->gateway(transport: $transport);
        $call = match ($operation) {
            'create' => static fn(): mixed => $gateway->createPayment(request: new CreatePaymentRequest(
                operationId: new OperationId(value: 'create-key'),
                amount: new Money(minorUnits: 2599, currency: 'USD'),
                idempotencyKey: $key,
            )),
            'capture' => static fn(): mixed => $gateway->capturePayment(request: new CapturePaymentRequest(
                operationId: new OperationId(value: 'capture-key'),
                payment: new PaymentReference(provider: $gateway->provider(), id: 'ORDER_1', kind: 'order'),
                idempotencyKey: $key,
            )),
            default => static fn(): mixed => $gateway->createRefund(request: new CreateRefundRequest(
                operationId: new OperationId(value: 'refund-key'),
                payment: new PaymentReference(provider: $gateway->provider(), id: 'CAPTURE_1', kind: 'capture'),
                idempotencyKey: $key,
            )),
        };

        try {
            $call();
        } catch (\InvalidArgumentException $exception) {
            Assert::false($fits);
            Assert::same($exception->getMessage(), 'PayPal-Request-Id must be at most 108 characters');
            verify(fn() => $transport->send(Arg::any()), times: 0);

            return;
        }

        Assert::true($fits);
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);
        Assert::same($sent->last()->getHeaderLine('PayPal-Request-Id'), $key);
    }

    /** @return iterable<string, array{string, string}> */
    public static function sendsAKeyWithinTheCapVerbatimAndRefusesALongerOneExamples(): iterable
    {
        yield 'exactly 108' => [str_repeat('k', 108), 'create'];
        yield '109 on create' => [str_repeat('k', 109), 'create'];
        yield '109 on capture' => [str_repeat('k', 109), 'capture'];
        yield '255 on refund (Payments v2 allows 10000)' => [str_repeat('k', 255), 'refund'];
    }

    public function sendsTheGeneratedKeyOfACreateWithoutOne(): void
    {
        $transport = $this->transport('order-created');
        $request = new CreatePaymentRequest(operationId: new OperationId(value: 'create-generated'), amount: new Money(minorUnits: 2599, currency: 'USD'));
        $this->gateway(transport: $transport)->createPayment(request: $request);
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);

        Assert::same($sent->last()->getHeaderLine('PayPal-Request-Id'), $request->idempotencyKey);
        Assert::same(strlen($request->idempotencyKey), 36);
    }

    /**
     * HUF is zero-decimal at PayPal: 1000 forints (100000 fillér in the core)
     * go out as "1000", and a fractional amount is refused before any call.
     */
    public function sendsHufInWholeForintsAndRefusesFractions(): void
    {
        $transport = $this->transportReturning(new Response(status: 200, body: '{"id":"ORDER_HUF","status":"CREATED","purchase_units":[{"amount":{"currency_code":"HUF","value":"1000"}}],"create_time":"2026-08-04T10:00:00Z"}'));
        $gateway = $this->gateway(transport: $transport);
        $attempt = $gateway->createPayment(request: new CreatePaymentRequest(operationId: new OperationId(value: 'huf'), amount: new Money(minorUnits: 100_000, currency: 'HUF')));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);

        Assert::same($this->decodedBody($sent->last())['purchase_units'][0]['amount'] ?? null, ['currency_code' => 'HUF', 'value' => '1000']);
        Assert::true($attempt->amount->equals(new Money(minorUnits: 100_000, currency: 'HUF')));

        Expect::exception(\InvalidArgumentException::class);
        $gateway->createPayment(request: new CreatePaymentRequest(operationId: new OperationId(value: 'huf-fraction'), amount: new Money(minorUnits: 100_050, currency: 'HUF')));
    }

    /**
     * A capture reference reads `/v2/payments/captures/{id}`, so a PENDING
     * capture can be followed to its outcome (review P-B5).
     */
    public function retrievesACaptureByItsReference(): void
    {
        $transport = $this->transportReturning(new Response(status: 200, body: '{"id":"CAPTURE_1","status":"PENDING","amount":{"currency_code":"USD","value":"25.99"},"create_time":"2026-08-04T10:01:00Z"}'));
        $gateway = $this->gateway(transport: $transport);
        $attempt = $gateway->retrievePayment(request: new RetrievePaymentRequest(
            operationId: new OperationId(value: 'retrieve-capture'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'CAPTURE_1', kind: 'capture'),
        ));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);

        Assert::same((string) $sent->last()->getUri(), 'https://api-m.paypal.com/v2/payments/captures/CAPTURE_1');
        Assert::same($attempt->state, PaymentState::Processing);
        Assert::same($attempt->payment->kind, 'capture');
        Assert::true($attempt->capturedAmount?->equals(new Money(minorUnits: 0, currency: 'USD')) ?? false);
    }

    private function gateway(TransportInterface $transport, ?PayPalGatewayConfig $config = null): PayPalGateway
    {
        $factory = new Psr17Factory();

        return new PayPalGateway(accessTokenProvider: new FixedTokenProvider(), transport: $transport, requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory), responseDecoder: new PayPalResponseDecoder(), clock: new FixedClock(), config: $config ?? new PayPalGatewayConfig());
    }

    private function transport(string $fixture): TransportInterface
    {
        return $this->transportReturning($this->response($fixture));
    }

    private function transportReturning(Response ...$responses): TransportInterface
    {
        $transport = Understudy::for(TransportInterface::class);
        when(fn() => $transport->send(Arg::any()))->returns(...$responses);

        return $transport;
    }

    private function response(string $fixture): Response
    {
        return new Response(status: 200, headers: ['PayPal-Debug-Id' => 'debug-1'], body: Fixture::read(name: $fixture));
    }

    private function createRequest(): CreatePaymentRequest
    {
        return new CreatePaymentRequest(operationId: new OperationId(value: 'create-1'), amount: new Money(minorUnits: 2599, currency: 'USD'), paymentMethod: new PaymentMethodReference(id: 'paypal', kind: 'paypal'), idempotencyKey: 'create-1-key');
    }

    /** @return array<string, mixed> */
    private function decodedBody(RequestInterface $request): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $request->getBody(), associative: true);

        return $decoded;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function assertSentRequest(RequestInterface $request, string $method, string $uri, ?string $idempotencyKey = null, array $body = []): void
    {
        Assert::same($request->getMethod(), $method);
        Assert::same((string) $request->getUri(), $uri);
        Assert::same($request->getHeaderLine('Authorization'), 'Bearer test-access-token');
        Assert::same($request->getHeaderLine('PayPal-Request-Id'), $idempotencyKey ?? '');

        if ($method === 'GET') {
            // A retrieve carries no body and no media type: a spec-validating
            // server answers 415 to a GET with `{}` and application/json.
            Assert::same((string) $request->getBody(), '');
            Assert::false($request->hasHeader('Content-Type'));
        } elseif ($body === []) {
            Assert::same($this->decodedBody($request), []);
            Assert::same($request->getHeaderLine('Content-Type'), 'application/json');
        } else {
            Assert::same($this->decodedBody($request), $body);
        }
    }

    /**
     * A unit's amount becomes the authoritative figure reconciliation compares
     * against the order total. Reading the first of several would under-report
     * the payment silently, so an order the package cannot represent is
     * refused instead. Orders it creates always carry exactly one unit.
     */
    public function refusesOrdersItCannotRepresentInsteadOfUnderReporting(): void
    {
        /** @var array<string, mixed> $order */
        $order = json_decode(Fixture::read(name: 'order-created'), associative: true, flags: JSON_THROW_ON_ERROR);
        $order['purchase_units'][] = $order['purchase_units'][0];
        $gateway = $this->gateway(transport: $this->transportReturning(
            new Response(status: 200, body: json_encode($order, JSON_THROW_ON_ERROR)),
        ));

        Expect::exception(MalformedResponseException::class)
            ->withMessage('PayPal order carries 2 purchase units; only a single purchase unit is supported');
        $gateway->retrievePayment(new RetrievePaymentRequest(
            operationId: new OperationId(value: 'retrieve-1'),
            payment: new PaymentReference(provider: new PaymentProvider(value: 'paypal'), id: 'ORDER_1', kind: 'order'),
        ));
    }

    public function refusesOrdersWithoutAPurchaseUnit(): void
    {
        /** @var array<string, mixed> $order */
        $order = json_decode(Fixture::read(name: 'order-created'), associative: true, flags: JSON_THROW_ON_ERROR);
        $order['purchase_units'] = [];
        $gateway = $this->gateway(transport: $this->transportReturning(
            new Response(status: 200, body: json_encode($order, JSON_THROW_ON_ERROR)),
        ));

        Expect::exception(MalformedResponseException::class)->withMessage('PayPal order requires a purchase unit');
        $gateway->retrievePayment(new RetrievePaymentRequest(
            operationId: new OperationId(value: 'retrieve-1'),
            payment: new PaymentReference(provider: new PaymentProvider(value: 'paypal'), id: 'ORDER_1', kind: 'order'),
        ));
    }

    public function refusesMultipleCapturesInsteadOfReportingTheFirst(): void
    {
        /** @var array<string, mixed> $captured */
        $captured = json_decode(Fixture::read(name: 'order-captured'), associative: true, flags: JSON_THROW_ON_ERROR);
        $captures = &$captured['purchase_units'][0]['payments']['captures'];
        $captures[] = $captures[0];
        unset($captures);
        $gateway = $this->gateway(transport: $this->transportReturning(
            new Response(status: 200, body: json_encode($captured, JSON_THROW_ON_ERROR)),
        ));

        Expect::exception(MalformedResponseException::class)
            ->withMessage('PayPal captured order carries 2 captures; only a single capture per order is supported');
        $gateway->capturePayment(new CapturePaymentRequest(
            operationId: new OperationId(value: 'capture-1'),
            payment: new PaymentReference(provider: new PaymentProvider(value: 'paypal'), id: 'ORDER_1', kind: 'order'),
            idempotencyKey: 'capture-key',
        ));
    }

    public function refusesACapturedOrderWithoutACapture(): void
    {
        /** @var array<string, mixed> $captured */
        $captured = json_decode(Fixture::read(name: 'order-captured'), associative: true, flags: JSON_THROW_ON_ERROR);
        $captured['purchase_units'][0]['payments']['captures'] = [];
        $gateway = $this->gateway(transport: $this->transportReturning(
            new Response(status: 200, body: json_encode($captured, JSON_THROW_ON_ERROR)),
        ));

        Expect::exception(MalformedResponseException::class)
            ->withMessage('PayPal captured order requires a capture');
        $gateway->capturePayment(new CapturePaymentRequest(
            operationId: new OperationId(value: 'capture-1'),
            payment: new PaymentReference(provider: new PaymentProvider(value: 'paypal'), id: 'ORDER_1', kind: 'order'),
            idempotencyKey: 'capture-key',
        ));
    }

}
