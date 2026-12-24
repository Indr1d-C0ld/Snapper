<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/crawllib.php';

/* =========================================================================
 * Snapper – visore WARC: le risposte così come il server le ha inviate.
 *
 *   replay.php?short=X                    elenco dei record (con filtro)
 *   replay.php?short=X&u=URL              un record: intestazioni, impronte
 *                                         verificate, contenuto in un riquadro
 *   replay.php?short=X&u=URL&raw=1&k=…    il contenuto, per il riquadro
 *   replay.php?short=X&u=URL&dl=1         il record HTTP grezzo da scaricare
 *
 * Il contenuto archiviato è HTML di terzi: non deve mai girare con i
 * privilegi dell'app. Il riquadro ha la stessa sandbox degli archivi (niente
 * script, origine anonima, niente cookie). Da un'origine anonima il browser
 * non invia il cookie di sessione, quindi le risorse del riquadro sono
 * autorizzate da un'impronta firmata con scadenza (k), legata a prova e URL.
 * =======================================================================*/

const REPLAY_TTL = 6 * 3600;

function rp_key(): string
{
    $f = DATA_DIR . '/.replay-key';
    if (!is_file($f)) {
        @file_put_contents($f, bin2hex(random_bytes(32)), LOCK_EX);
        @chmod($f, 0600);
    }
    return (string)@file_get_contents($f);
}

function rp_sign(string $short, string $url, int $exp): string
{
    return $exp . '.' . substr(hash_hmac('sha256', "$short|$url|$exp", rp_key()), 0, 32);
}

function rp_check(string $short, string $url, string $k): bool
{
    if (!preg_match('/^(\d{10})\.([0-9a-f]{32})$/', $k, $m) || (int)$m[1] < time()) {
        return false;
    }
    return hash_equals(substr(hash_hmac('sha256', "$short|$url|{$m[1]}", rp_key()), 0, 32), $m[2]);
}

function rp_raw_url(string $short, string $url): string
{
    $exp = (int)(ceil((time() + REPLAY_TTL) / 600) * 600);     // stessa firma per 10 minuti: meno URL diversi
    return 'replay.php?' . http_build_query(['short' => $short, 'u' => $url, 'raw' => 1, 'k' => rp_sign($short, $url, $exp)]);
}

