# build-source.sh — build production-shaped rehearsal databases on a shared server.
#
# Runs inside a production administrative job (through run-job-script.sh), because
# only the server administrator can read the production database. Needs:
#   SOURCE_DB              production tenant database, read only (for example kmp_production)
#   REHEARSAL_SOURCE_DB    database to (re)build as the rehearsal source
#   REHEARSAL_TRAINING_DB  empty database for a fresh rehearsal training tenant
#   REHEARSAL_OWNER        POC administrative role that will own both databases
#   COPY_CONFIG_PHP        contents of copy-config.php (pass with --attach)
#
# The source gets production's exact schema (tables, defaults, NOT NULL rules,
# partial indexes) and production's configuration rows, cleaned the way training
# receives them. Member and other people data are never copied. Both rehearsal
# databases are dropped and rebuilt on every run, so their names must contain
# "rehearsal".
set -efu
export LC_ALL=C
check() {
    case "$2" in
        ''|[0-9]*|*[!a-z0-9_]*) echo "error: $1 must be a plain identifier" >&2; exit 64 ;;
    esac
    [ "${#2}" -le 63 ] || { echo "error: $1 exceeds PostgreSQL's identifier limit" >&2; exit 64; }
}
check SOURCE_DB "${SOURCE_DB:-}"
check REHEARSAL_SOURCE_DB "${REHEARSAL_SOURCE_DB:-}"
check REHEARSAL_TRAINING_DB "${REHEARSAL_TRAINING_DB:-}"
check REHEARSAL_OWNER "${REHEARSAL_OWNER:-}"
[ -n "${COPY_CONFIG_PHP:-}" ] || { echo "error: COPY_CONFIG_PHP is required" >&2; exit 64; }
[ "$REHEARSAL_SOURCE_DB" != "$REHEARSAL_TRAINING_DB" ] || { echo "error: rehearsal databases must differ" >&2; exit 64; }
for db in "$REHEARSAL_SOURCE_DB" "$REHEARSAL_TRAINING_DB"; do
    case "$db" in *rehearsal*) ;; *) echo "error: rehearsal database names must contain 'rehearsal'" >&2; exit 64 ;; esac
    [ "$db" != "$SOURCE_DB" ] || { echo "error: a rehearsal database cannot be the source" >&2; exit 64; }
done

B="${PLATFORM_DATABASE_ADMIN_URL%%\?*}"; B="${B%/*}"; S="?sslmode=${REHEARSAL_SSLMODE:-require}"
printf '%s' "$COPY_CONFIG_PHP" > /tmp/copy-config.php

# Without any -t arguments pg_dump would copy every table. Validate before rebuilding either database.
TABLES="$(php /tmp/copy-config.php tables)"
set --
for t in $TABLES; do
    check table "$t"
    set -- "$@" -t "public.$t"
done
[ "$#" -gt 0 ] || { echo "error: empty configuration table list" >&2; exit 1; }
echo "Copying configuration from $(( $# / 2 )) tables."

for db in "$REHEARSAL_SOURCE_DB" "$REHEARSAL_TRAINING_DB"; do
    psql "$B/postgres$S" -X -q -v ON_ERROR_STOP=1 \
        -c "DROP DATABASE IF EXISTS $db WITH (FORCE)" -c "CREATE DATABASE $db OWNER $REHEARSAL_OWNER"
    # Azure gives a new database's public schema to the server administrator.
    psql "$B/$db$S" -X -q -v ON_ERROR_STOP=1 -c "ALTER SCHEMA public OWNER TO $REHEARSAL_OWNER"
done

pg_dump "$B/$SOURCE_DB$S" --schema-only --section=pre-data --no-owner --no-acl -f /tmp/pre.sql
pg_dump "$B/$SOURCE_DB$S" --schema-only --section=post-data --no-owner --no-acl -f /tmp/post.sql
PGOPTIONS="-c role=$REHEARSAL_OWNER" psql "$B/$REHEARSAL_SOURCE_DB$S" -X -q -v ON_ERROR_STOP=1 -o /dev/null -f /tmp/pre.sql

pg_dump "$B/$SOURCE_DB$S" --data-only --no-owner --no-acl "$@" -f /tmp/data.sql
PGOPTIONS="-c role=$REHEARSAL_OWNER" psql "$B/$REHEARSAL_SOURCE_DB$S" -X -q -v ON_ERROR_STOP=1 -o /dev/null -f /tmp/data.sql
php /tmp/copy-config.php scrub
PGOPTIONS="-c role=$REHEARSAL_OWNER" psql "$B/$REHEARSAL_SOURCE_DB$S" -X -q -v ON_ERROR_STOP=1 -o /dev/null -f /tmp/post.sql
rm -f /tmp/pre.sql /tmp/post.sql /tmp/data.sql

psql "$B/$REHEARSAL_SOURCE_DB$S" -XAt \
    -c "SELECT 'tables=' || count(*) FROM pg_tables WHERE schemaname = 'public'" \
    -c "SELECT 'members=' || count(*) FROM members" \
    -c "SELECT 'owner=' || pg_get_userbyid(datdba) FROM pg_database WHERE datname = current_database()"
echo "Rehearsal source $REHEARSAL_SOURCE_DB and empty $REHEARSAL_TRAINING_DB are ready."
