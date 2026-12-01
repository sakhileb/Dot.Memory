<?php

namespace Tests\Feature\Participation;

use App\Models\LoopRecord;
use App\Models\User;
use App\Services\Memory\LoopRecordAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * EA-4: P-01 (the signature window), S-05 (replay), P-03 (person-like subjects, platform user ids, retention).
 */
class PopiaRemediationTest extends TestCase
{
    use RefreshDatabase;
    use SignsParticipationRequests;

    /** @return array<string, array{int, int}> */
    public static function skews(): array
    {
        return [
            'same second' => [0, 200],
            '1 s late (the old bug refused this)' => [-1, 200],
            '1 s early' => [1, 200],
            '299 s late' => [-299, 200],
            '300 s late' => [-300, 200],
            '301 s late' => [-301, 401],
            '301 s early' => [301, 401],
        ];
    }

    #[DataProvider('skews')]
    public function test_the_window_is_300_seconds_either_way(int $skew, int $status): void
    {
        $this->useSecret();
        $uuid = $this->uuid();

        $this->signed('PUT', "/api/participation/{$uuid}/consent", ['granted' => true], timestamp: now()->timestamp + $skew)
            ->assertStatus($status);
    }

    public function test_erase_one_second_late_reaches_the_stored_rows(): void
    {
        $this->useSecret();
        $uuid = $this->uuid();
        $this->signed('PUT', "/api/participation/{$uuid}/consent", ['granted' => true])->assertOk();
        $this->assertDatabaseHas('participation_consents', ['user_uuid' => $uuid]);

        $this->signed('DELETE', "/api/participation/{$uuid}", timestamp: now()->timestamp - 1)->assertOk();

        $this->assertDatabaseMissing('participation_consents', ['user_uuid' => $uuid]);
    }

    public function test_a_signed_write_is_honoured_once(): void
    {
        $this->useSecret();
        $uuid = $this->uuid();
        $ts = now()->timestamp;

        $this->signed('PUT', "/api/participation/{$uuid}/consent", ['granted' => true], timestamp: $ts)->assertOk();
        $this->signed('PUT', "/api/participation/{$uuid}/consent", ['granted' => true], timestamp: $ts)
            ->assertStatus(409)->assertJsonPath('code', 'replayed_request');

        // A genuine retry signs again with a new timestamp and goes through.
        $this->signed('PUT', "/api/participation/{$uuid}/consent", ['granted' => true], timestamp: $ts + 1)->assertOk();
    }

    public function test_a_signed_read_can_be_repeated(): void
    {
        $this->useSecret();
        $uuid = $this->uuid();
        $ts = now()->timestamp;

        $first = $this->signed('GET', "/api/participation/{$uuid}/context", timestamp: $ts)->status();
        $this->assertSame($first, $this->signed('GET', "/api/participation/{$uuid}/context", timestamp: $ts)->status());
        $this->assertNotSame(409, $first);
    }

    /** @return array<string, array{string}> */
    public static function personLikeTypes(): array
    {
        return ['user' => ['user'], 'Customer padded' => [' Customer '], 'employee' => ['employee'], 'operator' => ['OPERATOR']];
    }

    #[DataProvider('personLikeTypes')]
    public function test_person_like_subjects_are_refused_on_the_generic_api(string $type): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->postJson('/api/intelligence/events', [
            'loop_id' => 'l', 'event_id' => 'e-'.md5($type), 'platform' => 'central', 'subject_type' => $type,
            'subject_id' => '7', 'occurred_at' => now()->toIso8601String(),
        ])->assertForbidden()->assertJsonPath('code', 'person_subject_reserved');

        $this->getJson('/api/intelligence/context?subject_type='.urlencode($type).'&subject_id=7')->assertForbidden();
    }

    public function test_a_person_like_row_already_held_is_never_returned(): void
    {
        LoopRecord::factory()->create(['subject_type' => 'user', 'subject_id' => '7', 'platform' => 'central']);
        LoopRecord::factory()->create(['subject_type' => 'equipment', 'subject_id' => '7', 'platform' => 'central']);

        $readable = app(LoopRecordAccess::class)->readable(LoopRecord::query())->pluck('subject_type')->all();

        $this->assertSame(['equipment'], $readable);
    }

    public function test_a_platforms_user_id_is_accepted_but_never_stored(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->postJson('/api/intelligence/events', [
            'loop_id' => 'l', 'event_id' => 'dot-central:x:raised', 'platform' => 'central', 'subject_type' => 'equipment',
            'subject_id' => 'M-1', 'occurred_at' => now()->toIso8601String(), 'user_id' => 42, 'team_id' => 3,
        ])->assertCreated();

        $row = LoopRecord::query()->sole();
        $this->assertNull($row->user_id);
        $this->assertSame(3, (int) $row->team_id);
    }

    public function test_retention_deletes_only_what_is_past_its_window_and_never_participation_rows(): void
    {
        config(['retention.loop_records_days' => 30, 'retention.ops_incidents_days' => 30, 'retention.record_revisions_days' => 30, 'retention.chunk' => 2]);

        foreach (range(1, 5) as $i) {
            LoopRecord::factory()->create(['occurred_at' => now()->subDays(40), 'subject_type' => 'equipment']);
        }
        $recent = LoopRecord::factory()->create(['occurred_at' => now()->subDays(5), 'subject_type' => 'equipment']);
        $participation = LoopRecord::factory()->create(['occurred_at' => now()->subDays(40), 'source' => 'participation:infodot', 'subject_type' => 'equipment']);
        DB::table('record_revisions')->insert(['record_type' => 'loop_records', 'record_key' => 'k', 'writer' => 'w', 'previous' => encrypt([]), 'created_at' => now()->subDays(31)]);

        $this->artisan('memory:retention', ['--dry-run' => true])->expectsOutputToContain('loop_records: 5 older than 30 days')->assertSuccessful();
        $this->assertSame(7, LoopRecord::query()->count());

        $this->artisan('memory:retention')->expectsOutputToContain('loop_records: 5 deleted')->assertSuccessful();

        $this->assertEqualsCanonicalizing([$recent->id, $participation->id], LoopRecord::query()->pluck('id')->all());
        $this->assertSame(0, DB::table('record_revisions')->count());
    }

    public function test_retention_zero_keeps_a_table_forever(): void
    {
        config(['retention.loop_records_days' => 0]);
        LoopRecord::factory()->create(['occurred_at' => now()->subYears(10), 'subject_type' => 'equipment']);

        $this->artisan('memory:retention')->expectsOutputToContain('loop_records: kept forever')->assertSuccessful();
        $this->assertSame(1, LoopRecord::query()->count());
    }

    public function test_the_migration_clears_platform_user_ids_already_held(): void
    {
        LoopRecord::factory()->count(3)->create(['user_id' => 9, 'subject_type' => 'equipment']);

        $migration = require database_path('migrations/2026_12_01_120000_forget_platform_user_ids_in_loop_records.php');
        $migration->up();

        $this->assertSame(0, LoopRecord::query()->whereNotNull('user_id')->count());
    }
}
