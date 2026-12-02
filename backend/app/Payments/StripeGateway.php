<?php

namespace App\Payments;

use App\Models\Order;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Stripe Checkout (hosted payment page) — card data never touches our servers (PCI SAQ A).
 * Payment is confirmed by the checkout.session.completed webhook, not by the redirect.
 *
 * With Stripe Connect on (services.stripe.connect) this is a destination charge: the money
 * goes to the store's own Express account, on_behalf_of that account, and the platform's
 * transaction fee is kept as an application fee. Without Connect (local dev) every payment
 * lands in the platform account.
 */
class StripeGateway implements PaymentGateway
{
    public function key(): string
    {
        return 'stripe';
    }

    public function label(): string
    {
        // "Card, Klarna, Alipay" when the store offers extra methods through Stripe
        $current = app(\App\Tenancy\CurrentStore::class);
        $extra = $current->check() ? PaymentSettings::for($current->getOrFail())->stripeMethods() : [];
        if (! $extra) {
            return __('Credit / debit card');
        }

        return implode(', ', [__('Card'), ...array_map(fn ($m) => PaymentSettings::STRIPE_METHODS[$m][0], $extra)]);
    }

    public function isAvailable(): bool
    {
        return filled(config('services.stripe.secret'));
    }

    public function start(Order $order, string $storefrontUrl): ?string
    {
        $currency = strtolower($order->currency);
        $params = [
            'mode' => 'payment',
            'customer_email' => $order->email,
            'client_reference_id' => (string) $order->id,
            'metadata[order_id]' => $order->id,
            'metadata[store_id]' => $order->store_id,
            'payment_intent_data[metadata][order_id]' => $order->id,
            'success_url' => "{$storefrontUrl}/orders/{$order->token}?paid=1",
            'cancel_url' => "{$storefrontUrl}/orders/{$order->token}",
        ];

        // Subscriptions: keep the card on a Stripe customer so renewals can be charged off-session
        $subscribing = $order->items->contains(fn ($i) => $i->plan);
        if ($subscribing) {
            $params['customer_creation'] = 'always';
            $params['payment_intent_data[setup_future_usage]'] = 'off_session';
            $params['metadata[subscription]'] = '1';
        }

        $connect = app(StripeConnect::class);
        if ($connect->enabled()) {
            $store = $order->store()->first();
            if (! $store || ! $connect->ready($store)) {
                throw new RuntimeException(__('Card payments are not available for this store yet. Please choose another payment method.'));
            }
            $rate = app(\App\Billing\Billing::class)->limits($store)['fee_bp'];
            $fee = (int) round($order->total * $rate / 10000);
            $params['payment_intent_data[transfer_data][destination]'] = $store->stripe_account_id;
            $params['payment_intent_data[on_behalf_of]'] = $store->stripe_account_id;
            if ($fee > 0) {
                $params['payment_intent_data[application_fee_amount]'] = $fee;
            }
            $order->forceFill(['stripe_account' => $store->stripe_account_id, 'application_fee' => $fee])->save();
        }

        if ($order->discount_total > 0) {
            // Stripe line items can't be negative, so a discounted order is charged as one line
            $count = $order->items->sum('quantity');
            $lines = [["Order {$order->name()} ({$count} ".($count === 1 ? 'item' : 'items').", discount {$order->discount_code} applied)", $order->total, 1, null, $this->itemImages($order, $storefrontUrl)]];
        } else {
            $lines = $order->items->map(fn ($i) => [$i->title, $i->price, $i->quantity, $i->variant_title ?: null, array_filter([$this->absoluteImage($i->image, $storefrontUrl)])])->all();
            if ($order->shipping_total > 0) {
                $lines[] = ['Shipping: '.($order->shipping_method['name'] ?? ''), $order->shipping_total, 1];
            }
            if ($order->tax_total > 0 && ! $order->taxes_included) {
                $lines[] = [($order->tax_lines[0]['name'] ?? 'Tax').' '.($order->tax_lines[0]['rate'] ?? '').'%', $order->tax_total, 1];
            }
            if ($order->duty_total > 0) {
                $lines[] = ['Import duties', $order->duty_total, 1];   // charged at checkout in some markets
            }
            // Anything else that changes the amount due (a gift card paying part of it…): charge the exact total
            if (array_sum(array_map(fn ($l) => $l[1] * $l[2], $lines)) !== (int) $order->total) {
                $count = $order->items->sum('quantity');
                $lines = [["Order {$order->name()} ({$count} ".($count === 1 ? 'item' : 'items').')', $order->total, 1, null, $this->itemImages($order, $storefrontUrl)]];
            }
        }

        // $looks: what only makes the payment page look like the store (photos, variant, branding)
        $looks = [];
        foreach (array_values($lines) as $n => $line) {
            [$name, $amount, $qty] = $line;
            $params["line_items[{$n}][quantity]"] = $qty;
            $params["line_items[{$n}][price_data][currency]"] = $currency;
            $params["line_items[{$n}][price_data][unit_amount]"] = $amount;
            $params["line_items[{$n}][price_data][product_data][name]"] = $name;
            if (filled($line[3] ?? null)) {
                $looks["line_items[{$n}][price_data][product_data][description]"] = mb_substr((string) $line[3], 0, 200);
            }
            foreach (array_slice(array_values($line[4] ?? []), 0, 8) as $k => $img) {
                $looks["line_items[{$n}][price_data][product_data][images][{$k}]"] = $img;
            }
        }
        $looks += $this->branding($order, $storefrontUrl);

        // Card installments (Mexico MSI / Brazil parcelamento) where the market offers them
        if (! $subscribing && Installments::forOrder($order)) {
            $params['payment_method_options[card][installments][enabled]'] = 'true';
        }

        // Extra methods the store turned on (Klarna, Alipay…) — only those that take this currency
        $methods = $subscribing ? [] : PaymentSettings::for($order->store()->first())->stripeMethods($order->currency);   // saved-card renewals need cards
        $base = $params;
        if ($methods) {
            foreach (['card', ...$methods] as $i => $m) {
                $params["payment_method_types[{$i}]"] = $m;
            }
            if (in_array('wechat_pay', $methods, true)) {
                $params['payment_method_options[wechat_pay][client]'] = 'web';
            }
        }

        // Stripe refuses the whole session for one bad part — a method not activated in the Stripe dashboard,
        // a logo URL it can't fetch — so drop parts until it takes one: the buyer must always get to pay.
        // Each variant has its own idempotency key (Stripe rejects a reused key with other parameters).
        $attempts = array_filter([
            '-m-b' => $methods && $looks ? $params + $looks : null,
            '-b' => $looks ? $base + $looks : null,
            '-m' => $methods ? $params : null,
            '' => $base,
        ]);
        foreach ($attempts as $suffix => $attempt) {
            $response = Http::asForm()
                ->withToken(config('services.stripe.secret'))
                ->withHeaders(['Idempotency-Key' => 'order-'.$order->token.$suffix])
                ->post('https://api.stripe.com/v1/checkout/sessions', $attempt);
            if ($response->successful()) {
                break;
            }
            if ($suffix !== '') {
                report(new RuntimeException("Stripe refused the session ({$suffix}: methods ".implode(',', $methods).'): '.$response->body()));
            }
        }

        if ($response->failed()) {
            report(new RuntimeException('Stripe session failed: '.$response->body()));
            throw new RuntimeException(__('Payment could not be started. Please try again.'));
        }

        $order->update(['payment_reference' => $response->json('id')]);

        return $response->json('url');
    }

