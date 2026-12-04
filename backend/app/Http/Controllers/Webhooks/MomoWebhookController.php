<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Store;
use App\Payments\MomoGateway;
use App\Tenancy\CurrentStore;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** MoMo IPN: the signed payment result, posted as JSON. MoMo expects 204 No Content once it has been taken. */
class MomoWebhookController extends Controller
{
    public function __invoke(Request $request, MomoGateway $momo, CurrentStore $current): Response
    {
        $result = $request->json()->all();
        if (! MomoGateway::validResult($result)) {
            return response('Invalid signature', 400);
        }
        // Our order id from the extraData we sent, cross-checked against this attempt's orderId
        $order = Order::withoutGlobalScope('store')->find((int) MomoGateway::orderIdFrom($result));
        if ($order && $order->payment_gateway === 'momo' && $order->payment_reference === ($result['orderId'] ?? null)) {
            $current->set(Store::findOrFail($order->store_id));
            $momo->applyResult($order, $result);
        }

        return response()->noContent();
    }
}
