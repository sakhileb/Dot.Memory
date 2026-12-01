<?php

namespace Tests\Feature;

use App\Models\User;
use App\Sso\MemoryProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * EA-3: S-03 (InfoDot sign-in, a hardened hand-off) and S-07 (the knowledge pages need the operator flag).
 */
class CentralAuthTest extends TestCase
{
    use RefreshDatabase;

    private function origin(): array
    {
        $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        $parent = str_contains($host, '.') ? substr($host, strpos($host, '.') + 1) : $host;

        return ['Origin' => 'https://'.$parent];
    }

    private function tokenFor(User $user, array $abilities): array
    {
        $plain = Str::random(40);
        $id = DB::table('personal_access_tokens')->insertGetId([
            'tokenable_type' => User::class,
            'tokenable_id' => $user->getKey(),
            'name' => 'dot-central',
            'token' => hash('sha256', $plain),
            'abilities' => json_encode($abilities),
            'expires_at' => now()->addMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$id, $id.'|'.$plain];
    }

    public function test_a_service_token_posted_to_the_hand_off_neither_signs_in_nor_is_spent(): void
    {
        $service = User::factory()->create(['email' => 'dot-central@service.dot']);
        [$id, $bearer] = $this->tokenFor($service, ['*']);

        $this->post('/auth/ecosystem', ['token' => $bearer], $this->origin())->assertRedirect('/login');

        $this->assertGuest();
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $id]);
    }

    public function test_a_launch_token_for_a_service_account_is_refused(): void
    {
        $service = User::factory()->create(['email' => 'dot-mines@service.dot']);
        [, $bearer] = $this->tokenFor($service, ['ecosystem:read']);

        $this->post('/auth/ecosystem', ['token' => $bearer], $this->origin())->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_a_launch_token_with_extra_abilities_is_refused(): void
    {
        [, $bearer] = $this->tokenFor(User::factory()->create(), ['ecosystem:read', 'ops:write']);

        $this->post('/auth/ecosystem', ['token' => $bearer], $this->origin())->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_the_hand_off_regenerates_the_session(): void
    {
        $person = User::factory()->create();
        [, $bearer] = $this->tokenFor($person, ['ecosystem:read']);

        $this->startSession();
        $before = session()->getId();

        $this->post('/auth/ecosystem', ['token' => $bearer], $this->origin())->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($person);
        $this->assertNotSame($before, session()->getId());
    }

    public function test_a_signed_in_non_operator_cannot_see_the_knowledge_pages(): void
    {
        $person = User::factory()->nonOperator()->create();

        foreach (['/dashboard', '/knowledge', '/timeline', '/patterns', '/reliability', '/indexes', '/durability'] as $page) {
            $this->actingAs($person)->get($page)->assertForbidden();
        }
    }

    public function test_operator_access_is_granted_and_revoked_by_command_but_never_to_a_service(): void
    {
        $person = User::factory()->nonOperator()->create(['email' => 'ops@example.test']);
        User::factory()->nonOperator()->create(['email' => 'dot-central@service.dot']);

        $this->artisan('memory:operator', ['email' => 'OPS@example.test'])->assertSuccessful();
        $this->assertTrue($person->fresh()->is_operator);

        $this->artisan('memory:operator', ['email' => 'ops@example.test', '--revoke' => true])->assertSuccessful();
        $this->assertFalse($person->fresh()->is_operator);

        $this->artisan('memory:operator', ['email' => 'dot-central@service.dot'])->assertFailed();
    }

    public function test_the_provisioner_never_creates_accounts_or_matches_service_accounts(): void
    {
        User::factory()->create(['email' => 'dot-central@service.dot']);
        $provisioner = new MemoryProvisioner;

        $this->assertNull($provisioner->create(['sub' => (string) Str::uuid(), 'email' => 'new@example.test', 'name' => 'New']));
        $this->assertNull($provisioner->findByEmail('DOT-CENTRAL@service.dot'));
        $this->assertSame(1, User::query()->count());
        $this->assertFalse(config('dotsso.auto_provision'));
        $this->assertSame(MemoryProvisioner::class, config('dotsso.provisioner'));
    }

    public function test_with_sso_enabled_the_login_page_goes_to_infodot_and_the_api_is_untouched(): void
    {
        config(['dotsso.enabled' => true, 'dotsso.client_id' => 'memory', 'dotsso.client_secret' => 'x']);

        $this->get('/login')->assertRedirect('/sso/login');
        $this->get('/forgot-password')->assertRedirect('/sso/login');
        $this->getJson('/api/ops/incidents')->assertUnauthorized();
        $this->get('/up/scheduler')->assertStatus(503);
    }
}
