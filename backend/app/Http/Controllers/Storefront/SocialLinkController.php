<?php

namespace App\Http\Controllers\Storefront;

use App\Analytics\Visits;
use App\Http\Controllers\Controller;
use App\Models\SocialPost;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A social video's tracked link (/v/{token}): counts the click and sends the visitor to the video's product with
 * UTM tags (utm_content=sp{post id}), so the visit and any order it leads to are credited to that post.
 * Unknown links go to the home page.
 */
class SocialLinkController extends Controller
{
    public function __invoke(Request $request, Visits $visits, string $token): RedirectResponse
    {
        $post = SocialPost::with('video.product:id,handle,status')->where('link_token', $token)->first();
        if (! $post) {
            return redirect('/');
        }
        if ($visits->trackable($request)) {
            DB::table('social_posts')->where('id', $post->id)->increment('clicks');
        }
        $product = $post->video?->product;
        $path = $product && $product->status === 'active' ? '/products/'.rawurlencode($product->handle) : '/';

        return redirect($path.'?'.http_build_query([
            'utm_source' => $post->platform, 'utm_medium' => 'social', 'utm_campaign' => 'lumee-video', 'utm_content' => $post->utmContent(),
        ]), 302)->header('Cache-Control', 'no-store');
    }
}
