# aisenger/hub-connector

Connects a Laravel store to the Aisenger Hub, so its WhatsApp assistant can find products, check live stock, send checkout links and look up orders with their delivery and shipping status. Your tables do not change: you map your own models in one class.

## Install

```bash
composer require aisenger/hub-connector
php artisan hub:install
```

`hub:install` publishes `config/hub.php` and creates `app/Hub/HubCommerce.php`.

1. In Aisenger, open **Settings → Integrations → Connect a Laravel app**, enter this app's https address, and copy the three lines into `.env`:

   ```dotenv
   HUB_URL=https://api.aisenger.com
   HUB_KEY=hk_…
   HUB_SECRET=hs_…
   ```

   The secret is shown once. If it is lost, use **New keys** in Aisenger.

2. Fill in `app/Hub/HubCommerce.php` (shapes below).
3. Click **Test connection** in Aisenger.
4. Add the `SendsHubEvents` trait to your product and order models (below), and run a queue worker.

## How the Hub talks to the app

The Hub calls these routes, each signed with the shared secret (the package checks it):

| Route                                  | Your method                                                                  |
| -------------------------------------- | ---------------------------------------------------------------------------- |
| `GET /hub/v1/ping`                     | `capabilities()`                                                             |
| `GET /hub/v1/products?cursor=`         | `listProducts(?string $cursor)`                                              |
| `GET /hub/v1/products/{id}`            | `getProduct(string $id)`                                                     |
| `GET /hub/v1/stock?product=&variant=`  | `checkStock(string $productId, ?string $variantId)`                          |
| `POST /hub/v1/checkout-link`           | `checkoutLink(array $items, ?array $customer, ?string $reference)`           |
| `GET /hub/v1/orders/{id}`              | `getOrder(string $id)`                                                       |
| `GET /hub/v1/orders?phone=`            | `findOrdersByPhone(string $phone)`                                           |
| `POST /hub/v1/orders/{id}/confirm-cod` | `confirmCodOrder(string $id)`                                                |
| `POST /hub/v1/orders/{id}/cancel`      | `cancelOrder(string $id, string $reason)` (only after a manager approved it) |

Throw `Aisenger\HubConnector\Exceptions\NotFoundException` for an unknown id.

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
    'active' => true,
    'updatedAt' => Hub::date($product->updated_at),
]
```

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

Event types: `product.updated`, `product.deleted`, `stock.changed`, `order.created`, `order.status_changed`, `shipment.updated`. Order and shipment events carry the whole order: `['order' => $commerce->getOrder($id)]`. For changes that do not go through a model (a courier webhook, for example), send one by hand:

```php
use Aisenger\HubConnector\Support\Hub;

Hub::event('shipment.updated', $order->id, ['order' => app(\App\Hub\HubCommerce::class)->getOrder((string) $order->id)]);
```

Events go out on your queue (`HUB_QUEUE`, `HUB_QUEUE_CONNECTION`) and are retried for about a day if the Hub cannot be reached. Nothing is sent until `HUB_KEY` and `HUB_SECRET` are set.

## Tests

```bash
composer install
vendor/bin/phpunit
```
