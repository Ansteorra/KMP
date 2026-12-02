#!/usr/bin/env bash
# =============================================================================
# training-reset.sh — rebuild the KMP training tenant in an Azure environment.
#
# Starts one execution of an existing privileged job (production: the provision
# job; POC: the migrate job) with its arguments overridden to
# `bin/cake training rebuild`. `az containerapp job start --args` would replace
# the job's environment, so the script copies the job's own template and
# changes only the arguments. The job definition is not changed. Every persona's
# password is TestPassword, as on POC.
#
# Usage:
#   deploy/azure/training-reset.sh \
#     --resource-group RG --job PROVISION_JOB \
#     --source PROD_TENANT_SLUG --target TRAINING_TENANT_SLUG \
#     [--as-of YYYY-MM-DD] [--horizon-months N] [--events N] \
#     [--recommendations N] [--dry-run] [--timeout-seconds N]
# =============================================================================
set -euo pipefail

usage() { sed -n '2,17p' "$0" | sed 's/^# \{0,1\}//'; }
die() { echo "error: $*" >&2; exit 1; }

RG="" JOB="" SOURCE="" TARGET="" AS_OF="" HORIZON="" EVENTS="" RECS="" DRY_RUN=0 TIMEOUT=1800
while [[ $# -gt 0 ]]; do
    case "$1" in
        --resource-group) RG="${2:-}"; shift 2 ;;
        --job) JOB="${2:-}"; shift 2 ;;
        --source) SOURCE="${2:-}"; shift 2 ;;
        --target) TARGET="${2:-}"; shift 2 ;;
        --as-of) AS_OF="${2:-}"; shift 2 ;;
        --horizon-months) HORIZON="${2:-}"; shift 2 ;;
        --events) EVENTS="${2:-}"; shift 2 ;;
        --recommendations) RECS="${2:-}"; shift 2 ;;
        --dry-run) DRY_RUN=1; shift ;;
        --timeout-seconds) TIMEOUT="${2:-}"; shift 2 ;;
        -h|--help) usage; exit 0 ;;
        *) die "unknown argument: $1" ;;
    esac
done

[[ -n "$RG" && -n "$JOB" && -n "$SOURCE" && -n "$TARGET" ]] || { usage >&2; exit 64; }
slug_re='^[a-z0-9](-?[a-z0-9])*$'
[[ "$SOURCE" =~ $slug_re && "$TARGET" =~ $slug_re ]] || die "tenant slugs must be lowercase letters, numbers, and hyphens"
[[ "$SOURCE" != "$TARGET" ]] || die "source and target tenants must differ"
[[ -z "$AS_OF" || "$AS_OF" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]] || die "--as-of must be YYYY-MM-DD"
for value in "$HORIZON" "$EVENTS" "$RECS" "$TIMEOUT"; do
    [[ -z "$value" || "$value" =~ ^[0-9]+$ ]] || die "numeric options must be whole numbers"
done
command -v jq >/dev/null || die "jq is required"

cake_args=(bin/cake training rebuild --source "$SOURCE" --target "$TARGET")
[[ -n "$AS_OF" ]] && cake_args+=(--as-of "$AS_OF")
[[ -n "$HORIZON" ]] && cake_args+=(--horizon-months "$HORIZON")
[[ -n "$EVENTS" ]] && cake_args+=(--events "$EVENTS")
[[ -n "$RECS" ]] && cake_args+=(--recommendations "$RECS")
if [[ "$DRY_RUN" -eq 1 ]]; then cake_args+=(--dry-run); else cake_args+=(--yes); fi

workdir="$(mktemp -d)"
trap 'rm -rf "$workdir"' EXIT
az containerapp job show -g "$RG" -n "$JOB" -o json > "$workdir/job.json"
image="$(jq -er '.properties.template.containers[0].image' "$workdir/job.json")"
echo "Using job $JOB on image $image"

args_json="$(printf '%s\n' "${cake_args[@]}" | jq -R . | jq -s .)"
# Images released before the password became fixed still require
# KMP_TRAINING_PASSWORD; it is the public TestPassword, so pass it as a value.
# Remove this once production runs a release whose rebuild ignores it.
jq --argjson args "$args_json" '
    .properties.template
    | .containers[0].args = $args
    | .containers[0].env = (
        [(.containers[0].env // [])[] | select(.name != "KMP_TRAINING_PASSWORD")]
        + [{name: "KMP_TRAINING_PASSWORD", value: "TestPassword"}]
      )
    | {containers: [.containers[] | {image, name, command, args, env, resources}
        | with_entries(select(.value != null))]}
' "$workdir/job.json" > "$workdir/template.json"

echo "Starting: ${cake_args[*]}"
execution="$(az containerapp job start -g "$RG" -n "$JOB" --yaml "$workdir/template.json" --query name -o tsv)"
[[ -n "$execution" ]] || die "the job execution did not start"
echo "Execution: $execution"

deadline=$(( $(date +%s) + TIMEOUT ))
while :; do
    status="$(az containerapp job execution show -g "$RG" -n "$JOB" --job-execution-name "$execution" \
        --query properties.status -o tsv 2>/dev/null || echo Unknown)"
    echo "  $(date -u +%H:%M:%S) $status"
    case "$status" in
        Succeeded) echo "Training rebuild succeeded."; exit 0 ;;
        Failed|Cancelled|Degraded)
            echo "Training rebuild finished with $status. Check the job execution logs in Log Analytics." >&2
            exit 1 ;;
    esac
    (( $(date +%s) < deadline )) || die "timed out waiting for $execution"
    sleep 15
done
