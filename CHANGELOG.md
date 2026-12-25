# Changelog

## 2026-12-25 — Percorsi configurabili, CSP e README inglese

**Per aggiornare**: `deploy/aggiorna.sh`. Nessuna modifica al database. `config.php` resta
com'è e continua a funzionare; per la forma breve vedi «Configurazione» nel README. Nella conf
di Apache si aggiunge `nucleo` all'elenco dei file negati.

- **Percorsi e indirizzi in un posto solo**: `config.php`. Li leggono da lì anche gli script di
  shell, l'aggiornamento, il browser isolato e il bot. Nuovi `APP_URL`, `ARCH_URL`, `AUTH_FILE`.
- `config.php` contiene solo valori: le funzioni sono in `nucleo.php`, che si aggiorna con il
  resto. `deploy/accorcia-config.php` converte quella vecchia.
- **Content-Security-Policy** su tutte le pagine dell'interfaccia, senza eccezioni: script e
  stili in linea sono passati in `assets/`. Aggiunte `X-Frame-Options`,
  `Permissions-Policy` e `Cross-Origin-Opener-Policy`.
- **HSTS** facoltativo con `HSTS_MAX_AGE`: spento se non lo si chiede.
- Dopo un aggiornamento il browser non usa più fogli di stile e script vecchi.
- La conferma per scollegare un browser funziona anche con un apostrofo nel nome.
- Installazione: la cartella dei dati nasce già di `www-data` (prima `migrate.php` falliva).
- README in inglese.

## 2026-12-25 — Estensione, WACZ e Wayback Machine

**Per aggiornare**: `deploy/aggiorna.sh`. A mano: `migrate.php` va eseguito *prima* di
copiare gli altri file (tabella `wayback`), e nella conf di Apache si aggiungono
`waczlib` e `waybacklib` all'elenco dei file negati. L'estensione si installa a parte,
nel browser: cartella `estensione/`.

- **Estensione per il browser** (Chrome, Chromium, Edge, Brave, Firefox): archivia la pagina
  aperta dal server, oppure com'è nel browser, anche dopo un accesso o dove i robot sono
  bloccati. Si collega dalla pagina «Estensione» con un codice che si revoca.
- Le pagine inviate dal browser sono un tipo di prova a sé («Dal browser», `tipo:vista`):
  verbale e verifica dicono che il server non le ha scaricate, e i loro file si aprono
  solo dopo l'accesso, mai da `/archives/`.
- **Esportazione WACZ** di pagine e siti con WARC, dalla scheda o con `prova.php wacz`:
  si riapre in ReplayWeb.page e porta con sé manifesto, marche e verbale.
- **Confronto con la Wayback Machine**: copia più vicina alla data della prova, parole in
  comune e differenze nel testo. Solo su richiesta.

## 2026-12-25 — Archivio consultabile

**Per aggiornare**: `deploy/aggiorna.sh`. A mano: `migrate.php` va eseguito *prima* di
copiare gli altri file (colonna `tappa`, indici di ricerca ricostruiti dal loro stesso
contenuto; la versione precedente continua a funzionare anche con i nuovi indici).

- **Scheda di ogni prova**: acquisizione, file, integrità, versioni dello stesso
  indirizzo e confronto del testo fra due versioni. Dal provino la miniatura apre la
  scheda; la copia archiviata è sotto «Copia».
- **Etichette e note**, cercabili; le ri-catture ereditano le etichette.
- **Ricerca italiana**: ignora accenti e maiuscole, unisce singolare e plurale, evidenzia
  le parole trovate, propone una correzione. Filtri `etichetta:`, `sito:`, `tipo:`,
  `stato:`, `dal:`, `al:`, `titolo:`, `nota:`. Prima l'indice usava radici inglesi.
- La ricerca non risponde più «sintassi non valida» per un apostrofo o un trattino.
- **Avanzamento dal vivo** delle catture in corso nel provino, nel registro e nella scheda.
- La pagina di un sito porta alla scheda della prova, e la sua ricerca spiega gli errori.
- API: `tags`, `note` e `stage` nello stato di una prova; `total` e `suggestion` nella ricerca.
- Telefono: il menu non fa più scorrere la pagina di lato.

## 2026-12-24 — Valore di prova

**Per aggiornare**: `deploy/aggiorna.sh`, poi una volta sola
`sudo -u www-data php /var/www/html/snapper/prova.php sigilla --tutte`. A mano:
`migrate.php` va eseguito *prima* di copiare gli altri file (cinque colonne nuove).

- **Marca temporale RFC 3161** accanto a OpenTimestamps, per pagine, voci e siti:
  DigiCert, con Sectigo di riserva. Conservata solo se si verifica.
- **Verbale PDF** per ogni cattura: acquisizione, impronte, marche, come verificare e
  che cosa la prova non dimostra.
- **Pagina pubblica di verifica** (`verifica.php`), accessibile solo con il codice
  scritto nel verbale; i file da controllare non lasciano il browser. Il codice si revoca.
- **Sigillo tardivo** per le prove senza manifesto o con un manifesto parziale: dichiara
  la propria data e non tocca i file originali.
