<?php

namespace App\Jobs;

use App\Models\SocialPost;
use App\Social\SocialPosts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Hands one queued social post to the store owner's computer through Klipmill (see SocialPosts::submit). */
class SubmitSocialPost implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** SocialPosts waits and tries again itself while the computer is off */
    public int $tries = 1;

    public int $timeout = 420;

    public function __construct(public int $postId)
    {
        $this->onQueue(\App\Support\Queues::SLOW);
    }

    public function handle(SocialPosts $posts): void
    {
        $post = SocialPost::withoutGlobalScopes()->find($this->postId);
        if ($post) {
            $posts->submit($post);
        }
    }
}
