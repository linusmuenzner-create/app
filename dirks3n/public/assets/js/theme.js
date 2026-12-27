/* Darstellung vor dem ersten Zeichnen setzen (kein Aufblitzen).
 * Update 16: Standard „Automatisch“ (folgt dem iPhone), Animationen voll, Dichte luftig.
 * Gespeichert im Browser, zusätzlich in den Server-Einstellungen (ui_prefs). */
(function () {
  var g = function (k, d) { try { return localStorage.getItem(k) || d; } catch (e) { return d; } };
  var r = document.documentElement;
  var t = g('d3-theme16', 'auto');
  if (t === 'auto') t = window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark';
  r.setAttribute('data-theme', t);
  r.setAttribute('data-motion', g('d3-motion', 'voll'));
  r.setAttribute('data-density', g('d3-density', 'luftig'));
  // Statusleiste/Browserleiste: genau ein theme-color passend zur Wahl
  var ms = document.querySelectorAll('meta[name="theme-color"]');
  for (var i = 0; i < ms.length; i++) ms[i].parentNode.removeChild(ms[i]);
  var m = document.createElement('meta'); m.name = 'theme-color'; m.content = t === 'light' ? '#F2F1ED' : '#0E0E10';
  document.head.appendChild(m);
})();
