/* Darstellung vor dem ersten Zeichnen setzen (kein Aufblitzen).
 * Standard: dunkel, Farbstil bunt, Animationen voll, Dichte luftig. Gespeichert im Browser,
 * zusätzlich in den Server-Einstellungen (ui_prefs), damit iPhone und iPad gleich aussehen. */
(function () {
  var g = function (k, d) { try { return localStorage.getItem(k) || d; } catch (e) { return d; } };
  var r = document.documentElement;
  var t = g('d3-theme', 'dark');
  if (t === 'auto') t = window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark';
  r.setAttribute('data-theme', t);
  r.setAttribute('data-palette', g('d3-palette', 'bunt'));
  r.setAttribute('data-motion', g('d3-motion', 'voll'));
  r.setAttribute('data-density', g('d3-density', 'luftig'));
})();
