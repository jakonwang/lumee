<?php

namespace App\Http\Controllers\Admin;

use App\Catalog\ProductLines;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductLine;
use App\Models\StoreMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Product lines / brands / series (产品线 / 品牌 / 系列): a flat list the admin shows as a tree
 * (brand > series, one level), the editor, and bulk product assignment.
 */
class ProductLineController extends Controller
{
    public function __construct(private ProductLines $lines) {}

    public function index(Request $request): JsonResponse
    {
        $rows = ProductLine::with('heroImage', 'logo')->withCount('products')
            ->when($request->query('q'), fn ($q, $t) => $q->where('title', 'like', '%'.addcslashes($t, '%_\\').'%'))
            ->orderBy('position')->orderBy('id')->get();
        $active = Product::where('status', 'active')->whereNotNull('product_line_id')
            ->selectRaw('product_line_id, COUNT(*) as n')->groupBy('product_line_id')->pluck('n', 'product_line_id');

        return response()->json([
            'data' => $rows->map(fn (ProductLine $l) => $this->row($l, (int) ($active[$l->id] ?? 0)))->values(),
            'kinds' => \App\Support\Tr::map(ProductLine::KINDS),
        ]);
    }

    public function show(ProductLine $productLine): JsonResponse
    {
        return response()->json(['data' => $this->detail($productLine)]);
    }

    public function store(Request $request): JsonResponse
    {
        $line = DB::transaction(fn () => $this->save(new ProductLine, $this->validated($request, null)));

        return response()->json(['data' => $this->detail($line)], 201);
    }

    public function update(Request $request, ProductLine $productLine): JsonResponse
    {
        DB::transaction(fn () => $this->save($productLine, $this->validated($request, $productLine)));

        return response()->json(['data' => $this->detail($productLine->fresh())]);
    }

    public function destroy(ProductLine $productLine)
    {
        // Products stay (their line is cleared by the foreign key); series move up a level
        DB::transaction(function () use ($productLine) {
            ProductLine::where('parent_id', $productLine->id)->update(['parent_id' => $productLine->parent_id]);
            $productLine->delete();
        });

        return response()->noContent();
    }

    /** POST product-lines/{id}/products {product_ids: [...], remove?: bool} — put products in this line (or take them out). */
    public function assign(Request $request, ProductLine $productLine): JsonResponse
    {
        $data = $request->validate([
            'product_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'product_ids.*' => ['integer'],
            'remove' => ['sometimes', 'boolean'],
        ]);
        if (! empty($data['remove'])) {
            $ids = Product::whereIn('id', $data['product_ids'])->where('product_line_id', $productLine->id)->pluck('id')->all();
            $changed = $this->lines->assign(null, $ids);
        } else {
            $changed = $this->lines->assign($productLine, $data['product_ids']);
        }

        return response()->json(['data' => ['changed' => $changed, 'products_count' => $productLine->products()->count()]]);
    }

    private function save(ProductLine $line, array $data): ProductLine
    {
        $line->fill(collect($data)->only('parent_id', 'kind', 'title', 'tagline', 'story', 'hero_image_id', 'logo_id', 'accent', 'position', 'published')->all());
        if (array_key_exists('highlights', $data)) {
            $line->highlights = self::cleanHighlights($data['highlights']);
        }
        if (array_key_exists('seo', $data)) {
            $line->seo = \App\Support\Seo::clean($data['seo']);
        }
        if (! $line->exists || array_key_exists('handle', $data)) {
            $line->handle = $this->lines->uniqueHandle(($data['handle'] ?? null) ?: ($data['title'] ?? $line->title), $line->id);
        }
        $line->kind ??= 'line';
        $line->position ??= (int) ProductLine::max('position') + 1;
        $line->save();

        if (array_key_exists('product_ids', $data)) {
            $keep = array_map('intval', $data['product_ids']);
            $this->lines->assign(null, $line->products()->whereNotIn('id', $keep ?: [0])->pluck('id')->all());
            $this->lines->assign($line, $keep);
        }

        return $line;
    }

