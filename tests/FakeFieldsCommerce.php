<?php

namespace Aisenger\HubConnector\Tests;

use Aisenger\HubConnector\Contracts\CheckoutFields;
use Aisenger\HubConnector\Contracts\ChecksDelivery;
use Aisenger\HubConnector\Support\Hub;

/** The test store with checkout fields and delivery checks: a cake shop. */
class FakeFieldsCommerce extends FakeCommerce implements CheckoutFields, ChecksDelivery
{
    /** @var list<array{items: array<mixed>, fields: array<mixed>}> */
    public static array $withFields = [];

    /** @var list<array<string, mixed>> */
    public static array $queries = [];

    public function checkoutFields(): array
    {
        return [
            Hub::field('deliveryDate', 'Delivery date', 'date', true, ['maxDaysAhead' => 30]),
            Hub::field('timeSlot', 'Delivery time', 'time_slot', true),
            Hub::field('pincode', 'Pincode', 'postal_code', true),
            Hub::field('location', 'Delivery location', 'location'),
        ];
    }

    public function checkoutLinkWithFields(array $items, ?array $customer, ?string $reference, array $fields): array
    {
        self::$withFields[] = ['items' => $items, 'fields' => $fields];

        return ['url' => 'https://cakes.example.com/whatsapp-cart/tok', 'total' => Hub::money(850), 'expiresAt' => null];
    }

    public function checkDelivery(array $query): array
    {
        self::$queries[] = $query;

        return [
            'deliverable' => ($query['postalCode'] ?? '') === '682020',
            'earliestDate' => '2026-12-08',
            'slots' => [Hub::option('16-18', '4–6 PM')],
            'charge' => Hub::money(50),
            'message' => null,
        ];
    }
}
