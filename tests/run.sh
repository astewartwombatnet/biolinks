#!/usr/bin/env bash
# Usage: tests/run.sh [pattern]   runs tests/integration/test-*<pattern>*.php
set -uo pipefail

tests="$(cd "$(dirname "$0")" && pwd)"
bench="$tests/bench"
core="$bench/vendor/johnpbloch/wordpress-core"
pattern="${1:-}"
export WP_CLI_ALLOW_ROOT=1

"$bench/setup.sh" || { echo "FAIL  bench setup" >&2; exit 1; }

log="${TMPDIR:-/tmp}/biolinks-bench-server.log"
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8089 -t "$core" >"$log" 2>&1 &
server=$!
trap 'kill "$server" 2>/dev/null; wait "$server" 2>/dev/null' EXIT

for _ in $(seq 1 50); do
  curl -s -o /dev/null --noproxy '*' http://127.0.0.1:8089/ && break
  sleep 0.1
done

shopt -s nullglob
files=("$tests"/integration/test-*"$pattern"*.php)
if [ "${#files[@]}" -eq 0 ]; then
  echo "FAIL  no test matches '$pattern'" >&2
  exit 1
fi

failed=0
for file in "${files[@]}"; do
  printf '== %s\n' "$(basename "$file")"
  "$bench/vendor/bin/wp" --path="$core" eval-file "$file" || failed=1
done

exit "$failed"
