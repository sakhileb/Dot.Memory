# Dot.Memory — enterprise readiness audit, EA-0 baseline

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner brief 2026-11-26, first run InfoDot R-72), run unchanged on
Dot.Memory. **Audited:** `main` at `813c0c4` (the real default branch; checked with `git remote show origin` and the GitHub
API). **Date:** 2026-12-01. **Mode:** read-only. Nothing was changed in code, on the host or in production data.

The repository is public. This report names each finding and its fix but leaves out reproduction steps. Those are in the
owner's private notes, outside the repository.

## 1. What Dot.Memory is, as built

Dot.Memory is the ecosystem's shared memory. Other platforms write to it and read from it; it does not reason or act.

| Surface | Callers | Auth | What it holds |
|---|---|---|---|
| `POST /api/intelligence/{events,decisions,actions,outcomes}`, `GET /api/intelligence/context` | Dot.Brain, Dot.Central (outbox), executors | Sanctum bearer | `loop_records`: the observe → decide → act → outcome loop, `detail` encrypted at rest |
| `POST/PATCH/GET /api/ops/incidents`, `GET /api/ops/recall` | Dot.Brain guardian, Dot.Central | Sanctum bearer | `ops_incidents`: incident archives, `record` encrypted at rest |
| `GET /api/guardian/health` | Dot.Brain | Sanctum bearer | health report (dot-guardian/v1) |
| `/api/participation/*` (events, consent, context, erase) | InfoDot | HMAC (`X-InfoDot-Signature`) | opt-in person-level participation rows keyed by InfoDot user UUID |
| `/api/knowledge-recommendations/*` | InfoDot (list, outcome), Brain (outcome feed) | HMAC, one secret per consumer, throttled | contribution recommendations and moderator outcomes |
| Web UI (`/dashboard`, `/knowledge`, `/timeline`, `/patterns`, `/reliability`, `/indexes`, `/durability`) | owner | Jetstream session; sign-in via `POST /auth/ecosystem` or local password | human-readable view of the archive |

Stack: Laravel 12, Jetstream (teams + API tokens), Fortify, Livewire, Sanctum. Host: shared cPanel, SQLite in production
(the nightly backup command backs up SQLite). Deploy: manual `deploy.yml` (`workflow_dispatch`, typed "deploy"), so merges
do not deploy. Size: about 5,400 lines of app code, 40 test files.

## 2. Baseline evidence

| Check | Result |
|---|---|
| PHPUnit (local, PHP 8.5) | 270 tests, 270 pass, 1,854 assertions |
| Pint | clean |
| PHPStan (`phpstan.neon.dist`) | 59 errors. The CI job exists but is outside the merge gate |
| `composer audit` | 15 advisories in 7 packages, including `laravel/framework` (1), `symfony/http-foundation` (5), `symfony/routing` (3), `symfony/mailer` (2). CI prints them as warnings only |
| `npm audit --omit=dev` | 0 |
| Live `/up` | 200 |
| Live `/up/scheduler` | 200 |
| Live `/login` | **200, a local email/password form**. The ecosystem standard is a 302 to `/sso/login` (dot-sso-client); Memory has not adopted it |
| Live `/api/ops/incidents`, `/api/user` without a token | 401 |
| Live `/.env`, `/storage/logs/laravel.log` | 403 |
| Live headers | HSTS (180 days), nosniff, `X-Frame-Options`, Referrer-Policy, Permissions-Policy. CSP is **report-only** and allows `'unsafe-eval'`, `'unsafe-inline'` and `cdn.tailwindcss.com` |
| Last deploy | Run for `813c0c4` (2026-11-27, cron essential-only) went **red at the post-deploy app-folder probe** after the code was live. From outside, every probed path answers 403/404 (checked 2026-12-01). This is the known runner/bot-protection false positive, but the run is still red |

## 3. Findings

Severity follows the brief: Critical, High, Medium, Low. No Critical was found. Nine findings are High.

### High

