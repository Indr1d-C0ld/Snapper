#!/usr/bin/env bash
# /var/www/html/snapper/worker.sh
# Cattura di una pagina. capture.py apre la pagina viva in una sola sessione di
# Chromium (PNG, PDF, testo, DOM, WARC); wget e monolith aggiungono le copie
# navigabili. Poi diff visivo, giudizio di qualita', SHA256SUMS su tutti i file,
# OpenTimestamps, ZIP. FTS via PHP.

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

# Le variabili SNAPPER_* servono solo ai test: in produzione valgono i predefiniti.
DATA="${SNAPPER_DATA:-/srv/snapshots}"
ROOT="$DATA/${SHORT}"
ARCH="${SNAPPER_ARCH:-/var/www/html/archives}"
LOG="$DATA/worker.log"
APPDIR="${SNAPPER_APP:-/var/www/html/snapper}"
DBHELP="$APPDIR/worker-db.php"
PHP="$(command -v php || echo /usr/bin/php)"

# HOME dedicata: evita errori .pki/nssdb e sporca-cache di Chromium
export HOME="$ROOT/.home"
export XDG_CACHE_HOME="$ROOT/.home/.cache"
export XDG_CONFIG_HOME="$ROOT/.home/.config"

WGET="$(command -v wget || true)"
CURL="$(command -v curl || true)"
W3M="$(command -v w3m || true)"
ZIP="$(command -v zip || true)"
MONOLITH="$(command -v monolith || true)"
OTS="$(command -v ots || true)"
TIMEOUT="$(command -v timeout || true)"
SHA="$(command -v sha256sum || true)"

# stessa versione del browser che fa la cattura: curl e wget non devono dichiararne un'altra
CHROME_V="$({ chromium --version || chromium-browser --version; } 2>/dev/null | grep -oE '[0-9]+' | head -n1 || true)"
UA="Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/${CHROME_V:-155}.0.0.0 Safari/537.36"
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
  [ -n "${PROXY_SOCK:-}" ] && rm -f "$PROXY_SOCK" 2>/dev/null || true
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
# Il tipo si legge dal database, non dall'URL: un link a Wikipedia salvato
# dal modulo normale resta una cattura di pagina come le altre.
KIND="$(printf '{}' | "$PHP" "$DBHELP" get "$SHORT" 2>/dev/null \
  | "$PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);echo $j["kind"]??"";' || true)"
URL_HOST="$(host_of_url "$URL")"
[ -z "$URL_HOST" ] && fail "URL senza host riconoscibile"
# La risolvibilita' va verificata davvero: senza questo controllo un dominio
# inesistente supera la guardia e piu' avanti finiamo per archiviare (e
# marcare temporalmente) la pagina d'errore del browser.
# Una pagina inviata dal browser ("vista") e' gia' qui: non si contatta nessuno.
if [ "$KIND" != "vista" ]; then
  host_resolves "$URL_HOST" || fail "host non risolvibile: $URL_HOST"
  if [ "${SNAPPER_TEST:-}" != "1" ] && host_is_private "$URL_HOST"; then fail "host non pubblico: $URL_HOST"; fi
fi

# ---- prove di tipo Wikipedia: le esegue wiki-worker.php ------------------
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
mkdir -p "$ROOT/site" "$ROOT/warc" "$ROOT/.home/.cache" "$ROOT/.home/.config" "$ARCH" \
  || fail "impossibile creare $ROOT o $ARCH"
log "START $SHORT :: $URL"

