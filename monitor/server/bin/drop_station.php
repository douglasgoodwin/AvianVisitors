#!/usr/bin/env php
<?php
// Remove one station and all of its detections, e.g. the test feed:
//   sudo -u www-data php bin/drop_station.php test
declare(strict_types=1);
require dirname(__DIR__) . '/lib.php';

if (PHP_SAPI !== 'cli' || $argc !== 2) {
    fwrite(STDERR, "Usage: php bin/drop_station.php <station>\n");
    exit(64);
}
monitor_config();
$db = monitor_db();
$db->beginTransaction();
$gone = $db->prepare('DELETE FROM detections WHERE station = ?');
$gone->execute([$argv[1]]);
$db->prepare('DELETE FROM stations WHERE station = ?')->execute([$argv[1]]);
$db->commit();
printf("Removed station \"%s\" and %d detections\n", $argv[1], $gone->rowCount());
