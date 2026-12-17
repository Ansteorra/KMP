# remove-tenants.sh — remove archived rehearsal tenants from an environment.
#
# Runs inside that environment's administrative job (through run-job-script.sh).
# Needs REHEARSAL_SLUGS: space-separated tenant slugs, each starting with
# "rehearsal-". Refuses unless every tenant exists, is archived, and uses a
# database and role whose names contain "rehearsal". Removes the tenant rows (hosts,
# backups, and request metrics go with them; audit and job history keep their
# rows without the tenant link), the tenants' secrets, backup files, databases,
# and roles. Blob containers are removed separately with Azure CLI.
set -efu
P="${PLATFORM_DATABASE_ADMIN_URL%%\?*}"; B="${P%/*}"; S="?sslmode=${REHEARSAL_SSLMODE:-require}"
[ -n "${REHEARSAL_SLUGS:-}" ] || { echo "error: REHEARSAL_SLUGS is required" >&2; exit 64; }
list=""
for slug in $REHEARSAL_SLUGS; do
    printf '%s' "$slug" | grep -Eq '^rehearsal-[a-z0-9]+(-[a-z0-9]+)*$' \
        || { echo "error: $slug is not a rehearsal tenant slug" >&2; exit 64; }
    list="$list${list:+,}'$slug'"
done
count=$(echo "$REHEARSAL_SLUGS" | wc -w)

targets=$(psql "$P$S" -XAt -F ' ' -c "SELECT slug, db_name, db_role FROM tenants
    WHERE slug IN ($list) AND status = 'archived' AND db_name ~ '^[a-z_][a-z0-9_]{0,62}$'
      AND db_role ~ '^[a-z_][a-z0-9_]{0,62}$' AND db_name LIKE '%rehearsal%' AND db_role LIKE '%rehearsal%'
    ORDER BY slug")
[ "$(printf '%s\n' "$targets" | grep -c .)" -eq "$count" ] \
    || { echo "error: every tenant must exist, be archived, and use a rehearsal database and role; nothing removed" >&2; exit 1; }

# Backup files first, while the tenants still exist. The PHP below is single-quoted on purpose.
# shellcheck disable=SC2016
REHEARSAL_SLUGS="$REHEARSAL_SLUGS" php -r '
require "/var/www/html/vendor/autoload.php";
require "/var/www/html/config/bootstrap.php";
$service = new App\Services\BackupStorageService();
$fs = (new ReflectionProperty($service, "filesystem"))->getValue($service);
foreach (preg_split("/\s+/", trim((string)getenv("REHEARSAL_SLUGS"))) as $slug) {
    $prefix = "tenants/" . $slug;
    $removed = 0;
    foreach ($fs->listContents($prefix, true) as $item) {
        if ($item->isFile() && str_starts_with($item->path(), $prefix . "/")) {
            $fs->delete($item->path());
            $removed++;
        }
    }
    echo "Removed {$removed} backup file(s) for {$slug}.\n";
}'

psql "$P$S" -X -q -v ON_ERROR_STOP=1 <<SQL
BEGIN;
DELETE FROM platform_secret_values WHERE tenant_id IN (SELECT id FROM tenants WHERE slug IN ($list))
    OR split_part(name, '.', 2) IN ($list);
DELETE FROM tenant_secrets_index WHERE tenant_id IN (SELECT id FROM tenants WHERE slug IN ($list))
    OR split_part(name, '.', 2) IN ($list);
DELETE FROM tenants WHERE slug IN ($list) AND status = 'archived';
COMMIT;
SQL

printf '%s\n' "$targets" | while read -r slug db role; do
    psql "$B/postgres$S" -X -q -v ON_ERROR_STOP=1 -c "DROP DATABASE IF EXISTS \"$db\" WITH (FORCE)" -c "DROP ROLE IF EXISTS \"$role\""
    echo "Removed tenant $slug, database $db, and role $role."
done
psql "$P$S" -XAt -c "SELECT 'Remaining tenants: ' || string_agg(slug || ' (' || status || ')', ', ' ORDER BY slug) FROM tenants"