# ---- proxy filtrante: tutto il traffico della cattura passa da qui ---------
# Il controllo qui sopra guarda solo l'indirizzo di partenza; redirect, risorse
# della pagina e JavaScript li controlla egress-proxy.py, connessione per
# connessione (stesse regole del crawler dei siti). Se dev'essere attivo e non
# parte, la cattura si ferma: meglio nessuna prova che una prova senza barriera.
PROXY_PID=""; PROXY_PORT=""; PROXY_SOCK=""
USE_PROXY="$("$PHP" -r 'require $argv[1]; echo (defined("WORKER_PROXY") && !WORKER_PROXY) ? 0 : 1;' "$APPDIR/config.php" 2>/dev/null || echo 1)"
[ "$KIND" = "vista" ] && USE_PROXY=0       # nessun traffico da filtrare
if [ "$USE_PROXY" = "1" ]; then
  SELF_IPS="$("$PHP" -r 'require $argv[1]."/config.php"; require $argv[1]."/lib.php"; require $argv[1]."/crawllib.php"; echo json_encode(crawl_self_ips());' "$APPDIR" 2>/dev/null || echo '[]')"
  # cartella creata da install-browser.sh: se c'e', il proxy ascolta anche li'
  # per il browser isolato, che non ha rete propria
  [ -d /run/snapper-proxy ] && [ -w /run/snapper-proxy ] && PROXY_SOCK="/run/snapper-proxy/$SHORT.sock" && rm -f "$PROXY_SOCK"
  PXARGS=("$SELF_IPS"); [ "${SNAPPER_TEST:-}" = "1" ] && PXARGS+=("${SNAPPER_TEST_ALLOW:-[]}")
  coproc PXY { SNAPPER_PROXY_UNIX="$PROXY_SOCK" exec python3 "$APPDIR/egress-proxy.py" "${PXARGS[@]}" 2>>"$ROOT/.home/proxy.log"; }
  PROXY_PID="$PXY_PID"
  read -r -t 10 -u "${PXY[0]}" PROXY_PORT || true
  [[ "$PROXY_PORT" =~ ^[0-9]+$ ]] || fail "proxy di sicurezza non avviato: cattura annullata (WORKER_PROXY in config.php)"
  PX="http://127.0.0.1:$PROXY_PORT"
  export http_proxy="$PX" https_proxy="$PX" HTTP_PROXY="$PX" HTTPS_PROXY="$PX" all_proxy="$PX" ALL_PROXY="$PX"
  unset no_proxy NO_PROXY
  log "proxy filtrante sulla porta $PROXY_PORT"
fi

# avanzamento dal vivo: solo per l'interfaccia, un errore qui non conta
tappa(){ "$PHP" -r 'echo json_encode(["tappa"=>$argv[1]]);' "$1" | "$PHP" "$DBHELP" tappa "$SHORT" 2>/dev/null || true; }
[ "$KIND" = "vista" ] || tappa "1/6 Contatto il sito"

# ---- 0) preflight HTTP: stato, url finale, content-type ------------------
HTTP_CODE=""; FINAL_URL=""; CTYPE=""; CAP_WARN=""
if [ -n "$CURL" ] && [ "$KIND" != "vista" ]; then
  META="$("$CURL" -sS -A "$UA" -L --max-redirs 5 --connect-timeout 15 --max-time 40 \
        -o /dev/null -w '%{http_code}\t%{url_effective}\t%{content_type}' "$URL" 2>>"$LOG" || true)"
  HTTP_CODE="$(printf '%s' "$META" | cut -f1)"
  FINAL_URL="$(printf '%s' "$META" | cut -f2)"
  CTYPE="$(printf '%s' "$META" | cut -f3)"
  if [ "${SNAPPER_TEST:-}" != "1" ] && [ -n "$FINAL_URL" ] && host_is_private "$(host_of_url "$FINAL_URL")"; then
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

run_t(){ local t="$1"; shift; if [ -n "$TIMEOUT" ]; then "$TIMEOUT" "$t" "$@"; else "$@"; fi; }
jget(){ [ -s "$ROOT/capture.json" ] || return 0
  "$PHP" -r '$j=json_decode(file_get_contents($argv[1]),true);$v=$j[$argv[2]]??"";echo is_scalar($v)?$v:"";' "$ROOT/capture.json" "$1" || true; }
CURTITLE="$(printf '{}' | "$PHP" "$DBHELP" get "$SHORT" | "$PHP" -r '$j=json_decode(stream_get_contents(STDIN),true);echo $j["title"]??"";' || true)"
TITLE=""; ENTRY=""; REL=""; QUALITY="ok"; QMSG=""; IS_PDF=0
case "${CTYPE,,}" in application/pdf*|application/x-pdf*) IS_PDF=1 ;; esac

