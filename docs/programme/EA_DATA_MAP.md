# Dot.Memory — data map (POPIA), EA-4

What Dot.Memory stores, where it comes from, whether it is personal, how long it is kept and how it is removed.
Counts are from the read-only `Data Inventory` workflow on production, 2026-12-01 (counts only; no record values were read).

| Table | Rows | Written by | Personal? | Kept | Removed by |
|---|---:|---|---|---|---|
| `loop_records` (generic) | 84,985 | dot-mines (equipment), dot-brain (platform), dot-central (equipment), retired blupin (trading-signal) | **No by design.** Subjects are machines, platforms, shifts, rooms and contributions. Person-like subject types (`user`, `customer`, `employee`, `operator`, …) are refused (403). A platform's own `user_id` is accepted and **not stored**; the 32 ids already held are cleared by migration. `team_id` (73,689 rows) is a company/team reference, kept. `detail` is encrypted at rest and may contain free text a platform wrote (for example a reason) | 730 days (`MEMORY_LOOP_RETENTION_DAYS`) | `memory:retention` daily 03:25 |
| `loop_records` (participation) | in the 84,985 | InfoDot, signed participation API | **Yes**: InfoDot user UUID, topic and count, only with consent | 365 days (`PARTICIPATION_RETENTION_DAYS`), and at once on revocation or erase | `participation:prune` daily 03:10; `DELETE /api/participation/{uuid}` |
| `participation_consents` | 1 | InfoDot | Yes: UUID and consent state | Until erased; a revoked record for the window | erase endpoint; `participation:prune` |
| `ops_incidents` | 2,937 | dot-guardian, dot-central | No: platform, signature, component, status. `record` encrypted | 1,095 days (`MEMORY_INCIDENT_RETENTION_DAYS`) | `memory:retention` |
| `record_revisions` | 39 | Memory itself (EA-2) | As the row it copies (encrypted) | 365 days | `memory:retention` |
| `ops_recall_events` | 101,586 | Memory (usage count per recall) | No: platform, signature, count | 365 days | `memory:retention` |
| `knowledge_outcomes` | 0 | InfoDot moderators via signed API | Pseudonymous: an opaque actor ref, no name or email | with the recommendation history | — |
| `users` | 4 | owner (1 person), 3 service accounts | Yes: name, email of the operator | while the account exists | Jetstream account deletion |
| `sessions` | 35 | web sign-in | IP address, user agent | session lifetime | Laravel session GC |

**Data-subject requests.** A person's participation data is listed by `GET /api/participation/{uuid}/context` and
erased by `DELETE /api/participation/{uuid}` (both signed, called by InfoDot). Since EA-4, both accept the 300-second
window as documented (before, only a same-second request passed), and a signed write is honoured once. No other table
holds a person's data beyond the operator accounts above.

**Backups.** Off-host copies are encrypted archives made by InfoDot `backups.yml` (keys=memory), which keeps a rolling
window; an erased person's rows leave the backups as the window rolls past. The nightly on-host SQLite copy
(`storage/backups`, 30 copies) rolls the same way.
