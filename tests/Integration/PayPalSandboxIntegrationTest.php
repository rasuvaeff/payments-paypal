<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests\Integration;

use GuzzleHttp\Client;
use Nyholm\Psr7\Factory\Psr17Factory;
use Rasuvaeff\Payments\CreatePaymentRequest;
use Rasuvaeff\Payments\FormRequestBuilder;
use Rasuvaeff\Payments\JsonRequestBuilder;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentMethodReference;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\Payments\Psr18Transport;
use Rasuvaeff\Payments\RetrievePaymentRequest;
use Rasuvaeff\PaymentsPayPal\PayPalCredentials;
use Rasuvaeff\PaymentsPayPal\PayPalGateway;
use Rasuvaeff\PaymentsPayPal\PayPalGatewayConfig;
use Rasuvaeff\PaymentsPayPal\PayPalOAuthTokenProvider;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Core\Exception\SkipTest;
use Testo\Test;

#[Test]
#[CoversNothing]
final class PayPalSandboxIntegrationTest
{
    public function createsAndRetrievesASandboxOrder(): void
    {
        $clientId = \getenv('PAYPAL_CLIENT_ID');
        $clientSecret = \getenv('PAYPAL_CLIENT_SECRET');

        if ($clientId === false || $clientId === '' || $clientSecret === false || $clientSecret === '') {
            throw new SkipTest('PAYPAL_CLIENT_ID / PAYPAL_CLIENT_SECRET are not set; the sandbox suite never runs without sandbox credentials');
        }

        // Only the sandbox: this suite creates orders and must never reach live PayPal.
        $baseUri = 'https://api-m.sandbox.paypal.com';
        $factory = new Psr17Factory();
        $config = new PayPalGatewayConfig(apiBaseUri: $baseUri, sandbox: true);
        $credentials = new PayPalCredentials(clientId: $clientId, clientSecret: $clientSecret);
        $transport = new Psr18Transport(client: new Client(['timeout' => 30, 'http_errors' => false]));
        $clock = new SystemClock();

        $gateway = new PayPalGateway(
            accessTokenProvider: new PayPalOAuthTokenProvider(
                credentials: $credentials,
                transport: $transport,
                formRequestBuilder: new FormRequestBuilder(requestFactory: $factory, streamFactory: $factory),
                responseDecoder: new PayPalResponseDecoder(),
                clock: $clock,
                config: $config,
            ),
            transport: $transport,
            requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory),
            responseDecoder: new PayPalResponseDecoder(),
            clock: $clock,
            config: $config,
        );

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

        $retrieved = $gateway->retrievePayment(new RetrievePaymentRequest(
            operationId: new OperationId(value: 'it-order-get-' . $suffix),
            payment: $created->payment,
        ));

        Assert::same($retrieved->payment->id, $created->payment->id);
        Assert::same($retrieved->payment->kind, 'order');
    }
}
