<?php
declare(strict_types=1);

/* =========================================================================
 * Snapper – libreria: anti-SSRF, throttling login, TOTP, view helpers
 * =======================================================================*/

/* ---- Anti-SSRF ------------------------------------------------------- */

function ip_is_public(string $ip): bool
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return false;
    }
    // Intervalli che il filtro di PHP lascia passare ma che non sono Internet
    // pubblica: rete condivisa degli operatori, multicast, reti di prova, e
    // gli schemi IPv6 che incapsulano un indirizzo IPv4 qualunque (NAT64,
    // 6to4, Teredo), con cui si potrebbe raggiungere anche 127.0.0.1.
    static $deny = [
        '100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24', '198.18.0.0/15', '198.51.100.0/24',
        '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '64:ff9b::/96', '64:ff9b:1::/48', '2002::/16', '2001::/32', '2001:db8::/32', '100::/64', 'ff00::/8',
    ];
    foreach ($deny as $cidr) {
        if (ip_in_cidr($ip, $cidr)) {
            return false;
        }
    }
    return true;
}

function ip_in_cidr(string $ip, string $cidr): bool
{
    [$net, $bits] = explode('/', $cidr);
    $a = @inet_pton($ip);
    $b = @inet_pton($net);
    if ($a === false || $b === false || strlen($a) !== strlen($b)) {
        return false;
    }
    $bits = (int)$bits;
    $bytes = intdiv($bits, 8);
    if (strncmp($a, $b, $bytes) !== 0) {
        return false;
    }
    $rem = $bits % 8;
    if ($rem === 0) {
        return true;
    }
    $mask = (0xFF << (8 - $rem)) & 0xFF;
    return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
}

/**
 * Valida un URL come "pubblicamente raggiungibile e sicuro da archiviare".
 * @return array{0:bool,1:string,2:string}  [ok, motivo, host]
 */
function validate_public_url(string $url): array
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 2000) {
        return [false, 'URL vuoto o troppo lungo', ''];
    }
    $u = parse_url($url);
    if ($u === false || empty($u['scheme']) || empty($u['host'])) {
        return [false, 'URL malformato', ''];
    }
    if (!in_array(strtolower($u['scheme']), ['http', 'https'], true)) {
        return [false, 'Sono ammessi solo http/https', ''];
    }
    if (isset($u['user']) || isset($u['pass'])) {
        return [false, 'Credenziali nell\'URL non ammesse', ''];
    }
    $host = trim($u['host'], '[]');

    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips[] = $host;
    } else {
        if (!preg_match('/^[a-z0-9.-]+$/i', $host) || strlen($host) > 253) {
            return [false, 'Hostname non valido', $host];
        }
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $r) {
            if (!empty($r['ip']))   $ips[] = $r['ip'];
            if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
        }
        foreach (@gethostbynamel($host) ?: [] as $ip) {
            $ips[] = $ip;
        }
    }
    if (!$ips) {
        return [false, 'DNS non risolvibile', $host];
    }
    foreach (array_unique($ips) as $ip) {
        if (!ip_is_public($ip)) {
            return [false, "Risolve a indirizzo non pubblico ($ip)", $host];
        }
    }
    return [true, '', $host];
}

/* ---- Coda di cattura --------------------------------------------- */

/* PATH con cui viene avviato il worker: volutamente ristretto, ma deve
 * includere /usr/local/bin, dove vive il software non pacchettizzato da apt
 * (es. `ots`). Definito qui una volta sola: prima era ripetuto in quattro file
 * e una correzione andava replicata a mano ovunque. */
const WORKER_PATH = '/usr/local/bin:/usr/bin:/bin:/usr/local/sbin:/usr/sbin:/sbin';

/**
 * Avvia il worker per uno snapshot 'pending', se siamo sotto MAX_CONCURRENCY.
 * PRESUPPONE che il chiamante detenga già il lock della coda: non acquisirlo
 * qui è ciò che permette a drain.php di ciclare tenendolo per tutto il giro.
 * @return bool worker effettivamente avviato
 */
