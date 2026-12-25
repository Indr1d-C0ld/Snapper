<?php
declare(strict_types=1);

/* =========================================================================
 * Valore di prova: marca RFC 3161, verbale PDF, codice di verifica, sigillo
 * tardivo. Solo funzioni: le usano worker-db.php, prova.php e verifica.php.
 *
 * Nella cartella di una prova:
 *   SHA256SUMS            manifesto, scritto alla cattura e mai piu' toccato
 *   SHA256SUMS.ots        marca OpenTimestamps (Bitcoin)
 *   SHA256SUMS.tsr        marca RFC 3161 di un'autorita' di marcatura
 *   SIGILLO.sha256(.ots, .tsr)  impronte prese DOPO, per i file che il manifesto
 *                         non copre: dimostrano solo che esistevano gia' allora
 *   verbale.pdf           riepilogo leggibile, rigenerabile: non e' nel manifesto,
 *                         perche' ne riporta l'impronta
 * =======================================================================*/

/** Autorita' di marcatura, in ordine: ricevono solo un'impronta, mai i dati. */
function pv_tsa_urls(): array
{
    return defined('TSA_URLS') ? (array)constant('TSA_URLS')
        : ['http://timestamp.digicert.com', 'http://timestamp.sectigo.com'];
}

function pv_tsa_cafile(): string
{
    return defined('TSA_CAFILE') ? (string)constant('TSA_CAFILE') : '/etc/ssl/certs/ca-certificates.crt';
}

/** Indirizzo pubblico, per i collegamenti nel verbale ('' se non si ricava). */
function pv_public_url(string $conf = '/etc/apache2/sites-enabled'): string
{
    if (defined('PUBLIC_URL')) {
        return rtrim((string)constant('PUBLIC_URL'), '/');
    }
    foreach (glob("$conf/*.conf") ?: [] as $f) {
        // un sito https si riconosce dalla porta: certbot tiene SSLEngine in un file incluso
        preg_match_all('~<VirtualHost[^>]*:443\s*>(.*?)</VirtualHost>~si', (string)@file_get_contents($f), $v);
        foreach ($v[1] as $t) {
            if (preg_match('/^\s*ServerName\s+([a-z0-9.-]+)/mi', $t, $m)) {
                return 'https://' . $m[1];
            }
        }
    }
    return '';
}

/** Esegue un comando senza shell: [codice, stdout, stderr]. */
function pv_run(array $cmd, ?string $cwd = null, string $in = ''): array
{
    // file temporanei e non pipe: un'uscita lunga non puo' bloccare il processo
    $o = tmpfile();
    $e = tmpfile();
    $i = tmpfile();
    fwrite($i, $in);
    rewind($i);
    $p = proc_open($cmd, [0 => $i, 1 => $o, 2 => $e], $pipes, $cwd);
    $rc = is_resource($p) ? proc_close($p) : 127;
    rewind($o);
    rewind($e);
    return [$rc, (string)stream_get_contents($o), (string)stream_get_contents($e)];
}

function pv_has(string $cmd): bool
{
    return pv_run(['sh', '-c', 'command -v "$1" >/dev/null', 'sh', $cmd])[0] === 0;
}

function pv_row(string $short): ?array
{
    if (!preg_match('/^[A-Za-z0-9]{5,12}$/', $short)) {
        return null;
    }
    $s = db()->prepare('SELECT * FROM snapshots WHERE short=?');
    $s->execute([$short]);
    $r = $s->fetch();
    $s->closeCursor();
    return $r ?: null;
}

/** Aggiorna solo colonne note (i nomi non arrivano mai dall'esterno). */
function pv_set(string $short, array $v): void
{
    $cols = implode(', ', array_map(fn($k) => "$k=?", array_keys($v)));
    db()->prepare("UPDATE snapshots SET $cols WHERE short=?")->execute([...array_values($v), $short]);
}

/** Manifesto -> [percorso => impronta]; le righe con # sono commenti, come per sha256sum. */
function pv_manifest(string $file): array
{
    $out = [];
    foreach (is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [] as $l) {
        if (preg_match('/^(\\\\?)([0-9a-f]{64}) [ *](.+)$/s', $l, $m)) {
            $out[$m[1] !== '' ? strtr($m[3], ['\\n' => "\n", '\\\\' => '\\']) : $m[3]] = $m[2];
        }
    }
    return $out;
}

