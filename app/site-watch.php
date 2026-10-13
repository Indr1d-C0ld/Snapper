<?php
declare(strict_types=1);

/* =========================================================================
 * Snapper – sorveglianza dei siti.  SOLO da CLI (cron).
 *
 * Per ogni sito sorvegliato e scaduto riaccoda un download con le stesse
 * opzioni, come nuova versione della stessa catena (origine 'sitewatch').
 * Il confronto con la versione precedente lo fa crawl-worker.php a download
 * concluso; il bot lo riceve dagli eventi dell'API.
 * =======================================================================*/

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/crawllib.php';

$pdo = db();
$due = $pdo->query("SELECT * FROM site_watches WHERE enabled = 1 AND (last_run IS NULL
                      OR strftime('%s','now') - strftime('%s', last_run) >= every_hours * 3600)")->fetchAll();
foreach ($due as $w) {
    $tag = "site-watch {$w['id']} {$w['url']}";
    // il download precedente non è ancora finito: si aspetta
    if ($w['last_short']) {
        $s = $pdo->prepare("SELECT status FROM snapshots WHERE short=?");
        $s->execute([$w['last_short']]);
        $st = (string)($s->fetch()['status'] ?? '');
        $s->closeCursor();
        if (in_array($st, ['pending', 'running'], true)) {
            continue;
        }
    }
    [$ok, $reason] = validate_public_url((string)$w['url']);
    if (!$ok) {
        $pdo->prepare('UPDATE site_watches SET last_run=CURRENT_TIMESTAMP WHERE id=?')->execute([$w['id']]);
        fwrite(STDERR, "$tag: indirizzo rifiutato ($reason)\n");
        continue;
    }
    $parent = $w['last_short'] ? chain_parent((string)$w['last_short']) : null;
    $o = crawl_options(json_decode((string)$w['options'], true) ?: []);
    [$short] = site_enqueue($pdo, (string)$w['url'], $o, 'sitewatch', $parent);
    $pdo->prepare('UPDATE site_watches SET last_run=CURRENT_TIMESTAMP, last_short=? WHERE id=?')->execute([$short, $w['id']]);
    echo "$tag -> $short\n";
}
