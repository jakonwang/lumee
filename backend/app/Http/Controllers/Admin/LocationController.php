<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Inventory\Locations;
use App\Models\InventoryLevel;
use App\Models\Location;
use App\Models\Market;
use App\Models\ProductVariant;
use App\Models\StockTransfer;
use App\Support\Countries;
use App\Support\Money;
use App\Tenancy\CurrentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** 商品 › 门店与仓库: shops, warehouses and pop-ups — address, hours, pickup, which markets they ship to, stock held. */
class LocationController extends Controller
{
    public function index(CurrentStore $current): JsonResponse
    {
        Locations::defaultFor($current->getOrFail());   // a store always has at least one
        $stock = InventoryLevel::groupBy('location_id')
            ->selectRaw('location_id, SUM(CASE WHEN available > 0 THEN available ELSE 0 END) as units, SUM(CASE WHEN available > 0 THEN 1 ELSE 0 END) as skus')
            ->get()->keyBy('location_id');
        $markets = Market::orderBy('position')->orderBy('id')->get(['id', 'name', 'countries', 'currency', 'enabled']);

        return response()->json([
            'data' => Location::orderBy('position')->orderBy('id')->get()->map(fn (Location $l) => $this->present($l, $stock[$l->id] ?? null)),
            'markets' => $markets,
            'countries' => collect(Countries::all())->map(fn ($name, $code) => ['code' => $code, 'name' => $name])->values(),
            'locator' => self::locatorSettings($current->getOrFail()),
        ]);
    }

    /** Store locator settings: show exact stock counts on the product page's "pick up in store" (off = in stock / low / out). */
    public function updateLocator(Request $request, CurrentStore $current): JsonResponse
    {
        $data = $request->validate(['show_counts' => ['required', 'boolean']]);
        $store = $current->getOrFail();
        $settings = $store->settings ?? [];
        $settings['locator'] = ['show_counts' => (bool) $data['show_counts']];
        $store->settings = $settings;
        $store->save();

        return response()->json(['locator' => self::locatorSettings($store)]);
    }

    private static function locatorSettings(\App\Models\Store $store): array
    {
        return ['show_counts' => (bool) ($store->settings['locator']['show_counts'] ?? false)];
    }

    public function show(Location $location): JsonResponse
    {
        return response()->json(['data' => $this->present($location)]);
    }

    public function store(Request $request): JsonResponse
    {
        if (Location::count() >= Location::MAX) {
            throw ValidationException::withMessages(['name' => __('最多 :p0 个门店和仓库', ['p0' => Location::MAX])]);
        }
        $location = new Location(['position' => (int) Location::max('position') + 1]);
        $this->save($location, $request);

        return response()->json(['data' => $this->present($location)], 201);
    }

    public function update(Request $request, Location $location): JsonResponse
    {
        $this->save($location, $request);

        return response()->json(['data' => $this->present($location->fresh())]);
    }

    /** Only an empty location goes; the last one that ships web orders stays. */
    public function destroy(Location $location): JsonResponse
    {
        if ($location->ships_online && $location->active
            && ! Location::whereKeyNot($location->id)->where('ships_online', true)->where('active', true)->exists()) {
            throw ValidationException::withMessages(['location' => __('至少要保留一个发线上订单的地点')]);
        }
        if (InventoryLevel::where('location_id', $location->id)->where('available', '!=', 0)->exists()) {
            throw ValidationException::withMessages(['location' => __('这里还有库存，请先调拨到其他地点或清零')]);
        }
        if (StockTransfer::whereIn('status', ['draft', 'in_transit'])
            ->where(fn ($q) => $q->where('from_location_id', $location->id)->orWhere('to_location_id', $location->id))->exists()) {
            throw ValidationException::withMessages(['location' => __('还有未完成的调拨单经过这里')]);
        }
        $location->delete();

        return response()->json(['ok' => true]);
    }

