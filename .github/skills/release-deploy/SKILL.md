---
name: release-deploy
description: Perform official KMP POC and production releases. Use when the user says "push to dev", "do a release", "release to POC", "release to production", "promote to production", or asks to ship a KMP version. The release flow always updates the in-app changelog and uses the same user-facing notes for the GitHub Release.
---

# KMP Release and Deployment

Use the official Ansteorra workflows and immutable image digests. Never deploy
uncommitted local changes or bypass a failed quality gate.

## Intent: "push to dev"

This means build and deploy the selected official `dev` candidate to POC only.
Release-note preparation may be committed directly on `dev`, with a `dev` →
`main` PR holding the team's manual acceptance checklist.

1. Inspect the worktree and fetch `upstream`.
2. Resolve the requested candidate. Preserve explicitly requested dev work;
   otherwise default to the selected official `main` commit only if it can
   fast-forward `dev`. Never discard unmerged dev commits or force-push `dev`.
3. Complete the requested candidate changes and appropriate local verification,
   then push the exact committed candidate to official `refs/heads/dev`.
4. Watch `Quality Gates` for that exact `dev` push. The same suites run on both
   `main` and `dev` pushes. Pull-request checks may test a synthetic merge and
   cannot substitute for exact branch-push evidence.
5. Watch `Nightly / Dev Docker Image`. It requires successful push evidence for
   its exact SHA and source branch (`dev` for POC candidates, `main` for an
   explicit manual main build), then builds and smoke-tests one immutable
   candidate image. Its evidence lookup retries GitHub API failures up to 8 times
   in a row; if it still fails on an API error while the exact-SHA `Quality Gates`
   run passed, rerun the failed job instead of bypassing the evidence check.
   There is no scheduled application build. Full UAT in
   `verification.yml` is manual and does not deploy or replace release evidence.
6. Watch `POC / Deploy to Azure`. It imports the tested image, verifies its
   digest, runs the worker canary and migrations, cuts over web traffic, and
   aligns retained jobs. Automatic success records the POC-validated digest for
   that SHA. Its security and deployment jobs check out the triggering image
   workflow's source SHA, because `workflow_run` otherwise uses the default
   branch's commit.
   If the corrected workflow exists only on `dev`, its automatic trigger still
   uses the workflow definition on the default branch. After exact `dev` push
   quality and image-build success, a POC-only dispatch can select the `dev`
   definition with `gh workflow run nightly-deploy-azure.yml --repo Ansteorra/KMP
   --ref dev -f image_tag=dev-<candidate-short-sha>`. Confirm the official `dev`
   tip still equals the tested candidate before dispatch and confirm the run's
   head SHA afterward. The POC environment must permit the official `dev`
   branch. This route keeps the mandatory source/image security scan, canary,
   migrations, and digest checks; record its SHA/digest in the PR because manual
   dispatch does not create stable-promotion evidence.
7. Verify POC readiness, tenant and platform hosts, login, queue/worker
   processing, and the changed user journeys. Record the SHA/digest in the PR.
8. Do not merge the PR before the team's review/sign-off. POC success does not
   authorize a stable release or production changes.
9. Merge `dev` into `main` with an ancestry-preserving merge commit (or a
   fast-forward), never squash or rebase. After merge, require exact-commit
   `main` push quality evidence and POC validation of that resulting SHA.
   Fetch upstream and verify `git merge-base --is-ancestor upstream/dev upstream/main`
   then, while on `dev`, fast-forward with `git merge --ff-only upstream/main`.
   Push `dev` and repeat its image build and POC validation for the merged SHA.
   If ancestry fails, stop: a squash/rebase or divergent Dev work cannot be
   repaired by resetting Dev or merging Main back into Dev, which creates a
   different SHA. First obtain a reviewed reconciliation merge on `main` that
   contains the current Dev tip, then validate that new Main commit through the
   same fast-forward procedure. Manual POC image dispatch currently does not
   record the exact-SHA evidence tag required for stable promotion.
   Never reuse a different SHA's digest as release evidence.

## Intent: "do a release"

This means prepare user-facing notes, validate the exact candidate in POC, then
publish and promote a stable production release.

### 1. Select the release

- Use a user-supplied `v*` version when provided.
- Otherwise inspect the latest stable `v*` release. Default to the next patch
  version; require explicit user direction for a major or minor bump unless the
  existing changelog already identifies that release.
- Select the production candidate from official `main`, never from uncommitted files or a fork-only commit. Preparation and team acceptance can happen on official `dev` before merge.

### 2. Prepare one source of release notes

Before POC testing:

1. Read the sync markers in `app/CHANGELOG.md`.
2. Review commits from `LAST_SYNCED_COMMIT` through the candidate code commit.
3. Add a release section headed `## KMP <version without the leading v> — <date>`.
4. Include meaningful user-visible features, improvements, security changes,
   performance changes, and important fixes. Consolidate related commits and
   exclude CI, test-only, dependency-only, refactoring, and developer-tooling
   noise unless users are affected.
5. Update `LAST_SYNCED_COMMIT` to the candidate code commit and
   `LAST_SYNCED_DATE`.
6. Commit the changelog on the requested preparation branch (`dev` for the team-validation flow), retain the manual checklist in its PR, and get it approved and merged into `main`.
7. Treat the resulting merged `main` commit as the immutable release candidate.

The Markdown under the new KMP version heading is the canonical release body.
Use that same text in the GitHub Release; do not independently generate a second
summary that can drift from the in-app changelog. The release workflow enforces
that content match while ignoring surrounding blank lines.

### 3. Validate POC

Run the complete "push to dev" flow for the merged changelog-bearing commit.
Do not modify the candidate after POC succeeds. Any code or changelog change
creates a new candidate and requires another POC deployment.

### 4. Publish and promote production

1. Publish a non-prerelease GitHub Release with the selected `v*` tag, targeting
   the exact POC-tested commit and using the canonical changelog section as the
   release body.
2. Watch `Release Docker Image`. It verifies the successful `main` quality run
   and POC deployment for the tagged commit, then applies release tags to the
   exact POC-validated digest without rebuilding or rerunning test suites.
3. After stable image promotion succeeds, the workflow posts the same canonical
   changelog section to the release Discord channel through the
   `DISCORD_RELEASE_WEBHOOK_URL` repository secret. Prereleases are not posted.
4. Stop and surface any missing evidence, digest mismatch, or Discord delivery
   failure.
5. Wait for the user-authorized GitHub `production` environment approval. Never
   bypass or self-remove the approval gate.
6. Watch the production deployment through image import, digest verification,
   worker canary, migrations, web cutover, and retained-job alignment.
7. Verify production `/livez` and `/health`, tenant and platform hosts, login,
   queue/worker processing, active image digests, the in-app changelog, and the
   GitHub Release notes. Confirm the stable-release Discord announcement was
   delivered.

Prereleases and published tags that do not start with `v` must never promote to
the production Azure environment.

## Failure handling

- Never force-push official branches or tags.
- Never release a commit or image digest different from the POC-tested
  candidate.
- Never continue past failed quality gates, POC checks, image smoke tests,
  migrations, worker canaries, or digest checks.
- Preserve deployment snapshots and use the existing Azure cutover rollback
  behavior when a deployment fails.
- Keep production unchanged until the approval-gated production job runs.
