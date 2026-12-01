# Dot.Memory outage: what happens to the rest of the ecosystem (EA-6)

Dot.Memory remembers; it never decides or acts. A Memory outage therefore never stops another platform's own work,
but each caller loses something specific. Checked against the callers' code on 2026-12-01.

| Caller | What it sends or asks | Its timeout | If Memory is down or slow |
|---|---|---|---|
| Dot.Central (control-room loop) | loop events/decisions/outcomes; incidents; `context` before showing advice | connect 5 s, request 10 s; context 3 s | Writes go to Central's `memory_outbox` and are retried. Context is skipped and the advice shows without history. Central's own audit (EA F-01 there) found outbox rows can strand; its guardian check `memory_outbox` reports stuck rows |
| Dot.Brain guardian | incident archives (`POST /api/ops/incidents`), `recall`, `guardian/health` | its own client, with a local write queue (`queueMemoryWrite`) | Incidents queue locally and are replayed. Recall answers "no history", so the guardian decides without precedent (more conservative, not less safe) |
| Dot.Brain infodot-knowledge | decisions | per request | the decision is not recorded; InfoDot moderators see fewer recommendations |
| InfoDot | participation events, consent, context, **erase**; knowledge recommendations | connect 3 s, request 5 s | Events and consent go through InfoDot's participation outbox. **Erase on account deletion is called once and only logged on failure**: an InfoDot change to send it through the outbox is listed for the owner. Recommendations are left out of the moderator view |
| Dot.Mines | loop observations/actions/outcomes | per request | Writes go to Mines' own `memory_outbox`, flushed by `memory:flush` on cron, which backs off while Memory is unreachable. Under the essential-only cron order the flush is paused, so Mines' observations wait in Mines (its token was last used 2026-11-27) |

## What Memory does to keep the radius small

- **Bounded answers** (EA-6): the context pack is computed in SQL with a 50-entry timeline (3.5 s / 3 MB → about
  0.2 s / 9 KB for a machine with 20,000 observations), inside the callers' 3-second budget.
- **Waits instead of failing** on a busy database: SQLite `busy_timeout` 5 s (was unset, so a concurrent write failed at
  once with "database is locked").
- **Throttled per token** (EA-2), so one runaway caller cannot starve the rest.
- **Maintenance windows** answer 503 with `Retry-After: 30` (`artisan down --retry=30` during deploys), which callers
  with an outbox treat as "try later".
- **Idempotent writes** on `event_id` / `incident_uid`: replaying a queue after an outage never doubles history.
- **Liveness**: `/up` (database reachable) and `/up/scheduler` (cron heard from) are public; the scheduler watchdog
  workflow raises when the scheduler goes quiet.
