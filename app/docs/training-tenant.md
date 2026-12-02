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
  matches production.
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
`created_by`, branch contacts, and activity icons. Application settings whose names
look like credentials (API keys, secrets, tokens, passwords, connection strings)
are not copied.

## Safety rules

`TrainingTenantGuard` refuses a rebuild unless:

- the target tenant's platform config has `training.enabled: true` and
  `email.mode: capture`;
- the deployment has a capture mailbox (`KMP_MAIL_CAPTURE_SMTP_HOST`);
- the source is a different, active, non-training tenant.

`training enable` sets both flags, and refuses a deployment without a capture
mailbox. It marks only a tenant that has at most one member (a newly provisioned
tenant); rerunning it on a training tenant just resets the email mode. During a rebuild the target is suspended,
the restore lock is held, and data is replaced through the standard logical
restore path. After a restore, the reconciliation step republishes the
bundled workflow definitions; the rebuild then sets workflows and award processes
back to production's rows. Every page in a training tenant shows a
"Training environment" notice.

### Email

Training mail goes only to the deployment's capture mailbox (Mailpit), so
trainees can open the messages their practice sends. `TenantMailConfigurator`
routes every training tenant there, whatever email mode is stored. If no capture
mailbox is configured, the mail is discarded; it is never sent through the
platform's real transport. Platform Admin keeps the training marker when it saves
tenant configuration, and refuses any email mode other than Capture for a
training tenant.

## Commands

Run as a dedicated `KMP_ADMIN_JOB` process (the Azure provision job):

```bash
bin/cake training enable training --yes
```

```bash
KMP_TRAINING_PASSWORD='shared practice password' \
  bin/cake training rebuild --source <production-slug> --target training --yes
```

`--source` and `--target` are tenant slugs, not hostnames.

Options: `--as-of YYYY-MM-DD`, `--horizon-months 1-6`, `--events 0-25`,
`--recommendations N`, `--seed-file PATH`, and `--dry-run` (validates and reads
production config without changing anything). Every persona's password is set
to `KMP_TRAINING_PASSWORD`.

The rebuild prints a warning for each seed name that production does not have,
for example a renamed office. Those personas skip the missing assignment. Update
the seed file when production renames something.

## Reset automation

`.github/workflows/training-reset.yml` runs `deploy/azure/training-reset.sh`,
which starts one execution of the production provision job with the rebuild
command. It runs:

- every Monday at 08:00 UTC;
- after each successful production release;
- on demand from the Actions tab. You can set the date, horizon, number of
  events, number of recommendations, or a dry run.

It shares the production deploy concurrency group, so it never overlaps release
migrations. See [`deploy/azure/README.md`](../../deploy/azure/README.md#training-tenant)
for one-time setup, provisioning prerequisites, and how to rehearse a change on
POC before it reaches `main`.

## Tuning the seed

1. Change personas in the local development database (or edit the JSON directly).
2. From `app/` in the development container, run
   `php scripts/seed/export-training-personas.php`. This rewrites `members` and
   keeps the hand-tuned sections (`member_defaults`, `pending_hires`, `events`,
   `recommendations`).
3. Run `vendor/bin/phpunit tests/TestCase/Services/Training`. These tests also
   validate the committed seed file.

Personas keep the development seed's demo sign-in addresses (`@ampdemo.com`,
`@example.test`, and the seed administrator). Contact details are fictional, and
phone numbers are in the reserved 555-01xx range. Training email always goes to
the capture mailbox, never to these addresses.
