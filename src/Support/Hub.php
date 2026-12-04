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
