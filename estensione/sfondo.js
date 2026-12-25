// Lavoro in secondo piano: parla con Snapper e coordina la raccolta. Il popup puo'
// chiudersi in qualsiasi momento, quindi l'avanzamento sta in storage.session.
'use strict';
const api = globalThis.browser ?? globalThis.chrome;
const PEZZO = 1024 * 1024, FETTA = 4 * 1024 * 1024, ALTO_MAX = 15000;

class Errore extends Error {}

/** "https://casa.example/snapper#snp_…" -> {base, token} */
function leggiCodice(testo) {
  let u;
  try { u = new URL(testo.trim()); } catch { throw new Errore('Questo non è un codice di collegamento.'); }
  const token = u.hash.slice(1), locale = ['localhost', '127.0.0.1'].includes(u.hostname);
  if (!/^snp_[0-9a-f]{64}$/.test(token)) throw new Errore('Questo non è un codice di collegamento: copialo per intero dalla pagina Estensione di Snapper.');
  if (u.protocol !== 'https:' && !(locale && u.protocol === 'http:')) throw new Errore('Snapper va raggiunto in HTTPS: il codice non deve viaggiare in chiaro.');
  return { base: u.origin + u.pathname.replace(/\/+$/, ''), token };
}
const collegamento = async () => (await api.storage.local.get('collegamento')).collegamento || null;

async function chiama(azione, corpo, q = '', c = null) {
  c = c || await collegamento();
  if (!c) throw new Errore('Estensione non ancora collegata.');
  const grezzo = corpo instanceof Uint8Array;
  let r, j;
  try {
    r = await fetch(`${c.base}/ricevi.php?a=${azione}${q}`, {
      method: 'POST', credentials: 'omit', cache: 'no-store', redirect: 'error', referrerPolicy: 'no-referrer',
      headers: { Authorization: 'Bearer ' + c.token, 'Content-Type': grezzo ? 'application/octet-stream' : 'application/json' },
      body: grezzo ? corpo : JSON.stringify(corpo || {}),
    });
  } catch { throw new Errore('Snapper non risponde.'); }
  try { j = await r.json(); } catch { throw new Errore(`Snapper ha risposto in modo inatteso (HTTP ${r.status}).`); }
  if (!j.ok) throw new Errore(j.error || `Errore HTTP ${r.status}`);
  return j;
}

const segna = (tab, s) => api.storage.session.set({ ['s' + tab]: { ...s, quando: Date.now() } });
function bollo(tab, testo, colore = '#c8402f') {
  api.action.setBadgeBackgroundColor({ color: colore });
  api.action.setBadgeText({ tabId: tab, text: testo }).catch(() => {});
}
const esa = async b => Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', b)), x => x.toString(16).padStart(2, '0')).join('');

async function inPagina(tab, func, args = []) {
  const [r] = await api.scripting.executeScript({ target: { tabId: tab }, func, args });
  return r?.result;
}

/** immagine della pagina intera, o null se il browser non la concede */
async function fotografa(tab, finestra) {
  const m = await inPagina(tab, () => globalThis.__snapper.prepara());
  try {
    const alto = Math.min(m.alto, ALTO_MAX);
    let tela, ctx, scala = 1, fatto = 0, y = 0;
    for (let n = 0; n < 60 && fatto < alto; n++) {
      const qui = await inPagina(tab, v => globalThis.__snapper.scorri(v), [y]);
      if (n) await new Promise(r => setTimeout(r, 550));            // i browser concedono 2 scatti al secondo
      const [att] = await api.tabs.query({ active: true, windowId: finestra });
      if (att?.id !== tab) throw new Errore('Hai cambiato scheda durante lo scatto: lascia aperta la pagina e riprova.');
      const b = await (await fetch(await api.tabs.captureVisibleTab(finestra, { format: 'png' }))).blob();
      const img = await createImageBitmap(b);
      if (!tela) {
        const densita = img.width / m.largo;
        scala = Math.min(densita, 1.5, 16000 / alto, 4000 / m.largo) / densita;     // oltre, la tela non regge
        tela = new OffscreenCanvas(Math.round(img.width * scala), Math.round(alto * densita * scala));
        ctx = tela.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, tela.width, tela.height);
      }
      const k = tela.width / m.largo;
      ctx.drawImage(img, 0, Math.round(qui * k), Math.round(img.width * scala), Math.round(img.height * scala));
      img.close();
      fatto = qui + m.finestra;
      if (qui < y) break;                                           // fondo raggiunto
      y = qui + m.finestra;
    }
    const b = await tela.convertToBlob({ type: 'image/png' });
    return { byte: new Uint8Array(await b.arrayBuffer()), alto: Math.min(fatto, alto) };
  } finally {
    await inPagina(tab, () => globalThis.__snapper.ripristina()).catch(() => {});
  }
}

async function spedisci(id, f, byte) {
  for (let da = 0; da < byte.length; da += PEZZO) {
    await chiama('pezzo', byte.subarray(da, da + PEZZO), `&id=${id}&f=${f}&da=${da}`);
  }
  return esa(byte);
}

