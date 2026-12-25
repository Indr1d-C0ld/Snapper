<?php
declare(strict_types=1);

/* =========================================================================
 * Punto di arrivo dell'estensione per il browser. A differenza di api.php e'
 * raggiungibile dall'esterno, quindi puo' fare molto meno:
 *   - serve un token con il solo ambito 'browser', creato da browser.php; quelli
 *     dell'API qui non valgono, e questi non valgono per l'API;
 *   - si puo' solo aggiungere: niente ricerca, lettura dei contenuti o cancellazione,
 *     e lo stato si legge solo per le prove inviate con lo stesso token;
 *   - solo HTTPS (o dalla macchina stessa), mai cookie, mai CORS: le pagine web non
 *     possono leggerne le risposte.
 *
 *   POST ?a=ciao      {url?}                     collegamento attivo; prove di quell'indirizzo
 *   POST ?a=cattura   {url, title?, tags?}       cattura fatta dal server
 *   POST ?a=stato     {short}                    a che punto e'
 *
 *   La pagina com'e' nel browser, a pezzi (cosi' non dipende dai limiti di PHP):
 *   POST ?a=inizia    {url, title?, tags?, dati}  -> {id}
 *   POST ?a=pezzo&id=…&f=pagina|testo|immagine&da=N   byte dal punto N
 *   POST ?a=concludi  {id, impronte: {pagina, testo, immagine}}
 * =======================================================================*/

require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/cercalib.php';

