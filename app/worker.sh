#!/usr/bin/env bash
# /var/www/html/snapper/worker.sh
# Cattura: mirror statico + HTML self-contained (monolith) + PNG piena pagina + PDF
# + TXT (+ OCR fallback) + diff visivo + ZIP + SHA256SUMS (+ OpenTimestamps). FTS via PHP.

set -Eeuo pipefail
export LANG=C LC_ALL=C

SHORT="${1:?short mancante}"
URL="${2:?url mancante}"

# Lo short viene sempre da safe_short(), ma finisce in percorsi che poi
# vengono rimossi: validarlo qui costa nulla e chiude la strada a un
# "../.." che arrivasse un domani da un punto d'ingresso nuovo.
case "$SHORT" in
  *[!A-Za-z0-9]*|"") echo "short non valido: $SHORT" >&2; exit 2 ;;
esac

ROOT="/srv/snapshots/${SHORT}"
ARCH="/var/www/html/archives"
LOG="/srv/snapshots/worker.log"
APPDIR="/var/www/html/snapper"
DBHELP="$APPDIR/worker-db.php"
PHP="$(command -v php || echo /usr/bin/php)"

# HOME dedicata: evita errori .pki/nssdb e sporca-cache di Chromium
export HOME="$ROOT/.home"
export XDG_CACHE_HOME="$ROOT/.home/.cache"
export XDG_CONFIG_HOME="$ROOT/.home/.config"

WGET="$(command -v wget || true)"
CURL="$(command -v curl || true)"
CHROME="$(command -v chromium || command -v chromium-browser || true)"
W3M="$(command -v w3m || true)"
ZIP="$(command -v zip || true)"
MONOLITH="$(command -v monolith || true)"
OTS="$(command -v ots || true)"
TIMEOUT="$(command -v timeout || true)"
SHA="$(command -v sha256sum || true)"

UA="Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/150 Safari/537.36"
HDR_ACCEPT="text/html,application/xhtml+xml;q=0.9,*/*;q=0.8"
HDR_LANG="it-IT,it;q=0.9,en;q=0.8"

START_TS=$(date +%s%3N)
log(){ printf '[%(%F %T)T] %s\n' -1 "$*" >>"$LOG"; }

fail(){
  local msg="$1"
  log "ERROR $SHORT :: $msg"
  "$PHP" -r 'echo json_encode(["msg"=>$argv[1]]);' "$msg" | "$PHP" "$DBHELP" error "$SHORT" || true
  "$PHP" "$APPDIR/drain.php" >>"$LOG" 2>&1 || true
  exit 1
}
trap 'fail "errore imprevisto alla riga $LINENO"' ERR

# Il profilo Chromium per-cattura pesa ~5 MB e non serve piu' a nulla una volta
# prodotti gli artefatti. Senza questa pulizia resterebbe su disco per sempre,
# ed essendo escluso da size_bytes, dallo ZIP e dai backup la crescita sarebbe
# pure invisibile. Su EXIT, quindi vale anche per i fallimenti.
cleanup_home(){
  [ -n "${PROXY_PID:-}" ] && kill "$PROXY_PID" 2>/dev/null || true
  [ -n "${ROOT:-}" ] && rm -rf "$ROOT/.home" 2>/dev/null || true
}
trap cleanup_home EXIT

# ---- guardia anti-SSRF lato shell -----------------------------------------
host_of_url(){ printf '%s' "$1" | sed -E 's#^[a-zA-Z]+://([^/@]*@)?([^/:?#]+).*#\2#'; }
host_is_private(){
  local h="$1" ip
  while read -r ip _; do
    case "$ip" in
      10.*|127.*|0.*|169.254.*|192.168.*|::1|fe80:*|fc[0-9a-f][0-9a-f]:*|fd[0-9a-f][0-9a-f]:*) return 0 ;;
      172.1[6-9].*|172.2[0-9].*|172.3[0-1].*) return 0 ;;
    esac
  done < <(getent ahosts "$h" 2>/dev/null || true)
  return 1
}
host_resolves(){ getent ahosts "$1" >/dev/null 2>&1; }
URL_HOST="$(host_of_url "$URL")"
[ -z "$URL_HOST" ] && fail "URL senza host riconoscibile"
# La risolvibilita' va verificata davvero: senza questo controllo un dominio
# inesistente supera la guardia e piu' avanti finiamo per archiviare (e
# marcare temporalmente) la pagina d'errore del browser.
host_resolves "$URL_HOST" || fail "host non risolvibile: $URL_HOST"
host_is_private "$URL_HOST" && fail "host non pubblico: $URL_HOST"