- `prova.php`: `sigilla`, `verbale`, `controlla`, `codice`.
- Verbale: indirizzo di verifica e QR anche con un sito https configurato da certbot.
- `aggiorna.sh`: il ritorno indietro conserva il browser isolato, se c'era già.
- Quando OpenTimestamps si completa, anche lo ZIP riceve la marca aggiornata.
- API: `rfc3161_at`, `sealed_at` e `verify` nello stato di una prova.

## 2026-12-24 — Cattura affidabile e browser isolato

**Per aggiornare**: `deploy/aggiorna.sh` (vedi README). A mano: `migrate.php` va eseguito
*prima* di copiare gli altri file (colonne `started_at` e `quality`), poi
`sudo bash deploy/install-browser.sh`.

### Sicurezza

- **Una pagina archiviata poteva mostrare file del server nello screenshot.** Il
  rendering partiva da una copia `file://`, dove un `<iframe src="file:///…">`
  funziona. Ora si apre solo la pagina viva, via http/https.
- **Chromium girava con `--no-sandbox` come `www-data`.** Ora ha la sua sandbox e, con
  `deploy/install-browser.sh`, un servizio senza rete, dati e segreti. Vale anche per
  la modalità JavaScript dei siti interi.
- Bloccate nel proxy le connessioni di servizio di Chromium verso Google.

### Correzioni

- **Catture sbagliate segnate come riuscite**: i siti che si rompono da `file://`
  (es. BBC) venivano archiviati, e marcati, come «Application error».
- **PDF**: testo binario nell'indice e `page.pdf` vuoto. Ora si conserva l'originale.
- **`SHA256SUMS`** copriva 5-6 file; ora tutti, copia statica compresa.
- **Recupero dei worker**: i 30 minuti si contano dall'avvio, non dalla richiesta.
- La copia statica apre la pagina richiesta, non il primo HTML trovato su disco.
- Interfaccia: il pulsante di selezione non copre più il fotogramma; stile del filtro.

### Novità

- `app/capture.py` (sostituisce `fullshot.py`): una sessione per tutti gli artefatti,
  WARC della pagina (nel visore WARC), `capture.json`, `connessioni.txt`, miniature.
- Rifiuto automatico dei cookie, giudizio di qualità con «Da rivedere».
- `deploy/aggiorna.sh`: prova generale su una copia, backup, aggiornamento e ritorno
  indietro, automatico in caso di guasto.
- Test automatici e GitHub Actions, compreso un aggiornamento completo su Debian 13.

## 2026-10-20 — Correzioni emerse da un ripristino completo

Un ripristino da zero su un server nuovo (Debian 13, Apache 2.4, PHP 8.4,
Chromium 155) ha fatto emergere difetti presenti anche prima.

### Correzioni

- **`app/snapper-perms.sh` si fermava alla prima voce già a posto.** Con
  `set -Eeuo pipefail` le funzioni che terminano con `[ … ] && { … }`
  restituivano 1 quando non c'era nulla da correggere: con `--fix` lo script
  sistemava solo le prime cartelle e usciva senza messaggi. `return 0` in fondo
  a `ensure_dir`, `ensure_file`, `recur_secret` e `main`.
- **Archivi illeggibili nel browser.** Sotto `Content-Security-Policy: sandbox`
  (senza `allow-same-origin`) la pagina archiviata ha origine anonima, e
  `Cross-Origin-Resource-Policy: same-site` faceva rifiutare al browser tutti i
  suoi CSS e le sue immagini, anche quelli scaricati correttamente: le copie
  statiche apparivano come testo semplice. In
  `deploy/apache-archives.conf.sample`: `Cross-Origin-Resource-Policy:
  cross-origin` e `style-src 'self' data: blob: 'unsafe-inline'`. Gli script
  restano vietati e immagini, font e frame restano su `default-src 'self'`:
  nessuna richiesta esce dall'archivio.
- **PDF vuoto.** Il visore PDF integrato nei browser non funziona dentro la
  sandbox: `page.pdf` (prodotto dal Chromium della cattura) viene ora servito
  senza CSP.
- **Titolo con entità visibili.** Il `<title>` estratto veniva codificato due
  volte: la scheda mostrava `&#8211;` alla lettera. Le entità vengono decodificate
  prima, anche per i titoli già nel DB (ri-catture).

### Novità

- **Screenshot a pagina intera.** `chromium --screenshot` cattura solo la
  finestra (`--window-size`, 1366×900), non la pagina, nonostante quanto
  dichiarato finora. `app/fullshot.py` (nuovo, solo libreria standard) pilota lo
  stesso Chromium, con le stesse opzioni e lo stesso proxy filtrante, sul
  protocollo DevTools attraverso una pipe (`--remote-debugging-pipe`, nessuna
  porta aperta): aspetta il load e la quiete della rete, scorre la pagina per far
  caricare le immagini lazy, misura il documento e lo cattura fino a 15.000 px.
  Se non riesce, `worker.sh` ripiega sul metodo precedente.
- README: installazione di `monolith` dal binario ufficiale con verifica SHA-256.

## 2026-10-13 — Proxy filtrante anche per le catture di pagina

### Sicurezza

