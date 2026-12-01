<?php

namespace App\Services\Participation;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * EA-4 (S-05): a signed write is honoured once. Without this, a captured consent change or erase request could be sent
 * again, unchanged, for as long as its timestamp is inside the window. A caller that retries signs again with a new
 * timestamp, so its signature differs and it is not affected. Reads (GET, HEAD) are idempotent and stay repeatable.
 */
final class SignatureReplayGuard
{
    public static function firstUse(Request $request, int $tolerance): bool
    {
        if (in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return true;
        }

        $key = 'signed-request:'.hash('sha256', $request->getMethod().'|'.$request->path().'|'.$request->header('X-InfoDot-Signature'));

        // Remember it for twice the window (past and future skew both count), plus a margin.
        return Cache::add($key, 1, now()->addSeconds(max(60, 2 * $tolerance + 60)));
    }

    public static function refusal(): Response
    {
        return response()->json(['code' => 'replayed_request', 'message' => 'This signed request was already received.'], 409);
    }
}
