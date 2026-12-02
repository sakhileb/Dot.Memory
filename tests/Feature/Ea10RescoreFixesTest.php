<?php

namespace Tests\Feature;

use App\Models\LoopRecord;
use App\Models\OpsIncident;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * EA-10: the fixes for what the independent re-score reproduced.
 */
class Ea10RescoreFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create(), ['*']);
    }

    /** @return array<string, mixed> */
    private function incident(array $overrides = []): array
    {
        return array_merge([
            'incident_uid' => 'grd-ea10-1', 'platform' => 'dot-mines', 'environment' => 'production', 'detection_source' => 'guardian-health-poll',
            'signature' => 'dot-mines:queue:critical', 'component' => 'queue', 'severity' => 'sev2', 'status' => 'open',
            'detected_at' => now()->subHour()->toISOString(), 'record' => ['diagnosis' => 'queue stalled'],
        ], $overrides);
    }

    /** @return array<string, mixed> */
    private function envelope(array $overrides = []): array
    {
        return array_merge([
            'loop_id' => 'loop-1', 'event_id' => 'evt-ea10', 'platform' => 'dot-mines', 'source' => 'telemetry', 'subject_type' => 'equipment',
            'subject_id' => '42', 'subject_label' => 'Acme Mining', 'signature' => 'engagement-decline', 'occurred_at' => now()->toISOString(),
        ], $overrides);
    }

    public function test_a_late_replay_of_the_open_state_does_not_reopen_a_resolved_incident(): void
    {
        $this->postJson('/api/ops/incidents', $this->incident())->assertCreated();
        $this->patchJson('/api/ops/incidents/grd-ea10-1', ['status' => 'resolved'])->assertOk();

        $this->postJson('/api/ops/incidents', $this->incident())->assertOk();

        $stored = OpsIncident::where('incident_uid', 'grd-ea10-1')->first();
        $this->assertSame('resolved', $stored->status);
        $this->assertNotNull($stored->resolved_at);
    }

    public function test_resolving_stamps_the_date_and_reopening_clears_it(): void
    {
        $this->postJson('/api/ops/incidents', $this->incident())->assertCreated();

        $this->patchJson('/api/ops/incidents/grd-ea10-1', ['status' => 'resolved'])->assertOk();
        $this->assertNotNull(OpsIncident::where('incident_uid', 'grd-ea10-1')->value('resolved_at'));

        $this->patchJson('/api/ops/incidents/grd-ea10-1', ['status' => 'open'])->assertOk();
        $this->assertNull(OpsIncident::where('incident_uid', 'grd-ea10-1')->value('resolved_at'));
    }

    public function test_an_identical_replay_stores_no_revision(): void
    {
        $this->postJson('/api/ops/incidents', $this->incident())->assertCreated();

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/ops/incidents', $this->incident())->assertOk();
        }

        $this->assertSame(0, DB::table('record_revisions')->count(), 'repeating the same message changes nothing, so keeps no copy');

        $this->postJson('/api/ops/incidents', $this->incident(['severity' => 'sev1']))->assertOk();
        $this->assertSame(1, DB::table('record_revisions')->count(), 'a real change still keeps the previous values');
    }

    public function test_an_event_cannot_be_re_sent_as_a_different_stage(): void
    {
        $this->postJson('/api/intelligence/events', $this->envelope())->assertCreated();

        $this->postJson('/api/intelligence/decisions', $this->envelope(['confidence' => 0.9, 'risk' => 0.1, 'autonomy_level' => 'recommend']))
            ->assertStatus(409)->assertJsonPath('code', 'stage_mismatch');

        $this->assertSame('observation', LoopRecord::where('event_id', 'evt-ea10')->value('stage'));
    }

    public function test_the_same_event_sent_to_its_own_stage_again_is_a_plain_replay(): void
    {
        $this->postJson('/api/intelligence/events', $this->envelope())->assertCreated();
        $this->postJson('/api/intelligence/events', $this->envelope())->assertOk();

        $this->assertSame(1, LoopRecord::where('event_id', 'evt-ea10')->count());
    }

    public function test_sqlite_takes_the_write_lock_when_a_transaction_begins(): void
    {
        $config = config('database.connections.sqlite');

        $this->assertSame('IMMEDIATE', $config['transaction_mode']);
        $this->assertSame('wal', $config['journal_mode']);
        $this->assertGreaterThanOrEqual(5000, (int) $config['busy_timeout']);
    }

    public function test_each_signed_in_page_has_its_own_title_and_icons_are_hidden_from_screen_readers(): void
    {
        $this->actingAs(User::factory()->withPersonalTeam()->create());

        $titles = [];
        foreach (['dashboard', 'knowledge.timeline', 'knowledge.patterns'] as $route) {
            $html = $this->get(route($route))->assertOk()->getContent();
            preg_match('#<title>(.*?)</title>#s', $html, $m);
            $titles[$route] = $m[1] ?? '';

            $this->assertStringContainsString('Dot.Memory', $titles[$route]);
            $this->assertDoesNotMatchRegularExpression('#<span class="material-symbols-rounded(?![^>]*aria-hidden)#', $html, "an icon ligature on $route would be read out as a word");
        }

        $this->assertCount(3, array_unique($titles), 'a page change must be announced by a different title');
    }
}
