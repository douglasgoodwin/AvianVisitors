<?php
// Copy to config.php (deploy.sh does this once and fills in the token).
// config.php sits outside the web root and is never served.
return [
    // Shared secret the Pi sends as "Authorization: Bearer <token>".
    'token'    => 'CHANGE-ME',
    // Shown at the top of the page.
    'title'    => 'Aves de El Sereno',
    // The station's timezone. Decides which day counts as "today".
    'timezone' => 'America/Los_Angeles',
    // Which station to show. null means whichever reported most recently.
    'station'  => null,
    // SQLite file. The directory must be writable by PHP-FPM (www-data).
    'db'       => __DIR__ . '/data/birds.sqlite',
];
