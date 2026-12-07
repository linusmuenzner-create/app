/* Farbschema vor dem ersten Zeichnen setzen (kein Aufblitzen). Standard: dunkel. */
(function () {
  var t = 'dark';
  try { t = localStorage.getItem('d3-theme') || 'dark'; } catch (e) { /* privat */ }
  if (t === 'auto') t = window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark';
  document.documentElement.setAttribute('data-theme', t);
})();
