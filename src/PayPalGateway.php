<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Payments\AuthContext;
use Rasuvaeff\Payments\CapabilitySet;
use Rasuvaeff\Payments\CaptureGatewayInterface;
use Rasuvaeff\Payments\CaptureMethod;
use Rasuvaeff\Payments\CapturePaymentRequest;
use Rasuvaeff\Payments\CreatePaymentRequest;
use Rasuvaeff\Payments\CreateRefundRequest;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\PartialRefundCapability;
use Rasuvaeff\Payments\PaymentAttempt;
use Rasuvaeff\Payments\PaymentException;
use Rasuvaeff\Payments\PaymentGatewayInterface;
use Rasuvaeff\Payments\PaymentMethodReference;
use Rasuvaeff\Payments\PaymentProvider;
use Rasuvaeff\Payments\PaymentReference;
use Rasuvaeff\Payments\ProviderRequestInfo;
use Rasuvaeff\Payments\RefundAttempt;
use Rasuvaeff\Payments\RefundGatewayInterface;
use Rasuvaeff\Payments\RefundReason;
use Rasuvaeff\Payments\RefundReference;
use Rasuvaeff\Payments\RequestBuilderInterface;
use Rasuvaeff\Payments\ResponseDecoderInterface;
use Rasuvaeff\Payments\RetrievePaymentRequest;
use Rasuvaeff\Payments\RetrieveRefundRequest;
use Rasuvaeff\Payments\SandboxCapability;
use Rasuvaeff\Payments\TransportException;
use Rasuvaeff\Payments\TransportInterface;
use Rasuvaeff\Payments\UnauthorizedException;
use Rasuvaeff\Payments\WebhookCapability;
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
    /**
     * `PayPal-Request-Id` maxLength on Orders v2 (paypal-rest-api-specifications,
     * checkout_orders_v2.json). The core accepts keys up to 255 bytes, so a
     * longer one is refused before an order create or capture. Payments v2
     * (refund) allows 10000 (payments_payment_v2.json), above any core key.
     */
    private const int ORDERS_REQUEST_ID_MAXIMUM_LENGTH = 108;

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
        $paymentMethod = $request->paymentMethod;

        // Omitting the payment method is the normal PayPal flow: the buyer picks
        // how to fund the order on PayPal's approval page. Naming one is only
        // meaningful as an explicit "the PayPal wallet".
        if (
            $paymentMethod instanceof PaymentMethodReference
            && (($paymentMethod->kind !== null && $paymentMethod->kind !== 'paypal') || $paymentMethod->id !== 'paypal')
        ) {
            throw new \InvalidArgumentException('PayPal payment method must use the paypal id and kind');
        }
        if ($request->captureMethod === CaptureMethod::Manual) {
            throw new \InvalidArgumentException('PayPal manual authorization is not supported');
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
        $data = [
            'intent' => 'CAPTURE',
            'purchase_units' => [$unit],
        ];

        // Where PayPal sends the buyer after the approval page: back to the
        // shop once they approve, or to the cancel address when they back out.
        $experienceContext = [];
        if ($request->returnUrl !== null) {
            $experienceContext['return_url'] = $request->returnUrl;
        }
        if ($request->cancelUrl !== null) {
            $experienceContext['cancel_url'] = $request->cancelUrl;
        }
        if ($experienceContext !== []) {
            $data['payment_source'] = ['paypal' => ['experience_context' => $experienceContext]];
        }

        [$payload, $info] = $this->send(
            method: 'POST',
            path: '/v2/checkout/orders',
            data: $data,
            idempotencyKey: $request->idempotencyKey,
            fullRepresentation: true,
            ordersApi: true,
        );

        return $this->mapper->orderAttempt(payload: $payload, operationId: $request->operationId, requestInfo: $info);
    }

    #[\Override]
    public function retrievePayment(RetrievePaymentRequest $request): PaymentAttempt
    {
        // A capture reference is what capturePayment() returns; reading it back
        // is the only way to follow a PENDING capture (eCheck, review) to its
        // outcome (review 2026-11-28, P-B5).
        if ($request->payment->kind === 'capture') {
            $this->assertPayment(reference: $request->payment, kind: 'capture');
            [$payload, $info] = $this->send(method: 'GET', path: '/v2/payments/captures/' . $request->payment->id);

            return $this->mapper->captureAttempt(payload: $payload, operationId: $request->operationId, requestInfo: $info);
        }

        $this->assertPayment(reference: $request->payment, kind: 'order');
        [$payload, $info] = $this->send(method: 'GET', path: '/v2/checkout/orders/' . $request->payment->id);

        return $this->mapper->orderAttempt(payload: $payload, operationId: $request->operationId, requestInfo: $info);
    }

    #[\Override]
    public function capturePayment(CapturePaymentRequest $request): PaymentAttempt
    {
        $this->assertPayment(reference: $request->payment, kind: 'order');
        if ($request->amount instanceof Money) {
            throw new \InvalidArgumentException('PayPal order capture does not support a partial amount');
        }
        [$payload, $info] = $this->send(method: 'POST', path: '/v2/checkout/orders/' . $request->payment->id . '/capture', idempotencyKey: $request->idempotencyKey, fullRepresentation: true, ordersApi: true);

        return $this->mapper->capturedOrderAttempt(payload: $payload, operationId: $request->operationId, requestInfo: $info);
    }

    #[\Override]
    public function createRefund(CreateRefundRequest $request): RefundAttempt
    {
        $this->assertPayment(reference: $request->payment, kind: 'capture');
        $data = [];
        if ($request->amount instanceof Money) {
            $data['amount'] = ['currency_code' => $request->amount->currency, 'value' => PayPalMoney::encode(money: $request->amount)];
        }
        if ($request->reason instanceof RefundReason) {
            $data['note_to_payer'] = $request->reason->value;
        }
        [$payload, $info] = $this->send(method: 'POST', path: '/v2/payments/captures/' . $request->payment->id . '/refund', data: $data, idempotencyKey: $request->idempotencyKey, fullRepresentation: true);

        // The money has moved by now. Should PayPal answer minimally anyway
        // (its documented default), read the refund instead of failing on the
        // missing amount: an exception here would leave the caller without
        // the refund id, and a retry under a new key would refund twice.
        $minimalId = $this->mapper->minimalRefundId(payload: $payload);
        if ($minimalId !== null) {
            try {
                [$payload, $info] = $this->send(method: 'GET', path: '/v2/payments/refunds/' . $minimalId);
            } catch (PaymentException $exception) {
                throw new TransportException(
                    message: 'PayPal accepted the refund, but it could not be read back',
                    details: ['refund_id' => $minimalId],
                    previous: $exception,
                );
            }
        }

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
     * `$fullRepresentation` sends `Prefer: return=representation`. Without it
     * PayPal answers order create, order capture and capture refund with
     * `return=minimal` — id, status and links only
     * (paypal-rest-api-specifications, checkout_orders_v2.json and
     * payments_payment_v2.json, parameter `Prefer`) — and the mappers, which
     * need the purchase unit, `create_time`, the captures and the refund
     * amount, would refuse an operation PayPal has already performed.
     *
     * @param array<string, mixed> $data
     * @return array{array<string, mixed>, ProviderRequestInfo}
     */
    private function send(string $method, string $path, array $data = [], ?string $idempotencyKey = null, bool $fullRepresentation = false, bool $ordersApi = false): array
    {
        // Checked before the token request, so a refused key costs no call.
        if ($ordersApi && $idempotencyKey !== null && strlen($idempotencyKey) > self::ORDERS_REQUEST_ID_MAXIMUM_LENGTH) {
            throw new \InvalidArgumentException('PayPal-Request-Id must be at most 108 characters');
        }

        $auth = $this->accessTokenProvider->authentication();
        if ($idempotencyKey !== null) {
            $auth = AuthContext::fromHeaders(headers: $auth->headers() + ['PayPal-Request-Id' => $idempotencyKey]);
        }
        if ($fullRepresentation) {
            $auth = AuthContext::fromHeaders(headers: $auth->headers() + ['Prefer' => 'return=representation']);
        }
        $request = $this->requestBuilder->build(method: $method, uri: $this->config->apiBaseUri . $path, data: $data, auth: $auth);
        $response = $this->transport->send(request: $request);
        $info = $this->mapper->requestInfo(response: $response, receivedAt: $this->clock->now());

        try {
            return [$this->responseDecoder->decode(response: $response), $info];
        } catch (UnauthorizedException $exception) {
            // Drop a cached token so the next call exchanges a fresh one; never
            // retry here — the caller decides whether to repeat the operation.
            if ($this->accessTokenProvider instanceof PayPalInvalidatableAccessTokenProviderInterface) {
                try {
                    $this->accessTokenProvider->invalidate();
                } catch (\Throwable) {
                    // The caller has to learn about the 401; a token that stays cached costs one more of them.
                }
            }

            throw $exception;
        }
    }

    private function assertPayment(PaymentReference $reference, string $kind): void
    {
        if ($reference->provider->value !== PayPalProvider::get()->value || ($reference->kind !== null && $reference->kind !== $kind) || preg_match('/^[A-Za-z0-9_-]+\z/', $reference->id) !== 1) {
            throw new \InvalidArgumentException('PayPal payment reference must use provider paypal and ' . $kind . ' kind');
        }
    }

    private function assertRefund(RefundReference $reference): void
    {
        if ($reference->provider->value !== PayPalProvider::get()->value || ($reference->kind !== null && $reference->kind !== 'refund') || preg_match('/^[A-Za-z0-9_-]+\z/', $reference->id) !== 1) {
            throw new \InvalidArgumentException('PayPal refund reference must use provider paypal and refund kind');
        }
    }
}
