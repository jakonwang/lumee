<?php

namespace App\Console\Commands;

use App\Jobs\SubmitSocialPost;
use App\Models\SocialPost;
use App\Models\Store;
use App\Social\SocialPosts;
use Illuminate\Console\Command;
use Throwable;

/**
 * Social posts: hand queued posts to the computer again when it is their turn (it was off, or the job was lost),
 * and ask how submitted posts went.
 */
class PollSocialPosts extends Command
{
    protected $signature = 'lumee:social-posts';

    protected $description = 'Send queued social posts (Klipmill or the platform APIs), check the submitted ones, read back numbers';

    public function handle(SocialPosts $posts): int
    {
        SocialPost::withoutGlobalScope('store')->where('status', 'queued')->where('next_try_at', '<=', now())->orderBy('next_try_at')->limit(30)->get()
            ->each(function (SocialPost $post) {
                $post->update(['next_try_at' => now()->addMinutes(10)]);
                SubmitSocialPost::dispatch($post->id);
            });

        $due = SocialPost::withoutGlobalScope('store')->where('status', 'submitted')->where('submitted_at', '<=', now()->subMinute())
            ->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<=', now()->subMinutes(SocialPosts::CHECK_MINUTES)))
            ->orderBy('checked_at')->limit(200)->get();
        foreach ($due->groupBy('store_id') as $storeId => $group) {
            $store = Store::find($storeId);
            try {
                if ($store) {
                    foreach ($group->chunk(50) as $chunk) {
                        $posts->check($store, $chunk);
                    }
                }
            } catch (Throwable $e) {
                // Klipmill unreachable: try at the next check
                $group->each(fn (SocialPost $p) => $p->forceFill(['checked_at' => now()])->save());
                report($e);
            }
        }
        // Views / likes / comments of posts lumee made itself
        $stale = SocialPost::withoutGlobalScope('store')->where('status', 'published')->whereNotNull('social_account_id')->whereNotNull('external_id')
            ->where('published_at', '>=', now()->subDays(SocialPosts::STATS_DAYS))
            ->where(fn ($q) => $q->whereNull('stats_at')->orWhere('stats_at', '<=', now()->subHours(SocialPosts::STATS_HOURS)))
            ->orderBy('stats_at')->limit(50)->get();
        $posts->refreshStats($stale);
        $this->info($due->count().' posts checked, '.$stale->count().' stats read');

        return self::SUCCESS;
    }
}
