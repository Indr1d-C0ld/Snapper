<?php
declare(strict_types=1);

/* =========================================================================
 * Verifica pubblica di una prova. Non chiede l'accesso: chi ha ricevuto un
 * verbale deve poterlo controllare. Senza il codice (128 bit casuali, scritto nel
 * verbale) la pagina non rivela nulla dell'archivio, nemmeno se una prova esiste.
 * I file da controllare restano nel browser: assets/verifica.js ne calcola
 * l'impronta sul posto e la confronta con il manifesto.
 * =======================================================================*/

require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/provalib.php';

header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$code = strtolower(trim((string)($_GET['c'] ?? '')));
$row = null;
if (preg_match('/^[0-9a-f]{32}$/', $code)) {
    $s = db()->prepare("SELECT * FROM snapshots WHERE verify_code=? AND status='ready'");
    $s->execute([$code]);
    $row = $s->fetch() ?: null;
}
$dir = $row ? DATA_DIR . '/' . $row['short'] : '';

// solo questi file, solo con il codice giusto
$give = ['SHA256SUMS', 'SHA256SUMS.ots', 'SHA256SUMS.tsr', 'SIGILLO.sha256', 'SIGILLO.sha256.ots', 'SIGILLO.sha256.tsr', 'verbale.pdf'];
if (isset($_GET['f'])) {
    $f = (string)$_GET['f'];
    if (!$row || !in_array($f, $give, true) || !is_file("$dir/$f")) {
        http_response_code(404);
        exit('non trovato');
    }
    header('Content-Type: ' . (str_ends_with($f, '.pdf') ? 'application/pdf' : (preg_match('/\.(ots|tsr)$/', $f) ? 'application/octet-stream' : 'text/plain; charset=utf-8')));
    header('Content-Disposition: ' . ($f === 'verbale.pdf' ? 'inline' : 'attachment') . '; filename="' . $row['short'] . '-' . $f . '"');
    header('Content-Length: ' . filesize("$dir/$f"));
    readfile("$dir/$f");
    exit;
}
if ($code !== '' && !$row) {
    http_response_code(404);
}

layout_head('Snapper — verifica di una prova');
?>
<header class="masthead">
  <div class="brand"><h1>Snapper</h1><span class="tag">Verifica di una prova</span></div>
</header>
<div class="wrap verifica">
<?php if (!$row): ?>
  <?php if ($code !== ''): ?><p class="flash">Codice non valido, oppure revocato.</p><?php endif; ?>
  <div class="panel">
    <h2>Codice di verifica</h2>
    <form method="get">
      <label for="c">È scritto nel verbale, in fondo al collegamento</label>
      <input id="c" name="c" type="text" inputmode="latin" autocomplete="off" spellcheck="false" maxlength="32" required>
      <button type="submit">Apri</button>
    </form>
  </div>
<?php else:
    $man = pv_manifest("$dir/SHA256SUMS");
    $sig = pv_manifest("$dir/SIGILLO.sha256");
    // il manifesto servito e' ancora quello registrato alla cattura?
    $same = !$man || empty($row['manifest_sha']) || hash_equals((string)$row['manifest_sha'], (string)hash_file('sha256', "$dir/SHA256SUMS"));
    $bad = in_array($row['quality'] ?? null, ['bloccata', 'errore', 'vuota', 'parziale'], true);
    $lines = [['Prova', $row['short']], ['Indirizzo', $row['url']], ['Cattura dichiarata', pv_quando($row['ts'])]];
    if (!empty($row['http_status'])) $lines[] = ['Risposta HTTP', (string)$row['http_status']];
?>
  <div class="panel">
    <h2><?= h($row['title'] ?: host_of($row['url'])) ?></h2>
    <?php if ($bad): ?><p class="flash">Cattura da rivedere: <?= h($row['status_msg'] ?? '') ?></p><?php endif; ?>
    <?php if (($row['kind'] ?? 'page') === 'vista'): ?><p class="flash"><?= h(PV_VISTA) ?></p><?php endif; ?>
    <?php if (!$same): ?><p class="flash">Attenzione: il manifesto non è più quello registrato alla cattura.</p><?php endif; ?>
    <dl>
      <?php foreach ($lines as [$k, $v]): ?><dt><?= h($k) ?></dt><dd><?= h($v) ?></dd><?php endforeach; ?>
      <?php foreach ([['SHA256SUMS', $man, 'Manifesto', $row['ots_status'] ?? 'none'], ['SIGILLO.sha256', $sig, 'Sigillo tardivo', $row['sealed_ots'] ?? 'none']] as [$f, $m, $l, $o]): if (!$m) continue; ?>
      <dt><?= $l ?></dt><dd><?= count($m) ?> file · <code><?= hash_file('sha256', "$dir/$f") ?></code></dd>
        <?php foreach (pv_marche($dir, $f, (string)$o) as [$k, $v]): ?><dt><?= h($k) ?></dt><dd><?= h($v) ?></dd><?php endforeach; ?>
      <?php endforeach; ?>
    </dl>
    <?php if ($sig): ?><p class="hint">Le impronte del sigillo sono state calcolate dopo la cattura: dimostrano che i file esistevano, identici, alla data del sigillo. La data di cattura è una dichiarazione di questo archivio.</p><?php endif; ?>
    <p class="ops"><?php foreach ($give as $f): if (is_file("$dir/$f")): ?>
      <a href="verifica.php?<?= h(http_build_query(['c' => $code, 'f' => $f])) ?>"><?= h($f) ?></a>
    <?php endif; endforeach; ?></p>
  </div>
<?php endif; ?>

  <div class="panel" id="controllo" data-manifesti="<?= $row ? h(json_encode(array_values(array_map(
      fn($f) => 'verifica.php?' . http_build_query(['c' => $code, 'f' => $f]),
      array_filter(['SHA256SUMS', 'SIGILLO.sha256'], fn($f) => is_file("$dir/$f")))))) : '[]' ?>">
    <h2>Controlla i file</h2>
    <p><?= $row ? 'Scegli o trascina qui i file che hai ricevuto: vengono confrontati con le impronte di questa prova.'
        : 'Hai la cartella di una prova? Trascina qui <code>SHA256SUMS</code> (o <code>SIGILLO.sha256</code>) insieme ai file da controllare.' ?>
      I file non lasciano questo computer. Di uno ZIP vanno scelti i file estratti.</p>
    <label class="drop" id="drop"><input type="file" id="file" multiple><span>Scegli i file, o trascinali qui</span></label>
    <noscript><p class="flash">Il controllo nel browser usa JavaScript. In alternativa: <code>sha256sum -c SHA256SUMS</code>.</p></noscript>
    <p id="esito" role="status" aria-live="polite"></p>
    <ul id="righe"></ul>
  </div>

  <div class="panel">
    <h2>Che cosa dimostra, e che cosa no</h2>
    <ul>
      <li>Impronte uguali: i file non sono cambiati da quando le impronte sono state calcolate.</li>
      <li>Marca temporale valida: il manifesto esisteva già a quella data. Per non doversi fidare di questa pagina, si scaricano manifesto e marca e si controllano con <code>openssl ts -verify</code> e <code>ots verify</code>: i comandi sono nel verbale.</li>
      <li>Non dimostra che il contenuto della pagina archiviata sia vero.</li>
      <li>La marca RFC 3161 usata qui non è una marca qualificata eIDAS.</li>
    </ul>
  </div>
</div>
<script src="/snapper/assets/verifica.js"></script>
<?php
layout_foot();
