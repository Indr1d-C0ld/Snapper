#!/usr/bin/env bash
# Installa una versione precedente in un contenitore usa e getta e prova aggiorna.sh.
#   prova-aggiornamento.sh [commit di partenza]
# SOLO per la CI: scrive in /var/www, /srv ed /etc.
set -Eeuo pipefail
[ -f /.dockerenv ] || { echo "solo dentro un contenitore"; exit 2; }
trap 'echo "FALLITO alla riga $LINENO"; journalctl -u "snapper-browser@*" -n 40 --no-pager || true' ERR
PRIMA="${1:-4665eeb}"
APP=/var/www/html/snapper
export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0='*'
cd /repo

mkdir -p "$APP" /srv/snapshots /var/www/html/archives /root/vecchio
git archive "$PRIMA" app deploy | tar -x -C /root/vecchio
cp -r /root/vecchio/app/. "$APP/"
mv "$APP/config.sample.php" "$APP/config.php"
sqlite3 /srv/snapshots/snapper.db "
  CREATE TABLE snapshots(id INTEGER PRIMARY KEY, short TEXT UNIQUE NOT NULL, url TEXT NOT NULL, title TEXT,
    ts DATETIME DEFAULT CURRENT_TIMESTAMP, status TEXT DEFAULT 'pending', size_bytes INTEGER DEFAULT 0, status_msg TEXT);
  CREATE VIRTUAL TABLE snapshots_fts USING fts5(short UNINDEXED, title, url, body, tokenize='porter');
  INSERT INTO snapshots(short,url,status) VALUES('vecchia','https://example.org/','ready'),('incoda1','https://example.org/','pending');
  INSERT INTO snapshots_fts VALUES('vecchia','Titolo','https://example.org/','Le guerre in città');"
touch /srv/snapshots/.queue.lock
chown -R www-data:www-data "$APP" /srv/snapshots /var/www/html/archives
runuser -u www-data -- php "$APP/migrate.php" >/dev/null
cp deploy/apache-archives.conf.sample /etc/apache2/conf-available/snapper-archives.conf
a2enmod -q headers; a2enconf -q snapper-archives; systemctl restart apache2
# la versione di partenza puo' avere gia' il browser isolato: va ritrovato attivo
ISOLATO=0
if [ -f /root/vecchio/deploy/install-browser.sh ]; then bash /root/vecchio/deploy/install-browser.sh; ISOLATO=1; fi

vecchio(){
  local s=0
  if systemctl is-active --quiet snapper-browser.socket; then s=1; fi
  [ "$s" = "$ISOLATO" ] && diff -r -x config.php -x config.sample.php -x __pycache__ /root/vecchio/app "$APP"
}
nuovo(){ systemctl is-active --quiet snapper-browser.socket && diff -r -x config.php -x config.sample.php -x __pycache__ /repo/app "$APP"; }
righe(){ sqlite3 /srv/snapshots/snapper.db "SELECT short,status FROM snapshots ORDER BY id"; }
bash deploy/pacchetto.sh "$PRIMA" /root/pacchetto
A=/root/pacchetto/deploy/aggiorna.sh
R="$(righe)"; C="$(sha256sum "$APP/config.php")"
schema(){ sqlite3 /srv/snapshots/snapper.db .schema | sha256sum; }
SC="$(schema)"

echo "=== una modifica a mano ferma tutto"
echo '// a mano' >> "$APP/pin.php"
if bash "$A"; then exit 1; fi
cp /root/vecchio/app/pin.php "$APP/pin.php"; chown www-data: "$APP/pin.php"
vecchio

echo "=== --prova non cambia nulla"
bash "$A" --prova
vecchio
[ "$(schema)" = "$SC" ]

echo "=== una cattura in corso ferma l'aggiornamento"
runuser -u www-data -- bash -c "exec -a '$APP/worker.sh' sleep 300" & sleep 1
if bash "$A"; then exit 1; fi
pkill -u www-data sleep; vecchio

echo "=== un guasto a meta' rimette il codice di prima"
if SNAPPER_PROVA_GUASTO=1 bash "$A"; then exit 1; fi
vecchio

echo "=== aggiornamento"
bash "$A"
nuovo

echo "=== ritorno indietro, poi di nuovo avanti"
bash "$A" --torna-indietro
vecchio
bash "$A"
nuovo

[ "$(righe)" = "$R" ]
# l'indice ricostruito conserva il testo e trova accenti e plurali
cerca(){ runuser -u www-data -- php -r 'require $argv[1]."/config.php"; require $argv[1]."/cercalib.php"; echo cerca_prove(db(), $argv[2], "", 9)["total"];' "$APP" "$1"; }
[ "$(cerca 'citta guerra')" = 1 ] && [ "$(cerca zibaldone)" = 0 ]
[ "$(sqlite3 /srv/snapshots/snapper.db 'SELECT count(*) FROM snapshots_fts')" = 1 ]
[ "$(sha256sum "$APP/config.php")" = "$C" ]
[ -z "$(find /var/tmp -maxdepth 1 -name 'snapper-aggiorna.*')" ]
[ "$(stat -c %a /var/backups/snapper-aggiornamenti)" = 700 ]
echo "TUTTO A POSTO"
