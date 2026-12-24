// Verifica nel browser: i file si leggono qui e non vengono inviati a nessuno.
(function () {
  'use strict';
  const box = document.getElementById('controllo'), input = document.getElementById('file'),
        drop = document.getElementById('drop'), out = document.getElementById('righe'), esito = document.getElementById('esito');
  const NOMI = ['SHA256SUMS', 'SIGILLO.sha256'];
  const MAX = 1500 * 1024 * 1024;

  // impronta -> percorsi; le righe con # sono commenti
  function leggi(testo, mappa) {
    for (const l of testo.split('\n')) {
      const m = /^\\?([0-9a-f]{64}) [ *](.+)$/.exec(l);
      if (m) mappa.set(m[1], (mappa.get(m[1]) || new Set()).add(m[2]));
    }
    return mappa;
  }
  async function impronta(file) {
    const h = await crypto.subtle.digest('SHA-256', await file.arrayBuffer());
    return Array.from(new Uint8Array(h), b => b.toString(16).padStart(2, '0')).join('');
  }
  function riga(classe, nome, testo) {
    const li = document.createElement('li'), b = document.createElement('b');
    li.className = classe;
    b.textContent = nome;
    li.append(b, ' ' + testo);
    out.append(li);
  }
  async function controlla(files) {
    out.textContent = '';
    if (!files.length) return;
    if (!window.crypto || !crypto.subtle) { esito.textContent = 'Il browser calcola le impronte solo su una pagina https.'; return; }
    esito.textContent = 'Calcolo le impronte…';
    const mappa = new Map();
    let ufficiali = 0;
    try {
      for (const u of JSON.parse(box.dataset.manifesti)) {
        const r = await fetch(u);
        if (!r.ok) throw new Error();
        leggi(await r.text(), mappa);
        ufficiali++;
      }
    } catch (e) { esito.textContent = 'Non riesco a leggere il manifesto: riprova.'; return; }
    // senza codice il manifesto lo porta chi controlla
    if (!ufficiali) for (const f of files) if (NOMI.includes(f.name)) leggi(await f.text(), mappa);
    if (!mappa.size) { esito.textContent = 'Fra i file manca il manifesto (SHA256SUMS o SIGILLO.sha256).'; return; }
    let ok = 0, no = 0;
    for (const f of files) {
      if (!ufficiali && NOMI.includes(f.name)) continue;
      if (f.size > MAX) { riga('dubbio', f.name, 'troppo grande per il browser: usa sha256sum'); continue; }
      let h;
      try { h = await impronta(f); } catch (e) { riga('dubbio', f.name, 'non leggibile'); continue; }
      const dove = mappa.get(h);
      if (dove) { ok++; riga('si', f.name, 'identico a ' + Array.from(dove).slice(0, 3).join(', ')); }
      else { no++; riga('no', f.name, 'non corrisponde a nessun file della prova'); }
    }
    esito.textContent = ok + (ok === 1 ? ' file corrisponde, ' : ' file corrispondono, ') + no + ' no.';
  }
  let turno = Promise.resolve();
  const avvia = files => { const l = Array.from(files); turno = turno.then(() => controlla(l)).catch(() => { esito.textContent = 'Controllo non riuscito.'; }); };
  input.addEventListener('change', () => avvia(input.files));
  for (const e of ['dragenter', 'dragover']) drop.addEventListener(e, x => { x.preventDefault(); drop.classList.add('sopra'); });
  for (const e of ['dragleave', 'drop']) drop.addEventListener(e, x => { x.preventDefault(); drop.classList.remove('sopra'); });
  drop.addEventListener('drop', x => avvia(x.dataTransfer.files));
})();
