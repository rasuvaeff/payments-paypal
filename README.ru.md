# rasuvaeff/payments-paypal

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/payments-paypal/v/stable)](https://packagist.org/packages/rasuvaeff/payments-paypal)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/payments-paypal/downloads)](https://packagist.org/packages/rasuvaeff/payments-paypal)
[![Build](https://github.com/rasuvaeff/payments-paypal/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/payments-paypal/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/payments-paypal/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/payments-paypal/actions/workflows/static-analysis.yml)
![Psalm level](https://shepherd.dev/github/rasuvaeff/payments-paypal/level.svg)
[![License](https://poser.pugx.org/rasuvaeff/payments-paypal/license)](LICENSE.md)

Нейтральный к провайдеру адаптер PayPal Orders, capture, refund, OAuth и сетевой проверки webhook для PHP.

> Используете AI-ассистента? Компактный контракт API находится в [llms.txt](llms.txt).

## Требования

PHP 8.3-8.5, `rasuvaeff/payments` и настроенный транспорт на базе PSR-18.

## Установка

```bash
composer require rasuvaeff/payments-paypal
```

## Использование

Создайте `PayPalGateway` с `PayPalAccessTokenProviderInterface`, транспортом,
JSON builder, decoder и PSR clock. Для создания заказа используется
`PaymentMethodReference(id: 'paypal', kind: 'paypal')`. Capture возвращает
payment attempt со ссылкой вида `capture`; она передаётся в `CreateRefundRequest`.

Быстрее всего — через фабрику: она подключает PSR-18 клиент, JSON builder и
decoder ошибок PayPal из PSR-реализаций:

```php
use Rasuvaeff\PaymentsPayPal\PayPalCredentials;
use Rasuvaeff\PaymentsPayPal\PayPalGatewayFactory;

$gateway = PayPalGatewayFactory::withCachedOAuth(
    credentials: new PayPalCredentials(clientId: $id, clientSecret: $secret),
    client: $psr18Client,
    requestFactory: $psr17Factory,   // реализует обе фабрики — request и stream
    clock: $clock,
    config: new PayPalGatewayConfig(apiBaseUri: 'https://api-m.sandbox.paypal.com', sandbox: true),
);
```

### Access-токены

`PayPalOAuthTokenProvider` обменивает креденшалы при **каждом** вызове.
Оберните его в `PayPalCachedTokenProvider` (это и делает `withCachedOAuth`
выше), чтобы переиспользовать токен до margin'а до истечения срока,
отчитанного PayPal:

```php
use Rasuvaeff\PaymentsPayPal\PayPalCachedTokenProvider;
use Rasuvaeff\PaymentsPayPal\PayPalOAuthTokenProvider;

$provider = new PayPalOAuthTokenProvider(...);          // реализует PayPalExpiringAccessTokenProviderInterface
$token = $provider->accessToken();                      // PayPalAccessToken: ->token, ->expiresAt

$cache = new PayPalCachedTokenProvider(
    provider: $provider,
    clock: $clock,
    safetyMarginSeconds: 60,                            // обновлять за 60с; 0 отключает
);
```

Для своей композиции у `PayPalGatewayFactory::create()` есть параметр под любой
`PayPalAccessTokenProviderInterface`; ручная сборка `new PayPalGateway(...)`
тоже доступна.

### Вебхуки

Для production-webhook используйте фабрику — она собирает
`PayPalApiWebhookVerifier` (официальный сетевой verification endpoint),
`PayPalWebhookValidator`, extractor/recognizer и payload mapper вокруг core
`WebhookProcessor`. На вашей стороне остаётся только durable-граница —
event store и режим подтверждения:

```php
use Rasuvaeff\Payments\QueuedWebhookEventAcceptance;
use Rasuvaeff\PaymentsPayPal\PayPalWebhookProcessorFactory;

$processor = PayPalWebhookProcessorFactory::create(
    webhookId: 'WH_...',
    accessTokenProvider: $cache,        // или любой токен-провайдер
    client: $psr18Client,
    requestFactory: $psr17Factory,
    clock: $clock,
    eventStore: $eventStore,
    eventAcceptance: new QueuedWebhookEventAcceptance(queue: $queue),
);
```

## Безопасность

Credentials и OAuth-токены остаются в заголовках. Webhook принимается только
после ответа `SUCCESS` от verification endpoint PayPal. В durable event попадают
только allow-listed scalar-наблюдения без raw body, подписей и credentials.
Access-токены живут только в памяти — `PayPalAccessToken` помечен
`#[\SensitiveParameter]`, поэтому PHP маскирует его в stack trace.

## Примеры

См. [examples/](examples/) и версионированные векторы [fixtures/v1/](fixtures/v1/).

## Разработка

```bash
composer build
composer test:integration
composer mutation
```

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
