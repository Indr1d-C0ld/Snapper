<?php
declare(strict_types=1);

/* Avanzamento delle catture, in JSON, per assets/dalvivo.js.
 *   stato.php?s=codice,codice   al massimo 60 */

require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require_login();
session_write_close();                  // le altre pagine non devono aspettare questa

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$shorts = array_slice(array_values(array_filter(explode(',', (string)($_GET['s'] ?? '')),
    fn($s) => (bool)preg_match('/^[A-Za-z0-9]{5,12}$/', $s))), 0, 60);
$out = [];
if ($shorts) {
    $pdo = db();
    $st = $pdo->prepare("SELECT short, status, kind, tappa, CAST(strftime('%s','now') - strftime('%s', COALESCE(started_at, ts)) AS INTEGER) sec,
            (SELECT COUNT(*) FROM snapshots p WHERE p.status='pending' AND p.id < s.id) prima
        FROM snapshots s WHERE short IN (" . implode(',', array_fill(0, count($shorts), '?')) . ')');
    $st->execute($shorts);
    foreach ($st->fetchAll() as $r) {
        $testo = (string)($r['tappa'] ?? '');
        if ($r['status'] === 'pending') {
            $testo = (int)$r['prima'] ? 'In coda, ' . (int)$r['prima'] . ' prima di questa' : 'In coda, parte fra poco';
        } elseif (($r['kind'] ?? 'page') === 'site') {
            $p = json_decode((string)@file_get_contents(DATA_DIR . "/{$r['short']}/.progress.json"), true);
            $testo = is_array($p) ? ucfirst((string)($p['phase'] ?? 'raccolta')) . ' · ' . (int)($p['pages'] ?? 0) . ' pagine' : 'Preparo il download';
        }
        $n = 0;
        if (preg_match('~^(\d)/(\d) (.*)$~u', $testo, $m)) {
            [$n, $testo] = [(int)round(100 * ((int)$m[1] - 0.5) / (int)$m[2]), $m[3]];
        }
        $out[$r['short']] = ['stato' => $r['status'], 'testo' => $testo, 'perc' => $n, 'secondi' => $r['status'] === 'running' ? max(0, (int)$r['sec']) : null];
    }
}
echo json_encode(['prove' => (object)$out], JSON_UNESCAPED_UNICODE);
