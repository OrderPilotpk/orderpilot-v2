# Backup and restore drill

Two parts: a **local drill** (script, runs in minutes, no cloud) and the **real drill** the owner must run on the production
database before launch (manual, steps below). The local drill proves the tooling and the data model restore cleanly. Only the real
drill proves that production can be recovered.

## 1. The local drill

```
cd backend
bash scripts/backup-restore-drill.sh
```

Needs Docker and the repository's `vendor/` (dev dependencies included). It reuses `scripts/disposable-pg-test.sh --exec`, so it
only ever talks to a throw-away `pgvector/pgvector:pg16` container bound to `127.0.0.1` on a random port in 55000-55999. It never
reads database settings from `.env`, and inside the container it re-checks that the environment is the disposable one: app env,
host, database name, user, port range, the container name prefix and the per-run token stored in the database comment. Any
mismatch aborts with exit code 2. The container is removed on exit.

Steps it performs:

1. The runner migrates the empty database (all 109 migrations).
2. `scripts/backup-restore-drill-seed.php` seeds three restaurants with owners/managers/operators, menu, customers, conversations,
   messages, orders with items, billing entries, statements, a verified and a pending wallet top-up, and real wallet movement
   (credit, settled commission, released hold, open hold, refunded commission).
3. A baseline is taken: for every table in `public` the row count and an md5 of the sorted text of all its rows, plus readable
   money totals (wallet balance and reserved, ledger sum, verified top-ups, order totals, billing-entry fees, index and constraint
   count).
4. `pg_dump --format=custom` runs inside the container (timed).
5. A second, empty database is created in the same container and `pg_restore --exit-on-error` restores into it (timed).
6. The same baseline is taken on the restored database and compared table by table.
7. Self-test: the restored copy is changed by 1 paisa and the comparison must notice; if it does not, the drill fails.

Exit code 0 is printed as `RESULT: PASS`; any mismatch prints `RESULT: FAIL` and exits 1.

### Result of the run on 2026-11-24 (Windows 11, Docker Desktop, PostgreSQL 16.15)

```
== Drill target: container op-disposable-pg-4384 on 127.0.0.1:55246 (token verified), PostgreSQL 16.15 (Debian 16.15-1.pgdg12+2)
== 1. Seeding a realistic dataset into orderpilot_concurrency_test
seeded 3 businesses, 27 wallet ledger rows
== 2. Baseline of orderpilot_concurrency_test
   97 tables fingerprinted, 29 of them hold rows
== 3. Backup: pg_dump --format=custom inside the container
   backup took 0.94s, 347305 bytes
== 4. Restore: a second, EMPTY database in the same container, then pg_restore
   restore took 3.53s
== 5. Comparison, table by table
   table                                              source   restored  checksum
   business_ai_billing_statements                          3          3  match
   business_billing_statements                             3          3  match
   business_members                                        9          9  match
   business_wallets                                        3          3  match
   businesses                                              3          3  match
   commercial_billing_platform_settings                    1          1  match
   commercial_payments                                     3          3  match
   conversations                                           3          3  match
   customers                                               3          3  match
   kitchen_stations                                        3          3  match
   knowledge_faqs                                          3          3  match
   knowledge_sources                                       3          3  match
   menu_categories                                         3          3  match
   menu_deals                                              3          3  match
   menu_flyers                                             3          3  match
   menu_items                                              6          6  match
   messages                                                3          3  match
   migrations                                            109        109  match
   order_billing_entries                                   3          3  match
   restaurant_order_change_requests                        3          3  match
   restaurant_order_items                                  3          3  match
   restaurant_orders                                       6          6  match
   restaurant_table_service_requests                       3          3  match
   restaurant_table_sessions                               3          3  match
   system_settings                                         1          1  match
   users                                                  12         12  match
   wallet_reservations                                    12         12  match
   wallet_topups                                           6          6  match
   wallet_transactions                                    27         27  match
   29 tables with data match, 68 empty tables match

   key totals                                               source         restored
   billing entry fees (paisa)                                  900              900  match
   businesses                                                    3                3  match
   customers                                                     3                3  match
   ledger rows                                                  27               27  match
   ledger sum of balance deltas                             277500           277500  match
   messages                                                      3                3  match
   order totals (PKR)                                      1800.00          1800.00  match
   orders                                                        6                6  match
   schema objects (indexes+constraints)                        635              635  match
   users                                                        12               12  match
   verified top-ups (paisa)                                 300000           300000  match
   wallet balance (paisa)                                   277500           277500  match
   wallet reserved (paisa)                                   13500            13500  match

== 6. Self-test of the comparison: change one wallet balance in the RESTORED copy by 1 paisa
   comparison self-test: PASS (the 1 paisa change was detected)

================ BACKUP / RESTORE DRILL RESULT ================
backup  (pg_dump -Fc)   : 0.94s  (347305 bytes)
restore (pg_restore)    : 3.53s
tables compared         : 97 (29 with data)
mismatches              : 0
RESULT: PASS
```

### What the local drill proves

- The schema (97 tables, 635 indexes and constraints, the `vector` extension) can be dumped in custom format and restored from
  scratch with `--exit-on-error` and no errors.
- Every row of every table, including money tables and jsonb/uuid/timestamp columns, comes back byte-for-byte as text.
- The money totals (wallet balances, ledger, top-ups, order totals, commissions) are identical after the restore.
- The comparison can actually detect a 1 paisa difference (self-test), so a PASS is not vacuous.

### What it does NOT prove

