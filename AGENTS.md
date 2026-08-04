# AGENTS.md — payments-paypal

Guidance for AI agents working on this package. Read before changing code.

## What this is

`rasuvaeff/payments-paypal` adapts PayPal Orders, captures, refunds and webhooks
to `Rasuvaeff\PaymentsContracts` without the PayPal SDK.

## Golden rules

1. **Verification is mandatory.** Never claim done without a fresh green `composer build`.
2. **No suppressions.** Fix Psalm findings at their source.
3. **Webhook verification is network-authoritative.** Never accept a webhook without a successful PayPal verification-endpoint response; raw bodies and credentials never cross the durable boundary.
4. **Preserve the public contract.** Update both README files, fixtures, examples and tests with API changes.

## Commands

No PHP/Composer on the host. Use `make build`, `make test`, `make mutation`,
`make psalm`, and `make release-check`; all run through Docker.

## Invariants & gotchas

- Order references use kind `order`; successful capture operations return kind `capture`; refunds require capture references.
- Amount conversion uses ISO currency exponents and integer minor units only.
- OAuth credentials and access tokens stay in authentication headers.
- `fixtures/v1/` is redacted, deterministic compatibility surface.
- `examples/` is public contract and must remain runnable.
- CI workflows are SHA-pinned, use least privileges and disable persisted checkout credentials.

## When you finish

Update `README.md`, `README.ru.md`, `llms.txt`, fixtures/examples as needed, then
run `composer build` in Docker and the package audit.
