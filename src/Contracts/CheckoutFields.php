<?php

namespace Aisenger\HubConnector\Contracts;

/**
 * Optional: implement this next to Commerce when your checkout needs extra details from the
 * customer, such as a delivery date, a pincode or the message on a cake. Nothing is
 * hardcoded in Aisenger: you declare the fields, the assistant asks for them, and the values
 * arrive with the checkout link. Leave it out and checkout links work exactly as before.
 *
 * Fields never change a price. An option that changes the price (eggless, 2 kg) is a variant.
 *
 *  - Checkout fields, asked once per order, come from checkoutFields().
 *  - Product fields go on the product itself: 'fields' => [Hub::field(...)] in getProduct()
 *    and listProducts(). Their values arrive on each item as $items[n]['fields'].
 *
 * Build each field with Hub::field(); see the README section "Checkout fields".
 */
interface CheckoutFields
{
    /**
     * The fields asked once per checkout (at most 10). Return [] when only products have
     * fields.
     *
     * @return list<array<string, mixed>>
     */
    public function checkoutFields(): array;

    /**
     * Used instead of Commerce::checkoutLink(). Save the values with the cart, so your
     * checkout page can show them and the order keeps them.
     *
     * Values are strings (dates as YYYY-MM-DD, a time slot as the value your delivery check
     * returned), numbers, booleans, or for a location
     * ['latitude' => float, 'longitude' => float, 'name' => ?string, 'address' => ?string].
     * The connector has checked their form; check them against your own rules too.
     *
     * @param  list<array{productId: string, variantId: ?string, quantity: int, fields?: array<string, mixed>}>  $items
     * @param  array{phone: string, name: ?string}|null  $customer
     * @param  array<string, mixed>  $fields  Checkout-level values, by field key.
     * @return array{url: string, total: ?array{amount: int, currency: string}, expiresAt: ?string}
     */
    public function checkoutLinkWithFields(array $items, ?array $customer, ?string $reference, array $fields): array;
}
