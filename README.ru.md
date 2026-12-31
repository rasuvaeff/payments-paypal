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

PHP 8.3-8.6, `rasuvaeff/payments` `^0.5` и настроенный транспорт на базе PSR-18.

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
use Rasuvaeff\PaymentsPayPal\PayPalGatewayConfig;
use Rasuvaeff\PaymentsPayPal\PayPalGatewayFactory;

$gateway = PayPalGatewayFactory::withCachedOAuth(
    credentials: new PayPalCredentials(clientId: $id, clientSecret: $secret),
    client: $psr18Client,
    requestFactory: $psr17Factory,   // реализует обе фабрики — request и stream
    clock: $clock,
    config: new PayPalGatewayConfig(apiBaseUri: 'https://api-m.sandbox.paypal.com', sandbox: true),
);
```

### Одобрение покупателем и возврат

Платёж PayPal покупатель одобряет на странице PayPal, поэтому создание заказа —
только первый шаг. Передайте, куда PayPal должен отправить покупателя после
этого:

```php
$attempt = $gateway->createPayment(new CreatePaymentRequest(
    operationId: new OperationId(value: 'order-2026-0001'),
    amount: new Money(minorUnits: 2599, currency: 'USD'),
    returnUrl: 'https://shop.example/orders/2026-0001/paypal-return',
    cancelUrl: 'https://shop.example/orders/2026-0001/paypal-cancel',
));

// $attempt->nextAction — RedirectToUrl со ссылкой на одобрение
```

Оба адреса уходят как `payment_source.paypal.experience_context.return_url` и
`cancel_url`; каждый необязателен и отправляется, только если задан. Без
`returnUrl` у PayPal нет вашего адреса, на который вернуть покупателя, и
редирект-поток работает только тогда, когда одобрением управляет JS SDK PayPal
на вашей странице.

Когда покупатель попал на адрес возврата, сам URL ничего не доказывает. Дальше:

1. `retrievePayment()` со ссылкой на заказ. Одобренный заказ —
   `RequiresCapture`.
2. `capturePayment()` с ключом идемпотентности, который вы сохранили, чтобы
   после таймаута повторить с тем же ключом.
3. Сохраните ссылку, которую вернул capture (kind `capture`): возвраты и
   вебхуки `PAYMENT.CAPTURE.*` адресуются по id capture, а не заказа.

Новый заказ приходит как `Pending` или `RequiresAction` — в зависимости от
статуса, которым ответил PayPal (`CREATED` или `PAYER_ACTION_REQUIRED`); в обоих
случаях ссылка на одобрение лежит в `nextAction`. Не ждите `Canceled` для
заказа, который покупатель бросил: адаптер сообщает его только для заказа,
который PayPal пометил `VOIDED`, так что срок жизни неодобренного заказа
задавайте сами.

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

Ключ кэша обязан различаться для каждого client id и окружения, которые делят
один кэш: два провайдера с разными учётными данными под одним ключом читают
токен друг друга, и шлюз создаёт заказы на чужом аккаунте PayPal.
`withSharedCachedOAuth()` берёт это на себя — без `cacheKey` он выводит ключ из
client id и базового URI API (`PayPalCredentials::fingerprint()`), так что два
мерчант-аккаунта или sandbox и live не пересекаются. Переданный ключ
используется как есть. У `PayPalPsr16TokenProvider`, собранного вручную, по
умолчанию один константный ключ (`DEFAULT_CACHE_KEY`): передавайте свой
`cacheKey`, как только до кэша может добраться больше одного набора учётных
данных.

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
    webhookId: '8PT597110X687430LKGECATA', // id вебхука из Developer Dashboard
    accessTokenProvider: $cache,        // или любой токен-провайдер
    client: $psr18Client,
    requestFactory: $psr17Factory,
    clock: $clock,
    eventStore: $eventStore,
    eventAcceptance: new QueuedWebhookEventAcceptance(queue: $queue),
);
```

Webhook id — это id подписки на вебхуки (буквы и цифры, не больше 50, как
требует endpoint верификации), а не `WH-…` id события; всё остальное
конструктор отвергает с `InvalidArgumentException`, а не даёт каждой доставке
провалить верификацию.

