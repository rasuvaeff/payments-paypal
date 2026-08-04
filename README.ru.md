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

Для production-webhook соберите `PayPalApiWebhookVerifier`,
`PayPalWebhookValidator`, extractor/recognizer и payload mapper с core
`WebhookProcessor`.

## Безопасность

Credentials и OAuth-токены остаются в заголовках. Webhook принимается только
после ответа `SUCCESS` от verification endpoint PayPal. В durable event попадают
только allow-listed scalar-наблюдения без raw body, подписей и credentials.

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
