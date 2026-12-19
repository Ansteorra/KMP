# Deployment guide

## Purpose

Own cloud deployment templates, environment examples, bootstrap scripts, CI/CD deployment tooling, and deployment-specific operational files.

## Ownership

- `deploy/azure` owns Azure Bicep/JSON templates, environment parameters, OIDC configuration, Container Apps cutover scripts, and Azure environment examples.
- `deploy/vpc` owns VPC-oriented Docker Compose, Caddy, database config, retirement guidance, and environment examples.
- Application behavior and defaults remain in `app/`; deployment files should parameterize environment-specific values.

## Local Contracts

- KMP is a PostgreSQL-only SaaS platform for kingdoms. Do not add MySQL/MariaDB drivers, clients, configuration paths, or test lanes. Preserve applied migrations and legacy logical-backup import into PostgreSQL.
- Never commit secrets, credentials, private endpoints, or production environment values.
- Keep deployment templates parameterized and compatible with app configuration expectations.
- Deployment scripts must be safe to run repeatedly or clearly document non-idempotent behavior.
- Update docs when changing operational prerequisites, resource shape, backup/restore behavior, or deployment commands.
- GitHub Actions uses separate resource-group-scoped OIDC identities for `poc` and `production`; do not add client secrets. Cross-resource-group PostgreSQL access must use the configuration-only custom role scoped to the specific Flexible Server.
- A successful `dev` image build deploys automatically to POC. Published non-prerelease `v*` releases require `production` environment approval before exact-digest promotion.
- Both environments must use `.github/workflows/azure-deploy.yml` and the ordered unified-worker cutover rather than duplicating migration or web-update logic.
- PostgreSQL extensions required by application migrations must be allowlisted through `azure.extensions` before the migration job starts; preserve existing allowlisted extensions when adding one, and use the PostgreSQL-specific resource group when the database server is shared across environment resource groups.
- Database/schema operations run only in dedicated `KMP_ADMIN_JOB` processes with administrative URLs and an isolated identity. Ordinary web/queue identities use DML roles and cannot read administrative secrets; see `azure/security-rollout.md`.
- Azure document grants require a reviewed container inventory; archives use a separate read-only runtime container. Run administrative storage reconciliation and verify archive migration/effective permissions before switching backends; see `azure/security-rollout.md`.
- Before web cutover, run the idempotent legacy environment secret import,
  reconcile backup keys, and run `tenant migrate --all --include-suspended
  --fail-fast`. The import must never overwrite a database-backed secret and
  must run after platform migrations but before any tenant connection or backup
  is required. Current
  tenants are inspection-only; pending active or suspended tenants require a recovery marker, backup, and verified
  app/plugin migration state. Reruns must resume by reinspecting tenant histories.

- The training tenant is an ordinary production tenant (marked `training.enabled` by its first reset, which needs `--new-training-tenant`) whose email uses tenant-specific Mailpit capture via authenticated SMTP with STARTTLS or implicit TLS, or the HTTPS Send API (`azure/mailpit.md`). Its resets run `bin/cake training rebuild` through a single provision-job execution (`azure/training-reset.sh`) under the `training` GitHub environment's separate OIDC identity. Resets use their own concurrency group (sharing the production deploy group would let a queued reset cancel a pending deploy), and release migrations treat a training tenant failure as a warning. Resets never change the job definition, image, or production tenants. Production setup follows `azure/training-production-runbook.md`; never give a training tenant the environment's `email-smtp-password` (production's real SMTP password).
- Rehearse a production operation that POC's own data cannot prove (first conversions, restores, data repairs, tenant-building changes) on a production-shaped POC copy, on the exact image to be released, before running it in production: `azure/production-shaped-rehearsal.md` and `azure/rehearsal/`. Scrub all configuration rows before writing any to POC. Bind cleanup to the original tenant UUIDs and lock archived rows through resource removal. Test both paths with `bash deploy/azure/test-rehearsal.sh`. Never fix forward in production repeatedly. Rehearsal tenants take POC web database pool slots; keep them within `KMP_DB_POOL_DATABASE_SLOTS` or archived.

## Work Guidance

1. Validate deployment changes with the relevant provider tooling when available.
2. Keep Azure-specific changes in `deploy/azure` and VPC/container-host changes in `deploy/vpc`.
3. Coordinate app config changes with `app/config` and Docker changes with `docker`.
4. Prefer environment examples with placeholder values over prose-only setup instructions.
5. Preserve immutable image promotion, pre-cutover snapshots, worker canary, migration, post-migration worker verification, web health checks, and retained-job alignment.

## Verification

- Azure template changes: validate with the existing Azure CLI/Bicep workflow when available.
- VPC compose changes: run the relevant Docker Compose config/build check when practical.
- Script changes: run shell syntax or dry-run checks when supported by the script.

## Child AGENTS index

No child `AGENTS.md` files are currently present.