/* ---- marca RFC 3161 ----------------------------------------------------- */

/** Chiede la marca per $dir/$name e la salva in $name.tsr. Ora UTC, o null. */
function pv_tsr(string $dir, string $name): ?string
{
    if (!pv_has('openssl') || !pv_has('curl')) {
        return null;
    }
    $t = sys_get_temp_dir() . '/snapper-tsa-' . bin2hex(random_bytes(6));
    try {
        foreach (pv_tsa_urls() as $url) {
            // -cert: la risposta porta con se' i certificati, e resta verificabile da sola
            if (pv_run(['openssl', 'ts', '-query', '-data', "$dir/$name", '-sha256', '-cert', '-out', "$t.q"])[0] !== 0) {
                return null;
            }
            [$rc] = pv_run(['curl', '-sS', '--fail', '--max-time', '20', '--max-filesize', '65536', '-H',
                'Content-Type: application/timestamp-query', '--data-binary', "@$t.q", '-o', "$t.r", (string)$url]);
            // si accetta solo una marca che si verifica: nonce, impronta e catena dei certificati
            if ($rc === 0 && pv_run(['openssl', 'ts', '-verify', '-queryfile', "$t.q", '-in', "$t.r", '-CAfile', pv_tsa_cafile()])[0] === 0
                && ($i = pv_tsr_info("$t.r")) !== null) {
                copy("$t.r", "$dir/$name.tsr");
                return $i['at'];
            }
            fwrite(STDERR, "marca RFC 3161 non ottenuta da $url\n");
        }
        return null;
    } finally {
        @unlink("$t.q");
        @unlink("$t.r");
    }
}

/** Ora (UTC) e firmatario di una marca: ['at' => 'Y-m-d H:i:s', 'tsa' => nome]. */
function pv_tsr_info(string $file): ?array
{
    [$rc, $txt] = pv_run(['openssl', 'ts', '-reply', '-in', $file, '-text']);
    if ($rc !== 0 || !preg_match('/^Time stamp:\s*(.+?)(?:\.\d+)?(\s+\d{4}\s+GMT)$/m', $txt, $m)
        || ($at = strtotime($m[1] . $m[2])) === false) {
        return null;
    }
    $who = '';
    [, $tok] = pv_run(['openssl', 'ts', '-reply', '-in', $file, '-token_out', '-out', '/dev/stdout']);
    [, $certs] = pv_run(['openssl', 'pkcs7', '-inform', 'DER', '-print_certs', '-noout'], null, $tok);
    // il certificato di chi firma e' quello che non ne ha emesso nessun altro
    preg_match_all('/^subject=(.*)\s*\Rissuer=(.*)$/m', $certs, $c);
    foreach ($c[1] as $i => $sub) {
        if (!in_array(trim($sub), array_map('trim', $c[2]), true) && preg_match('/CN\s*=\s*(.+)$/', $sub, $n)) {
            $who = trim($n[1]);
        }
    }
    return ['at' => gmdate('Y-m-d H:i:s', $at), 'tsa' => $who];
}

function pv_tsr_ok(string $dir, string $name): bool
{
    return pv_run(['openssl', 'ts', '-verify', '-data', "$dir/$name", '-in', "$dir/$name.tsr", '-CAfile', pv_tsa_cafile()])[0] === 0;
}

function pv_ots(string $dir, string $name): bool
{
    if (!pv_has('ots')) {
        return false;
    }
    @mkdir(DATA_DIR . '/.ots-cache', 0755, true);
    return pv_run(['ots', '--cache', DATA_DIR . '/.ots-cache', 'stamp', $name], $dir)[0] === 0 && is_file("$dir/$name.ots");
}

/* ---- sigillo tardivo ---------------------------------------------------- */

/** File della prova che nessun manifesto copre (percorsi relativi, ordinati). */
function pv_uncovered(string $dir, array $row): array
{
    $known = pv_manifest("$dir/SHA256SUMS") + pv_manifest("$dir/SIGILLO.sha256");
    // scheda, verbale e marche cambiano o nascono dopo per loro natura
    $skip = ['index.html', 'index.css', 'verbale.pdf', 'SHA256SUMS', 'SHA256SUMS.tsr', 'SHA256SUMS.ots',
        'SHA256SUMS.ots.bak', 'bundle.zip', 'SIGILLO.sha256', 'SIGILLO.sha256.ots', 'SIGILLO.sha256.ots.bak', 'SIGILLO.sha256.tsr'];
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen($dir) + 1);
        if ($f->isFile() && !$f->isLink() && !isset($known[$rel]) && !in_array($rel, $skip, true) && !str_starts_with($rel, '.')) {
            $out[] = $rel;
        }
    }
    sort($out, SORT_STRING);
    return $out;
}

