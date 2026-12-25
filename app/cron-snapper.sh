#!/usr/bin/env bash
# Cron di Snapper: svuota la coda e accoda le ri-catture programmate (watches).
# Esempio crontab (utente www-data):
#   */5 * * * * /var/www/html/snapper/cron-snapper.sh >> /srv/snapshots/cron.log 2>&1
set -Eeuo pipefail

# cron esegue con PATH=/usr/bin:/bin: senza questa riga gli strumenti
# installati in /usr/local/bin (es. ots) risultano "non installati".
export PATH="/usr/local/bin:/usr/bin:/bin:/usr/local/sbin:/usr/sbin:/sbin"
# shellcheck source=app/percorsi.sh
. "$(dirname "$(readlink -f "$0")")/percorsi.sh"

# 1) ricatture programmate: per ogni watch scaduto, clona come nuova versione "pending"
"$PHP" -r '
require "'"$APPDIR"'/config.php";
require "'"$APPDIR"'/lib.php";
$pdo = db();
$due = $pdo->query("
  SELECT * FROM watches
  WHERE enabled=1
    AND (last_run IS NULL OR strftime(\"%s\",\"now\") - strftime(\"%s\",last_run) >= every_hours*3600)
")->fetchAll();
foreach ($due as $w) {
  [$ok,,] = validate_public_url($w["url"]);
  if (!$ok) { fwrite(STDERR, "watch {$w[id]} scartato: url non pubblico\n"); continue; }
  $new = safe_short(7);
  $parent = null;
  if ($w["last_short"]) {
    $r = $pdo->prepare("SELECT COALESCE(parent_short, short) p FROM snapshots WHERE short=?");
    $r->execute([$w["last_short"]]);
    $parent = ($r->fetch()["p"] ?? null) ?: $w["last_short"];
  }
  $pdo->prepare("INSERT INTO snapshots(short,url,title,status,parent_short,source,tags) VALUES(?,?,?,?,?,?,?)")
      ->execute([$new, $w["url"], $w["title"], "pending", $parent, "watch", chain_tags($parent)]);
  $pdo->prepare("UPDATE watches SET last_run=CURRENT_TIMESTAMP, last_short=? WHERE id=?")
      ->execute([$new, $w["id"]]);
  echo "watch {$w[id]} -> $new\n";
}
'

# 1b) voci di Wikipedia sorvegliate (accoda le revisioni nuove)
[ -f "$APPDIR/wiki-watch.php" ] && "$PHP" "$APPDIR/wiki-watch.php" || true
# 1c) siti sorvegliati (riaccoda il download con le stesse opzioni)
[ -f "$APPDIR/site-watch.php" ] && "$PHP" "$APPDIR/site-watch.php" || true

# 2) svuota la coda rispettando MAX_CONCURRENCY
"$PHP" "$APPDIR/drain.php"

# 3) recupero worker "morti": avviati (started_at, non richiesti) da oltre 30 min -> error
"$PHP" -r '
require "'"$APPDIR"'/config.php";
$pdo = db();
$stale = $pdo->query("SELECT short FROM snapshots WHERE status=\"running\" AND kind <> \"site\"
  AND strftime(\"%s\",\"now\") - strftime(\"%s\",COALESCE(started_at,ts)) > 1800")->fetchAll();
// i siti possono durare ore: sono "morti" solo se non aggiornano più
// l avanzamento da 20 minuti (o non l hanno mai scritto dopo 30)
foreach ($pdo->query("SELECT short, COALESCE(started_at,ts) ts FROM snapshots WHERE status=\"running\" AND kind = \"site\"")->fetchAll() as $s) {
  $p = DATA_DIR . "/" . $s["short"] . "/.progress.json";
  $age = is_file($p) ? time() - filemtime($p) : time() - strtotime($s["ts"] . " UTC");
  if ($age > (is_file($p) ? 1200 : 1800)) $stale[] = $s;
}
foreach ($stale as $s) {
  $pdo->prepare("UPDATE snapshots SET status=\"error\", status_msg=\"worker interrotto (timeout)\", done_at=CURRENT_TIMESTAMP WHERE short=?")
      ->execute([$s["short"]]);
  echo "stale {$s[short]} -> error\n";
}
'
