#!/usr/bin/env python3
"""Fill the monitor with made-up detections, through the same door the Pi uses.

    MONITOR_TOKEN=... python3 bin/test_feed.py https://<host>/ingest.php
    MONITOR_TOKEN=... python3 bin/test_feed.py https://<host>/ingest.php --live

Without --live it writes --days of history up to the present minute and exits.
With --live it then keeps adding a batch every --every minutes until stopped.
Everything goes in under the station name "test"; remove it afterwards with
    php bin/drop_station.php test
on the server. Run it again any time: each day it writes replaces that day.
"""
import argparse
import datetime
import getpass
import json
import os
import random
import sys
import time
import urllib.request
from zoneinfo import ZoneInfo

# (scientific name, common name, relative abundance, kind)
SPECIES = [
    ('Zonotrichia leucophrys', 'White-crowned Sparrow', 30, 'day'),
    ('Haemorhous mexicanus', 'House Finch', 26, 'day'),
    ('Calypte anna', "Anna's Hummingbird", 16, 'day'),
    ('Melozone crissalis', 'California Towhee', 14, 'day'),
    ('Aphelocoma californica', 'California Scrub-Jay', 10, 'day'),
    ('Mimus polyglottos', 'Northern Mockingbird', 10, 'day'),
    ('Zenaida macroura', 'Mourning Dove', 9, 'day'),
    ('Spinus psaltria', 'Lesser Goldfinch', 9, 'day'),
    ('Psaltriparus minimus', 'Bushtit', 7, 'day'),
    ('Corvus brachyrhynchos', 'American Crow', 7, 'day'),
    ('Setophaga coronata', 'Yellow-rumped Warbler', 6, 'day'),
    ('Sayornis nigricans', 'Black Phoebe', 5, 'day'),
    ('Thryomanes bewickii', "Bewick's Wren", 4, 'day'),
    ('Junco hyemalis', 'Dark-eyed Junco', 4, 'day'),
    ('Corvus corax', 'Common Raven', 3, 'day'),
    ('Corthylio calendula', 'Ruby-crowned Kinglet', 3, 'day'),
    ('Dryobates nuttallii', "Nuttall's Woodpecker", 3, 'day'),
    ('Melanerpes formicivorus', 'Acorn Woodpecker', 3, 'day'),
    ('Baeolophus inornatus', 'Oak Titmouse', 2, 'day'),
    ('Buteo jamaicensis', 'Red-tailed Hawk', 2, 'day'),
    ('Sialia mexicana', 'Western Bluebird', 2, 'day'),
    ('Turdus migratorius', 'American Robin', 2, 'day'),
    ('Bombycilla cedrorum', 'Cedar Waxwing', 1, 'day'),
    ('Bubo virginianus', 'Great Horned Owl', 2, 'night'),
    ('Tyto alba', 'Barn Owl', 1, 'night'),
]


def post(url, token, payload):
    request = urllib.request.Request(
        url, data=json.dumps(payload).encode('utf-8'), method='POST',
        headers={'Content-Type': 'application/json', 'Authorization': 'Bearer ' + token,
                 'User-Agent': 'avian-monitor-test-feed/1'})
    with urllib.request.urlopen(request, timeout=30) as response:
        reply = json.load(response)
    if not reply.get('ok'):
        raise SystemExit('monitor refused the upload: ' + str(reply.get('error')))
    return reply


def pick(rng, pool):
    return rng.choices(pool, weights=[s[2] for s in pool])[0]


def second_of_day(rng, kind):
    """A dawn peak and a smaller late-afternoon one; owls keep to the dark."""
    if kind == 'night':
        hour = rng.choice([0, 1, 2, 4, 5, 20, 21, 22, 23])
        return hour * 3600 + rng.randrange(3600)
    centre, spread = (7.6, 1.4) if rng.random() < 0.68 else (16.0, 1.5)
    hour = rng.gauss(centre, spread)
    while not 5.4 <= hour <= 18.2:
        hour = rng.gauss(centre, spread)
    return int(hour * 3600) + rng.randrange(60)


def day_rows(day, index, total_days, upto_second):
    rng = random.Random(day.toordinal())
    # The species list grows over the run, so the life list has first sightings.
    available = SPECIES[:max(8, len(SPECIES) - index * 2)] if index else SPECIES
    rows = []
    for _ in range(rng.randint(140, 320)):
        sci, com, _, kind = pick(rng, available)
        second = second_of_day(rng, kind)
        if second > upto_second:
            continue
        rows.append((second, sci, com, round(rng.uniform(0.70, 0.99), 4)))
    rows.sort()
    base = day.toordinal() * 100000
    return [{'id': base + n + 1, 'time': '%02d:%02d:%02d' % (s // 3600, s % 3600 // 60, s % 60),
             'sci': sci, 'com': com, 'conf': conf} for n, (s, sci, com, conf) in enumerate(rows)]


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('url', help='https://<host>/ingest.php')
    parser.add_argument('--days', type=int, default=14, help='days of history to write (default 14)')
    parser.add_argument('--live', action='store_true', help='keep adding detections until stopped')
    parser.add_argument('--every', type=int, default=5, help='minutes between live batches (default 5)')
    parser.add_argument('--tz', default='America/Los_Angeles', help='station timezone (match config.php)')
    parser.add_argument('--station', default='test')
    args = parser.parse_args()
    token = os.environ.get('MONITOR_TOKEN') or getpass.getpass('Monitor token: ')
    zone = ZoneInfo(args.tz)

    now = datetime.datetime.now(zone)
    count = 0
    for index in range(args.days - 1, -1, -1):
        day = now.date() - datetime.timedelta(days=index)
        upto = now.hour * 3600 + now.minute * 60 + now.second if index == 0 else 86400
        rows = day_rows(day, index, args.days, upto)
        post(args.url, token,
             {'station': args.station, 'resync': {'date': day.isoformat(), 'rows': rows}})
        count += len(rows)
        print(f'{day}  {len(rows)} detections')
    print(f'wrote {count} detections as station "{args.station}"')

    serial = 90000
    while args.live:
        time.sleep(max(1, args.every) * 60)
        now = datetime.datetime.now(zone)
        night = now.hour < 5 or now.hour >= 19
        pool = [s for s in SPECIES if (s[3] == 'night') == night] or SPECIES
        rows = []
        for _ in range(random.randint(0, (2 if night else 5) * max(1, args.every))):
            sci, com, _, _ = pick(random, pool)
            serial += 1
            moment = now - datetime.timedelta(seconds=random.randrange(max(1, args.every) * 60 - 5))
            rows.append({'id': now.date().toordinal() * 100000 + serial, 'date': moment.date().isoformat(),
                         'time': moment.strftime('%H:%M:%S'), 'sci': sci, 'com': com,
                         'conf': round(random.uniform(0.70, 0.99), 4)})
        post(args.url, token, {'station': args.station, 'rows': rows})
        print(now.strftime('%H:%M'), ', '.join(r['com'] for r in rows) or 'quiet')


if __name__ == '__main__':
    try:
        main()
    except KeyboardInterrupt:
        sys.exit(0)
