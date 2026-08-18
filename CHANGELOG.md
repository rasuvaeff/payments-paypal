# Changelog

## Unreleased

### Added

- PayPal Orders, captures, refunds, OAuth and webhook adapter.
- `PayPalAccessToken` (`->token`, `->expiresAt`) and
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
