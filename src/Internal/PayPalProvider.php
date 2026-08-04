<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Internal;

use Rasuvaeff\PaymentsContracts\PaymentProvider;

/** @internal */
final class PayPalProvider
{
    public static function get(): PaymentProvider
    {
        return new PaymentProvider(value: 'paypal');
    }

    private function __construct() {}
}
