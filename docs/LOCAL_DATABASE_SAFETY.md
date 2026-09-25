# Local Database Safety

`backend/database/database.sqlite` is developer data and must never be used as the target of destructive migration validation.

Do not run these commands against the normal local database:

- `php artisan migrate:fresh`
- `php artisan db:wipe`
- destructive rollback/reset workflows

Use PHPUnit's configured `DB_DATABASE=:memory:` environment or a uniquely named temporary SQLite file instead. For a safe additive migration check:

```powershell
$env:DB_DATABASE = 'D:\Orderpilot-dashboard\orderpilot-new\backend\database\migration-check.sqlite'
php artisan migrate --database=sqlite --force
```

Before any local recovery or schema work, copy the current database to `backend/database/backups/` with a timestamped filename. Validate a restored dump in a separate temporary database, run normal `php artisan migrate`, verify the records and latest migration, and only then replace `database.sqlite`.

SQLite databases, SQL dumps, and recovery backups are local/private artifacts and must not be committed.
