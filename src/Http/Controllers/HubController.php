<?php

namespace Aisenger\HubConnector\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Aisenger\HubConnector\Contracts\Commerce;
use Aisenger\HubConnector\Exceptions\NotFoundException;
use Aisenger\HubConnector\HubConnectorServiceProvider;

/**
 * The signed /hub/v1 endpoints the Hub calls (SPEC §6.2). Each one hands over to the app's
 * Commerce class; a missing product or order answers 404 with a message the Hub shows.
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
            $body['commerce'] = $this->commerce()->capabilities();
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
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.productId' => ['required', 'string'],
            'items.*.variantId' => ['nullable', 'string'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100'],
            'customer' => ['nullable', 'array'],
            'customer.phone' => ['required_with:customer', 'string'],
            'customer.name' => ['nullable', 'string'],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->answer(fn (Commerce $c) => $c->checkoutLink(
            $data['items'],
            $data['customer'] ?? null,
            $data['reference'] ?? null,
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