# ---- 1) un PDF e' gia' il documento: si conserva l'originale, intatto ------
if [ "$KIND" = "vista" ]; then
  # ---- 1b) pagina inviata dal browser: ricevi.php ne ha gia' controllato le impronte
  tappa "2/6 Preparo la pagina ricevuta dal browser"
  [ -s "$ROOT/page.singlefile.html" ] && [ -s "$ROOT/capture.json" ] || fail "la pagina inviata dal browser non c'e'"
  HTTP_CODE="$(jget http_status)"; FINAL_URL="$URL"; CTYPE="text/html"
  "$PHP" -r 'echo json_encode(["final_url"=>$argv[1],"http_status"=>$argv[2]?:null,"content_type"=>"text/html"]);' \
    "$URL" "$HTTP_CODE" | "$PHP" "$DBHELP" meta "$SHORT" || true
  if [ -s "$ROOT/shot.png" ] && command -v convert >/dev/null 2>&1; then
    run_t 60 convert "$ROOT/shot.png" -resize 480x "$ROOT/thumb.webp" 2>/dev/null || true
  fi
  # il PDF si stampa dall'HTML ricevuto, senza script e senza rete (limite di capture.py: 8 MB)
  if [ "$(wc -c < "$ROOT/page.singlefile.html")" -lt 8000000 ]; then
    run_t 120 python3 "$APPDIR/capture.py" stampa "$ROOT" "$ROOT/page.singlefile.html" \
      --service "${SNAPPER_BROWSER:-/run/snapper-browser.sock}" 2>>"$LOG" || log "PDF della pagina ricevuta non generato"
  else
    log "pagina ricevuta troppo pesante per il PDF"
  fi
  MISSING="$(jget risorse_mancanti)"
  if [ "${MISSING:-0}" -gt 0 ] 2>/dev/null; then CAP_WARN="$MISSING risorse della pagina non incluse (immagini o stili non raggiungibili dal browser)"; fi
elif [ "$IS_PDF" -eq 1 ] && [ "${HTTP_CODE:-0}" -lt 400 ]; then
  tappa "2/6 Scarico il PDF"
  "$CURL" -sS -A "$UA" -L --max-redirs 5 --connect-timeout 15 --max-time 300 --max-filesize 524288000 \
    -D "$ROOT/intestazioni.txt" -o "$ROOT/page.pdf" "${FINAL_URL:-$URL}" 2>>"$LOG" || log "download del PDF fallito"
  head -c 1024 "$ROOT/page.pdf" 2>/dev/null | grep -qa '%PDF-' || fail "il server dichiara un PDF ma il file non lo e'"
  if command -v pdftotext >/dev/null 2>&1; then
    run_t 120 pdftotext -enc UTF-8 "$ROOT/page.pdf" - 2>/dev/null | head -c 5242880 > "$ROOT/text.txt" || log "testo del PDF non estratto"
    TITLE="$(run_t 30 pdfinfo -enc UTF-8 "$ROOT/page.pdf" 2>/dev/null | sed -n 's/^Title:[[:space:]]*//p' | head -n1 || true)"
    run_t 60 pdftoppm -png -r 110 -f 1 -l 1 -singlefile "$ROOT/page.pdf" "$ROOT/shot" 2>/dev/null || log "anteprima del PDF fallita"
  else
    log "poppler-utils assente: PDF conservato senza testo ne' anteprima"
  fi
  [ -n "$TITLE" ] || TITLE="$("$PHP" -r 'echo rawurldecode(basename((string)parse_url($argv[1],PHP_URL_PATH)));' "${FINAL_URL:-$URL}" || true)"
  if [ -s "$ROOT/shot.png" ] && command -v convert >/dev/null 2>&1; then
    convert "$ROOT/shot.png" -resize 480x "$ROOT/thumb.webp" 2>/dev/null || true
  fi
  log "PDF originale conservato"
