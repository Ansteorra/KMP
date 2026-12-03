# KMP container runtime

This directory defines the development, CI, and production container images and
their entrypoints. The supported managed runtime is the production image
deployed by [`deploy/azure`](../deploy/azure/README.md); the legacy VPC Compose
stack is documented separately as unsupported.

## File map

| Path | Role |
| --- | --- |
| `Dockerfile.base` | Pinned PHP 8.5/Apache base with application extensions and database clients |
| `build-php-extensions.sh` | Compiles PHP extensions in the cacheable `php-extensions` stage and records their runtime packages |
| `install-runtime.sh` | Refreshes OS packages, installs extension libraries and database clients, and verifies the runtime |
| `Dockerfile.prod` | Immutable application image with compiled frontend assets, production dependencies, health check, and POC seed |
| `entrypoint.prod.sh` | Production configuration, database wait, compatibility migrations/cron, and command launch |
| `Dockerfile.app` | Local-development application image |
| `entrypoint.sh` | Local-development setup and optional cron |
| `scheduler-loop.sh` | Long-running local/self-hosted scheduler loop |
| `reset-and-seed.sh` | Destructive default-POC database rebuild |
| `Dockerfile.ci` | Test image |
| `php-development.ini` | Disables opcode caching for live-mounted development and browser-test source |
| `test-development-php-cache.py` | Isolated Apache regression check for source replacements |
| `app_local.php` | Docker-oriented local configuration |
| `apache-vhost.conf` | Apache development vhost |
| `verify-php-version.php` | Branch-specific minimum security versions for container builds and final-image audits |

## PostgreSQL-only database support

All supported runtimes use PostgreSQL. Container builds omit MySQL/MariaDB
clients and PHP database extensions. The application validates merged datasource
settings, including DSN driver overrides and administrative connections, before
registering them. Use `KMP_DB_DRIVER=postgres` (or `pgsql`) and `DB_*`/`POSTGRES_*`
settings; `MYSQL_*` aliases and retired-engine URLs are unsupported. Existing
logical backup archives can still be imported into PostgreSQL; no live database
conversion is performed by this change. The nightly image smoke test uses
PostgreSQL 16. Production builds reject prebuilt runtime overrides with enabled
MySQL extensions or without `pdo_pgsql`; rebuild old bases before using them.

## Development PHP cache policy

