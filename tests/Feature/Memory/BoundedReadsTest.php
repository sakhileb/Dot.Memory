<?php

namespace Tests\Feature\Memory;

use App\Livewire\Memory\KnowledgeBrowser;
use App\Livewire\Memory\KnowledgeTimeline;
use App\Models\LoopRecord;
use App\Models\OpsIncident;
use App\Models\User;
use App\Services\Memory\LoopContextBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * EA-6 (F-01): reads are bounded. Measured at production scale before and after (docs/programme/EA_ENTERPRISE_AUDIT.md
 * EA-6 notes): context 3.5 s / 3 MB to about 0.2 s / 9 KB, /knowledge 2.5 s to about 50 ms, /timeline 1.1 s to 0.15 s.
 */
class BoundedReadsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_context_pack_lists_the_newest_entries_and_counts_everything(): void
    {
        $total = LoopContextBuilder::TIMELINE_LIMIT + 25;
        foreach (range(1, $total) as $i) {
            LoopRecord::factory()->create(['subject_type' => 'equipment', 'subject_id' => 'M-1', 'stage' => 'observation', 'signature' => 'sig-'.($i % 3), 'occurred_at' => now()->subMinutes($total - $i)]);
        }
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $data = $this->getJson('/api/intelligence/context?subject_type=equipment&subject_id=M-1')->assertOk()->json('data');

        $this->assertCount(LoopContextBuilder::TIMELINE_LIMIT, $data['timeline']);
        $this->assertSame($total, $data['timeline_total']);
        $this->assertTrue($data['timeline_truncated']);
        $this->assertSame($total, $data['observations']);
        $this->assertSame($total, array_sum(array_column($data['recurrence'], 'occurrences')));
        $this->assertLessThan($data['timeline'][1]['at'], $data['timeline'][0]['at'], 'oldest first');
        $this->assertSame(LoopRecord::query()->max('occurred_at'), Carbon::parse($data['last_seen'])->format('Y-m-d H:i:s'));
    }

    public function test_the_browser_shows_a_page_and_more_on_request(): void
    {
        OpsIncident::factory()->count(KnowledgeBrowser::PAGE + 5)->create();

        $browser = Livewire::actingAs(User::factory()->create())
            ->test(KnowledgeBrowser::class)
            ->assertSet('shown', KnowledgeBrowser::PAGE)
            ->assertSee('Show '.KnowledgeBrowser::PAGE.' more');
        $this->assertCount(KnowledgeBrowser::PAGE, $browser->instance()->entries());

        $browser->call('showMore')->assertDontSee('Show '.KnowledgeBrowser::PAGE.' more');
        $this->assertCount(KnowledgeBrowser::PAGE + 5, $browser->instance()->entries());
    }

    public function test_a_new_search_starts_from_the_first_page(): void
    {
        OpsIncident::factory()->count(3)->create();

        Livewire::actingAs(User::factory()->create())
            ->test(KnowledgeBrowser::class)
            ->call('showMore')
            ->set('search', 'anything')
            ->assertSet('shown', KnowledgeBrowser::PAGE);
    }

    public function test_the_timeline_covers_the_recent_window_only(): void
    {
        OpsIncident::factory()->create(['detected_at' => now()->subDays(KnowledgeTimeline::WINDOW_DAYS + 10), 'resolved_at' => null, 'status' => 'open', 'updated_at' => now()->subDays(KnowledgeTimeline::WINDOW_DAYS + 10)]);
        OpsIncident::factory()->create(['detected_at' => now()->subDay(), 'status' => 'open', 'resolved_at' => null]);

        $days = Livewire::actingAs(User::factory()->create())->test(KnowledgeTimeline::class)->instance()->days();

        $this->assertSame(1, $days->flatten(1)->where('icon', 'visibility')->count());
    }

    public function test_sqlite_waits_for_a_busy_writer(): void
    {
        $this->assertSame(5000, config('database.connections.sqlite.busy_timeout'));
    }
}
