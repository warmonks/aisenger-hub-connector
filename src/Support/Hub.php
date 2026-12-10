<?php

namespace Aisenger\HubConnector\Support;

use DateTimeInterface;
use Aisenger\HubConnector\Events\SendHubEvents;

/** Helpers for building Hub shapes, and for sending events by hand. */
final class Hub
{
    /** 1299.5 INR becomes ['amount' => 129950, 'currency' => 'INR']. */
    public static function money(float|int|string $amount, string $currency = 'INR'): array
    {
        return ['amount' => (int) round(((float) $amount) * 100), 'currency' => strtoupper($currency)];
    }

    public static function date(?DateTimeInterface $at): ?string
    {
        return $at?->format(DateTimeInterface::ATOM);
    }

    /**
     * Normalises a phone number to E.164, assuming India (+91) for 10-digit numbers.
     */
    public static function phone(?string $phone, string $defaultCountryCode = '91'): ?string
    {
        if ($phone === null) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if ($digits === '') {
            return null;
        }
        if (str_starts_with(trim($phone), '+')) {
            return '+'.$digits;
        }
        if (str_starts_with($digits, '00')) {
            return '+'.substr($digits, 2);
        }
        if (strlen($digits) === 10) {
            return '+'.$defaultCountryCode.$digits;
        }

        return '+'.ltrim($digits, '0');
    }

    public const FIELD_TYPES = ['text', 'number', 'boolean', 'select', 'date', 'time_slot', 'postal_code', 'location'];

    private const FIELD_EXTRAS = ['hint', 'options', 'maxLength', 'min', 'max', 'minDaysAhead', 'maxDaysAhead'];

    /**
     * A checkout or product field, e.g.
     * Hub::field('cakeMessage', 'Message on the cake', 'text', false, ['maxLength' => 30]),
     * Hub::field('deliveryDate', 'Delivery date', 'date', true, ['maxDaysAhead' => 30]),
     * Hub::field('shape', 'Shape', 'select', true, ['options' => [Hub::option('heart', 'Heart')]]).
     * A wrong key, type or extra throws here, in your code, not later in the Hub.
     *
     * @param  array<string, mixed>  $extra  hint, options (select), maxLength (text), min/max
     *                                       (number), minDaysAhead/maxDaysAhead (date)
     * @return array<string, mixed>
     */
    public static function field(string $key, string $label, string $type, bool $required = false, array $extra = []): array
    {
        if (preg_match(FieldValues::KEY, $key) !== 1) {
            throw new \InvalidArgumentException("Field key {$key} must be camelCase letters, digits or _, starting with a small letter (max 40)");
        }
        if (! in_array($type, self::FIELD_TYPES, true)) {
            throw new \InvalidArgumentException("Field {$key}: type must be one of ".implode(', ', self::FIELD_TYPES));
        }
        $unknown = array_diff(array_keys($extra), self::FIELD_EXTRAS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException("Field {$key}: unknown setting ".implode(', ', $unknown));
        }
        if (($type === 'select') !== isset($extra['options'])) {
            throw new \InvalidArgumentException("Field {$key}: only select fields have options, and they need them (time slots come from checkDelivery)");
        }

        return ['key' => $key, 'label' => $label, 'type' => $type, 'required' => $required, ...$extra];
    }

    /** @return array{value: string, label: string} */
    public static function option(string $value, ?string $label = null): array
    {
        return ['value' => $value, 'label' => $label ?? $value];
    }

    /**
     * Sends one event to the Hub on the queue, e.g.
     * Hub::event('shipment.updated', $order->id, ['orderId' => ..., 'shipment' => [...]]).
     *
     * @param  array<string, mixed>  $data
     */
    public static function event(string $type, string $subjectId, array $data): void
    {
        SendHubEvents::dispatchEvents([self::eventPayload($type, $subjectId, $data)]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{id: string, type: string, occurredAt: string, data: array<string, mixed>}
     */
    public static function eventPayload(string $type, string $subjectId, array $data): array
    {
        $occurredAt = now();

        return [
            // Unique per change, so a retried delivery is stored once by the Hub.
            'id' => substr(hash('sha256', $type.'|'.$subjectId.'|'.$occurredAt->format('Uu').'|'.json_encode($data)), 0, 40),
            'type' => $type,
            'occurredAt' => $occurredAt->format(DateTimeInterface::ATOM),
            'data' => $data,
        ];
    }
}
