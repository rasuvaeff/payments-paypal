<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Rasuvaeff\Payments\RequestBuilderInterface;
use Rasuvaeff\Payments\ResponseDecoderInterface;
use Rasuvaeff\Payments\TransportInterface;
use Rasuvaeff\Payments\WebhookInput;

/**
 * Verifies PayPal transmissions through the official verification endpoint.
 *
 * @api
 */
final readonly class PayPalApiWebhookVerifier implements PayPalWebhookVerifierInterface
{
    /** @var non-empty-string */
    private string $webhookId;

    public function __construct(
        string $webhookId,
        private PayPalAccessTokenProviderInterface $accessTokenProvider,
        private TransportInterface $transport,
        private RequestBuilderInterface $requestBuilder,
        private ResponseDecoderInterface $responseDecoder,
        private PayPalGatewayConfig $config = new PayPalGatewayConfig(),
    ) {
        if ($webhookId === '' || strlen($webhookId) > 255 || preg_match('/^[A-Za-z0-9_-]+\z/', $webhookId) !== 1) {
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
        foreach (['PayPal-Auth-Algo', 'PayPal-Cert-Url', 'PayPal-Transmission-Id', 'PayPal-Transmission-Sig', 'PayPal-Transmission-Time'] as $name) {
            $values = $input->header(name: $name);
            if (count($values) !== 1 || $values[0] === '' || strlen($values[0]) > 4096) {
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
        $request = $this->requestBuilder->build(
            method: 'POST',
            uri: $this->config->apiBaseUri . '/v1/notifications/verify-webhook-signature',
            data: [
                'auth_algo' => $headers['PayPal-Auth-Algo'],
                'cert_url' => $headers['PayPal-Cert-Url'],
                'transmission_id' => $headers['PayPal-Transmission-Id'],
                'transmission_sig' => $headers['PayPal-Transmission-Sig'],
                'transmission_time' => $headers['PayPal-Transmission-Time'],
                'webhook_id' => $this->webhookId,
                'webhook_event' => $event,
            ],
            auth: $this->accessTokenProvider->authentication(),
        );
        $payload = $this->responseDecoder->decode(response: $this->transport->send(request: $request));

        return ($payload['verification_status'] ?? null) === 'SUCCESS';
    }
}
