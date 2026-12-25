<?php
declare(strict_types=1);

/* Valore di prova, da riga di comando (come www-data):
 *   prova.php sigilla <codice>|--tutte     impronte e marche di oggi per le prove che ne sono prive
 *   prova.php verbale <codice>|--tutte     (ri)genera il verbale PDF
 *   prova.php controlla <codice>|--tutte   ricalcola le impronte e verifica le marche
 *   prova.php wacz <codice> <file.wacz>    esporta in formato WACZ (ReplayWeb.page, pywb)
 *   prova.php codice <codice>              nuovo codice di verifica: il vecchio smette di valere */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/provalib.php';

[$op, $che] = [$argv[1] ?? '', $argv[2] ?? ''];
if ($op === 'wacz' && ($out = $argv[3] ?? '') !== '') {
    require __DIR__ . '/waczlib.php';
    $row = pv_row($che);
    $h = null;
    if (!$row || $row['status'] !== 'ready' || !wacz_possibile($che)) {
        $err = 'nessun WARC da esportare, o piu\' grande di 4 GB';
    } elseif (!($h = @fopen($out, 'xb'))) {
        $err = "$out esiste gia' o non si puo' scrivere";
    } else {
        $err = wacz_scrivi(wacz_parti($row), (string)($row['done_at'] ?: $row['ts']), $h) && fclose($h) ? '' : 'scrittura non riuscita';
    }
    echo "$che: " . ($err === '' ? "esportata in $out" : "FALLITA: $err") . "\n";
    exit($err === '' ? 0 : 1);
}
if (!in_array($op, ['sigilla', 'verbale', 'controlla', 'codice'], true) || $che === '' || ($op === 'codice' && $che === '--tutte')) {
    fwrite(STDERR, "Uso: php prova.php sigilla|verbale|controlla <codice>|--tutte\n     php prova.php codice <codice>\n     php prova.php wacz <codice> <file.wacz>\n");
    exit(2);
}
$list = $che === '--tutte'
    ? array_column(db()->query("SELECT short FROM snapshots WHERE status='ready' ORDER BY ts")->fetchAll(), 'short') : [$che];
$fail = 0;
foreach ($list as $s) {
    $s = (string)$s;
    if (!pv_row($s)) {
        $msg = 'FALLITA: prova inesistente';
    } elseif ($op === 'sigilla') {
        $msg = pv_sigilla($s);
    } elseif ($op === 'controlla') {
        $bad = pv_controlla($s);
        $msg = $bad ? 'FALLITA: ' . implode('; ', array_slice($bad, 0, 10)) . (count($bad) > 10 ? '; e altri ' . (count($bad) - 10) : '') : 'integra';
    } else {
        pv_completa($s, $op === 'codice');
        $v = DATA_DIR . "/$s/verbale.pdf";
        clearstatcache();
        $msg = is_file($v) && time() - filemtime($v) < 120 ? 'verbale generato' : 'FALLITA: verbale non generato (senza manifesto va prima sigillata)';
    }
    $fail += (int)str_starts_with($msg, 'FALLITA');
    echo "$s: $msg\n";
}
exit($fail ? 1 : 0);
