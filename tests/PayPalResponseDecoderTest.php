<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Response;
use Psr\Http\Message\StreamInterface;
use Rasuvaeff\Payments\ForbiddenException;
use Rasuvaeff\Payments\IdempotencyConflictException;
use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\NotFoundException;
use Rasuvaeff\Payments\PaymentException;
use Rasuvaeff\Payments\ProviderDeclinedException;
use Rasuvaeff\Payments\RateLimitedException;
use Rasuvaeff\Payments\RefundFailedException;
use Rasuvaeff\Payments\ServerException;
use Rasuvaeff\Payments\TransportException;
use Rasuvaeff\Payments\UnauthorizedException;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\Understudy\Understudy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

use function Rasuvaeff\Understudy\when;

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
        yield 'refund issue maps to refund failure' => [422, '{"name":"UNPROCESSABLE_ENTITY","message":"refund failed","details":[{"issue":"REFUND_AMOUNT_EXCEEDED"}]}', RefundFailedException::class];
        yield 'a code merely mentioning refunds is a plain failure' => [400, '{"name":"REFUND_NOT_COMPLETED","message":"refund failed"}', PaymentException::class];
        yield 'decline issue maps to provider decline' => [422, '{"message":"declined","details":[{"issue":"PAYER_CANNOT_PAY"}]}', ProviderDeclinedException::class];
        yield 'non-decline issue stays a generic failure' => [422, '{"message":"unprocessed","details":[{"issue":"FIELD_NOT_FOUND"}]}', PaymentException::class];
        yield 'refund issue wins over the generic default' => [422, '{"message":"refund issue","details":[{"issue":"REFUND_TIME_LIMIT_EXCEEDED"}]}', RefundFailedException::class];
    }

    public function acceptsBothInclusiveSuccessBoundaries(): void
    {
        $decoder = new PayPalResponseDecoder();

        Assert::same($decoder->decode(response: new Response(status: 299, body: '{"id":"ORDER_1"}'))['id'] ?? null, 'ORDER_1');

        Expect::exception(PaymentException::class);
        $decoder->decode(response: new Response(status: 300, body: '{"message":"moved"}'));
    }

    /**
     * The status decides before the body is read, as the core decoder does:
     * the HTML or empty page a load balancer, CDN or WAF serves during an
     * outage is classified by its status, so a 5xx stays a retryable
     * ServerException rather than a MalformedResponseException.
     */
    #[DataProvider('nonJsonErrorBodyProvider')]
    public function classifiesANonJsonErrorBodyByItsStatus(int $status, string $body, string $exceptionClass): void
    {
        Expect::exception($exceptionClass)->withMessage('PayPal request failed');
        (new PayPalResponseDecoder())->decode(response: new Response(status: $status, body: $body));
    }

    /** @return iterable<string, array{int, string, class-string<PaymentException>}> */
    public static function nonJsonErrorBodyProvider(): iterable
    {
        yield 'html 5xx page stays a server error' => [502, '<html>upstream error</html>', ServerException::class];
        yield 'html 401 page stays unauthorized' => [401, '<html>sign in</html>', UnauthorizedException::class];
        yield 'empty 429 body stays rate limited' => [429, '', RateLimitedException::class];
    }

    public function readsAStreamAMiddlewareAlreadyConsumed(): void
    {
        $response = new Response(status: 200, body: '{"id":"ORDER_1","status":"CREATED"}');
        // The logging middleware read the body and left the stream at its end.
        $response->getBody()->getContents();

        $payload = (new PayPalResponseDecoder())->decode(response: $response);

        Assert::same($payload, ['id' => 'ORDER_1', 'status' => 'CREATED']);
    }

    #[DataSet([200, false, TransportException::class], 'a successful answer, read')]
    #[DataSet([200, true, TransportException::class], 'a successful answer, rewind')]
    #[DataSet([503, false, ServerException::class], 'a server error, read')]
    #[DataSet([503, true, ServerException::class], 'a server error, rewind')]
    public function aBodyThatBreaksOffIsAPaymentException(int $status, bool $seekable, string $exceptionClass): void
    {
        $lost = new \RuntimeException('Connection lost');
        $body = Understudy::for(StreamInterface::class);
        when(static fn() => $body->isSeekable())->returns($seekable);
        when(static fn() => $body->rewind())->throws($lost);
        when(static fn() => $body->getContents())->throws($lost);
        $thrown = null;

        try {
            (new PayPalResponseDecoder())->decode(response: new Response(status: $status, body: $body));
        } catch (PaymentException $exception) {
            $thrown = $exception;
        }

        Assert::same($thrown instanceof \Rasuvaeff\Payments\PaymentException ? $thrown::class : null, $exceptionClass);
        Assert::same($thrown?->getPrevious(), $status === 200 ? $lost : null);
    }

    public function capsTheProviderMessage(): void
    {
        try {
            (new PayPalResponseDecoder())->decode(
                response: new Response(status: 400, body: '{"name":"ERROR_NAME","message":"' . str_repeat('x', 2_000) . '"}'),
            );
            Assert::fail('Expected a provider exception');
        } catch (PaymentException $exception) {
            Assert::same(strlen($exception->getMessage()), 1_024);
        }
    }

    public function truncatesOnAValidUtf8Boundary(): void
    {
        // 1023 ASCII bytes plus one two-byte character: the byte cap lands
        // inside the sequence, and the walk-back must keep the text valid.
        try {
            (new PayPalResponseDecoder())->decode(
                response: new Response(status: 400, body: '{"message":"' . str_repeat('a', 1_023) . 'б"}'),
            );
            Assert::fail('Expected a provider exception');
        } catch (PaymentException $exception) {
            Assert::same(strlen($exception->getMessage()), 1_023);
            Assert::true(preg_match('//u', $exception->getMessage()) === 1);
        }
    }

    public function mapsRefundFailuresAndNonDeclineIssuesToDistinctClasses(): void
    {
        $decoder = new PayPalResponseDecoder();

        Expect::exception(RefundFailedException::class);
        $decoder->decode(response: new Response(status: 422, body: '{"name":"UNPROCESSABLE_ENTITY","message":"refund failed","details":[{"issue":"REFUND_NOT_ALLOWED"}]}'));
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

    /**
     * Payments v2 answers 409 with issue PREVIOUS_REQUEST_IN_PROGRESS while an
     * earlier call on the same resource (the same PayPal-Request-Id) is still
     * running — the body is the spec's own example
     * (payments_payment_v2.json, authorizations_capture_409_conflict). It is
     * the core's retry-later-with-the-same-key case, so it gets the core's
     * class; the issue stays the provider code a retry policy keys on.
     */
    public function mapsPreviousRequestInProgressToIdempotencyConflict(): void
    {
        $response = new Response(
            status: 409,
            body: '{"name":"RESOURCE_CONFLICT","debug_id":"b1d1f06c7246c","message":"The server has detected a conflict while processing this request.","details":[{"issue":"PREVIOUS_REQUEST_IN_PROGRESS","description":"A previous request on this resource is currently in progress. Please wait for some time and try again. It is best to space out the initial and the subsequent request(s) to avoid receiving this error."}]}',
        );

        try {
            (new PayPalResponseDecoder())->decode(response: $response);
        } catch (PaymentException $exception) {
            Assert::same($exception::class, IdempotencyConflictException::class);
            Assert::same($exception->getMessage(), 'The server has detected a conflict while processing this request.');
            Assert::same($exception->providerCode, 'PREVIOUS_REQUEST_IN_PROGRESS');
            Assert::same($exception->providerType, 'RESOURCE_CONFLICT');
            Assert::same($exception->details, ['debug_id' => 'b1d1f06c7246c', 'issue' => 'PREVIOUS_REQUEST_IN_PROGRESS']);

            return;
        }

        Assert::fail('Expected PayPal idempotency conflict');
    }

    /**
     * Orders v2 answers 409 for any order whose state forbids the operation:
     * not an idempotency case, and retrying it with the same key changes
     * nothing. Only the issue decides, never the bare status.
     */
    public function keepsAStateConflictWithoutTheIssueAGenericFailure(): void
    {
        try {
            (new PayPalResponseDecoder())->decode(response: new Response(
                status: 409,
                body: '{"name":"RESOURCE_CONFLICT","message":"conflict","details":[{"issue":"ORDER_ALREADY_CAPTURED"}]}',
            ));
        } catch (PaymentException $exception) {
            Assert::same($exception::class, PaymentException::class);

            return;
        }

        Assert::fail('Expected PayPal failure');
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

    /**
     * Error mapping is a total function of status and issue: the exact
     * exception class (not a parent) follows the documented table — status
     * rows first, then decline issues, then refund issues, then the
     * in-progress idempotency issue, else the base
     * class — for any status 400–599 and any issue code.
     */
    #[Property(runs: 300)]
    public function mapsEveryErrorToExactlyOneDocumentedClass(int $status, string $issue): void
    {
        $expected = match (true) {
            $status === 401 => UnauthorizedException::class,
            $status === 403 => ForbiddenException::class,
            $status === 404 => NotFoundException::class,
            $status === 429 => RateLimitedException::class,
            $status >= 500 => ServerException::class,
            in_array($issue, ['INSTRUMENT_DECLINED', 'PAYER_CANNOT_PAY', 'PAYMENT_DENIED', 'TRANSACTION_REFUSED'], strict: true) => ProviderDeclinedException::class,
            in_array($issue, ['CAPTURE_FULLY_REFUNDED', 'REFUND_AMOUNT_EXCEEDED', 'REFUND_NOT_ALLOWED', 'REFUND_TIME_LIMIT_EXCEEDED'], strict: true) => RefundFailedException::class,
            $issue === 'PREVIOUS_REQUEST_IN_PROGRESS' => IdempotencyConflictException::class,
            default => PaymentException::class,
        };
        Classify::cover($status >= 500, 'server', 7.0);
        Classify::cover($expected === ProviderDeclinedException::class, 'declined', 5.0);
        Classify::cover($expected === RefundFailedException::class, 'refund', 5.0);
        Classify::cover($expected === IdempotencyConflictException::class, 'in progress', 5.0);
        Classify::cover($expected === PaymentException::class, 'generic', 5.0);

        try {
            (new PayPalResponseDecoder())->decode(response: new Response(
                status: $status,
                body: '{"name":"UNPROCESSABLE_ENTITY","message":"failed","details":[{"issue":"' . $issue . '"}]}',
            ));
            Assert::fail('Expected a provider exception');
        } catch (PaymentException $exception) {
            Assert::same($exception::class, $expected);
            Assert::same($exception->providerCode, $issue);
        }
    }

    /** @return array<string, ArbitraryInterface> */
    public static function mapsEveryErrorToExactlyOneDocumentedClassGenerators(): array
    {
        return [
            'status' => Gen::frequency([[3, Gen::intBetween(400, 499)], [1, Gen::intBetween(500, 599)], [1, Gen::elements([401, 403, 404, 429])]]),
            'issue' => Gen::frequency([
                [2, Gen::elements(['INSTRUMENT_DECLINED', 'PAYER_CANNOT_PAY', 'PAYMENT_DENIED', 'TRANSACTION_REFUSED'])],
                [2, Gen::elements(['CAPTURE_FULLY_REFUNDED', 'REFUND_AMOUNT_EXCEEDED', 'REFUND_NOT_ALLOWED', 'REFUND_TIME_LIMIT_EXCEEDED'])],
                [1, Gen::elements(['REFUND_NOT_COMPLETED', 'INVALID_REQUEST', 'ORDER_ALREADY_CAPTURED'])],
                [2, Gen::elements(['PREVIOUS_REQUEST_IN_PROGRESS'])],
                [1, Gen::stringFrom('ABCDEFGHIJKLMNOPQRSTUVWXYZ_', 1, 30)],
            ]),
        ];
    }
}
