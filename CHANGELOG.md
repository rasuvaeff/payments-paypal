# Changelog

## Unreleased

### Added

- PayPal Orders, captures, refunds, OAuth and webhook adapter.

### Changed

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
