<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Rasuvaeff\Payments\AuthContext;

/**
 * @api
 */
interface PayPalAccessTokenProviderInterface
{
    public function authentication(): AuthContext;
}
