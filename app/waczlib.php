<?php
declare(strict_types=1);

/* =========================================================================
 * Esportazione WACZ 1.1.1 (https://specs.webrecorder.net/wacz/1.1.1/): il WARC di
 * una prova con indice, elenco delle pagine e impronte, in un solo file che
 * ReplayWeb.page e pywb aprono senza Snapper. Si compone al volo: il WARC resta
 * byte per byte quello del manifesto, e su disco non si duplica nulla.
 * Solo funzioni: le usano wacz.php e prova.php.
 * =======================================================================*/

const WACZ_MAX = 0xFFFF0000;            // oltre 4 GB servirebbe ZIP64

function wacz_possibile(string $short): bool
{
    $w = DATA_DIR . "/$short/warc/$short";
    return is_file("$w.warc.gz") && is_file("$w.cdxj") && filesize("$w.warc.gz") < WACZ_MAX;
}

/** "20261225101500" -> "2026-12-25T10:15:00Z" */
function wacz_ora(string $ts): string
{
    return preg_replace('/^(\d{4})(\d\d)(\d\d)(\d\d)(\d\d)(\d\d)$/', '$1-$2-$3T$4:$5:$6Z', $ts);
}

/** pagine da elencare: [['url','ts','title'(,'text')], ...], la prima e' quella di partenza */
function wacz_pagine(array $row, array $righe): array
{
    $quando = [];
    foreach ($righe as $l) {
        [, $ts, $j] = array_pad(explode(' ', $l, 3), 3, '');
        $j = json_decode($j, true);
        if (is_array($j) && isset($j['url']) && !((int)($j['status'] ?? 0) >= 300 && (int)$j['status'] < 400)) {
            $quando[(string)$j['url']] = $ts;
        }
    }
    $prima = null;
    foreach ([$row['final_url'] ?? '', $row['url']] as $u) {
        $u = explode('#', (string)$u, 2)[0];
        foreach ([$u, "$u/"] as $x) {           // https://esempio.it e https://esempio.it/
            if ($prima === null && isset($quando[$x])) $prima = $x;
        }
    }
    $out = [];
    if (($row['kind'] ?? 'page') === 'site') {
        $s = db()->prepare("SELECT url, title FROM site_pages WHERE short=? AND type='html' ORDER BY depth, id");
        $s->execute([$row['short']]);
        foreach ($s->fetchAll() as $p) {
            if (isset($quando[$p['url']])) {
                $x = ['url' => $p['url'], 'ts' => wacz_ora($quando[$p['url']]), 'title' => $p['title'] ?: $p['url']];
                $p['url'] === $prima ? array_unshift($out, $x) : $out[] = $x;
            }
        }
    }
    if (!$out && $prima !== null) {
        $t = (string)@file_get_contents(DATA_DIR . "/{$row['short']}/text.txt", false, null, 0, 1_000_000);
        $out[] = ['url' => $prima, 'ts' => wacz_ora($quando[$prima]), 'title' => $row['title'] ?: $prima, 'text' => $t];
    }
    return $out;
}

/**
 * Parti del file: nome => ['dati' => testo] oppure ['file' => percorso]; con
 * dimensione, CRC-32 e SHA-256 gia' calcolati.
 */
