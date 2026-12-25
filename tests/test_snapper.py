#!/usr/bin/env python3
"""Test di Snapper: cattura, isolamento, qualita', worker completo.

    python3 -m unittest discover -s tests -v

Nessuna rete esterna: un server locale fa da sito, e il proxy lo ammette con il
parametro riservato al collaudo. Servono Chromium, PHP, curl, wget, poppler.
"""
import gzip
import hashlib
import http.server
import importlib.util
import json
import os
import pathlib
import re
import shutil
import socket
import sqlite3
import subprocess
import sys
import tempfile
import threading
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request
import zipfile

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
    copie = []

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
        elif p == "/riservata":
            b = f"""<!doctype html><html lang=it><head><title>Area riservata</title><style>body{{margin:0;background:url(/punto.svg)}}
                header{{position:fixed;top:0;height:40px;width:100%;background:#00f}}</style><link rel=stylesheet href=/stile.css></head>
                <body onload="1"><header>BARRA</header><h1 style="margin-top:60px">Ciao Ada</h1>{LUNGO}<img src=/punto.svg alt=p>
                <img src=/manca.png><form action=/x><input name=u value=predefinito><input type=password id=pw><textarea id=ta>bozza-html</textarea></form>
                <div id=js></div><x-carta></x-carta><iframe src=/aaa.html></iframe><div style="height:2600px"></div><p style="background:#f00;height:40px">FONDO</p>
                <script>js.textContent='RESO-DAL-JAVASCRIPT';pw.value='SEGRETISSIMA';ta.value='SCRITTO-ORA';
                document.querySelector('x-carta').attachShadow({{mode:'open'}}).innerHTML='<style>p{{color:green}}</style><p>NELL-OMBRA</p>'</script></body></html>"""
        elif p == "/stile.css":
            b, ct = "h1{color:rgb(1,2,3);background:url('punto.svg')}", "text/css"
        elif p == "/cdx/search/cdx":            # Wayback Machine di prova, stesso formato di quella vera
            q = urllib.parse.parse_qs(urllib.parse.urlsplit(self.path).query)
            tutte = Sito.copie if "/articolo" in q["url"][0] else []
            t = [x for x in tutte if x[0] <= q["to"][0]][int(q["limit"][0]):] if "to" in q else [x for x in tutte if x[0] >= q["from"][0]][:int(q["limit"][0])]
            b, ct = json.dumps([["timestamp", "original", "mimetype", "statuscode", "digest"], *t] if t else []), "application/json"
            if "/troppe" in q["url"][0]:
                code = 429
        elif re.match(r"/web/\d{14}id_/", p):
            self.path = "/" + p.split("id_/", 1)[1].split("/", 3)[3]
            if "20200101" in p:
                b = f"<title>Vecchia</title><h1>ARTICOLO</h1>{LUNGO}<p>Una frase poi sparita</p>"
            else:
                return self.do_GET()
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

    def do_POST(self):
        """Autorità di marcatura RFC 3161 di prova."""
        d = self.tsa
        q = d / "q"
        q.write_bytes(self.rfile.read(int(self.headers["Content-Length"])))
        ok = d and subprocess.run(["openssl", "ts", "-reply", "-config", d / "tsa.cnf", "-queryfile", q, "-out", d / "r"],
                                  capture_output=True).returncode == 0
        b = (d / "r").read_bytes() if ok else b""
        if self.path == "/tsa-falsa":       # marca valida, ma per un altro file
            b = (d / "vecchia").read_bytes()
        self.send_response(200 if ok else 500)
        self.send_header("Content-Type", "application/timestamp-reply")
        self.send_header("Content-Length", str(len(b)))
        self.end_headers()
        self.wfile.write(b)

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

    def test_stampa(self):
        """Il verbale si stampa nel servizio; con un servizio di prima, nel browser locale."""
        import socket
        vecchio = b'{"error":"\'proxy_socket\'"}\n'
        for risposta, dove in ((None, "servizio isolato"), (vecchio, "browser locale")):
            with self.subTest(dove):
                path = tempfile.mktemp(dir=self.tmp)
                s = socket.socket(socket.AF_UNIX)
                s.bind(path)
                s.listen()

                def accetta():
                    c, _ = s.accept()
                    with c:
                        if risposta:
                            c.recv(65536)       # come il vecchio: legge poco e chiude
                            c.sendall(risposta)
                        else:
                            subprocess.run([sys.executable, "-I", APP / "capture.py", "serve"], stdin=c, stdout=c)
                threading.Thread(target=accetta, daemon=True).start()
                d = pathlib.Path(tempfile.mkdtemp(dir=self.tmp))
                (d / "v.html").write_text("<p>VERBALE</p><!--" + "x" * 300000 + "-->")
                r = subprocess.run([sys.executable, APP / "capture.py", "stampa", d, d / "v.html", "--service", path],
                                   capture_output=True, text=True, timeout=120)
                s.close()
                self.assertIn(dove, r.stderr)
                t = subprocess.run(["pdftotext", d / "page.pdf", "-"], capture_output=True, text=True).stdout
                self.assertIn("VERBALE", t)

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
            for t in re.findall(r"CREATE TABLE IF NOT EXISTS (?!snapshots\b).*?\n\s*\)(?=[;\"'])", (APP / "migrate.php").read_text(), re.S):
                c.execute(t)
            nucleo = (APP / "nucleo.php").read_text()
            i, j = nucleo.index("function db(): PDO"), nucleo.index("/* ---- Sessione blindata")
            shim = (REPO / "tests/pdo_shim.php").read_text().replace("<?php", "", 1)
            (cls.app / "nucleo.php").write_text(nucleo[:i] + shim + "function db() { static $d; return $d ??= new ShimDb(); }\n" + nucleo[j:])
        c.commit()
        c.close()
        cls.crea_tsa()
        cfg += f"""
const TSA_URLS = ['{cls.url}/tsa-falsa', '{cls.url}/tsa'];
const TSA_CAFILE = '{cls.tmp}/tsa/ca.pem';
const PUBLIC_URL = 'https://snapper.example';
const WAYBACK_URL = '{cls.url}';
const CRAWL_TEST_ALLOW = ['{cls.host}'];
"""
        auth = cls.tmp / "auth.php"
        auth.write_text(subprocess.run(["php", "-r", 'echo "<?php return ", var_export(["user" => "prova", "hash" => password_hash("prova-locale", PASSWORD_BCRYPT, ["cost" => 4])], true), ";";'],
                                       capture_output=True, text=True, check=True).stdout)
        cfg = cfg.replace("/etc/snapper/auth.php", str(auth))
        (cls.app / "config.php").write_text(cfg)
        subprocess.run(["php", "-r", 'require $argv[1]."/config.php"; require $argv[1]."/cercalib.php"; cerca_schema(db()); require $argv[1]."/waybacklib.php"; wb_schema(db());', cls.app], check=True)
        # ots finto: conta le marche, senza contattare i calendari
        cls.bin = cls.tmp / "bin"
        cls.bin.mkdir()
        (cls.bin / "ots").write_text('#!/bin/sh\nfor a; do :; done\ncp "$a" "$a.ots"\n')
        (cls.bin / "ots").chmod(0o755)

    @classmethod
    def crea_tsa(cls):
        d = cls.tmp / "tsa"
        d.mkdir()
        (d / "serial").write_text("01")
        (d / "tsa.cnf").write_text(f"""[tsa]
default_tsa = t
[t]
serial = {d}/serial
signer_cert = {d}/tsa.pem
certs = {d}/ca.pem
signer_key = {d}/tsa.key
signer_digest = sha256
default_policy = 1.2.3.4.1
digests = sha256
ess_cert_id_alg = sha256
[ext]
extendedKeyUsage = critical,timeStamping
""")
        def o(*a):
            subprocess.run(["openssl", *map(str, a)], check=True, capture_output=True)
        o("req", "-x509", "-newkey", "rsa:2048", "-nodes", "-keyout", d / "ca.key", "-out", d / "ca.pem", "-subj", "/CN=CA di prova", "-days", 2)
        o("req", "-newkey", "rsa:2048", "-nodes", "-keyout", d / "tsa.key", "-out", d / "tsa.csr", "-subj", "/CN=Marcatura di prova")
        o("x509", "-req", "-in", d / "tsa.csr", "-CA", d / "ca.pem", "-CAkey", d / "ca.key", "-set_serial", 2, "-days", 2,
          "-extfile", d / "tsa.cnf", "-extensions", "ext", "-out", d / "tsa.pem")
        (d / "altro").write_text("altro")
        o("ts", "-query", "-data", d / "altro", "-sha256", "-cert", "-out", d / "vq")
        o("ts", "-reply", "-config", d / "tsa.cnf", "-queryfile", d / "vq", "-out", d / "vecchia")
        Sito.tsa = d

    def php(self, *a, **env):
        return subprocess.run(["php", *map(str, a)], capture_output=True, text=True, timeout=300,
                              env={**os.environ, "SNAPPER_BROWSER": "/inesistente", "PATH": f"{self.bin}:{os.environ['PATH']}", **env})

    def verifica(self, **q):
        """verifica.php come la vede un visitatore, senza sessione."""
        r = self.php("-r", "parse_str($argv[1], $_GET); require $argv[2];", urllib.parse.urlencode(q), self.app / "verifica.php")
        self.assertEqual(r.stderr, "")
        return r.stdout

    def riga(self, short):
        c = sqlite3.connect(self.db)
        c.row_factory = sqlite3.Row
        x = dict(c.execute("SELECT * FROM snapshots WHERE short=?", (short,)).fetchone())
        c.close()
        return x

    def test_valore_di_prova(self):
        d, r = self.lavora("valore1", "/articolo")
        self.assertTrue(r["rfc3161_at"])
        self.assertRegex(r["verify_code"], r"^[0-9a-f]{32}$")
        self.assertEqual(r["manifest_sha"], hashlib.sha256((d / "SHA256SUMS").read_bytes()).hexdigest())
        v = subprocess.run(["openssl", "ts", "-verify", "-data", d / "SHA256SUMS", "-in", d / "SHA256SUMS.tsr", "-CAfile",
                            self.tmp / "tsa/ca.pem"], capture_output=True, text=True)
        self.assertEqual(v.returncode, 0, v.stderr)         # la marca falsa è stata scartata
        t = subprocess.run(["pdftotext", "-layout", d / "verbale.pdf", "-"], capture_output=True, text=True).stdout
        for x in ("Titolo & prova", r["manifest_sha"], "Marcatura di prova", "OpenTimestamps", "openssl ts -verify", "eIDAS",
                  "capture.json", "warc/valore1.warc.gz"):
            self.assertIn(x, t)
        self.assertIn(r["verify_code"], re.sub(r"\s", "", t))
        self.assertEqual((d / "index.html").read_text().count("verbale.pdf"), 1)
        if shutil.which("zip"):
            with zipfile.ZipFile(d / "bundle.zip") as z:
                self.assertIsNone(z.testzip())
                self.assertLessEqual({"verbale.pdf", "SHA256SUMS.tsr", "SHA256SUMS"}, set(z.namelist()))
                self.assertIn(b"verbale.pdf", z.read("index.html"))
        # pagina pubblica: con il codice giusto, sbagliato, e file non previsti
        cod = r["verify_code"]
        self.assertIn(r["manifest_sha"], self.verifica(c=cod))
        self.assertEqual(self.verifica(c=cod, f="SHA256SUMS"), (d / "SHA256SUMS").read_text())
        for q in ({"c": "0" * 32}, {"c": "' OR 1=1 --"}, {}, {"c": "valore1"}):
            self.assertNotIn("valore1", self.verifica(**q).replace('value="valore1"', ""))
        for f in ("../snapper.db", "shot.png", "capture.json", "../../app/config.php"):
            self.assertEqual(self.verifica(c=cod, f=f), "non trovato")
        # controllo, manomissione, revoca del codice
        self.assertIn("integra", self.php(self.app / "prova.php", "controlla", "valore1").stdout)
        self.php(self.app / "prova.php", "codice", "valore1")
        self.assertNotEqual(self.riga("valore1")["verify_code"], cod)
        self.assertNotIn(r["manifest_sha"], self.verifica(c=cod))
        with open(d / "text.txt", "a") as f:
            f.write("!")
        x = self.php(self.app / "prova.php", "controlla", "valore1")
        self.assertEqual(x.returncode, 1)
        self.assertIn("modificato text.txt", x.stdout)

    def test_indirizzo_pubblico(self):
        d = pathlib.Path(tempfile.mkdtemp(dir=self.tmp))
        (d / "000-default.conf").write_text("<VirtualHost *:80>\n ServerName solo-http.example\n</VirtualHost>\n")
        prova = lambda: self.php("-r", "require $argv[1]; echo pv_public_url($argv[2]);", APP / "provalib.php", d).stdout
        self.assertEqual(prova(), "")
        # come lo scrive certbot: SSLEngine sta nel file incluso
        (d / "000-default-le-ssl.conf").write_text("<IfModule mod_ssl.c>\n<VirtualHost *:443>\n\tServerName snapper.example\n"
            "Include /etc/letsencrypt/options-ssl-apache.conf\n</VirtualHost>\n</IfModule>\n")
        self.assertEqual(prova(), "https://snapper.example")

    def test_verbale_ostile(self):
        """Titolo e indirizzo li scrivono altri: nel verbale e nella verifica restano testo."""
        d, _ = self.lavora("ostile9", "/articolo")
        c = sqlite3.connect(self.db)
        c.execute("UPDATE snapshots SET title=? WHERE short='ostile9'", ("</h1><script>document.body.textContent='BUCATO'</script><img src=file:///etc/passwd>",))
        c.commit()
        c.close()
        self.assertIn("verbale generato", self.php(self.app / "prova.php", "verbale", "ostile9").stdout)
        t = subprocess.run(["pdftotext", d / "verbale.pdf", "-"], capture_output=True, text=True).stdout
        self.assertIn("<script>", t)
        self.assertIn("Integrità", t)
        self.assertNotIn("<script>document", self.verifica(c=self.riga("ostile9")["verify_code"]))

    def test_sigillo_tardivo(self):
        d = self.data / "antica1"
        (d / "site").mkdir(parents=True)
        for n in ("shot.png", "text.txt", "site/a b.html", "bundle.zip"):
            (d / n).write_text(n)
        (d / "index.html").write_text('<div><a href="bundle.zip">Bundle ZIP</a></div>')
        c = sqlite3.connect(self.db)
        c.execute("INSERT INTO snapshots(short,url,title,status,ts) VALUES('antica1','https://example.org/','Antica','ready','2026-04-07 10:00:00')")
        c.commit()
        c.close()
        prima = {p: p.read_bytes() for p in d.rglob("*") if p.is_file() and p.name != "index.html"}
        x = self.php(self.app / "prova.php", "verbale", "antica1")
        self.assertEqual(x.returncode, 1)               # senza impronte non c'è verbale
        self.assertIn("sigillata: 4 file", self.php(self.app / "prova.php", "sigilla", "antica1").stdout)
        self.assertEqual(prima, {p: p.read_bytes() for p in prima})
        self.assertFalse((d / "SHA256SUMS").exists())
        v = subprocess.run(["sha256sum", "-c", "--strict", "--quiet", "SIGILLO.sha256"], cwd=d, capture_output=True, text=True)
        self.assertEqual((v.returncode, v.stdout + v.stderr), (0, ""))
        r = self.riga("antica1")
        self.assertEqual((r["sealed_ots"], r["rfc3161_at"], r["ts"]), ("stamped", None, "2026-04-07 10:00:00"))
        t = " ".join(subprocess.run(["pdftotext", d / "verbale.pdf", "-"], capture_output=True, text=True).stdout.split())
        self.assertIn("nata senza manifesto", t)
        self.assertIn("dichiarazione di questo archivio", self.verifica(c=r["verify_code"]))
        sig = (d / "SIGILLO.sha256").read_bytes()
        self.assertIn("gia' sigillata", self.php(self.app / "prova.php", "sigilla", "antica1").stdout)
        self.assertEqual(sig, (d / "SIGILLO.sha256").read_bytes())
        self.assertIn("integra", self.php(self.app / "prova.php", "controlla", "antica1").stdout)
        # una cattura nuova ha già il manifesto completo
        self.lavora("nuova11", "/articolo")
        self.assertIn("non serve", self.php(self.app / "prova.php", "sigilla", "nuova11").stdout)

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
        fuori = {"index.html", "index.css", "SHA256SUMS", "SHA256SUMS.ots", "SHA256SUMS.tsr", "bundle.zip", "verbale.pdf"}
        self.assertEqual({str(p.relative_to(d)) for p in d.rglob("*") if p.is_file()} - fuori, nel)
        self.assertIn("warc/pagina1.warc.gz", nel)
        self.assertTrue(any(x.startswith("site/") and "articolo" in x for x in nel))
        self.assertIn("articolo", (d / "site/index.html").read_text())      # non il riquadro aaa.html
        self.assertIn("pagina1.warc.gz", (d / "warc/pagina1.cdxj").read_text())
        self.assertIn(self.host, (d / "connessioni.txt").read_text())
        c = sqlite3.connect(self.db)
        self.assertEqual(c.execute("SELECT count(*) FROM snapshots_fts WHERE snapshots_fts MATCH 'JAVASCRIPT' AND short='pagina1'").fetchone()[0], 1)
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
        self.assertFalse((d / "SHA256SUMS.ots").exists() or (d / "SHA256SUMS.tsr").exists())
        t = subprocess.run(["pdftotext", d / "verbale.pdf", "-"], capture_output=True, text=True).stdout
        self.assertIn("DA RIVEDERE", t)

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

    def pagina(self, nome, get=None, post=None):
        """una pagina dell'interfaccia vista da chi ha fatto l'accesso"""
        r = self.php("-d", "session.use_cookies=0", "-d", f"session.save_path={self.tmp}", "-r",
                     'session_start(); $_SESSION = ["ok" => true, "csrf" => "x"]; $_GET = json_decode($argv[2], true);'
                     '$_POST = json_decode($argv[3], true); $_SERVER["REQUEST_METHOD"] = $_POST ? "POST" : "GET";'
                     'require $argv[1];',
                     self.app / nome, json.dumps(get or {}), json.dumps({**post, "csrf": "x"} if post else {}))
        self.assertEqual((r.returncode, r.stderr), (0, ""), r.stdout[-800:])
        self.assertNotRegex(r.stdout, r"(Warning|Notice|Deprecated|Fatal error)\b.* on line")
        return r.stdout

    def cerca(self, q, ordine=""):
        r = self.php("-r", 'require $argv[1]."/config.php"; require $argv[1]."/cercalib.php"; echo json_encode(cerca_prove(db(), $argv[2], $argv[3], 50));',
                     self.app, q, ordine)
        self.assertEqual(r.stderr, "")
        j = json.loads(r.stdout)
        return j, {x["short"] for x in j["rows"]}

    def semina(self):
        c = sqlite3.connect(self.db)
        for s, t, ts, tags, note, body in (
                ("cerca01", "Il piano regolatore", "2026-03-10 12:00:00", "clima,roma nord", None, "La città è in guerra con le banche. L'acqua costa."),
                ("cerca02", "Notizie", "2026-05-20 12:00:00", None, "da girare all'avvocato", "Due guerre, una banca, una notizia. Bozza."),
                ("cerca03", "<b>Titolo ostile</b>", "2025-01-01 12:00:00", None, None, "zibaldone <script>alert(1)</script>")):
            c.execute("INSERT OR REPLACE INTO snapshots(short,url,title,ts,status,tags,note,kind) VALUES(?,?,?,?,'ready',?,?,'page')",
                      (s, f"https://www.{s}.example/p", t, ts, tags, note))
            c.execute("DELETE FROM snapshots_fts WHERE short=?", (s,))
            c.execute("INSERT INTO snapshots_fts VALUES(?,?,?,?,?,?)", (s, t, f"https://www.{s}.example/p", body, tags, note))
        c.commit()
        c.close()

    def test_ricerca(self):
        self.semina()
        A, B, C = "cerca01", "cerca02", "cerca03"
        for q, attese in {
                "citta": {A}, "CITTÀ": {A}, "guerra": {A, B}, "guerre banca": {A, B}, '"una banca"': {B}, '"guerra banca"': set(),
                "guerra -bozza": {A}, "guerra NOT bozza": {A}, "zibaldone OR città": {A, C}, "guerr*": {A, B}, "l'acqua": {A},
                "(zibaldone OR bozza) guerra": {B}, "etichetta:clima": {A}, 'etichetta:"roma nord"': {A}, "etichetta:rom": set(),
                "nota:avvocato": {B}, "titolo:notizia": {B}, "sito:cerca02.example": {B}, "guerra dal:2026-04": {B},
                "guerra al:2026-03-10": {A}, "guerra -etichetta:clima": {B}, "zibaldone)": {C}, "((zibaldone": {C}}.items():
            with self.subTest(q):
                j, s = self.cerca(q)
                self.assertIsNone(j["error"])
                self.assertEqual(s & {A, B, C}, attese)
        for q in ("-bozza", "dal:ieri", "stato:boh", "***", "(" * 30 + "a"):
            with self.subTest(q):
                self.assertTrue(self.cerca(q)[0]["error"])
        for q in ('"', 'a"b', "' OR 1=1 --", "a:b:c", "NEAR(a b)", "OR OR", "body:x", "{title}:x", "^a", "a + b"):
            with self.subTest(q):
                self.assertNotIn("non riuscita", self.cerca(q)[0]["error"] or "")
        self.assertEqual(self.cerca("zibaldonne")[0]["forse"], "zibaldone")

    def test_scheda_etichette_note(self):
        self.semina()
        p = self.pagina("index.php", {"q": "zibaldone"})
        self.assertIn("<mark>zibaldone</mark> &lt;script&gt;", p)
        self.assertNotIn("<script>alert(1)", p)
        self.assertNotIn("<b>Titolo ostile", p)
        self.pagina("nota.php", post={"short": "cerca03", "tags": " Clima, <b>X</b>,clima", "note": "Vedi </textarea><script>x"})
        r = self.riga("cerca03")
        self.assertEqual((r["tags"], r["note"]), ("clima,b x b", "Vedi </textarea><script>x"))
        self.assertIn("cerca03", self.cerca("nota:vedi etichetta:clima")[1])
        p = self.pagina("scheda.php", {"s": "cerca03"})
        self.assertIn("Vedi &lt;/textarea&gt;", p)
        self.assertIn("non è in archivio", self.pagina("scheda.php", {"s": "../../etc"}))
        for v in ("sheet", "ledger"):
            self.assertIn("cerca03", self.pagina("index.php", {"view": v}))

    def test_versioni_e_stato(self):
        self.lavora("versio1", "/articolo")
        c = sqlite3.connect(self.db)
        c.execute("UPDATE snapshots SET tags='clima', ts=datetime(ts,'-1 day') WHERE short='versio1'")
        c.commit()
        self.assertEqual(self.lavora("versio2", "/articolo", "versio1")[1]["tappa"], "6/6 Impronte e marca temporale")
        (self.data / "versio2/text.txt").write_text("Riga nuova del testo\n")
        p = self.pagina("scheda.php", {"s": "versio2", "con": "versio1"})
        self.assertIn("Che cosa è cambiato", p)
        self.assertIn("<ins>", p)
        self.assertIn("scheda.php?s=versio1", p)
        c.execute("UPDATE snapshots SET ts=datetime(ts,'-2 day') WHERE short='versio2'")
        c.execute("INSERT INTO snapshots(short,url,status,tappa,started_at) VALUES('invivo1','https://e.example/','running','2/6 Il browser visita la pagina',datetime('now','-5 seconds'))")
        c.commit()
        j = json.loads(self.pagina("stato.php", {"s": "invivo1,versio1,../x"}))["prove"]
        self.assertEqual(set(j), {"invivo1", "versio1"})
        self.assertEqual((j["invivo1"]["testo"], j["invivo1"]["perc"], j["versio1"]["stato"]), ("Il browser visita la pagina", 25, "ready"))
        self.assertIn('data-vivo="invivo1"', self.pagina("index.php"))
        c.execute("DELETE FROM snapshots WHERE short='invivo1'")
        c.commit()
        r = self.php("-r", 'require $argv[1]."/config.php"; require $argv[1]."/lib.php"; echo chain_tags("versio1");', self.app)
        self.assertEqual(r.stdout, "clima")
        c.close()

    def test_recupero_conta_dall_avvio(self):
        sql = re.search(r'query\("(SELECT short FROM snapshots WHERE status=.*?)"\)->fetchAll', (APP / "cron-snapper.sh").read_text(), re.S)
        q = sql[1].replace('\\"', "'")
        c = sqlite3.connect(self.db)
        c.executemany("INSERT INTO snapshots(short,url,status,kind,ts,started_at) VALUES(?,'u','running','page',datetime('now',?),datetime('now',?))",
                      [("codalun", "-90 minutes", "-2 minutes"), ("morto01", "-90 minutes", "-40 minutes")])
        self.assertEqual([x[0] for x in c.execute(q)], ["morto01"])
        c.close()

    def test_wacz(self):
        """Il file si apre come ZIP e tutto cio' che dichiara (impronte, indice, pagine) corrisponde."""
        d, r = self.lavora("wacz001", "/vai")
        f = self.tmp / "prova.wacz"
        self.assertIn("esportata", self.php(self.app / "prova.php", "wacz", "wacz001", f).stdout)
        self.assertEqual(self.php(self.app / "prova.php", "wacz", "wacz001", f).returncode, 1)      # non sovrascrive
        with zipfile.ZipFile(f) as z:
            self.assertIsNone(z.testzip())
            self.assertTrue(all(i.compress_type == zipfile.ZIP_STORED for i in z.infolist()))
            pkg = json.loads(z.read("datapackage.json"))
            dig = json.loads(z.read("datapackage-digest.json"))
            self.assertEqual(dig["hash"], "sha256:" + hashlib.sha256(z.read("datapackage.json")).hexdigest())
            self.assertEqual({x["path"] for x in pkg["resources"]} | {"datapackage.json", "datapackage-digest.json"}, set(z.namelist()))
            for x in pkg["resources"]:
                b = z.read(x["path"])
                self.assertEqual((x["bytes"], x["hash"]), (len(b), "sha256:" + hashlib.sha256(b).hexdigest()), x["path"])
            warc = z.read("archive/wacz001.warc.gz")
            self.assertEqual(warc, (d / "warc/wacz001.warc.gz").read_bytes())
            self.assertIn(hashlib.sha256(warc).hexdigest(), z.read("snapper/SHA256SUMS").decode())
            righe = z.read("indexes/index.cdxj").decode().splitlines()
            self.assertEqual(righe, sorted(righe))
            for x in righe:
                j = json.loads(x.split(" ", 2)[2])
                rec = gzip.decompress(warc[int(j["offset"]):int(j["offset"]) + int(j["length"])])
                self.assertIn(f"WARC-Target-URI: {j['url']}\r\n".encode(), rec)
            testa, *pag = map(json.loads, z.read("pages/pages.jsonl").decode().splitlines())
            self.assertEqual((testa["format"], len(pag)), ("json-pages-1.0", 1))
            self.assertEqual((pag[0]["url"], pag[0]["title"]), (self.url + "/articolo", "Titolo & prova"))
            self.assertIn("RESO-DAL-JAVASCRIPT", pag[0]["text"])
            self.assertRegex(pag[0]["ts"], r"^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$")
            self.assertEqual(pkg["mainPageUrl"], pag[0]["url"])
        n = self.php("-r", 'require $argv[1]."/config.php"; require $argv[1]."/provalib.php"; require $argv[1]."/waczlib.php"; echo wacz_peso(wacz_parti(pv_row("wacz001")));', self.app)
        self.assertEqual(n.stdout, str(f.stat().st_size))          # e' il Content-Length del download
        self.assertIn('href="wacz.php?s=wacz001"', self.pagina("scheda.php", {"s": "wacz001"}))
        self.assertIn("non ha un WARC", self.pagina("wacz.php", {"s": "nulla01"}))

    @unittest.skipUnless({"curl", "dom", "mbstring"} <= set(subprocess.run(["php", "-m"], capture_output=True, text=True).stdout.split()), "servono php-curl, php-xml e php-mbstring")
    def test_wayback(self):
        d, r = self.lavora("wayba01", "/articolo")
        u = self.url + "/articolo"
        ora = time.strftime("%Y%m%d%H%M%S", time.gmtime(time.time() - 7200))
        Sito.copie = [["20200101000000", u, "text/html", "200", "A"], [ora, u, "text/html", "200", "B"], ["riga", "rotta", "<b>", "200", "C"]]
        self.assertIn("Cerca una copia", self.pagina("scheda.php", {"s": "wayba01"}))
        self.pagina("wayback.php", post={"short": "wayba01"})
        p = self.pagina("scheda.php", {"s": "wayba01"})
        self.assertIn("identico, byte per byte", p)
        self.assertIn("2 ore prima", p)
        self.pagina("wayback.php", post={"short": "wayba01", "ts": "20200101000000"})
        p = self.pagina("scheda.php", {"s": "wayba01"})
        self.assertRegex(p, r"9\d% di parole in comune")
        self.assertIn("<del>", p)
        self.assertIn("poi sparita", p)
        self.assertNotIn("riga", json.dumps([x[0] for x in Sito.copie[:2]]))
        # nessuna copia, e servizio che rifiuta
        c = sqlite3.connect(self.db)
        for s, path in (("wayba02", "/mai-vista"), ("wayba03", "/troppe")):
            c.execute("INSERT INTO snapshots(short,url,status,kind) VALUES(?,?,'ready','page')", (s, self.url + path))
        c.execute("INSERT INTO snapshots(short,url,status,kind) VALUES('wayba04',?,'ready','vista')", (u,))
        c.commit()
        c.close()
        self.pagina("wayback.php", post={"short": "wayba02"})
        self.assertIn("non ha copie riuscite", self.pagina("scheda.php", {"s": "wayba02"}))
        self.pagina("wayback.php", post={"short": "wayba03"})
        self.assertIn("Troppe richieste", self.pagina("scheda.php", {"s": "wayba03"}))
        self.assertNotIn('id="wayback"', self.pagina("scheda.php", {"s": "wayba04"}))      # una pagina privata non si segnala a nessuno

    def servi(self):
        """L'interfaccia vera via HTTP, con il worker che parte da solo."""
        www = self.tmp / "www"
        if not www.exists():
            www.mkdir()
            (www / "snapper").symlink_to(self.app)
        with socket.socket() as s:
            s.bind(("127.0.0.1", 0))
            porta = s.getsockname()[1]
        env = {**os.environ, "PHP_CLI_SERVER_WORKERS": "4", "SNAPPER_DATA": str(self.data), "SNAPPER_ARCH": str(self.arch), "SNAPPER_APP": str(self.app),
               "SNAPPER_TEST": "1", "SNAPPER_TEST_ALLOW": json.dumps([self.host]), "SNAPPER_BROWSER": "/inesistente"}
        p = subprocess.Popen(["php", "-S", f"127.0.0.1:{porta}", "-t", www], env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
        def ferma():
            os.killpg(p.pid, 15)
            p.wait(10)
        self.addCleanup(ferma)
        for _ in range(100):
            with socket.socket() as s:
                if s.connect_ex(("127.0.0.1", porta)) == 0:
                    return f"http://127.0.0.1:{porta}/snapper"
            time.sleep(.05)
        self.fail("server PHP non partito")

    def token(self, nome, ambiti="browser"):
        t = "snp_" + hashlib.sha256(nome.encode()).hexdigest()
        c = sqlite3.connect(self.db)
        c.execute("INSERT INTO api_tokens(name,token_hash,scopes) VALUES(?,?,?)", (nome, hashlib.sha256(t.encode()).hexdigest(), ambiti))
        c.commit()
        c.close()
        return t

    def invia(self, base, tok, azione, corpo=None, q=""):
        dati = corpo if isinstance(corpo, bytes) else json.dumps(corpo or {}).encode()
        r = urllib.request.Request(f"{base}/ricevi.php?a={azione}{q}", dati, {"Authorization": f"Bearer {tok}", "Content-Type": "application/octet-stream"})
        try:
            with urllib.request.urlopen(r, timeout=60) as x:
                return x.status, json.load(x)
        except urllib.error.HTTPError as e:
            with e:
                return e.code, json.load(e)

    def aspetta(self, short):
        for _ in range(240):
            r = self.riga(short)
            # "ready" arriva prima del verbale: la fine vera e' scritta nel registro
            if r["status"] == "error" or f"DONE  {short} " in (self.data / "worker.log").read_text():
                return self.riga(short)
            time.sleep(.5)
        self.fail("cattura non conclusa: " + (self.data / "worker.log").read_text()[-1500:])

    def spedisci(self, base, tok, url, pagina, testo=b"", img=b"", **x):
        code, j = self.invia(base, tok, "inizia", {"url": url, "title": "Titolo", **x})
        if code != 201:
            return code, j
        i, imp = j["id"], {}
        for f, b in (("pagina", pagina), ("testo", testo), ("immagine", img)):
            for da in range(0, len(b), 1000000):
                self.assertEqual(self.invia(base, tok, "pezzo", b[da:da + 1000000], f"&id={i}&f={f}&da={da}")[0], 200)
            if b:
                imp[f] = hashlib.sha256(b).hexdigest()
        return self.invia(base, tok, "concludi", {"id": i, "impronte": imp})

    def test_ricezione(self):
        base, tok, altro, dati_api = self.servi(), self.token("casa"), self.token("lavoro"), self.token("bot", "capture,read")
        for t in ("snp_" + "0" * 64, dati_api, "x"):
            self.assertEqual(self.invia(base, t, "ciao")[0], 401)
        self.assertEqual(self.invia(base, tok, "ciao")[1]["nome"], "casa")
        r = urllib.request.Request(base + "/api.php?a=recent", headers={"Authorization": "Bearer " + tok})
        with self.assertRaises(urllib.error.HTTPError) as e:         # e il token del browser non apre l'API
            urllib.request.urlopen(r)
        self.assertEqual(e.exception.code, 403)
        e.exception.close()
        for u in ("file:///etc/passwd", "javascript:alert(1)", "https://u:p@e.example/", "https://e.example/<b>", "", ["x"]):
            self.assertEqual(self.invia(base, tok, "inizia", {"url": u})[0], 422, u)
        self.assertEqual(self.invia(base, tok, "cattura", {"url": "http://127.0.0.1:1/"})[0], 422)
        # pezzi fuori posto, invio di un altro, file non previsti, impronta sbagliata
        i = self.invia(base, tok, "inizia", {"url": "https://intranet.invalid/a"})[1]["id"]
        self.assertEqual(self.invia(base, tok, "pezzo", b"abc", f"&id={i}&f=pagina&da=0")[0], 200)
        for q in ("&f=pagina&da=0", "&f=pagina&da=9", "&f=pagina"):
            self.assertEqual(self.invia(base, tok, "pezzo", b"abc", f"&id={i}{q}")[0], 409)
        for q in ("&f=../x&da=0", "&f=richiesta.json&da=0", "&da=0"):
            self.assertEqual(self.invia(base, tok, "pezzo", b"abc", f"&id={i}{q}")[0], 400)
        self.assertEqual(self.invia(base, altro, "pezzo", b"abc", f"&id={i}&f=testo&da=0")[0], 404)
        self.assertEqual(self.invia(base, tok, "pezzo", b"abc", "&id=../../x&f=testo&da=0")[0], 404)
        self.assertEqual(self.invia(base, tok, "pezzo", b"a" * (2 * 1024 * 1024 + 1), f"&id={i}&f=pagina&da=3")[0], 413)
        self.assertEqual(self.invia(base, tok, "concludi", {"id": i, "impronte": {"pagina": "0" * 64}})[0], 422)
        self.assertEqual(self.spedisci(base, tok, "https://intranet.invalid/a", b"<p>x", img=b"non e' un PNG")[0], 422)
        self.assertEqual(list((self.data / ".arrivi").iterdir()), [])
        # una pagina ostile arriva fino in fondo senza toccare il server ne' diventare pubblica
        html = f"""<!doctype html><meta charset=utf-8><title>x</title><h1>Pagina interna</h1>{LUNGO}
            <iframe src="file://{Sito.segreto}" width=600></iframe><img src="{self.url}/accettato"><script>document.body.textContent='BUCATO'</script>""".encode()
        prima = Sito.accettati
        code, j = self.spedisci(base, tok, "https://intranet.invalid/a", html, b"Pagina interna con parolaunica\n" * 5, tags="Lavoro", dati={"http_status": 200, "browser": "Firefox/<b>", "risorse_mancanti": 2})
        self.assertEqual(code, 201, j)
        s = j["short"]
        r = self.aspetta(s)
        d = self.data / s
        self.assertEqual((r["status"], r["kind"], r["quality"], r["tags"], r["source"], r["http_status"], r["title"]),
                         ("ready", "vista", "ok", "lavoro", "browser:casa", 200, "Titolo"), r["status_msg"])
        self.assertEqual((d / "page.singlefile.html").read_bytes(), html)
        self.assertEqual(Sito.accettati, prima)
        self.assertFalse((self.arch / s).exists() or (self.arch / s).is_symlink())
        t = subprocess.run(["pdftotext", d / "page.pdf", "-"], capture_output=True, text=True).stdout
        self.assertIn("Pagina interna", t)
        self.assertNotRegex(t, "SEGRETO|BUCATO")
        t = " ".join(subprocess.run(["pdftotext", d / "verbale.pdf", "-"], capture_output=True, text=True).stdout.split())
        self.assertIn("pagina inviata dal browser", t)
        self.assertIn("non è stata scaricata dal server", t)
        self.assertIn("non è stata scaricata dal server", self.verifica(c=r["verify_code"]))
        self.assertIn(s, self.cerca("parolaunica tipo:vista")[1])
        self.assertEqual(self.invia(base, tok, "stato", {"short": s})[1]["stato"], "ready")
        self.assertEqual(self.invia(base, altro, "stato", {"short": s})[0], 404)
        self.assertEqual(self.invia(base, tok, "ciao", {"url": "https://intranet.invalid/a"})[1]["prove"], 1)
        # i file: niente senza accesso
        class Fermo(urllib.request.HTTPRedirectHandler):
            def redirect_request(self, *a):
                return None
        for x in ("", "shot.png", "capture.json"):
            with self.assertRaises(urllib.error.HTTPError) as e:
                urllib.request.build_opener(Fermo).open(f"{base}/vista.php/{s}/{x}")
            self.assertIn("login.php", e.exception.headers["Location"])
            e.exception.close()
        p = self.pagina("scheda.php", {"s": s})
        self.assertIn(f"/snapper/vista.php/{s}/page.singlefile.html", p)
        self.assertNotIn(f"/archives/{s}", p + self.pagina("index.php") + self.pagina("index.php", {"view": "ledger"}))
        self.assertNotIn("resnap.php", p)
        self.pagina("resnap.php", post={"short": s})
        # stessa pagina di nuovo: nuova versione della stessa catena
        s2 = self.spedisci(base, tok, "https://intranet.invalid/a", html)[1]["short"]
        self.assertEqual(self.aspetta(s2)["parent_short"], s)

    def test_collega_browser(self):
        self.pagina("browser.php", post={"a": "collega", "nome": "Firefox <Casa>"})
        c = sqlite3.connect(self.db)
        r = c.execute("SELECT id, scopes, token_hash FROM api_tokens WHERE name='firefox-casa'").fetchone()
        self.assertEqual((r[1], len(r[2])), ("browser", 64))
        self.assertIn("firefox-casa", self.pagina("browser.php"))
        self.pagina("browser.php", post={"a": "scollega", "id": r[0]})
        self.assertTrue(c.execute("SELECT revoked FROM api_tokens WHERE id=?", (r[0],)).fetchone()[0])
        # un token dell'API non si revoca e non si sostituisce da qui
        self.token("api-vera", "capture")
        i = c.execute("SELECT id FROM api_tokens WHERE name='api-vera'").fetchone()[0]
        self.pagina("browser.php", post={"a": "scollega", "id": i})
        c.execute("UPDATE api_tokens SET revoked=CURRENT_TIMESTAMP WHERE name='firefox-casa'")
        c.commit()
        self.pagina("browser.php", post={"a": "collega", "nome": "api-vera"})
        self.assertEqual(c.execute("SELECT scopes, revoked FROM api_tokens WHERE id=?", (i,)).fetchone(), ("capture", None))
        c.close()

    def browser(self, *extra):
        """Chromium senza il proxy filtrante, che non lascerebbe raggiungere questo computer"""
        args = cap.chrome_args
        via = ("--proxy", "--host-resolver")
        cap.chrome_args = lambda *a: [x for x in args(*a) if not x.startswith(via)][:-1] + ["about:blank"]
        try:
            proc, profilo, fr, to = cap.launch(1, os.environ.get("SNAPPER_NO_SANDBOX") == "1")
        finally:
            cap.chrome_args = args
        self.addCleanup(cap.close, proc, profilo, to, fr)
        cdp = cap.CDP(fr, to)
        t = cdp.call("Target.createTarget", {"url": "about:blank"}, session=None)["targetId"]
        s = cdp.call("Target.attachToTarget", {"targetId": t, "flatten": True}, session=None)["sessionId"]
        def js(x):
            r = cdp.call("Runtime.evaluate", {"expression": x, "awaitPromise": True, "returnByValue": True}, 60, session=s)
            self.assertNotIn("exceptionDetails", r, x)
            return r["result"].get("value")
        def apri(url):
            js("window.vecchia = 1")
            cdp.call("Page.navigate", {"url": url}, session=s)
            pronta()
        def pronta():
            for _ in range(120):
                if js("!window.vecchia && document.readyState === 'complete'"):
                    return
                time.sleep(.1)
            self.fail("pagina non caricata")
        cdp.call("Page.enable", session=s)
        cdp.call("Page.addScriptToEvaluateOnNewDocument", {"source":
                 "window.rotte = []; addEventListener('securitypolicyviolation', e => rotte.push(e.violatedDirective + ' ' + e.blockedURI + ' ' + e.sourceFile + ':' + e.lineNumber));"
                 "addEventListener('error', e => rotte.push('errore ' + e.message));"
                 "window.confirm = d => { window.domanda = d; return false; };"}, session=s)
        return js, apri, pronta

    def test_interfaccia_protetta(self):
        """Accesso vero e tutte le pagine in Chromium: nessuna violazione della CSP, conferme e filtri attivi."""
        self.semina()
        c = sqlite3.connect(self.db)
        c.execute("INSERT INTO watches(url,title,last_short) VALUES('https://example.org/','Da tenere','cerca01')")
        c.commit()
        c.close()
        base = self.servi()
        with urllib.request.urlopen(base + "/login.php") as r:
            t = r.headers
        self.assertIn("script-src 'self'", t["Content-Security-Policy"])
        self.assertNotIn("unsafe", t["Content-Security-Policy"])
        self.assertEqual((t["X-Content-Type-Options"], t["X-Frame-Options"]), ("nosniff", "DENY"))
        self.assertIsNone(t["Strict-Transport-Security"])
        js, apri, pronta = self.browser()
        apri(base + "/login.php")
        js("u.value = 'prova'; p.value = 'prova-locale'; window.vecchia = 1; document.forms[0].requestSubmit()")
        pronta()
        self.assertIn("Provino", js("document.title.toLowerCase()").replace("provino", "Provino"))
        for pag in ("index.php?view=sheet", "index.php?view=ledger", "scheda.php?s=cerca01", "watches.php", "sites.php", "wiki.php", "browser.php",
                    "replay.php?short=cerca01", "verifica.php"):
            apri(f"{base}/{pag}")
            self.assertIn("snapper", js("document.title.toLowerCase()"), pag + self.pagina(pag.split("?")[0], dict(urllib.parse.parse_qsl(pag.partition("?")[2])))[-300:])
            self.assertEqual(js("rotte.join('\\n')"), "", pag)
            self.assertEqual(js("(document.querySelector('[style],[onclick],[onsubmit],script:not([src]),style') || {outerHTML: ''}).outerHTML"), "", pag)
            self.assertGreater(js("document.styleSheets.length && document.styleSheets[0].cssRules.length"), 100, pag)
        # il rifiuto della conferma ferma davvero l'eliminazione
        apri(base + "/scheda.php?s=cerca01")
        js("document.querySelector('form[action=\"delete.php\"] button').click()")
        time.sleep(1)
        self.assertEqual(js("domanda"), "Eliminare definitivamente cerca01?")
        self.assertEqual(self.riga("cerca01")["status"], "ready")
        apri(base + "/watches.php")
        js("document.querySelector('button[value=del]').click()")
        time.sleep(.5)
        self.assertIn("Eliminare il watch", js("domanda"))
        # filtro rapido e profili del modulo dei siti
        self.assertEqual(js("flt.value = 'zzz'; flt.dispatchEvent(new Event('input', {bubbles: true})); document.querySelector('#grid tbody tr').offsetHeight"), 0)
        apri(base + "/sites.php")
        self.assertTrue(js("stf.elements.depth.value !== '' && Object.keys(JSON.parse(stf.dataset.profili)).length > 1"))

    def test_hsts(self):
        # php-cli non mostra le intestazioni: si guarda che cosa verrebbe chiesto a header()
        prova = lambda conf, https: subprocess.run(
            ["php", "-r", "namespace P; function header($h) { echo $h, \"\\n\"; } function headers_sent() { return false; } "
             + conf + " $_SERVER['HTTPS'] = $argv[2]; $s = file_get_contents($argv[1]); $i = strpos($s, 'function intestazioni_sicure'); "
             "eval('namespace P; ' . substr($s, $i, strpos($s, '\n}\n', $i) + 3 - $i)); intestazioni_sicure();", str(APP / "lib.php"), https],
            capture_output=True, text=True, check=True).stdout
        si = "\\define('HSTS_MAX_AGE', 300);"
        self.assertIn("Strict-Transport-Security: max-age=300\n", prova(si, "on"))
        self.assertNotIn("Strict", prova(si, "off"))
        self.assertNotIn("Strict", prova("", "on"))

    def test_altri_percorsi(self):
        """Indirizzi e cartelle diversi da quelli predefiniti, presi solo da config.php."""
        d = pathlib.Path(tempfile.mkdtemp(dir=self.tmp))
        app = d / "programma"
        shutil.copytree(self.app, app)
        cfg = (app / "config.php").read_text().replace("APP_URL        = '/snapper'", "APP_URL        = '/prove'").replace("ARCH_URL       = '/archives'", "ARCH_URL       = '/copie'")
        self.assertIn("'/copie'", cfg)
        (app / "config.php").write_text(cfg.replace(f"DATA_DIR       = '{self.data}'", f"DATA_DIR       = '{d}/dati'"))
        r = self.php("-r", 'require $argv[1]."/config.php"; require $argv[1]."/lib.php"; require $argv[1]."/provalib.php"; layout_head("x"); layout_masthead();'
                     'echo prova_base(["short"=>"a"]), prova_base(["short"=>"b","kind"=>"vista"]), pv_verify_url(["verify_code"=>"c"]);', app)
        self.assertEqual(r.stderr, "")
        for x in ('href="/prove/assets/snapper.css', 'href="/prove/index.php"', "/copie/a/prove/vista.php/bhttps://snapper.example/prove/verifica.php?c=c"):
            self.assertIn(x, r.stdout)
        self.assertNotIn("/snapper/", r.stdout)
        amb = {k: v for k, v in os.environ.items() if not k.startswith("SNAPPER_")}
        r = subprocess.run(["bash", "-c", '. "$1/percorsi.sh"; echo "$APPDIR|$DATA|$ARCH|$DB"', "x", app], env=amb, capture_output=True, text=True)
        self.assertEqual(r.stdout.strip(), f"{app}|{d}/dati|{self.arch}|{d}/dati/snapper.db", r.stderr)
        (app / "config.php").write_text("<?php")
        r = subprocess.run(["bash", "-c", '. "$1/percorsi.sh"; echo arrivato', "x", app], env=amb, capture_output=True, text=True)
        self.assertEqual((r.returncode, r.stdout), (1, ""))

    def test_configurazione_di_prima(self):
        """Una config.php con dentro le funzioni funziona ancora, e si riduce senza cambiare valori."""
        d = pathlib.Path(tempfile.mkdtemp(dir=self.tmp))
        shutil.copy(APP / "nucleo.php", d)
        n = (APP / "nucleo.php").read_text()
        valori = (self.app / "config.php").read_text().split("require __DIR__")[0].replace("const APP_URL ", "// const APP_URL ")
        f = d / "config.php"
        f.write_text(valori + n[n.index("/* ---- Segreti"):])
        corta = lambda: self.php(REPO / "deploy/accorcia-config.php", f)
        r = corta()
        self.assertEqual(r.returncode, 0, r.stderr)
        self.assertNotIn("function", r.stdout)
        self.assertTrue(r.stdout.endswith("require __DIR__ . '/nucleo.php';\n"))
        prima = f.read_text()
        f.write_text(prima + "\nfunction mia() {}\n")
        r = corta()
        self.assertEqual((r.returncode, r.stdout), (1, ""))
        self.assertIn("mia", r.stderr)
        f.write_text(prima.replace("$auth['user'] ?? 'admin'", "'altro'"))      # credenziali scritte nel file
        self.assertEqual(corta().returncode, 1)

    def test_estensione(self):
        """L'estensione vera, in Chromium, dalla pagina aperta alla prova conclusa."""
        base, tok = self.servi(), self.token("chromium")
        est = self.tmp / "estensione"
        shutil.copytree(REPO / "estensione", est)
        m = json.loads((est / "manifest.json").read_text())
        # in esercizio li concede il clic sull'icona, che qui non c'e'
        m["host_permissions"] = ["<all_urls>"]
        (est / "manifest.json").write_text(json.dumps(m))
        args = cap.chrome_args
        def con_estensione(*a):
            via = ("--disable-extensions", "--proxy", "--host-resolver", "--disable-component-extensions")
            return [x for x in args(*a) if not x.startswith(via)][:-1] + [f"--load-extension={est}", f"--disable-extensions-except={est}", "about:blank"]
        cap.chrome_args = con_estensione
        try:
            proc, profilo, fr, to = cap.launch(1, os.environ.get("SNAPPER_NO_SANDBOX") == "1")
        finally:
            cap.chrome_args = args
        self.addCleanup(cap.close, proc, profilo, to, fr)
        cdp = cap.CDP(fr, to)
        sfondo = None
        for _ in range(60):
            for t in cdp.call("Target.getTargets", session=None)["targetInfos"]:
                if t["type"] == "service_worker" and t["url"].endswith("/sfondo.js"):
                    sfondo = t
            if sfondo:
                break
            time.sleep(.25)
        self.assertTrue(sfondo, "estensione non caricata")
        sw = cdp.call("Target.attachToTarget", {"targetId": sfondo["targetId"], "flatten": True}, session=None)["sessionId"]
        def js(x, sessione=sw, tempo=90):
            r = cdp.call("Runtime.evaluate", {"expression": x, "awaitPromise": True, "returnByValue": True}, tempo, session=sessione)
            self.assertNotIn("exceptionDetails", r, x)
            return r["result"].get("value")
        for _ in range(60):                 # il processo c'e' prima che sfondo.js sia stato eseguito
            if js("typeof leggiCodice") == "function":
                break
            time.sleep(.25)
        self.assertIn("HTTPS", js("(async()=>{try{leggiCodice('http://casa.example/snapper#snp_'+'0'.repeat(64))}catch(e){return e.message}})()"))
        self.assertEqual(js(f"azioni.collega({{codice:'{base}#{tok}'}}).then(r=>r.nome)"), "chromium")
        url = self.url + "/riservata"
        tab = js(f"chrome.tabs.create({{url:'{url}',active:true}}).then(t=>t.id)")
        for _ in range(60):
            if js(f"chrome.tabs.get({tab}).then(t=>t.status+t.title)") == "completeArea riservata":
                break
            time.sleep(.25)
        s = js(f"archivia({tab},'vista',{{url:'{url}',tags:'prova'}})")
        self.assertTrue(s, js(f"chrome.storage.session.get('s{tab}').then(x=>JSON.stringify(x))"))
        r = self.aspetta(s)
        d = self.data / s
        self.assertEqual((r["status"], r["kind"], r["title"], r["tags"], r["http_status"]), ("ready", "vista", "Area riservata", "prova", 200), r["status_msg"])
        h = (d / "page.singlefile.html").read_text()
        for x in ("Ciao Ada", "RESO-DAL-JAVASCRIPT", "NELL-OMBRA", 'shadowrootmode="open"', "data:image/svg+xml", "rgb(1, 2, 3)", 'data-snapper-riquadro'):
            self.assertIn(x, h)
        for x in ("SEGRETISSIMA", "SCRITTO-ORA", "bozza-html", "predefinito", "<script", "onload", 'action="'):
            self.assertNotIn(x, h)
        self.assertNotRegex(h, r'url\("?/|src="(/|http)')
        t = (d / "text.txt").read_text()
        self.assertIn("RESO-DAL-JAVASCRIPT", t)
        self.assertNotIn("SEGRETISSIMA", t)
        j = json.loads((d / "capture.json").read_text())
        self.assertEqual((j["estensione"], j["collegamento"], j["risorse_mancanti"]), (m["version"], "chromium", 1))
        self.assertGreaterEqual(j["altezza_catturata"], j["altezza_documento"] - 2)
        # immagine intera: la barra fissa solo in cima, il riquadro rosso in fondo
        blu, rosso, alto = self.colori(d / "shot.png")
        self.assertEqual(blu, [0, 40])
        self.assertGreater(rosso[0], alto - 200)
        # la pagina e' tornata com'era
        self.assertEqual(js(f"inPagina({tab},()=>[scrollY,getComputedStyle(document.querySelector('header')).visibility,pw.value,document.querySelector('header').getAttribute('style')].join('|'))"), "0|visible|SEGRETISSIMA|")
        # permessi dei messaggi, e cattura dal server
        self.assertEqual(js("azioni.risorsa({url:'https://e.example/x.png'},{tab:{id:-1}}).then(()=>1,e=>e.message)"), "richiesta non ammessa")
        js(f"archivia({tab},'server',{{url:'http://127.0.0.1:1/'}})")
        self.assertIn("Il server non può aprire", js(f"chrome.storage.session.get('s{tab}').then(x=>x['s{tab}'].errore)"))

    def colori(self, png):
        """righe occupate dal blu e dal rosso pieni a sinistra, e altezza (PNG a 8 bit)"""
        import struct
        import zlib
        b, i, dati = png.read_bytes(), 8, b""
        while i < len(b):
            n, t = struct.unpack(">I4s", b[i:i + 8])
            if t == b"IHDR":
                w, h, _, tipo = struct.unpack(">IIBB", b[i + 8:i + 18])
            elif t == b"IDAT":
                dati += b[i + 8:i + 8 + n]
            i += 12 + n
        k = {2: 3, 6: 4}[tipo]
        raw, prec, righe = zlib.decompress(dati), bytearray(w * k), []
        for y in range(h):
            f, r = raw[y * (w * k + 1)], bytearray(raw[y * (w * k + 1) + 1:(y + 1) * (w * k + 1)])
            for x in range(len(r)):
                a, u, c = (r[x - k] if x >= k else 0), prec[x], (prec[x - k] if x >= k else 0)
                if f == 1:
                    r[x] = (r[x] + a) & 255
                elif f == 2:
                    r[x] = (r[x] + u) & 255
                elif f == 3:
                    r[x] = (r[x] + (a + u) // 2) & 255
                elif f == 4:
                    p = a + u - c
                    r[x] = (r[x] + min((abs(p - a), 0, a), (abs(p - u), 1, u), (abs(p - c), 2, c))[2]) & 255
            righe.append(tuple(r[300 * k:300 * k + 3]))
            prec = r
        def tratto(c):
            y = [n for n, x in enumerate(righe) if x == c]
            return [y[0], y[-1] + 1] if y else []
        return tratto((0, 0, 255)), tratto((255, 0, 0)), h


if __name__ == "__main__":
    unittest.main()
