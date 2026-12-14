#!/usr/bin/env bash
set -euo pipefail

# Use a fresh directory on the ephemeral runner. Never reuse an installed site.
mkdir "$RUNNER_TEMP/wordpress"
cd "$RUNNER_TEMP/wordpress"
if [[ "$DATABASE" != sqlite ]]; then
  docker run -d --name tao-db -p 127.0.0.1:3307:3306 \
    -e MYSQL_ROOT_PASSWORD=local-root -e MYSQL_DATABASE=wordpress \
    -e MYSQL_USER=wordpress -e MYSQL_PASSWORD=local-test "$DATABASE"
fi
if [[ "$WP_VERSION" != nightly ]]; then
  WP_VERSION=$(curl -fsSL --retry 3 https://api.wordpress.org/core/stable-check/1.0/ |
    jq -er --arg series "$WP_VERSION" '
      keys | map(select(test("^[0-9]+[.][0-9]+([.][0-9]+)?$")) |
        select(. == $series or startswith($series + "."))) |
      max_by(split(".") | map(tonumber))')
fi
wp core download --version="$WP_VERSION"
wp core version
wp config create --dbname=wordpress --dbuser=wordpress --dbpass=local-test \
  --dbhost=127.0.0.1:3307 --skip-check --skip-salts
wp config set WP_DEBUG true --raw
wp config set DISABLE_WP_CRON true --raw

if [[ "$DATABASE" == sqlite ]]; then
  curl -fsSL --retry 3 https://downloads.wordpress.org/plugin/sqlite-database-integration.latest-stable.zip -o sqlite.zip
  unzip -q sqlite.zip -d wp-content/plugins
  cp wp-content/plugins/sqlite-database-integration/db.copy wp-content/db.php
else
  # Wait for the application account, including first-start database initialization.
  deadline=$((SECONDS + 120))
  until php -r 'mysqli_report(MYSQLI_REPORT_OFF); exit((int) !mysqli_connect("127.0.0.1","wordpress","local-test","wordpress",3307));'; do
    if (( SECONDS >= deadline )); then echo 'Database startup timed out' >&2; exit 1; fi
    sleep 2
  done
fi

url=http://example.test
if [[ "$SCENARIO" == classic || "$SCENARIO" == gutenberg ]]; then
  url=http://127.0.0.1:8080
fi
password=$(openssl rand -hex 24)
echo "::add-mask::$password"
echo "TAO_ADMIN_PASSWORD=$password" >> "$GITHUB_ENV"
wp core install --url="$url" --title=Tests --admin_user=admin \
  --admin_password="$password" --admin_email=admin@example.test --skip-email
dest=wp-content/plugins/tao-schedule-update
if [[ "$SCENARIO" == regression || "$SCENARIO" == diagnostics ]]; then
  # Coverage and deprecation attribution need the real source paths.
  ln -s "$GITHUB_WORKSPACE" "$dest"
else
  mkdir "$dest"
  cp -R "$GITHUB_WORKSPACE"/{*.php,js,language} "$dest/"
fi
wp plugin activate tao-schedule-update
wp plugin is-active tao-schedule-update
