// Pagine di Wikipedia: conteggio delle revisioni scelte e salto fra le modifiche (j, k).
(function () {
  var boxes = document.querySelectorAll('#acq input[name="rev[]"]');
  if (!boxes.length) return;
  var out = document.getElementById('selcount');
  var sel = document.querySelector('#acq input[value="sel"]');
  function upd() {
    var n = 0; boxes.forEach(function (b) { if (b.checked) n++; });
    out.textContent = n ? '(' + n + ')' : '';
    if (n) sel.checked = true;
  }
  boxes.forEach(function (b) { b.addEventListener('change', upd); });
  upd();
})();

(function () {
  var nav = document.getElementById('wdnav');
  if (!nav) return;
  var n = +nav.dataset.n, cur = 0, pos = document.getElementById('wdpos');
  function go(d) {
    cur = Math.min(n, Math.max(1, cur + d));
    var el = document.getElementById('c' + cur);
    if (!el) return;
    document.querySelectorAll('.wd-row.cur').forEach(function (x) { x.classList.remove('cur'); });
    el.classList.add('cur');
    el.scrollIntoView({block: 'center', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'});
    pos.textContent = cur + ' / ' + n;
  }
  document.querySelectorAll('#wdnav button').forEach(function (b) {
    b.addEventListener('click', function () { go(+b.dataset.d); });
  });
  document.addEventListener('keydown', function (e) {
    if (/input|select|textarea/i.test(e.target.tagName) || e.ctrlKey || e.metaKey || e.altKey) return;
    if (e.key === 'j' || e.key === 'n') go(1);
    if (e.key === 'k' || e.key === 'p') go(-1);
  });
})();
