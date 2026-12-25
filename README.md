# Snapper

*[English version](README.en.md)*

Archiviatore web personale self-hosted. Dato un URL, ne conserva una copia
completa e datata — mirror statico, pagina in un solo file, screenshot a piena
pagina, PDF, testo, bundle ZIP — con ricerca full-text sull'intero archivio e
un'interfaccia a *provino fotografico* (contact sheet). Un bot Telegram
facoltativo permette di archiviare inoltrando un link dal telefono. Per
Wikipedia archivia revisioni specifiche di una voce, con il wikitesto
verificabile contro l'impronta che Wikipedia stessa pubblica. Può scaricare anche
siti interi, isolati dal resto del web e navigabili senza rete, con il WARC.

Stack: **PHP 8.1+** e **SQLite** (FTS5) per la webapp, **bash** per il worker di
cattura. Nessun framework, nessun database server, nessuna build. Dipende solo
da strumenti di sistema comuni (`wget`, `chromium`, `w3m`, `zip`); alcuni extra
sono opzionali (`monolith`, `tesseract`, ImageMagick, `ots`).

![Il provino: ogni cattura è un fotogramma, con stato e file](docs/img/provino.jpg)

| Visore WARC | Fondo di una scheda |
|---|---|
| ![Le risposte archiviate, una per riga](docs/img/warc.jpg) | ![Impronta, marca temporale e file della prova](docs/img/scheda.jpg) |

| Scheda di una prova | Ricerca |
|---|---|
| ![Dati, integrità, etichette, versioni e testo cambiato](docs/img/scheda-prova.jpg) | ![Risultati con le parole trovate in evidenza](docs/img/ricerca.jpg) |

| Verbale di acquisizione | Verifica pubblica |
|---|---|
| ![Dati, impronte e marche di una cattura](docs/img/verbale.jpg) | ![I file scelti si confrontano nel browser](docs/img/verifica.jpg) |

