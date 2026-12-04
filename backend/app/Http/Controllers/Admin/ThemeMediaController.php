<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductImage;
use App\Models\StoreMedia;
use App\Tenancy\CurrentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Theme editor media library: the store's theme images (uploads) and its product photos, importing a
 * product photo as a theme image, and alt text / focal points per image. Everything is store-scoped.
 */
class ThemeMediaController extends Controller
{
    private const PER_PAGE = 40;

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source' => ['sometimes', 'nullable', 'in:uploads,products'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ], ['source.in' => __('图片来源只能是 uploads 或 products')]);
        $q = trim((string) ($data['q'] ?? ''));
        $like = $q !== '' ? '%'.addcslashes($q, '%_\\').'%' : null;

        if (($data['source'] ?? 'uploads') === 'products') {
            $page = ProductImage::query()
                ->join('products', 'products.id', '=', 'product_images.product_id')
                ->where('product_images.media_type', '!=', 'video')->whereNotNull('product_images.path')
                ->when($like, fn ($w) => $w->where(fn ($x) => $x->where('products.title', 'like', $like)->orWhere('product_images.alt', 'like', $like)))
                ->orderByDesc('product_images.id')
                ->select('product_images.*', 'products.title as product_title')
                ->paginate(self::PER_PAGE);

            return response()->json(['data' => collect($page->items())->map(fn (ProductImage $i) => [
                'product_image_id' => $i->id, 'url' => $i->url(), 'width' => $i->width, 'height' => $i->height,
                'alt' => (string) ($i->alt ?? ''), 'product_title' => (string) $i->product_title,
            ])->values(), 'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage()]]);
        }

        $page = StoreMedia::query()
            ->when($like, fn ($w) => $w->where(fn ($x) => $x->where('alt', 'like', $like)->orWhere('path', 'like', $like)))
            ->orderByDesc('id')->paginate(self::PER_PAGE);

        return response()->json(['data' => collect($page->items())->map->toApi()->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage()]]);
    }

    /** A product photo copied into the theme images (the product can later change or delete its own). */
    public function import(Request $request, CurrentStore $current): JsonResponse
    {
        $data = $request->validate(['product_image_id' => ['required', 'integer']], [
            'product_image_id.required' => __('请选择一张商品图片'),
        ]);
        $image = ProductImage::findOrFail((int) $data['product_image_id']);   // store-scoped
        if ($image->isVideo() || ! $image->path) {
            throw ValidationException::withMessages(['product_image_id' => __('视频不能作为主题图片，请选择图片')]);
        }
        $bytes = rescue(fn () => Storage::disk($image->disk)->get($image->path), null, false);
        if ($bytes === null || $bytes === '') {
            throw ValidationException::withMessages(['product_image_id' => __('读取不到这张图片的文件')]);
        }
        $ext = strtolower(pathinfo($image->path, PATHINFO_EXTENSION)) ?: 'jpg';
        $ext = in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true) ? $ext : 'jpg';
        $disk = config('lumee.media_disk');
        $path = 'stores/'.$current->id().'/theme/'.Str::uuid().'.'.$ext;
        Storage::disk($disk)->put($path, $bytes, ['visibility' => 'public']);
        $info = @getimagesizefromstring($bytes) ?: null;

        $media = StoreMedia::create([
            'disk' => $disk, 'path' => $path, 'size' => strlen($bytes),
            'width' => $info[0] ?? $image->width, 'height' => $info[1] ?? $image->height,
            'alt' => $image->alt ? mb_substr((string) $image->alt, 0, 255) : null,
        ]);

        return response()->json(['data' => $media->refresh()->toApi()], 201);
    }

    /** Alt text and focal points (0–100 %; the phone focal point null = same as on computers). */
    public function update(Request $request, int $id): JsonResponse
    {
        $media = StoreMedia::findOrFail($id);   // store-scoped
        $data = $request->validate([
            'alt' => ['sometimes', 'nullable', 'string', 'max:255'],
            'focal_x' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'focal_y' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'focal_mobile_x' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'focal_mobile_y' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
        ], [
            'alt.max' => __('替代文字不能超过 255 个字'),
            '*.integer' => __('焦点位置必须是 0 到 100 之间的整数'),
            '*.min' => __('焦点位置必须是 0 到 100 之间的整数'),
            '*.max' => __('焦点位置必须是 0 到 100 之间的整数'),
        ]);
        if (array_key_exists('alt', $data)) {
            $data['alt'] = trim(preg_replace('/\p{C}/u', '', (string) $data['alt']) ?? '') ?: null;
        }
        // The phone focal point is both coordinates or none
        if (array_key_exists('focal_mobile_x', $data) || array_key_exists('focal_mobile_y', $data)) {
            $mx = array_key_exists('focal_mobile_x', $data) ? $data['focal_mobile_x'] : $media->focal_mobile_x;
            $my = array_key_exists('focal_mobile_y', $data) ? $data['focal_mobile_y'] : $media->focal_mobile_y;
            if ($mx === null || $my === null) {
                $data['focal_mobile_x'] = $data['focal_mobile_y'] = null;
            }
        }
        $media->fill($data)->save();

        return response()->json(['data' => $media->refresh()->toApi()]);
    }
}
