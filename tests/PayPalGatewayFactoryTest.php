<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Rasuvaeff\Payments\CreatePaymentRequest;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentMethodReference;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\PaymentsPayPal\PayPalCredentials;
use Rasuvaeff\PaymentsPayPal\PayPalGatewayConfig;
use Rasuvaeff\PaymentsPayPal\PayPalGatewayFactory;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

use function Rasuvaeff\Understudy\verify;
use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(PayPalGatewayFactory::class)]
final class PayPalGatewayFactoryTest
{
    public function wiresTheDefaultGatewayComposition(): void
    {
        $factory = new Psr17Factory();
        $client = Understudy::for(ClientInterface::class);
        when(fn() => $client->sendRequest(Arg::any()))->returns(new Response(status: 200, body: Fixture::read(name: 'order-created')));
        $gateway = PayPalGatewayFactory::create(
            accessTokenProvider: new FixedTokenProvider(),
            client: $client,
            requestFactory: $factory,
            clock: new FixedClock(),
        );

        $attempt = $gateway->createPayment(request: new CreatePaymentRequest(
            operationId: new OperationId(value: 'op_factory'),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: 'paypal', kind: 'paypal'),
            idempotencyKey: 'idem_factory',
        ));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $client->sendRequest($sent->capture()), times: 1);
        $request = $sent->last();

        Assert::same($attempt->state, PaymentState::Pending);
        Assert::same($attempt->payment->id, 'ORDER_CREATED_1');
        Assert::same($request->getMethod(), 'POST');
        Assert::same((string) $request->getUri(), 'https://api-m.paypal.com/v2/checkout/orders');
        Assert::same($request->getHeaderLine('Authorization'), 'Bearer test-access-token');
        Assert::same($request->getHeaderLine('Content-Type'), 'application/json');
        Assert::same($request->getHeaderLine('PayPal-Request-Id'), 'idem_factory');
    }

    public function wiresCachedOAuthBehindTheGateway(): void
    {
        $factory = new Psr17Factory();
        $token1 = new Response(status: 200, body: '{"access_token":"cached-token-1","expires_in":3600}');
        $client = Understudy::for(ClientInterface::class);
        when(fn() => $client->sendRequest(Arg::any()))->returns(
            $token1,
            new Response(status: 200, body: Fixture::read(name: 'order-created')),
            new Response(status: 200, body: Fixture::read(name: 'order-created')),
        );
        $gateway = PayPalGatewayFactory::withCachedOAuth(
            credentials: new PayPalCredentials(clientId: 'client', clientSecret: 'secret'),
            client: $client,
            requestFactory: $factory,
            clock: new FixedClock(),
        );

        $first = $gateway->createPayment(request: new CreatePaymentRequest(
            operationId: new OperationId(value: 'op_oauth_1'),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: 'paypal', kind: 'paypal'),
        ));
        $second = $gateway->retrievePayment(request: new \Rasuvaeff\Payments\RetrievePaymentRequest(
            operationId: new OperationId(value: 'op_oauth_2'),
            payment: $first->payment,
        ));

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $client->sendRequest($sent->capture()), times: 3);
        [$token, $firstRequest, $secondRequest] = $sent->all();

        Assert::same($first->payment->id, 'ORDER_CREATED_1');
        Assert::same($second->payment->id, 'ORDER_CREATED_1');
        Assert::same((string) $token->getUri(), 'https://api-m.paypal.com/v1/oauth2/token');
        Assert::same($firstRequest->getHeaderLine('Authorization'), 'Bearer cached-token-1');
        Assert::same($secondRequest->getHeaderLine('Authorization'), 'Bearer cached-token-1');
    }

    /**
     * One constant key made two gateways with different credentials read each
     * other's token from a shared cache — and act on the other account (#9).
     */
    public function keepsSharedTokensApartPerClientIdAndEnvironment(): void
    {
        $cache = new ArrayCache();
        $live = new PayPalGatewayConfig();
        $sandbox = new PayPalGatewayConfig(apiBaseUri: 'https://api-m.sandbox.paypal.com', sandbox: true);

        $this->createThroughSharedCache(cache: $cache, clientId: 'client-a', token: 'token-a-live', config: $live);
        $this->createThroughSharedCache(cache: $cache, clientId: 'client-b', token: 'token-b-live', config: $live);
        $this->createThroughSharedCache(cache: $cache, clientId: 'client-a', token: 'token-a-sandbox', config: $sandbox);

        $prefix = 'rasuvaeff.payments.paypal.access-token.';
        Assert::same($cache->values, [
            $prefix . substr(hash('sha256', "client-a\nhttps://api-m.paypal.com"), 0, 16) => 'token-a-live',
            $prefix . substr(hash('sha256', "client-b\nhttps://api-m.paypal.com"), 0, 16) => 'token-b-live',
            $prefix . substr(hash('sha256', "client-a\nhttps://api-m.sandbox.paypal.com"), 0, 16) => 'token-a-sandbox',
        ]);
    }

    public function reusesTheSharedTokenOfTheSameCredentials(): void
    {
        $cache = new ArrayCache();
        $this->createThroughSharedCache(cache: $cache, clientId: 'client-a', token: 'token-a', config: new PayPalGatewayConfig());

        $request = $this->createThroughSharedCache(cache: $cache, clientId: 'client-a', token: null, config: new PayPalGatewayConfig());

        Assert::same($request->getHeaderLine('Authorization'), 'Bearer token-a');
    }

    public function usesAGivenSharedCacheKeyAsItIs(): void
    {
        $cache = new ArrayCache();
        $this->createThroughSharedCache(
            cache: $cache,
            clientId: 'client-a',
            token: 'token-a',
            config: new PayPalGatewayConfig(),
            cacheKey: 'tenant-7.paypal',
        );

        Assert::same($cache->values, ['tenant-7.paypal' => 'token-a']);
    }

    /**
     * Creates an order through a gateway on the shared cache and returns the
     * order request. With a `$token` the client first answers a token
     * exchange; with `null` it has only the order answer, so an exchange
     * would fail the call.
     */
    private function createThroughSharedCache(
        ArrayCache $cache,
        string $clientId,
        ?string $token,
        PayPalGatewayConfig $config,
        ?string $cacheKey = null,
    ): RequestInterface {
        $client = Understudy::for(ClientInterface::class);
        $responses = [new Response(status: 200, body: Fixture::read(name: 'order-created'))];

        if ($token !== null) {
            array_unshift($responses, new Response(status: 200, body: '{"access_token":"' . $token . '","expires_in":3600}'));
        }

        when(fn() => $client->sendRequest(Arg::any()))->returns(...$responses);
        $gateway = PayPalGatewayFactory::withSharedCachedOAuth(
            credentials: new PayPalCredentials(clientId: $clientId, clientSecret: 'secret'),
            cache: $cache,
            client: $client,
            requestFactory: new Psr17Factory(),
            clock: new FixedClock(),
            cacheKey: $cacheKey,
            config: $config,
        );
        $gateway->createPayment(request: new CreatePaymentRequest(
            operationId: new OperationId(value: 'op_shared'),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
        ));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $client->sendRequest($sent->capture()), times: \count($responses));

        return $sent->last();
    }

    public function honorsASandboxConfiguration(): void
    {
        $factory = new Psr17Factory();
        $client = Understudy::for(ClientInterface::class);
        when(fn() => $client->sendRequest(Arg::any()))->returns(new Response(status: 200, body: Fixture::read(name: 'order-created')));
        $gateway = PayPalGatewayFactory::create(
            accessTokenProvider: new FixedTokenProvider(),
            client: $client,
            requestFactory: $factory,
            clock: new FixedClock(),
            config: new PayPalGatewayConfig(apiBaseUri: 'https://api-m.sandbox.paypal.com', sandbox: true),
        );
        $gateway->createPayment(request: new CreatePaymentRequest(
            operationId: new OperationId(value: 'op_factory_sandbox'),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: 'paypal', kind: 'paypal'),
        ));

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $client->sendRequest($sent->capture()), times: 1);

        Assert::same((string) $sent->last()->getUri(), 'https://api-m.sandbox.paypal.com/v2/checkout/orders');
    }

    public function withCachedOauthHonorsThePassedConfiguration(): void
    {
        $factory = new Psr17Factory();
        $client = Understudy::for(ClientInterface::class);
        when(fn() => $client->sendRequest(Arg::any()))->returns(
            new Response(status: 200, body: '{"access_token":"cached-token-1","expires_in":3600}'),
            new Response(status: 200, body: Fixture::read(name: 'order-created')),
        );
        $gateway = PayPalGatewayFactory::withCachedOAuth(
            credentials: new PayPalCredentials(clientId: 'client', clientSecret: 'secret'),
            client: $client,
            requestFactory: $factory,
            clock: new FixedClock(),
            config: new PayPalGatewayConfig(apiBaseUri: 'https://api-m.sandbox.paypal.com', sandbox: true),
        );
        $gateway->createPayment(request: new CreatePaymentRequest(
            operationId: new OperationId(value: 'op_cached_config'),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: 'paypal', kind: 'paypal'),
        ));

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $client->sendRequest($sent->capture()), times: 2);
        [$token, $order] = $sent->all();

        Assert::same((string) $token->getUri(), 'https://api-m.sandbox.paypal.com/v1/oauth2/token');
        Assert::same((string) $order->getUri(), 'https://api-m.sandbox.paypal.com/v2/checkout/orders');
    }
}
