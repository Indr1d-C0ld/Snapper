#!/usr/bin/env python3
"""Snapper - cattura di una pagina in UNA sola sessione di Chromium.

La pagina si apre una volta, dal suo indirizzo vero, e da quella sessione
nascono tutti gli artefatti, coerenti fra loro:

    shot.png      pagina intera (fino a un tetto)      thumb.webp  miniatura
    page.pdf      stampa                               text.txt    testo visibile
    dom.html      DOM dopo il JavaScript               capture.json  metadati
    pagina.warc.gz, pagina.cdxj   ogni risposta ricevuta dal browser

Non si apre mai una copia da disco: da file:// molti siti si rompono e, peggio,
la pagina potrebbe incorporare file del server e farli finire nello screenshot.

Uso:
    capture.py run <cartella> <url> [--proxy-port N] [--proxy-socket P]
                   [--service S] [--max-height PX] [--dom-only] [--settle MS]
    capture.py serve        richiesta JSON su stdin, file su stdout
                            (snapper-browser@.service: nessuna rete, nessun dato)

Con --service e --proxy-socket esistenti il browser gira nel servizio isolato;
altrimenti gira qui, con la sandbox di Chromium. Solo libreria standard.
Esce con 0 se la cattura e' riuscita (il giudizio di qualita' sta in capture.json).
"""

import argparse
import base64
import gzip
import hashlib
import json
import math
import os
import re
import select
import shutil
import signal
import socket
import struct
import subprocess
import sys
import tempfile
import threading
import time
import uuid
import zlib
from urllib.parse import urlsplit

LOAD_TIMEOUT = 45           # s: attesa massima dell'evento load
IDLE_QUIET = 1.0            # s senza richieste in corso = rete quieta
IDLE_MAX = 10               # s: attesa massima della quiete di rete
SCROLL_MAX = 15             # s: tempo massimo per scorrere la pagina
WIDTH, VIEW_H = 1366, 900
BODY_MAX = 25 * 1024 * 1024         # corpo di una risposta nel WARC
BODIES_MAX = 200 * 1024 * 1024      # somma dei corpi nel WARC
FILES_OUT = ("shot.png", "thumb.webp", "page.pdf", "dom.html", "text.txt",
             "pagina.warc.gz", "pagina.cdxj", "capture.json")
HTML_MAX = 8 * 1024 * 1024
FILE_MAX = 512 * 1024 * 1024
SERVICE_TIMEOUT = 240


class Fail(Exception):
    pass


# ---- JavaScript eseguito nella pagina -------------------------------------

SCROLL_JS = """(async (maxH, budget) => {
  const t0 = Date.now(), step = Math.max(200, innerHeight - 100);
  for (let y = 0; y < Math.min(maxH, document.documentElement.scrollHeight) && Date.now() - t0 < budget; y += step) {
    scrollTo(0, y);
    await new Promise(r => setTimeout(r, 150));
  }
  scrollTo(0, 0);
  return true;
})(%d, %d)"""

# Banner dei cookie: si preme SOLO un pulsante di rifiuto, mai uno di consenso.
REJECT_JS = r"""(() => {
  const SEL = ['#onetrust-reject-all-handler', '#CybotCookiebotDialogBodyButtonDecline', '.iubenda-cs-reject-btn',
    '#didomi-notice-disagree-button', '.didomi-continue-without-agreeing', '.cky-btn-reject', '.cmplz-deny',
    '[data-testid="uc-deny-all-button"]', '.fc-cta-do-not-consent', '#tarteaucitronAllDenied2', '.osano-cm-denyAll'];
  const RE = new RegExp('^(' + [
    '(reject|decline|refuse|deny)( all| optional| non-essential| additional| cookies| all cookies| optional cookies| non-essential cookies| additional cookies)?',
    'i (do not|don.t) (agree|accept|consent)', 'do not (agree|accept|consent)', 'continue without (accepting|agreeing|consent)',
    '(use |accept )?(only )?(strictly )?(necessary|essential) (cookies )?only', 'only (necessary|essential)( cookies)?',
    'rifiuta( tutt[oie])?( i cookie)?( e chiudi)?', 'rifiuto', 'non accetto', 'continua senza accettare',
    '(accetta |usa )?solo (i )?(cookie )?(necessari|tecnici|essenziali)',
    '(tout )?refuser( tout| et fermer)?', 'continuer sans accepter', '(alle(s)? )?ablehnen', 'nur (notwendige|erforderliche)( cookies)?',
    'rechazar( todo| todas| todas las cookies)?', 'rejeitar( tudo| todos)?'].join('|') + ')$', 'i');
  const CTX = /cookie|consen[ts]|privacy|gdpr|datenschutz|partner/i;
  const vis = e => { const r = e.getBoundingClientRect(), s = getComputedStyle(e);
    return r.width > 4 && r.height > 4 && s.visibility !== 'hidden' && s.display !== 'none'; };
  const roots = [document];
  for (let i = 0; i < roots.length && i < 400; i++)
    for (const e of roots[i].querySelectorAll('*')) if (e.shadowRoot) roots.push(e.shadowRoot);
  const safe = e => !(e.tagName === 'A' && /^https?:/.test(e.href) && e.href.split('#')[0] !== location.href.split('#')[0]);
  for (const r of roots) for (const s of SEL) { const e = r.querySelector(s); if (e && vis(e) && safe(e)) { e.click(); return s; } }
  for (const r of roots) for (const e of r.querySelectorAll('button,a,[role=button],input[type=button],input[type=submit]')) {
    const t = (e.innerText || e.value || e.getAttribute('aria-label') || '').replace(/\s+/g, ' ').replace(/[→›»×.!]+$/, '').trim();
    if (!t || t.length > 60 || !RE.test(t) || !vis(e) || !safe(e)) continue;
    let p = e, ok = false;
    for (let i = 0; i < 8 && p; i++, p = p.parentElement || (p.getRootNode() && p.getRootNode().host))
      if (p !== document.body && p !== document.documentElement && CTX.test((p.innerText || '').slice(0, 4000))) { ok = true; break; }
    if (!ok && window !== top && CTX.test((document.body.innerText || '').slice(0, 4000))) ok = true;
    if (ok) { e.click(); return t; }
  }
  return null;
})()"""

