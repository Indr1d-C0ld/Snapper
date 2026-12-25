# Snapper

*[Versione italiana](README.md)*

A self-hosted personal web archiver. Given a URL, it keeps a complete, dated copy — static
mirror, single-file page, full-page screenshot, PDF, text, ZIP bundle — with full-text search
over the whole archive and a *contact sheet* interface. An optional Telegram bot lets you
archive by forwarding a link from your phone. For Wikipedia it archives specific revisions of
an article, with wikitext that can be checked against the hash Wikipedia itself publishes. It
can also download entire sites, cut off from the rest of the web and browsable offline, with
their WARC.

Stack: **PHP 8.1+** and **SQLite** (FTS5) for the web app, **bash** for the capture worker. No
framework, no database server, no build step. It only relies on common system tools (`wget`,
`chromium`, `w3m`, `zip`); a few extras are optional (`monolith`, `tesseract`, ImageMagick,
`ots`).

**The interface, the reports and the code comments are in Italian.** This document gives the
Italian labels where you need them.

![The contact sheet: every capture is a frame, with its status and files](docs/img/provino.jpg)

| WARC viewer | Bottom of a capture's page |
|---|---|
| ![The archived responses, one per row](docs/img/warc.jpg) | ![Fingerprint, timestamp and files](docs/img/scheda.jpg) |

| Record of a capture | Search |
|---|---|
| ![Details, integrity, labels, versions and changed text](docs/img/scheda-prova.jpg) | ![Results with the matching words highlighted](docs/img/ricerca.jpg) |

| Capture report | Public verification |
|---|---|
| ![Details, fingerprints and timestamps of a capture](docs/img/verbale.jpg) | ![The chosen files are compared inside the browser](docs/img/verifica.jpg) |

