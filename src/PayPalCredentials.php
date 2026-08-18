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

    /**
     * Keeps the secret out of `var_dump()`, debuggers and error-page dumpers.
     *
     * `#[\SensitiveParameter]` only redacts stack traces; it does nothing for a
     * dump of the object itself, which is how a credential most often reaches a
     * log or an error report.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['clientId' => '[REDACTED]', 'clientSecret' => '[REDACTED]'];
    }

    public function __serialize(): array
    {
        throw new \LogicException('PayPalCredentials must not be serialized');
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('PayPalCredentials must not be unserialized');
    }

}
