#!/usr/bin/env bash
# Fill dev with realistic data: replace dev's database with a copy of
# STAGING's (itself a neutralised copy of production), then neutralise it
# again and check.
#
#   bms-rebuild-dev.sh
#
# Run by .github/workflows/rebuild-dev.yml over SSH, as root.
#
# Production's database is never opened by this script: the source is
# bms_staging. To give dev newer data, first rebuild staging from
# production (Rebuild staging workflow), then run this again.
# Anything entered in dev since the last rebuild is lost.
set -euo pipefail

BASE="/var/www/eams-dev"
APP="$BASE/current/laravel-app"
ENV_FILE="$BASE/shared/.env"
STAGING_ENV="/var/www/eams-staging/shared/.env"
DOMAIN="dev-bms.cm-ea.com"
LOGINS="/root/bms-dev-logins.txt"

say() { printf '\n==> %s\n' "$*"; }
val() { grep -E "^$1=" "$2" | head -n1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }

# ---------------------------------------------------------------- guards
# Shares the dev deploy's lock: never a deploy and a rebuild at once.
exec 9>"/var/lock/bms-dev.lock"
flock -n 9 || { echo "A dev deploy or rebuild is running." >&2; exit 1; }

for c in php mysql mysqldump curl flock nice ionice; do
  command -v "$c" >/dev/null || { echo "Missing on server: $c" >&2; exit 1; }
done
[ -d "$APP" ] && [ -f "$ENV_FILE" ] || { echo "Dev is not deployed yet (push a dev/* branch first)." >&2; exit 1; }
[ -f "$STAGING_ENV" ] || { echo "Staging is not deployed, so there is no copy to take." >&2; exit 1; }

SRC_DB="$(val DB_DATABASE "$STAGING_ENV")"
DST_DB="$(val DB_DATABASE "$ENV_FILE")"
DST_USER="$(val DB_USERNAME "$ENV_FILE")"
[ "$SRC_DB" = "bms_staging" ] || { echo "Refused: staging's database is '$SRC_DB', expected bms_staging." >&2; exit 1; }
[ "$DST_DB" = "bms_dev" ]     || { echo "Refused: dev's database is '$DST_DB', expected bms_dev." >&2; exit 1; }

. "$(dirname "$0")/prod-guard.sh"
prod_guard_start

