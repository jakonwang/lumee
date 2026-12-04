<?php

namespace App\Payments;

use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * MoMo e-wallet (Vietnam), through MoMo's payment gateway API v2 (https://developers.momo.vn). VND orders only.
 *
 * start(): POST /v2/gateway/api/create (requestType captureWallet) → the buyer pays on MoMo's page or in the app, and comes
 * back to /checkout/momo/return with the signed result; MoMo also posts the same result to /webhooks/momo (IPN).
 * Every request and result is signed with HMAC-SHA256 over "key=value&…" (keys in alphabetical order) with the secret key.
 * orders.payment_reference holds MoMo's orderId (ours, one per attempt) until paid, then MoMo's transId, which refunds use.
 * Amounts are whole dong (Lumée keeps minor units, ×100).
 */
class MomoGateway implements PaymentGateway
{
    public function key(): string
    {
        return 'momo';
    }

    public function label(): string
    {
        return __('MoMo e-wallet');
    }

    public function isAvailable(): bool
    {
        return filled(config('services.momo.partner_code')) && filled(config('services.momo.access_key')) && filled(config('services.momo.secret_key'));
    }

    public function supportsCurrency(string $currency): bool
    {
        return strtoupper($currency) === 'VND';
    }

    public static function base(): string
    {
        return config('services.momo.env') === 'live' ? 'https://payment.momo.vn' : 'https://test-payment.momo.vn';
    }

    public static function dong(int $minor): int
    {
        return (int) round($minor / 100);
    }

    public function start(Order $order, string $storefrontUrl): ?string
    {
        if (! $this->supportsCurrency($order->currency)) {
            throw new RuntimeException(__('MoMo only accepts payments in Vietnamese dong. Please choose another payment method.'));
        }
        $order->loadMissing('store');
        // MoMo wants a new orderId for each attempt (paying again after leaving the page)
        $momoOrderId = $order->token.'-'.base_convert((string) now()->getTimestampMs(), 10, 36);
        $req = [
            'partnerCode' => (string) config('services.momo.partner_code'),
            'requestId' => (string) Str::uuid(),
            'amount' => self::dong((int) $order->total),
            'orderId' => $momoOrderId,
            'orderInfo' => mb_substr(trim(($order->store?->name ?? '').' '.$order->name()), 0, 255),
            'redirectUrl' => "{$storefrontUrl}/checkout/momo/return?order={$order->token}",
            'ipnUrl' => "{$storefrontUrl}/webhooks/momo",
            'requestType' => 'captureWallet',
            'extraData' => base64_encode(json_encode(['order_id' => $order->id])),
            'lang' => app()->getLocale() === 'vi' ? 'vi' : 'en',
        ];
        $req['signature'] = self::sign(self::raw($req, ['amount', 'extraData', 'ipnUrl', 'orderId', 'orderInfo', 'partnerCode', 'redirectUrl', 'requestId', 'requestType']));

        $res = Http::acceptJson()->asJson()->timeout(30)->post(self::base().'/v2/gateway/api/create', $req);
        if ($res->failed() || (int) $res->json('resultCode', -1) !== 0 || ! $res->json('payUrl')) {
            report(new RuntimeException('MoMo create failed: '.$res->body()));
            throw new RuntimeException(__('Payment could not be started. Please try again.'));
        }
        $order->update(['payment_reference' => $momoOrderId]);

        return $res->json('payUrl');
    }

    /** "accessKey=…&amount=…&…" over the given fields (MoMo's documented order, which is alphabetical). */
    private static function raw(array $data, array $fields): string
    {
        $pairs = ['accessKey' => (string) config('services.momo.access_key')];
        foreach ($fields as $f) {
            $pairs[$f] = (string) ($data[$f] ?? '');
        }
        ksort($pairs, SORT_STRING);

        return collect($pairs)->map(fn ($v, $k) => "$k=$v")->implode('&');
    }

    private static function sign(string $raw): string
    {
        return hash_hmac('sha256', $raw, (string) config('services.momo.secret_key'));
    }

