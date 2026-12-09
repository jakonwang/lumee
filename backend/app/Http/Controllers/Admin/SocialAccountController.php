<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Social\Direct\SocialConnect;
use App\Tenancy\CurrentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Social › Accounts (社媒账号): Instagram / Facebook Pages / YouTube connected with the platforms' own sign-in. */
class SocialAccountController extends Controller
{
    public function index(): JsonResponse
    {
        $counts = SocialPost::whereNotNull('social_account_id')->where('status', 'published')
            ->selectRaw('social_account_id, COUNT(*) as n')->groupBy('social_account_id')->pluck('n', 'social_account_id');

        return response()->json([
            'data' => SocialAccount::orderBy('platform')->orderBy('name')->get()->map(fn (SocialAccount $a) => [
                'id' => $a->id, 'uid' => $a->uid(), 'provider' => $a->provider, 'platform' => $a->platform, 'name' => $a->name, 'username' => $a->username,
                'picture_url' => $a->picture_url, 'status' => $a->status, 'error' => $a->error, 'posts' => (int) ($counts[$a->id] ?? 0),
                'connected_at' => $a->created_at?->toIso8601String(),
            ]),
            'providers' => collect(SocialConnect::PROVIDERS)->mapWithKeys(fn ($p) => [$p => SocialConnect::configured($p)]),
        ]);
    }

    /** The platform's sign-in page to send the browser to */
    public function connect(Request $request, CurrentStore $current, SocialConnect $connect): JsonResponse
    {
        $data = $request->validate(['provider' => ['required', Rule::in(SocialConnect::PROVIDERS)]]);
        try {
            return response()->json(['url' => $connect->start($current->getOrFail(), $request->user(), $data['provider'])]);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['provider' => $e->getMessage()]);
        }
    }

    /** Back from the sign-in: save the accounts it found */
    public function complete(Request $request, CurrentStore $current, SocialConnect $connect): JsonResponse
    {
        $data = $request->validate(['ticket' => ['required', 'string', 'size:48']]);
        try {
            $saved = $connect->complete($current->getOrFail(), $request->user(), $data['ticket']);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['ticket' => $e->getMessage()]);
        }

        return response()->json(['connected' => count($saved), 'names' => array_map(fn (SocialAccount $a) => $a->name, $saved)]);
    }

    /** Disconnect: posts already made stay; ones still waiting fail */
    public function destroy(SocialAccount $account): JsonResponse
    {
        SocialPost::where('social_account_id', $account->id)->where('status', 'queued')
            ->update(['status' => 'failed', 'error' => __('这个社媒账号已断开连接'), 'next_try_at' => null]);
        $account->delete();

        return response()->json(['ok' => true]);
    }

    /** Platform host: the sign-in comes back here, then on to the admin */
    public function callback(Request $request, SocialConnect $connect, string $provider): RedirectResponse
    {
        abort_unless(in_array($provider, SocialConnect::PROVIDERS, true), 404);

        return redirect()->away($connect->callback($provider, $request->query()));
    }
}