function spawn_worker_locked(string $short, string $url): bool
{
    $pdo = db();
    // Due corsie: i siti interi (uno alla volta, possono durare ore) non
    // occupano i posti delle catture di pagina, che restano MAX_CONCURRENCY.
    $k = $pdo->prepare('SELECT kind FROM snapshots WHERE short=?');
    $k->execute([$short]);
    $isSite = ($k->fetch()['kind'] ?? 'page') === 'site';
    $k->closeCursor();
    $running = (int)$pdo->query("SELECT COUNT(*) c FROM snapshots WHERE status='running' AND kind " . ($isSite ? "= 'site'" : "<> 'site'"))->fetch()['c'];
    if ($running >= ($isSite ? 1 : MAX_CONCURRENCY)) {
        return false;
    }
    // La transizione pending->running è anche la guardia contro un doppio avvio
    // dello stesso short: se un altro processo ci ha preceduto, rowCount è 0.
    $upd = $pdo->prepare("UPDATE snapshots SET status='running', started_at=CURRENT_TIMESTAMP WHERE short=? AND status='pending'");
    $upd->execute([$short]);
    if ($upd->rowCount() === 0) {
        return false;
    }
    $cmd = 'PATH=' . WORKER_PATH . ' nohup '
        . escapeshellarg(WORKER) . ' ' . escapeshellarg($short) . ' ' . escapeshellarg($url)
        . ' >> ' . escapeshellarg(DATA_DIR . '/worker.log') . ' 2>&1 &';
    shell_exec($cmd);
    return true;
}

/**
 * Esegue $fn tenendo il lock della coda. Non usarlo se il lock è già detenuto
 * dallo stesso processo: flock su un secondo descrittore si bloccherebbe da sé.
 * Se il lock non è ottenibile in mezzo secondo rinuncia ed esegue $fallback:
 * lasciare lo snapshot in coda è sempre preferibile ad appendere la richiesta
 * web, tanto drain.php lo raccoglie al giro successivo.
 */
function with_queue_lock(callable $fn, callable $fallback)
{
    $fh = @fopen(QUEUE_LOCK, 'c');
    if ($fh === false) {
        return $fallback();
    }
    try {
        for ($i = 0; $i < 10; $i++) {
            if (flock($fh, LOCK_EX | LOCK_NB)) {
                try {
                    return $fn();
                } finally {
                    flock($fh, LOCK_UN);
                }
            }
            usleep(50000);
        }
        return $fallback();
    } finally {
        fclose($fh);
    }
}

/**
 * Inserisce uno snapshot 'pending' e prova ad avviarlo subito, rispettando
 * MAX_CONCURRENCY; altrimenti resta in coda (lo raccoglie drain.php/cron).
 * @return array{0:string,1:bool}  [short, avviato_subito]
 */
function enqueue_capture(string $url, ?string $title, ?string $parentShort = null, string $source = 'web', ?string $tags = null, ?string $vista = null): array
{
    $pdo   = db();
    // $vista: codice di una pagina gia' ricevuta dal browser (ricevi.php)
    $short = $vista ?? safe_short(7);
    $title = ($title !== null && trim($title) !== '') ? trim($title) : null;
    $source = mb_substr($source, 0, 64);

    $pdo->prepare('INSERT INTO snapshots(short, url, title, status, parent_short, source, tags, kind) VALUES(?,?,?,?,?,?,?,?)')
        ->execute([$short, $url, $title, 'pending', $parentShort, $source, $tags ?? chain_tags($parentShort), $vista !== null ? 'vista' : 'page']);

    // Conteggio e avvio devono essere atomici fra i vari punti d'ingresso,
    // altrimenti due richieste simultanee leggono lo stesso conteggio e
    // superano entrambe il limite di worker.
    $started = with_queue_lock(
        fn() => spawn_worker_locked($short, $url),
        fn() => false
    );
    return [$short, $started];
}

/** capostipite della catena di versioni per uno short dato (o lo short stesso) */
function chain_parent(string $short): string
{
    $st = db()->prepare('SELECT COALESCE(parent_short, short) p FROM snapshots WHERE short=?');
    $st->execute([$short]);
    $row = $st->fetch();
    return $row ? (string)$row['p'] : $short;
}

/** etichette dell'ultima versione della catena: una ri-cattura le eredita */
function chain_tags(?string $parent): ?string
{
    if ($parent === null) {
        return null;
    }
    $st = db()->prepare('SELECT tags FROM snapshots WHERE short=? OR parent_short=? ORDER BY ts DESC, id DESC LIMIT 1');
    $st->execute([$parent, $parent]);
    $row = $st->fetch();
    $st->closeCursor();
    return $row ? $row['tags'] : null;
}

/* ---- Throttling login (per IP, su file) ---------------------------- */

function _rl_file(string $ip): string
{
    if (!is_dir(RL_DIR)) { @mkdir(RL_DIR, 0750, true); }
    return RL_DIR . '/' . hash('sha256', $ip) . '.json';
}

/** @return array{0:bool,1:int}  [consentito, secondi_di_attesa] */
function login_gate(string $ip): array
{
    $f = _rl_file($ip);
    if (!is_file($f)) return [true, 0];
    $r = json_decode((string)@file_get_contents($f), true) ?: [];
    $until = (int)($r['until'] ?? 0);
    $wait  = $until - time();
    return $wait > 0 ? [false, $wait] : [true, 0];
}

