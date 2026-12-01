<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\LeadFinder\LeadAi;
use App\Models\OperatorAction;
use App\Models\OperatorRun;
use App\Operator\OperatorSettings;
use App\Operator\RunOperator;
use App\Operator\Tools;
use App\Tenancy\CurrentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** AI store manager (AI 店长): settings, run now, and the log of what it did each day. */
class OperatorController extends Controller
{
    /** limit key => [tool, period] (for "used today / this week") */
    private const USAGE = [
        'publish_per_day' => ['publish_product', 'day'],
        'retire_per_day' => ['retire_product', 'day'],
        'collect_per_day' => ['collect_supplier_product', 'day'],
        'seo_pages_per_day' => ['create_seo_page', 'day'],
        'lead_searches_per_day' => ['start_lead_search', 'day'],
        'enroll_per_day' => ['enroll_leads', 'day'],
        'campaigns_per_week' => ['schedule_email_campaign', 'week'],
        'designs_per_week' => ['schedule_campaign_design', 'week'],
    ];

    public function show(CurrentStore $current): JsonResponse
    {
        $store = $current->getOrFail();
        $settings = OperatorSettings::get($store);
        $tools = new Tools($store, new OperatorRun, $settings);
        $usage = [];
        foreach (self::USAGE as $key => [$tool, $period]) {
            $usage[$key] = $tools->used($tool, $period);
        }
        $runs = OperatorRun::latest('id')->limit(30)->get();

        return response()->json([
            'settings' => $settings,
            'usage' => $usage,
            'ai_ready' => LeadAi::ready($store),
            'timezone' => $store->timezone ?: 'UTC',
            'month_cost_usd' => round((float) OperatorRun::where('created_at', '>=', now()->startOfMonth())->sum('cost_usd'), 2),
            'runs' => $runs->map(fn (OperatorRun $r) => $this->present($r)),
        ]);
    }

    public function update(Request $request, CurrentStore $current): JsonResponse
    {
        $limit = ['required', 'integer', 'min:0', 'max:200'];
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'run_hour' => ['required', 'integer', 'between:0,23'],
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
            'supplier_sites' => ['array', 'max:30'],
            'supplier_sites.*' => ['string', 'max:200'],
            'web_research' => ['required', 'boolean'],
            'max_usd_per_run' => ['required', 'numeric', 'min:0.2', 'max:50'],
        ]);
        $store = $current->getOrFail();
        if ($data['enabled'] && ! LeadAi::ready($store)) {
            throw ValidationException::withMessages(['enabled' => __('请先在「获客雷达 › 设置」里填写 Claude API Key')]);
        }
        $data['goals'] = trim((string) ($data['goals'] ?? ''));
        $data['max_usd_per_run'] = round((float) $data['max_usd_per_run'], 2);

        return response()->json(['settings' => OperatorSettings::save($store, $data)]);
    }

    public function runNow(CurrentStore $current): JsonResponse
    {
        $store = $current->getOrFail();
        if (! LeadAi::ready($store)) {
            throw ValidationException::withMessages(['run' => __('请先在「获客雷达 › 设置」里填写 Claude API Key')]);
        }
        if (OperatorRun::whereIn('status', ['queued', 'running'])->where('created_at', '>=', now()->subHour())->exists()) {
            throw ValidationException::withMessages(['run' => __('AI 店长正在工作，请等这一轮完成')]);
        }
        $run = OperatorRun::create(['trigger' => 'manual', 'status' => 'queued']);
        RunOperator::dispatch($run->id);

        return response()->json(['data' => $this->present($run)], 202);
    }

    public function showRun(int $id): JsonResponse
    {
        $run = OperatorRun::findOrFail($id);

        return response()->json(['data' => [...$this->present($run), 'actions' => OperatorAction::where('run_id', $run->id)->oldest('id')->get()
            ->map(fn (OperatorAction $a) => ['id' => $a->id, 'tool' => $a->tool, 'area' => $a->area, 'reason' => $a->reason, 'status' => $a->status,
                'input' => $a->input, 'result' => $a->result, 'subject_type' => $a->subject_type, 'subject_id' => $a->subject_id, 'created_at' => $a->created_at])]]);
    }

    private function present(OperatorRun $r): array
    {
        return ['id' => $r->id, 'trigger' => $r->trigger, 'status' => $r->status, 'summary' => $r->summary, 'plan' => $r->plan ?? [],
            'actions_count' => $r->actions_count, 'turns' => $r->turns, 'web_searches' => $r->web_searches, 'cost_usd' => (float) $r->cost_usd,
            'error' => $r->error, 'created_at' => $r->created_at, 'started_at' => $r->started_at, 'finished_at' => $r->finished_at];
    }
}
