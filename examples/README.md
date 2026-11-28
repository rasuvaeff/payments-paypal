# Examples

| Script | Shows | Needs server? |
|---|---|---|
| `create-order.php` | `PayPalGateway::createPayment()` against an in-memory transport: the JSON body (HUF in whole forints), the generated `PayPal-Request-Id`, the mapped order and its approval link | No |

Run with `php examples/create-order.php` after `composer install`.
