<?php

namespace App\Ops;

use App\Models\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/**
 * Tells the store owner by email when the automation needs a person: payments down, background work stopped, AI key
 * rejected or budget used up. The same alert goes out at most once a day, so a lasting problem never floods the inbox.
 */
class OpsAlerts
{
    public const EVERY_HOURS = 24;

    /** Run $fn in the owner's admin language (Chinese unless they switched the admin), for text built on the command line or the queue */
    public static function inOwnerLocale(Store $store, callable $fn): mixed
    {
        $before = app()->getLocale();
        app()->setLocale($store->owner?->locale ?: 'zh_CN');
        try {
            return $fn();
        } finally {
            app()->setLocale($before);
        }
    }

    /** @return bool whether an email went out (false when sent recently or the owner has no address) */
    public static function send(Store $store, string $key, string $subject, array $lines): bool
    {
        $to = $store->owner?->email;
        if (! $to || ! Cache::add("lumee:alert:{$store->id}:{$key}", 1, now()->addHours(self::EVERY_HOURS))) {
            return false;
        }
        $body = implode("\n", [...$lines, '', self::inOwnerLocale($store, fn () => __('打开后台首页，查看「上线自检」。')), '— Lumée']);

        return (bool) rescue(function () use ($to, $store, $subject, $body) {
            Mail::raw($body, fn ($m) => $m->to($to)->subject("[{$store->name}] {$subject}"));

            return true;
        }, false);
    }

    /** Email the self-check's critical issues, each kind at most once a day */
    public static function fromDoctor(Store $store, array $report): int
    {
        $sent = 0;
        foreach (collect($report['issues'])->where('level', 'critical') as $issue) {
            $sent += (int) self::send($store, 'doctor:'.$issue['code'], __('需要你处理：:m', ['m' => mb_substr($issue['message'], 0, 40)]), [$issue['message']]);
        }

        return $sent;
    }
}