# Se non c'e' un rifiuto, il riquadro si nasconde soltanto (nessun consenso dato).
# Un muro "accetta o abbonati" resta com'e'.
HIDE_JS = r"""(() => {
  const CTX = /cookie|gdpr|consenso|consent/i, PAY = /abbon|subscri|sign in|accedi|log ?in/i;
  const FR = /consent|cookie|cmp|sp_message|gdpr/i, out = [];
  let wall = false;
  for (const e of document.querySelectorAll('body *')) {
    const s = getComputedStyle(e);
    if (s.position !== 'fixed' && s.position !== 'sticky') continue;
    const r = e.getBoundingClientRect(), t = (e.innerText || '').slice(0, 6000);
    if (r.width * r.height < 8000 || s.display === 'none' || s.visibility === 'hidden') continue;
    const f = e.tagName === 'IFRAME' ? e : e.querySelector('iframe');
    const fr = f && FR.test([f.id, f.name, f.title, f.src].join(' '));
    if (CTX.test(t) && /abbon|subscri/i.test(t) && r.height > 150) wall = true;
    if (PAY.test(t) || !(fr || (t.length < 5000 && CTX.test(t)))) continue;
    e.style.setProperty('display', 'none', 'important');
    out.push(e.tagName.toLowerCase() + (e.id ? '#' + e.id : ''));
  }
  // i banner bloccano anche lo scorrimento: senza sblocco l'immagine si ferma alla prima schermata
  if (out.length) for (const e of [document.documentElement, document.body])
    for (const [k, v] of [['overflow', 'visible'], ['position', 'static'], ['height', 'auto'], ['max-height', 'none']])
      e.style.setProperty(k, v, 'important');
  return {out: out.slice(0, 10), wall};
})()"""

# ---- giudizio di qualita' ---------------------------------------------------

BOT_RE = re.compile(
    r"enable js and disable any ad blocker|just a moment|checking your browser|verify(ing)? (that )?you are (a )?human"
    r"|are you a robot|unusual traffic|access denied|attention required|pardon our interruption|request unsuccessful"
    r"|verifica di (non )?essere|non sei un robot|captcha|enable javascript and cookies to continue", re.I)
APP_RE = re.compile(
    r"application error: a client-side exception|this site can.t be reached|err_[a-z_]{4,}"
    r"|you need to enable javascript to run this app|something went wrong", re.I)


def judge(text, http, flat):
    """(verdetto, motivo): 'ok', 'http', 'bloccata', 'errore', 'vuota'."""
    t = " ".join(text.split())
    if len(t) < 1500 and BOT_RE.search(t):
        return "bloccata", "il sito ha mostrato un controllo anti-bot al posto del contenuto"
    if len(t) < 600 and APP_RE.search(t):
        return "errore", "la pagina mostra un errore dell'applicazione al posto del contenuto"
    if len(t) < 40 and http in (401, 403, 429, 503):
        return "bloccata", f"il sito ha rifiutato l'accesso (HTTP {http})"
    if len(t) < 40 and flat >= 0.995:
        return "vuota", "la pagina risulta vuota"
    if http and http >= 400:
        return "http", f"il server ha risposto HTTP {http}: la copia potrebbe essere una pagina di errore"
    return "ok", ""


