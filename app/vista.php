<?php
declare(strict_types=1);

/* File di una pagina inviata dal browser (estensione), solo per chi ha fatto l'accesso.
 *   vista.php/codice/          la pagina
 *   vista.php/codice/file      un file della prova
 * Non sta in /archives/, che e' pubblico: puo' essere cio' che si vede dopo un accesso. */

require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/provalib.php';
require_login();
session_write_close();

$tipi = ['page.singlefile.html' => 'text/html; charset=utf-8', 'shot.png' => 'image/png', 'thumb.webp' => 'image/webp', 'diff.png' => 'image/png',
    'page.pdf' => 'application/pdf', 'verbale.pdf' => 'application/pdf', 'text.txt' => 'text/plain; charset=utf-8',
    'capture.json' => 'application/json', 'bundle.zip' => 'application/zip', 'SHA256SUMS' => 'text/plain; charset=utf-8',
    'SHA256SUMS.ots' => 'application/octet-stream', 'SHA256SUMS.tsr' => 'application/octet-stream'];
[, $short, $f] = array_pad(explode('/', (string)($_SERVER['PATH_INFO'] ?? ''), 3), 3, '');
$f = $f === '' ? 'page.singlefile.html' : $f;
$row = pv_row($short);
$file = DATA_DIR . "/$short/$f";
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
if (!$row || ($row['kind'] ?? '') !== 'vista' || !isset($tipi[$f]) || !is_file($file)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('non trovato');
}
if (!str_ends_with($f, '.pdf')) {           // il visore PDF del browser non funziona dentro la sandbox
    // HTML di terzi: origine anonima, niente script, nessuna richiesta verso l'esterno
    header("Content-Security-Policy: sandbox allow-popups; default-src 'none'; img-src data: 'self'; media-src data:; font-src data:; style-src 'unsafe-inline' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
}
header('Content-Type: ' . $tipi[$f]);
header('Content-Length: ' . filesize($file));
header('Cache-Control: private, no-cache');
if (in_array($tipi[$f], ['application/zip', 'application/octet-stream'], true)) {
    header("Content-Disposition: attachment; filename=\"$short-$f\"");
}
while (ob_get_level()) {
    ob_end_clean();
}
readfile($file);
