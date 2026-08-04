<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Rasuvaeff\Payments\AuthContext;

/**
 * @api
 */
final readonly class PayPalCredentials
{
    /** @var non-empty-string */
    private string $clientId;
    /** @var non-empty-string */
    private string $clientSecret;

    public function __construct(
        #[\SensitiveParameter]
        string $clientId,
        #[\SensitiveParameter]
        string $clientSecret,
    ) {
        $this->clientId = $this->token(value: $clientId, name: 'PayPal client id');
        $this->clientSecret = $this->token(value: $clientSecret, name: 'PayPal client secret');
    }

    public function authentication(): AuthContext
    {
        return AuthContext::basic(username: $this->clientId, password: $this->clientSecret);
    }

    /** @return non-empty-string */
    private function token(string $value, string $name): string
    {
        if ($value === '' || strlen($value) > 512 || preg_match('/[\x00-\x20\x7F]/', $value) === 1) {
            throw new \InvalidArgumentException($name . ' must be a non-empty token of at most 512 bytes');
        }

        return $value;
    }
}
