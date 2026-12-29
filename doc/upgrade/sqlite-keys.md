# SQLite: tables that prevent editing

Three tables hold several versions of a row and are declared with the key `(id, version)`: `ezcontentclass`,
`ezcontentclass_attribute` and `ezcontentobject_attribute`. In existing SQLite databases they can have two faults:

- **The key is `(id)`.** Installations with a kernel up to 1.3.49 can have it. Content and content types can be created, but
  editing them fails with `UNIQUE constraint failed: ezcontentobject_attribute.id`. The kernel rejects such an edit
  completely, and no data is lost. Exponential does the same since 2026-10-24. An older Exponential, up to and including
  6.0.14, replaced the stored row instead: an edit in its administration could overwrite the fields of the published
  version. The repair below stops that, but it cannot bring back replaced rows. If content is missing, look for it in a
  backup from before the edit.
- **The `id` is mandatory.** This matters if Exponential up to 6.0.14 uses the same database. It stores a row first and
  numbers it right after that, as its own schema allows, and cannot create content and classes then.

New installations have neither. MySQL, MariaDB and PostgreSQL are not affected.

## Check

    php bin/console exponential:sqlite:repair-keys

The command lists the tables that have one of the faults. It changes nothing.

## Repair

    php bin/console exponential:sqlite:repair-keys --apply

1. The command keeps all other programs from writing. They wait; on a big database choose a quiet hour.
2. It writes a copy of the database next to it, named `<database>.before-key-repair-<date>-<time>`, and compares every row
   of the copy with the database. `--copy=<file>` names another place. An existing file is never overwritten.
3. It rebuilds the tables in one transaction. Columns, indexes, triggers and rows stay the same.
   Only the key and the mandatory `id` change.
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

## For developers: how rows are numbered

SQLite numbers rows itself only if the id is the whole key. For the three tables the kernel takes the id from the clock of
the system (`hrtime()`, nanoseconds since the start of the computer), see `SharedGateway\DatabasePlatform\SqliteGateway`.
Ids of deleted rows are practically never used again, and two processes that write one after the other get different ids.
Two limits follow:

- The clock starts again with the computer. A new id can then in theory meet one that exists. This is extremely unlikely, as
  it needs the same nanosecond, but nothing prevents it.
- About 104 days after the start of the computer the ids become greater than 2^53. PHP and SQLite handle them, but JavaScript
  can no longer represent each of them exactly. Pass such ids to JavaScript as text, not as numbers.
