<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

/**
 * A token provider that caches and can drop its token. The gateway and the
 * webhook verifier call `invalidate()` when PayPal answers 401, so a rotated
 * secret or a revoked token is replaced on the next call instead of being
 * replayed until its TTL runs out.
 *
 * @api
 */
interface PayPalInvalidatableAccessTokenProviderInterface extends PayPalAccessTokenProviderInterface
{
    public function invalidate(): void;
}
