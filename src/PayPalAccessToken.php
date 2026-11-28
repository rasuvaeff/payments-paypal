<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Rasuvaeff\Payments\AuthContext;

/**
 * A PayPal OAuth access token with the expiry PayPal reported for it. The
 * token is a credential: it belongs in memory and in the Authorization
 * header, never in logs, URLs or persisted payloads.
 *
 * @api
 */
final readonly class PayPalAccessToken
{
    private const int TOKEN_MAXIMUM_LENGTH = 4096;

    /**
     * Private on purpose: a bearer token is a credential, and a public
     * property puts it into `json_encode()` of the containing object and into
     * every object dump. Consumers need the expiry to schedule a refresh, not
     * the secret itself — {@see self::authentication()} carries it to where it
     * belongs, the Authorization header.
     *
     * @var non-empty-string
     */
    private string $token;

    public function __construct(
        #[\SensitiveParameter]
        string $token,
        public \DateTimeImmutable $expiresAt,
    ) {
        if ($token === '') {
            throw new \InvalidArgumentException('PayPal access token must not be empty');
        }

        if (strlen($token) > self::TOKEN_MAXIMUM_LENGTH) {
            throw new \InvalidArgumentException('PayPal access token must not exceed ' . self::TOKEN_MAXIMUM_LENGTH . ' bytes');
        }

        $this->token = $token;
    }

    public function authentication(): AuthContext
    {
        return AuthContext::bearer(token: $this->token);
    }

    /**
     * The raw token, for handing to a token cache.
     *
     * Prefer {@see self::authentication()} everywhere else: it puts the value
     * straight into the Authorization header without it passing through
     * application code that might log it.
     *
     * @return non-empty-string
     */
    public function token(): string
    {
        return $this->token;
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
            "\0" . self::class . "\0token" => '[REDACTED]',
            'expiresAt' => $this->expiresAt->format(\DateTimeInterface::ATOM),
        ];
    }

    public function __serialize(): array
    {
        throw new \LogicException('PayPalAccessToken must not be serialized');
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('PayPalAccessToken must not be unserialized');
    }

}