def png_flatness(png):
    """Quota del colore piu' frequente in un PNG a 8 bit RGB/RGBA (per quelli piccoli)."""
    pos, idat, w, h, ct = 8, b"", 0, 0, 0
    while pos < len(png):
        n, kind = struct.unpack(">I4s", png[pos:pos + 8])
        data = png[pos + 8:pos + 8 + n]
        if kind == b"IHDR":
            w, h, depth, ct = struct.unpack(">IIBB", data[:10])
            if depth != 8 or ct not in (2, 6):
                return 0.0
        elif kind == b"IDAT":
            idat += data
        pos += 12 + n
    bpp = 3 if ct == 2 else 4
    raw, stride, prev, count = zlib.decompress(idat), w * bpp, bytearray(w * bpp), {}
    for y in range(h):
        f = raw[y * (stride + 1)]
        row = bytearray(raw[y * (stride + 1) + 1:(y + 1) * (stride + 1)])
        for i in range(stride):
            a = row[i - bpp] if i >= bpp else 0
            b = prev[i]
            c = prev[i - bpp] if i >= bpp else 0
            if f == 1:
                p = a
            elif f == 2:
                p = b
            elif f == 3:
                p = (a + b) >> 1
            elif f == 4:
                q = a + b - c
                pa, pb, pc = abs(q - a), abs(q - b), abs(q - c)
                p = a if pa <= pb and pa <= pc else (b if pb <= pc else c)
            else:
                break
            row[i] = (row[i] + p) & 255
        prev = row
        for i in range(0, stride, bpp):
            k = bytes(row[i:i + 3])
            count[k] = count.get(k, 0) + 1
    return max(count.values()) / max(1, w * h)


# ---- WARC -------------------------------------------------------------------

def b32sha1(b):
    return "sha1:" + base64.b32encode(hashlib.sha1(b).digest()).decode()


def surt(url):
    u = urlsplit(url)
    host = ",".join(reversed(re.sub(r"^www\d?\.", "", (u.hostname or "")).split(".")))
    port = re.search(r":(\d+)$", u.netloc)
    return host + (f":{port[1]}" if port else "") + ")" + (u.path or "/").lower() + (f"?{u.query}" if u.query else "")


class Warc:
    """Stesso formato di CrawlWarc (crawllib.php): lo legge replay.php."""

    def __init__(self, path, cdx, url):
        self.path, self.cdx_path, self.cdx = path, cdx, []
        self.f = open(path, "wb")
        self.n = 0
        self._write("warcinfo", None, "application/warc-fields", (
            "software: Snapper (cattura di pagina, Chromium DevTools)\r\nformat: WARC File Format 1.1\r\n"
            "description: " + url.replace("\r", " ").replace("\n", " ") + "\r\n"
            "note: risposte come consegnate al motore del browser; corpi gia' decompressi, "
            "intestazioni di codifica originali in X-Archive-Orig-*\r\n").encode(), {})

    def _write(self, kind, uri, ctype, block, extra):
        rid = f"<urn:uuid:{uuid.uuid4()}>"
        h = ["WARC/1.1", f"WARC-Type: {kind}", f"WARC-Record-ID: {rid}",
             "WARC-Date: " + time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())]
        if uri:
            h.append(f"WARC-Target-URI: {uri}")
        h += [f"{k}: {v}" for k, v in extra.items()]
        h += ["WARC-Block-Digest: " + b32sha1(block), f"Content-Type: {ctype}", f"Content-Length: {len(block)}"]
        gz = gzip.compress("\r\n".join(h).encode() + b"\r\n\r\n" + block + b"\r\n\r\n", 6)
        off = self.f.tell()
        self.f.write(gz)
        return rid, off, len(gz)

    def exchange(self, url, method, req_headers, resp, body, truncated):
        clean = lambda s: re.sub(r"[\r\n]+", " ", str(s))
        lines = [f"HTTP/1.1 {int(resp.get('status') or 0)} {clean(resp.get('statusText') or '')}".rstrip()]
        for k, v in (resp.get("headers") or {}).items():
            pre = "X-Archive-Orig-" if k.lower() in ("content-encoding", "transfer-encoding", "content-length") else ""
            lines += [f"{pre}{clean(k)}: {clean(x)}" for x in str(v).split("\n")]
        lines.append(f"Content-Length: {len(body)}")
        block = ("\r\n".join(lines) + "\r\n\r\n").encode("utf-8", "replace") + body
        extra = {"WARC-Payload-Digest": b32sha1(body)}
        if truncated:
            extra["WARC-Truncated"] = "length"
        rid, off, ln = self._write("response", url, "application/http;msgtype=response", block, extra)
        u = urlsplit(url)
        req = [f"{method} {u.path or '/'}{'?' + u.query if u.query else ''} HTTP/1.1", f"Host: {u.netloc}"]
        req += [f"{clean(k)}: {clean(v)}" for k, v in (req_headers or {}).items() if k.lower() != "host" and k[:1] != ":"]
        self._write("request", url, "application/http;msgtype=request",
                    ("\r\n".join(req) + "\r\n\r\n").encode("utf-8", "replace"), {"WARC-Concurrent-To": rid})
        self.cdx.append(surt(url) + time.strftime(" %Y%m%d%H%M%S ", time.gmtime()) + json.dumps({
            "url": url, "mime": (resp.get("mimeType") or "unk").lower(), "status": str(int(resp.get("status") or 0)),
            "digest": b32sha1(body), "length": str(ln), "offset": str(off), "filename": os.path.basename(self.path)}))
        self.n += 1

    def conversion(self, url, html):
        self._write("conversion", url, "text/html; charset=utf-8", html,
                    {"WARC-Refers-To-Target-URI": url, "WARC-Payload-Digest": b32sha1(html)})

    def close(self):
        self.f.close()
        with open(self.cdx_path, "w") as f:
            f.writelines(x + "\n" for x in sorted(self.cdx))


