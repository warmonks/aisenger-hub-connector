<?php

namespace Aisenger\HubConnector\Tests;

class EndpointsTest extends TestCase
{
    public function test_ping_reports_the_app_and_its_commerce_capabilities(): void
    {
        $this->hubCall('GET', '/hub/v1/ping')
            ->assertOk()
            ->assertExactJson([
                'app' => ['name' => 'Test store', 'version' => '1.4.0'],
                'capabilities' => ['commerce'],
                'commerce' => ['checkoutLink' => true, 'orderLookup' => true, 'codConfirm' => true, 'cancelOrder' => false, 'checkoutFields' => false, 'deliveryCheck' => false, 'placesOrders' => false],
            ]);
    }

    public function test_products_stock_and_checkout_come_from_the_apps_commerce_class(): void
    {
        $this->hubCall('GET', '/hub/v1/products')
            ->assertOk()
            ->assertJsonPath('items.0.price', ['amount' => 499900, 'currency' => 'INR'])
            ->assertJsonPath('nextCursor', null);
        $this->hubCall('GET', '/hub/v1/products/42')->assertOk()->assertJsonPath('title', 'Red silk saree');
        $this->hubCall('GET', '/hub/v1/stock?product=42&variant=v1')
            ->assertOk()
            ->assertJsonPath('variantId', 'v1')
            ->assertJsonPath('quantity', 3);
        $this->hubCall('POST', '/hub/v1/checkout-link', [
            'items' => [['productId' => '42', 'variantId' => null, 'quantity' => 2]],
            'customer' => ['phone' => '+919876543210', 'name' => 'Asha'],
            'reference' => '6f1c2a9e-0b7d-4c55-9a51-3c2f0d6e8b11',
        ])->assertOk()->assertJsonPath('total.amount', 999800);
        $this->assertSame(['6f1c2a9e-0b7d-4c55-9a51-3c2f0d6e8b11'], FakeCommerce::$references);
    }

    public function test_orders_lookup_and_cod_confirmation(): void
    {
        $this->hubCall('GET', '/hub/v1/orders/LC-1042')->assertOk()->assertJsonPath('status', 'shipped');
        $this->hubCall('GET', '/hub/v1/orders?phone=%2B919876543210')->assertOk()->assertJsonCount(1, 'items');
        $this->hubCall('POST', '/hub/v1/orders/LC-1042/confirm-cod', [])->assertOk();
        $this->assertSame(['LC-1042'], FakeCommerce::$confirmed);
    }

    public function test_missing_things_answer_404_with_the_apps_message(): void
    {
        $this->hubCall('GET', '/hub/v1/products/9')->assertNotFound()->assertJson(['message' => 'Product not found']);
        $this->hubCall('POST', '/hub/v1/orders/LC-1042/cancel', ['reason' => 'x'])
            ->assertNotFound()
            ->assertJson(['message' => 'Cancelling is not supported']);
    }

    public function test_invalid_input_is_refused(): void
    {
        $this->hubCall('POST', '/hub/v1/checkout-link', ['items' => []])->assertUnprocessable();
        $this->hubCall('GET', '/hub/v1/stock')->assertUnprocessable();
    }

    public function test_unsigned_forged_stale_and_replayed_requests_are_refused(): void
    {
        $this->getJson('/hub/v1/ping')->assertUnauthorized();
        $this->hubCall('GET', '/hub/v1/ping', [], null, 'hs_wrong')->assertUnauthorized();
        $this->hubCall('GET', '/hub/v1/ping', [], time() - 600)
            ->assertUnauthorized()
            ->assertJson(['message' => 'The request is too old: check the server clocks']);

        $now = time();
        $this->hubCall('GET', '/hub/v1/products/42', [], $now)->assertOk();
        $this->hubCall('GET', '/hub/v1/products/42', [], $now)
            ->assertUnauthorized()
            ->assertJson(['message' => 'This request was already received']);
    }

    public function test_it_refuses_everything_until_configured(): void
    {
        config(['hub.secret' => null]);
        $this->hubCall('GET', '/hub/v1/ping')->assertStatus(503);
    }
}
