#!/usr/bin/env bash
set -euo pipefail

if [[ "${GITHUB_ACTIONS:-}" != true || "${RUNNER_OS:-}" != Linux || $# -eq 0 ]]; then
    echo "Use this installer on a hosted Linux runner with explicit browser names." >&2
    exit 64
fi
for browser in "$@"; do
    case "$browser" in
        chromium|firefox|webkit) ;;
        *) echo "Unsupported browser: $browser" >&2; exit 64 ;;
    esac
done

# Per-attempt limits; healthy installs take under a minute. The workflow step's own
# timeout must stay above the worst case (all attempts plus kill grace).
deps_attempts="${KMP_BROWSER_DEPS_ATTEMPTS:-3}"
deps_seconds="${KMP_BROWSER_DEPS_SECONDS:-150}"
download_attempts="${KMP_BROWSER_DOWNLOAD_ATTEMPTS:-2}"
download_seconds="${KMP_BROWSER_DOWNLOAD_SECONDS:-150}"
kill_grace="${KMP_BROWSER_KILL_GRACE:-3}"
recovery_seconds="${KMP_BROWSER_RECOVERY_SECONDS:-10}"
for value in "$recovery_seconds" "$deps_attempts" "$deps_seconds" "$download_attempts" "$download_seconds"; do
    [[ "$value" =~ ^[1-9][0-9]*$ ]] || { echo "Browser install attempts and limits must be positive whole numbers." >&2; exit 64; }
done
[[ "$kill_grace" =~ ^[0-9]+$ ]] || { echo "The kill grace must be a whole number of seconds." >&2; exit 64; }

# Only change the hosted runner's existing mirror list, retaining its Ubuntu keyring and suites.
if ! sudo test -f /etc/apt/apt-mirrors.txt \
    || ! sudo grep -Fq 'mirror+file:/etc/apt/apt-mirrors.txt' /etc/apt/sources.list.d/ubuntu.sources; then
    echo "Expected the GitHub Ubuntu runner's signed archive mirror configuration." >&2
    exit 1
fi
codename="$(. /etc/os-release && echo "${VERSION_CODENAME:-}")"
if [[ ! "$codename" =~ ^[a-z]+$ ]]; then
    echo "Could not determine the runner's Ubuntu codename." >&2
    exit 1
fi

# APT waits out every timeout and retry per index file on a stalled mirror, so
# list only mirrors that serve this suite's signed index promptly right now.
mirrors=()
for mirror in \
    https://mirrors.edge.kernel.org/ubuntu/ \
    http://azure.archive.ubuntu.com/ubuntu/ \
    https://archive.ubuntu.com/ubuntu/ \
    https://security.ubuntu.com/ubuntu/; do
    if curl --fail --silent --location --max-time 10 --output /dev/null \
        "${mirror}dists/${codename}/InRelease"; then
        mirrors+=("$mirror")
    else
        echo "Skipping unresponsive Ubuntu mirror: $mirror" >&2
    fi
done
if [[ ${#mirrors[@]} -eq 0 ]]; then
    echo "No Ubuntu archive mirror responded." >&2
    exit 1
fi
printf '%s\n' \
    'Acquire::Retries "2";' \
    'Acquire::http::Timeout "15";' \
    'Acquire::https::Timeout "15";' \
    'APT::Update::Error-Mode "any";' \
    | sudo tee /etc/apt/apt.conf.d/80-kmp-ci-browser-network >/dev/null

write_mirror_list() {
    local index
    for index in "${!mirrors[@]}"; do
        printf '%s\tpriority:%d\n' "${mirrors[$index]}" "$((index + 1))"
    done | sudo tee /etc/apt/apt-mirrors.txt >/dev/null
}

# A mirror can pass the probe and then stall part-way through an index or package
# transfer; APT's timeouts do not catch a slow trickle. So every attempt has its own
# time limit, and a retry moves the mirror that was first to the end of the list.
stop_package_manager() {
    # APT runs as root in its own session, so the time limit does not reach it.
    sudo pkill -TERM -x apt-get || true
    sudo pkill -TERM -f '^/usr/lib/apt/methods/' || true
    sleep "$kill_grace"
    sudo pkill -KILL -x apt-get || true
    sudo pkill -KILL -f '^/usr/lib/apt/methods/' || true
    # A stall during package installation can leave dpkg part-way; finish it so the retry can run.
    sudo timeout --kill-after=3 "$recovery_seconds" dpkg --configure -a || true
}

cd "$(dirname "${BASH_SOURCE[0]}")/../../app"
status=0
for ((attempt = 1; attempt <= deps_attempts; attempt++)); do
    write_mirror_list
    status=0
    timeout --kill-after=10 "$deps_seconds" npx --no-install playwright install-deps "$@" || status=$?
    [[ "$status" -eq 0 ]] && break
    if [[ "$status" -eq 124 || "$status" -eq 137 ]]; then
        echo "Browser dependency install attempt $attempt timed out after ${deps_seconds}s (first mirror: ${mirrors[0]})." >&2
        stop_package_manager
    else
        echo "Browser dependency install attempt $attempt failed with exit $status (first mirror: ${mirrors[0]})." >&2
    fi
    if [[ ${#mirrors[@]} -gt 1 ]]; then
        mirrors=("${mirrors[@]:1}" "${mirrors[0]}")
    fi
done
[[ "$status" -eq 0 ]] || exit "$status"

for ((attempt = 1; attempt <= download_attempts; attempt++)); do
    status=0
    timeout --kill-after=10 "$download_seconds" npx --no-install playwright install "$@" || status=$?
    [[ "$status" -eq 0 ]] && exit 0
    echo "Browser download attempt $attempt failed with exit $status." >&2
done
exit "$status"
