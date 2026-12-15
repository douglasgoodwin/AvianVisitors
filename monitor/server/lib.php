<?php
// Shared helpers for the bird monitor. Lives outside the web root.
declare(strict_types=1);

function monitor_config(): array {
    static $config = null;
    if ($config === null) {
        $path = __DIR__ . '/config.php';
        if (!is_file($path)) {
            monitor_fail(503, 'monitor is not configured');
        }
        $config = require $path;
        date_default_timezone_set($config['timezone'] ?? 'UTC');
    }
    return $config;
}

function monitor_db(): PDO {
    static $db = null;
    if ($db === null) {
        $config = monitor_config();
        $db = new PDO('sqlite:' . $config['db'], null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('PRAGMA busy_timeout = 5000');
        $db->exec('CREATE TABLE IF NOT EXISTS detections (
            id INTEGER PRIMARY KEY,
            station TEXT NOT NULL,
            src_id INTEGER,
            date TEXT NOT NULL,
            time TEXT NOT NULL,
            sci TEXT NOT NULL,
            com TEXT NOT NULL,
            conf REAL NOT NULL
        )');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS detections_src ON detections (station, src_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS detections_day ON detections (station, date, time)');
        $db->exec('CREATE INDEX IF NOT EXISTS detections_sci ON detections (station, sci)');
        $db->exec('CREATE TABLE IF NOT EXISTS stations (
            station TEXT PRIMARY KEY,
            last_push TEXT NOT NULL
        )');
    }
    return $db;
}

// The station whose detections the pages show: the one named in config.php,
// otherwise whichever station reported most recently.
function monitor_station(PDO $db): string {
    $config = monitor_config();
    if (!empty($config['station'])) return (string)$config['station'];
    $name = $db->query('SELECT station FROM stations ORDER BY last_push DESC LIMIT 1')->fetchColumn();
    return $name === false ? '' : (string)$name;
}

function monitor_json(array $payload, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function monitor_fail(int $status, string $error): never {
    monitor_json(['ok' => false, 'error' => $error], $status);
}

function monitor_valid_date(mixed $value): bool {
    return is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1
        && checkdate((int)substr($value, 5, 2), (int)substr($value, 8, 2), (int)substr($value, 0, 4));
}

// Normalise one detection. Returns null when a field is missing or malformed.
function monitor_clean_row(array $row): ?array {
    $date = $row['date'] ?? null;
    $time = $row['time'] ?? null;
    $sci = $row['sci'] ?? null;
    $com = $row['com'] ?? null;
    $conf = $row['conf'] ?? null;
    $id = $row['id'] ?? null;
    if (!monitor_valid_date($date)) return null;
    if (!is_string($time) || preg_match('/\A([01]\d|2[0-3]):[0-5]\d:[0-5]\d\z/', $time) !== 1) return null;
    foreach ([$sci, $com] as $name) {
        if (!is_string($name) || $name === '' || strlen($name) > 120
            || preg_match('/[\x00-\x1f\x7f]/', $name) === 1) return null;
    }
    if (!is_numeric($conf) || $conf < 0 || $conf > 1) return null;
    if ($id !== null && (!is_int($id) || $id < 1)) return null;
    return ['id' => $id, 'date' => $date, 'time' => $time, 'sci' => $sci, 'com' => $com, 'conf' => (float)$conf];
}

// Replace everything stored for one station and day with the given rows.
function monitor_replace_day(PDO $db, string $station, string $date, array $rows): int {
    $delete = $db->prepare('DELETE FROM detections WHERE station = ? AND date = ?');
    $delete->execute([$station, $date]);
    $insert = $db->prepare('INSERT OR REPLACE INTO detections (station, src_id, date, time, sci, com, conf)
        VALUES (?, ?, ?, ?, ?, ?, ?)');
    foreach ($rows as $row) {
        $insert->execute([$station, $row['id'], $date, $row['time'], $row['sci'], $row['com'], $row['conf']]);
    }
    return count($rows);
}