# ---- protocollo DevTools ------------------------------------------------------

class CDP:
    def __init__(self, rfd, wfd):
        self.rfd, self.wfd = rfd, wfd
        self.buf = bytearray()
        self.next_id = 0
        self.events = []
        self.session = None

    def _read(self, deadline):
        start = 0
        while True:
            i = self.buf.find(b"\0", start)
            if i >= 0:
                msg = bytes(self.buf[:i])
                del self.buf[:i + 1]
                return json.loads(msg)
            start = len(self.buf)
            left = deadline - time.monotonic()
            if left <= 0 or not select.select([self.rfd], [], [], left)[0]:
                return None
            chunk = os.read(self.rfd, 1 << 20)
            if not chunk:
                raise Fail("Chromium si e' chiuso (sandbox non disponibile o arresto anomalo)")
            self.buf += chunk

    def send(self, method, params=None, session=None):
        self.next_id += 1
        m = {"id": self.next_id, "method": method, "params": params or {}}
        if session:
            m["sessionId"] = session
        data = json.dumps(m).encode() + b"\0"
        try:
            while data:
                data = data[os.write(self.wfd, data):]
        except BrokenPipeError:
            raise Fail("Chromium si e' chiuso (sandbox non disponibile o arresto anomalo)") from None
        return self.next_id

    def call(self, method, params=None, timeout=30, session="main"):
        mid = self.send(method, params, self.session if session == "main" else session)
        deadline = time.monotonic() + timeout
        while True:
            msg = self._read(deadline)
            if msg is None:
                raise Fail(f"{method}: nessuna risposta in {timeout}s")
            if msg.get("id") == mid:
                if "error" in msg:
                    raise Fail(f"{method}: {msg['error'].get('message')}")
                return msg.get("result", {})
            if "method" in msg:
                self.events.append(msg)

    def wait(self, seconds):
        """Un evento entro `seconds`, o None."""
        if self.events:
            return self.events.pop(0)
        deadline = time.monotonic() + seconds
        while True:
            msg = self._read(deadline)
            if msg is None or "method" in msg:
                return msg