| Not proven | Why it matters |
|---|---|
| The real production backup exists, is recent and is restorable | The drill dumps its own seeded data. It says nothing about the RDS automated backups or manual snapshots. |
| RDS snapshots and automated-backup retention | Retention days, encryption, snapshot schedule and snapshot sharing are AWS settings the script cannot see. |
| Point-in-time recovery (PITR) | Needs WAL archiving and the RDS "restore to point in time" path; the drill restores a single logical dump. |
| Cross-region or cross-account recovery | No second region or account is involved; a regional outage is not simulated. |
| Restore time at production size | 350 KB restores in 3.5 s. Production restore time depends on data volume, instance class, storage throughput and (for snapshots) lazy-loading of blocks. |
| Application recovery | DNS, secrets, Redis/queues, WhatsApp gateway sessions, uploaded files (receipts, proofs, logos in object storage) and `.env` are not part of a database dump. |
| Logical dump vs physical snapshot differences | The drill uses `pg_dump`; production recovery will normally use an RDS snapshot (physical). Extensions, parameter groups and roles behave differently. |
| Data drift, partial writes, corruption at the source | A restore reproduces whatever was in the backup, including a bad state. |
| Operator procedure and timing under pressure | Nobody has rehearsed it. |

## 2. The real drill (owner, on the production database)

Do this in a quiet period, with AWS access and a person who can read the output. It never needs to touch the live database
except to take (or select) a snapshot. Restore into a **new** instance; never restore over production.

1. **Pick the backup.** In the RDS console, open the production instance, Maintenance & backups. Note the automated backup
   retention period and the latest restorable time. Take a manual snapshot now (name it `drill-YYYYMMDD`) and also select the most
   recent automated snapshot; the drill uses the manual one. Record the snapshot id, its size and its creation time.
2. **Restore it into a new instance.** Actions, Restore snapshot. Use a new identifier such as `orderpilot-drill-YYYYMMDD`, the
   same engine version, a small class is fine, a **private subnet and a security group that only your staging network can reach**,
   no public access, same encryption key. Start a stopwatch when you click Restore. Record the time until the status is
   `Available` (this is the time to restore).
3. **Point a staging copy at it.** Do not use production credentials in staging. Create a read-only or throw-away user on the
   restored instance if needed, put its URL into a **staging** `DATABASE_URL` (or a local `psql`/Laravel session from a bastion), and
   never reuse the production `.env`. Make sure nothing that sends messages is enabled: set the WhatsApp gateway to a sandbox or
   keep the queue workers and scheduler **off** so no customer is contacted and no webhook runs against the copy.
4. **Run the checks.** From a machine that can reach the new instance, and for both the restored copy and (read-only) the live
   database, run the same queries and compare:
   - `SELECT count(*) FROM businesses, users, restaurant_orders, wallet_transactions, wallet_topups, order_billing_entries, messages, customers;` (one count per table)
   - `SELECT sum(balance_minor), sum(reserved_minor) FROM business_wallets;`
   - `SELECT sum(balance_delta_minor), count(*) FROM wallet_transactions;` The sum must equal the wallet balance total.
   - `SELECT sum(total) FROM restaurant_orders;`
   - `SELECT max(created_at) FROM wallet_transactions;`, `SELECT max(created_at) FROM restaurant_orders;` (how much recent data the snapshot lacks)
   - `SELECT migration FROM migrations ORDER BY id DESC LIMIT 1;` (same migration state)
   - Per-restaurant spot check: three restaurants of different sizes, wallet balance equals the sum of their ledger rows.
   - `php artisan tinker` on staging against the copy: `app(\App\Domain\CommercialBilling\Wallet\WalletService::class)->verifyIntegrity('<business id>')` returns `ok => true` for those restaurants.
   - Log in to the staging app as a test restaurant owner and open Wallet & Billing and Orders: they load and show the expected figures.
   (Small differences are expected only for data written after the snapshot; each must be explainable.)
5. **Measure.** Time to start the restore to `Available`; time to run the checks; total time from "decision to recover" to "app
   usable against the copy". Compare with what you are willing to promise (RTO) and with the data age at `max(created_at)` (RPO).
6. **Optionally test point-in-time recovery**: repeat steps 2 to 5 with "Restore to point in time" at a moment 10 to 15 minutes ago
   and confirm a row written 10 minutes ago is present and one written 5 minutes ago is not.
7. **Delete the drill instance.** Delete `orderpilot-drill-YYYYMMDD` without a final snapshot, remove its security group rule and
   any staging variables you set, and keep the manual snapshot only if you want to (it costs storage). Confirm in the console
   that the instance is gone. Write the date in the table below.

### Record of the real drill

| Item | Value |
|---|---|
| Date and person | |
| Source instance, engine version, region | |
| Backup used (snapshot id, type automated/manual, created at) | |
| Automated backup retention (days) and latest restorable time | |
| Restore started, `Available` at, **time to restore** | |
| New instance class / storage | |
| Network used for the copy (private subnet, security group) | |
| Messaging, queues and scheduler disabled on the copy (yes/no) | |
| Row counts live vs restored (list differences) | |
| Wallet balance total live vs restored | |
| Ledger sum equals wallet balance on the copy (yes/no) | |
| `verifyIntegrity` on sampled restaurants | |
| Newest order and newest ledger row in the copy (data age, RPO) | |
| Application login and key screens work against the copy (yes/no) | |
| Point-in-time restore tested (yes/no, target time, result) | |
| Total time from decision to usable app (RTO observed) | |
| Problems found and what was changed | |
| Instance deleted on (date, confirmed in console) | |
| Result | PASS / FAIL |

Repeat the real drill after any change of database engine version, instance class, backup settings or major schema work, and at
least every quarter.
