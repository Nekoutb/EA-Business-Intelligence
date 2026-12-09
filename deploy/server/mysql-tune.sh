#!/usr/bin/env bash
# MySQL quick fixes for server 6 (shared by production BMS and ~15 other sites).
#
#   mysql-tune.sh            same as "check": shows the current state, changes nothing
#   mysql-tune.sh check
#   mysql-tune.sh apply      raise the buffer pool, set a 7-day binary-log retention,
#                            purge binary logs older than that
#   mysql-tune.sh undo       put both settings back to MySQL's defaults
#
# Tunables (environment variables):
#   BUFFER_POOL_MB=2048      target innodb_buffer_pool_size
#   KEEP_DAYS=7              binary logs kept (binlog_expire_logs_seconds)
#
# Run as root on the server. Every change is online: no MySQL restart, no
# downtime. Settings are stored with SET PERSIST (mysqld-auto.cnf), so they
# survive a restart and are removed again by "undo" (RESET PERSIST).
set -euo pipefail

MODE="${1:-check}"
BUFFER_POOL_MB="${BUFFER_POOL_MB:-2048}"
KEEP_DAYS="${KEEP_DAYS:-7}"
LOG=/var/log/bms-mysql-tune.log
q()  { mysql -u root -N -B -e "$1"; }
say() { printf '\n==> %s\n' "$*"; }

[ "$(id -u)" = 0 ] || { echo "Run as root." >&2; exit 1; }
command -v mysql >/dev/null || { echo "mysql client not found." >&2; exit 1; }

VERSION="$(q 'SELECT VERSION()')"
case "$VERSION" in
  *MariaDB*) echo "This is MariaDB ($VERSION): SET PERSIST is not available. Use the manual steps in deploy/MYSQL.md." >&2; exit 1 ;;
esac

state() {
  say "MySQL $VERSION"
  q "SHOW VARIABLES WHERE Variable_name IN ('innodb_buffer_pool_size','log_bin','binlog_expire_logs_seconds','server_id')" \
    | awk '{ if ($1=="innodb_buffer_pool_size") printf "%-28s %s (%d MB)\n",$1,$2,$2/1048576; else printf "%-28s %s\n",$1,$2 }'
  if [ "$(q "SELECT @@log_bin")" = 1 ]; then
    q "SHOW BINARY LOGS" | awk '{n++; s+=$2} END {printf "binary logs                  %d files, %.1f GB\n", n, s/1073741824}'
  fi
  local hit
  hit="$(q "SELECT ROUND(100 - 100 * (SELECT VARIABLE_VALUE FROM performance_schema.global_status WHERE VARIABLE_NAME='Innodb_buffer_pool_reads') / GREATEST(1,(SELECT VARIABLE_VALUE FROM performance_schema.global_status WHERE VARIABLE_NAME='Innodb_buffer_pool_read_requests')), 2)")"
  echo "buffer pool hit rate         $hit %"
  echo "memory available             $(awk '/MemAvailable/ {printf "%d MB", $2/1024}' /proc/meminfo)"
  echo "disk free under /var/lib/mysql  $(df -h --output=avail /var/lib/mysql | tail -1 | tr -d ' ')"
}

replicas() {
  # A replica still reading old binary logs must not lose them.
  local n
  n="$( (q "SHOW REPLICAS" 2>/dev/null || q "SHOW SLAVE HOSTS" 2>/dev/null) | wc -l)"
  echo "$n"
}

case "$MODE" in
  check)
    state
    echo "replicas connected           $(replicas)"
    echo
    echo "Nothing was changed. Run '$0 apply' to make the changes."
    ;;

  apply)
    exec > >(tee -a "$LOG") 2>&1
    echo "---- $(date -u '+%F %T') apply (pool ${BUFFER_POOL_MB} MB, keep ${KEEP_DAYS} days)"
    state

    say "Buffer pool -> ${BUFFER_POOL_MB} MB"
    cur_mb=$(( $(q "SELECT @@innodb_buffer_pool_size") / 1048576 ))
    avail_mb=$(awk '/MemAvailable/ {print int($2/1024)}' /proc/meminfo)
    need=$(( BUFFER_POOL_MB - cur_mb ))
    if [ "$need" -le 0 ]; then
      echo "Already ${cur_mb} MB, nothing to do."
    elif [ "$avail_mb" -lt $(( need + 1024 )) ]; then
      echo "Refused: only ${avail_mb} MB available, the increase needs ${need} MB plus 1 GB headroom." >&2
      exit 1
    else
      # Online resize (MySQL 5.7.5+). MySQL rounds to a multiple of
      # chunk size x instances; the resize runs in the background.
      q "SET PERSIST innodb_buffer_pool_size = $(( BUFFER_POOL_MB * 1048576 ))"
      for _ in $(seq 1 60); do
        s="$(q "SHOW STATUS LIKE 'Innodb_buffer_pool_resize_status'" | cut -f2-)"
        case "$s" in *"Completed"*|"") break ;; esac
        sleep 2
      done
      echo "Resize status: ${s:-done}"
    fi

    if [ "$(q "SELECT @@log_bin")" = 1 ]; then
      say "Binary logs: keep ${KEEP_DAYS} days"
      if [ "$(replicas)" -gt 0 ]; then
        echo "A replica is connected: retention is set, but old logs are NOT purged here." >&2
        echo "Check how far the replica has read (SHOW REPLICA STATUS on it) and purge up to that file by hand." >&2
        q "SET PERSIST binlog_expire_logs_seconds = $(( KEEP_DAYS * 86400 ))"
      else
        q "SET PERSIST binlog_expire_logs_seconds = $(( KEEP_DAYS * 86400 ))"
        # PURGE never removes the log MySQL is writing, and only removes
        # files listed in the index, oldest first.
        q "PURGE BINARY LOGS BEFORE NOW() - INTERVAL ${KEEP_DAYS} DAY"
        echo "Purged binary logs older than ${KEEP_DAYS} days."
      fi
    else
      echo "Binary logging is off: nothing to purge."
    fi

    state
    echo "---- done. Undo with: $0 undo"
    ;;

  undo)
    exec > >(tee -a "$LOG") 2>&1
    echo "---- $(date -u '+%F %T') undo"
    q "RESET PERSIST IF EXISTS innodb_buffer_pool_size"
    q "SET GLOBAL innodb_buffer_pool_size = 134217728"
    q "RESET PERSIST IF EXISTS binlog_expire_logs_seconds"
    q "SET GLOBAL binlog_expire_logs_seconds = 2592000"
    echo "Buffer pool back to 128 MB, binary-log retention back to MySQL's default (30 days)."
    echo "Purged binary logs cannot be brought back (they are only needed for replication or point-in-time restore)."
    state
    ;;

  *) echo "Usage: $0 [check|apply|undo]" >&2; exit 2 ;;
esac
