<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/cercalib.php';
require_login();

$csrf  = csrf_token();
$q     = trim((string)($_GET['q'] ?? ''));
$view  = ($_GET['view'] ?? 'sheet') === 'ledger' ? 'ledger' : 'sheet';
$per   = $view === 'sheet' ? 48 : 120;
$page  = max(1, (int)($_GET['page'] ?? 1));
$off   = ($page - 1) * $per;

$pdo = db();

$ord  = ($_GET['ord'] ?? '') === 'pertinenza' ? 'pertinenza' : '';
$ris  = cerca_prove($pdo, $q, $ord, $per, $off);
[$rows, $total, $searchError] = [$ris['rows'], $ris['total'], $ris['error']];
$tutte = etichette_tutte($pdo);

// prove di tipo Wikipedia: niente screenshot/PDF, ma un dossier della voce
$wikiOf = [];
$wikiShorts = array_column(array_filter($rows, fn($r) => in_array($r['kind'] ?? 'page', ['wiki', 'wikiexport'], true)), 'short');
if ($wikiShorts) {
    $in = implode(',', array_fill(0, count($wikiShorts), '?'));
    $w = $pdo->prepare("SELECT short, wiki_page FROM wiki_jobs WHERE short IN ($in)");
    $w->execute($wikiShorts);
    foreach ($w as $x) {
        $wikiOf[(string)$x['short']] = (int)$x['wiki_page'];
    }
}

$pages   = max(1, (int)ceil($total / $per));
$startNo = $total - $off;                       // numero fotogramma del primo elemento
$flash   = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

/** costruisce un URL mantenendo i parametri correnti */
$mkurl = function (array $ov) use ($q, $view, $page, $ord): string {
    $p = array_merge(['q' => $q, 'view' => $view, 'page' => $page, 'ord' => $ord], $ov);
    $p = array_filter($p, fn($v) => $v !== '' && $v !== null);
    return 'index.php?' . http_build_query($p);
};

layout_head('Snapper — provino');
layout_masthead('sheet');
?>
<div class="wrap">

<?php if ($flash): ?><p class="flash"><?= h($flash) ?></p><?php endif; ?>

<div class="panels">
  <div class="panel">
    <h2>Nuova prova</h2>
    <form action="save.php" method="post" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <label for="url">URL da archiviare</label>
      <input id="url" type="url" name="url" placeholder="https://esempio.com/pagina" required>
      <label for="title">Titolo (opzionale)</label>
      <input id="title" type="text" name="title" placeholder="Etichetta da mostrare nel provino">
      <label for="tags">Etichette (opzionali)</label>
      <input id="tags" type="text" name="tags" maxlength="900" placeholder="clima, comune di roma">
      <label style="display:flex;gap:.4rem;align-items:center;font-weight:400">
        <input type="checkbox" name="watch" value="1" style="width:auto">
        Osserva e ri-cattura ogni
        <input type="text" name="every_hours" value="24" inputmode="numeric"
               style="width:4rem;display:inline-block"> ore
      </label>
      <button type="submit">Sviluppa</button>
      <span class="hint">Genera: copia statica, pagina in 1 file, PNG a piena pagina, PDF,
        TXT, WARC, ZIP, <code>SHA256SUMS</code> e verbale. Permalink in <code>/archives/&lt;short&gt;/</code>.</span>
    </form>
  </div>

  <div class="panel">
    <h2>Ricerca</h2>
    <form method="get">
      <input type="hidden" name="view" value="<?= h($view) ?>">
      <label for="q">Parole nel testo, nel titolo, nelle note</label>
      <input id="q" name="q" type="search" maxlength="200" value="<?= h($q) ?>" placeholder='delibera "piano regolatore" -bozza'>
      <label class="riga"><input type="checkbox" name="ord" value="pertinenza"<?= $ord ? ' checked' : '' ?>> Prima i risultati più pertinenti</label>
      <button type="submit">Cerca</button>
      <?php if ($q !== ''): ?>
        <a class="hint" href="index.php?view=<?= h($view) ?>">Azzera ricerca</a>
      <?php endif; ?>
      <details class="hint"><summary>Come si cerca</summary>
        <p>Accenti, maiuscole, singolare e plurale non contano: <code>citta</code> trova «città», <code>guerra</code> trova «guerre».</p>
        <p><code>"frase esatta"</code> · <code>archivi*</code> parole che iniziano così · <code>-parola</code> da escludere ·
          <code>OR</code> e parentesi per le alternative.</p>
        <p>Filtri: <code>etichetta:clima</code> · <code>sito:comune.roma.it</code> · <code>tipo:pagina|vista|sito|wiki|pdf</code> ·
          <code>stato:rivedere|selezionata|errore|attesa</code> · <code>dal:2026-04</code> · <code>al:2026-05-31</code> ·
          <code>titolo:bilancio</code> · <code>nota:avvocato</code>.</p>
      </details>
    </form>
  </div>
