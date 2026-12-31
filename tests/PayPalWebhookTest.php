<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Rasuvaeff\Payments\AuthContext;
use Rasuvaeff\Payments\InvalidWebhook;
use Rasuvaeff\Payments\JsonRequestBuilder;
use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\PaymentProvider;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\Payments\ProviderEventType;
use Rasuvaeff\Payments\RefundState;
use Rasuvaeff\Payments\TransportInterface;
use Rasuvaeff\Payments\UnauthorizedException;
use Rasuvaeff\Payments\ValidWebhook;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalMoney;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalPayload;
use Rasuvaeff\PaymentsPayPal\Internal\PayPalResponseMapper;
use Rasuvaeff\PaymentsPayPal\PayPalAccessTokenProviderInterface;
use Rasuvaeff\PaymentsPayPal\PayPalApiWebhookVerifier;
use Rasuvaeff\PaymentsPayPal\PayPalInvalidatableAccessTokenProviderInterface;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookEventRecognizer;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookEventTypeExtractor;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookPayloadMapper;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookValidator;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookVerifierInterface;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

use function Rasuvaeff\Understudy\verify;
use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(PayPalApiWebhookVerifier::class)]
#[Covers(PayPalPayload::class)]
#[Covers(PayPalMoney::class)]
#[Covers(PayPalResponseMapper::class)]
#[Covers(PayPalWebhookValidator::class)]
#[Covers(PayPalWebhookEventTypeExtractor::class)]
#[Covers(PayPalWebhookEventRecognizer::class)]
#[Covers(PayPalWebhookPayloadMapper::class)]
final class PayPalWebhookTest
{
    /**
     * maxLength of every header-derived field of verify-webhook-signature
     * (paypal-rest-api-specifications, notifications_webhooks_v1.json).
     */
    private const array HEADER_CAPS = [
        'PayPal-Auth-Algo' => 100,
        'PayPal-Cert-Url' => 500,
        'PayPal-Transmission-Id' => 50,
        'PayPal-Transmission-Sig' => 500,
        'PayPal-Transmission-Time' => 100,
    ];

    public function verifiesRecognizesAndMapsCaptureWebhook(): void
    {
        $input = $this->input();
        $validator = new PayPalWebhookValidator(verifier: new class implements PayPalWebhookVerifierInterface {
            #[\Override] public function verify(WebhookInput $input): bool
            {
                return true;
            }
        });
        $validation = $validator->validate(input: $input);
        Assert::instanceOf($validation, ValidWebhook::class);
        $extractor = new PayPalWebhookEventTypeExtractor();
        $type = (new PayPalWebhookEventRecognizer())->recognize(providerEventType: $extractor->extract(input: $input) ?? '');
        Assert::true($type instanceof ProviderEventType);
        $event = (new PayPalWebhookPayloadMapper())->map(input: $input, type: $type ?? throw new \LogicException());
        Assert::same($event->providerEventId, 'WH_EVENT_1');
        Assert::same($event->payment->kind, 'capture');
        Assert::same($event->state, PaymentState::Succeeded);
    }

    /**
     * `CHECKOUT.ORDER.COMPLETED` carries the order, whose status says only
     * that it was captured; the capture inside decides (see
     * PayPalSemanticsTest::derivesACompletedOrderStateFromItsCapture).
     */
    #[DataProvider('completedOrderWebhookProvider')]
    public function derivesACompletedOrderWebhookStateFromItsCapture(string $purchaseUnits, PaymentState $state, string $rawStatus): void
    {
        $type = new ProviderEventType(provider: new PaymentProvider(value: 'paypal'), name: 'CHECKOUT.ORDER.COMPLETED');
        $event = (new PayPalWebhookPayloadMapper())->map(
            input: $this->input(body: '{"id":"WH_EVENT_1","event_type":"CHECKOUT.ORDER.COMPLETED","create_time":"2026-08-04T10:01:00Z","resource":{"id":"ORDER_1","status":"COMPLETED"' . $purchaseUnits . '}}'),
            type: $type,
        );

        Assert::same($event->state, $state);
        Assert::same($event->rawStatus, $rawStatus);
        Assert::same($event->payment->id, 'ORDER_1');
        Assert::same($event->payment->kind, 'order');
    }

    /** @return iterable<string, array{string, PaymentState, string}> */
    public static function completedOrderWebhookProvider(): iterable
    {
        $unit = static fn(string $status): string => ',"purchase_units":[{"payments":{"captures":[{"id":"CAPTURE_1","status":"' . $status . '"}]}}]';

        yield 'capture pending' => [$unit('PENDING'), PaymentState::Processing, 'PENDING'];
        yield 'capture declined' => [$unit('DECLINED'), PaymentState::Failed, 'DECLINED'];
        yield 'capture completed' => [$unit('COMPLETED'), PaymentState::Succeeded, 'COMPLETED'];
        yield 'no purchase units' => ['', PaymentState::Processing, 'COMPLETED'];
        yield 'no payments yet' => [',"purchase_units":[{"reference_id":"default"}]', PaymentState::Processing, 'COMPLETED'];
    }

