# PayPal fixture set v1

Redacted deterministic PayPal Orders, capture, refund and webhook response vectors.
Identifiers and normalized expectations are compatibility surface for adapter tests.

`refund-minimal.json` is the `Prefer: return=minimal` answer of
`POST /v2/payments/captures/{id}/refund` — id, status and HATEOAS links only
(paypal-rest-api-specifications, `payments_payment_v2.json`, parameter
`Prefer`, default `return=minimal`).