</div>

<nav class="chips filtri" aria-label="Filtri rapidi">
  <?php foreach (['' => 'Tutte', 'stato:selezionata' => 'Selezionate', 'stato:rivedere' => 'Da rivedere', 'tipo:pagina' => 'Pagine', 'tipo:vista' => 'Dal browser', 'tipo:sito' => 'Siti', 'tipo:wiki' => 'Wikipedia'] as $f => $l): ?>
  <a class="chip<?= $q === $f ? ' on' : '' ?>" href="<?= h($mkurl(['q' => $f, 'page' => 1])) ?>"><?= $l ?></a>
  <?php endforeach; ?>
  <?php foreach ($tutte as $t => $n): $f = 'etichetta:' . (str_contains((string)$t, ' ') ? "\"$t\"" : $t); ?>
  <a class="chip et<?= $q === $f ? ' on' : '' ?>" href="<?= h($mkurl(['q' => $f, 'page' => 1])) ?>"><?= h((string)$t) ?> <small><?= $n ?></small></a>
  <?php endforeach; ?>
</nav>

<div class="toolbar">
  <span class="count">
    <?= $total ?> prov<?= $total === 1 ? 'a' : 'e' ?>
    <?php if ($q !== ''): ?> · filtro: <b><?= h($q) ?></b><?php endif; ?>
    <?php if ($pages > 1): ?> · pag. <?= $page ?>/<?= $pages ?><?php endif; ?>
  </span>
  <input id="flt" type="text" class="grow" placeholder="filtro rapido nella pagina">
  <div class="viewtoggle">
    <a class="<?= $view === 'sheet' ? 'on' : '' ?>"  href="<?= h($mkurl(['view' => 'sheet', 'page' => 1])) ?>">Provino</a>
    <a class="<?= $view === 'ledger' ? 'on' : '' ?>" href="<?= h($mkurl(['view' => 'ledger', 'page' => 1])) ?>">Registro</a>
  </div>
</div>

<?php if (!empty($searchError)): ?><p class="flash"><?= h($searchError) ?></p><?php endif; ?>

<?php if (!$rows): ?>
  <div class="empty">Nessuna prova in archivio<?= $q !== '' ? ' per questa ricerca' : '' ?>.
    <?php if ($ris['forse']): ?><br>Forse cercavi <a href="<?= h($mkurl(['q' => $ris['forse'], 'page' => 1])) ?>"><b><?= h($ris['forse']) ?></b></a>?<?php endif; ?></div>

