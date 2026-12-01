<?php

namespace App\Services\Api;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/**
 * Integrity for records other platforms write (EA-2, S-02).
 *
 *   OWNERSHIP  A record belongs to the writer that created it. Another writer that addresses the same event_id or
 *              incident_uid gets 409 owned_by_another_writer, and nothing changes. Rows written before EA-2 have no
 *              writer; the first writer to change one claims it, and the revision below keeps what it was.
 *   HISTORY    Every change to an existing record first stores the previous values in record_revisions (encrypted,
 *              like the record), so a rewritten verdict is never silent and can be put back.
 */
final class RecordRevisions
{
    public function assertOwnedBy(Model $record, string $writer): void
    {
        $owner = $record->getAttribute('writer');

        if ($owner !== null && $owner !== $writer) {
            throw new HttpResponseException(response()->json([
                'code' => 'owned_by_another_writer',
                'message' => 'This record was written by another service and can only be changed by it.',
            ], 409));
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function update(Model $record, string $key, array $changes, string $writer): Model
    {
        $this->assertOwnedBy($record, $writer);

        return DB::transaction(function () use ($record, $key, $changes, $writer): Model {
            DB::table('record_revisions')->insert([
                'record_type' => $record->getTable(),
                'record_key' => $key,
                'writer' => $writer,
                'previous' => encrypt($record->attributesToArray()),
                'created_at' => now(),
            ]);

            $record->fill($changes);
            $record->setAttribute('writer', $record->getAttribute('writer') ?? $writer);
            $record->save();

            return $record->refresh();
        });
    }
}
