#!/usr/bin/env bash
set -euo pipefail
cd "$RUNNER_TEMP/wordpress"
case "$1" in
  redis)
    docker run -d -p 127.0.0.1:6379:6379 redis:7-alpine
    wp plugin install redis-cache --activate
    wp redis enable
    ;;
  memcached)
    docker run -d -p 127.0.0.1:11211:11211 memcached:1.6-alpine
    curl -fsSL --retry 3 https://downloads.wordpress.org/plugin/memcached-redux.latest-stable.zip -o memcached.zip
    unzip -p memcached.zip memcached-redux/object-cache.php >wp-content/object-cache.php
    ;;
  multisite)
    wp core multisite-convert
    wp plugin activate tao-schedule-update --network
    wp site create --slug=second
    ;;
  localization) wp language core install de_DE --activate ;;
  acf) wp plugin install advanced-custom-fields --activate ;;
  woocommerce) wp plugin install woocommerce --activate ;;
  custom-post-type) ;;
  *) exit 2 ;;
esac
if [[ "$1" == redis || "$1" == memcached ]]; then
  wp cache set tao_probe persistent tao
  test "$(wp cache get tao_probe tao)" = persistent
  bash "$GITHUB_WORKSPACE/tests/ci/workers.sh" concurrency
else
  php "$GITHUB_WORKSPACE/tests/ci/integrations.php" "$1" | tee "$RUNNER_TEMP/integration.log"
  grep -Fxq "PASS $1" "$RUNNER_TEMP/integration.log"
fi