function login_fail(string $ip): void
{
    $f = _rl_file($ip);
    $r = is_file($f) ? (json_decode((string)@file_get_contents($f), true) ?: []) : [];
    $fails = (int)($r['fails'] ?? 0) + 1;
    // primi 4 tentativi liberi, poi backoff: 15s,30s,60s,... max 15 min
    $lock = $fails <= 4 ? 0 : min(900, 15 * (2 ** ($fails - 5)));
    @file_put_contents($f, json_encode([
        'fails' => $fails,
        'until' => time() + $lock,
        'last'  => time(),
    ]), LOCK_EX);
}

function login_ok(string $ip): void
{
    @unlink(_rl_file($ip));
}

/* ---- TOTP (RFC 6238, SHA1, 6 cifre, step 30s) --------------------- */

function totp_verify(?string $base32Secret, string $code, int $window = 1): bool
{
    $base32Secret = (string)$base32Secret;
    $code = preg_replace('/\D/', '', $code);
    if ($base32Secret === '' || strlen($code) !== 6) return false;

    $key = _base32_decode($base32Secret);
    if ($key === '') return false;

    $t = (int)floor(time() / 30);
    for ($i = -$window; $i <= $window; $i++) {
        $counter = pack('N*', 0) . pack('N*', $t + $i);
        $hash = hash_hmac('sha1', $counter, $key, true);
        $off  = ord($hash[19]) & 0xf;
        $bin  = ((ord($hash[$off]) & 0x7f) << 24)
              | ((ord($hash[$off + 1]) & 0xff) << 16)
              | ((ord($hash[$off + 2]) & 0xff) << 8)
              | (ord($hash[$off + 3]) & 0xff);
        if (str_pad((string)($bin % 1000000), 6, '0', STR_PAD_LEFT) === $code) {
            return true;
        }
    }
    return false;
}

function _base32_decode(string $b32): string
{
    $map = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[^A-Z2-7]/', '', $b32));
    $bits = '';
    foreach (str_split($b32) as $c) {
        $bits .= str_pad(decbin(strpos($map, $c)), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) $out .= chr(bindec($byte));
    }
    return $out;
}

/* ---- Token (API ed estensione) ---------------------------------------- */

function bearer_token(): ?string
{
    if (!empty($_SERVER['HTTP_X_SNAPPER_TOKEN'])) {
        $t = trim((string)$_SERVER['HTTP_X_SNAPPER_TOKEN']);
        return preg_match('/^[A-Za-z0-9_]{20,200}$/', $t) ? $t : null;
    }
    // Sotto mod_php l'header Authorization non arriva sempre in $_SERVER:
    // getallheaders() è la fonte affidabile, le altre due coprono FPM/CGI.
    $cands = [
        (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''),
        (string)($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''),
    ];
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp((string)$k, 'Authorization') === 0) {
                $cands[] = (string)$v;
            }
        }
    }
    foreach ($cands as $c) {
        if (preg_match('/^\s*Bearer\s+([A-Za-z0-9_]{20,200})\s*$/', $c, $m)) {
            return $m[1];
        }
    }
    return null;
}

/* ---- Prove inviate dal browser ("viste") ------------------------------- */

/**
 * Radice degli indirizzi dei file di una prova. Le pagine pubbliche stanno in
 * /archives/; una pagina inviata dal browser di chi archivia puo' contenere dati
 * personali (e' cio' che vede dopo l'accesso a un sito) e si apre solo da Snapper.
 */
function prova_base(array $r): string
{
    return (($r['kind'] ?? 'page') === 'vista' ? app_url() . '/vista.php/' : arch_url() . '/') . rawurlencode((string)$r['short']);
}

/* ---- Indirizzi --------------------------------------------------------- */

/** percorso dell'applicazione e degli archivi sul sito, senza barra finale */
function app_url(): string
{
    return defined('APP_URL') ? rtrim((string)constant('APP_URL'), '/') : '/snapper';
}

function arch_url(): string
{
    return defined('ARCH_URL') ? rtrim((string)constant('ARCH_URL'), '/') : '/archives';
}

/** file di assets/, con la data nell'indirizzo: dopo un aggiornamento il browser non usa quello vecchio */
function asset_url(string $f): string
{
    return h(app_url() . "/assets/$f?v=" . (int)@filemtime(__DIR__ . "/assets/$f"));
}

function asset_js(string $f): string
{
    return '<script src="' . asset_url($f) . '"></script>';
}

/* ---- Intestazioni di sicurezza ------------------------------------------ */

