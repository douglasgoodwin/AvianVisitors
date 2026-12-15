#!/usr/bin/env bash
# Copy the monitor to a server and prepare it.
#
#   monitor/server/deploy.sh <ssh-host> <site-dir> [title]
#   monitor/server/deploy.sh ucla /var/www/birds.example.com "Aves de El Sereno"
#
# The site is assembled from this checkout:
#   avian/frontend/            the collage page, unchanged      -> public/
#   monitor/server/public/     ingest, the stand-in API, table  -> public/
#   avian/api/wiki.php         species text, unchanged          -> public/avian/api/
#   avian/assets/illustrations bird art (about 420 MB, once)    -> art/
#
# Safe to run again: config.php (with the token) and data/ on the server are
# never overwritten. The first run creates the token and prints it once.
set -euo pipefail

[ "$#" -ge 2 ] || { echo "Usage: $0 <ssh-host> <site-dir> [title]" >&2; exit 64; }
host=$1
site=$2
title=${3:-Aves de El Sereno}
case "$site" in /*) ;; *) echo "The site directory must be an absolute path." >&2; exit 64 ;; esac
case "$title" in *"'"*|*'\'*|*/*|*'&'*) echo "Keep the title to plain words; edit config.php on the server for anything else." >&2; exit 64 ;; esac
here=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
repo=$(cd -- "$here/../.." && pwd -P)
[ -f "$repo/avian/frontend/index.html" ] || { echo "Cannot find avian/frontend next to monitor/." >&2; exit 1; }

ssh "$host" "mkdir -p '$site/public/avian/api' '$site/public/avian/assets' '$site/art'"
echo "Copying the page"
rsync -a "$repo/avian/frontend/" "$repo/avian/assets/favicon.png" "$host:$site/public/"
rsync -a "$here/public/" "$host:$site/public/"
rsync -a "$repo/avian/api/wiki.php" "$host:$site/public/avian/api/"
rsync -a "$repo/avian/assets/references" "$host:$site/public/avian/assets/"
rsync -a "$here/lib.php" "$here/config.example.php" "$here/bin" "$host:$site/"
echo "Copying the illustrations (slow the first time)"
rsync -a "$repo/avian/assets/illustrations" "$repo/avian/assets/cutouts" "$host:$site/art/"

ssh "$host" SITE="$site" TITLE="'$title'" 'bash -s' <<'REMOTE'
set -e
cd "$SITE"
php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);' \
  || echo "PHP has no SQLite driver. Install it: sudo apt install php8.3-sqlite3 (match your PHP-FPM version)" >&2
run() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo "$@"; fi; }
mkdir -p data
run chown www-data:www-data data
run chmod 750 data
if [ ! -f config.php ]; then
  token=$(head -c 32 /dev/urandom | base64 | tr -d '/+=' | head -c 40)
  sed -e "s/CHANGE-ME/$token/" -e "s/Aves de El Sereno/$TITLE/" config.example.php > config.php
  run chown root:www-data config.php
  run chmod 640 config.php
  echo
  echo "Token (shown once; it is also in $SITE/config.php):"
  echo "  $token"
  echo
else
  echo "config.php already exists; token unchanged."
fi
REMOTE
echo "Deployed to $host:$site"
