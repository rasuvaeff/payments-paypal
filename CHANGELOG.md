# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Unreleased

No version of this package has been tagged yet; everything below ships in the
first release.

### Security

- Webhook verification forwards the received body byte for byte instead of a
  decode/re-encode round trip. PHP escapes non-ASCII, renders `{}` as `[]` and
  drops a trailing zero, so the verified document was not the received one —
  and not the one the mapper acts on either.
- A multi-unit order or an order with several captures is refused with
  `MalformedResponseException` instead of silently reporting the first element,
  which under-reported the authoritative amount reconciliation compares against
  the order.
- `PayPalCredentials` and `PayPalAccessToken` hide their secret from
  `__debugInfo()` and refuse serialization; the token is no longer a public
  property.

### Added

- `retrievePayment()` with a `capture` reference reads
  `/v2/payments/captures/{id}`, so a `PENDING` capture can be followed.
- `PaymentAttempt::$capturedAmount` (core 0.3): the capture's amount once
  completed, zero while pending, declined or failed.
- Webhooks `PAYMENT.CAPTURE.DECLINED` (Payments v2 name; `DENIED` kept),
  `PAYMENT.CAPTURE.REFUNDED` and `PAYMENT.CAPTURE.REVERSED`, the last two
  mapped to refund observations of the linked capture.
- The approval link is also read from `rel=payer-action`.

- `PayPalPsr16TokenProvider` (and `PayPalGatewayFactory::withSharedCachedOAuth()`)
  caches the access token in a PSR-16 cache, so the OAuth exchange is paid once
  per token lifetime under php-fpm — where the in-process
  `PayPalCachedTokenProvider` only ever caches within a single request.
  `psr/simple-cache` is a `suggest`, not a `require`: consumers who do not use
  that provider are not made to install it.
- PayPal Orders, captures, refunds, OAuth and webhook adapter.
- `PayPalAccessToken` (`->token()`, `->expiresAt`) and
  `PayPalExpiringAccessTokenProviderInterface`: the OAuth provider now reports
  the expiry PayPal returned, which is what makes caching possible.
- `PayPalCachedTokenProvider` — reuses a token until a configurable safety
  margin (default 60s) before its reported expiry instead of paying the OAuth
  round trip on every API call.
- `PayPalGatewayFactory::create()` / `::withCachedOAuth()` — the default
  gateway composition from PSR implementations; `withCachedOAuth` wraps the
  OAuth provider in the token cache.
- `PayPalWebhookProcessorFactory::create()` — the webhook pipeline (network
  verifier, validator, extractor, recognizer, mapper) in one call; the event
  store and acceptance mode stay application-owned.

### Changed

- **Breaking:** requires `rasuvaeff/payments` `^0.3`; PHP 8.3-8.6.

- **Breaking:** requires `rasuvaeff/payments` `^0.2` (was `^0.1`, which resolved only to 0.1.0) and `rasuvaeff/payments-testing` `^0.1.2`. Core 0.2 fences webhook claims: `WebhookEventStoreInterface::claim()` returns `?WebhookClaimToken` and `complete()`/`release()` take the token, so a worker whose lease was taken over can no longer release the new owner's live claim. The adapter's own code is unchanged; an application must implement its event store against the 0.2 interface (see the core README), and it can now install this adapter next to the current core.
- A refund's payment reference is taken from the response first and falls back
  to the request, matching the Stripe adapter.
- `PayPalOAuthTokenProvider` requires a PSR-20 clock and gained
  `accessToken(): PayPalAccessToken`; `expires_in` is validated (integer,
  non-negative) instead of being discarded.
- Provider comparisons now compare `PaymentProvider::value` strings instead of
  relying on PHP's loose object `!=`, which a strict-comparison rector rule
  would silently turn into an instance check.
- Mutation gate closed: the measured 56.7% MSI (165/291) was raised to 100%
  (307/307 killed) with exact-request, boundary-length, status-mapping,
  `Retry-After` parsing and JSON-nesting tests. Twenty provably equivalent
  mutants (fall-through catch returns, `[null, null]` destructuring, a
  `parse_url` backstop) are excluded with documented per-method ignores.
- Property testing moved from the frozen `rasuvaeff/property-testing` 2.x to
  `rasuvaeff/property-testing-testo`; `rasuvaeff/rector-named-literals` now
  gates named-literal arguments.

### Fixed

- `Money` is ISO 4217 minor units (core 0.3 contract): HUF and TWD are sent in
  whole units and an amount not divisible by 100 is refused before any request;
  `Money(100000, 'HUF')` went out as `"1000.00"`, which PayPal refuses
  (https://developer.paypal.com/reference/currency-codes/). A zero amount
  (`"0.00"`) no longer fails to decode.
- A `PayPal-Request-Id` longer than 108 characters is refused before any
  request instead of being answered 400 by PayPal.
- A value a core value object refuses is `MalformedResponseException`, not a
  bare `InvalidArgumentException` that made the webhook pipeline answer 503.
- A refund failure is recognized from an explicit list of Payments v2 refund
  issues instead of any code containing `REFUND`.
- `PayPalCredentials` refuses `:` in the client id (RFC 7617; the core's
  `AuthContext::basic()` refuses it too).
- `benchmarks/` is tracked: a clean clone failed the Unit suite with
  `File or directory not found`.
- The sandbox suite used a nonexistent PSR-18 client class and missed the
  token provider's clock; it now uses Guzzle, targets only the sandbox and
  skips without credentials.

- Order create and capture send `Prefer: return=representation`. PayPal's default is `return=minimal` — "id, status and HATEOAS links" (https://github.com/paypal/paypal-rest-api-specifications/blob/main/openapi/checkout_orders_v2.json, parameter `Prefer`; its `00_orders_create` example carries no `purchase_units`) — and the order mapper requires the purchase unit and `create_time`, so `createPayment()` raised `MalformedResponseException` after PayPal had created the order and the caller never got the approve link. Not verified against the live sandbox (the sandbox suite is broken, see the review).
- A `COMPLETED` order no longer maps to `Succeeded` regardless of its capture. PayPal's `order_status` has no pending or declined value — those live in `purchase_units[].payments.captures[].status` (https://github.com/paypal/paypal-rest-api-specifications/blob/main/openapi/checkout_orders_v2.json, schemas `order_status`/`capture_status`) — so an eCheck in review or a declined capture was reported as paid by both `retrievePayment()` and the `CHECKOUT.ORDER.COMPLETED` webhook. A completed order now takes the state of its single capture (`rawStatus` is the capture status, `failure` comes from the capture), a completed order showing no capture is `Processing`, and more than one capture raises `MalformedResponseException`. Capture status `FAILED` now maps to `Failed` and `REFUNDED`/`PARTIALLY_REFUNDED` to `Succeeded` (all three fell to `Pending`); without that a completed order whose capture was refunded would have read as unpaid. **Behaviour change** for consumers that relied on `COMPLETED` meaning `Succeeded`.