| ID | Area | Finding | Why it matters here |
|---|---|---|---|
| **S-01** | API auth, least privilege | Every service token is a full-access token (`abilities: ['*']`, no expiry). The intelligence and ops APIs check only that some token is valid. They do not check abilities, and they do not check that the `platform` in the body belongs to the caller. Jetstream's API-token page is on, so a web user can mint a token that the API treats as full access | Any one leaked or over-shared token (Central's, the guardian's) can read the whole store and write in any platform's name |
| **S-02** | Integrity | Writes upsert on the caller's `event_id` / `incident_uid`. A second caller can rewrite another platform's existing record (stage, verdict, detail), and `PATCH /ops/incidents/{uid}` edits any incident. There is no history of the previous value | Brain grades itself on these outcomes (`what_worked`). A rewritten verdict changes later decisions and leaves no trace |
| **S-03** | Central auth | Dot.Memory has not adopted InfoDot SSO (dot-sso-client, R-20/R-54). `/login` is a local password form with password reset, so access does not end when InfoDot offboards someone. The `/auth/ecosystem` hand-off also accepts a service token as a sign-in token and does not regenerate the session after login | Breaks the ecosystem rule that no platform bypasses InfoDot's central authentication |
| **P-01** | POPIA: erasure | The participation signature check (consent, events, context, **erase**) accepts a request only if its timestamp is in the same second as the server's clock. This is an operator-precedence bug, and the tests miss it because they sign in the same second. InfoDot's account-deletion flow calls `erase` once, logs a failure and moves on | A data subject's erasure can silently not reach Memory. Consent changes fail the same way |
| **P-02** | POPIA: retention | Under the owner's essential-only cron order, `dot_cron.essential` is **empty**. That switches off the daily participation retention sweep (`participation:prune`), the nightly SQLite backup and the SLA scan. Only the heartbeat runs | The retention promised in `docs/participation-api.md` is not happening, and Memory's own nightly backup has stopped. This is the "empty essential list" trap from earlier runs |
| **AI-01** | Prompt injection | Free text written by any token holder (`subject_label`, `signature`, `action_kind`, `measure`, `detail`, incident `record`) is returned in the context pack and recall answers that Brain reads before deciding. It is not marked as untrusted, not size-bounded per field beyond 255 characters, and not stripped of control or markup sequences | Stored text can steer an AI agent's decision. Together with S-01 and S-02, one leaked token is enough to plant it |
| **O-01** | Log leak | `server-logs.yml` tails 120 lines of `laravel.log` into GitHub Actions logs. The repository is public, so those logs are public | Exception traces can carry request data, UUIDs and paths. Same class as Dot.Central S-02 |
| **O-02** | Deploy safety | `deploy.yml` runs `migrate --force` with no backup first. The post-deploy probe gives false positives, which leaves runs red | A bad migration on the single SQLite file has no fallback. A red-by-default probe trains people to ignore red |
| **D-01** | Dependencies | 15 known advisories, including the framework and HTTP stack, and CI does not block on them | Known-vulnerable request handling on an internet-facing API |

### Medium