# ---- prove di tipo Wikipedia: le esegue wiki-worker.php ------------------
# Il tipo si legge dal database, non dall'URL: un link a Wikipedia salvato
# dal modulo normale resta una cattura di pagina come le altre.
KIND="$(printf '{}' | "$PHP" "$DBHELP" get "$SHORT" 2>/dev/null \
  | "$PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);echo $j["kind"]??"";' || true)"
if [ "$KIND" = "wiki" ] || [ "$KIND" = "wikiexport" ]; then
  trap - ERR EXIT
  log "START $SHORT :: Wikipedia ($URL)"
  exec "$PHP" "$APPDIR/wiki-worker.php" "$SHORT"
fi
if [ "$KIND" = "site" ]; then
  trap - ERR EXIT
  log "START $SHORT :: sito intero ($URL)"
  exec "$PHP" "$APPDIR/crawl-worker.php" capture "$SHORT"
fi

umask 022
mkdir -p "$ROOT/site" "$ROOT/.home/.cache" "$ROOT/.home/.config" "$ARCH" \
  || fail "impossibile creare $ROOT o $ARCH"
log "START $SHORT :: $URL"

# ---- proxy filtrante: tutto il traffico della cattura passa da qui ---------
# Il controllo qui sopra guarda solo l'indirizzo di partenza; redirect, risorse
# della pagina e JavaScript li controlla egress-proxy.py, connessione per
# connessione (stesse regole del crawler dei siti). Se dev'essere attivo e non
# parte, la cattura si ferma: meglio nessuna prova che una prova senza barriera.
PROXY_PID=""; CHR_PROXY=()
USE_PROXY="$("$PHP" -r 'require $argv[1]; echo (defined("WORKER_PROXY") && !WORKER_PROXY) ? 0 : 1;' "$APPDIR/config.php" 2>/dev/null || echo 1)"
if [ "$USE_PROXY" = "1" ]; then
  SELF_IPS="$("$PHP" -r 'require $argv[1]."/config.php"; require $argv[1]."/lib.php"; require $argv[1]."/crawllib.php"; echo json_encode(crawl_self_ips());' "$APPDIR" 2>/dev/null || echo '[]')"
  coproc PXY { exec python3 "$APPDIR/egress-proxy.py" "$SELF_IPS" 2>>"$ROOT/.home/proxy.log"; }
  PROXY_PID="$PXY_PID"
  PROXY_PORT=""
  read -r -t 10 -u "${PXY[0]}" PROXY_PORT || true
  [[ "$PROXY_PORT" =~ ^[0-9]+$ ]] || fail "proxy di sicurezza non avviato: cattura annullata (WORKER_PROXY in config.php)"
  PX="http://127.0.0.1:$PROXY_PORT"
  export http_proxy="$PX" https_proxy="$PX" HTTP_PROXY="$PX" HTTPS_PROXY="$PX" all_proxy="$PX" ALL_PROXY="$PX"
  unset no_proxy NO_PROXY
  # Chromium: proxy esplicito, anche per il loopback, e nessuna risoluzione dei nomi in proprio
  CHR_PROXY=(--proxy-server="$PX" "--proxy-bypass-list=<-loopback>"
             "--host-resolver-rules=MAP * ~NOTFOUND , EXCLUDE 127.0.0.1" --disable-quic --dns-prefetch-disable
             --force-webrtc-ip-handling-policy=disable_non_proxied_udp --webrtc-ip-handling-policy=disable_non_proxied_udp
             --disable-features=DnsOverHttps)
  log "proxy filtrante sulla porta $PROXY_PORT"
fi