- `app/worker.sh` avvia `egress-proxy.py` a ogni cattura: Chromium, curl, wget, w3m
  e ots passano tutti da lì, con le stesse regole del crawler dei siti. Chiude il
  varco rimasto: risorse, redirect e JavaScript di una pagina non possono più far
  raggiungere al processo di cattura la rete di casa, il loopback o l'IP del server.
  Collaudato anche con una pagina che si comporta bene al primo controllo e poi
  rimanda verso il router.
- Se il proxy dovrebbe essere attivo e non parte, la cattura si ferma.
- Interruttore `WORKER_PROXY` in `config.php`.

### Nuovo

- `richieste-bloccate.txt` in ogni prova che ne ha: blocchi di sicurezza,
  connessioni del browser stesso, nomi non risolti dal DNS, tenuti distinti.

### Osservato in collaudo

- Chromium apriva a ogni cattura una connessione verso `mtalk.google.com:5228`
  (notifiche push), nonostante `--disable-background-networking`: ora è bloccata.
- Su quattro siti reali i file prodotti sono identici con e senza proxy.

## 2026-10-13 — Sorveglianza, versioni, visore WARC, JavaScript

Quinta fase del piano.

### Nuovo

- `app/wiki-watch.php` — voci sorvegliate: acquisisce le revisioni nuove; il
  riepilogo dei cambiamenti lo calcola `wiki-worker.php` con il motore del banco di
  confronto e lo salva in `snapshots.summary`.
- `app/site-watch.php` — siti sorvegliati: nuovo download con le stesse opzioni come
  versione della stessa catena; `crawl-worker.php` lo confronta con il precedente
  sull'impronta del testo (`site_pages.text_hash`). Confronto fra versioni in
  `sites.php?cmp=A&b=B`, con le differenze del testo di ogni pagina.
- `app/replay.php` — visore WARC con riquadro isolato e firme HMAC con scadenza per
  le risorse.
- `app/egress-proxy.py` — proxy filtrante (asyncio, solo libreria standard) per la
  modalità JavaScript del crawler. Il modulo `ipaddress` di Python considera
  «globali» multicast e NAT64: le esclusioni sono esplicite, le stesse del PHP.
- Bot: avvisi con il riepilogo dei cambiamenti di voci e siti sorvegliati.
- Schema: `snapshots.summary`, `site_pages.text_hash`, `wiki_jobs.meta`,
  `wiki_watches`, `site_watches`. La conf Apache nega anche i file `.py`.

### Trovato in collaudo, prima del rilascio

- Il profilo temporaneo di Chromium veniva rimosso dopo il sigillo, quindi sarebbe
  finito nel manifesto e nello ZIP della prova: ora si rimuove prima, ed è comunque
  escluso dal manifesto.

## 2026-10-09 — Siti interi

### Nuovo

- `app/crawllib.php`, `app/crawl-worker.php`, `app/sites.php` — download di siti
  interi con profili, filtri (ambito, directory, espressioni regolari, tipi,
  trappole, robots.txt, cortesia), stima a vuoto, avanzamento dal vivo,
  interruzione, ricerca nel testo delle pagine; copia navigabile senza rete, WARC
  con indice CDXJ, indice delle pagine, manifesto marcato.
- Barriera anti-SSRF applicativa: ogni richiesta e ogni redirect verificati e
  collegati all'indirizzo verificato; mai indirizzi locali, privati o del server.
- API `POST ?a=site`, comando `/sito` nel bot.
- Coda a due corsie (`spawn_worker_locked`, `drain.php`): un sito alla volta, le
  catture di pagina non aspettano. `cron-snapper.sh` giudica un sito bloccato
  dall'avanzamento, non dalla durata.
- Schema: `site_jobs`, `site_estimates`, `site_pages`, `site_pages_fts`.

### Sicurezza

- `ip_is_public()` più severa, anche per le catture normali: escluse la rete
  condivisa degli operatori (100.64/10), multicast, reti di prova e
  documentazione, e gli schemi IPv6 che incapsulano un IPv4 (NAT64, 6to4, Teredo),
  con cui si poteva raggiungere 127.0.0.1.

### Trovati in collaudo, prima del rilascio

- Le pagine non UTF-8 venivano salvate nella codifica d'origine ma dichiarate
  UTF-8: ora sono convertite.
- Le immagini a caricamento differito risultavano "mancanti" anche quando erano
  state scaricate.
- I collegamenti dalla scheda della prova verso il sito puntavano a un livello
  sbagliato (percorsi relativi da un file nella radice).
- Il parser HTML di PHP legge `<noscript>` come elementi: il contenuto si sposta,
  non si reinterpreta.

## 2026-10-09 — Wikipedia: banco di confronto

Seconda fase: vedere ogni differenza fra due revisioni archiviate, capirne il peso e
sapere chi l'ha fatta.

### Nuovo

- `app/wikidiff.php` — motore di confronto a due livelli (blocchi, poi parole o frasi)
  con l'algoritmo di Myers a spazio lineare e un tetto di tempo; riconoscimento degli
  spostamenti; opzioni per spazi, punteggiatura, citazioni riformattate, numeri delle
  note. Analisi strutturale (sezioni, note e domini, infobox, template, categorie,
  collegamenti, immagini), cronologia completa con copia locale, alternanze fra
  versioni identiche, riepilogo per autore, linea del tempo in SVG, riallineamento dei
  frammenti di WikiWho al wikitesto.
