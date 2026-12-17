# Production-shaped rehearsal

Rehearse a production operation on POC against a copy of production's schema
and configuration before running it in production. Use it for anything POC's own
data cannot prove, such as a first training conversion, a restore path, a data
repair, or a change to how tenants are built. Run it on the exact image you will
release.

POC's own databases do not match production:

- Production's tenant database came from a legacy backup. It has no
  `cake_seeds` table, and `members.public_id` is NOT NULL with no default.
  Migration-built POC databases have the table and a nullable column.
- Production caches schema descriptions in Redis, where every tenant used to
  share one cache. POC uses APCu.

Both differences reached production in 1.5.18. The training reset passed every
POC rehearsal and failed twice in production. On 1.5.18, this rehearsal
reproduced both production failures exactly.

## How it works

| Piece | Where | What it is |
| --- | --- | --- |
| Rehearsal source | POC tenant on a database such as `kmp_poc_rehearsal_source` | Production's schema-only dump plus production's configuration rows, cleaned the way training receives them. No members or other people data. |
| Rehearsal target | POC tenant on an empty database such as `kmp_poc_rehearsal_training` | A new training tenant with a super user, as the Platform Admin portal creates in production. |
| Cache | POC migrate job, per execution | `CACHE_ENGINE=redis` with POC's Redis, so tenants share a Redis cache as in production. |
| Retries | POC migrate job | The same `replicaRetryLimit` as production's jobs, so a failed run reruns once, as in production. |

[`rehearsal/run-job-script.sh`](./rehearsal/run-job-script.sh) runs each step
as one execution of an existing job. It copies the job's template and changes
only the arguments and the variables you add, so the job definition never
changes.

For an offline regression test, run `bash deploy/azure/test-rehearsal.sh` with
Composer dependencies installed in `app/`. It uses `kmp-app:dev` (or
`KMP_TEST_PHP_IMAGE`) and disposable PostgreSQL 16 fixtures.

## Before you start

- **POC is on the image under test.** For a fix, first rehearse on the released
  image, before merging, and confirm the rehearsal fails the way production
  did. If it does not, the rehearsal is missing whatever caused the production
  failure.
