#!/usr/bin/env bash
# Builds only runtime plugin files; never packages a WordPress installation.
set -euo pipefail
cd "$(dirname "$0")/.."
version="$(sed -nE 's/^ \* Version: ([^[:space:]]+).*/\1/p' trans.php)"
[[ "$version" =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(-rc\.[1-9][0-9]*)?$ ]] || { echo "Invalid version" >&2; exit 1; }
grep -Fq "define( 'TRANS_VERSION', '$version' );" trans.php
if [[ $# -gt 0 && "$1" != "v$version" ]]; then echo "Tag/version mismatch" >&2; exit 1; fi
for dir in includes assets; do
  if [[ -n "$(find "$dir" -type l -print -quit)" ]]; then echo "Symlinks not allowed in runtime" >&2; exit 1; fi
done
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/Trans/includes" "$tmp/Trans/assets" dist
for file in trans.php LICENSE.txt PRIVACY.md readme.txt; do
  [[ -f "$file" && ! -L "$file" ]] || exit 1
  cp "$file" "$tmp/Trans/$file"
done
for file in includes/*.php; do cp "$file" "$tmp/Trans/includes/"; done
for file in assets/*.css assets/*.js; do cp "$file" "$tmp/Trans/assets/"; done
find "$tmp/Trans" -name '*.php' -exec php -l {} \; > "$tmp/lint.log"
if grep -qv '^No syntax errors detected' "$tmp/lint.log"; then cat "$tmp/lint.log"; exit 1; fi
(cd "$tmp" && zip -q -r Trans.zip Trans)
unzip -tq "$tmp/Trans.zip"
cp "$tmp/Trans.zip" "dist/Trans-$version.zip"
cp "$tmp/Trans.zip" dist/Trans.zip
(cd dist && shasum -a 256 Trans.zip > Trans.zip.sha256)
echo "Built dist/Trans-$version.zip"
