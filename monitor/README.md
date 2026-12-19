# Remote bird monitor

The AvianVisitors collage, on a server you run, fed by the station.
The Pi sends detections out; nothing connects in to the house.

```
Pi (BirdNET-Pi)                         server
birds.db --> monitor_push.py  --HTTPS--> ingest.php --> SQLite --> avian/api/birdnet-api.php --> collage
             every 5 minutes, token                                 \-> api.php --> table.html
```

Sent per detection: date, time, scientific name, common name, confidence.
Not sent: the station's location, audio, or spectrograms. The pages are
public to anyone who has the address unless you add a password in NGINX.

## What is on the server

| Address | What |
|---|---|
| `/` | the collage, stats and atlas pages from `avian/frontend`, unchanged |
| `/table.html` | a plain day-by-day table of the same data |
| `/avian/api/birdnet-api.php` | stand-in for the Pi's API, answering from the monitor database |
| `/avian/api/cutout.php` | serves the bundled illustrations |
| `/avian/api/wiki.php` | species descriptions from Wikipedia, unchanged from the Pi |
| `/ingest.php` | where the Pi (or the test feed) posts detections |

Differences from the page on the Pi: there are no recordings to play, the
menu's admin panel does nothing, and only the included illustration bundle
is available.

## Set up the server (NGINX + PHP-FPM)

Needs PHP 8.1 or newer with the SQLite driver (`php8.3-sqlite3`).

1. Point a DNS name at the server.
2. From the Mac: `monitor/server/deploy.sh <ssh-host> /var/www/<name>`.
   The first run copies about 450 MB and prints the token once.
3. `monitor/server/setup_site.sh <ssh-host> <name> /var/www/<name>` writes the
   NGINX site, reloads NGINX and runs certbot. (`server/nginx.example.conf`
   shows the same site if you would rather do it by hand.)
4. In `config.php` on the server, check `title` and `timezone`.

Layout on the server: `public/` is the web root; `config.php`, `lib.php`,
`bin/`, `art/` and `data/` are above it and never served directly.

## Try it with a test feed

From the Mac, with the token from step 2:

```
MONITOR_TOKEN=<token> python3 monitor/server/bin/test_feed.py https://<name>/ingest.php
```

That writes two weeks of made-up detections as a station called `test`.
Add `--live` to keep a batch arriving every five minutes (`--every 1` for faster). When the real station is
ready, remove the test data on the server:

```
cd /var/www/<name> && sudo -u www-data php bin/drop_station.php test
```

## Connect the Pi

By hand, on the Pi, after the server answers on HTTPS.

1. The settings, readable only by the station user:

   ```
   sudo install -o $USER -g $USER -m 0600 /dev/null /etc/birdnet/monitor-push.conf
   nano /etc/birdnet/monitor-push.conf
   ```

   ```
   MONITOR_URL=https://<name>/ingest.php
   MONITOR_TOKEN=<token>
   MONITOR_STATION=home
   ```

2. The uploader:

   ```
   sudo install -m 0755 ~/BirdNET-Pi/monitor/pi/monitor_push.py /usr/local/bin/avian-monitor-push
   avian-monitor-push
   ```

   The second line sends once; it should print how many detections went.

3. A timer to run it every five minutes. Put this in
   `/etc/systemd/system/avian-monitor-push.service`, with your username:

   ```
   [Unit]
   Description=Send new bird detections to the remote monitor
   After=network-online.target
   Wants=network-online.target
   [Service]
   Type=oneshot
   User=<user>
   Nice=10
   ExecStart=/usr/bin/python3 /usr/local/bin/avian-monitor-push
   ```

   and this in `/etc/systemd/system/avian-monitor-push.timer`:

   ```
   [Unit]
   Description=Send new bird detections to the remote monitor every five minutes
   [Timer]
   OnBootSec=2min
   OnUnitActiveSec=5min
   AccuracySec=30s
   [Install]
   WantedBy=timers.target
   ```

   Then:

   ```
   sudo systemctl daemon-reload
   sudo systemctl enable --now avian-monitor-push.timer
   ```

Check it later with `journalctl -u avian-monitor-push.service -n 20`.

A detection removed on the station ("Mark incorrect") disappears from the
monitor at the next send, for anything in the past seven days.

## History from a CSV export

```
sudo -u www-data php bin/import_csv.php detections-2026-12-25.csv
```

Each day in the file replaces what was imported earlier for that day.
Detections sent by the Pi are kept separately and are never removed by an
import, nor imports by the Pi.

## The admin menu

The collage's "menu" button opens an admin password box. On the Pi that
unlocks settings; on this site nothing is behind it. `public/site.css` hides
the menu and shows the author's credit in the page corner instead. NGINX adds
the stylesheet to the page, so the shared frontend stays unchanged. In the
site's `server { }` block:

```
sub_filter '</head>' '<link rel="stylesheet" href="/site.css"></head>';
sub_filter_once on;
```

Then `sudo nginx -t && sudo systemctl reload nginx`.