/**
 * Sigilla oggi una prova nata senza manifesto, o con un manifesto parziale.
 * Non modifica nessun file della cattura. Ritorna un messaggio.
 */
function pv_sigilla(string $short): string
{
    $row = pv_row($short);
    $dir = DATA_DIR . "/$short";
    if (!$row || $row['status'] !== 'ready' || !is_dir($dir)) {
        return 'saltata: prova inesistente o non conclusa';
    }
    if (is_file("$dir/SIGILLO.sha256")) {
        return 'gia\' sigillata';
    }
    $files = pv_uncovered($dir, $row);
    if (!$files) {
        if (empty($row['verify_code'])) {
            pv_completa($short);            // prova di prima, gia' coperta: le manca solo il verbale
        }
        return 'non serve: il manifesto copre gia\' tutto';
    }
    // si sigilla tutto cio' che e' stabile, manifesto e ZIP originali compresi
    foreach (['SHA256SUMS', 'bundle.zip'] as $x) {
        if (is_file("$dir/$x")) $files[] = $x;
    }
    $files = array_unique(array_merge($files, array_keys(array_filter(pv_manifest("$dir/SHA256SUMS"),
        fn($rel) => is_file("$dir/$rel"), ARRAY_FILTER_USE_KEY))));
    sort($files, SORT_STRING);
    $txt = "# Snapper: sigillo tardivo della prova $short\n"
        . '# Impronte calcolate il ' . gmdate('Y-m-d H:i:s') . " UTC, non al momento della cattura.\n"
        . "# Dimostrano che questi file esistevano, identici, a quella data.\n"
        . "# La data di cattura registrata ({$row['ts']} UTC) e' una dichiarazione di questo archivio.\n";
    foreach ($files as $rel) {
        $esc = strtr($rel, ['\\' => '\\\\', "\n" => '\\n']);
        $txt .= ($esc !== $rel ? '\\' : '') . hash_file('sha256', "$dir/$rel") . "  $esc\n";
    }
    file_put_contents("$dir/SIGILLO.sha256", $txt);
    $ots = pv_ots($dir, 'SIGILLO.sha256');
    $tsr = pv_tsr($dir, 'SIGILLO.sha256');
    if (!$ots && $tsr === null) {
        foreach (['', '.ots', '.tsr'] as $x) @unlink("$dir/SIGILLO.sha256$x");
        return 'FALLITA: nessuna marca temporale ottenuta, riprova piu\' tardi';
    }
    pv_set($short, ['sealed_at' => $tsr ?? gmdate('Y-m-d H:i:s'), 'sealed_ots' => $ots ? 'stamped' : 'none']);
    pv_completa($short);
    return 'sigillata: ' . count($files) . ' file, OpenTimestamps ' . ($ots ? 'si\'' : 'no') . ', RFC 3161 ' . ($tsr ? 'si\'' : 'no');
}

/* ---- completamento di una prova ----------------------------------------- */

/** Dopo il manifesto: marca RFC 3161, codice di verifica, verbale, scheda e ZIP. */
function pv_completa(string $short, bool $nuovoCodice = false): void
{
    $row = pv_row($short);
    $dir = DATA_DIR . "/$short";
    if (!$row || $row['status'] !== 'ready' || !is_dir($dir)) {
        return;
    }
    $set = [];
    $sealed = is_file("$dir/SIGILLO.sha256");
    if (is_file("$dir/SHA256SUMS")) {
        $set['manifest_sha'] = hash_file('sha256', "$dir/SHA256SUMS");
        // niente marca su una cattura da rivedere; ne' oggi su un manifesto vecchio, che
        // il sigillo gia' comprende e daterebbe in modo equivoco
        $good = !in_array($row['quality'] ?? null, ['bloccata', 'errore', 'vuota', 'parziale'], true);
        $fresh = time() - (int)filemtime("$dir/SHA256SUMS") < 86400;
        if ($good && $fresh && !$sealed && !is_file("$dir/SHA256SUMS.tsr") && ($at = pv_tsr($dir, 'SHA256SUMS')) !== null) {
            $set['rfc3161_at'] = $at;
        }
    } elseif (!$sealed) {
        return;                         // nessuna impronta: non c'e' nulla da attestare
    }
    if ($nuovoCodice || empty($row['verify_code'])) {
        $set['verify_code'] = bin2hex(random_bytes(16));
    }
    if ($set) {
        pv_set($short, $set);
        $row = $set + $row;
    }
    pv_scheda($dir, $row);
    pv_verbale($dir, $row);
    if (!$sealed && is_file("$dir/bundle.zip") && pv_has('zip')) {     // uno ZIP sigillato non si tocca
        $add = array_values(array_filter(['index.html', 'verbale.pdf', 'SHA256SUMS.tsr', 'SHA256SUMS.ots'], fn($f) => is_file("$dir/$f")));
        pv_run(['zip', '-q', 'bundle.zip', '--', ...$add], $dir);
    }
    $size = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        $size += $f->isFile() && !str_contains($f->getPathname(), "$dir/.home/") ? $f->getSize() : 0;
    }
    pv_set($short, ['size_bytes' => $size]);
}

