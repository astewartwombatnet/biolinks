#!/usr/bin/env bash
# The shipped plugin is the tracked tree minus the paths in .distignore. The CI
# Plugin Check job stages it with that file, and so do the release zip and the
# SVN sync in CLAUDE.md. Repo-only tooling must stay out of it: Plugin Check
# raises an ERROR on hidden files and on application files such as .sh, and the
# bench under tests/ holds WordPress core plus a symlink back to the repo.
set -uo pipefail
cd "$(dirname "$0")/../.."

fail=0
err() { printf 'FAIL  %s\n' "$*" >&2; fail=1; }
ok()  { printf 'ok    %s\n' "$*"; }

[ -f .distignore ] || { err ".distignore is missing"; exit 1; }

grep -q -- "--exclude-from=.distignore" .github/workflows/ci.yml \
  || err "ci.yml does not stage the plugin with --exclude-from=.distignore"

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
checkout="$work/checkout"
stage="$work/biolinks"
mkdir -p "$checkout" "$stage"
# Copy only tracked files, as actions/checkout sees them, then stage the way CI does.
git ls-files -z | tar --null -T - -cf - | tar -xf - -C "$checkout"
cp .distignore "$checkout/"
rsync -a --delete --exclude-from="$checkout/.distignore" "$checkout/" "$stage/" \
  || err "staging the plugin with rsync failed"

leaks=$(cd "$stage" && find . \( -type f -o -type l \) | sed 's|^\./||' | sort \
  | grep -E '(^|/)\.|\.(sh|phar)$|^tests/|(^|/)composer\.(json|lock)$|^(README\.md|CLAUDE\.md|Makefile)$')
if [ -n "$leaks" ]; then
  err "repo-only files would ship:"
  printf '        %s\n' $leaks >&2
fi

for required in biolinks.php readme.txt uninstall.php includes templates languages assets; do
  [ -e "$stage/$required" ] || err "$required is missing from the staged plugin"
done

[ "$fail" -eq 0 ] && ok "staged plugin holds $(find "$stage" -type f | wc -l) files and no repo-only tooling"
exit "$fail"
