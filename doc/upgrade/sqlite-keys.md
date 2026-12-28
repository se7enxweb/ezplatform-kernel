# SQLite: tables that cannot hold several versions of a row

Installations on SQLite made with a kernel up to 1.3.49 can have a wrong key in three tables: `ezcontentclass`,
`ezcontentclass_attribute` and `ezcontentobject_attribute` are declared with the key `(id, version)`, but the
installation created them with the key `(id)`. Content and content types can then be created, but editing them fails with
`UNIQUE constraint failed: ezcontentobject_attribute.id`. No data is lost by this; failed edits were rejected completely.

New installations have the right keys. MySQL, MariaDB and PostgreSQL are not affected.

## Check

    php bin/console exponential:sqlite:repair-keys

The command lists the tables that have a wrong key. It changes nothing.

## Repair

    php bin/console exponential:sqlite:repair-keys --apply

1. The command keeps all other programs from writing. They wait; on a big database choose a quiet hour.
2. It writes a copy of the database next to it, named `<database>.before-key-repair-<date>-<time>`, and compares every row
   of the copy with the database. `--copy=<file>` names another place. An existing file is never overwritten.
3. It rebuilds the tables in one transaction. Columns, indexes, triggers and rows stay the same.
   Only the column `id` is no longer mandatory, as in Exponential's own schema: Exponential up to 6.0.14 stores a row first
   and numbers it right after that.
4. It compares the structure, the number of rows and the contents of every table with the state before, and runs SQLite's
   integrity check and foreign key check. If anything differs, or the computer loses power, the database stays as it was.

A second run finds nothing to repair. The database needs about twice its own size as free space for the time of the repair.
SQLite 3.27 or newer is needed.

The copy contains everything the database contains. Keep it until you have checked the site, and keep it as private as the
database itself.

## Go back to the copy

Stop the web server and all other programs that use the database. Move the present files aside, also those with `-wal` and
`-shm` at the end if there are any, then put the copy in place:

    mv data.db data.db.repaired
    mv data.db-wal data.db.repaired-wal
    mv data.db-shm data.db.repaired-shm
    cp data.db.before-key-repair-20270101-120000 data.db

The owner and the permissions of `data.db` must be the same as before.