function pv_verify_url(array $row): string
{
    return empty($row['verify_code']) ? '' : pv_public_url() . app_url() . '/verifica.php?c=' . $row['verify_code'];
}

/** Aggiunge alla scheda statica i collegamenti ai nuovi file (rilanciabile). */
function pv_scheda(string $dir, array $row): void
{
    $html = (string)@file_get_contents("$dir/index.html");
    if ($html === '') {
        return;
    }
    $html = preg_replace('~<!--prova-->.*?<!--/prova-->~s', '', $html);
    $a = '<a href="verbale.pdf">Verbale PDF</a>';
    foreach (['SHA256SUMS.tsr' => 'Marca RFC 3161', 'SIGILLO.sha256' => 'Sigillo tardivo'] as $f => $l) {
        if (is_file("$dir/$f")) $a .= "<a href=\"$f\">$l</a>";
    }
    $a .= '<a href="' . h(pv_verify_url($row)) . '">Verifica</a>';
    foreach (['<a href="SHA256SUMS">', '<a href="bundle.zip">'] as $anchor) {
        if (($i = strpos($html, $anchor)) !== false) {
            file_put_contents("$dir/index.html", substr($html, 0, $i) . "<!--prova-->$a<!--/prova-->" . substr($html, $i));
            return;
        }
    }
}

/* ---- controllo ---------------------------------------------------------- */

/** Ricalcola tutte le impronte e verifica le marche: elenco dei problemi (vuoto = integra). */
function pv_controlla(string $short): array
{
    $row = pv_row($short);
    $dir = DATA_DIR . "/$short";
    $bad = [];
    $n = 0;
    foreach (['SHA256SUMS', 'SIGILLO.sha256'] as $m) {
        foreach (pv_manifest("$dir/$m") as $rel => $sha) {
            $n++;
            if (!is_file("$dir/$rel")) $bad[] = "$m: manca $rel";
            elseif (hash_file('sha256', "$dir/$rel") !== $sha) $bad[] = "$m: modificato $rel";
        }
        if (is_file("$dir/$m.tsr") && !pv_tsr_ok($dir, $m)) $bad[] = "$m.tsr: marca non valida";
    }
    if (!empty($row['manifest_sha']) && (!is_file("$dir/SHA256SUMS") || hash_file('sha256', "$dir/SHA256SUMS") !== $row['manifest_sha'])) {
        $bad[] = 'SHA256SUMS: diverso da quello registrato alla cattura';
    }
    return $n ? $bad : ['nessun manifesto: prova da sigillare'];
}

/* ---- verbale ------------------------------------------------------------ */

function pv_quando(?string $utc): string
{
    if (!$utc || ($t = strtotime(str_contains($utc, 'T') ? $utc : "$utc UTC")) === false) {
        return 'non registrato';
    }
    $d = (new DateTime("@$t"))->setTimezone(new DateTimeZone('Europe/Rome'));
    return $d->format('d/m/Y H:i:s') . ' (' . $d->format('T') . ') · ' . gmdate('Y-m-d H:i:s', $t) . ' UTC';
}

/** Limite di una pagina inviata dal browser: va detto ovunque si mostri la prova. */
const PV_VISTA = 'Questa pagina non è stata scaricata dal server: l\'ha inviata il browser di chi archivia, com\'era in quel momento sul suo schermo. '
    . 'Impronte e marche dimostrano che non è cambiata dopo l\'arrivo, non che il sito l\'abbia inviata così.';

