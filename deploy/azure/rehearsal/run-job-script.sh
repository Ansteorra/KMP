#!/usr/bin/env bash
# =============================================================================
# run-job-script.sh — run one script in a one-off execution of a Container Apps job.
#
# Copies the job's own template, so the image, environment, and secrets stay as
# they are, and replaces only the container arguments: the job's entrypoint runs
# the script from /var/www/html. The job definition is not changed. A failed
# execution reruns as many times as the job's replicaRetryLimit allows, so
# scripts must be safe to rerun.
#
# Usage:
#   deploy/azure/rehearsal/run-job-script.sh --resource-group RG --job JOB \
#     --script FILE [--attach NAME=FILE]... [--env NAME=VALUE]... \
#     [--secret-env NAME=JOB_SECRET]... [--workspace WORKSPACE_ID] \
#     [--timeout-seconds N]
#
# A FILE ending in .php runs with php, anything else with sh. Each --attach
# passes a file in environment variable NAME; the script writes it out with
# printf '%s' "$NAME" > /tmp/file. --secret-env maps NAME to a secret that
# already exists on the job. With --workspace (a Log Analytics workspace ID) the
# execution's console output is printed when it arrives, a few minutes after
# the execution ends. Container Apps rewrites "$$" to "$" and expands "$(NAME)"
# in environment values, so scripts must not contain either.
# =============================================================================
set -euo pipefail

usage() { sed -n '2,25p' "$0" | sed 's/^# \{0,1\}//'; }
die() { echo "error: $*" >&2; exit 1; }

RG="" JOB="" SCRIPT="" WORKSPACE="" TIMEOUT=3600
attach=() envs=() secret_envs=()
while [[ $# -gt 0 ]]; do
    case "$1" in
        --resource-group) RG="${2:-}"; shift 2 ;;
        --job) JOB="${2:-}"; shift 2 ;;
        --script) SCRIPT="${2:-}"; shift 2 ;;
        --attach) attach+=("${2:-}"); shift 2 ;;
        --env) envs+=("${2:-}"); shift 2 ;;
        --secret-env) secret_envs+=("${2:-}"); shift 2 ;;
        --workspace) WORKSPACE="${2:-}"; shift 2 ;;
        --timeout-seconds) TIMEOUT="${2:-}"; shift 2 ;;
        -h|--help) usage; exit 0 ;;
        *) die "unknown argument: $1" ;;
    esac
done

[[ -n "$RG" && -n "$JOB" && -n "$SCRIPT" ]] || { usage >&2; exit 64; }
[[ -f "$SCRIPT" ]] || die "script not found: $SCRIPT"
[[ "$TIMEOUT" =~ ^[0-9]+$ ]] || die "--timeout-seconds must be a whole number"
command -v jq >/dev/null || die "jq is required"
name_re='^[A-Z_][A-Z0-9_]*$'

interpreter="sh"
[[ "$SCRIPT" == *.php ]] && interpreter=php

# Every value goes through jq, so no file content or value is interpolated into JSON by hand.
extra='[]'
add_env() { extra="$(jq --arg n "$1" --arg k "$2" --arg v "$3" '. + [{name: $n, ($k): $v}]' <<<"$extra")"; }
add_env KMP_JOB_SCRIPT value "$(cat "$SCRIPT")"
for item in ${attach[@]+"${attach[@]}"}; do
    name="${item%%=*}" file="${item#*=}"
    [[ "$name" =~ $name_re && -f "$file" ]] || die "--attach needs NAME=FILE with an existing file: $item"
    add_env "$name" value "$(cat "$file")"
done
for item in ${envs[@]+"${envs[@]}"}; do
    name="${item%%=*}"
    [[ "$item" == *=* && "$name" =~ $name_re ]] || die "--env needs NAME=VALUE: $item"
    add_env "$name" value "${item#*=}"
done
for item in ${secret_envs[@]+"${secret_envs[@]}"}; do
    name="${item%%=*}"
    [[ "$item" == *=* && "$name" =~ $name_re ]] || die "--secret-env needs NAME=JOB_SECRET: $item"
    add_env "$name" secretRef "${item#*=}"
done

workdir="$(mktemp -d)"
trap 'rm -rf "$workdir"' EXIT
az containerapp job show -g "$RG" -n "$JOB" -o json > "$workdir/job.json"
echo "Using job $JOB on image $(jq -er '.properties.template.containers[0].image' "$workdir/job.json")"

run="printf '%s' \"\$KMP_JOB_SCRIPT\" > /tmp/kmp-job-script && cd /var/www/html && $interpreter /tmp/kmp-job-script"
jq --argjson extra "$extra" --arg run "$run" '
    .properties.template
    | .containers[0].args = ["/bin/sh", "-c", $run]
    | ($extra | map(.name)) as $names
    | .containers[0].env = ([.containers[0].env[]? | select(.name as $n | $names | index($n) | not)] + $extra)
    | {containers: [.containers[] | {image, name, command, args, env, resources}
        | with_entries(select(.value != null))]}
' "$workdir/job.json" > "$workdir/template.json"

# The CLI prints warnings on success; only a bare execution name counts as started.
execution="$(az containerapp job start -g "$RG" -n "$JOB" --yaml "$workdir/template.json" \
    --query name -o tsv 2>"$workdir/start.err" | tail -1 || true)"
[[ "$execution" =~ ^[a-z0-9-]+-[a-z0-9]+$ ]] || { cat "$workdir/start.err" >&2; die "the execution did not start"; }
echo "Execution: $execution"

deadline=$(( $(date +%s) + TIMEOUT ))
while :; do
    status="$(az containerapp job execution show -g "$RG" -n "$JOB" --job-execution-name "$execution" \
        --query properties.status -o tsv 2>/dev/null || echo Unknown)"
    case "$status" in
        Succeeded|Failed|Stopped|Cancelled|Degraded) break ;;
    esac
    (( $(date +%s) < deadline )) || die "timed out waiting for $execution"
    sleep 15
done
echo "Status: $status"

if [[ -n "$WORKSPACE" ]]; then
    query="ContainerAppConsoleLogs_CL | where ContainerGroupName_s startswith '$execution'
        | order by TimeGenerated asc | project TimeGenerated, Log_s"
    previous=-1
    for _ in $(seq 1 40); do
        count="$(az monitor log-analytics query -w "$WORKSPACE" --analytics-query "$query" -o json 2>/dev/null \
            | jq 'length' 2>/dev/null || echo 0)"
        # Output arrives in batches; stop once it is present and has stopped growing.
        [[ "$count" -gt 0 && "$count" -eq "$previous" ]] && break
        previous="$count"
        sleep 30
    done
    az monitor log-analytics query -w "$WORKSPACE" --analytics-query "$query" -o json \
        | jq -r '.[] | "\(.TimeGenerated[11:19]) \(.Log_s)"'
fi

[[ "$status" == Succeeded ]]
