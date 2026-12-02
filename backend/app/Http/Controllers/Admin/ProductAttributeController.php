<?php

namespace App\Http\Controllers\Admin;

use App\Catalog\ProductSpecs;
use App\Http\Controllers\Controller;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeValue;
use App\Models\ProductImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The spec attribute library (规格参数库), per store and optionally per product line; plus adding a product video. */
class ProductAttributeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rows = ProductAttribute::query()
            ->when($request->query('line'), fn ($q, $line) => $line === 'none' ? $q->whereNull('product_line_id') : $q->where('product_line_id', (int) $line))
            ->withCount('values')->orderBy('position')->orderBy('id')->get();

        return response()->json(['data' => $rows->map(fn ($a) => [...$a->toApi(), 'products_count' => (int) $a->values_count])->values(),
            'types' => ProductAttribute::TYPES, 'certifications' => ProductSpecs::CERTIFICATIONS]);
    }

    public function store(Request $request): JsonResponse
    {
        if (ProductAttribute::count() >= ProductSpecs::MAX_ATTRIBUTES) {
            throw ValidationException::withMessages(['name' => __('规格参数最多 :p0 个', ['p0' => ProductSpecs::MAX_ATTRIBUTES])]);
        }
        $a = ProductAttribute::create([...$this->validated($request, true), 'position' => (int) ProductAttribute::max('position') + 1]);

        return response()->json(['data' => $a->toApi()], 201);
    }

    public function show(ProductAttribute $productAttribute): JsonResponse
    {
        return response()->json(['data' => $productAttribute->toApi()]);
    }

    public function update(Request $request, ProductAttribute $productAttribute): JsonResponse
    {
        $data = $this->validated($request, false);
        $typeChanged = isset($data['type']) && $data['type'] !== $productAttribute->type;
        $productAttribute->update($data);
        if ($typeChanged || array_key_exists('options', $data)) {
            // Values that no longer fit the type / options are removed; numbers are recomputed
            $specs = app(ProductSpecs::class);
            foreach (ProductAttributeValue::where('attribute_id', $productAttribute->id)->get() as $v) {
                $q = ProductAttributeValue::where('product_id', $v->product_id)->where('attribute_id', $v->attribute_id);
                $norm = rescue(fn () => $specs->normalise($productAttribute, $v->value), null, false);
                $norm ? $q->update(['value' => $norm[0], 'value_num' => $norm[1]]) : $q->delete();
            }
        }

        return response()->json(['data' => $productAttribute->fresh()->toApi()]);
    }

    public function destroy(ProductAttribute $productAttribute)
    {
        $productAttribute->delete();   // values go with it (cascade)
        \App\Models\Translation::where('type', ProductAttribute::TRANSLATION_TYPE)->where('resource_id', $productAttribute->id)->delete();

        return response()->noContent();
    }

    public function reorder(Request $request): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'max:'.ProductSpecs::MAX_ATTRIBUTES], 'ids.*' => ['integer']])['ids'];
        foreach (array_values($ids) as $i => $id) {
            ProductAttribute::whereKey($id)->update(['position' => $i]);   // store-scoped
        }

        return response()->json(['ok' => true]);
    }

    /** A YouTube / Vimeo video for the product gallery (attached when the product is saved, like an uploaded image). */
    public function video(Request $request): JsonResponse
    {
        $data = $request->validate([
            'url' => ['required', 'string', 'max:500'],
            'poster_id' => ['nullable', 'integer'],
            'alt' => ['nullable', 'string', 'max:255'],
        ]);
        if (! \App\Themes\VideoEmbed::url($data['url'])) {
            throw ValidationException::withMessages(['url' => __('只支持 YouTube 或 Vimeo 视频链接')]);
        }
        $poster = ! empty($data['poster_id']) ? ProductImage::whereNull('product_id')->where('media_type', 'image')->find($data['poster_id']) : null;
        if (! empty($data['poster_id']) && ! $poster) {
            throw ValidationException::withMessages(['poster_id' => __('封面图不存在')]);
        }
        if ($poster) {
            $poster->update(['media_type' => 'video', 'video_url' => trim($data['url']), 'alt' => $data['alt'] ?? $poster->alt]);
            $item = $poster;
        } else {
            $item = ProductImage::create(['disk' => config('lumee.media_disk'), 'path' => '', 'media_type' => 'video',
                'video_url' => trim($data['url']), 'alt' => $data['alt'] ?? null]);
        }

        return response()->json(['data' => $item->fresh()->toApi()], 201);
    }

    /** AI: read the product's specs from its description / supplier page. Only a proposal; the editor saves it. */
    public function extract(\App\Models\Product $product, \App\Tenancy\CurrentStore $current): JsonResponse
    {
        $store = $current->getOrFail();
        if (! \App\LeadFinder\LeadAi::ready($store)) {
            throw ValidationException::withMessages(['ai' => __('还没有配置 AI（Claude API Key）')]);
        }
        try {
            return response()->json(['data' => app(\App\Content\ContentAi::class)->extractSpecs($store, $product)]);
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['ai' => $e->getMessage()]);
        }
    }

    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'name' => [$req, 'string', 'max:80'],
            'group' => ['sometimes', 'nullable', 'string', 'max:60'],
            'unit' => ['sometimes', 'nullable', 'string', 'max:20'],
            'type' => [$req, Rule::in(array_keys(ProductAttribute::TYPES))],
            'options' => ['sometimes', 'nullable', 'array', 'max:'.ProductAttribute::MAX_OPTIONS],
            'options.*' => ['nullable', 'string', 'max:80'],
            'filterable' => ['sometimes', 'boolean'],
            'comparable' => ['sometimes', 'boolean'],
            'product_line_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        foreach (['name', 'group', 'unit'] as $k) {
            if (array_key_exists($k, $data)) {
                $data[$k] = trim((string) $data[$k]) ?: null;
            }
        }
        if (array_key_exists('options', $data)) {
            $data['options'] = array_values(array_unique(array_filter(array_map(fn ($o) => trim((string) $o), (array) $data['options'])))) ?: null;
        }
        if (array_key_exists('product_line_id', $data) && $data['product_line_id']) {
            $data['product_line_id'] = \App\Models\ProductLine::whereKey($data['product_line_id'])->value('id')   // this store's only
                ?? throw ValidationException::withMessages(['product_line_id' => __('产品线不存在')]);
        }
        $type = $data['type'] ?? null;
        if ($type === 'select' && $creating && empty($data['options'])) {
            throw ValidationException::withMessages(['options' => __('“选项”类型需要至少一个选项')]);
        }

        return $data;
    }
}
