<?php

namespace Aisenger\HubConnector\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Aisenger\HubConnector\Signature;

/**
 * Lets through only requests the Hub signed with this app's secret: the right key, at most
 * five minutes old, and each signature once (kept in the cache for twice the window).
 */
class VerifyHubSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) config('hub.key');
        $secret = (string) config('hub.secret');
        if ($key === '' || $secret === '') {
            return response()->json(['message' => 'The hub connector is not configured: set HUB_KEY and HUB_SECRET'], 503);
        }
        if (! hash_equals($key, (string) $request->header(Signature::KEY_HEADER))) {
            return response()->json(['message' => 'Unknown key'], 401);
        }

        $given = $request->header(Signature::SIGNATURE_HEADER);
        $problem = Signature::check(
            $secret,
            $request->getMethod(),
            $request->getRequestUri(),
            $request->getContent(),
            $request->header(Signature::TIMESTAMP_HEADER),
            $given,
            (int) config('hub.tolerance', 300),
        );
        if ($problem !== null) {
            return response()->json([
                'message' => $problem === 'stale' ? 'The request is too old: check the server clocks' : 'Bad signature',
            ], 401);
        }

        $ttl = 2 * (int) config('hub.tolerance', 300);
        if (! Cache::add('hub-connector:seen:'.hash('sha256', (string) $given), true, $ttl)) {
            return response()->json(['message' => 'This request was already received'], 401);
        }

        return $next($request);
    }
}
