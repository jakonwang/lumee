<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Store;
use App\Payments\ZaloPayGateway;
use App\Tenancy\CurrentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ZaloPay callback: {data, mac} for a successful payment (mac = HMAC-SHA256 of data with key2).
 * Answer return_code 1 when taken, -1 for a bad mac (ZaloPay then retries up to 3 times).
 */
class ZaloPayWebhookController extends Controller
{
    public function __invoke(Request $request, ZaloPayGateway $zalopay, CurrentStore $current): JsonResponse
    {
        $data = ZaloPayGateway::callbackData($request->json()->all());
        if ($data === null) {
            return response()->json(['return_code' => -1, 'return_message' => 'mac not equal']);
        }
        $embed = json_decode((string) ($data['embed_data'] ?? ''), true);
        $order = Order::withoutGlobalScope('store')->find((int) ($embed['order_id'] ?? 0));
        if ($order && $order->payment_gateway === 'zalopay' && $order->payment_reference === ($data['app_trans_id'] ?? null)) {
            $current->set(Store::findOrFail($order->store_id));
            $zalopay->applyCallback($order, $data);
        }

        return response()->json(['return_code' => 1, 'return_message' => 'success']);
    }
}
