<?php
declare(strict_types=1);

/* Cerca le copie di una prova nella Wayback Machine e confronta la piu' vicina, o
 * quella scelta (ts). Solo POST: e' l'utente a decidere di contattare Internet Archive. */

require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/crawllib.php';
require __DIR__ . '/provalib.php';
require __DIR__ . '/waybacklib.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Metodo non consentito');
}
csrf_check();
session_write_close();                  // la Wayback puo' essere lenta: le altre pagine non aspettano

$row = pv_row((string)($_POST['short'] ?? ''));
if (!$row || !wb_possibile($row)) {
    http_response_code(400);
    exit('prova non adatta');
}
set_time_limit(240);
$short  = (string)$row['short'];
$quando = wb_quando($row);
$pdo    = db();
$ts     = (string)($_POST['ts'] ?? '');
$prima  = $ts !== '' ? wb_leggi($pdo, $short) : null;
$scelta = null;
foreach ($prima['copie'] ?? [] as $c) {
    if ($c['ts'] === $ts) $scelta = $c;
}
if ($scelta) {
    $data = ['url' => $prima['url'], 'copie' => $prima['copie'], 'errore' => null];
} else {
    // prima l'indirizzo richiesto, poi quello finale se i redirect lo hanno cambiato
    foreach (array_unique(array_filter([(string)$row['url'], (string)($row['final_url'] ?? '')])) as $u) {
        [$copie, $err] = wb_copie($u, $quando);
        if ($copie || $err !== null) break;
    }
    $data = ['url' => $u, 'copie' => $copie, 'errore' => $err];
    $scelta = wb_vicina($copie, $quando);
}
$testo = null;
$data['confronto'] = null;
if ($scelta) {
    [$data['confronto'], $testo, $data['errore']] = wb_confronta($row, $scelta);
}
wb_salva($pdo, $short, $data, $testo);
audit('WAYBACK ip=' . client_ip() . " short=$short copie=" . count($data['copie']) . ($data['errore'] ? ' errore' : ''));
header('Location: ' . app_url() . '/scheda.php?s=' . rawurlencode($short) . '#wayback');
