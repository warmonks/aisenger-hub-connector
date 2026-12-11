<?php

namespace Aisenger\HubConnector\Http\Controllers;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Routing\Controller;
use Aisenger\HubConnector\Contracts\CheckoutFields;
use Aisenger\HubConnector\Contracts\ChecksDelivery;
use Aisenger\HubConnector\Contracts\Commerce;
use Aisenger\HubConnector\Contracts\PlacesOrders;
use Aisenger\HubConnector\Exceptions\CannotPlaceOrderException;
use Aisenger\HubConnector\Exceptions\NotFoundException;
use Aisenger\HubConnector\HubConnectorServiceProvider;
use Aisenger\HubConnector\Support\FieldValues;

/**
 * The signed /hub/v1 endpoints the Hub calls (SPEC §6.2). Each one hands over to the app's
 * Commerce class; a missing product or order answers 404 with a message the Hub shows.
 * Checkout fields and delivery checks are optional interfaces next to Commerce, so a store
 * that implements neither works exactly as before.
 */
class HubController extends Controller
{
    public function ping(): JsonResponse
    {
        $capabilities = (array) config('hub.capabilities', []);
        $body = [
            'app' => ['name' => (string) config('hub.app_name'), 'version' => HubConnectorServiceProvider::VERSION],
            'capabilities' => array_values($capabilities),
        ];
        if (in_array('commerce', $capabilities, true)) {
            $commerce = $this->commerce();
            $body['commerce'] = [
                ...$commerce->capabilities(),
                // From the interfaces the class implements, so they cannot be claimed by mistake.
                'checkoutFields' => $commerce instanceof CheckoutFields,
                'deliveryCheck' => $commerce instanceof ChecksDelivery,
                'placesOrders' => $commerce instanceof PlacesOrders,
            ];
        }

        return response()->json($body);
    }

    public function products(Request $request): JsonResponse
    {
        return $this->answer(fn (Commerce $c) => $c->listProducts($request->query('cursor')));
    }

    public function product(string $id): JsonResponse
    {
        return $this->answer(fn (Commerce $c) => $c->getProduct($id));
    }

    public function stock(Request $request): JsonResponse
    {
        $product = (string) $request->query('product', '');
        if ($product === '') {
            return response()->json(['message' => 'Give a product'], 422);
        }

        return $this->answer(fn (Commerce $c) => $c->checkStock($product, $request->query('variant')));
    }

    public function checkoutLink(Request $request): JsonResponse
    {
        $data = $request->validate([
            ...$this->itemRules(),
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'customer' => ['nullable', 'array'],
            'customer.phone' => ['required_with:customer', 'string'],
            'customer.name' => ['nullable', 'string'],
            'reference' => ['nullable', 'string', 'max:100'],
            'fields' => ['nullable', 'array', $this->fieldValuesRule()],
        ]);
        $customer = $data['customer'] ?? null;
        $reference = $data['reference'] ?? null;

        return $this->answer(function (Commerce $c) use ($data, $customer, $reference) {
            if ($c instanceof CheckoutFields) {
                return $c->checkoutLinkWithFields($this->items($data['items'], true), $customer, $reference, $data['fields'] ?? []);
            }

            // A store without fields gets exactly the items it always got.
            return $c->checkoutLink($this->items($data['items'], false), $customer, $reference);
        });
    }

    public function checkoutFields(): JsonResponse
    {
        return $this->answer(fn (Commerce $c) => [
            'fields' => $c instanceof CheckoutFields ? array_values($c->checkoutFields()) : [],
        ]);
    }

