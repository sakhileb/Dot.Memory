<?php

namespace App\Services\Memory;

use App\Models\LoopRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Builds the evidence pack Dot.Brain asks for before it decides.
 *
 * This is Memory answering "what do we know, what was tried, and what
 * worked?" -- and it is deliberately the ONLY place the loop's learning is
 * computed, because learning must come from recorded outcomes rather than
 * from anyone's assertion. Nothing here interprets or recommends; that is
 * Brain's job (ADR-0015).
 */
class LoopContextBuilder
{
    public function __construct(private readonly LoopRecordAccess $access) {}

    /**
     * @return array<string, mixed>
     */
    /** EA-6: the newest entries a pack lists in full; counts, dates and recurrence still cover the whole history. */
    public const TIMELINE_LIMIT = 50;

    /** EA-6: actions and outcomes considered for what was tried / what worked (newest first). */
    public const LEARNING_LIMIT = 2000;

    /** EA-6: signatures listed in recurrence, most frequent first. */
    public const RECURRENCE_LIMIT = 20;

    /**
     * EA-6: the pack is computed in SQL and bounded. Before, every row about the subject was loaded and returned: a
     * machine with 20,000 observations took 3.5 s and 3 MB, past the callers' 3-second timeout.
     *
     * @return array<string, mixed>
     */
    public function build(string $subjectType, string $subjectId, ?string $signature = null, ?string $platform = null): array
    {
        $base = fn () => $this->access->readable(LoopRecord::query())
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->when($platform !== null, fn ($query) => $query->where('platform', $platform));

        $totals = $base()->toBase()
            ->selectRaw("count(*) as total, sum(case when stage = 'observation' then 1 else 0 end) as observations, min(occurred_at) as first_at, max(occurred_at) as last_at")
            ->first();
        $total = (int) ($totals->total ?? 0);

        $recent = $base()->orderByDesc('occurred_at')->orderByDesc('id')->limit(self::TIMELINE_LIMIT)->get()->reverse()->values();

        $learning = $base()->whereIn('stage', ['action', 'outcome'])
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(self::LEARNING_LIMIT)->get()
            ->sortBy(fn (LoopRecord $r): string => $r->occurred_at?->toISOString().'|'.str_pad((string) $r->id, 20, '0', STR_PAD_LEFT))
            ->values();

        $scoped = $signature === null ? $learning : $learning->where('signature', $signature);

        $first = $totals->first_at ?? null;
        $last = $totals->last_at ?? null;

        return [
            'subject' => [
                'type' => $subjectType,
                'id' => $subjectId,
                'label' => $recent->last()?->subject_label,
            ],
            'known' => $total > 0,
            'observations' => (int) ($totals->observations ?? 0),
            'first_seen' => $first !== null ? Carbon::parse($first)->toISOString() : null,
            'last_seen' => $last !== null ? Carbon::parse($last)->toISOString() : null,
            'timeline' => $this->timeline($recent),
            'timeline_total' => $total,
            'timeline_truncated' => $total > $recent->count(),
            'what_was_tried' => $this->whatWasTried($learning),
            'what_worked' => $this->whatWorked($scoped),
            'recurrence' => $this->recurrence($base()),
            'gaps' => $this->gaps($total, $learning),
        ];
    }

    /**
     * The plain sequence of what happened, oldest first.
     *
     * @param  Collection<int, LoopRecord>  $records
     * @return list<array<string, mixed>>
     */
    private function timeline(Collection $records): array
    {
        return $records->map(fn (LoopRecord $record): array => [
            'at' => $record->occurred_at?->toISOString(),
            'stage' => $record->stage,
            'platform' => $record->platform,
            'written_by' => $record->writer, // EA-5: which service's token wrote it (null before EA-2)
            'signature' => $record->signature,
            'summary' => $this->summarise($record),
        ])->values()->all();
    }

    /**
     * Past actions with the verdict that followed them, so Brain can see
     * not just what was attempted but how it landed.
     *
     * @param  Collection<int, LoopRecord>  $records
     * @return list<array<string, mixed>>
     */
    private function whatWasTried(Collection $records): array
    {
        $outcomesByLoop = $records->where('stage', 'outcome')->keyBy('loop_id');

        return $records->where('stage', 'action')->map(function (LoopRecord $action) use ($outcomesByLoop): array {
            $outcome = $outcomesByLoop->get($action->loop_id);

            return [
                'loop_id' => $action->loop_id,
                'action_kind' => $action->action_kind,
                'executor_platform' => $action->executor_platform,
                'mechanic_ref' => $action->mechanic_ref,
                'execution_status' => $action->execution_status,
                'at' => $action->occurred_at?->toISOString(),
                'verdict' => $outcome?->verdict,
                'measure' => $outcome?->measure,
            ];
        })->values()->all();
    }

