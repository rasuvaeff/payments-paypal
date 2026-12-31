<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Rasuvaeff\Payments\RawJsonRequestBuilderInterface;
use Rasuvaeff\Payments\ResponseDecoderInterface;
use Rasuvaeff\Payments\TransportInterface;
use Rasuvaeff\Payments\UnauthorizedException;
use Rasuvaeff\Payments\WebhookInput;

/**
 * Verifies PayPal transmissions through the official verification endpoint.
 *
 * The received body is forwarded byte for byte. A webhook signature attests
 * exactly the bytes that were signed, so the document sent for verification
 * must be the document that arrived: decoding and re-encoding it does not
 * round-trip in PHP — non-ASCII gets escaped, an empty JSON object becomes an
 * empty array, a trailing zero disappears — and it would also mean attesting
 * one representation while {@see PayPalWebhookValidator} and the payload
 * mapper act on another.
 *
 * @api
 */
final readonly class PayPalApiWebhookVerifier implements PayPalWebhookVerifierInterface
{
    /**
     * maxLength of the verify-webhook-signature field each header becomes
     * (paypal-rest-api-specifications, notifications_webhooks_v1.json:
     * auth_algo, cert_url, transmission_id, transmission_sig,
     * transmission_time). A longer header can never verify, so it is refused
     * here — no token exchange, no request. Bytes, not characters: genuine
     * values are ASCII, where the two agree.
     */
    private const array HEADER_MAX_LENGTHS = [
        'PayPal-Auth-Algo' => 100,
        'PayPal-Cert-Url' => 500,
        'PayPal-Transmission-Id' => 50,
        'PayPal-Transmission-Sig' => 500,
        'PayPal-Transmission-Time' => 100,
    ];

    /** @var non-empty-string */
    private string $webhookId;

    public function __construct(
        string $webhookId,
        private PayPalAccessTokenProviderInterface $accessTokenProvider,
        private TransportInterface $transport,
        private RawJsonRequestBuilderInterface $requestBuilder,
        private ResponseDecoderInterface $responseDecoder,
        private PayPalGatewayConfig $config = new PayPalGatewayConfig(),
    ) {
        // verify-webhook-signature takes `^[a-zA-Z0-9]+$`, at most 50
        // characters (paypal-rest-api-specifications,
        // notifications_webhooks_v1.json); anything else would be refused on
        // every delivery instead of once, here.
        if ($webhookId === '' || preg_match('/^[A-Za-z0-9]{1,50}\z/', $webhookId) !== 1) {
            throw new \InvalidArgumentException('PayPal webhook id has invalid format');
        }
        $this->webhookId = $webhookId;
    }

    #[\Override]
    public function verify(WebhookInput $input): bool
    {
        if ($input->provider->value !== 'paypal') {
            return false;
        }
        $headers = [];
        foreach (self::HEADER_MAX_LENGTHS as $name => $maxLength) {
            $values = $input->header(name: $name);
            if (count($values) !== 1 || $values[0] === '' || strlen($values[0]) > $maxLength) {
                return false;
            }
            $headers[$name] = $values[0];
        }

        try {
            $event = json_decode($input->rawBody, associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        if (!is_array($event) || array_is_list($event)) {
            return false;
        }

        try {
            $body = $this->verificationBody(headers: $headers, rawEvent: $input->rawBody);
        } catch (\JsonException) {
            return false;
        }
        $request = $this->requestBuilder->buildRawJson(
            method: 'POST',
            uri: $this->config->apiBaseUri . '/v1/notifications/verify-webhook-signature',
            body: $body,
            auth: $this->accessTokenProvider->authentication(),
        );

        try {
            $payload = $this->responseDecoder->decode(response: $this->transport->send(request: $request));
        } catch (UnauthorizedException $exception) {
            if ($this->accessTokenProvider instanceof PayPalInvalidatableAccessTokenProviderInterface) {
                try {
                    $this->accessTokenProvider->invalidate();
                } catch (\Throwable) {
                    // The caller has to learn about the 401; a token that stays cached costs one more of them.
                }
            }

            throw $exception;
        }

        return ($payload['verification_status'] ?? null) === 'SUCCESS';
    }

    /**
     * Assembles the verification request around the untouched event bytes.
     *
     * Only the surrounding fields — our own header values and webhook id — go
     * through `json_encode`; `webhook_event` is spliced in exactly as received.
     *
     * @param array<string, string> $headers
     * @return non-empty-string
     * @throws \JsonException
     */
    private function verificationBody(array $headers, string $rawEvent): string
    {
        $fields = [
            'auth_algo' => $headers['PayPal-Auth-Algo'],
            'cert_url' => $headers['PayPal-Cert-Url'],
            'transmission_id' => $headers['PayPal-Transmission-Id'],
            'transmission_sig' => $headers['PayPal-Transmission-Sig'],
            'transmission_time' => $headers['PayPal-Transmission-Time'],
            'webhook_id' => $this->webhookId,
        ];
        $parts = [];

        foreach ($fields as $name => $value) {
            $parts[] = json_encode($name, JSON_THROW_ON_ERROR) . ':' . json_encode($value, JSON_THROW_ON_ERROR);
        }

        $parts[] = '"webhook_event":' . $rawEvent;

        return '{' . implode(',', $parts) . '}';
    }
}
