<?php

namespace App\Http\Controllers;

use App\Support\Heartbeat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Background-work health for monitors: loopback callers, or ?token=LUMEE_TLS_ASK_TOKEN. */
class HealthController
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = (string) config('lumee.tls_ask_token');
        $trusted = ($token !== '' && hash_equals($token, (string) $request->query('token')))
            || in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true);
        abort_unless($trusted, 404);
        $report = Heartbeat::report();

        return response()->json($report, $report['ok'] ? 200 : 503);
    }
}
