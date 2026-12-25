/* dirks3n – Update 14: Garmin-Daten-Explorer
 * - Datenkatalog (#/einstellungen/datenkatalog): was kommt wirklich an, seit wann, aus welcher Quelle
 * - Körper als Explorer (#/koerper), Detail je Datenart (#/koerper/m/<schluessel>), Tag (#/koerper/tag/<datum>),
 *   Rohdaten (#/koerper/roh/<datum>), Vergleich (#/koerper/vergleich), Aktivität (#/training/w/<id>, erweitert in workouts.js)
 * Alles ohne Platzhalterwerte: fehlt etwas, steht dort „Von Garmin nicht geliefert“ oder „Noch keine Daten“.
 */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, api, ico, topbar, toast } = D;
  const nf = (v, d = 0) => (v == null || Number.isNaN(Number(v)) ? '–' : Number(v).toLocaleString('de-DE', { minimumFractionDigits: d, maximumFractionDigits: d }));
  const dShort = (s) => (s ? new Date(s.slice(0, 10) + 'T12:00:00').toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric', year: '2-digit' }) : '–');
  const dtShort = (s) => (s ? new Date(s.replace(' ', 'T')).toLocaleString('de-DE', { day: 'numeric', month: 'numeric', hour: '2-digit', minute: '2-digit' }) : '–');
  const backTo = (href, label) => `<a class="backlink" href="${href}">${ico('prev', 'sm')}${esc(label)}</a>`;
  const STATUS = { an: ['yes', 'kommt an'], teilweise: ['part', 'teilweise'], nicht: ['no', 'kommt nicht an'] };
  const pill = (st) => `<span class="avail ${STATUS[st][0]}">${st === 'an' ? ico('check', 'sm') : ''}${STATUS[st][1]}</span>`;

  /** Wert lesbar machen (gleiche Regeln wie Metrics::format auf dem Server) */
  function fmtVal(m, v, withUnit = true) {
    if (v == null || Number.isNaN(Number(v))) return '–';
    if (m && m.codes && m.codes[Math.round(v)] != null) return m.codes[Math.round(v)];
    const f = (m && m.fmt) || 'num';
    if (f === 'min') { const t = Math.round(v); return t >= 60 ? `${Math.floor(t / 60)} h ${String(t % 60).padStart(2, '0')} min` : `${t} min`; }
    if (f === 'clock') { const h = ((v % 24) + 24) % 24; return `${String(Math.floor(h)).padStart(2, '0')}:${String(Math.round((h % 1) * 60) % 60).padStart(2, '0')}`; }
    if (f === 'sec') { const s = Math.round(v); return s >= 3600 ? `${Math.floor(s / 3600)}:${String(Math.floor((s % 3600) / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}` : `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`; }
    return nf(v, m ? m.d : 1) + (withUnit && m && m.u ? ` ${m.u}` : '');
  }
  D.fmtMetric = fmtVal;

  // ------------------------------------------------------------------ Datenkatalog
  async function renderCatalog() {
    $app.innerHTML = topbar() + D.ui.skeleton([90, 240, 240]);
    let c;
    try { c = await api('catalog'); } catch (e) { $app.innerHTML = topbar() + D.ui.error(e.message); document.getElementById('stRetry').onclick = () => D.route(); return; }
    let filter = 'alle';
    const draw = () => {
      const items = c.items.filter((i) => filter === 'alle' || i.status === filter);
      const groups = Object.entries(c.groups).map(([g, label]) => {
        const rows = items.filter((i) => i.group === g);
        if (!rows.length) return '';
        return `${D.ui.secHead(label)}<section class="card cat-list">${rows.map((i) => {
          const meta = i.days ? [`${nf(i.days)} Tage`, `${dShort(i.oldest)} bis ${dShort(i.newest)}`, i.last_update ? `aktualisiert ${dtShort(i.last_update)}` : '', i.sources.join(', ')].filter(Boolean).join(' · ') : i.note;
          const intra = i.intraday ? `<div class="s">Tagesverlauf: ${nf(i.intraday.points)} Minutenwerte</div>` : '';
          const inner = `<div class="grow"><div class="t">${esc(i.name)}</div><div class="s">${esc(meta)}</div>${i.days && i.note ? `<div class="s warn-t">${esc(i.note)}</div>` : ''}${intra}</div>${pill(i.status)}`;
          return i.days ? `<a class="zrow" href="#/koerper/m/${esc(i.key)}">${inner}</a>` : `<div class="zrow">${inner}</div>`;
        }).join('')}</section>`;
      }).join('');
      const raw = c.raw.length ? `${D.ui.secHead('Garmin-Rohdaten')}
        <section class="card"><p class="small secondary" style="margin:0 0 8px">Jede Antwort von Garmin wird unverändert gespeichert. Hier steht je Datentyp, welche Zahlenfelder wirklich Werte haben. Felder ohne Zuordnung kommen an, werden aber noch nicht ausgewertet – sag mir Bescheid, dann bekommen sie einen Eintrag.</p>
          ${c.raw.map((r) => `<details class="ev-more cat-raw"><summary><span class="grow"><b>${esc(r.label)}</b><span class="s"> · ${nf(r.days)} Tage · zuletzt ${dtShort(r.last)}</span></span>${r.unmapped ? `<span class="avail part">${r.unmapped} nicht zugeordnet</span>` : `<span class="avail yes">${ico('check', 'sm')}alles zugeordnet</span>`}</summary>
            <ul class="fieldlist2">${r.fields.map((f) => `<li class="${f.mapped ? '' : 'unm'}"><span class="mono">${esc(f.field)}</span><span>${f.days} von ${Math.min(30, r.days)} Tagen${f.mapped ? '' : ' · nicht zugeordnet'}</span></li>`).join('')}</ul>
            <a class="pill" href="#/koerper/roh/${esc(r.newest)}?typ=${esc(r.dtype)}">Rohdaten vom ${dShort(r.newest)} ansehen</a></details>`).join('')}</section>` : `${D.ui.secHead('Garmin-Rohdaten')}${D.ui.empty({ icon: 'info', title: 'Noch keine Garmin-Antworten gespeichert', text: c.garmin.configured ? 'Der erste Abruf läuft über den Cron oder „Jetzt abrufen“.' : 'Garmin ist noch nicht eingerichtet.', action: { href: '#/einstellungen/garmin', label: 'Zu Garmin' } })}`;
      $app.innerHTML = `${topbar()}${backTo('#/einstellungen/garmin', 'Garmin')}
        <header class="page-h"><div class="eyebrow">Einstellungen · Garmin</div><h1>Datenkatalog</h1>
          <p>Jede Datenart, die die App kennt: ob sie bei dir ankommt, seit wann und woher. Nichts davon ist geschätzt.</p></header>
        <div class="cat-sum">
          <button class="pill ${filter === 'alle' ? 'on' : ''}" data-f="alle">Alle ${c.items.length}</button>
          <button class="pill ${filter === 'an' ? 'on' : ''}" data-f="an">Kommt an ${c.counts.an}</button>
          <button class="pill ${filter === 'teilweise' ? 'on' : ''}" data-f="teilweise">Teilweise ${c.counts.teilweise}</button>
          <button class="pill ${filter === 'nicht' ? 'on' : ''}" data-f="nicht">Kommt nicht an ${c.counts.nicht}</button>
        </div>
        ${items.length ? groups : D.ui.empty({ title: 'Keine Datenart in diesem Filter' })}
        ${raw}
        ${c.workouts.length ? `${D.ui.secHead('Trainings nach Quelle')}<section class="card">${c.workouts.map((w) => `<div class="zrow"><div class="grow"><div class="t">${esc(w.source)}</div><div class="s">zuletzt ${dtShort(w.last)}</div></div><div class="v">${nf(w.n)}</div></div>`).join('')}</section>` : ''}
        <section class="card" style="margin-top:16px"><div class="card-title">${ico('note', 'sm')}Bericht „Das liefert Garmin wirklich“</div>
          <p class="small secondary">Als Text kopieren, zum Beispiel um ihn in den Chat zu schicken. Enthält nur Datenarten, Anzahl Tage und Feldnamen, keine Messwerte.</p>
          <button class="btn block" id="catCopy">${ico('note', 'sm')}Bericht kopieren</button></section>`;
      $app.querySelectorAll('[data-f]').forEach((b) => b.addEventListener('click', () => { filter = b.dataset.f; draw(); }));
      document.getElementById('catCopy').onclick = () => {
        const lines = [`Datenkatalog dirks3n, Stand ${c.today}`, `Kommt an: ${c.counts.an}, teilweise: ${c.counts.teilweise}, kommt nicht an: ${c.counts.nicht}`, ''];
        Object.entries(c.groups).forEach(([g, label]) => {
          const rows = c.items.filter((i) => i.group === g); if (!rows.length) return;
          lines.push(label.toUpperCase());
          rows.forEach((i) => lines.push(`- ${i.name}: ${STATUS[i.status][1]}${i.days ? `, ${i.days} Tage seit ${i.oldest}, Quelle ${i.sources.join('/') || '–'}` : ''}${i.note ? ` (${i.note})` : ''}`));
          lines.push('');
        });
        if (c.raw.length) { lines.push('GARMIN-ROHDATEN'); c.raw.forEach((r) => { lines.push(`- ${r.label} (${r.dtype}): ${r.days} Tage, ${r.fields.length} Felder`); r.fields.filter((f) => !f.mapped).forEach((f) => lines.push(`    nicht zugeordnet: ${f.field}`)); }); }
        const txt = lines.join('\n');
        (D.copyText ? Promise.resolve(D.copyText(txt)) : navigator.clipboard.writeText(txt)).then(() => toast('Bericht kopiert')).catch(() => toast('Kopieren ging nicht'));
      };
    };
    draw();
  }

  D.settingsPages = Object.assign(D.settingsPages || {}, { datenkatalog: renderCatalog });
  D.explore = { fmtVal };
})();
