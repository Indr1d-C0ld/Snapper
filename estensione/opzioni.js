'use strict';
const api = globalThis.browser ?? globalThis.chrome;
const $ = id => document.getElementById(id);
const di = (t, male) => { $('detto').textContent = t; $('detto').className = male ? 'male' : ''; };
async function mostra() {
  const { collegamento: c } = await api.storage.local.get('collegamento');
  $('scollega').hidden = !c;
  if (c) di(`Collegata a ${c.base} come «${c.nome}».`);
}
$('modulo').addEventListener('submit', async e => {
  e.preventDefault();
  let u;
  try { u = new URL($('codice').value.trim()); } catch { return di('Questo non è un codice di collegamento.', true); }
  if (!/^https?:$/.test(u.protocol)) return di('Questo non è un codice di collegamento.', true);
  // la richiesta di permesso deve partire dal clic, prima di ogni attesa
  let si = false;
  try { si = await api.permissions.request({ origins: [`${u.protocol}//${u.hostname}/*`] }); } catch { /* protocollo non ammesso */ }
  if (!si) return di('Senza quel permesso l\'estensione non può parlare con Snapper. Serve un indirizzo HTTPS.', true);
  const r = await api.runtime.sendMessage({ fai: 'collega', codice: $('codice').value });
  if (!r || r.errore) return di(r?.errore || 'Nessuna risposta.', true);
  $('codice').value = '';
  mostra();
});
const TUTTI = { origins: ['https://*/*'] };
async function altri() {
  $('altri').textContent = await api.permissions.contains(TUTTI) ? 'Togli il permesso' : 'Consenti';
}
$('altri').addEventListener('click', async () => {
  // il permesso va chiesto subito, dentro il clic
  if ($('altri').textContent === 'Consenti') await api.permissions.request(TUTTI);
  else {
    await api.permissions.remove(TUTTI);
    const { collegamento: c } = await api.storage.local.get('collegamento');
    if (c && !await api.permissions.contains({ origins: [new URL(c.base).origin + '/*'] })) di('È caduto anche il permesso per Snapper: ricollega l\'estensione.', true);
  }
  altri();
});
altri();
$('scollega').addEventListener('click', async () => {
  const { collegamento: c } = await api.storage.local.get('collegamento');
  await api.storage.local.remove('collegamento');
  if (c) await api.permissions.remove({ origins: [`${new URL(c.base).protocol}//${new URL(c.base).hostname}/*`] }).catch(() => {});
  $('scollega').hidden = true;
  di('Collegamento dimenticato. Per revocarlo del tutto, scollega il browser anche dalla pagina Estensione di Snapper.');
});
mostra();
