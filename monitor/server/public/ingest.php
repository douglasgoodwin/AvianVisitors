<?php
// Receives detections from the Pi (monitor/pi/monitor_push.py).
//
// POST JSON, "Authorization: Bearer <token>". Two request shapes:
//   {"station": "home", "rows": [...], "day_counts": {"2026-12-25": 41, ...}}
//       Adds new rows. The reply lists the days whose stored count differs
//       from the Pi's, so the Pi can resend those days in full.
//   {"station": "home", "resync": {"date": "2026-12-25", "rows": [...]}}
//       Replaces one whole day. This is how a detection removed on the Pi
//       ("Mark incorrect") disappears here too.
declare(strict_types=1);
require dirname(__DIR__) . '/lib.php';

const MONITOR_MAX_BODY = 4 * 1024 * 1024;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    monitor_fail(405, 'POST only');
}
$config = monitor_config();
$token = (string)($config['token'] ?? '');
$header = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if ($token === '' || $token === 'CHANGE-ME' || !str_starts_with($header, 'Bearer ')
    || !hash_equals($token, substr($header, 7))) {
    monitor_fail(401, 'bad token');
}
$body = file_get_contents('php://input', false, null, 0, MONITOR_MAX_BODY + 1);
if ($body === false || strlen($body) > MONITOR_MAX_BODY) {
    monitor_fail(413, 'body too large');
}
$data = json_decode($body, true);
if (!is_array($data)) {
    monitor_fail(400, 'invalid JSON');
}
$station = $data['station'] ?? null;
if (!is_string($station) || preg_match('/\A[a-z0-9][a-z0-9_-]{0,31}\z/', $station) !== 1) {
    monitor_fail(400, 'invalid station');
}

$db = monitor_db();
$db->beginTransaction();
$stored = 0;
$mismatch = [];

if (isset($data['resync'])) {
    $resync = $data['resync'];
    $date = is_array($resync) ? ($resync['date'] ?? null) : null;
    $rows = is_array($resync) ? ($resync['rows'] ?? null) : null;
    if (!monitor_valid_date($date) || !is_array($rows)) {
        monitor_fail(400, 'invalid resync');
    }
    $clean = [];
    foreach ($rows as $row) {
        $row = is_array($row) ? monitor_clean_row($row + ['date' => $date]) : null;
        if ($row === null || $row['date'] !== $date || $row['id'] === null) {
            monitor_fail(400, 'invalid resync row');
        }
        $clean[] = $row;
    }
    $stored = monitor_replace_day($db, $station, $date, $clean, true);
} else {
    $rows = $data['rows'] ?? [];
    $counts = $data['day_counts'] ?? [];
    if (!is_array($rows) || !is_array($counts) || count($counts) > 31) {
        monitor_fail(400, 'invalid payload');
    }
    $insert = $db->prepare('INSERT INTO detections (station, src_id, date, time, sci, com, conf)
        VALUES (?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT (station, src_id) DO UPDATE SET
            date = excluded.date, time = excluded.time, sci = excluded.sci,
            com = excluded.com, conf = excluded.conf');
    // A row that was loaded earlier from a CSV export has no source id.
    // Drop that copy when the same detection arrives from the Pi.
    $dedupe = $db->prepare('DELETE FROM detections WHERE station = ? AND date = ? AND time = ?
        AND sci = ? AND src_id IS NULL');
    foreach ($rows as $row) {
        $row = is_array($row) ? monitor_clean_row($row) : null;
        if ($row === null || $row['id'] === null) {
            monitor_fail(400, 'invalid row');
        }
        $dedupe->execute([$station, $row['date'], $row['time'], $row['sci']]);
        $insert->execute([$station, $row['id'], $row['date'], $row['time'], $row['sci'], $row['com'], $row['conf']]);
        $stored++;
    }
    // Compare only what the Pi itself sent; hand-imported rows are not its to count.
    $count = $db->prepare('SELECT COUNT(*) FROM detections WHERE station = ? AND date = ? AND src_id IS NOT NULL');
    foreach ($counts as $date => $expected) {
        if (!monitor_valid_date($date) || !is_int($expected) || $expected < 0) {
            monitor_fail(400, 'invalid day_counts');
        }
        $count->execute([$station, $date]);
        if ((int)$count->fetchColumn() !== $expected) {
            $mismatch[] = $date;
        }
    }
}

$db->prepare('INSERT INTO stations (station, last_push) VALUES (?, ?)
    ON CONFLICT (station) DO UPDATE SET last_push = excluded.last_push')
    ->execute([$station, gmdate('Y-m-d\TH:i:s\Z')]);
$db->commit();

monitor_json(['ok' => true, 'stored' => $stored, 'mismatch' => $mismatch]);
