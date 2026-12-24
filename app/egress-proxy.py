#!/usr/bin/env python3
"""Snapper - proxy filtrante: tutto il traffico delle catture passa da qui.

Chromium esegue il JavaScript delle pagine e fa le sue richieste da solo:
la barriera del crawler (crawllib.php) non lo vede. Così ogni connessione di
Chromium passa da qui, che applica le stesse regole:
  - si risolve il nome e si rifiuta se anche un solo indirizzo non è pubblico,
    è nei blocchi esclusi (NAT64, 6to4, Teredo, multicast, reti di prova...)
    o è un IP pubblico di questo server;
  - ci si collega proprio all'indirizzo verificato (niente DNS rebinding);
  - solo porte web; CONNECT per HTTPS, inoltro semplice per HTTP.
Chromium va avviato con --proxy-server verso questo proxy, con
--proxy-bypass-list=<-loopback> (anche il loopback passa da qui) e con
--host-resolver-rules che gli impedisce di risolvere nomi da solo.

Uso:  egress-proxy.py '<json: IP del server>' ['<json: host:porta ammessi, solo collaudo>']
Scrive sulla prima riga di stdout la porta su cui ascolta (solo 127.0.0.1);
le connessioni rifiutate vanno su stderr come "BLOCCATA host:porta motivo".
le connessioni riuscite come "CONNESSA host:porta ip".
Con SNAPPER_PROXY_UNIX=<percorso> ascolta anche su quel socket Unix: è l'unica
uscita del browser quando gira nel servizio isolato (snapper-browser@.service).
Termina quando si chiude il suo stdin (cioè quando termina chi l'ha avviato).
"""

import asyncio
import ipaddress
import json
import os
import socket
import sys

PORTS = {80, 443, 8000, 8080, 8443}
EXTRA_DENY = [ipaddress.ip_network(n) for n in (
    "100.64.0.0/10", "192.0.0.0/24", "192.0.2.0/24", "198.18.0.0/15", "198.51.100.0/24", "203.0.113.0/24",
    "224.0.0.0/4", "240.0.0.0/4",
    "64:ff9b::/96", "64:ff9b:1::/48", "2002::/16", "2001::/32", "2001:db8::/32", "100::/64", "ff00::/8",
)]
SELF = set(json.loads(sys.argv[1]) if len(sys.argv) > 1 else [])
# solo collaudo: elenco esplicito di "host:porta" locali ammessi (la produzione non lo passa mai)
TEST_ALLOW = set(json.loads(sys.argv[2]) if len(sys.argv) > 2 else [])
HEAD_MAX = 64 * 1024
# aggiornamenti e servizi che Chromium contatta da sé anche con --disable-*:
# non fanno parte di nessuna pagina
BROWSER_HOSTS = {"clients2.google.com", "update.googleapis.com", "edgedl.me.gvt1.com",
                 "optimizationguide-pa.googleapis.com", "redirector.gvt1.com"}


def ip_ok(ip: str) -> bool:
    try:
        a = ipaddress.ip_address(ip)
    except ValueError:
        return False
    if a.version == 6 and a.ipv4_mapped:
        a = a.ipv4_mapped
    if not a.is_global or a.is_multicast:
        return False
    if any(a in n for n in EXTRA_DENY if n.version == a.version):
        return False
    return str(a) not in SELF


async def verify(host: str, port: int):
    """[ip da usare, None] oppure [None, motivo]"""
    h = host.strip("[]")
    if f"{h}:{port}" in TEST_ALLOW:
        return h, None
    if h.lower().rstrip(".") in BROWSER_HOSTS:
        return None, "servizio del browser"
    if port not in PORTS:
        return None, f"porta {port} non ammessa"
    try:
        ipaddress.ip_address(h)
        ips = [h]
    except ValueError:
        try:
            infos = await asyncio.get_running_loop().getaddrinfo(h, port, type=socket.SOCK_STREAM)
        except OSError:
            return None, "nome non risolvibile"
        ips = list(dict.fromkeys(i[4][0] for i in infos))
    if not ips:
        return None, "nome non risolvibile"
    for ip in ips:
        if not ip_ok(ip):
            return None, f"indirizzo non pubblico o di questo server ({ip})"
    ips.sort(key=lambda x: ":" in x)            # prima IPv4
    return ips[0], None


def blocked(target: str, why: str):
    print(f"BLOCCATA {target} {why}", file=sys.stderr, flush=True)


