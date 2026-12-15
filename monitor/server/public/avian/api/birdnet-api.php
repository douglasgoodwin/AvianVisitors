<?php
// Remote-monitor stand-in for AvianVisitors' avian/api/birdnet-api.php.
//
// The collage frontend (avian/frontend) asks this URL for its data. On the Pi
// the real file reads BirdNET-Pi's birds.db. Here the same actions and the
// same JSON shapes are answered from the monitor's own database, which the
// Pi (or bin/test_feed.py) fills through ingest.php. The queries follow the
// original file; "now" comes from the station timezone in config.php because
// this server's clock is not the station's.
//
//   stats, lifelist, recent, species, timeseries, firstseen, calendar,
//   rhythm, hourly
//
// There is no audio here, so detections carry no recording file.
declare(strict_types=1);
require dirname(__DIR__, 3) . '/lib.php';

$config = monitor_config();
$db = monitor_db();
$station = monitor_station($db);
header('Cache-Control: no-cache');
header('Referrer-Policy: no-referrer');

function rows(PDO $db, string $sql, array $bind = []): array {
    $statement = $db->prepare($sql);
    foreach ($bind as $key => $value) {
        $statement->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $statement->execute();
    return $statement->fetchAll();
}
function one(PDO $db, string $sql, array $bind = []): ?array {
    return rows($db, $sql, $bind)[0] ?? null;
}
function respond(array $payload, int $status = 200): never {
    $payload['educator_scope'] = null;
    monitor_json($payload, $status);
}
function back(string $anchor, int $hours): string {
    return date('Y-m-d H:i:s', strtotime($anchor) - $hours * 3600);
}

const AT = "(date || ' ' || time)";
$today = date('Y-m-d');
$now = date('Y-m-d H:i:s');
$nowSlot = (int)date('G') * 60 + (int)date('i');

function dateContext(string $today, string $now): array {
    $asked = $_GET['date'] ?? null;
    if ($asked !== null && (!monitor_valid_date($asked) || $asked > $today)) {
        respond(['error' => 'bad date'], 400);
    }
    $date = $asked ?? $today;
    $isToday = $date === $today;
    return ['date' => $date, 'today' => $today, 'is_today' => $isToday,
        'anchor' => $isToday ? $now : $date . ' 23:59:59'];
}

$action = $_GET['action'] ?? 'stats';
$S = [':s' => $station];

switch ($action) {
    case 'stats': {
        $ctx = dateContext($today, $now);
        $through = $S + [':anchor' => $ctx['anchor']];
        $day = $S + [':d' => $ctx['date']];
        $since = static fn(int $hours): array => $through + [':from' => back($ctx['anchor'], $hours)];
        $count = static fn(string $what, string $where, array $bind): int =>
            (int)(one($db, "SELECT $what AS n FROM detections WHERE station = :s AND $where", $bind)['n'] ?? 0);
        $window = AT . ' <= :anchor AND ' . AT . ' > :from';
        respond([
            'totals' => [
                'detections' => $count('COUNT(*)', AT . ' <= :anchor', $through),
                'species' => $count('COUNT(DISTINCT sci)', AT . ' <= :anchor', $through),
            ],
            'today' => [
                'detections' => $count('COUNT(*)', 'date = :d', $day),
                'species' => $count('COUNT(DISTINCT sci)', 'date = :d', $day),
            ],
            'last_hour' => ['detections' => $count('COUNT(*)', $window, $since(1))],
            'week' => [
                'detections' => $count('COUNT(*)', $window, $since(168)),
                'species' => $count('COUNT(DISTINCT sci)', $window, $since(168)),
            ],
            'started' => one($db, 'SELECT MIN(date) AS d FROM detections WHERE station = :s AND ' . AT . ' <= :anchor', $through)['d'] ?? null,
            'date' => $ctx['date'],
            'station_date' => $ctx['today'],
            'is_today' => $ctx['is_today'],
            'anchor' => $ctx['anchor'],
            'as_of' => date('c'),
        ]);
    }

    case 'lifelist': {
        respond(['species' => rows($db,
            'SELECT sci, com, MIN(' . AT . ') AS first_seen, MAX(' . AT . ') AS last_seen,
                    COUNT(*) AS n, MAX(conf) AS best_conf
             FROM detections WHERE station = :s GROUP BY sci ORDER BY first_seen ASC', $S),
            'as_of' => date('c')]);
    }

    case 'recent': {
        $hours = max(1, min(1000000, (int)($_GET['hours'] ?? 24)));
        $ctx = dateContext($today, $now);
        $where = 'station = :s AND ' . AT . ' <= :anchor';
        $bind = $S + [':anchor' => $ctx['anchor']];
        $start = null;
        if ($hours < 1000000) {
            $start = back($ctx['anchor'], $hours);
            $where .= ' AND ' . AT . ' > :from';
            $bind[':from'] = $start;
        }
        $species = rows($db,
            "SELECT sci, com, COUNT(*) AS n, MAX(conf) AS best_conf, MAX(" . AT . ") AS last_seen
             FROM detections WHERE $where GROUP BY sci ORDER BY last_seen DESC", $bind);
        foreach ($species as &$row) {
            $best = one($db,
                "SELECT id, date, time FROM detections WHERE sci = :sci AND $where ORDER BY conf DESC LIMIT 1",
                $bind + [':sci' => $row['sci']]);
            $row['top_file'] = null;
            $row['detection_id'] = $best ? (int)$best['id'] : null;
            $row['top_at'] = $best ? $best['date'] . ' ' . $best['time'] : null;
        }
        unset($row);
        respond([
            'hours' => $hours, 'date' => $ctx['date'], 'station_date' => $ctx['today'],
            'is_today' => $ctx['is_today'], 'anchor' => $ctx['anchor'],
            'reset_at_midnight' => false, 'midnight_clamped' => false, 'window_start' => $start,
            'species' => $species, 'site_name' => (string)($config['title'] ?? 'Birds'), 'as_of' => date('c'),
        ]);
    }

    case 'species': {
        $sci = $_GET['sci'] ?? '';
        if (!is_string($sci) || $sci === '') respond(['error' => 'sci= required'], 400);
        $limit = max(1, min(1000, (int)($_GET['limit'] ?? 500)));
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        $bind = $S + [':sci' => $sci];
        $detections = rows($db,
            "SELECT id AS detection_id, date AS d, time AS t, NULL AS file, conf
             FROM detections WHERE station = :s AND sci = :sci
             ORDER BY date DESC, time DESC LIMIT $limit OFFSET $offset", $bind);
        $summary = one($db,
            'SELECT com, COUNT(*) AS total, MIN(' . AT . ') AS first_seen, MAX(' . AT . ') AS last_seen,
                    MAX(conf) AS best_conf FROM detections WHERE station = :s AND sci = :sci', $bind);
        respond(['sci' => $sci, 'summary' => $summary, 'detections' => $detections,
            'page' => ['limit' => $limit, 'offset' => $offset, 'returned' => count($detections)]]);
    }

    case 'timeseries': {
        $days = max(1, min(90, (int)($_GET['days'] ?? 30)));
        $range = static fn(int $n): array => $S + [':from' => date('Y-m-d', strtotime("$today -$n days")), ':to' => $today];
        respond([
            'days' => $days,
            'daily' => rows($db,
                'SELECT date, COUNT(*) AS detections, COUNT(DISTINCT sci) AS species FROM detections
                 WHERE station = :s AND date >= :from AND date <= :to GROUP BY date ORDER BY date', $range($days - 1)),
            'by_hour' => rows($db,
                "SELECT CAST(substr(time, 1, 2) AS INTEGER) AS hour, COUNT(*) AS detections FROM detections
                 WHERE station = :s AND date >= :from AND date <= :to GROUP BY hour ORDER BY hour", $range(30)),
            'as_of' => date('c'),
        ]);
    }

    case 'firstseen': {
        $limit = max(1, min(50, (int)($_GET['limit'] ?? 10)));
        $ctx = dateContext($today, $now);
        respond([
            'date' => $ctx['date'], 'station_date' => $ctx['today'], 'is_today' => $ctx['is_today'],
            'species' => rows($db,
                'SELECT sci, com, MIN(' . AT . ') AS first_seen, COUNT(*) AS total FROM detections
                 WHERE station = :s AND ' . AT . " <= :anchor GROUP BY sci ORDER BY first_seen DESC LIMIT $limit",
                $S + [':anchor' => $ctx['anchor']]),
            'as_of' => date('c'),
        ]);
    }

    case 'calendar': {
        $days = rows($db,
            'SELECT date, COUNT(*) AS detections, COUNT(DISTINCT sci) AS species FROM detections
             WHERE station = :s AND date <= :today GROUP BY date ORDER BY date', $S + [':today' => $today]);
        respond([
            'station_date' => $today,
            'first_date' => $days[0]['date'] ?? null,
            'last_date' => $days ? $days[count($days) - 1]['date'] : null,
            'days' => $days,
            'as_of' => date('c'),
        ]);
    }

    case 'rhythm': {
        $days = max(1, min(30, (int)($_GET['days'] ?? 7)));
        $hours = max(1, min(1000000, (int)($_GET['hours'] ?? 24)));
        $ctx = dateContext($today, $now);
        $slot = '(CAST(substr(time, 1, 2) AS INTEGER) * 60 + CAST(substr(time, 4, 2) AS INTEGER))';
        $mode = $hours === 168 ? 'week' : ($hours >= 1000000 ? 'all-day' : 'day');
        if ($mode === 'week') {
            $block = static fn(string $as, int $from, int $to): array => rows($db,
                "SELECT $slot AS slot, ROUND(COUNT(*) * 1.0 / 7, 2) AS $as FROM detections
                 WHERE station = :s AND " . AT . ' > :from AND ' . AT . ' <= :to GROUP BY slot ORDER BY slot',
                $S + [':from' => back($ctx['anchor'], $from), ':to' => back($ctx['anchor'], $to)]);
            $current = $block('detections', 168, 0);
            $average = $block('avg', 336, 168);
        } else {
            $current = rows($db,
                "SELECT $slot AS slot, COUNT(*) AS detections FROM detections
                 WHERE station = :s AND date = :d GROUP BY slot ORDER BY slot", $S + [':d' => $ctx['date']]);
            $average = rows($db,
                "SELECT $slot AS slot, ROUND(COUNT(*) * 1.0 / $days, 2) AS avg FROM detections
                 WHERE station = :s AND date >= :from AND date < :d GROUP BY slot ORDER BY slot",
                $S + [':d' => $ctx['date'], ':from' => date('Y-m-d', strtotime($ctx['date'] . " -$days days"))]);
        }
        $slotNow = ($ctx['is_today'] && $mode !== 'week') ? $nowSlot : 1439;
        respond([
            'days' => $days, 'hours' => $hours, 'mode' => $mode, 'date' => $ctx['date'],
            'station_date' => $ctx['today'], 'is_today' => $ctx['is_today'], 'slots' => 1440,
            'today' => $current, 'avg' => $average,
            'now_slot' => $slotNow, 'now_hour' => intdiv($slotNow, 60),
            'range_start_slot' => $hours <= 1 ? max(0, $slotNow - 59) : ($hours <= 12 ? max(0, $slotNow - 719) : 0),
            'range_end_slot' => $hours <= 12 ? $slotNow : 1439,
            'as_of' => date('c'),
        ]);
    }

    case 'hourly': {
        $ctx = dateContext($today, $now);
        $limit = max(1, min(30, (int)($_GET['limit'] ?? 15)));
        $found = rows($db,
            "WITH top AS (
                SELECT sci FROM detections WHERE station = :s AND date = :d
                GROUP BY sci ORDER BY COUNT(*) DESC, sci ASC LIMIT $limit)
             SELECT d.sci, d.com, CAST(substr(d.time, 1, 2) AS INTEGER) AS hour, COUNT(*) AS n
             FROM detections d JOIN top ON top.sci = d.sci
             WHERE d.station = :s AND d.date = :d GROUP BY d.sci, hour", $S + [':d' => $ctx['date']]);
        $species = [];
        foreach ($found as $row) {
            $species[$row['sci']] ??= ['sci' => $row['sci'], 'com' => $row['com'], 'total' => 0, 'hours' => []];
            $species[$row['sci']]['hours'][] = ['hour' => (int)$row['hour'], 'n' => (int)$row['n']];
            $species[$row['sci']]['total'] += (int)$row['n'];
        }
        $species = array_values($species);
        usort($species, static fn(array $a, array $b): int => $b['total'] <=> $a['total'] ?: strcmp($a['sci'], $b['sci']));
        respond([
            'date' => $ctx['date'], 'station_date' => $ctx['today'], 'is_today' => $ctx['is_today'],
            'anchor_hour' => $ctx['is_today'] ? (int)date('G') : 23,
            'species' => $species, 'as_of' => date('c'),
        ]);
    }

    default:
        respond(['error' => 'unknown action'], 404);
}
