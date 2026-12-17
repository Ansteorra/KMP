#!/usr/bin/env bash
# Exercise both administrative scripts with synthetic data and no external network.
set -euo pipefail
repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
db="$(docker run --rm -d --network none --tmpfs /var/lib/postgresql/data \
    -e POSTGRES_PASSWORD=disposable -e POSTGRES_DB=platform postgres:16)"
trap 'docker stop -t 2 "$db" >/dev/null' EXIT
for _ in {1..30}; do
    if docker exec "$db" pg_isready -h 127.0.0.1 -U postgres >/dev/null; then break; fi
    sleep 1
done

docker run --rm -i --network "container:$db" --entrypoint sh \
    -v "$repo/app:/source:ro" -v "$repo/deploy/azure/rehearsal:/scripts:ro" \
    -w /var/www/html "${KMP_TEST_PHP_IMAGE:-kmp-app:dev}" -eu <<'TEST'
tar -C /source --exclude=app_local.php --exclude=secrets.php --exclude='.env*' -cf - config src plugins vendor templates | tar -x
mkdir -p logs tmp/cache/models tmp/cache/persistent backups/tenants/rehearsal-source/nested backups/tenants/rehearsal-source-2
touch backups/tenants/rehearsal-source/nested/file backups/tenants/rehearsal-source-2/file
export DEBUG=true SECURITY_SALT=ci-test-salt-not-for-production-use-only-for-ci KMP_SESSION_DEFAULTS=php
export PGUSER=postgres PGPASSWORD=disposable PGHOST=127.0.0.1 PGDATABASE=platform
export KMP_ADMIN_JOB=1 KMP_ENV=ci CACHE_ENGINE=apcu REHEARSAL_SSLMODE=disable BACKUP_STORAGE_ADAPTER=local
export PLATFORM_DATABASE_ADMIN_URL=postgres://postgres:disposable@127.0.0.1/platform
export DATABASE_ADMIN_URL="$PLATFORM_DATABASE_ADMIN_URL"
export SOURCE_DB=fixture REHEARSAL_OWNER=poc_test_owner REHEARSAL_SOURCE_DB=poc_rehearsal_source
export REHEARSAL_TRAINING_DB=poc_rehearsal_training
export COPY_CONFIG_PHP="$(cat /scripts/copy-config.php)"
psql -Xq -v ON_ERROR_STOP=1 <<'SQL'
CREATE DATABASE fixture;
CREATE ROLE poc_test_owner;
CREATE TABLE tenants(id uuid PRIMARY KEY, slug text UNIQUE, status text, db_name text, db_role text);
INSERT INTO tenants VALUES
 ('10000000-0000-4000-8000-000000000001','rehearsal-source','archived','poc_rehearsal_source','rehearsal_source_role'),
 ('10000000-0000-4000-8000-000000000002','rehearsal-training','active','poc_rehearsal_training','rehearsal_training_role');
CREATE TABLE platform_secret_values(tenant_id uuid, name text);
INSERT INTO platform_secret_values SELECT id, 'tenant.'||slug||'.key' FROM tenants;
INSERT INTO platform_secret_values VALUES (NULL,'tenant.rehearsal-source.other'), (NULL,'tenant.rehearsal-source-2.key');
CREATE TABLE tenant_secrets_index AS TABLE platform_secret_values;
CREATE ROLE rehearsal_source_role;
CREATE ROLE rehearsal_training_role;
CREATE SCHEMA deliberate_dependency AUTHORIZATION rehearsal_training_role;
SQL

php -r 'require "vendor/autoload.php";
foreach (App\Services\Training\TrainingConfigCatalog::TABLES as $name) {
    echo "CREATE TABLE $name(id serial PRIMARY KEY, name text, created_by int, document_id int);\n";
}' > /tmp/tables.sql
psql -Xq -v ON_ERROR_STOP=1 -d fixture -f /tmp/tables.sql
psql -Xq -v ON_ERROR_STOP=1 -d fixture <<'SQL'
CREATE TABLE members(id serial PRIMARY KEY);
INSERT INTO members VALUES (42);
INSERT INTO roles(name,created_by,document_id) VALUES ('retained',42,77);
INSERT INTO app_settings(name) VALUES ('public'),('smtp.password');
SQL
# Abort just before the PHP copy. Even the POC owner must see no raw rows at this point.
status=0
COPY_CONFIG_PHP='<?php if ($argv[1] === "copy") { exit(42); }' sh /scripts/build-source.sh || status=$?
test "$status" = 42
test "$(psql -XAt -d poc_rehearsal_source -c 'SET ROLE poc_test_owner' -c 'SELECT count(*) FROM roles' -q)" = 0
sh /scripts/build-source.sh
test "$(psql -XAt -d poc_rehearsal_source -c 'SELECT count(*) FROM members')" = 0
test "$(psql -XAt -d poc_rehearsal_source -c 'SELECT name FROM roles WHERE created_by IS NULL AND document_id IS NULL')" = retained
test "$(psql -XAt -d poc_rehearsal_source -c 'SELECT name FROM app_settings')" = public
test "$(psql -XAt -d fixture -c 'SELECT created_by FROM roles')" = 42

export REHEARSAL_TENANTS="rehearsal-source=10000000-0000-4000-8000-000000000001 rehearsal-training=10000000-0000-4000-8000-000000000002"
reject() {
    if timeout 10 php /scripts/remove-tenants.php >/tmp/out 2>&1; then cat /tmp/out; echo "Unexpected cleanup success"; exit 1; fi
    grep -iq "$1" /tmp/out || { head -16 /tmp/out; exit 1; }
    echo "Rejected as expected ($1)"
}
reject 'must exist and be archived'
psql -X -c "UPDATE tenants SET status='archived'"
REHEARSAL_TENANTS="rehearsal-source=20000000-0000-4000-8000-000000000001" reject 'identity changed'
# Synchronize with the locking session instead of relying on process startup time.
psql -Xq -v ON_ERROR_STOP=1 > /dev/null <<'LOCK' &
BEGIN;
SELECT * FROM tenants FOR UPDATE;
\! touch /tmp/locked
\! while [ ! -f /tmp/release ]; do sleep 0.1; done
COMMIT;
LOCK
pid=$!
until test -f /tmp/locked; do kill -0 "$pid"; sleep 0.1; done
reject 'could not obtain lock'
touch /tmp/release
wait "$pid"
test -f backups/tenants/rehearsal-source/nested/file
reject 'cannot be dropped'
test ! -f backups/tenants/rehearsal-source/nested/file
test "$(psql -XAt -c "SELECT count(*) FROM tenants")" = 2
test "$(psql -XAt -c "SELECT count(*) FROM platform_secret_values")" = 4
test "$(psql -XAt -c "SELECT count(*) FROM pg_database WHERE datname LIKE 'poc_rehearsal_%'")" = 0
psql -X -c "DROP SCHEMA deliberate_dependency"
php /scripts/remove-tenants.php
test "$(psql -XAt -c "SELECT count(*) FROM tenants")" = 0
test "$(psql -XAt -c "SELECT name FROM platform_secret_values")" = tenant.rehearsal-source-2.key
test "$(psql -XAt -c "SELECT name FROM tenant_secrets_index")" = tenant.rehearsal-source-2.key
test "$(psql -XAt -c "SELECT count(*) FROM pg_roles WHERE rolname LIKE 'rehearsal_%'")" = 0
test -f backups/tenants/rehearsal-source-2/file
echo "Cleanup retry preserved unrelated secrets and files."
TEST
