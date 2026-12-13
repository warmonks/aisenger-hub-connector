# aisenger/hub-connector

Connects a Laravel store to [Aisenger](https://aisenger.com), the WhatsApp AI assistant. Once connected, your customers can chat with your store on WhatsApp: the assistant finds products, checks live price and stock, sends a checkout link where they pay on your own website, and tells them about their order, delivery and tracking.

Your database does not change. You map your own models in one class, and the package does the rest: signed API routes for the Hub, and order and stock updates sent to it.

**Requirements:** PHP 8.1 or newer, Laravel 10, 11 or 12, a working queue and cache, and the store reachable on a public `https://` address.

## Contents

- [How it works](#how-it-works)
- [Setup, step by step](#setup-step-by-step)
- [Checklist before going live](#checklist-before-going-live)
- [Troubleshooting](#troubleshooting)
- [Updating](#updating)
- Reference: [routes](#how-the-hub-talks-to-the-app), [data shapes](#shapes), [events](#events)

## How it works

```
Customer on WhatsApp ──► Aisenger (AI) ──signed request──► your store /hub/v1/...
                                                            products, stock, checkout link, orders
Customer pays on your website (your checkout, your payment gateway)
Your store ──signed event──► Aisenger ──► WhatsApp: "Order confirmed ✅", shipped, delivered…
```

The assistant never takes payment in chat: it sends your checkout link, and your site handles payment as it does today.

## Setup, step by step

### Step 1. Install the package

Run these in your Laravel project's folder (the one with `artisan` and `composer.json`), on your development machine first.

If the package is on Packagist:

```bash
composer require aisenger/hub-connector
php artisan hub:install
```

If Composer says it cannot find the package, install it straight from GitHub. Add this to your `composer.json`, at the top level next to `"require"`:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/warmonks/aisenger-hub-connector" }
],
```

then run:

```bash
composer require aisenger/hub-connector:^1.1
php artisan hub:install
```

`hub:install` creates two files:

- `config/hub.php`, the settings (all read from `.env`)
- `app/Hub/HubCommerce.php`, where you map your store (step 3)

### Step 2. Connect the store in Aisenger

1. In Aisenger, open **Settings → Integrations → Connect a Laravel app**.
2. Enter your store's address, for example `https://shop.example.com`. The Hub calls `https://shop.example.com/hub/v1/...`, so it must be public and use https.
3. Aisenger shows three lines. Copy them into your `.env`:

   ```dotenv
   HUB_URL=https://api.aisenger.com
   HUB_KEY=hk_…
   HUB_SECRET=hs_…
   ```

   The secret is shown only once. If you lose it, click **New keys** in Aisenger and copy the new lines. Never commit the secret to git.

4. If you cache your config, run `php artisan config:clear` (or `config:cache` again) so Laravel reads the new values.

### Step 3. Map your store in `app/Hub/HubCommerce.php`

This is the main work. The file has one method per thing the assistant can ask for. Fill each one from your own models and return the shapes in [Shapes](#shapes). Three helpers keep the formats right:

| Helper                       | Example                     | Gives                                       |
| ---------------------------- | --------------------------- | ------------------------------------------- |
| `Hub::money($amount, 'INR')` | `Hub::money(1299.50)`       | `['amount' => 129950, 'currency' => 'INR']` |
| `Hub::date($carbon)`         | `Hub::date($p->updated_at)` | ISO 8601 date                               |
| `Hub::phone($text)`          | `Hub::phone('98765 43210')` | `+919876543210`                             |

| Method                                        | What to return                                                                         |
| --------------------------------------------- | -------------------------------------------------------------------------------------- |
| `capabilities()`                              | Which features your store supports (set a feature to `false` if you have not built it) |
| `listProducts($cursor)`                       | Your products, 100 at a time, for the assistant's catalog                              |
| `getProduct($id)`                             | One product with its variants                                                          |
| `checkStock($productId, $variantId)`          | Live stock and price, read from the database now                                       |
| `checkoutLink($items, $customer, $reference)` | A checkout URL with the cart already filled (see below)                                |
| `getOrder($id)`, `findOrdersByPhone($phone)`  | Orders with payment, delivery and shipping                                             |
| `confirmCodOrder($id)`                        | Mark a cash-on-delivery order confirmed by the customer                                |
| `cancelOrder($id, $reason)`                   | Cancel an order (only called after your staff approve it in Aisenger)                  |

Throw `Aisenger\HubConnector\Exceptions\NotFoundException` when an id does not exist.

A product mapping usually looks like this:

```php
use App\Models\Product;
use Aisenger\HubConnector\Exceptions\NotFoundException;
use Aisenger\HubConnector\Support\Hub;

public function listProducts(?string $cursor): array
{
    $page = Product::query()
        ->when($cursor, fn ($q) => $q->where('id', '>', (int) $cursor))
        ->orderBy('id')->limit(100)->get();

    return [
        'items' => $page->map(fn (Product $p) => $this->product($p))->all(),
        'nextCursor' => $page->count() === 100 ? (string) $page->last()->id : null,
    ];
}

public function getProduct(string $id): array
{
    $product = Product::find($id) ?? throw new NotFoundException('Product not found');
    return $this->product($product);
}

private function product(Product $p): array
{
    return [
        'id' => (string) $p->id,
        'title' => $p->name,
        'description' => strip_tags((string) $p->description),
        'images' => [asset('storage/'.$p->image)],
        'category' => $p->category?->name,
        'url' => route('products.show', $p),
        'price' => Hub::money($p->price),
        'variants' => [[
            'id' => (string) $p->id, 'title' => 'Default', 'sku' => $p->sku,
            'price' => Hub::money($p->price), 'compareAtPrice' => null,
            'inStock' => $p->stock > 0, 'quantity' => $p->stock,
            'attributes' => [],
        ]],
        'active' => (bool) $p->is_active,
        'updatedAt' => Hub::date($p->updated_at),
    ];
}
```

Products with sizes or colours return one entry per variant in `variants`.

#### The checkout link

When a customer wants to buy, the Hub calls `checkoutLink` with the items (`productId`, `variantId`, `quantity`), the customer's phone and name, and a `$reference`. Your store needs a URL that opens checkout with that cart already filled. A common way:

1. Save the cart: create a row (for example in a `hub_carts` table) with the items, the customer's phone and `$reference`, and a random token.
2. Add a web route such as `/whatsapp-cart/{token}` that loads that cart into the visitor's session and redirects to your normal checkout page.
3. When checkout creates the order, store `$reference` on it (for example in an `orders.hub_reference` column) and return it as `hubReference` from `getOrder`. This is how Aisenger links the order to the WhatsApp chat it came from.
4. Return the link:

```php
return [
    'url' => route('whatsapp-cart', $cart->token),
    'total' => Hub::money($cart->total),
    'expiresAt' => null, // or an ISO date if your carts expire
];
```

The customer enters the address and pays on your site, exactly as they do today.

#### Optional: checkout fields and delivery check (1.3.0+)

Skip this if your checkout needs nothing beyond the items. Without it, everything above works exactly as before.

**Checkout fields.** If your store needs extra details, declare them, and the assistant asks the customer for them. Examples: a delivery date, a pincode, the message on a cake. Nothing is built into Aisenger for one kind of shop: you name the fields.

- **Product fields** belong to one product, such as the message on a cake. Add `'fields' => [Hub::field(...)]` to the product array.
- **Checkout fields** are asked once per order, such as the delivery date. Return them from `checkoutFields()`.

**Fields never change the price.** If an option changes the price (eggless, 2 kg, heart shape), make it a **variant**, so your store prices it.

```php
use Aisenger\HubConnector\Contracts\CheckoutFields;
use Aisenger\HubConnector\Contracts\ChecksDelivery;

class HubCommerce implements Commerce, CheckoutFields, ChecksDelivery
{
    public function checkoutFields(): array
    {
        return [
            Hub::field('deliveryDate', 'Delivery date', 'date', true, ['maxDaysAhead' => 30]),
            Hub::field('timeSlot', 'Delivery time', 'time_slot', true),   // slots come from checkDelivery()
            Hub::field('pincode', 'Pincode', 'postal_code', true),
            Hub::field('location', 'Delivery location', 'location'),       // a location the customer shared on WhatsApp
        ];
    }

    public function checkoutLinkWithFields(array $items, ?array $customer, ?string $reference, array $fields): array
    {
        // Like checkoutLink(), and also save $fields (by key) and each $items[n]['fields']
        // with the cart, so your checkout page can fill them in.
    }

    public function checkDelivery(array $query): array
    {
        // $query may have postalCode, location, date (YYYY-MM-DD) and items.
        return [
            'deliverable' => true,
            'earliestDate' => '2026-12-08',
            'slots' => [Hub::option('16-18', '4–6 PM')],
            'charge' => Hub::money(50),
            'message' => 'Same-day orders close at 2 PM',
        ];
    }
}
```

- When you implement `CheckoutFields`, the Hub calls `checkoutLinkWithFields()` instead of `checkoutLink()`. Keep `checkoutLink()`, because the interface still needs it.
- Values arrive by field key. Their form is already checked: a known key, text up to 200 characters, a number, true/false, or a location. Still check them against your own rules, as you would any form input.
- **Time slots always come live from `checkDelivery()`**, never from a fixed list, so a slot that is full is never offered.
- The assistant uses your delivery answer word for word. It never guesses delivery areas, dates or charges.
- `Hub::field()` throws straight away for a wrong key, type or setting, so a mistake shows up in your code, not in a chat.
- **`$fields` may be empty or miss any key.** Read every value with `$fields['key'] ?? null`. With no values, `checkoutLinkWithFields()` must still make the same link `checkoutLink()` would.

#### Optional: place orders in chat (1.4.0+)

Skip this if customers should always finish on your checkout page. Without it, the assistant sends the checkout link as before.

With it, and with **Place orders in chat** turned on in Aisenger, the assistant does this:

1. It asks for everything the order needs: the items, your checkout and product fields, the delivery address, and cash on delivery or online payment.
2. It asks your store for a **quote**, then shows the customer exactly your figures with **Confirm** and **Change** buttons.
3. When the customer taps **Confirm**, it asks your store to **place** the order.
   - **Cash on delivery:** the order is created and counts as confirmed.
   - **Online payment:** you create the order unpaid and return your payment gateway's link for it. The customer pays on your page; card details never reach Aisenger.

If placing fails, the customer gets your checkout link instead.

```php
use Aisenger\HubConnector\Contracts\PlacesOrders;
use Aisenger\HubConnector\Exceptions\CannotPlaceOrderException;

class HubCommerce implements Commerce, CheckoutFields, ChecksDelivery, PlacesOrders
{
    public function quoteOrder(array $items, ?array $customer, array $fields): array
    {
        // Price the cart with your own cart code: the same prices, delivery charge,
        // coupons and tax as your website. Save nothing.
        // $customer['address'] may have only postalCode at this point.
        return [
            'quoteId' => $quoteId,                 // you get it back in placeOrder()
            'expiresAt' => now()->addMinutes(15)->toIso8601String(),
            'lines' => [[
                'productId' => '2512', 'variantId' => '1kg', 'title' => 'Plum Kunafa Cheese Cake (1kg)',
                'quantity' => 1, 'unitPrice' => Hub::money(1520), 'total' => Hub::money(1520),
            ]],
            'subtotal' => Hub::money(1520),
            'deliveryCharge' => Hub::money(50),    // or null
            'discount' => null,
            'tax' => null,
            'total' => Hub::money(1570),
            'paymentMethods' => ['cod', 'prepaid'], // what this order may use
            'problems' => [],                      // or [['code' => 'not_deliverable', 'message' => 'We do not deliver to 110001']]
        ];
    }

    public function placeOrder(array $items, array $customer, string $reference, array $fields, string $paymentMethod, string $quoteId): array
    {
        // 1. Same $reference again (a retry)? Return that order; never make a second one.
        // 2. Check the cart still matches the quote. If not:
        //    throw new CannotPlaceOrderException('The price changed.', 'quote_changed');
        // 3. Create the order with your own order code. Keep $reference as its hub reference,
        //    the phone as E.164 (+91...), the address, $fields and each $items[n]['fields'].
        //    cod: create it confirmed. prepaid: create it unpaid.
        return [
            'order' => $this->getOrder($order->id),  // with hubReference = $reference
            'paymentUrl' => $paymentMethod === 'prepaid' ? $paymentLink : null,
            'paymentExpiresAt' => null,
        ];
    }
}
```

- The customer is `['phone' => '+91…', 'name' => …, 'address' => [...]]`, and the address is `['line1', 'line2', 'landmark', 'city', 'state', 'postalCode']`. `line2`, `landmark` and `state` may be null.
- **One order per reference.** The connector holds a short lock per reference, but your store must also find an earlier order by its reference and return it.
- Throw `CannotPlaceOrderException($message, $code)` to refuse. The message is for the customer, so write it for them. Codes: `quote_changed`, `quote_expired`, `slot_unavailable`, `cod_not_allowed`, `other`. Aisenger quotes again or sends the checkout link.
- When an online payment succeeds, send `order.status_changed` with `payment.status = paid`. Aisenger then sends the customer the payment-received message.

### Step 4. Test the connection

Click **Test connection** in Aisenger. It calls your store and shows what it supports. When it passes, Aisenger syncs your catalog: open **Catalog** to see your products arrive.

### Step 5. Send updates to Aisenger

So that stock stays fresh and customers get "Order confirmed", "Shipped" and "Delivered" messages, add the `SendsHubEvents` trait to your Product and Order models and say which events a change means. See [Events](#events) for the code.

Events go out through your queue, so a queue worker must be running:

```bash
php artisan queue:work
```

In production, keep it running with Supervisor (or your host's queue worker setting), as you do for any Laravel queue.

### Step 6. Turn it on in Aisenger

In Aisenger, turn on the shopping tools on **AI Assistant → Tools**, and the order messages on **Automations**. Try it from your own phone first: ask for a product, ask for the price, and ask to buy it.

## Checklist before going live

- [ ] `HUB_URL`, `HUB_KEY` and `HUB_SECRET` are set in the production `.env`, and config is re-cached.
- [ ] `https://your-store/hub/v1/ping` is reachable from the internet. A firewall, Cloudflare rule or basic-auth must not block `/hub/v1/*`.
- [ ] The server clock is correct (NTP on). Signed requests more than 5 minutes off are refused.
- [ ] The cache works and is shared by all your servers (Redis or database). It is used to block replayed requests.
- [ ] A queue worker is running, so events reach Aisenger.
- [ ] **Test connection** passes, and the products in Aisenger's Catalog look right (prices, stock, images).
- [ ] A test order placed through a WhatsApp checkout link shows up in Aisenger's **Orders** page, linked to the chat.

## Troubleshooting

| What you see                                           | Usually means                                                                                                             |
| ------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------- |
| `Could not find package aisenger/hub-connector`        | Not on Packagist yet: add the GitHub `repositories` entry from step 1.                                                    |
| Test connection: "Unknown key" or "Bad signature"      | `HUB_KEY` / `HUB_SECRET` do not match Aisenger. Copy them again (or click **New keys**), then `php artisan config:clear`. |
| Test connection: "The request is too old"              | The server clock is wrong. Turn on NTP.                                                                                   |
| Test connection: "Could not reach the app"             | The address is wrong, not https, or a firewall or Cloudflare rule blocks `/hub/v1`.                                       |
| Test connection: "The hub connector is not configured" | `HUB_KEY` and `HUB_SECRET` are missing from `.env`, or the config cache is old: `php artisan config:clear`.               |
| Test connection: "The app answered 404"                | Routes are cached from before the install: `php artisan route:clear`.                                                     |
| Catalog stays empty                                    | `listProducts` returns no items, or `active` is false. Check `storage/logs/laravel.log`.                                  |
| Orders or stock changes do not reach Aisenger          | No queue worker is running, or the model has no `SendsHubEvents` trait. Failed jobs are in `php artisan queue:failed`.    |

## Updating

```bash
composer update aisenger/hub-connector
```

Versions follow semver: updates within `1.x` never need changes to your `HubCommerce.php`.

---

## How the Hub talks to the app

The Hub calls these routes, each signed with the shared secret (the package checks it):

| Route                                  | Your method                                                                                                                             |
| -------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------- |
| `GET /hub/v1/ping`                     | `capabilities()`                                                                                                                        |
| `GET /hub/v1/products?cursor=`         | `listProducts(?string $cursor)`                                                                                                         |
| `GET /hub/v1/products/{id}`            | `getProduct(string $id)`                                                                                                                |
| `GET /hub/v1/stock?product=&variant=`  | `checkStock(string $productId, ?string $variantId)`                                                                                     |
| `POST /hub/v1/checkout-link`           | `checkoutLink(array $items, ?array $customer, ?string $reference)`, or `checkoutLinkWithFields(…, array $fields)` with `CheckoutFields` |
| `GET /hub/v1/checkout-fields`          | `checkoutFields()` with `CheckoutFields` (otherwise an empty list)                                                                      |
| `POST /hub/v1/delivery-check`          | `checkDelivery(array $query)` with `ChecksDelivery` (otherwise 501)                                                                     |
| `POST /hub/v1/order-quote`             | `quoteOrder(array $items, ?array $customer, array $fields)` with `PlacesOrders` (otherwise 501)                                         |
| `POST /hub/v1/orders`                  | `placeOrder(…, string $reference, array $fields, string $paymentMethod, string $quoteId)` with `PlacesOrders` (otherwise 501)           |
| `GET /hub/v1/orders/{id}`              | `getOrder(string $id)`                                                                                                                  |
| `GET /hub/v1/orders?phone=`            | `findOrdersByPhone(string $phone)`                                                                                                      |
| `POST /hub/v1/orders/{id}/confirm-cod` | `confirmCodOrder(string $id)`                                                                                                           |
| `POST /hub/v1/orders/{id}/cancel`      | `cancelOrder(string $id, string $reason)` (only after a manager approved it)                                                            |

Throw `Aisenger\HubConnector\Exceptions\NotFoundException` for an unknown id (404), and `CannotPlaceOrderException` to refuse a quote or an order (409, with your message and code).

**Signature:** `X-Hub-Key`, `X-Hub-Timestamp` (Unix seconds) and `X-Hub-Signature: v1=<hex HMAC-SHA256(secret, "<timestamp>\n<METHOD>\n<path with query>\n<sha256(body)>")>`. Requests more than 5 minutes old, or seen before, are refused, so keep the server clock right (NTP).

## Shapes

Money is always integer minor units with the currency: `Hub::money(1299.50, 'INR')` gives `['amount' => 129950, 'currency' => 'INR']`. Dates are ISO 8601 (`Hub::date($carbon)`). Phone numbers are E.164 (`Hub::phone('98765 43210')` gives `+919876543210`).

**Product**

```php
[
    'id' => '42',
    'title' => 'Red silk saree',
    'description' => 'Kanchipuram silk, 6.3 m',
    'images' => ['https://shop.example.com/img/42.jpg'],   // absolute URLs, main image first
    'category' => 'Sarees',                               // or null
    'url' => 'https://shop.example.com/p/42',              // or null
    'price' => Hub::money(4999),                          // lowest variant price
    'variants' => [[
        'id' => '42-red-free', 'title' => 'Red / Free size', 'sku' => 'SR-42-R',
        'price' => Hub::money(4999), 'compareAtPrice' => Hub::money(5999),  // or null
        'inStock' => true, 'quantity' => 3,                                 // quantity null if not counted
        'attributes' => ['colour' => 'Red', 'size' => 'Free size'],
    ]],
    'fields' => [Hub::field('cakeMessage', 'Message on the cake', 'text', false, ['maxLength' => 30])], // optional, 1.3.0+
    'active' => true,
    'updatedAt' => Hub::date($product->updated_at),
]
```

**Field** (1.3.0+, build it with `Hub::field()`): `['key', 'label', 'type', 'required']` plus, as needed, `hint`, `options` (select), `maxLength` (text, at most 200), `min`/`max` (number), `minDaysAhead`/`maxDaysAhead` (date). Types: `text`, `number`, `boolean`, `select`, `date`, `time_slot`, `postal_code`, `location`. At most 10 per product and 10 per checkout.

**Field values** arrive by key: strings (dates `YYYY-MM-DD`, a slot as its `value`), numbers, booleans, or a location `['latitude', 'longitude', 'name', 'address']`.

**Delivery check answer:** `['deliverable' => bool, 'earliestDate' => 'YYYY-MM-DD' or null, 'dates' => [...] (optional), 'slots' => [Hub::option('16-18', '4–6 PM')] (optional), 'charge' => Hub::money(…) or null, 'message' => string or null]`.

**Stock:** `['productId', 'variantId', 'inStock', 'quantity', 'price', 'checkedAt']`, read live.

**Checkout link:** `['url' => …, 'total' => Hub::money(…) or null, 'expiresAt' => ISO date or null]`. The customer pays on your checkout; the AI never takes payment. Keep `$reference` on the order the checkout creates and return it as `hubReference`: that is how the Hub links the order to the WhatsApp chat it started in.

**Order**, with delivery and shipping:

```php
[
    'id' => '1042', 'number' => 'LC-1042',
    'status' => 'shipped',   // pending confirmed processing packed shipped out_for_delivery delivered cancelled returned refunded
    'customerPhone' => Hub::phone($order->phone),
    'placedAt' => Hub::date($order->created_at),
    'total' => Hub::money($order->total),
    'lines' => [[ 'productId' => '42', 'variantId' => null, 'title' => 'Red silk saree', 'quantity' => 1,
                  'unitPrice' => Hub::money(4999), 'total' => Hub::money(4999) ]],
    'payment' => ['method' => 'cod', 'status' => 'pending'],   // cod|prepaid; pending|paid|failed|refunded
    'delivery' => [
        'method' => 'Standard', 'charge' => Hub::money(60),
        'expectedBy' => '2026-11-07',
        'city' => 'Kochi', 'pincode' => '682001',               // never the full address
    ],
    'shipments' => [[
        'id' => 'S1', 'courier' => 'Delhivery', 'trackingNumber' => 'DL123456',
        'trackingUrl' => 'https://www.delhivery.com/track/package/DL123456',
        'status' => 'in_transit',   // pending shipped in_transit out_for_delivery delivered failed returned
        'shippedAt' => '2026-11-04T09:00:00+05:30', 'deliveredAt' => null,
        'latest' => ['status' => 'Arrived at Kochi hub', 'at' => '2026-11-05T18:20:00+05:30', 'location' => 'Kochi'],
    ]],
    'url' => 'https://shop.example.com/account/orders/1042',   // or null
    'hubReference' => $order->hub_reference,                   // the checkout link's reference, or null
]
```

The Hub shows an order only to the customer whose phone number placed it.

## Events

Tell the Hub when products, stock, orders or shipments change. Add the trait and say which events a change means:

```php
use Aisenger\HubConnector\Events\SendsHubEvents;

class Product extends Model
{
    use SendsHubEvents;

    public function toHubEvents(string $action): array
    {
        if ($action === 'deleted') {
            return [['product.deleted', ['id' => (string) $this->id]]];
        }
        $events = [['product.updated', app(\App\Hub\HubCommerce::class)->getProduct((string) $this->id)]];
        if ($this->wasChanged('stock')) {
            $events[] = ['stock.changed', app(\App\Hub\HubCommerce::class)->checkStock((string) $this->id, null)];
        }
        return $events;
    }
}
```

Event types: `product.updated`, `product.deleted`, `stock.changed`, `order.created`, `order.status_changed`, `shipment.updated`, and `checkout.started` (1.5.0+, see below). Order and shipment events carry the whole order: `['order' => $commerce->getOrder($id)]`. For changes that do not go through a model (a courier webhook, for example), send one by hand:

```php
use Aisenger\HubConnector\Support\Hub;

Hub::event('shipment.updated', $order->id, ['order' => app(\App\Hub\HubCommerce::class)->getOrder((string) $order->id)]);
```

### Optional: abandoned checkouts (1.5.0+)

Aisenger can remind a customer on WhatsApp who left checkout on your website without ordering (Automations → Abandoned cart). Call `Hub::checkoutStarted()` once the customer has typed their phone number on your checkout page, and again with the same id when the cart changes:

```php
use Aisenger\HubConnector\Support\Hub;

Hub::checkoutStarted(
    id: (string) $cart->id,
    phone: $request->input('phone'),
    name: $request->input('name'),
    whatsappOptIn: $request->boolean('whatsapp_updates'), // a checkbox the customer ticks
    lines: $cart->items->map(fn ($item) => [
        'productId' => (string) $item->product_id,
        'variantId' => $item->variant_id ? (string) $item->variant_id : null,
        'title' => $item->title,
        'quantity' => $item->quantity,
        'unitPrice' => Hub::money($item->price),
        'total' => Hub::money($item->price * $item->quantity),
    ])->all(),
    total: Hub::money($cart->total),
    recoveryUrl: route('cart.recover', $cart->recovery_token), // opens this cart again
);
```

- **Ask for consent.** WhatsApp only allows messages a customer agreed to. Show an unticked checkbox such as "Send me order updates and offers on WhatsApp"; without it the Hub never messages the customer.
- **A recovery link.** The URL must open the same cart, ready to finish, even in another browser.
- **Your `findOrdersByPhone`** must return the customer's new orders: before sending, the Hub asks it whether an order from that number came after the checkout began, and then sends nothing.

Events go out on your queue (`HUB_QUEUE`, `HUB_QUEUE_CONNECTION`) and are retried for about a day if the Hub cannot be reached. Nothing is sent until `HUB_KEY` and `HUB_SECRET` are set.

## Tests (package developers)

```bash
composer install
vendor/bin/phpunit
```
