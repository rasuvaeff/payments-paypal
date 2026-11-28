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

`psr/simple-cache` опционален: ставьте его только для
`PayPalPsr16TokenProvider` (см. «Access-токены»). Больше ничто в пакете его не
касается.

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
$token = $provider->accessToken();                      // PayPalAccessToken: ->token(), ->expiresAt

$cache = new PayPalCachedTokenProvider(
    provider: $provider,
    clock: $clock,
    safetyMarginSeconds: 60,                            // обновлять за 60с; 0 отключает
);
```

**Под php-fpm этот кэш живёт один запрос.** Он экономит второй и третий вызов
внутри запроса — верификацию вебхука плюс вызов шлюза, — но контейнер умирает
вместе с запросом, и следующий обменяет свежий токен. Чтобы платить OAuth
round trip раз за *время жизни токена*, кэш должен пережить запрос: либо
долгоживущий воркер (RoadRunner, Swoole), либо общий токен через PSR-16:

```bash
composer require psr/simple-cache
```

```php
use Rasuvaeff\PaymentsPayPal\PayPalPsr16TokenProvider;

$shared = new PayPalPsr16TokenProvider(
    provider: $provider,
    cache: $psr16Cache,                                 // бэкенд, которому вы доверяете креденшалы
    clock: $clock,
    safetyMarginSeconds: 60,
);

// или весь стек одним вызовом:
$gateway = PayPalGatewayFactory::withSharedCachedOAuth(
    credentials: $credentials,
    cache: $psr16Cache,
    client: $psr18Client,
    requestFactory: $psr17Factory,
    clock: $clock,
);
```

Сохранённый TTL уже вычитает safety margin, поэтому попадание в кэш — это
токен, который PayPal ещё примет, даже если часы разошлись на этот margin.
Одновременные промахи могут обменять несколько токенов; каждый вызывающий всё
равно получит валидный.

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

### Одна purchase unit, один capture

Адаптер поддерживает одну purchase unit на заказ и один capture на заказ.
Заказ, несущий больше, отвергается с `MalformedResponseException`, а не
рапортуется по первому элементу: сумма unit становится
`PaymentAttempt::$amount` — той самой величиной, которую reconciliation сверяет
с суммой заказа, — и тихо взять первую из нескольких значит занизить платёж.
Заказы, которые создаёт этот пакет, всегда несут ровно одну unit, так что отказ
проявится только на заказах, собранных где-то ещё, или захваченных по частям.

### Статусы заказа и capture

PayPal помечает заказ `COMPLETED`, как только он захвачен, что бы ни случилось с
capture: eCheck на проверке или отклонённый capture лежат внутри заказа в
статусе `COMPLETED`. Поэтому завершённый заказ — из `retrievePayment()` или
вебхука `CHECKOUT.ORDER.COMPLETED` — получает состояние своего единственного
capture, а `rawStatus` несёт статус этого capture:

| Статус | `PaymentState` |
|---|---|
| заказ `PAYER_ACTION_REQUIRED` | `RequiresAction` |
| заказ `APPROVED` | `RequiresCapture` |
| заказ `VOIDED` | `Canceled` |
| заказ `COMPLETED`, capture `COMPLETED` / `PARTIALLY_REFUNDED` / `REFUNDED` | `Succeeded` |
| заказ `COMPLETED`, capture `PENDING` | `Processing` |
| заказ `COMPLETED`, capture `DECLINED` / `FAILED` | `Failed` (с `failure`) |
| заказ `COMPLETED` без capture в ответе или событии | `Processing` |
| всё остальное | `Pending` |

Возвращённый capture — всё равно успешный платёж; рефанд — отдельный ресурс.

Создание и capture заказа отправляют `Prefer: return=representation`. Ответ
PayPal по умолчанию (`return=minimal`) несёт только id, статус и ссылки — без
purchase unit, `create_time` и captures, которые маппит адаптер.

## Безопасность

Credentials и OAuth-токены остаются в заголовках. В durable event попадают
только allow-listed scalar-наблюдения без raw body, подписей и credentials.

Webhook принимается только после ответа `SUCCESS` от verification endpoint
PayPal, и на верификацию уходит ровно то тело, которое пришло, — байт в байт.
Это важно: декодирование и повторное кодирование JSON в PHP не round-trip —
не-ASCII экранируется, пустой объект превращается в пустой массив, хвостовой
ноль исчезает, — так что пересериализованный документ не тот, который подписал
PayPal, и не тот, с которым потом работает маппер.

Access-токены живут только в памяти. `PayPalAccessToken` и `PayPalCredentials`
помечают входы `#[\SensitiveParameter]`, что маскирует stack trace, и вдобавок
скрывают значение из `__debugInfo()` и запрещают `__serialize()` — именно дамп
или запись в кэш обычно и выпускают креденшал наружу, а атрибут там не работает.
Токен — приватное свойство; доступ через `authentication()` или `token()`, когда
его нужно отдать кэшу.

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
