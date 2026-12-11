<?php

namespace App\Console\Commands;

use App\Models\CommentWatch;
use App\Models\Store;
use App\Social\CommentRadar;
use Illuminate\Console\Command;

/** Keywords watched "every day" are searched again: only videos not seen before become new comment opportunities. */
class RunCommentRadar extends Command
{
    protected $signature = 'lumee:comment-radar';

    protected $description = 'Look for new videos for the keywords stores watch (comment opportunities)';

    public function handle(CommentRadar $radar): int
    {
        $new = 0;
        $due = CommentWatch::withoutGlobalScope('store')->where('daily', true)
            ->where(fn ($q) => $q->whereNull('last_run_at')->orWhere('last_run_at', '<', now()->subHours(20)))->orderBy('id')->get();
        foreach ($due->groupBy('store_id') as $storeId => $watches) {
            $store = Store::where('status', 'active')->find($storeId);
            if (! $store) {
                continue;
            }
            foreach ($watches as $w) {
                try {
                    $new += $radar->run($store, $w)['new'];
                } catch (\Throwable $e) {
                    // No key, no searches left…: said on the page, tried again tomorrow
                    $w->forceFill(['last_run_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 300)])->save();
                    if (! $e instanceof \RuntimeException) {
                        report($e);
                    }
                }
            }
        }
        $this->info("Searched {$due->count()} keyword(s), {$new} new video(s).");

        return self::SUCCESS;
    }
}
