<?php

declare(strict_types=1);

use Rasuvaeff\PaymentsContracts\CreatePaymentRequest;
use Rasuvaeff\PaymentsContracts\Money;
use Rasuvaeff\PaymentsContracts\OperationId;
use Rasuvaeff\PaymentsContracts\PaymentMethodReference;

require dirname(__DIR__) . '/vendor/autoload.php';

$request = new CreatePaymentRequest(
    operationId: new OperationId(value: 'checkout-1001'),
    amount: new Money(minorUnits: 2599, currency: 'USD'),
    paymentMethod: new PaymentMethodReference(id: 'paypal', kind: 'paypal'),
    idempotencyKey: 'checkout-1001-paypal-1',
);

print_r($request);
