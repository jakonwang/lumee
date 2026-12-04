<?php

namespace App\Payments;

use App\Models\Order;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * ZaloPay (Vietnam): the ZaloPay wallet, plus cards and bank apps on ZaloPay's gateway page, through the v2 API
 * (https://docs.zalopay.vn). VND orders only.
 *
 * start(): POST /v2/create → order_url. The buyer comes back to /checkout/zalopay/return with a checksum (HMAC-SHA256
 * with key2), and ZaloPay posts {data, mac} to /webhooks/zalopay (mac = HMAC-SHA256 of data with key2). Requests we send
 * are signed with key1.
 * orders.payment_reference holds our app_trans_id ("yymmdd_…", Vietnam date, one per attempt) until paid, then
 * ZaloPay's zp_trans_id, which refunds use. Amounts are whole dong (Lumée keeps minor units, ×100).
 */
class ZaloPayGateway implements PaymentGateway
{
    public function key(): string
    {
        return 'zalopay';
    }

    public function label(): string
    {
        return __('ZaloPay (wallet, cards & bank apps)');
    }

    public function isAvailable(): bool
    {
        return filled(config('services.zalopay.app_id')) && filled(config('services.zalopay.key1')) && filled(config('services.zalopay.key2'));
    }

    public function supportsCurrency(string $currency): bool
    {
        return strtoupper($currency) === 'VND';
    }

    public static function base(): string
    {
        return config('services.zalopay.env') === 'live' ? 'https://openapi.zalopay.vn' : 'https://sb-openapi.zalopay.vn';
    }

    private static function mac(string $data, string $key): string
    {
        return hash_hmac('sha256', $data, (string) config("services.zalopay.$key"));
    }

    public function start(Order $order, string $storefrontUrl): ?string
    {
        if (! $this->supportsCurrency($order->currency)) {
            throw new RuntimeException(__('ZaloPay only accepts payments in Vietnamese dong. Please choose another payment method.'));
        }
        $order->loadMissing('store');
        $appId = (int) config('services.zalopay.app_id');
        // "yymmdd_" in Vietnam time, then something unique to this attempt (max 40 characters)
        $appTransId = now('Asia/Ho_Chi_Minh')->format('ymd').'_'.$order->id.'x'.base_convert((string) now()->getTimestampMs(), 10, 36);
        $req = [
            'app_id' => $appId,
            'app_user' => mb_substr((string) ($order->email ?: 'guest'), 0, 50),
            'app_trans_id' => $appTransId,
            'app_time' => now()->getTimestampMs(),
            'amount' => MomoGateway::dong((int) $order->total),
            'item' => '[]',
            'description' => mb_substr(trim(($order->store?->name ?? '').' - '.$order->name()), 0, 256),
            'embed_data' => json_encode(['redirecturl' => "{$storefrontUrl}/checkout/zalopay/return?order={$order->token}", 'order_id' => $order->id]),
            'bank_code' => '',
            'callback_url' => "{$storefrontUrl}/webhooks/zalopay",
        ];
        $req['mac'] = self::mac(implode('|', [$req['app_id'], $req['app_trans_id'], $req['app_user'], $req['amount'], $req['app_time'], $req['embed_data'], $req['item']]), 'key1');

        $res = Http::asForm()->acceptJson()->timeout(30)->post(self::base().'/v2/create', $req);
        if ($res->failed() || (int) $res->json('return_code') !== 1 || ! $res->json('order_url')) {
            report(new RuntimeException('ZaloPay create failed: '.$res->body()));
            throw new RuntimeException(__('Payment could not be started. Please try again.'));
        }
        $order->update(['payment_reference' => $appTransId]);

        return $res->json('order_url');
    }

    /** The checksum ZaloPay adds to the redirect URL. */
    public static function validRedirect(array $q): bool
    {
        if (blank(config('services.zalopay.key2')) || ! is_string($q['checksum'] ?? null)) {
            return false;
        }
        $data = implode('|', array_map(fn ($k) => (string) ($q[$k] ?? ''), ['appid', 'apptransid', 'pmcid', 'bankcode', 'amount', 'discountamount', 'status']));

        return hash_equals(self::mac($data, 'key2'), $q['checksum']);
    }

    /** The callback body {data, mac}: the decoded data when the mac is right, else null. */
    public static function callbackData(array $body): ?array
    {
        if (blank(config('services.zalopay.key2')) || ! is_string($body['data'] ?? null) || ! is_string($body['mac'] ?? null)) {
            return null;
        }
        if (! hash_equals(self::mac($body['data'], 'key2'), $body['mac'])) {
            return null;
        }
        $data = json_decode($body['data'], true);

        return is_array($data) ? $data : null;
    }

    /** Apply a verified callback (ZaloPay only calls back for successful payments). Returns true when the order is (now) paid. */
    public function applyCallback(Order $order, array $data): bool
    {
        if ($order->isPaid()) {
            return true;
        }
        if ($order->payment_gateway !== 'zalopay' || ($data['app_trans_id'] ?? null) !== $order->payment_reference
            || (int) ($data['amount'] ?? -1) !== MomoGateway::dong((int) $order->total)) {
            return false;
        }
        $order->markPaid((string) $data['zp_trans_id']);

        return true;
    }

    /** Ask ZaloPay about the order's current attempt (POST /v2/query); marks it paid if so. */
    public function confirm(Order $order): bool
    {
        if ($order->isPaid()) {
            return true;
        }
        $appTransId = (string) $order->payment_reference;
        if ($order->payment_gateway !== 'zalopay' || ! preg_match('/^\d{6}_/', $appTransId)) {
            return false;
        }
        $appId = (string) config('services.zalopay.app_id');
        $res = Http::asForm()->acceptJson()->timeout(30)->post(self::base().'/v2/query', [
            'app_id' => $appId, 'app_trans_id' => $appTransId,
            'mac' => self::mac($appId.'|'.$appTransId.'|'.config('services.zalopay.key1'), 'key1'),
        ]);
        if ($res->failed()) {
            throw new RuntimeException('ZaloPay query failed: '.$res->body());
        }
        if ((int) $res->json('return_code') !== 1 || (int) $res->json('amount') !== MomoGateway::dong((int) $order->total)) {
            return false;   // 2 = failed, 3 = not paid yet / processing
        }
        $order->markPaid((string) $res->json('zp_trans_id'));

        return true;
    }

    public function refundsOnline(): bool
    {
        return true;
    }

    /** POST /v2/refund against zp_trans_id. "Processing" (3) counts as sent: ZaloPay finishes it on its side. */
    public function refund(Order $order, int $amount, string $idempotencyKey): ?string
    {
        $zpTransId = (string) $order->payment_reference;
        if (! ctype_digit($zpTransId) || $order->paid_at === null) {
            throw new RuntimeException(__('找不到这笔订单的 ZaloPay 付款记录，无法自动退款'));
        }
        $appId = (string) config('services.zalopay.app_id');
        $timestamp = now()->getTimestampMs();
        $description = mb_substr('Refund '.$order->name(), 0, 100);
        $req = [
            // yymmdd_appid_unique; the same refund retried keeps its id
            'm_refund_id' => now('Asia/Ho_Chi_Minh')->format('ymd').'_'.$appId.'_'.substr(hash('sha256', $idempotencyKey), 0, 20),
            'app_id' => $appId,
            'zp_trans_id' => $zpTransId,
            'amount' => MomoGateway::dong($amount),
            'timestamp' => $timestamp,
            'description' => $description,
        ];
        $req['mac'] = self::mac(implode('|', [$appId, $zpTransId, $req['amount'], $description, $timestamp]), 'key1');
        $res = Http::asForm()->acceptJson()->timeout(30)->post(self::base().'/v2/refund', $req);
        if ($res->failed() || ! in_array((int) $res->json('return_code'), [1, 3], true)) {
            report(new RuntimeException('ZaloPay refund failed: '.$res->body()));
            throw new RuntimeException(__('ZaloPay 退款失败：').($res->json('return_message') ?: __('请稍后重试')));
        }

        return (string) ($res->json('refund_id') ?: $req['m_refund_id']);
    }
}
