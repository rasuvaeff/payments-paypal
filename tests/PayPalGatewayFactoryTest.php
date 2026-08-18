<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Rasuvaeff\Payments\CreatePaymentRequest;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentMethodReference;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\PaymentsPayPal\PayPalCredentials;
use Rasuvaeff\PaymentsPayPal\PayPalGatewayConfig;
use Rasuvaeff\PaymentsPayPal\PayPalGatewayFactory;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(PayPalGatewayFactory::class)]
final class PayPalGatewayFactoryTest
{
    public function wiresTheDefaultGatewayComposition(): void
    {
        $factory = new Psr17Factory();
        $client = new QueueHttpClient(new Response(status: 200, body: Fixture::read(name: 'order-created')));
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
        $sent = $client->requests[0];

        Assert::same($attempt->state, PaymentState::Pending);
        Assert::same($attempt->payment->id, 'ORDER_CREATED_1');
        Assert::same($sent->getMethod(), 'POST');
        Assert::same((string) $sent->getUri(), 'https://api-m.paypal.com/v2/checkout/orders');
        Assert::same($sent->getHeaderLine('Authorization'), 'Bearer test-access-token');
        Assert::same($sent->getHeaderLine('Content-Type'), 'application/json');
        Assert::same($sent->getHeaderLine('PayPal-Request-Id'), 'idem_factory');
    }

    public function wiresCachedOAuthBehindTheGateway(): void
    {
        $factory = new Psr17Factory();
        $token1 = new Response(status: 200, body: '{"access_token":"cached-token-1","expires_in":3600}');
        $client = new QueueHttpClient(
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

        Assert::same($first->payment->id, 'ORDER_CREATED_1');
        Assert::same($second->payment->id, 'ORDER_CREATED_1');
        Assert::same((string) $client->requests[0]->getUri(), 'https://api-m.paypal.com/v1/oauth2/token');
        Assert::same($client->requests[1]->getHeaderLine('Authorization'), 'Bearer cached-token-1');
        Assert::same($client->requests[2]->getHeaderLine('Authorization'), 'Bearer cached-token-1');
        Assert::same(count($client->requests), 3);
    }

    public function honorsASandboxConfiguration(): void
    {
        $factory = new Psr17Factory();
        $client = new QueueHttpClient(new Response(status: 200, body: Fixture::read(name: 'order-created')));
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

        Assert::same((string) $client->requests[0]->getUri(), 'https://api-m.sandbox.paypal.com/v2/checkout/orders');
    }

    public function withCachedOauthHonorsThePassedConfiguration(): void
    {
        $factory = new Psr17Factory();
        $client = new QueueHttpClient(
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

        Assert::same((string) $client->requests[0]->getUri(), 'https://api-m.sandbox.paypal.com/v1/oauth2/token');
        Assert::same((string) $client->requests[1]->getUri(), 'https://api-m.sandbox.paypal.com/v2/checkout/orders');
    }
}
