<?php

namespace Aisenger\HubConnector\Contracts;

/**
 * Optional (1.4.0+): implement this next to Commerce to let the assistant place orders in the
 * chat instead of sending a checkout link. The merchant turns it on in Aisenger; until then,
 * and whenever placing fails, the customer gets the checkout link as before.
 *
 * The flow:
 *  1. quoteOrder() prices the cart with your own rules: prices, delivery charge, coupons, tax.
 *     It saves nothing. The customer sees exactly your figures and taps Confirm.
 *  2. placeOrder() creates the order from that confirmed quote.
 *     - cod: create it as a confirmed cash-on-delivery order.
 *     - prepaid: create it unpaid and return your payment gateway's link for it. The customer
 *       pays on your page; card details never reach Aisenger. When the payment succeeds, send
 *       the usual order.status_changed event with payment.status = paid.
 *
 * Items and checkout field values have the same shape as in CheckoutFields. The customer is
 * ['phone' => E.164, 'name' => ?string, 'address' => ?array]; the address is
 * ['line1', 'line2', 'landmark', 'city', 'state', 'postalCode'] (only postalCode may be all
 * there is when quoting). Use Hub::money() for amounts.
 *
 * Throw CannotPlaceOrderException with words for the customer when you refuse: the slot just
 * filled, the quote expired, COD is not allowed for this order.
 */
interface PlacesOrders
{
    /**
     * Prices the cart without saving an order. Answer with:
     *  - quoteId: string, which placeOrder() receives back
     *  - expiresAt: ?string, ISO 8601 (15 minutes is a good default)
     *  - lines: list of [productId, variantId, title, quantity, unitPrice, total]
     *  - subtotal, deliveryCharge (?), discount (?), tax (?), total: money
     *  - paymentMethods: the ones this order may use, a subset of ['cod', 'prepaid']
     *  - problems: list of ['code' => string, 'message' => string, 'productId' => ?string];
     *    [] when the order can be placed. Codes: out_of_stock, not_deliverable,
     *    date_unavailable, slot_unavailable, minimum_not_met, other.
     *
     * @param  list<array{productId: string, variantId: ?string, quantity: int, fields: array<string, mixed>}>  $items
     * @param  array{phone: string, name: ?string, address: ?array<string, ?string>}|null  $customer
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function quoteOrder(array $items, ?array $customer, array $fields): array;

    /**
     * Creates the order. The same $reference twice must return the same order, never a
     * second one: save it on the order (it is also the order's hubReference). Check the cart
     * still matches the quote; if the price changed, throw CannotPlaceOrderException with
     * code 'quote_changed'.
     *
     * Answer with:
     *  - order: the order, shaped as in getOrder(), with hubReference set
     *  - paymentUrl: ?string, required for prepaid
     *  - paymentExpiresAt: ?string, ISO 8601
     *
     * @param  list<array{productId: string, variantId: ?string, quantity: int, fields: array<string, mixed>}>  $items
     * @param  array{phone: string, name: string, address: array<string, ?string>}  $customer
     * @param  array<string, mixed>  $fields
     * @param  'cod'|'prepaid'  $paymentMethod
     * @return array<string, mixed>
     */
    public function placeOrder(array $items, array $customer, string $reference, array $fields, string $paymentMethod, string $quoteId): array;
}
