#!/usr/bin/env python3
"""Test di Snapper: cattura, isolamento, qualita', worker completo.

    python3 -m unittest discover -s tests -v

Nessuna rete esterna: un server locale fa da sito, e il proxy lo ammette con il
parametro riservato al collaudo. Servono Chromium, PHP, curl, wget, poppler.
"""
import gzip
import http.server
import importlib.util
import json
import os
import pathlib
import re
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import threading
import unittest

REPO = pathlib.Path(__file__).resolve().parent.parent
APP = REPO / "app"
spec = importlib.util.spec_from_file_location("capture", APP / "capture.py")
cap = importlib.util.module_from_spec(spec)
spec.loader.exec_module(cap)

LUNGO = "<p>" + "Testo vero dell'articolo, abbastanza lungo da sembrare una pagina. " * 30 + "</p>"


def mini_pdf():
    objs = [b"<</Type/Catalog/Pages 2 0 R>>", b"<</Type/Pages/Kids[3 0 R]/Count 1>>",
            b"<</Type/Page/Parent 2 0 R/MediaBox[0 0 300 200]/Contents 4 0 R/Resources<</Font<</F 5 0 R>>>>>>",
            b"<</Length 58>>stream\nBT /F 18 Tf 20 100 Td (Parola segnaposto nel documento) Tj ET\nendstream",
            b"<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>"]
    out, off = b"%PDF-1.4\n", []
    for i, o in enumerate(objs, 1):
        off.append(len(out))
        out += b"%d 0 obj\n%s\nendobj\n" % (i, o)
    x = len(out)
    out += b"xref\n0 6\n0000000000 65535 f \n" + b"".join(b"%010d 00000 n \n" % o for o in off)
    return out + b"trailer<</Size 6/Root 1 0 R>>\nstartxref\n%d\n%%%%EOF\n" % x


class Sito(http.server.BaseHTTPRequestHandler):
    segreto = ""
    accettati = 0

    def do_GET(self):
        p, code, ct = self.path.split("?")[0], 200, "text/html; charset=utf-8"
        if p == "/articolo":
            b = f"""<!doctype html><title>Titolo &amp; prova</title><h1>ARTICOLO</h1>{LUNGO}<img src=/punto.svg>
                <iframe src=/aaa.html></iframe><div id=js></div><script>js.textContent='RESO-DAL-JAVASCRIPT'</script>
                <div style="height:3000px"></div><p>FONDO</p>"""
        elif p == "/aaa.html":
            b = "<title>Banner</title>RIQUADRO"
        elif p == "/punto.svg":
            b, ct = "<svg xmlns='http://www.w3.org/2000/svg' width='9' height='9'/>", "image/svg+xml"
        elif p == "/ostile":
            b = f"""<title>Ostile</title><h1>Ostile</h1>{LUNGO}<iframe src="file://{Sito.segreto}" width=600></iframe>
                <img src="file://{Sito.segreto}"><script>setTimeout(()=>{{try{{location='file://{Sito.segreto}'}}catch(e){{}}}},50)</script>"""
        elif p == "/cookie":
            b = f"""<title>Cookie</title>{LUNGO}<div id=b style="position:fixed;inset:0;background:#fff">Usiamo i cookie
                <button onclick="fetch('/accettato')">Accetta tutti</button>
                <button onclick="b.remove();document.title='RIFIUTATO'">Rifiuta tutti</button></div>"""
        elif p == "/cookie-senza-rifiuto":
            b = f"""<title>Cookie</title><style>html,body{{overflow:hidden;height:100%}}</style>{LUNGO}
                <div style="height:2500px"></div><div id=b style="position:fixed;bottom:0;left:0;width:100%;height:200px">
                Usiamo i cookie <button onclick="fetch('/accettato')">OK</button></div>"""
        elif p == "/abbonati":
            b = f"""<title>Muro</title>{LUNGO}<div id=b style="position:fixed;inset:0">Accetta i cookie o abbonati</div>"""
        elif p == "/accettato":
            Sito.accettati += 1
            b = ""
        elif p == "/antibot":
            code, b = 403, "Please enable JS and disable any ad blocker"
        elif p == "/rotta":
            b = "Application error: a client-side exception has occurred (see the browser console for more information)."
        elif p == "/dialogo":
            b = f"<title>D</title>{LUNGO}<script>alert(1);confirm(2)</script>"
        elif p == "/vuota":
            b = "<title>v</title>"
        elif p == "/doc.pdf":
            b, ct = mini_pdf(), "application/pdf"
        elif p == "/vai":
            self.send_response(302)
            self.send_header("Location", "/articolo")
            self.end_headers()
            return
        else:
            code, b = 404, f"<title>Non c'e'</title><h1>Pagina non trovata</h1>{LUNGO}"
        b = b if isinstance(b, bytes) else b.encode()
        self.send_response(code)
        self.send_header("Content-Type", ct)
        self.send_header("Content-Length", str(len(b)))
        self.end_headers()
        self.wfile.write(b)

    do_HEAD = do_GET

    def log_message(self, *_):
        pass


