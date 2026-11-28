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

`psr/simple-cache` is optional: install it only to use
`PayPalPsr16TokenProvider` (see *Access tokens*). Nothing else in the package
touches it.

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
$token = $provider->accessToken();                      // PayPalAccessToken: ->token(), ->expiresAt

$cache = new PayPalCachedTokenProvider(
    provider: $provider,
    clock: $clock,
    safetyMarginSeconds: 60,                            // refresh 60s early; 0 disables
);
```

**Under php-fpm that cache lasts one request.** It saves the second and third
call within a request — a webhook verification plus a gateway call — but the
container dies with the request, so the next one exchanges a fresh token. To
pay the OAuth round trip once per *token lifetime* the cache has to outlive the
request: either run on a long-lived worker (RoadRunner, Swoole), or share one
token through a PSR-16 cache:

```bash
composer require psr/simple-cache
```

```php
use Rasuvaeff\PaymentsPayPal\PayPalPsr16TokenProvider;

$shared = new PayPalPsr16TokenProvider(
    provider: $provider,
    cache: $psr16Cache,                                 // a backend you trust with credentials
    clock: $clock,
    safetyMarginSeconds: 60,
);

// or the whole stack in one call:
$gateway = PayPalGatewayFactory::withSharedCachedOAuth(
    credentials: $credentials,
    cache: $psr16Cache,
    client: $psr18Client,
    requestFactory: $psr17Factory,
    clock: $clock,
);
```

The stored TTL already subtracts the safety margin, so a cache hit is a token
PayPal still accepts even if the two clocks disagree by up to that margin.
Concurrent misses may exchange more than one token; every caller still gets a
valid one.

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

### Single purchase unit, single capture

The adapter supports one purchase unit per order and one capture per order. An
order carrying more is refused with `MalformedResponseException` instead of
being reported from its first element: a unit's amount becomes
`PaymentAttempt::$amount`, the figure reconciliation compares against the order
total, and quietly reporting the first of several would under-report the
payment. Orders this package creates always carry exactly one unit, so the
refusal only surfaces for orders built elsewhere or captured in parts.

### Order and capture status

PayPal marks an order `COMPLETED` as soon as it is captured, whatever became of
the capture: an eCheck still in review or a declined capture sits inside a
`COMPLETED` order. So a completed order — from `retrievePayment()` or a
`CHECKOUT.ORDER.COMPLETED` webhook — takes the state of its single capture, and
`rawStatus` carries that capture status:

| Status | `PaymentState` |
|---|---|
| order `PAYER_ACTION_REQUIRED` | `RequiresAction` |
| order `APPROVED` | `RequiresCapture` |
| order `VOIDED` | `Canceled` |
| order `COMPLETED`, capture `COMPLETED` / `PARTIALLY_REFUNDED` / `REFUNDED` | `Succeeded` |
| order `COMPLETED`, capture `PENDING` | `Processing` |
| order `COMPLETED`, capture `DECLINED` / `FAILED` | `Failed` (with `failure`) |
| order `COMPLETED` without a capture in the response or event | `Processing` |
| anything else | `Pending` |

A refunded capture is still a payment that succeeded; the refund is its own
resource.

Order create and capture send `Prefer: return=representation`. PayPal's default
(`return=minimal`) answers with the id, status and links only, without the
purchase unit, `create_time` or captures the adapter maps.

## Security

Credentials and OAuth tokens remain in headers. Durable events retain only
allow-listed scalar observations, never raw bodies, signatures or credentials.

Webhooks are accepted only after PayPal's verification endpoint returns
`SUCCESS`, and the body sent for verification is the body that was received,
byte for byte. That matters: decoding and re-encoding the JSON does not round
trip in PHP — non-ASCII gets escaped, an empty object becomes an empty array, a
trailing zero disappears — so a re-encoded document is neither the one PayPal
signed nor the one the mapper later acts on.

Access tokens live in memory only. `PayPalAccessToken` and `PayPalCredentials`
mark their inputs `#[\SensitiveParameter]`, which redacts stack traces, and
additionally hide the value from `__debugInfo()` and refuse `__serialize()` —
a dump or a cache write is how a credential usually escapes, and the attribute
does nothing there. The token is a private property; reach it through
`authentication()`, or `token()` when handing it to a cache.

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