async function vista(tab, tags) {
  const t = await api.tabs.get(tab);
  if (!/^https?:/.test(t.url || '')) throw new Errore('Si archiviano solo pagine http e https.');
  await segna(tab, { fase: 'Fotografo la pagina: non cambiare scheda' });
  try {
    await api.scripting.executeScript({ target: { tabId: tab }, files: ['pagina.js'] });
  } catch { throw new Errore('Il browser non permette alle estensioni di leggere questa pagina.'); }
  const foto = await fotografa(tab, t.windowId);
  await segna(tab, { fase: 'Raccolgo testo, stili e immagini' });
  const altri = await api.permissions.contains({ origins: ['https://*/*'] });
  const r = await inPagina(tab, a => globalThis.__snapper.raccogli(a), [altri]);
  if (!r) throw new Errore('Non sono riuscito a leggere la pagina.');
  const dopo = await api.tabs.get(tab);
  if (dopo.url !== t.url) throw new Errore('La pagina è cambiata mentre la leggevo: riprova.');
  const parti = {};
  for (const f of ['pagina', 'testo']) {
    let s = '';
    for (let da = 0; da < r.lunghezze[f]; da += FETTA) s += await inPagina(tab, (...a) => globalThis.__snapper.fetta(...a), [f, da, FETTA]);
    parti[f] = new TextEncoder().encode(s);
  }
  await inPagina(tab, () => globalThis.__snapper.libera());
  parti.testo = parti.testo.subarray(0, 5 * 1024 * 1024);
  const m = api.runtime.getManifest();
  const nome = /(?:Firefox|Edg|OPR|Chrome)\/[\d.]+/.exec(r.dati.user_agent.replace(/Chrome\/\S+(?=.*(Edg|OPR)\/)/, ''))?.[0] || 'sconosciuto';
  await segna(tab, { fase: 'Invio a Snapper' });
  const { id } = await chiama('inizia', { url: t.url, title: t.title, tags,
    dati: { ...r.dati, browser: nome, altezza_catturata: Math.round(foto.alto), estensione: m.version } });
  const impronte = {};
  if (parti.testo.length) impronte.testo = await spedisci(id, 'testo', parti.testo);
  impronte.immagine = await spedisci(id, 'immagine', foto.byte);
  impronte.pagina = await spedisci(id, 'pagina', parti.pagina);
  return chiama('concludi', { id, impronte });
}

const inCorso = new Set();
async function archivia(tab, modo, { url, title, tags } = {}) {
  if (inCorso.has(tab)) return;
  inCorso.add(tab);
  bollo(tab, '…', '#d79a3f');
  try {
    await segna(tab, { fase: 'Mi collego a Snapper' });
    const { short } = modo === 'vista' ? await vista(tab, tags) : await chiama('cattura', { url, title, tags });
    bollo(tab, '✓', '#7a9a6d');
    await segna(tab, { short, url });
    return short;
  } catch (e) {
    bollo(tab, '!');
    await segna(tab, { errore: e instanceof Errore ? e.message : 'Qualcosa non ha funzionato: ' + (e?.message || e) });
  } finally {
    inCorso.delete(tab);
  }
}

/** immagine o stile di un altro sito, che la pagina mostra ma non puo' leggere (permesso facoltativo) */
async function risorsa({ url }, chi) {
  if (!inCorso.has(chi.tab?.id) || !/^https:/.test(url)) throw new Errore('richiesta non ammessa');
  const r = await fetch(url, { credentials: 'omit', referrerPolicy: 'no-referrer', signal: AbortSignal.timeout(8000) });
  const tipo = r.headers.get('content-type') || '';
  if (!r.ok || !/^(image|font|text\/css|application\/(font|x-font|octet-stream))/i.test(tipo)) throw new Errore('risorsa non adatta');
  const byte = new Uint8Array(await r.arrayBuffer());
  if (byte.length > 8 * 1024 * 1024) throw new Errore('risorsa troppo grande');
  let s = '';
  for (let i = 0; i < byte.length; i += 32768) s += String.fromCharCode(...byte.subarray(i, i + 32768));
  return { b64: btoa(s), tipo };
}

// ---- messaggi dal popup, dalle opzioni e dalla pagina che si sta leggendo ----
const azioni = {
  risorsa,
  ciao: ({ url }) => chiama('ciao', { url }),
  stato: ({ short }) => chiama('stato', { short }),
  archivia: ({ tab, modo, ...x }) => { archivia(tab, modo, x); return { ok: true }; },
  async collega({ codice }) {
    const c = leggiCodice(codice), r = await chiama('ciao', {}, '', c);
    await api.storage.local.set({ collegamento: { ...c, nome: r.nome } });
    return { nome: r.nome, base: c.base };
  },
};
api.runtime.onMessage.addListener((m, chi, rispondi) => {
  // dalle pagine arriva solo «risorsa»; il resto solo dai riquadri dell'estensione
  const nostro = (chi.url || '').startsWith(api.runtime.getURL(''));
  if (chi.id !== api.runtime.id || !Object.hasOwn(azioni, m?.fai) || (!nostro && m.fai !== 'risorsa')) return false;
  Promise.resolve().then(() => azioni[m.fai](m, chi)).then(d => rispondi({ d }), e => rispondi({ errore: e instanceof Errore ? e.message : String(e?.message || e) }));
  return true;
});

api.runtime.onInstalled.addListener(async ({ reason }) => {
  await api.contextMenus.removeAll();
  api.contextMenus.create({ id: 'link', title: 'Archivia questo collegamento con Snapper', contexts: ['link'] });
  if (reason === 'install') api.runtime.openOptionsPage();
});
api.contextMenus.onClicked.addListener((i, t) => {
  if (i.menuItemId === 'link' && /^https?:/.test(i.linkUrl || '')) archivia(t.id, 'server', { url: i.linkUrl });
});
api.tabs.onRemoved.addListener(id => api.storage.session.remove('s' + id));