class Base(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = pathlib.Path(tempfile.mkdtemp(prefix="snapper-test-"))
        seg = cls.tmp / "segreto.txt"
        seg.write_text("SEGRETO-DEL-SERVER\n")
        Sito.segreto = str(seg)
        cls.srv = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Sito)
        threading.Thread(target=cls.srv.serve_forever, daemon=True).start()
        cls.host = f"127.0.0.1:{cls.srv.server_port}"
        cls.url = f"http://{cls.host}"
        cls.sock = str(cls.tmp / "proxy.sock")
        cls.proxy = subprocess.Popen([sys.executable, APP / "egress-proxy.py", "[]", json.dumps([cls.host])],
                                     stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                                     env={**os.environ, "SNAPPER_PROXY_UNIX": cls.sock}, text=True)
        cls.port = cls.proxy.stdout.readline().strip()

    @classmethod
    def tearDownClass(cls):
        cls.proxy.stdin.close()
        cls.proxy.wait(10)
        cls.proxy.stdout.close()
        cls.srv.shutdown()
        cls.srv.server_close()
        shutil.rmtree(cls.tmp, ignore_errors=True)

    def cattura(self, path, *extra):
        d = pathlib.Path(tempfile.mkdtemp(dir=self.tmp))
        r = subprocess.run([sys.executable, APP / "capture.py", "run", d, self.url + path, "--proxy-port", self.port, *extra],
                           capture_output=True, text=True, timeout=200)
        return d, r

    def meta(self, path):
        d, r = self.cattura(path)
        self.assertEqual(r.returncode, 0, r.stderr)
        return d, json.loads((d / "capture.json").read_text())


