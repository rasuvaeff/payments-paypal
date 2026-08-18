<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

/**
 * A token provider that can also report when its token expires, which is what
 * makes caching possible: {@see PayPalCachedTokenProvider} needs the expiry to
 * decide whether the cached token is still safe to reuse.
 *
 * @api
 */
interface PayPalExpiringAccessTokenProviderInterface extends PayPalAccessTokenProviderInterface
{
    public function accessToken(): PayPalAccessToken;
}