/** Stato delle marche di un manifesto, in italiano: [etichetta, testo]. */
function pv_marche(string $dir, string $name, string $otsStatus): array
{
    $out = [];
    if (is_file("$dir/$name.tsr") && ($i = pv_tsr_info("$dir/$name.tsr"))) {
        $out[] = ['RFC 3161', pv_quando($i['at']) . ($i['tsa'] !== '' ? " · firmata da {$i['tsa']}" : '')];
    }
    if (is_file("$dir/$name.ots")) {
        $out[] = ['OpenTimestamps', $otsStatus === 'complete' ? 'completata, ancorata alla blockchain di Bitcoin'
            : 'inviata ai calendari pubblici, in attesa di conferma su Bitcoin'];
    }
    return $out ?: [['Marche temporali', 'nessuna']];
}

function pv_verbale(string $dir, array $row): bool
{
    $cap = json_decode((string)@file_get_contents("$dir/capture.json"), true) ?: [];
    $man = pv_manifest("$dir/SHA256SUMS");
    $sig = pv_manifest("$dir/SIGILLO.sha256");
    $tab = function (array $r): string {
        $o = '';
        foreach ($r as [$k, $v]) {
            if ((string)$v !== '') $o .= '<tr><th>' . h($k) . '</th><td>' . h((string)$v) . '</td></tr>';
        }
        return "<table>$o</table>";
    };
    $kind = ['page' => 'pagina web', 'wiki' => 'revisioni di una voce di Wikipedia', 'wikiexport' => 'dossier di una voce di Wikipedia', 'site' => 'sito intero',
        'vista' => 'pagina inviata dal browser di chi archivia'];
    $vista = ($row['kind'] ?? 'page') === 'vista';
    $quality = ['ok' => 'regolare', 'http' => 'pagina di errore del sito, conservata come tale', 'bloccata' => 'DA RIVEDERE: il sito ha bloccato la cattura',
        'errore' => 'DA RIVEDERE: la pagina mostra un errore', 'vuota' => 'DA RIVEDERE: pagina vuota', 'parziale' => 'DA RIVEDERE: cattura parziale'];
    $id = $tab([
        ['Codice', $row['short']], ['Tipo', $kind[$row['kind'] ?? 'page'] ?? $row['kind']], ['Titolo', $row['title'] ?? ''],
        ['Indirizzo richiesto', $row['url']], ['Indirizzo finale', $row['final_url'] ?? ''],
        ['Risposta HTTP', trim(($row['http_status'] ?? '') . ' · ' . ($row['content_type'] ?? ''), ' ·')],
        ['Richiesta', pv_quando($row['ts'] ?? null)],
        ['Cattura', !empty($cap['inizio']) ? 'dal ' . pv_quando($cap['inizio']) . ' al ' . pv_quando($cap['fine'] ?? null) : ''],
        ['Conclusa', pv_quando($row['done_at'] ?? null)],
        ['Esito', $quality[$row['quality'] ?? ''] ?? ''], ['Avvisi', $row['status_msg'] ?? ''],
    ]);
    $tls = (array)($cap['tls'] ?? []);
    $tech = $cap ? '<h2>Come è stata acquisita</h2>' . $tab([
        ['Browser', $cap['browser'] ?? ''], ['Si è presentato come', $cap['user_agent'] ?? ''],
        ['Inviata da', $vista ? 'estensione di Snapper ' . ($cap['estensione'] ?? '') . ', collegamento «' . ($cap['collegamento'] ?? '') . '»' : ''],
        ['Ricevuta', $vista ? pv_quando($cap['ricevuta'] ?? null) : ''],
        ['Risorse incluse', $vista ? (int)($cap['risorse_incluse'] ?? 0) . ', mancanti ' . (int)($cap['risorse_mancanti'] ?? 0) : ''],
        ['Redirect', implode(' → ', array_map(fn($x) => is_array($x) ? implode(' ', array_filter($x, 'is_scalar')) : (string)$x, (array)($cap['redirect'] ?? [])))],
        ['Certificato del sito', $tls ? ($tls['subjectName'] ?? '') . ', emesso da ' . ($tls['issuer'] ?? '') . ', ' . ($tls['protocol'] ?? '') : ''],
        ['Banner dei cookie', $vista ? '' : (trim((!empty($cap['banner']['rifiutato']) ? 'rifiutato con «' . implode('», «', $cap['banner']['rifiutato']) . '»; ' : '')
            . (!empty($cap['banner']['nascosto']) ? 'nascosto nell\'immagine: ' . implode(', ', $cap['banner']['nascosto']) : ''), '; ') ?: 'nessun intervento')],
        ['Risposte nel WARC', (string)($cap['risposte_nel_warc'] ?? '')],
        ['Altezza', ($cap['altezza_catturata'] ?? '?') . ' px su ' . ($cap['altezza_documento'] ?? '?')],
    ]) . ($vista ? '<p class="nota">' . h(PV_VISTA) . '</p>' : '') : '';
    $int = '<h2>Integrità e marche temporali</h2>';
    if ($man) {
        $int .= $tab(array_merge([['Manifesto', 'SHA256SUMS · ' . count($man) . ' file'], ['SHA-256 del manifesto', hash_file('sha256', "$dir/SHA256SUMS")]],
            pv_marche($dir, 'SHA256SUMS', (string)($row['ots_status'] ?? 'none'))));
    }
    if ($sig) {
        $int .= '<h3>Sigillo tardivo</h3>' . $tab(array_merge([['Sigillo', 'SIGILLO.sha256 · ' . count($sig) . ' file'],
            ['SHA-256 del sigillo', hash_file('sha256', "$dir/SIGILLO.sha256")]], pv_marche($dir, 'SIGILLO.sha256', (string)($row['sealed_ots'] ?? 'none'))))
            . '<p class="nota">' . ($man ? 'Il manifesto della cattura non copriva tutti i file.' : 'Questa prova è nata senza manifesto.')
            . ' Le impronte del sigillo sono state calcolate dopo: dimostrano che i file esistevano, identici, alla data del sigillo.'
            . ' La data di cattura indicata sopra resta una dichiarazione di questo archivio.</p>';
    }
    $rows = '';
    $all = $man + $sig;
    ksort($all, SORT_STRING);
    $main = array_filter($all, fn($f) => !str_contains($f, '/') || str_starts_with($f, 'warc/'), ARRAY_FILTER_USE_KEY);
    foreach (array_slice($main, 0, 30, true) as $f => $sha) {
        $rows .= '<tr><td>' . h($f) . '</td><td class="m">' . $sha . '</td></tr>';
    }
    $more = count($all) - min(30, count($main));
    $files = '<h2>File principali</h2><table class="f"><tr><th>File</th><th>SHA-256</th></tr>' . $rows . '</table>'
        . ($more > 0 ? "<p class=\"nota\">Altri $more file sono elencati nel manifesto" . ($sig ? ' o nel sigillo' : '') . '.</p>' : '');
    $url = pv_verify_url($row);
    $qr = '';
    if (str_starts_with($url, 'http') && pv_has('qrencode')) {
        [$rc, $svg] = pv_run(['qrencode', '-t', 'SVG', '-m', '0', '-o', '-', $url]);
        if ($rc === 0 && ($i = strpos($svg, '<svg')) !== false) $qr = '<div class="qr">' . substr($svg, $i) . '</div>';
    }
    $cmd = '';
    foreach (['SHA256SUMS' => $man, 'SIGILLO.sha256' => $sig] as $m => $has) {
        if (!$has) continue;
        $cmd .= "sha256sum -c $m\n";
        if (is_file("$dir/$m.tsr")) $cmd .= "openssl ts -verify -data $m -in $m.tsr \\\n  -CAfile /etc/ssl/certs/ca-certificates.crt\n";
        if (is_file("$dir/$m.ots")) $cmd .= "ots verify $m.ots\n";
    }
    $thumb = is_file("$dir/thumb.webp") && filesize("$dir/thumb.webp") < 2_000_000
        ? '<img src="data:image/webp;base64,' . base64_encode((string)file_get_contents("$dir/thumb.webp")) . '" alt="">' : '';
    $html = '<!doctype html><html lang="it"><head><meta charset="utf-8">'
        . '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src data:; style-src \'unsafe-inline\'">'
        . '<title>Verbale di acquisizione ' . h($row['short']) . '</title><style>' . <<<'CSS'
@page{size:A4;margin:16mm 15mm}*{box-sizing:border-box}
body{margin:0;font:9.5pt/1.45 "Liberation Sans","DejaVu Sans",sans-serif;color:#1c1a15}
header{border-bottom:2pt solid #c8402f;padding-bottom:3mm;margin-bottom:4mm}
.k{font:700 7.5pt/1 "Liberation Mono","DejaVu Sans Mono",monospace;letter-spacing:.18em;text-transform:uppercase;color:#c8402f}
h1{font-size:16pt;line-height:1.2;margin:2mm 0 0}h2{font-size:11pt;margin:5mm 0 1.5mm;break-after:avoid}
h3{font-size:9.5pt;margin:3mm 0 1mm;break-after:avoid}
table{width:100%;border-collapse:collapse}th,td{text-align:left;vertical-align:top;padding:1mm 0;border-bottom:.4pt solid #d9d0b8;overflow-wrap:anywhere}
tr{break-inside:avoid}table:not(.f) th{width:42mm;font-weight:400;color:#6f6857;padding-right:3mm}
.f td:first-child{width:58mm;padding-right:3mm}.m,pre{font:7.6pt/1.5 "Liberation Mono","DejaVu Sans Mono",monospace}
pre{background:#f5f0e2;padding:2.5mm 3mm;margin:0;white-space:pre-wrap}
.nota{color:#6f6857;font-size:8.5pt;margin:1.5mm 0 0}.top{display:flex;gap:6mm}.top>div:first-child{flex:1}
.top img{width:42mm;max-height:70mm;object-fit:cover;object-position:top;border:.4pt solid #c8bd9f}
.ver{display:flex;gap:6mm;break-inside:avoid}.ver>div:first-child{flex:1}.qr svg{width:28mm;height:28mm}
ul{margin:0;padding-left:4.5mm}.lim{break-inside:avoid}
CSS
        . '</style></head><body><header><div class="k">Snapper · verbale di acquisizione</div><h1>' . h($row['title'] ?: host_of($row['url'])) . '</h1></header>'
        . "<div class=\"top\"><div>$id</div>" . ($thumb ? "<div>$thumb</div>" : '') . "</div>$tech$int$files"
        . '<h2>Come verificare</h2><div class="ver"><div><p style="margin-top:0">'
        . 'Con un browser, senza installare nulla e senza inviare i file: ' . (str_starts_with($url, 'http')
            ? '<span class="m">' . h($url) . '</span>'
            : 'nella pagina di verifica di questo archivio, con il codice <span class="m">' . h($row['verify_code'] ?? '') . '</span>') . '</p><p>'
        . 'Oppure da terminale, nella cartella della prova:</p><pre>' . h(trim($cmd)) . "</pre></div>$qr</div>"
        . '<div class="lim"><h2>Che cosa dimostra, e che cosa no</h2><ul>'
        . '<li>Se le impronte coincidono, i file non sono cambiati da quando sono state calcolate.</li>'
        . '<li>Una marca temporale valida dimostra che il manifesto esisteva già a quella data. La data è di chi emette la marca, non di questo archivio.</li>'
        . '<li>Non dimostra che il contenuto della pagina sia vero, né che tutti vedessero la stessa pagina: i siti possono variare per luogo, lingua e momento.</li>'
        . '<li>La marca RFC 3161 usata qui non è una marca temporale qualificata ai sensi del regolamento eIDAS.</li>'
        . '<li>Questo documento è generato in automatico: è un riepilogo tecnico, non un atto pubblico né una perizia.</li></ul></div>'
        . '<p class="nota">Generato il ' . h(pv_quando(gmdate('Y-m-d H:i:s'))) . '. Il verbale non è compreso nel manifesto, di cui riporta l\'impronta.</p></body></html>';

    $t = sys_get_temp_dir() . '/snapper-verbale-' . bin2hex(random_bytes(6));
    mkdir($t, 0700);
    file_put_contents("$t/v.html", $html);
    [$rc, , $err] = pv_run(['timeout', '100', 'python3', __DIR__ . '/capture.py', 'stampa', $t, "$t/v.html",
        '--service', getenv('SNAPPER_BROWSER') ?: '/run/snapper-browser.sock']);
    $ok = $rc === 0 && is_file("$t/page.pdf") && copy("$t/page.pdf", "$dir/verbale.pdf");
    if (!$ok) fwrite(STDERR, "verbale non generato: $err\n");
    array_map('unlink', glob("$t/*") ?: []);
    rmdir($t);
    return $ok;
}
