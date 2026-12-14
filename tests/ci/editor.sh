#!/usr/bin/env bash
set -euo pipefail
cd "$RUNNER_TEMP/wordpress"
if [[ "$1" == classic ]]; then
  wp plugin install classic-editor --activate
fi
wp option update timezone_string UTC
php "$GITHUB_WORKSPACE/tests/ci/worker.php" seed
copy=$(cat "$RUNNER_TEMP/copy")
php -S 127.0.0.1:8080 >"$RUNNER_TEMP/server.log" 2>&1 &
server=$!
trap 'kill "$server" || true' EXIT

mkdir "$RUNNER_TEMP/browser"
cp "$GITHUB_WORKSPACE/tests/ci/editor.mjs" "$RUNNER_TEMP/browser/"
npm install --prefix "$RUNNER_TEMP/browser" --no-audit --no-fund playwright-core@1.56.1
node "$RUNNER_TEMP/browser/editor.mjs" "$1" "$copy"
export TAO_COPY="$copy"
# PHP variables must reach WP-CLI without shell expansion.
# shellcheck disable=SC2016
wp eval '
  $id = (int) getenv("TAO_COPY");
  $date = (int) get_post_meta($id, "tao_sc_publish_pubdate", true);
  if ("tao_sc_publish" !== get_post_status($id) || $date <= time()
      || wp_next_scheduled("publish_future_post", array($id))
      || "publish" !== get_post_status((int) get_post_meta($id, "tao_sc_publish_original", true))
      || "14:25" !== wp_date("H:i", $date)
      || $date !== wp_next_scheduled("tao_publish_post", array("ID" => $id))) {
      WP_CLI::error("Editor did not save the selected schedule");
  }
'