    /** Fonts Stripe Checkout offers (branding_settings.font_family). */
    private const STRIPE_FONTS = ['be_vietnam_pro', 'bitter', 'chakra_petch', 'hahmlet', 'inconsolata', 'inter', 'lato', 'lora',
        'm_plus_1_code', 'montserrat', 'noto_sans', 'noto_sans_jp', 'noto_serif', 'nunito', 'open_sans', 'pridi', 'pt_sans', 'pt_serif',
        'raleway', 'roboto', 'roboto_slab', 'source_sans_pro', 'titillium_web', 'ubuntu_mono', 'zen_maru_gothic'];

    /**
     * The store's look on Stripe's payment page: its name, logo, colors, button shape and font
     * (https://docs.stripe.com/api/checkout/sessions/create — branding_settings).
     */
    private function branding(Order $order, string $storefrontUrl): array
    {
        try {
            $store = $order->store()->first();
            $theme = app(\App\Themes\ThemeService::class)->resolve($store);
        } catch (\Throwable $e) {
            report($e);

            return [];
        }

        $out = ['branding_settings[display_name]' => mb_substr((string) $store->name, 0, 100)];
        foreach (['background_color' => 'colors.background', 'button_color' => 'colors.primary'] as $key => $setting) {
            $color = (string) $theme->setting($setting);
            if (preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                $out["branding_settings[$key]"] = strtoupper($color);
            }
        }
        $border = ['square' => 'rectangular', 'rounded' => 'rounded', 'pill' => 'pill'][(string) $theme->setting('style.buttons')] ?? null;
        if ($border) {
            $out['branding_settings[border_style]'] = $border;
        }
        $font = str_replace([' ', '-'], '_', strtolower((string) $theme->setting('typography.body_font')));
        if (in_array($font, self::STRIPE_FONTS, true)) {
            $out['branding_settings[font_family]'] = $font;
        }
        if ($logo = $this->absoluteImage($theme->logoUrl(), $storefrontUrl)) {
            $out['branding_settings[logo][type]'] = 'url';
            $out['branding_settings[logo][url]'] = $logo;
        }

        return $out;
    }

