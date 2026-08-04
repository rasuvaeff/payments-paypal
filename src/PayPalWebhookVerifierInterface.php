<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Rasuvaeff\Payments\WebhookInput;

/**
 * @api
 */
interface PayPalWebhookVerifierInterface
{
    public function verify(WebhookInput $input): bool;
}
