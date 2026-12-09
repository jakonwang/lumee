<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\SocialVideo;
use App\Social\Klipmill;
use App\Social\KlipmillException;
use App\Social\KlipmillSettings;
use App\Social\SocialScript;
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
            'max_shots' => SocialVideo::MAX_SHOTS,
            'ai' => \App\LeadFinder\LeadAi::ready($store),
            'durations' => SocialVideo::DURATIONS,
        ]);
    }

    /** Product picker: products with their photos */
    public function products(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $products = Product::with('images')
            ->when($q !== '', fn ($query) => $query->where('title', 'like', '%'.addcslashes($q, '%_\\').'%'))
            ->orderByDesc('id')->limit(20)->get();

        return response()->json(['data' => $products->map(fn (Product $p) => [
            'id' => $p->id, 'title' => $p->title,
            'images' => $p->images->reject(fn ($i) => $i->isVideo())->values()->map(fn ($i) => ['id' => $i->id, 'url' => $i->url()]),
        ])]);
    }

    /** A script draft for a product (AI when the store has it, otherwise a template); nothing is saved */
    public function plan(Request $request, CurrentStore $current, SocialScript $script): JsonResponse
    {
        $data = $request->validate(['product_id' => ['required', 'integer'], 'shots' => ['required', 'integer', 'min:1', 'max:'.SocialVideo::MAX_SHOTS]]);
        $product = Product::findOrFail($data['product_id']);
        try {
            return response()->json(['data' => $script->plan($current->getOrFail(), $product, (int) $data['shots'])]);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['product_id' => $e->getMessage()]);
        }
    }

    public function store(Request $request, CurrentStore $current, SocialVideos $videos): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'aspect_ratio' => ['required', Rule::in(SocialVideo::RATIOS)],
            'shots' => ['required', 'array', 'min:1', 'max:'.SocialVideo::MAX_SHOTS],
            'shots.*.image_id' => ['required', 'integer'],
            'shots.*.prompt' => ['nullable', 'string', 'max:2000'],
            'shots.*.line' => ['nullable', 'string', 'max:120'],
            'shots.*.duration' => ['required', 'integer', Rule::in(SocialVideo::DURATIONS)],
            'captions_on' => ['boolean'],
            'caption' => ['nullable', 'string', 'max:2200'],
            'hashtags' => ['array', 'max:10'],
            'hashtags.*' => ['string', 'max:40'],
        ]);
        $product = Product::findOrFail($data['product_id']);
        try {
            $video = $videos->make($current->getOrFail(), $product, $data['shots'], $data['aspect_ratio'], (bool) ($data['captions_on'] ?? true),
                $data['caption'] ?? null, $data['hashtags'] ?? [], $request->user()?->id);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['shots' => $e->getMessage()]);
        }

        return response()->json(['data' => $this->row($video->fresh(['product:id,title', 'image']))], 201);
    }

    /** The post caption and hashtags can change any time (they are not in the video) */
    public function update(Request $request, SocialVideo $video): JsonResponse
    {
        $data = $request->validate(['caption' => ['nullable', 'string', 'max:2200'], 'hashtags' => ['array', 'max:10'], 'hashtags.*' => ['string', 'max:40']]);
        $video->forceFill(['caption' => trim((string) ($data['caption'] ?? '')) ?: null, 'hashtags' => SocialScript::cleanHashtags($data['hashtags'] ?? [])])->save();

        return response()->json(['data' => $this->row($video->fresh(['product:id,title', 'image']))]);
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
            'stage' => $v->stage, 'captions_on' => $v->captions_on, 'caption' => $v->caption, 'hashtags' => $v->hashtags ?? [],
            'shots' => array_map(fn ($s) => ['image_id' => $s['image_id'], 'line' => $s['line'] ?? '', 'duration' => $s['duration'], 'done' => ! empty($s['file_id']), 'error' => $s['error'] ?? null], $v->shots ?? []),
            'created_at' => $v->created_at?->toIso8601String(),
        ];
    }
}
