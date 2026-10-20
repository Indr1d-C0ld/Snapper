#!/usr/bin/env python3
"""Snapper - screenshot a pagina intera con Chromium headless (protocollo DevTools).

`chromium --screenshot` cattura solo la finestra (--window-size), non la pagina.
Qui Chromium si pilota sul protocollo DevTools attraverso una pipe
(--remote-debugging-pipe: nessuna porta TCP aperta):
  1. apre l'URL e aspetta il load e la quiete della rete;
  2. scorre la pagina fino in fondo (le immagini "lazy" si caricano solo così)
     e torna in cima;
  3. misura l'altezza del documento e la cattura tutta, fino a un tetto.
Le opzioni di Chromium (proxy filtrante compreso) le passa chi lo chiama:
questo script non tocca la rete da solo.

Uso:  fullshot.py <out.png> <url> <altezza massima px> <chromium> [opzioni di chromium...]
Esce con 0 se ha scritto <out.png>, altrimenti con un codice diverso da 0 e un
messaggio su stderr (worker.sh ripiega allora su chromium --screenshot).
"""

import base64
import json
import math
import os
import select
import signal
import subprocess
import sys
import time

LOAD_TIMEOUT = 60      # s: attesa massima dell'evento load
IDLE_QUIET = 1.0       # s senza richieste in corso = rete quieta
IDLE_MAX = 10          # s: attesa massima della quiete di rete
SCROLL_MAX = 15        # s: tempo massimo per scorrere la pagina
WIDTH, VIEW_H = 1366, 900

SCROLL_JS = """(async (maxH, budget) => {
  const t0 = Date.now(), step = Math.max(200, innerHeight - 100);
  for (let y = 0; y < Math.min(maxH, document.documentElement.scrollHeight) && Date.now() - t0 < budget; y += step) {
    scrollTo(0, y);
    await new Promise(r => setTimeout(r, 150));
  }
  scrollTo(0, 0);
  return true;
})(%d, %d)"""


class Fail(Exception):
    pass


class CDP:
    def __init__(self, rfd, wfd):
        self.rfd, self.wfd = rfd, wfd
        self.buf = b""
        self.next_id = 0
        self.events = []
        self.session = None

    def _read_msg(self, deadline):
        while b"\0" not in self.buf:
            left = deadline - time.monotonic()
            if left <= 0:
                return None
            r, _, _ = select.select([self.rfd], [], [], left)
            if not r:
                return None
            chunk = os.read(self.rfd, 1 << 20)
            if not chunk:
                raise Fail("Chromium ha chiuso la pipe DevTools")
            self.buf += chunk
        msg, self.buf = self.buf.split(b"\0", 1)
        return json.loads(msg)

    def call(self, method, params=None, timeout=30, session=True):
        self.next_id += 1
        m = {"id": self.next_id, "method": method, "params": params or {}}
        if session and self.session:
            m["sessionId"] = self.session
        os.write(self.wfd, json.dumps(m).encode() + b"\0")
        deadline = time.monotonic() + timeout
        while True:
            msg = self._read_msg(deadline)
            if msg is None:
                raise Fail(f"{method}: nessuna risposta in {timeout}s")
            if msg.get("id") == self.next_id:
                if "error" in msg:
                    raise Fail(f"{method}: {msg['error'].get('message')}")
                return msg.get("result", {})
            if "method" in msg:
                self.events.append(msg)

    def pump(self, seconds):
        """Raccoglie gli eventi per al massimo `seconds` secondi."""
        deadline = time.monotonic() + seconds
        while True:
            msg = self._read_msg(deadline)
            if msg is None:
                return
            if "method" in msg:
                self.events.append(msg)
            if time.monotonic() >= deadline:
                return


def wait_load(cdp, timeout):
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        if any(e["method"] == "Page.loadEventFired" for e in cdp.events):
            return True
        cdp.pump(0.5)
    return False