    /** At most four {title, text}; empty ones dropped. */
    public static function cleanHighlights(mixed $raw): ?array
    {
        $out = [];
        foreach (array_values((array) $raw) as $h) {
            $title = trim((string) ($h['title'] ?? ''));
            if ($title !== '' && count($out) < ProductLine::MAX_HIGHLIGHTS) {
                $out[] = ['title' => mb_substr($title, 0, 80), 'text' => mb_substr(trim((string) ($h['text'] ?? '')), 0, 300)];
            }
        }

        return $out ?: null;
    }

    private function row(ProductLine $l, int $active): array
    {
        return [
            'id' => $l->id,
            'parent_id' => $l->parent_id,
            'kind' => $l->kind,
            'title' => $l->title,
            'handle' => $l->handle,
            'tagline' => $l->tagline,
            'published' => $l->published,
            'position' => $l->position,
            'accent' => $l->accent,
            'products_count' => (int) $l->products_count,
            'active_count' => $active,
            'hero_url' => $l->heroImage?->url(),
            'logo_url' => $l->logo?->url(),
            'url' => $l->url(),
        ];
    }

    private function detail(ProductLine $l): array
    {
        $l->load('heroImage', 'logo');
        $products = $l->products()->with('variants:id,product_id,price,inventory_quantity')->orderBy('title')->limit(500)->get();

        return [
            ...$this->row($l, $products->where('status', 'active')->count()),
            'products_count' => $l->products()->count(),
            'story' => $l->story,
            'hero_image_id' => $l->hero_image_id,
            'logo_id' => $l->logo_id,
            'highlights' => $l->highlights ?? [],
            'seo' => ['title' => $l->seo['title'] ?? null, 'description' => $l->seo['description'] ?? null],
            'products' => $products->map(fn (Product $p) => [
                'id' => $p->id,
                'title' => $p->title,
                'status' => $p->status,
                'featured_image' => $p->featured_image,
                'price' => \App\Support\Money::format($p->variants->min('price')),
                'inventory' => (int) $p->variants->sum('inventory_quantity'),
            ]),
        ];
    }

    private function validated(Request $request, ?ProductLine $line): array
    {
        $data = $request->validate([
            'title' => [$line ? 'sometimes' : 'required', 'string', 'max:255'],
            'handle' => ['sometimes', 'nullable', 'string', 'max:255'],
            'kind' => ['sometimes', Rule::in(array_keys(ProductLine::KINDS))],
            'parent_id' => ['sometimes', 'nullable', 'integer'],
            'tagline' => ['sometimes', 'nullable', 'string', 'max:255'],
            'story' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'hero_image_id' => ['sometimes', 'nullable', 'integer'],
            'logo_id' => ['sometimes', 'nullable', 'integer'],
            'accent' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'highlights' => ['sometimes', 'nullable', 'array', 'max:'.ProductLine::MAX_HIGHLIGHTS],
            'highlights.*.title' => ['nullable', 'string', 'max:80'],
            'highlights.*.text' => ['nullable', 'string', 'max:300'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'published' => ['sometimes', 'boolean'],
            'seo' => ['sometimes', 'nullable', 'array'],
            'seo.title' => ['nullable', 'string', 'max:70'],
            'seo.description' => ['nullable', 'string', 'max:320'],
            'product_ids' => ['sometimes', 'array', 'max:1000'],
            'product_ids.*' => ['integer'],
        ]);

        // Images must be this store's (StoreMedia is store-scoped)
        foreach (['hero_image_id', 'logo_id'] as $key) {
            if (! empty($data[$key]) && ! StoreMedia::whereKey($data[$key])->exists()) {
                throw ValidationException::withMessages([$key => __('图片不存在')]);
            }
        }
        // Parent: this store's, top level (brand > series is one level deep), never itself
        if (! empty($data['parent_id'])) {
            $parent = ProductLine::find($data['parent_id']);
            if (! $parent || ($line && $parent->id === $line->id) || $parent->parent_id !== null
                || ($line && ProductLine::where('parent_id', $line->id)->exists())) {
                throw ValidationException::withMessages(['parent_id' => __('上级产品线无效（只能放在一个顶级品牌 / 产品线下面）')]);
            }
        }
        if (array_key_exists('product_ids', $data)
            && Product::whereIn('id', $data['product_ids'])->count() !== count(array_unique($data['product_ids']))) {
            throw ValidationException::withMessages(['product_ids' => __('包含不存在的商品')]);
        }

        return $data;
    }
}