- `app/wikicmp.php` — banco con le schede Testo, Affiancato, Wikitesto, Struttura,
  Dinamiche, Attribuzione; navigazione fra le modifiche con j/k; modifiche intermedie
  su Wikipedia con autori e commenti.
- Esportazione del dossier: nuove prove di tipo `wikiexport`, eseguite da
  `wiki-worker.php`, con le prove originali intatte, i confronti statici e un nuovo
  manifesto marcato.
- Schema: `wiki_pages.wikiwho` (consenso all'attribuzione, voce per voce).

### Trovati in collaudo, prima del rilascio

- In PHP 8.4 `Dom\Element` non ha `children`, e rimuovere nodi da una copia staccata
  del documento solleva un errore: l'estrazione ora legge il documento senza
  modificarlo.
- Togliere la spunta di un'opzione non aveva effetto (le caselle non spuntate non
  vengono inviate): il modulo ora porta un marcatore.
- La prima apertura di un confronto su una voce lunga scaricava l'intera cronologia
  (21 secondi su «Roma»): ora legge solo l'intervallo fra le due revisioni (0,6 s).
- L'esportazione escludeva lo ZIP delle prove originali, che così non erano davvero
  intatte: ora le copia per intero.

## 2026-10-09 — Wikipedia: acquisizione di revisioni verificabili

Prima fase di un piano più ampio (confronto fra versioni, poi siti interi).

### Nuovo

- `app/wiki.php` — scheda Wikipedia: dossier delle voci, cronologia filtrabile e
  annotata (revert, modifiche annullate, ritorni a testi identici via sha1, bot, IP),
  cinque modi di acquisire (selezione, ultime N, intervallo, autore, versione in
  vigore a una data).
