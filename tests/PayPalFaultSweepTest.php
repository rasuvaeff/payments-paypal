<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\SimpleCache\CacheInterface;
use Rasuvaeff\Payments\CreateRefundRequest;
use Rasuvaeff\Payments\FormRequestBuilder;
use Rasuvaeff\Payments\JsonRequestBuilder;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentException;
use Rasuvaeff\Payments\PaymentProvider;
use Rasuvaeff\Payments\PaymentReference;
use Rasuvaeff\Payments\TransportException;
use Rasuvaeff\Payments\TransportInterface;
use Rasuvaeff\Payments\UnauthorizedException;
use Rasuvaeff\PaymentsPayPal\PayPalCredentials;
use Rasuvaeff\PaymentsPayPal\PayPalGateway;
use Rasuvaeff\PaymentsPayPal\PayPalOAuthTokenProvider;
use Rasuvaeff\PaymentsPayPal\PayPalPsr16TokenProvider;
use Rasuvaeff\PaymentsPayPal\PayPalResponseDecoder;
use Rasuvaeff\PropertyTesting\Sim\FaultMode;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\FaultSweep;
use Rasuvaeff\PropertyTesting\Sim\FaultSweepReport;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Invocation;
use Rasuvaeff\Understudy\Understudy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

use function Rasuvaeff\Understudy\when;

/**
 * Fails every request and every cache call in turn, alone and in pairs.
 */
#[Test]
#[Covers(PayPalGateway::class)]
#[Covers(PayPalPsr16TokenProvider::class)]
final class PayPalFaultSweepTest
{
    public function aRefundThatWasMadeIsNeverReportedWithoutItsId(): void
    {
        $report = $this->sweep(static function (Faults $faults): void {
            $answered = false;
            $gateway = self::gateway($faults, static function (string $call) use (&$answered): Response {
                $answered = $answered || $call === 'refund';

                return match ($call) {
                    'token' => new Response(status: 200, body: '{"access_token":"token-1","expires_in":3600}'),
                    'refund' => new Response(status: 201, body: Fixture::read(name: 'refund-minimal')),
                    'read' => new Response(status: 200, body: Fixture::read(name: 'refund-completed')),
                };
            });

            try {
                self::check($gateway->createRefund(request: self::request())->refund->id === 'REFUND_1', 'another refund');
            } catch (PaymentException $exception) {
                $lost = \in_array('refund', $faults->fired(), strict: true);
                self::check(!$answered || $lost || ($exception->details['refund_id'] ?? null) === 'REFUND_1', 'the refund id is lost');
                self::check(array_diff($faults->fired(), ['cache.get', 'cache.set']) !== [], 'a cache failure stopped the refund');
            }
        });

        Assert::same($report->operations, ['cache.get', 'token', 'cache.set', 'refund', 'read']);
    }

    public function aCacheFailureNeverHidesARevokedToken(): void
    {
        $report = $this->sweep(static function (Faults $faults): void {
            $gateway = self::gateway($faults, static fn(string $call): Response => $call === 'token'
                ? new Response(status: 200, body: '{"access_token":"token-1","expires_in":3600}')
                : new Response(status: 401, body: '{}'));

            try {
                $gateway->createRefund(request: self::request());
            } catch (UnauthorizedException) {
                return;
            } catch (TransportException) {
                self::check(array_intersect($faults->fired(), ['token', 'refund']) !== [], 'a transport failure nobody injected');

                return;
            }

            throw new SimulationViolation('the 401 is lost');
        });

        Assert::same($report->operations, ['cache.get', 'token', 'cache.set', 'refund', 'cache.delete']);
    }

    /** @param \Closure(Faults): void $scenario */
    private function sweep(\Closure $scenario): FaultSweepReport
    {
        return (new FaultSweep(
            failures: ['down' => static fn(string $operation, FaultMode $mode): \Throwable => str_starts_with($operation, 'cache.')
                ? new \RuntimeException($operation)
                : new TransportException($operation)],
            depth: 2,
        ))->run($scenario);
    }

    /** @param \Closure(string): Response $answer */
    private static function gateway(Faults $faults, \Closure $answer): PayPalGateway
    {
        $transport = Understudy::for(TransportInterface::class);
        when(fn() => $transport->send(Arg::any()))->answers(static function (Invocation $invocation) use ($faults, $answer): ResponseInterface {
            /** @var RequestInterface $request */
            $request = $invocation->args[0];
            $call = match (true) {
                str_ends_with($request->getUri()->getPath(), '/token') => 'token',
                $request->getMethod() === 'POST' => 'refund',
                default => 'read',
            };

            return $faults->around($call, static fn(): Response => $answer($call));
        });
        $entries = new ArrayCache();
        $cache = Understudy::for(CacheInterface::class);
        when(fn() => $cache->get(Arg::any()))->answers(static fn(Invocation $invocation): mixed => $faults->around('cache.get', static fn(): mixed => $entries->get($invocation->args[0])));
        when(fn() => $cache->set(Arg::any(), Arg::any(), Arg::any()))->answers(static fn(Invocation $invocation): bool => $faults->around('cache.set', static fn(): bool => $entries->set(...$invocation->args)));
        when(fn() => $cache->delete(Arg::any()))->answers(static fn(Invocation $invocation): bool => $faults->around('cache.delete', static fn(): bool => $entries->delete($invocation->args[0])));
        $factory = new Psr17Factory();
        $clock = new FixedClock();
        $tokens = new PayPalOAuthTokenProvider(
            credentials: new PayPalCredentials(clientId: 'client', clientSecret: 'secret'),
            transport: $transport,
            formRequestBuilder: new FormRequestBuilder(requestFactory: $factory, streamFactory: $factory),
            responseDecoder: new PayPalResponseDecoder(),
            clock: $clock,
        );

        return new PayPalGateway(
            accessTokenProvider: new PayPalPsr16TokenProvider(provider: $tokens, cache: $cache, clock: $clock, cacheKey: 'paypal.token'),
            transport: $transport,
            requestBuilder: new JsonRequestBuilder(requestFactory: $factory, streamFactory: $factory),
            responseDecoder: new PayPalResponseDecoder(),
            clock: $clock,
        );
    }

    private static function request(): CreateRefundRequest
    {
        return new CreateRefundRequest(
            operationId: new OperationId(value: 'refund-1'),
            payment: new PaymentReference(provider: new PaymentProvider(value: 'paypal'), id: 'CAPTURE_1', kind: 'capture'),
            idempotencyKey: 'refund-key',
        );
    }

    private static function check(bool $holds, string $violation): void
    {
        if (!$holds) {
            throw new SimulationViolation($violation);
        }
    }
}