# ---- 0) preflight HTTP: stato, url finale, content-type ------------------
HTTP_CODE=""; FINAL_URL=""; CTYPE=""; CAP_WARN=""
if [ -n "$CURL" ]; then
  META="$("$CURL" -sS -A "$UA" -L --max-redirs 5 --connect-timeout 15 --max-time 40 \
        -o /dev/null -w '%{http_code}\t%{url_effective}\t%{content_type}' "$URL" 2>>"$LOG" || true)"
  HTTP_CODE="$(printf '%s' "$META" | cut -f1)"
  FINAL_URL="$(printf '%s' "$META" | cut -f2)"
  CTYPE="$(printf '%s' "$META" | cut -f3)"
  if [ -n "$FINAL_URL" ] && host_is_private "$(host_of_url "$FINAL_URL")"; then
    fail "redirect verso host non pubblico: $(host_of_url "$FINAL_URL")"
  fi
  "$PHP" -r 'echo json_encode(["final_url"=>$argv[1]?:null,"http_status"=>$argv[2]?:null,"content_type"=>$argv[3]?:null]);' \
      "$FINAL_URL" "$HTTP_CODE" "$CTYPE" | "$PHP" "$DBHELP" meta "$SHORT" || true
  log "HTTP $SHORT :: ${HTTP_CODE:-?} ${FINAL_URL:-$URL} ${CTYPE:-?}"

  # Nessuna connessione stabilita (DNS/TCP/TLS falliti): ogni artefatto
  # prodotto da qui in avanti sarebbe la schermata d'errore del browser.
  # Ci fermiamo subito, prima di sprecare wget + due avvii di Chromium.
  case "${HTTP_CODE:-000}" in
    000|0|"") fail "nessuna risposta dal server (connessione o TLS falliti)" ;;
  esac
  if [ "$HTTP_CODE" -ge 400 ] 2>/dev/null; then
    # Una 404/410 e' una prova legittima da archiviare ("a quella data non
    # c'era piu'"), ma va etichettata: resta 'ready' con avviso visibile.
    CAP_WARN="il server ha risposto HTTP ${HTTP_CODE}: la copia potrebbe essere una pagina di errore"
    log "WARN $SHORT :: $CAP_WARN"
  fi
fi

# ---- 1) mirror statico (wget) ------------------------------------------
if [ -n "$WGET" ]; then
  WGET_OPTS=(
    --no-verbose --page-requisites --convert-links --adjust-extension
    --no-parent --execute robots=off --timeout=25 --tries=2 --quota=200m
    --max-redirect=5 --user-agent="$UA"
    --header="Accept: $HDR_ACCEPT" --header="Accept-Language: $HDR_LANG"
    --header="Accept-Encoding: identity" --directory-prefix="$ROOT/site"
  )
  if [ -n "$TIMEOUT" ]; then
    "$TIMEOUT" 300 "$WGET" "${WGET_OPTS[@]}" "$URL" || log "wget parziale, continuo"
  else
    "$WGET" "${WGET_OPTS[@]}" "$URL" || log "wget parziale, continuo"
  fi
else
  log "wget assente, salto mirror"
fi

# ---- 2) entry HTML locale --------------------------------------------
ENTRY="$(find "$ROOT/site" -type f \( -iname '*.html' -o -iname '*.htm' \) | head -n1 || true)"
[ -z "$ENTRY" ] && ENTRY="$(find "$ROOT/site" -type f | head -n1 || true)"
REL=""; [ -n "$ENTRY" ] && REL="${ENTRY#${ROOT}/site/}"

# ---- 3) titolo (rispetta quello manuale nel DB) --------------------
TITLE=""
if [ -n "$ENTRY" ] && [ -s "$ENTRY" ]; then
  TITLE="$(grep -iPo '(?<=<title>).*?(?=</title>)' "$ENTRY" | head -n1 | tr -d '\r' || true)"
fi
CURTITLE="$(printf '{}' | "$PHP" "$DBHELP" get "$SHORT" | "$PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);echo $j["title"]??"";' || true)"
[ -n "$CURTITLE" ] && TITLE="$CURTITLE"
# Il <title> estratto è HTML grezzo: le entità (&#8211;, &amp;, …) vanno
# decodificate qui, perché esc() più sotto le codifica di nuovo e la scheda
# mostrerebbe "&#8211;" alla lettera. Vale anche per un titolo già nel DB
# (resnap di catture vecchie, salvate prima di questa correzione).
if [ -n "$TITLE" ]; then
  TITLE="$("$PHP" -r 'echo html_entity_decode($argv[1], ENT_QUOTES | ENT_HTML5, "UTF-8");' "$TITLE" || printf '%s' "$TITLE")"
