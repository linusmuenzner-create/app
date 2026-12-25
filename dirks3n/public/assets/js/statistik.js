/* dirks3n – Statistik: Zeiträume, Vergleiche, Bestwerte, Auffälligkeiten, Zusammenhänge, Tagesdetails */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, fmt, hm, parseDay, isoDay, addDays, today, dayLabel, signed, ico, topbar, C, alpha, TYPE_ICON, srcLabel, sheet, closeSheet, scoreBadge } = D;
  const RANGES = [[7, 'Woche'], [30, 'Monat'], [90, '3 Mon.'], [365, 'Jahr'], [0, 'Eigener']];

  const shortLabel = (day) => parseDay(day).toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric' });
  const hasData = (arr) => Array.isArray(arr) && arr.some((v) => v !== null && v !== undefined);
  const avgOf = (arr) => { const v = (arr || []).filter((x) => x != null); return v.length ? v.reduce((a, b) => a + b, 0) / v.length : null; };
  const rolling = (arr, n) => arr.map((_, i) => avgOf(arr.slice(Math.max(0, i - n + 1), i + 1)));

  const SECTIONS = [['ueberblick', 'Überblick'], ['koerper', 'Körper'], ['training', 'Training'], ['lernen', 'Lernen'], ['ernaehrung', 'Ernährung']];
  const CARD_SEC = { readiness: 'koerper', sleep: 'koerper', hrv: 'koerper', rhr: 'koerper', hr: 'koerper', steps: 'koerper', kcal: 'koerper', spo2: 'koerper', resp: 'koerper', temp: 'koerper', vo2: 'koerper', weight: 'koerper',
    load: 'training', tmin: 'training', run: 'training', yoga: 'training' };

  async function renderStats(args) {
    // Update 14: Statistik ist Teil von „Körper“. Die Körper-Diagramme stecken jetzt in „Alle Werte“ (je Datenart mit Detailseite).
    if (Array.isArray(args) && args[0] === 'koerper') { location.replace('#/koerper/werte'); return; }
    if (Array.isArray(args)) state.statsTab = SECTIONS.some(([k]) => k === args[0]) ? args[0] : 'ueberblick';
    const tab = state.statsTab || 'ueberblick';
    const custom = state.range === 0 && state.customRange;
    $app.innerHTML = `${topbar()}
      <header class="header fade-in"><div><div class="eyebrow" id="rangeLabel">&nbsp;</div><h1>${tab === 'ueberblick' ? 'Verlauf' : esc((SECTIONS.find(([k]) => k === tab) || [, 'Verlauf'])[1])}<span class="accent">.</span></h1></div></header>
      ${D.subnav(D.BODY_NAV, tab === 'ueberblick' ? '#/statistik' : '#/statistik/' + tab)}
      <div class="segment" role="group" aria-label="Zeitraum">${RANGES.map(([n, l]) => `<button data-range="${n}" aria-pressed="${(state.range ?? 30) === n}">${l}</button>`).join('')}</div>
      <div id="statsBody"><div class="skeleton"></div><div class="skeleton"></div></div>`;
    const on = $app.querySelector('.subnav a.on'); if (on && on.scrollIntoView) on.scrollIntoView({ inline: 'center', block: 'nearest' });
    $app.querySelectorAll('[data-range]').forEach((b) => b.addEventListener('click', () => {
      const n = Number(b.dataset.range);
      if (n === 0) return customSheet();
      state.range = n; state.customRange = null; renderStats();
    }));
    let s;
    try { s = await D.api('stats', { params: custom ? { start: custom[0], end: custom[1] } : { range: state.range || 30 } }); }
    catch (e) { document.getElementById('statsBody').innerHTML = `<div class="card">${esc(e.message)}</div>`; return; }
    D.destroyCharts();
    document.getElementById('rangeLabel').textContent = `${dayLabel(s.start, { day: 'numeric', month: 'short' })} – ${dayLabel(s.end, { day: 'numeric', month: 'short', year: 'numeric' })}`;
    const c = C();
    const weekly = s.range > 90;
    const g = weekly ? groupWeekly(s) : { labels: s.days.map(shortLabel), series: s.series, days: s.days };
    const ov = s.overview || { tiles: [], targets: [], daily: [], insights: [], study: {}, food: {} };

    const cards = [
      { id: 'readiness', title: 'Bereitschaft', icon: 'gauge', unit: '/100', metric: 'readiness', type: 'line', dec: 0, hib: true, sumCustom: avgOf(s.series.readiness) },
      { id: 'sleep', title: 'Schlaf', icon: 'moon', unit: 'h', metric: 'sleep_min', type: 'sleep', dec: 1, scale: 1 / 60, hib: true },
      { id: 'hrv', title: 'HRV', icon: 'wave', unit: 'ms', metric: 'hrv', type: 'line', dec: 0, hib: true },
      { id: 'rhr', title: 'Ruhepuls', icon: 'heart', unit: 'bpm', metric: 'resting_hr', type: 'line', dec: 0, hib: false },
      { id: 'hr', title: 'Herzfrequenz', icon: 'pulse', unit: 'bpm', metric: 'hr_avg', type: 'hr', dec: 0, hib: null },
      { id: 'steps', title: 'Schritte', icon: 'steps', unit: '/Tag', metric: 'steps', type: 'bar', dec: 0, hib: true },
      { id: 'kcal', title: 'Kalorienverbrauch', icon: 'flame', unit: 'kcal/Tag', metric: 'active_kcal', type: 'kcal', dec: 0, hib: true },
      { id: 'load', title: 'Trainingsbelastung', icon: 'timer', unit: '/Tag', metric: 'training_load', type: 'bar', dec: 0, hib: null, zeroFill: true },
      { id: 'tmin', title: 'Trainingsminuten', icon: 'dumbbell', unit: 'min/Tag', metric: 'training_min', type: 'bar', dec: 0, hib: null, zeroFill: true },
      { id: 'run', title: 'Laufkilometer', icon: 'run', unit: 'km', metric: 'run_km', type: 'bar', dec: 1, hib: null, zeroFill: true, total: true },
      { id: 'yoga', title: 'Mobility / Yoga', icon: 'lotus', unit: 'min', metric: 'yoga_min', type: 'bar', dec: 0, hib: true, zeroFill: true, total: true },
      { id: 'spo2', title: 'Sauerstoffsättigung', icon: 'drop', unit: '%', metric: 'spo2', type: 'line', dec: 1, hib: true },
      { id: 'resp', title: 'Atemfrequenz (Schlaf)', icon: 'lungs', unit: '/min', metric: 'resp_rate', type: 'line', dec: 1, hib: null },
      { id: 'temp', title: 'Hauttemperatur (Abw.)', icon: 'thermo', unit: '°C', metric: 'skin_temp', type: 'line', dec: 2, hib: null },
      { id: 'vo2', title: 'VO₂max (Cardio-Fitness)', icon: 'gauge', unit: 'ml/kg/min', metric: 'vo2max', type: 'line', dec: 1, hib: true },
      { id: 'weight', title: 'Gewicht', icon: 'scale', unit: 'kg', metric: 'weight', type: 'line', dec: 1, hib: null },
    ].filter((cd) => CARD_SEC[cd.id] === tab);

    const body = document.getElementById('statsBody');
    let html = '';
    if (tab === 'ueberblick') html = overviewHtml(s, ov);
    else if (tab === 'lernen') html = tilesHtml(ov, 'lernen') + studyHtml(ov);
    else if (tab === 'ernaehrung') html = tilesHtml(ov, 'ernaehrung') + foodHtml(ov);
    else {
      html = tilesHtml(ov, tab) + cards.filter((cd) => hasData(g.series[cd.metric]) || ['readiness', 'sleep', 'hrv', 'rhr', 'steps', 'tmin'].includes(cd.id)).map((cd) => cardHtml(cd, s, g, c)).join('');
      html += tab === 'koerper' ? correlations(s) : workoutList(s);
    }
    body.innerHTML = html;

    if (tab === 'lernen') drawStudy(ov);
    if (tab === 'ernaehrung') drawFood(ov);
    cards.forEach((cd) => { if (hasData(g.series[cd.metric])) drawChart(cd, g, weekly); });
    body.querySelectorAll('[data-w]').forEach((el) => el.addEventListener('click', () => { location.hash = '#/training/w/' + el.dataset.w; }));
    body.querySelectorAll('[data-day]').forEach((el) => el.addEventListener('click', () => { location.hash = '#/tag/' + el.dataset.day; }));
    body.querySelectorAll('[data-sec]').forEach((el) => el.addEventListener('click', () => { location.hash = '#/statistik/' + el.dataset.sec; }));
  }

  // ------------------------------------------------------------------ Überblick
  const SEC_COLOR = { koerper: '--c-stats', training: '--c-train', lernen: '--c-learn', ernaehrung: '--c-food' };
  const tileVal = (t, v) => (v == null ? '–' : (t.fmt === 'hm' ? hm(v) : fmt(v, t.dec ?? 0)));
  function delta(t) {
    if (t.v == null || t.p == null || (t.p === 0 && t.v === 0)) return '<span class="ov-d muted">kein Vergleich</span>';
    const d = t.v - t.p;
    if (Math.abs(d) < (t.fmt === 'hm' ? 1 : Math.pow(10, -(t.dec ?? 0)))) return '<span class="ov-d muted">wie davor</span>';
    const cls = t.hib == null ? '' : ((d > 0) === t.hib ? 'up' : 'down');
    return `<span class="ov-d ${cls}">${d > 0 ? '+' : '−'}${t.fmt === 'hm' ? hm(Math.abs(d)) : fmt(Math.abs(d), t.dec ?? 0)} vs. davor</span>`;
  }
  function tilesHtml(ov, sec) {
    const list = ov.tiles.filter((t) => !sec || t.sec === sec);
    if (!list.length) return '';
    return `<div class="ov-tiles fade-in">${list.map((t, i) => `<button class="ov-tile" ${!sec ? `data-sec="${t.sec}"` : ''} style="animation-delay:${i * 35}ms;--tc:var(${SEC_COLOR[t.sec] || '--area'})">
      <span class="ov-l">${ico(t.icon, 'sm')}${esc(t.label)}</span><b class="num">${tileVal(t, t.v)}</b><span class="ov-u">${esc(t.unit)}</span>${delta(t)}</button>`).join('')}</div>`;
  }
  function daySummary(ov) {
    const d = ov.daily[ov.daily.length - 1];
    if (!d) return '';
    const isToday = d.day === today();
    const bits = [
      ['Bereitschaft', d.readiness != null ? d.readiness : '–'],
      ['Schlaf', d.sleep != null ? hm(d.sleep) + ' h' : '–'],
      ['Training', d.train ? d.train + ' min' : '–'],
      ['Mobility', d.mob ? d.mob + ' min' : '–'],
      ['Lernen', d.study ? d.study + ' min' : '–'],
      ['Essen (kcal)', d.kcal != null ? fmt(d.kcal) : '–'],
    ];
    return `<section class="card fade-in tap ov-sum" data-day="${d.day}"><div class="card-head"><div class="card-title">${ico('calendar', 'sm')}${isToday ? 'Heute' : esc(dayLabel(d.day, { weekday: 'long', day: 'numeric', month: 'short' }))} auf einen Blick</div><span class="tag">Details ${ico('next', 'sm')}</span></div>
      <div class="mini-grid">${bits.map(([l, v]) => `<div><b>${esc(String(v))}</b><span>${l}</span></div>`).join('')}</div></section>`;
  }
  function targetsHtml(ov) {
    if (!ov.targets.length) return '';
    return `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('target', 'sm')}Ziele im Zeitraum</div><a class="tag" href="#/training/woche">Ziele ändern</a></div>
      ${ov.targets.map((t) => { const pct = Math.min(100, Math.round((t.done / Math.max(1, t.goal)) * 100));
        return `<div class="ov-goal"><div class="ov-goal-top"><span>${esc(t.label)}</span><b class="num">${fmt(t.done)} / ${fmt(t.goal)}${t.unit ? ' ' + esc(t.unit) : ''}</b></div><div class="pbar ${pct >= 100 ? 'ok' : ''}"><i style="width:${pct}%"></i></div></div>`; }).join('')}
      <p class="small muted" style="margin:10px 0 0">Wochenziele auf den gewählten Zeitraum hochgerechnet.</p></section>`;
  }
  function heatHtml(ov) {
    if (!ov.daily.length || ov.daily.length > 92) return '';
    const max = Math.max(60, ...ov.daily.map((d) => d.train + d.mob + d.study));
    const first = parseDay(ov.daily[0].day);
    const pad = (first.getDay() + 6) % 7;
    const cells = Array(pad).fill('<span class="hm-cell empty"></span>').concat(ov.daily.map((d) => {
      const v = d.train + d.mob + d.study;
      const lvl = v === 0 ? 0 : Math.min(4, 1 + Math.floor((v / max) * 4));
      return `<button class="hm-cell l${lvl}" data-day="${d.day}" title="${esc(dayLabel(d.day, { day: 'numeric', month: 'short' }))}: ${v} min" aria-label="${esc(dayLabel(d.day, { day: 'numeric', month: 'long' }))}, ${d.train} min Training, ${d.mob} min Mobility, ${d.study} min Lernen">${parseDay(d.day).getDate()}</button>`;
    }));
    return `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('calendar', 'sm')}Aktive Tage</div><span class="tag">Tag antippen</span></div>
      <div class="hm-wd">${['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'].map((w) => `<span>${w}</span>`).join('')}</div>
      <div class="hm-grid">${cells.join('')}</div>
      <div class="legend"><span class="muted">Training + Mobility + Lernen:</span><span><i class="hm-cell l0"></i>nichts</span><span><i class="hm-cell l2"></i>etwas</span><span><i class="hm-cell l4"></i>viel</span></div></section>`;
  }
  function ovInsights(ov) {
    if (!ov.insights.length) return '';
    return `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('spark', 'sm')}Erkenntnisse</div></div><ul class="list">
      ${ov.insights.map((x) => `<li ${x.day ? `class="tap" data-day="${x.day}"` : (['koerper', 'training', 'lernen', 'ernaehrung'].includes(x.sec) ? `class="tap" data-sec="${x.sec}"` : '')}>
        <span class="badge-ico" style="color:${x.good === false ? 'var(--warning)' : (x.good ? 'var(--good)' : 'var(--text-secondary)')}">${ico(x.good === false ? 'warn' : 'check', 'sm')}</span><span class="grow">${esc(x.text)}</span></li>`).join('')}</ul></section>`;
  }
  function overviewHtml(s, ov) {
    return daySummary(ov) + tilesHtml(ov, null) + ovInsights(ov) + targetsHtml(ov) + heatHtml(ov) + insights(s);
  }

  // ------------------------------------------------------------------ Lernen
  function studyHtml(ov) {
    if (!ov.study.available) return '<section class="card"><div class="empty">Lernen ist noch nicht eingerichtet</div></section>';
    const subs = ov.study.subtests || [];
    const max = Math.max(1, ...subs.map((x) => x.minutes));
    return `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('book', 'sm')}Lernzeit pro Tag</div><span class="tag">${hm(ov.study.minutes)} h</span></div>
        ${ov.study.minutes > 0 ? '<div class="chart-box"><canvas id="ch-study" role="img" aria-label="Lernzeit pro Tag"></canvas></div><div class="legend"><span class="muted">Balken antippen → Tagesdetails</span></div>' : '<div class="empty">In diesem Zeitraum noch nichts gelernt</div>'}</section>
      ${subs.length ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('list', 'sm')}Nach Untertest</div></div>
        ${subs.map((x) => `<div class="ov-goal"><div class="ov-goal-top"><span>${esc(x.label)}</span><b class="num">${hm(x.minutes)} h</b></div><div class="pbar"><i style="width:${Math.round((x.minutes / max) * 100)}%"></i></div></div>`).join('')}</section>` : ''}
      <a class="btn block" href="#/lernen">${ico('book', 'sm')}Zum Lernbereich</a>`;
  }
  function drawStudy(ov) {
    const el = document.getElementById('ch-study'); if (!el) return;
    const c = C(); const o = D.baseOptions();
    o.onClick = (evt, els, ch) => { const p = ch.getElementsAtEventForMode(evt, 'index', { intersect: false }, false); if (p.length) location.hash = '#/tag/' + ov.daily[p[0].index].day; };
    o.plugins.tooltip.callbacks = { label: (ctx) => `${ctx.parsed.y} min` };
    D.chart(el, { type: 'bar', data: { labels: ov.daily.map((d) => shortLabel(d.day)), datasets: [{ data: ov.daily.map((d) => d.study), backgroundColor: c.learn, borderRadius: 5, maxBarThickness: 18 }] }, options: o });
  }

  // ------------------------------------------------------------------ Ernährung
  function foodHtml(ov) {
    if (!ov.food.available) return '<section class="card"><div class="empty">Ernährung ist noch nicht eingerichtet</div></section>';
    if (!ov.food.logged) return `<section class="card fade-in"><div class="empty">In diesem Zeitraum nichts erfasst</div><a class="btn block primary" href="#/essen">${ico('bowl', 'sm')}Essen eintragen</a></section>`;
    const t = ov.food.targets;
    return `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('bowl', 'sm')}Kalorien pro Tag</div><span class="tag">Ziel ${fmt(t.kcal)}</span></div><div class="chart-box"><canvas id="ch-fk" role="img" aria-label="Kalorien pro Tag"></canvas></div></section>
      <section class="card fade-in"><div class="card-head"><div class="card-title">${ico('bowl', 'sm')}Eiweiß pro Tag</div><span class="tag">Ziel ${fmt(t.protein)} g</span></div><div class="chart-box"><canvas id="ch-fp" role="img" aria-label="Eiweiß pro Tag"></canvas></div>
        <p class="small muted" style="margin:8px 0 0">${ov.food.logged} Tage erfasst. Leere Tage = nichts eingetragen (nicht 0 gegessen).</p></section>
      <a class="btn block" href="#/essen">${ico('bowl', 'sm')}Zum Essen-Tagebuch</a>`;
  }
  function drawFood(ov) {
    const c = C(); const t = ov.food.targets; if (!t) return;
    const labels = ov.daily.map((d) => shortLabel(d.day));
    const mk = (id, key, goal, col, unit) => {
      const el = document.getElementById(id); if (!el) return;
      const o = D.baseOptions();
      o.onClick = (evt, els, ch) => { const p = ch.getElementsAtEventForMode(evt, 'index', { intersect: false }, false); if (p.length) location.hash = '#/tag/' + ov.daily[p[0].index].day; };
      o.plugins.tooltip.filter = (it) => it.datasetIndex === 0;
      o.plugins.tooltip.callbacks = { label: (ctx) => `${fmt(ctx.parsed.y)} ${unit} (Ziel ${fmt(goal)})` };
      D.chart(el, { type: 'bar', data: { labels, datasets: [
        { data: ov.daily.map((d) => d[key]), backgroundColor: key === 'kcal' ? col : ov.daily.map((d) => (d[key] != null && d[key] >= goal * 0.9 ? col : alpha(col, 0.45))), borderRadius: 5, maxBarThickness: 18, order: 2 },
        { type: 'line', data: ov.daily.map(() => goal), borderColor: c.s4, borderDash: [5, 4], borderWidth: 1.5, pointRadius: 0, order: 1 }] }, options: o });
    };
    mk('ch-fk', 'kcal', t.kcal, c.food, 'kcal');
    mk('ch-fp', 'protein', t.protein, c.train, 'g');
  }

  function cardHtml(cd, s, g, c) {
    const sm = s.summary[cd.metric] || { avg: cd.sumCustom ?? null, prev_avg: null };
    let avg = cd.total ? sm.sum : sm.avg;
    let prev = cd.total ? null : sm.prev_avg;
    if (cd.type === 'kcal' && s.summary.basal_kcal.avg != null) {
      avg = (avg || 0) + s.summary.basal_kcal.avg;
      prev = prev != null && s.summary.basal_kcal.prev_avg != null ? prev + s.summary.basal_kcal.prev_avg : null;
    }
    const scale = cd.scale || 1;
    const mm = sm.min != null && !cd.total ? `<div class="stat-line"><span>min <b>${cd.type === 'sleep' ? hm(sm.min) : fmt(sm.min * scale, cd.dec)}</b> ${sm.min_day ? `(${esc(shortLabel(sm.min_day))})` : ''}</span><span>max <b>${cd.type === 'sleep' ? hm(sm.max) : fmt(sm.max * scale, cd.dec)}</b> ${sm.max_day ? `(${esc(shortLabel(sm.max_day))})` : ''}</span><span>${sm.count} Tage</span></div>` : '';
    return `<section class="card fade-in">
      <div class="chart-head">
        <div><div class="card-title">${ico(cd.icon, 'sm')}${esc(cd.title)}</div>
          <div class="big">${avg != null ? (cd.type === 'sleep' ? hm(avg) : fmt(avg * scale, cd.dec)) : '–'}<small>${esc(cd.unit)} ${cd.total ? 'gesamt' : 'Ø'}</small></div></div>
        <div class="trend">${trendText(avg, prev, cd.hib, scale, cd.dec)}</div>
      </div>
      ${hasData(g.series[cd.metric]) ? `<div class="chart-box"><canvas id="ch-${cd.id}" aria-label="${esc(cd.title)} Diagramm" role="img"></canvas></div>${legendFor(cd, c)}${mm}${tableFor(cd, g)}` : '<div class="empty">Noch keine Daten in diesem Zeitraum</div>'}
    </section>`;
  }

  function customSheet() {
    const cur = state.customRange || [addDays(today(), -29), today()];
    sheet(`<h2>Eigener Zeitraum</h2><form id="cr"><div class="row"><label class="field"><span>Von</span><input type="date" name="a" value="${cur[0]}" required></label><label class="field"><span>Bis</span><input type="date" name="b" value="${cur[1]}" max="${today()}" required></label></div>
      <button class="btn primary block">Anzeigen</button></form>`, (el) => {
      el.querySelector('#cr').addEventListener('submit', (e) => { e.preventDefault(); const fd = new FormData(e.target); state.range = 0; state.customRange = [fd.get('a'), fd.get('b')]; closeSheet(); renderStats(); });
    });
  }

  function insights(s) {
    const best = s.bests || [];
    const an = s.anomalies || [];
    let html = '';
    if (an.length) {
      html += `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('warn', 'sm')}Auffällig (letzte 14 Tage)</div></div><ul class="list">
        ${an.slice(0, 6).map((a) => `<li class="tap" data-day="${a.day}"><span class="badge-ico" style="color:${a.good === false ? 'var(--warning)' : (a.good ? 'var(--good)' : 'var(--text-secondary)')}">${ico(a.z > 0 ? 'up' : 'down', 'sm')}</span>
          <span class="grow"><b>${esc(a.label)}: ${fmt(a.value, 1)} ${esc(a.unit)}</b><div class="small muted">${esc(dayLabel(a.day, { weekday: 'short', day: 'numeric', month: 'short' }))} · sonst Ø ${fmt(a.mean, 1)} ${a.good === false ? '· eher ungünstig' : (a.good ? '· positiv' : '')}</div></span>${ico('next', 'sm chev')}</li>`).join('')}</ul></section>`;
    }
    if (best.length) {
      html += `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('trophy', 'sm')}Bestwerte im Zeitraum</div></div><ul class="list">
        ${best.map((b) => `<li class="tap" data-day="${b.day}"><span class="grow">${esc(b.label)}<div class="small muted">${esc(dayLabel(b.day, { weekday: 'short', day: 'numeric', month: 'short' }))}</div></span><b class="num">${b.metric === 'sleep_min' ? hm(b.value) + ' h' : fmt(b.value, b.metric === 'run_km' ? 1 : 0) + ' ' + esc(b.unit)}</b>${ico('next', 'sm chev')}</li>`).join('')}</ul></section>`;
    }
    return html;
  }

  function correlations(s) {
    const list = (s.correlations || []).filter((x) => x.strength !== 'kaum').slice(0, 6);
    if (!list.length) return s.range >= 14 ? `<section class="card"><div class="card-title">${ico('link', 'sm')}Zusammenhänge</div><p class="small muted" style="margin:8px 0 0">Noch zu wenige Tage mit Daten (mind. 8 je Paar) oder keine erkennbaren Zusammenhänge.</p></section>` : '';
    const c = C();
    return `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('link', 'sm')}Zusammenhänge</div></div>
      ${list.map((x) => `<div class="corr"><div style="display:flex;justify-content:space-between;gap:8px"><span>${esc(x.text)}</span><b class="num">${x.r > 0 ? '+' : ''}${fmt(x.r, 2)}</b></div>
        <div class="meterline"><i style="${x.r >= 0 ? `left:50%;width:${Math.abs(x.r) * 50}%` : `right:50%;width:${Math.abs(x.r) * 50}%`};background:${x.r >= 0 ? c.s2 : c.s4}"></i></div>
        <div class="small muted" style="margin-top:4px">${x.n} Tage · ${esc(x.strength)}</div></div>`).join('')}
      <p class="small muted" style="margin:10px 0 0">Zusammenhang heißt nicht Ursache – aber gute Hinweise, was dir guttut.</p></section>`;
  }

  function groupWeekly(s) {
    const buckets = [];
    s.days.forEach((day, i) => {
      const dt = parseDay(day);
      const monday = new Date(dt); monday.setDate(dt.getDate() - ((dt.getDay() + 6) % 7));
      const key = isoDay(monday);
      let b = buckets[buckets.length - 1];
      if (!b || b.key !== key) { b = { key, idx: [] }; buckets.push(b); }
      b.idx.push(i);
    });
    const series = {};
    const SUMS = ['run_km', 'yoga_min', 'training_min', 'training_load'];
    Object.keys(s.series).forEach((m) => {
      series[m] = buckets.map((b) => { const v = b.idx.map((i) => s.series[m][i]).filter((x) => x != null); if (!v.length) return null; return SUMS.includes(m) ? v.reduce((a, x) => a + x, 0) / b.idx.length : avgOf(v); });
    });
    const pick = (m, fn) => buckets.map((b) => { const v = b.idx.map((i) => s.series[m][i]).filter((x) => x != null); return v.length ? fn(...v) : null; });
    if (s.series.hr_min) series.hr_min = pick('hr_min', Math.min);
    if (s.series.hr_max) series.hr_max = pick('hr_max', Math.max);
    return { labels: buckets.map((b) => 'KW ' + isoWeek(parseDay(b.key))), series, days: buckets.map((b) => b.key) };
  }
  function isoWeek(d) {
    const t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()));
    const dayNum = t.getUTCDay() || 7; t.setUTCDate(t.getUTCDate() + 4 - dayNum);
    const yearStart = new Date(Date.UTC(t.getUTCFullYear(), 0, 1));
    return Math.ceil(((t - yearStart) / 86400000 + 1) / 7);
  }

  function trendText(avg, prev, hib, scale, dec) {
    if (avg == null || prev == null || prev === 0) return '<span class="muted">kein Vergleich</span>';
    const diff = (avg - prev) * scale;
    const pct = ((avg - prev) / Math.abs(prev)) * 100;
    if (Math.abs(pct) < 1) return '<span class="pill">gleich</span><br><span class="muted">vs. davor</span>';
    let col = 'color:var(--text-secondary)';
    if (hib !== null) col = (diff > 0) === hib ? 'color:var(--good)' : 'color:var(--warning)';
    return `<span class="pill" style="${col}">${diff > 0 ? '▲' : '▼'} ${diff > 0 ? '+' : ''}${fmt(diff, dec)}</span><br><span class="muted">vs. davor</span>`;
  }

  function legendFor(cd, c) {
    const items = cd.type === 'sleep' ? [['Tief', c.s1], ['Kern/Leicht', c.s2], ['REM', c.s3]]
      : cd.type === 'kcal' ? [['Aktiv', c.s1], ['Grundumsatz', c.s2]]
      : cd.type === 'hr' ? [['Ø pro Tag', c.s1], ['Spanne min–max', c.s1soft]]
      : cd.metric === 'hrv' || cd.metric === 'resting_hr' ? [['Tageswert', c.s1], ['7-Tage-Schnitt', c.s2]] : [];
    const tip = '<span class="muted">Balken/Punkt antippen → Tagesdetails</span>';
    return `<div class="legend">${items.map(([l, col]) => `<span><i style="background:${col}"></i>${l}</span>`).join('')}${tip}</div>`;
  }

  function tableFor(cd, g) {
    const rows = g.labels.map((l, i) => {
      const v = g.series[cd.metric][i];
      if (v == null) return '';
      return `<tr><td>${esc(l)}</td><td>${esc(cd.type === 'sleep' ? hm(v) : fmt(v, cd.dec))}</td></tr>`;
    }).reverse().join('');
    return `<details class="table"><summary>Als Tabelle</summary><table><thead><tr><th>Datum</th><th>${esc(cd.title)}</th></tr></thead><tbody>${rows}</tbody></table></details>`;
  }

  function drawChart(cd, g, weekly) {
    const el = document.getElementById(`ch-${cd.id}`);
    if (!el) return;
    const c = C();
    const o = D.baseOptions();
    // Antippen → Tagesdetails (bei Wochenansicht: Montag der Woche)
    o.onClick = (evt, els, chartObj) => {
      const pts = chartObj.getElementsAtEventForMode(evt, 'index', { intersect: false }, false);
      if (pts.length && !weekly) location.hash = '#/tag/' + g.days[pts[0].index];
    };
    const line = (data, color, extra = {}) => ({ data, borderColor: color, backgroundColor: color, borderWidth: 2, tension: 0.35,
      pointRadius: data.filter((v) => v != null).length > 40 ? 0 : 3, pointHoverRadius: 5, pointBackgroundColor: color, pointBorderColor: c.surface, pointBorderWidth: 1.5, spanGaps: true, ...extra });
    const bars = (data, color, extra = {}) => ({ data, backgroundColor: color, borderRadius: { topLeft: 5, topRight: 5 }, borderSkipped: 'start', maxBarThickness: 18, borderColor: c.surface, borderWidth: 0, ...extra });
    const labels = g.labels;
    let cfg;
    if (cd.type === 'sleep') {
      const h = (k) => g.series[k].map((v) => v == null ? null : v / 60);
      const stages = hasData(g.series.sleep_deep_min) || hasData(g.series.sleep_rem_min);
      cfg = { type: 'bar', data: { labels, datasets: stages
        ? [bars(h('sleep_deep_min'), c.s1, { label: 'Tief', borderRadius: 0 }), bars(h('sleep_core_min'), c.s2, { label: 'Kern/Leicht', borderRadius: 0, borderWidth: { top: 2 } }), bars(h('sleep_rem_min'), c.s3, { label: 'REM', borderWidth: { top: 2 } })]
        : [bars(h('sleep_min'), c.s1, { label: 'Schlaf' })] },
        options: { ...o, scales: { x: { ...o.scales.x, stacked: true }, y: { ...o.scales.y, stacked: true, ticks: { ...o.scales.y.ticks, callback: (v) => v + ' h' } } },
          plugins: { ...o.plugins, tooltip: { ...o.plugins.tooltip, callbacks: { label: (ctx) => `${ctx.dataset.label}: ${hm((ctx.parsed.y || 0) * 60)} h`, footer: (items) => `Gesamt: ${hm(items.reduce((a, i) => a + (i.parsed.y || 0), 0) * 60)} h` } } } } };
    } else if (cd.type === 'kcal') {
      cfg = { type: 'bar', data: { labels, datasets: [bars(g.series.active_kcal, c.s1, { label: 'Aktiv', borderRadius: 0 }), bars(g.series.basal_kcal, c.s2, { label: 'Grundumsatz', borderWidth: { top: 2 } })] },
        options: { ...o, scales: { x: { ...o.scales.x, stacked: true }, y: { ...o.scales.y, stacked: true } }, plugins: { ...o.plugins, tooltip: { ...o.plugins.tooltip, callbacks: { label: (ctx) => `${ctx.dataset.label}: ${fmt(ctx.parsed.y)} kcal` } } } } };
    } else if (cd.type === 'hr') {
      cfg = { type: 'line', data: { labels, datasets: [
        { data: g.series.hr_max, borderWidth: 0, pointRadius: 0, pointHoverRadius: 0, fill: false, spanGaps: true, tension: 0.3 },
        { data: g.series.hr_min, borderWidth: 0, pointRadius: 0, pointHoverRadius: 0, fill: '-1', backgroundColor: c.s1soft, spanGaps: true, tension: 0.3 },
        line(g.series.hr_avg, c.s1, { label: 'Ø' })] },
        options: { ...o, plugins: { ...o.plugins, tooltip: { ...o.plugins.tooltip, displayColors: false, filter: (it) => it.datasetIndex === 2,
          callbacks: { label: (ctx) => `Ø ${fmt(ctx.parsed.y)} bpm`, afterLabel: (ctx) => `Spanne ${fmt(g.series.hr_min[ctx.dataIndex])}–${fmt(g.series.hr_max[ctx.dataIndex])} bpm` } } } } };
    } else if (cd.type === 'bar') {
      const data = cd.zeroFill ? g.series[cd.metric].map((v) => v ?? 0) : g.series[cd.metric];
      cfg = { type: 'bar', data: { labels, datasets: [bars(data, cd.metric === 'yoga_min' ? c.s3 : (cd.metric === 'run_km' ? c.s4 : c.s1), { label: cd.title })] },
        options: { ...o, plugins: { ...o.plugins, tooltip: { ...o.plugins.tooltip, displayColors: false, callbacks: { label: (ctx) => `${fmt(ctx.parsed.y, cd.dec)} ${cd.unit}` } } } } };
    } else {
      const data = g.series[cd.metric];
      const ds = [line(data, c.s1, { label: cd.title })];
      if ((cd.metric === 'hrv' || cd.metric === 'resting_hr') && data.length >= 7) ds.push(line(rolling(data, 7), c.s2, { label: '7-Tage-Schnitt', pointRadius: 0, borderDash: [5, 4] }));
      if (cd.metric === 'readiness' || cd.metric === 'hrv') {
        const grad = el.getContext('2d').createLinearGradient(0, 0, 0, 180);
        grad.addColorStop(0, alpha(c.s1.startsWith('#') ? c.s1 : '#1f7fd1', 0.18)); grad.addColorStop(1, 'rgba(0,0,0,0)');
        ds[0].fill = 'origin'; ds[0].backgroundColor = grad;
      }
      const vals = data.filter((v) => v != null);
      const pad = vals.length ? Math.max(cd.dec >= 1 ? 0.2 : 1, (Math.max(...vals) - Math.min(...vals)) * 0.25) : 1;
      cfg = { type: 'line', data: { labels, datasets: ds }, options: { ...o,
        scales: { ...o.scales, y: cd.metric === 'readiness' ? { ...o.scales.y, min: 0, max: 100 } : { ...o.scales.y, suggestedMin: vals.length ? Math.min(...vals) - pad : undefined, suggestedMax: vals.length ? Math.max(...vals) + pad : undefined } },
        plugins: { ...o.plugins, tooltip: { ...o.plugins.tooltip, displayColors: ds.length > 1, callbacks: { label: (ctx) => `${ds.length > 1 ? ctx.dataset.label + ': ' : ''}${fmt(ctx.parsed.y, cd.dec)} ${cd.unit}` } } } } };
    }
    D.chart(el, cfg);
  }

  function workoutList(s) {
    if (!s.workouts.length) return `<section class="card"><div class="card-title">${ico('timer', 'sm')}Trainings</div><div class="empty">Keine Trainings in diesem Zeitraum</div></section>`;
    const total = s.workouts.reduce((a, w) => a + w.duration_min, 0);
    return `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('timer', 'sm')}Trainings</div><span class="tag">${s.workouts.length} · ${hm(total)} h</span></div><ul class="list">
      ${s.workouts.slice(0, 60).map((w) => `<li class="tap" data-w="${w.id}"><span class="badge-ico">${ico(TYPE_ICON[w.type] || 'pulse', 'sm')}</span><span class="grow">${esc(w.activity)}<div class="small muted">${esc(dayLabel(w.day, { weekday: 'short', day: 'numeric', month: 'numeric' }))}${w.avg_hr ? ' · Ø ' + fmt(w.avg_hr) + ' bpm' : ''}</div></span><span class="secondary num">${fmt(w.duration_min)} min</span>${scoreBadge(w.score)}${ico('next', 'sm chev')}</li>`).join('')}
    </ul></section>`;
  }

  // ------------------------------------------------------------------ Tagesdetails: Tag → Stunden → Minuten, Schlafphasen
  async function renderDay(args) {
    const day = args[0] || today();
    const hour = args[1] != null && args[1] !== '' ? Number(args[1]) : null;
    $app.innerHTML = topbar() + '<div class="skeleton"></div><div class="skeleton"></div>';
    const d = await D.api('day_detail', { params: { day } });
    const c = C();
    const v = d.values || {};
    const hrRows = hour == null ? d.hr : d.hr.filter((r) => Number(r[0].slice(0, 2)) === hour);
    const STAGES = [['awake', 'Wach', c.s4], ['rem', 'REM', c.s3], ['core', 'Leicht', c.s2], ['asleep', 'Schlaf', c.s2], ['deep', 'Tief', c.s1]];
    const sl = d.sleep || [];
    let hyp = '';
    if (sl.length) {
      const t0 = new Date(sl[0].start.replace(' ', 'T')).getTime();
      const t1 = Math.max(...sl.map((x) => new Date(x.end.replace(' ', 'T')).getTime()));
      const span = t1 - t0 || 1;
      const lanes = STAGES.filter(([k]) => k !== 'asleep' || sl.some((x) => x.stage === 'asleep'));
      hyp = `<div class="hypno" style="height:${lanes.length * 24}px">${lanes.map(([k, l, col], li) => `<div class="lbl" style="top:${li * 24}px">${l}</div><div class="lane" style="top:${li * 24}px">
        ${sl.filter((x) => x.stage === k).map((x) => { const a = new Date(x.start.replace(' ', 'T')).getTime(); const b = new Date(x.end.replace(' ', 'T')).getTime();
          return `<span style="left:${((a - t0) / span) * 100}%;width:${Math.max(0.4, ((b - a) / span) * 100)}%;background:${col}"></span>`; }).join('')}</div>`).join('')}</div>
        <div class="hypno-axis"><span>${sl[0].start.slice(11, 16)}</span><span>${new Date(t1).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })}</span></div>`;
    }
    const stepsTotal = d.steps_hour.reduce((a, x) => a + (x || 0), 0);
    $app.innerHTML = `${topbar()}
      <header class="header fade-in"><div><div class="eyebrow">Tagesdetails</div><h1 style="font-size:28px">${esc(dayLabel(day))}</h1></div>
        <div class="pillnav"><button class="iconbtn" id="dPrev" aria-label="Vortag">${ico('prev')}</button><button class="iconbtn" id="dNext" aria-label="Folgetag" ${day >= today() ? 'disabled' : ''}>${ico('next')}</button></div></header>
      <div class="mini-grid fade-in" style="margin-bottom:14px">
        <div><b>${d.readiness.score ?? '–'}</b><span>Bereitschaft</span></div>
        <div><b>${v.sleep_min != null ? hm(v.sleep_min) : '–'}</b><span>Schlaf (h)</span></div>
        <div><b>${fmt(v.hrv)}</b><span>HRV (ms)</span></div>
        <div><b>${fmt(v.resting_hr)}</b><span>Ruhepuls</span></div>
        <div><b>${fmt(v.steps)}</b><span>Schritte</span></div>
        <div><b>${fmt(v.active_kcal)}</b><span>aktive kcal</span></div>
        ${v.spo2 != null ? `<div><b>${fmt(v.spo2, 1)} %</b><span>SpO₂</span></div>` : ''}
        ${v.resp_rate != null ? `<div><b>${fmt(v.resp_rate, 1)}</b><span>Atemzüge/min</span></div>` : ''}
        ${v.skin_temp != null ? `<div><b>${signed(v.skin_temp, 1)} °</b><span>Hauttemp.</span></div>` : ''}
        ${d.study_min ? `<div><b>${d.study_min} min</b><span>Gelernt</span></div>` : ''}
        ${d.nutrition && d.nutrition.kcal ? `<div><b>${fmt(d.nutrition.kcal)}</b><span>gegessen kcal</span></div><div><b>${fmt(d.nutrition.protein)} g</b><span>Eiweiß (Ziel ${fmt(d.nutrition.targets.protein)})</span></div>` : ''}
      </div>

      ${sl.length ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('moon', 'sm')}Schlafphasen</div><span class="tag">${v.sleep_min ? hm(v.sleep_min) + ' h' : ''}</span></div>${hyp}
        <div class="stat-line"><span>Tief <b>${fmt(v.sleep_deep_min)} min</b></span><span>REM <b>${fmt(v.sleep_rem_min)} min</b></span><span>Leicht <b>${fmt(v.sleep_core_min)} min</b></span><span>Wach <b>${fmt(v.sleep_awake_min)} min</b></span></div></section>` : ''}

      ${d.hr.length ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('pulse', 'sm')}Puls ${hour == null ? 'je Minute' : `${String(hour).padStart(2, '0')}:00–${String(hour).padStart(2, '0')}:59`}</div>
          ${hour != null ? '<button class="btn sm" id="allDay">Ganzer Tag</button>' : '<span class="tag">Stunde antippen</span>'}</div>
        <div class="chart-box tall"><canvas id="ch-dhr" role="img" aria-label="Puls"></canvas></div>
        <div class="stat-line"><span>min <b>${fmt(Math.min(...hrRows.map((r) => r[2])))}</b></span><span>Ø <b>${fmt(avgOf(hrRows.map((r) => r[1])))}</b></span><span>max <b>${fmt(Math.max(...hrRows.map((r) => r[3])))}</b> bpm</span></div></section>` : ''}

      ${stepsTotal > 0 ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('steps', 'sm')}Schritte je Stunde</div><span class="tag">antippen = Puls dieser Stunde</span></div>
        <div class="chart-box"><canvas id="ch-dsteps" role="img" aria-label="Schritte pro Stunde"></canvas></div></section>` : ''}

      ${d.workouts.length ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('timer', 'sm')}Trainings</div></div><ul class="list">
        ${d.workouts.map((w) => `<li class="tap" data-w="${w.id}"><span class="badge-ico">${ico(TYPE_ICON[w.type] || 'pulse', 'sm')}</span><span class="grow">${esc(w.activity)}<div class="small muted">${esc(w.start)} · ${esc(w.sources.map(srcLabel).join(' + '))}</div></span><span class="num secondary">${fmt(w.duration_min)} min</span>${ico('next', 'sm chev')}</li>`).join('')}</ul></section>` : ''}

      ${d.decision ? `<section class="card"><div class="card-head"><div class="card-title">${ico('target', 'sm')}Plan an diesem Tag</div></div><b>${esc(D.planLine(d.decision))}</b><p class="reason small" style="margin-top:6px">${esc(d.decision.reasoning)}</p></section>` : ''}`;

    document.getElementById('dPrev').onclick = () => { location.hash = '#/tag/' + addDays(day, -1); };
    document.getElementById('dNext').onclick = () => { if (day < today()) location.hash = '#/tag/' + addDays(day, 1); };
    const ad = document.getElementById('allDay'); if (ad) ad.onclick = () => { location.hash = '#/tag/' + day; };
    $app.querySelectorAll('[data-w]').forEach((el) => el.addEventListener('click', () => { location.hash = '#/training/w/' + el.dataset.w; }));

    if (d.hr.length) {
      const o = D.baseOptions();
      o.plugins.tooltip.displayColors = false;
      o.plugins.tooltip.callbacks = { label: (ctx) => `${fmt(hrRows[ctx.dataIndex][1])} bpm`, afterLabel: (ctx) => `Spanne ${fmt(hrRows[ctx.dataIndex][2])}–${fmt(hrRows[ctx.dataIndex][3])}` };
      o.plugins.tooltip.filter = (it) => it.datasetIndex === 2;
      if (hour == null) o.onClick = (evt, els, ch) => { const p = ch.getElementsAtEventForMode(evt, 'index', { intersect: false }, false); if (p.length) location.hash = `#/tag/${day}/${Number(hrRows[p[0].index][0].slice(0, 2))}`; };
      o.scales.x.ticks.maxTicksLimit = hour == null ? 8 : 7;
      D.chart(document.getElementById('ch-dhr'), { type: 'line', data: { labels: hrRows.map((r) => r[0]), datasets: [
        { data: hrRows.map((r) => r[3]), borderWidth: 0, pointRadius: 0, pointHoverRadius: 0, fill: false, tension: 0.2 },
        { data: hrRows.map((r) => r[2]), borderWidth: 0, pointRadius: 0, pointHoverRadius: 0, fill: '-1', backgroundColor: c.s1soft, tension: 0.2 },
        { data: hrRows.map((r) => r[1]), borderColor: c.s1, borderWidth: hour == null ? 1.4 : 2, pointRadius: hour == null ? 0 : 2, tension: 0.2, fill: false }] }, options: o });
    }
    if (stepsTotal > 0) {
      const o = D.baseOptions();
      o.plugins.tooltip.displayColors = false;
      o.plugins.tooltip.callbacks = { title: (it) => `${it[0].label}:00 Uhr`, label: (ctx) => `${fmt(ctx.parsed.y)} Schritte${d.kcal_hour[ctx.dataIndex] != null ? ' · ' + fmt(d.kcal_hour[ctx.dataIndex]) + ' kcal' : ''}` };
      o.onClick = (evt, els, ch) => { const p = ch.getElementsAtEventForMode(evt, 'index', { intersect: false }, false); if (p.length) location.hash = `#/tag/${day}/${p[0].index}`; };
      D.chart(document.getElementById('ch-dsteps'), { type: 'bar', data: { labels: d.steps_hour.map((_, i) => String(i).padStart(2, '0')),
        datasets: [{ data: d.steps_hour.map((x) => x ?? 0), backgroundColor: d.steps_hour.map((_, i) => (hour === i ? c.s4 : c.s1)), borderRadius: 4, maxBarThickness: 14 }] }, options: o });
    }
  }

  D.register('statistik', renderStats);
  D.register('tag', renderDay);
})();
