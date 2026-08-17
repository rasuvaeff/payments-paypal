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
use Testo\Data\DataProvider;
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
        Assert::same($transport->requests[0]->getMethod(), 'POST');
        Assert::same((string) $transport->requests[0]->getUri(), 'https://api-m.paypal.com/v1/oauth2/token');
        Assert::same($transport->requests[0]->getHeaderLine('Authorization'), 'Basic ' . base64_encode('client:secret'));
        Assert::same((string) $transport->requests[0]->getBody(), 'grant_type=client_credentials');
    }

    #[DataProvider('invalidAccessTokenProvider')]
    public function rejectsInvalidAccessTokens(string $body): void
    {
        $factory = new Psr17Factory();
        $provider = new PayPalOAuthTokenProvider(credentials: new PayPalCredentials(clientId: 'client', clientSecret: 'secret'), transport: new QueueTransport(new Response(status: 200, body: $body)), formRequestBuilder: new FormRequestBuilder(requestFactory: $factory, streamFactory: $factory), responseDecoder: new PayPalResponseDecoder());

        Expect::exception(\UnexpectedValueException::class)
            ->withMessage('PayPal OAuth response contains an invalid access token');
        $provider->authentication();
    }

    public static function invalidAccessTokenProvider(): iterable
    {
        yield 'missing token' => ['{}'];
        yield 'non-string token' => ['{"access_token":123}'];
        yield 'empty token' => ['{"access_token":""}'];
        yield 'token with whitespace' => ['{"access_token":"oauth token"}'];
        yield 'oversized token' => ['{"access_token":"' . str_repeat('a', 4097) . '"}'];
    }

    public function acceptsBoundaryLengthAccessTokens(): void
    {
        $factory = new Psr17Factory();
        $boundary = str_repeat('a', 4096);
        $provider = new PayPalOAuthTokenProvider(credentials: new PayPalCredentials(clientId: 'client', clientSecret: 'secret'), transport: new QueueTransport(new Response(status: 200, body: '{"access_token":"' . $boundary . '"}')), formRequestBuilder: new FormRequestBuilder(requestFactory: $factory, streamFactory: $factory), responseDecoder: new PayPalResponseDecoder());

        Assert::same($provider->authentication()->headers(), ['Authorization' => 'Bearer ' . $boundary]);
    }

    public function acceptsBoundaryLengthCredentials(): void
    {
        $boundary = str_repeat('c', 512);

        Assert::same(
            (new PayPalCredentials(clientId: $boundary, clientSecret: $boundary))->authentication()->headers(),
            ['Authorization' => 'Basic ' . base64_encode($boundary . ':' . $boundary)],
        );
    }

    #[DataProvider('invalidCredentialsProvider')]
    public function rejectsMalformedCredentials(string $clientId, string $clientSecret): void
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('PayPal client id must be a non-empty token of at most 512 bytes');
        new PayPalCredentials(clientId: $clientId, clientSecret: $clientSecret);
    }

    public static function invalidCredentialsProvider(): iterable
    {
        yield 'empty client id' => ['', 'secret'];
        yield 'oversized client id' => [str_repeat('c', 513), 'secret'];
        yield 'control character in client id' => ["cli\0ent", 'secret'];
        yield 'space in client id' => ['cli ent', 'secret'];
    }

    #[DataProvider('invalidBaseUriProvider')]
    public function rejectsNonCanonicalBaseUris(string $apiBaseUri): void
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('PayPal API base URI must be an absolute HTTPS URI without a trailing slash');
        new PayPalGatewayConfig(apiBaseUri: $apiBaseUri);
    }

    public static function invalidBaseUriProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'plain http' => ['http://api.paypal.com'];
        yield 'missing scheme' => ['api.paypal.com'];
        yield 'missing host' => ['https://'];
        yield 'trailing slash' => ['https://api-m.paypal.com/'];
        yield 'query and fragment' => ['https://api-m.paypal.com?key=value#section'];
    }

    public function acceptsUrisWithOptionalPath(): void
    {
        Assert::same((new PayPalGatewayConfig(apiBaseUri: 'https://api-m.paypal.com/payments'))->apiBaseUri, 'https://api-m.paypal.com/payments');
        Assert::same((new PayPalGatewayConfig())->apiBaseUri, 'https://api-m.paypal.com');
    }
}