    /** The signed result MoMo sends to the redirect URL and the IPN. */
    public static function validResult(array $r): bool
    {
        if (blank(config('services.momo.secret_key')) || ! is_string($r['signature'] ?? null)) {
            return false;
        }
        $raw = self::raw($r, ['amount', 'extraData', 'message', 'orderId', 'orderInfo', 'orderType', 'partnerCode', 'payType', 'requestId', 'responseTime', 'resultCode', 'transId']);

        return hash_equals(self::sign($raw), $r['signature']);
    }

    /** Our order id, from the extraData we sent. */
    public static function orderIdFrom(array $r): ?int
    {
        $data = json_decode((string) base64_decode((string) ($r['extraData'] ?? ''), true), true);

        return is_array($data) && isset($data['order_id']) ? (int) $data['order_id'] : null;
    }

    /**
     * Apply a signed result (redirect or IPN) to the order: paid when MoMo says success for this attempt and the full
     * amount. Returns true when the order is (now) paid.
     */
    public function applyResult(Order $order, array $r): bool
    {
        if ($order->isPaid()) {
            return true;
        }
        if ($order->payment_gateway !== 'momo' || ($r['orderId'] ?? null) !== $order->payment_reference) {
            return false;
        }
        if ((int) ($r['resultCode'] ?? -1) !== 0 || (int) ($r['amount'] ?? -1) !== self::dong((int) $order->total)) {
            return false;
        }
        $order->markPaid((string) $r['transId']);

        return true;
    }

    /** Ask MoMo about the order's current attempt (POST /v2/gateway/api/query); marks it paid if so. */
    public function confirm(Order $order): bool
    {
        if ($order->isPaid()) {
            return true;
        }
        $momoOrderId = (string) $order->payment_reference;
        if ($order->payment_gateway !== 'momo' || ! str_starts_with($momoOrderId, $order->token)) {
            return false;
        }
        $req = ['partnerCode' => (string) config('services.momo.partner_code'), 'requestId' => (string) Str::uuid(), 'orderId' => $momoOrderId, 'lang' => 'en'];
        $req['signature'] = self::sign(self::raw($req, ['orderId', 'partnerCode', 'requestId']));
        $res = Http::acceptJson()->asJson()->timeout(30)->post(self::base().'/v2/gateway/api/query', $req);
        if ($res->failed()) {
            throw new RuntimeException('MoMo query failed: '.$res->body());
        }
        if ((int) $res->json('resultCode', -1) !== 0 || (int) $res->json('amount') !== self::dong((int) $order->total)) {
            return false;
        }
        $order->markPaid((string) $res->json('transId'));

        return true;
    }

    public function refundsOnline(): bool
    {
        return true;
    }

    /** POST /v2/gateway/api/refund against MoMo's transId. */
    public function refund(Order $order, int $amount, string $idempotencyKey): ?string
    {
        $transId = (string) $order->payment_reference;
        if (! ctype_digit($transId) || $order->paid_at === null) {
            throw new RuntimeException(__('找不到这笔订单的 MoMo 付款记录，无法自动退款'));
        }
        $req = [
            'partnerCode' => (string) config('services.momo.partner_code'),
            'orderId' => 'rf-'.substr(hash('sha256', $idempotencyKey), 0, 40),   // the same refund retried keeps its id
            'requestId' => (string) Str::uuid(),
            'amount' => self::dong($amount),
            'transId' => $transId,
            'lang' => 'en',
            'description' => mb_substr('Refund '.$order->name(), 0, 255),
        ];
        $req['signature'] = self::sign(self::raw($req, ['amount', 'description', 'orderId', 'partnerCode', 'requestId', 'transId']));
        $res = Http::acceptJson()->asJson()->timeout(30)->post(self::base().'/v2/gateway/api/refund', $req);
        if ($res->failed() || (int) $res->json('resultCode', -1) !== 0) {
            report(new RuntimeException('MoMo refund failed: '.$res->body()));
            throw new RuntimeException(__('MoMo 退款失败：').($res->json('message') ?: __('请稍后重试')));
        }

        return (string) ($res->json('transId') ?: $req['orderId']);
    }
}
