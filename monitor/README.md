# Remote bird monitor

A plain web page, on a server you run, that shows what the station hears.
The Pi sends detections out; nothing connects in to the house.

```
Pi (BirdNET-Pi)                         server
birds.db --> monitor_push.py  --HTTPS--> ingest.php --> SQLite --> api.php --> index.html
             every minute, token
```

Sent per detection: date, time, scientific name, common name, confidence.
Not sent: the station's location, audio, or spectrograms. The page itself is
public to anyone who has the address unless you add a password in NGINX.

## Server (NGINX + PHP-FPM, as on the cairn.com class server)

Needs PHP 8.1 or newer with the SQLite driver (`php8.3-sqlite3`).

1. Point a DNS name at the server.
2. From the Mac: `monitor/server/deploy.sh <ssh-host> /var/www/<name> "Birds at home"`.
   It prints the token once.
3. Install `server/nginx.example.conf` with the name filled in, reload NGINX,
   then `certbot --nginx -d <name>`.
4. Set `timezone` in `config.php` on the server if the station is not in
   Pacific time.

Layout on the server: `public/` is the web root; `config.php`, `lib.php`,
`bin/` and `data/` are above it and never served.

## Pi

After the server answers on HTTPS:

```
~/BirdNET-Pi/monitor/pi/install.sh https://<name>/ingest.php
```

It asks for the token, installs a one-minute systemd timer, and sends once.
Check it later with `journalctl -u avian-monitor-push.service -n 20`.

A detection removed on the station ("Mark incorrect") disappears from the
monitor within a minute, for anything in the past seven days.

## History from a CSV export

On the server, to load a detections CSV exported from the station:

```
sudo -u www-data php bin/import_csv.php detections-2026-12-25.csv
```

Each day in the file replaces what is stored for that day.
