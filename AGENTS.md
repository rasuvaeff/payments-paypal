# AGENTS.md — payments-paypal

Guidance for AI agents working on this package. Read before changing code.

## What this is

`rasuvaeff/payments-paypal` adapts PayPal Orders, captures, refunds and webhooks
to `Rasuvaeff\Payments` without the PayPal SDK.

## Golden rules

1. **Verification is mandatory.** Never claim done without a fresh green `composer build`.
2. **No suppressions.** Fix Psalm findings at their source.
3. **Webhook verification is network-authoritative.** Never accept a webhook without a successful PayPal verification-endpoint response; raw bodies and credentials never cross the durable boundary.
4. **Preserve the public contract.** Update both README files, fixtures, examples and tests with API changes.
- **CI steps live in [`rasuvaeff/ci`](https://github.com/rasuvaeff/ci).** The
  workflows here keep the jobs, their names and the PHP matrix, and call
  `rasuvaeff/ci/<action>@v1`. Fix a step there, not here. Job names are
  required checks and `release.yml` looks them up: do not rename them. Any
  other `uses:` must reference a 40-char commit SHA with a `# vN` comment.
  Verify with `zizmor --persona=auditor .github/`.

## Commands

No PHP/Composer on the host. Use `make build`, `make test`, `make mutation`,
`make psalm`, and `make release-check`; all run through Docker.

## Invariants & gotchas

- Every amount crosses `Internal\PayPalMoney`. `PayPalMoneyTest` checks it
  against `fixtures/currencies/paypal-amounts.json` (ISO 4217 + PayPal's
  currency-codes page copied as data): refresh that file from the sources,
  never from `src/`.
- Order references use kind `order`; successful capture operations return kind `capture`; refunds require capture references.
- **Verification sends the received bytes verbatim.** `PayPalApiWebhookVerifier`
  splices `$input->rawBody` into the verify request through
  `RawJsonRequestBuilderInterface::buildRawJson()`. Never rebuild that field
  from a decoded array: PHP escapes non-ASCII, renders `{}` as `[]` and drops a
  trailing zero, so the attested document stops being the received one — and
  the validator and mapper decode `rawBody` separately, so the attested and the
  acted-upon documents would diverge.
- **One purchase unit, one capture.** More than one throws
  `MalformedResponseException`. A unit's amount becomes `PaymentAttempt::$amount`
  — the figure reconciliation compares against the order — so silently reading
  the first of several under-reports the payment. Never restore a `[0]` fallback.
- **Secret carriers redact dumps.** `PayPalCredentials` and `PayPalAccessToken`
  define `__debugInfo()` (keys are the mangled private-property names
  `"\0" . self::class . "\0prop"`, so Symfony VarDumper replaces the value
  instead of showing it beside the mask) and refuse `__serialize()`; the token is private,
  reachable via `authentication()` or `token()`. Keep it that way — a public
  property lands in `json_encode()` of the containing object.
- **`psr/simple-cache` is a `suggest`, not a `require`.** Only
  `PayPalPsr16TokenProvider` needs it, so consumers who never cache a token
  across processes are not made to install it. `Psr\SimpleCache\CacheInterface`
  is therefore whitelisted in `composer-require-checker.json`; the class still
  loads without the package because PHP resolves property and parameter types
  lazily. If you add another optional integration, follow the same three steps
  (`suggest` + `require-dev` + symbol whitelist) and re-check that the package
  loads with the dependency absent.
- **`PayPalCachedTokenProvider` is in-process.** Under php-fpm it caches within
  one request only; `PayPalPsr16TokenProvider` is the cross-process variant.
  Do not describe either as saving the OAuth round trip per token lifetime
  without naming the runtime that makes it true.
- Amount conversion uses ISO currency exponents and integer minor units only,
  all in `Internal\PayPalMoney`; HUF/TWD are whole units at PayPal (divisible by
  100, sent `/100`). A new currency rule goes there and into the README table.
- `PayPal-Request-Id` is capped at 108 characters on Orders v2 calls (order
  create and capture) before any request, including the token call; refund
  (Payments v2) allows 10000, above the core's 255.
- Mapper entry points run through `PayPalResponseMapper::guard()`, which turns
  value-object `InvalidArgumentException` into `MalformedResponseException`;
  anything else escaping a webhook mapper is answered 503 and redelivered forever.
- OAuth credentials and access tokens stay in authentication headers.
- `fixtures/v1/` is redacted, deterministic compatibility surface.
- `examples/` is public contract and must remain runnable.
- CI workflows are SHA-pinned, use least privileges and disable persisted checkout credentials.

## Before the first tag

The first release is 0.1.0; the release PR renames `## Unreleased` to
`## 0.1.0 — date`. Order matters:

- `rasuvaeff/payments` 0.3.0 and `rasuvaeff/payments-testing` 0.2.0 must be on
  Packagist first. `composer.json` requires `^0.3` / `^0.2`; until they are
  published every CI job fails at `composer install`, and the tag goes only on
  a green CI. Locally the branches are consumed through a path-repository
  overlay (`COMPOSER=composer.local.json`, git-excluded).
- One `composer test:integration` run against the sandbox through every step
  (create → approve → capture → refund → recorded webhook delivery); record a
  real `PAYMENT.CAPTURE.REVERSED` delivery into `fixtures/v1/` if one can be
  produced (its resource shape is unverified).

## When you finish

Update `README.md`, `README.ru.md`, `llms.txt`, fixtures/examples as needed, then
run `composer build` in Docker and the package audit.
