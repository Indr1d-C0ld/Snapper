<?php
declare(strict_types=1);

/* =========================================================================
 * Snapper – configurazione
 *
 * MODELLO. Copia questo file in `config.php` (stessa cartella) e adatta i
 * valori: PHP, script di shell e programmi di installazione li leggono da qui.
 * `config.php` NON va versionato: e' gia' in .gitignore.
 * I segreti (utente/hash/TOTP) stanno altrove: vedi AUTH_FILE.
 * =======================================================================*/

/* ---- Dove stanno i file -------------------------------------------------- */
const DATA_DIR       = '/srv/snapshots';           // prove, database e log: fuori dal document root
const ARCH_DIR       = '/var/www/html/archives';   // collegamenti alle copie da sfogliare
const DB_PATH        = DATA_DIR . '/snapper.db';
const WORKER         = __DIR__ . '/worker.sh';
const AUTH_LOG       = DATA_DIR . '/auth.log';
const RL_DIR         = DATA_DIR . '/ratelimit';
const QUEUE_LOCK     = DATA_DIR . '/.queue.lock';

/* ---- Indirizzi ------------------------------------------------------------
 * Percorsi con cui Apache serve questa cartella e ARCH_DIR, senza barra finale;
 * '' se l'applicazione sta alla radice del sito. Cambiandoli va adattata anche la
 * conf di Apache (deploy/apache-archives.conf.sample). */
const APP_URL        = '/snapper';
const ARCH_URL       = '/archives';
// Indirizzo pubblico per i collegamenti nel verbale; se manca si ricava da Apache.
// const PUBLIC_URL  = 'https://example.org';

/* ---- Accesso --------------------------------------------------------------
 * File fuori dal document root con utente, hash della password e segreto TOTP:
 * vedi deploy/auth.php.sample. */
const AUTH_FILE      = '/etc/snapper/auth.php';
const SESSION_IDLE   = 3600;        // 1 h di inattività
const SESSION_ABS    = 43200;       // 12 h di durata massima
// HSTS: il browser usera' solo HTTPS per tutti questi secondi. Vale per l'INTERO nome
// host, su ogni porta e per ogni altro servizio, e non si annulla a distanza: prima
// una prova breve (300), poi un anno (31536000). Senza questa riga non si invia.
// const HSTS_MAX_AGE = 300;

/* ---- Catture ------------------------------------------------------------- */
const MAX_CONCURRENCY = 2;          // worker simultanei
// Ogni connessione (curl, wget, Chromium, w3m, ots) passa dal proxy filtrante
// egress-proxy.py: niente rete di casa, loopback o IP del server, nemmeno via
// redirect o JavaScript. false = catture senza questa barriera.
const WORKER_PROXY    = true;
// Il browser gira nel servizio isolato snapper-browser, se installato
// (deploy/install-browser.sh); altrimenti come utente web, ma con la sandbox di Chromium.

/* ---- Valore di prova (facoltativi) ---------------------------------------
 * Autorita' di marcatura RFC 3161, in ordine di preferenza: ricevono solo
 * un'impronta. Con [] la marca non si chiede. */
// const TSA_URLS   = ['http://timestamp.digicert.com', 'http://timestamp.sectigo.com'];
// const TSA_CAFILE = '/etc/ssl/certs/ca-certificates.crt';

require __DIR__ . '/nucleo.php';
