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

For production webhooks compose `PayPalApiWebhookVerifier`,
`PayPalWebhookValidator`, the event type extractor/recognizer and payload mapper
with the core `WebhookProcessor`.

## Security

Credentials and OAuth tokens remain in headers. Webhooks are accepted only after
PayPal's verification endpoint returns `SUCCESS`. Durable events retain only
allow-listed scalar observations, never raw bodies, signatures or credentials.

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
