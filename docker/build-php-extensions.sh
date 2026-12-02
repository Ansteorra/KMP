#!/bin/sh
# Compiles KMP's PHP extensions in the cacheable php-extensions build stage.
# Outputs the modules and docker-php-ext-*.ini files in their standard paths,
# plus a manifest of loaded module names and the Debian packages that own the
# shared libraries those modules need at runtime.
set -eu

php /usr/local/bin/verify-kmp-php-version.php

# Compile against current Debian headers; runtime-base refreshes packages again.
export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get -y --with-new-pkgs --no-install-recommends -o Dpkg::Options::=--force-confold upgrade

install-php-extensions \
        bcmath \
        bz2 \
        gd \
        grpc-1.82.0 \
        intl \
        opcache \
        pdo_pgsql \
        protobuf-5.36.1 \
        redis-6.3.0 \
        zip \
        apcu-5.1.28 \
        yaml-2.3.0

manifest_dir=/opt/kmp-php-extensions
mkdir -p "$manifest_dir"

# Module names as reported by extension_loaded(); keep in step with the list above.
printf '%s\n' bcmath bz2 gd grpc intl 'Zend OPcache' pdo_pgsql protobuf redis zip apcu yaml \
    > "$manifest_dir/modules.txt"

extension_dir="$(php -r 'echo ini_get("extension_dir");')"
work_dir="$(mktemp -d)"

for module in "$extension_dir"/*.so; do
    ldd "$module"
done > "$work_dir/ldd.txt"
if grep -q 'not found' "$work_dir/ldd.txt"; then
    echo 'A compiled PHP extension has an unresolved shared library.' >&2
    exit 1
fi
awk '$2 == "=>" && $3 ~ /^\// { print $3 } $1 ~ /^\// { print $1 }' "$work_dir/ldd.txt" \
    | sort -u > "$work_dir/libraries.txt"

# Resolve each library to its owning package, trying usrmerge path variants.
: > "$work_dir/packages.txt"
while read -r library; do
    owner=''
    for candidate in "$library" "$(readlink -f "$library")" "/usr$library"; do
        if owner="$(dpkg-query -S "$candidate" 2>/dev/null | grep -v '^diversion ' | head -n 1)" && [ -n "$owner" ]; then
            break
        fi
        owner=''
    done
    if [ -z "$owner" ]; then
        echo "No Debian package owns $library; runtime-base cannot install it." >&2
        exit 1
    fi
    # "pkg:arch: /path" or "pkg-a, pkg-b: /path" -> first package name.
    printf '%s\n' "${owner%%:*}" | cut -d, -f1 >> "$work_dir/packages.txt"
done < "$work_dir/libraries.txt"

sort -u "$work_dir/packages.txt" > "$manifest_dir/runtime-packages.txt"
test -s "$manifest_dir/runtime-packages.txt"
rm -rf "$work_dir"

echo 'Runtime packages for compiled PHP extensions:'
cat "$manifest_dir/runtime-packages.txt"
