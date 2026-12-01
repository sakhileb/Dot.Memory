<?php

namespace App\Sso;

use App\Mail\SsoClaimCodeMail;
use App\Models\User;
use Dot\SsoClient\Contracts\UserProvisioner;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Mail;

/**
 * What the shared sign-in package (dot-sso-client) needs to know about Dot.Memory's users table. Matching rules and the
 * claim flow live in the package; this class only reads and writes users, never a password, two-factor setting or token.
 *
 * Dot.Memory is an operator tool, not a product people sign up for, so it never creates an account (EA-3): only a
 * person who already has a Memory account can link their InfoDot identity, and seeing the knowledge pages also needs
 * the operator flag (App\Providers\AppServiceProvider, gate view-memory). Service accounts (@service.dot) never sign in.
 */
class MemoryProvisioner implements UserProvisioner
{
    public function findByUuid(string $uuid): ?Authenticatable
    {
        return User::query()->where('infodot_user_uuid', $uuid)->first();
    }

    public function findByEmail(string $email): ?Authenticatable
    {
        $email = mb_strtolower(trim($email));

        if (str_ends_with($email, '@service.dot')) {
            return null;
        }

        return User::query()->whereRaw('lower(email) = ?', [$email])->first();
    }

    public function uuidOf(Authenticatable $user): ?string
    {
        return $user instanceof User ? $user->infodot_user_uuid : null;
    }

    public function hasVerifiedEmail(Authenticatable $user): bool
    {
        return $user instanceof User && $user->email_verified_at !== null;
    }

    public function link(Authenticatable $user, string $uuid): void
    {
        $user->forceFill(['infodot_user_uuid' => $uuid])->save();
    }

    public function confirmEmail(Authenticatable $user): void
    {
        if ($user instanceof User && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
    }

    public function create(array $claims): ?Authenticatable
    {
        return null; // never: accounts on Dot.Memory are granted, not created at sign-in
    }

    public function afterSignIn(Authenticatable $user, array $claims): void {}

    public function sendClaimCode(Authenticatable $user, string $code, int $minutes): void
    {
        if ($user instanceof User) {
            Mail::to($user->email)->send(new SsoClaimCodeMail($user->name, $code, $minutes));
        }
    }
}
