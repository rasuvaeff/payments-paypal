# rasuvaeff/payments-paypal

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/payments-paypal/v/stable)](https://packagist.org/packages/rasuvaeff/payments-paypal)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/payments-paypal/downloads)](https://packagist.org/packages/rasuvaeff/payments-paypal)
[![Build](https://github.com/rasuvaeff/payments-paypal/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/payments-paypal/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/payments-paypal/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/payments-paypal/actions/workflows/static-analysis.yml)
![Psalm level](https://shepherd.dev/github/rasuvaeff/payments-paypal/level.svg)
[![License](https://poser.pugx.org/rasuvaeff/payments-paypal/license)](LICENSE.md)

Provider-neutral PayPal Orders, captures, refunds, OAuth and network-verified webhooks for PHP.

> Using an AI coding assistant? See [llms.txt](llms.txt) for the compact API contract.

## Requirements

PHP 8.3-8.5, `rasuvaeff/payments` and a PSR-18-backed transport configuration.

## Installation

```bash
composer require rasuvaeff/payments-paypal
```

## Usage

Construct `PayPalGateway` with a `PayPalAccessTokenProviderInterface`, transport,
JSON request builder, decoder and PSR clock. Create orders with
`PaymentMethodReference(id: 'paypal', kind: 'paypal')`. Capture returns a
provider-neutral payment attempt whose reference kind is `capture`; pass that
reference to `CreateRefundRequest`.

The fastest route is the factory, which wires a PSR-18 client, the JSON request
builder and the PayPal error-envelope decoder from PSR implementations:

```php
use Rasuvaeff\PaymentsPayPal\PayPalCredentials;
use Rasuvaeff\PaymentsPayPal\PayPalGatewayFactory;

$gateway = PayPalGatewayFactory::withCachedOAuth(
    credentials: new PayPalCredentials(clientId: $id, clientSecret: $secret),
    client: $psr18Client,
    requestFactory: $psr17Factory,   // implements both request and stream factories
    clock: $clock,
    config: new PayPalGatewayConfig(apiBaseUri: 'https://api-m.sandbox.paypal.com', sandbox: true),
);
```

### Access tokens

`PayPalOAuthTokenProvider` exchanges credentials on **every** call. Wrap it in
`PayPalCachedTokenProvider` (that is what `withCachedOAuth` above does) to
reuse a token until a safety margin before the expiry PayPal reported:

```php
use Rasuvaeff\PaymentsPayPal\PayPalCachedTokenProvider;
use Rasuvaeff\PaymentsPayPal\PayPalOAuthTokenProvider;

$provider = new PayPalOAuthTokenProvider(...);          // implements PayPalExpiringAccessTokenProviderInterface
$token = $provider->accessToken();                      // PayPalAccessToken: ->token, ->expiresAt

$cache = new PayPalCachedTokenProvider(
    provider: $provider,
    clock: $clock,
    safetyMarginSeconds: 60,                            // refresh 60s early; 0 disables
);
```

For a custom composition, `PayPalGatewayFactory::create()` accepts any
`PayPalAccessTokenProviderInterface`; manual construction with
`new PayPalGateway(...)` also stays available.

### Webhooks

For production webhooks use the factory — it assembles
`PayPalApiWebhookVerifier` (the official network verification endpoint),
`PayPalWebhookValidator`, the event type extractor/recognizer and payload
mapper around the core `WebhookProcessor`. Only the durable boundary — event
store and acceptance mode — stays yours:

```php
use Rasuvaeff\Payments\QueuedWebhookEventAcceptance;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookProcessorFactory;

$processor = PayPalWebhookProcessorFactory::create(
    webhookId: 'WH_...',
    accessTokenProvider: $cache,        // or any token provider
    client: $psr18Client,
    requestFactory: $psr17Factory,
    clock: $clock,
    eventStore: $eventStore,
    eventAcceptance: new QueuedWebhookEventAcceptance(queue: $queue),
);
```

## Security

Credentials and OAuth tokens remain in headers. Webhooks are accepted only after
PayPal's verification endpoint returns `SUCCESS`. Durable events retain only
allow-listed scalar observations, never raw bodies, signatures or credentials.
Access tokens live in memory only — `PayPalAccessToken` is marked
`#[\SensitiveParameter]`, so PHP redacts it from stack traces.

## Examples

See [examples/](examples/) and versioned provider vectors in [fixtures/v1/](fixtures/v1/).

## Development

```bash
composer build
composer test:integration
composer mutation
```

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
