#!/usr/bin/env bash
# Exercise only newly seeded data on a private, disposable Unix socket.
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."
for tool in initdb pg_ctl createdb pg_dump pg_restore psql age age-keygen php; do
    command -v "$tool" >/dev/null || { echo "Missing $tool" >&2; exit 1; }
done
work=$(mktemp -d /tmp/bookly-drill.XXXXXXXX)
cleanup() {
    if [[ -f "$work/cluster/postmaster.pid" ]]; then
        pg_ctl -D "$work/cluster" -m fast -w stop >/dev/null || return 1
    fi
    rm -rf -- "$work"
}
trap cleanup EXIT
unset PGSERVICE PGHOSTADDR PGPASSWORD PGOPTIONS
export PGHOST="$work" PGPORT=5432 PGUSER="$(id -un)"
initdb -D "$work/cluster" --locale=C --encoding=UTF8 --auth-local=peer --auth-host=reject >/dev/null
pg_ctl -D "$work/cluster" -l "$work/server.log" -o "-k $work -h '' -c jit=off" -w start >/dev/null
createdb drill_source
createdb drill_restore

export APP_ENV=testing APP_CONFIG_CACHE="$work/config.php" DB_URL='' DB_CONNECTION=pgsql
export DB_HOST="$PGHOST" DB_PORT="$PGPORT" DB_USERNAME="$PGUSER" DB_PASSWORD='' DB_DATABASE=drill_source
export MAIL_MAILER=array CACHE_STORE=array QUEUE_CONNECTION=sync KHQR_MODE=test
export TELEGRAM_BOT_TOKEN='' OPS_ALERT_BOT_TOKEN='' SENTRY_LARAVEL_DSN=''
export APP_KEY
APP_KEY=$(php -r 'echo "base64:".base64_encode(random_bytes(32));')
php artisan migrate --no-interaction >/dev/null
php artisan db:seed --class=DemoSeeder --no-interaction >/dev/null
age-keygen -o "$work/identity" 2>"$work/keygen.log"
pg_dump -Fc --no-owner --no-privileges drill_source |
    age -r "$(age-keygen -y "$work/identity")" -o "$work/demo.dump.age"
age -d -i "$work/identity" "$work/demo.dump.age" |
    pg_restore --exit-on-error --single-transaction --no-owner --no-privileges -d drill_restore

# Compare every application table, including duplicate rows, in a stable order.
manifest() {
    psql -XAt -v ON_ERROR_STOP=1 -d "$1" <<'SQL'
SELECT format('SELECT %L, count(*), md5(string_agg(to_jsonb(t)::text, chr(10) ORDER BY to_jsonb(t)::text)) FROM public.%I t', tablename, tablename)
FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename
\gexec
SQL
}
manifest drill_source > "$work/source"
manifest drill_restore > "$work/restored"
cmp "$work/source" "$work/restored"
grep -Eq '^orders\|[1-9]' "$work/restored"
grep -Eq '^books\|[1-9]' "$work/restored"
echo "Demo restore matched $(wc -l < "$work/restored") tables in ${SECONDS}s."