const RX_PER_ORA = 60;
const RX_PEZZO   = 2 * 1024 * 1024;
const RX_FILE    = ['pagina' => ['page.singlefile.html', 40 << 20], 'testo' => ['text.txt', 5 << 20], 'immagine' => ['shot.png', 60 << 20]];
const RX_ATTESA  = 3600;                // un invio lasciato a meta' scade

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function rx(array $d, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function rx_no(string $msg, int $code): never
{
    rx(['ok' => false, 'error' => $msg], $code);
}

function rx_togli(string $dir): void
{
    foreach (glob("$dir/*") ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($dir);
}

/** testo breve scelto dal browser: una riga, senza caratteri di controllo */
function rx_testo($v, int $max): string
{
    return is_scalar($v) ? mb_substr(trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', (string)$v)), 0, $max) : '';
}

$ip = client_ip();
$https = ($_SERVER['HTTPS'] ?? '') === 'on' || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
if (!$https && !in_array($ip, ['127.0.0.1', '::1'], true)) {
    rx_no('serve HTTPS: il token non deve viaggiare in chiaro', 403);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    rx_no('serve POST', 405);
}
$tok = bearer_token();
$T = false;
$pdo = db();
if ($tok !== null) {
    $s = $pdo->prepare("SELECT id, name FROM api_tokens WHERE token_hash=? AND revoked IS NULL AND scopes='browser'");
    $s->execute([hash('sha256', $tok)]);
    $T = $s->fetch();
    $s->closeCursor();
}
if (!$T) {
    audit("ESTENSIONE rifiutata ip=$ip");
    usleep(500000);
    rx_no('collegamento non valido o revocato: ricollega l\'estensione da Snapper', 401);
}
$source = 'browser:' . $T['name'];
$arrivi = DATA_DIR . '/.arrivi';
$a = (string)($_GET['a'] ?? '');

$in = [];
if ($a !== 'pezzo') {
    $in = json_decode((string)file_get_contents('php://input', false, null, 0, 65536), true);
    if (!is_array($in)) {
        rx_no('richiesta non valida', 400);
    }
    $pdo->prepare('UPDATE api_tokens SET last_used=CURRENT_TIMESTAMP, uses=uses+1 WHERE id=?')->execute([$T['id']]);
}
$url   = is_string($in['url'] ?? null) ? trim($in['url']) : '';
$title = rx_testo($in['title'] ?? '', 300);
$tags  = implode(',', etichette_leggi(rx_testo($in['tags'] ?? '', 900))) ?: null;

/** la forma dell'indirizzo; per una pagina inviata dal browser non deve essere pubblico */
$formaUrl = function (string $u): void {
    $p = parse_url($u);
    if (strlen($u) > 2000 || !$p || empty($p['host']) || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true)
        || isset($p['user']) || preg_match('/[\x00-\x20\x7f"<>]/', $u)) {
        rx_no('si archiviano solo pagine http e https', 422);
    }
};
$limite = function () use ($pdo, $source): void {
    $c = $pdo->prepare("SELECT count(*) n FROM snapshots WHERE source=? AND ts > datetime('now','-1 hour')");
    $c->execute([$source]);
    if ((int)$c->fetch()['n'] >= RX_PER_ORA) {
        rx_no('troppe catture nell\'ultima ora da questo browser', 429);
    }
};
$invio = function (string $id) use ($arrivi, $T): array {
    $d = "$arrivi/$id";
    $q = preg_match('/^[A-Za-z0-9]{7}$/', $id) ? json_decode((string)@file_get_contents("$d/richiesta.json"), true) : null;
    if (!is_array($q) || (int)$q['token'] !== (int)$T['id']) {
        rx_no('invio sconosciuto o scaduto: riprova dall\'inizio', 404);
    }
    return [$d, $q];
};

switch ($a) {

case 'ciao': {
    $out = ['ok' => true, 'nome' => $T['name'], 'prove' => 0, 'ultima' => null];
    if ($url !== '') {
        $s = $pdo->prepare("SELECT count(*) n, max(ts) t FROM snapshots WHERE status='ready' AND (url=? OR final_url=?)");
        $s->execute([$url, $url]);
        $r = $s->fetch();
        $out = ['prove' => (int)$r['n'], 'ultima' => $r['t'] ? ts_local($r['t']) : null] + $out;
    }
    rx($out);
}

case 'cattura': {
    [$ok, $why, $host] = validate_public_url($url);
    if (!$ok) {
        rx_no("Il server non può aprire questo indirizzo: $why", 422);
    }
    $limite();
    [$short, $started] = enqueue_capture($url, $title, null, $source, $tags);
    audit("ESTENSIONE cattura token={$T['name']} short=$short host=$host");
    rx(['ok' => true, 'short' => $short, 'avviata' => $started], 201);
}

case 'stato': {
    $s = $pdo->prepare('SELECT short, title, status, status_msg, tappa, quality FROM snapshots WHERE short=? AND source=?');
    $s->execute([rx_testo($in['short'] ?? '', 12), $source]);
    $r = $s->fetch() ?: rx_no('prova non trovata', 404);
    rx(['ok' => true, 'short' => $r['short'], 'title' => $r['title'], 'stato' => $r['status'], 'qualita' => $r['quality'],
        'tappa' => $r['status'] === 'running' ? preg_replace('~^\d/\d ~', '', (string)$r['tappa']) : null, 'avviso' => $r['status_msg']]);
}

case 'inizia': {
    $formaUrl($url);
    $limite();
    @mkdir($arrivi, 0700, true);
    $aperti = 0;
    foreach (glob("$arrivi/*", GLOB_ONLYDIR) ?: [] as $d) {
        if (time() - (int)filemtime($d) > RX_ATTESA) {
            rx_togli($d);
        } else {
            $aperti++;
        }
    }
    if ($aperti >= 5) {
        rx_no('troppi invii in corso: riprova fra qualche minuto', 429);
    }
    $id = safe_short(7);
    if (!mkdir("$arrivi/$id", 0700)) {
        rx_no('il server non riesce a scrivere', 500);
    }
    $d = is_array($in['dati'] ?? null) ? $in['dati'] : [];
    $n = fn(string $k) => max(0, min(10_000_000, (int)(is_scalar($d[$k] ?? null) ? $d[$k] : 0)));
    $t = fn(string $k) => preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?Z$/', rx_testo($d[$k] ?? '', 30)) ? $d[$k] : null;
    file_put_contents("$arrivi/$id/richiesta.json", json_encode(['token' => (int)$T['id'], 'url' => $url, 'title' => $title, 'tags' => $tags,
        'cattura' => ['acquisizione' => 'pagina inviata dal browser di chi archivia', 'url' => $url, 'title' => $title,
            'http_status' => ($n('http_status') >= 100 && $n('http_status') < 600) ? $n('http_status') : null,
            'inizio' => $t('inizio'), 'fine' => $t('fine'), 'caricata' => $t('caricata'),
            'browser' => rx_testo($d['browser'] ?? '', 100), 'user_agent' => rx_testo($d['user_agent'] ?? '', 400),
            'lingua' => rx_testo($d['lingua'] ?? '', 40), 'finestra' => rx_testo($d['finestra'] ?? '', 40),
            'altezza_documento' => $n('altezza_documento'), 'altezza_catturata' => $n('altezza_catturata'),
            'risorse_incluse' => $n('risorse_incluse'), 'risorse_mancanti' => $n('risorse_mancanti'),
            'estensione' => rx_testo($d['estensione'] ?? '', 20), 'collegamento' => $T['name']]],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
    rx(['ok' => true, 'id' => $id], 201);
}

case 'pezzo': {
    [$d] = $invio((string)($_GET['id'] ?? ''));
    [$nome, $max] = RX_FILE[(string)($_GET['f'] ?? '')] ?? rx_no('file non previsto', 400);
    $b = (string)file_get_contents('php://input', false, null, 0, RX_PEZZO + 1);
    $ora = is_file("$d/$nome") ? (int)filesize("$d/$nome") : 0;
    if ($b === '' || strlen($b) > RX_PEZZO) {
        rx_no('pezzo vuoto o troppo grande', 413);
    }
    if ((string)$ora !== (string)($_GET['da'] ?? '')) {
        rx_no("pezzo fuori posto: il server è a $ora", 409);
    }
    if ($ora + strlen($b) > $max) {
        rx_no('la pagina è troppo pesante', 413);
    }
    if (file_put_contents("$d/$nome", $b, FILE_APPEND | LOCK_EX) !== strlen($b)) {
        rx_no('il server non riesce a scrivere', 500);
    }
    rx(['ok' => true, 'a' => $ora + strlen($b)]);
}

case 'concludi': {
    $id = rx_testo($in['id'] ?? '', 12);
    [$d, $q] = $invio($id);
    $imp = [];
    foreach (RX_FILE as $k => [$nome]) {
        $h = is_file("$d/$nome") ? hash_file('sha256', "$d/$nome") : null;
        $detta = is_string($in['impronte'][$k] ?? null) ? strtolower($in['impronte'][$k]) : null;
        if ($h !== $detta) {
            rx_togli($d);
            rx_no("l'invio è arrivato incompleto ($k): riprova", 422);
        }
        if ($h !== null) $imp[$nome] = $h;
    }
    $img = is_file("$d/shot.png") ? @getimagesize("$d/shot.png") : null;
    if (!isset($imp['page.singlefile.html']) || $img === false || ($img && ($img[2] !== IMAGETYPE_PNG || $img[0] > 8000 || $img[1] > 40000))) {
        rx_togli($d);
        rx_no('l\'invio non contiene una pagina valida', 422);
    }
    $limite();
    $cap = $q['cattura'] + ['ricevuta' => gmdate('Y-m-d\TH:i:s\Z'), 'impronte_dichiarate_dal_browser' => $imp];
    file_put_contents("$d/capture.json", json_encode($cap, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    @unlink("$d/richiesta.json");
    chmod($d, 0755);
    if (file_exists(DATA_DIR . "/$id") || !rename($d, DATA_DIR . "/$id")) {
        rx_no('il server non riesce a scrivere', 500);
    }
    // stesso indirizzo gia' inviato: e' una nuova versione, e si confronta con quella
    $p = $pdo->prepare("SELECT COALESCE(parent_short, short) p FROM snapshots WHERE kind='vista' AND status='ready' AND url=? ORDER BY ts DESC LIMIT 1");
    $p->execute([$q['url']]);
    $parent = $p->fetch()['p'] ?? null;
    $p->closeCursor();
    [, $started] = enqueue_capture($q['url'], $q['title'], $parent, $source, $q['tags'], $id);
    audit("ESTENSIONE pagina token={$T['name']} short=$id host=" . host_of($q['url']));
    rx(['ok' => true, 'short' => $id, 'avviata' => $started], 201);
}

default:
    rx_no('azione sconosciuta', 400);
}
