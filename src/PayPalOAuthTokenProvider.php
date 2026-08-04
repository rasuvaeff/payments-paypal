<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Rasuvaeff\Payments\AuthContext;
use Rasuvaeff\Payments\RequestBuilderInterface;
use Rasuvaeff\Payments\ResponseDecoderInterface;
use Rasuvaeff\Payments\TransportInterface;

/**
 * Exchanges client credentials for an access token. Applications should decorate
 * this provider with an expiry-aware cache.
 *
 * @api
 */
final readonly class PayPalOAuthTokenProvider implements PayPalAccessTokenProviderInterface
{
    public function __construct(
        private PayPalCredentials $credentials,
        private TransportInterface $transport,
        private RequestBuilderInterface $formRequestBuilder,
        private ResponseDecoderInterface $responseDecoder,
        private PayPalGatewayConfig $config = new PayPalGatewayConfig(),
    ) {}

    #[\Override]
    public function authentication(): AuthContext
    {
        $request = $this->formRequestBuilder->build(
            method: 'POST',
            uri: $this->config->apiBaseUri . '/v1/oauth2/token',
            data: ['grant_type' => 'client_credentials'],
            auth: $this->credentials->authentication(),
        );
        $payload = $this->responseDecoder->decode(response: $this->transport->send(request: $request));
        $token = $payload['access_token'] ?? null;

        if (!is_string($token) || $token === '' || strlen($token) > 4096 || preg_match('/[\x00-\x20\x7F]/', $token) === 1) {
            throw new \UnexpectedValueException('PayPal OAuth response contains an invalid access token');
        }

        return AuthContext::bearer(token: $token);
    }
}
