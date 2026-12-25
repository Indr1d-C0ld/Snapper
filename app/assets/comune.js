// Comportamenti di tutte le pagine. Sta in <head>: ascolta il documento, quindi vale
// anche per cio' che dalvivo.js sostituisce, e nessun clic precede le conferme.
(function () {
  'use strict';
  const tutti = (s, r) => Array.from((r || document).querySelectorAll(s));

  // data-conferma="domanda" su un modulo, su un suo pulsante o su un collegamento
  document.addEventListener('submit', function (e) {
    const d = (e.submitter && e.submitter.dataset.conferma) || e.target.dataset.conferma;
    if (d && !confirm(d)) { e.preventDefault(); return; }
    if (e.target.matches('[data-attesa]')) {
      tutti('[data-attesa] button').forEach(b => { b.disabled = true; });
      e.target.querySelector('button').textContent = 'Attendi, può volerci un minuto…';
    }
  });

  document.addEventListener('click', async function (e) {
    if (!(e.target instanceof Element)) return;
    const a = e.target.closest('a[data-conferma]');
    if (a && !confirm(a.dataset.conferma)) { e.preventDefault(); return; }
    // etichette suggerite: il clic aggiunge, un altro toglie
    const s = e.target.closest('[data-aggiungi]');
    if (s) {
      const i = document.getElementById('tags'), t = s.dataset.aggiungi;
      const l = i.value.split(',').map(x => x.trim()).filter(Boolean);
      i.value = (l.includes(t) ? l.filter(x => x !== t) : l.concat(t)).join(', ');
    }
    // codice dell'estensione
    const c = e.target.closest('#copia');
    if (c) {
      const i = document.getElementById('codice');
      i.select();
      try { await navigator.clipboard.writeText(i.value); c.textContent = 'Copiato'; } catch (x) { document.execCommand('copy'); }
    }
  });

  // filtro rapido: nasconde righe e fotogrammi che non corrispondono
  document.addEventListener('input', function (e) {
    if (e.target.id !== 'flt') return;
    const q = e.target.value.toLowerCase();
    tutti('#grid [data-text]').forEach(el => { el.hidden = !el.dataset.text.toLowerCase().includes(q); });
  });
})();