    /** @return string[] up to 8 product photos, for an order charged as one line */
    private function itemImages(Order $order, string $storefrontUrl): array
    {
        return $order->items->map(fn ($i) => $this->absoluteImage($i->image, $storefrontUrl))->filter()->unique()->take(8)->values()->all();
    }

    /** Stripe fetches images itself: only public https URLs (site-relative paths are made absolute). */
    private function absoluteImage(?string $url, string $storefrontUrl): ?string
    {
        if (! $url) {
            return null;
        }
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            $url = rtrim($storefrontUrl, '/').$url;
        }

        return str_starts_with($url, 'https://') && strlen($url) <= 2000 ? $url : null;
    }

    public function refundsOnline(): bool
    {
        return true;
    }

    /** https://docs.stripe.com/api/refunds/create — idempotent per refund attempt. */
    public function refund(Order $order, int $amount, string $idempotencyKey): ?string
    {
        $params = [
            'payment_intent' => $this->paymentIntentId($order),
            'amount' => $amount,
            'metadata[order_id]' => $order->id,
        ];
        if ($order->stripe_account) {
            // Connect: pull the money back from the store's account and return our fee share
            $params['reverse_transfer'] = 'true';
            $params['refund_application_fee'] = 'true';
        }
        $response = $this->api()
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post('https://api.stripe.com/v1/refunds', $params);

        if ($response->failed()) {
            report(new RuntimeException('Stripe refund failed: '.$response->body()));
            throw new RuntimeException(__('Stripe 退款失败：').($response->json('error.message') ?? __('请稍后重试')));
        }

        return $response->json('id');
    }

    /**
     * Saved card of a paid order: [customer id, payment method id] (for subscription renewals).
     *
     * @return array{0: string, 1: string}|null
     */
    public function savedCard(Order $order): ?array
    {
        try {
            $pi = $this->api()->get('https://api.stripe.com/v1/payment_intents/'.$this->paymentIntentId($order))->json();
        } catch (\Throwable) {
            return null;
        }
        $customer = is_array($pi['customer'] ?? null) ? $pi['customer']['id'] : ($pi['customer'] ?? null);
        $pm = is_array($pi['payment_method'] ?? null) ? $pi['payment_method']['id'] : ($pi['payment_method'] ?? null);

        return $customer && $pm ? [$customer, $pm] : null;
    }

    /** Charge a saved card without the buyer present. Returns the PaymentIntent id; throws with the decline reason. */
    public function chargeSaved(Order $order, string $customer, string $paymentMethod): string
    {
        $params = [
            'amount' => $order->total,
            'currency' => strtolower($order->currency),
            'customer' => $customer,
            'payment_method' => $paymentMethod,
            'off_session' => 'true',
            'confirm' => 'true',
            'description' => "Order {$order->name()} (subscription renewal)",
            'metadata[order_id]' => $order->id,
            'metadata[store_id]' => $order->store_id,
        ];
        $connect = app(StripeConnect::class);
        $store = $order->store()->first();
        if ($connect->enabled() && $store?->stripe_account_id) {
            $fee = (int) round($order->total * app(\App\Billing\Billing::class)->limits($store)['fee_bp'] / 10000);
            $params['transfer_data[destination]'] = $store->stripe_account_id;
            $params['on_behalf_of'] = $store->stripe_account_id;
            if ($fee > 0) {
                $params['application_fee_amount'] = $fee;
            }
            $order->forceFill(['stripe_account' => $store->stripe_account_id, 'application_fee' => $fee])->save();
        }
        $res = $this->api()->withHeaders(['Idempotency-Key' => 'renewal-'.$order->token])->post('https://api.stripe.com/v1/payment_intents', $params);
        if ($res->failed() || $res->json('status') !== 'succeeded') {
            throw new RuntimeException((string) ($res->json('error.message') ?? $res->json('last_payment_error.message') ?? __('The card was declined.')));
        }

        return (string) $res->json('id');
    }

    /**
     * Ask Stripe whether the Checkout Session was paid, and mark the order paid if so (a missed or misconfigured
     * webhook must never let a paid order be cancelled as unpaid). Safe to call repeatedly. Returns true when paid.
     */
    public function confirm(Order $order): bool
    {
        if ($order->isPaid()) {
            return true;
        }
        $ref = (string) $order->payment_reference;
        if ($order->payment_gateway !== 'stripe' || ! str_starts_with($ref, 'cs_')) {
            return false;
        }
        $session = $this->api()->get("https://api.stripe.com/v1/checkout/sessions/{$ref}");
        if ($session->failed()) {
            throw new RuntimeException('Stripe session read failed: '.$session->body());
        }
        if ($session->json('payment_status') !== 'paid' || (string) $session->json('metadata.order_id') !== (string) $order->id) {
            return false;
        }
        $order->markPaid($session->json('payment_intent') ?: $ref);

        return true;
    }

    /** Orders store the PaymentIntent once paid; older ones may still hold the Checkout Session id. */
    private function paymentIntentId(Order $order): string
    {
        $ref = (string) $order->payment_reference;
        if (str_starts_with($ref, 'pi_')) {
            return $ref;
        }
        if (str_starts_with($ref, 'cs_')) {
            $intent = $this->api()->get("https://api.stripe.com/v1/checkout/sessions/{$ref}")->json('payment_intent');
            if (is_string($intent) && $intent !== '') {
                return $intent;
            }
        }

        throw new RuntimeException(__('找不到这笔订单的 Stripe 付款记录，无法自动退款'));
    }

    private function api(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::asForm()->withToken((string) config('services.stripe.secret'))->timeout(20);
    }

    /**
     * Verify a Stripe webhook signature (Stripe-Signature header) and return the decoded event.
     * See https://docs.stripe.com/webhooks#verify-manually
     */
    public static function verifyWebhook(string $payload, ?string $header, string $secret, int $tolerance = 300): ?array
    {
        if (! $header || ! $secret) {
            return null;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, null);
            if ($k === 't') {
                $timestamp = (int) $v;
            } elseif ($k === 'v1') {
                $signatures[] = $v;
            }
        }

        if (! $timestamp || abs(time() - $timestamp) > $tolerance) {
            return null;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        foreach ($signatures as $sig) {
            if (hash_equals($expected, (string) $sig)) {
                return json_decode($payload, true);
            }
        }

        return null;
    }
}