fi

# ---- 4) sorgente di rendering -------------------------------------
RENDER_URL=""
if [ -n "$ENTRY" ] && [ -s "$ENTRY" ] && grep -qsiE '<html|<!doctype|<head|<body' "$ENTRY"; then
  RENDER_URL="file://$ENTRY"
fi
[ -z "$RENDER_URL" ] && { RENDER_URL="${FINAL_URL:-$URL}"; log "rendering su URL remoto"; }

# ---- 5) pagina in un solo file: monolith se presente, altrimenti DOM post-JS ----
SF="$ROOT/page.singlefile.html"
if [ -n "$MONOLITH" ]; then
  if [ -n "$TIMEOUT" ]; then
    "$TIMEOUT" 120 "$MONOLITH" -o "$SF" "${FINAL_URL:-$URL}" || log "monolith fallito"
  else
    "$MONOLITH" -o "$SF" "${FINAL_URL:-$URL}" || log "monolith fallito"
  fi
  [ -s "$SF" ] && log "single-file via monolith (self-contained)"
fi
if [ ! -s "$SF" ] && [ -n "$CHROME" ]; then
  DD_OPTS=(--headless --no-sandbox --disable-gpu --disable-dev-shm-usage
           --no-first-run --no-default-browser-check --disable-background-networking
           --disable-component-update --disable-sync --disable-default-apps
           --metrics-recording-only
           --virtual-time-budget=8000 --user-agent="$UA" "--user-data-dir=$ROOT/.home/.chromium" "${CHR_PROXY[@]}")
  if [ -n "$TIMEOUT" ]; then
    "$TIMEOUT" 90 "$CHROME" "${DD_OPTS[@]}" --dump-dom "$RENDER_URL" > "$SF" 2>/dev/null || log "dump-dom fallito"
  else
    "$CHROME" "${DD_OPTS[@]}" --dump-dom "$RENDER_URL" > "$SF" 2>/dev/null || log "dump-dom fallito"
  fi
  if [ -s "$SF" ]; then
    log "single-file via chromium --dump-dom (DOM post-JS, risorse non incorporate)"
  else
    rm -f "$SF"
    log "single-file non disponibile (installa 'monolith' per una copia self-contained)"
  fi
fi

# ---- 6) screenshot piena pagina + PDF (Chromium headless) ------
if [ -n "$CHROME" ]; then
  # I flag --disable-*: un archiviatore non deve contattare i servizi del
  # browser (aggiornamento componenti, sync, GCM). Eliminano connessioni in
  # uscita non richieste e il costo di inizializzazione al primo avvio.
  CHR_OPTS=(--headless --no-sandbox --disable-gpu --disable-dev-shm-usage
            --no-first-run --no-default-browser-check --disable-background-networking
            --disable-component-update --disable-sync --disable-default-apps
            --metrics-recording-only
            --hide-scrollbars --force-color-profile=srgb --window-size=1366,900
            --virtual-time-budget=8000 --run-all-compositor-stages-before-draw
            --user-agent="$UA" "--user-data-dir=$ROOT/.home/.chromium" "${CHR_PROXY[@]}")
  # --screenshot cattura solo la finestra (1366x900): la pagina intera la
  # cattura fullshot.py, che pilota lo stesso Chromium, con le stesse opzioni e
  # lo stesso proxy, sul protocollo DevTools (pipe, nessuna porta aperta):
  # misura l'altezza del documento e la cattura fino a SHOT_MAX_H pixel. Al
  # posto di --virtual-time-budget aspetta il load e la quiete della rete.
  # Se non riesce si ripiega su --screenshot.
  SHOT_MAX_H=15000
  SHOT_OPTS=()
  for o in "${CHR_OPTS[@]}"; do [[ "$o" == --virtual-time-budget=* ]] || SHOT_OPTS+=("$o"); done
  SHOT_OK=0
  if command -v python3 >/dev/null 2>&1 && [ -f "$APPDIR/fullshot.py" ]; then
    if [ -n "$TIMEOUT" ]; then
      "$TIMEOUT" 150 python3 "$APPDIR/fullshot.py" "$ROOT/shot.png" "$RENDER_URL" "$SHOT_MAX_H" "$CHROME" "${SHOT_OPTS[@]}" && SHOT_OK=1
    else
      python3 "$APPDIR/fullshot.py" "$ROOT/shot.png" "$RENDER_URL" "$SHOT_MAX_H" "$CHROME" "${SHOT_OPTS[@]}" && SHOT_OK=1
    fi
    [ "$SHOT_OK" -eq 1 ] || log "screenshot a pagina intera fallito, ripiego sulla sola finestra"
    rm -f "$ROOT/shot.png.tmp"
  fi
  if [ "$SHOT_OK" -eq 0 ]; then
    if [ -n "$TIMEOUT" ]; then
      "$TIMEOUT" 150 "$CHROME" "${CHR_OPTS[@]}" --screenshot="$ROOT/shot.png" "$RENDER_URL" || log "screenshot fallito"
    else
      "$CHROME" "${CHR_OPTS[@]}" --screenshot="$ROOT/shot.png" "$RENDER_URL" || log "screenshot fallito"
    fi
  fi
  if [ -n "$TIMEOUT" ]; then
    "$TIMEOUT" 210 "$CHROME" "${CHR_OPTS[@]}" --no-pdf-header-footer --print-to-pdf="$ROOT/page.pdf" "$RENDER_URL" || log "pdf fallito"
  else
    "$CHROME" "${CHR_OPTS[@]}" --no-pdf-header-footer --print-to-pdf="$ROOT/page.pdf" "$RENDER_URL" || log "pdf fallito"
  fi
