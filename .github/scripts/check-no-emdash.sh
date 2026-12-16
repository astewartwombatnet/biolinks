#!/usr/bin/env bash
# Em dashes and en dashes are banned from user facing copy and from CLAUDE.md.
set -uo pipefail

hits=$(grep -rnE $'—|–' readme.txt README.md CLAUDE.md languages includes templates assets/admin.js assets/front.js 2>/dev/null \
  | grep -v 'assets/vendor' || true)

if [ -n "$hits" ]; then
  printf 'FAIL  em dash or en dash found in user facing copy:\n%s\n' "$hits" >&2
  exit 1
fi

printf 'ok    no em dash or en dash in user facing copy or CLAUDE.md\n'
