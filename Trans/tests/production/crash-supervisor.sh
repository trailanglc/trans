#!/bin/sh
# Inside the disposable CLI container only. Kill our own PHP child, never PID 1.
set -eu
cd /fixture
marker=/fixture/.phase6-crash-ready
rm -f "$marker"
wp_bin=$(command -v wp)
php "$wp_bin" --path=/fixture --allow-root eval-file wp-content/plugins/Trans/tests/production/fixture.php crash &
child=$!
# On supervisor failure, stop ONLY the child we started. Normal success clears it.
cleanup_child() {
    if [ -n "$child" ]; then
        kill -KILL "$child" 2>/dev/null || true
        wait "$child" 2>/dev/null || true
    fi
}
trap cleanup_child EXIT
trap 'exit 1' INT TERM
elapsed=0
while [ ! -f "$marker" ]; do
    if ! kill -0 "$child" 2>/dev/null; then
        rc=0; wait "$child" || rc=$?
        child=''
        echo "FAIL: worker exited $rc before durable-link checkpoint" >&2
        exit 1
    fi
    if [ "$elapsed" -ge 90 ]; then
        echo 'FAIL: timed out waiting for durable-link checkpoint' >&2
        exit 1
    fi
    sleep 1
    elapsed=$((elapsed + 1))
done
# The fixture callback holds the PHP child at the post-link checkpoint. Send
# SIGKILL from the supervisor process; Linux protects namespace PID 1 from
# signals sent by processes inside the same PID namespace.
kill -KILL "$child"
rc=0; wait "$child" || rc=$?
child=''
if [ "$rc" -ne 137 ]; then
    echo "FAIL: expected PHP child SIGKILL (137), got $rc" >&2
    exit 1
fi
echo 'PASS: crash-signal=9 child-exit=137'
