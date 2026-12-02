<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Loyalty\Points;
use App\Models\InventoryLevel;
use App\Models\Location;
use App\Models\Order;
use App\Models\PosRegister;
use App\Models\PosShift;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Notifications\OrderNotifier;
use App\Pos\PosCheckout;
use App\Pos\Shifts;
use App\Services\OrderService;
use App\Support\Money;
use App\Support\QrCode;
use App\Tenancy\CurrentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * 门店 POS: the register screen (products with stock at the till's location, customer lookup), sales,
 * refunds at the till, cash shifts with X/Z reports, printable receipts and register setup.
 * Staff need the "pos" permission; selling never needs the orders or products permissions.
 */
class PosController extends Controller
{
    /** Registers, the chosen register's open shift, and its location's products (search by title / SKU / barcode). */
    public function bootstrap(Request $request, CurrentStore $current): JsonResponse
    {
        $store = $current->getOrFail();
        $registers = PosRegister::with('location:id,name,code,type,active')->orderBy('id')->get();
        $register = $registers->firstWhere('id', (int) $request->query('register_id')) ?? $registers->firstWhere('active', true);
        $shift = $register?->openShift();
        $loyalty = Points::settings($store);

        return response()->json([
            'currency' => $store->currency,
            'registers' => $registers->map(fn (PosRegister $r) => $this->registerRow($r))->values(),
            'register' => $register ? $this->registerRow($register) : null,
            'shift' => $shift ? app(Shifts::class)->report($shift) : null,
            'locations' => Location::where('active', true)->orderBy('position')->get(['id', 'name', 'code', 'type']),
            'loyalty' => ['enabled' => $loyalty['enabled'], 'redeem_points' => $loyalty['redeem_points'], 'min_redeem' => $loyalty['min_redeem']],
            ...($register ? $this->catalog((int) $register->location_id, (string) $request->query('q', '')) : ['products' => [], 'exact' => null]),
        ]);
    }

    /** Customer lookup at the till: email, phone (any format) or name. */
    public function customers(Request $request, CurrentStore $current): JsonResponse
    {
        $store = $current->getOrFail();
        $s = Points::settings($store);

        return response()->json(['data' => PosCheckout::findCustomers((string) $request->query('q', ''))->map(fn ($c) => [
            'id' => $c->id, 'name' => trim($c->first_name.' '.$c->last_name) ?: null, 'email' => PosCheckout::emailable($c->email) ? $c->email : null,
            'phone' => $c->phone, 'points' => (int) $c->points, 'orders_count' => (int) $c->orders_count,
            'points_value' => $s['enabled'] ? Money::format(Points::value($store, (int) $c->points)) : null,
        ])->values()]);
    }

    /** Totals before payment (discounts, tax at the shop, gift card, points): the pay screen. */
    public function quote(Request $request, CurrentStore $current, PosCheckout $pos): JsonResponse
    {
        $data = $request->validate([
            'register_id' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.variant_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'items.*.price' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'customer_id' => ['nullable', 'integer'],
            'discount_code' => ['nullable', 'string', 'max:64'],
            'discount_type' => ['nullable', Rule::in(['amount', 'percent'])],
            'discount_value' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'gift_card_code' => ['nullable', 'string', 'max:64'],
            'redeem_points' => ['nullable', 'integer', 'min:0', 'max:100000000'],
        ]);

        return response()->json(['data' => $pos->quote($current->getOrFail(), PosRegister::findOrFail($data['register_id']), $data)]);
    }

    /** Recent in-store sales (for reprints and returns at the till), newest first; q = order number or email. */
    public function orders(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $orders = Order::with('items')->where('channel', 'pos')
            ->when($request->query('register_id'), fn ($w, $id) => $w->whereIn('pos_shift_id', PosShift::where('register_id', (int) $id)->select('id')))
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s->where('number', (int) ltrim($q, '#'))->orWhere('email', 'like', '%'.addcslashes($q, '%_\\').'%')))
            ->latest('id')->limit(30)->get();

        return response()->json(['data' => OrderResource::collection($orders)->resolve($request)]);
    }

    public function sell(Request $request, CurrentStore $current, PosCheckout $pos): JsonResponse
    {
        $data = $request->validate([
            'register_id' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.variant_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'items.*.price' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'customer_id' => ['nullable', 'integer'],
            'customer' => ['nullable', 'array'],
            'customer.email' => ['nullable', 'email:rfc', 'max:255'],
            'customer.phone' => ['nullable', 'string', 'max:40'],
            'customer.first_name' => ['nullable', 'string', 'max:100'],
            'customer.last_name' => ['nullable', 'string', 'max:100'],
            'discount_code' => ['nullable', 'string', 'max:64'],
            'discount_type' => ['nullable', Rule::in(['amount', 'percent'])],
            'discount_value' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'gift_card_code' => ['nullable', 'string', 'max:64'],
            'redeem_points' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'tenders' => ['required', 'array', 'min:1', 'max:6'],
            'tenders.*.method' => ['required', Rule::in(PosCheckout::TENDERS)],
            'tenders.*.amount' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'tenders.*.reference' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:2000'],
            'email_receipt' => ['boolean'],
        ]);
        $register = PosRegister::where('active', true)->findOrFail($data['register_id']);
        $shift = $register->openShift() ?? throw ValidationException::withMessages(['shift' => __('请先开班')]);

        $order = $pos->sell($current->getOrFail(), $register, $shift, $data, $request->user()?->id);
        $change = array_sum(array_column((array) $order->tenders, 'change'));

        return response()->json(['data' => [
            ...(new OrderResource($order->load('items')))->resolve($request),
            'change' => Money::format($change),
            'receipt_url' => "/pos/orders/{$order->id}/receipt",
        ]], 201);
    }

    /** Refund at the till: goods go back to the order's location; the money leaves the open shift's drawer (cash) or the card. */
    public function refund(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'register_id' => ['nullable', 'integer'],
            'items' => ['array', 'max:500'],
            'items.*.id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:0', 'max:100000'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'method' => ['nullable', Rule::in(PosCheckout::TENDERS)],
            'reason' => ['nullable', 'string', 'max:255'],
            'restock' => ['boolean'],
        ]);
        $order->load('items');
        $amount = isset($data['amount']) ? Money::toMinor($data['amount']) : $this->itemsValue($order, $data['items'] ?? []);
        $method = $data['method'] ?? (collect((array) $order->tenders)->contains('method', 'cash') || ! $order->tenders ? 'cash' : ($order->tenders[0]['method'] ?? 'other'));
        $register = ! empty($data['register_id']) ? PosRegister::find($data['register_id'])
            : ($order->pos_shift_id ? PosShift::find($order->pos_shift_id)?->register : null);
        $shift = $register?->openShift();

        $refund = app(OrderService::class)->refund($order, [
            'items' => $data['items'] ?? [], 'amount' => $amount, 'shipping_amount' => 0,
            'reason' => $data['reason'] ?? __('门店退货'), 'restock' => $data['restock'] ?? true,
        ]);
        $refund->forceFill(['pos_shift_id' => $shift?->id, 'pos_method' => $method])->save();

        return response()->json(['data' => [
            'refund' => ['id' => $refund->id, 'amount' => Money::format($refund->amount), 'method' => $method, 'shift_id' => $shift?->id],
            'order' => (new OrderResource($order->fresh()->load('items')))->resolve($request),
        ]], 201);
    }

    public function openShift(Request $request, Shifts $shifts): JsonResponse
    {
        $data = $request->validate([
            'register_id' => ['required', 'integer'],
            'opening_cash' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $register = PosRegister::findOrFail($data['register_id']);
        $shift = $shifts->open($register, $request->user()?->id, Money::toMinor($data['opening_cash']), $data['note'] ?? null);

        return response()->json(['data' => $shifts->report($shift)], 201);
    }

    public function closeShift(Request $request, Shifts $shifts): JsonResponse
    {
        $data = $request->validate([
            'shift_id' => ['required', 'integer'],
            'counted_cash' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $shift = $shifts->close(PosShift::findOrFail($data['shift_id']), Money::toMinor($data['counted_cash']), $data['note'] ?? null);

        return response()->json(['data' => $shifts->report($shift)]);
    }

    public function shifts(Request $request, Shifts $shifts): JsonResponse
    {
        $page = PosShift::with('register.location:id,name,code', 'user:id,name')
            ->when($request->query('register_id'), fn ($q, $id) => $q->where('register_id', (int) $id))
            ->when($request->query('status') === 'open', fn ($q) => $q->whereNull('closed_at'))
            ->when($request->query('status') === 'closed', fn ($q) => $q->whereNotNull('closed_at'))
            ->latest('id')->paginate(min((int) $request->query('per_page', 20), 100));

        return response()->json([
            'data' => collect($page->items())->map(fn (PosShift $s) => $shifts->report($s))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function shift(PosShift $shift, Shifts $shifts): JsonResponse
    {
        return response()->json(['data' => $shifts->report($shift)]);
    }

    /** Printable receipt (80mm thermal by default, ?size=a4 for a full page), in the order's language. */
    public function receipt(Request $request, Order $order, CurrentStore $current): Response
    {
        $store = $current->getOrFail();
        $order->load('items', 'location');
        $register = $order->pos_shift_id ? PosShift::find($order->pos_shift_id)?->register : null;
        $locale = preg_match('/^[a-z]{2}(_[A-Z]{2})?$/', (string) $order->locale) && is_file(lang_path($order->locale.'.json')) ? $order->locale : 'en';
        $url = $store->storefrontUrl().\App\Notifications\OrderMail::localePrefix($order->locale, $store).'/orders/'.$order->token;
        $theme = rescue(fn () => app(\App\Themes\ThemeService::class)->resolve($store), null, false);

        $previous = app()->getLocale();
        app()->setLocale($locale);
        try {
            $html = view('pos.receipt', [
                'order' => $order, 'store' => $store, 'register' => $register, 'location' => $order->location,
                'size' => $request->query('size') === 'a4' ? 'a4' : '80mm', 'logo' => $theme?->logoUrl(), 'url' => $url,
                'qr' => QrCode::svg($url, 132), 'staff' => $order->staff_user_id ? \App\Models\User::find($order->staff_user_id)?->name : null,
                'money' => fn (?int $v) => Money::display((int) $v, $order->currency), 'autoprint' => $request->boolean('print'),
            ])->render();
        } finally {
            app()->setLocale($previous);
        }

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public function emailReceipt(Order $order): JsonResponse
    {
        if (! PosCheckout::emailable($order->email)) {
            throw ValidationException::withMessages(['email' => __('这笔订单没有客户邮箱')]);
        }
        app(OrderNotifier::class)->send($order, 'order_confirmation', true);

        return response()->json(['ok' => true]);
    }

    // ---- Registers (收银机) --------------------------------------------------------------------

    public function registers(): JsonResponse
    {
        return response()->json(['data' => PosRegister::with('location:id,name,code,type,active')->orderBy('id')->get()
            ->map(fn (PosRegister $r) => $this->registerRow($r))->values()]);
    }

    public function storeRegister(Request $request): JsonResponse
    {
        if (PosRegister::count() >= PosRegister::MAX) {
            throw ValidationException::withMessages(['name' => __('最多可以添加 :p0 台收银机', ['p0' => PosRegister::MAX])]);
        }
        $register = PosRegister::create($this->validRegister($request, true));

        return response()->json(['data' => $this->registerRow($register->load('location'))], 201);
    }

    public function updateRegister(Request $request, PosRegister $register): JsonResponse
    {
        $data = $this->validRegister($request, false);
        if (array_key_exists('location_id', $data) && (int) $data['location_id'] !== $register->location_id && $register->openShift()) {
            throw ValidationException::withMessages(['location_id' => __('请先结束当前班次再更换门店')]);
        }
        $register->update($data);

        return response()->json(['data' => $this->registerRow($register->fresh()->load('location'))]);
    }

    public function destroyRegister(PosRegister $register): JsonResponse
    {
        if ($register->shifts()->exists()) {
            throw ValidationException::withMessages(['register' => __('这台收银机已有班次记录，不能删除，可以停用')]);
        }
        $register->delete();

        return response()->json(null, 204);
    }

    // ---- Helpers ---------------------------------------------------------------------------------

    private function validRegister(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        $data = $request->validate([
            'name' => [$req, 'string', 'max:60'],
            'location_id' => [$req, 'integer'],
            'receipt_header' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'receipt_footer' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'active' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['location_id']) && ! Location::whereKey($data['location_id'])->exists()) {
            throw ValidationException::withMessages(['location_id' => __('门店不存在')]);
        }

        return $data;
    }

    private function registerRow(PosRegister $r): array
    {
        $shift = $r->openShift();

        return [
            'id' => $r->id, 'name' => $r->name, 'active' => $r->active, 'location_id' => $r->location_id,
            'location' => $r->location?->only('id', 'name', 'code', 'type'),
            'receipt_header' => $r->receipt_header, 'receipt_footer' => $r->receipt_footer,
            'open_shift_id' => $shift?->id, 'open_since' => $shift?->opened_at,
        ];
    }

    /** On-sale products with stock at the location; a scanned barcode / SKU that matches exactly comes back as "exact". */
    private function catalog(int $locationId, string $q): array
    {
        $q = trim($q);
        $like = '%'.addcslashes($q, '%_\\').'%';
        $exact = $q === '' ? null : ProductVariant::with('product:id,title,status')->where(fn ($w) => $w->where('barcode', $q)->orWhere('sku', $q))
            ->whereHas('product', fn ($p) => $p->where('status', 'active'))->first();
        $products = Product::with(['variants' => fn ($v) => $v->orderBy('position'), 'variants.image'])
            ->where('status', 'active')->where('is_gift_card', false)
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s->where('title', 'like', $like)
                ->orWhereHas('variants', fn ($v) => $v->where('sku', 'like', $like)->orWhere('barcode', 'like', $like))))
            ->orderByDesc('updated_at')->limit(60)->get();
        $variantIds = $products->flatMap(fn ($p) => $p->variants->pluck('id'));
        $stock = InventoryLevel::where('location_id', $locationId)->whereIn('variant_id', $variantIds)->pluck('available', 'variant_id');

        return [
            'exact' => $exact ? ['variant_id' => $exact->id, 'product_id' => $exact->product_id] : null,
            'products' => $products->map(fn (Product $p) => [
                'id' => $p->id, 'title' => $p->title, 'image' => $p->featured_image,
                'stock' => (int) $p->variants->sum(fn ($v) => (int) ($stock[$v->id] ?? 0)),
                'variants' => $p->variants->map(fn (ProductVariant $v) => [
                    'id' => $v->id, 'title' => $v->title === 'Default' ? null : $v->title, 'sku' => $v->sku, 'barcode' => $v->barcode,
                    'price' => Money::format($v->price), 'stock' => (int) ($stock[$v->id] ?? 0), 'image' => $v->image?->url() ?? $p->featured_image,
                ])->values(),
            ])->values(),
        ];
    }

    /** What the returned lines were paid (their share of the order after discounts and gift cards), capped at what is refundable. */
    private function itemsValue(Order $order, array $rows): int
    {
        $value = 0;
        foreach ($rows as $row) {
            $item = $order->items->firstWhere('id', (int) ($row['id'] ?? 0));
            if ($item && (int) $row['quantity'] > 0) {
                $value += (int) $item->price * (int) $row['quantity'];
            }
        }
        $share = $order->subtotal > 0 ? (int) round($value * (int) $order->total / $order->subtotal) : 0;   // tax and discounts in proportion

        return min($share, $order->refundable());
    }
}
