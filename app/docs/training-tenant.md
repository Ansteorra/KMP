# Training tenant

A training tenant is a disposable kingdom where new Crowns and officers practice
before they get access to the real one. It runs on the production deployment as
an ordinary tenant, so it always has production's code and features. A rebuild
replaces its data with:

- **Production configuration, copied exactly.** Every table in
  `TrainingConfigCatalog::TABLES` is copied from the production tenant with its
  original ids: roles, permissions, role permissions, permission policies,
  branches, warrant periods, departments, offices, authorization activities,
  gathering types and gathering activities, the award catalogue and approval
  processes, bestowal to-do templates, waiver types, workflows, email templates,
  and application settings. Migration history comes along too, so the schema
  matches production. So does the seed history (`cake_seeds`) when production
  has one; a tenant restored from a legacy backup has none, and training then
  has none either.
- **Training personas** from
  [`resources/training/training-seed.json`](../resources/training/training-seed.json):
  the administrator, the demo and staff personas, and 25 regular members. Their
  roles, offices, branches, and authorizations are listed **by name** and bound to
  production's records during the rebuild. Persona access therefore comes from
  production's roles and offices, not from test-only roles.
- **Generated practice work**, dated from the rebuild day:
  - Up to 25 kingdom events (16 by default) over the next 1–6 months (4 by
    default). They use a production gathering type and have no activities, staff,
    or courts, so trainees learn to add them.
  - 100 award recommendations submitted through production's recommendation
    workflow. More than half are for training members, including groups with the
    same member and award (for combining into bestowals). The rest name people who
    are not members, or misspell members' names.
  - Officer hires submitted through production's hire workflow, which leave
    warrant rosters waiting for approval.

Nothing is copied from production people or activity: members, officers,
warrants, recommendations, gatherings, documents, notes, and logs are emptied.
Columns that point at production people or tenant files are cleared, for example
`created_by`, branch contacts, and uploaded activity icon documents. Activity icons
published as public assets keep pointing at production's public copy. Approval
steps and bestowal to-do items assigned to one named member are reassigned to the
training administrator (member 1). Application settings whose names
look like credentials (API keys, secrets, tokens, passwords, connection strings)
are not copied, and neither are settings stored as passwords or whose values
look like credentials (keys such as `token:` inside YAML, or long random strings).

The seed's `settings` map then replaces copied setting values, and adds any that
production does not have. It sets `KMP.ShortSiteTitle` to `TRN` and
`KMP.LongSiteTitle` to `Training Management Portal`, so the training tenant is
never labelled with production's name. The seed cannot set credential settings,
judged by the same name and value checks as copied settings.

## Safety rules

A rebuild deletes everything in the target, so `TrainingTenantGuard` refuses it
unless:

- the source and target are different tenants and databases, and the source is
  not itself a training tenant;
- the target is active or suspended; and
- the target is already a training tenant (`tenant_config.training.enabled`).
  The first rebuild of a new tenant must pass `--new-training-tenant`, the
  tenant must have been created for training (`tenant_config.training.provisioned`,
  written only when provisioning creates the tenant: Platform Admin's
  **Training tenant** option or `tenant provision --training`), and it may have
  at most one member and no gatherings, documents, officers, warrants, or
  recommendations. What provisioning seeds into every tenant is not counted: the
  `admin@test.com` administrator and its "System Admin Warrant Set" warrant. The
  one member allowed is the tenant super user that Platform Admin adds. Platform Admin config saves cannot add or remove either key.
  Asking to provision an existing tenant for training is refused before any
  secret is written, so `--rotate-password` cannot change its password.
  The member and activity counts are taken again once the tenant is suspended,
  so a write made while it was still active cannot slip past them.

The first rebuild marks the target as a training tenant before replacing
anything, so a first rebuild that fails part-way can be retried as an ordinary
reset. Only the `training` key is written, so a configuration change saved
during the rebuild is kept. The reset workflow never passes
`--new-training-tenant`, so it can only ever replace a tenant that is already a
training tenant. During a rebuild the target is suspended, the restore lock and
the tenant's migration lock are held, and data is replaced through the standard
logical restore path. A release that reaches the training tenant mid-rebuild
cannot take the migration lock and records a warning. A rebuild refuses to
import a production snapshot older than the training schema, comparing each
migration history table separately. The production snapshot is read in one
read-only, repeatable-read transaction, so configuration saved in production
while it is read cannot leave, for example, a permission grant without its role. The schema version and reactivation are
recorded before the migration lock is released. A failed rebuild
leaves the tenant suspended, even if it was reactivated while the rebuild ran.
A cache that cannot be cleared is reported as a warning. Cache clearing is limited to the training tenant's own keys
(`TenantCacheClearer`): production's shared Redis also holds every other tenant's
cache and all sessions, which a full clear would wipe. On an APCu deployment
(POC) each web container keeps its own copy, so changed settings, such as the
`TRN` title, appear when that copy expires or the web revision restarts.
After a restore, the reconciliation step republishes the
bundled workflow definitions; the rebuild then sets workflows and award processes
back to production's rows. Every page in a training tenant shows a
"Training environment" notice, including the public event pages, the mobile
app, and error pages. Error pages render after the tenant scope has ended, so
the tenant resolution middleware keeps the failed request's tenant for them
(`TenantContext::errorPageTenant()`); it is never used to bind a database.

