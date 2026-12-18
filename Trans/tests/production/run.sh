#!/usr/bin/env bash
# Run from any directory. Requires Docker Compose, local WordPress core and plugins.
set -euo pipefail
plugin_root="$(cd "$(dirname "$0")/../.." && pwd -P)"
source_root="${WP_ROOT:-$(dirname "$plugin_root")/site}"
mode="${1:-all}"
case "$mode" in all|parent|child) ;; *) echo 'Usage: run.sh [all|parent|child]' >&2; exit 2;; esac
# Fresh database and file tree per theme; no residue from earlier tests.
if [[ "$mode" == all ]]; then
  if [[ "${TRANS_PHASE6_COLLECT:-0}" == 1 ]]; then
    parent_rc=0 child_rc=0
    bash "$0" parent || parent_rc=$?
    bash "$0" child || child_rc=$?
    printf 'Matrix exit status: parent=%s child=%s\n' "$parent_rc" "$child_rc"
    [[ "$parent_rc" == 0 && "$child_rc" == 0 ]]
    exit $?
  fi
  bash "$0" parent
  bash "$0" child
  exit 0
fi
# Check daemon access BEFORE copying files or creating any resources.
docker info --format '{{.ServerVersion}}' >/dev/null
export TRANS_FIXTURE_UID="$(id -u)" TRANS_FIXTURE_GID="$(id -g)"
TRANS_FIXTURE_ROOT="$(mktemp -d "${TMPDIR:-/tmp}/trans-phase6.XXXXXXXX")"
project="trans-phase6-$(date +%s)-$$"
compose=(docker compose -p "$project" -f "$plugin_root/tests/production/compose.yml")
cleanup() {
  local status=$?
  trap - EXIT
  if ! "${compose[@]}" down --volumes --remove-orphans; then
    echo "Cleanup failed; isolated project retained: $project; files: $TRANS_FIXTURE_ROOT" >&2
    exit 1
  fi
  rm -rf -- "$TRANS_FIXTURE_ROOT"
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
# Copy only code. Never copy wp-config.php, uploads, SQL dumps, or site options.
for dir in wp-admin wp-includes; do cp -R "$source_root/$dir" "$TRANS_FIXTURE_ROOT/"; done
for file in index.php xmlrpc.php wp-activate.php wp-blog-header.php wp-comments-post.php wp-config-sample.php wp-cron.php wp-links-opml.php wp-load.php wp-login.php wp-mail.php wp-settings.php wp-signup.php wp-trackback.php; do
  cp "$source_root/$file" "$TRANS_FIXTURE_ROOT/"
done
mkdir -p "$TRANS_FIXTURE_ROOT/wp-content/plugins/Trans" "$TRANS_FIXTURE_ROOT/wp-content/themes"
# Snapshot only plugin runtime code and test files; no host bind or live configuration.
for file in trans.php includes assets tests; do
  cp -R "$plugin_root/$file" "$TRANS_FIXTURE_ROOT/wp-content/plugins/Trans/"
done
for plugin in polylang seo-by-rank-math classic-editor easy-table-of-contents intelly-related-posts; do
  cp -R "$source_root/wp-content/plugins/$plugin" "$TRANS_FIXTURE_ROOT/wp-content/plugins/"
done
cp -R "$source_root/wp-content/themes/flatsome" "$TRANS_FIXTURE_ROOT/wp-content/themes/"
mkdir -p "$TRANS_FIXTURE_ROOT/wp-content/themes/trans-fixture-child"
printf '/*\nTheme Name: Trans fixture child\nTemplate: flatsome\nVersion: 1.0\n*/\n' > "$TRANS_FIXTURE_ROOT/wp-content/themes/trans-fixture-child/style.css"
# No production DB or published ports. Mocked HTTP only; no real API charges.
"${compose[@]}" up -d --wait --wait-timeout 180 db
# macOS TMPDIR (/var/folders/...) need not be shared with the Colima VM.
# Stream the staged files via Docker stdin into an isolated named volume instead.
# Root is used ONLY inside this disposable container to initialize volume ownership.
tar_flags=(-c)
if [[ "$(uname -s)" == Darwin ]]; then
  # Do not transfer Apple provenance xattrs, ACLs or macOS metadata to Linux.
  tar_flags+=( --no-xattrs --no-mac-metadata --no-acls --no-fflags )
fi
COPYFILE_DISABLE=1 tar "${tar_flags[@]}" -C "$TRANS_FIXTURE_ROOT" -f - . | \
  "${compose[@]}" run --rm -T --no-deps --user 0:0 --entrypoint /bin/sh cli -ec '
    tar -xf - -C /fixture
    chown -R "$1:$2" /fixture
    test -f /fixture/wp-includes/version.php
    test -f /fixture/wp-load.php
    test -f /fixture/wp-content/plugins/Trans/trans.php
  ' sh "$TRANS_FIXTURE_UID" "$TRANS_FIXTURE_GID"
# Check permissions from the real WP-CLI user, before invoking config create.
"${compose[@]}" run --rm -T --no-deps --entrypoint /bin/sh cli -ec '
  test -r /fixture/wp-includes/version.php
  test -r /fixture/wp-load.php
  test -r /fixture/wp-content/plugins/Trans/trans.php
  test -w /fixture
  echo "OK: fixture WordPress core, Trans and writable volume visible inside container"
'
# Offline Phase 7 contract regression, using the same PHP 8.3 image, no WP or HTTP.
"${compose[@]}" run --rm -T --no-deps --entrypoint php cli /fixture/wp-content/plugins/Trans/tests/translation-context-runner.php
wp() { "${compose[@]}" run --rm -T --no-deps cli "$@"; }
fixture() {
  local output rc=0
  output=$(wp eval-file wp-content/plugins/Trans/tests/production/fixture.php "$@") || rc=$?
  printf '%s\n' "$output"
  # Preserve the actual exit status, including the intentional SIGKILL test.
  if (( rc != 0 )); then return "$rc"; fi
  if ! grep -Fxq "FINISH fixture:$1" <<< "$output"; then
    echo "Fixture '$1' exited without completing (possible setup wizard redirect)." >&2
    return 1
  fi
}
wp core version
wp config create --dbname=trans_phase6_fixture --dbuser=fixture --dbpass=fixture-only-password --dbhost=db --dbprefix=phase6_ --skip-salts
wp config set TRANS_PHASE6_FIXTURE true --raw
# Core install may need a default theme; explicitly install with Flatsome available.
wp config set WP_DEFAULT_THEME flatsome
wp core install --url=http://trans-phase6.invalid:8080 --title='Trans isolated acceptance' --admin_user=admin --admin_password=isolated-fixture-only --admin_email=fixture@example.invalid --skip-email
fixture activate polylang/polylang.php
fixture bootstrap
wp rewrite structure '/%postname%/'
for plugin in Trans/trans.php seo-by-rank-math/rank-math.php classic-editor/classic-editor.php easy-table-of-contents/easy-table-of-contents.php intelly-related-posts/index.php; do
  fixture activate "$plugin"
done
fixture verify_plugins
fixture migration
run_matrix() {
  local theme="$1" a b rc test output expected
  local failed_tests=""
  fixture switch_theme "$theme"
  fixture theme "$theme"
  fixture setup
  # A shell supervisor starts PHP as its child, waits for the durable checkpoint,
  # then kills only that child and verifies its real exit status (137).
  output=$("${compose[@]}" run --rm -T --no-deps --entrypoint /bin/sh cli /fixture/wp-content/plugins/Trans/tests/production/crash-supervisor.sh) || { rc=$?; printf '%s\n' "$output"; return "$rc"; }
  printf '%s\n' "$output"
  if ! grep -Fxq 'PASS: crash-signal=9 child-exit=137' <<< "$output"; then
    echo 'Crash supervisor did not confirm SIGKILL.' >&2; return 1
  fi
  fixture recover
  fixture race a & a=$!
  fixture race b & b=$!
  # An independently requested direct translation can run alongside queue consumers.
  rc=0; fixture direct || rc=$?
  wait "$a" || rc=1
  wait "$b" || rc=1
  [[ "$rc" == 0 ]] || return "$rc"
  fixture verify
  fixture pause
  # Execute the actual registered WP-CLI command, waiting for newly inserted work.
  wp --require=wp-content/plugins/Trans/tests/production/cli-bootstrap.php trans work --wait=45 --limit=1 & a=$!
  rc=0; fixture cli_enqueue || rc=$?
  wait "$a" || rc=1
  [[ "$rc" == 0 ]] || return "$rc"
  fixture cli_verify
  fixture cleanup
  # Real guest HTTP access, isolated in the fixture Docker network (no host ports).
  "${compose[@]}" up -d --no-deps --wait --wait-timeout 75 http
  fixture http_health
  for test in m1-runner api-runner api02-runner quality-gate-runner queue-runner m2-runner m3-runner m3s-runner m3s-canonical-links-runner m3s-chrome-runner m4-runner image-alt-runner link-sync-runner term-translation-runner; do
    echo "=== $theme / $test ==="
    rc=0
    output=$(wp eval-file "wp-content/plugins/Trans/tests/$test.php") || rc=$?
    printf '%s\n' "$output"
    case "$test" in
      quality-gate-runner|image-alt-runner|link-sync-runner|term-translation-runner) expected="PASS $test" ;;
      m3s-runner) expected=m3s_ok ;;
      *) expected=failures=0 ;;
    esac
    if (( rc != 0 )) || ! grep -Fxq "$expected" <<< "$output"; then
      echo "$theme / $test failed (exit=$rc; expected marker: $expected)." >&2
      if [[ "${TRANS_PHASE6_COLLECT:-0}" != 1 ]]; then
        return "$(( rc != 0 ? rc : 1 ))"
      fi
      failed_tests="$failed_tests $test"
    fi
  done
  if [[ -n "$failed_tests" ]]; then
    echo "$theme failed suites:$failed_tests" >&2
    return 1
  fi
}
if [[ "$mode" != child ]]; then run_matrix flatsome; fi
if [[ "$mode" != parent ]]; then run_matrix trans-fixture-child; fi
echo 'PASS: isolated mocked integration matrix. Real-provider and HTTP browser acceptance remain separate.'
