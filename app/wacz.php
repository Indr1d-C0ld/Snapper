<?php
declare(strict_types=1);

/* Scarica una prova in formato WACZ.   wacz.php?s=codice */

require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/provalib.php';
require __DIR__ . '/waczlib.php';
require_login();
session_write_close();                  // un archivio grande non deve bloccare le altre pagine

$row = pv_row((string)($_GET['s'] ?? ''));
if (!$row || $row['status'] !== 'ready' || !wacz_possibile((string)$row['short'])) {
    http_response_code(404);
    layout_head('Snapper — WACZ');
    layout_masthead('sheet');
    echo '<div class="wrap"><div class="empty">Questa prova non ha un WARC da esportare, oppure supera i 4 GB.</div></div>';
    layout_foot();
    exit;
}
set_time_limit(0);
$parti = wacz_parti($row);
while (ob_get_level()) {
    ob_end_clean();
}
header('Content-Type: application/wacz');
header('Content-Disposition: attachment; filename="snapper-' . $row['short'] . '.wacz"');
header('Content-Length: ' . wacz_peso($parti));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
wacz_scrivi($parti, (string)($row['done_at'] ?: $row['ts']), fopen('php://output', 'wb'));
