<?php
declare(strict_types=1);

/* Scheda di una prova: dati, file, integrita', versioni, etichette e nota.
 *   scheda.php?s=codice              la scheda
 *   scheda.php?s=codice&con=codice   piu' il confronto del testo con un'altra versione */

require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/cercalib.php';
require __DIR__ . '/provalib.php';
require __DIR__ . '/crawllib.php';
require __DIR__ . '/waczlib.php';
require __DIR__ . '/waybacklib.php';
require_login();

$pdo = db();
$row = pv_row((string)($_GET['s'] ?? ''));
if (!$row) {
    http_response_code(404);
    layout_head('Snapper — prova inesistente');
    layout_masthead('sheet');
    echo '<div class="wrap"><div class="empty">Questa prova non è in archivio. <a href="index.php">Torna al provino</a></div></div>';
    layout_foot();
    exit;
}
$csrf  = csrf_token();
$short = (string)$row['short'];
$dir   = DATA_DIR . "/$short";
$base  = prova_base($row);
$kind  = $row['kind'] ?? 'page';
$isWiki = in_array($kind, ['wiki', 'wikiexport'], true);
$isVista = $kind === 'vista';
$ready = $row['status'] === 'ready';
$live  = in_array($row['status'], ['pending', 'running'], true);
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// versioni: la catena delle ri-catture, piu' le altre prove dello stesso indirizzo
$capo = $row['parent_short'] ?: $short;
$v = $pdo->prepare("SELECT short, url, title, ts, status, quality, status_msg, size_bytes, diff_pct, http_status, kind, parent_short, manifest_sha
                    FROM snapshots WHERE short=? OR parent_short=? OR (url=? AND CASE COALESCE(kind,'page') WHEN 'vista' THEN 'page' ELSE COALESCE(kind,'page') END = ?) ORDER BY ts DESC, id DESC LIMIT 200");
// una pagina vista dal browser e la stessa pagina presa dal server stanno insieme: si possono confrontare
$v->execute([$capo, $capo, $row['url'], $isVista ? 'page' : $kind]);
$vers = $v->fetchAll();
$perCodice = array_column($vers, null, 'short');

/** testo di una prova come blocchi da confrontare */
$blocchi = function (string $s): ?array {
    $f = path_within_data(DATA_DIR . "/$s/text.txt");
    if ($f === false || !is_file($f)) {
        return null;
    }
    $t = (string)file_get_contents($f, false, null, 0, 400_000);
    $out = [];
    foreach (preg_split('/\R/', function_exists('mb_scrub') ? mb_scrub($t, 'UTF-8') : $t) ?: [] as $l) {
        $l = trim($l);
        if ($l !== '') $out[] = ['t' => $l, 'kind' => 'line', 'sec' => ''];
    }
    return $out;
};

layout_head('Snapper — ' . ($row['title'] ?: host_of($row['url'])));
layout_masthead('sheet');
$rows = fn(array $r) => implode('', array_map(fn($x) => (string)$x[1] === '' ? '' : '<dt>' . h($x[0]) . '</dt><dd>' . h((string)$x[1]) . '</dd>', $r));
?>
<div class="wrap scheda" id="p-<?= h($short) ?>">
<?php if ($flash): ?><p class="flash"><?= h($flash) ?></p><?php endif; ?>

<div class="wk-head">
  <div>
    <span class="wk-kicker">Prova <?= h($short) ?><?= $isVista ? ' · inviata dal browser' : '' ?></span>
    <h2 class="wk-title"><?= h($row['title'] ?: host_of($row['url'])) ?></h2>
    <a class="u" href="<?= h($row['url']) ?>" target="_blank" rel="noopener noreferrer"><?= h($row['url']) ?></a>
  </div>
  <div class="wk-actions">
    <?php if ($ready): ?><a class="wk-btn" href="<?= $base ?>/" target="_blank" rel="noopener">Apri la copia</a><?php endif; ?>
    <?php if ($ready && $kind === 'site'): ?><a class="wk-btn ghost" href="sites.php?site=<?= h($short) ?>">Pagine del sito</a><?php endif; ?>
    <?php if (!$isWiki && !$isVista && !$live): ?>
    <form action="resnap.php" method="post" onsubmit="return confirm('Ri-catturare ora come nuova versione?')">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="short" value="<?= h($short) ?>">
      <button type="submit" class="ghost">Ri-cattura</button>
    </form>
    <?php endif; ?>
    <?php if (!$live): ?>
    <form action="delete.php" method="post" onsubmit="return confirm('Eliminare definitivamente <?= h($short) ?>?')">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="short" value="<?= h($short) ?>">
      <button type="submit" class="danger">Elimina</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<?php if ($live): ?><div class="panel"><?= vivo_html($row) ?></div><?php endif; ?>
<?php if (!empty($row['status_msg'])): ?><p class="flash"><?= h($row['status_msg']) ?></p><?php endif; ?>

<div class="sch-due">
  <div>
    <?php if ($ready && !$isWiki && $kind !== 'site' && is_file("$dir/shot.png")): ?>
    <a class="sch-foto" href="<?= $base ?>/shot.png" target="_blank" rel="noopener"><img src="<?= $base ?>/<?= is_file("$dir/thumb.webp") ? 'thumb.webp' : 'shot.png' ?>" alt="Anteprima della pagina catturata"></a>
    <?php endif; ?>
    <div class="panel">
      <h2>Etichette e nota</h2>
      <form action="nota.php" method="post">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="short" value="<?= h($short) ?>">
        <label for="tags">Etichette, separate da virgole</label>
        <input id="tags" name="tags" type="text" maxlength="900" value="<?= h(str_replace(',', ', ', (string)($row['tags'] ?? ''))) ?>" placeholder="clima, comune di roma">
        <?php $tutte = etichette_tutte($pdo); if ($tutte): ?>
        <span class="chips"><?php foreach (array_slice(array_keys($tutte), 0, 30) as $t): $t = (string)$t; ?><button type="button" class="chip" data-aggiungi="<?= h($t) ?>"><?= h($t) ?></button><?php endforeach; ?></span>
        <?php endif; ?>
        <label for="note">Nota</label>
        <textarea id="note" name="note" rows="5" maxlength="10000" placeholder="Perché l'hai conservata, che cosa guardare"><?= h($row['note'] ?? '') ?></textarea>
        <button type="submit">Salva</button>
        <span class="hint">Restano nell'archivio: non entrano nel verbale né nella verifica pubblica. La ricerca le trova.</span>
      </form>
    </div>
  </div>

  <div>
    <div class="panel">
      <h2>Acquisizione <?= status_stamp((string)$row['status'], $row['quality'] ?? null) ?></h2>
      <?php $cap = json_decode((string)@file_get_contents("$dir/capture.json"), true) ?: []; ?>
      <dl class="dati"><?= $rows([
          ['Richiesta', ts_local($row['ts'])], ['Conclusa', ts_local($row['done_at'] ?? null)],
          ['Indirizzo finale', ($row['final_url'] ?? '') !== $row['url'] ? ($row['final_url'] ?? '') : ''],
          ['Risposta', trim(($row['http_status'] ?? '') . ' · ' . ($row['content_type'] ?? ''), ' ·')],
          ['Durata', !empty($row['capture_ms']) ? round($row['capture_ms'] / 1000) . ' s' : ''],
          ['Peso', human_size((int)$row['size_bytes'])], ['Richiesta da', $row['source'] ?? ''],
          ['Inviata da', $isVista ? 'estensione, «' . ($cap['collegamento'] ?? '') . '»' : ''],
          ['Browser', $cap['browser'] ?? ''], ['Certificato emesso da', $cap['tls']['issuer'] ?? ''],
      ]) ?></dl>
      <?php if ($ready): $files = ['verbale.pdf' => 'Verbale', 'shot.png' => 'PNG', 'page.pdf' => 'PDF', 'text.txt' => 'Testo', 'page.singlefile.html' => 'Un solo file',
              'site/index.html' => 'Copia statica', 'diff.png' => 'Differenze', 'capture.json' => 'Dati tecnici', 'bundle.zip' => 'ZIP']; ?>
      <p class="chips"><?php foreach ($files as $f => $l): if (is_file("$dir/$f")): ?><a class="chip" href="<?= $base ?>/<?= $f ?>" target="_blank" rel="noopener"><?= $l ?></a><?php endif; endforeach; ?>
        <?php if (is_file("$dir/warc/$short.warc.gz")): ?><a class="chip" href="replay.php?short=<?= h($short) ?>">Visore WARC</a><?php endif; ?>
        <?php if (wacz_possibile($short)): ?><a class="chip" href="wacz.php?s=<?= h($short) ?>">WACZ</a><?php endif; ?></p>
      <?php if ($isVista): ?><p class="hint"><?= h(PV_VISTA) ?> I suoi file si aprono solo dopo l'accesso.</p><?php endif; ?>
      <?php endif; ?>
    </div>

    <?php if ($ready): ?>
    <div class="panel">
      <h2>Integrità</h2>
      <?php $prova = false; foreach ([['SHA256SUMS', 'Manifesto', $row['ots_status'] ?? 'none'], ['SIGILLO.sha256', 'Sigillo tardivo', $row['sealed_ots'] ?? 'none']] as [$f, $l, $o]):
          if (!is_file("$dir/$f")) continue; $prova = true; ?>
      <dl class="dati"><dt><?= $l ?></dt><dd><?= count(pv_manifest("$dir/$f")) ?> file · <code><?= hash_file('sha256', "$dir/$f") ?></code></dd><?= $rows(pv_marche($dir, $f, (string)$o)) ?></dl>
      <?php endforeach; ?>
      <?php if (!$prova): ?><p class="hint">Nessun manifesto: si può sigillare con <code>prova.php sigilla <?= h($short) ?></code>.</p><?php endif; ?>
      <?php if (!empty($row['verify_code'])): ?><p class="chips"><a class="chip" href="verifica.php?c=<?= h($row['verify_code']) ?>" target="_blank" rel="noopener">Pagina pubblica di verifica</a></p><?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
</div>

<div class="panel" id="versioni">
  <h2>Versioni di questo indirizzo · <?= count($vers) ?></h2>
  <div class="tbl-scroll"><table class="ledger">
    <thead><tr><th>Quando</th><th>Codice</th><th>Stato</th><th>Immagine</th><th class="col-sec">Peso</th><th>Testo</th></tr></thead>
    <tbody>
    <?php foreach ($vers as $x): $s = (string)$x['short']; $qui = $s === $short; ?>
      <tr<?= $qui ? ' class="qui" aria-current="true"' : '' ?>>
        <td class="nowrap"><?= h(ts_local($x['ts'])) ?></td>
        <td><?= $qui ? '<b>' . h($s) . '</b> · questa' : '<a href="scheda.php?s=' . h($s) . '">' . h($s) . '</a>' ?><?= $x['kind'] === 'vista' ? ' · dal browser' : '' ?></td>
        <td class="nowrap"><?= status_stamp((string)$x['status'], $x['quality'] ?? null) ?></td>
        <td class="nowrap"><?php if ($x['diff_pct'] !== null): ?><a href="<?= prova_base($x) ?>/diff.png" target="_blank" rel="noopener">Δ <?= h(number_format((float)$x['diff_pct'], 1, ',', '')) ?>%</a> dalla precedente<?php else: ?>—<?php endif; ?></td>
        <td class="nowrap col-sec"><?= h(human_size((int)$x['size_bytes'])) ?></td>
        <td class="nowrap"><?php if (!$qui && $ready && !$isWiki && $kind !== 'site' && $x['status'] === 'ready'): ?><a href="scheda.php?s=<?= h($short) ?>&amp;con=<?= h($s) ?>#confronto">confronta con questa</a><?php else: ?>—<?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<?php if (wb_possibile($row)):
    $wb = wb_leggi($pdo, $short);
    $quando = wb_quando($row);
    $c = $wb['confronto'] ?? null; ?>
<div class="panel" id="wayback">
  <h2>Wayback Machine</h2>
  <?php if (!$wb): ?>
  <p class="hint">Internet Archive conserva copie di molte pagine, indipendenti da questo server. Snapper cerca quella più vicina alla data della prova e ne confronta il contenuto.</p>
  <?php else: ?>
  <?php if (!empty($wb['errore'])): ?><p class="flash"><?= h($wb['errore']) ?></p><?php endif; ?>
  <?php if (!$wb['copie'] && empty($wb['errore'])): ?><p>La Wayback Machine non ha copie riuscite di questo indirizzo.</p><?php endif; ?>
  <?php if ($c): ?>
  <p class="wb-esito"><?php if ($c['identica']): ?><b>Contenuto identico, byte per byte</b>
    <?php elseif ($c['affinita'] !== null): ?><b><?= number_format(100 * $c['affinita'], $c['affinita'] > .995 && $c['affinita'] < 1 ? 2 : 0, ',', '') ?>% di parole in comune</b>
    <?php else: ?><b>File diversi</b><?php endif; ?>
    con la <a href="<?= h(wb_url($c['ts'], $c['url'])) ?>" target="_blank" rel="noopener noreferrer">copia di Internet Archive del <?= h(ts_local(gmdate('Y-m-d H:i:s', wb_secondi($c['ts'])))) ?></a>, <?= h(wb_distanza($c['ts'], $quando)) ?>.</p>
  <p class="hint">Si confrontano i due documenti così come il sito li ha inviati, prima del JavaScript.
    <?php if (isset($c['parole']) && min($c['parole']) < 50): ?>Qui contengono poco testo (<?= (int)$c['parole'][0] ?> e <?= (int)$c['parole'][1] ?> parole): il confronto dice poco.<?php endif; ?>
    <?php if (!empty($c['troncata'])): ?>La copia superava i 25 MB: ne è stata letta solo una parte.<?php endif; ?></p>
  <?php endif; ?>
  <?php if ($wb['copie']): ?>
  <div class="tbl-scroll"><table class="ledger"><thead><tr><th>Copia</th><th>Rispetto alla prova</th><th>Contenuto</th></tr></thead><tbody>
    <?php foreach ($wb['copie'] as $x): ?>
    <tr<?= $c && $c['ts'] === $x['ts'] ? ' class="qui"' : '' ?>>
      <td class="nowrap"><a href="<?= h(wb_url($x['ts'], $x['url'])) ?>" target="_blank" rel="noopener noreferrer"><?= h(ts_local(gmdate('Y-m-d H:i:s', wb_secondi($x['ts'])))) ?></a></td>
      <td class="nowrap"><?= h(wb_distanza($x['ts'], $quando)) ?></td>
      <td><?php if ($c && $c['ts'] === $x['ts']): ?>confrontata<?php else: ?>
        <form action="wayback.php" method="post" data-attesa><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="short" value="<?= h($short) ?>">
          <input type="hidden" name="ts" value="<?= h($x['ts']) ?>"><button type="submit" class="ghost">Confronta</button></form><?php endif; ?></td>
    </tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
  <?php if ($c && !$c['identica'] && $wb['testo'] !== null && ($noi = wb_nostro($row)) && ($t = wb_testo($noi['corpo'], $noi['ctype'])) !== null):
      require_once __DIR__ . '/wikidiff.php';
      [$A, $B] = [wb_righe($wb['testo']), wb_righe($t)];
      if ($A != $B): ?>
  <details class="panel"><summary>Differenze nel testo, dalla copia di Internet Archive a questa prova</summary><?= wd_render_static(wd_blocks($A, $B, ['ws' => true, 'gran' => 'word']), $A, $B, 1) ?></details>
  <?php endif; endif; ?>
  <?php endif; ?>
  <div class="wk-actions">
    <form action="wayback.php" method="post" data-attesa><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="short" value="<?= h($short) ?>">
      <button type="submit"><?= $wb ? 'Cerca di nuovo' : 'Cerca una copia' ?></button></form>
    <a class="wk-btn ghost" href="https://web.archive.org/save/<?= h(strtr(explode('#', (string)$row['url'], 2)[0], [' ' => '%20'])) ?>" target="_blank" rel="noopener noreferrer"
      onclick="return confirm('Internet Archive visiterà la pagina adesso e ne pubblicherà una copia. Continuare?')">Chiedi una copia nuova</a>
  </div>
  <p class="hint">Internet Archive riceve l'indirizzo della pagina e l'IP di questo server.<?= $wb ? ' Ultima ricerca: ' . h(ts_local($wb['at'])) . '.' : '' ?></p>
</div>
<?php endif; ?>

<?php
$con = (string)($_GET['con'] ?? '');
if ($con !== '' && $con !== $short && isset($perCodice[$con]) && !$isWiki && $kind !== 'site'):
    require __DIR__ . '/wikidiff.php';
    // sempre dalla piu' vecchia alla piu' recente
    [$a, $b] = strcmp((string)$perCodice[$con]['ts'], (string)$row['ts']) <= 0 ? [$perCodice[$con], $row] : [$row, $perCodice[$con]];
    [$A, $B] = [$blocchi((string)$a['short']), $blocchi((string)$b['short'])];
?>
<div class="panel" id="confronto">
  <h2>Che cosa è cambiato nel testo</h2>
  <p class="hint">Da <b><?= h($a['short']) ?></b> (<?= h(ts_local($a['ts'])) ?>) a <b><?= h($b['short']) ?></b> (<?= h(ts_local($b['ts'])) ?>).
    Barrato il testo tolto, evidenziato quello aggiunto.</p>
  <?php if ($A === null || $B === null): ?><p class="flash">Una delle due versioni non ha il testo.</p>
  <?php else: echo wd_render_static(wd_blocks($A, $B, ['ws' => true, 'gran' => 'word']), $A, $B, 1); endif; ?>
</div>
<?php endif; ?>
</div>
<script src="/snapper/assets/dalvivo.js"></script>
<script>
document.addEventListener('submit', function (e) {
  if (!e.target.matches('[data-attesa]')) return;
  document.querySelectorAll('[data-attesa] button').forEach(b => { b.disabled = true; });
  e.target.querySelector('button').textContent = 'Attendi, può volerci un minuto…';
});
document.addEventListener('click', function (e) {
  const b = e.target.closest('[data-aggiungi]');
  if (!b) return;
  const i = document.getElementById('tags'), l = i.value.split(',').map(x => x.trim()).filter(Boolean), t = b.dataset.aggiungi;
  i.value = (l.includes(t) ? l.filter(x => x !== t) : l.concat(t)).join(', ');
});
</script>
<?php
layout_foot();
