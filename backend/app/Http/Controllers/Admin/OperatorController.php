<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\LeadFinder\LeadAi;
use App\Models\OperatorAction;
use App\Models\OperatorMemory;
use App\Models\OperatorRun;
use App\Operator\Memory;
use App\Operator\Operator;
use App\Operator\OperatorSettings;
use App\Operator\RunOperator;
use App\Operator\ToolRegistry;
use App\Operator\Tools;
use App\Tenancy\CurrentStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * AI store manager (AI 店长): settings and permissions, run now, the log of what it did, the approval queue,
 * undo, and its memory (the merchant's goals and KPIs, its own lessons).
 */
class OperatorController extends Controller
{
    public function show(Request $request, CurrentStore $current): JsonResponse
    {
        $kind = $request->validate(['kind' => ['sometimes', 'nullable', Rule::in(OperatorRun::KINDS)]])['kind'] ?? null;
        $store = $current->getOrFail();
        $settings = OperatorSettings::get($store);
        $tools = new Tools($store, new OperatorRun, $settings);
        $usage = [];
        foreach (ToolRegistry::limitUsage() as $key => [$tool, $period]) {
            $usage[$key] = $tools->used($tool, $period);
        }
        // Enough for a few days of hourly checks (the log folds quiet ones into one row) without losing the daily and weekly runs
        $runs = OperatorRun::when($kind, fn ($q) => $q->where('kind', $kind))->latest('id')->limit(100)->get();

        return response()->json([
            'settings' => $settings,
            'usage' => $usage,
            'ai_ready' => LeadAi::ready($store),
            'timezone' => $store->timezone ?: 'UTC',
            'month_cost_usd' => round(Operator::monthSpent($store), 2),
            'registry' => array_map(fn ($t) => [...$t, 'mode' => OperatorSettings::permission($settings, $t['name'])], ToolRegistry::describe()),
            'pending_count' => OperatorAction::where('status', 'pending')->count(),
            'kpis' => Memory::kpis($store),
            'undo_days' => Tools::UNDO_DAYS,
            'next_runs' => self::nextRuns($settings, CarbonImmutable::now($store->timezone ?: 'UTC')),
            'markets' => \App\Models\Market::orderBy('id')->get(['id', 'name'])->map(fn ($m) => ['id' => $m->id, 'name' => $m->name]),
            'runs' => $runs->map(fn (OperatorRun $r) => $this->present($r)),
        ]);
    }

    /** routes/console.php: lumee:operator runs at this minute of every hour */
    public const RUN_MINUTE = 5;

    /** When each kind of run next starts (store time, ISO 8601 with offset); null when it is off. The scheduler looks at five past each hour. */
    public static function nextRuns(array $settings, CarbonImmutable $now): array
    {
        $sc = $settings['schedule'];
        $at = fn (CarbonImmutable $d, int $h) => $d->setTime($h, self::RUN_MINUTE);
        $daily = $at($now, (int) $sc['daily_hour']);
        $daily = $daily->lte($now) ? $daily->addDay() : $daily;
        $weekly = $at($now->startOfWeek()->addDays((int) $sc['weekly_day'] - 1), (int) $sc['weekly_hour']);
        $weekly = $weekly->lte($now) ? $weekly->addWeek() : $weekly;
        $hourly = $now->startOfHour()->addMinutes(self::RUN_MINUTE);
        $hourly = $hourly->lte($now) ? $hourly->addHour() : $hourly;
        $on = (bool) $settings['enabled'];

        return [
            'hourly' => $on && ! empty($sc['hourly']) ? $hourly->toIso8601String() : null,
            'daily' => $on ? $daily->toIso8601String() : null,
            'weekly' => $on ? $weekly->toIso8601String() : null,
        ];
    }

    public function update(Request $request, CurrentStore $current): JsonResponse
    {
        $limit = ['required', 'integer', 'min:0', 'max:200'];
        $hour = ['integer', 'between:0,23'];
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'run_hour' => ['sometimes', ...$hour],
            'goals' => ['nullable', 'string', 'max:2000'],
            'areas' => ['required', 'array'],
            'areas.*' => ['boolean'],
            'limits' => ['required', 'array'],
            'limits.publish_per_day' => ['required', 'integer', 'min:0', 'max:50'],
            'limits.retire_per_day' => ['required', 'integer', 'min:0', 'max:50'],
            'limits.collect_per_day' => ['required', 'integer', 'min:0', 'max:100'],
            'limits.seo_pages_per_day' => ['required', 'integer', 'min:0', 'max:20'],
            'limits.lead_searches_per_day' => ['required', 'integer', 'min:0', 'max:5'],
            'limits.enroll_per_day' => $limit,
            'limits.campaigns_per_week' => ['required', 'integer', 'min:0', 'max:7'],
            'limits.designs_per_week' => ['required', 'integer', 'min:0', 'max:7'],
            'limits.lines_per_day' => ['sometimes', 'integer', 'min:0', 'max:50'],
            'limits.specs_per_day' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'limits.transfers_per_week' => ['sometimes', 'integer', 'min:0', 'max:20'],
            // the store-wide toolkit: daily / weekly limits and the guardrails enforced in code
            'limits.price_changes_per_day' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'limits.min_margin_pct' => ['sometimes', 'integer', 'min:0', 'max:95'],
            'limits.max_price_change_pct' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'limits.purchase_orders_per_day' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'limits.po_max_amount' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'limits.promotions_per_week' => ['sometimes', 'integer', 'min:0', 'max:14'],
            'limits.max_discount_pct' => ['sometimes', 'integer', 'min:1', 'max:80'],
            'limits.rewrites_per_day' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'limits.translation_batches_per_day' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'limits.review_replies_per_day' => ['sometimes', 'integer', 'min:0', 'max:200'],
            'limits.customer_messages_per_day' => ['sometimes', 'integer', 'min:0', 'max:50'],
            'limits.answers_per_day' => ['sometimes', 'integer', 'min:0', 'max:200'],
            'limits.order_actions_per_day' => ['sometimes', 'integer', 'min:0', 'max:200'],
            'limits.ship_sla_days' => ['sometimes', 'integer', 'min:1', 'max:60'],
            'limits.ad_recommendations_per_day' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'limits.experiments_per_week' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'limits.tasks_per_day' => ['sometimes', 'integer', 'min:0', 'max:50'],
            'limits.*' => ['integer', 'min:0', 'max:1000000'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => [Rule::in(ToolRegistry::MODES)],
            'schedule' => ['sometimes', 'array'],
            'schedule.hourly' => ['sometimes', 'boolean'],
            'schedule.daily_hour' => ['sometimes', ...$hour],
            'schedule.weekly_day' => ['sometimes', 'integer', 'between:1,7'],
            'schedule.weekly_hour' => ['sometimes', ...$hour],
            'supplier_sites' => ['array', 'max:30'],
            'supplier_sites.*' => ['string', 'max:200'],
            'web_research' => ['required', 'boolean'],
            'max_usd_per_run' => ['required', 'numeric', 'min:0.2', 'max:50'],
            'max_usd_per_month' => ['sometimes', 'numeric', 'min:1', 'max:2000'],
            'ai_model' => ['sometimes', 'in:quality,economy'],
            'approval_expires_hours' => ['sometimes', 'integer', 'between:1,336'],
        ]);
        $unknown = array_diff(array_keys($data['permissions'] ?? []), ToolRegistry::names());
        if ($unknown) {
            throw ValidationException::withMessages(['permissions' => __('没有这个工具：:p0', ['p0' => implode(', ', $unknown)])]);
        }
        $store = $current->getOrFail();
        if ($data['enabled'] && ! LeadAi::ready($store)) {
            throw ValidationException::withMessages(['enabled' => __('请先在「获客雷达 › 设置」里填写 Claude API Key')]);
        }
        $data['goals'] = trim((string) ($data['goals'] ?? ''));
        $data['max_usd_per_run'] = round((float) $data['max_usd_per_run'], 2);

        return response()->json(['settings' => OperatorSettings::save($store, $data)]);
    }

    public function runNow(Request $request, CurrentStore $current): JsonResponse
    {
        $kind = $request->validate(['kind' => ['sometimes', Rule::in(['hourly', 'daily', 'weekly'])]])['kind'] ?? 'daily';
        $store = $current->getOrFail();
        if (! LeadAi::ready($store)) {
            throw ValidationException::withMessages(['run' => __('请先在「获客雷达 › 设置」里填写 Claude API Key')]);
        }
        if (OperatorRun::where('kind', '!=', 'chat')->whereIn('status', ['queued', 'running'])->where('created_at', '>=', now()->subHour())->exists()) {
            throw ValidationException::withMessages(['run' => __('AI 店长正在工作，请等这一轮完成')]);
        }
        if (Operator::monthSpent($store) >= (float) OperatorSettings::get($store)['max_usd_per_month']) {
            throw ValidationException::withMessages(['run' => __('本月 AI 预算已用完')]);
        }
        $run = OperatorRun::create(['trigger' => 'manual', 'kind' => $kind, 'status' => 'queued']);
        RunOperator::dispatch($run->id);

        return response()->json(['data' => $this->present($run)], 202);
    }

    public function showRun(int $id): JsonResponse
    {
        $run = OperatorRun::findOrFail($id);

        return response()->json(['data' => [...$this->present($run), 'actions' => OperatorAction::where('run_id', $run->id)->oldest('id')->get()
            ->map(fn (OperatorAction $a) => $this->action($a))]]);
    }

    // ---- approvals and undo ----

    /** The approval queue; ?expired=1 adds the requests that expired unanswered in the last 14 days (shown greyed) */
    public function approvals(Request $request): JsonResponse
    {
        $expired = $request->boolean('expired');
        $rows = OperatorAction::where(fn ($q) => $q->where('status', 'pending')
            ->when($expired, fn ($q) => $q->orWhere(fn ($w) => $w->where('approval', 'expired')->where('decided_at', '>=', now()->subDays(14)))))
            ->orderByRaw("CASE status WHEN 'pending' THEN 0 ELSE 1 END")->latest('id')->limit(150)->get();

        return response()->json(['data' => $rows->map(fn (OperatorAction $a) => $this->action($a))]);
    }

    public function approve(Request $request, CurrentStore $current, int $id): JsonResponse
    {
        $a = OperatorAction::where('status', 'pending')->findOrFail($id);
        $store = $current->getOrFail();
        $a->forceFill(['decided_by' => $request->user()?->id, 'decided_at' => now(), 'approval' => 'approved'])->save();
        $run = OperatorRun::find($a->run_id) ?? new OperatorRun;
        try {
            (new Tools($store, $run, OperatorSettings::get($store)))->execute($a);
        } catch (RuntimeException $e) {
            $a->forceFill(['status' => 'error', 'result' => ['error' => Str::limit($e->getMessage(), 300)]])->save();
        } catch (Throwable $e) {
            report($e);
            $a->forceFill(['status' => 'error', 'result' => ['error' => __('系统出错：:p0', ['p0' => Str::limit($e->getMessage(), 200)])]])->save();
        }

        return response()->json(['data' => $this->action($a->fresh())]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $note = $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null;
        $a = OperatorAction::where('status', 'pending')->findOrFail($id);
        $a->forceFill(['status' => 'blocked', 'approval' => 'rejected', 'decided_by' => $request->user()?->id, 'decided_at' => now(),
            'result' => [...(array) $a->result, 'error' => '商家没有批准', 'reject_note' => trim((string) $note) ?: null]])->save();

        return response()->json(['data' => $this->action($a)]);
    }

    public function undo(Request $request, CurrentStore $current, int $id): JsonResponse
    {
        $a = OperatorAction::findOrFail($id);
        $store = $current->getOrFail();
        try {
            (new Tools($store, OperatorRun::find($a->run_id) ?? new OperatorRun, OperatorSettings::get($store)))->undo($a, $request->user()?->id);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['undo' => $e->getMessage()]);
        }

        return response()->json(['data' => $this->action($a->fresh())]);
    }

    // ---- memory: goals, KPIs, notes ----

    public function memories(CurrentStore $current): JsonResponse
    {
        $store = $current->getOrFail();
        $rows = OperatorMemory::orderByDesc('pinned')->latest('id')->limit(200)->get();

        return response()->json(['data' => $rows->map(fn (OperatorMemory $m) => $this->memory($store, $m))]);
    }

    public function storeMemory(Request $request, CurrentStore $current): JsonResponse
    {
        $m = new OperatorMemory(['source' => 'merchant']);
        $this->fillMemory($request, $m);

        return response()->json(['data' => $this->memory($current->getOrFail(), $m)], 201);
    }

    public function updateMemory(Request $request, CurrentStore $current, int $id): JsonResponse
    {
        $m = OperatorMemory::findOrFail($id);
        $this->fillMemory($request, $m);

        return response()->json(['data' => $this->memory($current->getOrFail(), $m)]);
    }

    public function destroyMemory(int $id): JsonResponse
    {
        OperatorMemory::findOrFail($id)->delete();

        return response()->json(null, 204);
    }

    private function fillMemory(Request $request, OperatorMemory $m): void
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(OperatorMemory::KINDS)],
            'title' => ['required', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:2000'],
            'pinned' => ['sometimes', 'boolean'],
            'expires_at' => ['nullable', 'date'],
            'data' => ['nullable', 'array'],
            'data.metric' => ['required_if:kind,kpi', Rule::in(OperatorMemory::METRICS)],
            'data.market_id' => ['nullable', 'integer'],
            'data.target' => ['required_if:kind,kpi', 'numeric', 'min:0'],
            'data.period' => ['required_if:kind,kpi', Rule::in(['week', 'month'])],
        ]);
        if ($data['kind'] === 'kpi' && ! empty($data['data']['market_id']) && ! \App\Models\Market::whereKey($data['data']['market_id'])->exists()) {
            throw ValidationException::withMessages(['data.market_id' => __('找不到这个市场')]);
        }
        $m->fill([
            'kind' => $data['kind'], 'title' => trim($data['title']), 'body' => trim((string) ($data['body'] ?? '')) ?: null,
            'pinned' => (bool) ($data['pinned'] ?? $m->pinned ?? false), 'expires_at' => $data['expires_at'] ?? null,
            'data' => $data['kind'] === 'kpi' ? ['metric' => $data['data']['metric'], 'market_id' => ($data['data']['market_id'] ?? null) ?: null,
                'target' => (float) $data['data']['target'], 'period' => $data['data']['period']] : null,
        ])->save();
    }

    private function memory($store, OperatorMemory $m): array
    {
        return ['id' => $m->id, 'kind' => $m->kind, 'title' => $m->title, 'body' => $m->body, 'data' => $m->data, 'source' => $m->source,
            'pinned' => (bool) $m->pinned, 'expires_at' => $m->expires_at, 'created_at' => $m->created_at,
            'progress' => $m->kind === 'kpi' ? Memory::progress($store, (array) $m->data) : null];
    }

    public static function action(OperatorAction $a): array
    {
        $meta = ToolRegistry::get($a->tool);

        return ['id' => $a->id, 'run_id' => $a->run_id, 'tool' => $a->tool, 'label' => $meta['label'] ?? null, 'area' => $a->area, 'reason' => $a->reason,
            'status' => $a->status, 'approval' => $a->approval, 'input' => $a->input, 'preview' => Memory::preview((array) $a->input), 'result' => $a->result,
            'subject_type' => $a->subject_type, 'subject_id' => $a->subject_id, 'decided_at' => $a->decided_at, 'undone_at' => $a->undone_at,
            'can_undo' => $a->status === 'ok' && ! $a->undone_at && ($meta['undo'] ?? false) && ($meta['group'] || $a->undo)
                && $a->created_at?->gte(now()->subDays(Tools::UNDO_DAYS)),
            'created_at' => $a->created_at];
    }

    private function present(OperatorRun $r): array
    {
        return ['id' => $r->id, 'trigger' => $r->trigger, 'kind' => $r->kind ?? 'daily', 'title' => $r->title, 'status' => $r->status, 'summary' => $r->summary, 'plan' => $r->plan ?? [],
            'actions_count' => $r->actions_count, 'turns' => $r->turns, 'web_searches' => $r->web_searches, 'cost_usd' => (float) $r->cost_usd,
            'error' => $r->error, 'created_at' => $r->created_at, 'started_at' => $r->started_at, 'finished_at' => $r->finished_at];
    }

    /** The to-dos the AI left for the merchant and shop staff (open first, then the last 30 days) */
    public function tasks(Request $request): JsonResponse
    {
        $status = $request->validate(['status' => ['sometimes', Rule::in(\App\Models\OperatorTask::STATUSES)]])['status'] ?? null;
        $rows = \App\Models\OperatorTask::when($status, fn ($q) => $q->where('status', $status), fn ($q) => $q->where(fn ($w) => $w->where('status', 'open')->orWhere('updated_at', '>=', now()->subDays(30))))
            ->orderByRaw("CASE status WHEN 'open' THEN 0 ELSE 1 END")->orderByRaw("CASE priority WHEN 'high' THEN 0 WHEN 'normal' THEN 1 ELSE 2 END")->latest('id')->limit(200)->get();

        return response()->json(['data' => $rows, 'open' => \App\Models\OperatorTask::where('status', 'open')->count()]);
    }

    public function updateTask(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(\App\Models\OperatorTask::STATUSES)]]);
        $task = \App\Models\OperatorTask::findOrFail($id);   // this store's only
        $task->update($data);

        return response()->json(['data' => $task]);
    }
}