## Commands

Run as a dedicated `KMP_ADMIN_JOB` process (the Azure provision job):

```bash
bin/cake training rebuild --source <production-slug> --target training --yes
```

`--source` and `--target` are tenant slugs, not hostnames.

Options: `--as-of YYYY-MM-DD`, `--horizon-months 1-6`, `--events 0-25`,
`--recommendations 0-500`, `--seed-file PATH`, and `--dry-run` (validates the whole seed and reads
production config without changing anything). Every persona's password is
`TestPassword`, the same as POC and local development.

The rebuild prints a warning for each seed name that production does not have,
for example a renamed office. Those personas skip the missing assignment. When
production renames something that the development database still has under the
old name, map the seed name to production's in the seed's `production_names`
section rather than renaming it in `members`, so the same seed works in both:

```json
"production_names": {
    "branches": { "Canton of Wyldewode": "Hamlet of Wyldewode" },
    "offices": { "Local Armored Marshal": "Local Armored Officer" }
}
```

Kinds are `branches`, `offices`, `roles`, and `activities`. A mapping applies
only when the original catalogue lacks the seed name and has the production
name. Mappings cannot chain, so JSON key order makes no difference. The rebuild
uses the production entry under the seed name, so the persona keeps its
assignment.

Seeded officer hires need a warrant period covering their start date. When a
hire's seeded start is past production's last warrant period, it starts on the
last day a period covers instead. If no day after the as-of date is covered,
the hire is skipped with a warning to add the next warrant period in production.

## Reset automation

`.github/workflows/training-reset.yml` runs `deploy/azure/training-reset.sh`,
which starts one execution of the production provision job with the rebuild
command. It has no schedule: run it on demand from the Actions tab. You can set
the date, horizon, number of events, number of recommendations, or a dry run.

It has its own concurrency group, so a reset never cancels a waiting production
deploy. If a release runs during a reset, `tenant migrate --all` reports the
training tenant's failure as a warning and carries on with the rest of the fleet,
even with `--fail-fast`; the next rebuild copies production's schema. See [`deploy/azure/README.md`](../../deploy/azure/README.md#training-tenant)
for one-time setup, provisioning prerequisites, and how to rehearse a change on
POC before it reaches `main`. Production setup is in
[`deploy/azure/training-production-runbook.md`](../../deploy/azure/training-production-runbook.md).

## Tuning the seed

1. Change personas in the local development database (or edit the JSON directly).
2. From `app/` in the development container, run
   `php scripts/seed/export-training-personas.php`. This rewrites `members`,
   records the reference date as `exported_on`, and keeps the hand-tuned sections
   (`member_defaults`, `production_names`, `pending_hires`, `events`,
   `recommendations`). It refuses
   any database that is not the development fixture, and validates the whole seed
   before writing, so a bad export (for example a pending hire whose member was
   left out) leaves the committed file unchanged. Options:
   - `--regular=N` samples N regular fictional members (default 25).
   - `--check` compares the database with the committed personas without writing,
     using the seed's `exported_on` date so the result does not change from day
     to day.
   - `--as-of=YYYY-MM-DD` sets the reference date for offsets, the age cutoff,
     and which roles and authorizations count as active.
3. Run `vendor/bin/phpunit tests/TestCase/Services/Training`. These tests also
   validate the committed seed file.

Personas keep the development seed's demo sign-in addresses (`@ampdemo.com`,
`@example.test`, and the seed administrator). Contact details are fictional, and
phone numbers are in the reserved 555-01xx range.

The training tenant's email is an ordinary tenant SMTP setting pointed at
Mailpit, so practice mail can be read there and never reaches real people.
Training runs production's workflows and settings, which name real officers.
Set this before the first reset: without it the tenant uses the platform's mail
server and practice mail reaches real people.
Use a dedicated Mailpit account with STARTTLS or implicit TLS. Import the
password into the database secret store under `tenant.<slug>.smtp-password`.
Keep tenant mail disabled until the secure listener and account are ready.
See the [training runbook](../../deploy/azure/training-production-runbook.md#5-point-the-tenants-email-at-mailpit).
