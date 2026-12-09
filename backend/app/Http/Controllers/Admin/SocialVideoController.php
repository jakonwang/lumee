<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\SocialVideo;
use App\Social\Klipmill;
use App\Social\KlipmillException;
use App\Social\KlipmillSettings;
use App\Social\SocialVideos;
use App\Tenancy\CurrentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Social › Videos (社媒素材): product photo → short video through Klipmill, kept in a library. */
class SocialVideoController extends Controller
{
    public function index(Request $request, CurrentStore $current): JsonResponse
    {
        $store = $current->getOrFail();
        $list = SocialVideo::with(['product:id,title', 'image'])
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('id')->paginate(24);

        return response()->json([
            'data' => collect($list->items())->map(fn ($v) => $this->row($v)),
            'meta' => ['total' => $list->total(), 'page' => $list->currentPage(), 'last_page' => $list->lastPage()],
            'counts' => SocialVideo::selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
            'klipmill' => KlipmillSettings::status($store),
            'ratios' => SocialVideo::RATIOS,
            'durations' => SocialVideo::DURATIONS,
        ]);
    }

    /** Product picker: products with their photos, and the prompt a video would get by default */
    public function products(Request $request, CurrentStore $current, SocialVideos $videos): JsonResponse
    {
        $store = $current->getOrFail();
        $q = trim((string) $request->query('q', ''));
        $products = Product::with('images')
            ->when($q !== '', fn ($query) => $query->where('title', 'like', '%'.addcslashes($q, '%_\\').'%'))
            ->orderByDesc('id')->limit(20)->get();

        return response()->json(['data' => $products->map(fn (Product $p) => [
            'id' => $p->id, 'title' => $p->title,
            'images' => $p->images->reject(fn ($i) => $i->isVideo())->values()->map(fn ($i) => ['id' => $i->id, 'url' => $i->url()]),
            'prompt' => $videos->defaultPrompt($store, $p),
        ])]);
    }

    public function store(Request $request, CurrentStore $current, SocialVideos $videos): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'image_id' => ['required', 'integer'],
            'prompt' => ['nullable', 'string', 'max:2000'],
            'aspect_ratio' => ['required', Rule::in(SocialVideo::RATIOS)],
            'duration_sec' => ['required', 'integer', Rule::in(SocialVideo::DURATIONS)],
        ]);
        $product = Product::findOrFail($data['product_id']);
        $image = ProductImage::where('product_id', $product->id)->findOrFail($data['image_id']);
        try {
            $video = $videos->make($current->getOrFail(), $product, $image, $data['prompt'] ?? null, $data['aspect_ratio'], (int) $data['duration_sec'], $request->user()?->id);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['image_id' => $e->getMessage()]);
        }

        return response()->json(['data' => $this->row($video->fresh(['product:id,title', 'image']))], 201);
    }

    public function retry(SocialVideo $video, SocialVideos $videos): JsonResponse
    {
        try {
            $videos->retry($video);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['video' => $e->getMessage()]);
        }

        return response()->json(['data' => $this->row($video->fresh(['product:id,title', 'image']))]);
    }

    public function destroy(SocialVideo $video): JsonResponse
    {
        $video->delete();

        return response()->json(['ok' => true]);
    }

    /** Save (or clear, with an empty value) the store's own Klipmill API key; checks it first */
    public function saveSettings(Request $request, CurrentStore $current): JsonResponse
    {
        $data = $request->validate(['api_key' => ['nullable', 'string', 'max:200', 'regex:/^kmk_[A-Za-z0-9_-]+$/']], [
            'api_key.regex' => __('Klipmill API Key 以 kmk_ 开头'),
        ]);
        $store = $current->getOrFail();
        $key = trim((string) ($data['api_key'] ?? ''));
        $me = [];
        if ($key !== '') {
            try {
                $me = Klipmill::guard(fn () => (new Klipmill((string) config('services.klipmill.url'), $key))->me());
            } catch (KlipmillException $e) {
                throw ValidationException::withMessages(['api_key' => $e->getMessage()]);
            }
        }
        KlipmillSettings::save($store, $key !== '' ? $key : null);

        return response()->json(['klipmill' => KlipmillSettings::status($store->fresh()), 'account' => $me['user']['account'] ?? null]);
    }

    private function row(SocialVideo $v): array
    {
        return [
            'id' => $v->id, 'status' => $v->status, 'error' => $v->error, 'prompt' => $v->prompt,
            'aspect_ratio' => $v->aspect_ratio, 'duration_sec' => $v->duration_sec,
            'product' => $v->product ? ['id' => $v->product->id, 'title' => $v->product->title] : null,
            'image_url' => $v->image?->url(), 'video_url' => $v->url(), 'size' => $v->size,
            'created_at' => $v->created_at?->toIso8601String(),
        ];
    }
}
