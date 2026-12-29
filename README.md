# Symfony Doctrine Safe Migrations — Expand, Backfill, Contract

Splitting a column in production is not one migration. It is a sequence of
deploys where old and new code have to agree on the schema at every step.

This project splits `customer.full_name` into `first_name` + `last_name`
using the expand-contract pattern with real Doctrine Migrations, a batched
idempotent backfill, dual-write, a consistency check, a guarded contract
migration and a rollback that is actually tested.

## The three stages

| Stage | Migration | What happens |
| --- | --- | --- |
| Baseline | `Version20260101000001` | Legacy table: `id`, `full_name`, `email` (unique). |
| **Expand** | `Version20260101000002` | Adds **nullable** `first_name` / `last_name` + index. Additive only, so old code keeps working. No data moves here. |
| Backfill + dual-write | *(not a migration)* | `app:backfill-names` moves data in small batches; new writes fill **both** shapes, so old and new readers stay correct. |
| **Contract** | `Version20260101000003` | Drops `full_name`. Its `preUp` guard **aborts** if any row is still pending, so it can never silently destroy unmigrated names. Ship it with code that no longer reads `full_name`. |

Rollbacks are first-class: rolling back contract re-adds `full_name` and
rebuilds it from `first_name` + `last_name`; rolling back expand drops the
split columns with the legacy column untouched. Both directions are covered
by the functional tests, running the real `doctrine:migrations:migrate`
console commands up and down against a real database file.

## Why the backfill is not inside the migration

- **Batches**: `--batch=100` touches a bounded number of rows per
  transaction, so a big table does not take one giant lock.
- **Idempotent**: only rows with `first_name IS NULL` are selected.
  Re-running after a crash (or by accident) is a no-op for migrated rows.
- **Observable**: `app:verify-names` reports total / migrated / pending /
  mismatches and exits non-zero on any mismatch, so it can gate a deploy.
- **Dual-write window**: while the backfill runs, `CustomerStore` detects
  the current schema stage and writes every representation that exists.

## Run it

```bash
cp .env.example .env
composer install

# 1) Expand (baseline + nullable split columns)
php bin/console doctrine:migrations:migrate 'DoctrineMigrations\Version20260101000002' --no-interaction

# 2) Demo data: 12 legacy-shaped customers, split columns pending
php bin/console app:seed-demo
php bin/console app:verify-names
# stage=expand total=12 migrated=0 pending=12 checked=0 mismatches=0

# 3) Backfill in batches (try --max-batches=1 to watch it progress)
php bin/console app:backfill-names --batch=5
php bin/console app:verify-names
# stage=expand total=12 migrated=12 pending=0 checked=12 mismatches=0

# 4) Contract — refuses to run while anything is pending
php bin/console doctrine:migrations:migrate --no-interaction

# Rollback of contract: full_name is rebuilt from the split columns
php bin/console doctrine:migrations:migrate 'DoctrineMigrations\Version20260101000002' --no-interaction

# Tests (12 tests, 79 assertions)
php vendor/bin/phpunit
```

## Web UI + API

`php -S 127.0.0.1:8107 -t public` serves a dashboard over the real
backend: current stage, migrated / pending / mismatch counts, the customer
rows in both shapes, and buttons that run the backfill batch, the
consistency check, a dual-write insert, the contract migration and its
rollback.

| Endpoint | Purpose |
| --- | --- |
| `GET /api/status` | Stage, columns, counts, `readyToContract`, rows |
| `GET /api/verify` | Consistency check result + counts |
| `POST /api/backfill` `{batchSize}` | One idempotent backfill batch |
| `POST /api/customers` `{fullName, email}` | Create with dual-write (201 / 409 / 422) |
| `POST /api/contract` | Apply contract migration (409 until ready) |
| `POST /api/rollback` | Roll contract back to the expand stage |
| `POST /api/reset` | Demo reset: back to expand with 12 pending rows |

## Design notes

- `CustomerStore` uses Doctrine DBAL and introspects the schema to detect
  the stage (`legacy` / `expand` / `contracted`), because during an
  expand-contract rollout the same code must survive all three schemas.
  There is deliberately no ORM entity mapped to a column that is about to
  be dropped.
- `NameSplitter` is a pure, unit-tested function: first word becomes
  `first_name`, the rest becomes `last_name`, whitespace is normalized,
  single names get an empty last name.
- The contract rollback builds the concatenation per platform
  (`CONCAT(...)` on MySQL, `||` on SQLite) instead of pretending SQL is
  portable.

## Honest limits

- **SQLite is what the tests run against.** The migrations are written to
  be MySQL-ready (Schema API, platform-aware concatenation, `VARCHAR`
  lengths), but they were not executed against a live MySQL server here.
  Real differences to expect: MySQL DDL causes implicit commits (a failed
  migration is not fully transactional), `ALTER TABLE ... ADD` behaviour
  and locking differ, and large-table `DROP COLUMN` may need an online
  schema change tool (gh-ost / pt-online-schema-change) instead of a plain
  migration.
- Name splitting is a heuristic. "Ana Beatriz Souza" becomes
  `Ana` + `Beatriz Souza`; real data needs a product decision, not just
  code.
- The contract rollback re-adds `full_name` as nullable (making it
  `NOT NULL` again portably needs a second step per platform) and the
  column comes back at the end of the table, not in its original position.
- The demo endpoints (`/api/reset`, `/api/contract`, `/api/rollback`) are
  unauthenticated on purpose for the demo. Never expose migration triggers
  like this in production; run migrations from the deploy pipeline.
- Dual-write here is synchronous in one insert. Systems with multiple
  writers need every writer upgraded before the contract step, which is a
  rollout coordination problem this demo does not solve.
