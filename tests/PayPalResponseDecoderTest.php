<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Response;
use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\ProviderDeclinedException;
use Rasuvaeff\Payments\RateLimitedException;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(PayPalResponseDecoder::class)]
final class PayPalResponseDecoderTest
{
    public function decodesSuccessfulObject(): void
    {
        $payload = (new PayPalResponseDecoder())->decode(
            response: new Response(status: 200, body: '{"id":"ORDER_1"}'),
        );

        Assert::same($payload['id'] ?? null, 'ORDER_1');
    }

    public function mapsPayPalDetailToTypedDeclineWithoutLosingMessage(): void
    {
        $response = new Response(
            status: 422,
            body: '{"name":"UNPROCESSABLE_ENTITY","message":"The requested action could not be performed","debug_id":"debug-1","details":[{"field":"/payment_source/paypal","issue":"INSTRUMENT_DECLINED"}]}',
        );

        try {
            (new PayPalResponseDecoder())->decode(response: $response);
        } catch (ProviderDeclinedException $exception) {
            Assert::same($exception->getMessage(), 'The requested action could not be performed');
            Assert::same($exception->providerCode, 'INSTRUMENT_DECLINED');
            Assert::same($exception->providerType, 'UNPROCESSABLE_ENTITY');
            Assert::same($exception->providerParameter, '/payment_source/paypal');
            Assert::same($exception->details, ['debug_id' => 'debug-1', 'issue' => 'INSTRUMENT_DECLINED']);

            return;
        }

        Assert::fail('Expected PayPal decline');
    }

    public function mapsRetryMetadataToRateLimitFailure(): void
    {
        $response = new Response(
            status: 429,
            headers: ['Retry-After' => '30'],
            body: '{"name":"RATE_LIMIT_REACHED","message":"Too many requests"}',
        );

        try {
            (new PayPalResponseDecoder())->decode(response: $response);
        } catch (RateLimitedException $exception) {
            Assert::same($exception->providerCode, 'RATE_LIMIT_REACHED');
            Assert::same($exception->details, ['retry_after' => 30]);

            return;
        }

        Assert::fail('Expected PayPal rate limit failure');
    }

    public function rejectsNonObjectJson(): void
    {
        Expect::exception(MalformedResponseException::class)
            ->withMessage('PayPal response must be a JSON object');
        (new PayPalResponseDecoder())->decode(response: new Response(status: 200, body: '[]'));
    }
}
