<?php
declare(strict_types=1);

/* =========================================================================
 * Confronto con la Wayback Machine di Internet Archive: un testimone che non
 * dipende da questo server. Si cercano le copie piu' vicine alla data della prova
 * e si confronta l'HTML inviato dal sito, com'e' nel nostro WARC, con quello che
 * ha ricevuto Internet Archive: fra due HTML originali il confronto e' alla pari.
 *
 * Parte solo su richiesta: Internet Archive riceve l'indirizzo della pagina e
 * l'IP di questo server. L'esito sta nel database, la prova non cambia.
 * Solo funzioni: le usano wayback.php, scheda.php e migrate.php.
 * =======================================================================*/

const WB_TESTO_MAX = 400_000;

function wb_schema(object $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS wayback (
      short  TEXT PRIMARY KEY,
      at     DATETIME DEFAULT CURRENT_TIMESTAMP,
      data   TEXT NOT NULL,                     -- JSON: copie trovate ed esito del confronto
      testo  TEXT                               -- testo della copia confrontata
    )');
}

/** la richiesta ha senso: pagine e siti pubblici, non cio' che arriva dal browser di chi archivia */
function wb_possibile(array $row): bool
{
    return $row['status'] === 'ready' && in_array($row['kind'] ?? 'page', ['page', 'site'], true);
}

function wb_base(): string
{
    return defined('WAYBACK_URL') ? rtrim((string)constant('WAYBACK_URL'), '/') : 'https://web.archive.org';
}

/** indirizzo di una copia: con id_ e' l'originale, senza le aggiunte della Wayback */
function wb_url(string $ts, string $url, bool $originale = false): string
{
    return wb_base() . "/web/$ts" . ($originale ? 'id_' : '') . '/' . strtr($url, [' ' => '%20', '#' => '%23']);
}

/** una richiesta alla Wayback: [risposta, errore per l'utente] */
function wb_get(string $url, int $max): array
{
    if (!function_exists('curl_init')) {
        return [null, 'Al server manca l\'estensione PHP curl.'];
    }
    $r = crawl_fetch($url, [], ['rate' => 0, 'drop' => [], 'timeout' => 45], $max);
    if ($r['blocked'] || $r['error']) {
        return [null, 'La Wayback Machine non risponde. Riprova fra qualche minuto.'];
    }
    if (crawl_host($r['final']) !== crawl_host(wb_base())) {
        return [null, 'La Wayback Machine ha rimandato a un altro sito.'];
    }
    return match (true) {
        $r['status'] === 200 => [$r, null],
        $r['status'] === 429 => [null, 'Troppe richieste alla Wayback Machine: riprova fra qualche minuto.'],
        $r['status'] === 403 => [null, 'Internet Archive non mostra le copie di questo sito.'],
        $r['status'] === 404 => [null, 'La Wayback Machine non ha questa copia.'],
        default              => [null, "La Wayback Machine ha risposto con un errore (HTTP {$r['status']}). Riprova più tardi."],
    };
}

/**
 * Copie piu' vicine a una data (YmdHis, UTC), le cinque prima e le cinque dopo.
 * @return array{0:list<array>,1:?string}  [[ts, url, mime, digest], ...], errore
 */
function wb_copie(string $url, string $quando): array
{
    $copie = [];
    foreach ([['to' => $quando, 'limit' => -5], ['from' => $quando, 'limit' => 5]] as $q) {
        [$r, $err] = wb_get(wb_base() . '/cdx/search/cdx?' . http_build_query(['url' => explode('#', $url, 2)[0], 'output' => 'json',
            'fl' => 'timestamp,original,mimetype,statuscode,digest', 'filter' => 'statuscode:200'] + $q), 1 << 20);
        if ($err !== null) {
            return [[], $err];
        }
        $j = json_decode(trim($r['body']) ?: '[]', true);
        if (!is_array($j)) {
            return [[], 'La Wayback Machine ha dato una risposta che non capisco.'];
        }
        foreach (array_slice($j, 1) as $x) {
            if (is_array($x) && count($x) === 5 && preg_match('/^\d{14}$/', (string)$x[0]) && preg_match('~^https?://~i', (string)$x[1])) {
                $copie[$x[0] . ' ' . $x[1]] = ['ts' => (string)$x[0], 'url' => (string)$x[1], 'mime' => (string)$x[2], 'digest' => (string)$x[4]];
            }
        }
    }
    ksort($copie, SORT_STRING);
    return [array_values($copie), null];
}

function wb_secondi(string $ts): int
{
    return (int)DateTime::createFromFormat('YmdHis', $ts, new DateTimeZone('UTC'))->format('U');
}

/** la copia piu' vicina alla data indicata */
function wb_vicina(array $copie, string $quando): ?array
{
    usort($copie, fn($a, $b) => abs(wb_secondi($a['ts']) - wb_secondi($quando)) <=> abs(wb_secondi($b['ts']) - wb_secondi($quando)));
    return $copie[0] ?? null;
}

/** "3 ore prima", "12 giorni dopo" */
function wb_distanza(string $ts, string $quando): string
{
    $s = wb_secondi($ts) - wb_secondi($quando);
    $a = abs($s);
    foreach ([[31557600, 'anno', 'anni'], [2629800, 'mese', 'mesi'], [86400, 'giorno', 'giorni'], [3600, 'ora', 'ore'], [60, 'minuto', 'minuti']] as [$u, $uno, $piu]) {
        if ($a >= $u) {
            $n = (int)round($a / $u);
            return "$n " . ($n === 1 ? $uno : $piu) . ($s < 0 ? ' prima' : ' dopo');
        }
    }
    return 'nello stesso minuto';
}

