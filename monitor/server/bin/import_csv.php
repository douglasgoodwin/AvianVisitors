#!/usr/bin/env php
<?php
// Load a detections CSV exported from the Pi (Tools -> Your data, or
// /avian/api/export.php?what=detections) into the monitor database.
//
//   php bin/import_csv.php detections-2026-12-25.csv [station]
//
// Every day present in the file replaces what was imported earlier for that
// day. Detections sent by the Pi itself are left alone.
declare(strict_types=1);
require dirname(__DIR__) . '/lib.php';

if (PHP_SAPI !== 'cli' || $argc < 2) {
    fwrite(STDERR, "Usage: php bin/import_csv.php <detections.csv> [station]\n");
    exit(64);
}
$station = $argv[2] ?? 'home';
$file = fopen($argv[1], 'r');
if ($file === false) {
    fwrite(STDERR, "Cannot read {$argv[1]}\n");
    exit(1);
}
$header = array_map('strtolower', fgetcsv($file, null, ',', '"', '') ?: []);
$column = array_flip($header);
foreach (['date', 'time', 'sci_name', 'com_name', 'confidence'] as $needed) {
    if (!isset($column[$needed])) {
        fwrite(STDERR, "Missing column: $needed\n");
        exit(1);
    }
}
$days = [];
$skipped = 0;
while (($line = fgetcsv($file, null, ',', '"', '')) !== false) {
    $row = monitor_clean_row([
        'date' => $line[$column['date']] ?? null,
        'time' => $line[$column['time']] ?? null,
        'sci' => $line[$column['sci_name']] ?? null,
        'com' => $line[$column['com_name']] ?? null,
        'conf' => $line[$column['confidence']] ?? null,
    ]);
    if ($row === null) { $skipped++; continue; }
    $days[$row['date']][] = $row;
}
monitor_config();
$db = monitor_db();
$db->beginTransaction();
$stored = 0;
foreach ($days as $date => $rows) {
    $stored += monitor_replace_day($db, $station, $date, $rows, false);
}
$db->prepare('INSERT OR IGNORE INTO stations (station, last_push) VALUES (?, ?)')
    ->execute([$station, gmdate('Y-m-d\TH:i:s\Z')]);
$db->commit();
printf("Imported %d detections across %d days (%d rows skipped)\n", $stored, count($days), $skipped);
