#!/usr/bin/env bash
# Create the NGINX site for the monitor and get its HTTPS certificate.
# Run from the Mac, after deploy.sh has copied the files:
#
#   monitor/server/setup_site.sh <ssh-host> <hostname> <site-dir>
#   monitor/server/setup_site.sh ucla birds.cairn.com /var/www/birds.cairn.com
#
# On the server it: finds the PHP-FPM version, checks PHP has SQLite, writes
# the NGINX site (HTTP), tests and reloads NGINX, then runs certbot, which
# adds HTTPS and the redirect. It stops at the first thing that fails and
# changes no other site. Safe to run again.
set -euo pipefail

[ "$#" -eq 3 ] || { echo "Usage: $0 <ssh-host> <hostname> <site-dir>" >&2; exit 64; }
host=$1
name=$2
site=$3
case "$name" in *[!a-z0-9.-]*|'') echo "The hostname looks wrong: $name" >&2; exit 64 ;; esac
case "$site" in /*) ;; *) echo "The site directory must be an absolute path." >&2; exit 64 ;; esac

ssh -t "$host" NAME="$name" SITE="$site" 'bash -s' <<'REMOTE'
set -e
run() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo "$@"; fi; }

[ -f "$SITE/public/index.html" ] && [ -f "$SITE/config.php" ] \
  || { echo "$SITE is not deployed yet. Run deploy.sh first." >&2; exit 1; }

sock=$(ls /run/php/php*-fpm.sock 2>/dev/null | grep -E '/php[0-9]+\.[0-9]+-fpm\.sock$' | sort -V | tail -n 1)
[ -n "$sock" ] || { echo "No running PHP-FPM found under /run/php." >&2; exit 1; }
version=$(printf '%s' "$sock" | sed -E 's#.*/php([0-9]+\.[0-9]+)-fpm\.sock#\1#')
echo "PHP-FPM $version at $sock"
if ! "php$version" -m 2>/dev/null | grep -qx pdo_sqlite; then
  echo "PHP $version has no SQLite driver. Install it, then run this again:" >&2
  echo "  sudo apt install php$version-sqlite3 && sudo systemctl restart php$version-fpm" >&2
  exit 1
fi

if [ -d /etc/nginx/sites-available ]; then
  conf=/etc/nginx/sites-available/$NAME
  link=/etc/nginx/sites-enabled/$NAME
else
  conf=/etc/nginx/conf.d/$NAME.conf
  link=
fi

if [ -f "$conf" ] && grep -q 'managed by Certbot' "$conf"; then
  echo "$conf already has a certificate set up; leaving it alone."
else
  tmp=$(mktemp)
  cat > "$tmp" <<CONF
# Bird monitor. Only public/ is served; config.php, lib.php, art/ and data/
# sit above it. Certbot adds the HTTPS lines below.
server {
    listen 80;
    listen [::]:80;
    server_name $NAME;

    root $SITE/public;
    index index.html;

    access_log /var/log/nginx/$NAME.access.log;
    error_log  /var/log/nginx/$NAME.error.log;

    client_max_body_size 5m;

    location / {
        try_files \$uri \$uri/ =404;
    }

    # The only PHP entry points. Everything else under /avian/api/ is absent
    # on purpose; the collage page treats those 404s as "not available here".
    location ~ ^/(api|ingest|avian/api/(birdnet-api|cutout|wiki))\\.php\$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_pass unix:$sock;
    }
    location ~ \\.php\$ { return 404; }
}
CONF
  run install -o root -g root -m 0644 "$tmp" "$conf"
  rm -f "$tmp"
  [ -z "$link" ] || run ln -sfn "$conf" "$link"
  echo "Wrote $conf"
fi

run nginx -t
run systemctl reload nginx

code=$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $NAME" http://127.0.0.1/table.html || true)
[ "$code" = 200 ] || { echo "NGINX is not serving the site yet (got $code for /table.html)." >&2; exit 1; }
echo "HTTP is serving. Requesting the certificate."

run certbot --nginx -d "$NAME" --redirect
run nginx -t
run systemctl reload nginx

echo
for path in / /table.html '/avian/api/birdnet-api.php?action=stats' '/avian/api/cutout.php?sci=Calypte%20anna' /config.php /lib.php; do
  printf '%-45s %s\n' "$path" "$(curl -s -o /dev/null -w '%{http_code}' "https://$NAME$path" || true)"
done
echo "Expected: 200 200 200 200 404 404"
REMOTE
