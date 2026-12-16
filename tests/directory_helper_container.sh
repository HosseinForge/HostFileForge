#!/usr/bin/env bash
# A self-contained acceptance image built from the runner's PHP. No image pull.
set -euo pipefail
umask 022
build=$(mktemp -d)
trap 'rm -rf -- "$build"' EXIT

root="$build/root"
mkdir -p "$root/app" "$root/usr/bin" "$root/usr/local/bin" "$root/other" "$root/tmp"
php_path=$(command -v php)
cp -L "$php_path" "$root/usr/bin/php"
cc -std=c17 -O2 -Wall -Wextra -Werror -static ops/directory-noreplace.c -o "$root/usr/local/bin/hff-directory"
chmod 0555 "$root/usr/local/bin/hff-directory"
sha256sum "$root/usr/local/bin/hff-directory" | cut -d' ' -f1 > "$root/app/helper.sha256"
git archive HEAD | tar -xf - -C "$root/app"

dependencies() {
    ldd "$1" | awk '/=> \/[^ ]+/ { print $3 } /^[[:space:]]*\// { print $1 }' |
        while IFS= read -r library; do
            install -D -m 0555 "$library" "$root$library"
        done
}
dependencies "$php_path"
php_options=(-n -d ffi.enable=false)
if ! php -n -r 'exit(function_exists("posix_geteuid") ? 0 : 1);'; then
    extension=$(php -r 'echo ini_get("extension_dir"), "/posix.so";')
    install -D -m 0444 "$extension" "$root/posix.so"
    dependencies "$extension"
    php_options+=(-d extension=/posix.so)
fi

cat > "$build/Dockerfile" <<'DOCKERFILE'
FROM scratch
COPY --chown=0:0 root/ /
USER 65534:65534
WORKDIR /app
ENTRYPOINT ["/usr/bin/php"]
DOCKERFILE

image=$(docker build --network none --quiet "$build")
run_fixture() {
    docker run --rm --network none --read-only --cap-drop ALL --security-opt no-new-privileges \
        --tmpfs /tmp:rw,noexec,nosuid,nodev,mode=1777 --tmpfs /other:rw,noexec,nosuid,nodev,mode=1777 \
        "$image" "${php_options[@]}" "$@"
}
run_fixture /app/tests/directory_helper_acceptance.php
run_fixture -d disable_functions=proc_open /app/tests/directory_helper_acceptance.php proc-disabled
