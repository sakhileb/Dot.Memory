# Dot.Memory restore drill (EA-9, P-05)

Run on 2026-12-02 against a scratch SQLite database, never the live one. It proves the mechanics and the key dependency; it is not a timing for the host.

| Step | Result |
| --- | --- |
| Database | scratch SQLite, migrated, 3,000 loop records (1.8 MB), one with an encrypted `detail` |
| Backup (`php artisan memory:backup-database`) | 0.11 s, written to `storage/backups/memory-YYYY-MM-DD.sqlite` through SQLite's online backup API |
| Restore (copy the backup over the database file, no `-wal`/`-shm` left behind) | 0.01 s |
| Integrity | `pragma integrity_check` returned `ok`; 3,000 of 3,000 records present |
| Encrypted column, same `APP_KEY` | read back correctly |
| Encrypted column, a different `APP_KEY` | `DecryptException`: the content cannot be read |

## What the drill shows

- A restore is a file copy, and a backup is consistent while the app is writing.
- **The backup is useless without the application key.** The encrypted columns can be read only with the `APP_KEY` the data was written under, so
  the key has to be backed up separately from the database (a password manager or sealed escrow the owner controls), and never in the same place as the
  backup file. A restore onto a host with a different key gives an intact database whose encrypted fields cannot be opened.
- The local nightly backup sits next to the live file and the key on the same host, so it protects against a bad migration or deletion, not against
  losing the host. An off-host copy comes from InfoDot's `backups.yml` (`memory` is auto-discovered); that copy has not been verified from here.

## To repeat it on the host

1. Stop writes (maintenance mode), then copy the newest file in `storage/backups` over `database/database.sqlite` and delete any `database.sqlite-wal` and `database.sqlite-shm`.
2. Bring the app back up and open a knowledge page: it should show records with readable text.
3. If the page shows records with empty or failing text, the key is not the key the data was written under.
