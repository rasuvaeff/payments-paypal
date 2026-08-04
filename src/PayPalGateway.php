<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Payments\RequestBuilderInterface;
use Rasuvaeff\Payments\ResponseDecoderInterface;
use Rasuvaeff\Payments\TransportInterface;
use Rasuvaeff\PaymentsContracts\CapabilitySet;
use Rasuvaeff\PaymentsContracts\CaptureGatewayInterface;
use Rasuvaeff\PaymentsContracts\CaptureMethod;
use Rasuvaeff\PaymentsContracts\CapturePaymentRequest;
use Rasuvaeff\PaymentsContracts\CreatePaymentRequest;
use Rasuvaeff\PaymentsContracts\CreateRefundRequest;
use Rasuvaeff\PaymentsContracts\PartialRefundCapability;
use Rasuvaeff\PaymentsContracts\PaymentAttempt;
use Rasuvaeff\PaymentsContracts\PaymentGatewayInterface;
use Rasuvaeff\PaymentsContracts\PaymentProvider;
use Rasuvaeff\PaymentsContracts\PaymentReference;
use Rasuvaeff\PaymentsContracts\ProviderRequestInfo;
use Rasuvaeff\PaymentsContracts\RefundAttempt;
use Rasuvaeff\PaymentsContracts\RefundGatewayInterface;
use Rasuvaeff\PaymentsContracts\RefundReference;
use Rasuvaeff\PaymentsContracts\RetrievePaymentRequest;
use Rasuvaeff\PaymentsContracts\RetrieveRefundRequest;
use Rasuvaeff\PaymentsContracts\SandboxCapability;
use Rasuvaeff\PaymentsContracts\WebhookCapability;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalMoney;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalProvider;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalResponseMapper;

/**
 * PayPal Orders, captures and refunds gateway.
 *
 * @api
 */
