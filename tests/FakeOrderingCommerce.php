<?php

namespace Aisenger\HubConnector\Tests;

use Aisenger\HubConnector\Contracts\PlacesOrders;
use Aisenger\HubConnector\Exceptions\CannotPlaceOrderException;
use Aisenger\HubConnector\Support\Hub;

/** The cake shop that also places orders from the Hub (connector 1.4.0). */
class FakeOrderingCommerce extends FakeFieldsCommerce implements PlacesOrders
{
    /** @var list<array<string, mixed>> */
    public static array $quotes = [];

    /** @var array<string, array<string, mixed>> Orders by Hub reference. */
    public static array $placed = [];

    public static int $placeCalls = 0;

    public function quoteOrder(array $items, ?array $customer, array $fields): array
    {
        self::$quotes[] = ['items' => $items, 'customer' => $customer, 'fields' => $fields];
        $pincode = $customer['address']['postalCode'] ?? null;

        return [
            'quoteId' => 'q-1',
            'expiresAt' => '2026-12-11T12:15:00+05:30',
            'lines' => [[
                'productId' => '42',
                'variantId' => 'v1',
                'title' => 'Red velvet cake (1 kg)',
                'quantity' => 1,
                'unitPrice' => Hub::money(850),
                'total' => Hub::money(850),
            ]],
            'subtotal' => Hub::money(850),
            'deliveryCharge' => Hub::money(50),
            'discount' => null,
            'tax' => null,
            'total' => Hub::money(900),
            'paymentMethods' => ['cod', 'prepaid'],
            'problems' => $pincode === null || $pincode === '682020'
                ? []
                : [['code' => 'not_deliverable', 'message' => 'We do not deliver to '.$pincode, 'productId' => null]],
        ];
    }

    public function placeOrder(array $items, array $customer, string $reference, array $fields, string $paymentMethod, string $quoteId): array
    {
        self::$placeCalls++;
        if ($quoteId !== 'q-1') {
            throw new CannotPlaceOrderException('The price changed; here is the new total.', 'quote_changed');
        }
        self::$placed[$reference] ??= [
            'order' => [
                'id' => 'WM-'.(100 + count(self::$placed)),
                'number' => 'WM-'.(100 + count(self::$placed)),
                'status' => $paymentMethod === 'cod' ? 'confirmed' : 'pending',
                'customerPhone' => $customer['phone'],
                'hubReference' => $reference,
            ],
            'paymentUrl' => $paymentMethod === 'prepaid' ? 'https://cakes.example.com/pay/'.$reference : null,
            'paymentExpiresAt' => null,
            'received' => ['items' => $items, 'customer' => $customer, 'fields' => $fields, 'paymentMethod' => $paymentMethod],
        ];

        $answer = self::$placed[$reference];
        unset($answer['received']);

        return $answer;
    }
}
