<?php
declare(strict_types=1);

/* Estensione per il browser: collega, elenca e scollega i browser. */

require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require_login();

$pdo = db();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $a = (string)($_POST['a'] ?? '');
    if ($a === 'collega') {
        $nome = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower((string)($_POST['nome'] ?? ''))), '-');
        $nome = substr($nome, 0, 30);
        $s = $pdo->prepare('SELECT revoked, scopes FROM api_tokens WHERE name=?');
        $s->execute([$nome]);
        $x = $s->fetch();
        $s->closeCursor();
        if (strlen($nome) < 2) {
            $_SESSION['flash'] = 'Scrivi un nome di almeno due lettere, per esempio «firefox casa».';
        } elseif ($x && ($x['revoked'] === null || $x['scopes'] !== 'browser')) {
            $_SESSION['flash'] = "Il nome «{$nome}» è già in uso.";
        } else {
            $t = 'snp_' . bin2hex(random_bytes(32));
            if ($x) {
                $pdo->prepare('UPDATE api_tokens SET token_hash=?, revoked=NULL, created=CURRENT_TIMESTAMP, last_used=NULL, uses=0 WHERE name=?')
                    ->execute([hash('sha256', $t), $nome]);
            } else {
                $pdo->prepare("INSERT INTO api_tokens(name, token_hash, scopes) VALUES(?,?,'browser')")->execute([$nome, hash('sha256', $t)]);
            }
            audit('ESTENSIONE collegata ip=' . client_ip() . " token=$nome");
            $_SESSION['collegamento'] = $t;                     // si mostra una volta sola
        }
    } elseif ($a === 'scollega') {
        $s = $pdo->prepare("UPDATE api_tokens SET revoked=CURRENT_TIMESTAMP WHERE id=? AND scopes='browser' AND revoked IS NULL");
        $s->execute([(int)($_POST['id'] ?? 0)]);
        audit('ESTENSIONE scollegata ip=' . client_ip() . ' id=' . (int)($_POST['id'] ?? 0));
        $_SESSION['flash'] = $s->rowCount() ? 'Browser scollegato: da adesso non può più inviare nulla.' : 'Collegamento non trovato.';
    }
    header('Location: /snapper/browser.php');
    exit;
}

$csrf  = csrf_token();
$flash = $_SESSION['flash'] ?? null;
$nuovo = $_SESSION['collegamento'] ?? null;
unset($_SESSION['flash'], $_SESSION['collegamento']);
$righe = $pdo->query("SELECT id, name, created, last_used, uses FROM api_tokens WHERE scopes='browser' AND revoked IS NULL ORDER BY name")->fetchAll();
$https = ($_SERVER['HTTPS'] ?? '') === 'on' || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
$qui   = ($https ? 'https://' : 'http://') . preg_replace('/[^A-Za-z0-9.:\[\]-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));

header('Cache-Control: no-store');
layout_head('Snapper — estensione per il browser');
layout_masthead('browser');
?>
<div class="wrap scheda">
<?php if ($flash): ?><p class="flash"><?= h($flash) ?></p><?php endif; ?>
<?php if ($nuovo): ?>
<div class="panel">
  <h2>Codice di collegamento</h2>
  <p>Copialo nelle opzioni dell'estensione. Si vede solo adesso: se lo perdi, scollega e ricollega il browser.</p>
  <p class="codice"><input id="codice" type="text" readonly value="<?= h("$qui/snapper#$nuovo") ?>" aria-label="Codice di collegamento">
    <button type="button" id="copia">Copia</button></p>
</div>
<?php endif; ?>
<div class="sch-due">
  <div class="panel">
    <h2>Collega un browser</h2>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="a" value="collega">
      <label for="nome">Nome, per riconoscerlo</label>
      <input id="nome" name="nome" type="text" maxlength="30" required placeholder="firefox casa">
      <button type="submit">Crea il codice</button>
      <span class="hint">Un browser collegato può solo aggiungere prove e sapere se un indirizzo è già archiviato. Non può cercare, leggere o cancellare l'archivio.</span>
    </form>
  </div>
  <div class="panel">
    <h2>Browser collegati · <?= count($righe) ?></h2>
    <?php if (!$righe): ?><p class="hint">Nessuno, per ora.</p><?php else: ?>
    <div class="tbl-scroll"><table class="ledger"><thead><tr><th>Nome</th><th>Dal</th><th>Ultimo uso</th><th></th></tr></thead><tbody>
    <?php foreach ($righe as $r): ?>
      <tr><td><b><?= h($r['name']) ?></b></td><td class="nowrap"><?= h(ts_local($r['created'])) ?></td>
        <td class="nowrap"><?= $r['last_used'] ? h(ts_local($r['last_used'])) : 'mai' ?></td>
        <td><form method="post" onsubmit="return confirm('Scollegare <?= h($r['name']) ?>?')">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="a" value="scollega"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
          <button type="submit" class="danger">Scollega</button></form></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
  </div>
</div>
<div class="panel">
  <h2>Come si installa</h2>
  <p>L'estensione è nella cartella <code>estensione/</code> del <a href="https://github.com/Indr1d-C0ld/Snapper" target="_blank" rel="noopener noreferrer">repository di Snapper</a>.</p>
  <ul>
    <li><b>Chrome, Chromium, Edge, Brave</b>: apri <code>chrome://extensions</code>, attiva «Modalità sviluppatore», scegli «Carica estensione non pacchettizzata» e indica la cartella.</li>
    <li><b>Firefox</b>: apri <code>about:debugging#/runtime/this-firefox</code>, scegli «Carica componente aggiuntivo temporaneo» e indica <code>manifest.json</code>. Resta fino alla chiusura di Firefox.</li>
  </ul>
  <h2>Due modi di archiviare</h2>
  <ul>
    <li><b>Dal server</b>: la cattura completa di sempre, con WARC. Il sito vede il server, non te.</li>
    <li><b>Ciò che vedo</b>: la pagina com'è nel tuo browser, anche dopo un accesso o dove i robot sono bloccati. Il server non può confermare che il sito l'abbia davvero inviata: il verbale lo dice. Questi file si aprono solo dopo l'accesso a Snapper.</li>
  </ul>
</div>
</div>
<script>
document.getElementById('copia')?.addEventListener('click', async function () {
  const c = document.getElementById('codice');
  c.select();
  try { await navigator.clipboard.writeText(c.value); this.textContent = 'Copiato'; } catch (e) { document.execCommand('copy'); }
});
</script>
<?php
layout_foot();
