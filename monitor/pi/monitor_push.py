#!/usr/bin/env python3
"""Send new BirdNET-Pi detections to the remote monitor.

Runs once and exits; a systemd timer calls it every five minutes. Standard library
only, and the database is opened read-only, so it costs the Pi almost nothing.

Sent per detection: date, time, scientific name, common name, confidence.
Not sent: location, audio, or anything else from the station.

Config: /etc/birdnet/monitor-push.conf (KEY=VALUE)
    MONITOR_URL=https://birds.example.com/ingest.php
    MONITOR_TOKEN=...
    MONITOR_STATION=home
"""
import json
import os
import sqlite3
import sys
import urllib.error
import urllib.request

CONF_PATH = os.environ.get('MONITOR_PUSH_CONF', '/etc/birdnet/monitor-push.conf')
DB_PATH = os.environ.get('MONITOR_PUSH_DB', os.path.expanduser('~/BirdNET-Pi/scripts/birds.db'))
STATE_PATH = os.environ.get('MONITOR_PUSH_STATE', os.path.expanduser('~/.local/state/avian-monitor-push.json'))
BATCH = 500
MAX_BATCHES = 20
ROW_SQL = "SELECT rowid, Date, Time, Sci_Name, Com_Name, Confidence FROM detections"


def read_conf(path):
    conf = {}
    with open(path) as handle:
        for line in handle:
            line = line.strip()
            if not line or line.startswith('#') or '=' not in line:
                continue
            key, value = line.split('=', 1)
            conf[key.strip()] = value.strip().strip('"').strip("'")
    for key in ('MONITOR_URL', 'MONITOR_TOKEN'):
        if not conf.get(key):
            raise SystemExit(f'{path}: {key} is not set')
    if not conf['MONITOR_URL'].startswith('https://') and not os.environ.get('MONITOR_PUSH_ALLOW_HTTP'):
        raise SystemExit('MONITOR_URL must be https:// so the token is not sent in the clear')
    conf.setdefault('MONITOR_STATION', 'home')
    return conf


def read_state():
    try:
        with open(STATE_PATH) as handle:
            return int(json.load(handle).get('last_rowid', 0))
    except (OSError, ValueError):
        return 0


def write_state(last_rowid):
    os.makedirs(os.path.dirname(STATE_PATH), exist_ok=True)
    tmp = STATE_PATH + '.tmp'
    with open(tmp, 'w') as handle:
        json.dump({'last_rowid': last_rowid}, handle)
    os.replace(tmp, STATE_PATH)


def as_row(record):
    rowid, date, time, sci, com, conf = record
    return {'id': rowid, 'date': date, 'time': time, 'sci': sci, 'com': com,
            'conf': round(min(max(float(conf or 0), 0.0), 1.0), 4)}


def post(conf, payload):
    request = urllib.request.Request(
        conf['MONITOR_URL'],
        data=json.dumps(payload).encode('utf-8'),
        headers={'Content-Type': 'application/json',
                 'Authorization': 'Bearer ' + conf['MONITOR_TOKEN'],
                 'User-Agent': 'avian-monitor-push/1'},
        method='POST')
    with urllib.request.urlopen(request, timeout=30) as response:
        reply = json.load(response)
    if not reply.get('ok'):
        raise RuntimeError(reply.get('error', 'monitor refused the upload'))
    return reply


def main():
    conf = read_conf(CONF_PATH)
    station = conf['MONITOR_STATION']
    db = sqlite3.connect(f'file:{DB_PATH}?mode=ro', uri=True, timeout=15)
    last_rowid = read_state()
    sent = 0
    caught_up = False
    for _ in range(MAX_BATCHES):
        rows = db.execute(ROW_SQL + ' WHERE rowid > ? ORDER BY rowid LIMIT ?', (last_rowid, BATCH)).fetchall()
        caught_up = len(rows) < BATCH
        payload = {'station': station, 'rows': [as_row(row) for row in rows]}
        if caught_up:
            # Day totals for the past week let the monitor notice anything it
            # is missing, or a detection that was removed here.
            counts = dict(db.execute(
                "SELECT Date, COUNT(*) FROM detections"
                " WHERE Date >= date('now', 'localtime', '-6 days') GROUP BY Date").fetchall())
            totals = db.execute(
                "WITH RECURSIVE d(n) AS (SELECT 0 UNION ALL SELECT n + 1 FROM d WHERE n < 6)"
                " SELECT date('now', 'localtime', '-' || n || ' days') FROM d").fetchall()
            payload['day_counts'] = {day: counts.get(day, 0) for (day,) in totals}
        reply = post(conf, payload)
        if rows:
            last_rowid = rows[-1][0]
            write_state(last_rowid)
            sent += len(rows)
        if caught_up:
            for day in reply.get('mismatch', []):
                day_rows = db.execute(ROW_SQL + ' WHERE Date = ? ORDER BY rowid', (day,)).fetchall()
                post(conf, {'station': station,
                            'resync': {'date': day, 'rows': [as_row(row) for row in day_rows]}})
                print(f'resent {day}: {len(day_rows)} detections')
            break
    print(f'sent {sent} new detections' + ('' if caught_up else ' (more waiting)'))


if __name__ == '__main__':
    try:
        main()
    except (urllib.error.URLError, sqlite3.Error, RuntimeError, OSError) as error:
        print(f'monitor push failed: {error}', file=sys.stderr)
        sys.exit(1)
