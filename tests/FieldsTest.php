<?php

namespace Aisenger\HubConnector\Tests;

use Aisenger\HubConnector\Support\Hub;

/** Checkout fields and delivery checks (connector 1.3.0), and stores that have neither. */
class FieldsTest extends TestCase
{
    private const LOCATION = ['latitude' => 9.97, 'longitude' => 76.28, 'name' => 'Home', 'address' => null];

    protected function setUp(): void
    {
        parent::setUp();
        FakeCommerce::$items = [];
        FakeCommerce::$references = [];
        FakeFieldsCommerce::$withFields = [];
        FakeFieldsCommerce::$queries = [];
    }

    private function cakeShop(): void
    {
        config(['hub.commerce' => FakeFieldsCommerce::class]);
    }

    private function link(array $extra = [], array $itemExtra = [])
    {
        return $this->hubCall('POST', '/hub/v1/checkout-link', [
            'items' => [['productId' => '42', 'variantId' => 'v1', 'quantity' => 1, ...$itemExtra]],
            'customer' => ['phone' => '+919876543210', 'name' => 'Asha'],
            'reference' => 'ref-1',
            ...$extra,
        ]);
    }

    public function test_a_store_without_fields_gets_exactly_the_items_it_always_got(): void
    {
        $this->link(['fields' => ['deliveryDate' => '2026-12-10']], ['fields' => ['cakeMessage' => 'Hi']])->assertOk();

        $this->assertSame([[['productId' => '42', 'variantId' => 'v1', 'quantity' => 1]]], FakeCommerce::$items);
        $this->hubCall('GET', '/hub/v1/checkout-fields')->assertOk()->assertExactJson(['fields' => []]);
        $this->hubCall('POST', '/hub/v1/delivery-check', ['postalCode' => '682020'])
            ->assertStatus(501)
            ->assertJson(['message' => 'This store does not answer delivery checks']);
    }

    public function test_ping_reports_fields_and_delivery_from_the_interfaces(): void
    {
        $this->cakeShop();
        $this->hubCall('GET', '/hub/v1/ping')
            ->assertOk()
            ->assertJsonPath('commerce.checkoutFields', true)
            ->assertJsonPath('commerce.deliveryCheck', true)
            ->assertJsonPath('commerce.checkoutLink', true);
    }

    public function test_the_store_declares_its_checkout_fields(): void
    {
        $this->cakeShop();
        $this->hubCall('GET', '/hub/v1/checkout-fields')
            ->assertOk()
            ->assertJsonCount(4, 'fields')
            ->assertJsonPath('fields.0', ['key' => 'deliveryDate', 'label' => 'Delivery date', 'type' => 'date', 'required' => true, 'maxDaysAhead' => 30])
            ->assertJsonPath('fields.1.type', 'time_slot');
    }

    public function test_checkout_and_item_values_reach_the_store(): void
    {
        $this->cakeShop();
        $this->link(
            ['fields' => ['deliveryDate' => '2026-12-10', 'timeSlot' => '16-18', 'pincode' => '682020', 'location' => self::LOCATION]],
            ['fields' => ['cakeMessage' => 'Happy birthday Asha', 'candles' => 3, 'giftWrap' => true]],
        )->assertOk()->assertJsonPath('url', 'https://cakes.example.com/whatsapp-cart/tok');

        $this->assertSame([[
            'items' => [[
                'productId' => '42',
                'variantId' => 'v1',
                'quantity' => 1,
                'fields' => ['cakeMessage' => 'Happy birthday Asha', 'candles' => 3, 'giftWrap' => true],
            ]],
            'fields' => ['deliveryDate' => '2026-12-10', 'timeSlot' => '16-18', 'pincode' => '682020', 'location' => self::LOCATION],
        ]], FakeFieldsCommerce::$withFields);
        $this->assertSame([], FakeCommerce::$items, 'the plain checkoutLink is not used');
    }

    public function test_without_values_the_store_still_gets_empty_fields(): void
    {
        $this->cakeShop();
        $this->link()->assertOk();
        $this->assertSame([], FakeFieldsCommerce::$withFields[0]['fields']);
        $this->assertSame([], FakeFieldsCommerce::$withFields[0]['items'][0]['fields']);
    }

