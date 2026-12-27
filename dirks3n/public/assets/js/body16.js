/* dirks3n – Update 16: Körper-Themenseiten (Training, Erholung, Lernen, Schlaf, Verlauf) mit Zeitraum, Vorzeitraum, Normalbereich, Tabelle, CSV, Drilldown */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, api, ico, topbar } = D;
  const RANGES = [['woche', 'Woche'], ['monat', 'Monat'], ['3monate', '3 Monate'], ['jahr', 'Jahr'], ['alles', 'Alles']];
  const dtxt = (d, o = { day: 'numeric', month: 'short' }) => (d ? new Date(d + 'T12:00:00').toLocaleDateString('de-DE', o) : '');
  const fv = (m, v) => (D.explore && D.explore.fmtVal ? D.explore.fmtVal(m, v) : String(v));
  function csv(rows, name) {
    const s = rows.map((r) => r.map((v) => (v == null ? '' : String(v))).join(';')).join('\n');
    const url = URL.createObjectURL(new Blob(['\ufeff' + s], { type: 'text/csv;charset=utf-8' }));
    const a = document.createElement('a'); a.href = url; a.download = name; document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 2000);
  }
  const head = (title, active, intro) => `${topbar()}<header class="page-h"><div class="eyebrow">Körper</div><h1>${esc(title)}</h1>${intro ? `<p>${esc(intro)}</p>` : ''}</header>${D.subnav(D.BODY_NAV, active)}`;

  function cmpText(x) {
    const m = x.meta; const cur = x.agg === 'sum' ? x.stats.sum : x.stats.avg; const prev = x.agg === 'sum' ? x.prev.sum : x.prev.avg;
    if (!x.stats.n || !x.prev.n || x.delta == null) return '<span class="cmp">kein Vergleich mit dem Vorzeitraum</span>';
    if (Math.abs(x.delta) < Math.pow(10, -(m.d || 0)) / 2) return '<span class="cmp">wie im Vorzeitraum</span>';
    const up = x.delta > 0; const good = m.better ? (m.better === 'up' ? up : !up) : null;
    const pct = prev ? Math.round(Math.abs(x.delta) / Math.abs(prev) * 100) : null;
    void cur;
    return `<span class="cmp ${good === null ? '' : good ? 'lv-good' : 'lv-warn'}">${up ? '+' : '−'}${esc(fv(m, Math.abs(x.delta)))}${pct != null ? ` (${pct} %)` : ''} zum Vorzeitraum${good === null ? '' : good ? ', besser' : ', schlechter'}</span>`;
  }

  function card(x) {
    const m = x.meta; const val = x.agg === 'sum' ? x.stats.sum : x.stats.avg;
    const b = x.baseline;
    return `<section class="card in16" id="bt-${esc(x.key)}"><div class="card-head"><div class="card-title">${esc(m.n)}</div><a class="small" href="#/koerper/m/${esc(x.key)}">Details</a></div>
      <div class="h-num">${esc(fv(m, val))}<small>${x.agg === 'sum' ? ' gesamt' : ' Ø'}</small></div>${cmpText(x)}
      <p class="small secondary" style="margin:6px 0 0">${b && b.low != null ? `Dein Normalbereich: ${esc(fv(m, b.low))} bis ${esc(fv(m, b.high))} (aus ${b.n} Tagen, grünes Band)` : 'Normalbereich: noch zu wenige Tage'} · ${x.stats.n} von ${x.days.length} Tagen mit Wert${x.source && x.source.length ? ' · Quelle: ' + esc(x.source.join(', ')) : ''}</p>
      <div id="btc-${esc(x.key)}"></div>
      <div class="row" style="justify-content:flex-end;margin-top:6px"><button class="pill sm" type="button" data-btcsv="${esc(x.key)}">${ico('download', 'sm')}CSV</button></div></section>`;
  }

  async function renderTheme(theme) {
    const range = state.bodyRange || 'monat';
    $app.innerHTML = head('Körper', '#/koerper/' + theme) + D.ui.skeleton([220, 220, 220]);
    let d; try { d = await api('body_theme', { params: { theme, range } }); } catch (e) { $app.innerHTML = topbar() + D.ui.error(e.message); return; }
    const have = d.metrics.filter((x) => x.stats.n);
    const none = d.metrics.filter((x) => !x.stats.n);
    const x0 = d.metrics[0];
    $app.innerHTML = `${head(d.title, '#/koerper/' + theme, d.intro)}
      <div class="chipsrow" role="group" aria-label="Zeitraum">${RANGES.map(([k, l]) => `<button type="button" data-br="${k}" aria-pressed="${range === k}">${l}</button>`).join('')}</div>
      ${x0 ? `<p class="small secondary" style="margin:6px 0 0">${esc(dtxt(x0.from, { day: 'numeric', month: 'short', year: 'numeric' }))} – ${esc(dtxt(x0.to, { day: 'numeric', month: 'short', year: 'numeric' }))} · Vergleich mit ${esc(dtxt(x0.prev.from))} – ${esc(dtxt(x0.prev.to))}</p>` : ''}
      ${have.length ? `<div class="ktiles" style="margin-top:12px">${have.map((x) => `<a class="ktile" href="#bt-${esc(x.key)}" data-jump="${esc(x.key)}"><span class="eyebrow">${esc(x.meta.n)}</span><div class="h-num">${esc(fv(x.meta, x.agg === 'sum' ? x.stats.sum : x.stats.avg))}</div>${cmpText(x)}</a>`).join('')}</div>` : ''}
      ${have.map(card).join('')}
      ${none.length ? `<section class="card in16"><div class="card-title" style="margin-bottom:6px">Keine Daten im Zeitraum</div><p class="small secondary" style="margin:0">${none.map((x) => esc(x.meta.n)).join(', ')}: keine Daten.</p></section>` : ''}
      <div class="row" style="gap:8px;flex-wrap:wrap">${d.links.map(([h, l]) => `<a class="btn ghost" href="${esc(h)}">${esc(l)}</a>`).join('')}</div>
      <p class="small muted">Tippe auf einen Punkt im Diagramm, um den Tag mit allen Werten zu öffnen.</p>`;
    $app.querySelectorAll('[data-br]').forEach((b) => b.addEventListener('click', () => { state.bodyRange = b.dataset.br; renderTheme(theme); }));
    $app.querySelectorAll('[data-jump]').forEach((a) => a.addEventListener('click', (e) => { e.preventDefault(); const el = document.getElementById('bt-' + a.dataset.jump); if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' }); }));
    const c = D.C();
    have.forEach((x) => {
      const el = document.getElementById('btc-' + x.key); if (!el || !D.explore) return;
      const b = x.baseline;
      D.explore.xchart(el, { labels: x.days.map((dd) => dtxt(dd)), fullLabels: x.days.map((dd) => dtxt(dd, { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' })),
        sets: [{ label: x.meta.n, data: x.series, color: c.s1 || '#555', type: x.meta.chart === 'bar' ? 'bar' : 'line', fmt: (v) => fv(x.meta, v) }],
        band: b && b.low != null ? { low: x.days.map(() => b.low), high: x.days.map(() => b.high) } : null,
        aria: `${x.meta.n} im Zeitraum`, onPick: (i) => { location.hash = '#/koerper/tag/' + x.days[i]; } });
    });
    $app.querySelectorAll('[data-btcsv]').forEach((b) => b.addEventListener('click', () => {
      const x = d.metrics.find((m) => m.key === b.dataset.btcsv);
      csv([['Tag', x.meta.n + (x.meta.u ? ' (' + x.meta.u + ')' : '')], ...x.days.map((dd, i) => [dd, x.series[i]])], `${x.key}-${x.from}-${x.to}.csv`);
    }));
    state.onRefresh = () => renderTheme(theme);
  }

  /** Zusammenhänge & Muster: zwei Ansichten mit Umschalter */
  function patternsSeg(view) {
    return `<div class="seg16" role="tablist"><a role="tab" href="#/koerper/zusammenhaenge" aria-selected="${view === 'z'}">Zusammenhänge</a><a role="tab" href="#/koerper/muster" aria-selected="${view === 'm'}">Muster</a></div>`;
  }
  function withSeg(p, view) {
    Promise.resolve(p).then(() => {
      if ($app.querySelector('.seg16')) return;
      const nav = $app.querySelector('.subnav');
      if (nav) nav.insertAdjacentHTML('afterend', patternsSeg(view));
    });
  }

  D.body16 = { renderTheme, withSeg, THEMES: ['training', 'erholung', 'lernen', 'schlaf', 'verlauf'] };
})();