| Estensione per il browser | WACZ riaperto in ReplayWeb.page |
|---|---|
| ![Il riquadro dell'estensione e una prova inviata dal browser](docs/img/estensione.jpg) | ![La pagina archiviata, riaperta in un visore indipendente](docs/img/wacz.jpg) |

*Archivio di prova con pagine scelte per l'occasione; OpenTimestamps qui non è attivo.*

## Caratteristiche

- **Cattura in una sola sessione**: Chromium apre la pagina viva una volta e da lì
  nascono PNG a pagina intera, PDF, testo, DOM dopo il JavaScript, miniatura e
  **WARC** con le risposte ricevute, tutti coerenti fra loro. In più: mirror `wget`
  con link riscritti, HTML in un solo file (`monolith`), bundle `.zip`.
- **Banner dei cookie**: si preme solo un pulsante di rifiuto; se manca, il riquadro
  viene nascosto. Snapper non accetta mai. L'intervento è scritto in `capture.json`;
  i muri «accetta o abbonati» restano come sono e vengono segnalati.
- **Documenti PDF**: si conserva l'originale intatto, con testo e anteprima
  (`poppler-utils`).
- **Giudizio di qualità**: errori dell'applicazione, controlli anti-bot e pagine
  vuote sono «Da rivedere» e non ricevono la marca temporale.
- **Metadati HTTP**: stato finale, URL dopo i redirect, `content-type`.
- **Ricerca** (FTS5) su testo, titolo, URL, etichette e note, che tollera accenti e
  singolare/plurale italiani, con filtri ed estratti. Vedi [Cercare](#cercare). OCR di fallback (`tesseract`) per le pagine
  senza testo estraibile.
- **Integrità**: `SHA256SUMS` di tutti i file della prova (copia statica e WARC
  compresi; esclusi solo la scheda `index.*`, il manifesto e lo ZIP) e, se `ots` è installato,
  marca temporale OpenTimestamps sul manifesto. Per verificare un bundle:
  estrarlo e controllarne i file contro il `SHA256SUMS` che contiene — è quel
  manifesto a portare la marca (includervi l'impronta del bundle, che a sua
  volta contiene il manifesto, sarebbe circolare).
- **Valore di prova**: una seconda marca temporale RFC 3161, un **verbale PDF** per
  ogni cattura, una **pagina pubblica di verifica** e un sigillo per le prove nate
  senza manifesto. Vedi [Valore di prova](#valore-di-prova).
- **Validazione della cattura**: se il server non risponde affatto, la cattura
  viene marcata `error` invece di archiviare (e marcare temporalmente) la
  schermata d'errore del browser. Una risposta `4xx`/`5xx` resta archiviabile —
  è una prova legittima — ma viene etichettata.
- **Scheda di ogni prova** (`scheda.php`): dati di acquisizione, file, marche, tutte le
  versioni dello stesso indirizzo e il **testo cambiato** fra due di esse.
- **Etichette e note**: stanno solo nel database, non toccano i file della prova né il
  verbale. Una ri-cattura eredita le etichette, non la nota.
- **Estensione per il browser**: archivia la pagina aperta dal server o **com'è nel
  browser**, anche dopo un accesso. Vedi [Estensione](#estensione-per-il-browser).
- **WACZ**: pagine e siti si esportano nel formato aperto di Webrecorder. Vedi
  [Esportazione WACZ](#esportazione-wacz).
- **Wayback Machine**: confronto con la copia di Internet Archive più vicina. Vedi
  [Confronto](#confronto-con-la-wayback-machine).
- **Avanzamento dal vivo**: tappa, tempo trascorso e posto in coda, senza ricaricare.
- **Versioni & diff visivo**: «ri-cattura» crea una nuova versione concatenata;
  Snapper calcola la percentuale di pixel cambiati e produce un `diff.png`.
- **Watch programmati**: osserva un URL e ri-catturalo ogni N ore (pagina di
  gestione dedicata; esecuzione via cron).
- **Coda** con `flock`: conteggio, presa in carico e avvio dei worker sono
  atomici fra tutti i punti d'ingresso, quindi il limite di concorrenza vale
  anche sotto richieste simultanee; recupero dei worker interrotti.
- **Due viste**: *Provino* (griglia di fotogrammi) e *Registro* (tabella),
  paginazione, filtro rapido lato client, stampa come contact sheet.

## Cercare

Accenti e maiuscole non contano, e una parola trova anche singolare, plurale, maschile
e femminile: `citta` → «città», `guerra` → «guerre», `banca` → «banche». Le forme dei
verbi no: per quelle c'è l'asterisco. Se non si trova nulla, Snapper propone la parola
più simile presente in archivio.

| Si scrive | Trova |
|---|---|
| `delibera bilancio` | entrambe le parole, in qualsiasi forma |
| `"piano regolatore"` | la frase esatta |
| `archivi*` | le parole che iniziano così |
| `delibera -bozza` | senza la seconda parola (anche `NOT`) |
| `(clima OR meteo) roma` | alternative |
| `etichetta:clima`, `etichetta:"comune di roma"` | prove con quell'etichetta |
| `titolo:bilancio`, `nota:avvocato` | solo nel titolo o nella nota |
| `sito:comune.roma.it` | indirizzo di partenza o finale |
| `tipo:` | `pagina`, `sito`, `wiki`, `pdf` |
| `stato:` | `pronta`, `attesa`, `errore`, `rivedere`, `selezionata` |
| `dal:2026-04`, `al:2026-05-31` | data: anno, mese o giorno |

Un filtro si esclude con il meno: `-etichetta:clima`. La ricerca dentro un singolo sito
tollera le stesse forme, ma non ha filtri.

## Sicurezza dell'accesso

- Login a utente singolo con hash **bcrypt**; segreti in un file fuori dal
  document root (`/etc/snapper/auth.php`).
- **2FA TOTP** opzionale (RFC 6238, verifica self-contained).
- Sessione: cookie `HttpOnly` + `SameSite=Lax` + `Secure` su HTTPS, path
  ristretto, `session_regenerate_id` al login, timeout di inattività e assoluto.
- **Rate-limiting** del login per IP con backoff progressivo, più una penalità
  fissa su ogni tentativo fallito (il backoff per IP non morde un attacco
  distribuito, e un blocco globale permetterebbe a un terzo di chiudere fuori
  l'utente legittimo); tentativi registrati in un log dedicato.
- **CSRF** su tutte le azioni POST, **login compreso**.
- **Content-Security-Policy** severa su ogni pagina: solo script e stili propri, nessuno in
  linea, nessuna cornice. Un testo ostile sfuggito ai filtri non diventa codice.
- **HSTS** facoltativo, con `HSTS_MAX_AGE`. Vedi [Configurazione](#configurazione).
- **Browser isolato**: Chromium gira con la sua sandbox e, se installi
  `deploy/install-browser.sh`, in un servizio systemd con utente effimero, senza
  rete propria e senza accesso a dati, segreti e codice: l'unica uscita è il proxy
  filtrante. Le pagine si aprono solo da http/https, mai da `file://`.
- Gli aggiornamenti che Chromium tenta da sé sono bloccati dal proxy; gli indirizzi
  contattati davvero sono in `connessioni.txt`, dentro la prova.
- **Anti-SSRF**: gli URL da archiviare vengono risolti e rifiutati se puntano a
  indirizzi loopback / privati / link-local; ricontrollo dopo i redirect, sia
  lato PHP sia nel worker.
- **Isolamento degli archivi**: le pagine di terzi archiviate vanno servite da
  un contesto separato con `Content-Security-Policy: sandbox` (niente script,
  niente cookie di sessione) e senza esecuzione di codice — vedi
  `deploy/apache-archives.conf.sample`. Idealmente da un hostname distinto.

> La protezione SSRF completa richiede comunque un filtro d'uscita a livello di
> rete (firewall/proxy egress): le guardie applicative coprono i casi pratici.

## Componenti

| Percorso | Ruolo |
|---|---|
| `app/index.php` | Provino / Registro, ricerca, form di archiviazione, azioni |
| `app/watches.php` | gestione dei watch: aggiunta, pausa, intervallo, «cattura ora», rimozione |
| `app/save.php` `resnap.php` `pin.php` `nota.php` `delete.php` | azioni POST (con CSRF) |
| `app/scheda.php` | scheda di una prova: dati, integrità, versioni, confronto del testo, etichette e nota |
| `app/cercalib.php` | ricerca, indici ed etichette (solo include) |
| `app/stato.php`, `app/assets/dalvivo.js` | avanzamento delle catture in corso |
| `app/login.php` `logout.php` | autenticazione (bcrypt + TOTP opzionale + throttling) |
| `app/lib.php` | anti-SSRF, TOTP, throttling, coda, helper di presentazione, layout/tema |
| `app/config.sample.php` | modello di configurazione (copia in `config.php`): solo valori |
| `app/nucleo.php` | sessione, accesso, CSRF e database (incluso da `config.php`) |
| `app/percorsi.sh` | percorsi per gli script di shell, letti da `config.php` |
| `deploy/accorcia-config.php` | riduce ai soli valori una `config.php` di prima del 25 dicembre 2026 |
| `app/worker.sh` | worker di cattura: coordina browser, copie, diff, qualità, hash, ZIP |
| `app/capture.py` | cattura in una sessione di Chromium (protocollo DevTools via pipe): PNG, PDF, testo, DOM, WARC, dati di acquisizione |
| `deploy/install-browser.sh` | installa e collauda il browser isolato (`snapper-browser.socket`, `snapper-browser@.service`) |
| `deploy/aggiorna.sh`, `deploy/pacchetto.sh` | aggiornamento con prova generale, backup e ritorno indietro |
| `tests/` | test automatici, eseguiti anche da GitHub Actions |
| `app/worker-db.php` | scritture DB del worker via prepared statement |
| `app/provalib.php` | marca RFC 3161, verbale, sigillo tardivo, controllo (solo include) |
| `app/prova.php` | sigilla, rigenera il verbale, controlla, cambia il codice di verifica (solo CLI) |
| `app/verifica.php`, `app/assets/verifica.js` | verifica pubblica di una prova, senza accesso |
| `app/browser.php` | collega e scollega i browser con l'estensione |
| `app/ricevi.php` | riceve le richieste dell'estensione: token con ambito `browser`, solo HTTPS |
| `app/vista.php` | serve i file delle pagine inviate dal browser, solo dopo l'accesso |
| `app/wacz.php`, `app/waczlib.php` | esportazione WACZ |
| `app/wayback.php`, `app/waybacklib.php` | confronto con la Wayback Machine |
| `estensione/` | estensione per Chrome e Firefox (Manifest V3, nessuna dipendenza) |
| `app/drain.php` | avvio dei lavori in coda entro `MAX_CONCURRENCY` (`flock`) |
| `app/migrate.php` | migrazione idempotente dello schema |
| `app/reindex-fts.php` | ricostruisce l'indice full-text dai `text.txt` su disco |
| `app/cron-snapper.sh` | coda + ri-catture programmate + recupero worker morti |
| `app/backup.sh` | backup del DB (`.backup`) e del codice, con rotazione |
| `app/ots-upgrade.sh` | completa le marche OpenTimestamps "in sospeso" (cron separato, bassa frequenza) |
| `app/snapper-perms.sh` | verifica/ripristino di permessi e ownership |
| `app/api.php` | API JSON per servizi: solo da loopback, token Bearer con ambiti |
| `app/api-token.php` | crea / elenca / ruota / revoca i token dell'API (solo CLI) |
| `app/wiki.php` | Wikipedia: dossier delle voci, cronologia filtrabile, acquisizione di revisioni |
| `app/wikilib.php` | Wikipedia: riconoscimento degli URL, client delle API, cronologia annotata (solo include) |
| `app/wiki-worker.php` | Wikipedia: acquisizione ed esportazione del dossier in background, avviate da `worker.sh` (solo CLI) |
| `app/wikicmp.php` | Wikipedia: banco di confronto, dinamiche della voce, attribuzione |
| `app/wikidiff.php` | Wikipedia: motore di confronto, analisi strutturale, cronologia, WikiWho (solo include) |
| `app/sites.php` | Siti interi: modulo con profili e filtri, stima, avanzamento, dettaglio con ricerca |
| `app/crawllib.php` | Siti interi: barriera anti-SSRF, ambito, filtri, trappole, riscrittura, WARC (solo include) |
| `app/crawl-worker.php` | Siti interi: stima e cattura in background (solo CLI) |
| `app/egress-proxy.py` | proxy filtrante di tutte le catture, anche su socket Unix per il browser isolato (solo CLI) |
| `app/replay.php` | Visore WARC: ogni risposta così come è arrivata, in un riquadro isolato |
| `app/wiki-watch.php`, `app/site-watch.php` | Sorveglianza di voci e siti, chiamati da `cron-snapper.sh` (solo CLI) |
| `bot/snapper_bot.py` | bot Telegram dedicato (solo libreria standard Python) |
| `bot/snapper-bot.service` | unità systemd con utente effimero e sandbox stretta |
| `bot/bot.env.sample` | modello di `/etc/snapper/bot.env` |
| `deploy/install-bot.sh` | installa il bot: token, abbinamento della chat con `/start`, avvio |
| `app/assets/comune.js`, `siti.js`, `wiki.js` | conferme, filtro rapido e comportamenti delle pagine |
| `app/assets/snapper.css` | tema «Camera Oscura / Provino» (nessun asset esterno) |
| `deploy/apache-archives.conf.sample` | sandbox degli archivi + stop all'esecuzione di codice |
| `deploy/auth.php.sample` | modello per `/etc/snapper/auth.php` |
| `deploy/install-ots.sh` | installa il comando `ots` in un venv di sistema (vedi sotto) |
| `deploy/logrotate-snapper.conf.sample` | rotazione dei log (`worker.log` cresce in fretta) |

## Schema dati (SQLite)

- `snapshots` — una riga per cattura: `short` (id pubblico), `url`, `title`,
  `ts`, `status` (`pending`/`running`/`ready`/`error`), `status_msg` (motivo
  dell'errore, oppure avviso su una cattura comunque valida — es. HTTP 404),
  `size_bytes`, `final_url`, `http_status`, `content_type`, `sha256`,
  `capture_ms`, `pinned`, `note`, `tags`, `parent_short` (catena di versioni),
  `ots_status`, `diff_pct`, `done_at` (conclusione della cattura: cursore
  degli eventi), `source` (`web`, `watch`, `api:<nome token>`,
  `browser:<nome>`), `kind`
  (`page`, `wiki`, `site`, `vista`), `started_at` (avvio effettivo), `quality` (`ok`, `http`,
  `bloccata`, `errore`, `vuota`, `parziale`), `manifest_sha` (impronta del manifesto),
  `rfc3161_at` (ora della marca), `verify_code` (codice della verifica pubblica),
  `sealed_at` e `sealed_ots` (sigillo tardivo), `tappa` (a che punto è la cattura).
- `snapshots_fts` — indice FTS5 (`title`, `url`, `body`, `tags`, `note`);
  `snapshots_vocab` — le parole che contiene, usate per trovare le forme affini.
- `watches` — URL osservati: `url`, `title`, `every_hours`, `last_run`,
  `last_short`, `enabled`.
- `api_tokens` — token dell'API: solo l'impronta SHA-256, `scopes`,
  `last_used`, `uses`, `revoked`.
- `wayback` — per ogni prova l'ultimo confronto con Internet Archive: copie trovate, esito,
  testo della copia.
- `wiki_pages` — voci di Wikipedia con revisioni archiviate (`lang`, `pageid`, `title`,
  `wikiwho`: consenso all'attribuzione per quella voce).
- `wiki_revisions` — revisioni archiviate: `revid`, data, autore, commento,
  dimensione, `sha1` pubblicato da Wikipedia, `sha1_ok`, `sha256_wikitext`,
  etichette, e la prova (`short`) che le contiene.
- `wiki_jobs` — revisioni richieste da un'acquisizione in coda.
- `site_jobs`, `site_estimates` — opzioni delle catture di siti e risultati delle stime.
- `site_pages` — ogni risorsa di un sito: URL, percorso locale, tipo, stato HTTP,
  dimensione, SHA-256, impronta del testo (`text_hash`); `site_pages_fts` — ricerca
  nel testo delle pagine.
- `wiki_watches`, `site_watches` — voci e siti sorvegliati; `snapshots.summary` —
  riepilogo dei cambiamenti rispetto alla versione precedente (JSON).

Gli artefatti di ogni cattura stanno in `<DATA_DIR>/<short>/` e sono esposti
pubblicamente come `<ARCH_URL>/<short>/` (di norma `/archives/`) tramite un symlink. Fanno eccezione le pagine
inviate dal browser (`vista`): niente symlink, si aprono da `vista.php` dopo l'accesso.

## Installazione

```bash
git clone https://github.com/Indr1d-C0ld/Snapper.git
cd Snapper

# 1. File applicativi
sudo mkdir -p /var/www/html/snapper
sudo cp -r app/. /var/www/html/snapper/
sudo cp app/config.sample.php /var/www/html/snapper/config.php
sudoedit /var/www/html/snapper/config.php     # rivedi i percorsi

# 2. Dati e database
sudo install -d -o www-data -g www-data /srv/snapshots /var/www/html/archives
sudo -u www-data php /var/www/html/snapper/migrate.php   # crea/aggiorna lo schema

# 3. Credenziali (fuori dal document root)
sudo mkdir -p /etc/snapper
sudo cp deploy/auth.php.sample /etc/snapper/auth.php
php -r 'echo password_hash("LA-TUA-PASSWORD", PASSWORD_BCRYPT), PHP_EOL;'
sudoedit /etc/snapper/auth.php                 # incolla l'hash; opzionale: totp_secret
sudo chown root:www-data /etc/snapper/auth.php && sudo chmod 640 /etc/snapper/auth.php

# 4. Apache: sandbox degli archivi
sudo cp deploy/apache-archives.conf.sample /etc/apache2/conf-available/snapper-archives.conf
sudo a2enmod headers && sudo a2enconf snapper-archives && sudo systemctl reload apache2

# 5. Permessi
sudo bash /var/www/html/snapper/snapper-perms.sh --fix

# 5b. Browser isolato (consigliato; si toglie con --remove)
sudo bash deploy/install-browser.sh

# 6. Rotazione dei log (worker.log raccoglie tutto lo stderr di Chromium:
#    senza rotazione cresce senza limite)
sudo cp deploy/logrotate-snapper.conf.sample /etc/logrotate.d/snapper
sudo logrotate -d /etc/logrotate.d/snapper     # verifica a vuoto

# 7. (Opzionale) cron per coda + watch + backup, come utente www-data
#    */5 * * * * /var/www/html/snapper/cron-snapper.sh >> /srv/snapshots/cron.log 2>&1
#    17 3  * * * /var/www/html/snapper/backup.sh        >> /srv/snapshots/backup.log 2>&1
```

Le istruzioni usano i percorsi predefiniti. Per cambiarli, vedi qui sotto.

## Configurazione

Tutto sta in `config.php`, che contiene solo valori. Li leggono da lì la webapp, gli script
di shell e i programmi di installazione.

| Valore | Predefinito | A che cosa serve |
|---|---|---|
| `DATA_DIR` | `/srv/snapshots` | prove, database, log |
| `ARCH_DIR` | `/var/www/html/archives` | collegamenti alle copie da sfogliare |
| `APP_URL` | `/snapper` | percorso dell'applicazione sul sito; `''` se sta alla radice |
| `ARCH_URL` | `/archives` | percorso delle copie sul sito |
| `PUBLIC_URL` | ricavato da Apache | indirizzo nei collegamenti del verbale |
| `AUTH_FILE` | `/etc/snapper/auth.php` | utente, hash della password, segreto TOTP |
| `HSTS_MAX_AGE` | assente | secondi di HSTS |
| `MAX_CONCURRENCY` | `2` | catture simultanee |

**Altre cartelle o altri indirizzi.** Oltre a `config.php` si adattano la conf di Apache (le
due righe `Define` e gli `Alias`), i percorsi in `/etc/logrotate.d/snapper` e le righe di
cron. Se cambia la cartella dell'applicazione, va indicata a installazione e aggiornamento:

```bash
sudo SNAPPER_APP=/opt/snapper bash deploy/install-browser.sh
sudo SNAPPER_APP=/opt/snapper bash deploy/aggiorna.sh
```

`aggiorna.sh` controlla le pagine su `http://127.0.0.1`. Se Snapper sta in un virtual host
con nome proprio, si aggiunge `SNAPPER_WEB=https://prove.example.org/snapper`.

Cambiare `APP_URL` con prove già archiviate rompe i collegamenti di verifica scritti nei
vecchi verbali: serve un redirect dal percorso di prima, e i verbali si possono rigenerare.

**HSTS.** Dice al browser di usare solo HTTPS con questo nome host. Vale per tutto l'host, su
ogni porta e per ogni altro servizio, e il browser se lo ricorda fino alla scadenza. Si
comincia con `300`, si controlla che tutto risponda, poi si passa a `31536000`. Snapper lo
invia solo dalle sue pagine e solo su HTTPS.

**Configurazione di prima del 25 dicembre 2026.** Conteneva anche le funzioni ora in
`nucleo.php`. Continua a funzionare, ma non riceve le correzioni di quelle funzioni e il suo
cookie vale solo per `/snapper/`. Per passare alla forma breve, dopo l'aggiornamento:

```bash
sudo -u www-data php deploy/accorcia-config.php /var/www/html/snapper/config.php > /tmp/config.nuova
diff /var/www/html/snapper/config.php /tmp/config.nuova
sudo cp /var/www/html/snapper/config.php /root/config.php.prima
sudo cp /tmp/config.nuova /var/www/html/snapper/config.php
```

Lo strumento si rifiuta di produrla se i valori non coincidono o se trova funzioni aggiunte a mano.

## Aggiornamento

Dal clone, si prepara una cartella con le impronte della versione installata:

```bash
bash deploy/pacchetto.sh <commit installato> /tmp/snapper-aggiornamento
```

La si copia sul server e lì si lancia:

```bash
sudo bash snapper-aggiornamento/deploy/aggiorna.sh
```

`aggiorna.sh` si ferma se trova modifiche fatte a mano; fa una cattura di prova con una
copia di codice e database; salva codice e database in
`/var/backups/snapper-aggiornamenti/`; aggiorna schema, codice e browser isolato; ripete
la cattura. Se qualcosa non va dopo il backup, rimette da solo il codice di prima. Con
`--prova` esegue solo la prova, con `--torna-indietro` ripristina l'ultimo backup. Prove
archiviate, `config.php` e `/etc/snapper` non vengono toccati.

## Wikipedia

Scheda **Wikipedia**: si incolla l'indirizzo di una voce (qualsiasi lingua; anche
link con `?oldid=` o `?diff=`) e si apre la cronologia, filtrabile per date, autore,
variazione minima e con la possibilità di nascondere modifiche minori, bot, revert e
modifiche annullate. Ogni riga è annotata: revert (etichette `mw-rollback`,
`mw-undo`, `mw-manual-revert`), modifiche poi annullate (`mw-reverted`), ritorni a un
testo identico a una revisione precedente (stesso sha1), bot, autori non registrati.

Si acquisiscono le revisioni selezionate, le ultime N, un intervallo di date, tutte
le modifiche di un autore o la versione in vigore a una data (massimo 50 per volta;
quelle già archiviate vengono saltate). Ogni acquisizione è una prova immutabile:

| File | Contenuto |
|---|---|
| `rev/<revid>/wikitext.txt` | il testo sorgente esatto, verificato con lo sha1 pubblicato da Wikipedia |
| `rev/<revid>/index.html` | la revisione resa, navigabile senza rete |
| `rev/<revid>/page.css` | stili della revisione (TemplateStyles e stili inline convertiti in classi) |
| `rev/<revid>/meta.json`, `parse.json` | metadati; sezioni, categorie, link esterni, template |
| `assets/` | fogli di stile di Wikipedia e immagini, scaricati una volta per prova |
| `SHA256SUMS`, `SHA256SUMS.ots`, `bundle.zip` | manifesto, marca temporale, archivio |

La verifica non dipende da Snapper: `sha1sum rev/<revid>/wikitext.txt` deve
coincidere con lo sha1 che le API di Wikipedia restituiscono per quella revisione.

**Isolamento.** Le copie non contattano nulla all'esterno: immagini e stili sono
locali, i link verso voci già archiviate puntano alla copia locale, tutti gli altri
sono resi inerti (l'indirizzo resta leggibile passandoci sopra). Gli stili inline
diventano classi: la CSP degli archivi in origine non ammetteva `unsafe-inline`
(dal 2026-10-20 sì, solo per gli stili), e la conversione resta perché funziona
con qualunque CSP.

**Limite dichiarato.** Wikipedia ricostruisce le revisioni vecchie con i template e
le immagini attuali: il wikitesto è esatto, la resa grafica di una revisione vecchia
è un'approssimazione, e la pagina lo dice.

Snapper contatta solo `<lingua>.wikipedia.org` e gli host multimediali di Wikimedia,
in serie, con il parametro `maxlag` e un User-Agent con l'URL di questo repository.

### Banco di confronto

Dal dossier di una voce si scelgono due revisioni archiviate, A e B. Il confronto
legge i file delle prove, non Wikipedia.

| Scheda | Contenuto |
|---|---|
| Testo, Affiancato | differenze parola per parola (o per frase), con i passaggi spostati riconosciuti come tali |
| Wikitesto | il sorgente: commenti nascosti, parametri, categorie; citazioni solo riformattate ignorabili |
| Struttura | sezioni (nuove, tolte, rinominate, spostate), note e domini delle fonti, infobox campo per campo, template con gli avvisi di manutenzione, categorie, collegamenti, immagini |
| Dinamiche | dimensione nel tempo con i revert, alternanze fra versioni identiche (stesso sha1) con chi ripristina e chi viene annullato, autori con byte aggiunti e tolti |
| Attribuzione | chi ha scritto ogni frammento e quando (WikiWho), colorato per anno di inserimento |

Il confronto è a due livelli, come quello di MediaWiki: prima i blocchi (paragrafi,
voci di elenco, righe di tabella; righe del wikitesto), poi le parole dentro i blocchi
cambiati. L'algoritmo è quello di Myers a spazio lineare, con un tetto di tempo; è
collaudato su migliaia di casi casuali contro la sottosequenza comune più lunga
calcolata per forza bruta. Sotto ogni confronto: le modifiche intermedie su Wikipedia,
con autore e commento.

**Attribuzione.** WikiWho è un servizio di ricerca su Wikimedia Cloud: riceve lingua e
id delle revisioni analizzate, il che rivela quale voce si sta studiando. Si attiva voce
per voce con un clic esplicito, e l'attivazione resta nel registro di audit. I frammenti
di WikiWho (minuscoli, senza spazi) vengono riallineati al wikitesto archiviato.

**Esportazione del dossier.** Una nuova prova con le prove originali copiate intatte
(manifesti e marche del giorno dell'acquisizione compresi), i confronti già calcolati
fra revisioni consecutive e fra la prima e l'ultima, la linea del tempo, un nuovo
manifesto marcato e lo ZIP. Si apre con un normale browser.

Le dinamiche leggono al massimo le ultime 5.000 modifiche di una voce (copia locale di
6 ore in `<DATA_DIR>/.wikicache`).

## Siti interi

Scheda **Siti**. Si indica l'indirizzo di partenza e si sceglie un profilo (solo
questa sezione, sito intero prudente, documentazione, blog senza archivi e tag),
oppure si regolano filtri e limiti:

| Gruppo | Opzioni |
|---|---|
| Ambito | sotto il percorso, tutto l'host, host e sottodomini; directory incluse ed escluse |
| Limiti | profondità dei collegamenti, pagine, MB, minuti |
| Tipi | immagini, stili, caratteri, script, PDF, documenti, audio e video, archivi |
| Indirizzi | espressioni regolari di inclusione ed esclusione, parametri da ignorare (tracciamento, sessioni) |
| Trappole | calendari, ordinamenti, login e carrelli, percorsi ripetuti, troppe varianti della stessa pagina |
| Esterni e cortesia | risorse esterne necessarie alla pagina sì/no (i link esterni non si seguono mai), robots.txt, pausa, banda |

**Stima prima** legge solo le pagine, per qualche minuto, e riporta numero di
pagine, dimensione stimata, directory più popolose, trappole e richieste bloccate.
Dall'API: `POST ?a=site {url, preset}`; dal bot: `/sito <url> [profilo]`.

**Barriera anti-SSRF nel crawler.** Un crawler segue link scelti da altri, quindi
il controllo non si ferma all'indirizzo di partenza: ogni richiesta, ogni passo di
ogni redirect, risolve il nome e viene rifiutata se anche un solo indirizzo non è
pubblico o è l'IP pubblico del server stesso (ricavato da ServerName/ServerAlias di
Apache); il collegamento avviene proprio all'indirizzo verificato (contro il DNS
rebinding) e viene ricontrollato a posteriori; solo http/https su porte web. Non
sostituisce una barriera di rete nel kernel, che resta consigliabile. Il JavaScript
delle pagine non viene eseguito.

Ogni sito diventa una prova con la copia navigabile in `site/<host>/` (collegamenti
riscritti verso le copie locali, esterni e non scaricati resi inerti, script
rimossi, stili inline spostati in file per la CSP degli archivi), il **WARC**
(`warc/<codice>.warc.gz`, ogni scambio HTTP così com'è passato in rete) con
l'indice CDXJ, l'indice delle pagine, `pagine.json`, il manifesto marcato e lo ZIP.

La coda ha due corsie: un sito alla volta, senza occupare i posti delle catture
di pagina.

## Sorveglianza, versioni, visore WARC, JavaScript

**Voci sorvegliate.** Dal dossier di una voce: controllo ogni N ore. Se ci sono
revisioni nuove vengono acquisite (solo l'ultima o tutte) e confrontate con quella
vista l'ultima volta; il riepilogo (modifiche e autori, revert, parole, fonti e
domini spariti, sezioni, avvisi di manutenzione, infobox) arriva nel bot con il
collegamento al banco di confronto. Il primo controllo fissa solo il punto di partenza.

**Siti sorvegliati e versioni.** Dal dettaglio di un sito: nuovo download ogni N ore
con le stesse opzioni, confrontato con il precedente. Una pagina è «modificata» se ne
cambia il **testo**, non il codice: date, token e numeri di versione inseriti dal
server a ogni richiesta non contano. Il confronto mostra pagine nuove, sparite e
cambiate, e le differenze del testo di ciascuna.

**Visore WARC.** Ogni risposta così come il server l'ha inviata, con intestazioni e
impronte ricalcolate, scaricabile come record grezzo. Il contenuto è mostrato in un
riquadro con la stessa sandbox degli archivi (niente script, origine anonima); le sue
risorse sono autorizzate da una firma con scadenza, non dalla sessione, e i
collegamenti portano agli altri record del WARC.

**Modalità JavaScript.** Per i siti costruiti dinamicamente: ogni pagina viene resa da
Chromium, e ogni connessione del browser passa da `egress-proxy.py`, che applica le
stesse regole del crawler (solo indirizzi pubblici, mai il server stesso, collegamento
all'indirizzo verificato, porte web). Chromium non può né aggirare il proxy (anche il
loopback passa da lì) né risolvere nomi da solo. Nel WARC restano la risposta
originale e la pagina resa (record `conversion`).

## Proxy filtrante per tutte le catture

Anche la cattura di una singola pagina passa da `egress-proxy.py`. Il controllo
dell'indirizzo di partenza non basta: dopo, redirect, risorse della pagina e
JavaScript possono portare il browser e gli altri strumenti verso la rete locale. A
ogni cattura `worker.sh` avvia il proxy e ci fa passare tutto: Chromium con parametri
espliciti (anche il loopback passa dal proxy, niente risoluzione dei nomi in
proprio), curl, wget, w3m e ots attraverso le variabili di proxy standard. Se il
proxy non parte, la cattura si ferma.

Le connessioni non avvenute finiscono in `richieste-bloccate.txt`, incluso nel
manifesto, in tre gruppi: richieste della pagina bloccate per sicurezza (solo queste
producono un avviso nella scheda della prova), connessioni del browser stesso (per
esempio il canale push di Google, porta 5228) e nomi che il DNS della rete non
risolve (tipicamente filtri pubblicitari). Si disattiva con `WORKER_PROXY = false`
in `config.php`.

## API e bot Telegram (opzionale)

Per archiviare senza aprire l'interfaccia web: inoltri un link al bot, il
messaggio «⏳ In sviluppo» diventa l'esito della cattura (titolo, HTTP,
SHA-256, stato OpenTimestamps, collegamento alla prova). Il bot avvisa anche
quando una pagina osservata cambia oltre una soglia (`DIFF_THRESHOLD`, default
1%) e quando una ricattura programmata fallisce. Comandi: `/cerca`, `/ultimi`,
`/prova`, `/osserva`, `/stato`, `/aiuto`.

```bash
# api.php e api-token.php sono già in app/; la conf Apache del passo 4 limita
# api.php al loopback. Poi crea un bot NUOVO con @BotFather e:
sudo bash deploy/install-bot.sh
```

Lo script chiede il token del bot senza mostrarlo, abbina la tua chat quando
scrivi `/start`, crea il token dell'API, lo collauda, scrive
`/etc/snapper/bot.env` (root, 600) e avvia il servizio.

**Sicurezza.** `api.php` risponde solo da `127.0.0.1`/`::1`, controllato due
volte: `Require local` in Apache e di nuovo in PHP (dall'esterno: 404). Se
davanti ad Apache c'è un reverse proxy *sulla stessa macchina*, le richieste
esterne arrivano da loopback: in quel caso questa barriera non vale e va
rivista. Token di 32 byte casuali, nel DB solo l'impronta; accettati solo
nell'header `Authorization: Bearer` (in query string: 400). Ambiti `capture` /
`read` per token, stessa validazione anti-SSRF dell'interfaccia, massimo 60
catture/ora per token. Il bot risponde solo alle chat abbinate e gira con un
utente systemd effimero senza accesso ai dati.

| Azione | Metodo | Ambito | |
|---|---|---|---|
| `?a=capture` | POST `{url, title?}` | capture | archivia (stesso URL entro 10 min: restituisce la prova esistente) |
| `?a=watch` | POST `{url, every_hours, title?}` | capture | osserva e ricattura periodicamente |
| `?a=status&short=` | GET | read | stato di una prova |
| `?a=recent&limit=` | GET | read | ultime prove |
| `?a=search&q=` | GET | read | stessa [ricerca](#cercare) dell'interfaccia, per pertinenza, con estratti; `suggestion` se non trova nulla |
| `?a=events&since=` | GET | read | catture concluse dopo il cursore `done_at\|short` |
| `?a=health` | GET | read | coda, archivio, OTS, ultimo backup, disco, catture per origine |

```bash
sudo -u www-data php /var/www/html/snapper/api-token.php list
sudo -u www-data php /var/www/html/snapper/api-token.php create integrazione --scopes=read
sudo -u www-data php /var/www/html/snapper/api-token.php revoke telegram-bot
```

## Valore di prova

Ogni cattura conclusa produce, oltre al manifesto:

| File | Contenuto |
|---|---|
| `SHA256SUMS.ots` | marca OpenTimestamps, ancorata a Bitcoin dopo qualche ora |
| `SHA256SUMS.tsr` | marca RFC 3161 di un'autorità di marcatura, valida subito |
| `verbale.pdf` | dati di acquisizione, impronte, marche, istruzioni di verifica, QR |

**Marca RFC 3161.** Si chiede a DigiCert e, se non risponde, a Sectigo; parte solo
un'impronta. Snapper conserva la marca solo se supera la verifica. Le autorità si
cambiano con `TSA_URLS` in `config.php`; `[]` la disattiva. Non è una marca temporale
qualificata eIDAS. Le catture «Da rivedere» non la ricevono.

**Verbale.** Lo stampa Chromium senza script e senza rete, nel servizio isolato se
installato. Non è nel manifesto, perché ne riporta l'impronta, e si può rigenerare.
È un riepilogo tecnico, non una perizia.

**Verifica pubblica.** `verifica.php` non richiede l'accesso, ma mostra una prova solo a
chi ha il suo codice casuale di 128 bit, scritto nel verbale. Chi ha il codice vede
titolo, indirizzo, data, impronte e marche, e scarica manifesti, marche e verbale. I file
da controllare restano nel suo browser, che ne calcola l'impronta. Chi non vuole fidarsi
della pagina usa i comandi del verbale:

```bash
sha256sum -c SHA256SUMS
openssl ts -verify -data SHA256SUMS -in SHA256SUMS.tsr -CAfile /etc/ssl/certs/ca-certificates.crt
ots verify SHA256SUMS.ots
```

**Sigillo tardivo.** Per le prove nate senza manifesto, o con un manifesto parziale,
`SIGILLO.sha256` raccoglie le impronte calcolate oggi, con le due marche. Dimostra che i
file esistevano, identici, alla data del sigillo; non dimostra la data di cattura, e il
verbale lo dice. I file della cattura non vengono modificati.

```bash
sudo -u www-data php /var/www/html/snapper/prova.php sigilla --tutte      # solo dove serve
sudo -u www-data php /var/www/html/snapper/prova.php controlla --tutte    # impronte e marche
sudo -u www-data php /var/www/html/snapper/prova.php verbale <codice>     # rigenera il verbale
sudo -u www-data php /var/www/html/snapper/prova.php codice <codice>      # revoca il collegamento di verifica
```

`controlla` esce con 1 se trova un file mancante o modificato, o una marca non valida.

## Estensione per il browser

La cartella `estensione/` funziona in Chrome, Chromium, Edge e Brave (dalla versione 121)
e in Firefox (dalla 128).

1. **Installarla.** Chrome e derivati: `chrome://extensions`, «Modalità sviluppatore»,
   «Carica estensione non pacchettizzata», e si indica la cartella. Firefox:
   `about:debugging#/runtime/this-firefox`, «Carica componente aggiuntivo temporaneo», e si
   indica `manifest.json`. Firefox la toglie alla chiusura: per tenerla va firmata da
   Mozilla (`web-ext sign`, anche senza pubblicarla).
2. **Collegarla.** In Snapper, pagina «Estensione»: si dà un nome al browser e si crea il
   codice, da incollare nelle opzioni. Il browser chiede il permesso per quel solo sito.

| | Dal server | Ciò che vedo |
|---|---|---|
| Chi apre la pagina | Snapper | il tuo browser, con i tuoi accessi |
| File | immagine, PDF, testo, DOM, WARC, copia statica | immagine, PDF, testo, pagina in un solo file |
| Che cosa prova | che cosa il sito ha inviato al server | che cosa ha inviato il tuo browser, e quando |
| Accesso ai file | come le altre prove | solo dopo l'accesso a Snapper |

«Ciò che vedo» serve per le pagine dietro un accesso o che bloccano i robot. Vale meno come
prova, perché chi archivia controlla il proprio browser: verbale e verifica lo dichiarano.

- Dalla copia si tolgono script, riquadri di altri siti e ciò che è scritto nei campi dei
  moduli, che non compare nemmeno nell'immagine. **Tutto il resto della pagina parte**, dati
  personali compresi.
- Immagini e stili di altri siti entrano nella copia solo con un permesso facoltativo, nelle
  opzioni. Senza, restano nell'immagine, e la prova segnala quanti ne mancano.
- L'immagine arriva a 15.000 pixel di altezza. Durante lo scatto la scheda deve restare in vista.
- Il codice di un browser permette solo di aggiungere prove e di sapere se un indirizzo è già
  archiviato. L'API non lo accetta. Si revoca dalla stessa pagina.
- All'apertura del riquadro Snapper riceve l'indirizzo della pagina, per dire se è già in
  archivio. Nient'altro parte senza un clic.

## Esportazione WACZ

Il pulsante «WACZ» nella scheda di una prova con WARC scarica un solo file (WACZ 1.1.1), da
aprire in [ReplayWeb.page](https://replayweb.page) o con altri strumenti compatibili. Dalla
riga di comando:

```bash
sudo -u www-data php /var/www/html/snapper/prova.php wacz <codice> /percorso/prova.wacz
```

Il WARC è identico a quello archiviato, byte per byte. La cartella `snapper/` contiene
manifesto, marche temporali e verbale. Il limite è 4 GB.

ReplayWeb.page può mostrare «1 invalid» accanto alle impronte. Riguarda l'elenco delle pagine:
nel suo codice quel controllo è spento di norma, e un'impronta non calcolata conta come non
valida. Le impronte del pacchetto si controllano con `sha256sum` contro `datapackage.json`.

## Confronto con la Wayback Machine

Nella scheda di una pagina, «Cerca una copia» chiede a Internet Archive le copie più vicine
alla data della prova e confronta la più vicina con l'HTML conservato nel WARC: identico,
oppure quante parole in comune e quali differenze. È un riscontro indipendente da questo
server. Una differenza non è un'anomalia: le pagine cambiano da sole.

- Parte solo su richiesta. Internet Archive riceve l'indirizzo della pagina e l'IP del server.
- «Chiedi una copia nuova» apre il loro modulo: la pagina diventa pubblica nel loro archivio.
- Non c'è per le pagine inviate dal browser, che possono essere private.
- Servono le estensioni PHP `curl` e `dom` (`php-curl`, `php-xml`).

## Strumenti opzionali

| Strumento | A cosa serve | Se manca |
|---|---|---|
| `monolith` | HTML self-contained fedele (vedi sotto) | ripiego sul DOM dopo il JavaScript |
| `poppler-utils` | testo e anteprima dei PDF archiviati | PDF conservato, ma non ricercabile |
| `tesseract` | OCR di fallback per pagine senza testo | nessun testo per quelle pagine |
| ImageMagick (`compare`,`convert`,`identify`) | diff visivo tra versioni | nessun `diff.png` / `diff_pct` |
| `openssl`, `curl` | marca RFC 3161 | solo hash e OpenTimestamps |
| `qrencode` | codice QR nel verbale | resta l'indirizzo scritto |
| `ots` (opentimestamps-client) | marca temporale sui `SHA256SUMS` | solo hash, niente timestamp |

`monolith` non è su apt in Debian: il binario ufficiale è su
`github.com/Y2Z/monolith/releases`. Il worker lo cerca nel `PATH`
(`/usr/local/bin` compreso). Collaudato con la v2.10.1:

```bash
curl -fLo /tmp/monolith https://github.com/Y2Z/monolith/releases/download/v2.10.1/monolith-gnu-linux-x86_64
echo '663ca914b078e91d5a854b4a07e913c613bbbcfe8fb11a24da1a6ab23c9205df  /tmp/monolith' | sha256sum -c
sudo install -o root -g root -m 755 /tmp/monolith /usr/local/bin/monolith && rm /tmp/monolith
```

`ots` **non è su apt** (`python3-opentimestamps` è solo la libreria, non fornisce
il comando) e **non va installato con `pip`/`pipx --user` da root**: finirebbe in
una home non raggiungibile da `www-data`, che è chi lo invoca dal worker.

```bash
sudo bash deploy/install-ots.sh
```

Crea un venv dedicato in `/opt/opentimestamps`, un symlink in `/usr/local/bin/ots`
(già nel `PATH` con cui `save.php`/`resnap.php`/`drain.php` avviano il worker), e
chiude con una marca temporale di prova reale eseguita come `www-data`. Una volta
installato il worker lo rileva da solo. Le marche restano "in sospeso" finché non
confermate su Bitcoin (di norma qualche ora). Per completarle **automaticamente**,
`app/ots-upgrade.sh` — cron **separato** da quello della coda, a bassa frequenza
di proposito (i calendar server sono infrastruttura pubblica gratuita):

```
0 */6 * * * /var/www/html/snapper/ots-upgrade.sh >> /srv/snapshots/ots-upgrade.log 2>&1
```

In alternativa, a mano: `sudo -u www-data ots upgrade <short>/SHA256SUMS.ots`.

## Test

```bash
python3 -m unittest discover -s tests -v
```

Un sito locale fa da bersaglio, senza rete esterna: cattura, WARC, pagine ostili,
cookie, qualità, servizio isolato, marche (con un'autorità locale), verbale, verifica,
sigillo e `worker.sh` dall'inizio alla fine. Chromium apre anche tutte le pagine
dell'interfaccia e segnala ogni violazione della CSP. Su GitHub Actions girano con un utente
senza privilegi e la sandbox attiva; in contenitori Debian 13 si provano
l'aggiornamento dalle versioni pubblicate e un'installazione con percorsi tutti diversi.

## Licenza

GPL-3.0-or-later. Vedi [`LICENSE`](LICENSE).
