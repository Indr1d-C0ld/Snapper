// Pagina «Siti»: profili del modulo e avanzamento di download e stime.
(function () {
  // le opzioni avanzate valgono solo se aperte; il profilo scelto le precompila
  var f = document.getElementById('stf');
  if (!f) return;
  var presets = JSON.parse(f.dataset.profili), adv = document.getElementById('adv'), flag = document.getElementById('advflag');
  function fill(o) {
    f.querySelectorAll('input[name=scope]').forEach(function (x) { x.checked = x.value === o.scope; });
    f.querySelectorAll('input[name=external]').forEach(function (x) { x.checked = x.value === o.external; });
    ['depth', 'pages', 'mb', 'minutes', 'delay', 'rate'].forEach(function (k) { f.elements[k].value = o[k]; });
    f.elements.include.value = o.include.join('\n'); f.elements.exclude.value = o.exclude.join('\n');
    f.elements.accept_re.value = o.accept_re; f.elements.reject_re.value = o.reject_re;
    f.elements.traps.checked = !!o.traps; f.elements.robots.checked = !!o.robots;
    f.elements.js.checked = !!o.js; f.elements.js_wait.value = o.js_wait;
    f.querySelectorAll('input[name="types[]"]').forEach(function (x) { x.checked = o.types.indexOf(x.value) >= 0; });
  }
  f.querySelectorAll('input[name=preset]').forEach(function (r) {
    r.addEventListener('change', function () { fill(presets[r.value]); });
  });
  fill(presets[f.querySelector('input[name=preset]:checked').value]);
  adv.addEventListener('toggle', function () { flag.value = adv.open ? '1' : ''; });
})();

(function () {
  var live = document.querySelectorAll('.st-live');
  if (!live.length) return;
  function fmt(b) { var u = ['B', 'KB', 'MB', 'GB'], i = 0; while (b >= 1024 && i < 3) { b /= 1024; i++; } return (i ? b.toFixed(1) : b) + ' ' + u[i]; }
  var timer = setInterval(function () {
    fetch('sites.php?progress=1', {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) {
      var done = false;
      live.forEach(function (el) {
        if (el.dataset.short) {
          var s = j.sites[el.dataset.short], out = el.querySelector('.st-p');
          if (!s) { done = true; return; }
          if (s.p && out) out.textContent = s.p.phase + ' · ' + s.p.pages + ' pagine · ' + s.p.files + ' file · ' + fmt(s.p.bytes) + ' · ' + s.p.queue + ' in coda';
        } else if (el.dataset.est) {
          var e = j.estimates[el.dataset.est];
          if (!e) { done = true; return; }
          var n = el.querySelector('.st-n'); if (n) n.textContent = e.progress || 0;
        }
      });
      if (done) {
        clearInterval(timer);
        var u = document.getElementById('url');
        if (u && u.value) {
          // non si ricarica sotto le mani di chi sta scrivendo un indirizzo
          var n = document.createElement('p'); n.className = 'flash ok';
          n.textContent = 'Un download o una stima è terminato: aggiorna la pagina per vederne l\'esito.';
          document.querySelector('.wrap').prepend(n);
        } else {
          setTimeout(function () { location.reload(); }, 800);
        }
      }
    }).catch(function () {});
  }, 4000);
})();
