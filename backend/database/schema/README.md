# Database schema

Migrations are the authoritative schema, including tables, foreign keys, indexes, views, triggers, a stored function and a stored procedure. Apply with `php artisan migrate`; never use `migrate:fresh` on company data.

`installment365.sql` is a structure-only snapshot of the locally verified MariaDB schema for review or an empty scratch database. It contains no company records or credentials. Routine/trigger definers use CURRENT_USER. Migration bookkeeping is not exported: do not import this snapshot and then run all migrations on the same database. Normal application setup uses migrations.

SQLite tests exercise the same tables, views and append-only guards. MySQL-specific routines are exercised by the dedicated MariaDB test suite. Compatibility has not yet been verified on a separate MySQL 8 server.
