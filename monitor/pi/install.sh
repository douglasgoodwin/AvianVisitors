#!/usr/bin/env bash
# Run on the Pi, after the server side is deployed:
#
#   ~/BirdNET-Pi/monitor/pi/install.sh https://birds.example.com/ingest.php
#
# Asks for the token (printed by monitor/server/deploy.sh), then installs a
# systemd timer that sends new detections to the monitor every minute.
set -euo pipefail

[ "$#" -eq 1 ] || { echo "Usage: $0 https://<monitor host>/ingest.php" >&2; exit 64; }
url=$1
case "$url" in https://*/ingest.php) ;; *) echo "The URL must look like https://<host>/ingest.php" >&2; exit 64 ;; esac
[ "$(id -u)" != 0 ] || { echo "Run as the station user, not root." >&2; exit 1; }

here=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
read -r -s -p "Monitor token: " token; echo
[ -n "$token" ] || { echo "No token given." >&2; exit 1; }
case "$token" in *[!A-Za-z0-9_-]*) echo "The token has unexpected characters." >&2; exit 1 ;; esac

conf=/etc/birdnet/monitor-push.conf
umask 077
tmp=$(mktemp)
printf 'MONITOR_URL=%s\nMONITOR_TOKEN=%s\nMONITOR_STATION=home\n' "$url" "$token" > "$tmp"
sudo install -o "$USER" -g "$USER" -m 0600 "$tmp" "$conf"
rm -f "$tmp"

sudo install -o root -g root -m 0755 "$here/monitor_push.py" /usr/local/bin/avian-monitor-push

sudo tee /etc/systemd/system/avian-monitor-push.service >/dev/null <<UNIT
[Unit]
Description=Send new bird detections to the remote monitor
After=network-online.target
Wants=network-online.target
[Service]
Type=oneshot
User=$USER
Nice=10
ExecStart=/usr/bin/python3 /usr/local/bin/avian-monitor-push
UNIT
sudo tee /etc/systemd/system/avian-monitor-push.timer >/dev/null <<'UNIT'
[Unit]
Description=Send new bird detections to the remote monitor every minute
[Timer]
OnBootSec=2min
OnUnitActiveSec=1min
AccuracySec=10s
[Install]
WantedBy=timers.target
UNIT
sudo systemctl daemon-reload
sudo systemctl enable --now avian-monitor-push.timer

echo "Sending once now:"
if /usr/bin/python3 /usr/local/bin/avian-monitor-push; then
  echo "Working. Later runs: journalctl -u avian-monitor-push.service -n 20"
else
  echo "The first send failed. Check the URL and token, then run this script again." >&2
  exit 1
fi
