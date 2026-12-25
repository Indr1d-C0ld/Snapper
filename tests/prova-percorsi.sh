#!/usr/bin/env bash
# Installa Snapper seguendo il README, ma con cartelle e indirizzi tutti diversi da quelli
# predefiniti; poi cattura, controlla le pagine e aggiorna.
# SOLO per la CI, in un contenitore usa e getta: scrive in /opt, /dati, /etc.
set -Eeuo pipefail
[ -f /.dockerenv ] || { echo "solo dentro un contenitore"; exit 2; }
trap 'echo "FALLITO alla riga $LINENO"; tail -n 30 /dati/prove/worker.log || true; journalctl -u "snapper-browser@*" -n 40 --no-pager || true' ERR
export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0='*'
cd /repo
APP=/opt/snapper DATA=/dati/prove ARCH=/dati/copie U=http://127.0.0.1
www(){ runuser -u www-data -- "$@"; }
codice(){ curl -s -o /dev/null -w '%{http_code}' "$U$1"; }

install -d -o www-data -g www-data "$APP" "$DATA" "$ARCH"
cp -r app/. "$APP/"
sed -e "s#'/srv/snapshots'#'$DATA'#" -e "s#'/var/www/html/archives'#'$ARCH'#" -e "s#= '/snapper'#= '/prove'#" \
    -e "s#= '/archives'#= '/copie'#" -e 's#^// const HSTS_MAX_AGE.*#const HSTS_MAX_AGE = 300;#' app/config.sample.php > "$APP/config.php"
install -d -o root -g www-data -m 750 /etc/snapper
php -r 'echo "<?php return ", var_export(["user" => "prova", "hash" => password_hash("prova-locale", PASSWORD_BCRYPT)], true), ";";' > /etc/snapper/auth.php
www php "$APP/migrate.php" >/dev/null
sed -e "s#^Define SNAPPER_APP .*#Define SNAPPER_APP $APP#" -e "s#^Define SNAPPER_ARCH .*#Define SNAPPER_ARCH $ARCH#" \
    -e 's#^\# Alias /snapper #Alias /prove #' -e 's#^\# Alias /archives #Alias /copie #' \
    deploy/apache-archives.conf.sample > /etc/apache2/conf-available/snapper-archives.conf
a2enmod -q headers; a2enconf -q snapper-archives; systemctl restart apache2
bash "$APP/snapper-perms.sh" --fix >/dev/null
[ ! -e /srv/snapshots ] && [ ! -e /var/www/html/archives ]

echo "=== browser isolato"
SNAPPER_APP="$APP" bash deploy/install-browser.sh
grep -q "InaccessiblePaths=-$DATA" /etc/systemd/system/snapper-browser@.service

echo "=== cattura dalla coda, con i soli valori di config.php"
www sqlite3 "$DATA/snapper.db" "INSERT INTO snapshots(short,url,status) VALUES('altrove','https://example.com/','pending')"
www bash "$APP/cron-snapper.sh"
for _ in $(seq 120); do
  S="$(sqlite3 "$DATA/snapper.db" "SELECT status FROM snapshots WHERE short='altrove'")"
  [ "$S" = ready ] || [ "$S" = error ] && break
  sleep 1
done
[ "$S" = ready ]
grep -q 'servizio isolato' "$DATA/worker.log"

echo "=== pagine"
[ "$(codice /prove/)" = 302 ] && [ "$(codice /prove/login.php)" = 200 ] && [ "$(codice /copie/altrove/)" = 200 ]
[ "$(codice /prove/config.php)" = 403 ] && [ "$(codice /prove/nucleo.php)" = 403 ] && [ "$(codice /prove/percorsi.sh)" = 403 ]
[ "$(codice /snapper/login.php)" = 404 ]
J=/tmp/biscotti
C="$(curl -s -c "$J" "$U/prove/login.php" | grep -oP 'name="csrf" value="\K[0-9a-f]+')"
curl -s -o /dev/null -b "$J" -c "$J" --data-urlencode "csrf=$C" -d 'u=prova&p=prova-locale' "$U/prove/login.php"
curl -s -b "$J" "$U/prove/scheda.php?s=altrove" > /tmp/scheda.html
grep -q '/copie/altrove/shot.png' /tmp/scheda.html
grep -q '/prove/assets/comune.js' /tmp/scheda.html
if grep -qE '"/(snapper|archives)/' /tmp/scheda.html; then exit 1; fi
curl -sI "$U/prove/login.php" > /tmp/testa
grep -qi "^content-security-policy: default-src 'none'" /tmp/testa
if grep -qi '^strict-transport' /tmp/testa; then exit 1; fi        # HSTS solo su HTTPS

echo "=== backup e aggiornamento"
bash "$APP/backup.sh"
[ -n "$(find "$DATA/backups" -name 'snapper-app-*.tar.gz')" ]
bash deploy/pacchetto.sh HEAD /root/pacchetto
SNAPPER_APP="$APP" bash /root/pacchetto/deploy/aggiorna.sh
SNAPPER_APP="$APP" bash /root/pacchetto/deploy/aggiorna.sh --torna-indietro
[ "$(codice /prove/login.php)" = 200 ]
echo "TUTTO A POSTO"
