<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Profit\ProfitReport;
use App\Profit\ProfitSettings;
use App\Support\Money;
use App\Tenancy\CurrentStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Analytics › Profit (利润台账): what the store made after goods, fees, shipping, returns, ads and AI; and those cost settings. */
class ProfitController extends Controller
{
    public function report(Request $request, CurrentStore $current, ProfitReport $report): JsonResponse
    {
        $store = $current->getOrFail();
        $days = in_array((int) $request->query('days'), [7, 30, 90], true) ? (int) $request->query('days') : 30;
        $today = CarbonImmutable::now($store->timezone ?: 'UTC');
        [$from, $to] = [$today->subDays($days - 1)->startOfDay(), $today->endOfDay()];
        $r = $report->build($store, $from, $to);
        $money = ['revenue', 'goods', 'fees', 'shipping', 'reserve', 'contribution', 'ads', 'after_ads', 'ai', 'profit'];
        $fmt = function (array $row) use ($money) {
            foreach ($money as $k) {
                if (array_key_exists($k, $row)) {
                    $row[$k] = Money::format($row[$k]);
                }
            }

            return $row;
        };

        return response()->json([
            'currency' => $store->baseCurrency(),
            'range' => [$from->toDateString(), $to->toDateString()],
            'settings' => $r['settings'],
            'totals' => $fmt($r['totals']),
            'products' => array_map($fmt, array_slice($r['products'], 0, 100)),
            'markets' => array_map($fmt, $r['markets']),
            'notes' => $r['notes'],
        ]);
    }

    public function settings(Request $request, CurrentStore $current): JsonResponse
    {
        $data = $request->validate([
            'payment_fee_pct' => ['sometimes', 'numeric', 'min:0', 'max:20'],
            'payment_fee_fixed' => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'shipping_cost_per_order' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'return_reserve_pct' => ['sometimes', 'numeric', 'min:0', 'max:50'],
        ]);

        return response()->json(['settings' => ProfitSettings::save($current->getOrFail(), $data)]);
    }
}