    public function keepsAnApprovedOrderWebhookOnTheOrderStatus(): void
    {
        $type = new ProviderEventType(provider: new PaymentProvider(value: 'paypal'), name: 'CHECKOUT.ORDER.APPROVED');
        $event = (new PayPalWebhookPayloadMapper())->map(
            input: $this->input(body: '{"id":"WH_EVENT_1","event_type":"CHECKOUT.ORDER.APPROVED","create_time":"2026-08-04T10:01:00Z","resource":{"id":"ORDER_1","status":"APPROVED"}}'),
            type: $type,
        );

        Assert::same($event->state, PaymentState::RequiresCapture);
        Assert::same($event->rawStatus, 'APPROVED');
    }

    public function networkVerifierSendsTheOfficialVerificationShape(): void
    {
        $factory = new Psr17Factory();
        $transport = $this->successTransport();
        $verifier = new PayPalApiWebhookVerifier(webhookId: '8PT597110X687430LKGECATA', accessTokenProvider: new FixedTokenProvider(), transport: $transport, requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory), responseDecoder: new PayPalResponseDecoder());
        Assert::true($verifier->verify(input: $this->input()));

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);
        $request = $sent->last();

        Assert::same($request->getMethod(), 'POST');
        Assert::same((string) $request->getUri(), 'https://api-m.paypal.com/v1/notifications/verify-webhook-signature');
        Assert::same($request->getHeaderLine('Authorization'), 'Bearer test-access-token');
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $request->getBody(), associative: true);
        Assert::same($body, [
            'auth_algo' => 'SHA256withRSA',
            'cert_url' => 'https://api.paypal.com/cert.pem',
            'transmission_id' => 'transmission-1',
            'transmission_sig' => 'signature-1',
            'transmission_time' => '2026-08-04T10:01:00Z',
            'webhook_id' => '8PT597110X687430LKGECATA',
            'webhook_event' => ['id' => 'WH_EVENT_1', 'event_type' => 'PAYMENT.CAPTURE.COMPLETED', 'create_time' => '2026-08-04T10:01:00Z', 'resource' => ['id' => 'CAPTURE_1', 'status' => 'COMPLETED', 'amount' => ['currency_code' => 'USD', 'value' => '25.99']]],
        ]);
        Assert::string((string) $request->getBody())
            ->contains('"webhook_event":' . Fixture::read(name: 'webhook-capture-completed'));
    }

    /**
     * The signature covers the exact bytes PayPal sent, so those exact bytes
     * are what gets verified. A decode/re-encode round trip in PHP is not
     * lossless — it escapes non-ASCII, renders an empty object as an empty
     * array and drops a trailing zero — so a verifier built that way attests a
     * document that differs from the one the mapper later acts on.
     */
    public function forwardsTheReceivedBytesWithoutReserializing(): void
    {
        $factory = new Psr17Factory();
        $transport = $this->successTransport();
        $raw = '{"id":"WH_EVENT_1","note":"Café","custom":{},"rate":1.50,"event_type":"PAYMENT.CAPTURE.COMPLETED"}';
        $verifier = new PayPalApiWebhookVerifier(
            webhookId: '8PT597110X687430LKGECATA',
            accessTokenProvider: new FixedTokenProvider(),
            transport: $transport,
            requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory),
            responseDecoder: new PayPalResponseDecoder(),
        );

        Assert::true($verifier->verify(input: $this->input(body: $raw)));

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);
        $request = $sent->last();
        $sentBytes = (string) $request->getBody();

        Assert::string($sentBytes)->contains('"webhook_event":' . $raw);
        Assert::string($sentBytes)->contains('"note":"Café"');
        Assert::string($sentBytes)->contains('"custom":{}');
        Assert::string($sentBytes)->contains('"rate":1.50');
        Assert::false(str_contains($sentBytes, 'Caf\\u00e9'));
        Assert::false(str_contains($sentBytes, '"custom":[]'));
        Assert::same(json_decode($sentBytes, associative: true)['webhook_event']['id'] ?? null, 'WH_EVENT_1');
    }

    public function networkVerifierAcceptsOnlySuccessfulVerification(): void
    {
        $verifier = fn(string $body) => new PayPalApiWebhookVerifier(
            webhookId: '8PT597110X687430LKGECATA',
            accessTokenProvider: new FixedTokenProvider(),
            transport: $this->transportReturning(new Response(status: 200, body: $body)),
            requestBuilder: new JsonRequestBuilder(requestFactory: new Psr17Factory(), streamFactory: new Psr17Factory()),
            responseDecoder: new PayPalResponseDecoder(),
        );

        Assert::false($verifier('{"verification_status":"FAILURE"}')->verify(input: $this->input()));
        Assert::false($verifier('{}')->verify(input: $this->input()));
    }

    #[DataProvider('verifierRejectionProvider')]
    public function networkVerifierRejectsMalformedTransmissions(callable $input): void
    {
        $factory = new Psr17Factory();
        $transport = Understudy::for(TransportInterface::class);
        $verifier = new PayPalApiWebhookVerifier(
            webhookId: '8PT597110X687430LKGECATA',
            accessTokenProvider: new FixedTokenProvider(),
            transport: $transport,
            requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory),
            responseDecoder: new PayPalResponseDecoder(),
        );

        Assert::false($verifier->verify(input: $input()));
        // The transmission is rejected before any network round trip.
        Understudy::unused($transport);
    }

    public static function verifierRejectionProvider(): iterable
    {
        // A null override drops the header: WebhookInput refuses an empty value
        // list precisely because it cannot be told apart from an absent header.
        $base = static fn(array $overrides): WebhookInput => new WebhookInput(
            rawBody: '{"id":"WH_EVENT_1"}',
            provider: new PaymentProvider(value: 'paypal'),
            headers: array_filter(
                array_merge([
                    'PayPal-Auth-Algo' => 'SHA256withRSA',
                    'PayPal-Cert-Url' => 'https://api.paypal.com/cert.pem',
                    'PayPal-Transmission-Id' => 'transmission-1',
                    'PayPal-Transmission-Sig' => 'signature-1',
                    'PayPal-Transmission-Time' => '2026-08-04T10:01:00Z',
                ], $overrides),
                static fn(mixed $value): bool => $value !== null,
            ),
        );

        yield 'foreign provider' => [static fn(): WebhookInput => new WebhookInput(rawBody: '{"id":"WH_EVENT_1"}', provider: new PaymentProvider(value: 'stripe'), headers: [])];
        yield 'missing auth algo' => [static fn(): WebhookInput => $base(['PayPal-Auth-Algo' => null])];
        yield 'missing cert url' => [static fn(): WebhookInput => $base(['PayPal-Cert-Url' => null])];
        yield 'missing transmission id' => [static fn(): WebhookInput => $base(['PayPal-Transmission-Id' => null])];
        yield 'missing transmission sig' => [static fn(): WebhookInput => $base(['PayPal-Transmission-Sig' => null])];
        yield 'missing transmission time' => [static fn(): WebhookInput => $base(['PayPal-Transmission-Time' => null])];
        yield 'empty header value' => [static fn(): WebhookInput => $base(['PayPal-Transmission-Sig' => ''])];
        yield 'duplicated header value' => [static fn(): WebhookInput => $base(['PayPal-Transmission-Sig' => ['signature-1', 'signature-2']])];
        yield 'oversized header value' => [static fn(): WebhookInput => $base(['PayPal-Transmission-Sig' => str_repeat('a', 4097)])];
        yield 'malformed body' => [static fn(): WebhookInput => new WebhookInput(rawBody: 'not json', provider: new PaymentProvider(value: 'paypal'), headers: $base([])->headers())];
        yield 'list body' => [static fn(): WebhookInput => new WebhookInput(rawBody: '[1,2]', provider: new PaymentProvider(value: 'paypal'), headers: $base([])->headers())];
    }

    public function networkVerifierContinuesOnlyForPayPalTransmissions(): void
    {
        $factory = new Psr17Factory();
        $transport = $this->successTransport();
        $verifier = new PayPalApiWebhookVerifier(webhookId: '8PT597110X687430LKGECATA', accessTokenProvider: new FixedTokenProvider(), transport: $transport, requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory), responseDecoder: new PayPalResponseDecoder());

        Assert::false($verifier->verify(input: new WebhookInput(rawBody: '{"id":"WH_EVENT_1"}', provider: new PaymentProvider(value: 'stripe'), headers: $this->input()->headers())));
        Understudy::unused($transport);
    }

    public function networkVerifierAcceptsBoundaryHeaderAndBodySizes(): void
    {
        $factory = new Psr17Factory();
        $transport = $this->successTransport();
        $verifier = new PayPalApiWebhookVerifier(webhookId: str_repeat('w', 50), accessTokenProvider: new FixedTokenProvider(), transport: $transport, requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory), responseDecoder: new PayPalResponseDecoder());

        $input = new WebhookInput(rawBody: '{"id":"WH_EVENT_1"}', provider: new PaymentProvider(value: 'paypal'), headers: array_map(
            static fn(int $cap): string => str_repeat('s', $cap),
            self::HEADER_CAPS,
        ));

        Assert::true($verifier->verify(input: $input));
    }

    public function networkVerifierEnforcesItsJsonNestingBoundary(): void
    {
        $factory = new Psr17Factory();
        $verifier = new PayPalApiWebhookVerifier(
            webhookId: '8PT597110X687430LKGECATA',
            accessTokenProvider: new FixedTokenProvider(),
            transport: $this->successTransport(),
            requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory),
            responseDecoder: new PayPalResponseDecoder(),
        );

        $headers = $this->input()->headers();
        $nesting511 = str_repeat('{"a":', 510) . '{"id":"WH_EVENT_1"}' . str_repeat('}', 510);
        $nesting512 = str_repeat('{"a":', 511) . '{"id":"WH_EVENT_1"}' . str_repeat('}', 511);

        Assert::true($verifier->verify(input: new WebhookInput(rawBody: $nesting511, provider: new PaymentProvider(value: 'paypal'), headers: $headers)));
        Assert::false($verifier->verify(input: new WebhookInput(rawBody: $nesting512, provider: new PaymentProvider(value: 'paypal'), headers: $headers)));
    }

    #[DataProvider('invalidWebhookIdProvider')]
    public function rejectsInvalidWebhookIdsAtConstruction(string $webhookId): void
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('PayPal webhook id has invalid format');
        new PayPalApiWebhookVerifier(
            webhookId: $webhookId,
            accessTokenProvider: new FixedTokenProvider(),
            transport: Understudy::for(TransportInterface::class),
            requestBuilder: new JsonRequestBuilder(requestFactory: new Psr17Factory(), streamFactory: new Psr17Factory()),
            responseDecoder: new PayPalResponseDecoder(),
        );
    }

    public static function invalidWebhookIdProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'oversized' => [str_repeat('w', 51)];
        // verify-webhook-signature takes `webhook_id` as `^[a-zA-Z0-9]+$`, at
        // most 50 characters (notifications_webhooks_v1.json); PayPal refuses
        // anything else on every delivery. `WH-…` is an event id, not the id
        // of the webhook.
        yield 'event id instead of webhook id' => ['WH-2WR32451HC0233532-67976317FL4543714'];
        yield 'underscore' => ['WH_ID_1'];
        yield 'trailing newline' => ["8PT597110X687430LKGECATA\n"];
        yield 'leading newline' => ["\n8PT597110X687430LKGECATA"];
        yield 'invalid characters' => ['invalid id!'];
    }

    #[DataProvider('invalidEventIdProvider')]
    public function rejectsInvalidWebhookEventIds(string $body): void
    {
        $validator = new PayPalWebhookValidator(verifier: new class implements PayPalWebhookVerifierInterface {
            #[\Override] public function verify(WebhookInput $input): bool
            {
                return true;
            }
        });

        Assert::instanceOf(
            $validator->validate(input: $this->input(body: $body)),
            InvalidWebhook::class,
        );
    }

    public static function invalidEventIdProvider(): iterable
    {
        yield 'missing id' => ['{"event_type":"PAYMENT.CAPTURE.COMPLETED"}'];
        yield 'non-string id' => ['{"id":123}'];
        yield 'empty id' => ['{"id":""}'];
        yield 'oversized id' => ['{"id":"' . str_repeat('a', 256) . '"}'];
        yield 'id with invalid characters' => ['{"id":"event id!"}'];
        yield 'id with leading newline' => ['{"id":"\nWH_EVENT_1"}'];
    }

    public function acceptsBoundaryLengthEventIds(): void
    {
        $validator = new PayPalWebhookValidator(verifier: new class implements PayPalWebhookVerifierInterface {
            #[\Override] public function verify(WebhookInput $input): bool
            {
                return true;
            }
        });

        $valid = $validator->validate(input: $this->input(body: '{"id":"' . str_repeat('a', 255) . '"}'));
        Assert::instanceOf($valid, ValidWebhook::class);
        Assert::same($valid->providerEventId, str_repeat('a', 255));
    }

    public function rejectsForeignProviderAndMalformedBodies(): void
    {
        $validator = new PayPalWebhookValidator(verifier: new class implements PayPalWebhookVerifierInterface {
            #[\Override] public function verify(WebhookInput $input): bool
            {
                return true;
            }
        });

        Assert::instanceOf(
            $validator->validate(input: new WebhookInput(rawBody: '{"id":"WH_EVENT_1"}', provider: new PaymentProvider(value: 'stripe'))),
            InvalidWebhook::class,
        );
        Assert::instanceOf($validator->validate(input: $this->input(body: 'not json')), InvalidWebhook::class);
        Assert::instanceOf($validator->validate(input: $this->input(body: '[1,2]')), InvalidWebhook::class);

        $valid = $validator->validate(input: $this->input(body: '{"id":"' . str_repeat('a', 255) . '"}'));
        Assert::instanceOf($valid, ValidWebhook::class);
    }

    #[DataProvider('extractorProvider')]
    public function extractsEventTypesStrictly(string $body, ?string $expected): void
    {
        Assert::same((new PayPalWebhookEventTypeExtractor())->extract(input: $this->input(body: $body)), $expected);
    }

    public static function extractorProvider(): iterable
    {
        yield 'valid event type' => ['{"event_type":"PAYMENT.CAPTURE.COMPLETED"}', 'PAYMENT.CAPTURE.COMPLETED'];
        yield 'missing event type' => ['{}', null];
        yield 'non-string event type' => ['{"event_type":123}', null];
        yield 'empty event type' => ['{"event_type":""}', null];
        yield 'malformed json' => ['not json', null];
        yield 'list body' => ['[1,2]', null];
    }

    public function enforcesWebhookJsonNestingBoundaries(): void
    {
        $validator = new PayPalWebhookValidator(verifier: new class implements PayPalWebhookVerifierInterface {
            #[\Override] public function verify(WebhookInput $input): bool
            {
                return true;
            }
        });
        $extractor = new PayPalWebhookEventTypeExtractor();
        $provider = new PaymentProvider(value: 'paypal');
        $subtree = static fn(int $depth): string => str_repeat('{"a":', $depth) . '1' . str_repeat('}', $depth);
        $body511 = '{"event_type":"PAYMENT.CAPTURE.COMPLETED","deep":' . $subtree(510) . '}';
        $body512 = '{"id":"WH_EVENT_1","deep":' . $subtree(511) . '}';
        $extractorBody512 = '{"event_type":"PAYMENT.CAPTURE.COMPLETED","deep":' . $subtree(511) . '}';

        Assert::same($extractor->extract(input: new WebhookInput(rawBody: $body511, provider: $provider)), 'PAYMENT.CAPTURE.COMPLETED');
        Assert::null($extractor->extract(input: new WebhookInput(rawBody: $extractorBody512, provider: $provider)));

        $shallow = $validator->validate(input: new WebhookInput(rawBody: '{"id":"WH_EVENT_1","deep":' . $subtree(510) . '}', provider: $provider));
        Assert::instanceOf($shallow, ValidWebhook::class);
        Assert::same($shallow->providerEventId, 'WH_EVENT_1');

        $deep = $validator->validate(input: new WebhookInput(rawBody: $body512, provider: $provider));
        Assert::instanceOf($deep, InvalidWebhook::class);
        Assert::same($deep->reason, 'PayPal webhook body is not a JSON object');
    }

    public function mapsDeeplyNestedButInBoundsWebhookBodies(): void
    {
        $mapper = new PayPalWebhookPayloadMapper();
        $type = new ProviderEventType(provider: new PaymentProvider(value: 'paypal'), name: 'PAYMENT.CAPTURE.COMPLETED');
        $subtree = str_repeat('{"a":', 510) . '1' . str_repeat('}', 510);
        $body = '{"id":"WH_EVENT_1","event_type":"PAYMENT.CAPTURE.COMPLETED","create_time":"2026-08-04T10:00:00Z","resource":{"id":"CAPTURE_1","status":"COMPLETED"},"deep":' . $subtree . '}';

        $event = $mapper->map(input: $this->input(body: $body), type: $type);

        Assert::same($event->providerEventId, 'WH_EVENT_1');

        $tooDeep = '{"id":"WH_EVENT_1","event_type":"PAYMENT.CAPTURE.COMPLETED","create_time":"2026-08-04T10:00:00Z","resource":{"id":"CAPTURE_1","status":"COMPLETED"},"deep":' . str_repeat('{"a":', 511) . '1' . str_repeat('}', 511) . '}';

        Expect::exception(\Rasuvaeff\Payments\MalformedResponseException::class)
            ->withMessage('PayPal webhook body is not valid JSON');
        $mapper->map(input: $this->input(body: $tooDeep), type: $type);
    }

    #[DataProvider('malformedMapperIdProvider')]
    public function rejectsMalformedMapperEventIds(string $id): void
    {
        $mapper = new PayPalWebhookPayloadMapper();
        $type = new ProviderEventType(provider: new PaymentProvider(value: 'paypal'), name: 'PAYMENT.CAPTURE.COMPLETED');

        Expect::exception(\Rasuvaeff\Payments\MalformedResponseException::class)
            ->withMessage('PayPal event id has invalid format');
        $mapper->map(input: $this->input(body: '{"id":' . $id . ',"event_type":"PAYMENT.CAPTURE.COMPLETED","create_time":"2026-08-04T10:00:00Z","resource":{"id":"CAPTURE_1","status":"COMPLETED"}}'), type: $type);
    }

    public static function malformedMapperIdProvider(): iterable
    {
        yield 'invalid characters' => ['"event id!"'];
        yield 'leading newline' => ['"\nWH_EVENT_1"'];
        yield 'oversized' => ['"' . str_repeat('a', 256) . '"'];
    }

    public function mapsBoundaryLengthEventIds(): void
    {
        $mapper = new PayPalWebhookPayloadMapper();
        $type = new ProviderEventType(provider: new PaymentProvider(value: 'paypal'), name: 'PAYMENT.CAPTURE.COMPLETED');
        $id = str_repeat('a', 255);

        $event = $mapper->map(input: $this->input(body: '{"id":"' . $id . '","event_type":"PAYMENT.CAPTURE.COMPLETED","create_time":"2026-08-04T10:00:00Z","resource":{"id":"CAPTURE_1","status":"COMPLETED"}}'), type: $type);

        Assert::same($event->providerEventId, $id);
    }

    public function invalidNetworkVerificationIsRejected(): void
    {
        $validator = new PayPalWebhookValidator(verifier: new class implements PayPalWebhookVerifierInterface {
            #[\Override] public function verify(WebhookInput $input): bool
            {
                return false;
            }
        });
        Assert::instanceOf($validator->validate(input: $this->input()), InvalidWebhook::class);
        Assert::null((new PayPalWebhookEventRecognizer())->recognize(providerEventType: 'CUSTOM.EVENT'));
    }

    private function successTransport(): TransportInterface
    {
        return $this->transportReturning(new Response(status: 200, body: '{"verification_status":"SUCCESS"}'));
    }

    private function transportReturning(Response ...$responses): TransportInterface
    {
        $transport = Understudy::for(TransportInterface::class);
        when(fn() => $transport->send(Arg::any()))->returns(...$responses);

        return $transport;
    }

    /**
     * The resource of PAYMENT.CAPTURE.REFUNDED / REVERSED is the refund; its
     * `up` link names the capture (review P-B1).
     */
    public function mapsRefundAndReversalEventsToRefundObservations(): void
    {
        foreach (['PAYMENT.CAPTURE.REFUNDED', 'PAYMENT.CAPTURE.REVERSED'] as $name) {
            $body = '{"id":"WH-1","event_type":"' . $name . '","create_time":"2026-08-04T10:03:00Z","resource":{"id":"REFUND_1","status":"COMPLETED",'
                . '"links":[{"rel":"up","href":"https://api-m.paypal.com/v2/payments/captures/CAPTURE_1"}]}}';
            $type = (new PayPalWebhookEventRecognizer())->recognize(providerEventType: $name) ?? throw new \LogicException();
            $event = (new PayPalWebhookPayloadMapper())->map(input: $this->input(body: $body), type: $type);

            Assert::same($event->refund?->id, 'REFUND_1');
            Assert::same($event->payment->id, 'CAPTURE_1');
            Assert::same($event->payment->kind, 'capture');
            Assert::same($event->state, RefundState::Succeeded);
        }
    }

    /**
     * Payments v2 also reports a refund that is still pending (eCheck) and
     * one that failed (https://developer.paypal.com/api/rest/webhooks/event-names/);
     * the resource is the refund, as for REFUNDED.
     */
    #[DataProvider('refundLifecycleEventProvider')]
    public function mapsPendingAndFailedRefundEvents(string $name, string $status, RefundState $state): void
    {
        $body = '{"id":"WH-1","event_type":"' . $name . '","create_time":"2026-08-04T10:03:00Z","resource":{"id":"REFUND_1","status":"' . $status . '",'
            . '"links":[{"rel":"up","href":"https://api-m.paypal.com/v2/payments/captures/CAPTURE_1"}]}}';
        $type = (new PayPalWebhookEventRecognizer())->recognize(providerEventType: $name) ?? throw new \LogicException('Not recognized: ' . $name);
        $event = (new PayPalWebhookPayloadMapper())->map(input: $this->input(body: $body), type: $type);

        Assert::same($event->refund?->id, 'REFUND_1');
        Assert::same($event->payment->id, 'CAPTURE_1');
        Assert::same($event->state, $state);
        Assert::same($event->rawStatus, $status);
    }

    /** @return iterable<string, array{string, string, RefundState}> */
    public static function refundLifecycleEventProvider(): iterable
    {
        yield 'pending' => ['PAYMENT.REFUND.PENDING', 'PENDING', RefundState::Pending];
        yield 'failed' => ['PAYMENT.REFUND.FAILED', 'FAILED', RefundState::Failed];
    }

    /**
     * PayPal publishes no example of the PAYMENT.CAPTURE.REVERSED resource.
     * The adapter reads it as a refund linking its capture; anything else is
     * refused with a message that says the chargeback needs a capture read,
     * instead of a generic refund error.
     */
    public function refusesAReversalThatDoesNotLinkItsCaptureByName(): void
    {
        $body = '{"id":"WH-1","event_type":"PAYMENT.CAPTURE.REVERSED","create_time":"2026-08-04T10:03:00Z","resource":{"id":"CAPTURE_1","status":"REVERSED",'
            . '"links":[{"rel":"up","href":"https://api-m.paypal.com/v2/checkout/orders/ORDER_1"}]}}';
        $type = (new PayPalWebhookEventRecognizer())->recognize(providerEventType: 'PAYMENT.CAPTURE.REVERSED') ?? throw new \LogicException();

        Expect::exception(MalformedResponseException::class)->withMessage(
            'PayPal PAYMENT.CAPTURE.REVERSED resource does not link a capture; a chargeback on resource CAPTURE_1 needs a capture read to reconcile',
        );
        (new PayPalWebhookPayloadMapper())->map(input: $this->input(body: $body), type: $type);
    }

    public function refusesARefundEventWithoutTheCaptureLink(): void
    {
        $body = '{"id":"WH-1","event_type":"PAYMENT.CAPTURE.REFUNDED","create_time":"2026-08-04T10:03:00Z","resource":{"id":"REFUND_1","status":"COMPLETED"}}';
        $type = (new PayPalWebhookEventRecognizer())->recognize(providerEventType: 'PAYMENT.CAPTURE.REFUNDED') ?? throw new \LogicException();

        Expect::exception(MalformedResponseException::class)->withMessage('PayPal refund webhook must link the refunded capture');
        (new PayPalWebhookPayloadMapper())->map(input: $this->input(body: $body), type: $type);
    }

    public function mapsADeclinedCaptureEventToFailed(): void
    {
        $body = '{"id":"WH-1","event_type":"PAYMENT.CAPTURE.DECLINED","create_time":"2026-08-04T10:03:00Z","resource":{"id":"CAPTURE_1","status":"DECLINED"}}';
        $type = (new PayPalWebhookEventRecognizer())->recognize(providerEventType: 'PAYMENT.CAPTURE.DECLINED') ?? throw new \LogicException();

        Assert::same((new PayPalWebhookPayloadMapper())->map(input: $this->input(body: $body), type: $type)->state, PaymentState::Failed);
    }

    public function wrapsAValueObjectRefusalAsMalformed(): void
    {
        $body = '{"id":"WH-1","event_type":"PAYMENT.CAPTURE.PENDING","create_time":"2026-08-04T10:03:00Z","resource":{"id":"CAPTURE_1","status":"' . str_repeat('S', 256) . '"}}';
        $type = (new PayPalWebhookEventRecognizer())->recognize(providerEventType: 'PAYMENT.CAPTURE.PENDING') ?? throw new \LogicException();

        Expect::exception(MalformedResponseException::class)
            ->withMessage('PayPal response contains a value the payment contract rejects: Observed raw status must not exceed 255 bytes');
        (new PayPalWebhookPayloadMapper())->map(input: $this->input(body: $body), type: $type);
    }

    /**
     * Opt-in freshness window on `PayPal-Transmission-Time`: a delivery whose
     * transmission is older (or newer) than the window is refused before the
     * network verification call. Off by default: PayPal does not document
     * whether a retry carries a fresh transmission time.
     */
    #[Property(runs: 200)]
    public function refusesATransmissionOutsideTheOptInWindowBeforeVerifying(int $offsetSeconds): void
    {
        $fresh = abs($offsetSeconds) <= 300;
        Classify::cover($fresh, 'inside the window', 14.0);
        Classify::cover(!$fresh, 'outside the window', 20.0);
        $verifier = Understudy::for(PayPalWebhookVerifierInterface::class);
        when(fn() => $verifier->verify(Arg::any()))->returns(true);
        $now = new \DateTimeImmutable('2026-08-04T10:01:00Z');
        $validator = new PayPalWebhookValidator(
            verifier: $verifier,
            clock: new FixedClock(now: $now),
            maximumTransmissionAgeSeconds: 300,
        );

        $result = $validator->validate(input: $this->inputAt(transmissionTime: $now->modify(sprintf('%+d seconds', $offsetSeconds))->format(\DATE_ATOM)));

        if ($fresh) {
            Assert::instanceOf($result, ValidWebhook::class);
            verify(fn() => $verifier->verify(Arg::any()), times: 1);

            return;
        }

        Assert::instanceOf($result, InvalidWebhook::class);
        Assert::same($result->reason, 'PayPal webhook transmission time is outside the allowed window');
        verify(fn() => $verifier->verify(Arg::any()), times: 0);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function refusesATransmissionOutsideTheOptInWindowBeforeVerifyingGenerators(): array
    {
        return ['offsetSeconds' => Gen::intBetween(-1_000, 1_000)];
    }

    /** @return iterable<string, array{int}> */
    public static function refusesATransmissionOutsideTheOptInWindowBeforeVerifyingExamples(): iterable
    {
        yield 'exactly the window, past' => [-300];
        yield 'exactly the window, future' => [300];
        yield 'one second past the window' => [-301];
        yield 'one second ahead of the window' => [301];
    }

    #[DataProvider('unreadableTransmissionTimeProvider')]
    public function refusesAnUnreadableTransmissionTimeWhenTheWindowIsOn(?string $time): void
    {
        $verifier = Understudy::for(PayPalWebhookVerifierInterface::class);
        $validator = new PayPalWebhookValidator(verifier: $verifier, clock: new FixedClock(), maximumTransmissionAgeSeconds: 300);

        $result = $validator->validate(input: $this->inputAt(transmissionTime: $time));

        Assert::instanceOf($result, InvalidWebhook::class);
        Assert::same($result->reason, 'PayPal-Transmission-Time header is missing or unreadable');
        verify(fn() => $verifier->verify(Arg::any()), times: 0);
    }

    /** @return iterable<string, array{?string}> */
    public static function unreadableTransmissionTimeProvider(): iterable
    {
        yield 'missing' => [null];
        yield 'not a date' => ['yesterday-ish'];
        yield 'empty' => [''];
    }

    public function ignoresTheTransmissionTimeByDefault(): void
    {
        $verifier = Understudy::for(PayPalWebhookVerifierInterface::class);
        when(fn() => $verifier->verify(Arg::any()))->returns(true);

        Assert::instanceOf(
            (new PayPalWebhookValidator(verifier: $verifier))->validate(input: $this->inputAt(transmissionTime: '2001-01-01T00:00:00Z')),
            ValidWebhook::class,
        );
    }

    #[DataProvider('invalidWindowProvider')]
    public function refusesAWindowWithoutAClockOrBelowOneSecond(?int $seconds, bool $clock, string $message): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage($message);
        new PayPalWebhookValidator(
            verifier: Understudy::for(PayPalWebhookVerifierInterface::class),
            clock: $clock ? new FixedClock() : null,
            maximumTransmissionAgeSeconds: $seconds,
        );
    }

    /** @return iterable<string, array{?int, bool, string}> */
    public static function invalidWindowProvider(): iterable
    {
        yield 'zero' => [0, true, 'PayPal webhook transmission window must be between 1 and 259200 seconds'];
        yield 'over three days' => [259_201, true, 'PayPal webhook transmission window must be between 1 and 259200 seconds'];
        yield 'window without clock' => [300, false, 'PayPal webhook transmission window needs a clock'];
    }

    /**
     * verify-webhook-signature caps every header-derived field
     * (notifications_webhooks_v1.json: auth_algo 100, cert_url 500,
     * transmission_id 50, transmission_sig 500, transmission_time 100). A
     * longer header can never verify, so it is an invalid delivery decided
     * here: no access token is fetched and no request leaves.
     */
    #[Property(runs: 300)]
    public function refusesAHeaderOverItsVerificationCapWithoutAnyCall(string $header, int $delta): void
    {
        $length = self::HEADER_CAPS[$header] + $delta;
        $fits = $delta <= 0;
        Classify::cover($fits, 'at or under the cap', 20.0);
        Classify::cover(!$fits, 'over the cap', 15.0);
        $tokens = Understudy::for(PayPalAccessTokenProviderInterface::class);
        when(fn() => $tokens->authentication())->returns(AuthContext::bearer(token: 'test-access-token'));
        $transport = $this->successTransport();
        $factory = new Psr17Factory();
        $verifier = new PayPalApiWebhookVerifier(webhookId: '8PT597110X687430LKGECATA', accessTokenProvider: $tokens, transport: $transport, requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory), responseDecoder: new PayPalResponseDecoder());
        $headers = [
            'PayPal-Auth-Algo' => 'SHA256withRSA',
            'PayPal-Cert-Url' => 'https://api.paypal.com/cert.pem',
            'PayPal-Transmission-Id' => 'transmission-1',
            'PayPal-Transmission-Sig' => 'signature-1',
            'PayPal-Transmission-Time' => '2026-08-04T10:01:00Z',
        ];
        $headers[$header] = str_repeat('a', $length);

        $verified = $verifier->verify(input: new WebhookInput(rawBody: Fixture::read(name: 'webhook-capture-completed'), provider: new PaymentProvider(value: 'paypal'), headers: $headers));

        Assert::same($verified, $fits);
        verify(fn() => $tokens->authentication(), times: $fits ? 1 : 0);
        verify(fn() => $transport->send(Arg::any()), times: $fits ? 1 : 0);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function refusesAHeaderOverItsVerificationCapWithoutAnyCallGenerators(): array
    {
        return [
            'header' => Gen::elements(array_keys(self::HEADER_CAPS)),
            'delta' => Gen::intBetween(-3, 3),
        ];
    }

    /** @return iterable<string, array{string, int}> */
    public static function refusesAHeaderOverItsVerificationCapWithoutAnyCallExamples(): iterable
    {
        foreach (array_keys(self::HEADER_CAPS) as $header) {
            yield $header . ' at the cap' => [$header, 0];
            yield $header . ' one over the cap' => [$header, 1];
        }
    }

    public function dropsTheCachedTokenWhenVerificationIsUnauthorized(): void
    {
        $tokens = Understudy::for(PayPalInvalidatableAccessTokenProviderInterface::class);
        when(fn() => $tokens->authentication())->returns(AuthContext::bearer(token: 'stale-token'));
        $transport = Understudy::for(TransportInterface::class);
        when(fn() => $transport->send(Arg::any()))->returns(new Response(status: 401, body: '{"name":"AUTHENTICATION_FAILURE","message":"Authentication failed","debug_id":"d1"}'));
        $factory = new Psr17Factory();
        $verifier = new PayPalApiWebhookVerifier(webhookId: '8PT597110X687430LKGECATA', accessTokenProvider: $tokens, transport: $transport, requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory), responseDecoder: new PayPalResponseDecoder());

        try {
            $verifier->verify(input: $this->input());
            Assert::fail('Expected the 401 to be raised');
        } catch (UnauthorizedException) {
        }

        verify(fn() => $tokens->invalidate(), times: 1);
        verify(fn() => $transport->send(Arg::any()), times: 1);
    }

    public function aFailureToDropTheTokenDoesNotReplaceTheUnauthorizedAnswer(): void
    {
        $tokens = Understudy::for(PayPalInvalidatableAccessTokenProviderInterface::class);
        when(fn() => $tokens->authentication())->returns(AuthContext::bearer(token: 'stale-token'));
        when(fn() => $tokens->invalidate())->throws(new \RuntimeException('cache down'));
        $transport = Understudy::for(TransportInterface::class);
        when(fn() => $transport->send(Arg::any()))->returns(new Response(status: 401, body: '{}'));
        $factory = new Psr17Factory();
        $verifier = new PayPalApiWebhookVerifier(webhookId: '8PT597110X687430LKGECATA', accessTokenProvider: $tokens, transport: $transport, requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory), responseDecoder: new PayPalResponseDecoder());

        Expect::exception(UnauthorizedException::class);

        $verifier->verify(input: $this->input());
    }

    private function inputAt(?string $transmissionTime): WebhookInput
    {
        $headers = [
            'PayPal-Auth-Algo' => 'SHA256withRSA',
            'PayPal-Cert-Url' => 'https://api.paypal.com/cert.pem',
            'PayPal-Transmission-Id' => 'transmission-1',
            'PayPal-Transmission-Sig' => 'signature-1',
        ];
        if ($transmissionTime !== null) {
            $headers['PayPal-Transmission-Time'] = $transmissionTime;
        }

        return new WebhookInput(rawBody: Fixture::read(name: 'webhook-capture-completed'), provider: new PaymentProvider(value: 'paypal'), headers: $headers);
    }

    private function input(?string $body = null): WebhookInput
    {
        return new WebhookInput(rawBody: $body ?? Fixture::read(name: 'webhook-capture-completed'), provider: new PaymentProvider(value: 'paypal'), headers: [
            'PayPal-Auth-Algo' => 'SHA256withRSA',
            'PayPal-Cert-Url' => 'https://api.paypal.com/cert.pem',
            'PayPal-Transmission-Id' => 'transmission-1',
            'PayPal-Transmission-Sig' => 'signature-1',
            'PayPal-Transmission-Time' => '2026-08-04T10:01:00Z',
        ]);
    }
}
