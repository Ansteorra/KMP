# Training kingdom: production setup runbook

Follow this once, after KMP 1.5.19 reaches production. The training tenant
shipped in 1.5.17, but its first reset needs 1.5.18 to accept a tenant created
in Platform Admin and a production tenant without seed history, and 1.5.19 to
handle production's required member public IDs and to keep each tenant's schema
cache separate. It creates the
training kingdom at `training.amp.ansteorra.org`, built from the `ansteorra`
tenant's configuration.
How training works and what a rebuild copies is in
[`app/docs/training-tenant.md`](../../app/docs/training-tenant.md). The generic
steps for any environment are in the README's
[Training tenant](./README.md#training-tenant) section.

| Value | Production |
| --- | --- |
| Resource group | `kmp-production-rg` |
| Web app | `kmpprod-web` |
| Container Apps environment | `kmpprod-acaenv` |
| Provision job (runs resets) | `kmpprod-provision` |
| Source tenant slug | `ansteorra` |
| Training tenant slug | `training` |
| Training hostname | `training.amp.ansteorra.org` |
| Training database | `kmp_production_tenant_training` |
| Training database role | `kmp_production_tenant_training_role` |

Run the `az` commands from a workstation signed in to the production
subscription.

Production and POC share one PostgreSQL server, and POC already has a
`training` tenant whose database is `kmp_tenant_training`. Provisioning names a
database after the slug unless told otherwise, and it adopts a database and role
that already exist (changing the role's password). So always give production
tenants the explicit `kmp_production_` names below. Nothing in this runbook changes the `ansteorra` tenant: resets
refuse to write to any tenant that is not marked as a training tenant, and the
first reset is the only one that may mark a new, empty tenant.

## 0. Confirm the release is live

1. The 1.5.18 GitHub Release has been promoted to production and the production
   deploy succeeded.
2. `.github/workflows/training-reset.yml` is on `main`. The workflow can only be
   run from the Actions tab once it is on the default branch.
3. Production web reports the release version on its changelog page.

## 1. Check database prerequisites

- **Pool slots.** If the web app sets `KMP_DB_POOL_DATABASE_SLOTS`, the training
  database needs a free slot; raise `databasePoolSlots` first. Production does
  not use the pool today, so this prints an empty list:

  ```bash
  az containerapp show -g kmp-production-rg -n kmpprod-web \
    --query "properties.template.containers[0].env[?name=='KMP_DB_POOL_DATABASE_SLOTS'].value"
  ```

- **Schema owner.** If provisioning fails with "must be owner of schema
  public", the server administrator runs
  `ALTER SCHEMA public OWNER TO <admin-role>` in the new, empty
  `kmp_production_tenant_training` database, and provisioning is rerun. It reuses the
  database and role.

## 2. Provision the tenant

In the production Platform Admin portal (the web app's default hostname), open
**Tenants** and create a tenant:

- Slug: `training`
- Display name: `Ansteorra Training`
- Host: `training.amp.ansteorra.org`
- Database name: `kmp_production_tenant_training`
- Database role: `kmp_production_tenant_training_role`
- Tenant super user email: your own address. The form requires one. Until the
  first reset replaces all members, the tenant has two: this super user and the
  `admin@test.com` administrator every tenant's seeds create. The first reset
  does not count the seeded administrator or its warrant.
- Check **Training tenant**. The first reset refuses a tenant that was not
  created with this option, and it cannot be added afterwards.

Provisioning creates the database, its role, the `tenant-training` document
container, and that container's access grants, then runs migrations. Wait for
the tenant to show **active**.

Then add `tenant-training` to the reviewed `DOCUMENT_CONTAINERS_JSON`
inventory kept for production Bicep deployments, so the next Bicep deployment
keeps the container's grants (see
[`security-rollout.md`](./security-rollout.md#document-containers-and-encrypted-archives)).

## 3. Add the DNS records

Look up the two values (they are not secrets, but they are not kept in the
repository):

```bash
az containerapp show -g kmp-production-rg -n kmpprod-web \
  --query properties.configuration.ingress.fqdn -o tsv
az containerapp show -g kmp-production-rg -n kmpprod-web \
  --query properties.customDomainVerificationId -o tsv
```

At DreamHost, for `ansteorra.org`, add:

| Type | Name | Value |
| --- | --- | --- |
| CNAME | `training.amp` | the web app FQDN from the first command |
| TXT | `asuid.training.amp` | the verification ID from the second command |

Wait until both resolve:

```bash
dig +short CNAME training.amp.ansteorra.org
dig +short TXT asuid.training.amp.ansteorra.org
```

## 4. Bind the hostname

```bash
az containerapp hostname add -g kmp-production-rg -n kmpprod-web \
  --hostname training.amp.ansteorra.org
az containerapp hostname bind -g kmp-production-rg -n kmpprod-web \
  --hostname training.amp.ansteorra.org --environment kmpprod-acaenv \
  --validation-method CNAME
```

The managed certificate can take several minutes. Release deploys do not
change bound hostnames, but a Bicep deployment replaces them with
`containerAppCustomDomains` in [`production.bicepparam`](./production.bicepparam).
Afterwards, add the binding there in a pull request, using the certificate name
from:

```bash
az containerapp hostname list -g kmp-production-rg -n kmpprod-web -o table
```

`https://training.amp.ansteorra.org` should now load an empty tenant's sign-in
page.

## 5. Point the tenant's email at Mailpit

Do this **before** the first reset. Training runs workflows that name real
officers. Without a tenant-specific capture provider, practice messages can
reach real people. For the HTTPS option, follow the [Mailpit API guide](mailpit.md)
instead of configuring SMTP below.

1. Keep training email **Disabled** until the sink is ready. Configure
   [Mailpit SMTP](https://mailpit.axllent.org/docs/configuration/smtp/) with a
   trusted certificate matching the hostname, its private key and mandatory
   encryption. Restrict network access to approved senders. Use a dedicated
   training account. Rotate any previously shared or plaintext credentials
   across training, POC and UAT before enabling delivery.
2. In Platform Admin → **Tenants** → `training` → configuration, choose **SMTP**.
   Enter the listener port, dedicated username and password reference
   `tenant.training.smtp-password`. Choose the matching
   [CakePHP transport settings](https://book.cakephp.org/5.x/core-libraries/email.html).

   | Mailpit listener | SMTP host example | TLS checkbox (STARTTLS) |
   | --- | --- | --- |
   | `MP_SMTP_REQUIRE_TLS=true` | `ssl://mailpit.example.org` | Clear (encrypted from connection start) |
   | `MP_SMTP_REQUIRE_STARTTLS=true` | `mailpit.example.org` | Check |

   Verify the certificate chain and hostname from the sending network.
   A port number alone does not enable TLS. KMP rejects a plaintext tenant
   password configuration before looking up the secret.
3. Import the dedicated SMTP password using the procedure below with
   `MAILPIT_MODE=smtp`.

### Import the training mail password

Save the tenant's secret reference in Platform Admin first. The importer
reads the saved references and only fills missing secrets. Keep practice
paused until you verify capture.

| `MAILPIT_MODE` | Saved reference for `training` | Key Vault secret contents |
| --- | --- | --- |
| `smtp` | `tenant.training.smtp-password` | Dedicated Mailpit SMTP password |
| `mailpit` | `tenant.training.mailpit-password` | Password portion of the Mailpit Send API login |

Use the Azure portal to store the selected password in a dedicated Key Vault
secret readable by the admin job's managed identity. Never use the environment's
`email-smtp-password` (production's real SMTP password) or the inbox reader
credential. Keep passwords out of command arguments, templates and logs.

Set these Bash variables before running the one-off import.

- `RG` and `JOB` identify the target resource group and admin job. Production
  uses `kmp-production-rg` and `kmpprod-provision`. POC uses its own group and
  `<prefix>-migrate` job.
- `MAILPIT_MODE` selects the row above. For another tenant slug, replace
  `TRAINING` in the variable names below with the uppercase slug, replacing
  hyphens with underscores.
- `MAILPIT_SECRET_URI` is the versioned Key Vault secret identifier.
  `JOB_IDENTITY_ID` is the resource ID of the job's user-assigned identity.

```bash
(
  set -euo pipefail
  case "${MAILPIT_MODE:?}" in
    smtp)    import_var=KMP_SECRET_TENANT_TRAINING_SMTP_PASSWORD ;;
    mailpit) import_var=KMP_SECRET_TENANT_TRAINING_MAILPIT_PASSWORD ;;
    *) exit 1 ;;
  esac
  [[ "${MAILPIT_SECRET_URI:?}" == https://*.vault.azure.net/secrets/*/* ]] || exit 1
  target=(-g "${RG:?}" -n "${JOB:?}")
  workdir="$(mktemp -d)"
  trap 'rm -f "$workdir/template.json"; rmdir "$workdir"' EXIT

  az containerapp job show "${target[@]}" -o json | jq -e --arg name "$import_var" '
    if any(.properties.configuration.secrets[]?; .name == "mailpit-import")
    then error("mailpit-import already exists") else .properties.template end
    | if any(.containers[0].env[]?; .name == $name)
      then error("Import variable already exists") else . end
    | .containers[0].args = ["bin/cake", "platform", "secrets", "import-env"]
    | .containers[0].env += [{name: $name, secretRef: "mailpit-import"}]
    | {containers: [.containers[] | {image, name, command, args, env, resources}
        | with_entries(select(.value != null))]}' > "$workdir/template.json"
  az containerapp job secret set "${target[@]}" -o none \
    --secrets "mailpit-import=keyvaultref:${MAILPIT_SECRET_URI},identityref:${JOB_IDENTITY_ID:?}"
  az containerapp job start "${target[@]}" --yaml "$workdir/template.json" --query name -o tsv
)
```

The copied template preserves the job environment for this execution only.
Wait for the named execution to finish and check its import counts. Expect
`1 imported` for one new password. An existing secret is never overwritten.
After the execution finishes, even on failure, remove the temporary job
reference. Also remove it if creating the reference succeeded but starting
the job failed. Leave the Key Vault secret in place.

```bash
az containerapp job secret remove -g "${RG:?}" -n "${JOB:?}" --secret-names mailpit-import
```

Send a synthetic message and confirm it appears in the intended inbox.

## 6. Create the `training` GitHub environment and its Azure identity

The reset workflow signs in to Azure with its own OIDC identity, not
production's. That identity can start the provision job, which runs with
administrative database access, so treat it as a production credential.

1. Create the Entra application and its federated credential:

   ```bash
   app_id="$(az ad app create --display-name kmp-training-github-oidc --query appId -o tsv)"
   az ad sp create --id "$app_id"
   az ad app federated-credential create --id "$app_id" --parameters '{
     "name": "github-training-environment",
     "issuer": "https://token.actions.githubusercontent.com",
     "subject": "repo:Ansteorra/KMP:environment:training",
     "audiences": ["api://AzureADTokenExchange"]
   }'
   ```

2. Grant only what `training-reset.sh` uses: reading the job and its executions,
   and starting it. Do not use the built-in **Container Apps Jobs Operator**
   role; it also allows listing the job's secrets and opening a shell in it.

   ```bash
   sub="$(az account show --query id -o tsv)"
   job_id="$(az containerapp job show -g kmp-production-rg -n kmpprod-provision --query id -o tsv)"
   az role definition create --role-definition "{
     \"Name\": \"KMP Training Reset Operator\",
     \"Description\": \"Read and start the KMP provision job for training resets.\",
     \"Actions\": [
       \"Microsoft.App/jobs/read\",
       \"Microsoft.App/jobs/start/action\",
       \"Microsoft.App/jobs/executions/read\",
       \"Microsoft.App/jobs/execution/read\"
     ],
     \"AssignableScopes\": [\"/subscriptions/$sub/resourceGroups/kmp-production-rg\"]
   }"
   az role assignment create --assignee "$app_id" \
     --role "KMP Training Reset Operator" --scope "$job_id"
   ```

3. Create the environment. Limit it to `main`, and add a required reviewer
   (recommended): a reset is still one click plus an approval, and the
   identity's access to the provision job then can't be used without a person
   signing off. Do not reuse the `production` environment.

   ```bash
   env -u GH_TOKEN gh api -X PUT repos/Ansteorra/KMP/environments/training --input - <<'JSON'
   {
     "reviewers": [{"type": "User", "id": <reviewer-github-user-id>}],
     "deployment_branch_policy": {"protected_branches": false, "custom_branch_policies": true}
   }
   JSON
   env -u GH_TOKEN gh api -X POST repos/Ansteorra/KMP/environments/training/deployment-branch-policies \
     -f name=main -f type=branch
   ```

   Find the reviewer's ID with `gh api users/<login> --jq .id`.

4. Add the environment variables:

   ```bash
   for pair in \
     "AZURE_CLIENT_ID=$app_id" \
     "AZURE_TENANT_ID=$(az account show --query tenantId -o tsv)" \
     "AZURE_SUBSCRIPTION_ID=$sub" \
     "AZURE_RESOURCE_GROUP=kmp-production-rg" \
     "AZURE_PROVISION_JOB_NAME=kmpprod-provision" \
     "KMP_TRAINING_SOURCE_TENANT=ansteorra" \
     "KMP_TRAINING_TENANT=training"; do
     env -u GH_TOKEN gh variable set "${pair%%=*}" --env training --repo Ansteorra/KMP --body "${pair#*=}"
   done
   ```

   No secrets are needed: every training persona's password is `TestPassword`.

## 7. Run the first reset

Rehearse it first on the image you are releasing, using a
[production-shaped rehearsal](./production-shaped-rehearsal.md). POC's own
training tenant does not have production's schema or cache, and both broke the
first production reset on 1.5.18.

From the workstation, validate first, then build. Only this first run passes
`--new-training-tenant`:

```bash
bash deploy/azure/training-reset.sh --resource-group kmp-production-rg \
  --job kmpprod-provision --source ansteorra --target training \
  --new-training-tenant --dry-run
bash deploy/azure/training-reset.sh --resource-group kmp-production-rg \
  --job kmpprod-provision --source ansteorra --target training \
  --new-training-tenant
```

A rebuild takes about five minutes. If the script keeps waiting after that,
check the execution directly; the script's local wait loop can hang after the
job has finished:

```bash
az containerapp job execution list -g kmp-production-rg -n kmpprod-provision \
  --query "[0].{name:name, status:properties.status, start:properties.startTime, end:properties.endTime}" -o table
```

Read the rebuild's output in Log Analytics (`ContainerAppConsoleLogs_CL | where
ContainerGroupName_s startswith '<execution-name>'`). It arrives a few minutes
after the execution ends, and it lists any seed names that production does not
have.

The provision job reruns a failed execution once. A failed rebuild leaves the
tenant suspended and, once the first run has marked it, a training tenant. Fix
the cause, rehearse the fix, and rerun without `--new-training-tenant`.

## 8. Verify

- `https://training.amp.ansteorra.org` shows **TRN: Login** and the
  **Training environment** notice. Sign in as `admin@amp.ansteorra.org` with
  `TestPassword` and check that members, upcoming events, recommendations, and
  pending warrant approvals are there.
- `https://amp.ansteorra.org` still shows production's title, and a user who
  was signed in before the reset is still signed in.
- Trigger an email in training (for example, a password reset for a training
  persona). It appears in Mailpit and is not delivered anywhere else.
- In GitHub Actions, run **Training / Reset tenant** with **dry run** checked.
  After the reviewer approves, it signs in with the training identity and
  validates both tenants without changing anything. From then on, run it
  without dry run whenever training needs a fresh copy.

Every persona, including the administrator, signs in with `TestPassword`, and
the administrator has production's Admin role inside training. Training holds
no production people or credentials, so this is intended, but anyone who
reaches the site can sign in as an administrator.

## Removing the training kingdom

Suspend the tenant in Platform Admin, unbind and remove the hostname
(`az containerapp hostname delete`), delete the DNS records, and delete or
restrict the `training` GitHub environment and the `kmp-training-github-oidc`
application. A suspended tenant still receives release migrations.
