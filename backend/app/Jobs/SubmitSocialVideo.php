<?php

namespace App\Jobs;

use App\Models\SocialVideo;
use App\Social\SocialVideos;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Uploads a social video's photo to Klipmill and starts the image-to-video task (see SocialVideos::submit). */
class SubmitSocialVideo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 240;

    public array $backoff = [60, 300];

    public function __construct(public int $videoId)
    {
        $this->onQueue(\App\Support\Queues::SLOW);
    }

    public function handle(SocialVideos $videos): void
    {
        $video = SocialVideo::withoutGlobalScopes()->find($this->videoId);
        if ($video) {
            $videos->submit($video);
        }
    }

    /** Klipmill stayed unreachable through every try */
    public function failed(?Throwable $e): void
    {
        SocialVideo::withoutGlobalScopes()->whereKey($this->videoId)->where('status', 'queued')
            ->update(['status' => 'failed', 'error' => mb_substr($e?->getMessage() ?: __('提交到 Klipmill 失败'), 0, 480), 'updated_at' => now()]);
    }
}
