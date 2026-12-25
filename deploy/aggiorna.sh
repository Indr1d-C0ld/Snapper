#!/usr/bin/env bash
# Aggiorna un'installazione di Snapper, con prova generale, backup e ritorno indietro.
#
#   sudo bash deploy/aggiorna.sh                      aggiorna
#   sudo bash deploy/aggiorna.sh --prova              solo la prova generale: non cambia nulla
#   sudo bash deploy/aggiorna.sh --torna-indietro [cartella]
#                                                     rimette il codice di prima (ultimo backup)
#
# La prova generale usa una copia di codice, configurazione e database: se fallisce,
# l'installazione non viene toccata. Se qualcosa va storto dopo, il codice torna da
# solo com'era. Le prove archiviate, config.php e /etc/snapper non vengono modificati.
#
# Percorsi e indirizzo si leggono da config.php. Installazione in un'altra cartella:
#   sudo SNAPPER_APP=/percorso/snapper bash deploy/aggiorna.sh
# Se Snapper non risponde su http://127.0.0.1 (virtual host con nome proprio):
#   sudo SNAPPER_WEB=https://prove.example.org/snapper bash deploy/aggiorna.sh
set -Eeuo pipefail
export PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin" LC_ALL=C.UTF-8
umask 022
PKG="$(cd "$(dirname "$0")/.." && pwd)"
APP="${SNAPPER_APP:-/var/www/html/snapper}"
BACKUPS=/var/backups/snapper-aggiornamenti
MODE="${1:-aggiorna}"
cd /

dico(){ printf '\n>> %s\n' "$*"; }
ok(){   printf '   ok: %s\n' "$*"; }
nota(){ printf '   ATTENZIONE: %s\n' "$*"; }
basta(){ printf '\nERRORE: %s\n' "$*" >&2; exit 1; }
www(){ runuser -u www-data -- "$@"; }

case "$MODE" in aggiorna|--prova|--torna-indietro) ;; *) sed -n '2,18p' "$0"; exit 2 ;; esac
[ "$(id -u)" -eq 0 ] || basta "serve root: sudo bash $0 $*"
[ -f "$APP/config.php" ] || basta "Snapper non risulta installato in $APP: indica la cartella con SNAPPER_APP"
# config.php appartiene all'utente web: lo esegue lui, non root
mapfile -t C < <(www php -r 'require $argv[1]; echo implode("\n", [DATA_DIR, ARCH_DIR, DB_PATH, defined("APP_URL") ? APP_URL : "/snapper"]), "\n";' "$APP/config.php")
DATA="${C[0]:-}" ARCH="${C[1]:-}" DB="${C[2]:-}" WEB="${SNAPPER_WEB:-http://127.0.0.1${C[3]:-}}"
for x in "$APP" "$DATA" "$ARCH" "$DB"; do
  [[ "$x" =~ ^/[A-Za-z0-9._/-]+$ ]] || basta "percorso non utilizzabile in config.php: '$x'"
done
[ -f "$DB" ] || basta "manca il database indicato in config.php: $DB"

W="$(mktemp -d /var/tmp/snapper-aggiorna.XXXXXX)"
chmod 755 "$W"
trap 'rm -rf -- "${W:?}"' EXIT

# ---- blocco: niente catture nuove mentre si cambia il codice -------------------
# E' il lucchetto della coda di Snapper: le richieste restano in attesa e le
# riprende il cron. Una cattura gia' in corso, invece, va lasciata finire.
blocca(){
  exec 9<>"$DATA/.queue.lock"
  flock -w 30 9 || basta "la coda di Snapper e' occupata: riprova fra qualche minuto"
  if pgrep -u www-data -f "$APP/(worker\.sh|wiki-worker\.php|crawl-worker\.php|fullshot\.py|capture\.py)" >/dev/null; then
    basta "c'e' una cattura in corso: riprova quando ha finito (non ho cambiato nulla)"
  fi
}