else
  # ---- 2) la pagina viva, in una sola sessione di Chromium -----------------
  tappa "2/6 Il browser visita la pagina"
  CAP=(python3 "$APPDIR/capture.py" run "$ROOT" "$URL")
  [ -n "$PROXY_PORT" ] && CAP+=(--proxy-port "$PROXY_PORT")
  [ -n "$PROXY_SOCK" ] && CAP+=(--proxy-socket "$PROXY_SOCK" --service "${SNAPPER_BROWSER:-/run/snapper-browser.sock}")
  CAP_ERR=0
  run_t 260 "${CAP[@]}" 2>>"$LOG" || CAP_ERR=1
  if [ "$CAP_ERR" -eq 1 ]; then
    log "cattura del browser fallita"
    case "${CTYPE,,}" in
      *html*|"") QUALITY="parziale"; QMSG="il browser non ha reso la pagina: restano solo le copie scaricate" ;;
      *) QMSG="file conservato com'e': il browser non lo visualizza" ;;
    esac
  else
    QUALITY="$(jget qualita)"; QMSG="$(jget motivo)"; TITLE="$(jget title)"
    # vale cio' che ha ricevuto il browser: alcuni siti rispondono 403 a curl e
    # 200 a un browser (o viceversa), e la prova e' quella del browser
    B_CODE="$(jget http_status)"
    if [ -n "$B_CODE" ]; then
      HTTP_CODE="$B_CODE"; FINAL_URL="$(jget final_url)"; CAP_WARN=""
      [ "$QUALITY" = "http" ] && CAP_WARN="$QMSG"
      "$PHP" -r 'echo json_encode(["final_url"=>$argv[1]?:null,"http_status"=>$argv[2]?:null,"content_type"=>$argv[3]?:null]);' \
        "$FINAL_URL" "$HTTP_CODE" "$CTYPE" | "$PHP" "$DBHELP" meta "$SHORT" || true
    fi
    for x in warc.gz cdxj; do [ -f "$ROOT/pagina.$x" ] && mv "$ROOT/pagina.$x" "$ROOT/warc/$SHORT.$x"; done
    [ -f "$ROOT/warc/$SHORT.cdxj" ] && sed -i "s/\"filename\": \"pagina.warc.gz\"/\"filename\": \"$SHORT.warc.gz\"/" "$ROOT/warc/$SHORT.cdxj"
  fi

  # ---- 3) copia statica navigabile (wget) ----------------------------------
  tappa "3/6 Copio la pagina e le sue risorse"
  if [ -n "$WGET" ]; then
    WGET_OPTS=(
      --no-verbose --page-requisites --convert-links --adjust-extension
      --no-parent --execute robots=off --timeout=25 --tries=2 --quota=200m
      --max-redirect=5 --user-agent="$UA"
      --header="Accept: $HDR_ACCEPT" --header="Accept-Language: $HDR_LANG"
      --header="Accept-Encoding: identity" --directory-prefix="$ROOT/site"
      --output-file="$ROOT/.home/wget.log"
    )
    run_t 300 "$WGET" "${WGET_OPTS[@]}" "$URL" || log "wget parziale, continuo"
    # il primo file salvato e' la pagina richiesta; gli altri sono risorse e
    # riquadri (prenderne uno a caso con find apriva a volte un banner)
    ENTRY="$(grep -aoP -m1 -- '-> "\K[^"]+' "$ROOT/.home/wget.log" || true)"
    [ -f "$ENTRY" ] || ENTRY=""
  fi
  [ -n "$ENTRY" ] && REL="${ENTRY#"${ROOT}"/site/}"

  # ---- 4) pagina in un solo file: monolith, altrimenti il DOM dopo il JavaScript
  tappa "4/6 Compongo la pagina in un solo file"
  SF="$ROOT/page.singlefile.html"
  if [ -n "$MONOLITH" ]; then
    run_t 120 "$MONOLITH" -o "$SF" "${FINAL_URL:-$URL}" 2>>"$LOG" || log "monolith fallito"
  fi
  if [ ! -s "$SF" ] && [ -s "$ROOT/dom.html" ]; then cp "$ROOT/dom.html" "$SF"; fi
  [ -s "$SF" ] || rm -f "$SF"

  # ---- 5) testo di riserva, se il browser non ne ha dato -------------------
  # via stdin e mai come file://: la pagina non deve poter richiamare file locali
  if [ ! -s "$ROOT/text.txt" ] && [ -n "$W3M" ] && [ -n "$ENTRY" ] && grep -qsiE '<html|<!doctype|<body' "$ENTRY"; then
    "$W3M" -dump -T text/html < "$ENTRY" 2>/dev/null | head -c 5242880 > "$ROOT/text.txt" || log "testo di riserva fallito"
  fi
fi

# ---- 6) titolo (quello scritto a mano vince) + OCR di riserva -------------
[ -n "$CURTITLE" ] && TITLE="$CURTITLE"
if [ -n "$TITLE" ]; then
  TITLE="$("$PHP" -r 'echo trim(preg_replace("/\s+/u"," ",html_entity_decode($argv[1], ENT_QUOTES | ENT_HTML5, "UTF-8")));' "$TITLE" || printf '%s' "$TITLE")"
fi
if [ "$QUALITY" = "ok" ] && command -v tesseract >/dev/null 2>&1 && [ -s "$ROOT/shot.png" ]; then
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
[ -s "$ROOT/page.pdf" ] && CAP_OK=$((CAP_OK + 1))
[ "$CAP_OK" -eq 0 ] && fail "nessun artefatto utile prodotto (ne' screenshot, ne' testo, ne' copia statica)"

# L'avviso generico su HTTP 4xx c'e' gia': qui si aggiunge cio' che ha visto il browser.
if [ -n "$QMSG" ] && [ "$QUALITY" != "http" ]; then CAP_WARN="$QMSG${CAP_WARN:+; $CAP_WARN}"; log "WARN $SHORT :: qualita' $QUALITY: $QMSG"; fi

# ---- 8) diff visivo con la versione precedente della stessa catena ----
tappa "5/6 Controlli e confronto"
DIFF_PCT=""
PREV="$("$PHP" -r '
  require $argv[2]."/config.php";
  $me=$argv[1];
  $r=db()->prepare("SELECT parent_short FROM snapshots WHERE short=?"); $r->execute([$me]);
  $p=$r->fetch(); $parent=($p && $p["parent_short"]) ? $p["parent_short"] : $me;
  $q=db()->prepare("SELECT short FROM snapshots WHERE status=\"ready\" AND short<>? AND (short=? OR parent_short=?) ORDER BY ts DESC LIMIT 1");
  $q->execute([$me,$parent,$parent]);
  $x=$q->fetch(); echo $x ? $x["short"] : "";
' "$SHORT" "$APPDIR" 2>/dev/null || true)"
if [ -n "$PREV" ] && [ -s "$ROOT/shot.png" ] && [ -s "$DATA/$PREV/shot.png" ] \
   && command -v compare >/dev/null 2>&1 && command -v convert >/dev/null 2>&1 \
   && command -v identify >/dev/null 2>&1; then
  W=1000; TMP="$ROOT/.home"
  convert "$DATA/$PREV/shot.png" -resize ${W}x "$TMP/a.png" 2>/dev/null || true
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
  REL_ESC="$("$PHP" -r 'echo htmlspecialchars(implode("/",array_map("rawurlencode",explode("/",$argv[1]))),ENT_QUOTES);' "$REL")"
  cat > "$ROOT/site/index.html" <<HTML
<!doctype html><meta charset="utf-8">
<meta http-equiv="refresh" content="0; url=./$REL_ESC">
<p>Vai alla copia: <a href="./$REL_ESC">$REL_ESC</a></p>
HTML
fi

# ---- 9a) a quali indirizzi ci si e' collegati davvero --------------------
if [ -s "$ROOT/.home/proxy.log" ] && grep -q '^CONNESSA ' "$ROOT/.home/proxy.log"; then
  { echo "# Snapper · prova $SHORT · connessioni aperte (volte, nome:porta, indirizzo IP verificato)"
    grep '^CONNESSA ' "$ROOT/.home/proxy.log" | cut -d' ' -f2- | sort | uniq -c | sort -rn; } > "$ROOT/connessioni.txt"
fi

# ---- 9b) richieste bloccate dal proxy: fanno parte della prova ----------
# Tre casi diversi, da non confondere nella prova:
#  - richieste della pagina verso indirizzi non ammessi: blocchi di sicurezza;
#  - connessioni che Chromium apre da sé (aggiornamenti, canale push di Google);
#  - nomi che il DNS di casa non risolve (tipicamente filtri pubblicitari):
#    mancherebbero anche senza proxy.
if [ -s "$ROOT/.home/proxy.log" ] && grep -q '^BLOCCATA ' "$ROOT/.home/proxy.log"; then
  PL="$ROOT/.home/proxy.log"
  SEC="$(grep '^BLOCCATA ' "$PL" | grep -vE ':5228 |servizio del browser' | grep -v 'nome non risolvibile' || true)"
  BRW="$(grep '^BLOCCATA ' "$PL" | grep -E ':5228 |servizio del browser' || true)"
  DNS="$(grep '^BLOCCATA ' "$PL" | grep -vE ':5228 |servizio del browser' | grep 'nome non risolvibile' || true)"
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
tappa "6/6 Impronte e marca temporale"
# Tutti i file della prova, copia statica e WARC compresi. Fuori restano solo la
# scheda (index.*, che ots-upgrade.sh aggiorna), il manifesto stesso e lo ZIP.
OTS_STATUS="none"
rmdir "$ROOT/site" "$ROOT/warc" 2>/dev/null || true
if [ -n "$SHA" ]; then
  ( cd "$ROOT" && find . -type f ! -path './.home/*' ! -path ./index.html ! -path ./index.css \
      ! -path './SHA256SUMS*' ! -path ./bundle.zip -printf '%P\0' | sort -z | xargs -0 -r "$SHA" -- > SHA256SUMS )
  # una schermata d'errore o un controllo anti-bot non e' la pagina: niente marca
  case "$QUALITY" in
    ok|http)
      if [ -n "$OTS" ] && [ -s "$ROOT/SHA256SUMS" ]; then
        ( cd "$ROOT" && "$OTS" stamp SHA256SUMS >/dev/null 2>&1 ) && OTS_STATUS="stamped" || log "ots stamp fallito"
      fi ;;
    *) log "qualita' $QUALITY: nessuna marca temporale" ;;
  esac
