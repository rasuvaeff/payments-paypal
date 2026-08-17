<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Psr\Http\Message\ResponseInterface;
use Rasuvaeff\Payments\ForbiddenException;
use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\NotFoundException;
use Rasuvaeff\Payments\PaymentException;
use Rasuvaeff\Payments\ProviderDeclinedException;
use Rasuvaeff\Payments\RateLimitedException;
use Rasuvaeff\Payments\RefundFailedException;
use Rasuvaeff\Payments\ResponseDecoderInterface;
use Rasuvaeff\Payments\ServerException;
use Rasuvaeff\Payments\UnauthorizedException;

/**
 * Decodes PayPal's `name/message/debug_id/details` error envelope.
 *
 * @api
 */
final readonly class PayPalResponseDecoder implements ResponseDecoderInterface
{
    private const int HTTP_SUCCESS_MINIMUM = 200;
    private const int HTTP_SUCCESS_MAXIMUM = 299;

    /** @return array<string, mixed> */
    #[\Override]
    public function decode(ResponseInterface $response): array
    {
        $payload = $this->payload(response: $response);
        $status = $response->getStatusCode();

        if ($status >= self::HTTP_SUCCESS_MINIMUM && $status <= self::HTTP_SUCCESS_MAXIMUM) {
            return $payload;
        }

        throw $this->exception(response: $response, payload: $payload);
    }

    /** @return array<string, mixed> */
    private function payload(ResponseInterface $response): array
    {
        try {
            $decoded = json_decode($response->getBody()->getContents(), associative: false, depth: 512, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new MalformedResponseException('PayPal response is not valid JSON', previous: $exception);
        }

        if (!$decoded instanceof \stdClass) {
            throw new MalformedResponseException('PayPal response must be a JSON object');
        }

        return get_object_vars($decoded);
    }

    /** @param array<string, mixed> $payload */
    private function exception(ResponseInterface $response, array $payload): PaymentException
    {
        $status = $response->getStatusCode();
        $name = $this->optionalString(payload: $payload, key: 'name');
        $message = $this->optionalString(payload: $payload, key: 'message') ?? 'PayPal request failed';
        [$issue, $parameter] = $this->firstDetail(payload: $payload);
        /** @var array<string, scalar|null> $details */
        $details = [];
        $debugId = $this->optionalString(payload: $payload, key: 'debug_id');

        if ($debugId !== null) {
            $details['debug_id'] = $debugId;
        }
        if ($issue !== null) {
            $details['issue'] = $issue;
        }

        $retryAfter = trim($response->getHeaderLine('Retry-After'));
        if (preg_match('/^[0-9]+\z/', $retryAfter) === 1) {
            $parsed = filter_var($retryAfter, FILTER_VALIDATE_INT);
            if (is_int($parsed) && $parsed >= 0) {
                $details['retry_after'] = $parsed;
            }
        }

        $code = $issue ?? $name;
        $exceptionClass = match (true) {
            $status === 401 => UnauthorizedException::class,
            $status === 403 => ForbiddenException::class,
            $status === 404 => NotFoundException::class,
            $status === 429 => RateLimitedException::class,
            $status >= 500 => ServerException::class,
            $issue !== null && in_array($issue, ['INSTRUMENT_DECLINED', 'PAYER_CANNOT_PAY', 'PAYMENT_DENIED', 'TRANSACTION_REFUSED'], strict: true) => ProviderDeclinedException::class,
            $code !== null && str_contains($code, 'REFUND') => RefundFailedException::class,
            default => PaymentException::class,
        };

        return new $exceptionClass(
            message: $message,
            providerCode: $code,
            providerType: $name,
            providerParameter: $parameter,
            details: $details,
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{?string, ?string}
     */
    private function firstDetail(array $payload): array
    {
        $details = $payload['details'] ?? null;
        if (!is_array($details) || !array_is_list($details)) {
            return [null, null];
        }

        foreach ($details as $detail) {
            if (!$detail instanceof \stdClass) {
                continue;
            }
            $values = get_object_vars($detail);

            return [
                $this->optionalString(payload: $values, key: 'issue'),
                $this->optionalString(payload: $values, key: 'field'),
            ];
        }

        return [null, null];
    }

    /** @param array<string, mixed> $payload */
    private function optionalString(array $payload, string $key): ?string
    {
        return isset($payload[$key]) && is_string($payload[$key]) && trim($payload[$key]) !== '' ? $payload[$key] : null;
    }
}