# ---------------------------------------------------------------- copy
say "Copy $SRC_DB (staging, read only) -> $DST_DB"
echo "Staging was last rebuilt from production: $(cat /var/www/eams-staging/shared/last-rebuild.txt 2>/dev/null || echo unknown)"
START=$(date +%s)
mysql -u root -e "DROP DATABASE IF EXISTS \`$DST_DB\`; CREATE DATABASE \`$DST_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u root -e "GRANT ALL PRIVILEGES ON \`$DST_DB\`.* TO '$DST_USER'@'localhost'; FLUSH PRIVILEGES;"
nice -n 19 ionice -c3 mysqldump -u root --single-transaction --quick \
    --routines --triggers --no-tablespaces --set-gtid-purged=OFF "$SRC_DB" \
  | nice -n 19 ionice -c3 mysql -u root "$DST_DB"
echo "Copied in $(( $(date +%s) - START )) s."

# ---------------------------------------------------------------- neutralise (again)
say "Neutralise the copy"
SECRET_RE='KEY|SECRET|PASSWORD|TOKEN'
mysql -u root "$DST_DB" <<SQL
UPDATE tenant_settings SET value = NULL, is_encrypted = 0
 WHERE UPPER(\`key\`) REGEXP '$SECRET_RE' OR is_encrypted = 1;
UPDATE global_settings SET value = NULL, is_encrypted = 0
 WHERE UPPER(\`key\`) REGEXP '$SECRET_RE' OR is_encrypted = 1;
UPDATE tenants SET data_location = 'shared', db_config = NULL
 WHERE data_location <> 'shared' OR db_config IS NOT NULL;
TRUNCATE TABLE sessions;
TRUNCATE TABLE cache;
TRUNCATE TABLE cache_locks;
TRUNCATE TABLE jobs;
TRUNCATE TABLE job_batches;
TRUNCATE TABLE failed_jobs;
TRUNCATE TABLE password_reset_tokens;
SQL

# ---------------------------------------------------------------- dev's code
say "Bring the copy up to dev's code"
cd "$APP"
php artisan migrate --force --no-interaction
touch "$LOGINS"; chmod 600 "$LOGINS"
ROTATED="$(BMS_LOGINS_FILE="$LOGINS" php artisan tinker --execute='
$n = 0;
foreach (["super@local", "owner@demo.local"] as $e) {
    $u = App\Models\User::where("email", $e)->first();
    if ($u && Illuminate\Support\Facades\Hash::check("changeme", $u->password)) {
        $p = Illuminate\Support\Str::password(20, symbols: false);
        $u->password = $p;
        $u->save();
        file_put_contents(getenv("BMS_LOGINS_FILE"), gmdate("c")." ".$e." ".$p.PHP_EOL, FILE_APPEND);
        $n++;
    }
}
echo "rotated=".$n;
' 2>/dev/null | grep -oE 'rotated=[0-9]+' || echo 'rotated=?')"
echo "Seeded demo accounts on 'changeme': $ROTATED (replaced; see $LOGINS)"
# Empties dev's Valkey cache, so no report from before the copy is shown.
php artisan cache:clear --no-interaction
chown -R www-data:www-data "$BASE/shared/storage"

# ---------------------------------------------------------------- checks
say "Neutralisation checks"
q() { mysql -u root -N "$DST_DB" -e "$1"; }
FAIL=0
check() { if [ "$2" = "$3" ]; then echo "  ok    $1"; else echo "  FAIL  $1 (got '$2', expected '$3')"; FAIL=1; fi; }
check "client secrets blank"     "$(q "SELECT COUNT(*) FROM tenant_settings WHERE (UPPER(\`key\`) REGEXP '$SECRET_RE' OR is_encrypted = 1) AND COALESCE(value,'') <> ''")" 0
check "global secrets blank"     "$(q "SELECT COUNT(*) FROM global_settings WHERE (UPPER(\`key\`) REGEXP '$SECRET_RE' OR is_encrypted = 1) AND COALESCE(value,'') <> ''")" 0
check "no client on its own DB"  "$(q "SELECT COUNT(*) FROM tenants WHERE data_location <> 'shared' OR db_config IS NOT NULL")" 0
check "no copied sessions"       "$(q "SELECT COUNT(*) FROM sessions WHERE last_activity < $START")" 0
check "no queued jobs"           "$(q "SELECT COUNT(*) FROM jobs")" 0
check "mail goes to the log"     "$(val MAIL_MAILER "$ENV_FILE")" log
check "no dev cron (root)"       "$(crontab -l 2>/dev/null | grep -c 'eams-dev' || true)" 0
check "no dev cron (cron.d)"     "$(grep -rl 'eams-dev' /etc/cron.d 2>/dev/null | wc -l)" 0
[ "$FAIL" = 0 ] || { echo "Neutralisation incomplete: see FAIL above." >&2; exit 1; }
echo
echo "Copied: $(q "SELECT COUNT(*) FROM tenants") clients, $(q "SELECT COUNT(*) FROM users") users."

CODE="$(curl -sk -L -o /dev/null -w '%{http_code}' --max-time 30 \
  --resolve "$DOMAIN:443:127.0.0.1" "https://$DOMAIN/" || echo 000)"
echo "https://$DOMAIN/ (following redirects) -> HTTP $CODE"
[ "$CODE" = "200" ] || { echo "Dev does not answer 200 after the rebuild." >&2; exit 1; }

say "Production unchanged?"
check_prod_unchanged

STAMP="$(date -u '+%Y-%m-%d %H:%M UTC')"
echo "$STAMP by ${BMS_ACTOR:-GitHub} (from staging)" > "$BASE/shared/last-rebuild.txt"
say "Done: dev is a neutralised copy of staging as of $STAMP"