| Browser extension | WACZ reopened in ReplayWeb.page |
|---|---|
| ![The extension's panel and a page sent from the browser](docs/img/estensione.jpg) | ![The archived page, reopened in an independent viewer](docs/img/wacz.jpg) |

*A test archive with pages chosen for the occasion; OpenTimestamps is not active here.*

## Features

- **Capture in a single session**: Chromium opens the live page once, and from that come the
  full-page PNG, PDF, text, post-JavaScript DOM, thumbnail and a **WARC** with the responses
  received, all consistent with each other. Plus a `wget` mirror with rewritten links, a
  single-file HTML (`monolith`) and a `.zip` bundle.
- **Cookie banners**: only a reject button is ever pressed; if there is none, the box is
  hidden. Snapper never accepts. What it did is recorded in `capture.json`; "accept or
  subscribe" walls are left as they are and reported.
- **PDF documents**: the original is kept intact, with text and a preview (`poppler-utils`).
- **Quality check**: application errors, anti-bot checks and empty pages are marked "Da
  rivedere" (to be reviewed) and do not get a timestamp.
- **HTTP metadata**: final status, URL after redirects, `content-type`.
- **Search** (FTS5) over text, title, URL, labels and notes, tolerant of Italian accents and
  singular/plural forms, with filters and excerpts. See [Searching](#searching). OCR fallback
  (`tesseract`) for pages with no extractable text.
- **Integrity**: `SHA256SUMS` of every file in the capture (static copy and WARC included; only
  the `index.*` page, the manifest and the ZIP are left out) and, if `ots` is installed, an
  OpenTimestamps timestamp on the manifest. To verify a bundle, extract it and check its files
  against the `SHA256SUMS` it contains: that manifest is what carries the timestamp (including
  the bundle's own fingerprint, when the bundle contains the manifest, would be circular).
- **Evidential value**: a second RFC 3161 timestamp, a **PDF report** for every capture, a
  **public verification page** and a seal for captures made without a manifest. See
  [Evidential value](#evidential-value).
- **Capture validation**: if the server does not answer at all, the capture is marked `error`
  instead of archiving (and timestamping) the browser's error screen. A `4xx`/`5xx` response
  can still be archived — it is legitimate evidence — but it is labelled.
- **A record for every capture** (`scheda.php`): capture details, files, timestamps, every
  version of the same address and the **text that changed** between any two of them.
- **Labels and notes**: they live only in the database and touch neither the captured files nor
  the report. A re-capture inherits the labels, not the note.
- **Browser extension**: archives the open page from the server or **as it looks in your
  browser**, even behind a login. See [Extension](#browser-extension).
- **WACZ**: pages and sites export to Webrecorder's open format. See [WACZ export](#wacz-export).
- **Wayback Machine**: comparison with the closest Internet Archive copy. See
  [Comparison](#comparison-with-the-wayback-machine).
- **Live progress**: step, elapsed time and place in the queue, without reloading.
- **Versions and visual diff**: "ri-cattura" (re-capture) creates a new linked version; Snapper
  computes the percentage of changed pixels and produces a `diff.png`.
- **Scheduled watches**: watch a URL and re-capture it every N hours (dedicated page; run by
  cron).
- **Queue** with `flock`: counting, claiming and starting workers are atomic across every entry
  point, so the concurrency limit holds under simultaneous requests too; interrupted workers
  are recovered.
- **Two views**: *Provino* (a grid of frames) and *Registro* (a table), pagination, quick
  client-side filter, printable as a contact sheet.

## Searching

Accents and case do not matter, and a word also finds its singular, plural, masculine and
feminine Italian forms: `citta` → "città", `guerra` → "guerre", `banca` → "banche". Verb forms
are not covered: use the asterisk for those. If nothing is found, Snapper suggests the most
similar word in the archive. The filters have Italian names.

| You type | It finds |
|---|---|
| `delibera bilancio` | both words, in any form |
| `"piano regolatore"` | the exact phrase |
| `archivi*` | words starting like that |
| `delibera -bozza` | without the second word (`NOT` works too) |
| `(clima OR meteo) roma` | alternatives |
| `etichetta:clima`, `etichetta:"comune di roma"` | captures with that label |
| `titolo:bilancio`, `nota:avvocato` | only in the title or in the note |
| `sito:comune.roma.it` | starting or final address |
| `tipo:` | type: `pagina` (page), `sito` (site), `wiki`, `pdf` |
| `stato:` | status: `pronta` (ready), `attesa` (waiting), `errore` (error), `rivedere` (to review), `selezionata` (picked) |
| `dal:2026-04`, `al:2026-05-31` | from / to: year, month or day |

A minus excludes a filter: `-etichetta:clima`. Searching inside a single site tolerates the
same word forms, but has no filters.

## Access security

- Single-user login with a **bcrypt** hash; secrets in a file outside the document root
  (`/etc/snapper/auth.php`).
- Optional **TOTP 2FA** (RFC 6238, self-contained verification).
- Session: `HttpOnly` + `SameSite=Lax` cookie, `Secure` over HTTPS, restricted path,
  `session_regenerate_id` at login, idle and absolute timeouts.
- Login **rate limiting** per IP with progressive backoff, plus a fixed penalty on every failed
  attempt (per-IP backoff does not bite on a distributed attack, and a global lock would let a
  third party shut the legitimate user out); attempts are recorded in a dedicated log.
- **CSRF** protection on every POST action, **login included**.
- Strict **Content-Security-Policy** on every page: only Snapper's own scripts and styles, none
  inline, no framing. Hostile text that slips past the escaping does not become code.
- Optional **HSTS**, through `HSTS_MAX_AGE`. See [Configuration](#configuration).
- **Isolated browser**: Chromium runs with its own sandbox and, if you install
  `deploy/install-browser.sh`, inside a systemd service with an ephemeral user, no network of
  its own and no access to data, secrets or code: the filtering proxy is the only way out.
  Pages are opened over http/https only, never from `file://`.
- The updates Chromium attempts on its own are blocked by the proxy; the addresses actually
  contacted are listed in `connessioni.txt`, inside the capture.
- **Anti-SSRF**: URLs to be archived are resolved and refused if they point to loopback,
  private or link-local addresses; they are checked again after redirects, both in PHP and in
  the worker.
- **Archive isolation**: archived third-party pages must be served from a separate context with
  `Content-Security-Policy: sandbox` (no scripts, no session cookies) and no code execution —
  see `deploy/apache-archives.conf.sample`. Ideally from a different hostname.

> Complete SSRF protection still needs an egress filter at network level (firewall or egress
> proxy): the application-level guards cover the practical cases.

## Components

| Path | Role |
|---|---|
| `app/index.php` | contact sheet / ledger, search, archiving form, actions |
| `app/watches.php` | watches: add, pause, interval, capture now, remove |
| `app/save.php` `resnap.php` `pin.php` `nota.php` `delete.php` | POST actions (with CSRF) |
| `app/scheda.php` | record of a capture: details, integrity, versions, text comparison, labels and note |
| `app/cercalib.php` | search, indexes and labels (include only) |
| `app/stato.php`, `app/assets/dalvivo.js` | progress of running captures |
| `app/login.php` `logout.php` | authentication (bcrypt + optional TOTP + throttling) |
| `app/lib.php` | anti-SSRF, TOTP, throttling, queue, view helpers, layout and theme |
| `app/config.sample.php` | configuration template (copy it to `config.php`): values only |
| `app/nucleo.php` | session, access, CSRF and database (included by `config.php`) |
| `app/percorsi.sh` | paths for the shell scripts, read from `config.php` |
| `deploy/accorcia-config.php` | reduces a `config.php` from before 25 December 2026 to its values |
| `app/worker.sh` | capture worker: coordinates browser, copies, diff, quality, hashes, ZIP |
| `app/capture.py` | capture in one Chromium session (DevTools protocol over a pipe): PNG, PDF, text, DOM, WARC, capture data |
| `deploy/install-browser.sh` | installs and tests the isolated browser (`snapper-browser.socket`, `snapper-browser@.service`) |
| `deploy/aggiorna.sh`, `deploy/pacchetto.sh` | upgrade with dress rehearsal, backup and rollback |
| `tests/` | automated tests, also run by GitHub Actions |
| `app/worker-db.php` | the worker's database writes, through prepared statements |
| `app/provalib.php` | RFC 3161 timestamp, report, late seal, checks (include only) |
| `app/prova.php` | seal, regenerate the report, check, change the verification code (CLI only) |
| `app/verifica.php`, `app/assets/verifica.js` | public verification of a capture, no login |
| `app/browser.php` | connects and disconnects browsers with the extension |
| `app/ricevi.php` | receives the extension's requests: token with the `browser` scope, HTTPS only |
| `app/vista.php` | serves the files of pages sent from the browser, only after login |
| `app/wacz.php`, `app/waczlib.php` | WACZ export |
| `app/wayback.php`, `app/waybacklib.php` | comparison with the Wayback Machine |
| `estensione/` | extension for Chrome and Firefox (Manifest V3, no dependencies) |
| `app/drain.php` | starts queued jobs within `MAX_CONCURRENCY` (`flock`) |
| `app/migrate.php` | idempotent schema migration |
| `app/reindex-fts.php` | rebuilds the full-text index from the `text.txt` files on disk |
| `app/cron-snapper.sh` | queue + scheduled re-captures + recovery of dead workers |
| `app/backup.sh` | backup of the database (`.backup`) and of the code, with rotation |
| `app/ots-upgrade.sh` | completes pending OpenTimestamps timestamps (separate, infrequent cron job) |
| `app/snapper-perms.sh` | checks and restores permissions and ownership |
| `app/api.php` | JSON API for services: loopback only, Bearer token with scopes |
| `app/api-token.php` | creates / lists / rotates / revokes API tokens (CLI only) |
| `app/wiki.php` | Wikipedia: article dossiers, filterable history, acquisition of revisions |
| `app/wikilib.php` | Wikipedia: URL recognition, API client, annotated history (include only) |
| `app/wiki-worker.php` | Wikipedia: background acquisition and dossier export, started by `worker.sh` (CLI only) |
| `app/wikicmp.php` | Wikipedia: comparison desk, article dynamics, attribution |
| `app/wikidiff.php` | Wikipedia: comparison engine, structural analysis, history, WikiWho (include only) |
| `app/sites.php` | entire sites: form with profiles and filters, estimate, progress, details with search |
| `app/crawllib.php` | entire sites: anti-SSRF barrier, scope, filters, traps, rewriting, WARC (include only) |
| `app/crawl-worker.php` | entire sites: background estimate and capture (CLI only) |
| `app/egress-proxy.py` | filtering proxy for every capture, also over a Unix socket for the isolated browser (CLI only) |
| `app/replay.php` | WARC viewer: every response as it arrived, in an isolated frame |
| `app/wiki-watch.php`, `app/site-watch.php` | watching articles and sites, called by `cron-snapper.sh` (CLI only) |
| `bot/snapper_bot.py` | dedicated Telegram bot (Python standard library only) |
| `bot/snapper-bot.service` | systemd unit with an ephemeral user and a tight sandbox |
| `bot/bot.env.sample` | template for `/etc/snapper/bot.env` |
| `deploy/install-bot.sh` | installs the bot: token, pairing the chat with `/start`, start |
| `app/assets/comune.js`, `siti.js`, `wiki.js` | confirmations, quick filter and page behaviour |
| `app/assets/snapper.css` | the "darkroom / contact sheet" theme (no external assets) |
| `deploy/apache-archives.conf.sample` | archive sandbox + no code execution |
| `deploy/auth.php.sample` | template for `/etc/snapper/auth.php` |
| `deploy/install-ots.sh` | installs the `ots` command in a system venv (see below) |
| `deploy/logrotate-snapper.conf.sample` | log rotation (`worker.log` grows fast) |

## Data schema (SQLite)

- `snapshots` — one row per capture: `short` (public id), `url`, `title`, `ts`, `status`
  (`pending`/`running`/`ready`/`error`), `status_msg` (the reason for an error, or a warning
  about a capture that is still valid, e.g. HTTP 404), `size_bytes`, `final_url`,
  `http_status`, `content_type`, `sha256`, `capture_ms`, `pinned`, `note`, `tags`,
  `parent_short` (version chain), `ots_status`, `diff_pct`, `done_at` (end of the capture: the
  event cursor), `source` (`web`, `watch`, `api:<token name>`, `browser:<name>`), `kind`
  (`page`, `wiki`, `site`, `vista`), `started_at` (actual start), `quality` (`ok`, `http`,
  `bloccata` = blocked, `errore` = error, `vuota` = empty, `parziale` = partial),
  `manifest_sha` (fingerprint of the manifest), `rfc3161_at` (time of the timestamp),
  `verify_code` (public verification code), `sealed_at` and `sealed_ots` (late seal), `tappa`
  (which step the capture is on).
- `snapshots_fts` — FTS5 index (`title`, `url`, `body`, `tags`, `note`); `snapshots_vocab` —
  the words it contains, used to find related forms.
- `watches` — watched URLs: `url`, `title`, `every_hours`, `last_run`, `last_short`, `enabled`.
- `api_tokens` — API tokens: only the SHA-256 fingerprint, `scopes`, `last_used`, `uses`,
  `revoked`.
- `wayback` — for each capture, the latest comparison with the Internet Archive: copies found,
  outcome, text of the copy.
- `wiki_pages` — Wikipedia articles with archived revisions (`lang`, `pageid`, `title`,
  `wikiwho`: consent to attribution for that article).
- `wiki_revisions` — archived revisions: `revid`, date, author, comment, size, the `sha1`
  published by Wikipedia, `sha1_ok`, `sha256_wikitext`, tags, and the capture (`short`) that
  contains them.
- `wiki_jobs` — revisions requested by a queued acquisition.
- `site_jobs`, `site_estimates` — options of site captures and results of the estimates.
- `site_pages` — every resource of a site: URL, local path, type, HTTP status, size, SHA-256,
  text fingerprint (`text_hash`); `site_pages_fts` — search in the text of the pages.
- `wiki_watches`, `site_watches` — watched articles and sites; `snapshots.summary` — summary of
  the changes since the previous version (JSON).

The files of each capture live in `<DATA_DIR>/<short>/` and are publicly exposed as
`<ARCH_URL>/<short>/` (normally `/archives/`) through a symlink. Pages sent from the browser
(`vista`) are the exception: no symlink, they open through `vista.php` after login.

## Installation

```bash
git clone https://github.com/Indr1d-C0ld/Snapper.git
cd Snapper

# 1. Application files
sudo mkdir -p /var/www/html/snapper
sudo cp -r app/. /var/www/html/snapper/
sudo cp app/config.sample.php /var/www/html/snapper/config.php
sudoedit /var/www/html/snapper/config.php     # review the paths

# 2. Data and database
sudo install -d -o www-data -g www-data /srv/snapshots /var/www/html/archives
sudo -u www-data php /var/www/html/snapper/migrate.php   # creates/updates the schema

# 3. Credentials (outside the document root)
sudo mkdir -p /etc/snapper
sudo cp deploy/auth.php.sample /etc/snapper/auth.php
php -r 'echo password_hash("YOUR-PASSWORD", PASSWORD_BCRYPT), PHP_EOL;'
sudoedit /etc/snapper/auth.php                 # paste the hash; optional: totp_secret
sudo chown root:www-data /etc/snapper/auth.php && sudo chmod 640 /etc/snapper/auth.php

# 4. Apache: archive sandbox
sudo cp deploy/apache-archives.conf.sample /etc/apache2/conf-available/snapper-archives.conf
sudo a2enmod headers && sudo a2enconf snapper-archives && sudo systemctl reload apache2

# 5. Permissions
sudo bash /var/www/html/snapper/snapper-perms.sh --fix

# 5b. Isolated browser (recommended; --remove takes it away)
sudo bash deploy/install-browser.sh

# 6. Log rotation (worker.log collects all of Chromium's stderr:
#    without rotation it grows without limit)
sudo cp deploy/logrotate-snapper.conf.sample /etc/logrotate.d/snapper
sudo logrotate -d /etc/logrotate.d/snapper     # dry run

# 7. (Optional) cron for queue + watches + backup, as the www-data user
#    */5 * * * * /var/www/html/snapper/cron-snapper.sh >> /srv/snapshots/cron.log 2>&1
#    17 3  * * * /var/www/html/snapper/backup.sh        >> /srv/snapshots/backup.log 2>&1
```

These instructions use the default paths. To change them, read on.

## Configuration

Everything is in `config.php`, which contains only values. The web app, the shell scripts and
the installation programs all read them from there.

| Value | Default | What it is for |
|---|---|---|
| `DATA_DIR` | `/srv/snapshots` | captures, database, logs |
| `ARCH_DIR` | `/var/www/html/archives` | links to the browsable copies |
| `APP_URL` | `/snapper` | path of the application on the site; `''` if it sits at the root |
| `ARCH_URL` | `/archives` | path of the copies on the site |
| `PUBLIC_URL` | derived from Apache | address used for the links in the report |
| `AUTH_FILE` | `/etc/snapper/auth.php` | user, password hash, TOTP secret |
| `HSTS_MAX_AGE` | not set | HSTS seconds |
| `MAX_CONCURRENCY` | `2` | simultaneous captures |

**Other folders or addresses.** Besides `config.php`, adapt the Apache configuration (the two
`Define` lines and the `Alias` ones), the paths in `/etc/logrotate.d/snapper` and the cron
lines. If the application folder changes, tell the installation and upgrade scripts:

```bash
sudo SNAPPER_APP=/opt/snapper bash deploy/install-browser.sh
sudo SNAPPER_APP=/opt/snapper bash deploy/aggiorna.sh
```

`aggiorna.sh` checks the pages on `http://127.0.0.1`. If Snapper lives in a name-based virtual
host, add `SNAPPER_WEB=https://evidence.example.org/snapper`.

Changing `APP_URL` when there are captures already breaks the verification links written in the
old reports: you need a redirect from the previous path, and the reports can be regenerated.

**HSTS.** It tells the browser to use only HTTPS with this hostname. It applies to the whole
host, on every port and for every other service, and the browser remembers it until it
expires. Start with `300`, check that everything still answers, then move to `31536000`.
Snapper sends it only from its own pages and only over HTTPS.

**Configuration from before 25 December 2026.** It also contained the functions now in
`nucleo.php`. It still works, but it does not receive fixes to those functions and its cookie
is only valid for `/snapper/`. To move to the short form, after upgrading:

```bash
sudo -u www-data php deploy/accorcia-config.php /var/www/html/snapper/config.php > /tmp/config.new
diff /var/www/html/snapper/config.php /tmp/config.new
sudo cp /var/www/html/snapper/config.php /root/config.php.before
sudo cp /tmp/config.new /var/www/html/snapper/config.php
```

The tool refuses to produce it if the values do not match or if it finds functions added by hand.

## Upgrading

From the clone, prepare a folder with the fingerprints of the installed version:

```bash
bash deploy/pacchetto.sh <installed commit> /tmp/snapper-upgrade
```

Copy it to the server and run there:

```bash
sudo bash snapper-upgrade/deploy/aggiorna.sh
```

`aggiorna.sh` stops if it finds changes made by hand; it makes a test capture with a copy of
the code and the database; it saves code and database in `/var/backups/snapper-aggiornamenti/`;
it upgrades the schema, the code and the isolated browser; then it repeats the capture. If
anything goes wrong after the backup, it puts the previous code back on its own. With `--prova`
it only runs the rehearsal, with `--torna-indietro` it restores the latest backup. Archived
captures, `config.php` and `/etc/snapper` are not touched.

## Wikipedia

The **Wikipedia** tab: paste the address of an article (any language; links with `?oldid=` or
`?diff=` work too) to open its history, which can be filtered by date, author and minimum
change, hiding minor edits, bots, reverts and undone edits. Every row is annotated: reverts
(`mw-rollback`, `mw-undo`, `mw-manual-revert` tags), edits undone later (`mw-reverted`),
returns to a text identical to an earlier revision (same sha1), bots, unregistered authors.

You can acquire the selected revisions, the latest N, a date range, all the edits by one
author, or the version in force on a given date (50 at a time at most; those already archived
are skipped). Each acquisition is an immutable capture:

| File | Content |
|---|---|
| `rev/<revid>/wikitext.txt` | the exact source text, checked against the sha1 published by Wikipedia |
| `rev/<revid>/index.html` | the rendered revision, browsable offline |
| `rev/<revid>/page.css` | the revision's styles (TemplateStyles and inline styles turned into classes) |
| `rev/<revid>/meta.json`, `parse.json` | metadata; sections, categories, external links, templates |
| `assets/` | Wikipedia's style sheets and images, downloaded once per capture |
| `SHA256SUMS`, `SHA256SUMS.ots`, `bundle.zip` | manifest, timestamp, archive |

Verification does not depend on Snapper: `sha1sum rev/<revid>/wikitext.txt` must match the sha1
that Wikipedia's API returns for that revision.

**Isolation.** The copies contact nothing outside: images and styles are local, links to
articles already archived point to the local copy, all the others are made inert (the address
stays readable on hover). Inline styles become classes: the archives' CSP originally did not
allow `unsafe-inline` (since 2026-10-20 it does, for styles only), and the conversion stays
because it works with any CSP.

**Stated limit.** Wikipedia rebuilds old revisions with today's templates and images: the
wikitext is exact, the visual rendering of an old revision is an approximation, and the page
says so.

Snapper only contacts `<language>.wikipedia.org` and Wikimedia's media hosts, serially, with
the `maxlag` parameter and a User-Agent carrying this repository's URL.

### Comparison desk

From an article's dossier you pick two archived revisions, A and B. The comparison reads the
captured files, not Wikipedia.

| Tab | Content |
|---|---|
| Testo, Affiancato (text, side by side) | differences word by word (or sentence by sentence), with moved passages recognised as such |
| Wikitesto (wikitext) | the source: hidden comments, parameters, categories; citations that were only reformatted can be ignored |
| Struttura (structure) | sections (new, removed, renamed, moved), notes and source domains, infobox field by field, templates with maintenance notices, categories, links, images |
| Dinamiche (dynamics) | size over time with reverts, alternation between identical versions (same sha1) with who restores and who gets undone, authors with bytes added and removed |
| Attribuzione (attribution) | who wrote each fragment and when (WikiWho), coloured by year of insertion |

The comparison has two levels, like MediaWiki's: first the blocks (paragraphs, list items,
table rows; wikitext lines), then the words inside the changed blocks. The algorithm is Myers'
linear-space one, with a time cap; it was tested on thousands of random cases against the
longest common subsequence computed by brute force. Below each comparison: the edits made on
Wikipedia in between, with author and comment.

**Attribution.** WikiWho is a research service on Wikimedia Cloud: it receives the language and
ids of the analysed revisions, which reveals which article you are studying. It is enabled
article by article with an explicit click, and that is recorded in the audit log. WikiWho's
fragments (lower case, no spaces) are realigned to the archived wikitext.

**Dossier export.** A new capture with the original captures copied intact (including the
manifests and timestamps from the day of acquisition), the comparisons already computed between
consecutive revisions and between the first and the last, the timeline, a new timestamped
manifest and the ZIP. It opens in an ordinary browser.

The dynamics read at most the latest 5,000 edits of an article (6-hour local copy in
`<DATA_DIR>/.wikicache`).

## Entire sites

The **Siti** tab. Enter the starting address and pick a profile (this section only, cautious
entire site, documentation, blog without archives and tags), or adjust filters and limits:

| Group | Options |
|---|---|
| Scope | under the path, the whole host, host and subdomains; included and excluded directories |
| Limits | link depth, pages, MB, minutes |
| Types | images, styles, fonts, scripts, PDFs, documents, audio and video, archives |
| Addresses | inclusion and exclusion regular expressions, parameters to ignore (tracking, sessions) |
| Traps | calendars, sort orders, logins and carts, repeated paths, too many variants of the same page |
| External resources and courtesy | external resources needed by the page yes/no (external links are never followed), robots.txt, pause, bandwidth |

**Stima prima** (estimate first) only reads the pages, for a few minutes, and reports the
number of pages, estimated size, most populated directories, traps and blocked requests. From
the API: `POST ?a=site {url, preset}`; from the bot: `/sito <url> [profile]`.

**Anti-SSRF barrier in the crawler.** A crawler follows links chosen by others, so the check
does not stop at the starting address: every request, and every step of every redirect,
resolves the name and is refused if even one address is not public, or is the server's own
public IP (derived from Apache's ServerName/ServerAlias); the connection goes to the very
address that was checked (against DNS rebinding) and is checked again afterwards; http/https
only, on web ports. It does not replace a network barrier in the kernel, which is still
advisable. The pages' JavaScript is not executed.

Each site becomes a capture with the browsable copy in `site/<host>/` (links rewritten to the
local copies, external and undownloaded ones made inert, scripts removed, inline styles moved
to files because of the archives' CSP), the **WARC** (`warc/<code>.warc.gz`, every HTTP
exchange as it crossed the network) with its CDXJ index, the index of the pages, `pagine.json`,
the timestamped manifest and the ZIP.

The queue has two lanes: one site at a time, without taking the slots of page captures.

## Watching, versions, WARC viewer, JavaScript

**Watched articles.** From an article's dossier: a check every N hours. New revisions are
acquired (only the latest, or all of them) and compared with the one last seen; the summary
(edits and authors, reverts, words, sources and domains that disappeared, sections, maintenance
notices, infobox) arrives in the bot with a link to the comparison desk. The first check only
sets the starting point.

**Watched sites and versions.** From a site's details: a new download every N hours with the
same options, compared with the previous one. A page counts as changed if its **text** changes,
not its code: dates, tokens and version numbers inserted by the server on each request do not
count. The comparison shows new, missing and changed pages, and the text differences of each.

**WARC viewer.** Every response as the server sent it, with headers and recomputed
fingerprints, downloadable as a raw record. The content is shown in a frame with the same
sandbox as the archives (no scripts, anonymous origin); its resources are authorised by an
expiring signature, not by the session, and links lead to the other records in the WARC.

**JavaScript mode.** For dynamically built sites: every page is rendered by Chromium, and every
browser connection goes through `egress-proxy.py`, which applies the crawler's rules (public
addresses only, never the server itself, connection to the checked address, web ports).
Chromium can neither bypass the proxy (even loopback goes through it) nor resolve names on its
own. The WARC keeps both the original response and the rendered page (`conversion` record).

## Filtering proxy for every capture

Single-page captures go through `egress-proxy.py` too. Checking the starting address is not
enough: afterwards, redirects, page resources and JavaScript can take the browser and the other
tools to the local network. For each capture `worker.sh` starts the proxy and routes everything
through it: Chromium with explicit parameters (even loopback goes through the proxy, no name
resolution of its own), curl, wget, w3m and ots through the standard proxy variables. If the
proxy does not start, the capture stops.

Connections that did not happen end up in `richieste-bloccate.txt`, included in the manifest,
in three groups: page requests blocked for safety (only these produce a warning in the
capture's record), the browser's own connections (for example Google's push channel, port 5228)
and names the network's DNS does not resolve (typically ad filters). It can be turned off with
`WORKER_PROXY = false` in `config.php`.

## API and Telegram bot (optional)

To archive without opening the web interface: forward a link to the bot, and its "⏳ In
sviluppo" message turns into the outcome of the capture (title, HTTP, SHA-256, OpenTimestamps
status, link). The bot also warns you when a watched page changes beyond a threshold
(`DIFF_THRESHOLD`, default 1%) and when a scheduled re-capture fails. Commands: `/cerca`
(search), `/ultimi` (latest), `/prova` (one capture), `/osserva` (watch), `/stato` (status),
`/aiuto` (help).

```bash
# api.php and api-token.php are already in app/; the Apache configuration of step 4
# restricts api.php to loopback. Then create a NEW bot with @BotFather and:
sudo bash deploy/install-bot.sh
```

The script asks for the bot's token without showing it, pairs your chat when you send
`/start`, creates the API token, tests it, writes `/etc/snapper/bot.env` (root, 600) and starts
the service.

**Security.** `api.php` only answers `127.0.0.1`/`::1`, checked twice: `Require local` in
Apache and again in PHP (from outside: 404). If there is a reverse proxy in front of Apache *on
the same machine*, external requests arrive from loopback: in that case this barrier does not
hold and must be reviewed. Tokens are 32 random bytes, with only their fingerprint in the
database; they are accepted only in the `Authorization: Bearer` header (in the query string:
400). `capture` / `read` scopes per token, same anti-SSRF validation as the interface, at most
60 captures per hour per token. The bot only answers paired chats and runs as an ephemeral
systemd user with no access to the data.

| Action | Method | Scope | |
|---|---|---|---|
| `?a=capture` | POST `{url, title?}` | capture | archives (same URL within 10 min: returns the existing capture) |
| `?a=watch` | POST `{url, every_hours, title?}` | capture | watches and re-captures periodically |
| `?a=status&short=` | GET | read | status of a capture |
| `?a=recent&limit=` | GET | read | latest captures |
| `?a=search&q=` | GET | read | the same [search](#searching) as the interface, by relevance, with excerpts; `suggestion` if nothing is found |
| `?a=events&since=` | GET | read | captures finished after the `done_at\|short` cursor |
| `?a=health` | GET | read | queue, archive, OTS, latest backup, disk, captures by origin |

```bash
sudo -u www-data php /var/www/html/snapper/api-token.php list
sudo -u www-data php /var/www/html/snapper/api-token.php create integration --scopes=read
sudo -u www-data php /var/www/html/snapper/api-token.php revoke telegram-bot
```

## Evidential value

Besides the manifest, every finished capture produces:

| File | Content |
|---|---|
| `SHA256SUMS.ots` | OpenTimestamps timestamp, anchored to Bitcoin after a few hours |
| `SHA256SUMS.tsr` | RFC 3161 timestamp from a timestamping authority, valid at once |
| `verbale.pdf` | the report: capture data, fingerprints, timestamps, verification instructions, QR code |

**RFC 3161 timestamp.** Snapper asks DigiCert and, if it does not answer, Sectigo; only a
fingerprint is sent. The timestamp is kept only if it passes verification. The authorities can
be changed with `TSA_URLS` in `config.php`; `[]` turns it off. It is not an eIDAS qualified
timestamp. Captures marked "Da rivedere" do not get one.

**Report.** Chromium prints it without scripts and without network, in the isolated service if
installed. It is not in the manifest, because it quotes the manifest's fingerprint, and it can
be regenerated. It is a technical summary, not an expert opinion.

**Public verification.** `verifica.php` needs no login, but it only shows a capture to those
who have its random 128-bit code, printed in the report. Whoever has the code sees title,
address, date, fingerprints and timestamps, and can download manifests, timestamps and report.
The files to be checked stay in their browser, which computes the fingerprint. Those who would
rather not trust the page can use the commands in the report:

```bash
sha256sum -c SHA256SUMS
openssl ts -verify -data SHA256SUMS -in SHA256SUMS.tsr -CAfile /etc/ssl/certs/ca-certificates.crt
ots verify SHA256SUMS.ots
```

**Late seal.** For captures made without a manifest, or with a partial one, `SIGILLO.sha256`
collects the fingerprints computed today, with both timestamps. It proves that the files
existed, identical, on the date of the seal; it does not prove the date of capture, and the
report says so. The captured files are not modified.

```bash
sudo -u www-data php /var/www/html/snapper/prova.php sigilla --tutte      # seal, only where needed
sudo -u www-data php /var/www/html/snapper/prova.php controlla --tutte    # check fingerprints and timestamps
sudo -u www-data php /var/www/html/snapper/prova.php verbale <code>       # regenerate the report
sudo -u www-data php /var/www/html/snapper/prova.php codice <code>        # revoke the verification link
```

`controlla` exits with 1 if it finds a missing or modified file, or an invalid timestamp.

## Browser extension

The `estensione/` folder works in Chrome, Chromium, Edge and Brave (from version 121) and in
Firefox (from 128).

1. **Install it.** Chrome and derivatives: `chrome://extensions`, "Developer mode", "Load
   unpacked", and choose the folder. Firefox: `about:debugging#/runtime/this-firefox`, "Load
   Temporary Add-on", and choose `manifest.json`. Firefox removes it when it closes: to keep it,
   it has to be signed by Mozilla (`web-ext sign`, even without publishing it).
2. **Connect it.** In Snapper, on the "Estensione" page: give the browser a name and create the
   code, then paste it into the extension's options. The browser asks permission for that one
   site.

| | Dal server (from the server) | Ciò che vedo (what I see) |
|---|---|---|
| Who opens the page | Snapper | your browser, with your logins |
| Files | image, PDF, text, DOM, WARC, static copy | image, PDF, text, single-file page |
| What it proves | what the site sent to the server | what your browser sent, and when |
| Access to the files | like other captures | only after logging in to Snapper |

"Ciò che vedo" is for pages behind a login or that block robots. It is weaker as evidence,
because whoever archives controls their own browser: the report and the verification page say
so.

- Scripts, frames from other sites and whatever is typed in form fields are removed from the
  copy; the latter does not appear in the image either. **All the rest of the page is sent**,
  personal data included.
- Images and styles from other sites enter the copy only with an optional permission, in the
  options. Without it they stay in the image, and the capture reports how many are missing.
- The image goes up to 15,000 pixels in height. The tab must stay visible while it is taken.
- A browser's code only allows adding captures and asking whether an address is already
  archived. The API does not accept it. It can be revoked from the same page.
- When the panel opens, Snapper receives the page's address, to say whether it is already in
  the archive. Nothing else is sent without a click.

## WACZ export

The "WACZ" button in the record of a capture with a WARC downloads a single file (WACZ 1.1.1),
to be opened in [ReplayWeb.page](https://replayweb.page) or with other compatible tools. From
the command line:

```bash
sudo -u www-data php /var/www/html/snapper/prova.php wacz <code> /path/capture.wacz
```

The WARC is identical to the archived one, byte for byte. The `snapper/` folder contains the
manifest, the timestamps and the report. The limit is 4 GB.

ReplayWeb.page may show "1 invalid" next to the hashes. It refers to the list of pages: in its
code that check is off by default, and a hash that was not computed counts as invalid. The
package's hashes can be checked with `sha256sum` against `datapackage.json`.

## Comparison with the Wayback Machine

In a page's record, "Cerca una copia" (find a copy) asks the Internet Archive for the copies
closest to the date of the capture and compares the closest one with the HTML kept in the WARC:
identical, or how many words they share and what differs. It is a check that does not depend on
this server. A difference is not an anomaly: pages change on their own.

- It only starts on request. The Internet Archive receives the page's address and the server's
  IP.
- "Chiedi una copia nuova" (ask for a new copy) opens their form: the page becomes public in
  their archive.
- It is not available for pages sent from the browser, which may be private.
- It needs the PHP `curl` and `dom` extensions (`php-curl`, `php-xml`).

## Optional tools

| Tool | What it is for | If missing |
|---|---|---|
| `monolith` | faithful self-contained HTML (see below) | falls back to the post-JavaScript DOM |
| `poppler-utils` | text and preview of archived PDFs | the PDF is kept, but not searchable |
| `tesseract` | fallback OCR for pages without text | no text for those pages |
| ImageMagick (`compare`,`convert`,`identify`) | visual diff between versions | no `diff.png` / `diff_pct` |
| `openssl`, `curl` | RFC 3161 timestamp | only hashes and OpenTimestamps |
| `qrencode` | QR code in the report | the written address remains |
| `ots` (opentimestamps-client) | timestamp on `SHA256SUMS` | only hashes, no timestamp |

`monolith` is not in Debian's apt: the official binary is at
`github.com/Y2Z/monolith/releases`. The worker looks for it in the `PATH` (`/usr/local/bin`
included). Tested with v2.10.1:

```bash
curl -fLo /tmp/monolith https://github.com/Y2Z/monolith/releases/download/v2.10.1/monolith-gnu-linux-x86_64
echo '663ca914b078e91d5a854b4a07e913c613bbbcfe8fb11a24da1a6ab23c9205df  /tmp/monolith' | sha256sum -c
sudo install -o root -g root -m 755 /tmp/monolith /usr/local/bin/monolith && rm /tmp/monolith
```

`ots` **is not in apt** (`python3-opentimestamps` is only the library, it does not provide the
command) and **must not be installed with `pip`/`pipx --user` as root**: it would end up in a
home that `www-data`, which is the user running it from the worker, cannot reach.

```bash
sudo bash deploy/install-ots.sh
```

It creates a dedicated venv in `/opt/opentimestamps`, a symlink at `/usr/local/bin/ots`
(already in the `PATH` with which `save.php`/`resnap.php`/`drain.php` start the worker), and
ends with a real test timestamp made as `www-data`. Once installed, the worker detects it on
its own. Timestamps stay pending until they are confirmed on Bitcoin (usually a few hours). To
complete them **automatically** there is `app/ots-upgrade.sh`, a cron job **separate** from the
queue's and infrequent on purpose (the calendar servers are free public infrastructure):

```
0 */6 * * * /var/www/html/snapper/ots-upgrade.sh >> /srv/snapshots/ots-upgrade.log 2>&1
```

Or by hand: `sudo -u www-data ots upgrade <short>/SHA256SUMS.ots`.

## Tests

```bash
python3 -m unittest discover -s tests -v
```

A local site acts as the target, with no external network: capture, WARC, hostile pages,
cookies, quality, isolated service, timestamps (with a local authority), report, verification,
seal and `worker.sh` from start to finish. Chromium also opens every page of the interface and
reports any CSP violation. On GitHub Actions they run as an unprivileged user with the sandbox
active; Debian 13 containers test upgrades from the published versions and an installation
where every path is different.

## Licence

GPL-3.0-or-later. See [`LICENSE`](LICENSE).