- `app/wikilib.php` — riconoscimento degli indirizzi di Wikipedia in tutte le forme
  comuni, client delle API con `maxlag`, host consentiti fissi (la lingua è validata
  perché l'host costruito non possa essere altro).
- `app/wiki-worker.php` — acquisizione in background: wikitesto verificato con lo
  sha1 di Wikipedia, pagina resa navigabile senza rete, stili e immagini locali, link
  esterni inerti, manifesto marcato, ZIP. Avviato da `worker.sh` per le prove di tipo
  `wiki`, dopo gli stessi controlli anti-SSRF delle altre catture.
- Schema: `snapshots.kind`, tabelle `wiki_pages`, `wiki_revisions`, `wiki_jobs`.
- Provino e registro mostrano le prove Wikipedia con indice, ZIP e dossier; la
  ri-cattura rimanda al dossier; l'eliminazione toglie le revisioni dal dossier; l'API
  espone il tipo di prova.

### Corretto

- **La scheda indice delle catture normali era senza stile.** `worker.sh` la
  generava con uno `<style>` inline, che la CSP degli archivi (`default-src 'self'`,
  senza `unsafe-inline`) blocca. Difetto presente dal rework di settembre. Lo stile
  ora sta in `index.css`; la politica di sicurezza resta invariata.
- Le intestazioni delle prove mostravano il codice in maiuscolo, ma i codici
  distinguono maiuscole e minuscole.

### Trovati in collaudo, prima del rilascio

- Una lettura del database lasciata aperta per tutta l'acquisizione teneva un blocco
  su SQLite: gli altri processi ricevevano "database is locked". Ogni lettura ora
  chiude subito il cursore.
- `PDOException` è una `RuntimeException`: un errore del database veniva attribuito
  a Wikipedia ("non raggiungibile"). Ora i due casi sono distinti.
- Un'acquisizione fallita poteva lasciare revisioni nel dossier: ora le rimuove.

## 2026-10-08 — API per servizi e bot Telegram dedicato

Snapper funzionava bene ma si usava poco: archiviare richiedeva computer,
login e interfaccia. Questo rilascio porta l'archiviazione dove si è già: un
link inoltrato a un bot Telegram.

### Nuovo

- `app/api.php` — API JSON: `capture`, `watch`, `status`, `recent`, `search`
  (estratti con i termini evidenziati, ordinamento bm25), `events` (catture
  concluse dopo un cursore), `health`. Nessuna sessione né cookie.
- `app/api-token.php` — gestione dei token da CLI: `create`, `list`,
  `rotate`, `revoke`. Il token si vede una volta sola.
- `bot/` — bot Telegram in Python con sola libreria standard: risposta
  «in sviluppo» aggiornata con l'esito, `/cerca`, `/ultimi`, `/prova`,
  `/osserva`, `/stato`; avvisi per pagine osservate che cambiano e per
  ricatture fallite. Stato persistente: un riavvio non perde le catture in
  attesa né rielabora i messaggi già letti.
- `deploy/install-bot.sh` — installazione guidata: nessun segreto sulla riga
  di comando, abbinamento della chat con `/start` (accettato anche se inviato
  prima di lanciare lo script), collaudo dell'API, avvio del servizio.

### Sicurezza

- `api.php` solo da loopback, con due controlli indipendenti (Apache
  `Require local` e PHP). `api-token.php` negato al web come gli altri
  script di manutenzione.
- Token: 32 byte casuali, nel DB solo SHA-256, ambiti per token, rifiutati in
  query string (finirebbero nei log di accesso), tentativi falliti registrati
  in `auth.log` e rallentati.
- Unità systemd: `DynamicUser`, `ProtectSystem=strict`, nessuna capability,
  filtro delle chiamate di sistema (`systemd-analyze security`: 1.2).

### Schema (migrazione additiva)

- `snapshots.done_at`: quando la cattura si è conclusa. Lo impostano tutti e
  tre i punti che chiudono una cattura (worker ok, worker errore, recupero dei
  worker morti nel cron). Serve da cursore degli eventi: l'`id` non è
  `AUTOINCREMENT` e può essere riusato dopo una cancellazione.
- `snapshots.source`: `web`, `watch` o `api:<nome token>`. Dice da dove
  arrivano le catture: è la misura per capire se il bot ha cambiato l'uso.
- Tabella `api_tokens`.

### Dettagli

- `enqueue_capture()` accetta l'origine della cattura.
- Via API, rimettere in osservazione un URL già osservato aggancia la nuova
  cattura alla catena di versioni esistente, così viene confrontata con la
  precedente.

## 2026-09-16 — Confronti di percorso: una correzione della fase 4 era sbagliata

La prima cattura reale in produzione dopo l'audit ha rivelato che il
confinamento di `body_file` introdotto nella fase precedente **rompeva la
ricerca full-text**, e che lo stesso errore era presente da più tempo in
`delete.php`.

### La causa

`DATA_DIR` può essere un **symlink** (nel deployment di riferimento
`/srv/snapshots` punta altrove). Entrambi i controlli confrontavano
`realpath()` del percorso — che il symlink lo risolve — con la costante
`DATA_DIR` grezza, che non lo risolve. I due valori non coincidono **mai**:

- `worker-db.php` scartava il corpo del testo a ogni cattura: l'indice
  full-text veniva popolato con titolo e URL ma **corpo vuoto**, e la ricerca
  non trovava nulla. Regressione introdotta nella fase 4.
- `delete.php` saltava `rrmdir()`, cancellando comunque le righe dal database:
  ogni eliminazione avrebbe lasciato **una cartella orfana invisibile**. Errore
  presente fin dal rework iniziale.

In entrambi i casi il controllo falliva **in silenzio**, che è la ragione per
cui è passato inosservato: una guardia che salta senza segnalare è peggio della
sua assenza.

### La correzione

Nuovo `path_within_data()` in `app/config.php`: canonicalizza **entrambi** i
lati e restituisce il percorso reale, oppure `false`. Usato da entrambi i punti
di chiamata, che ora **falliscono in modo esplicito** invece di proseguire —
`delete.php` annulla l'operazione senza toccare il database, `worker-db.php`
segnala che l'indice resterebbe vuoto.

Verificato riproducendo la condizione (symlink nel percorso dati): prima
`false`, dopo il percorso corretto e leggibile; i tentativi di traversata
(`../../etc/passwd`) restano respinti.

### Riparazione dell'indice già danneggiato

Nuovo `ops/reindex-fts.php` (solo da CLI, negato nella conf Apache): ricostruisce
le righe dell'indice dai `text.txt` già presenti su disco, senza dover
ri-catturare. In ricognizione per default, `--apply` per scrivere; tocca solo le
righe con corpo vuoto e salta quelle prive di testo sul disco.

```bash
sudo -u www-data php /var/www/html/snapper/reindex-fts.php --apply
```

## 2026-09-15 (4) — Audit fase 4: rifiniture di sicurezza e correttezza

Ultima fase correttiva dell'audit. Chiude i rilievi minori rimasti.

- **Escape mancante** (`app/worker.sh`): stato HTTP, `Content-Type` e link alla
  copia statica finivano grezzi nella scheda dell'archivio, pur provenendo da un
  server terzo che li controlla. Non erano sfruttabili per eseguire codice — la
  CSP `sandbox` degli archivi lo impedisce — ma la CSP non deve restare l'unica
  barriera. Ora passano tutti da `esc()`.
- **Ricerca persa selezionando una prova** (`app/pin.php`, `app/index.php`): il
  filtro anti-redirect applicato all'URL già assemblato rifiutava qualunque
  ricerca con uno spazio (codificato `+`) o con virgolette — cioè il caso
  normale — riportando all'elenco completo. La destinazione viene ora
  ricostruita dai singoli parametri validati: il redirect verso host esterni
  resta impossibile per costruzione, perché l'URL lo compone l'applicazione.
- **Ordine di cancellazione** (`app/delete.php`): prima il disco, poi il
  database. Cancellando prima le righe, un fallimento su disco lasciava cartelle
  orfane non più elencate — spazio occupato e invisibile. Ora un fallimento
  lascia lo snapshot visibile e ri-eliminabile, con avviso esplicito.
- **Lettura confinata** (`app/worker-db.php`): `body_file` arriva da stdin e
  viene ora vincolato alla cartella dati via `realpath`.
- **CSRF sul login** (`app/login.php`): token anche sul modulo di accesso. Un
  POST respinto per token mancante **non consuma tentativi** di throttling, non
  essendo un tentativo di password. Aggiunta inoltre una penalità fissa di
  750 ms su ogni fallimento: il backoff per IP non morde un attacco
  distribuito, e un blocco globale permetterebbe a un terzo di chiudere fuori
  l'utente legittimo.
- **Chromium senza telemetria** (`app/worker.sh`): `--disable-background-networking`,
  `--disable-component-update`, `--disable-sync` e affini. Un archiviatore non
  deve contattare i servizi del browser; verificato, azzera quelle connessioni.
- `app/snapper-perms.sh` riconosce `.ots-cache`, i log operativi e i `.gz`
  prodotti da logrotate.

### Due rilievi rientrati, non corretti

- **Prestazioni**: avevo misurato 89 secondi per archiviare una pagina semplice.
  Rimisurando con i tempi per singola fase il worker impiega **4,6 secondi**:
  gli 89 s erano il costo una tantum della primissima esecuzione di Chromium
  (inizializzazione componenti e tentativi verso i servizi Google). Non era un
  difetto sistemico. I flag qui sopra restano un miglioramento a sé.
- **`SHA256SUMS` non copre `bundle.zip`**: non è correggibile ed è corretto
  così. Il bundle *contiene* il manifesto, quindi includervi l'impronta del
  bundle sarebbe circolare. La verifica si fa estraendo l'archivio e
  controllando i file contro il `SHA256SUMS` che vi si trova dentro — ed è quel
  manifesto a portare la marca temporale.

## 2026-09-15 (3) — Audit fase 3: pulizia del profilo Chromium e coda atomica

### Ogni cattura non abbandona più 4,8 MB sul disco

Il profilo Chromium per-cattura (`$ROOT/.home`), creato per evitare gli errori
di cache del browser, non veniva mai rimosso: 214 file, ~4,8 MB **per singola
prova**. Essendo escluso dal calcolo di `size_bytes`, dal bundle ZIP e dai
backup, la crescita era invisibile ovunque la si guardasse — l'interfaccia
dichiarava 72 KB per una cartella che ne occupava quasi 5 MB.

Rimozione via `trap … EXIT` in `app/worker.sh`, quindi valida anche sui
fallimenti. Aggiunta una validazione difensiva dello `short` in testa allo
script: oggi arriva sempre da `safe_short()`, ma finisce dentro un `rm -rf` e
un punto d'ingresso futuro non deve potervi infilare un percorso relativo.

### Il limite di worker simultanei non è più aggirabile

`save.php`, `resnap.php` ed `enqueue_capture()` contavano i worker attivi e poi
ne avviavano uno **senza lock**: due richieste contemporanee leggevano lo stesso
conteggio e partivano entrambe. Solo `drain.php` prendeva il `flock`.

Conteggio, presa in carico e avvio avvengono ora dentro quel lock, con una
struttura a due livelli: `spawn_worker_locked()` presuppone il lock (usata da
`drain.php`, che lo tiene per tutto il giro) e `with_queue_lock()` lo acquisisce
(usata dai punti d'ingresso web). La distinzione è necessaria: una funzione che
riacquisisse il lock si bloccherebbe da sé su un secondo descrittore.

Il lock non è bloccante — dieci tentativi da 50 ms, poi rinuncia e lascia lo
snapshot in coda: appendere una richiesta web sarebbe peggio del problema, e
`drain.php` lo raccoglie comunque al giro successivo.

Verificato iniettando un ritardo identico di 40 ms fra conteggio e avvio in
entrambe le versioni: la precedente lanciava 8 worker contro un limite di 2, la
corretta si ferma a 2.

### Un solo punto di avvio del worker

Erano quattro copie della stessa logica, con la stringa del `PATH` ripetuta ogni
volta — ed è precisamente ciò che aveva permesso al difetto del `PATH` di
ripresentarsi in `ots-upgrade.sh`. Ora una sola implementazione e una sola
costante `WORKER_PATH`.

## 2026-09-15 (2) — Audit fase 2: osservabilità di backup e log

### Il backup non fallisce più in silenzio

`backup.sh` moriva con codice 2 sull'ultimo pattern di rotazione: `ls` su un
glob senza corrispondenze falliva, `2>/dev/null` ne nascondeva il messaggio e
`pipefail` + `set -e` interrompevano lo script **prima della riga di conferma
finale**. I backup venivano comunque creati, ma il log restava vuoto — e un log
vuoto è indistinguibile da «non è mai partito».

- Rotazione riscritta con `mapfile < <(ls … || true)`: un pattern vuoto produce
  zero file invece di abortire lo script.
- **Trap `ERR`**: ogni fallimento futuro scrive `BACKUP FALLITO alla riga N` ed
  esce con codice ≠ 0, così `cron` segnala l'anomalia.
- Riepilogo finale con numero di dump, archivi codice e spazio occupato.
- Corretto anche `--with-archives`, che includeva nel tar la cartella dei backup
  — cioè se stesso — dato che `backups/` risiede sotto la cartella dati. Escluse
  ora anche `.home`, `.ots-cache`, `ratelimit` e i sidecar SQLite.

### Rotazione dei log

Nuovo `deploy/logrotate-snapper.conf.sample`. `worker.log` raccoglie l'intero
stderr di Chromium a ogni cattura: senza rotazione cresce senza limite. Due
regimi distinti: `worker`/`cron`/`backup`/`ots-upgrade` settimanali con
`maxsize 20M` e 8 rotazioni; `auth.log` mensile con 24 rotazioni e senza
troncamento, essendo il registro degli accessi.

## 2026-09-15 — Audit: validazione delle catture, PATH dei cron, chiusura di migrate.php

Esito della prima fase correttiva di un audit completo della piattaforma. I tre
rilievi più gravi; ciascuno verificato eseguendo il codice, non solo leggendolo.

### Una cattura fallita non viene più archiviata come riuscita

Era il difetto peggiore per un archiviatore di prove: archiviando un dominio
irraggiungibile, il worker fotografava la **pagina d'errore del browser**, la
salvava in PDF e HTML, ne calcolava gli hash e vi apponeva una **marca
temporale OpenTimestamps**, registrando il tutto come `ready`. Nell'interfaccia
era indistinguibile da una prova autentica. Il segnale per accorgersene
(`http_status = 0`) era già in database ma non veniva mai letto.

Tre barriere, in ordine di costo crescente (`app/worker.sh`):

1. **Risolvibilità reale** dell'host (`getent ahosts`) nella guardia anti-SSRF.
   Il messaggio d'errore prometteva già questo controllo senza effettuarlo.
2. **Cancello HTTP** subito dopo il preflight: `http_code` `000` significa che
   nessuna connessione è stata stabilita, quindi qualunque artefatto sarebbe la
   schermata d'errore. Si interrompe lì, prima di sprecare `wget` e due avvii
   di Chromium.
3. **Rete di sicurezza sugli artefatti** prima di hash e marca temporale, per il
   caso in cui `curl` non sia disponibile.

Una risposta `4xx`/`5xx` resta **archiviabile** — «a quella data la pagina non
c'era più» è una prova legittima — ma ora viene etichettata: lo snapshot resta
`ready` con un avviso visibile in `status_msg` (`app/worker-db.php`, che prima
azzerava sempre quel campo).

Collaudato su quattro scenari reali: dominio inesistente e porta chiusa →
`error` senza artefatti né marca; 404 reale → archiviato con avviso; pagina
normale → invariata. I fallimenti costano ora 0,2 s e 15 s invece di ~90 s.

### Gli script da cron non trovavano gli strumenti in `/usr/local/bin`

`cron` esegue con `PATH=/usr/bin:/bin`. `ots-upgrade.sh` si affidava al PATH
d'ambiente e quindi non trovava `ots` (installato in `/usr/local/bin`):
registrava «ots non installato» a ogni giro, restando inerte. `PATH` esplicito
ora in `ots-upgrade.sh`, `cron-snapper.sh` e `backup.sh`. Silenziato anche
l'output di `ots upgrade`, che per una marca semplicemente in attesa stampa un
fuorviante «Failed! Timestamp not complete».

### `migrate.php` non è più raggiungibile dal web

Era l'unico script di manutenzione privo sia della guardia `PHP_SAPI === 'cli'`
sia di una voce nella deny-list Apache: rispondeva `200` da internet, eseguiva
DDL sul database e rivelava il percorso assoluto. Aggiunte **entrambe** le
barriere, indipendenti fra loro.

## 2026-09-11 (3) — Completamento automatico delle marche OpenTimestamps

- **`app/ots-upgrade.sh`** (nuovo, deployato come `cron-snapper.sh`/`backup.sh`):
  cron **separato** da quello della coda, ogni 6 ore di proposito (i calendar
  server OpenTimestamps sono infrastruttura pubblica gratuita — interrogarli
  più spesso non avrebbe senso visti i tempi di conferma Bitcoin). Per ogni
  snapshot con `ots_status='stamped'` lancia `ots upgrade` con una cache
  scrivibile dedicata (`/srv/snapshots/.ots-cache`, stesso bug HOME/cache già
  visto nel self-test di `install-ots.sh`, qui risolto in modo permanente);
  se trova un'attestazione Bitcoin confermata (`BitcoinBlockHeaderAttestation`
  nell'output di `ots info` — corretto anche con altri calendar ancora
  pending: basta una prova valida) segna `ots_status='complete'` nel DB e
  aggiorna la riga "OpenTimestamps: stamped" nella pagina statica di quello
  snapshot.
- `ots_status` ha ora tre stati: `none` → `stamped` → `complete`.
- README/CHANGELOG: istruzioni e riga di crontab per `ots-upgrade.sh`.

## 2026-09-11 (2) — Interfaccia responsive + OpenTimestamps attivabile

- **Mobile/tablet**: nuove regole tutte dentro `@media (max-width:640px)` (o
  innocue a qualsiasi larghezza) — `.tbl-scroll` per far scorrere solo le
  tabelle larghe (Registro, Watch) senza scroll orizzontale di pagina,
  `.col-sec` per nascondere le colonne meno essenziali sotto i 640px, testata
  impilata con nav a piena larghezza, bottoni primari a piena larghezza, input
  a 16px (niente zoom automatico di iOS Safari). Verificato che sopra i 640px
  non cambi nulla. File: `app/assets/snapper.css`, `app/index.php`,
  `app/watches.php`.
- **`deploy/install-ots.sh`** (nuovo): installa il comando `ots` in un venv
  dedicato (`/opt/opentimestamps` + symlink `/usr/local/bin/ots`), leggibile
  da qualunque utente, con self-test reale (marca temporale eseguita come
  `www-data`, lo stesso utente/contesto del worker). `ots` non è su apt
  (`python3-opentimestamps` è solo la libreria) e non va installato con
  `pip`/`pipx --user` da root, altrimenti finirebbe in una home non
  raggiungibile da `www-data`.
- **Fix**: il `PATH` ristretto con cui `save.php`/`resnap.php`/`drain.php`
  avviano il worker (`app/lib.php` → `enqueue_capture()`) non includeva
  `/usr/local/bin` — dove finisce il symlink di `ots` (e in generale dove
  vive software non pacchettizzato via apt). Senza questo fix `ots` non
  sarebbe mai stato trovato dal worker anche installandolo correttamente.
  Ora: `/usr/local/bin:/usr/bin:/bin:/usr/local/sbin:/usr/sbin:/sbin`.

## 2026-09-11 — Prima pubblicazione: tema «Camera Oscura» + hardening

Rework completo del servizio, portato in produzione e pubblicato in versione
neutra.

### Sicurezza dell'accesso

- **Sessione**: cookie `HttpOnly` + `SameSite=Lax` + `Secure` su HTTPS, `path`
  ristretto all'app (non raggiunge `/archives/`), nome dedicato,
  `session_regenerate_id(true)` al login, `use_strict_mode=1`, timeout di
  inattività (1 h) e assoluto (12 h).
- **Login**: rate-limiting per IP con backoff progressivo (15 s → 15 min),
  tentativi registrati in un log dedicato, messaggi d'errore generici.
- **2FA TOTP** opzionale (RFC 6238, SHA1, verifica self-contained ~40 righe).
- **CSRF** su tutte le azioni POST (`save`, `delete`, `pin`, `resnap`,
  `watches`) con `hash_equals`.
- **Anti-SSRF**: `validate_public_url()` risolve il DNS e rifiuta
  loopback/privati/link-local; ricontrollo dopo i redirect lato PHP e nel
  worker (`getent ahosts`).
- **Segreti** spostati fuori dal document root in `/etc/snapper/auth.php`
  (fallback compatibile).
- **Archivi isolati**: `deploy/apache-archives.conf.sample` applica
  `Content-Security-Policy: sandbox` senza `allow-scripts`, disattiva
  l'esecuzione di codice sotto `/archives/`, nega l'accesso web ai file non
  entrypoint dell'app.
- **Worker**: le scritture sul DB passano da `worker-db.php` con prepared
  statement — il `<title>` remoto non entra più per interpolazione nell'SQL.

### Motore di cattura

- `HOME`/`XDG_*` dedicati per Chromium (via gli errori `.pki/nssdb`).
- Preflight HTTP (`curl`): stato, URL finale, `content-type` salvati in DB.
- HTML in un solo file: `monolith` se presente, altrimenti
  `chromium --dump-dom` (DOM post-JS).
- Screenshot a piena pagina; PDF senza header/footer.
- `SHA256SUMS` di tutti gli artefatti; `ots stamp` opzionale (`ots_status`).
- **Diff visivo** tra versioni della stessa catena (`parent_short`) →
  `diff.png` + `diff_pct` (ImageMagick).
- OCR `tesseract` di fallback quando il testo estratto è vuoto.
- **Coda** con `flock` e `MAX_CONCURRENCY`; `drain.php` a fine cattura;
  `cron-snapper.sh` recupera i worker interrotti da oltre 30 min.

### Interfaccia — tema «Camera Oscura / Provino»

- Fondo camera oscura, schede in «carta fotografica», accento rosso safelight,
  nessun font o asset esterno (zero richieste di rete).
- Vista **Provino**: griglia di fotogrammi numerati con crocini di taglio e
  timbri di stato (`Sviluppato` / `In sviluppo` con shimmer / `In coda` /
  `Velato`); miniatura = screenshot reale; cerchio rosso «chinagraph» per le
  prove selezionate (pin); badge `Δ x%` quando esiste un diff.
- Vista **Registro**: tabella con mini-anteprima, dominio, peso, stato HTTP.
- Paginazione su Provino e su Watch, filtro rapido lato client, ricerca FTS.
- Pagina `watches.php` per la gestione dei watch (aggiunta, pausa, intervallo
  inline, «cattura ora», rimozione), paginata.
- Pagina archivio `/archives/<short>/` ridisegnata a «scheda provino» (CSS
  inline: funziona anche sotto sandbox).
- `@media print` → stampa come un contact sheet.

### Schema (migrazione additiva)

`snapshots` +: `final_url`, `http_status`, `content_type`, `sha256`,
`capture_ms`, `pinned`, `note`, `tags`, `parent_short`, `ots_status`,
`diff_pct`. Nuova tabella `watches`. Indici su `status`, `parent_short`,
`pinned`.
