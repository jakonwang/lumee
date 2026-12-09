<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SocialPost;
use App\Models\SocialVideo;
use App\Social\KlipmillSettings;
use App\Social\SocialPosts;
use App\Social\SocialReport;
use App\Support\Money;
use Carbon\CarbonImmutable;
use App\Tenancy\CurrentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Social › Posts (发布计划): finished videos sent to social accounts: connected ones through the platforms' APIs, GeeLark cloud phones through Klipmill. */
class SocialPostController extends Controller
{
    public function index(Request $request, CurrentStore $current): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(SocialPost::STATUSES)],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'video_id' => ['nullable', 'integer'],
        ]);
        $when = 'COALESCE(scheduled_at, created_at)';
        $list = SocialPost::with(['video.product:id,title', 'video.image'])
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['video_id'] ?? null, fn ($q, $id) => $q->where('social_video_id', $id))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereRaw("{$when} >= ?", [Carbon::parse($d)->utc()]))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->whereRaw("{$when} < ?", [Carbon::parse($d)->utc()]))
            // Coming up first (soonest first), then what is past (latest first)
            ->orderByRaw("CASE WHEN {$when} >= ? THEN 0 ELSE 1 END", [$now = now()])
            ->orderByRaw("CASE WHEN {$when} >= ? THEN {$when} END asc", [$now])
            ->orderByRaw("{$when} desc")->orderByDesc('id')->paginate(50);

        return response()->json([
            'data' => collect($list->items())->map(fn (SocialPost $p) => $this->row($p)),
            'meta' => ['total' => $list->total(), 'page' => $list->currentPage(), 'last_page' => $list->lastPage()],
            'counts' => SocialPost::selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
            'klipmill' => KlipmillSettings::status($current->getOrFail()),
            'max_accounts' => SocialPost::MAX_ACCOUNTS,
        ]);
    }

    /** What the videos brought over the last N days (视频效果) */
    public function report(Request $request, CurrentStore $current, SocialReport $report): JsonResponse
    {
        $days = (int) ($request->validate(['days' => ['nullable', 'integer', Rule::in([7, 30, 90])]])['days'] ?? 30);
        $store = $current->getOrFail();
        $to = CarbonImmutable::now();
        $r = $report->build($store, $to->subDays($days), $to);
        $fmt = fn (array $row) => ['revenue' => Money::format($row['revenue'])] + $row;

        return response()->json([
            'days' => $days, 'currency' => $store->baseCurrency(),
            'totals' => $fmt($r['totals']),
            'videos' => array_map($fmt, $r['videos']),
            'platforms' => array_map($fmt, $r['platforms']),
            'posts' => array_map($fmt, $r['posts']),
        ]);
    }

    /** The social accounts the store owner's computer can post to; online=false when Klipmill isn't open on it */
    public function accounts(CurrentStore $current, SocialPosts $posts): JsonResponse
    {
        $store = $current->getOrFail();

        return response()->json($posts->accounts($store) + ['klipmill' => KlipmillSettings::client($store) !== null]);
    }

    public function store(Request $request, CurrentStore $current, SocialPosts $posts): JsonResponse
    {
        $platforms = implode('|', SocialPost::PLATFORMS);
        $data = $request->validate([
            'video_id' => ['required', 'integer'],
            'accounts' => ['required', 'array', 'min:1', 'max:'.SocialPost::MAX_ACCOUNTS],
            'accounts.*.uid' => ['required', 'string', 'max:200', "regex:/^(geelark:[^:\\s]+:({$platforms})|direct:\\d+)$/"],
            'accounts.*.name' => ['required', 'string', 'max:200'],
            'caption' => ['required', 'string', 'max:2200'],
            'scheduled_at' => ['nullable', 'date'],
        ]);
        $video = SocialVideo::findOrFail($data['video_id']);
        $at = isset($data['scheduled_at']) ? Carbon::parse($data['scheduled_at'])->utc() : null;
        if ($at && $at->gt(now()->addDays(90))) {
            throw ValidationException::withMessages(['scheduled_at' => __('最多提前 90 天定时')]);
        }
        $accounts = array_map(fn ($a) => ['uid' => $a['uid'], 'name' => $a['name'], 'platform' => explode(':', $a['uid'])[2] ?? ''], $data['accounts']);
        $created = $posts->schedule($current->getOrFail(), $video, $accounts, trim($data['caption']), $at?->isFuture() ? $at : null, $request->user()?->id);

        return response()->json(['data' => $created->map(fn (SocialPost $p) => $this->row($p->fresh(['video.product', 'video.image'])))], 201);
    }

    public function retry(SocialPost $post, SocialPosts $posts): JsonResponse
    {
        $posts->retry($post);

        return response()->json(['data' => $this->row($post->fresh(['video.product', 'video.image']))]);
    }

    /** Only posts not yet handed to a cloud phone can be removed (GeeLark can't be called back from here) */
    public function destroy(SocialPost $post): JsonResponse
    {
        if (! in_array($post->status, ['queued', 'failed'], true)) {
            throw ValidationException::withMessages(['post' => __('已经交给云手机的发布不能在这里撤回')]);
        }
        $post->delete();

        return response()->json(['ok' => true]);
    }

    private function row(SocialPost $p): array
    {
        $v = $p->video;

        return [
            'id' => $p->id, 'status' => $p->status, 'error' => $p->error, 'link' => $p->link,
            'clicks' => $p->clicks, 'views' => $p->views, 'likes' => $p->likes, 'comments' => $p->comments, 'direct' => $p->direct(),
            'tracked_url' => ($store = app(CurrentStore::class)->get()) ? $p->trackedUrl($store) : null,
            'account' => ['uid' => $p->account_uid, 'name' => $p->account_name, 'platform' => $p->platform],
            'caption' => $p->caption,
            'scheduled_at' => $p->scheduled_at?->toIso8601String(), 'submitted_at' => $p->submitted_at?->toIso8601String(),
            'published_at' => $p->published_at?->toIso8601String(), 'created_at' => $p->created_at?->toIso8601String(),
            'waiting' => $p->status === 'queued' && $p->attempts > 0,
            'video' => $v ? ['id' => $v->id, 'product' => $v->product?->title, 'image_url' => $v->image?->url(), 'video_url' => $v->url(), 'aspect_ratio' => $v->aspect_ratio] : null,
        ];
    }
}
