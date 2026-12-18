#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
for test in updater documentation-link cron-portability rate-limiter translation-context translation-structure frontend-labels language-switcher cta-source category-permalinks job-log term-admin-ajax term-link-progress url-audit worker-recovery; do
    echo "=== $test ==="
    php "tests/$test-runner.php"
done