class Page:
    """Segue la pagina e i suoi iframe, e scrive ogni risposta nel WARC."""

    def __init__(self, cdp, warc):
        self.cdp, self.warc = cdp, warc
        self.req, self.inflight, self.children = {}, set(), []
        self.loaded = False
        self.main_frame = None
        self.main = None            # risposta del documento principale
        self.chain = []             # redirect del documento principale
        self.bodies = 0
        self.lost = 0
        self.failed = {}
        self.wall = False

    def attach(self, session):
        c = self.cdp
        for m, p in (("Network.enable", {"maxTotalBufferSize": BODIES_MAX, "maxResourceBufferSize": BODY_MAX}),
                     ("Target.setAutoAttach", {"autoAttach": True, "waitForDebuggerOnStart": True, "flatten": True}),
                     ("Runtime.runIfWaitingForDebugger", {})):
            c.send(m, p, session)

    def _record(self, r, resp, body, truncated=False):
        if self.warc and r["url"].startswith(("http://", "https://")):
            self.warc.exchange(r["url"], r["method"], r["headers"], resp, body, truncated)

    def handle(self, e):
        m, p, s = e["method"], e.get("params", {}), e.get("sessionId")
        key = (s, p.get("requestId"))
        if m == "Page.loadEventFired" and s == self.cdp.session:
            self.loaded = True
        elif m == "Page.javascriptDialogOpening":
            self.cdp.send("Page.handleJavaScriptDialog", {"accept": p.get("type") == "beforeunload"}, s)
        elif m == "Target.attachedToTarget":
            child = p["sessionId"]
            if p["targetInfo"]["type"] in ("iframe", "page"):
                self.children.append(child)
            self.attach(child)
        elif m == "Target.detachedFromTarget":
            gone = p.get("sessionId")
            self.children = [x for x in self.children if x != gone]
            self.inflight = {k for k in self.inflight if k[0] != gone}
        elif m == "Network.requestWillBeSent":
            is_main = p.get("type") == "Document" and s == self.cdp.session and p.get("frameId") == self.main_frame
            old = self.req.get(key)
            if old and p.get("redirectResponse"):
                self._record(old, p["redirectResponse"], b"")
                if is_main:
                    self.chain.append({"url": old["url"], "status": p["redirectResponse"].get("status")})
            q = p["request"]
            self.req[key] = {"url": q["url"].split("#")[0], "method": q["method"], "headers": q.get("headers"),
                             "main": is_main, "resp": None}
            if q["url"].startswith(("http://", "https://")):
                self.inflight.add(key)
        elif m == "Network.responseReceived" and key in self.req:
            r = self.req[key]
            r["resp"] = p["response"]
            if r["main"]:
                self.main = p["response"]
        elif m == "Network.loadingFinished":
            self.inflight.discard(key)
            r = self.req.pop(key, None)
            if not (r and r["resp"] and self.warc and r["url"].startswith(("http://", "https://"))):
                return
            body, trunc = b"", False
            if self.bodies >= BODIES_MAX or p.get("encodedDataLength", 0) > BODY_MAX:
                trunc = True
            else:
                try:
                    b = self.cdp.call("Network.getResponseBody", {"requestId": key[1]}, 15, s)
                    body = base64.b64decode(b["body"]) if b.get("base64Encoded") else b["body"].encode("utf-8", "surrogatepass")
                except Fail:
                    trunc = True
            self.lost += trunc
            self.bodies += len(body)
            self._record(r, r["resp"], body, trunc)
        elif m == "Network.loadingFailed":
            self.inflight.discard(key)
            r = self.req.pop(key, None)
            if r and not p.get("canceled"):
                h = urlsplit(r["url"]).hostname or r["url"][:60]
                self.failed[h] = self.failed.get(h, 0) + 1

    def pump(self, until, done=lambda: False):
        while time.monotonic() < until and not done():
            e = self.cdp.wait(min(0.25, max(0.0, until - time.monotonic())))
            if e:
                self.handle(e)

    def idle(self, limit):
        end, calm = time.monotonic() + limit, None
        while time.monotonic() < end:
            self.pump(time.monotonic() + 0.1)
            if self.inflight:
                calm = None
            else:
                calm = calm or time.monotonic()
                if time.monotonic() - calm >= IDLE_QUIET:
                    return True
        return False

    def js(self, expr, timeout=15, session="main", wait=False):
        r = self.cdp.call("Runtime.evaluate", {"expression": expr, "returnByValue": True, "awaitPromise": wait}, timeout, session)
        return r.get("result", {}).get("value")

    def consent(self):
        """Rifiuta i cookie non necessari, o nasconde il riquadro. Mai accetta."""
        clicked = []
        for _ in range(3):
            hit = None
            for s in ["main", *self.children]:
                try:
                    hit = self.js(REJECT_JS, 8, s)
                except Fail:
                    continue
                if hit:
                    break
            if not hit:
                break
            clicked.append(str(hit)[:80])
            self.pump(time.monotonic() + 1.2)
        h = self.js(HIDE_JS) or {}
        self.wall = bool(h.get("wall"))
        return {"rifiutato": clicked, "nascosto": h.get("out", [])}


# ---- cattura ------------------------------------------------------------------

def chrome_args(chrome, profile, port, no_sandbox):
    a = [chrome, "--headless", "--disable-gpu", "--disable-dev-shm-usage", "--no-first-run",
         "--no-default-browser-check", "--disable-background-networking", "--disable-component-update",
         "--disable-sync", "--disable-default-apps", "--metrics-recording-only", "--hide-scrollbars",
         "--force-color-profile=srgb", "--disable-extensions", "--disable-breakpad",
         f"--window-size={WIDTH},{VIEW_H}", f"--user-data-dir={profile}", "--lang=it-IT",
         "--disable-features=DnsOverHttps,Translate,OptimizationHints,MediaRouter", "--remote-debugging-pipe"]
    if no_sandbox:
        a.append("--no-sandbox")
    if port:
        # tutto passa dal proxy filtrante, loopback compreso; nessun DNS in proprio
        a += [f"--proxy-server=http://127.0.0.1:{port}", "--proxy-bypass-list=<-loopback>",
              "--host-resolver-rules=MAP * ~NOTFOUND , EXCLUDE 127.0.0.1", "--disable-quic", "--dns-prefetch-disable",
              "--force-webrtc-ip-handling-policy=disable_non_proxied_udp",
              "--webrtc-ip-handling-policy=disable_non_proxied_udp"]
    return a + ["about:blank"]


