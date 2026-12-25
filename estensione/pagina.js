// Gira nella pagina aperta (mondo isolato) quando l'utente sceglie «Ciò che vedo».
// Ne ricava una copia in un solo file: stili e immagini dentro, script fuori. I campi
// dei moduli si svuotano: una password o una carta scritte a meta' non devono partire.
(() => {
  'use strict';
  if (globalThis.__snapper) return;
  const TEMPO = 25000, UNO = 8 * 1024 * 1024, TUTTE = 25 * 1024 * 1024;
  let altriSiti = false, peso = 0, incluse = 0, mancanti = 0, scade = 0;
  const cache = new Map();

  const base64 = blob => new Promise((ok, no) => {
    const r = new FileReader();
    r.onload = () => ok(r.result);
    r.onerror = no;
    r.readAsDataURL(blob);
  });
  async function scarica(url) {
    const resta = scade - Date.now();
    if (resta <= 0 || peso >= TUTTE) return null;
    let b = null;
    try {
      // dalla cache del browser: e' cio' che la pagina ha gia' caricato
      const r = await fetch(url, { cache: 'force-cache', signal: AbortSignal.timeout(Math.min(resta, 8000)) });
      if (r.ok) b = await r.blob();
    } catch { /* risorsa di un altro sito: la pagina non puo' leggerla */ }
    if (!b && altriSiti && /^https?:/.test(url)) {
      const r = await (globalThis.browser ?? globalThis.chrome).runtime.sendMessage({ fai: 'risorsa', url }).catch(() => null);
      if (r?.d) b = new Blob([Uint8Array.from(atob(r.d.b64), c => c.charCodeAt(0))], { type: r.d.tipo });
    }
    if (!b || b.size > UNO || peso + b.size > TUTTE) return null;
    peso += b.size;
    return b;
  }
  function risorsa(url) {
    if (!/^(https?|blob):/.test(url)) return Promise.resolve(null);
    if (!cache.has(url)) {
      cache.set(url, scarica(url).then(async b => {
        b ? incluse++ : mancanti++;
        return b ? base64(b) : null;
      }));
    }
    return cache.get(url);
  }
  const assoluto = (u, base) => { try { return new URL(u, base).href; } catch { return null; } };

  // url() e @import di un foglio di stile, con i riferimenti risolti rispetto al foglio
  async function css(testo, base, livello = 0) {
    const pezzi = [];
    let da = 0;
    const re = /@import\s+(?:url\(\s*)?(['"]?)([^'")\s;]+)\1\s*\)?([^;]*);|url\(\s*(['"]?)(.*?)\4\s*\)/gis;
    for (const m of testo.matchAll(re)) {
      pezzi.push(testo.slice(da, m.index));
      da = m.index + m[0].length;
      if (m[2] !== undefined) {
        const u = assoluto(m[2], base), b = u && livello < 3 ? await scarica(u) : null;
        const media = m[3].trim();
        if (b) { const t = await css(await b.text(), u, livello + 1); pezzi.push(media ? `@media ${media}{${t}}` : t); } else mancanti++;
      } else if (/^(data:|#)/i.test(m[5])) {
        pezzi.push(m[0]);
      } else {
        const u = assoluto(m[5], base), d = u && await risorsa(u);
        pezzi.push(d ? `url("${d}")` : 'none');
      }
    }
    pezzi.push(testo.slice(da));
    return pezzi.join('').replace(/<\/(style)/gi, '<\\/$1');
  }
  async function foglio(s) {
    const base = s.href || document.baseURI;
    try {
      const t = Array.from(s.cssRules, r => r.cssText).join('\n');
      return await css(t, base);
    } catch {                                     // foglio di un altro sito: le regole non si leggono
      const b = s.href ? await scarica(s.href) : null;
      if (!b) { mancanti++; return ''; }
      return css(await b.text(), base);
    }
  }

  // Copia un nodo e i suoi figli; i componenti con shadow DOM diventano HTML dichiarativo.
  const VIA = new Set(['SCRIPT', 'NOSCRIPT', 'IFRAME', 'FRAME', 'OBJECT', 'EMBED', 'APPLET', 'TEMPLATE', 'BASE', 'LINK', 'STYLE', 'PORTAL']);
  const lavori = [];
  function copia(n, doc) {
    if (n.nodeType === Node.TEXT_NODE) return doc.createTextNode(n.data);
    if (n.nodeType !== Node.ELEMENT_NODE) return null;
    const nome = n.nodeName.toUpperCase();
    if (nome === 'IFRAME' || nome === 'FRAME') {
      const d = doc.createElement('div'), r = n.getBoundingClientRect();
      d.setAttribute('style', `width:${Math.round(r.width)}px;height:${Math.round(r.height)}px;border:1px dashed #999;overflow:hidden`);
      d.setAttribute('data-snapper-riquadro', n.src || '');
      return d;
    }
    if (nome === 'STYLE' || (nome === 'LINK' && /\bstylesheet\b/i.test(n.rel))) {
      if (!n.sheet || n.sheet.disabled) return null;
      const s = doc.createElement('style');
      const media = n.sheet.media?.mediaText;
      if (media) s.setAttribute('media', media);
      lavori.push(foglio(n.sheet).then(t => { s.textContent = t; }));
      return s;
    }
    if (VIA.has(nome)) return null;
    if (nome === 'META' && (n.httpEquiv || n.hasAttribute('charset'))) return null;
    if (nome === 'CANVAS') {
      const i = doc.createElement('img');
      for (const a of n.attributes) if (/^(id|class|style|width|height)$/.test(a.name)) i.setAttribute(a.name, a.value);
      try { i.setAttribute('src', n.toDataURL()); incluse++; } catch { mancanti++; }
      return i;
    }
    const e = n.namespaceURI === 'http://www.w3.org/1999/xhtml' ? doc.createElement(n.localName) : doc.createElementNS(n.namespaceURI, n.nodeName);
    for (const a of n.attributes) {
      const k = a.name.toLowerCase();
      if (k.startsWith('on') || ['srcset', 'sizes', 'ping', 'nonce', 'integrity', 'srcdoc', 'action', 'formaction', 'loading', 'autoplay', 'imagesrcset'].includes(k)) continue;
      if (/^(href|xlink:href|src|poster|data|background)$/.test(k)) continue;
      if (k === 'value' && /^(INPUT|OPTION|BUTTON)$/.test(nome) && !/^(submit|button|reset)$/i.test(n.type || '')) continue;
      try { a.namespaceURI ? e.setAttributeNS(a.namespaceURI, a.name, a.value) : e.setAttribute(a.name, a.value); } catch { /* nome non valido in HTML */ }
    }
    if (n.hasAttribute('style') && /url\(/i.test(n.getAttribute('style'))) {
      lavori.push(css(n.getAttribute('style'), document.baseURI).then(t => e.setAttribute('style', t)));
    }
    if (nome === 'A' || nome === 'AREA') {
      if (/^https?:/.test(n.href)) { e.setAttribute('href', n.href); e.setAttribute('rel', 'noopener noreferrer'); }
    } else if (nome === 'IMG' || (nome === 'INPUT' && n.type === 'image')) {
      const u = n.currentSrc || n.src;
      if (/^data:image\//i.test(u)) e.setAttribute('src', u);
      else if (u) lavori.push(risorsa(u).then(d => d ? e.setAttribute('src', d) : e.setAttribute('data-snapper-mancante', u)));
    } else if (nome === 'VIDEO' && n.poster) {
      lavori.push(risorsa(n.poster).then(d => d && e.setAttribute('poster', d)));
    } else if (nome === 'SOURCE') {
      return null;
    } else if (/^(use|image)$/i.test(n.localName)) {
      const u = n.getAttribute('href') || n.getAttribute('xlink:href') || '';
      if (u.startsWith('#') || /^data:image\//i.test(u)) e.setAttribute('href', u);
      else if (u && /^image$/i.test(n.localName)) lavori.push(risorsa(assoluto(u, document.baseURI)).then(d => d && e.setAttribute('href', d)));
    }
    if (nome === 'TEXTAREA') return e;                 // cio' che si sta scrivendo non parte
    const ombra = n.shadowRoot || globalThis.chrome?.dom?.openOrClosedShadowRoot?.(n);
    if (ombra) {
      const t = doc.createElement('template');
      t.setAttribute('shadowrootmode', 'open');
      for (const s of ombra.adoptedStyleSheets || []) {
        const st = doc.createElement('style');
        lavori.push(foglio(s).then(x => { st.textContent = x; }));
        t.content.append(st);
      }
      for (const c of ombra.childNodes) { const x = copia(c, doc); if (x) t.content.append(x); }
      e.append(t);
    }
    for (const c of n.childNodes) { const x = copia(c, doc); if (x) e.append(x); }
    return e;
  }

  async function raccogli(altri) {
    altriSiti = altri;
    [peso, incluse, mancanti, scade] = [0, 0, 0, Date.now() + TEMPO];
    cache.clear();
    lavori.length = 0;
    const inizio = new Date().toISOString();
    const testo = document.body?.innerText || '';
    const doc = document.implementation.createHTMLDocument('');
    const html = copia(document.documentElement, doc);
    for (const s of document.adoptedStyleSheets || []) {
      const st = doc.createElement('style');
      lavori.push(foglio(s).then(x => { st.textContent = x; }));
      (html.querySelector('head') || html).append(st);
    }
    // i lavori possono aggiungerne altri
    for (let i = 0; i < lavori.length; i++) await lavori[i];
    const head = html.querySelector('head') || html.insertBefore(doc.createElement('head'), html.firstChild);
    const mc = doc.createElement('meta');
    mc.setAttribute('charset', 'utf-8');
    head.prepend(mc);
    const nav = performance.getEntriesByType('navigation')[0];
    const pagina = '<!doctype html>\n<!-- Copia creata dall\'estensione di Snapper nel browser di chi archivia: script e contenuto dei moduli tolti -->\n' + html.outerHTML;
    return {
      pagina, testo,
      dati: {
        inizio, fine: new Date().toISOString(), caricata: new Date(performance.timeOrigin).toISOString(),
        http_status: nav?.responseStatus || 0, user_agent: navigator.userAgent, lingua: navigator.languages.join(', ').slice(0, 40),
        finestra: `${innerWidth} × ${innerHeight} a ${devicePixelRatio}x`, altezza_documento: document.documentElement.scrollHeight,
        risorse_incluse: incluse, risorse_mancanti: mancanti,
      },
    };
  }

  // ---- immagine della pagina intera: si scorre e si fotografa, poi tutto torna com'era
  let stato = null;
  const attendi = ms => new Promise(r => setTimeout(r, ms));
  const quadro = () => Promise.race([new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r))), attendi(300)]);
  function* tutti(radice) {
    for (const e of radice.querySelectorAll('*')) {
      yield e;
      const o = e.shadowRoot || globalThis.chrome?.dom?.openOrClosedShadowRoot?.(e);
      if (o) yield* tutti(o);
    }
  }
  function cambia(e, nome, valore) {
    stato.cambi.push([e, nome, e.style.getPropertyValue(nome), e.style.getPropertyPriority(nome)]);
    e.style.setProperty(nome, valore, 'important');
  }
  function prepara() {
    ripristina();
    const r = document.scrollingElement || document.documentElement;
    stato = { r, x: scrollX, y: scrollY, comp: r.style.scrollBehavior, cambi: [], fissi: false };
    // cio' che si e' scritto nei moduli non deve finire nell'immagine
    for (const e of tutti(document)) {
      if ((e.localName === 'textarea' || (e.localName === 'input' && !/^(submit|button|reset|image|checkbox|radio|range|color)$/.test(e.type))) && e.value) {
        cambia(e, '-webkit-text-fill-color', 'transparent');
        cambia(e, 'text-shadow', 'none');
        cambia(e, 'caret-color', 'transparent');
      }
    }
    r.style.setProperty('scroll-behavior', 'auto', 'important');
    return { alto: r.scrollHeight, finestra: innerHeight, largo: innerWidth };
  }
  async function scorri(y) {
    window.scrollTo(0, y);
    if (y > 0 && !stato.fissi) {
      // barre e riquadri fissi comparirebbero in ogni scatto: restano solo nel primo
      stato.fissi = true;
      for (const e of tutti(document.body)) {
        if (e.style && /^(fixed|sticky)$/.test(getComputedStyle(e).position)) cambia(e, 'visibility', 'hidden');
      }
    }
    await quadro();
    return Math.round(scrollY);
  }
  function ripristina() {
    if (!stato) return;
    for (const [e, nome, v, p] of stato.cambi.reverse()) v ? e.style.setProperty(nome, v, p) : e.style.removeProperty(nome);
    window.scrollTo(stato.x, stato.y);
    stato.r.style.scrollBehavior = stato.comp;
    stato = null;
  }

  // un messaggio alla volta non puo' portare decine di MB: la copia si consegna a fette
  let pronta = null;
  globalThis.__snapper = {
    prepara, scorri, ripristina,
    async raccogli(altri) {
      const r = await raccogli(altri);
      pronta = { pagina: r.pagina, testo: r.testo };
      return { dati: r.dati, lunghezze: { pagina: r.pagina.length, testo: r.testo.length } };
    },
    fetta: (f, da, n) => pronta[f].slice(da, da + n),
    libera() { pronta = null; },
  };
})();
