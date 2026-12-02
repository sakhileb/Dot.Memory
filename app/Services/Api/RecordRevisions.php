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
            $previous = $record->attributesToArray();

            $record->fill($changes);
            $record->setAttribute('writer', $record->getAttribute('writer') ?? $writer);

            // An identical replay changes nothing, so it stores no revision (EA-10): a retrying sender must not fill the
            // revision table with copies of one record.
            if ($this->unchanged($record, $previous)) {
                return $record;
            }

            DB::table('record_revisions')->insert([
                'record_type' => $record->getTable(),
                'record_key' => $key,
                'writer' => $writer,
                'previous' => encrypt($previous),
                'created_at' => now(),
            ]);

            $record->save();

            return $record->refresh();
        });
    }

    /**
     * Whether the record, as it would now be saved, reads the same as it did before. Compared on the decrypted values the app sees,
     * because an encrypted column is written with a fresh nonce every time and so always looks different on disk.
     *
     * @param  array<string, mixed>  $previous
     */
    private function unchanged(Model $record, array $previous): bool
    {
        $now = $record->attributesToArray();

        foreach ($now as $name => $value) {
            if ($name === 'updated_at') {
                continue;
            }

            if (json_encode($value) !== json_encode($previous[$name] ?? null)) {
                return false;
            }
        }

        return true;
    }
}
