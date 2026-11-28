<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsPayPal\Internal;

use Rasuvaeff\Payments\MalformedResponseException;

/** @internal */
final class PayPalPayload
{
    /**
     * @param array<string, mixed> $payload
     * @return non-empty-string
     */
    public static function string(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;

        if (!is_string($value) || $value === '') {
            throw new MalformedResponseException('PayPal response field "' . $key . '" must be a non-empty string');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function object(array $payload, string $key): array
    {
        $value = $payload[$key] ?? null;

        if (!$value instanceof \stdClass) {
            throw new MalformedResponseException('PayPal response field "' . $key . '" must be an object');
        }

        return self::fields(object: $value);
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<array<string, mixed>>
     */
    public static function objectList(array $payload, string $key): array
    {
        $value = $payload[$key] ?? null;

        if (!is_array($value) || !array_is_list($value)) {
            throw new MalformedResponseException('PayPal response field "' . $key . '" must be a list');
        }

        $result = [];
        foreach ($value as $item) {
            if (!$item instanceof \stdClass) {
                throw new MalformedResponseException('PayPal response field "' . $key . '" must contain objects');
            }
            $result[] = self::fields(object: $item);
        }

        return $result;
    }

    /**
     * The members of a decoded JSON object. Every JSON member name is a
     * string; PHP may hand a numeric one back as an int key, which only ever
     * fails a lookup by name.
     *
     * @return array<string, mixed>
     */
    public static function fields(\stdClass $object): array
    {
        /** @var array<string, mixed> $fields */
        $fields = get_object_vars($object);

        return $fields;
    }

    private function __construct() {}
}