def launch(port, no_sandbox):
    """Avvia Chromium: (processo, profilo, lettura, scrittura)."""
    chrome = shutil.which("chromium") or shutil.which("chromium-browser") or shutil.which("google-chrome")
    if not chrome:
        raise Fail("Chromium assente")
    profile = tempfile.mkdtemp(prefix="snapper-chromium-")
    # Chromium vuole la pipe sui descrittori 3 e 4: si occupano i numeri bassi,
    # cosi' ne' le nostre pipe ne' quella interna di subprocess ci finiscono sopra
    low = [os.open(os.devnull, os.O_RDWR)]
    while low[-1] < 10:
        low.append(os.open(os.devnull, os.O_RDWR))
    for fd in (3, 4):
        try:
            os.fstat(fd)
        except OSError:
            os.dup2(low[-1], fd, inheritable=False)
            low.append(fd)
    to_r, to_w = os.pipe()
    fr_r, fr_w = os.pipe()

    def fds():
        a, b = os.dup(to_r), os.dup(fr_w)
        os.dup2(a, 3)
        os.dup2(b, 4)

    env = {k: v for k, v in os.environ.items() if not k.lower().endswith("_proxy")}
    env.update(HOME=profile, XDG_CONFIG_HOME=profile, XDG_CACHE_HOME=profile)
    proc = subprocess.Popen(chrome_args(chrome, profile, port, no_sandbox), stdin=subprocess.DEVNULL,
                            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, env=env,
                            close_fds=False,        # i nostri descrittori sono tutti close-on-exec
                            preexec_fn=fds, start_new_session=True)
    for fd in (*low, to_r, fr_w):
        os.close(fd)

    def stop(*_):
        kill(proc)
        shutil.rmtree(profile, ignore_errors=True)
        os._exit(124)
    signal.signal(signal.SIGTERM, stop)
    return proc, profile, fr_r, to_w


def close(proc, profile, *fds):
    kill(proc)
    for fd in fds:
        os.close(fd)
    shutil.rmtree(profile, ignore_errors=True)


def stampa(out, html, no_sandbox=False):
    """HTML scritto da Snapper (il verbale) -> page.pdf, senza script e senza rete."""
    proc, profile, fr_r, to_w = launch(1, no_sandbox)       # porta 1: ogni connessione fallisce
    try:
        cdp = CDP(fr_r, to_w)
        tid = cdp.call("Target.createTarget", {"url": "about:blank"}, session=None)["targetId"]
        cdp.session = cdp.call("Target.attachToTarget", {"targetId": tid, "flatten": True}, session=None)["sessionId"]
        cdp.call("Emulation.setScriptExecutionDisabled", {"value": True})
        frame = cdp.call("Page.getFrameTree")["frameTree"]["frame"]["id"]
        cdp.call("Page.setDocumentContent", {"frameId": frame, "html": html})
        pdf = cdp.call("Page.printToPDF", {
            "printBackground": True, "preferCSSPageSize": True, "displayHeaderFooter": True, "headerTemplate": "<span></span>",
            "footerTemplate": '<div style="width:100%;text-align:center;font:7px sans-serif;color:#6f6857">'
                              '<span class="pageNumber"></span> / <span class="totalPages"></span></div>'}, 60)
        with open(os.path.join(out, "page.pdf"), "wb") as f:
            f.write(base64.b64decode(pdf["data"]))
    finally:
        close(proc, profile, to_w, fr_r)