function wacz_parti(array $row): array
{
    $short = (string)$row['short'];
    $dir = DATA_DIR . "/$short";
    $righe = file("$dir/warc/$short.cdxj", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    sort($righe, SORT_STRING);
    $pag = wacz_pagine($row, $righe);
    $js = fn(array $x) => json_encode($x, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $elenco = $js(['format' => 'json-pages-1.0', 'id' => 'pages', 'title' => 'Pagine', 'hasText' => isset($pag[0]['text'])]) . "\n";
    foreach ($pag as $i => $p) {
        $elenco .= $js(['id' => substr(hash('sha256', "$short|$i|{$p['url']}"), 0, 22)] + $p) . "\n";
    }
    $parti = [
        "archive/$short.warc.gz" => ['file' => "$dir/warc/$short.warc.gz"],
        'indexes/index.cdxj'     => ['dati' => $righe ? implode("\n", $righe) . "\n" : ''],
        'pages/pages.jsonl'      => ['dati' => $elenco],
    ];
    // manifesto e marche: chi riceve il file puo' controllare il WARC senza Snapper
    foreach (['SHA256SUMS', 'SHA256SUMS.ots', 'SHA256SUMS.tsr', 'SIGILLO.sha256', 'SIGILLO.sha256.ots', 'SIGILLO.sha256.tsr', 'verbale.pdf'] as $f) {
        if (is_file("$dir/$f")) $parti["snapper/$f"] = ['file' => "$dir/$f"];
    }
    $misura = function (array $p): array {
        [$s, $c] = [hash_init('sha256'), hash_init('crc32b')];
        $n = 0;
        if (isset($p['file'])) {
            $h = fopen($p['file'], 'rb');
            while (($b = fread($h, 1 << 20)) !== false && $b !== '') {
                hash_update($s, $b);
                hash_update($c, $b);
                $n += strlen($b);
            }
            fclose($h);
        } else {
            hash_update($s, $p['dati']);
            hash_update($c, $p['dati']);
            $n = strlen($p['dati']);
        }
        return $p + ['n' => $n, 'sha' => hash_final($s), 'crc' => hexdec(hash_final($c))];
    };
    $parti = array_map($misura, $parti);
    $quando = str_replace(' ', 'T', (string)($row['done_at'] ?: $row['ts'])) . 'Z';
    $pkg = ['profile' => 'data-package', 'wacz_version' => '1.1.1', 'software' => 'Snapper', 'created' => $quando,
        'title' => $row['title'] ?: $row['url'], 'description' => "Prova $short archiviata con Snapper da {$row['url']}"];
    if ($pag) {
        $pkg += ['mainPageUrl' => $pag[0]['url'], 'mainPageDate' => $pag[0]['ts']];
    }
    $pkg['resources'] = [];
    foreach ($parti as $nome => $p) {
        $pkg['resources'][] = ['name' => basename($nome), 'path' => $nome, 'hash' => 'sha256:' . $p['sha'], 'bytes' => $p['n']];
    }
    $pkg = json_encode($pkg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $parti['datapackage.json'] = $misura(['dati' => $pkg]);
    $parti['datapackage-digest.json'] = $misura(['dati' => $js(['path' => 'datapackage.json', 'hash' => 'sha256:' . hash('sha256', $pkg)])]);
    return $parti;
}

/** peso esatto dello ZIP (parti non compresse, come chiede il formato per il WARC) */
function wacz_peso(array $parti): int
{
    $n = 22;
    foreach ($parti as $nome => $p) {
        $n += 30 + 46 + 2 * strlen($nome) + $p['n'];
    }
    return $n;
}

/** scrive lo ZIP su $out; false se un file e' cambiato mentre si leggeva o chi riceve ha chiuso */
function wacz_scrivi(array $parti, string $quando, $out): bool
{
    $t = getdate(max(strtotime("$quando UTC") ?: 0, 315619200));
    $dos = (($t['year'] - 1980) << 25) | ($t['mon'] << 21) | ($t['mday'] << 16) | ($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2);
    [$pos, $dir] = [0, ''];
    foreach ($parti as $nome => $p) {
        // versione 2.0, nomi UTF-8, metodo 0 (nessuna compressione)
        $com = pack('vvvVVVVvv', 20, 0x0800, 0, $dos, $p['crc'], $p['n'], $p['n'], strlen($nome), 0);
        $dir .= "PK\x01\x02" . pack('v', 20) . $com . pack('vvvVV', 0, 0, 0, 0, $pos) . $nome;
        fwrite($out, "PK\x03\x04" . $com . $nome);
        if (isset($p['file'])) {
            $h = fopen($p['file'], 'rb');
            $n = stream_copy_to_stream($h, $out, $p['n']);
            fclose($h);
        } else {
            $n = fwrite($out, $p['dati']);
        }
        if ($n !== $p['n']) {
            return false;
        }
        $pos += 30 + strlen($nome) + $p['n'];
    }
    $fine = $dir . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($parti), count($parti), strlen($dir), $pos, 0);
    return fwrite($out, $fine) === strlen($fine);
}