Development and browser-test containers serve a changing, bind-mounted checkout.
Both images install `php-development.ini`, and Compose mounts it into the app,
scheduler, and administrative worker so a reused image receives the same policy.
It disables OPcache for web and CLI execution. Every request compiles the current
source, including file replacements that preserve timestamps and file sizes.
[PHP’s timestamp validation](https://www.php.net/manual/en/opcache.configuration.php)
alone cannot detect those replacements.

Production keeps OPcache enabled for immutable release images. Deploy a new image
and replace its processes when changing production code; do not mount a live
checkout into that runtime. Running `opcache_reset()` in a CLI process does not
clear Apache's separate opcode cache.

After updating this policy, recreate local application services to load the INI
mount. This preserves the database volume and does not rebuild or seed it:

```bash
docker compose --env-file app/config/.env up -d --no-deps --no-build \
  --force-recreate app scheduler admin-worker
```

Verify a rebuilt development or browser-test image:

```bash
python3 docker/test-development-php-cache.py --image kmp-app:dev
```

To verify the Compose override against an existing image before rebuilding, add
`--ini docker/php-development.ini`. The test launches an isolated Apache container
without published ports or application data. It replaces PHP source in place and
by atomic rename, preserving both modification time and content length, and
requires the next HTTP request to serve the new content. Browser-test CI runs this
check immediately after building its image.

## PHP security updates

The October 21, 2026 PHP releases fix
[CVE-2026-109618](https://github.com/php/php-src/security/advisories/GHSA-w8hw-w9fx-j79w)
and [CVE-2026-109619](https://github.com/php/php-src/security/advisories/GHSA-6wmf-4rv5-p3rp).
KMP container builds require at least PHP 8.3.36, 8.4.27, or 8.5.12 within the
corresponding supported branch. Older PHP 8.5 releases fail even though their
version number is higher than PHP 8.4.27. Prereleases and unreviewed minor
branches fail. See the [PHP advisory](https://www.php.net/archive/2026.php#2026-10-21-5).
`app/composer.json` sets `config.platform.php` to the 8.3 floor, so the
lockfile and Dependabot updates stay installable on every supported branch.
Raise it only when the version policy drops PHP 8.3.

Update the matching PHP tag and registry-verified manifest digest in both
`Dockerfile.base` and `Dockerfile.prod`. Rebuilding a digest-pinned image or
upgrading Debian packages does not update PHP compiled into the official image.
The local-development image also checks the actual interpreter before installing
dependencies. The devcontainer package build requires PHP 8.4.27 or later in 8.4.
CI and production builds check prebuilt base overrides as well as the default base.

The production/base pins select the official PHP 8.5.13 Apache/Trixie manifest
`sha256:256c25149bca6639f538ece3c5dda90684409227dec546b87ca174950569b8f1`,
verified to include Linux AMD64 and ARM64 images. Replace both pins together
when refreshing this runtime; never substitute an unverified digest or bypass
the version check. The local Bookworm tag may remain affected until its publisher
refreshes it.

For local development, `Dockerfile.app` accepts a `PHP_IMAGE` build argument.
Use it with a verified patched Apache/Bookworm image when rebuilding before the
floating upstream tag is refreshed. The version check still applies. A locally
built upstream recipe is local test evidence, not a replacement production pin.
The development image includes `jq` and Python for the complete repository
verification suite, and uses PHP's built-in OPcache when available.
Native extension builds use four jobs by default; `PHP_BUILD_JOBS` adjusts this
for development and production runtime builds.

Production and base images compile extensions in a separate `php-extensions`
stage that BuildKit can cache, because gRPC alone takes about 12 minutes to
build. The `runtime-base` stage starts again from the pinned PHP image,
refreshes Debian packages on every CI build (CI passes a unique
`KMP_RUNTIME_REFRESH` build argument to that step instead of
`--no-cache-filter`, which would also discard the extension cache), installs the shared libraries
recorded in `/opt/kmp-php-extensions/runtime-packages.txt`, and copies in only
the compiled modules and their ini files. It fails if any module has an
unresolved library or does not load. Debian keeps library ABIs stable within a
release, so cached modules stay valid as packages are patched; the weekly
uncached base build recompiles them anyway.

Development images and the production frontend build stage pin npm separately
through `NPM_VERSION`. Node distributions can bundle older vulnerable npm
dependencies even when application locks are current. Review the published npm
archive, rebuild, and scan the finished image when refreshing this pin. The
frontend builder does not copy Node or npm into the production runtime.
Generated frontend files are excluded from the Docker context so local or
previously committed hashed bundles cannot accompany the newly built assets.

```bash
docker compose --env-file app/config/.env build \
  --build-arg PHP_IMAGE=your-verified-local-php-image app
docker compose --env-file app/config/.env up -d --no-deps --no-build \
  --force-recreate app scheduler admin-worker
```

Recreating these application services preserves the database volume. Browser
test lanes can reset local databases; snapshot any local data needed beforehand.
Local scheduler and admin loops run as `www-data` after root startup setup.
The entrypoint assigns local backup storage to that user with a private parent
directory, so encrypted archives written by workers remain readable by guarded
web download actions without making the directory public.
Use `PLAYWRIGHT_BASE_URL=http://kmp.localhost:8080` for host browser tests and
resolve the tenant/platform hostnames locally. Chromium rejects navigation with
a mismatched manually supplied `Host` header on a loopback URL.

Build and scan a new application image, run the quality gates, validate the exact
image digest in POC, and promote that same digest through the existing release
approval process. Recreate all web and worker processes with the patched image.
Configuration workarounds do not establish safety, and multipart forms can remain
functional after patching. This change does not alter upload or session settings.

Run the security regression tests from the repository root:

```bash
python3 -m unittest discover -s security -p 'test_*.py'
```

The PHP boundary tests use the local `php` command, or an existing local PHP image
when `KMP_TEST_PHP_IMAGE` is set. The test container has no network and mounts only
the version checker read-only. This does not restart the development stack.

## Managed Azure process model

Production final images remove SUID/SGID from `/usr/bin/mount` and
`/usr/bin/umount`, with build-time assertions for both files. Azure mounts
volumes outside the application; web users do not need elevated mount helpers.
The ordinary commands remain executable. This reduces a local escalation
precondition, but does not patch libmount or restrict callers already running as
root/with capabilities. Do not use privileged `nsenter --join-cgroup` against
untrusted targets until the affected tooling is patched. See the
[1.5.13 native review](../security/reviews/1.5.13-native.md) for residual risks
and verification limits.

All managed roles use the same production image digest but different commands:

| Role | Contract |
| --- | --- |
| Web | Apache serves requests; `KMP_SKIP_MIGRATIONS=true` and `KMP_SKIP_CRON=true` |
| Migration job | Runs the complete ordered application, platform, secret, key, tenant-fleet, and cache migration chain |
| Unified worker job | Runs one bounded `platform worker run` cycle every three minutes |
| Provision job | Manual command shape for a named tenant |
| POC restore job | Runs `/opt/kmp/reset-and-seed.sh` against disposable default POC data |
| `sched-*` jobs | Parked compatibility shapes; stored platform schedules are authoritative |

The deployment-authoritative migration command is:

```bash
bin/cake migrations migrate \
  && bin/cake schema_cache clear \
  && bin/cake updateDatabase \
  && bin/cake platform_migrate migrate \
  && bin/cake schema_cache clear --connection platform \
  && bin/cake platform secrets import-env \
  && bin/cake platform backup-keys ensure --allow-read-only \
  && bin/cake tenant migrate --all --include-suspended --fail-fast \
  && bin/cake cache clear _cake_model_
```

The unified worker command is:

```bash
bin/cake platform worker run \
  --schedule-limit 100 \
  --max-jobs 100 \
  --max-runtime 45 \
  --cycle-budget 240 \
  --platform-limit 1 \
  --json
```

Do not replace it with `queue run`; that command sees only the current default
datasource and is not a tenant-fleet worker.

## Production entrypoint boundaries

`entrypoint.prod.sh`:

1. writes `config/app_local.php` from runtime environment values;
2. validates PostgreSQL configuration and waits for the default database;
3. prepares writable runtime directories;
4. optionally runs a historical application migration pass;
5. optionally installs in-container cron; and
6. executes the requested process, normally `apache2-foreground`.

The PostgreSQL readiness probe extracts only the host and port from
`DATABASE_URL`. The probe must not pass CakePHP-specific options such as `ssl`
and `ssl_mode` to `pg_isready`. The application retains the complete URL and its
authentication/TLS settings; the readiness probe only checks server availability.

The entrypoint's compatibility migration path deliberately tolerates several
migration failures and does not include the full platform/tenant sequence.
Therefore it is not a deployment gate. Managed web revisions disable it, and
the dedicated migration job's explicit chained command determines deployment
success. The migration job may still execute the compatibility pass before its
explicit command because it uses the same entrypoint.

The entrypoint's cron mode is for legacy/self-hosted compatibility. Managed
Azure keeps cron out of the web process and uses the unified Container Apps Job.
Running both creates competing schedulers.

## Health endpoints

The production image's Docker health check calls `/livez`:

- `/livez` is static process liveness and does not prove database/cache
  readiness.
- `/health` checks the configured database and required cache/session backend.
- `/platform-admin/health` is the privileged platform view when Platform Admin
  is enabled and the request uses an allowed administration host.

Deployment probes must test `/livez` and `/health` separately.

## POC seed boundary

`Dockerfile.prod` bundles
`deploy/azure/seed/nightly-seed.kmpbackup` and
`reset-and-seed.sh`. The script drops/recreates only the configured default
application database, restores the logical `.kmpbackup` archive, resets all
member passwords to the POC password, and clears caches.

It does not restore the platform database or a tenant fleet. Never run it
against production or customer data. See the
[seed contract](../deploy/azure/seed/README.md).

## Secrets and writable data

Activity artwork uses the separate public asset store described in
[`app/docs/gathering-activities.md`](../app/docs/gathering-activities.md). Entrypoints create
`/var/www/html/webroot/public-assets` for app writes and direct anonymous static reads.
Local Compose keeps this directory on the app bind mount. Production deployments using
`PUBLIC_ASSETS_ADAPTER=local` must mount persistent shared storage there; Azure/CDN deployments
should set the dedicated public container and absolute base URL. Uploaded artwork is excluded
from Docker build inputs and must never be copied from a developer checkout into an image.

Do not bake `.env` files, database URLs, keys, or credentials into an image.
Azure supplies Key Vault references and managed-identity configuration at
runtime. `config/app_local.php` is generated inside the container and must not be
treated as a durable secret store.

Logs, temporary files, uploaded images, and image-cache paths are writable
runtime data. In managed Azure they are replica-local unless the application
uses its configured document-storage adapter. Replica replacement can discard
local cache/log state; customer documents belong in managed storage.

## Contract verification

From the repository root:

```bash
bash deploy/azure/test-runtime-contract.sh
```

This checks the web skip flags, ordered migration command, unified worker
arguments, and retained job shape. Build/test changes should also follow the
verification commands in [`docker/AGENTS.md`](AGENTS.md).

Grid email subscriptions use the tenant-scoped `grid-subscriptions` platform schedule.
Single-tenant local scheduling invokes `bin/cake grid_subscriptions_enqueue` every
15 minutes; both modes deliver through the existing queue worker.