`PayPalApiWebhookVerifier` также отвергает доставку, у которой заголовки
передачи длиннее, чем принимает endpoint верификации
(`notifications_webhooks_v1.json`): `PayPal-Auth-Algo` 100,
`PayPal-Cert-Url` 500, `PayPal-Transmission-Id` 50,
`PayPal-Transmission-Sig` 500, `PayPal-Transmission-Time` 100 байт. Такая
доставка не может пройти верификацию, поэтому это невалидный вебхук,
решённый локально: access-токен не запрашивается, запрос не отправляется.

Подпишите вебхук на `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.PENDING`,
`PAYMENT.CAPTURE.DECLINED` (`DENIED` — имя из Payments v1, тоже распознаётся),
`PAYMENT.CAPTURE.REFUNDED`, `PAYMENT.CAPTURE.REVERSED`,
`PAYMENT.REFUND.PENDING`, `PAYMENT.REFUND.FAILED` и
`CHECKOUT.ORDER.APPROVED`
([event names](https://developer.paypal.com/api/rest/webhooks/event-names/)).
`REFUNDED`/`REVERSED` у capture и события `PAYMENT.REFUND.*` несут ресурс
рефанда и маппятся в наблюдение рефанда по связанному capture; reversal — это
чарджбэк, а `PAYMENT.REFUND.FAILED` — так сообщает о провале рефанд, который
был в ожидании (eCheck). Примера ресурса `REVERSED` PayPal не публикует:
адаптер читает его как рефанд со ссылкой на capture, а всё остальное отвергает
`MalformedResponseException` с упоминанием чарджбэка — сверяйте такое событие
через `retrievePayment()` по capture. `CHECKOUT.ORDER.COMPLETED` тоже
маппится, но PayPal шлёт его только маркетплейсам и платформам. Подпись PayPal
не истекает, поэтому защита от replay держится на event store: храните id
событий не меньше, чем PayPal повторяет доставку (3 дня). Окно свежести —
вторая линия по желанию:
`PayPalWebhookProcessorFactory::create(..., maximumTransmissionAgeSeconds: 900)`
(или `new PayPalWebhookValidator(verifier: ..., clock: ..., maximumTransmissionAgeSeconds: 900)`)
отвергает доставку, чей `PayPal-Transmission-Time` дальше этого от часов, ещё
до запроса верификации. По умолчанию окно выключено: PayPal не документирует,
приходит ли повторная доставка со свежим временем передачи; включайте его,
только проверив это на своих доставках.

### Валюты и суммы

`Money::$minorUnits` — минорная единица ISO 4217 (контракт ядра). PayPal пишет
суммы десятичной строкой с экспонентой ISO, кроме HUF и TWD — их он принимает
без дробной части ([PayPal currency codes](https://developer.paypal.com/reference/currency-codes/)):

| Валюта | Экспонента ISO | `value` у PayPal | Адаптер |
|---|---|---|---|
| HUF, TWD | 2 | целые единицы (`"1000"`) | сумму, не кратную 100, отвергает `InvalidArgumentException` до запроса; шлёт `minorUnits / 100`; при чтении умножает на 100 |
| JPY и другие с экспонентой 0 | 0 | `"500"` | как ISO |
| BHD, KWD и другие с экспонентой 3 | 3 | `"5.124"` | как ISO |
| остальные | 2 | `"25.99"` | как ISO |

### Ограничения

- Только автоматический capture: `CaptureMethod::Manual` (авторизовать сейчас,
  списать потом) отвергается; void/cancel нет.
- Частичного capture нет: `CapturePaymentRequest::$amount` отвергается.
- `CreateRefundRequest::$reason` уходит в PayPal как `note_to_payer`, который
  **видит покупатель** в уведомлении о возврате. Передавайте причину,
  написанную для клиента, или никакую; внутренние причины (признаки
  мошенничества, риск чарджбэка) храните у себя.
- Одна purchase unit и один capture на заказ (см. ниже).
- `retrievePayment()` принимает ссылку `order` (`/v2/checkout/orders/{id}`)
  или ссылку `capture`, которую возвращает `capturePayment()`
  (`/v2/payments/captures/{id}`), так что `PENDING` capture можно отслеживать.
- `PaymentAttempt::$capturedAmount` — захваченная сумма брутто, как
  `amount_received` у Stripe: рефанды её не уменьшают. Capture в статусе
  `COMPLETED`, `PARTIALLY_REFUNDED` или `REFUNDED` даёт полную сумму (рефанды —
  отдельные ресурсы, сверяйте их через `RefundAttempt`); `PENDING`, `DECLINED`
  и `FAILED` — ноль, как и ещё не захваченный заказ; `null`, если ответ не
  говорит, — заказ `COMPLETED` без capture в ответе или недокументированный
  статус capture.

### Чего этот адаптер не покрывает

Помимо ограничений выше, вне адаптера остаются такие части запроса и PayPal:

| Не покрыто | Примечания |
|---|---|
| `metadata`, `customer`, `confirmationMethod` запроса на создание | не отправляются; `operationId` уходит как `custom_id`, если укладывается в 127 символов |
| Позиции, разбивка суммы, доставка, данные плательщика | заказ несёт одну сумму и необязательное описание |
| Комиссии, нетто-сумма, seller protection | из ответа не читаются |
| Authorize, void, reauthorize | см. «Ограничения» |
| Vault и сохранённые методы, подписки, billing agreements, выплаты | недоступны |
| Споры | события `CUSTOMER.DISPUTE.*` получают ответ «неизвестно» и игнорируются; следите за спорами в кабинете PayPal |
| Партнёрские заголовки (`PayPal-Partner-Attribution-Id`, `PayPal-Auth-Assertion`) | не отправляются |
| Локальная проверка подписи вебхука | каждая доставка проверяется вызовом PayPal (см. «Вебхуки») |
| Создание и список вебхуков | `webhook_id` каждого окружения берётся из кабинета |

Юнит-тесты работают на фикстурах, написанных вручную. С PayPal разговаривает
только sandbox-сьют (см. «Разработка»), и ему нужны ваши sandbox-учётные
данные: прогоните его и одно полное одобрение через свой чекаут до выхода в
прод.

### Идемпотентность, таймауты и ретраи

- `PayPal-Request-Id` несёт `idempotencyKey` запроса. Orders v2 (создание и
  capture заказа) принимает не более **108 символов**; более длинный ключ
  отвергается `InvalidArgumentException` до запроса (ядро допускает 255).
  Refund (Payments v2, до 10000) принимает любой ключ ядра. PayPal хранит request id около 6 часов, а не 24,
  как Stripe: ретрай позже повторит операцию.
- `CreatePaymentRequest` без ключа получает от ядра UUID из 36 символов, и
  адаптер его шлёт. Capture и refund шлют `PayPal-Request-Id`, только если ключ
  задан; передавайте стабильный ключ в каждый вызов, который может повториться.
- Адаптер не задаёт таймаутов и ничего не повторяет. Настройте таймаут
  PSR-18-клиента и повторяйте только вызовы с ключом.
- `409` с issue `PREVIOUS_REQUEST_IN_PROGRESS` (Payments v2: refund capture'а,
  capture и void авторизации) означает, что предыдущий вызов на том же
  ресурсе — обычно с тем же `PayPal-Request-Id` — ещё обрабатывается. Адаптер
  бросает `IdempotencyConflictException` ядра с `providerCode`
  `PREVIOUS_REQUEST_IN_PROGRESS`: единственный конфликт идемпотентности,
  который можно повторить, как `idempotency_key_in_use` у Stripe. Подождите и
  повторите с **тем же** ключом в пределах 6-часового окна PayPal: повтор
  вернёт результат первого вызова, а новый ключ сделает второй refund.
  Решает только issue; `409` Orders v2 без него — конфликт состояния (заказ
  нельзя провести в текущем состоянии), он остаётся обычным
  `PaymentException`, и повтор его не исправит.
- Проверка вебхука — синхронный вызов PayPal на каждую доставку внутри запроса,
  ответа на который ждёт PayPal: дайте этому клиенту короткий таймаут, чтобы
  медленный PayPal не превратился в медленные подтверждения и лавину повторов.
- На `401` gateway и верификатор вебхуков сбрасывают закэшированный
  access-токен (`PayPalCachedTokenProvider` и `PayPalPsr16TokenProvider`
  реализуют `PayPalInvalidatableAccessTokenProviderInterface::invalidate()`) и
  пробрасывают `UnauthorizedException` без ретрая; следующий вызов после
  ротации секрета или отзыва токена получит свежий токен. Повторяйте операцию
  сами, с тем же ключом идемпотентности. Если кэш не смог сбросить токен, вы всё
  равно получите `401`.
- Недоступный PSR-16 кэш токенов стоит одного запроса токена на вызов, но не
  останавливает вызовы.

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

Создание заказа, capture заказа и refund capture — все вызовы, которые
двигают или резервируют деньги, — отправляют `Prefer: return=representation`.
Ответ PayPal по умолчанию (`return=minimal`) несёт только id, статус и ссылки —
без purchase unit, `create_time`, captures и суммы рефанда, которые маппит
адаптер. Если refund всё же вернулся минимальным, адаптер один раз читает его
(`GET /v2/payments/refunds/{id}`, без `PayPal-Request-Id`), а не падает после
того, как деньги ушли. Если не удалось и это чтение, вы получите
`TransportException` с id рефанда в `$e->details['refund_id']`: рефанд принят,
прочитайте его через `retrieveRefund()` или повторите вызов с тем же ключом
идемпотентности.

## Безопасность

Credentials и OAuth-токены остаются в заголовках. В durable event попадают
только allow-listed scalar-наблюдения без raw body, подписей и credentials.

Webhook принимается только после ответа `SUCCESS` от verification endpoint
PayPal, и на верификацию уходит ровно то тело, которое пришло, — байт в байт.
Это важно: декодирование и повторное кодирование JSON в PHP не round-trip —
не-ASCII экранируется, пустой объект превращается в пустой массив, хвостовой
ноль исчезает, — так что пересериализованный документ не тот, который подписал
PayPal, и не тот, с которым потом работает маппер.

Access-токены остаются в памяти, пока вы не выбрали `PayPalPsr16TokenProvider`:
он кладёт токен в переданный PSR-16 кэш, так что относитесь к этому кэшу как к
хранилищу учётных данных. `PayPalAccessToken` и `PayPalCredentials`
помечают входы `#[\SensitiveParameter]`, что маскирует stack trace, и вдобавок
скрывают значение из `__debugInfo()` и запрещают `__serialize()` — именно дамп
или запись в кэш обычно и выпускают креденшал наружу, а атрибут там не работает.
`var_dump()`, `print_r()` и Symfony VarDumper (`dump()`/`dd()`, проверено на 8.2)
показывают `[REDACTED]`; `var_export()`, приведение `(array)` и дампер, который
не смотрит на `__debugInfo()`, читают приватные свойства напрямую — к этим
объектам их не применять. Токен — приватное свойство; доступ через `authentication()` или `token()`, когда
его нужно отдать кэшу.

## Примеры

См. [examples/](examples/) и версионированные векторы [fixtures/v1/](fixtures/v1/).

## Разработка

```bash
composer build
composer test:integration
composer mutation
```

`composer test:integration` ходит только в sandbox PayPal и пропускает каждый
шаг, для которого нет входных данных:

| Шаг | Нужно | Проверяет |
|---|---|---|
| создание и чтение заказа | `PAYPAL_CLIENT_ID`, `PAYPAL_CLIENT_SECRET` (sandbox-приложение) | `Prefer` на создании; пишет ссылку подтверждения в `build/paypal-sandbox-approve-url.txt` |
| capture, частичный и полный refund | всё выше плюс `PAYPAL_APPROVED_ORDER_ID` (подтвердите эту ссылку sandbox-покупателем) | `Prefer` на capture и refund, чтение рефанда, брутто `capturedAmount` после рефанда |
| верификация записанной доставки вебхука | всё выше плюс `PAYPAL_WEBHOOK_ID` и `PAYPAL_WEBHOOK_DELIVERY` (JSON-файл `{"headers": {...}, "body": "..."}`) | сетевую верификацию точных байтов и маппинг, например `PAYMENT.CAPTURE.REVERSED` |

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
