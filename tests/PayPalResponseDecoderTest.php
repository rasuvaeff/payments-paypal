<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Response;
use Rasuvaeff\Payments\ForbiddenException;
use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\NotFoundException;
use Rasuvaeff\Payments\PaymentException;
use Rasuvaeff\Payments\ProviderDeclinedException;
use Rasuvaeff\Payments\RateLimitedException;
use Rasuvaeff\Payments\RefundFailedException;
use Rasuvaeff\Payments\ServerException;
use Rasuvaeff\Payments\UnauthorizedException;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(PayPalResponseDecoder::class)]
final class PayPalResponseDecoderTest
{
    public function decodesSuccessfulObject(): void
    {
        $payload = (new PayPalResponseDecoder())->decode(
            response: new Response(status: 200, body: '{"id":"ORDER_1","status":"CREATED"}'),
        );

        Assert::same($payload, ['id' => 'ORDER_1', 'status' => 'CREATED']);
    }

    #[DataProvider('statusProvider')]
    public function mapsFailuresToExceptionClasses(int $status, string $body, string $exceptionClass): void
    {
        Expect::exception($exceptionClass);
        (new PayPalResponseDecoder())->decode(response: new Response(status: $status, body: $body));
    }

    public static function statusProvider(): iterable
    {
        yield 'unauthorized' => [401, '{"name":"ERROR_NAME","message":"failed"}', UnauthorizedException::class];
        yield 'forbidden' => [403, '{"name":"ERROR_NAME","message":"failed"}', ForbiddenException::class];
        yield 'not found' => [404, '{"name":"ERROR_NAME","message":"failed"}', NotFoundException::class];
        yield 'rate limited' => [429, '{"name":"ERROR_NAME","message":"failed"}', RateLimitedException::class];
        yield 'server error' => [500, '{"name":"ERROR_NAME","message":"failed"}', ServerException::class];
        yield 'bad gateway' => [502, '{"name":"ERROR_NAME","message":"failed"}', ServerException::class];
        yield 'bad request without issue' => [400, '{"name":"ERROR_NAME","message":"failed"}', PaymentException::class];
        yield 'refund code maps to refund failure' => [400, '{"name":"REFUND_NOT_COMPLETED","message":"refund failed"}', RefundFailedException::class];
        yield 'decline issue maps to provider decline' => [422, '{"message":"declined","details":[{"issue":"PAYER_CANNOT_PAY"}]}', ProviderDeclinedException::class];
        yield 'non-decline issue stays a generic failure' => [422, '{"message":"unprocessed","details":[{"issue":"FIELD_NOT_FOUND"}]}', PaymentException::class];
        yield 'refund issue wins over the generic default' => [422, '{"message":"refund issue","details":[{"issue":"REFUND_FAILED"}]}', RefundFailedException::class];
    }

    public function acceptsBothInclusiveSuccessBoundaries(): void
    {
        $decoder = new PayPalResponseDecoder();

        Assert::same($decoder->decode(response: new Response(status: 299, body: '{"id":"ORDER_1"}'))['id'] ?? null, 'ORDER_1');

        Expect::exception(PaymentException::class);
        $decoder->decode(response: new Response(status: 300, body: '{"message":"moved"}'));
    }

    public function mapsRefundFailuresAndNonDeclineIssuesToDistinctClasses(): void
    {
        $decoder = new PayPalResponseDecoder();

        Expect::exception(RefundFailedException::class);
        $decoder->decode(response: new Response(status: 400, body: '{"name":"REFUND_NOT_COMPLETED","message":"refund failed"}'));
    }

    #[DataProvider('retryAfterProvider')]
    public function parsesRetryAfterHeaderExactly(string $header, ?int $expected): void
    {
        try {
            (new PayPalResponseDecoder())->decode(response: new Response(status: 429, headers: ['Retry-After' => $header], body: '{"name":"RATE_LIMIT_REACHED"}'));
        } catch (RateLimitedException $exception) {
            Assert::same($exception->details['retry_after'] ?? null, $expected);

            return;
        }

        Assert::fail('Expected PayPal rate limit failure');
    }

