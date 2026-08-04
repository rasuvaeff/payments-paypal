<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Rasuvaeff\Payments\AuthContext;
use Rasuvaeff\PaymentsPayPal\PayPalAccessTokenProviderInterface;

final readonly class FixedTokenProvider implements PayPalAccessTokenProviderInterface
{
    #[\Override]
    public function authentication(): AuthContext
    {
        return AuthContext::bearer(token: 'test-access-token');
    }
}