| ID | Finding |
|---|---|
| S-04 | No rate limit on the Sanctum API (`/api/intelligence/*`, `/api/ops/*`) or on the participation API. Only `knowledge` and login are throttled |
| S-05 | Signed participation and knowledge requests have no replay protection (no nonce or seen-signature store) once inside the window |
| S-06 | CSP is report-only and allows `'unsafe-eval'` and the Tailwind CDN. `SESSION_ENCRYPT=false`, and `SESSION_SECURE_COOKIE` is unset in `.env.example` |
| S-07 | Any signed-in web user (for example, an invited team member) sees every platform's incidents. There is no role check on the knowledge pages |
| P-03 | The person-data guard covers only `subject_type = person`. Generic writes can still carry `user_id`, `team_id` and free-text `subject_label` about people under other subject types (`user`, `customer`). There is no retention for `loop_records` or `ops_incidents` and no data map |
| P-04 | Deleting a user in Memory removes teams and tokens but not `loop_records` rows keyed to that `user_id`. Data-subject access exists only as participation counts |
| P-05 | The local nightly backup (when it runs) sits unencrypted on the same host as the key that decrypts the encrypted columns. Off-host encrypted copies depend on InfoDot `backups.yml` (auto-discovers `memory`). A restore drill for Memory is not on record |
| F-01 | Knowledge overview and timeline load **every** incident and decrypt every `record` on each render. The context builder loads every row for a subject without a limit. Both grow linearly with the archive |
| F-02 | Blast radius is undocumented. Callers have timeouts (Central 3–10 s with an outbox, InfoDot 3–5 s), but Central's outbox stranding (Central audit F-01) and the absence of a degraded-mode contract mean a Memory outage silently queues or drops the loop's history |
| E-01 | `.env.example` mails to `log`. Host mail settings are not verified (Memory is not known to use InfoDot's SMTP). Nothing alerts anyone: SLA escalations are database-only and the scan is off (P-02) |
| C-01 | PHPStan has 59 errors and is outside the gate. Several are real type faults (strings treated as Carbon in the knowledge views) |
| C-02 | CI runs PHP 8.4. The project guidelines say PHP 8.5 |

### Low

| ID | Finding |
|---|---|
| L-01 | `GET /api/user` (the Jetstream default) returns the token's user model; nothing uses it |
| L-02 | `.env.example` ships `APP_ENV=local`, `APP_DEBUG=true` and `pgsql` while production is SQLite. Whether the host's `APP_ENV` is `production` is unverified |
| L-03 | The `inspire` command and the default `ExampleTest` scaffolding are still present |

UX/UI, accessibility and email design were reviewed from code only, not in a signed-in browser pass. They need the owner's
sign-in, and the redesign brief for Memory (intelligence platform) has not been built. Earlier accessibility work
(#39, #40: focus indicators, labelled controls) is merged.

## 4. Baseline scorecard

Scores are evidence-based, 0–10, with the brief's weights. An asterisk marks a code-only score.

| Audit area | Weight | Score | Main evidence |
|---|---:|---:|---|
| Security and data protection | 20% | 4.5 | S-01..S-03, P-01, P-02, AI-01, D-01 open. Strengths: encrypted payload columns, person-data guard with a guard test, HMAC per consumer for knowledge, hashed token provisioning |
| Functional correctness and regression stability | 15% | 6.0 | 270/270 tests pass, but the participation API is broken outside a 1-second window, three scheduled jobs are off, and the last deploy run is red |
| UX/UI quality and usability | 15% | 6.0* | Human-language knowledge views exist. Local login form, no SSO, intelligence redesign not built |
| Accessibility | 10% | 6.5* | Focus and label fixes merged. No rendered audit yet |
| Email and notification reliability | 10% | 3.5 | Default mailer `log`, host mail unverified, no alerting path |
| Performance and scalability | 10% | 5.5 | Unbounded full-table loads with per-row decryption; no API rate limits; SQLite on shared host |
| Code quality and architecture | 10% | 6.5 | Small, well-commented, guard tests; PHPStan 59 errors outside the gate; advisories non-blocking |
| Infrastructure and operational reliability | 10% | 4.5 | No pre-migration backup, backup cron off, log leak workflow, red probe, no restore drill on record |
| **Weighted total** | 100% | **5.4 / 10** | |

**Gate:** not met. The brief does not let a weighted score compensate for open integrity or data-protection failures, and
S-01, S-02, P-01 and P-02 are of that kind. Target 9.5–10.

## 5. Remediation plan (one PR per phase)

Order follows the lesson from Dot.Central: deploy safety lands before any code change that migrates data. Each phase is
merged on green CI with the owner's go-ahead, and deployed one at a time, never overlapping another Dot deploy, after an
InfoDot `backups.yml` run (`mode=run keys=memory`, then `mode=verify`). Every fix gets a regression test, and each phase
re-checks the ones before it (Dot.Design's SQLite write-lock regression is the cautionary case).

| Phase | Scope | Findings |
|---|---|---|
| **EA-1 Ops safety** | Pre-migration SQLite backup in `deploy.yml` (abort on failure). Remove the log tail from `server-logs.yml` (counts and file names only). Make the app-folder probe retry with a browser UA and classify bot challenges, so red means real. Fill `dot_cron.essential` with `participation:prune` and `memory:backup-database` (legal retention and data safety), with a test that the list is not empty and covers both | O-01, O-02, P-02 |
| **EA-2 API least privilege and integrity** | Per-service abilities (`intelligence:write`, `ops:write`, `context:read`, `health:read`), enforced by middleware. The token's service is bound to `platform`/`executor_platform`. A record can be changed only by the service that created it, and changes are kept as append-only revisions. Token expiry and rotation workflow. Jetstream API tokens off for people. Throttle on every API group. Dependency updates to clear the 15 advisories, and `composer audit` made blocking | S-01, S-02, S-04, D-01, L-01 |
| **EA-3 Central auth** | Adopt dot-sso-client (`/login` → `/sso/login`, local password and reset off, InfoDot offboarding ends access). The `/auth/ecosystem` hand-off refuses service tokens and regenerates the session. Role check on the knowledge pages | S-03, S-07 |
| **EA-4 POPIA** | Fix the signature window (tolerance actually applied, ±300 s) and add a nonce store against replay. Regression tests at ±1 s, ±299 s and ±301 s. Ask InfoDot to queue `erase` through its participation outbox (an InfoDot change, listed for that repo). Data map of every stored field. Broaden the person guard to `user_id` and person-like subject types. Retention for `loop_records` and `ops_incidents`. User-deletion cascade. Data-subject export | P-01, P-03, P-04, S-05 |
| **EA-5 AI-safety of stored text** | Context and recall answers carry every free-text field as quoted untrusted data with its source platform and write time. Per-field length and charset limits. Control and markup sequences stripped on write. `detail` is never echoed into the pack. A documented contract for Brain: Memory text is evidence, never instruction. Tests with injection payloads | AI-01 |
| **EA-6 Performance and blast radius** | Paginate and aggregate in SQL. No full decrypting loads in the knowledge views. Limit and cursor on the context builder. Check SQLite WAL and busy-timeout settings. A degraded-mode contract (timeouts, 503 with `Retry-After`, idempotent replay), coordinated with Central's outbox fix | F-01, F-02 |
| **EA-7 Communication** | Mail on InfoDot's SMTP settings (owner-approved copy pattern used by Dot.Files). SLA breaches and backup failures notify the owner (bell and mail), and those jobs go on the essential list. One live test send | E-01 |
| **EA-8 UX, accessibility, CSP** | Design work through the installed skills (hallmark/impeccable inside the Dot control-room direction, impeccable check before done). Signed-in rendered pass at 9 widths. Enforced CSP without `unsafe-eval` or the Tailwind CDN (compiled assets). Session hardening | S-06 |
| **EA-9 Code quality and CI** | PHPStan to 0 and in the gate. CI on PHP 8.5. Remove scaffolding. Restore drill for Memory recorded | C-01, C-02, L-02, L-03, P-05 |
| **EA-10 Independent re-score** | Three fresh reviewers who have not seen this work re-score from evidence. Their findings are fixed in a follow-up PR before the final report (`EA_FINAL_REPORT.md`) | all |

## 6. Owner items (not done by this audit)

1. **Go-ahead** for this plan and for each merge and deploy.
2. **Host `.env`:** confirm `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`; mail settings (or approve
   copying InfoDot's, as done for Dot.Files).
3. **Rotate the service tokens** after EA-2 ships (Brain/guardian, Central): new scoped tokens through the provision
   workflows, old `'*'` tokens revoked.
4. **SSO client registration** for Memory at InfoDot (client id/secret), needed by EA-3.
5. **InfoDot change for erasure:** route `ParticipationClient::erase` through the participation outbox so it retries (a
   separate InfoDot PR, one app at a time).
6. **Restore drill:** approve a `backups.yml mode=restore-test keys=memory` run.
7. **Essential-cron exception:** EA-1 adds the retention sweep and the backup to Memory's essential list. They send no
   mail, but they are cron jobs, so this needs the owner's yes under the 2026-11-27 order.
8. **Branch protection** on `main` (required CI checks), once EA-9 makes PHPStan and audits blocking.
