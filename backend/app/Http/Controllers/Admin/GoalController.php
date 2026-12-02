<?php

namespace App\Http\Controllers\Admin;

use App\Goals\GoalPlanner;
use App\Http\Controllers\Controller;
use App\Tenancy\CurrentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** AI manager › Business goals (经营目标): the owner's numbers and what they mean per month and per day. */
class GoalController extends Controller
{
    public function show(CurrentStore $current, GoalPlanner $planner): JsonResponse
    {
        return response()->json($planner->plan($current->getOrFail()));
    }

    /** What the AI manager's actions of the last 30 days brought (orders, gross profit, visits) */
    public function actionResults(CurrentStore $current, \App\Operator\ActionResults $results): JsonResponse
    {
        return response()->json($results->report($current->getOrFail()));
    }

    public function update(Request $request, CurrentStore $current, GoalPlanner $planner): JsonResponse
    {
        $data = $request->validate([
            'monthly_profit' => ['sometimes', 'numeric', 'min:0', 'max:100000000'],
            'min_margin_pct' => ['sometimes', 'numeric', 'min:0', 'max:90'],
            'ad_budget_month' => ['sometimes', 'numeric', 'min:0', 'max:10000000'],
            'ai_budget_usd' => ['sometimes', 'numeric', 'min:1', 'max:2000'],
            'focus' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $store = $current->getOrFail();
        GoalPlanner::save($store, $data);

        return response()->json($planner->plan($store->fresh()));
    }
}