/**
 * Le pagine di Snapper caricano solo file propri: niente script o stili in linea,
 * quindi un testo ostile sfuggito a h() non diventa codice. I riquadri servono al
 * visore WARC, che ha una politica sua per il contenuto archiviato.
 */
function intestazioni_sicure(): void
{
    if (headers_sent()) {
        return;
    }
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; connect-src 'self'; "
        . "frame-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=(), payment=(), usb=()');
    // solo se config.php lo chiede: vale per l'intero nome host e non si annulla a distanza
    $hsts = defined('HSTS_MAX_AGE') ? (int)constant('HSTS_MAX_AGE') : 0;
    if ($hsts > 0 && in_array(strtolower((string)($_SERVER['HTTPS'] ?? '')), ['on', '1'], true)) {
        header("Strict-Transport-Security: max-age=$hsts");
    }
}

/* ---- Presentazione ------------------------------------------------- */

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function host_of(?string $url): string
{
    $host = parse_url((string)$url, PHP_URL_HOST) ?: (string)$url;
    return preg_replace('/^www\./', '', strtolower($host));
}

function human_size(int $b): string
{
    if ($b <= 0) return '—';
    $u = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = (int)floor(log($b, 1024));
    $i = max(0, min($i, count($u) - 1));
    return round($b / (1024 ** $i), $i ? 1 : 0) . ' ' . $u[$i];
}

/** ts SQLite (UTC) -> "10 set 2026, 14:32" in ora locale italiana */
function ts_local(?string $ts): string
{
    if (!$ts) return '';
    static $m = [1 => 'gen', 'feb', 'mar', 'apr', 'mag', 'giu',
                 'lug', 'ago', 'set', 'ott', 'nov', 'dic'];
    try {
        $tz = date_default_timezone_get();
        $d = new DateTime($ts . ' UTC');
        $d->setTimezone(new DateTimeZone($tz && $tz !== 'UTC' ? $tz : 'Europe/Rome'));
        return $d->format('d') . ' ' . $m[(int)$d->format('n')] . ' ' . $d->format('Y, H:i');
    } catch (Throwable) {
        return $ts;
    }
}

function status_stamp(string $status, ?string $quality = null): string
{
    if ($status === 'ready' && in_array($quality, ['bloccata', 'errore', 'vuota', 'parziale'], true)) {
        return '<span class="stamp err">Da rivedere</span>';
    }
    return match ($status) {
        'ready'   => '<span class="stamp dev">Sviluppato</span>',
        'running' => '<span class="stamp run">In sviluppo</span>',
        'pending' => '<span class="stamp wait">In coda</span>',
        'error'   => '<span class="stamp err">Velato</span>',
        default   => '<span class="stamp">' . h($status) . '</span>',
    };
}

/** avanzamento di una cattura in corso; lo tiene aggiornato assets/dalvivo.js */
function vivo_html(array $r): string
{
    $t = preg_replace('~^\d/\d ~', '', (string)($r['tappa'] ?? ''));
    return '<span class="vivo" data-vivo="' . h($r['short']) . '" data-stato="' . h($r['status']) . '"><progress class="vivo-b" max="100"></progress>'
        . '<span class="vivo-t">' . h($r['status'] === 'pending' ? 'In coda' : ($t ?: 'In corso')) . '</span></span>';
}

/* ---- Layout condiviso (tema "Camera Oscura / Provino") ----------- */

function layout_head(string $title): void
{
    intestazioni_sicure();
    $t = h($title);
    $css = asset_url('snapper.css');
    $js = asset_js('comune.js');
    echo <<<HTML
<!doctype html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>$t</title>
<link rel="stylesheet" href="$css">
$js
</head>
<body>
HTML;
}

function layout_masthead(string $active = ''): void
{
    $tab = fn(string $key, string $href, string $label) =>
        '<a class="tab' . ($active === $key ? ' tab-on' : '') . '" href="' . $href . '">' . $label . '</a>';
    $u = h(app_url());
    $nav = $tab('sheet', "$u/index.php", 'Provino')
         . $tab('watch', "$u/watches.php", 'Watch')
         . $tab('sites', "$u/sites.php", 'Siti')
         . $tab('wiki', "$u/wiki.php", 'Wikipedia')
         . $tab('browser', "$u/browser.php", 'Estensione')
         . '<a class="tab" href="' . $u . '/logout.php">Esci</a>';
    echo <<<HTML
<header class="masthead">
  <div class="brand">
    <h1>Snapper</h1>
    <span class="tag">Archivio di prove &middot; contact sheet</span>
  </div>
  <div class="mast-nav">$nav</div>
</header>
HTML;
}

function layout_foot(): void
{
    echo "\n</body>\n</html>\n";
}
