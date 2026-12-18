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
2. Set `MAILPIT_API_URL` to the inbox origin plus `/api/v1/send` on KMP web
   and all jobs that send mail. Set `MAILPIT_API_USERNAME` if using a username
   other than `capture`. Keep these deployment settings consistent on redeploy.
   KMP accepts HTTPS only, rejects redirects and requires a message ID.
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
4. For an entire **test-only environment** using the production entrypoint,
   set `EMAIL_DRIVER=mailpit` and supply the password portion of `send-login`
   as `MAILPIT_API_PASSWORD` through a secret reference. The main infrastructure
   template defaults to SMTP. Do not select this global mode in production.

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
