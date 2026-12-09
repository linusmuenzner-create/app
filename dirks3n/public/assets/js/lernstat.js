/* dirks3n – Lern-Statistik (Phase 7b): Übersicht, Leistungsverlauf, Radar, Heatmap, Simulationen,
 * Karteikarten, Prognose, Lernzeit, Fehleranalyse. Diagramme mit dem lokalen Chart.js.
 */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, api, post, ico, topbar, subnav, dayLabel, toast, spin } = D;
  const SUB_COL = { mng: '--f-strat', qfp: '--f-mathe', fl: '--f-fl', tv: '--f-bio', dt: '--f-physik', aps: '--f-chemie' };
  const SUB_NAME = { mng: 'MedNat', qfp: 'Quanti', fl: 'FL', tv: 'TV', dt: 'DiaTab', aps: 'AP' };
  const WDS = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];

  async function learnStats() {
    $app.innerHTML = topbar() + subnav(D.LEARN_NAV, '#/lernen/statistik') + '<div class="skeleton" style="height:120px"></div><div class="skeleton"></div>';
    const d = await api('tms_stats');
    const o = d.overview; const f = d.forecast; const c = d.cards;
    const pagesRead = o.pages.reduce((a, b) => a + b.read, 0); const pagesAll = o.pages.reduce((a, b) => a + b.pages, 0);
    const col = (v) => D.css(v);
    const cc = D.C();
    $app.innerHTML = `${topbar()}${subnav(D.LEARN_NAV, '#/lernen/statistik')}
      <header class="header"><div><div class="eyebrow">noch ${o.days_left} Tage · ${esc(dayLabel(o.test_date, { day: 'numeric', month: 'long' }))}</div><h1>Statistik<span class="accent">.</span></h1></div></header>
      <div class="l-stats" style="margin:0 0 12px"><div class="l-stat" style="background:var(--surface-1)"><b>${Math.round(o.done_min / 6) / 10} h</b><span>gelernt</span></div>
        <div class="l-stat" style="background:var(--surface-1)"><b>${pagesRead}</b><span>von ${pagesAll} Seiten</span></div>
        <div class="l-stat" style="background:var(--surface-1)"><b>${c.learned}</b><span>Karten sicher</span></div></div>
      <section class="card"><div class="card-head"><div class="card-title">${ico('target', 'sm')}Prognose</div><span class="ampel ${esc(f.status)}"></span></div>
        <div class="pt-big"><b>${f.points}</b><span>von ${f.total} (Bereich ${f.low}–${f.high}) · Ziel ${f.target}</span></div>
        <div class="pt-scale"><i class="band" style="left:${f.low / f.total * 100}%;width:${(f.high - f.low) / f.total * 100}%"></i><i class="mid" style="left:${f.points / f.total * 100}%"></i><i class="goal" style="left:${f.target / f.total * 100}%"></i></div>
        <p class="small muted" style="margin:0">Schätzung, kein echter Prozentrang.</p></section>
      <section class="card"><div class="card-title" style="margin-bottom:6px">${ico('chart', 'sm')}Leistungsverlauf</div>
        ${d.history.length ? '<div style="height:200px"><canvas id="hist"></canvas></div>' : '<p class="small muted" style="margin:0">Kommt nach den ersten Simulationen und Tests.</p>'}</section>
      <section class="card"><div class="card-title" style="margin-bottom:6px">${ico('spark', 'sm')}Untertests: Start und jetzt</div><div style="height:260px"><canvas id="radar"></canvas></div>
        <div class="pt-legend"><span><i style="background:${cc.muted}"></i>Einstufung</span><span><i style="background:${col('--c-learn')}"></i>jetzt</span></div></section>
      <section class="card"><div class="card-title" style="margin-bottom:6px">${ico('book', 'sm')}Nat-Kapitel (Heatmap)</div>
        <div class="heat">${d.heatmap.map((h) => `<a class="${esc(h.ampel)}" href="#/lernen/karten/lernen?chapter=${encodeURIComponent(h.key)}" title="${esc(h.title)}"><b>${esc(h.book.slice(0, 1).toUpperCase())}${esc(h.chapter)}</b>${h.pct != null ? h.pct + ' %' : '–'}</a>`).join('')}</div>
        <p class="small muted" style="margin:8px 0 0">B = Bio, C = Chemie, P = Physik, M = Mathe. Antippen = dieses Kapitel lernen.</p></section>
      <section class="card"><div class="card-title" style="margin-bottom:6px">${ico('timer', 'sm')}Simulationen</div>
        ${d.sims.map((s) => `<div class="unit-row"><span class="ampel" style="background:var(${SUB_COL[s.key]})"></span><span class="grow"><b>${esc(s.short)}</b><div class="small secondary">${s.n ? `${s.n}× · zuletzt ${esc(dayLabel(s.last, { day: 'numeric', month: 'numeric' }))}` : 'noch keine'}</div></span>
          ${s.n ? `<span class="pg small">Best ${s.best} % · Ø3 ${s.avg3} %${s.trend != null ? ` · ${s.trend >= 0 ? '+' : ''}${s.trend}` : ''}</span>` : ''}</div>`).join('')}</section>
      <section class="card"><div class="card-head"><div class="card-title">${ico('list', 'sm')}Karteikarten</div><span class="tag">${c.retention != null ? c.retention + ' % gewusst' : '–'}</span></div>
        <div style="height:130px"><canvas id="cardsCh"></canvas></div>
        <p class="small muted" style="margin:6px 0 0">${c.cards} Karten · ${c.due} fällig · ${c.difficult} schwierig · ${c.reviews_30} Wiederholungen in 30 Tagen</p></section>
      <section class="card"><div class="card-title" style="margin-bottom:6px">${ico('clock', 'sm')}Wann lernst du?</div>
        <div style="height:140px"><canvas id="hours"></canvas></div><div style="height:120px;margin-top:10px"><canvas id="wds"></canvas></div>
        ${Object.keys(d.time.sim_by_daytime).length ? `<p class="small" style="margin:8px 0 0">Simulationen nach Tageszeit: ${Object.entries(d.time.sim_by_daytime).map(([k, v]) => `${esc(k)} ${v} %`).join(' · ')}</p>` : ''}</section>
      <section class="card"><div class="card-title" style="margin-bottom:6px">${ico('warn', 'sm')}Fehleranalyse</div>
        ${Object.keys(d.errors.causes).length ? `<div class="chips">${Object.entries(d.errors.causes).map(([k, n]) => `<span class="chip"><b>${n}</b> ${esc(k)}</span>`).join('')}</div>` : ''}
        ${d.errors.chapters.length ? d.errors.chapters.map((e) => `<div class="unit-row"><span class="grow"><b>${esc(e.label)}</b><div class="small secondary">${e.wrong} von ${e.n} falsch (30 Tage)</div></span>
          <button class="btn sm ghost" data-practice="${esc(e.book)}|${esc(e.chapter)}">${ico('play', 'sm')}jetzt üben</button></div>`).join('') : '<p class="small muted" style="margin:6px 0 0">Noch keine falschen Antworten aus Fragen.</p>'}
        ${Object.keys(d.errors.sim_wrong).length ? `<p class="small" style="margin:8px 0 0">Falsche Simulationsaufgaben (30 Tage): ${Object.entries(d.errors.sim_wrong).map(([k, n]) => `${esc(SUB_NAME[k] || k)} ${n}`).join(' · ')}</p>` : ''}</section>`;

    const base = D.baseOptions();
    if (d.history.length) {
      const types = [...new Set(d.history.map((h) => h.type))];
      const labels = [...new Set(d.history.map((h) => h.day))].sort();
      const color = (t) => (t === 'zwischentest' ? col('--c-learn') : t === 'boss' ? col('--f-mathe') : col(SUB_COL[t.replace('sim_', '')] || '--f-strat'));
      const name = (t) => (t === 'zwischentest' ? 'Zwischentest' : t === 'boss' ? 'Boss' : SUB_NAME[t.replace('sim_', '')] || t);
      D.chart(document.getElementById('hist'), { type: 'line', data: { labels: labels.map((l) => dayLabel(l, { day: 'numeric', month: 'numeric' })),
        datasets: types.map((t) => ({ label: name(t), data: labels.map((l) => { const h = d.history.filter((x) => x.type === t && x.day === l); return h.length ? h[h.length - 1].pct : null; }),
          borderColor: color(t), backgroundColor: color(t), spanGaps: true, tension: 0.3, pointRadius: 3 })) },
        options: { ...base, plugins: { ...base.plugins, legend: { display: true, position: 'bottom', labels: { boxWidth: 10, color: cc.text } } }, scales: { ...base.scales, y: { ...base.scales.y, min: 0, max: 100 } } } });
    }
    D.chart(document.getElementById('radar'), { type: 'radar', data: { labels: d.radar.map((r) => r.short), datasets: [
      { label: 'Einstufung', data: d.radar.map((r) => r.start), borderColor: cc.muted, backgroundColor: D.alpha(cc.muted.startsWith('#') ? cc.muted : '#888888', 0.12), pointRadius: 2 },
      { label: 'jetzt', data: d.radar.map((r) => r.now), borderColor: col('--c-learn'), backgroundColor: D.alpha(col('--c-learn'), 0.22), pointRadius: 3 }] },
      options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { r: { min: 0, max: 100, ticks: { display: false, stepSize: 25 }, grid: { color: cc.grid }, angleLines: { color: cc.grid }, pointLabels: { color: cc.text, font: { size: 12 } } } } } });
    D.chart(document.getElementById('cardsCh'), { type: 'bar', data: { labels: c.per_day.map((p) => dayLabel(p.day, { weekday: 'short' })), datasets: [{ data: c.per_day.map((p) => p.n), backgroundColor: col('--c-learn'), borderRadius: 4 }] }, options: base });
    D.chart(document.getElementById('hours'), { type: 'bar', data: { labels: d.time.by_hour.map((_, h) => h), datasets: [{ data: d.time.by_hour, backgroundColor: col('--c-learn'), borderRadius: 3 }] },
      options: { ...base, scales: { ...base.scales, x: { ...base.scales.x, ticks: { ...base.scales.x.ticks, maxTicksLimit: 8 } } } } });
    D.chart(document.getElementById('wds'), { type: 'bar', data: { labels: WDS, datasets: [{ data: d.time.by_weekday, backgroundColor: col('--f-physik'), borderRadius: 4 }] }, options: base });
    $app.querySelectorAll('[data-practice]').forEach((b) => b.addEventListener('click', async () => {
      const [book, chapter] = b.dataset.practice.split('|'); const done = spin(b, '');
      try { const q = await post('tms_quiz_start', { kind: 'uebung', n: 10, book, chapter }); location.hash = '#/lernen/test/' + q.id; } catch (e) { toast(e.message, 6000); done(); }
    }));
  }
  D.learnStats = learnStats;
})();