- **Pool slots.** POC web's database pool has a fixed slot budget
  (`KMP_DB_POOL_DATABASE_SLOTS`, currently 3: platform, default, and POC
  training). Every active or suspended tenant takes a slot. If the budget is
  exceeded, the running web keeps its existing routes, but a new web revision
  crashes on startup. Either raise the budget for the rehearsal window, within
  the connection budget in [README.md](./README.md#optional-web-database-connection-pool)
  (POC shares a 50-connection server with production), or keep the rehearsal
  tenants archived except while a step runs against them. Let no POC deployment
  start while a rehearsal tenant is active or suspended.
- **Redis.** Add POC's Redis URL as a temporary secret on the POC migrate job,
  without printing it:

  ```bash
  REDIS_KEY="$(az redisenterprise database list-keys -g <poc-rg> --cluster-name <poc-redis> --query primaryKey -o tsv)"
  REDIS_KEY_URI="$(printf '%s' "$REDIS_KEY" | jq -sRr @uri)"
  REDIS_HOST="$(az redisenterprise show -g <poc-rg> -n <poc-redis> --query hostName -o tsv)"
  az containerapp job secret set -g <poc-rg> -n <prefix>-migrate \
    --secrets "rehearsal-redis-url=rediss://:${REDIS_KEY_URI}@${REDIS_HOST}:10000" -o none
  unset REDIS_KEY REDIS_KEY_URI REDIS_HOST
  ```

## 1. Build the databases

Run [`rehearsal/build-source.sh`](./rehearsal/build-source.sh) in production's
administrative migrate job. Only the server administrator can read the
production database. The script dumps only schema. It reads the training
configuration tables in one read-only snapshot and scrubs all rows in the admin
job before inserting any into POC. A failed scrub leaves no configuration data
for the POC owner to read. The script drops and rebuilds both rehearsal databases
each time. Use distinct database names containing `rehearsal`.
The build checks for all required configuration tables before dropping either
database and stops if the table list is empty.

```bash
bash deploy/azure/rehearsal/run-job-script.sh --resource-group kmp-production-rg \
  --job kmpprod-migrate --script deploy/azure/rehearsal/build-source.sh \
  --attach COPY_CONFIG_PHP=deploy/azure/rehearsal/copy-config.php \
  --env SOURCE_DB=kmp_production --env REHEARSAL_OWNER=kmp_poc \
  --env REHEARSAL_SOURCE_DB=kmp_poc_rehearsal_source \
  --env REHEARSAL_TRAINING_DB=kmp_poc_rehearsal_training \
  --workspace <production-log-analytics-workspace-id>
```

The output ends with the source's table count, `members=0`, and the owner. The
script also hands each database's `public` schema to the POC role, which Azure
otherwise gives to the server administrator.

## 2. Register the tenants in POC

Provisioning adopts the existing databases. Run this as a script in the POC
migrate job:

```sh
bin/cake tenant provision rehearsal-source --display-name "Rehearsal Source" \
  --host rehearsal-source.<poc-domain> --db-name kmp_poc_rehearsal_source \
  --db-role kmp_poc_rehearsal_source_role --create-database --status active -q
bin/cake tenant provision rehearsal-training --display-name "Rehearsal Training" \
  --host rehearsal-training.<poc-domain> --db-name kmp_poc_rehearsal_training \
  --db-role kmp_poc_rehearsal_training_role --create-database --training \
  --initial-super-user-email rehearsal@example.test --status active -q
P="${PLATFORM_DATABASE_ADMIN_URL%%\?*}"
psql "${P}?sslmode=require" -X -v ON_ERROR_STOP=1 \
  -c "UPDATE tenants SET status = 'archived' WHERE slug = 'rehearsal-source'" \
  -c "UPDATE tenants SET status = 'suspended' WHERE slug = 'rehearsal-training'" \
  -c "SELECT slug, id FROM tenants WHERE slug IN ('rehearsal-source', 'rehearsal-training')"
```

Record the two tenant UUIDs from this execution for cleanup and any retries.
The training rebuild reads an archived source. The target stays suspended while
you rehearse. Lifecycle rules do not allow an archived tenant to come back, so
the status changes here and in later steps are direct updates.

## 3. Rehearse

Run each command as a script in the POC migrate job with production's cache
settings:

```bash
bash deploy/azure/rehearsal/run-job-script.sh --resource-group <poc-rg> \
  --job <prefix>-migrate --script step.sh \
  --env CACHE_ENGINE=redis --secret-env REDIS_URL=rehearsal-redis-url \
  --workspace <poc-log-analytics-workspace-id>
```

For the training reset, rehearse what production will run, in order:

1. The first conversion: `bin/cake training rebuild --source rehearsal-source
   --target rehearsal-training --new-training-tenant --dry-run`, then the same
   command with `--yes` in place of `--dry-run`.
2. A routine reset: the same command without `--new-training-tenant`. A second
   reset reuses cached schema descriptions, which a single run never does.
3. A reset from a failed state, when production may need one: start from a
   target that a failed run left suspended and marked.

Compare the counts and warnings with POC's own training tenant. A rebuild leaves
its target active, so set it back to `suspended` or `archived` at once.

## 4. Record what it did not cover

Write down what the rehearsal could not show before you run the operation in
production. Gaps that always apply:

- The rehearsal tenants are created with `tenant provision`. Production uses the
  Platform Admin portal, which runs the same provisioning service through a
  platform job.
- The source has no people data, and its application settings are cleaned.
- POC's Redis is a separate instance with its own size and eviction settings.
- The rehearsal tenants have no bound hostname, so sign-in, pages, and email are
  not exercised.

## 5. Clean up

Archive both tenants, then remove them with
[`rehearsal/remove-tenants.php`](./rehearsal/remove-tenants.php) in the POC
migrate job. Substitute the original UUIDs from step 2. The script locks all
archived rows, verifies the IDs and requires `rehearsal` in every database and
role name. It removes backup files, databases and roles before committing the
secret and registry deletions. If an external operation fails, fix the cause
and retry with the same UUIDs. Completed file and database removals persist.

Wait for successful cleanup before removing containers. Keep the names reserved
until container removal finishes.

```bash
bash deploy/azure/rehearsal/run-job-script.sh --resource-group <poc-rg> \
  --job <prefix>-migrate --script deploy/azure/rehearsal/remove-tenants.php \
  --env REHEARSAL_TENANTS="rehearsal-source=<source-uuid> rehearsal-training=<training-uuid>" \
  --workspace <poc-log-analytics-workspace-id>
```

After the job succeeds, remove the rehearsal containers and temporary Redis secret.

```bash
for c in tenant-rehearsal-source tenant-rehearsal-training; do
  az storage container-rm delete -g <poc-rg> --storage-account <poc-documents-account> -n "$c" --yes
done
az containerapp job secret remove -g <poc-rg> -n <prefix>-migrate \
  --secret-names rehearsal-redis-url --yes
```

Audit and job history keep their rows; only the tenant link is cleared. Restore
any pool budget you raised.