<?php elseif ($view === 'sheet'): ?>
  <section class="sheet" id="grid">
  <?php $n = $startNo; foreach ($rows as $r):
      $short = (string)$r['short'];
      $base  = prova_base($r);
      $st    = (string)($r['status'] ?? '');
      $dom   = host_of($r['url']);
      $pinned = !empty($r['pinned']);
      $isWiki = in_array($r['kind'] ?? 'page', ['wiki', 'wikiexport'], true);
      $isSite = ($r['kind'] ?? 'page') === 'site';
      $hasShot = $st === 'ready' && !$isWiki && !$isSite;
      $thumb = $hasShot && is_file(DATA_DIR . "/$short/thumb.webp") ? 'thumb.webp' : 'shot.png';
      $hasWarc = $hasShot && is_file(DATA_DIR . "/$short/warc/$short.warc.gz");
  ?>
    <figure id="p-<?= h($short) ?>" class="frame <?= $pinned ? 'pinned' : '' ?>" data-text="<?= h($dom . ' ' . ($r['title'] ?? '') . ' ' . $r['url']) ?>">
      <span class="no">#<?= str_pad((string)$n, 3, '0', STR_PAD_LEFT) ?></span>
      <form class="pin" action="pin.php" method="post" title="Segna come selezionata">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="short" value="<?= h($short) ?>">
        <input type="hidden" name="to" value="<?= $pinned ? '0' : '1' ?>">
        <input type="hidden" name="q" value="<?= h($q) ?>">
        <input type="hidden" name="view" value="<?= h($view) ?>">
        <input type="hidden" name="page" value="<?= $page ?>">
        <input type="hidden" name="ord" value="<?= h($ord) ?>">
        <button type="submit" aria-label="selezione">
          <svg viewBox="0 0 30 30"><ellipse class="ring" cx="15" cy="15" rx="12" ry="9"/></svg>
        </button>
      </form>

      <a class="thumb <?= $hasShot ? '' : 'empty' ?>" href="scheda.php?s=<?= h($short) ?>">
        <?php if ($hasShot): ?>
          <img loading="lazy" src="<?= $base ?>/<?= $thumb ?>" alt="Anteprima di <?= h($dom) ?>">
        <?php else: ?>
          <span><?= $st === 'error' ? 'velato' : ($isWiki && $st === 'ready' ? 'Wikipedia' : ($isSite && $st === 'ready' ? 'Sito intero' : 'in sviluppo')) ?></span>
        <?php endif; ?>
        <span class="st"><?= status_stamp($st, $r['quality'] ?? null) ?></span>
      </a>

      <figcaption>
        <span class="dom"><?= h($dom) ?></span>
        <span class="meta">
          <span><?= h(ts_local($r['ts'] ?? null)) ?></span>
          <span>
            <?php if (isset($r['diff_pct']) && $r['diff_pct'] !== null): ?>
              <a href="<?= $base ?>/diff.png" target="_blank" rel="noopener"
                 title="Variazione dalla versione precedente">&Delta;&#8239;<?= h(rtrim(rtrim(number_format((float)$r['diff_pct'], 2), '0'), '.')) ?>%</a> ·
            <?php endif; ?>
            <?= h(human_size((int)($r['size_bytes'] ?? 0))) ?>
          </span>
        </span>
        <?php if (!empty($r['title'])): ?><span class="ttl"><?= h($r['title']) ?></span><?php endif; ?>
        <?php if (in_array($st, ['pending', 'running'], true)) echo vivo_html($r); ?>
        <?php if (($es = cerca_estratto($r['estratto'] ?? '')) !== ''): ?><span class="estr"><?= $es ?></span><?php endif; ?>
        <?php if (!empty($r['tags'])): ?><span class="chips"><?php foreach (explode(',', $r['tags']) as $t): ?><a class="chip et" href="<?= h(etichetta_url($t)) ?>"><?= h($t) ?></a><?php endforeach; ?></span><?php endif; ?>
        <?php if (!empty($r['status_msg'])): ?><span class="ttl" style="color:var(--fog)"><?= h($r['status_msg']) ?></span><?php endif; ?>
      </figcaption>

      <div class="ops">
        <a href="scheda.php?s=<?= h($short) ?>">Scheda</a>
        <?php if ($st === 'ready' && !$isWiki && !$isSite): ?><a href="<?= $base ?>/" target="_blank" rel="noopener">Copia</a><?php endif; ?>
        <?php if ($isSite): ?>
        <a href="<?= $base ?>/" target="_blank" rel="noopener">Indice</a>
        <a href="<?= $base ?>/warc/<?= h(rawurlencode($short)) ?>.warc.gz" target="_blank" rel="noopener">WARC</a>
        <a href="sites.php?site=<?= h(rawurlencode($short)) ?>">Dettaglio</a>
        <?php if (is_file(DATA_DIR . "/$short/verbale.pdf")): ?><a href="<?= $base ?>/verbale.pdf" target="_blank" rel="noopener">Verbale</a><?php endif; ?>
        <?php if (!empty($r['verify_code'])): ?><a href="verifica.php?c=<?= h($r['verify_code']) ?>" target="_blank" rel="noopener">Verifica</a><?php endif; ?>
        <span class="spring"></span>
        <?php elseif ($isWiki): ?>
        <a href="<?= $base ?>/" target="_blank" rel="noopener">Indice</a>
        <a href="<?= $base ?>/bundle.zip" target="_blank" rel="noopener">ZIP</a>
        <?php if (isset($wikiOf[$short])): ?><a href="wiki.php?page=<?= $wikiOf[$short] ?>">Dossier</a><?php endif; ?>
        <?php if (is_file(DATA_DIR . "/$short/verbale.pdf")): ?><a href="<?= $base ?>/verbale.pdf" target="_blank" rel="noopener">Verbale</a><?php endif; ?>
        <?php if (!empty($r['verify_code'])): ?><a href="verifica.php?c=<?= h($r['verify_code']) ?>" target="_blank" rel="noopener">Verifica</a><?php endif; ?>
        <span class="spring"></span>
        <?php else: ?>
        <a href="<?= $base ?>/shot.png" target="_blank" rel="noopener">PNG</a>
        <a href="<?= $base ?>/page.pdf" target="_blank" rel="noopener">PDF</a>
        <a href="<?= $base ?>/text.txt" target="_blank" rel="noopener">TXT</a>
        <a href="<?= $base ?>/bundle.zip" target="_blank" rel="noopener">ZIP</a>
        <?php if ($hasWarc): ?><a href="replay.php?short=<?= h(rawurlencode($short)) ?>">WARC</a><?php endif; ?>
        <?php if (is_file(DATA_DIR . "/$short/verbale.pdf")): ?><a href="<?= $base ?>/verbale.pdf" target="_blank" rel="noopener">Verbale</a><?php endif; ?>
        <?php if (!empty($r['verify_code'])): ?><a href="verifica.php?c=<?= h($r['verify_code']) ?>" target="_blank" rel="noopener">Verifica</a><?php endif; ?>
        <span class="spring"></span>
        <?php if (($r['kind'] ?? 'page') !== 'vista'): ?>
        <form action="resnap.php" method="post" onsubmit="return confirm('Ri-catturare ora come nuova versione?')">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="short" value="<?= h($short) ?>">
          <button type="submit" title="Nuova versione">Ri-cattura</button>
        </form>
        <?php endif; ?>
        <?php endif; ?>
        <form action="delete.php" method="post" onsubmit="return confirm('Eliminare definitivamente <?= h($short) ?>?')">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="short" value="<?= h($short) ?>">
          <button type="submit" class="danger">Elimina</button>
        </form>
      </div>
    </figure>
  <?php $n--; endforeach; ?>
  </section>

