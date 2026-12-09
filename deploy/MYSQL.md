# MySQL quick fixes (server 6)

Two settings, one script: `deploy/server/mysql-tune.sh`. Prepared, **not run**.
The MySQL server is shared by production BMS and the other sites on server 6,
so whoever runs it should pick a quiet moment (no deploy running).

## What it changes

| Setting | Now | After | Why |
|---|---|---|---|
| `innodb_buffer_pool_size` | 128 MB (MySQL default) | 2 GB | MySQL keeps hot tables in this memory. 128 MB is far below the ~1.3 GB BMS database alone, so reports read from disk. The server has 15 GB RAM with ~4.6 GB free. |
| `binlog_expire_logs_seconds` | 30 days (default) | 7 days | MySQL logs every write (binary logs, ~60 GB in `/var/lib/mysql`). Mostly the cache table being rewritten all day. Nothing replicates from this server. |

Both are changed online (no restart, no downtime) and stored with
`SET PERSIST`, so they survive a MySQL restart.

## How to run it

```bash
# on server 6, as root, from a checkout of this branch (or copy the file over)
bash deploy/server/mysql-tune.sh check     # look only: current values, log size, free memory
bash deploy/server/mysql-tune.sh apply     # make the change (log: /var/log/bms-mysql-tune.log)
```

`apply` refuses to grow the buffer pool if less than (increase + 1 GB) of
memory is available, and does not purge anything if a replica is connected.
Other sizes: `BUFFER_POOL_MB=3072 KEEP_DAYS=3 bash deploy/server/mysql-tune.sh apply`.

Before running: if the hosting company uses binary logs for point-in-time
backups, keep `KEEP_DAYS` at least as long as the gap between full backups.

## How to check it worked

- `bash deploy/server/mysql-tune.sh check` shows 2048 MB, retention 604800,
  and the binary logs down to a few GB.
- `df -h /var/lib/mysql` shows ~55 GB more free.
- After a day, the buffer pool hit rate shown by `check` should be above 99 %.

## How to undo

```bash
bash deploy/server/mysql-tune.sh undo
```

Puts both settings back to MySQL's defaults (128 MB, 30 days). Purged logs
cannot be restored.

## Later (needs a restart, so not in the script)

If nothing ever replicates or restores from binary logs, they can be switched
off entirely with `disable_log_bin` in `/etc/mysql/mysql.conf.d/` and a MySQL
restart. Moving the cache to Valkey (step 6) already removes most of the writes.