final readonly class PayPalGateway implements PaymentGatewayInterface, CaptureGatewayInterface, RefundGatewayInterface
{
    private PayPalResponseMapper $mapper;

    public function __construct(
        private PayPalAccessTokenProviderInterface $accessTokenProvider,
        private TransportInterface $transport,
        private RequestBuilderInterface $requestBuilder,
        private ResponseDecoderInterface $responseDecoder,
        private ClockInterface $clock,
        private PayPalGatewayConfig $config = new PayPalGatewayConfig(),
    ) {
        $this->mapper = new PayPalResponseMapper();
    }

    #[\Override]
    public function provider(): PaymentProvider
    {
        return PayPalProvider::get();
    }

    #[\Override]
    public function capabilities(): CapabilitySet
    {
        $values = [new WebhookCapability(signatureRequired: true), new PartialRefundCapability()];
        if ($this->config->sandbox) {
            $values[] = new SandboxCapability(environment: 'paypal_sandbox');
        }

        return CapabilitySet::of(...$values);
    }

    #[\Override]
    public function createPayment(CreatePaymentRequest $request): PaymentAttempt
    {
        if (($request->paymentMethod->kind !== null && $request->paymentMethod->kind !== 'paypal') || $request->paymentMethod->id !== 'paypal') {
            throw new \InvalidArgumentException('PayPal payment method must use the paypal id and kind');
        }
        if ($request->captureMethod === CaptureMethod::Manual) {
            throw new \InvalidArgumentException("PayPal manual authorization is not supported");
        }
        $unit = [
            'amount' => [
                'currency_code' => $request->amount->currency,
                'value' => PayPalMoney::encode(money: $request->amount),
            ],
        ];
        if ($request->description !== null) {
            $unit['description'] = $request->description;
        }
        if (strlen($request->operationId->value) <= 127) {
            $unit['custom_id'] = $request->operationId->value;
        }
        [$payload, $info] = $this->send(
            method: 'POST',
            path: '/v2/checkout/orders',
            data: [
                'intent' => 'CAPTURE',
                'purchase_units' => [$unit],
            ],
            idempotencyKey: $request->idempotencyKey,
        );

        return $this->mapper->orderAttempt(payload: $payload, operationId: $request->operationId, requestInfo: $info);
    }

    #[\Override]
    public function retrievePayment(RetrievePaymentRequest $request): PaymentAttempt
    {
        $this->assertPayment(reference: $request->payment, kind: 'order');
        [$payload, $info] = $this->send(method: 'GET', path: '/v2/checkout/orders/' . $request->payment->id);

        return $this->mapper->orderAttempt(payload: $payload, operationId: $request->operationId, requestInfo: $info);
    }

    #[\Override]
    public function capturePayment(CapturePaymentRequest $request): PaymentAttempt
    {
        $this->assertPayment(reference: $request->payment, kind: 'order');
        if ($request->amount !== null) {
            throw new \InvalidArgumentException("PayPal order capture does not support a partial amount");
        }
        [$payload, $info] = $this->send(method: 'POST', path: '/v2/checkout/orders/' . $request->payment->id . '/capture', idempotencyKey: $request->idempotencyKey);

        return $this->mapper->capturedOrderAttempt(payload: $payload, operationId: $request->operationId, requestInfo: $info);
    }

    #[\Override]
    public function createRefund(CreateRefundRequest $request): RefundAttempt
    {
        $this->assertPayment(reference: $request->payment, kind: 'capture');
        $data = [];
        if ($request->amount !== null) {
            $data['amount'] = ['currency_code' => $request->amount->currency, 'value' => PayPalMoney::encode(money: $request->amount)];
        }
        if ($request->reason !== null) {
            $data['note_to_payer'] = $request->reason->value;
        }
        [$payload, $info] = $this->send(method: 'POST', path: '/v2/payments/captures/' . $request->payment->id . '/refund', data: $data, idempotencyKey: $request->idempotencyKey);

        return $this->mapper->refundAttempt(payload: $payload, operationId: $request->operationId, requestInfo: $info, fallbackPayment: $request->payment, requestedAmount: $request->amount);
    }

    #[\Override]
    public function retrieveRefund(RetrieveRefundRequest $request): RefundAttempt
    {
        $this->assertRefund(reference: $request->refund);
        [$payload, $info] = $this->send(method: 'GET', path: '/v2/payments/refunds/' . $request->refund->id);

        return $this->mapper->refundAttempt(payload: $payload, operationId: $request->operationId, requestInfo: $info);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{array<string, mixed>, ProviderRequestInfo}
     */
    private function send(string $method, string $path, array $data = [], ?string $idempotencyKey = null): array
    {
        $auth = $this->accessTokenProvider->authentication();
        if ($idempotencyKey !== null) {
            $auth = \Rasuvaeff\Payments\AuthContext::fromHeaders(headers: $auth->headers() + ['PayPal-Request-Id' => $idempotencyKey]);
        }
        $request = $this->requestBuilder->build(method: $method, uri: $this->config->apiBaseUri . $path, data: $data, auth: $auth);
        $response = $this->transport->send(request: $request);
        $info = $this->mapper->requestInfo(response: $response, receivedAt: $this->clock->now());

        return [$this->responseDecoder->decode(response: $response), $info];
    }

    private function assertPayment(PaymentReference $reference, string $kind): void
    {
        if ($reference->provider != PayPalProvider::get() || ($reference->kind !== null && $reference->kind !== $kind) || preg_match('/^[A-Za-z0-9_-]+\z/', $reference->id) !== 1) {
            throw new \InvalidArgumentException('PayPal payment reference must use provider paypal and ' . $kind . ' kind');
        }
    }

    private function assertRefund(RefundReference $reference): void
    {
        if ($reference->provider != PayPalProvider::get() || ($reference->kind !== null && $reference->kind !== 'refund') || preg_match('/^[A-Za-z0-9_-]+\z/', $reference->id) !== 1) {
            throw new \InvalidArgumentException('PayPal refund reference must use provider paypal and refund kind');
        }
    }
}
