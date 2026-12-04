<?php

namespace Aisenger\HubConnector\Contracts;

/**
 * Your store, as the Hub sees it (SPEC §6.1). Implement it in App\Hub\HubCommerce (created by
 * `php artisan hub:install`) by mapping your own models; no table changes are needed.
 *
 * Every method returns plain arrays in the Hub's shapes:
 *  - money: ['amount' => int minor units, 'currency' => 'INR'] (use Hub::money(1299.00, 'INR'))
 *  - dates: ISO 8601 strings (use Hub::date($carbon))
 *  - phones: E.164, e.g. "+919876543210"
 * See the README for every field. Throw NotFoundException when an id does not exist.
 */
interface Commerce
{
    /**
     * What this store supports.
     *
     * @return array{checkoutLink: bool, orderLookup: bool, codConfirm: bool, cancelOrder: bool}
     */
    public function capabilities(): array;

    /**
     * Products for the Hub's catalog, a page at a time (about 100). Pass back the cursor you
     * returned; null when there are no more.
     *
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function listProducts(?string $cursor): array;

    /** @return array<string, mixed> One product (Hub Product shape). */
    public function getProduct(string $id): array;

    /**
     * Live stock and price, read just before the AI quotes a price or sends a checkout link.
     *
     * @return array{productId: string, variantId: ?string, inStock: bool, quantity: ?int, price: array{amount: int, currency: string}, checkedAt: string}
     */
    public function checkStock(string $productId, ?string $variantId): array;

    /**
     * A link to your own checkout with these items; the customer pays there. Keep
     * `$reference` on the order this checkout creates and return it as `hubReference`, so
     * the Hub links the order to the WhatsApp chat it started in.
     *
     * @param  list<array{productId: string, variantId: ?string, quantity: int}>  $items
     * @param  array{phone: string, name: ?string}|null  $customer
     * @return array{url: string, total: ?array{amount: int, currency: string}, expiresAt: ?string}
     */
    public function checkoutLink(array $items, ?array $customer, ?string $reference = null): array;

    /** @return array<string, mixed> One order (Hub Order shape, with delivery and shipments). */
    public function getOrder(string $id): array;

    /**
     * The customer's recent orders, newest first (about 10).
     *
     * @return list<array<string, mixed>>
     */
    public function findOrdersByPhone(string $phone): array;

    /** The customer confirmed a cash-on-delivery order on WhatsApp. */
    public function confirmCodOrder(string $id): void;

    /** Cancel an order (the Hub asks only after a manager approved it). */
    public function cancelOrder(string $id, string $reason): void;
}
