# Enterprise readiness audit: final report (Dot.Memory)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26). Baseline: `docs/programme/EA_ENTERPRISE_AUDIT.md` (EA-0, 2026-12-01).

This repository is public. Exploit detail is kept in the owner's private audit folder, and this report describes findings at the level of what was
wrong and what was done.

## 1. Executive summary

| | |
| --- | --- |
| Baseline (EA-0) | **5.4 / 10**, no Critical, 9 High |
| Independent re-score (EA-10, `cdfc121`) | **6.7 / 10**, scored by three reviewers who had not seen this report or any earlier audit note |
| After the re-score | The findings code can close are fixed and retested in the EA-10 PR. Not re-scored again |
| Target | 9.5 to 10. **Not reached**, and not claimed |

No Critical is open. The reviewers found the access model sound: each Sanctum route names exactly one ability and the provisioning workflows refuse a
wildcard, writes are owned per token name (another service gets a 409), the participation and knowledge endpoints verify an HMAC inside a
300-second window with a replay guard, an empty secret fails closed, stored text is cleaned and bounded on write, the nonce CSP is enforced, and public
registration is closed. They found two Highs in the ingest path, both fixed in EA-10: a late replay could revert a resolved incident, and under
concurrent API writes the default SQLite locking lost 22 to 37% of requests to "database is locked".

**Why the target is not reached.**

1. **The ingest API has no general ordering rule (N-F1, partly fixed).** EA-10 stops a late "open" replay from undoing a resolved incident and stops
   an event being re-sent as another stage. A general rule (a version or sequence number on every record) needs the writing services to send one.
2. **Weakest areas were email (5.5) and functional correctness (6.0).** SLA breaches are checked once a day on the latest observation only, so a
   short breach between scans is never alerted (N-F6); a non-governance breach alerts nobody; the notification is sent synchronously.
3. **Participation signatures do not bind method and path (N-S1).** A captured signed read replays as a delete within 300 seconds. Fixing it changes the
   contract InfoDot signs against, so it needs a coordinated InfoDot change.
4. **Backups and key handling (N-O2, N-S5).** The on-host backup sits beside the live file; an application-key change with no previous key makes every
   encrypted read fail. The restore drill (EA-9) showed a backup is useless without the key, which has to be kept separately.
5. **Accessibility automation is absent (N-C2).** No axe or rendered-page check runs in CI, so contrast and landmark regressions return silently.

## 2. Phases delivered

| Phase | PR | What it closed |
| --- | --- | --- |
| EA-0 audit and plan | #143 | Baseline 5.4, findings register, plan |
| EA-1 ops safety | #144 | Pre-migration backup, log leak, probe, essential cron |
| EA-2 API least privilege and integrity | #145 | Per-service abilities, per-writer ownership, revision history |
| EA-3 central sign-in | #146 | InfoDot sign-in client, hardened hand-off, operator gate |
| EA-4 POPIA | #148 (data map #147) | Working signature window, replay guard, person-like subjects refused, retention |
| EA-5 AI-safety of stored text | #149 | Stored text is evidence, never instruction |
| EA-6 performance and blast radius | #150 | Bounded reads, busy timeout, time indexes |
| EA-7 communication | #151 | Operators hear about SLA breaches and failed backups |
| EA-8 UX, accessibility, CSP | #152 | No runtime CDN, enforced nonce CSP, session hardening |
| EA-9 code quality and CI | #153 | PHPStan 55 to 0 and gating, PHP 8.5 CI, scaffolding removed, restore drill |
| EA-10 independent re-score and fixes | this PR | Re-score by three fresh reviewers; their fixable findings closed |

## 3. Final scorecard

Scores are the independent reviewers' scores on `cdfc121`. The EA-10 fixes landed after scoring and are not credited.

| Area | Weight | Final | Reviewer | Evidence |
| --- | ---: | ---: | --- | --- |
| Security and data protection | 20% | **7.0** | Security and operations | Strong ability scoping, writer ownership, HMAC with replay guard, bounded cleaned text; deducted for signatures that do not bind method and path, unbounded revisions, read abilities not scoped to the writing service, a policy that disagrees with the code, an undecryptable-row 500 on key change |
| Functional correctness | 15% | **6.0** | Functional | Writer ownership and consent flows held up; no ordering rule, a create race returning 500, status and resolved date drifting apart, a daily-only SLA scan |
| UX/UI quality | 15% | **7.8** | UX and code | A real control-room language with plain-language incident wording; two clipped tables at 390 px, zero-padded readouts, raw SLA keys as headlines |
| Accessibility | 10% | **6.6** | UX and code | Skip link, focus outlines, live results count work; serious contrast failures on most pages, icon ligatures read aloud, one static page title |
| Email and notifications | 10% | **5.5** | Functional | One alert (bell and mail) with plain wording; duplicate bell rows on a mailer failure, re-alerting after acknowledgement, no alert when a backup throws |
| Performance and scalability | 10% | **6.0** | Functional | Page times flat to 10,000 rows except patterns (614 ms, linear); the planner chooses sensibly with and without statistics; concurrent writers lost requests to lock errors |
| Code quality and architecture | 10% | **7.9** | UX and code | PHPStan zero, Pint clean, behavioural tests; a stale README and wiki, inline CSS, no rendered-page check in CI |
| Infrastructure and operations | 10% | **6.4** | Security and operations | Pre-migration backup, scrubbed logs, watchdog and alerts; deploy not tied to a commit, backups overwritten the same day |
| **Weighted total** | 100% | **6.7** | | 5.4 at baseline |

