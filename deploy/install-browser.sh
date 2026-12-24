#!/usr/bin/env bash
# Installa il browser di cattura isolato di Snapper e lo collauda.
#   sudo bash deploy/install-browser.sh            installa
#   sudo bash deploy/install-browser.sh --remove   toglie (Snapper torna al browser locale)
set -Eeuo pipefail
[ "$(id -u)" -eq 0 ] || { echo "Esegui come root: sudo bash $0"; exit 1; }
HERE="$(cd "$(dirname "$0")" && pwd)"
APP=/var/www/html/snapper
UNITS=/etc/systemd/system

remove(){
  systemctl disable --now snapper-browser.socket 2>/dev/null || true
  rm -f "$UNITS/snapper-browser.socket" "$UNITS/snapper-browser@.service" \
        /etc/tmpfiles.d/snapper-proxy.conf /run/snapper-browser.sock
  rm -rf /run/snapper-proxy
  systemctl daemon-reload
}
if [ "${1:-}" = "--remove" ]; then remove; echo "Servizio rimosso."; exit 0; fi

[ -f "$APP/capture.py" ] || { echo "Manca $APP/capture.py: aggiorna prima l'applicazione."; exit 1; }
command -v chromium >/dev/null || { echo "Chromium assente."; exit 1; }

install -m 644 "$HERE/snapper-browser.socket" "$HERE/snapper-browser@.service" "$UNITS/"
echo 'd /run/snapper-proxy 0711 www-data www-data -' > /etc/tmpfiles.d/snapper-proxy.conf
systemd-tmpfiles --create /etc/tmpfiles.d/snapper-proxy.conf
systemctl daemon-reload
systemctl enable --quiet snapper-browser.socket
systemctl restart snapper-browser.socket

echo ">> collaudo: una pagina vera attraverso proxy e servizio, come www-data"
T="$(sudo -u www-data mktemp -d)"
if sudo -u www-data bash -s "$APP" "$T" <<'TEST'
set -Eeuo pipefail
APP="$1"; T="$2"; S="/run/snapper-proxy/collaudo-$$.sock"
coproc PXY { SNAPPER_PROXY_UNIX="$S" exec python3 "$APP/egress-proxy.py" '[]' 2>"$T/proxy.log"; }
read -r -t 10 -u "${PXY[0]}" _
python3 "$APP/capture.py" run "$T" https://example.com/ --proxy-socket "$S" --service /run/snapper-browser.sock 2>"$T/esito.log" || true
kill "$PXY_PID" 2>/dev/null || true
rm -f "$S"
grep -q 'servizio isolato' "$T/esito.log" && grep -q '"qualita": "ok"' "$T/capture.json"
TEST
then
  rm -rf "$T"
  echo "OK: il browser gira isolato (rete, dati e segreti fuori portata)."
else
  echo "COLLAUDO FALLITO, tolgo il servizio (Snapper continua con il browser locale):"
  cat "$T/esito.log" 2>/dev/null || true
  journalctl -u 'snapper-browser@*' -n 25 --no-pager || true
  rm -rf "$T"
  remove
  exit 1
fi
