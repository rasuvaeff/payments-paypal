# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 0.4.2 — 2026-12-31

- **Fixed:** a cache failure while a revoked token is dropped no longer replaces the `UnauthorizedException` of the gateway and the webhook verifier (#17).
- **Fixed:** when PayPal answers a refund minimally and the read that follows fails, the exception is a `TransportException` with the refund id in `details['refund_id']` and the cause as its previous one. It used to be the exception of the read, for example `NotFoundException`, which looked like a refund that was not made (#17).
- **Changed:** an unavailable PSR-16 cache no longer stops the calls: `PayPalPsr16TokenProvider` treats a failed read as a miss and ignores a failed write, so every call exchanges a token until the cache is back (#17).

## 0.4.1 — 2026-12-31

- **Fixed:** a connection lost while the response body was being read escaped `PayPalResponseDecoder` as a bare `\RuntimeException` instead of a `PaymentException`. A client that hands the response out before its body has arrived can fail there, after the transport has returned. An error answer now keeps the exception of its status (a 503 stays a `ServerException`); a 2xx answer becomes a `TransportException`, because the operation may have happened: repeat it with the same idempotency key (#15).

## 0.4.0 — 2026-12-05

- **Fixed:** gateways with different credentials no longer share one access token through a common PSR-16 cache (#9). `PayPalGatewayFactory::withSharedCachedOAuth()` stored the token under one constant key whatever the credentials, so with two merchant accounts — or sandbox and live — on one cache the second gateway read the first one's token and created orders on the other account; sandbox and live alternated between 401 and invalidation. Without a `cacheKey` the factory now derives the key from the client id and the API base URI (`rasuvaeff.payments.paypal.access-token.` plus the new `PayPalCredentials::fingerprint()`, 16 hex characters of SHA-256). **Behaviour change:** the `$cacheKey` parameter is `?string` and defaults to `null` instead of `PayPalPsr16TokenProvider::DEFAULT_CACHE_KEY`; after the upgrade a deployment that relied on the default exchanges one new token, and the entry under the old key expires on its own. A key passed explicitly is used unchanged. `PayPalPsr16TokenProvider` built by hand keeps its constant default; its docblock, the README and `llms.txt` now state that the key must differ per client id and environment.
- **Added:** `CreatePaymentRequest::$returnUrl` and `$cancelUrl` (rasuvaeff/payments 0.5) are sent as `payment_source.paypal.experience_context.return_url` and `cancel_url`, each only when given (#10). The order was created without them while the adapter answered with a `RedirectToUrl`, so after approving the buyer had no address of the shop to return to. A request without either URL is sent exactly as before, with no `payment_source`. Not yet run against the live sandbox: the unit tests pin the request body only.
- **Added:** `PayPalCredentials::fingerprint(string $scope = '')`.
- **Dependencies:** `rasuvaeff/payments` ^0.4 → ^0.5 and `rasuvaeff/payments-testing` ^0.3 → ^0.4 in development.
- **Docs:** a "Buyer approval and return" section (what to do when the buyer comes back: retrieve, capture with a stored key, keep the capture reference; a new order is `Pending` or `RequiresAction` with the approval link in `nextAction`; an abandoned order needs the application's own expiry) and a "What this adapter does not cover" section (request fields that are not sent, items and payer details, fees, vault, subscriptions, disputes, partner headers, local signature verification). The Security section said access tokens live in memory only, which `PayPalPsr16TokenProvider` contradicts.

## 0.3.0 — 2026-12-04

- **Dependencies:** `rasuvaeff/payments` ^0.3 → ^0.4 (and `rasuvaeff/payments-testing` ^0.2 → ^0.3 in development). payments 0.4.0 answers a webhook event another attempt is still processing with 503 instead of a replay 204 (rasuvaeff/payments#22); an application's `WebhookEventStoreInterface` must now return `WebhookClaimState::Completed` or `WebhookClaimState::InFlight` from `claim()` instead of `null`. No adapter code changes.

## 0.2.1 — 2026-11-29

- **Fixed:** `PayPalResponseDecoder::decode()` had two docblocks around `#[\Override]`, which left the `@return` type detached from the method; they are merged. No behaviour change.

## 0.2.0 — 2026-11-29

Review 2026-11-28 pass 3 fixes (#2).

- **Breaking:** `PayPalResponseDecoder::decode()` decides by status before reading the body, as the core `JsonResponseDecoder` does. A non-2xx answer whose body is not a JSON object — the HTML or empty page a load balancer, CDN or WAF serves during an outage — now raises the status exception (`ServerException` and friends) instead of `MalformedResponseException`, so a retry policy built on the core taxonomy no longer treats a transient outage as permanent. A 2xx answer still must be a JSON object.
- **Fixed:** the decoder rewinds a seekable body stream before reading it, so a logging middleware that already consumed the body no longer turns every answer into "not valid JSON".
- **Fixed:** the provider error text carried into the exception (`message`, `name`, `issue`, `field`, `debug_id`) is capped at 1024 bytes and cut back to a valid UTF-8 boundary, as the core decoder caps its own provider messages.
- **Fixed:** `PayPalResponseMapper::requestInfo()` maps a refusal of the core `ProviderRequestInfo` (an over-long `PayPal-Debug-Id`) to `MalformedResponseException` instead of leaking the raw `InvalidArgumentException` (adapter contract: VO errors in a mapper become the terminal malformed exception).
- **Fixed:** style: exception messages in `PayPalGateway` use single quotes; the inline `\Rasuvaeff\Payments\PaymentMethodReference` is imported.

## 0.1.0 — 2026-11-28

Initial release. Requires PHP 8.3-8.6 and `rasuvaeff/payments` `^0.3`; the
contract suite comes from `rasuvaeff/payments-testing` `^0.2` (dev).

### Added

- `PayPalGateway`: Orders v2 create (automatic capture), retrieve and capture;
  Payments v2 capture retrieval (`retrievePayment()` with a `capture`
  reference, so a `PENDING` capture can be followed), full and partial refunds
  and refund retrieval. The approval link is read from `rel=approve` or
  `rel=payer-action`.
- `PaymentAttempt::$capturedAmount`, the gross captured amount: a capture
  `COMPLETED`, `PARTIALLY_REFUNDED` or `REFUNDED` counts its amount (refunds
  never reduce it, as Stripe's `amount_received`), `PENDING`, `DECLINED` and
  `FAILED` count zero, and `null` means the response does not say.
- OAuth: `PayPalOAuthTokenProvider` (reports the expiry PayPal returned as
  `PayPalAccessToken::$expiresAt`), `PayPalCachedTokenProvider` (in-process,
  refreshes a configurable safety margin before expiry) and
  `PayPalPsr16TokenProvider` (shares one token through a PSR-16 cache under
  php-fpm; `psr/simple-cache` is a `suggest`). Both caches implement
  `PayPalInvalidatableAccessTokenProviderInterface`: on a 401 the gateway and
  the webhook verifier drop the cached token and rethrow without retrying.
- Network-verified webhooks: `PayPalApiWebhookVerifier`,
  `PayPalWebhookValidator`, event type extractor, recognizer and payload
  mapper for `CHECKOUT.ORDER.APPROVED`, `CHECKOUT.ORDER.COMPLETED`,
  `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.PENDING`,
  `PAYMENT.CAPTURE.DECLINED` (and the v1 `DENIED`), `PAYMENT.CAPTURE.REFUNDED`,
  `PAYMENT.CAPTURE.REVERSED`, `PAYMENT.REFUND.PENDING` and
  `PAYMENT.REFUND.FAILED`; the refund events map to refund observations of the
  linked capture. An opt-in `maximumTransmissionAgeSeconds` window refuses a
  stale `PayPal-Transmission-Time` before the verification call.
- `PayPalGatewayFactory::create()`, `::withCachedOAuth()`,
  `::withSharedCachedOAuth()` and `PayPalWebhookProcessorFactory::create()`:
  the default compositions from PSR implementations; the event store and
  acceptance mode stay application-owned.
- Versioned redacted fixtures (`fixtures/v1/`), the `payments-testing`
  contract assertions, property tests and a sandbox suite (create, approve,
  capture, refund, webhook verification) that skips each step without its
  sandbox inputs.

### Behaviour worth knowing

- `Money` is ISO 4217 minor units (core contract). HUF and TWD are sent in
  whole units and an amount not divisible by 100 is refused before any
  request (https://developer.paypal.com/reference/currency-codes/).
- Order create, order capture and capture refund send
  `Prefer: return=representation`; PayPal's default `return=minimal` carries
  only the id, status and links. A refund answered minimally anyway is read
  once by id instead of failing after the money moved.
- A `COMPLETED` order takes the state of its single capture: PayPal's
  `order_status` has no pending or declined value, so an eCheck in review or a
  declined capture inside a completed order is not reported as paid. Capture
  `REFUNDED`/`PARTIALLY_REFUNDED` is `Succeeded`, `FAILED` is `Failed`.
- A multi-unit order or an order with several captures is refused with
  `MalformedResponseException` instead of being reported from its first
  element.
- A `PayPal-Request-Id` longer than 108 characters is refused before an
  Orders v2 request (order create, capture); a refund (Payments v2, up to
  10000) takes any core key.
- A `409` with issue `PREVIOUS_REQUEST_IN_PROGRESS` (Payments v2: an earlier
  call on the same resource, usually the same `PayPal-Request-Id`, is still
  being processed) raises the core's `IdempotencyConflictException` with that
  `providerCode`, the retry-later-with-the-same-key case, as Stripe's
  `idempotency_key_in_use` in the core. Matched by the issue alone: an
  Orders v2 `409` without it is a state conflict and stays a plain
  `PaymentException`.
- A refund's payment reference is taken from the response first and falls
  back to the request.
- A value a core value object refuses is `MalformedResponseException`, so the
  webhook pipeline rejects it terminally instead of answering 503. A refund
  failure is recognized from an explicit list of Payments v2 refund issues.

### Security

- `PayPalApiWebhookVerifier` refuses a delivery whose transmission header is
  longer than the field it fills in `verify-webhook-signature` accepts
  (`notifications_webhooks_v1.json`: `auth_algo` 100, `cert_url` 500,
  `transmission_id` 50, `transmission_sig` 500, `transmission_time` 100)
  without fetching a token or sending a request; it accepted up to 4096 bytes
  and spent an outbound call on a delivery PayPal could only refuse.
- Webhook verification forwards the received body byte for byte: PHP's JSON
  decode/re-encode escapes non-ASCII, renders `{}` as `[]` and drops a trailing
  zero, so a re-encoded document is not the one PayPal signed.
- `PayPalCredentials` and `PayPalAccessToken` hide their secret from
  `__debugInfo()` and refuse serialization. `__debugInfo()` returns the private
  properties under their mangled names, so Symfony VarDumper (`dump()`/`dd()`,
  which overlays it on an `(array)` cast) shows the redacted value in place of
  the real one instead of beside it (checked with var-dumper 8.2); `PayPalCredentials` refuses `:` in
  the client id (RFC 7617).
