<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Rasuvaeff\Payments\FormRequestBuilder;
use Rasuvaeff\Payments\TransportInterface;
use Rasuvaeff\PaymentsPayPal\PayPalAccessToken;
use Rasuvaeff\PaymentsPayPal\PayPalCredentials;
use Rasuvaeff\PaymentsPayPal\PayPalGatewayConfig;
use Rasuvaeff\PaymentsPayPal\PayPalOAuthTokenProvider;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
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
#[Covers(PayPalCredentials::class)]
#[Covers(PayPalGatewayConfig::class)]
#[Covers(PayPalOAuthTokenProvider::class)]
#[Covers(PayPalAccessToken::class)]
final class PayPalConfigurationTest
{
    public function exchangesCredentialsForABearerTokenWithExpiry(): void
    {
        $factory = new Psr17Factory();
        $transport = $this->transportReturning(
            new Response(status: 200, body: '{"access_token":"oauth-token","expires_in":3600}'),
            new Response(status: 200, body: '{"access_token":"oauth-token","expires_in":3600}'),
        );
        $provider = new PayPalOAuthTokenProvider(credentials: new PayPalCredentials(clientId: 'client', clientSecret: 'secret'), transport: $transport, formRequestBuilder: new FormRequestBuilder(requestFactory: $factory, streamFactory: $factory), responseDecoder: new PayPalResponseDecoder(), clock: new FixedClock());

        $token = $provider->accessToken();
        $authentication = $provider->authentication()->headers();

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 2);
        $exchange = $sent->all()[0];

