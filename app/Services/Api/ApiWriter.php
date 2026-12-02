<?php

namespace App\Services\Api;

use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Who is writing through the ecosystem API. The name of the caller's Sanctum token is the writer: the provision
 * workflows name a token after its service (dot-guardian, dot-central, dot-mines) and keep that name across
 * rotations, so a writer survives a new token. Anything else falls back to the user id.
 */
final class ApiWriter
{
    public static function of(Request $request): string
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        // A token's name can be null (a token made without one): that falls back to the user id below.
        $name = $token instanceof PersonalAccessToken ? (string) $token->name : '';

        if ($name !== '') {
            return substr($name, 0, 100);
        }

        return 'user:'.($user?->getAuthIdentifier() ?? 'unknown');
    }
}