    public function reorder(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'max:'.Location::MAX], 'ids.*' => ['integer']]);
        DB::transaction(function () use ($data) {
            foreach (array_values($data['ids']) as $i => $id) {
                Location::whereKey($id)->update(['position' => $i]);   // store-scoped
            }
        });

        return response()->json(['ok' => true]);
    }

    /** Stock held at a location (search by title or SKU): the transfer and stocktake pickers. */
    public function stock(Request $request, Location $location): JsonResponse
    {
        $term = trim((string) $request->query('q'));
        $variants = ProductVariant::with('product:id,title,featured_image', 'image')
            ->whereHas('product', fn ($q) => $q->where('status', '!=', 'archived'))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('sku', $term)
                ->orWhereHas('product', fn ($p) => $p->where('title', 'like', '%'.addcslashes($term, '%_\\').'%'))))
            ->when($request->boolean('in_stock'), fn ($q) => $q->whereIn('id', InventoryLevel::where('location_id', $location->id)->where('available', '>', 0)->select('variant_id')))
            ->orderBy('product_id')->orderBy('position')->limit(40)->get();
        $levels = InventoryLevel::where('location_id', $location->id)->whereIn('variant_id', $variants->pluck('id'))->pluck('available', 'variant_id');

        return response()->json(['data' => $variants->map(fn (ProductVariant $v) => [
            'id' => $v->id, 'product_id' => $v->product_id, 'title' => $v->product?->title,
            'variant_title' => $v->title === 'Default' ? null : $v->title, 'sku' => $v->sku,
            'image' => $v->image?->url() ?? $v->product?->featured_image,
            'available' => (int) ($levels[$v->id] ?? 0), 'total' => (int) $v->inventory_quantity, 'price' => Money::format($v->price),
        ])]);
    }

    private function save(Location $location, Request $request): void
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'code' => ['nullable', 'string', 'max:16', 'regex:/^[A-Za-z0-9_-]+$/'],
            'type' => ['required', Rule::in(Location::TYPES)],
            'country' => ['nullable', 'string', 'size:2'],
            'address' => ['nullable', 'array'],
            'address.address1' => ['nullable', 'string', 'max:200'],
            'address.address2' => ['nullable', 'string', 'max:200'],
            'address.city' => ['nullable', 'string', 'max:100'],
            'address.province' => ['nullable', 'string', 'max:100'],
            'address.zip' => ['nullable', 'string', 'max:20'],
            'address.phone' => ['nullable', 'string', 'max:40'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'hours' => ['nullable', 'array'],
            'hours.days' => ['nullable', 'array', 'max:7'],
            'hours.days.*.day' => ['required', 'integer', 'between:0,6'],
            'hours.days.*.open' => ['nullable', 'date_format:H:i'],
            'hours.days.*.close' => ['nullable', 'date_format:H:i'],
            'hours.days.*.closed' => ['boolean'],
            'hours.note' => ['nullable', 'string', 'max:200'],
            'timezone' => ['nullable', 'timezone'],
            'pickup_enabled' => ['boolean'],
            'pickup_lead_minutes' => ['nullable', 'integer', 'min:0', 'max:20160'],
            'pickup_instructions' => ['nullable', 'string', 'max:300'],
            'pickup_requires_stock' => ['boolean'],
            'show_on_locator' => ['boolean'],
            'ships_online' => ['boolean'],
            'market_ids' => ['nullable', 'array'],
            'market_ids.*' => ['integer'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'active' => ['boolean'],
        ], ['code.regex' => __('编码只能用字母、数字、- 和 _')]);

        $code = strtoupper(trim((string) ($data['code'] ?? ''))) ?: $this->codeFrom($data['name'], $location->id);
        if (Location::where('code', $code)->whereKeyNot($location->id ?? 0)->exists()) {
            throw ValidationException::withMessages(['code' => __('编码 :p0 已被其他地点使用', ['p0' => $code])]);
        }
        $marketIds = array_values(array_intersect(array_map('intval', (array) ($data['market_ids'] ?? [])), Market::pluck('id')->all()));
        $shipsOnline = (bool) ($data['ships_online'] ?? $location->ships_online ?? false);
        $active = (bool) ($data['active'] ?? $location->active ?? true);
        if ($location->exists && $location->ships_online && $location->active && (! $shipsOnline || ! $active)
            && ! Location::whereKeyNot($location->id)->where('ships_online', true)->where('active', true)->exists()) {
            throw ValidationException::withMessages(['ships_online' => __('至少要保留一个发线上订单的地点')]);
        }
        $days = collect($data['hours']['days'] ?? [])->map(fn ($d) => [
            'day' => (int) $d['day'], 'open' => ($d['closed'] ?? false) ? null : ($d['open'] ?? null), 'close' => ($d['closed'] ?? false) ? null : ($d['close'] ?? null),
            'closed' => (bool) ($d['closed'] ?? false) || empty($d['open']) || empty($d['close']),
        ])->unique('day')->sortBy('day')->values()->all();

        $location->fill([
            'name' => trim($data['name']), 'code' => $code, 'type' => $data['type'],
            'country' => isset($data['country']) ? strtoupper($data['country']) : null,
            'address' => array_map(fn ($v) => trim((string) $v), array_intersect_key((array) ($data['address'] ?? []), array_flip(['address1', 'address2', 'city', 'province', 'zip', 'phone']))),
            'lat' => $data['lat'] ?? null, 'lng' => $data['lng'] ?? null,
            'hours' => ['days' => $days, 'note' => trim((string) ($data['hours']['note'] ?? ''))],
            'timezone' => $data['timezone'] ?? null,
            'pickup_enabled' => (bool) ($data['pickup_enabled'] ?? false),
            'pickup_lead_minutes' => (int) ($data['pickup_lead_minutes'] ?? 120),
            'pickup_instructions' => trim((string) ($data['pickup_instructions'] ?? '')) ?: null,
            'pickup_requires_stock' => (bool) ($data['pickup_requires_stock'] ?? $location->pickup_requires_stock ?? true),
            'show_on_locator' => (bool) ($data['show_on_locator'] ?? $location->show_on_locator ?? true),
            'ships_online' => $shipsOnline, 'market_ids' => $marketIds ?: null,
            'priority' => (int) ($data['priority'] ?? 0), 'active' => $active,
        ])->save();
    }

    private function codeFrom(string $name, ?int $ignore): string
    {
        $base = substr(preg_replace('/[^A-Z0-9]/', '', strtoupper(Str::ascii($name))), 0, 10) ?: 'LOC';
        $code = $base;
        for ($n = 2; Location::where('code', $code)->whereKeyNot($ignore ?? 0)->exists(); $n++) {
            $code = $base.$n;
        }

        return $code;
    }

    private function present(Location $l, $stock = null): array
    {
        $stock ??= InventoryLevel::where('location_id', $l->id)
            ->selectRaw('SUM(CASE WHEN available > 0 THEN available ELSE 0 END) as units, SUM(CASE WHEN available > 0 THEN 1 ELSE 0 END) as skus')->first();

        return [
            ...$l->only('id', 'name', 'code', 'type', 'country', 'lat', 'lng', 'timezone', 'pickup_enabled', 'pickup_lead_minutes', 'pickup_instructions',
                'ships_online', 'priority', 'active', 'position'),
            'pickup_requires_stock' => (bool) ($l->pickup_requires_stock ?? true),
            'show_on_locator' => (bool) ($l->show_on_locator ?? true),
            'address' => (object) ($l->address ?? []),
            'address_line' => $l->addressLine(),
            'hours' => ['days' => $l->days(), 'note' => (string) ($l->hours['note'] ?? '')],
            'hours_text' => $l->hoursFor(),
            'open_now' => $l->days() ? $l->isOpenAt(now()) : null,
            'market_ids' => array_map('intval', (array) ($l->market_ids ?? [])),
            'units' => (int) ($stock->units ?? 0),
            'skus' => (int) ($stock->skus ?? 0),
            'is_default' => Locations::defaultFor((int) $l->store_id)->id === $l->id,
        ];
    }
}