def capture(out, url, port=None, max_h=15000, dom_only=False, settle=0, no_sandbox=False):
    if not re.match(r"https?://[^/]", url, re.I):
        raise Fail("sono ammessi solo indirizzi http/https")
    t0 = time.time()
    proc, profile, fr_r, to_w = launch(port, no_sandbox)
    warc = None

    path = lambda n: os.path.join(out, n)

    def save(name, data):
        with open(path(name), "wb") as f:
            f.write(data)
    try:
        cdp = CDP(fr_r, to_w)
        ver = cdp.call("Browser.getVersion", session=None)
        cdp.call("Browser.setDownloadBehavior", {"behavior": "deny"}, session=None)
        tid = cdp.call("Target.createTarget", {"url": "about:blank"}, session=None)["targetId"]
        cdp.session = cdp.call("Target.attachToTarget", {"targetId": tid, "flatten": True}, session=None)["sessionId"]
        if not dom_only:
            warc = Warc(path("pagina.warc.gz"), path("pagina.cdxj"), url)
        pg = Page(cdp, warc)
        cdp.call("Page.enable")
        pg.attach(cdp.session)
        ua = ver["userAgent"].replace("HeadlessChrome", "Chrome")
        cdp.call("Network.setUserAgentOverride", {"userAgent": ua, "acceptLanguage": "it-IT,it;q=0.9,en;q=0.8"})
        cdp.call("Emulation.setDeviceMetricsOverride",
                 {"width": WIDTH, "height": VIEW_H, "deviceScaleFactor": 1, "mobile": False})
        pg.main_frame = cdp.call("Page.getFrameTree")["frameTree"]["frame"]["id"]
        nav = cdp.call("Page.navigate", {"url": url}, LOAD_TIMEOUT)
        if nav.get("errorText"):
            raise Fail(f"navigazione fallita: {nav['errorText']}")
        pg.pump(time.monotonic() + LOAD_TIMEOUT, lambda: pg.loaded)
        pg.idle(IDLE_MAX)
        if settle:
            pg.pump(time.monotonic() + settle / 1000)
        if dom_only:
            save("dom.html", ("<!doctype html>\n" + (pg.js("document.documentElement.outerHTML", 30) or "")).encode("utf-8", "replace"))
            return {}

        consent = pg.consent()
        pg.js(SCROLL_JS % (max_h, SCROLL_MAX * 1000), SCROLL_MAX + 10, wait=True)
        pg.idle(IDLE_MAX / 2)
        late = pg.consent()         # alcuni riquadri compaiono solo dopo lo scorrimento
        consent = {k: consent[k] + late[k] for k in consent}
        pg.pump(time.monotonic() + 0.4)

        final = pg.js("location.href") or url
        if not re.match(r"https?://", final, re.I):
            raise Fail("la pagina ha lasciato il web: " + final[:80])
        title = pg.js("document.title") or ""
        text = pg.js("document.body ? document.body.innerText : ''", 30) or ""
        dom = ("<!doctype html>\n" + (pg.js("document.documentElement.outerHTML", 30) or "")).encode("utf-8", "replace")
        size = cdp.call("Page.getLayoutMetrics").get("cssContentSize", {})
        doc_h = math.ceil(size.get("height") or VIEW_H)
        height = max(VIEW_H, min(max_h, doc_h))

        def shot(fmt, h, scale, **kw):
            r = cdp.call("Page.captureScreenshot", {"format": fmt, "captureBeyondViewport": True, "fromSurface": True,
                         "clip": {"x": 0, "y": 0, "width": WIDTH, "height": h, "scale": scale}, **kw}, 90)
            return base64.b64decode(r["data"])
        png = shot("png", height, 1)
        if not png.startswith(b"\x89PNG"):
            raise Fail("Chromium non ha restituito un PNG")
        save("shot.png", png)
        save("thumb.webp", shot("webp", min(height, 1100), 0.35, quality=78))
        flat = png_flatness(shot("png", min(height, 4000), 0.1))
        try:
            pdf = cdp.call("Page.printToPDF", {"printBackground": True, "displayHeaderFooter": False}, 120)
            save("page.pdf", base64.b64decode(pdf["data"]))
        except Fail as ex:
            print(f"capture: {ex}", file=sys.stderr)
        save("text.txt", (text.strip() + "\n").encode("utf-8", "replace")[:5242880])
        save("dom.html", dom)
        pg.pump(time.monotonic() + 0.2)
        warc.conversion(final.split("#")[0], dom)
        warc.close()

        resp = pg.main or {}
        http = int(resp.get("status") or 0) or None
        verdict, why = judge(text, http, flat)
        if pg.wall and verdict == "ok":
            why = "un riquadro «accetta i cookie o abbonati» copre parte dello screenshot"
        tls = resp.get("securityDetails") or {}
        meta = {
            "url": url, "final_url": final, "redirect": pg.chain, "http_status": http,
            "content_type": resp.get("mimeType"), "protocollo": resp.get("protocol"), "title": title[:500],
            "inizio": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(t0)),
            "fine": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
            "browser": ver.get("product"), "user_agent": ua, "sandbox": not no_sandbox,
            "tls": {k: tls.get(k) for k in ("protocol", "cipher", "subjectName", "sanList", "issuer", "validFrom", "validTo")} if tls else None,
            "intestazioni": resp.get("headers"), "evento_load": pg.loaded,
            "altezza_documento": doc_h, "altezza_catturata": height, "risposte_nel_warc": warc.n,
            "risposte_troncate": pg.lost, "richieste_fallite": dict(sorted(pg.failed.items(), key=lambda x: -x[1])[:50]),
            "banner": consent, "muro_cookie": pg.wall, "qualita": verdict, "motivo": why,
        }
        save("capture.json", json.dumps(meta, ensure_ascii=False, indent=1).encode("utf-8", "replace"))
        return meta
    finally:
        close(proc, profile, to_w, fr_r)


def kill(proc):
    try:
        os.killpg(proc.pid, signal.SIGKILL)
    except ProcessLookupError:
        pass
    proc.wait()


# ---- servizio isolato -----------------------------------------------------------

def relay(unix_path):
    """Porta TCP locale -> socket del proxy: dentro PrivateNetwork e' l'unica uscita."""
    srv = socket.create_server(("127.0.0.1", 0), backlog=128)

    def copy(a, b):
        try:
            while data := a.recv(65536):
                b.sendall(data)
        except OSError:
            pass
        finally:
            try:
                b.shutdown(socket.SHUT_WR)
            except OSError:
                pass

    def serve(c):
        with c, socket.socket(socket.AF_UNIX) as u:
            try:
                u.connect(unix_path)
            except OSError:
                return
            t = threading.Thread(target=copy, args=(c, u), daemon=True)
            t.start()
            copy(u, c)
            t.join(30)

    def loop():
        while True:
            c, _ = srv.accept()
            threading.Thread(target=serve, args=(c,), daemon=True).start()
    threading.Thread(target=loop, daemon=True).start()
    return srv.getsockname()[1]