/** indice CDXJ della prova: url => [offset, length, mime, status] */
function rp_index(string $root, string $short): array
{
    $out = [];
    foreach (@file("$root/warc/$short.cdxj", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $j = json_decode((string)(explode(' ', $line, 3)[2] ?? ''), true);
        if (is_array($j) && isset($j['url'])) {
            $out[(string)$j['url']] = $j;          // l'ultimo scambio per URL
        }
    }
    return $out;
}

/** legge un record dal WARC: [intestazioni WARC, intestazioni HTTP grezze, corpo, blocco] */
function rp_record(string $root, string $short, array $e): ?array
{
    $fh = @fopen("$root/warc/$short.warc.gz", 'rb');
    if (!$fh) return null;
    fseek($fh, (int)$e['offset']);
    $gz = (string)fread($fh, (int)$e['length']);
    fclose($fh);
    $rec = @zlib_decode($gz);
    if ($rec === false) return null;
    [$wh, $rest] = array_pad(explode("\r\n\r\n", $rec, 2), 2, '');
    $wHeaders = [];
    foreach (array_slice(explode("\r\n", $wh), 1) as $l) {
        [$k, $v] = array_pad(explode(':', $l, 2), 2, '');
        $wHeaders[trim($k)] = trim($v);
    }
    $block = substr($rest, 0, (int)($wHeaders['Content-Length'] ?? strlen($rest)));
    [$httpH, $body] = array_pad(explode("\r\n\r\n", $block, 2), 2, '');
    return [$wHeaders, $httpH . "\r\n\r\n", $body, $block];
}

$short = (string)($_GET['short'] ?? '');
if (!preg_match('/^[A-Za-z0-9]{5,12}$/', $short)) {
    http_response_code(400);
    exit('codice non valido');
}
$root = path_within_data(DATA_DIR . '/' . $short);
$url = (string)($_GET['u'] ?? '');

/* ---- contenuto per il riquadro: firma al posto della sessione ----------- */
if (isset($_GET['raw'])) {
    if ($root === false || !rp_check($short, $url, (string)($_GET['k'] ?? ''))) {
        http_response_code(403);
        exit;
    }
    $idx = rp_index($root, $short);
    $rec = isset($idx[$url]) ? rp_record($root, $short, $idx[$url]) : null;
    header("Content-Security-Policy: sandbox allow-top-navigation-by-user-activation; default-src 'self' data: blob:; style-src 'self' 'unsafe-inline' data:; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: private, max-age=600');
    if (!$rec) {
        http_response_code(404);
        exit;
    }
    [, $httpH, $body] = $rec;
    $body = crawl_decode_body($body, $httpH);
    $ct = preg_match('/^content-type:\s*([^\r\n]+)/mi', $httpH, $m) ? trim($m[1]) : 'application/octet-stream';
    $type = crawl_type_ctype($ct);
    $resolve = function (string $abs) use ($idx, $short): ?string {
        return isset($idx[$abs]) ? rp_raw_url($short, $abs) : null;
    };
    if ($type === 'html') {
        $page = function (string $abs) use ($idx, $short): ?string {
            return isset($idx[$abs]) ? 'replay.php?' . http_build_query(['short' => $short, 'u' => $abs]) : null;
        };
        header('Content-Type: text/html; charset=utf-8');
        echo crawl_replay_html($body, $url, $resolve, $page, crawl_charset($ct));
    } elseif ($type === 'css') {
        header('Content-Type: text/css; charset=utf-8');
        echo crawl_css_map($body, $url, $resolve);
    } elseif (in_array($type, ['img', 'font', 'pdf', 'media'], true) || str_starts_with(strtolower($ct), 'text/plain')) {
        header('Content-Type: ' . preg_replace('/[^\w\/+.;=\- ]/', '', $ct));
        echo $body;
    } else {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="risorsa.bin"');
        echo $body;
    }
    exit;
}

require_login();
if ($root === false || !is_file("$root/warc/$short.warc.gz")) {
    http_response_code(404);
    layout_head('Snapper — visore WARC');
    layout_masthead('sites');
    echo '<div class="wrap"><div class="empty">Nessun WARC per questa prova.</div></div>';
    layout_foot();
    exit;
}
$idx = rp_index($root, $short);

/* ---- record grezzo da scaricare ----------------------------------------- */
if (isset($_GET['dl'])) {
    $rec = isset($idx[$url]) ? rp_record($root, $short, $idx[$url]) : null;
    if (!$rec) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $short . '-' . substr(sha1($url), 0, 10) . '.http"');
    header('X-Content-Type-Options: nosniff');
    echo $rec[3];
    exit;
}

layout_head('Snapper — visore WARC');
layout_masthead('sites');
echo '<div class="wrap">';

/* ---- un record ---------------------------------------------------------- */
if ($url !== '' && isset($idx[$url])) {
    $e = $idx[$url];
    $rec = rp_record($root, $short, $e);
    [$wh, $httpH, $body, $block] = $rec ?? [[], '', '', ''];
    $b32 = fn(string $s) => crawl_b32(sha1($s, true));
    $blockOk = isset($wh['WARC-Block-Digest']) && $wh['WARC-Block-Digest'] === 'sha1:' . $b32($block);
    $payOk = isset($wh['WARC-Payload-Digest']) && $wh['WARC-Payload-Digest'] === 'sha1:' . $b32($body);
    ?>
    <div class="wk-head">
      <div>
        <span class="wk-kicker">Visore WARC · prova <?= h($short) ?> · così come il server l'ha inviata</span>
        <h2 class="wk-title rp-url"><?= h($url) ?></h2>
        <span class="hint">HTTP <?= h((string)$e['status']) ?> · <?= h((string)$e['mime']) ?> · <?= h(human_size(strlen($body))) ?> ·
          ricevuta <?= h((string)($wh['WARC-Date'] ?? '')) ?> da <?= h((string)($wh['WARC-IP-Address'] ?? '')) ?></span>
      </div>
      <div class="wk-actions">
        <a class="wk-btn ghost" href="replay.php?short=<?= h(rawurlencode($short)) ?>">Tutti i record</a>
        <a class="wk-btn ghost" href="replay.php?<?= h(http_build_query(['short' => $short, 'u' => $url, 'dl' => 1])) ?>">Scarica il record</a>
      </div>
    </div>
    <div class="rp-meta">
      <span><?= $blockOk ? '<span class="wk-ok">✓</span>' : '<span class="wk-bad">✗</span>' ?> impronta del record (WARC-Block-Digest)</span>
      <span><?= $payOk ? '<span class="wk-ok">✓</span>' : '<span class="wk-bad">✗</span>' ?> impronta del contenuto (WARC-Payload-Digest)</span>
      <?php if (!empty($wh['WARC-Truncated'])): ?><span class="wk-bad">contenuto troncato al limite di dimensione</span><?php endif; ?>
      <details><summary>Intestazioni HTTP</summary><pre class="rp-pre"><?= h(trim($httpH)) ?></pre></details>
      <details><summary>Intestazioni WARC</summary><pre class="rp-pre"><?php foreach ($wh as $k => $v) echo h("$k: $v") . "\n"; ?></pre></details>
    </div>
    <p class="hint">Riquadro isolato: niente script, nessun accesso a Snapper; i collegamenti portano agli altri record di questo WARC,
      quelli non archiviati sono disattivati.</p>
    <iframe class="rp-frame" src="<?= h(rp_raw_url($short, $url)) ?>" sandbox="allow-top-navigation-by-user-activation" referrerpolicy="no-referrer"></iframe>
    <?php
    echo '</div>';
    layout_foot();
    exit;
}

/* ---- elenco ------------------------------------------------------------- */
$q = trim((string)($_GET['q'] ?? ''));
$t = (string)($_GET['t'] ?? '');
$rows = array_filter($idx, fn($e) => ($q === '' || stripos((string)$e['url'], $q) !== false)
    && ($t === '' || crawl_type_ctype((string)$e['mime']) === $t));
ksort($rows, SORT_STRING);
$per = 200;
$pg = max(1, (int)($_GET['p'] ?? 1));
$slice = array_slice($rows, ($pg - 1) * $per, $per, true);
?>
<div class="wk-head">
  <div>
    <span class="wk-kicker">Visore WARC · prova <?= h($short) ?></span>
    <h2 class="wk-title"><?= count($idx) ?> risposte archiviate</h2>
    <span class="hint">Ogni risposta così come il server l'ha inviata, con le sue impronte. La copia navigabile è a parte, con i collegamenti riscritti.</span>
  </div>
  <div class="wk-actions"><?php if (is_file("$root/pagine.json")): ?><a class="wk-btn ghost" href="sites.php?site=<?= h(rawurlencode($short)) ?>">Dettaglio del sito</a><?php else: ?><a class="wk-btn ghost" href="/archives/<?= h(rawurlencode($short)) ?>/">Scheda della prova</a><?php endif; ?></div>
</div>
<form method="get" action="replay.php" class="wk-filters">
  <input type="hidden" name="short" value="<?= h($short) ?>">
  <label>Indirizzo contiene <input type="text" name="q" value="<?= h($q) ?>" class="st-q"></label>
  <label>Tipo <select name="t"><option value="">tutti</option>
    <?php foreach (['html' => 'pagine', 'img' => 'immagini', 'css' => 'stili', 'js' => 'script', 'pdf' => 'PDF', 'doc' => 'documenti', 'font' => 'caratteri', 'other' => 'altro'] as $k => $l): ?>
      <option value="<?= $k ?>" <?= $t === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
  <button type="submit">Filtra</button>
</form>
<div class="tbl-scroll"><table class="ledger wk-tbl">
  <thead><tr><th>Indirizzo</th><th class="num">HTTP</th><th>Tipo</th></tr></thead><tbody>
  <?php foreach ($slice as $u => $e): ?>
    <tr><td><a class="rp-url" href="replay.php?<?= h(http_build_query(['short' => $short, 'u' => $u])) ?>"><?= h($u) ?></a></td>
        <td class="num"><?= h((string)$e['status']) ?></td><td class="u"><?= h((string)$e['mime']) ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$slice): ?><tr><td colspan="3" class="hint">Nessun record.</td></tr><?php endif; ?>
  </tbody></table></div>
<?php if (count($rows) > $per): ?>
  <nav class="pager">
    <?php if ($pg > 1): ?><a href="replay.php?<?= h(http_build_query(['short' => $short, 'q' => $q, 't' => $t, 'p' => $pg - 1])) ?>">‹ prec</a><?php endif; ?>
    <span class="cur"><?= $pg ?> / <?= (int)ceil(count($rows) / $per) ?></span>
    <?php if ($pg * $per < count($rows)): ?><a href="replay.php?<?= h(http_build_query(['short' => $short, 'q' => $q, 't' => $t, 'p' => $pg + 1])) ?>">succ ›</a><?php endif; ?>
  </nav>
<?php endif; ?>
</div>
<?php
layout_foot();