/** ora della prova nel formato della Wayback (inizio della cattura, se registrato) */
function wb_quando(array $row): string
{
    return gmdate('YmdHis', strtotime(($row['started_at'] ?: $row['ts']) . ' UTC') ?: time());
}

/** testo di una pagina HTML, una riga per blocco; null se non e' HTML */
function wb_testo(string $corpo, string $ctype): ?string
{
    if (!class_exists('Dom\HTMLDocument') || crawl_type_ctype($ctype) !== 'html' || strlen($corpo) > 6 << 20) {      // oltre, l'analisi costerebbe troppa memoria
        return null;
    }
    $b = crawl_doc($corpo, crawl_charset($ctype))->querySelector('body');
    $t = $b ? crawl_text($b) : '';
    // il taglio non deve spezzare un carattere UTF-8
    return strlen($t) > WB_TESTO_MAX ? preg_replace('/[\xC0-\xFF][\x80-\xBF]*$/', '', substr($t, 0, WB_TESTO_MAX)) : $t;
}

/**
 * Il documento principale della prova, come il sito lo ha inviato.
 * @return ?array{corpo:string,ctype:string}
 */
function wb_nostro(array $row): ?array
{
    $dir = DATA_DIR . "/{$row['short']}";
    if (str_starts_with((string)($row['content_type'] ?? ''), 'application/pdf') && is_file("$dir/page.pdf")) {
        return ['corpo' => (string)file_get_contents("$dir/page.pdf"), 'ctype' => 'application/pdf'];
    }
    $idx = crawl_warc_index($dir, (string)$row['short']);
    foreach ([$row['final_url'] ?? '', $row['url']] as $u) {
        $u = explode('#', (string)$u, 2)[0];
        foreach ([$u, "$u/"] as $x) {
            if (isset($idx[$x]) && (int)$idx[$x]['status'] === 200 && ($r = crawl_warc_record($dir, (string)$row['short'], $idx[$x]))) {
                $ct = preg_match('/^content-type:\s*([^\r\n]+)/mi', $r[1], $m) ? trim($m[1]) : '';
                return ['corpo' => crawl_decode_body($r[2], $r[1]), 'ctype' => $ct];
            }
        }
    }
    return null;
}

/** quota di parole in comune fra due testi, da 0 a 1 (le ripetizioni contano) */
function wb_affinita(string $a, string $b): float
{
    $w = function (string $s): array {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($s), $m);
        return array_count_values($m[0]);
    };
    [$x, $y] = [$w($a), $w($b)];
    $n = array_sum($x) + array_sum($y);
    $c = 0;
    foreach ($x as $k => $v) {
        $c += min($v, $y[$k] ?? 0);
    }
    return $n ? 2 * $c / $n : 1.0;
}

/** scarica una copia e la confronta con la prova: [esito, testo della copia, errore] */
function wb_confronta(array $row, array $copia): array
{
    $noi = wb_nostro($row);
    if ($noi === null) {
        return [null, null, 'Questa prova non conserva l\'HTML originale del sito: il confronto non è possibile, ma le copie sono qui sotto.'];
    }
    [$r, $err] = wb_get(wb_url($copia['ts'], $copia['url'], true), 25 << 20);
    if ($err !== null) {
        return [null, null, $err];
    }
    $loro = crawl_decode_body($r['body'], $r['raw_headers']);
    $e = ['ts' => $copia['ts'], 'url' => $copia['url'], 'sha256' => hash('sha256', $loro), 'nostro' => hash('sha256', $noi['corpo']),
        'identica' => hash_equals(hash('sha256', $noi['corpo']), hash('sha256', $loro)), 'troncata' => $r['truncated'], 'affinita' => null];
    $a = wb_testo($noi['corpo'], $noi['ctype']);
    $b = wb_testo($loro, $r['ctype']);
    if ($a !== null && $b !== null) {
        $e['affinita'] = round(wb_affinita($a, $b), 4);
        $e['parole'] = [preg_match_all('/[\p{L}\p{N}]+/u', $a), preg_match_all('/[\p{L}\p{N}]+/u', $b)];
    }
    return [$e, $b, null];
}

/** esito registrato per una prova, o null */
function wb_leggi(object $pdo, string $short): ?array
{
    $s = $pdo->prepare('SELECT at, data, testo FROM wayback WHERE short=?');
    $s->execute([$short]);
    $r = $s->fetch();
    $s->closeCursor();
    return $r ? ['at' => $r['at'], 'testo' => $r['testo']] + (json_decode((string)$r['data'], true) ?: []) : null;
}

function wb_salva(object $pdo, string $short, array $data, ?string $testo): void
{
    $pdo->prepare('INSERT OR REPLACE INTO wayback(short, at, data, testo) VALUES(?, CURRENT_TIMESTAMP, ?, ?)')
        ->execute([$short, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            $testo === null ? null : (function_exists('mb_scrub') ? mb_scrub($testo, 'UTF-8') : $testo)]);
}

/** testo in righe, per wd_blocks() */
function wb_righe(?string $t): array
{
    return array_map(fn($l) => ['t' => $l, 'kind' => 'line', 'sec' => ''],
        array_values(array_filter(array_map('trim', explode("\n", (string)$t)), fn($l) => $l !== '')));
}