else
  log "chromium assente, salto PNG/PDF"
fi

# ---- 7) testo (+ OCR di fallback) -----------------------------
if [ -n "$W3M" ]; then
  if [[ "$RENDER_URL" == file://* ]]; then
    "$W3M" -dump "$RENDER_URL" | head -c 5242880 > "$ROOT/text.txt" || log "dump testo locale fallito"
  else
    "$W3M" -dump "${FINAL_URL:-$URL}" | head -c 5242880 > "$ROOT/text.txt" || log "dump testo remoto fallito"
  fi
fi
if command -v tesseract >/dev/null 2>&1 && [ -s "$ROOT/shot.png" ]; then
  if [ ! -s "$ROOT/text.txt" ] || [ "$(wc -c < "$ROOT/text.txt")" -lt 40 ]; then
    tesseract "$ROOT/shot.png" - -l ita+eng 2>/dev/null | head -c 5242880 > "$ROOT/text.txt" || true
    log "OCR di fallback applicato"
  fi
fi

# ---- 7b) validazione finale degli artefatti ----------------------
# Rete di sicurezza indipendente dal codice HTTP (es. curl assente): sta QUI,
# prima di hash, marca temporale e ZIP, perche' una cattura non valida non
# deve mai ricevere una marca OpenTimestamps.
CAP_OK=0
[ -s "$ROOT/shot.png" ] && CAP_OK=$((CAP_OK + 1))
[ -s "$ROOT/text.txt" ] && [ "$(wc -c < "$ROOT/text.txt")" -ge 32 ] && CAP_OK=$((CAP_OK + 1))
[ -n "$ENTRY" ] && [ -s "$ENTRY" ] && CAP_OK=$((CAP_OK + 1))
[ "$CAP_OK" -eq 0 ] && fail "nessun artefatto utile prodotto (ne' screenshot, ne' testo, ne' copia statica)"

# ---- 8) diff visivo con la versione precedente della stessa catena ----
DIFF_PCT=""
PREV="$("$PHP" -r '
  require "/var/www/html/snapper/config.php";
  $me=$argv[1];
  $r=db()->prepare("SELECT parent_short FROM snapshots WHERE short=?"); $r->execute([$me]);
  $p=$r->fetch(); $parent=($p && $p["parent_short"]) ? $p["parent_short"] : $me;
  $q=db()->prepare("SELECT short FROM snapshots WHERE status=\"ready\" AND short<>? AND (short=? OR parent_short=?) ORDER BY ts DESC LIMIT 1");
  $q->execute([$me,$parent,$parent]);
  $x=$q->fetch(); echo $x ? $x["short"] : "";
' "$SHORT" 2>/dev/null || true)"
if [ -n "$PREV" ] && [ -s "$ROOT/shot.png" ] && [ -s "/srv/snapshots/$PREV/shot.png" ] \
   && command -v compare >/dev/null 2>&1 && command -v convert >/dev/null 2>&1 \
   && command -v identify >/dev/null 2>&1; then
  W=1000; TMP="$ROOT/.home"
  convert "/srv/snapshots/$PREV/shot.png" -resize ${W}x "$TMP/a.png" 2>/dev/null || true
  convert "$ROOT/shot.png"                -resize ${W}x "$TMP/b.png" 2>/dev/null || true
  if [ -s "$TMP/a.png" ] && [ -s "$TMP/b.png" ]; then
    HA=$(identify -format '%h' "$TMP/a.png" 2>/dev/null || echo 0)
    HB=$(identify -format '%h' "$TMP/b.png" 2>/dev/null || echo 0)
    H=$(( HA < HB ? HA : HB ))
    if [ "$H" -gt 0 ]; then
      convert "$TMP/a.png" -crop ${W}x${H}+0+0 +repage "$TMP/a2.png" 2>/dev/null || true
      convert "$TMP/b.png" -crop ${W}x${H}+0+0 +repage "$TMP/b2.png" 2>/dev/null || true
      AE="$(compare -metric AE -fuzz 5% "$TMP/a2.png" "$TMP/b2.png" "$ROOT/diff.png" 2>&1 || true)"
      DIFF_PCT="$("$PHP" -r '
        $tot=max(1,(int)$argv[1]*(int)$argv[2]);
        $ae=(float)preg_replace("/[^0-9.].*$/s","",trim($argv[3]));
        echo round($ae/$tot*100,3);' "$W" "$H" "$AE" 2>/dev/null || echo "")"
      log "DIFF $SHORT vs $PREV :: ${DIFF_PCT:-?}%"
    fi
  fi
  rm -f "$TMP"/a.png "$TMP"/b.png "$TMP"/a2.png "$TMP"/b2.png
fi

# ---- 9) redirect interno all'entry reale ----------------------
if [ -n "$REL" ]; then
  REL_ESC="$(printf '%s' "$REL" | sed 's/&/\&amp;/g')"
  cat > "$ROOT/site/index.html" <<HTML
<!doctype html><meta charset="utf-8">
<meta http-equiv="refresh" content="0; url=./$REL_ESC">
<p>Vai alla copia: <a href="./$REL_ESC">$REL_ESC</a></p>
HTML
fi
LINK="site/"; [ -n "$REL" ] && LINK="site/$REL"

# ---- 9b) richieste bloccate dal proxy: fanno parte della prova ----------
# Tre casi diversi, da non confondere nella prova:
#  - richieste della pagina verso indirizzi non ammessi: blocchi di sicurezza;
#  - connessioni che Chromium apre da sé (canale push di Google, porta 5228);
#  - nomi che il DNS di casa non risolve (tipicamente filtri pubblicitari):
#    mancherebbero anche senza proxy.
if [ -s "$ROOT/.home/proxy.log" ] && grep -q '^BLOCCATA ' "$ROOT/.home/proxy.log"; then
  PL="$ROOT/.home/proxy.log"
  SEC="$(grep '^BLOCCATA ' "$PL" | grep -v ':5228 ' | grep -v 'nome non risolvibile' || true)"
  BRW="$(grep '^BLOCCATA ' "$PL" | grep ':5228 ' || true)"
  DNS="$(grep '^BLOCCATA ' "$PL" | grep -v ':5228 ' | grep 'nome non risolvibile' || true)"
  {
    echo "# Snapper · prova $SHORT · connessioni non avvenute durante la cattura"
    echo
    echo "## Richieste della pagina bloccate per sicurezza"
    echo "## (indirizzi non pubblici, di questo server, o porte non web): il loro contenuto non è nella cattura"
    [ -n "$SEC" ] && printf '%s
' "$SEC" | sort | uniq -c | sort -rn || echo "   nessuna"
    echo
    echo "## Connessioni del browser stesso, non della pagina (bloccate)"
    [ -n "$BRW" ] && printf '%s
' "$BRW" | sort | uniq -c | sort -rn || echo "   nessuna"
    echo
    echo "## Nomi non risolti dal DNS della rete (es. filtri pubblicitari): mancherebbero comunque"
    [ -n "$DNS" ] && printf '%s
' "$DNS" | sort | uniq -c | sort -rn || echo "   nessuno"
  } > "$ROOT/richieste-bloccate.txt"
  NBLK="$( [ -n "$SEC" ] && printf '%s
' "$SEC" | wc -l || echo 0)"
  if [ "$NBLK" -gt 0 ]; then
    BW="$NBLK richieste della pagina bloccate per sicurezza (vedi richieste-bloccate.txt)"
    CAP_WARN="${CAP_WARN:+$CAP_WARN; }$BW"
    log "WARN $SHORT :: $BW"
  fi
fi

# ---- 10) SHA256SUMS + OpenTimestamps ------------------------
OTS_STATUS="none"
if [ -n "$SHA" ]; then
  FILES=()
  for f in shot.png page.pdf page.singlefile.html text.txt diff.png richieste-bloccate.txt; do
    [ -s "$ROOT/$f" ] && FILES+=("$f")
  done
  if [ "${#FILES[@]}" -gt 0 ]; then
    ( cd "$ROOT" && "$SHA" "${FILES[@]}" > SHA256SUMS 2>/dev/null ) || true
  fi
  if [ -n "$OTS" ] && [ -s "$ROOT/SHA256SUMS" ]; then
    ( cd "$ROOT" && "$OTS" stamp SHA256SUMS >/dev/null 2>&1 ) && OTS_STATUS="stamped" || log "ots stamp fallito"
  fi
fi
SHOT_SHA="$( [ -s "$ROOT/shot.png" ] && "$SHA" "$ROOT/shot.png" 2>/dev/null | cut -d' ' -f1 || true )"

# ---- 11) pagina indice (scheda provino) --------------------
esc(){ "$PHP" -r 'echo htmlspecialchars($argv[1], ENT_QUOTES);' "$1"; }
T_H="$(esc "${TITLE:-$URL}")"; U_H="$(esc "$URL")"; FU_H="$(esc "${FINAL_URL:-$URL}")"
# Anche stato e content-type vengono da un server terzo, che li controlla: la
# CSP sandbox degli archivi impedisce l'esecuzione di script, ma non deve
# restare l'unica barriera.
CODE_H="$(esc "${HTTP_CODE:-n/d}")"; CTYPE_H="$(esc "${CTYPE:-n/d}")"
REL_H="$(esc "$LINK")"
DIFF_CHIP=""
[ -s "$ROOT/diff.png" ] && DIFF_CHIP='<a href="diff.png">Diff visivo'"${DIFF_PCT:+ (${DIFF_PCT}%)}"'</a>'
SF_CHIP=""
BLK_CHIP=""
[ -s "$ROOT/richieste-bloccate.txt" ] && BLK_CHIP='<a href="richieste-bloccate.txt">Richieste bloccate</a>'
[ -s "$ROOT/page.singlefile.html" ] && SF_CHIP='<a href="page.singlefile.html">Pagina (1 file)</a>'
# La CSP degli archivi (default-src 'self') non ammette stili inline: lo
# stile della scheda sta in un file accanto, altrimenti la pagina resta nuda.
cat > "$ROOT/index.css" <<'CSS'
 :root{--paper:#f2ecdd;--ink:#1c1a15;--muted:#6f6857;--line:#c8bd9f;--red:#c8402f}
 *{box-sizing:border-box}body{margin:0;background:#17150f;color:var(--paper);
   font:15px/1.55 ui-sans-serif,-apple-system,Segoe UI,Roboto,sans-serif;padding:2rem clamp(1rem,4vw,3rem)}
 .card{max-width:1100px;margin:0 auto;background:var(--paper);color:var(--ink);
   border:1px solid var(--line);padding:1.4rem 1.6rem 2rem;box-shadow:0 20px 50px rgba(0,0,0,.45)}
 h1{font-size:1.15rem;margin:.2rem 0 1rem}
 .tabk{font:700 10px/1 ui-monospace,monospace;letter-spacing:.2em;text-transform:uppercase;color:var(--red)}
 img.shot{width:100%;height:auto;border:1px solid var(--line);background:#0d0c08;display:block;margin:1rem 0}
 dl{display:grid;grid-template-columns:9rem 1fr;gap:.35rem .8rem;font:13px/1.5 ui-monospace,monospace;margin:0}
 dt{color:var(--muted);text-transform:uppercase;letter-spacing:.08em;font-size:11px}
 dd{margin:0;word-break:break-all}
 .chips{display:flex;flex-wrap:wrap;gap:.5rem;margin:1.2rem 0 0}
 .chips a{border:1px solid var(--line);padding:.5rem .8rem;color:var(--ink);text-decoration:none;
   font:600 12px/1 ui-sans-serif;text-transform:uppercase;letter-spacing:.06em}
 .chips a:hover{background:#e6dbc2}
 a{color:#7a5a12}
 .back{margin-top:1.4rem}
 .tabk .code{text-transform:none;letter-spacing:.04em}
CSS
cat > "$ROOT/index.html" <<HTML
<!doctype html><html lang="it"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>Prova ${SHORT} — ${T_H}</title>
<link rel="stylesheet" href="index.css">
</head><body>
<div class="card">
 <div class="tabk">Snapper &middot; prova <span class="code">${SHORT}</span></div>
 <h1>${T_H}</h1>
 <img class="shot" src="shot.png" alt="Screenshot">
 <dl>
  <dt>Origine</dt><dd><a href="${U_H}" rel="noopener noreferrer">${U_H}</a></dd>
  <dt>URL finale</dt><dd>${FU_H}</dd>
  <dt>HTTP</dt><dd>${CODE_H} &middot; ${CTYPE_H}</dd>
  <dt>SHA-256 PNG</dt><dd>${SHOT_SHA:-n/d}</dd>
  <dt>Timestamp</dt><dd>OpenTimestamps: ${OTS_STATUS}</dd>
  <dt>Variazione</dt><dd>${DIFF_PCT:-n/d}${DIFF_PCT:+ % rispetto alla versione precedente}</dd>
 </dl>
 <div class="chips">
  <a href="${REL_H}">Copia statica</a>
  ${SF_CHIP}
  <a href="shot.png">Screenshot PNG</a>
  <a href="page.pdf">PDF</a>
  <a href="text.txt">Testo</a>
  <a href="bundle.zip">Bundle ZIP</a>
  <a href="SHA256SUMS">SHA256SUMS</a>
  ${DIFF_CHIP}
  ${BLK_CHIP}
 </div>
 <p class="back"><a href="../">&larr; Indice archivio</a></p>
</div></body></html>
HTML

# ---- 12) ZIP -----------------------------------------------
if [ -n "$ZIP" ]; then
  ( cd "$ROOT" && "$ZIP" -qr "bundle.zip" . -x '.home/*' ) || log "zip fallito"
fi

# ---- 13) permalink ---------------------------------------
ln -sfn "$ROOT" "$ARCH/${SHORT}" || log "symlink non creato"

# ---- 14) DB + FTS (prepared statement via PHP) ----------
SIZE="$(du -sb --exclude='.home' "$ROOT" | awk '{print $1}')"
END_TS=$(date +%s%3N); DUR=$((END_TS - START_TS))
"$PHP" -r '
  echo json_encode([
    "title"=>$argv[1],"size_bytes"=>(int)$argv[2],"sha256"=>$argv[3]?:null,
    "capture_ms"=>(int)$argv[4],"ots_status"=>$argv[5],"body_file"=>$argv[6],"diff_pct"=>$argv[7],
    "warn"=>$argv[8],
  ]);' "$TITLE" "$SIZE" "$SHOT_SHA" "$DUR" "$OTS_STATUS" "$ROOT/text.txt" "$DIFF_PCT" "$CAP_WARN" \
  | "$PHP" "$DBHELP" ready "$SHORT"

log "DONE  $SHORT :: ready (${DUR}ms, $(numfmt --to=iec "$SIZE" 2>/dev/null || echo "${SIZE}B"))"

# ---- 15) avvia il prossimo in coda ---------------------
"$PHP" "$APPDIR/drain.php" >>"$LOG" 2>&1 || true
exit 0
