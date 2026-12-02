<div align="center">

<img src="public/images/logo.png" alt="Dot.Memory" width="160" />

<br /><br />

**Storage and retrieval telemetry for the Dot Ecosystem — stores content without reading it.**

<br />

![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel&logoColor=white) ![PHP](https://img.shields.io/badge/PHP-8.5-777BB4?style=flat-square&logo=php&logoColor=white) ![Livewire](https://img.shields.io/badge/Livewire-3-FB70A9?style=flat-square) ![SQLite](https://img.shields.io/badge/SQLite-3-003B57?style=flat-square&logo=sqlite&logoColor=white)

<br /><br />

**Part of the Dot Ecosystem** &nbsp;·&nbsp; `memory.infodot.app`

</div>

---

## Status: running in production

Dot.Memory is live at `memory.infodot.co.za` on one SQLite file (the shared cPanel host). It runs on Laravel 13 and PHP 8.5; the
test suite (SQLite in memory), Pint, PHPStan level 5 with no baseline, the front-end build and the dependency audit gate every
change in CI. This file used to say the code was unverified scaffolding: that was true of the first draft and has not been true for a long
time.

Besides the monitoring models in the table below, the platform now stores the ecosystem's incident archive and intelligence-loop
records (`OpsIncident`, `LoopRecord`, with their free-text parts encrypted at rest), knowledge outcomes, participation consent and the
revision history of every record another service changes. The "no field that can hold tenant content" rule below describes the
storage-monitoring tables only; the encrypted incident and loop records hold operational narrative written by Dot platforms about
themselves, not their customers' content. `wiki.md` is the authoritative description.

---|---|---|
| `StorageTier` | `storage_tiers` | hot / warm / cold, with latency targets |
| `Index` | `indexes` | graph / vector / audit-log indexes, keyed by id + version |
| `RetrievalClass` | `retrieval_classes` | the four named SLA contracts (`retr:agent-context:hot`, `retr:surface:hot`, `retr:audit:warm`, `retr:archive:cold`) |
| `RetrievalObservation` | `retrieval_observations` | aggregated latency/failure telemetry per class × time window |
| `DurabilityOutcome` | `durability_outcomes` | verified restore-test and integrity-check results |

**No model or migration in this app has a field capable of holding arbitrary tenant content.**
Every column is a number, boolean, enum/label, or timestamp — enforced structurally (see the
migration's doc comment and `tests/Unit/StoreWithoutReadingInvariantTest.php`, not just by
convention.

## Core features

- SLA dashboard — current attainment (p95/p99 vs. contract) per retrieval class
- Index inventory — type, version, tier, status, entry count per index
- Durability outcomes — recent restore-test and integrity-check results per tier
- Jetstream Teams shell (auth, profile, 2FA, API tokens) — gates dashboard access only; the
  telemetry itself is not team-scoped
- Ecosystem SSO (`EcosystemAuthController`) shared with the rest of the Dot Ecosystem
- Dark / light mode toggle, in-app notification bell

## Getting started (once PHP/Composer/Postgres are available)

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
npm install && npm run build
php artisan serve
```

The seeder (`database/seeders/DatabaseSeeder.php`) populates realistic example telemetry matching
the SLA targets in `wiki.md` §5 (e.g. p95 ≤ 800ms for `retr:agent-context:hot`), including one
historical breach window mirroring the incident described in Dot.Brain's ingested view of this
platform.

## Related documents

- [`wiki.md`](wiki.md) — this platform's own architecture blueprint (authoritative for what
  Dot.Memory *is*)
- [Dot.Brain's ingested view](https://github.com/sakhilebhayi/Dot.Brain/blob/main/platforms/dot-memory.md)
  — integration mechanics, knowledge packs, worked round-trip
