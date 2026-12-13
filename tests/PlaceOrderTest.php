<?php

namespace Aisenger\HubConnector\Tests;

/** Quoting and placing orders from the Hub (connector 1.4.0), and stores that cannot. */
class PlaceOrderTest extends TestCase
{
    private const ADDRESS = [
        'line1' => '12 Rose Villa',
        'line2' => 'MG Road',
        'landmark' => 'Near the church',
        'city' => 'Kochi',
        'state' => 'Kerala',
        'postalCode' => '682020',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        FakeOrderingCommerce::$quotes = [];
        FakeOrderingCommerce::$placed = [];
        FakeOrderingCommerce::$placeCalls = 0;
    }

    private function orderingShop(): void
    {
        config(['hub.commerce' => FakeOrderingCommerce::class]);
    }

    private function place(array $extra = [], ?int $now = null)
    {
        return $this->hubCall('POST', '/hub/v1/orders', [
            'items' => [['productId' => '42', 'variantId' => 'v1', 'quantity' => 1, 'fields' => ['cakeMessage' => 'Happy birthday']]],
            'customer' => ['phone' => '+919876543210', 'name' => 'Asha', 'address' => self::ADDRESS],
            'fields' => ['deliveryDate' => '2026-12-12', 'timeSlot' => '16-18'],
            'reference' => 'ref-1',
            'paymentMethod' => 'cod',
            'quoteId' => 'q-1',
            ...$extra,
        ], $now);
    }

    public function test_a_store_that_does_not_place_orders_says_so(): void
    {
        $this->hubCall('GET', '/hub/v1/ping')->assertOk()->assertJsonPath('commerce.placesOrders', false);
        $this->hubCall('POST', '/hub/v1/order-quote', ['items' => [['productId' => '42', 'quantity' => 1]]])
            ->assertStatus(501)
            ->assertJson(['message' => 'This store does not place orders from the Hub']);
        $this->place()->assertStatus(501);
    }

    public function test_ping_reports_placing_from_the_interface(): void
    {
        $this->orderingShop();
        $this->hubCall('GET', '/hub/v1/ping')->assertOk()->assertJsonPath('commerce.placesOrders', true);
    }

    public function test_the_store_prices_a_quote_with_only_a_pincode(): void
    {
        $this->orderingShop();
        $this->hubCall('POST', '/hub/v1/order-quote', [
            'items' => [['productId' => '42', 'variantId' => 'v1', 'quantity' => 1, 'unknown' => 'dropped']],
            'customer' => ['phone' => '+919876543210', 'address' => ['postalCode' => '682020']],
            'fields' => ['deliveryDate' => '2026-12-12'],
        ])
            ->assertOk()
            ->assertJsonPath('quoteId', 'q-1')
            ->assertJsonPath('total', ['amount' => 90000, 'currency' => 'INR'])
            ->assertJsonPath('problems', []);

        $this->assertSame([
            'items' => [['productId' => '42', 'variantId' => 'v1', 'quantity' => 1, 'fields' => []]],
            'customer' => [
                'phone' => '+919876543210',
                'name' => null,
                'address' => ['line1' => null, 'line2' => null, 'landmark' => null, 'city' => null, 'state' => null, 'postalCode' => '682020'],
            ],
            'fields' => ['deliveryDate' => '2026-12-12'],
        ], FakeOrderingCommerce::$quotes[0]);
    }

    public function test_a_quote_carries_the_stores_problems(): void
    {
        $this->orderingShop();
        $this->hubCall('POST', '/hub/v1/order-quote', [
            'items' => [['productId' => '42', 'quantity' => 1]],
            'customer' => ['phone' => '+919876543210', 'address' => ['postalCode' => '110001']],
        ])->assertOk()->assertJsonPath('problems.0.code', 'not_deliverable');
    }

    public function test_placing_needs_a_name_and_a_full_address(): void
    {
        $this->orderingShop();
        $this->place(['customer' => ['phone' => '+919876543210', 'address' => ['postalCode' => '682020']]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer.name', 'customer.address.line1', 'customer.address.city']);
        $this->place(['paymentMethod' => 'card'])->assertStatus(422)->assertJsonValidationErrors(['paymentMethod']);
        $this->place(['quoteId' => null])->assertStatus(422)->assertJsonValidationErrors(['quoteId']);
        $this->assertSame(0, FakeOrderingCommerce::$placeCalls);
    }

    public function test_a_cod_order_is_placed_once_per_reference(): void
    {
        $this->orderingShop();
        $this->place()
            ->assertOk()
            ->assertJsonPath('order.number', 'WM-100')
            ->assertJsonPath('order.status', 'confirmed')
            ->assertJsonPath('order.hubReference', 'ref-1')
            ->assertJsonPath('paymentUrl', null);
        // A retry (a timeout, a double tap) returns the same order. It is signed a second later,
        // as a real retry is: an identical signed request is refused as a replay.
        $this->place([], time() + 1)->assertOk()->assertJsonPath('order.number', 'WM-100');
        $this->assertCount(1, FakeOrderingCommerce::$placed);

        $received = FakeOrderingCommerce::$placed['ref-1']['received'];
        $this->assertSame(self::ADDRESS, $received['customer']['address']);
        $this->assertSame(['cakeMessage' => 'Happy birthday'], $received['items'][0]['fields']);
        $this->assertSame(['deliveryDate' => '2026-12-12', 'timeSlot' => '16-18'], $received['fields']);
    }

    public function test_a_prepaid_order_comes_back_with_the_stores_payment_link(): void
    {
        $this->orderingShop();
        $this->place(['reference' => 'ref-2', 'paymentMethod' => 'prepaid'])
            ->assertOk()
            ->assertJsonPath('order.status', 'pending')
            ->assertJsonPath('paymentUrl', 'https://cakes.example.com/pay/ref-2');
    }

    public function test_a_refusal_reaches_the_hub_with_its_reason(): void
    {
        $this->orderingShop();
        $this->place(['quoteId' => 'q-old'])
            ->assertStatus(409)
            ->assertExactJson(['message' => 'The price changed; here is the new total.', 'code' => 'quote_changed']);
    }

    public function test_placing_is_signed_like_every_other_route(): void
    {
        $this->orderingShop();
        $this->hubCall('POST', '/hub/v1/orders', ['reference' => 'x'], null, 'wrong-secret')->assertStatus(401);
        $this->assertSame(0, FakeOrderingCommerce::$placeCalls);
    }
}
