// Avanzamento dal vivo: ogni elemento con data-vivo="codice" si aggiorna finche' la
// cattura e' in corso, poi viene sostituito con la versione definitiva della pagina.
(function () {
  'use strict';
  let falliti = 0, timer = 0;
  const vivi = () => Array.from(document.querySelectorAll('[data-vivo]'));

  function mostra(el, p) {
    const t = el.querySelector('.vivo-t'), b = el.querySelector('.vivo-b');
    if (t) t.textContent = (p.testo || 'In corso') + (p.secondi === null ? '' : ' · ' + (p.secondi < 60 ? p.secondi + ' s' : Math.floor(p.secondi / 60) + ' min ' + (p.secondi % 60) + ' s'));
    if (b) { if (p.perc) b.value = p.perc; else b.removeAttribute('value'); }
  }
  // la pagina si rilegge dal server: un solo modello, quello di PHP
  async function sostituisci(codici) {
    const r = await fetch(location.href, { credentials: 'same-origin' });
    if (!r.ok || r.redirected) return;
    const doc = new DOMParser().parseFromString(await r.text(), 'text/html');
    for (const s of codici) {
      const vecchio = document.getElementById('p-' + s), nuovo = doc.getElementById('p-' + s);
      if (vecchio && nuovo) {
        const copia = document.importNode(nuovo, true);
        // cio' che si sta scrivendo (etichette, nota) non si perde
        for (const c of vecchio.querySelectorAll('input[type=text][id],textarea[id]')) {
          const d = copia.querySelector('#' + c.id);
          if (d && c.value !== c.defaultValue) d.value = c.value;
        }
        const fuoco = vecchio.contains(document.activeElement) && document.activeElement.id;
        vecchio.replaceWith(copia);
        if (fuoco) document.getElementById(fuoco)?.focus();
      }
      else if (vecchio) vecchio.querySelectorAll('[data-vivo]').forEach(x => x.removeAttribute('data-vivo'));
    }
  }
  async function giro() {
    const el = vivi();
    if (!el.length) return;
    try {
      const codici = [...new Set(el.map(x => x.dataset.vivo))].slice(0, 60);
      const r = await fetch('/snapper/stato.php?s=' + codici.join(','), { credentials: 'same-origin' });
      if (!r.ok || r.redirected) throw new Error();
      const { prove } = await r.json();
      const finite = [];
      for (const x of el) {
        const p = prove[x.dataset.vivo];
        if (!p || (p.stato !== 'pending' && p.stato !== 'running')) finite.push(x.dataset.vivo);
        else { mostra(x, p); if (p.stato !== x.dataset.stato) finite.push(x.dataset.vivo); }
      }
      if (finite.length) await sostituisci([...new Set(finite)]);
      falliti = 0;
    } catch (e) {
      if (++falliti > 5) return;                       // sessione scaduta o server fermo
    }
    clearTimeout(timer);
    timer = setTimeout(giro, document.hidden ? 15000 : 2000 * (1 + falliti));
  }
  document.addEventListener('visibilitychange', () => { if (!document.hidden) { falliti = 0; clearTimeout(timer); giro(); } });
  giro();
})();
