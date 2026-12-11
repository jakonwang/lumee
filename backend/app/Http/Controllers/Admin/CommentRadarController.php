<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\LeadFinder\LeadAi;
use App\LeadFinder\LeadProfiles;
use App\LeadFinder\LeadSettings;
use App\Models\CommentOpportunity;
use App\Models\CommentWatch;
use App\Social\CommentRadar;
use App\Tenancy\CurrentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Social › Comment opportunities (评论机会): watch keywords, read the videos found, post the comment by hand, mark it done. */
class CommentRadarController extends Controller
{
    public function index(Request $request, CurrentStore $current): JsonResponse
    {
        $store = $current->getOrFail();
        $status = in_array($request->query('status'), CommentOpportunity::STATUSES, true) ? $request->query('status') : 'new';
        $list = CommentOpportunity::where('status', $status)
            ->when($request->query('platform'), fn ($q, $p) => $q->where('platform', $p))
            ->when($request->query('watch'), fn ($q, $w) => $q->where('comment_watch_id', (int) $w))
            ->when($status === 'commented', fn ($q) => $q->orderByDesc('commented_at'), fn ($q) => $q->orderByDesc('score'))
            ->orderByDesc('id')->paginate(30);
        $tz = $store->timezone ?: 'UTC';

        return response()->json([
            'data' => collect($list->items())->map(fn ($o) => $this->row($o)),
            'meta' => ['total' => $list->total(), 'page' => $list->currentPage(), 'last_page' => $list->lastPage()],
            'counts' => CommentOpportunity::selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
            'watches' => CommentWatch::orderBy('id')->get()->map(fn ($w) => $this->watchRow($w)),
            'countries' => collect(LeadProfiles::countries())->map(fn ($c, $k) => ['code' => $k, 'name' => $c['zh']])->values(),
            'ready' => ['serp' => LeadSettings::serpReady($store), 'ai' => LeadAi::ready($store)],
            'today' => CommentOpportunity::where('status', 'commented')->where('commented_at', '>=', now($tz)->startOfDay()->utc())->count(),
            'daily_guide' => CommentRadar::DAILY_GUIDE,
        ]);
    }

    /** Watch a keyword in a country (or search it again) and look for its videos now. */
    public function search(Request $request, CurrentStore $current, CommentRadar $radar): JsonResponse
    {
        $data = $request->validate([
            'keyword' => ['required', 'string', 'min:2', 'max:120'],
            'country' => ['required', Rule::in(array_keys(LeadProfiles::countries()))],
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => [Rule::in(CommentRadar::PLATFORMS)],
            'daily' => ['sometimes', 'boolean'],
        ]);
        $store = $current->getOrFail();
        if (! LeadSettings::serpReady($store)) {
            throw ValidationException::withMessages(['keyword' => __('找视频需要先在「获客雷达 › 设置」里填写 SerpApi Key')]);
        }
        $keyword = trim(preg_replace('/\s+/u', ' ', $data['keyword']));
        $watch = CommentWatch::firstOrNew(['keyword' => $keyword, 'country' => $data['country']]);
        if (! $watch->exists && CommentWatch::count() >= CommentRadar::MAX_WATCHES) {
            throw ValidationException::withMessages(['keyword' => __('最多监控 :n 个关键词，请先删除不用的', ['n' => CommentRadar::MAX_WATCHES])]);
        }
        $watch->fill(['platforms' => array_values(array_unique($data['platforms'])), 'daily' => $data['daily'] ?? ($watch->exists ? $watch->daily : true)])->save();

        return response()->json($this->run($radar, $watch));
    }

    public function runWatch(int $id, CommentRadar $radar): JsonResponse
    {
        return response()->json($this->run($radar, CommentWatch::findOrFail($id)));
    }

    public function updateWatch(Request $request, int $id): JsonResponse
    {
        $w = CommentWatch::findOrFail($id);
        $w->fill($request->validate(['daily' => ['required', 'boolean']]))->save();

        return response()->json(['data' => $this->watchRow($w)]);
    }

    /** The videos already found stay (they point at no watch any more). */
    public function destroyWatch(int $id): JsonResponse
    {
        CommentWatch::findOrFail($id)->delete();

        return response()->json(['ok' => true]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $o = CommentOpportunity::findOrFail($id);
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(CommentOpportunity::STATUSES)],
            'draft' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        if (array_key_exists('draft', $data) && $data['draft'] !== $o->draft) {
            $o->draft_zh = null;   // the translation was of the old text
        }
        $o->fill($data);
        if ($o->isDirty('status')) {
            $done = $o->status === 'commented';
            $o->commented_at = $done ? now() : null;
            $o->commented_by = $done ? $request->user()?->id : null;
        }
        $o->save();

        return response()->json(['data' => $this->row($o)]);
    }

    public function draft(int $id, CurrentStore $current, CommentRadar $radar): JsonResponse
    {
        try {
            return response()->json(['data' => $this->row($radar->draft($current->getOrFail(), CommentOpportunity::findOrFail($id)))]);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['draft' => $e->getMessage()]);
        }
    }

    /** The video's author → 达人合作. */
    public function creator(int $id, CurrentStore $current, CommentRadar $radar): JsonResponse
    {
        $c = $radar->toCreator($current->getOrFail(), CommentOpportunity::findOrFail($id));
        if (! $c) {
            throw ValidationException::withMessages(['creator' => __('这个视频没有作者主页信息，无法加入达人库')]);
        }

        return response()->json(['data' => ['id' => $c->id, 'name' => $c->name, 'new' => $c->wasRecentlyCreated]], $c->wasRecentlyCreated ? 201 : 200);
    }

    private function run(CommentRadar $radar, CommentWatch $watch): array
    {
        try {
            return $radar->run(app(CurrentStore::class)->getOrFail(), $watch) + ['watch' => $this->watchRow($watch)];
        } catch (RuntimeException $e) {
            $watch->forceFill(['error' => mb_substr($e->getMessage(), 0, 300)])->save();
            throw ValidationException::withMessages(['keyword' => $e->getMessage()]);
        }
    }

    private function watchRow(CommentWatch $w): array
    {
        return $w->only('id', 'keyword', 'country', 'platforms', 'daily', 'last_run_at', 'error');
    }

    private function row(CommentOpportunity $o): array
    {
        return [...$o->only('id', 'platform', 'url', 'title', 'channel', 'channel_url', 'snippet', 'published_at', 'views', 'keyword', 'country', 'score',
            'draft', 'draft_zh', 'status', 'commented_at'), 'score_reasons' => [...CommentRadar::rate($o)[1], ...($o->score_reasons ?? [])], 'can_add_creator' => (bool) $o->channel_url];
    }
}