    /**
     * What actually worked, per kind of action: the success rate Brain uses
     * to earn (or lose) confidence. Computed only from loops that reached a
     * verdict -- an action still awaiting its outcome is neither a success
     * nor a failure, and counting it either way would teach the system
     * something untrue.
     *
     * @param  Collection<int, LoopRecord>  $records
     * @return list<array<string, mixed>>
     */
    private function whatWorked(Collection $records): array
    {
        $outcomesByLoop = $records->where('stage', 'outcome')->keyBy('loop_id');

        return $records->where('stage', 'action')
            ->groupBy(fn (LoopRecord $action): string => (string) $action->action_kind)
            ->map(function (Collection $actions, string $kind) use ($outcomesByLoop): array {
                $graded = $actions->filter(fn (LoopRecord $a): bool => $outcomesByLoop->has($a->loop_id));
                $improved = $graded->filter(fn (LoopRecord $a): bool => $outcomesByLoop->get($a->loop_id)?->verdict === 'improved');
                $worsened = $graded->filter(fn (LoopRecord $a): bool => $outcomesByLoop->get($a->loop_id)?->verdict === 'worsened');

                return [
                    'action_kind' => $kind,
                    'attempts' => $actions->count(),
                    'graded' => $graded->count(),
                    'improved' => $improved->count(),
                    'worsened' => $worsened->count(),
                    'success_rate' => $graded->isEmpty()
                        ? null
                        : round($improved->count() / $graded->count(), 2),
                ];
            })->values()->all();
    }

    /**
     * @param  Collection<int, LoopRecord>  $records
     * @return list<array<string, mixed>>
     */
    /**
     * @param  Builder<LoopRecord>  $query
     * @return list<array{signature: string, occurrences: int, last_seen: ?string}>
     */
    private function recurrence(Builder $query): array
    {
        return $query->whereNotNull('signature')
            ->selectRaw("signature, sum(case when stage = 'observation' then 1 else 0 end) as occurrences, max(occurred_at) as last_seen")
            ->groupBy('signature')
            ->orderByDesc('occurrences')
            ->limit(self::RECURRENCE_LIMIT)
            ->toBase()
            ->get()
            ->map(fn (object $row): array => [
                'signature' => (string) $row->signature,
                'occurrences' => (int) $row->occurrences,
                'last_seen' => $row->last_seen !== null ? Carbon::parse($row->last_seen)->toISOString() : null,
            ])
            ->values()
            ->all();
    }

    /**
     * Where the evidence is thin. Naming a gap is itself useful context:
     * Brain should weigh a recommendation differently when nothing has ever
     * been tried, or when everything tried is still ungraded.
     *
     * @param  Collection<int, LoopRecord>  $learning
     * @return list<string>
     */
    private function gaps(int $total, Collection $learning): array
    {
        if ($total === 0) {
            return ['Nothing has ever been recorded about this subject.'];
        }

        $gaps = [];
        $actions = $learning->where('stage', 'action');

        if ($actions->isEmpty()) {
            $gaps[] = 'No action has ever been taken for this subject, so nothing is known about what works.';
        }

        $outcomeLoops = $learning->where('stage', 'outcome')->pluck('loop_id');
        $ungraded = $actions->reject(fn (LoopRecord $a): bool => $outcomeLoops->contains($a->loop_id));

        if ($actions->isNotEmpty() && $ungraded->count() === $actions->count()) {
            $gaps[] = 'Every action taken so far is still awaiting an outcome, so none of them can be graded yet.';
        } elseif ($ungraded->isNotEmpty()) {
            $gaps[] = "{$ungraded->count()} action(s) are still awaiting an outcome.";
        }

        return $gaps;
    }

    private function summarise(LoopRecord $record): string
    {
        return match ($record->stage) {
            'observation' => 'Observed by '.$record->platform.($record->signature !== null ? ": {$record->signature}" : ''),
            'decision' => 'Decision recorded (confidence '.($record->confidence ?? '?').', risk '.($record->risk ?? '?').', '.($record->autonomy_level ?? '?').')',
            'action' => ($record->action_kind ?? 'action').' by '.($record->executor_platform ?? '?').' -- '.($record->execution_status ?? '?'),
            'outcome' => 'Outcome: '.($record->verdict ?? '?').($record->measure !== null ? " ({$record->measure})" : ''),
            default => $record->stage,
        };
    }
}
