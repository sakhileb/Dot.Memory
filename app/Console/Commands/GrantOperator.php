<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/** Grant or revoke access to the knowledge pages (gate view-memory, EA-3). Service accounts can never be operators. */
class GrantOperator extends Command
{
    protected $signature = 'memory:operator {email : The account to change} {--revoke : Take access away instead}';

    protected $description = 'Grant (or with --revoke take away) access to the Dot.Memory knowledge pages';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();

        if ($user === null) {
            $this->error('No account has that email address.');

            return self::FAILURE;
        }

        if (str_ends_with($email, '@service.dot') && ! $this->option('revoke')) {
            $this->error('Service accounts cannot be operators.');

            return self::FAILURE;
        }

        $user->forceFill(['is_operator' => ! $this->option('revoke')])->save();
        $this->info($this->option('revoke') ? 'Access revoked.' : 'Access granted.');

        return self::SUCCESS;
    }
}
