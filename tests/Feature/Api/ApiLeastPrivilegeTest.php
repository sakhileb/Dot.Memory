<?php

namespace Tests\Feature\Api;

use App\Models\LoopRecord;
use App\Models\OpsIncident;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * EA-2: S-01 (abilities per route), S-02 (a record belongs to its writer; every change keeps history), S-04 (throttle).
 * Real tokens, so the writer is the token's name exactly as in production.
 */
class ApiLeastPrivilegeTest extends TestCase
{
    use RefreshDatabase;

    private function bearer(string $name, array $abilities): array
    {
        $plain = User::factory()->create()->createToken($name, $abilities)->plainTextToken;

        return ['Authorization' => 'Bearer '.$plain];
    }

    /** The test client keeps the first authenticated token across requests; each call here is a new caller. */
    private function as(array $headers): array
    {
        $this->app['auth']->forgetGuards();

        return $headers;
    }

    private function event(array $overrides = []): array
    {
        return array_merge([
            'loop_id' => 'loop-1',
            'event_id' => 'evt-1',
            'platform' => 'central',
            'subject_type' => 'platform',
            'subject_id' => 'mines',
            'occurred_at' => '2026-12-01T10:00:00Z',
            'signature' => 'queue:stuck',
        ], $overrides);
    }

    private function incident(array $overrides = []): array
    {
        return array_merge([
            'incident_uid' => 'inc-1',
            'platform' => 'mines',
            'environment' => 'production',
            'detection_source' => 'guardian',
            'signature' => 'http:5xx',
            'component' => 'web',
            'severity' => 'sev3',
            'status' => 'open',
            'detected_at' => '2026-12-01T10:00:00Z',
        ], $overrides);
    }

    public function test_each_route_requires_its_own_ability(): void
    {
        $reader = $this->bearer('dot-reader', ['intelligence:read', 'ops:read']);

        $this->postJson('/api/intelligence/events', $this->event(), $this->as($reader))->assertForbidden();
        $this->postJson('/api/ops/incidents', $this->incident(), $this->as($reader))->assertForbidden();
        $this->getJson('/api/guardian/health', $this->as($reader))->assertForbidden();
        $this->getJson('/api/intelligence/context?subject_type=platform&subject_id=mines', $this->as($reader))->assertOk();
        $this->getJson('/api/ops/incidents', $this->as($reader))->assertOk();

        $reporter = $this->bearer('dot-mines', ['intelligence:write', 'ops:write']);

        $this->postJson('/api/intelligence/events', $this->event(), $this->as($reporter))->assertCreated();
        $this->getJson('/api/intelligence/context?subject_type=platform&subject_id=mines', $this->as($reporter))->assertForbidden();
        $this->getJson('/api/ops/recall?platform=mines&signature=x', $this->as($reporter))->assertForbidden();
    }

    public function test_a_token_with_no_abilities_is_refused_everywhere(): void
    {
        $none = $this->bearer('dot-empty', []);

        $this->postJson('/api/intelligence/events', $this->event(), $this->as($none))->assertForbidden();
        $this->getJson('/api/ops/incidents', $this->as($none))->assertForbidden();
    }

    public function test_wildcard_tokens_issued_before_ea2_keep_working(): void
    {
        $legacy = $this->bearer('dot-guardian', ['*']);

        $this->postJson('/api/ops/incidents', $this->incident(), $this->as($legacy))->assertCreated();
        $this->getJson('/api/guardian/health', $this->as($legacy))->assertOk();
    }

    public function test_another_writer_cannot_rewrite_a_loop_record(): void
    {
        $central = $this->bearer('dot-central', ['intelligence:write']);
        $mines = $this->bearer('dot-mines', ['intelligence:write']);

        $this->postJson('/api/intelligence/outcomes', $this->event(['verdict' => 'improved']), $this->as($central))->assertCreated();

        $this->postJson('/api/intelligence/outcomes', $this->event(['verdict' => 'worsened']), $this->as($mines))
            ->assertStatus(409)->assertJsonPath('code', 'owned_by_another_writer');

        $record = LoopRecord::query()->where('event_id', 'evt-1')->sole();
        $this->assertSame('improved', $record->verdict);
        $this->assertSame('dot-central', $record->writer);
        $this->assertSame(0, DB::table('record_revisions')->count());
    }

    public function test_the_writer_can_replay_and_the_previous_values_are_kept(): void
    {
        $central = $this->bearer('dot-central', ['intelligence:write']);

        $this->postJson('/api/intelligence/outcomes', $this->event(['verdict' => 'improved']), $this->as($central))->assertCreated();
        $this->postJson('/api/intelligence/outcomes', $this->event(['verdict' => 'unchanged']), $this->as($central))->assertOk();

        $revision = DB::table('record_revisions')->sole();
        $this->assertSame('loop_records', $revision->record_type);
        $this->assertSame('evt-1', $revision->record_key);
        $this->assertSame('dot-central', $revision->writer);
        $this->assertSame('improved', decrypt($revision->previous)['verdict']);
        $this->assertStringNotContainsString('improved', $revision->previous, 'history is encrypted at rest');
    }

    public function test_another_writer_cannot_patch_or_upsert_an_incident(): void
    {
        $guardian = $this->bearer('dot-guardian', ['ops:write']);
        $central = $this->bearer('dot-central', ['ops:write']);

        $this->postJson('/api/ops/incidents', $this->incident(), $this->as($guardian))->assertCreated();

        $this->patchJson('/api/ops/incidents/inc-1', ['status' => 'resolved'], $this->as($central))->assertStatus(409);
        $this->postJson('/api/ops/incidents', $this->incident(['status' => 'resolved']), $this->as($central))->assertStatus(409);
        $this->assertSame('open', OpsIncident::query()->sole()->status);

        $this->patchJson('/api/ops/incidents/inc-1', ['status' => 'resolved'], $this->as($guardian))->assertOk();
        $this->assertSame('resolved', OpsIncident::query()->sole()->status);
        $this->assertSame(1, DB::table('record_revisions')->where('record_type', 'ops_incidents')->count());
    }

    public function test_a_row_from_before_ea2_is_claimed_by_its_next_writer_with_history(): void
    {
        OpsIncident::query()->create($this->incident());
        $guardian = $this->bearer('dot-guardian', ['ops:write']);

        $this->patchJson('/api/ops/incidents/inc-1', ['status' => 'resolved'], $this->as($guardian))->assertOk();

        $this->assertSame('dot-guardian', OpsIncident::query()->sole()->writer);
        $this->assertSame('open', decrypt(DB::table('record_revisions')->sole()->previous)['status']);
    }

    public function test_the_writer_field_cannot_be_supplied_by_the_caller(): void
    {
        $central = $this->bearer('dot-central', ['intelligence:write']);

        $this->postJson('/api/intelligence/events', $this->event(['writer' => 'dot-guardian']), $this->as($central))->assertCreated();

        $this->assertSame('dot-central', LoopRecord::query()->sole()->writer);
    }

    public function test_each_token_is_rate_limited(): void
    {
        config(['memory_api.rate_limit_per_minute' => 3]);
        $reader = $this->bearer('dot-reader', ['ops:read']);

        foreach (range(1, 3) as $i) {
            $this->getJson('/api/ops/incidents', $this->as($reader))->assertOk();
        }

        $this->getJson('/api/ops/incidents', $this->as($reader))->assertStatus(429);
    }
}
