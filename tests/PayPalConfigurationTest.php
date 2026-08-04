<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Rasuvaeff\Payments\FormRequestBuilder;
use Rasuvaeff\PaymentsPayPal\PayPalCredentials;
use Rasuvaeff\PaymentsPayPal\PayPalGatewayConfig;
use Rasuvaeff\PaymentsPayPal\PayPalOAuthTokenProvider;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(PayPalCredentials::class)]
#[Covers(PayPalGatewayConfig::class)]
#[Covers(PayPalOAuthTokenProvider::class)]
final class PayPalConfigurationTest
{
    public function exchangesCredentialsForBearerAuthentication(): void
    {
        $factory = new Psr17Factory();
        $transport = new QueueTransport(new Response(status: 200, body: '{"access_token":"oauth-token","expires_in":3600}'));
        $provider = new PayPalOAuthTokenProvider(credentials: new PayPalCredentials(clientId: 'client', clientSecret: 'secret'), transport: $transport, formRequestBuilder: new FormRequestBuilder(requestFactory: $factory, streamFactory: $factory), responseDecoder: new PayPalResponseDecoder());

        Assert::same($provider->authentication()->headers(), ['Authorization' => 'Bearer oauth-token']);
        Assert::same($transport->requests[0]->getHeaderLine('Authorization'), 'Basic ' . base64_encode('client:secret'));
        Assert::same((string) $transport->requests[0]->getBody(), 'grant_type=client_credentials');
    }

    public function rejectsMalformedConfigurationAndTokens(): void
    {
        try {
            new PayPalCredentials(clientId: '', clientSecret: 'secret');
            Assert::fail('Expected invalid credentials');
        } catch (\InvalidArgumentException) {
        }
        Expect::exception(\InvalidArgumentException::class);
        new PayPalGatewayConfig(apiBaseUri: 'http://api.paypal.com');
    }
}
