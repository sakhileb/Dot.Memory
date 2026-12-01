<?php

namespace App\Providers;

use App\Models\User;
use App\Support\EssentialCron;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // EA-3 (S-07): the knowledge pages show every platform's incidents, so they need the operator flag, not just
        // a signed-in account. Granted with `php artisan memory:operator`.
        Gate::define('view-memory', fn (User $user): bool => (bool) $user->is_operator);

        EssentialCron::listen();

        // /up answered 200 whenever PHP booted, even with the database down. The framework dispatches DiagnosingHealth
        // before it renders the page: a failing query turns the answer into a 500 (the exception text is never shown).
        Event::listen(DiagnosingHealth::class, fn () => DB::select('select 1'));

        // Knowledge-recommendation API: throttled per client address BEFORE the signature check, so an
        // unsigned flood is limited too.
        // EA-2: per token (or per address before authentication), so one runaway caller cannot flood the store.
        RateLimiter::for('memory-api', fn (Request $request) => Limit::perMinute(max(1, (int) config('memory_api.rate_limit_per_minute', 300)))
            ->by('memory-api|'.($request->user()?->currentAccessToken()?->getKey() ?? $request->ip())));
        RateLimiter::for('participation', fn (Request $request) => Limit::perMinute(max(1, (int) config('participation.rate_limit_per_minute', 240)))->by('participation|'.$request->ip()));
        RateLimiter::for('knowledge', fn (Request $request) => Limit::perMinute(max(1, (int) config('knowledge.rate_limit_per_minute', 120)))->by('knowledge|'.$request->ip()));
    }
}