<?php else: /* ---- REGISTRO ---- */ ?>
  <div class="tbl-scroll">
  <table class="ledger" id="grid">
    <thead><tr>
      <th>#</th><th>Anteprima</th><th>Quando</th><th>Dominio / URL</th>
      <th>Titolo</th><th class="col-sec">Peso</th><th class="col-sec">HTTP</th>
      <th>Stato</th><th>File</th><th>Azioni</th>
    </tr></thead>
    <tbody>
    <?php $n = $startNo; foreach ($rows as $r):
        $short = (string)$r['short'];
        $base  = prova_base($r);
        $st    = (string)($r['status'] ?? '');
        $isWiki = in_array($r['kind'] ?? 'page', ['wiki', 'wikiexport'], true);
        $isSite = ($r['kind'] ?? 'page') === 'site';
    ?>
      <tr id="p-<?= h($short) ?>" data-text="<?= h(host_of($r['url']) . ' ' . ($r['title'] ?? '') . ' ' . $r['url']) ?>">
        <td class="nowrap">#<?= str_pad((string)$n, 3, '0', STR_PAD_LEFT) ?></td>
        <td class="mini">
          <?php if ($st === 'ready' && $isSite): ?>
            <a href="<?= $base ?>/" target="_blank" rel="noopener">Sito</a>
          <?php elseif ($st === 'ready' && $isWiki): ?>
            <a href="<?= $base ?>/" target="_blank" rel="noopener">Wikipedia</a>
          <?php elseif ($st === 'ready'): ?>
            <a href="<?= $base ?>/" target="_blank" rel="noopener"><img loading="lazy" src="<?= $base ?>/<?= is_file(DATA_DIR . "/$short/thumb.webp") ? 'thumb.webp' : 'shot.png' ?>" alt=""></a>
          <?php else: ?>—<?php endif; ?>
        </td>
        <td class="nowrap"><?= h(ts_local($r['ts'] ?? null)) ?></td>
        <td>
          <b><?= h(host_of($r['url'])) ?></b><br>
          <a class="u" href="<?= h($r['url']) ?>" target="_blank" rel="noopener noreferrer"><?= h($r['url']) ?></a>
        </td>
        <td class="tit"><a href="scheda.php?s=<?= h($short) ?>"><?= h(($r['title'] ?? '') ?: 'Scheda') ?></a>
          <?php if (($es = cerca_estratto($r['estratto'] ?? '')) !== ''): ?><span class="estr"><?= $es ?></span><?php endif; ?>
          <?php if (!empty($r['tags'])): ?><span class="chips"><?php foreach (explode(',', $r['tags']) as $t): ?><a class="chip et" href="<?= h(etichetta_url($t)) ?>"><?= h($t) ?></a><?php endforeach; ?></span><?php endif; ?></td>
        <td class="nowrap col-sec"><?= h(human_size((int)($r['size_bytes'] ?? 0))) ?></td>
        <td class="nowrap col-sec"><?= h((string)($r['http_status'] ?? '')) ?></td>
        <td class="nowrap"><?= status_stamp($st, $r['quality'] ?? null) ?>
          <?php if (in_array($st, ['pending', 'running'], true)) echo vivo_html($r); ?>
          <?php if (!empty($r['status_msg'])): ?><br><span class="u" style="color:var(--fog)"><?= h($r['status_msg']) ?></span><?php endif; ?>
        </td>
        <td class="dl">
          <a href="<?= $base ?>/" target="_blank" rel="noopener">archivio</a><br>
          <?php if ($isSite): ?>
          <a href="<?= $base ?>/warc/<?= h(rawurlencode($short)) ?>.warc.gz" target="_blank" rel="noopener">warc</a><br>
          <a href="sites.php?site=<?= h(rawurlencode($short)) ?>">dettaglio</a>
          <?php elseif ($isWiki): ?>
          <a href="<?= $base ?>/bundle.zip" target="_blank" rel="noopener">zip</a>
          <?php if (isset($wikiOf[$short])): ?><br><a href="wiki.php?page=<?= $wikiOf[$short] ?>">dossier</a><?php endif; ?>
          <?php else: ?>
          <a href="<?= $base ?>/shot.png" target="_blank" rel="noopener">png</a> ·
          <a href="<?= $base ?>/page.pdf" target="_blank" rel="noopener">pdf</a><br>
          <a href="<?= $base ?>/text.txt" target="_blank" rel="noopener">txt</a> ·
          <a href="<?= $base ?>/bundle.zip" target="_blank" rel="noopener">zip</a>
          <?php endif; ?>
          <?php if (!empty($r['verify_code'])): ?><br><a href="<?= $base ?>/verbale.pdf" target="_blank" rel="noopener">verbale</a> ·
          <a href="verifica.php?c=<?= h($r['verify_code']) ?>" target="_blank" rel="noopener">verifica</a><?php endif; ?>
        </td>
        <td class="nowrap">
          <?php if (!$isWiki && ($r['kind'] ?? 'page') !== 'vista'): ?>
          <form action="resnap.php" method="post" style="display:inline"
                onsubmit="return confirm('Ri-catturare ora?')">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="short" value="<?= h($short) ?>">
            <button type="submit">Ri-cattura</button>
          </form>
          <?php endif; ?>
          <form action="delete.php" method="post" style="display:inline"
                onsubmit="return confirm('Eliminare <?= h($short) ?>?')">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="short" value="<?= h($short) ?>">
            <button type="submit" class="danger">Elimina</button>
          </form>
        </td>
      </tr>
    <?php $n--; endforeach; ?>
    </tbody>
  </table>
  </div>
<?php endif; ?>

<?php if ($pages > 1): ?>
  <nav class="pager">
    <?php if ($page > 1): ?><a href="<?= h($mkurl(['page' => $page - 1])) ?>">‹ prec</a><?php endif; ?>
    <span class="cur"><?= $page ?> / <?= $pages ?></span>
    <?php if ($page < $pages): ?><a href="<?= h($mkurl(['page' => $page + 1])) ?>">succ ›</a><?php endif; ?>
  </nav>
<?php endif; ?>

</div>

<script src="/snapper/assets/dalvivo.js"></script>
<script>
// filtro rapido lato client (nasconde righe/fotogrammi non corrispondenti)
(function () {
  const flt = document.getElementById('flt');
  flt.addEventListener('input', function (e) {
    const q = e.target.value.toLowerCase();
    document.querySelectorAll('#grid [data-text]').forEach(function (el) {
      el.style.display = el.dataset.text.toLowerCase().includes(q) ? '' : 'none';
    });
  });
})();
</script>
<?php
layout_foot();
