<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Inventory\Transfers;
use App\Models\InventoryLevel;
use App\Models\Location;
use App\Models\StockTransfer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** 商品 › 库存调拨: move stock between shops and warehouses (draft → shipped → received, partly is fine). */
class StockTransferController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate(['status' => ['nullable', Rule::in(StockTransfer::STATUSES)]]);
        $page = StockTransfer::with('from:id,name,code', 'to:id,name,code')
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('location_id'), fn ($q, $id) => $q->where(fn ($w) => $w->where('from_location_id', (int) $id)->orWhere('to_location_id', (int) $id)))
            ->latest('id')->paginate(30);

        return response()->json([
            'data' => collect($page->items())->map(fn (StockTransfer $t) => $this->present($t, false)),
            'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
            'counts' => StockTransfer::selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    public function show(StockTransfer $transfer): JsonResponse
    {
        return response()->json(['data' => $this->present($transfer->load('from', 'to'))]);
    }

    public function store(Request $request, Transfers $transfers): JsonResponse
    {
        $data = $request->validate([
            'from_location_id' => ['required', 'integer'],
            'to_location_id' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:'.Transfers::MAX_ITEMS],
            'items.*.variant_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'note' => ['nullable', 'string', 'max:1000'],
            'ship' => ['boolean'],   // send it right away
        ]);
        $t = $transfers->create((int) $data['from_location_id'], (int) $data['to_location_id'], $data['items'], $data['note'] ?? null, $request->user()?->name);
        if ($data['ship'] ?? false) {
            $t = $transfers->ship($t);
        }

        return response()->json(['data' => $this->present($t->load('from', 'to'))], 201);
    }

    public function ship(StockTransfer $transfer, Transfers $transfers): JsonResponse
    {
        return response()->json(['data' => $this->present($transfers->ship($transfer)->load('from', 'to'))]);
    }

    /** items: [{variant_id, quantity}] what arrived now; left out = receive everything still on the way. */
    public function receive(Request $request, StockTransfer $transfer, Transfers $transfers): JsonResponse
    {
        $data = $request->validate([
            'items' => ['nullable', 'array'],
            'items.*.variant_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
        ]);
        $quantities = isset($data['items']) ? collect($data['items'])->mapWithKeys(fn ($i) => [(int) $i['variant_id'] => (int) $i['quantity']])->all() : null;

        return response()->json(['data' => $this->present($transfers->receive($transfer, $quantities)->load('from', 'to'))]);
    }

    public function cancel(StockTransfer $transfer, Transfers $transfers): JsonResponse
    {
        return response()->json(['data' => $this->present($transfers->cancel($transfer)->load('from', 'to'))]);
    }

    private function present(StockTransfer $t, bool $full = true): array
    {
        $loc = fn (?Location $l) => $l ? ['id' => $l->id, 'name' => $l->name, 'code' => $l->code] : null;
        $items = collect($t->items);
        $row = [
            ...$t->only('id', 'number', 'status', 'note', 'created_by', 'shipped_at', 'received_at', 'created_at'),
            'name' => $t->name(),
            'from' => $loc($t->from), 'to' => $loc($t->to),
            'units' => (int) $items->sum('quantity'),
            'received_units' => (int) $items->sum('received'),
            'lines' => $items->count(),
        ];
        if ($full) {
            $ids = $items->pluck('variant_id')->all();
            $at = fn (int $locationId) => InventoryLevel::where('location_id', $locationId)->whereIn('variant_id', $ids)->pluck('available', 'variant_id');
            $from = $at((int) $t->from_location_id);
            $to = $at((int) $t->to_location_id);
            $row['items'] = $items->map(fn ($i) => [...$i, 'received' => (int) ($i['received'] ?? 0),
                'from_available' => (int) ($from[$i['variant_id']] ?? 0), 'to_available' => (int) ($to[$i['variant_id']] ?? 0)])->values();
        }

        return $row;
    }
}
