<?php
declare(strict_types=1);

/* =========================================================================
 * Snapper – sorveglianza delle voci di Wikipedia.  SOLO da CLI (cron).
 *
 * Per ogni voce sorvegliata e scaduta: legge le ultime revisioni; se ce ne
 * sono di nuove rispetto all'ultima vista, le acquisisce (solo l'ultima, o
 * tutte fino a 50) come prova di origine 'wikiwatch'. Il riepilogo dei
 * cambiamenti lo calcola wiki-worker.php a acquisizione conclusa; il bot lo
 * riceve dagli eventi dell'API.
 * La prima volta si fissa solo il punto di partenza (e lo si archivia, se
 * non lo è già): nessun avviso.
 * =======================================================================*/

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/wikilib.php';

$pdo = db();
$due = $pdo->query("SELECT w.*, p.lang, p.pageid, p.title FROM wiki_watches w JOIN wiki_pages p ON p.id = w.wiki_page
                    WHERE w.enabled = 1 AND (w.last_check IS NULL
                      OR strftime('%s','now') - strftime('%s', w.last_check) >= w.every_hours * 3600)")->fetchAll();
$touch = $pdo->prepare('UPDATE wiki_watches SET last_check=CURRENT_TIMESTAMP, last_revid=COALESCE(?, last_revid) WHERE id=?');

foreach ($due as $w) {
    $wid = (int)$w['wiki_page'];
    $tag = "wiki-watch {$w['id']} {$w['lang']}:{$w['title']}";
    try {
        [$done, $pending] = wiki_known_revs($pdo, $wid);
        if ($pending) {
            echo "$tag: acquisizione già in corso, rinvio\n";
            continue;
        }
        [$rows] = wiki_history((string)$w['lang'], (int)$w['pageid'], [], null, 50);
        if (!$rows) {
            $touch->execute([null, $w['id']]);
            continue;
        }
        $latest = (int)$rows[0]['revid'];
        $last = $w['last_revid'] !== null ? (int)$w['last_revid'] : null;

        if ($last === null) {
            // primo controllo: si fissa il punto di partenza
            if (!isset($done[$latest])) {
                [$short] = wiki_enqueue($pdo, $wid, (string)$w['lang'], (string)$w['title'], [$latest], 'wikiwatch',
                    ['watch' => (int)$w['id'], 'baseline' => true]);
                echo "$tag: punto di partenza $latest ($short)\n";
            }
            $touch->execute([$latest, $w['id']]);
            continue;
        }
        if ($latest === $last) {
            $touch->execute([null, $w['id']]);
            continue;
        }
        $new = [];
        foreach ($rows as $r) {
            if ((int)$r['revid'] === $last) break;
            $new[] = $r;                                  // dalla più recente
        }
        $authors = array_values(array_unique(array_map(fn($r) => $r['user'] ?? '(nascosto)', $new)));
        $reverts = count(array_filter($new, fn($r) => array_intersect($r['tags'], WIKI_REVERT_TAGS) || in_array('mw-reverted', $r['tags'], true)));
        $want = $w['mode'] === 'all' ? array_column($new, 'revid') : [$latest];
        $want = array_values(array_filter(array_map('intval', $want), fn($id) => !isset($done[$id])));
        // revisione di confronto: l'ultima vista se archiviata, altrimenti la più recente archiviata
        $prev = isset($done[$last]) ? $last : ($done ? max(array_keys($done)) : null);
        $meta = ['watch' => (int)$w['id'], 'prev' => $prev, 'edits' => count($new), 'authors' => array_slice($authors, 0, 12),
                 'reverts' => $reverts, 'comments' => array_slice(array_map(fn($r) => mb_strimwidth((string)($r['comment'] ?? ''), 0, 120, '…'), $new), 0, 5),
                 'more' => count($rows) === 50 && !in_array($last, array_column($rows, 'revid'), true)];
        if ($want) {
            [$short] = wiki_enqueue($pdo, $wid, (string)$w['lang'], (string)$w['title'], array_slice($want, 0, WIKI_MAX_REVS), 'wikiwatch', $meta);
            echo "$tag: " . count($new) . " modifiche nuove, acquisite " . count($want) . " ($short)\n";
        }
        $touch->execute([$latest, $w['id']]);
    } catch (Throwable $ex) {
        // un errore (rete, Wikipedia sotto carico) non deve far ripetere il controllo ogni 5 minuti
        $touch->execute([null, $w['id']]);
        fwrite(STDERR, "$tag: " . $ex->getMessage() . "\n");
    }
}