def wait_idle(cdp, inflight, quiet, timeout):
    """Aspetta che non ci siano richieste in corso per `quiet` secondi."""
    deadline = time.monotonic() + timeout
    calm_since = None
    while time.monotonic() < deadline:
        for e in cdp.events:
            rid = e.get("params", {}).get("requestId")
            if e["method"] == "Network.requestWillBeSent":
                inflight.add(rid)
            elif e["method"] in ("Network.loadingFinished", "Network.loadingFailed"):
                inflight.discard(rid)
        cdp.events = [e for e in cdp.events if e["method"] == "Page.loadEventFired"]
        if not inflight:
            calm_since = calm_since or time.monotonic()
            if time.monotonic() - calm_since >= quiet:
                return True
        else:
            calm_since = None
        cdp.pump(0.25)
    return False


def main():
    if len(sys.argv) < 5:
        print("uso: fullshot.py <out.png> <url> <altezza massima px> <chromium> [opzioni...]", file=sys.stderr)
        return 2
    out, url, max_h, chrome = sys.argv[1], sys.argv[2], int(sys.argv[3]), sys.argv[4]
    opts = sys.argv[5:]

    # pipe DevTools: Chromium legge i comandi dal fd 3 e scrive le risposte sul fd 4
    to_chr_r, to_chr_w = os.pipe()
    from_chr_r, from_chr_w = os.pipe()

    def child_fds():
        a, b = os.dup(to_chr_r), os.dup(from_chr_w)
        os.dup2(a, 3)
        os.dup2(b, 4)

    proc = subprocess.Popen([chrome, *opts, "--remote-debugging-pipe", "about:blank"],
                            stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                            pass_fds=(3, 4), preexec_fn=child_fds)
    os.close(to_chr_r)
    os.close(from_chr_w)

    # se "timeout" di worker.sh ci termina, Chromium non deve restare orfano
    def stop(*_):
        proc.kill()
        sys.exit(124)
    signal.signal(signal.SIGTERM, stop)

    cdp = CDP(from_chr_r, to_chr_w)
    try:
        tid = cdp.call("Target.createTarget", {"url": "about:blank"}, session=False)["targetId"]
        cdp.session = cdp.call("Target.attachToTarget", {"targetId": tid, "flatten": True},
                               session=False)["sessionId"]
        cdp.call("Page.enable")
        cdp.call("Network.enable")
        cdp.call("Emulation.setDeviceMetricsOverride",
                 {"width": WIDTH, "height": VIEW_H, "deviceScaleFactor": 1, "mobile": False})
        nav = cdp.call("Page.navigate", {"url": url}, timeout=LOAD_TIMEOUT)
        if nav.get("errorText"):
            raise Fail(f"navigazione fallita: {nav['errorText']}")

        inflight = set()
        if not wait_load(cdp, LOAD_TIMEOUT):
            print(f"fullshot: nessun evento load in {LOAD_TIMEOUT}s, catturo lo stato attuale", file=sys.stderr)
        wait_idle(cdp, inflight, IDLE_QUIET, IDLE_MAX)

        cdp.call("Runtime.evaluate", {"expression": SCROLL_JS % (max_h, SCROLL_MAX * 1000),
                                      "awaitPromise": True}, timeout=SCROLL_MAX + 10)
        wait_idle(cdp, inflight, IDLE_QUIET, IDLE_MAX / 2)
        cdp.pump(0.5)

        size = cdp.call("Page.getLayoutMetrics").get("cssContentSize", {})
        height = max(VIEW_H, min(max_h, math.ceil(size.get("height") or VIEW_H)))
        shot = cdp.call("Page.captureScreenshot", {
            "format": "png", "captureBeyondViewport": True, "fromSurface": True,
            "clip": {"x": 0, "y": 0, "width": WIDTH, "height": height, "scale": 1},
        }, timeout=90)
        data = base64.b64decode(shot["data"])
        if not data.startswith(b"\x89PNG"):
            raise Fail("Chromium non ha restituito un PNG")
        tmp = out + ".tmp"
        with open(tmp, "wb") as f:
            f.write(data)
        os.replace(tmp, out)
        print(f"fullshot: {WIDTH}x{height} (documento {size.get('height')} px, tetto {max_h})", file=sys.stderr)
        try:
            cdp.call("Browser.close", session=False, timeout=5)
        except Fail:
            pass
        return 0
    except Fail as e:
        print(f"fullshot: {e}", file=sys.stderr)
        return 1
    finally:
        try:
            proc.wait(timeout=5)
        except subprocess.TimeoutExpired:
            proc.kill()
            proc.wait()


if __name__ == "__main__":
    sys.exit(main())