class Cattura(Base):
    def test_pagina_completa(self):
        d, m = self.meta("/vai")
        t = (d / "text.txt").read_text()
        for x in ("ARTICOLO", "RESO-DAL-JAVASCRIPT", "FONDO"):
            self.assertIn(x, t)
        self.assertEqual((m["qualita"], m["http_status"], m["title"]), ("ok", 200, "Titolo & prova"))
        self.assertEqual(m["redirect"][0]["status"], 302)
        self.assertTrue(m["final_url"].endswith("/articolo"))
        self.assertGreater(m["altezza_catturata"], 3000)
        self.assertTrue((d / "page.pdf").read_bytes().startswith(b"%PDF"))
        self.assertEqual((d / "thumb.webp").read_bytes()[8:12], b"WEBP")

    def test_warc_leggibile(self):
        d, _ = self.meta("/articolo")
        raw = (d / "pagina.warc.gz").read_bytes()
        idx = [json.loads(x.split(" ", 2)[2]) for x in (d / "pagina.cdxj").read_text().splitlines()]
        urls = {i["url"] for i in idx}
        self.assertLessEqual({f"{self.url}/articolo", f"{self.url}/aaa.html", f"{self.url}/punto.svg"}, urls)
        for i in idx:
            o, n = int(i["offset"]), int(i["length"])
            h, block = gzip.decompress(raw[o:o + n]).split(b"\r\n\r\n", 1)
            size = int(re.search(rb"Content-Length: (\d+)", h)[1])
            self.assertEqual(block[size:], b"\r\n\r\n")
            body = block[:size].split(b"\r\n\r\n", 1)[1]
            self.assertEqual(cap.b32sha1(body), i["digest"])

    def test_file_del_server_irraggiungibili(self):
        d, m = self.meta("/ostile")
        for f in ("text.txt", "dom.html"):
            self.assertNotIn("SEGRETO-DEL-SERVER", (d / f).read_text())
        pdf = subprocess.run(["pdftotext", d / "page.pdf", "-"], capture_output=True, text=True).stdout
        self.assertNotIn("SEGRETO", pdf)
        self.assertTrue(m["final_url"].startswith("http"))
        self.assertNotIn(b"SEGRETO", gzip.decompress((d / "pagina.warc.gz").read_bytes()))
        _, r = self.cattura("")
        for u in ("file:///etc/passwd", "javascript:1", "chrome://version"):
            r = subprocess.run([sys.executable, APP / "capture.py", "run", d, u], capture_output=True, text=True)
            self.assertEqual(r.returncode, 1)

    def test_proxy_blocca_il_loopback(self):
        d = tempfile.mkdtemp(dir=self.tmp)
        p = subprocess.Popen([sys.executable, APP / "egress-proxy.py", "[]"], stdin=subprocess.PIPE,
                             stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        port = p.stdout.readline().strip()
        c = subprocess.run(["curl", "-s", "-x", f"http://127.0.0.1:{port}", "-o", "/dev/null", "-w", "%{http_code}",
                            "http://update.googleapis.com/"], capture_output=True, text=True)
        self.assertEqual(c.stdout, "403")
        r = subprocess.run([sys.executable, APP / "capture.py", "run", d, self.url + "/articolo", "--proxy-port", port],
                           capture_output=True, text=True)
        _, err = p.communicate()
        self.assertIn("BLOCCATA", err)
        if r.returncode == 0:       # Chromium rende il 403 del proxy: mai il contenuto
            self.assertNotIn("ARTICOLO", (pathlib.Path(d) / "text.txt").read_text())

    def test_cookie(self):
        Sito.accettati = 0
        _, m = self.meta("/cookie")
        self.assertEqual((m["title"], m["banner"]["rifiutato"]), ("RIFIUTATO", ["Rifiuta tutti"]))
        _, m = self.meta("/cookie-senza-rifiuto")
        self.assertEqual((m["banner"]["rifiutato"], m["banner"]["nascosto"]), ([], ["div#b"]))
        self.assertGreater(m["altezza_catturata"], 2500)        # scorrimento sbloccato
        _, m = self.meta("/abbonati")
        self.assertEqual((m["banner"], m["muro_cookie"], m["qualita"]), ({"rifiutato": [], "nascosto": []}, True, "ok"))
        self.assertEqual(Sito.accettati, 0, "non si deve mai accettare")

    def test_qualita(self):
        for path, atteso in (("/antibot", "bloccata"), ("/rotta", "errore"), ("/vuota", "vuota"),
                             ("/manca", "http"), ("/dialogo", "ok")):
            with self.subTest(path):
                self.assertEqual(self.meta(path)[1]["qualita"], atteso)

    def test_servizio(self):
        """Protocollo del servizio isolato, con il relay verso il socket del proxy."""
        import socket
        s = socket.socket(socket.AF_UNIX)
        path = str(self.tmp / "browser.sock")
        s.bind(path)
        s.listen()

        def accetta():
            c, _ = s.accept()
            with c:
                subprocess.run([sys.executable, "-I", APP / "capture.py", "serve"], stdin=c, stdout=c)
        t = threading.Thread(target=accetta, daemon=True)
        t.start()
        d, r = self.cattura("/articolo", "--service", path, "--proxy-socket", self.sock)
        t.join(20)
        s.close()
        self.assertIn("servizio isolato", r.stderr)
        self.assertIn("ARTICOLO", (d / "text.txt").read_text())

    def test_servizio_ostile(self):
        import socket
        for riga in (b'{"file":"../x","size":3}\nabc', b'{"file":"shot.png","size":9999999999}\n',
                     b'{"file":"shot.png","size":5}\nab', b'{"file":"SHA256SUMS","size":1}\na'):
            with self.subTest(riga):
                path = tempfile.mktemp(dir=self.tmp)
                s = socket.socket(socket.AF_UNIX)
                s.bind(path)
                s.listen()

                def accetta():
                    c, _ = s.accept()
                    c.recv(9999)
                    c.sendall(riga)
                    c.close()
                threading.Thread(target=accetta, daemon=True).start()
                d, r = self.cattura("/articolo", "--service", path, "--proxy-socket", self.sock)
                s.close()
                self.assertEqual(r.returncode, 1)
                self.assertEqual(list(d.iterdir()), [])


class Worker(Base):
    """worker.sh dall'inizio alla fine, con un database vero."""

    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        cls.data, cls.arch, cls.app = cls.tmp / "dati", cls.tmp / "archivi", cls.tmp / "app"
        cls.data.mkdir()
        cls.arch.mkdir()
        shutil.copytree(APP, cls.app)
        cls.db = cls.data / "snapper.db"
        c = sqlite3.connect(cls.db)
        c.executescript("""CREATE TABLE snapshots(id INTEGER PRIMARY KEY, short TEXT UNIQUE NOT NULL, url TEXT NOT NULL,
            title TEXT, ts DATETIME DEFAULT CURRENT_TIMESTAMP, status TEXT DEFAULT 'pending', size_bytes INTEGER DEFAULT 0,
            status_msg TEXT);
            CREATE VIRTUAL TABLE snapshots_fts USING fts5(short UNINDEXED, title, url, body, tokenize='porter');""")
        cfg = (APP / "config.sample.php").read_text().replace("/srv/snapshots", str(cls.data))
        cfg = cfg.replace("/var/www/html/archives", str(cls.arch)).replace("/var/www/html/snapper", str(cls.app))
        if "pdo_sqlite" in subprocess.run(["php", "-m"], capture_output=True, text=True).stdout:
            subprocess.run(["php", cls.app / "migrate.php"], env={**os.environ, "SNAPPER_DB": str(cls.db)}, check=True,
                           stdout=subprocess.DEVNULL)
        else:
            for n, t in re.findall(r"^    '(\w+)'\s*=>\s*[\"'](.+?)[\"'],$", (APP / "migrate.php").read_text(), re.M):
                c.execute(f"ALTER TABLE snapshots ADD COLUMN {n} {t}")
            i, j = cfg.index("function db(): PDO"), cfg.index("/* ---- Sessione blindata")
            shim = (REPO / "tests/pdo_shim.php").read_text().replace("<?php", "", 1)
            cfg = cfg[:i] + shim + "function db() { static $d; return $d ??= new ShimDb(); }\n" + cfg[j:]
        c.commit()
        c.close()
        (cls.app / "config.php").write_text(cfg)
        # ots finto: conta le marche, senza contattare i calendari
        cls.bin = cls.tmp / "bin"
        cls.bin.mkdir()
        (cls.bin / "ots").write_text("#!/bin/sh\ncp SHA256SUMS SHA256SUMS.ots\n")
        (cls.bin / "ots").chmod(0o755)

    def lavora(self, short, path, parent=None):
        c = sqlite3.connect(self.db)
        c.row_factory = sqlite3.Row
        c.execute("INSERT INTO snapshots(short,url,status,parent_short) VALUES(?,?,'running',?)", (short, self.url + path, parent))
        c.commit()
        env = {**os.environ, "SNAPPER_DATA": str(self.data), "SNAPPER_ARCH": str(self.arch), "SNAPPER_APP": str(self.app),
               "SNAPPER_TEST": "1", "SNAPPER_TEST_ALLOW": json.dumps([self.host]), "SNAPPER_BROWSER": "/inesistente",
               "PATH": f"{self.bin}:{os.environ['PATH']}"}
        r = subprocess.run(["bash", self.app / "worker.sh", short, self.url + path], env=env, capture_output=True, text=True, timeout=400)
        row = dict(c.execute("SELECT * FROM snapshots WHERE short=?", (short,)).fetchone())
        c.close()
        log = (self.data / "worker.log").read_text()
        self.assertEqual(r.returncode, 0, r.stderr[-1500:] + log[-1500:])
        d = self.data / short
        self.assertFalse((d / ".home").exists())
        v = subprocess.run(["sha256sum", "-c", "--quiet", "SHA256SUMS"], cwd=d, capture_output=True, text=True)
        self.assertEqual(v.returncode, 0, v.stdout + v.stderr)
        return d, row

    def test_pagina(self):
        d, r = self.lavora("pagina1", "/articolo")
        self.assertEqual((r["status"], r["quality"], r["ots_status"], r["title"], r["http_status"]),
                         ("ready", "ok", "stamped", "Titolo & prova", 200))
        nel = {x.split("  ", 1)[1] for x in (d / "SHA256SUMS").read_text().splitlines()}
        fuori = {"index.html", "index.css", "SHA256SUMS", "SHA256SUMS.ots", "bundle.zip"}
        self.assertEqual({str(p.relative_to(d)) for p in d.rglob("*") if p.is_file()} - fuori, nel)
        self.assertIn("warc/pagina1.warc.gz", nel)
        self.assertTrue(any(x.startswith("site/") and "articolo" in x for x in nel))
        self.assertIn("articolo", (d / "site/index.html").read_text())      # non il riquadro aaa.html
        self.assertIn("pagina1.warc.gz", (d / "warc/pagina1.cdxj").read_text())
        self.assertIn(self.host, (d / "connessioni.txt").read_text())
        c = sqlite3.connect(self.db)
        self.assertEqual(c.execute("SELECT count(*) FROM snapshots_fts WHERE snapshots_fts MATCH 'JAVASCRIPT'").fetchone()[0], 1)
        c.close()

    def test_pdf(self):
        d, r = self.lavora("docpdf1", "/doc.pdf")
        self.assertEqual((r["status"], r["quality"], r["title"]), ("ready", "ok", "doc.pdf"))
        self.assertEqual((d / "page.pdf").read_bytes(), mini_pdf())
        self.assertIn("Parola segnaposto", (d / "text.txt").read_text())
        self.assertTrue((d / "shot.png").exists())
        self.assertFalse((d / "page.singlefile.html").exists())

    def test_antibot_non_marcata(self):
        d, r = self.lavora("antibot", "/antibot")
        self.assertEqual((r["status"], r["quality"], r["ots_status"]), ("ready", "bloccata", "none"))
        self.assertIn("anti-bot", r["status_msg"])
        self.assertFalse((d / "SHA256SUMS.ots").exists())

    def test_404_marcata(self):
        _, r = self.lavora("manca04", "/manca")
        self.assertEqual((r["quality"], r["ots_status"], r["http_status"]), ("http", "stamped", 404))
        self.assertEqual(r["status_msg"].count("404"), 1)

    def test_ostile(self):
        d, _ = self.lavora("ostile1", "/ostile")
        for p in d.rglob("*"):
            if p.is_file():
                b = p.read_bytes()
                self.assertNotIn(b"SEGRETO-DEL-SERVER", gzip.decompress(b) if p.suffix == ".gz" else b, p)

    def test_recupero_conta_dall_avvio(self):
        sql = re.search(r'query\("(SELECT short FROM snapshots WHERE status=.*?)"\)->fetchAll', (APP / "cron-snapper.sh").read_text(), re.S)
        q = sql[1].replace('\\"', "'")
        c = sqlite3.connect(self.db)
        c.executemany("INSERT INTO snapshots(short,url,status,kind,ts,started_at) VALUES(?,'u','running','page',datetime('now',?),datetime('now',?))",
                      [("codalun", "-90 minutes", "-2 minutes"), ("morto01", "-90 minutes", "-40 minutes")])
        self.assertEqual([x[0] for x in c.execute(q)], ["morto01"])
        c.close()


if __name__ == "__main__":
    unittest.main()
