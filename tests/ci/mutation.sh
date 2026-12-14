#!/usr/bin/env bash
set -euo pipefail

# Keep optional tooling out of the plugin's Composer dependency tree.
: "${TAO_WP_ROOT:?Set TAO_WP_ROOT to a disposable WordPress site}"
mkdir -p quality-reports
tool=quality-reports/infection.phar
sha=151ebb47ad0d5b74529c35cc774d370e33f94496e337ba05f7e166452fdaa649
curl -fsSL --retry 3 https://github.com/infection/infection/releases/download/0.35.16/infection.phar -o "$tool"
echo "$sha  $tool" | sha256sum -c -
XDEBUG_MODE=coverage php "$tool" --threads=1 --no-interaction --no-progress --min-covered-msi=1 options.php tao-schedule-update.php
