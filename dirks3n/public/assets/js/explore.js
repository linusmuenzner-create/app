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

  // ================================================================== Hilfen
  const SEV = { achtung: ['bad', 'Achtung'], hinweis: ['warn', 'Hinweis'] };
  const query = () => Object.fromEntries(new URLSearchParams((location.hash.split('?')[1] || '')));
  const setQuery = (base, q) => { const s = new URLSearchParams(Object.entries(q).filter(([, v]) => v != null && v !== '')).toString(); history.replaceState(null, '', base + (s ? '?' + s : '')); };
  const dayTxt = (d, opt = { weekday: 'short', day: 'numeric', month: 'numeric' }) => new Date(d + 'T12:00:00').toLocaleDateString('de-DE', opt);
  const hhmm = (min) => `${String(Math.floor(min / 60) % 24).padStart(2, '0')}:${String(Math.round(min % 60)).padStart(2, '0')}`;
  const errBox = (e) => { $app.innerHTML = topbar() + D.ui.error(e.message); const b = document.getElementById('stRetry'); if (b) b.onclick = () => D.route(); };
  let prefsCache = null;
  async function prefs() { if (!prefsCache) prefsCache = await api('explore_prefs'); return prefsCache; }
  async function savePrefs(p) { prefsCache = await D.post('explore_prefs', p); return prefsCache; }

  /** Befund-Karte (Startseite, Körper, Tag) */
  function insightHtml(x, { compact = false } = {}) {
    const [cls, label] = SEV[x.severity] || SEV.hinweis;
    return `<li class="ins ${cls}" data-ins="${x.id}"><div class="ins-h"><span class="ins-sev">${ico(cls === 'bad' ? 'warn' : 'info', 'sm')}${label}</span><b>${esc(x.title)}</b></div>
      ${compact ? '' : `<p>${esc(x.text)}</p>`}
      <div class="ins-a"><a class="pill" href="${esc(x.link)}">Ansehen</a><button class="pill ghost" type="button" data-dismiss="${x.id}">Nicht mehr zeigen</button></div></li>`;
  }
  function bindInsights(root) {
    root.querySelectorAll('[data-dismiss]').forEach((b) => b.addEventListener('click', async () => {
      b.disabled = true;
      try { await D.post('insight_dismiss', { id: Number(b.dataset.dismiss) }); const li = b.closest('.ins'); const ul = li.parentElement; li.remove(); if (!ul.children.length) { const card = ul.closest('[data-ins-card]'); if (card) card.remove(); } toast('Ausgeblendet, solange der Befund anhält'); }
      catch (e) { toast(e.message); b.disabled = false; }
    }));
  }

  // ================================================================== Körper-Übersicht: Befunde, Favoriten
  function homeExtras(ex) {
    const favs = ex.items.filter((i) => i.fav);
    const ins = ex.insights || [];
    const insHtml = ins.length ? `<section class="card" data-ins-card><div class="card-title">${ico('warn', 'sm')}Auffälligkeiten</div><ul class="ins-list">${ins.map((x) => insightHtml(x)).join('')}</ul></section>`
      : `<p class="small secondary ins-none">${ico('check', 'sm')}${esc(ex.insights_state.text)}</p>`;
    const favHtml = favs.length ? `<div class="fav-row">${favs.map((i) => `<a class="fav-tile" href="#/koerper/m/${esc(i.key)}"><span class="fav-n">${esc(i.name)}</span><span class="fav-v">${esc(i.text || '–')}</span>${D.sparkline(i.spark, 'var(--c-body, var(--accent))')}</a>`).join('')}</div>`
      : `<p class="small secondary">Tipp: In „Alle Werte“ kannst du Werte mit dem Stern anheften. Sie erscheinen dann hier und auf der Startseite.</p>`;
    return `<div class="body-extras">${insHtml}${D.ui.secHead('Angeheftet', { href: '#/koerper/werte', label: 'Alle Werte' })}${favHtml}
      <p class="small muted dq">${ico('watch', 'sm')}Datenqualität heute: ${esc(ex.quality.text)}</p></div>`;
  }
  function bindExtras(root) { bindInsights(root); }

  // ================================================================== Alle Werte (Explorer)
  async function renderExplorer() {
    $app.innerHTML = topbar() + D.subnav(D.BODY_NAV, '#/koerper') + D.ui.skeleton([60, 300, 300]);
    let ex, pf;
    try { [ex, pf] = await Promise.all([api('explore'), prefs()]); } catch (e) { return errBox(e); }
    const q = query();
    let search = q.q || ''; let filter = q.f || 'alle';
    const favSet = new Set(pf.favs);
    const draw = () => {
      const s = search.trim().toLowerCase();
      const items = ex.items.filter((i) => (!s || i.name.toLowerCase().includes(s) || i.key.includes(s))
        && (filter === 'alle' || (filter === 'auffaellig' && i.unusual) || (filter === 'favs' && favSet.has(i.key)) || (filter === 'mitdaten' && i.value != null)));
      const nUnusual = ex.items.filter((i) => i.unusual).length;
      const list = Object.entries(ex.groups).map(([g, label]) => {
        const rows = items.filter((i) => i.group === g);
        if (!rows.length) return '';
        return `${D.ui.secHead(label)}<section class="card xp-list">${rows.map((i) => {
          const cmp = i.baseline && i.value != null ? (i.unusual ? `<span class="xp-flag ${i.unusual}">${i.unusual === 'hoch' ? 'heute hoch' : 'heute niedrig'}</span>` : '<span class="xp-ok">im Normalbereich</span>') : '';
          const sub = i.value == null ? 'Noch keine Daten' : [i.stale ? `zuletzt ${dayTxt(i.day)}` : '', cmp].filter(Boolean).join(' · ');
          return `<div class="xp-row"><a class="xp-main" href="#/koerper/m/${esc(i.key)}"><span class="grow"><span class="t">${esc(i.name)}</span><span class="s">${sub}</span></span>
            <span class="xp-spark">${i.value != null ? D.sparkline(i.spark, 'var(--accent)') : ''}</span><span class="v">${esc(i.text || '–')}</span></a>
            <button class="iconbtn xp-star ${favSet.has(i.key) ? 'on' : ''}" type="button" data-fav="${esc(i.key)}" aria-pressed="${favSet.has(i.key)}" aria-label="${esc(i.name)} ${favSet.has(i.key) ? 'nicht mehr anheften' : 'anheften'}">${ico('star', 'sm')}</button></div>`;
        }).join('')}</section>`;
      }).join('');
      const views = (pf.views || []).map((v, idx) => `<a class="pill" href="#/koerper/m/${esc(v.a)}?cmp=${esc(v.b)}&r=${esc(v.range)}">${esc(v.name || `${(ex.items.find((i) => i.key === v.a) || {}).name} und ${(ex.items.find((i) => i.key === v.b) || {}).name}`)}</a><button class="iconbtn sm" type="button" data-delview="${idx}" aria-label="Ansicht löschen">${ico('x', 'sm')}</button>`).join('');
      $app.querySelector('#xpBody').innerHTML = `${views ? `<div class="xp-views"><span class="small secondary">Gespeicherte Vergleiche:</span>${views}</div>` : ''}
        ${items.length ? list : D.ui.empty({ icon: 'search', title: filter === 'auffaellig' ? 'Heute ist nichts auffällig' : 'Nichts gefunden', text: filter === 'auffaellig' ? 'Alle Werte mit Normalwert liegen heute im gewohnten Bereich.' : 'Anderen Suchbegriff oder Filter versuchen.' })}
        <p class="small muted">„Heute auffällig“ heißt: deutlich außerhalb deines eigenen Normalbereichs der letzten 28 Tage (mindestens 14 Tage Daten). Summen wie Schritte zählen nicht, weil der Tag noch läuft.</p>`;
      $app.querySelectorAll('[data-f]').forEach((b) => { b.classList.toggle('on', b.dataset.f === filter); b.setAttribute('aria-pressed', b.dataset.f === filter); });
      const u = $app.querySelector('[data-f="auffaellig"] .n'); if (u) u.textContent = nUnusual;
      $app.querySelectorAll('[data-fav]').forEach((b) => b.addEventListener('click', async () => {
        const k = b.dataset.fav;
        if (favSet.has(k)) favSet.delete(k); else { if (favSet.size >= 12) { toast('Höchstens 12 Werte anheften'); return; } favSet.add(k); }
        draw();
        try { await savePrefs({ favs: [...favSet] }); } catch (e) { toast(e.message); }
      }));
      $app.querySelectorAll('[data-delview]').forEach((b) => b.addEventListener('click', async () => {
        const views2 = (pf.views || []).filter((_, i) => i !== Number(b.dataset.delview));
        try { pf = await savePrefs({ views: views2 }); draw(); toast('Ansicht gelöscht'); } catch (e) { toast(e.message); }
      }));
    };
    $app.innerHTML = `${topbar()}<header class="page-h"><div class="eyebrow">Körper und Statistik</div><h1>Alle Werte</h1><p>Jede Datenart antippen: Verlauf, Normalbereich, Tage und Rohdaten.</p></header>
      ${D.subnav(D.BODY_NAV, '#/koerper')}
      <div class="xp-tools"><label class="xp-search">${ico('search', 'sm')}<input type="search" id="xpQ" placeholder="Suchen, z. B. Schlaf" value="${esc(search)}" aria-label="Werte suchen" autocomplete="off"></label>
        <div class="xp-filter" role="group" aria-label="Filter"><button class="pill" data-f="alle">Alle</button><button class="pill" data-f="auffaellig">Heute auffällig <span class="n"></span></button><button class="pill" data-f="favs">${ico('star', 'sm')}Angeheftet</button><button class="pill" data-f="mitdaten">Mit Daten</button></div></div>
      <div id="xpBody"></div>`;
    $app.querySelectorAll('[data-f]').forEach((b) => b.addEventListener('click', () => { filter = b.dataset.f; setQuery('#/koerper/werte', { q: search, f: filter === 'alle' ? '' : filter }); draw(); }));
    $app.querySelector('#xpQ').addEventListener('input', (e) => { search = e.target.value; setQuery('#/koerper/werte', { q: search, f: filter === 'alle' ? '' : filter }); draw(); });
    draw();
  }

  // ================================================================== Diagramm-Baustein
  /**
   * Zoombares Diagramm mit Tooltip (Tippen/Ziehen, Maus, Pfeiltasten), Zoom (Knöpfe, zwei Finger), Doppeltippen = zurücksetzen,
   * Tabelle als Alternative. Lücken bleiben Lücken (null), nie 0.
   * opts: { labels[], fullLabels[], sets: [{label, data, color, type, axis, fmt}], band: {low, high}, onPick(index) }
   */
  function xchart(host, opts) {
    const n = opts.labels.length;
    let a = 0; let b = n - 1;
    host.innerHTML = `<div class="xc-tools"><button class="iconbtn sm" type="button" data-z="in" aria-label="Hineinzoomen">${ico('plus', 'sm')}</button><button class="iconbtn sm" type="button" data-z="out" aria-label="Herauszoomen">${ico('minus', 'sm')}</button>
        <button class="iconbtn sm" type="button" data-z="reset" aria-label="Zoom zurücksetzen">${ico('refresh', 'sm')}</button><span class="xc-range small muted"></span>
        <button class="pill sm" type="button" data-z="table" aria-pressed="false">${ico('list', 'sm')}Tabelle</button></div>
      <div class="xc-box" tabindex="0" role="img" aria-label="${esc(opts.aria || 'Diagramm')}. Pfeiltasten zeigen einzelne Werte, Plus und Minus zoomen."><canvas></canvas></div><div class="xc-table" hidden></div>`;
    const box = host.querySelector('.xc-box'); const canvas = host.querySelector('canvas');
    const c = D.C();
    const base = D.baseOptions();
    const fmtTip = (ctx) => { const s = opts.sets[ctx.datasetIndex - (opts.band ? 2 : 0)]; /* die zwei Band-Linien stehen vorn */ return s && s.fmt ? `${s.label}: ${s.fmt(ctx.raw)}` : `${ctx.dataset.label}: ${ctx.formattedValue}`; };
    const slice = (arr) => arr.slice(a, b + 1);
    const datasets = () => {
      const ds = [];
      if (opts.band) {
        ds.push({ label: 'Normal unten', data: slice(opts.band.low), borderWidth: 0, pointRadius: 0, fill: false, type: 'line', tooltip: false, yAxisID: 'y' });
        ds.push({ label: 'Normalbereich', data: slice(opts.band.high), borderWidth: 0, pointRadius: 0, fill: '-1', backgroundColor: D.alpha(c.good || '#3c9', 0.14), type: 'line', yAxisID: 'y' });
      }
      opts.sets.forEach((s, i) => ds.push({ label: s.label, data: slice(s.data), type: s.type || 'line', yAxisID: s.axis || 'y', borderColor: s.color, backgroundColor: s.type === 'bar' ? D.alpha(s.color, 0.55) : s.color,
        borderWidth: 2, pointRadius: (b - a) > 60 ? 0 : 2.5, pointHoverRadius: 5, spanGaps: false, tension: 0.25, borderRadius: 4, order: i + 1 }));
      return ds;
    };
    const cfg = { type: 'line', data: { labels: slice(opts.labels), datasets: datasets() }, options: Object.assign(base, {
      animation: { duration: 250 },
      plugins: Object.assign(base.plugins, { tooltip: Object.assign(base.plugins.tooltip, { filter: (it) => !String(it.dataset.label).startsWith('Normal'), callbacks: { label: fmtTip, title: (it) => (opts.fullLabels || opts.labels)[a + it[0].dataIndex] } }) }),
      scales: Object.assign(base.scales, opts.sets.some((s) => s.axis === 'y2') ? { y2: { position: 'right', grid: { display: false }, ticks: { color: c.muted, maxTicksLimit: 5, callback: opts.y2Tick }, border: { display: false } } } : {}),
      onClick: (e, els) => { if (els.length && opts.onPick) opts.onPick(a + els[0].index); },
    }) };
    if (opts.yTick) cfg.options.scales.y.ticks.callback = opts.yTick;
    const ch = D.chart(canvas, cfg);
    const rangeTxt = host.querySelector('.xc-range');
    const upd = () => {
      a = Math.max(0, a); b = Math.min(n - 1, b); if (b - a < Math.min(6, n - 1)) { const mid = Math.round((a + b) / 2); a = Math.max(0, mid - 3); b = Math.min(n - 1, a + 6); }
      ch.data.labels = slice(opts.labels); const ds = datasets(); ch.data.datasets.forEach((d, i) => { d.data = ds[i].data; d.pointRadius = ds[i].pointRadius; }); ch.update();
      rangeTxt.textContent = a === 0 && b === n - 1 ? '' : `${(opts.fullLabels || opts.labels)[a]} bis ${(opts.fullLabels || opts.labels)[b]}`;
    };
    const zoom = (f, center) => { const w = b - a; const c0 = center == null ? (a + b) / 2 : center; const nw = Math.max(6, Math.round(w * f)); a = Math.round(c0 - nw / 2); b = a + nw; if (a < 0) { b -= a; a = 0; } if (b > n - 1) { a -= b - (n - 1); b = n - 1; } upd(); };
    host.querySelector('[data-z="in"]').onclick = () => zoom(0.5);
    host.querySelector('[data-z="out"]').onclick = () => zoom(2);
    host.querySelector('[data-z="reset"]').onclick = () => { a = 0; b = n - 1; upd(); };
    // Doppeltippen / Doppelklick = zurücksetzen
    let lastTap = 0;
    box.addEventListener('pointerup', (e) => { if (e.pointerType === 'touch') { const t = Date.now(); if (t - lastTap < 300) { a = 0; b = n - 1; upd(); } lastTap = t; } });
    box.addEventListener('dblclick', () => { a = 0; b = n - 1; upd(); });
    // Zwei Finger: zoomen
    const pts = new Map(); let pinch0 = null;
    box.addEventListener('pointerdown', (e) => { pts.set(e.pointerId, e.clientX); if (pts.size === 2) pinch0 = { d: Math.abs([...pts.values()][0] - [...pts.values()][1]), a, b }; });
    box.addEventListener('pointermove', (e) => {
      if (!pts.has(e.pointerId)) return; pts.set(e.pointerId, e.clientX);
      if (pts.size === 2 && pinch0 && pinch0.d > 20) {
        const d = Math.abs([...pts.values()][0] - [...pts.values()][1]); const f = pinch0.d / Math.max(20, d);
        const w = Math.max(6, Math.round((pinch0.b - pinch0.a) * f)); const mid = (pinch0.a + pinch0.b) / 2; a = Math.round(mid - w / 2); b = a + w; if (a < 0) { b -= a; a = 0; } if (b > n - 1) { a -= b - (n - 1); b = n - 1; } upd();
      }
    });
    const up = (e) => { pts.delete(e.pointerId); if (pts.size < 2) pinch0 = null; };
    box.addEventListener('pointerup', up); box.addEventListener('pointercancel', up);
    // Tastatur: Pfeile wählen Werte, +/− zoomen, 0 setzt zurück
    let kIdx = -1;
    box.addEventListener('keydown', (e) => {
      const len = b - a + 1;
      if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') { e.preventDefault(); kIdx = Math.max(0, Math.min(len - 1, (kIdx < 0 ? len - 1 : kIdx) + (e.key === 'ArrowRight' ? 1 : -1)));
        const act = ch.data.datasets.map((d, i) => ({ datasetIndex: i, index: kIdx })).filter((x) => !String(ch.data.datasets[x.datasetIndex].label).startsWith('Normal') && ch.data.datasets[x.datasetIndex].data[kIdx] != null);
        ch.setActiveElements(act); ch.tooltip.setActiveElements(act, { x: 0, y: 0 }); ch.update(); }
      else if (e.key === '+' || e.key === '=') zoom(0.5); else if (e.key === '-') zoom(2); else if (e.key === '0') { a = 0; b = n - 1; upd(); }
      else if (e.key === 'Enter' && kIdx >= 0 && opts.onPick) opts.onPick(a + kIdx);
    });
    // Tabelle
    const tbl = host.querySelector('.xc-table'); const tb = host.querySelector('[data-z="table"]');
    tb.onclick = () => {
      const on = tbl.hidden; tbl.hidden = !on; box.hidden = on; tb.setAttribute('aria-pressed', on);
      if (on) tbl.innerHTML = `<table class="avail-t"><thead><tr><th>Datum</th>${opts.sets.map((s) => `<th>${esc(s.label)}</th>`).join('')}</tr></thead><tbody>${opts.labels.map((l, i) => i).filter((i) => opts.sets.some((s) => s.data[i] != null)).reverse()
        .map((i) => `<tr>${opts.onPick ? `<td><a href="#" data-pick="${i}">${esc((opts.fullLabels || opts.labels)[i])}</a></td>` : `<td>${esc((opts.fullLabels || opts.labels)[i])}</td>`}${opts.sets.map((s) => `<td>${s.data[i] == null ? '–' : esc(s.fmt ? s.fmt(s.data[i]) : String(s.data[i]))}</td>`).join('')}</tr>`).join('')}</tbody></table>`;
      tbl.querySelectorAll('[data-pick]').forEach((x) => x.addEventListener('click', (ev) => { ev.preventDefault(); opts.onPick(Number(x.dataset.pick)); }));
    };
    upd();
    return ch;
  }

  // ================================================================== Detail einer Datenart
  const RANGE_UI = [['tag', 'Tag'], ['woche', 'Woche'], ['monat', 'Monat'], ['3monate', '3 Monate'], ['jahr', 'Jahr'], ['alles', 'Alles']];
  async function renderMetric(key) {
    const q = query();
    const range = RANGE_UI.some(([r]) => r === q.r) ? q.r : 'monat';
    const cmp = q.cmp || '';
    $app.innerHTML = topbar() + D.ui.skeleton([80, 280, 200]);
    let d, ex;
    try { [d, ex] = await Promise.all([api('explore_metric', { params: { key, range, cmp, end: q.end || '' } }), api('explore')]); } catch (e) { return errBox(e); }
    const m = d.meta;
    const f = (v) => fmtVal(m, v);
    const base = `#/koerper/m/${encodeURIComponent(key)}`;
    const go = (r, c = cmp) => { location.hash = base + '?' + new URLSearchParams(Object.entries({ r, cmp: c, end: q.end || '' }).filter(([, v]) => v)).toString(); };
    const st = d.stats || {};
    const hasData = range === 'tag' ? (d.value != null || (d.intraday && !d.intraday.empty)) : st.n > 0;
    const cmpName = d.compare ? d.compare.meta.n : '';
    const statRow = range === 'tag' ? '' : (st.n ? `<dl class="xm-stats"><div><dt>${d.agg === 'sum' ? 'Summe' : 'Schnitt'}</dt><dd>${esc(f(d.agg === 'sum' ? st.sum : st.avg))}</dd></div><div><dt>Tiefster</dt><dd>${esc(f(st.min))}<small>${dayTxt(st.min_day)}</small></dd></div><div><dt>Höchster</dt><dd>${esc(f(st.max))}<small>${dayTxt(st.max_day)}</small></dd></div><div><dt>Tage</dt><dd>${st.n}</dd></div></dl>
      <p class="small secondary">${d.delta == null ? 'Kein Vergleich mit dem Zeitraum davor (dort keine Daten).' : `Gegenüber dem Zeitraum davor (${dayTxt(d.prev.from)} bis ${dayTxt(d.prev.to)}): ${d.delta > 0 ? '+' : d.delta < 0 ? '−' : '±'}${esc(fmtVal(m, Math.abs(d.delta)))}${d.agg === 'sum' ? ' insgesamt' : ' im Schnitt'}.`}
      ${d.baseline ? ` Dein Normalbereich (28 Tage): ${esc(f(d.baseline.low))} bis ${esc(f(d.baseline.high))}.` : ' Normalbereich ab 14 Tagen mit Daten.'}</p>` : '');
    const linkChips = (arr) => arr.length ? arr.map((x) => `<a class="pill" href="#/koerper/m/${esc(x.key)}">${esc(x.name)}</a>`).join('') : '<span class="small muted">–</span>';
    const cmpOptions = ex.items.filter((i) => i.key !== key && i.value != null).map((i) => `<option value="${esc(i.key)}" ${i.key === cmp ? 'selected' : ''}>${esc(i.name)}</option>`).join('');
    $app.innerHTML = `${topbar()}${D.ui.secHead ? '' : ''}<a class="backlink" href="#/koerper/werte">${ico('prev', 'sm')}Alle Werte</a>
      <header class="page-h"><div class="eyebrow">${esc((ex.groups || {})[m.g] || 'Körper')}</div><h1>${esc(m.n)}</h1>
        <p>${range === 'tag' ? (d.text ? `${dayTxt(d.end, { weekday: 'long', day: 'numeric', month: 'long' })}: <b>${esc(d.text)}</b>` : 'An diesem Tag kein Wert.') : (st.n ? `${dayTxt(d.from)} bis ${dayTxt(d.to)}` : '')}</p></header>
      <div class="segment xm-range" role="group" aria-label="Zeitraum">${RANGE_UI.map(([r, l]) => `<button data-r="${r}" aria-pressed="${r === range}">${l}</button>`).join('')}</div>
      <section class="card xm-chart">${hasData ? '<div id="xmChart"></div>' : D.ui.empty({ icon: 'info', title: 'Keine Daten in diesem Zeitraum', text: 'Fehlende Tage werden nie als 0 gezählt. Probier einen längeren Zeitraum oder schau im Datenkatalog nach, ob diese Datenart ankommt.', action: { href: '#/einstellungen/datenkatalog', label: 'Datenkatalog' } })}
        ${range !== 'tag' ? `<div class="xm-cmp"><label class="small"><span>Vergleichen mit</span><select id="xmCmp"><option value="">nichts</option>${cmpOptions}</select></label>
          ${d.compare ? `<button class="pill sm" id="xmSave">${ico('pin', 'sm')}Als Ansicht speichern</button>` : ''}<button class="pill sm" id="xmCsv">${ico('download', 'sm')}CSV</button></div>` : ''}
        ${d.compare && d.compare.pattern ? `<p class="small secondary">${esc(d.compare.pattern.text)}</p>` : ''}</section>
      ${statRow}
      <section class="card"><div class="card-title">${ico('info', 'sm')}Was bedeutet das?</div><p class="small">${esc(m.x)}</p>
        <div class="xm-links"><div><span class="small secondary">Beeinflusst von</span><div class="chips">${linkChips(d.by)}</div></div><div><span class="small secondary">Beeinflusst</span><div class="chips">${linkChips(d.affects)}</div></div></div>
        <p class="small muted">Quelle: ${esc((Array.isArray(d.source) ? d.source : [d.source]).filter(Boolean).join(', ') || '–')}</p></section>
      ${range !== 'tag' && d.list && d.list.length ? `${D.ui.secHead('Tage')}<section class="card xp-list">${d.list.slice(0, 60).map((x) => `<a class="zrow" href="#/koerper/tag/${x.day}"><span class="grow"><span class="t">${dayTxt(x.day, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })}</span></span><span class="v">${esc(x.text)}</span>${ico('next', 'sm')}</a>`).join('')}</section>${d.list.length > 60 ? `<p class="small muted">${d.list.length - 60} ältere Tage: in der Tabelle oder als CSV.</p>` : ''}` : ''}
      ${range === 'tag' ? `<p><a class="pill" href="#/koerper/tag/${esc(d.end)}">Ganzen Tag ansehen</a></p>` : ''}`;
    $app.querySelectorAll('[data-r]').forEach((b) => b.addEventListener('click', () => go(b.dataset.r)));
    const sel = document.getElementById('xmCmp'); if (sel) sel.addEventListener('change', () => go(range, sel.value));
    const csv = document.getElementById('xmCsv'); if (csv) csv.addEventListener('click', async () => {
      try { const r = await api('explore_csv', { params: { key, range, cmp } }); const url = URL.createObjectURL(new Blob([r.csv], { type: 'text/csv;charset=utf-8' })); const a = document.createElement('a'); a.href = url; a.download = r.filename; document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 2000); }
      catch (e) { toast(e.message); }
    });
    const save = document.getElementById('xmSave'); if (save) save.addEventListener('click', async () => {
      const p = await prefs(); const views = (p.views || []).filter((v) => !(v.a === key && v.b === cmp)); views.unshift({ a: key, b: cmp, range, name: `${m.n} und ${cmpName}` });
      try { await savePrefs({ views }); toast('Gespeichert, zu finden unter „Alle Werte“'); } catch (e) { toast(e.message); }
    });
    if (!hasData) return;
    const c = D.C(); const host = document.getElementById('xmChart');
    if (range === 'tag') {
      const tr = d.intraday;
      if (!tr || tr.empty) { host.innerHTML = `<p class="small secondary">Für diese Datenart gibt es keinen Tagesverlauf, nur den Tageswert: <b>${esc(d.text || '–')}</b>.</p>`; return; }
      const labels = []; const data = []; const map = new Map(tr.data.map(([t, v]) => [t, v]));
      const step = tr.res || 5;
      for (let t = 0; t < 1440; t += step) { labels.push(hhmm(t)); data.push(map.has(t) ? map.get(t) : null); }
      xchart(host, { labels, sets: [{ label: tr.label, data, color: c.s1, type: tr.kind === 'bars' ? 'bar' : 'line', fmt: (v) => `${nf(v, 0)}${tr.unit ? ' ' + tr.unit : ''}` }], aria: `${m.n} im Tagesverlauf` });
      return;
    }
    const labels = d.days.map((x) => dayTxt(x, { day: 'numeric', month: 'numeric' }));
    const full = d.days.map((x) => dayTxt(x, { weekday: 'short', day: 'numeric', month: 'numeric', year: 'numeric' }));
    const sets = [{ label: m.n, data: d.series, color: c.s1, type: m.chart === 'bar' ? 'bar' : 'line', fmt: f }];
    if (d.compare) sets.push({ label: d.compare.meta.n, data: d.compare.series, color: c.s3 || c.warning, type: 'line', axis: 'y2', fmt: (v) => fmtVal(d.compare.meta, v) });
    const band = d.baseline && !d.compare ? { low: d.days.map(() => d.baseline.low), high: d.days.map(() => d.baseline.high) } : null;
    xchart(host, { labels, fullLabels: full, sets, band, aria: `${m.n}, ${labels.length} Tage`, yTick: m.fmt === 'min' ? (v) => `${Math.round(v / 60 * 10) / 10} h` : (m.fmt === 'clock' ? (v) => hhmm(v * 60) : undefined),
      y2Tick: d.compare && d.compare.meta.fmt === 'min' ? (v) => `${Math.round(v / 60 * 10) / 10} h` : undefined, onPick: (i) => { location.hash = '#/koerper/tag/' + d.days[i]; } });
  }

  // ================================================================== Tagesansicht mit Zeitachse
  const STAGE = { deep: 'Tiefschlaf', light: 'Leichtschlaf', core: 'Leichtschlaf', rem: 'REM', awake: 'Wach', asleep: 'Schlaf' };
  const WINDOWS = [[0, 1440, 'Ganzer Tag'], [0, 360, '0–6'], [360, 720, '6–12'], [720, 1080, '12–18'], [1080, 1440, '18–24']];
  function trackSvg(t, w0, w1) {
    const H = 32; let inner = '';
    if (t.kind === 'line' && t.data.length) {
      const ys = t.data.map((p) => p[1]); const lo = t.max ? 0 : Math.min(...ys) - 2; const hi = t.max || Math.max(...ys) + 2;
      const y = (v) => (H - 2 - ((v - lo) / Math.max(1, hi - lo)) * (H - 4)).toFixed(1);
      let path = ''; let prev = null;
      t.data.forEach(([m, v]) => { path += (prev != null && m - prev <= 20 ? 'L' : 'M') + m + ' ' + y(v); prev = m; });
      inner = `<path d="${path}" fill="none" stroke="currentColor" stroke-width="1.6" vector-effect="non-scaling-stroke"/>`;
    } else if (t.kind === 'bars' && t.data.length) {
      const mx = Math.max(...t.data.map((p) => p[1]), 1); const wd = (t.res || 15) * 0.8;
      inner = t.data.map(([m, v]) => `<rect x="${m}" y="${(H - (v / mx) * (H - 2)).toFixed(1)}" width="${wd}" height="${((v / mx) * (H - 2)).toFixed(1)}" rx="1"/>`).join('');
    } else if (t.kind === 'segments') {
      inner = t.data.map((s, i) => `<rect class="seg ${esc(s.stage || s.status || '')}" data-t="${esc(t.key)}" data-i="${i}" x="${s.a}" y="${s.stage === 'deep' ? 16 : s.stage === 'rem' ? 8 : s.stage === 'awake' ? 0 : 4}" width="${Math.max(2, s.b - s.a)}" height="${s.stage ? 16 : 24}" rx="3"/>`).join('');
    } else if (t.kind === 'points') {
      inner = t.data.map((p, i) => `<circle data-t="${esc(t.key)}" data-i="${i}" cx="${p.at}" cy="16" r="5" vector-effect="non-scaling-stroke"/>`).join('');
    }
    return `<svg class="tl-svg k-${esc(t.key)}" viewBox="${w0} 0 ${w1 - w0} ${H}" preserveAspectRatio="none" aria-hidden="true">${inner}<line class="tl-cur" x1="-10" x2="-10" y1="0" y2="${H}" vector-effect="non-scaling-stroke"/></svg>`;
  }
  function segInfo(t, s) {
    if (t.key === 'sleep') return `${STAGE[s.stage] || 'Schlaf'} ${hhmm(s.a)} bis ${hhmm(s.b)}`;
    if (['training', 'strength', 'yoga'].includes(t.key)) return `<a href="${esc(s.link)}">${esc(s.title)}</a> ${hhmm(s.a)} bis ${hhmm(s.b)}, ${s.min} min${s.km ? `, ${nf(s.km, 2)} km` : ''}${s.hr ? `, Ø ${s.hr} bpm` : ''} · ${esc(s.source)}`;
    if (t.key === 'learn') return `${esc(s.title)} ${hhmm(s.a)} bis ${hhmm(s.b)} (${s.status})`;
    if (t.key === 'meals') return `${esc(s.title)} um ${hhmm(s.at)}${s.kcal ? `, ${s.kcal} kcal` : ''}${s.protein ? `, ${s.protein} g Eiweiß` : ''}`;
    return '';
  }
  async function renderDay(day) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(day || '')) day = D.today ? D.today() : new Date().toISOString().slice(0, 10);
    $app.innerHTML = topbar() + D.ui.skeleton([60, 340, 240]);
    let d;
    try { d = await api('explore_day', { params: { day } }); } catch (e) { return errBox(e); }
    let win = 0;
    const tracks = d.timeline.tracks;
    const drawTl = () => {
      const [w0, w1] = WINDOWS[win];
      const ticks = []; for (let h = w0; h <= w1; h += (w1 - w0) > 360 ? 360 : 120) ticks.push(h);
      document.getElementById('tlBox').innerHTML = `${tracks.filter((t) => t.kind !== 'day').map((t) => `<div class="tl-row ${t.empty ? 'empty' : ''}"><a class="tl-lab" href="${esc(t.link || '#')}">${esc(t.label)}</a>
          ${t.empty ? `<span class="tl-none">${t.key === 'learn' && t.untimed && t.untimed.length ? `${t.untimed.length} Lernblock ohne Uhrzeit` : 'keine Daten'}</span>` : trackSvg(t, w0, w1)}</div>`).join('')}
        <div class="tl-row tl-axis"><span class="tl-lab"></span><div class="tl-ticks">${ticks.map((h) => `<span style="left:${((h - w0) / (w1 - w0)) * 100}%">${hhmm(h)}</span>`).join('')}</div></div>`;
      document.querySelectorAll('[data-w]').forEach((b) => b.setAttribute('aria-pressed', Number(b.dataset.w) === win));
    };
    const note = tracks.find((t) => t.key === 'note');
    const groups = Object.entries(d.group_names).filter(([g]) => d.groups[g]).map(([g, label]) => `${D.ui.secHead(label)}<section class="card xp-list">${d.groups[g].map((x) => `<a class="zrow" href="#/koerper/m/${esc(x.key)}?r=tag&end=${esc(d.day)}"><span class="grow"><span class="t">${esc(x.name)}</span><span class="s">${esc(x.source)}${x.unusual ? ` · <b class="xp-flag ${x.unusual}">${x.unusual === 'hoch' ? 'auffällig hoch' : 'auffällig niedrig'}</b>` : ''}</span></span><span class="v">${esc(x.text)}</span></a>`).join('')}</section>`).join('');
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/koerper">${ico('prev', 'sm')}Körper</a>
      <header class="page-h xd-head"><div class="eyebrow">Tagesansicht</div><h1>${dayTxt(d.day, { weekday: 'long', day: 'numeric', month: 'long' })}</h1>
        <div class="xd-nav"><a class="iconbtn" href="#/koerper/tag/${d.prev}" aria-label="Tag davor">${ico('prev', 'sm')}</a>${d.next ? `<a class="iconbtn" href="#/koerper/tag/${d.next}" aria-label="Tag danach">${ico('next', 'sm')}</a>` : ''}</div>
        <p>${esc(d.quality.text)}${d.readiness && d.readiness.score != null ? ` Bereitschaft: <b>${d.readiness.score}</b>.` : ''}</p></header>
      ${d.insights.length ? `<section class="card" data-ins-card><ul class="ins-list">${d.insights.map((x) => insightHtml(x)).join('')}</ul></section>` : ''}
      <section class="card tl-card"><div class="card-head"><div class="card-title">${ico('clock', 'sm')}Zeitachse</div></div>
        <div class="segment tl-win" role="group" aria-label="Ausschnitt">${WINDOWS.map(([, , l], i) => `<button data-w="${i}">${l}</button>`).join('')}</div>
        <div id="tlBox" class="tl-box"></div><div class="tl-info small" id="tlInfo" aria-live="polite">Antippen oder ziehen zeigt die Werte zu einer Uhrzeit.</div>
        ${note && !note.empty ? `<p class="small">${note.data[0].mood != null ? `Stimmung ${note.data[0].mood} von 5. ` : ''}${note.data[0].energy != null ? `Energie ${note.data[0].energy} von 5. ` : ''}${esc(note.data[0].line || '')}</p>` : ''}</section>
      ${groups || D.ui.empty({ icon: 'info', title: 'Für diesen Tag sind keine Werte da', text: 'Fehlende Tage werden nie als 0 gezählt.' })}
      ${d.raw.length ? `${D.ui.secHead('Rohdaten von Garmin')}<section class="card">${d.raw.map((r) => `<a class="zrow" href="#/koerper/roh/${d.day}?typ=${esc(r.dtype)}"><span class="grow"><span class="t">${esc(r.label)}</span><span class="s">${r.n} Datensatz${r.n === 1 ? '' : 'e'}</span></span>${ico('next', 'sm')}</a>`).join('')}</section>` : ''}`;
    document.querySelectorAll('[data-w]').forEach((b) => b.addEventListener('click', () => { win = Number(b.dataset.w); drawTl(); }));
    drawTl(); bindInsights($app);
    // Antippen/Ziehen: Uhrzeit bestimmen, Werte aller Spuren zeigen, Segment-Details
    const box = document.getElementById('tlBox'); const info = document.getElementById('tlInfo');
    const pick = (ev) => {
      const svg = ev.target.closest && ev.target.closest('.tl-svg') || box.querySelector('.tl-svg');
      if (!svg) return;
      const r = svg.getBoundingClientRect(); const [w0, w1] = WINDOWS[win];
      const min = Math.max(w0, Math.min(w1 - 1, w0 + ((ev.clientX - r.left) / r.width) * (w1 - w0)));
      box.querySelectorAll('.tl-cur').forEach((l) => { l.setAttribute('x1', min); l.setAttribute('x2', min); });
      const parts = [];
      tracks.forEach((t) => {
        if (t.empty) return;
        if (t.kind === 'line' || t.kind === 'bars') { const step = t.kind === 'bars' ? (t.res || 15) : d.timeline.res; const p = t.data.find(([m]) => min >= m && min < m + step); if (p) parts.push(`${t.label} ${nf(p[1], 0)}${t.unit && t.unit !== 'Schritte' ? ' ' + t.unit : ''}`); }
        if (t.kind === 'segments') { const s = t.data.find((x) => min >= x.a && min < x.b); if (s) parts.push(segInfo(t, s)); }
        if (t.kind === 'points') { const s = t.data.find((x) => Math.abs(x.at - min) <= 15); if (s) parts.push(segInfo(t, s)); }
      });
      info.innerHTML = `<b>${hhmm(min)}</b> ${parts.length ? parts.join(' · ') : 'keine Werte'}`;
    };
    let drag = false;
    box.addEventListener('pointerdown', (e) => { if (e.target.closest('.tl-lab')) return; drag = true; pick(e); });
    box.addEventListener('pointermove', (e) => { if (drag || e.pointerType === 'mouse') pick(e); });
    window.addEventListener('pointerup', () => { drag = false; }, { once: false });
  }

  // ================================================================== Rohdaten
  async function renderRaw(day) {
    const q = query();
    $app.innerHTML = topbar() + D.ui.skeleton([60, 300]);
    let r;
    try { r = await api('explore_raw', { params: { day, typ: q.typ || '' } }); } catch (e) { return errBox(e); }
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/koerper/tag/${esc(day)}">${ico('prev', 'sm')}Tagesansicht</a>
      <header class="page-h"><div class="eyebrow">Rohdaten · ${dayTxt(day, { day: 'numeric', month: 'long', year: 'numeric' })}</div><h1>${esc(r.items[0] && q.typ ? r.items[0].label : 'Alle Garmin-Daten')}</h1>
        <p>Genau so, wie Garmin sie geschickt hat. Nur für dich sichtbar, wird nirgends zwischengespeichert.</p></header>
      ${r.items.length ? r.items.map((x, i) => `<section class="card raw-card"><div class="card-head"><div class="card-title">${esc(x.label)}</div><button class="pill sm" type="button" data-copy="${i}">Kopieren</button></div>
        <p class="small muted">${esc(x.endpoint)} · abgerufen ${dtShort(x.fetched_at)}</p><details><summary>JSON ansehen</summary><pre class="mono small raw-pre">${esc(JSON.stringify(x.json, null, 2))}</pre></details></section>`).join('')
        : D.ui.empty({ icon: 'info', title: 'Keine Rohdaten für diesen Tag', text: 'Rohdaten gibt es nur für Werte, die über die Garmin Personal API kommen.' })}`;
    $app.querySelectorAll('[data-copy]').forEach((b) => b.addEventListener('click', () => {
      const txt = JSON.stringify(r.items[Number(b.dataset.copy)].json, null, 2);
      (D.copyText ? Promise.resolve(D.copyText(txt)) : navigator.clipboard.writeText(txt)).then(() => toast('JSON kopiert')).catch(() => toast('Kopieren ging nicht'));
    }));
  }

  // ================================================================== Muster und Belastung
  function scatter(points) {
    if (!points || points.length < 2) return '';
    const xs = points.map((p) => p[1]); const ys = points.map((p) => p[2]);
    const x0 = Math.min(...xs); const x1 = Math.max(...xs); const y0 = Math.min(...ys); const y1 = Math.max(...ys);
    const X = (v) => 6 + ((v - x0) / Math.max(1e-9, x1 - x0)) * 188; const Y = (v) => 74 - ((v - y0) / Math.max(1e-9, y1 - y0)) * 68;
    return `<svg class="scatter" viewBox="0 0 200 80" aria-hidden="true">${points.map((p) => `<circle cx="${X(p[1]).toFixed(1)}" cy="${Y(p[2]).toFixed(1)}" r="2.4"/>`).join('')}</svg>`;
  }
  async function renderPatterns() {
    $app.innerHTML = topbar() + D.subnav(D.BODY_NAV, '#/koerper/zusammenhaenge') + D.ui.skeleton([200, 200, 200]);
    let r;
    try { r = await api('explore_patterns'); } catch (e) { return errBox(e); }
    const l = r.load;
    const zbar = (pct) => pct ? `<div class="zbar">${pct.map((p, i) => p ? `<span class="z${i + 1}" style="width:${p}%" title="Zone ${i + 1}: ${p} %"></span>` : '').join('')}</div><div class="zleg small">${l.zone_labels.map((z, i) => `<span><i class="z${i + 1}"></i>${esc(z.zone)} ${pct[i]} %</span>`).join('')}</div>` : '<p class="small secondary">Keine Trainings mit Pulsdaten.</p>';
    $app.innerHTML = `${topbar()}<header class="page-h"><div class="eyebrow">Körper und Statistik</div><h1>Muster und Belastung</h1><p>Zusammenhänge in deinen Daten. Ein Muster ist kein Beweis für Ursache und Wirkung.</p></header>
      ${D.subnav(D.BODY_NAV, '#/koerper/zusammenhaenge')}
      ${D.ui.secHead('Belastung')}
      <section class="card"><div class="xm-stats-wrap"><dl class="xm-stats">
          <div><dt>Akut / chronisch</dt><dd class="${l.status === 'zu_hoch' ? 'bad' : l.status === 'hoch' ? 'warn' : ''}">${l.acwr != null ? String(l.acwr).replace('.', ',') : '–'}</dd></div>
          <div><dt>Diese Woche</dt><dd>${l.week} <small>Punkte</small></dd></div><div><dt>Vorwoche</dt><dd>${l.week_before} <small>Punkte</small></dd></div>
          <div><dt>Harte Tage in Folge</dt><dd class="${l.hard_warn ? 'warn' : ''}">${l.hard_streak}</dd></div></dl></div>
        <ul class="small secondary">${l.text.map((t) => `<li>${esc(t)}</li>`).join('')}</ul>
        <div class="card-title" style="margin-top:12px">${ico('pulse', 'sm')}Pulszonen letzte 7 Tage</div>${zbar(l.zones7_pct)}
        <div class="card-title" style="margin-top:12px">${ico('pulse', 'sm')}Pulszonen letzte 28 Tage</div>${zbar(l.zones28_pct)}
        <p class="small muted">Harter Tag: Last mindestens 1,5-mal so hoch wie an deinen üblichen Trainingstagen, mindestens 20 Minuten in Zone 4–5 oder aerober Trainingseffekt ab 4,0.</p></section>
      ${D.ui.secHead('Schlaf und Tag')}
      ${r.patterns.items.map((p) => `<section class="card"><div class="card-title">${ico('moon', 'sm')}${esc(p.title)}</div>
        ${p.ready ? `<div class="pat">${scatter(p.points)}<p class="small">${esc(p.text)}</p></div><div class="chips"><a class="pill" href="#/koerper/m/${esc(p.x)}?cmp=${esc(p.y)}&r=3monate">Im Diagramm vergleichen</a></div>` : `<p class="small secondary">${esc(p.text)}</p>`}</section>`).join('')}`;
  }

  // ================================================================== Aktivität: GPS-Linie (ohne Karte), Verlauf, Zonen, Erholung, Vergleich
  function routeSvg(track) {
    if (!track || track.length < 2) return '';
    const lat0 = track.reduce((s, p) => s + p[0], 0) / track.length; const k = Math.cos(lat0 * Math.PI / 180);
    const xs = track.map((p) => p[1] * k); const ys = track.map((p) => p[0]);
    const x0 = Math.min(...xs); const x1 = Math.max(...xs); const y0 = Math.min(...ys); const y1 = Math.max(...ys);
    const span = Math.max(x1 - x0, y1 - y0) || 1e-6; const W = 300; const pad = 12;
    const X = (v) => (pad + ((v - x0) / span) * (W - 2 * pad) + ((W - 2 * pad) - ((x1 - x0) / span) * (W - 2 * pad)) / 2).toFixed(1);
    const Y = (v) => (pad + ((y1 - v) / span) * (W - 2 * pad) + ((W - 2 * pad) - ((y1 - y0) / span) * (W - 2 * pad)) / 2).toFixed(1);
    const d = track.map((p, i) => `${i ? 'L' : 'M'}${X(p[1] * k)} ${Y(p[0])}`).join('');
    const s = track[0]; const e = track[track.length - 1];
    return `<svg class="route" viewBox="0 0 ${W} ${W}" role="img" aria-label="Streckenverlauf als Linie (ohne Karte)"><path d="${d}" fill="none" stroke="currentColor" stroke-width="3" stroke-linejoin="round" stroke-linecap="round"/>
      <circle class="r-start" cx="${X(s[1] * k)}" cy="${Y(s[0])}" r="6"/><circle class="r-end" cx="${X(e[1] * k)}" cy="${Y(e[0])}" r="6"/></svg>`;
  }
  const pace = (s) => (s ? `${Math.floor(s / 60)}:${String(Math.round(s % 60)).padStart(2, '0')} /km` : '–');
  async function workoutExtra(id, host) {
    if (!host) return;
    let x;
    try { x = await api('workout_extra', { params: { id } }); } catch (e) { return; }
    const f = x.facts || {};
    const facts = [['te_aerobic', 'Aerober Trainingseffekt', (v) => nf(v, 1)], ['te_anaerobic', 'Anaerober Trainingseffekt', (v) => nf(v, 1)], ['load', 'Trainingslast (Garmin)', (v) => nf(v, 0)], ['recovery_h', 'Erholungszeit', (v) => `${nf(v, 0)} h`],
      ['max_hr', 'Maximalpuls', (v) => `${nf(v, 0)} bpm`], ['cadence', 'Kadenz', (v) => `${nf(v, 0)} Schritte/min`], ['stride_cm', 'Schrittlänge', (v) => `${nf(v, 0)} cm`], ['elev_m', 'Höhenmeter', (v) => `${nf(v, 0)} m`], ['power', 'Leistung', (v) => `${nf(v, 0)} W`], ['vo2max', 'VO2max', (v) => nf(v, 1)], ['device', 'Gerät', (v) => esc(v)]]
      .filter(([k]) => f[k] != null);
    const hasSeries = x.series && x.series.t && x.series.t.length > 3;
    host.innerHTML = `
      ${x.track ? `<section class="card"><div class="card-title">${ico('run', 'sm')}Strecke</div>${routeSvg(x.track)}<p class="small muted">Linie aus den GPS-Punkten, bewusst ohne Karte. Grün = Start, Rot = Ziel.</p></section>` : ''}
      ${facts.length ? `<section class="card"><div class="card-title">${ico('gauge', 'sm')}Werte von Garmin</div><dl class="kv">${facts.map(([k, l, fm]) => `<dt>${l}</dt><dd>${fm(f[k])}</dd>`).join('')}</dl><p class="small muted">Quelle: ${esc(x.source)}</p></section>` : ''}
      ${hasSeries ? `<section class="card"><div class="card-title">${ico('pulse', 'sm')}Verlauf</div><div id="wxChart"></div></section>` : ''}
      ${''/* Kilometer und Runden zeigt die Trainingsseite schon (runSection) */}
      ${x.zones ? `<section class="card"><div class="card-title">${ico('pulse', 'sm')}Pulszonen</div><div class="zbar">${(() => { const tot = x.zones.reduce((s, z) => s + z.minutes, 0) || 1; return x.zones.map((z, i) => z.minutes ? `<span class="z${i + 1}" style="width:${(z.minutes / tot) * 100}%"></span>` : '').join(''); })()}</div>
        <div class="zleg small">${x.zones.map((z, i) => `<span><i class="z${i + 1}"></i>${esc(z.zone)} ${nf(z.minutes, 0)} min (ab ${z.from_bpm})</span>`).join('')}</div><p class="small muted">${esc(x.zone_method)}</p></section>` : ''}
      ${x.recovery ? `<section class="card"><div class="card-title">${ico('moon', 'sm')}Erholung danach</div><p class="small"><b>${esc(x.recovery.summary)}</b></p><ul class="list2">${x.recovery.items.map((it) => `<li><span class="grow">${esc(it.label)}</span><span class="small secondary">${it.link ? `<a href="${esc(it.link)}">${esc(it.text)}</a>` : esc(it.text)}</span></li>`).join('')}</ul></section>` : ''}
      ${x.similar.length ? `<section class="card"><div class="card-title">${ico('chart', 'sm')}Ähnliche Aktivitäten</div><p class="small secondary">${x.similar_avg.n} ähnliche in den letzten 180 Tagen (gleiche Art, Dauer und Strecke ±30 %)${x.similar_avg.hr ? `, Ø Puls ${x.similar_avg.hr}` : ''}${x.similar_avg.pace_s ? `, Ø Tempo ${pace(x.similar_avg.pace_s)}` : ''}.</p>
        <ul class="list2">${x.similar.map((s) => `<li><a class="grow" href="#/training/w/${s.id}">${dayTxt(s.day, { day: 'numeric', month: 'numeric', year: '2-digit' })}</a><span class="small secondary">${s.min} min${s.km ? ` · ${nf(s.km, 2)} km` : ''}${s.pace_s ? ` · ${pace(s.pace_s)}` : ''}${s.hr ? ` · ${s.hr} bpm` : ''}</span></li>`).join('')}</ul></section>` : ''}`;
    const noHr = document.getElementById('woNoHr'); if (noHr && (hasSeries || x.zones)) noHr.hidden = true;
    if (hasSeries) {
      const c = D.C(); const s = x.series;
      const labels = s.t.map((t) => `${Math.floor(t / 60)}:${String(Math.round(t % 60)).padStart(2, '0')}`);
      const sets = [];
      if (s.hr && s.hr.some((v) => v != null)) sets.push({ label: 'Puls', data: s.hr, color: c.critical || c.s1, fmt: (v) => `${nf(v, 0)} bpm` });
      if (s.speed && s.speed.some((v) => v)) sets.push({ label: 'Tempo', data: s.speed.map((v) => (v ? Math.round(1000 / v) : null)), color: c.s1, axis: 'y2', fmt: (v) => pace(v) });
      else if (s.elev && s.elev.some((v) => v != null)) sets.push({ label: 'Höhe', data: s.elev, color: c.s2, axis: 'y2', fmt: (v) => `${nf(v, 0)} m` });
      if (sets.length) xchart(document.getElementById('wxChart'), { labels, fullLabels: labels.map((l) => `Minute ${l}`), sets, aria: 'Verlauf des Trainings', y2Tick: sets[1] && sets[1].label === 'Tempo' ? (v) => pace(v).replace(' /km', '') : undefined });
    }
  }

  // ================================================================== Routen
  const home = D.koerperHome;
  D.register('koerper', (args) => {
    if (args[0] === 'werte') return renderExplorer();
    if (args[0] === 'm' && args[1]) return renderMetric(args[1]);
    if (args[0] === 'tag') return renderDay(args[1]);
    if (args[0] === 'roh') return renderRaw(args[1] || '');
    if (args[0] === 'muster') return D.body16 ? D.body16.withSeg(renderPatterns(), 'm') : renderPatterns();
    if (args[0] === 'zusammenhaenge') return D.body16 ? D.body16.withSeg(D.analyse.renderPatterns(), 'z') : D.analyse.renderPatterns();
    if (D.body16 && D.body16.THEMES.includes(args[0])) return D.body16.renderTheme(args[0]);
    return (D.koerperHome || home)();
  });
  // alter Link „#/tag/DATUM“ (Statistik) zeigt jetzt die neue Tagesansicht
  D.register('tag', (args) => renderDay(args[0]));
  // Escape = zurück (wenn kein Fenster offen ist und kein Eingabefeld aktiv)
  document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape' || e.defaultPrevented) return;
    if (D.topLayer && D.topLayer()) return;
    if (e.target.closest && e.target.closest('input, textarea, select')) return;
    if (!/^#\/(koerper|tag|training\/w)\//.test(location.hash) && !location.hash.includes('/einstellungen/datenkatalog')) return;
    D.goBack();
  });

  D.explore = { fmtVal, homeExtras, bindExtras, insightHtml, bindInsights, xchart, workoutExtra, routeSvg, prefs, savePrefs };
})();
