# php-db-backup-cli

A backup script for a MySQL database that refuses to call itself successful until the dump it just wrote would actually restore.

## The problem

Every shop has a cron job that runs `mysqldump | gzip > backup.sql.gz` and mails itself the output. It works for months, then one night the database is too big, or the disk fills, or MySQL restarts mid-dump, and the file on disk is a half-written stream that gzips just fine. Nobody finds out until the day someone tries to restore it, which is the worst possible day to find out.

The failure that matters is not "the backup did not run". It is "the backup ran, reported success, and is not restorable". So this tool treats a dump as unproven until it has been read back, checked for the completion marker that `mysqldump` writes at the very end, and checked for at least one table definition. If any of that fails, the run exits non-zero and the file is not kept.

![A backup run, then verifying every file on disk](docs/screenshots/01-run.png)

## What it does

- Dumps MySQL with `mysqldump` using the flags that make a dump restorable: one transaction, no table locks, routines and triggers included.
- Compresses to `.sql.gz`, writes a `sha256` sidecar in the format `sha256sum -c` reads, and appends a line to `manifest.jsonl`.
- Verifies the file it just wrote: gzip stream intact, at least one `CREATE TABLE`, and the `-- Dump completed` marker present. A dump that stopped early fails here, before it is kept.
- Rotates: keeps the last N daily backups and the newest backup of each of the last N weeks, deleting the rest.
- Uploads to S3-compatible storage with a hand-rolled Signature Version 4 request, sending the payload hash so a truncated upload is rejected by the server instead of landing as a short object.
- Runs as one command with no dependencies: PHP 8 and zlib, nothing from composer.

## Requirements

- PHP 8.0 or newer with `zlib` and `proc_open` enabled.
- `mysqldump` on the box, or any command that writes SQL to stdout (`--dump-command`).
- Optional: an S3-compatible bucket (AWS, Cloudflare R2, Backblaze B2, MinIO).

## Run it

```bash
export BACKUP_DATABASE=shop
export BACKUP_USER=backup
export BACKUP_PASSWORD='...'      # or --password; it is never put on the command line
export BACKUP_DIR=/var/backups/mysql

php bin/dbbackup run
```

Real output from a local run:

```
Dumping shop to backups/shop-20261207T053021Z.sql.gz
  raw dump: 832 B
  compressed: 316 B
  verified: 5 tables
  sha256: ac70b2b1d536cb758cc8929305f5f83473085cae53f1056979387a361066a1a3
  rotated: kept 1, deleted 0
```

Verifying everything on disk is a separate command, and the one worth putting in a second cron entry:

```
ok    shop-20261207T053021Z.sql.gz (5 tables, 316 B)
ok    shop-20261206T053021Z.sql.gz (5 tables, 316 B)
ok    shop-20261205T053021Z.sql.gz (5 tables, 316 B)
...
13 checked, 0 failed
```

## Options

| Flag | Environment | Default | Meaning |
| --- | --- | --- | --- |
| `--dir` | `BACKUP_DIR` | `backups` | Where backups live |
| `--database` | `BACKUP_DATABASE` | none, required | Database to dump |
| `--host` `--port` `--user` | `BACKUP_HOST` `BACKUP_PORT` `BACKUP_USER` | `127.0.0.1` `3306` | MySQL connection |
| `--password` | `BACKUP_PASSWORD` | empty | Passed to the dump through `MYSQL_PWD` |
| `--keep-daily` | `BACKUP_KEEP_DAILY` | `7` | Daily copies to keep |
| `--keep-weekly` | `BACKUP_KEEP_WEEKLY` | `4` | Weekly copies to keep |
| `--dump-command` | | `mysqldump ...` | Replace the dump entirely |
| `--s3-*` | `S3_ENDPOINT` `S3_REGION` `S3_BUCKET` `S3_KEY` `S3_SECRET` `S3_PREFIX` | AWS, `us-east-1` | Storage target |
| `--upload` / `--no-upload` | | upload when configured | Force or skip the upload |
| `--dry-run` | | off | Do everything except upload and delete |

Exit codes: `0` success, `1` a backup failed or verified badly, `2` bad usage.

A cron entry that keeps a week of dailies, four weeklies and pushes off the box:

