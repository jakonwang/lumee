<?php

namespace App\Operator\Toolkit;

use App\Console\Commands\ExpireUnpaidOrders;
use App\Models\OperatorAction;
use App\Models\OperatorTask;
use App\Models\Order;
use App\Models\OrderNotification;
use App\Models\Store;
use App\Notifications\OrderNotifier;
use App\Operator\Tools;
use App\Risk\RiskAnalyzer;
use App\Support\Money;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Order exceptions (订单异常): unpaid orders, risky orders and paid orders not shipped in time. The AI may pause
 * fulfilment of a suspicious order, ask the merchant to release one, send the one payment reminder an unpaid order
 * gets, or flag an order for the merchant. It never refunds, cancels or edits an order.
 */
class Orders extends ToolkitGroup
{
    public const UNPAID_AFTER_HOURS = 2;

    public static function meta(): array
    {
        return [
            'list_order_exceptions' => ['area' => 'orders', 'risk' => 'read', 'label' => '查看订单异常'],
            'hold_order' => ['area' => 'orders', 'limit' => 'order_actions_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '暂停订单发货'],
            'release_order_hold' => ['area' => 'orders', 'limit' => 'order_actions_per_day', 'period' => 'day', 'risk' => 'high', 'default' => 'approve', 'undo' => false, 'locked' => true, 'label' => '解除发货暂停'],
            'send_payment_reminder' => ['area' => 'orders', 'limit' => 'order_actions_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => false, 'label' => '发送付款提醒'],
            'flag_for_merchant' => ['area' => 'orders', 'limit' => 'tasks_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '订单交给商家处理'],
        ];
    }

    public function definitions(Tools $ctx, array $settings): array
    {
        $sla = (int) ($settings['limits']['ship_sla_days'] ?? 3);
        $order = ['order_id' => ['type' => 'integer'], 'reason' => self::reason()];

        return [
            self::def($ctx, 'list_order_exceptions', 'Orders that need attention, in three groups: unpaid (payment pending for over '.self::UNPAID_AFTER_HOURS." hours, not cancelled yet), risky (medium / high fraud risk or fulfilment paused, with the reasons) and delayed (paid but not shipped after {$sla} days).", []),
            self::def($ctx, 'hold_order', 'Pause fulfilment of a suspicious unshipped order (risk_hold) until the merchant has checked it. Does not cancel or refund.', $order, ['order_id']),
            self::def($ctx, 'release_order_hold', 'Ask the merchant to release a paused order so it can ship (always needs the merchant\'s approval).', $order, ['order_id']),
            self::def($ctx, 'send_payment_reminder', 'Email the buyer of an unpaid online order a reminder with the link to complete payment. Once per order.', $order, ['order_id']),
            self::def($ctx, 'flag_for_merchant', 'Hand an order to the merchant with a note (a to-do), e.g. a delayed order to chase, an address to check or a customer to call. You never refund, cancel or edit orders yourself.', [
                'order_id' => ['type' => 'integer'], 'note' => ['type' => 'string', 'description' => 'In Chinese: what to check or do'],
                'priority' => ['type' => 'string', 'enum' => ['low', 'normal', 'high']], 'reason' => self::reason(),
            ], ['order_id', 'note']),
        ];
    }

    public function act(string $name, array $in, int $remaining): array
    {
        $order = $name === 'list_order_exceptions' ? null : $this->order($in);

        return match ($name) {
            'list_order_exceptions' => [$this->exceptions()],
            'hold_order' => $this->hold($order, true),
            'release_order_hold' => $this->hold($order, false),
            'send_payment_reminder' => $this->remind($order),
            'flag_for_merchant' => $this->flag($order, $in),
        };
    }

    public function propose(string $name, array $in): array
    {
        $order = $this->order($in);
        if ($name === 'release_order_hold' && ! $order->risk_hold) {
            throw new RuntimeException('这个订单没有暂停发货');
        }

        return [...$in, 'order' => $order->name(), 'risk_level' => $order->risk_level];
    }

    public function undo(OperatorAction $a): void
    {
        $u = (array) $a->undo;
        if (isset($u['task_id'])) {
            OperatorTask::whereKey((int) $u['task_id'])->update(['status' => 'dismissed']);

            return;
        }
        $order = Order::find((int) ($u['order_id'] ?? 0)) ?? throw new RuntimeException('订单已经不存在了');
        $order->forceFill(['risk_hold' => (bool) $u['risk_hold']])->save();
        $order->log('risk', __('商家撤销了 AI 店长的发货暂停'));
    }

    private function order(array $in): Order
    {
        return Order::find((int) ($in['order_id'] ?? 0)) ?? throw new RuntimeException('找不到这个订单');
    }

    /** @return array{unpaid: array, risky: array, delayed: array} */
    public static function buckets(Store $store, int $slaDays, int $limit = 20): array
    {
        $currency = $store->baseCurrency();
        $row = fn (Order $o) => ['order_id' => $o->id, 'order' => $o->name(), 'total' => Money::format((int) $o->total).' '.$o->currency, 'channel' => $o->channel,
            'placed' => $o->created_at?->toIso8601String(), 'country' => data_get($o->shipping_address, 'country')];
        $unpaid = Order::where('financial_status', 'pending')->whereNull('cancelled_at')->where('total', '>', 0)
            ->where('created_at', '<', now()->subHours(self::UNPAID_AFTER_HOURS))->where('created_at', '>', now()->subDays(ExpireUnpaidOrders::VOUCHER_DAYS))
            ->latest('id')->limit($limit)->get();
        $reminded = OrderNotification::whereIn('order_id', $unpaid->pluck('id'))->where('type', 'payment_reminder')->pluck('order_id')->flip();
        $risky = Order::where(fn ($q) => $q->whereIn('risk_level', ['high', 'medium'])->orWhere('risk_hold', true))->whereNull('cancelled_at')
            ->where('fulfillment_status', '!=', 'fulfilled')->latest('id')->limit($limit)->get();
        $delayed = Order::whereIn('financial_status', ['paid', 'partially_refunded'])->where('fulfillment_status', 'unfulfilled')->whereNull('cancelled_at')
            ->where('created_at', '<', now()->subDays($slaDays))->where(fn ($q) => $q->whereNull('channel')->orWhere('channel', '!=', 'pos'))
            ->oldest('id')->limit($limit)->get();

        return [
            'unpaid' => $unpaid->map(fn ($o) => [...$row($o), 'gateway' => $o->payment_gateway, 'reminded' => isset($reminded[$o->id]),
                'online' => in_array($o->payment_gateway, ExpireUnpaidOrders::ONLINE, true)])->all(),
            'risky' => $risky->map(fn ($o) => [...$row($o), 'risk_level' => $o->risk_level, 'risk_score' => $o->risk_score, 'on_hold' => (bool) $o->risk_hold,
                'reasons' => array_map(fn ($r) => RiskAnalyzer::describe((array) $r, $currency), array_slice((array) $o->risk_reasons, 0, 5))])->all(),
            'delayed' => $delayed->map(fn ($o) => [...$row($o), 'days_waiting' => (int) $o->created_at->diffInDays(now())])->all(),
        ];
    }

    private function exceptions(): array
    {
        $sla = $this->setting('ship_sla_days', 3);

        return [...self::buckets($this->store(), $sla), 'ship_sla_days' => $sla];
    }

    private function hold(Order $order, bool $hold): array
    {
        if ($hold && ($order->fulfillment_status === 'fulfilled' || $order->cancelled_at)) {
            throw new RuntimeException('订单已经发货或已取消，不能暂停');
        }
        if ((bool) $order->risk_hold === $hold) {
            throw new RuntimeException($hold ? '这个订单已经暂停发货了' : '这个订单没有暂停发货');
        }
        $order->forceFill(['risk_hold' => $hold])->save();
        $order->log('risk', $hold ? __('AI 店长暂停了发货，等商家核实') : __('商家批准，解除发货暂停'));

        return [['order_id' => $order->id, 'order' => $order->name(), 'on_hold' => $hold], ['order', $order->id], $hold ? ['order_id' => $order->id, 'risk_hold' => false] : null];
    }

    private function remind(Order $order): array
    {
        if ($order->financial_status !== 'pending' || $order->cancelled_at) {
            throw new RuntimeException('只有未付款、未取消的订单可以提醒付款');
        }
        if (! in_array($order->payment_gateway, ExpireUnpaidOrders::ONLINE, true)) {
            throw new RuntimeException('线下付款方式（转账、货到付款、账期）的订单请交给商家跟进（flag_for_merchant）');
        }
        if (OrderNotification::where('order_id', $order->id)->where('type', 'payment_reminder')->exists()) {
            throw new RuntimeException('这个订单已经提醒过一次了，不再重复');
        }
        $log = app(OrderNotifier::class)->send($order, 'payment_reminder', true) ?? throw new RuntimeException('这个订单没有可用的邮箱');

        return [['order_id' => $order->id, 'order' => $order->name(), 'to' => $log->recipient], ['order', $order->id]];
    }

    private function flag(Order $order, array $in): array
    {
        $t = Tasks::add($this->ctx, ['area' => 'orders', 'title' => '订单 '.$order->name().'：'.Str::limit(trim((string) ($in['note'] ?? '')), 160, ''),
            'body' => $in['note'] ?? null, 'priority' => $in['priority'] ?? 'normal', 'subject_type' => 'order', 'subject_id' => $order->id]);

        return [['task_id' => $t->id, 'order' => $order->name(), 'title' => $t->title], ['order', $order->id], ['task_id' => $t->id]];
    }
}
