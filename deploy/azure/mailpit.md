# Mailpit capture over HTTPS

Use this inbox for synthetic POC and training mail. Anyone with the inbox
login can see every captured message. Keep live member mail on its normal
provider. Do not enable forwarding or relay. The Mailpit deployment does not
modify KMP, change an existing tenant, or replace the SMTP VM.

## Deploy an independent inbox

[mailpit.bicep](mailpit.bicep) targets an existing Container Apps environment.
Use an unused app and mount name for the first deployment. Pass
`environmentName`, `location`, `appName`, and two **secure** parameters
through the deployment system or a protected temporary parameter file.
Use distinct randomly generated passwords and one line per auth file.

| Parameter | Container App secret | Auth file contents | Purpose |
| --- | --- | --- | --- |
| `uiAuth` | `inbox-login` | `reader:<password>` | Inbox operators only |
| `sendAuth` | `send-login` | `capture:<password>` | KMP Send API only |

Keep these values out of source control, logs and command arguments. Reuse
the existing credentials on redeployment unless deliberately rotating them.
The deployment output `inboxUrl` is the HTTPS inbox address.

```bash
az deployment group create --resource-group "$POC_GROUP" \
  --template-file deploy/azure/mailpit.bicep \
  --parameters "@$PROTECTED_PARAMETER_FILE" \
  --query properties.outputs.inboxUrl.value -o tsv
```

The app accepts HTTPS on 443 and routes it to Mailpit on 8025. SMTP is bound
to loopback. The app scales between zero and one replica. A dedicated Standard
LRS Azure Files share holds the SQLite database. The share uses `nobrl` and
Mailpit disables WAL per the [storage guidance](https://mailpit.axllent.org/docs/configuration/email-storage/).
Keep one writer. Quiesce the inbox and stop the old revision before replacing
its image or storage. Retention is bounded by 500 messages and seven days.
Closing the inbox browser tab allows idle scale-down.

## Select capture in KMP

1. Deploy a KMP build with `MailpitApiTransport` to all web and job processes
   before selecting this provider. Older builds can treat unknown modes as
   platform defaults. Pause training and drain pending practice mail during
   a switch. Do not mix old and new workers.
2. Save the [deployment inputs](#keep-capture-on-infrastructure-updates)
   for web and jobs before switching. KMP accepts HTTPS only, rejects
   redirects and requires a message ID.
3. For a **single existing training tenant**, leave the platform driver alone.
   After onboarding, choose **Mailpit API (test inbox only)** in Platform Admin
   and set the API credential reference to `tenant.training.mailpit-password`
   (substitute the actual slug). Confirm the change with a reason and a fresh
   TOTP. The endpoint is platform-owned. Follow the
   [training mail import procedure](training-production-runbook.md#import-the-training-mail-password)
   with `MAILPIT_MODE=mailpit`. Store only the password portion of `send-login`
   in Key Vault. Pass the secret URI and the job identity to Azure CLI.
   Never put a password in command arguments or use the inbox reader login
   or production SMTP credential. Missing credentials block delivery.
4. For an entire **test-only environment**, use the global capture settings
   below. Existing tenant overrides still take precedence.

## Keep capture on infrastructure updates

Full deployments replace the web and job environment lists. Save these
non-secret settings in the deployment inputs and supply them on **every**
full deployment. Without them the template defaults to SMTP with no API
endpoint, even if someone previously configured the endpoint in Azure.

```dotenv
MAILPIT_API_URL=https://mailpit.example.org/api/v1/send
MAILPIT_API_USERNAME=capture
```

- **Training in production** — Export both values for
  [production.bicepparam](production.bicepparam). It pins `emailDriver` to
  `smtp`. Training uses its imported tenant password. The template adds no
  global Mailpit password to web or jobs.
- **POC or staging** — For global capture, also set `EMAIL_DRIVER=mailpit`.
  Save the three values in the private `nightly.env` used by POC bootstrap,
  or export them for [staging.bicepparam](staging.bicepparam). Before enabling
  the runtime, store only the password portion of `send-login` as
  `mailpit-api-password` in the KMP **runtime** Key Vault. For a new vault,
  use the [infrastructure-only phase](security-rollout.md) first. Web and
  jobs resolve `MAILPIT_API_PASSWORD` through their own managed identities.
  The template references the versionless secret and never writes it.
- **Direct template deployment** — Pass `mailpitApiUrl`, `mailpitApiUsername`
  and `emailDriver` to [main.bicep](main.bicep). Never pass the send password
  as a deployment argument.

Before resuming practice mail, check the driver, endpoint and send username
on web and the queue job. Confirm the password reference for global capture,
then verify delivery below. Do not rerun bootstrap just to switch mail.

## Verify delivery

Verify anonymous reads and sends return 401 and the send login cannot read the
inbox. Test a synthetic message through the normal queue, including both body
formats and an attachment. If a request times out or the reply lacks a message
ID, KMP reports failure without switching to SMTP. Mailpit may already have
captured the message. The mail queue allows one automatic retry by default.
Check the inbox for the subject and recipient and check the job's status
before manually retrying. A second send can create a duplicate.

Check the message survives scale-down and confirm
that normal production tenants retain their provider. If rolling back, restore
the training tenant's previous authenticated Mailpit SMTP configuration and
verify capture **before** reverting KMP. Never roll training back to real mail.
