<?php

namespace EasyAI\LaravelVoice\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * The PBX's credential for /voice/telephony/*: a shared Bearer token,
 * compared in constant time, plus an optional IP allow-list. Fails
 * closed - with no token configured, nothing gets in.
 */
class VerifyTelephonyRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) config('voice.telephony.token', '');

        if ($token === '') {
            return response()->json(['error' => 'Telephony is not configured (VOICE_TELEPHONY_TOKEN is empty).'], 503);
        }

        if (! hash_equals($token, (string) $request->bearerToken())) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $allowed = array_values(array_filter(array_map('trim', explode(',', (string) config('voice.telephony.allowed_ips', '')))));

        if ($allowed !== [] && ! IpUtils::checkIp((string) $request->ip(), $allowed)) {
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        return $next($request);
    }
}
