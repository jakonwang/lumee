<?php

namespace App\Console\Commands;

use App\Jobs\SubmitSocialVideo;
use App\Models\SocialVideo;
use App\Social\SocialVideos;
use Illuminate\Console\Command;
use Throwable;

/**
 * Social videos: check the Klipmill tasks that are generating and copy finished videos here; queue again the ones
 * whose submit job was lost (still "queued" long after they were made).
 */
class PollSocialVideos extends Command
{
    protected $signature = 'lumee:social-videos';

    protected $description = 'Check Klipmill image-to-video tasks and keep the finished social videos';

    public function handle(SocialVideos $videos): int
    {
        $n = 0;
        $generating = SocialVideo::withoutGlobalScope('store')->where('status', 'generating')
            ->where('submitted_at', '<=', now()->subSeconds(20))->orderBy('submitted_at')->limit(50)->get();
        foreach ($generating as $video) {
            try {
                $videos->poll($video);
                $n += $video->status === 'ready' ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
            }
        }
        SocialVideo::withoutGlobalScope('store')->where('status', 'queued')->where('updated_at', '<=', now()->subMinutes(30))
            ->limit(20)->get()->each(function (SocialVideo $video) {
                $video->touch();
                SubmitSocialVideo::dispatch($video->id);
            });
        $this->info("{$n} videos ready");

        return self::SUCCESS;
    }
}
