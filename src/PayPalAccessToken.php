<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Rasuvaeff\Payments\AuthContext;
use Rasuvaeff\Payments\Internal\Assert;

/**
 * A PayPal OAuth access token with the expiry PayPal reported for it. The
 * token is a credential: it belongs in memory and in the Authorization
 * header, never in logs, URLs or persisted payloads.
 *
 * @api
 */
final readonly class PayPalAccessToken
{
    /** @var non-empty-string */
    public string $token;

    public function __construct(
        #[\SensitiveParameter]
        string $token,
        public \DateTimeImmutable $expiresAt,
    ) {
        Assert::nonEmpty(value: $token, name: 'PayPal access token', maximumLength: 4096);

        $this->token = $token;
    }

    public function authentication(): AuthContext
    {
        return AuthContext::bearer(token: $this->token);
    }
}
