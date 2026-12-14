#!/usr/bin/env bash
set -euo pipefail
cd "$RUNNER_TEMP/wordpress"
worker() {
  php "$GITHUB_WORKSPACE/tests/ci/worker.php" "$1" | tee "$RUNNER_TEMP/$1.log"
  grep -Fxq "PASS $1" "$RUNNER_TEMP/$1.log"
}

worker seed
case "$1" in
  redirects)
    worker redirect-create
    worker redirect-publish
    ;;
  concurrency)
    worker owner &
    owner=$!
    # Evaluate RUNNER_TEMP inside the child shell.
    # shellcheck disable=SC2016
    timeout 30 bash -c 'until test -f "$RUNNER_TEMP/locked"; do sleep 0.1; done'
    worker contender
    wait "$owner"
    ;;
  cron)
    worker schedule
    due=$(cat "$RUNNER_TEMP/due")
    while (( $(date +%s) < due )); do sleep 1; done
    HTTP_HOST=example.test php wp-cron.php
    ;;
  *) exit 2 ;;
esac
worker verify
