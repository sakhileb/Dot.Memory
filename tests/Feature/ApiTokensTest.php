<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Jetstream\Jetstream;
use Tests\TestCase;

/**
 * EA-2 (S-01): people do not mint API tokens. Integrating platforms get scoped tokens from the provision workflows
 * (config/memory_api.php profiles); the API-token page and GET /api/user are gone.
 */
class ApiTokensTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_api_token_page_is_gone(): void
    {
        $this->assertFalse(Jetstream::hasApiFeatures());

        $user = User::factory()->withPersonalTeam()->create();

        $this->actingAs($user)->get('/user/api-tokens')->assertNotFound();
    }

    public function test_get_api_user_no_longer_exists(): void
    {
        $plain = User::factory()->create()->createToken('probe', ['*'])->plainTextToken;

        $this->getJson('/api/user', ['Authorization' => 'Bearer '.$plain])->assertNotFound();
    }

    public function test_every_profile_holds_only_known_abilities(): void
    {
        $known = array_keys(config('memory_api.abilities'));

        foreach (config('memory_api.profiles') as $profile => $abilities) {
            $this->assertNotEmpty($abilities, "{$profile} is empty");
            $this->assertSame([], array_diff($abilities, $known), "{$profile} names an unknown ability");
            $this->assertNotContains('*', $abilities, "{$profile} must not be a wildcard");
        }
    }
}
