<?php
// Read-only JSON for the page.
//   ?view=summary[&date=YYYY-MM-DD]   one day: figures, hours, species, recent
//   ?view=lifelist                    every species ever heard
declare(strict_types=1);
require dirname(__DIR__) . '/lib.php';

$config = monitor_config();
$db = monitor_db();
header('Cache-Control: public, max-age=20');

$name = monitor_station($db);
$station = $db->prepare('SELECT last_push FROM stations WHERE station = ?');
$station->execute([$name]);
$station = $station->fetch() ?: [];
$today = date('Y-m-d');
$view = $_GET['view'] ?? 'summary';

if ($view === 'lifelist') {
    $rows = $db->prepare('SELECT com, sci, COUNT(*) AS n, MIN(date) AS first_seen, MAX(date) AS last_seen
        FROM detections WHERE station = ? GROUP BY sci ORDER BY n DESC, com');
    $rows->execute([$name]);
    monitor_json(['ok' => true, 'species' => $rows->fetchAll()]);
}
if ($view !== 'summary') {
    monitor_fail(400, 'unknown view');
}

$date = $_GET['date'] ?? $today;
if (!monitor_valid_date($date)) {
    monitor_fail(400, 'invalid date');
}

$all = $db->prepare('SELECT COUNT(*) AS n, COUNT(DISTINCT sci) AS species, MIN(date) AS first_date
    FROM detections WHERE station = ?');
$all->execute([$name]);
$all = $all->fetch();

$hourly = array_fill(0, 24, 0);
$species = [];
$rows = $db->prepare("SELECT sci, com, CAST(substr(time, 1, 2) AS INTEGER) AS hour, COUNT(*) AS n,
        MIN(time) AS first, MAX(time) AS last, MAX(conf) AS best
    FROM detections WHERE station = ? AND date = ? GROUP BY sci, hour");
$rows->execute([$name, $date]);
foreach ($rows as $row) {
    $hour = (int)$row['hour'];
    $hourly[$hour] += (int)$row['n'];
    $entry = $species[$row['sci']] ?? [
        'com' => $row['com'], 'sci' => $row['sci'], 'n' => 0,
        'first' => $row['first'], 'last' => $row['last'], 'best' => 0.0,
        'hours' => array_fill(0, 24, 0), 'new' => false,
    ];
    $entry['n'] += (int)$row['n'];
    $entry['first'] = min($entry['first'], $row['first']);
    $entry['last'] = max($entry['last'], $row['last']);
    $entry['best'] = max($entry['best'], round((float)$row['best'], 2));
    $entry['hours'][$hour] = (int)$row['n'];
    $species[$row['sci']] = $entry;
}
if ($species) {
    // A species is "new" when this day is the first day it was ever heard.
    $firsts = $db->prepare('SELECT sci FROM detections WHERE station = ? GROUP BY sci HAVING MIN(date) = ?');
    $firsts->execute([$name, $date]);
    foreach ($firsts->fetchAll(PDO::FETCH_COLUMN) as $sci) {
        if (isset($species[$sci])) $species[$sci]['new'] = true;
    }
}
$species = array_values($species);
usort($species, static fn(array $a, array $b): int => [$b['n'], $a['com']] <=> [$a['n'], $b['com']]);

$recent = $db->prepare('SELECT time, com, sci, ROUND(conf, 2) AS conf FROM detections
    WHERE station = ? AND date = ? ORDER BY time DESC LIMIT 12');
$recent->execute([$name, $date]);

$latest = $db->prepare('SELECT date, time, com, sci FROM detections WHERE station = ?
    ORDER BY date DESC, time DESC LIMIT 1');
$latest->execute([$name]);

$from = date('Y-m-d', strtotime($today . ' -29 days'));
$byDay = $db->prepare('SELECT date, COUNT(*) AS n, COUNT(DISTINCT sci) AS species FROM detections
    WHERE station = ? AND date BETWEEN ? AND ? GROUP BY date');
$byDay->execute([$name, $from, $today]);
$byDay = array_column($byDay->fetchAll(), null, 'date');
$days = [];
for ($i = 29; $i >= 0; $i--) {
    $day = date('Y-m-d', strtotime($today . " -$i days"));
    $days[] = ['date' => $day, 'n' => (int)($byDay[$day]['n'] ?? 0), 'species' => (int)($byDay[$day]['species'] ?? 0)];
}

monitor_json([
    'ok' => true,
    'title' => (string)($config['title'] ?? 'Birds'),
    'date' => $date,
    'today' => $today,
    'now' => date('H:i'),
    'last_push' => $station['last_push'] ?? null,
    'latest' => $latest->fetch() ?: null,
    'totals' => [
        'day' => array_sum($hourly),
        'day_species' => count($species),
        'all' => (int)$all['n'],
        'all_species' => (int)$all['species'],
        'first_date' => $all['first_date'],
    ],
    'hourly' => $hourly,
    'species' => $species,
    'recent' => $recent->fetchAll(),
    'days' => $days,
]);