    public function deliveryCheck(Request $request): JsonResponse
    {
        $data = $request->validate([
            ...$this->itemRules(),
            'items' => ['nullable', 'array', 'max:50'],
            'postalCode' => ['nullable', 'string', 'min:3', 'max:12'],
            'location' => ['nullable', 'array', function (string $attribute, mixed $value, Closure $fail) {
                if (! FieldValues::isLocation($value)) {
                    $fail("The {$attribute} must have a valid latitude and longitude.");
                }
            }],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $commerce = $this->commerce();
        if (! $commerce instanceof ChecksDelivery) {
            return response()->json(['message' => 'This store does not answer delivery checks'], 501);
        }
        $query = array_filter([
            'postalCode' => $data['postalCode'] ?? null,
            'location' => $data['location'] ?? null,
            'date' => $data['date'] ?? null,
            'items' => isset($data['items']) ? $this->items($data['items'], false) : null,
        ], fn ($v) => $v !== null);

        return $this->answer(fn () => $commerce->checkDelivery($query));
    }

    public function orderQuote(Request $request): JsonResponse
    {
        $data = $request->validate([
            ...$this->itemRules(),
            ...$this->customerRules(false),
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'customer' => ['nullable', 'array'],
            'fields' => ['nullable', 'array', $this->fieldValuesRule()],
        ]);
        $commerce = $this->placer();
        if ($commerce instanceof JsonResponse) {
            return $commerce;
        }
        $customer = isset($data['customer']) ? $this->customer($data['customer']) : null;

        return $this->answer(fn () => $commerce->quoteOrder(
            $this->items($data['items'], true),
            $customer,
            $data['fields'] ?? [],
        ));
    }

    public function placeOrder(Request $request): JsonResponse
    {
        $data = $request->validate([
            ...$this->itemRules(),
            ...$this->customerRules(true),
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'customer' => ['required', 'array'],
            'fields' => ['nullable', 'array', $this->fieldValuesRule()],
            'reference' => ['required', 'string', 'max:100'],
            'paymentMethod' => ['required', 'in:cod,prepaid'],
            'quoteId' => ['required', 'string', 'max:200'],
        ]);
        $commerce = $this->placer();
        if ($commerce instanceof JsonResponse) {
            return $commerce;
        }

        // One order per reference: a retry waits for the first call rather than racing it.
        // The store still keeps the reference on the order, so a later retry finds it.
        return Cache::lock('hub-place-order:'.$data['reference'], 30)->block(20, fn () => $this->answer(
            fn () => $commerce->placeOrder(
                $this->items($data['items'], true),
                $this->customer($data['customer']),
                $data['reference'],
                $data['fields'] ?? [],
                $data['paymentMethod'],
                $data['quoteId'],
            ),
        ));
    }

    public function order(string $id): JsonResponse
    {
        return $this->answer(fn (Commerce $c) => $c->getOrder($id));
    }

    public function orders(Request $request): JsonResponse
    {
        $phone = (string) $request->query('phone', '');
        if ($phone === '') {
            return response()->json(['message' => 'Give a phone number'], 422);
        }

        return $this->answer(fn (Commerce $c) => ['items' => array_values($c->findOrdersByPhone($phone))]);
    }

    public function confirmCod(string $id): JsonResponse
    {
        return $this->answer(function (Commerce $c) use ($id) {
            $c->confirmCodOrder($id);

            return ['ok' => true];
        });
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $reason = (string) $request->input('reason', '');

        return $this->answer(function (Commerce $c) use ($id, $reason) {
            $c->cancelOrder($id, $reason);

            return ['ok' => true];
        });
    }

    /** @return array<string, list<mixed>> */
    private function itemRules(): array
    {
        return [
            'items.*.productId' => ['required', 'string'],
            'items.*.variantId' => ['nullable', 'string'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100'],
            'items.*.fields' => ['nullable', 'array', $this->fieldValuesRule()],
        ];
    }

    /**
     * The customer for a quote or an order. Placing needs a name and a full address; a quote
     * may have only a pincode, or nothing.
     *
     * @return array<string, list<mixed>>
     */
    private function customerRules(bool $placing): array
    {
        $part = ['nullable', 'string', 'max:200'];
        $needed = $placing ? ['required', 'string', 'max:200'] : $part;

        return [
            'customer.phone' => ['required_with:customer', 'string', 'max:20'],
            'customer.name' => $needed,
            'customer.address' => [$placing ? 'required' : 'nullable', 'array'],
            'customer.address.line1' => $needed,
            'customer.address.line2' => $part,
            'customer.address.landmark' => $part,
            'customer.address.city' => $needed,
            'customer.address.state' => $part,
            'customer.address.postalCode' => [$placing ? 'required' : 'nullable', 'string', 'min:3', 'max:12'],
        ];
    }

    /**
     * Only the known keys of the customer and the address.
     *
     * @param  array<string, mixed>  $customer
     * @return array<string, mixed>
     */
    private function customer(array $customer): array
    {
        $address = null;
        if (isset($customer['address']) && is_array($customer['address'])) {
            $address = [];
            foreach (['line1', 'line2', 'landmark', 'city', 'state', 'postalCode'] as $key) {
                $value = $customer['address'][$key] ?? null;
                $address[$key] = $value === null ? null : (string) $value;
            }
        }

        return [
            'phone' => (string) $customer['phone'],
            'name' => isset($customer['name']) ? (string) $customer['name'] : null,
            'address' => $address,
        ];
    }

    /** The store, if it places orders; otherwise the 501 answer for the Hub. */
    private function placer(): PlacesOrders|JsonResponse
    {
        $commerce = $this->commerce();
        if (! $commerce instanceof PlacesOrders) {
            return response()->json(['message' => 'This store does not place orders from the Hub'], 501);
        }

        return $commerce;
    }

    private function fieldValuesRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            $problem = FieldValues::problem($value);
            if ($problem !== null) {
                $fail("The {$attribute} {$problem}.");
            }
        };
    }

    /**
     * Only the known keys of each item, so nothing unexpected reaches the store.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function items(array $items, bool $withFields): array
    {
        return array_map(function (array $item) use ($withFields) {
            $clean = [
                'productId' => (string) $item['productId'],
                'variantId' => isset($item['variantId']) ? (string) $item['variantId'] : null,
                'quantity' => (int) $item['quantity'],
            ];
            if ($withFields) {
                $clean['fields'] = $item['fields'] ?? [];
            }

            return $clean;
        }, array_values($items));
    }

    /** @param callable(Commerce): array<mixed> $work */
    private function answer(callable $work): JsonResponse
    {
        try {
            return response()->json($work($this->commerce()));
        } catch (NotFoundException $e) {
            return response()->json(['message' => $e->getMessage() ?: 'Not found'], 404);
        } catch (CannotPlaceOrderException $e) {
            return response()->json([
                'message' => $e->getMessage() ?: 'This order cannot be placed',
                'code' => $e->reason,
            ], 409);
        }
    }

    private function commerce(): Commerce
    {
        return app(Commerce::class);
    }
}