fi
SHOT_SHA="$( [ -s "$ROOT/shot.png" ] && "$SHA" "$ROOT/shot.png" 2>/dev/null | cut -d' ' -f1 || true )"

# ---- 11) pagina indice (scheda provino) --------------------
esc(){ "$PHP" -r 'echo htmlspecialchars($argv[1], ENT_QUOTES);' "$1"; }
T_H="$(esc "${TITLE:-$URL}")"; U_H="$(esc "$URL")"; FU_H="$(esc "${FINAL_URL:-$URL}")"
# Anche stato e content-type vengono da un server terzo, che li controlla: la
# CSP sandbox degli archivi impedisce l'esecuzione di script, ma non deve
# restare l'unica barriera.
CODE_H="$(esc "${HTTP_CODE:-n/d}")"; CTYPE_H="$(esc "${CTYPE:-n/d}")"
DIFF_CHIP=""
[ -s "$ROOT/diff.png" ] && DIFF_CHIP='<a href="diff.png">Diff visivo'"${DIFF_PCT:+ (${DIFF_PCT}%)}"'</a>'
SF_CHIP=""; SITE_CHIP=""; SHOT_CHIP=""; SHOT_IMG=""; EXTRA_CHIP=""; WARN_ROW=""
[ -n "$REL" ] && SITE_CHIP='<a href="site/index.html">Copia statica</a>'
if [ -s "$ROOT/shot.png" ]; then
  SHOT_CHIP='<a href="shot.png">Screenshot PNG</a>'; SHOT_IMG='<img class="shot" src="shot.png" alt="Screenshot">'
