# Migration guide

How schema change works in Vira CRM, and the one rule that matters more than the
rest: **a migration that has run on production never changes again.**

---

## 1. The rules

1. **Migrations are append-only.** Once a migration file has run against a
   database that holds real data, its contents are frozen. To change a column,
   add a new migration.
2. **Never edit the database by hand.** If you must, you have already lost
   auditability for that change; take a backup first and record what you did
   outside the system.
3. **Some migrations are gated.** See §4. A gated migration will refuse to run —
   by design — until a recorded authorization exists. That refusal is not a bug.
4. **Back up before every upgrade.** See `BACKUP_RESTORE_GUIDE_FA.md`.

---

## 2. What runs, and in what order

Migrations live in `database/migrations/` and run in filename order. Laravel
records each in the `migrations` table, so a migration runs **once per database**.

**On a real host (MySQL), use Artisan:**

```sh
php artisan migrate --pretend     # print the SQL, run nothing
php artisan migrate --force       # apply (--force is required outside local)
php artisan migrate:status        # what has and has not run
```

**In this repository's development/test environment there is no artisan server,
so a small SQLite runner exists:**

```sh
php tools/migrate.php --fresh                 # drop and rebuild — DISPOSABLE ONLY
php tools/migrate.php                         # apply what is pending
php tools/migrate.php --db=/tmp/x.sqlite      # target another database
```

`tools/migrate.php` is a **development tool**. It drives the real Schema builder
against SQLite so the 59-class suite has a database. It is not the deployment
path and it does not talk to MySQL.

### About the gate in §4, honestly

`MigrationGate` and `MigrationPolicy` are enforced by the application's own code
paths — the installer, the test-database builders, and the flow harness — not by
a middleware wrapped around `artisan migrate`. **`php artisan migrate` will not
consult the gate.** That is a real gap and it is recorded as such: the guard
protects the paths that exist, and the deployment procedure in §5 is what
protects production. If you run `artisan migrate` without reading §4 first, the
gate will not stop you; the owner decision will have been violated regardless of
what the software did.

---

## 3. The guards

| guard | what it prevents |
|---|---|
| `MigrationPreflight` | running against a database the app is not configured for |
| `MigrationLock` | two deploys migrating at the same time |
| `MigrationGate` | a gated migration running without authorization |
| `MigrationAudit` | an unattributed schema change — every run is recorded |
| `LedgerIntegrityError` | a tampered grant ledger |

If one of these fires, read its message. They are written to be read, not to be
worked around.

---

## 4. Gated migrations — `customer_phones`

**This is the one that matters.** Owner decision **C-4** approves the
`customer_phones` *design* and **forbids its migration from running** without a
separate, recorded authorization.

`app/Support/Migrations/MigrationPolicy.php` is the single source of truth for
that rule. It exists because the rule used to live in four hand-maintained lists,
and on 2026-12-04 they drifted: a `preview-migrate` run applied
`create_customer_phones_table` to the real database because one of the four tools
did not know about it.

To authorize it, obtain the owner's decision in writing, record it in the
decision register, then add it to the policy with that record referenced. Do not
remove the gate to make a test pass.

---

## 5. Upgrade procedure

```sh
# 1. Back up, and prove the backup verifies before you need it.
php artisan vira:backup
php artisan vira:restore <container>.vbk1 --verify

# 2. Read what will change.
php artisan migrate:status
git log --oneline -20 -- database/migrations/

# 3. Run in staging first. Always.
php artisan migrate --force

# 4. Smoke test: log in, open the dashboard, open one customer, one project.

# 5. Then production, in a low-traffic window.
```

If step 3 fails, **stop**. Do not "fix and re-run" against production.

---

## 6. Rolling back

Laravel supports `migrate:rollback`. **This project treats rollback as a
disaster-recovery step, not a deployment step.**

Why: a rollback that drops a column drops the data in it. If a migration has
been live for an hour and users have entered data, rolling back silently destroys
that data.

The correct recovery is:

1. Restore the pre-upgrade backup (§ `BACKUP_RESTORE_GUIDE_FA.md`)
2. Fix forward with a new migration
3. Re-deploy

A rollback is acceptable only when the migration has run and **no data has been
written since**.

---

## 7. Writing a new migration

```php
// database/migrations/2026_12_01_000100_add_something_to_x.php

final class AddSomethingToX extends ViraMigration
{
    public function up(): void
    {
        // one logical change
    }

    public function down(): void
    {
        // the exact inverse, or a comment explaining why it cannot exist
    }
}
```

Extend `ViraMigration`, not Laravel's base class — it wires the audit.

Checklist:

- [ ] filename sorts after every existing migration
- [ ] `up()` is one logical change
- [ ] `down()` is really the inverse, or explains why it is not
- [ ] new columns are nullable, or have a default (a `NOT NULL` column with no
      default fails on a table with rows)
- [ ] indexes added in the same migration as the columns they cover
- [ ] no data manipulation in schema migrations; use a separate, named command
- [ ] runs on a **copy** of production-shaped data, not only on an empty database
- [ ] `php tools/migrate.php --fresh` still passes the full suite

---

## 8. On MySQL vs SQLite

The suite runs on SQLite for speed; production is MySQL 8. They differ in ways
that bite:

| | SQLite | MySQL 8 |
|---|---|---|
| `ALTER TABLE` | limited | full |
| dropping a column | recent versions only | fine |
| `UNIQUE` with NULLs | multiple NULLs allowed | multiple NULLs allowed |
| implicit type coercion | loose | stricter |
| `TEXT` indexing | fine | needs a prefix length |

**A migration that passes the SQLite suite is not thereby proven on MySQL.**
`tools/release/verify-mysql.mjs` is the check that matters, and it needs a MySQL
server.
