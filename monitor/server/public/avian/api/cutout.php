<?php
// Remote-monitor stand-in for AvianVisitors' avian/api/cutout.php: serves the
// bundled illustration for a species. No generation and no Wikipedia fallback;
// a species without bundled art is a 404.
//   ?sci=Calypte anna[&pose=2]
declare(strict_types=1);

$sci = trim((string)($_GET['sci'] ?? ''));
if (!preg_match('/\A[A-Z][A-Za-z-]{1,39}(?: [a-z][A-Za-z-]{1,39}){1,3}\z/D', $sci)) {
    http_response_code(400);
    exit('invalid sci');
}
$pose = (string)($_GET['pose'] ?? '1');
if (!preg_match('/\A(?:[1-9]|[12][0-9]|3[0-2])\z/D', $pose)) {
    http_response_code(400);
    exit('invalid illustration choice');
}
$slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($sci)), '-');
$art = dirname(__DIR__, 3) . '/art';
$candidates = [
    "$art/illustrations/$slug" . ($pose === '1' ? '' : "-$pose") . '.png',
    "$art/illustrations/$slug.png",
    "$art/cutouts/$slug.png",
];
foreach ($candidates as $path) {
    if (is_file($path) && filesize($path) > 1024) {
        header('Content-Type: image/png');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: public, max-age=604800');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }
}
http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo 'no illustration bundled for this species';
