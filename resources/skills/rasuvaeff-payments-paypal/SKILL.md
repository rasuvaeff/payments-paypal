---
name: rasuvaeff-payments-paypal
description: >-
  PayPal Orders v2 / Payments v2 adapter for rasuvaeff/payments — PayPalGateway
  (create order, capture, retrieve order/capture, refunds), OAuth token
  providers (cached, PSR-16), PayPalCredentials, webhooks verified through
  verify-webhook-signature (PayPalApiWebhookVerifier, header caps, raw bytes),
  HUF/TWD whole units, PayPal-Request-Id limits, capturedAmount and the
  COMPLETED-order mapping. Use when writing, reviewing or debugging PayPal
  payment code in a project that has this package installed.
---

# rasuvaeff/payments-paypal

PayPal adapter for the framework-free `rasuvaeff/payments` core, namespace
`Rasuvaeff\PaymentsPayPal\`. The full API reference is the package's
`llms.txt`; this skill is the set of rules that keep money right.

## Safety rules — verify these on every change

1. **Money is ISO 4217 minor units, always.** The adapter writes PayPal's
   decimal `value` without floats; HUF and TWD are whole units at PayPal, so an
   amount not divisible by 100 throws before any request.
2. **A COMPLETED order is not "paid" by itself.** Its state comes from its
   single capture: COMPLETED/PARTIALLY_REFUNDED/REFUNDED → `Succeeded`, PENDING
   → `Processing`, DECLINED/FAILED → `Failed`, no capture shown →
   `Processing`. Only one purchase unit and one capture per order are
   supported; more throw `MalformedResponseException`.
3. **`capturedAmount` is gross:** refunds never reduce it; PENDING and
   uncaptured orders report 0; `null` means the response did not say.
4. **Idempotency.** `PayPal-Request-Id` is the request's `idempotencyKey`:
   ≤108 characters on Orders v2 create/capture (longer throws before any
   request), any core key on refunds. `409 PREVIOUS_REQUEST_IN_PROGRESS` is
   `IdempotencyConflictException`: wait and retry with the SAME key (within
   6 hours) — a new key repeats the refund.
5. **Full representations.** Create, capture and refund send
   `Prefer: return=representation`; a minimal refund answer is followed by one
   GET. Do not remove the header: the minimal answer lacks amounts.
6. **Webhooks:** production uses `PayPalApiWebhookVerifier` with the exact raw
   body forwarded verbatim; headers over the verify-webhook-signature caps are
   refused locally; `webhook_id` must match PayPal's pattern. Replay protection
   rests on the event store (keep event ids ≥ 3 days).
7. **Secrets stay in memory.** `PayPalCredentials` and `PayPalAccessToken`
   redact `__debugInfo()` and refuse serialization; never log or persist
   tokens. `CreateRefundRequest::$reason` is shown to the buyer.

Tests: use `rasuvaeff/payments-testing` fakes and contract assertions; the
sandbox suite runs step by step only with PayPal sandbox credentials set.