# sostituzione atomica: chi sta leggendo il file vecchio continua a leggere quello
posa(){ # origine destinazione
  local tmp="$2.nuovo.$$" m=644
  case "$2" in *.sh) m=755 ;; esac
  install -D -o www-data -g www-data -m "$m" "$1" "$tmp"
  mv -f "$tmp" "$2"
}
# toglie un solo file dell'applicazione, indicato con il percorso relativo
togli(){
  case "$1" in ""|/*|*..*|config.php) basta "nome di file non ammesso: $1" ;; esac
  rm -f -- "${APP:?}/${1:?}"
}
elenco(){ ( cd "$1" && find . -type f ! -name config.php ! -name config.sample.php ! -path '*/__pycache__/*' -printf '%P\n' | sort ); }

web(){ # percorso codice-atteso
  local c; c="$(curl -s -o /dev/null -m 20 -w '%{http_code}' "$WEB/$1" || true)"
  [ "$c" = "$2" ] || { echo "   $WEB/$1 risponde $c, atteso: $2"; return 1; }
}
controlla_web(){ web login.php 200 && web index.php 302 && web assets/snapper.css 200; }

# ---- ritorno indietro ----------------------------------------------------------
ripristina(){ # cartella di backup
  local b="$1" t="$W/ripristino" f
  mkdir "$t"
  tar -xzf "$b/app.tar.gz" -C "$t" || return 1
  while IFS= read -r f; do posa "$t/$(basename "$APP")/$f" "$APP/$f" || return 1; done < <(elenco "$t/$(basename "$APP")")
  while IFS= read -r f; do
    # una config.php in forma breve ha bisogno di nucleo.php anche con il codice di prima
    if [ "$f" = nucleo.php ] && grep -q 'nucleo\.php' "$APP/config.php"; then continue; fi
    togli "$f"
  done < "$b/file-aggiunti.txt"
  if [ -d "$b/unita" ]; then                             # il browser isolato c'era gia'
    install -m 644 "$b"/unita/* /etc/systemd/system/
    systemctl daemon-reload
    systemctl restart snapper-browser.socket
  else
    bash "$b/install-browser.sh" --remove >/dev/null
  fi
}
if [ "$MODE" = "--torna-indietro" ]; then
  B="${2:-$(find "$BACKUPS" -mindepth 1 -maxdepth 1 -type d 2>/dev/null | sort | tail -n1)}"
  [ -n "$B" ] && [ -f "$B/app.tar.gz" ] && [ -f "$B/file-aggiunti.txt" ] || basta "nessun backup utilizzabile in $BACKUPS"
  dico "Rimetto il codice salvato in $B"
  blocca
  ripristina "$B" || basta "ripristino incompleto: il codice e' in $B/app.tar.gz"
  sleep 3
  controlla_web || basta "codice ripristinato, ma l'interfaccia non risponde come previsto"
  ok "codice e servizio del browser com'erano prima"
  echo "   Il database resta quello attuale: le colonne nuove non disturbano il codice vecchio"
  echo "   e le catture fatte nel frattempo non vanno perse. La copia di prima e' $B/snapper.db.gz"
  exit 0
fi

# ---- 1) controlli --------------------------------------------------------------
dico "Controlli"
for c in php python3 chromium curl wget zip openssl sqlite3 runuser flock pgrep sha256sum pdftotext; do
  command -v "$c" >/dev/null || basta "manca il comando $c"
done
# si lavora su una copia di root: l'originale sta in una home
mkdir "$W/pkg"
cp -r "$PKG/app" "$PKG/deploy" "$W/pkg/"
chmod -R u=rwX,go=rX "$W/pkg"
if [ -f "$PKG/SHA256SUMS" ]; then
  ( cd "$W/pkg" && sha256sum -c --quiet --strict "$PKG/SHA256SUMS" ) || basta "il pacchetto e' incompleto o alterato"
  [ "$(find "$W/pkg" -type f | wc -l)" -eq "$(wc -l < "$PKG/SHA256SUMS")" ] || basta "il pacchetto contiene file in piu'"
  ok "pacchetto integro"
else
  nota "pacchetto senza SHA256SUMS: integrita' non verificata"
fi
NEW="$W/pkg/app"
if [ -f "$PKG/VERSIONE-PRIMA.sha256" ]; then
  while IFS= read -r f; do
    h="$(sha256sum < "$APP/$f" | cut -d' ' -f1)"
    grep -qxF "$h  $f" "$PKG/VERSIONE-PRIMA.sha256" && continue
    [ -f "$NEW/$f" ] && [ "$h" = "$(sha256sum < "$NEW/$f" | cut -d' ' -f1)" ] && continue
    basta "$APP/$f non e' ne' la versione di prima ne' quella nuova: e' una modifica fatta a mano, che andrebbe persa"
  done < <(elenco "$APP")
  ok "nessuna modifica locale nel codice installato"
fi
for f in "$NEW"/*.php; do php -l "$f" >/dev/null || basta "sintassi di $f"; done
for f in "$NEW"/*.sh "$W"/pkg/deploy/*.sh; do bash -n "$f" || basta "sintassi di $f"; done
[ "$(df -Pk "$DATA" | awk 'NR==2{print $4}')" -gt 1048576 ] || basta "meno di 1 GB libero"
controlla_web || basta "l'interfaccia non risponde gia' adesso: prima va sistemata quella"
ok "strumenti, spazio e interfaccia a posto"

# ---- 2) prova generale su una copia --------------------------------------------
dico "Prova generale su una copia (non tocca l'installazione)"
P="$W/prova"
mkdir -p "$P/dati" "$P/archivi"
chmod 700 "$P"
cp -r "$NEW" "$P/app"
sed -e "s#$ARCH#$P/archivi#g" -e "s#$DATA#$P/dati#g" -e "s#$APP#$P/app#g" "$APP/config.php" > "$P/app/config.php"
sqlite3 "$DB" ".backup '$P/dati/snapper.db'"
# nella copia la coda va svuotata, o la prova avvierebbe catture vere
sqlite3 "$P/dati/snapper.db" "DELETE FROM snapshots WHERE status IN ('pending','running')"
chown -R www-data:www-data "$P"
PDB="$(www php -r 'require $argv[1]; echo DB_PATH,"|",DATA_DIR,"|",ARCH_DIR,"|",QUEUE_LOCK;' "$P/app/config.php")"
[ "$PDB" = "$P/dati/snapper.db|$P/dati|$P/archivi|$P/dati/.queue.lock" ] \
  || basta "config.php compone i percorsi in un modo che non so separare: la prova userebbe i dati veri"
www env SNAPPER_DB="$P/dati/snapper.db" php "$P/app/migrate.php" | sed 's/^/   /'

prova_cattura(){ # codice precedente browser-atteso
  local s="$1" prev="$2" atteso="$3" d="$P/dati/$1" r ots diff f
  www sqlite3 "$P/dati/snapper.db" "INSERT INTO snapshots(short,url,status,parent_short) VALUES('$s','https://example.com/','running',NULLIF('$prev',''))"
  : > "$P/dati/worker.log"
  chown www-data:www-data "$P/dati/worker.log"
  www env SNAPPER_DATA="$P/dati" SNAPPER_ARCH="$P/archivi" SNAPPER_APP="$P/app" \
    bash "$P/app/worker.sh" "$s" https://example.com/ >/dev/null 2>&1 9>&- || true
  r="$(www sqlite3 "$P/dati/snapper.db" "SELECT status||'|'||COALESCE(quality,'')||'|'||COALESCE(http_status,'')||'|'||COALESCE(ots_status,'')||'|'||COALESCE(diff_pct,'') FROM snapshots WHERE short='$s'")"
  if [[ "$r" != "ready|ok|200|"* ]] || ! grep -q "$atteso" "$P/dati/worker.log"; then
    echo "   esito: $r"
    tail -n 25 "$P/dati/worker.log" | sed 's/^/   | /'
    return 1
  fi
  for f in shot.png page.pdf text.txt dom.html page.singlefile.html capture.json bundle.zip verbale.pdf "warc/$s.warc.gz" site/index.html; do
    [ -s "$d/$f" ] || { echo "   manca $f"; return 1; }
  done
  ( cd "$d" && sha256sum -c --quiet SHA256SUMS ) || return 1
  if grep -q 'monolith fallito' "$P/dati/worker.log"; then nota "monolith non ha funzionato: usato il DOM"; fi
  IFS='|' read -r _ _ _ ots diff <<<"$r"
  if [ "$ots" != stamped ] || [ ! -s "$d/SHA256SUMS.ots" ]; then nota "marca OpenTimestamps non ottenuta (ots assente o calendari irraggiungibili)"; fi
  if [ ! -s "$d/SHA256SUMS.tsr" ]; then nota "marca RFC 3161 non ottenuta (autorita' di marcatura irraggiungibili)"; fi
  www env SNAPPER_DATA="$P/dati" php "$P/app/prova.php" controlla "$s" >/dev/null || { echo "   la prova non supera il controllo"; return 1; }
  if [ -n "$prev" ] && [ -z "$diff" ]; then nota "confronto visivo non calcolato (ImageMagick assente?)"; fi
  return 0
}
prova_cattura prova01 "" 'capture: browser' || basta "prova generale fallita: l'installazione non e' stata toccata"
ok "cattura completa: immagine, PDF, testo, WARC, copia statica, manifesto, verbale, ZIP"
if [ "$MODE" = "--prova" ]; then
  dico "Prova riuscita, nulla e' cambiato. Per aggiornare: sudo bash $0"
  exit 0
fi

# ---- 3) backup -----------------------------------------------------------------
dico "Backup"
blocca
B="$BACKUPS/$(date +%Y%m%d-%H%M%S)"
install -d -m 700 "$BACKUPS" "$B"
tar -czf "$B/app.tar.gz" -C "$(dirname "$APP")" "$(basename "$APP")"
sqlite3 "$DB" ".backup '$B/snapper.db'"
[ "$(sqlite3 "$B/snapper.db" 'PRAGMA quick_check')" = ok ] || basta "la copia del database non e' integra (non ho cambiato nulla)"
gzip "$B/snapper.db"
comm -13 <(elenco "$APP") <(elenco "$NEW") > "$B/file-aggiunti.txt"
cp "$W/pkg/deploy/install-browser.sh" "$B/"
if [ -f /etc/systemd/system/snapper-browser.socket ]; then
  mkdir "$B/unita"
  cp /etc/systemd/system/snapper-browser.socket /etc/systemd/system/snapper-browser@.service "$B/unita/"
fi
ok "codice e database in $B"

# ---- 4) aggiornamento ----------------------------------------------------------
annulla(){
  trap - ERR INT TERM HUP
  printf '\nQualcosa non va: rimetto il codice di prima.\n' >&2
  if ripristina "$B" && sleep 3 && controlla_web; then
    echo "Codice di prima al suo posto." >&2
  else
    echo "RIPRISTINO INCOMPLETO: il codice di prima e' in $B/app.tar.gz" >&2
  fi
  exit 1
}
dico "Aggiornamento"
trap annulla ERR INT TERM HUP
www env SNAPPER_DB="$DB" php "$NEW/migrate.php" | sed 's/^/   /'              # prima lo schema, poi il codice
while IFS= read -r f; do posa "$NEW/$f" "$APP/$f"; done < <(elenco "$NEW")
if [ -f "$PKG/VERSIONE-PRIMA.sha256" ]; then             # file che la versione nuova non ha piu'
  while read -r _ f; do
    if [ ! -e "$NEW/$f" ]; then togli "$f"; fi
  done < "$PKG/VERSIONE-PRIMA.sha256"
fi
sleep 3                                                  # opcache rilegge i file ogni 2 s
controlla_web
web verifica.php 200
web prova.php 403
web nucleo.php 403
web wacz.php 302
web vista.php/x/shot.png 302
web ricevi.php 405
web capture.py 403 || nota "Apache serve i file .py: vedi deploy/apache-archives.conf.sample"
[ "${SNAPPER_PROVA_GUASTO:-}" != 1 ]                     # solo per i test del ripristino
ok "codice nuovo installato, interfaccia attiva"

# ---- 5) browser isolato --------------------------------------------------------
dico "Browser isolato"
ISOLATO=1
if SNAPPER_APP="$APP" bash "$W/pkg/deploy/install-browser.sh" 9>&-; then
  prova_cattura prova02 prova01 'servizio isolato'
  ok "cattura completa attraverso il servizio isolato"
else
  ISOLATO=0
  nota "servizio non attivo: Snapper usa il browser locale, comunque con la sandbox"
fi
trap - ERR INT TERM HUP

if [ "$ISOLATO" = 1 ]; then dico "FATTO. Snapper e' aggiornato e il browser gira isolato."
else dico "Snapper e' aggiornato, ma SENZA browser isolato."; fi
echo "   Backup:            $B"
SENZA="$(sqlite3 "$DB" "SELECT COUNT(*) FROM snapshots WHERE status='ready' AND sealed_at IS NULL AND manifest_sha IS NULL")"
if [ "$SENZA" -gt 0 ]; then
  echo "   Prove di prima:    $SENZA. Sigillo e verbale: sudo -u www-data php $APP/prova.php sigilla --tutte"
fi
echo "   Tornare indietro:  sudo bash $PKG/deploy/aggiorna.sh --torna-indietro"
[ "$ISOLATO" = 1 ] || exit 3