## 4. Findings from the re-score, and what happened

| ID | Sev | Finding | Status |
| --- | --- | --- | --- |
| N-P1 | High | With the default journal mode and deferred transactions, the API rate limiter's cache write and upserts failed with "database is locked" under concurrent writers (22 to 37% of requests) | **Fixed in configuration**: immediate transactions, WAL, a 5 s busy timeout. Test added. Not re-measured against the reviewer's multi-process harness |
| N-F1 | High | A late replay of an older state reverted a resolved incident and left a resolved date on an open one | **Fixed**: the upsert never reopens a resolved incident; reopening is an explicit PATCH. Tests added |
| N-F4 | Medium | PATCHing the status left the resolved date wrong | **Fixed**: resolving stamps it, reopening clears it. Test added |
| N-F3 | Medium | Two simultaneous first writes: the loser got a 500 | **Fixed**: the loser is treated as a replay of the winner |
| N-F2 | Medium | An event could be re-sent to another stage's endpoint, changing its stage and leaving old facets behind | **Fixed**: a 409 `stage_mismatch`. Test added |
| N-S2, N-F7 | Medium/Low | Every repeat of an existing record stored a full encrypted revision (about 16 MB a minute at the rate limit) | **Fixed**: an identical replay stores no revision. Test added |
| N-E1 | Medium | A mailer failure wrote a second bell row | **Fixed**: the fallback writes the bell row only if it is not already there |
| N-E2 | Medium | Acknowledging a breach did not stop tomorrow's scan re-escalating the same observation | **Fixed**. Test added |
| N-E3 | Medium | A backup that threw sent no alert | **Fixed**: any exception is a failed backup and alerts. Backup files now carry their time |
| N-O1 | Medium | Deploy had no main-only check and no commit pin | **Fixed**: runs only from main, installs exactly the dispatched commit and refuses one not on main; a failed migrate is reported with the recovery step. The CI gate is not yet wired into the deploy |
| N-A1 | High | The "ghost" text token was used for real text (timestamps, hints) and failed contrast | **Fixed**: those uses now use a passing token; ghost is marked decorative |
| N-A3, N-A5, N-A6 | Medium/Low | Icon ligatures read aloud ("home Overview"), one static title on every page, run-together aria-labels | **Fixed**. Test added |
| N-C1 | Medium | README and wiki called the code unverified scaffolding on Laravel 12 and PostgreSQL | **Fixed** |
| N-S1 | Medium | The participation HMAC covers only the timestamp and body, so a captured read replays as a delete | **Owner and InfoDot**: bind method and path, a coordinated change |
| N-S3 | Medium | Any read-ability token reads every service's records | **Owner/design**: scope read abilities to the writing service |
| N-S4, N-S5 | Medium | Policy says content is never deleted and lists 14 backups, the code deletes by retention and keeps 30; a key change breaks all ops reads | **Owner**: policy wording; a key-rotation runbook with `APP_PREVIOUS_KEYS` |
| N-F6 | Medium | The SLA scan checks the latest observation once a day | Open: needs a decision on scan cadence and non-governance breaches |
| N-O2, N-O3, N-O5 | Medium | Backups on the same disk, a failure after `down` leaves the site down, nothing alerts on a stale backup | **Owner** (off-host copy, alert on age); the rest open |
| N-P2 to N-P4 | Medium/Low | Patterns loads every incident (614 ms at 10,000); 22 queries on the overview; no `created_at` index on loop records | Open |
| N-C2, N-A2, N-A4, N-A7, N-A8 | Medium/Low | No rendered-page check in CI; focusable scroll regions; login error not announced; heading order; stock Jetstream pages | Open: design work through the design skills |
| Low items | Low | Narrow injection regex, person-like subject denylist, throttle after auth, local password route still live, free-form token slug, workflow pinning | Open |

## 5. Regression check

The immediate-transaction setting only changes when a write lock is taken; it cannot reorder writes. The revision check compares decrypted values and
skips only a true no-op. The resolved-incident guard drops two fields from a replay and nothing else. The full suite (468 tests), PHPStan (zero) and
Pint pass. The locking fix and the page-title and contrast changes have not been re-measured or re-axe'd against a running copy.

## 6. What the owner needs to do

1. Decide the policy wording against what the code does (retention, backup count) and set up an off-host copy with an alert on backup age.
2. Write the key-rotation runbook (set `APP_PREVIOUS_KEYS` before any `APP_KEY` change) and store the key separately from backups.
3. Ask InfoDot to bind method and path into the participation signature, and decide whether read tokens should be scoped to the service that wrote.
4. Decide how often SLA breaches should be checked and whether a non-governance breach should alert anyone.
5. Add an accessibility check to CI, and run a screen-reader pass on the SLA and knowledge pages.