async def pipe(r: asyncio.StreamReader, w: asyncio.StreamWriter):
    try:
        while True:
            data = await r.read(65536)
            if not data:
                break
            w.write(data)
            await w.drain()
    except (ConnectionError, asyncio.CancelledError, OSError):
        pass
    finally:
        try:
            w.close()
        except Exception:
            pass


async def handle(reader: asyncio.StreamReader, writer: asyncio.StreamWriter):
    try:
        head = await asyncio.wait_for(reader.readuntil(b"\r\n\r\n"), timeout=30)
    except (asyncio.TimeoutError, asyncio.IncompleteReadError, asyncio.LimitOverrunError, ConnectionError):
        writer.close()
        return
    if len(head) > HEAD_MAX:
        writer.close()
        return
    lines = head.decode("latin-1").split("\r\n")
    try:
        method, target, version = lines[0].split(" ", 2)
    except ValueError:
        writer.close()
        return

    if method.upper() == "CONNECT":
        host, _, port = target.rpartition(":")
        try:
            port = int(port)
        except ValueError:
            writer.close()
            return
        ip, why = await verify(host, port)
        if ip is None:
            blocked(target, why)
            writer.write(b"HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\nConnection: close\r\n\r\n")
            await writer.drain()
            writer.close()
            return
        try:
            ur, uw = await asyncio.wait_for(asyncio.open_connection(ip, port), timeout=20)
        except (OSError, asyncio.TimeoutError):
            writer.write(b"HTTP/1.1 502 Bad Gateway\r\nContent-Length: 0\r\nConnection: close\r\n\r\n")
            await writer.drain()
            writer.close()
            return
        print(f"CONNESSA {target} {ip}", file=sys.stderr, flush=True)
        writer.write(b"HTTP/1.1 200 Connection Established\r\n\r\n")
        await writer.drain()
        await asyncio.gather(pipe(reader, uw), pipe(ur, writer))
        return

    # HTTP in chiaro: forma assoluta "GET http://host:porta/percorso HTTP/1.1"
    if not target.lower().startswith("http://"):
        writer.write(b"HTTP/1.1 400 Bad Request\r\nContent-Length: 0\r\nConnection: close\r\n\r\n")
        await writer.drain()
        writer.close()
        return
    rest = target[7:]
    hostport, _, path = rest.partition("/")
    path = "/" + path
    if hostport.startswith("["):
        host, _, p = hostport[1:].partition("]")
        port = int(p[1:]) if p.startswith(":") and p[1:].isdigit() else 80
    else:
        host, _, p = hostport.partition(":")
        port = int(p) if p.isdigit() else 80
    ip, why = await verify(host, port)
    if ip is None:
        blocked(f"{host}:{port}", why)
        writer.write(b"HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\nConnection: close\r\n\r\n")
        await writer.drain()
        writer.close()
        return
    hdrs = [h for h in lines[1:] if h and not h.lower().startswith(("proxy-", "connection:", "keep-alive:"))]
    out = f"{method} {path} {version}\r\n" + "\r\n".join(hdrs) + "\r\nConnection: close\r\n\r\n"
    try:
        ur, uw = await asyncio.wait_for(asyncio.open_connection(ip, port), timeout=20)
    except (OSError, asyncio.TimeoutError):
        writer.write(b"HTTP/1.1 502 Bad Gateway\r\nContent-Length: 0\r\nConnection: close\r\n\r\n")
        await writer.drain()
        writer.close()
        return
    print(f"CONNESSA {host}:{port} {ip}", file=sys.stderr, flush=True)
    uw.write(out.encode("latin-1"))
    await uw.drain()
    await asyncio.gather(pipe(reader, uw), pipe(ur, writer))


async def main():
    server = await asyncio.start_server(handle, "127.0.0.1", 0, limit=HEAD_MAX * 2)
    port = server.sockets[0].getsockname()[1]
    unix = os.environ.get("SNAPPER_PROXY_UNIX")
    if unix:
        # accessibile al servizio del browser, che ha un utente effimero: chi lo
        # usa ottiene comunque solo indirizzi pubblici
        await asyncio.start_unix_server(handle, unix, limit=HEAD_MAX * 2)
        os.chmod(unix, 0o666)
    print(port, flush=True)
    loop = asyncio.get_running_loop()
    stop = loop.create_future()
    # si chiude quando chi l'ha avviato chiude stdin (o muore)
    loop.add_reader(sys.stdin.fileno(), lambda: stop.done() or (not sys.stdin.buffer.read1(1) and stop.set_result(True)))
    async with server:
        await stop
    if unix:
        try:
            os.unlink(unix)
        except OSError:
            pass


if __name__ == "__main__":
    try:
        asyncio.run(main())
    except KeyboardInterrupt:
        pass
