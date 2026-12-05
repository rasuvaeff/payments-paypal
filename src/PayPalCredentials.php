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

        // RFC 7617: the server splits user-id:password at the first colon, so
        // a colon in the id would move its tail into the secret. The core's
        // AuthContext::basic() refuses it too; refusing here names the field
        // when the credentials are built, not on the first token request.
        if (str_contains($clientId, ':')) {
            throw new \InvalidArgumentException('PayPal client id must not contain ":"');
        }
        $this->clientSecret = $this->token(value: $clientSecret, name: 'PayPal client secret');
    }

    public function authentication(): AuthContext
    {
        return AuthContext::basic(username: $this->clientId, password: $this->clientSecret);
    }

    /**
     * A stable tag for these credentials within a scope: 16 hex characters
     * of SHA-256 over the client id and the scope. It tells one client id
     * from another — and, with the API base URI as the scope, sandbox from
     * live — without carrying either value, which is what a shared cache key
     * needs.
     *
     * @return non-empty-string
     */
    public function fingerprint(string $scope = ''): string
    {
        return substr(hash('sha256', $this->clientId . "\n" . $scope), 0, 16);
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
     * Keeps the secret out of `var_dump()`, `print_r()`, Symfony VarDumper
     * (`dump()`, `dd()`) and other error-page dumpers.
     *
     * `#[\SensitiveParameter]` only redacts stack traces; it does nothing for a
     * dump of the object itself, which is how a credential most often reaches a
     * log or an error report. A private property's key is its mangled name
     * (`"\0" . class . "\0" . property`), the one an `(array)` cast produces:
     * VarDumper reads the object through that cast and overlays
     * `__debugInfo()` on it, so a matching key replaces the value, while a
     * plain key would be shown beside the unredacted one.
     *
     * @return array<non-empty-string, string>
     */
    public function __debugInfo(): array
    {
        return [
            "\0" . self::class . "\0clientId" => '[REDACTED]',
            "\0" . self::class . "\0clientSecret" => '[REDACTED]',
        ];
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