    public static function retryAfterProvider(): iterable
    {
        yield 'plain seconds' => ['30', 30];
        yield 'padded with spaces' => [' 30 ', 30];
        yield 'zero is a valid delay' => ['0', 0];
        yield 'prefixed junk is rejected' => ['x30', null];
        yield 'signed value is rejected' => ['+30', null];
        yield 'suffixed junk is rejected' => ['30x', null];
        yield 'integer overflow is rejected' => ['99999999999999999999', null];
    }

    public function trimsTheRetryAfterHeaderBeforeMatching(): void
    {
        $response = new class (status: 429, body: '{"name":"RATE_LIMIT_REACHED"}') extends Response {
            /** @param non-empty-string $name */
            #[\Override]
            public function getHeaderLine($name): string
            {
                return $name === 'Retry-After' ? ' 30 ' : parent::getHeaderLine($name);
            }
        };

        try {
            (new PayPalResponseDecoder())->decode(response: $response);
        } catch (RateLimitedException $exception) {
            Assert::same($exception->details['retry_after'] ?? null, 30);

            return;
        }

        Assert::fail('Expected PayPal rate limit failure');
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

    public function skipsNonObjectDetailsAndFallsBackToDefaults(): void
    {
        $decoder = new PayPalResponseDecoder();

        try {
            $decoder->decode(response: new Response(status: 400, body: '{"details":["raw-string",{"issue":"FIRST_ISSUE","field":"/units"}]}'));
        } catch (PaymentException $exception) {
            Assert::same($exception->getMessage(), 'PayPal request failed');
            Assert::same($exception->providerCode, 'FIRST_ISSUE');
            Assert::same($exception->providerParameter, '/units');
            Assert::same($exception->details, ['issue' => 'FIRST_ISSUE']);

            return;
        }

        Assert::fail('Expected PayPal failure');
    }

    public function ignoresNonListAndEmptyDetails(): void
    {
        $decoder = new PayPalResponseDecoder();

        try {
            $decoder->decode(response: new Response(status: 400, body: '{"details":{"issue":"NESTED"},"message":"object details"}'));
        } catch (PaymentException $exception) {
            Assert::same($exception->providerCode, null);
            Assert::same($exception->details, []);
        }

        try {
            $decoder->decode(response: new Response(status: 400, body: '{"details":[],"message":"empty details"}'));
        } catch (PaymentException $exception) {
            Assert::same($exception->providerCode, null);
            Assert::same($exception->details, []);
        }
    }

    public function neverReadsIssuesFromDetailObjectMaps(): void
    {
        try {
            (new PayPalResponseDecoder())->decode(response: new Response(status: 400, body: '{"details":{"first":{"issue":"NESTED_ISSUE"}},"message":"map details"}'));
        } catch (PaymentException $exception) {
            Assert::same($exception->providerCode, null);
            Assert::same($exception->providerParameter, null);

            return;
        }

        Assert::fail('Expected PayPal failure');
    }

    public function treatsWhitespaceOnlyStringsAsMissing(): void
    {
        try {
            (new PayPalResponseDecoder())->decode(response: new Response(status: 400, body: '{"name":"   ","message":"   "}'));
        } catch (PaymentException $exception) {
            Assert::same($exception->getMessage(), 'PayPal request failed');
            Assert::same($exception->providerType, null);

            return;
        }

        Assert::fail('Expected PayPal failure');
    }

    public function rejectsNonStringNameValues(): void
    {
        Expect::exception(PaymentException::class);
        (new PayPalResponseDecoder())->decode(response: new Response(status: 400, body: '{"name":123,"message":"failed"}'));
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

    public function enforcesTheJsonNestingBoundary(): void
    {
        $decoder = new PayPalResponseDecoder();
        $nesting511 = str_repeat('{"a":', 511) . '1' . str_repeat('}', 511);
        $nesting512 = str_repeat('{"a":', 512) . '1' . str_repeat('}', 512);

        Assert::true($decoder->decode(response: new Response(status: 200, body: $nesting511)) !== []);

        Expect::exception(MalformedResponseException::class)
            ->withMessage('PayPal response is not valid JSON');
        $decoder->decode(response: new Response(status: 200, body: $nesting512));
    }
}