fi
[ -s "$ROOT/warc/$SHORT.warc.gz" ] && EXTRA_CHIP="$EXTRA_CHIP<a href=\"warc/$SHORT.warc.gz\">WARC</a>"
[ -s "$ROOT/capture.json" ] && EXTRA_CHIP="$EXTRA_CHIP<a href=\"capture.json\">Dati di acquisizione</a>"
[ -s "$ROOT/intestazioni.txt" ] && EXTRA_CHIP="$EXTRA_CHIP<a href=\"intestazioni.txt\">Intestazioni HTTP</a>"
[ -s "$ROOT/connessioni.txt" ] && EXTRA_CHIP="$EXTRA_CHIP<a href=\"connessioni.txt\">Connessioni</a>"
[ -n "$CAP_WARN" ] && WARN_ROW="<dt>Avvisi</dt><dd class=\"warn\">$(esc "$CAP_WARN")</dd>"
PDF_LABEL="PDF"; [ "$IS_PDF" -eq 1 ] && PDF_LABEL="PDF originale"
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
 .warn{color:#a52a1d}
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
 ${SHOT_IMG}
 <dl>
  <dt>Origine</dt><dd><a href="${U_H}" rel="noopener noreferrer">${U_H}</a></dd>
  <dt>URL finale</dt><dd>${FU_H}</dd>
  <dt>HTTP</dt><dd>${CODE_H} &middot; ${CTYPE_H}</dd>
  <dt>SHA-256 PNG</dt><dd>${SHOT_SHA:-n/d}</dd>
  <dt>Timestamp</dt><dd>OpenTimestamps: ${OTS_STATUS}</dd>
  <dt>Variazione</dt><dd>${DIFF_PCT:-n/d}${DIFF_PCT:+ % rispetto alla versione precedente}</dd>
 ${WARN_ROW}
 </dl>
 <div class="chips">
  ${SITE_CHIP}
  ${SF_CHIP}
  ${SHOT_CHIP}
  <a href="page.pdf">${PDF_LABEL}</a>
  <a href="text.txt">Testo</a>
  <a href="bundle.zip">Bundle ZIP</a>
  <a href="SHA256SUMS">SHA256SUMS</a>
  ${DIFF_CHIP}
  ${BLK_CHIP}
  ${EXTRA_CHIP}
 </div>
 <p class="back"><a href="../">&larr; Indice archivio</a></p>
</div></body></html>
HTML

# ---- 12) ZIP -----------------------------------------------
if [ -n "$ZIP" ]; then
  ( cd "$ROOT" && "$ZIP" -qr "bundle.zip" . -x '.home/*' ) || log "zip fallito"
fi

# ---- 13) permalink ---------------------------------------
# /archives/ e' pubblico: una pagina inviata dal browser puo' essere cio' che si vede
# dopo un accesso, e si apre solo da vista.php
[ "$KIND" = "vista" ] || ln -sfn "$ROOT" "$ARCH/${SHORT}" || log "symlink non creato"

# ---- 14) DB + FTS (prepared statement via PHP) ----------
SIZE="$(du -sb --exclude='.home' "$ROOT" | awk '{print $1}')"
END_TS=$(date +%s%3N); DUR=$((END_TS - START_TS))
"$PHP" -r '
  echo json_encode([
    "title"=>$argv[1],"size_bytes"=>(int)$argv[2],"sha256"=>$argv[3]?:null,
    "capture_ms"=>(int)$argv[4],"ots_status"=>$argv[5],"body_file"=>$argv[6],"diff_pct"=>$argv[7],
    "warn"=>$argv[8],"quality"=>$argv[9],
  ]);' "$TITLE" "$SIZE" "$SHOT_SHA" "$DUR" "$OTS_STATUS" "$ROOT/text.txt" "$DIFF_PCT" "$CAP_WARN" "$QUALITY" \
  | "$PHP" "$DBHELP" ready "$SHORT"

log "DONE  $SHORT :: ready (${DUR}ms, $(numfmt --to=iec "$SIZE" 2>/dev/null || echo "${SIZE}B"))"

# ---- 15) avvia il prossimo in coda ---------------------
"$PHP" "$APPDIR/drain.php" >>"$LOG" 2>&1 || true
exit 0
