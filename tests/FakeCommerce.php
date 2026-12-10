<?php

namespace Aisenger\HubConnector\Tests;

use Aisenger\HubConnector\Contracts\Commerce;
use Aisenger\HubConnector\Exceptions\NotFoundException;
use Aisenger\HubConnector\Support\Hub;

/** A tiny store for the tests: one saree and one order. */
class FakeCommerce implements Commerce
{
    /** @var list<string> */
    public static array $confirmed = [];

    /** @var list<?string> References the Hub sent with checkout links. */
    public static array $references = [];

    /** @var list<list<array<string, mixed>>> Items each checkout link received. */
    public static array $items = [];

    public function capabilities(): array
    {
        return ['checkoutLink' => true, 'orderLookup' => true, 'codConfirm' => true, 'cancelOrder' => false];
    }

    public function listProducts(?string $cursor): array
    {
        return ['items' => [$this->getProduct('42')], 'nextCursor' => null];
    }

    public function getProduct(string $id): array
    {
        if ($id !== '42') {
            throw new NotFoundException('Product not found');
        }

        return [
            'id' => '42',
            'title' => 'Red silk saree',
            'description' => 'Kanchipuram silk',
            'images' => ['https://store.example.com/42.jpg'],
            'category' => 'Sarees',
            'url' => 'https://store.example.com/p/42',
            'price' => Hub::money(4999),
            'variants' => [],
            'active' => true,
            'updatedAt' => '2026-11-03T10:00:00+00:00',
        ];
    }

    public function checkStock(string $productId, ?string $variantId): array
    {
        return [
            'productId' => $productId,
            'variantId' => $variantId,
            'inStock' => true,
            'quantity' => 3,
            'price' => Hub::money(4999),
            'checkedAt' => '2026-11-03T10:00:00+00:00',
        ];
    }

    public function checkoutLink(array $items, ?array $customer, ?string $reference = null): array
    {
        self::$references[] = $reference;
        self::$items[] = $items;

        return ['url' => 'https://store.example.com/checkout/abc', 'total' => Hub::money(4999 * $items[0]['quantity']), 'expiresAt' => null];
    }

    public function getOrder(string $id): array
    {
        if ($id !== 'LC-1042') {
            throw new NotFoundException('Order not found');
        }

        return ['id' => 'LC-1042', 'number' => 'LC-1042', 'status' => 'shipped'];
    }

    public function findOrdersByPhone(string $phone): array
    {
        return $phone === '+919876543210' ? [$this->getOrder('LC-1042')] : [];
    }

    public function confirmCodOrder(string $id): void
    {
        $this->getOrder($id);
        self::$confirmed[] = $id;
    }

    public function cancelOrder(string $id, string $reason): void
    {
        throw new NotFoundException('Cancelling is not supported');
    }
}
