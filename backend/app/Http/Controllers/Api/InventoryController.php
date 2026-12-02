<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Inventory\Locations;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\Location;
use App\Models\ProductVariant;
use App\Services\Inventory;
use App\Tenancy\CurrentStore;
use App\Webhooks\Webhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Open API: set or adjust a variant's stock (e.g. from a warehouse / ERP), per location; list the locations. */
class InventoryController extends Controller
{
    /** POST /api/v1/inventory/adjust — location_id or location_code picks the location (default: the main warehouse). */
    public function adjust(Request $request, Webhooks $webhooks): JsonResponse
    {
        $data = $request->validate([
            'variant_id' => ['nullable', 'integer', 'required_without:sku'],
            'sku' => ['nullable', 'string', 'max:100', 'required_without:variant_id'],
            'location_id' => ['nullable', 'integer'],
            'location_code' => ['nullable', 'string', 'max:16'],
            'available' => ['nullable', 'integer', 'min:-100000', 'max:1000000', 'required_without:adjustment'],
            'adjustment' => ['nullable', 'integer', 'min:-1000000', 'max:1000000', 'required_without:available'],
        ]);
        $location = match (true) {
            isset($data['location_id']) => Location::find($data['location_id']),   // store-scoped
            isset($data['location_code']) => Location::where('code', strtoupper(trim($data['location_code'])))->first(),
            default => Locations::defaultFor(app(CurrentStore::class)->getOrFail()),
        };
        if (! $location) {
            return response()->json(['error' => 'not_found', 'message' => 'No such location.'], 404);
        }

        $variant = DB::transaction(function () use ($data, $location) {
            $q = ProductVariant::query()->lockForUpdate();   // store-scoped
            $variant = isset($data['variant_id']) ? $q->findOrFail($data['variant_id']) : $q->where('sku', $data['sku'])->firstOrFail();
            if (array_key_exists('available', $data) && $data['available'] !== null) {
                Inventory::set($variant->id, (int) $data['available'], 'api', $location->id);
            } else {
                Inventory::change($variant->id, (int) $data['adjustment'], 'api', null, null, $location->id);
            }

            return $variant->fresh();
        });
        $webhooks->productChanged($variant->product_id, 'products/update');

        return response()->json(['data' => [
            'variant_id' => $variant->id, 'product_id' => $variant->product_id, 'sku' => $variant->sku,
            'location_id' => $location->id, 'location_code' => $location->code,
            'location_available' => (int) InventoryLevel::where('location_id', $location->id)->where('variant_id', $variant->id)->value('available'),
            'available' => (int) $variant->inventory_quantity,   // total over all locations
        ]]);
    }

    /** GET /api/v1/locations */
    public function locations(): JsonResponse
    {
        return response()->json(['data' => Location::orderBy('position')->orderBy('id')->get()->map(fn (Location $l) => [
            ...$l->only('id', 'name', 'code', 'type', 'country', 'address', 'lat', 'lng', 'timezone', 'pickup_enabled', 'ships_online', 'market_ids', 'priority', 'active'),
            'hours' => $l->days(), 'hours_note' => $l->hours['note'] ?? null,
        ])]);
    }

    public function customer(int $id): JsonResponse
    {
        return response()->json(['data' => Webhooks::customer(Customer::findOrFail($id))]);
    }

    /** GET /api/v1 — who am I + what this token can do. */
    public function me(Request $request): JsonResponse
    {
        $token = $request->attributes->get('api_token');
        $store = app(CurrentStore::class)->getOrFail();

        return response()->json(['data' => [
            'store' => ['id' => $store->id, 'name' => $store->name, 'currency' => $store->currency, 'url' => $store->storefrontUrl()],
            'token' => ['name' => $token->name, 'scopes' => $token->scopes],
            'api_version' => 'v1',
        ]]);
    }
}