```
15 3 * * * cd /srv/shop && php bin/dbbackup run --upload >> /var/log/dbbackup.log 2>&1
```

## Stack

| Piece | Choice |
| --- | --- |
| Language | PHP 8.0, no composer dependencies |
| Dump | `mysqldump`, replaceable with `--dump-command` |
| Compression | `zlib` streams, 1 MB chunks |
| Upload | Hand-rolled SigV4 `PUT`, no AWS SDK |
| Tests | One plain PHP file, run with `php tests/run.php` |

## Tests

```bash
php tests/run.php
```

Last run: 100 checks, 0 failed.

The suite covers the four things that actually break a backup job:

- **Verification** against a good dump, an empty file, a dump with no completion marker, a dump with no tables, a gzip stream cut in half, and a dump large enough to span several read chunks (the marker lives in the last chunk, not the first).
- **Retention** over 30 days of daily backups, four backups a day, a sparse week with a single backup, a zero limit, and a directory containing files that are not backups.
- **Signing**: the key derivation is checked against the value published in the AWS Signature Version 4 documentation, plus determinism and canonical query/URI handling.
- **The command line end to end**, using `--dump-command` as the seam: a good run, a dump command that exits non-zero, a dump that stops early, retention after a run, `--dry-run`, and the usage errors.

The retention checks are the ones worth reading: they pin down that the daily limit counts files rather than days, that the weekly pass only adds the weeks the dailies do not already cover, and that the newest backup is never in the delete list. The verifier's multi-chunk check exists because the completion marker sits at the end of the file, so a verifier that only looks at the first read chunk passes a truncated dump.

## Layout

```
bin/dbbackup        entry point
src/Dumper.php      builds and runs the dump command
src/Archive.php     file names, gzip, checksums, manifest
src/Verifier.php    is this dump restorable
src/Rotator.php     daily and weekly retention
src/S3.php          SigV4 signing and a single PUT
src/Cli.php         run, verify, list, rotate
tests/run.php       the whole suite
```

## Decisions worth reading about

**The backup is not done until it has been read back.** Compressing a stream proves nothing about its contents. The verifier reopens the gzip, counts `CREATE TABLE` statements and looks for the completion marker `mysqldump` writes after the last table. A dump killed halfway has tables but no marker, which is exactly the case that would otherwise be kept as a good backup.

**Retention keeps a set, not a queue.** The naive version keeps the newest N files, which means a shop that backs up hourly has seven hours of history and no weeklies. This one runs two passes, newest first: the last N files, then the newest file in each of the last N ISO weeks, and keeps the union. A week that only has one backup keeps that one, and the newest backup is never deleted.

**The password goes through the environment.** `--password=hunter2` is visible in `ps` to every user on the box for as long as the dump runs. `Dumper` passes the password as `MYSQL_PWD` in the child process environment and puts `--password="$MYSQL_PWD"` on the command line, so the secret never appears in a process listing.

**No AWS SDK.** This needs one request. The SDK is a dependency tree, a credentials file format and a version churn that a cron job should not have to care about. SigV4 is a few hundred lines of HMAC and canonicalisation, and it is tested against the published derivation value. The trade-off is that only `PUT` is implemented: no multipart upload, so a single backup over 5 GB is not supported. That is the one limit worth knowing before pointing this at a large database.

**`--dump-command` is a seam, not a test hook.** It exists so the tests can run without MySQL, and it also means `mariadb-dump`, `Percona XtraBackup --stream=sql` or a wrapper that adds a `--where` clause can be dropped in without touching the tool.

**The checksum sidecar is in `sha256sum` format.** A restore is a bad time to need a custom tool. The `.sha256` file and `manifest.jsonl` are readable by `sha256sum -c` and `jq`, so the file can be checked on a machine that has never seen this code.

## Notes and limits

- Single database per run. Multiple databases are multiple cron entries.
- No multipart upload: single `PUT`, so keep individual backups under 5 GB.
- The dump runs with `--single-transaction`, which is right for InnoDB. MyISAM tables are not covered by that transaction and can be inconsistent.
- The upload is retried zero times. A failed upload fails the run, so cron's mail tells you; there is no queue.
- `verify` reads the whole file to check the gzip stream, so a weekly `verify --all` on a large archive is I/O heavy by design.

## License

MIT. See [LICENSE](LICENSE).
