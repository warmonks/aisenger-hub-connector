<?php

namespace Aisenger\HubConnector\Http\Controllers;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Aisenger\HubConnector\Contracts\CheckoutFields;
use Aisenger\HubConnector\Contracts\ChecksDelivery;
use Aisenger\HubConnector\Contracts\Commerce;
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
        }
    }

    private function commerce(): Commerce
    {
        return app(Commerce::class);
    }
}
