<?php

namespace App\Livewire\Memory;

use App\Models\OpsIncident;
use App\Services\Memory\KnowledgeTranslator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Browse and search everything the ecosystem has learned. Filters speak
 * the user's language (platform names, "Fixed"/"Being watched") and the
 * text search covers the translated headline plus the decrypted record
 * narrative. EA-6: shown a page at a time, and a search reads at most the
 * newest SEARCH_SCAN entries (the text only exists after decryption).
 *
 * @phpstan-import-type Human from \App\Services\Memory\KnowledgeTranslator
 */
class KnowledgeBrowser extends Component
{
    #[Url]
    public string $search = '';

    #[Url]
    public string $platform = '';

    #[Url]
    public string $status = '';

    /** How many entries are on the page; "Show more" adds a page. */
    public int $shown = self::PAGE;

    public const PAGE = 50;

    public const SEARCH_SCAN = 2000;

    public function showMore(): void
    {
        $this->shown = min($this->shown + self::PAGE, 1000);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'platform', 'status'], true)) {
            $this->shown = self::PAGE;
        }
    }

    /** Entries matching the platform and status filters (search aside), for "N of M". */
    #[Computed]
    public function filteredTotal(): int
    {
        return OpsIncident::query()
            ->when($this->platform !== '', fn ($query) => $query->where('platform', $this->platform))
            ->when($this->status !== '', fn ($query) => $query->where('status', $this->status))
            ->count();
    }

    /**
     * @return Collection<int, array{incident: OpsIncident, human: Human}>
     */
    #[Computed]
    public function entries(): Collection
    {
        $translator = app(KnowledgeTranslator::class);

        $query = OpsIncident::query()
            ->when($this->platform !== '', fn ($query) => $query->where('platform', $this->platform))
            ->when($this->status !== '', fn ($query) => $query->where('status', $this->status))
            ->orderByDesc('detected_at')
            ->orderByDesc('id');

        $translate = fn (OpsIncident $incident): array => ['incident' => $incident, 'human' => $translator->translate($incident)];

        // EA-6: one page at a time. Without a search, only the page is loaded. With one, the newest SEARCH_SCAN entries
        // are read in chunks until the page is full, because the text searched (the translation and the encrypted record)
        // only exists after decryption.
        if ($this->search === '') {
            return $query->limit($this->shown)->get()->map($translate)->values();
        }

        $needle = Str::lower($this->search);
        $found = collect();

        foreach ($query->limit(self::SEARCH_SCAN)->lazy(200) as $incident) {
            $entry = $translate($incident);
            if (Str::contains(Str::lower($entry['human']['headline'].' '.$entry['human']['what_was_learned'].' '.json_encode($incident->record ?? [])), $needle)) {
                $found->push($entry);
                if ($found->count() >= $this->shown) {
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * @return array<string, string> platform key => display label
     */
    #[Computed]
    public function platformOptions(): array
    {
        $translator = app(KnowledgeTranslator::class);

        return OpsIncident::query()
            ->distinct()
            ->pluck('platform')
            ->mapWithKeys(fn (string $platform): array => [$platform => $translator->platformLabel($platform)])
            ->all();
    }

    #[Computed]
    public function totalArchived(): int
    {
        return OpsIncident::query()->count();
    }

    public function render()
    {
        return view('livewire.memory.knowledge-browser');
    }
}
