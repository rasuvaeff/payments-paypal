<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Payments\AuthContext;
use Rasuvaeff\Payments\RequestBuilderInterface;
use Rasuvaeff\Payments\ResponseDecoderInterface;
use Rasuvaeff\Payments\TransportInterface;

/**
 * Exchanges client credentials for an access token on every call. Wrap it in
 * {@see PayPalCachedTokenProvider} to reuse a token until shortly before its
 * reported expiry instead of paying the OAuth round trip on every API call.
 *
 * @api
 */
final readonly class PayPalOAuthTokenProvider implements PayPalExpiringAccessTokenProviderInterface
{
    public function __construct(
        private PayPalCredentials $credentials,
        private TransportInterface $transport,
        private RequestBuilderInterface $formRequestBuilder,
        private ResponseDecoderInterface $responseDecoder,
        private ClockInterface $clock,
        private PayPalGatewayConfig $config = new PayPalGatewayConfig(),
    ) {}

    #[\Override]
    public function authentication(): AuthContext
    {
        return $this->accessToken()->authentication();
    }

    #[\Override]
    public function accessToken(): PayPalAccessToken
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

        $expiresIn = $payload['expires_in'] ?? null;

        if (!is_int($expiresIn) || $expiresIn < 0) {
            throw new \UnexpectedValueException('PayPal OAuth response contains an invalid expiry');
        }

        return new PayPalAccessToken(
            token: $token,
            expiresAt: $this->clock->now()->add(new \DateInterval('PT' . $expiresIn . 'S')),
        );
    }
}