    public function test_values_in_the_wrong_form_are_refused(): void
    {
        $this->cakeShop();
        $bad = [
            ['fields' => ['Bad Key' => 'x']],
            ['fields' => ['note' => str_repeat('a', 201)]],
            ['fields' => ['note' => ['nested' => 'array']]],
            ['fields' => ['location' => ['latitude' => 120, 'longitude' => 76.28]]],
            ['fields' => ['location' => ['latitude' => 9.9, 'longitude' => 76.2, 'extra' => 'x']]],
            ['fields' => ['a', 'b']],
            ['fields' => array_fill_keys(array_map(fn ($i) => "f{$i}", range(1, 11)), 'x')],
        ];
        foreach ($bad as $extra) {
            $this->link($extra)->assertUnprocessable();
        }
        $this->link([], ['fields' => ['cakeMessage' => str_repeat('a', 201)]])->assertUnprocessable();
        $this->assertSame([], FakeFieldsCommerce::$withFields);
    }

    public function test_delivery_check_passes_only_the_given_parts(): void
    {
        $this->cakeShop();
        $this->hubCall('POST', '/hub/v1/delivery-check', [
            'postalCode' => '682020',
            'date' => '2026-12-08',
            'location' => self::LOCATION,
            'items' => [['productId' => '42', 'variantId' => null, 'quantity' => 1, 'extra' => 'dropped']],
        ])
            ->assertOk()
            ->assertJsonPath('deliverable', true)
            ->assertJsonPath('slots.0', ['value' => '16-18', 'label' => '4–6 PM'])
            ->assertJsonPath('charge', ['amount' => 5000, 'currency' => 'INR']);
        $this->assertSame([
            'postalCode' => '682020',
            'location' => self::LOCATION,
            'date' => '2026-12-08',
            'items' => [['productId' => '42', 'variantId' => null, 'quantity' => 1]],
        ], FakeFieldsCommerce::$queries[0]);

        $this->hubCall('POST', '/hub/v1/delivery-check', ['postalCode' => '110001'])
            ->assertOk()
            ->assertJsonPath('deliverable', false);
        $this->assertSame(['postalCode' => '110001'], FakeFieldsCommerce::$queries[1]);
    }

    public function test_delivery_check_refuses_bad_input(): void
    {
        $this->cakeShop();
        $this->hubCall('POST', '/hub/v1/delivery-check', ['date' => '8 Dec'])->assertUnprocessable();
        $this->hubCall('POST', '/hub/v1/delivery-check', ['location' => ['latitude' => 'x', 'longitude' => 1]])->assertUnprocessable();
        $this->hubCall('POST', '/hub/v1/delivery-check', ['postalCode' => str_repeat('1', 13)])->assertUnprocessable();
        $this->assertSame([], FakeFieldsCommerce::$queries);
    }

    public function test_new_routes_need_the_signature_too(): void
    {
        $this->cakeShop();
        $this->getJson('/hub/v1/checkout-fields')->assertUnauthorized();
        $this->postJson('/hub/v1/delivery-check', ['postalCode' => '682020'])->assertUnauthorized();
        $this->assertSame([], FakeFieldsCommerce::$queries);
    }

    public function test_the_field_helper_catches_mistakes_early(): void
    {
        $this->assertSame(
            ['key' => 'shape', 'label' => 'Shape', 'type' => 'select', 'required' => true, 'options' => [['value' => 'heart', 'label' => 'Heart']]],
            Hub::field('shape', 'Shape', 'select', true, ['options' => [Hub::option('heart', 'Heart')]]),
        );
        foreach ([
            fn () => Hub::field('Cake Message', 'x', 'text'),
            fn () => Hub::field('note', 'x', 'textarea'),
            fn () => Hub::field('note', 'x', 'text', false, ['colour' => 'red']),
            fn () => Hub::field('shape', 'x', 'select'),
            fn () => Hub::field('timeSlot', 'x', 'time_slot', true, ['options' => [Hub::option('am')]]),
        ] as $mistake) {
            try {
                $mistake();
                $this->fail('Expected the helper to refuse this field');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
