#!/usr/bin/env bash
# Copy the monitor to a server and prepare it.
#
#   monitor/server/deploy.sh <ssh-host> <site-dir> [title]
#   monitor/server/deploy.sh ucla /var/www/birds.example.com "Birds at home"
#
# Safe to run again: config.php (with the token) and data/ on the server are
# never overwritten. The first run creates the token and prints it once.
set -euo pipefail

[ "$#" -ge 2 ] || { echo "Usage: $0 <ssh-host> <site-dir> [title]" >&2; exit 64; }
host=$1
site=$2
title=${3:-Birds at home}
case "$site" in /*) ;; *) echo "The site directory must be an absolute path." >&2; exit 64 ;; esac
case "$title" in *"'"*|*'\'*|*/*|*'&'*) echo "Keep the title to plain words; edit config.php on the server for anything else." >&2; exit 64 ;; esac
here=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)

ssh "$host" "mkdir -p '$site'"
rsync -a --exclude config.php --exclude data --exclude deploy.sh --exclude nginx.example.conf \
  "$here/" "$host:$site/"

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
  sed -e "s/CHANGE-ME/$token/" -e "s/Birds at home/$TITLE/" config.example.php > config.php
  run chown root:www-data config.php
  run chmod 640 config.php
  echo
  echo "Token for the Pi (shown once; it is also in $SITE/config.php):"
  echo "  $token"
  echo
else
  echo "config.php already exists; token unchanged."
fi
REMOTE
echo "Deployed to $host:$site"