def serve():
    """Una richiesta per processo. Risposta: per ogni file, una riga JSON e i byte."""
    out = sys.stdout.buffer
    # prima dei thread: un accept() in attesa si riserva un descrittore, e il 3 e
    # il 4 servono a Chromium (vedi capture)
    while os.open(os.devnull, os.O_RDWR) < 10:
        pass
    q = json.loads(sys.stdin.buffer.readline(HTML_MAX * 2))
    with tempfile.TemporaryDirectory(prefix="snapper-") as d:
        try:
            if "html" in q:
                stampa(d, str(q["html"]))
            else:
                port = relay(str(q["proxy_socket"]))
                capture(d, str(q["url"]), port, int(q["max_h"]), bool(q["dom_only"]), int(q["settle"]))
            for n in FILES_OUT:
                p = os.path.join(d, n)
                if os.path.isfile(p):
                    size = os.path.getsize(p)
                    out.write(json.dumps({"file": n, "size": size}).encode() + b"\n")
                    with open(p, "rb") as f:
                        shutil.copyfileobj(f, out)
            out.write(b'{"ok":true}\n')
        except Exception as ex:                     # l'esito deve sempre arrivare al worker
            out.write(json.dumps({"ok": False, "error": str(ex)[:500]}).encode() + b"\n")
        out.flush()


def via_service(a, html=None):
    """Il browser e' considerato ostile: si accettano solo nomi noti e dimensioni limitate."""
    s = socket.socket(socket.AF_UNIX)
    s.settimeout(SERVICE_TIMEOUT)
    s.connect(a.service)
    q = {"html": html} if html is not None else {"url": a.url, "proxy_socket": a.proxy_socket, "max_h": a.max_height,
                                                 "dom_only": a.dom_only, "settle": a.settle}
    s.sendall(json.dumps(q).encode() + b"\n")
    end = time.monotonic() + SERVICE_TIMEOUT
    seen = set()
    with s, s.makefile("rb") as f:
        while True:
            line = f.readline(4096)
            if not line:
                raise Fail("il servizio del browser si e' interrotto")
            m = json.loads(line)
            if "ok" in m:
                if not m["ok"]:
                    raise Fail(str(m.get("error"))[:500])
                return
            n, left = m.get("file"), m.get("size")
            if n not in FILES_OUT or n in seen or not isinstance(left, int) or not 0 <= left <= FILE_MAX:
                raise Fail("risposta non valida dal servizio del browser")
            seen.add(n)
            with open(os.path.join(a.out, n), "wb") as o:
                while left:
                    if time.monotonic() > end:
                        raise Fail("tempo scaduto")
                    b = f.read(min(left, 1 << 20))
                    if not b:
                        raise Fail("il servizio del browser si e' interrotto")
                    o.write(b)
                    left -= len(b)


def main():
    if sys.argv[1:] == ["serve"]:
        serve()
        return 0
    ap = argparse.ArgumentParser()
    ap.add_argument("mode", choices=["run", "stampa"])
    ap.add_argument("out")
    ap.add_argument("url", help="indirizzo (run) o file HTML (stampa)")
    ap.add_argument("--proxy-port", type=int)
    ap.add_argument("--proxy-socket")
    ap.add_argument("--service")
    ap.add_argument("--max-height", type=int, default=15000)
    ap.add_argument("--dom-only", action="store_true")
    ap.add_argument("--settle", type=int, default=0)
    a = ap.parse_args()
    no_sandbox = os.environ.get("SNAPPER_NO_SANDBOX") == "1"
    try:
        if a.mode == "stampa":
            with open(a.url, encoding="utf-8") as f:
                html = f.read(HTML_MAX)
            # il verbale e' HTML nostro, senza script e senza rete: se il servizio manca o e'
            # di una versione che non sa stampare, basta il browser locale con la sua sandbox
            try:
                if not (a.service and os.path.exists(a.service)):
                    raise Fail("servizio assente")
                via_service(a, html)
                print("stampa: servizio isolato", file=sys.stderr)
            except (Fail, OSError, ValueError, KeyError):
                stampa(a.out, html, no_sandbox)
                print("stampa: browser locale", file=sys.stderr)
        elif a.service and a.proxy_socket and os.path.exists(a.service) and os.path.exists(a.proxy_socket):
            via_service(a)
            print("capture: browser nel servizio isolato", file=sys.stderr)
        else:
            capture(a.out, a.url, a.proxy_port, a.max_height, a.dom_only, a.settle,
                    no_sandbox)
            print("capture: browser locale", file=sys.stderr)
        return 0
    except (Fail, OSError, ValueError, KeyError) as ex:
        print(f"capture: {ex}", file=sys.stderr)
        for n in FILES_OUT:             # niente artefatti a meta'
            try:
                os.unlink(os.path.join(a.out, n))
            except OSError:
                pass
        return 1


if __name__ == "__main__":
    sys.exit(main())
