'use strict';
const api = globalThis.browser ?? globalThis.chrome;
const $ = id => document.getElementById(id);
const chiedi = async m => {
  const r = await api.runtime.sendMessage(m);
  if (!r || r.errore) throw new Error(r?.errore || 'Nessuna risposta.');
  return r.d;
};
const mostra = id => { for (const s of document.querySelectorAll('section')) s.hidden = s.id !== id; };
let tab, base, timer;

function esito(testo, short, male) {
  mostra('esito');
  $('detto').textContent = testo;
  $('detto').className = male ? 'male' : '';
  $('scheda').hidden = !short;
  if (short) $('scheda').href = `${base}/scheda.php?s=${encodeURIComponent(short)}`;
}
async function giro() {
  clearTimeout(timer);
  const s = (await api.storage.session.get('s' + tab.id))['s' + tab.id];
  if (!s) return mostra('pronta');
  if (s.errore) return esito(s.errore, null, true);
  if (s.fase) {
    // il lavoro in secondo piano puo' essere stato interrotto dal browser
    if (Date.now() - s.quando > 180000) return esito('Il lavoro si è interrotto: riprova.', null, true);
    mostra('lavoro');
    $('fase').textContent = s.fase + '…';
  } else {
    let p;
    try { p = await chiedi({ fai: 'stato', short: s.short }); } catch (e) { return esito(e.message, s.short, true); }
    if (p.stato === 'ready') return esito(p.avviso ? 'Archiviata, con un avviso: ' + p.avviso : 'Archiviata.', s.short);
    if (p.stato === 'error') return esito('Snapper non è riuscito ad archiviarla: ' + (p.avviso || 'errore'), s.short, true);
    mostra('lavoro');
    $('fase').textContent = (p.stato === 'pending' ? 'In coda' : p.tappa || 'In corso') + '… Puoi chiudere.';
  }
  timer = setTimeout(giro, 1000);
}
async function parti(modo) {
  // subito: il primo giro non deve trovare l'esito di prima
  await api.storage.session.set({ ['s' + tab.id]: { fase: 'Comincio', quando: Date.now() } });
  await chiedi({ fai: 'archivia', tab: tab.id, modo, url: tab.url, title: tab.title, tags: $('tags').value });
  giro();
}

(async () => {
  [tab] = await api.tabs.query({ active: true, currentWindow: true });
  const { collegamento } = await api.storage.local.get('collegamento');
  $('opzioni').onclick = () => { api.runtime.openOptionsPage(); close(); };
  if (!collegamento) return mostra('scollegata');
  base = collegamento.base;
  $('apri').href = base + '/index.php';
  $('apri').hidden = false;
  for (const a of ['apri', 'scheda']) $(a).onclick = e => { e.preventDefault(); api.tabs.create({ url: $(a).href }); close(); };
  $('ancora').onclick = async () => { await api.storage.session.remove('s' + tab.id); mostra('pronta'); };
  $('server').onclick = () => parti('server');
  $('vista').onclick = () => parti('vista');
  $('titolo').textContent = tab.title || tab.url || '';
  if (!/^https?:/.test(tab.url || '')) return esito('Si archiviano solo pagine http e https.', null, true);
  await giro();
  try {
    const r = await chiedi({ fai: 'ciao', url: tab.url });
    if (r.prove) $('gia').textContent = r.prove === 1 ? `Già in archivio: una prova, del ${r.ultima}.` : `Già in archivio: ${r.prove} prove, l'ultima del ${r.ultima}.`;
  } catch (e) { if (!$('pronta').hidden) esito(e.message, null, true); }
})();