        Assert::same($token->token(), 'oauth-token');
        Assert::same($token->expiresAt->getTimestamp(), FixedClock::NOW + 3600);
        Assert::same($authentication, ['Authorization' => 'Bearer oauth-token']);
        Assert::same($exchange->getMethod(), 'POST');
        Assert::same((string) $exchange->getUri(), 'https://api-m.paypal.com/v1/oauth2/token');
        Assert::same($exchange->getHeaderLine('Authorization'), 'Basic ' . base64_encode('client:secret'));
        Assert::same((string) $exchange->getBody(), 'grant_type=client_credentials');
    }

    #[DataProvider('invalidAccessTokenProvider')]
    public function rejectsInvalidAccessTokens(string $body): void
    {
        $factory = new Psr17Factory();
        $provider = new PayPalOAuthTokenProvider(credentials: new PayPalCredentials(clientId: 'client', clientSecret: 'secret'), transport: $this->transportReturning(new Response(status: 200, body: $body)), formRequestBuilder: new FormRequestBuilder(requestFactory: $factory, streamFactory: $factory), responseDecoder: new PayPalResponseDecoder(), clock: new FixedClock());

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

    #[DataProvider('invalidExpiryProvider')]
    public function rejectsInvalidExpiry(string $body): void
    {
        $factory = new Psr17Factory();
        $provider = new PayPalOAuthTokenProvider(credentials: new PayPalCredentials(clientId: 'client', clientSecret: 'secret'), transport: $this->transportReturning(new Response(status: 200, body: $body)), formRequestBuilder: new FormRequestBuilder(requestFactory: $factory, streamFactory: $factory), responseDecoder: new PayPalResponseDecoder(), clock: new FixedClock());

        Expect::exception(\UnexpectedValueException::class)
            ->withMessage('PayPal OAuth response contains an invalid expiry');
        $provider->accessToken();
    }

    public static function invalidExpiryProvider(): iterable
    {
        yield 'missing expiry' => ['{"access_token":"token"}'];
        yield 'non-integer expiry' => ['{"access_token":"token","expires_in":"3600"}'];
        yield 'negative expiry' => ['{"access_token":"token","expires_in":-1}'];
    }

    public function acceptsBoundaryLengthAccessTokensAndZeroExpiry(): void
    {
        $factory = new Psr17Factory();
        $boundary = str_repeat('a', 4096);
        $provider = new PayPalOAuthTokenProvider(credentials: new PayPalCredentials(clientId: 'client', clientSecret: 'secret'), transport: $this->transportReturning(new Response(status: 200, body: '{"access_token":"' . $boundary . '","expires_in":0}')), formRequestBuilder: new FormRequestBuilder(requestFactory: $factory, streamFactory: $factory), responseDecoder: new PayPalResponseDecoder(), clock: new FixedClock());

        $token = $provider->accessToken();

        Assert::same($token->token(), $boundary);
        Assert::same($token->expiresAt->getTimestamp(), FixedClock::NOW);
    }

    #[DataProvider('invalidTokenProvider')]
    public function rejectsInvalidTokenValueObjects(string $token, string $message): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage($message);
        new PayPalAccessToken(token: $token, expiresAt: new \DateTimeImmutable('@0'));
    }

    public static function invalidTokenProvider(): iterable
    {
        yield 'empty token' => ['', 'PayPal access token must not be empty'];
        yield 'oversized token' => [str_repeat('a', 4097), 'PayPal access token must not exceed 4096 bytes'];
    }

    public function acceptsABoundaryLengthToken(): void
    {
        $token = new PayPalAccessToken(token: str_repeat('a', 4096), expiresAt: new \DateTimeImmutable('@0'));

        Assert::same($token->token(), str_repeat('a', 4096));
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

    /**
     * `#[\SensitiveParameter]` only redacts stack traces. A dump of the object
     * itself — `var_dump()`, an error-page dumper, a container dump — is how a
     * credential most often reaches a log, so the value is hidden there too,
     * and serializing it is refused outright rather than writing it to a cache
     * or a session.
     */
    public function fingerprintsTheClientIdWithinAScope(): void
    {
        $credentials = new PayPalCredentials(clientId: 'client-a', clientSecret: 'secret');

        Assert::same($credentials->fingerprint(), substr(hash('sha256', "client-a\n"), 0, 16));
        Assert::same($credentials->fingerprint(scope: 'live'), substr(hash('sha256', "client-a\nlive"), 0, 16));
        Assert::same(
            (new PayPalCredentials(clientId: 'client-a', clientSecret: 'another-secret'))->fingerprint(scope: 'live'),
            $credentials->fingerprint(scope: 'live'),
        );
    }

    public function keepsCredentialsOutOfDumpsAndSerialization(): void
    {
        $credentials = new PayPalCredentials(clientId: 'client-id', clientSecret: 'client-secret');

        Assert::same($credentials->__debugInfo(), [
            "\0" . PayPalCredentials::class . "\0clientId" => '[REDACTED]',
            "\0" . PayPalCredentials::class . "\0clientSecret" => '[REDACTED]',
        ]);

        Expect::exception(\LogicException::class);
        serialize($credentials);
    }

    public function keepsTheAccessTokenOutOfDumps(): void
    {
        $token = new PayPalAccessToken(
            token: 'oauth-token',
            expiresAt: new \DateTimeImmutable('@1785686400'),
        );

        Assert::same($token->__debugInfo(), [
            "\0" . PayPalAccessToken::class . "\0token" => '[REDACTED]',
            'expiresAt' => '2026-08-02T16:00:00+00:00',
        ]);
        Assert::same($token->token(), 'oauth-token');
    }

    /**
     * Symfony VarDumper (`dump()`, `dd()`, the debug toolbar) reads the object
     * through an `(array)` cast and then overlays `__debugInfo()`: a key that
     * names the private property replaces it, any other key is added beside
     * it. So every property the cast exposes must come back from
     * `__debugInfo()` under its own mangled name, redacted — and `print_r()`
     * and `var_dump()` still show no secret.
     */
    #[DataProvider('secretValueProvider')]
    public function debugInfoOverridesEveryPropertyTheCastExposes(object $carrier, string $secret): void
    {
        $cast = (array) $carrier;
        $overlaid = array_replace($cast, $carrier->__debugInfo());

        Assert::same(array_keys($carrier->__debugInfo()), array_keys($cast));
        Assert::false(str_contains(var_export($overlaid, return: true), $secret));
        Assert::false(str_contains(print_r($carrier, return: true), $secret));
        ob_start();
        var_dump($carrier);
        Assert::false(str_contains((string) ob_get_clean(), $secret));
        Assert::string((string) json_encode($carrier))->notContains($secret);
    }

    /** @return iterable<string, array{object, non-empty-string}> */
    public static function secretValueProvider(): iterable
    {
        yield 'client id' => [new PayPalCredentials(clientId: 'client-id-fixture', clientSecret: 'client-secret-fixture'), 'client-id-fixture'];
        yield 'client secret' => [new PayPalCredentials(clientId: 'client-id-fixture', clientSecret: 'client-secret-fixture'), 'client-secret-fixture'];
        yield 'access token' => [new PayPalAccessToken(token: 'oauth-token-fixture', expiresAt: new \DateTimeImmutable('@1785686400')), 'oauth-token-fixture'];
    }

    public function refusesToSerializeAnAccessToken(): void
    {
        $token = new PayPalAccessToken(token: 'oauth-token', expiresAt: new \DateTimeImmutable('@1785686400'));

        Expect::exception(\LogicException::class);
        serialize($token);
    }

    public function refusesToRestoreCredentialsFromSerializedState(): void
    {
        $credentials = new PayPalCredentials(clientId: 'client-id', clientSecret: 'client-secret');

        Expect::exception(\LogicException::class);
        $credentials->__unserialize(['smuggled' => 'value']);
    }

    public function refusesToRestoreAnAccessTokenFromSerializedState(): void
    {
        $token = new PayPalAccessToken(token: 'oauth-token', expiresAt: new \DateTimeImmutable('@1785686400'));

        Expect::exception(\LogicException::class);
        $token->__unserialize(['smuggled' => 'value']);
    }

    private function transportReturning(Response ...$responses): TransportInterface
    {
        $transport = Understudy::for(TransportInterface::class);
        when(fn() => $transport->send(Arg::any()))->returns(...$responses);

        return $transport;
    }

    /**
     * RFC 7617 splits user-id:password at the first colon; a colon in the
     * client id would move its tail into the secret. Refused when the
     * credentials are built, naming the field.
     */
    public function refusesAColonInTheClientId(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('PayPal client id must not contain ":"');
        new PayPalCredentials(clientId: 'client:id', clientSecret: 'secret');
    }

    public function acceptsAColonInTheClientSecret(): void
    {
        Assert::same(
            (new PayPalCredentials(clientId: 'client', clientSecret: 'se:cret'))->authentication()->headers()['Authorization'] ?? null,
            'Basic ' . base64_encode('client:se:cret'),
        );
    }
}
