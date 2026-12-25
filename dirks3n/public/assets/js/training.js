/* dirks3n – Training: alle Trainings (Lyfta, Läufe, Fitbit, Yoga) mit Detail-Analyse */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, fmt, kg, toast, api, post, spin, ico, topbar, dayLabel, relTime, C, alpha, TYPE_ICON, TYPE_LABEL, srcLabel, parseDay, sessionList, scoreTxt, scoreCls, scoreBadge, scale } = D;
  const TYPES = ['strength', 'run', 'yoga', 'cardio', 'hiit', 'walk', 'other'];
  const typeColor = (t) => { const c = C(); return { strength: c.s1, run: c.s4, yoga: c.s3, cardio: c.s2, hiit: c.warning, walk: c.muted, mobility: c.s3, other: c.muted }[t] || c.muted; };

  /** Training → Verlauf: alle Trainings, Bewertungen, Laufzonen, Körperteile */
  async function renderTraining() {
    const days = state.trainDays || 28;
    $app.innerHTML = topbar() + '<div class="skeleton" style="height:70px;background:none"></div><div class="skeleton"></div><div class="skeleton"></div>';
    const d = await api('trainings', { params: { days } });
    const c = C();
    const filter = state.trainFilter || 'all';
    const list = d.list.filter((t) => filter === 'all' || t.type === filter || (filter === 'other' && !['strength', 'run', 'yoga'].includes(t.type)));
    const total = d.by_type.reduce((a, t) => ({ count: a.count + t.count, minutes: a.minutes + t.minutes }), { count: 0, minutes: 0 });
    const lastAcwr = [...d.acwr].reverse().find((x) => x.ratio != null);
    const acwrStatus = !lastAcwr ? null : (lastAcwr.ratio > 1.5 ? ['critical', 'hoch – Verletzungsrisiko'] : lastAcwr.ratio > 1.3 ? ['warning', 'erhöht'] : lastAcwr.ratio < 0.8 ? ['ok', 'niedrig – Luft nach oben'] : ['good', 'im grünen Bereich']);

    $app.innerHTML = `${topbar()}
      <header class="header fade-in"><div><div class="eyebrow">Alle Quellen · ohne Doppelte</div><h1>Verlauf</h1></div>
        <button class="btn sm primary" id="woAdd" type="button">${ico('plus', 'sm')}Eintragen</button></header>
      ${D.subnav(D.TRAINING_NAV, '#/training/verlauf')}
      <div id="woDupes"></div>
      <div class="segment" role="group" aria-label="Zeitraum">${[[28, '4 Wochen'], [90, '3 Monate'], [365, 'Jahr']].map(([n, l]) => `<button data-days="${n}" aria-pressed="${days === n}">${l}</button>`).join('')}</div>

      ${!d.lyfta.configured ? `<div class="banner">${ico('dumbbell')}<div class="grow">Lyfta noch nicht verbunden: API-Schlüssel in <b>config.php</b> eintragen (docs/LYFTA.md).</div></div>`
        : `<div class="updated" style="margin:0 0 12px"><span>Lyfta ${d.lyfta.last_sync ? esc(relTime(d.lyfta.last_sync)) : 'noch nie'} abgerufen</span><button id="lyftaSync" type="button">${ico('refresh', 'sm')}Jetzt abrufen</button></div>`}

      <div class="mini-grid fade-in" style="margin-bottom:14px">
        <div><b>${total.count}</b><span>Trainings</span></div>
        <div><b>${fmt(total.minutes / 60, 1)} h</b><span>Gesamtzeit</span></div>
        <div><b>${fmt(d.runs.km, 1)} km</b><span>gelaufen</span></div>
      </div>
      <div class="chipsrow">${d.by_type.map((t) => `<button type="button" disabled style="opacity:1"><span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:${typeColor(t.type)};margin-right:6px"></span>${esc(TYPE_LABEL[t.type] || t.type)} ${t.count}× · ${fmt(t.minutes)} min</button>`).join('')}</div>

      <section class="card fade-in"><div class="card-head"><div class="card-title">${ico('chart', 'sm')}Minuten pro Woche</div><span class="tag">12 Wochen</span></div>
        <div class="chart-box"><canvas id="ch-weeks" role="img" aria-label="Trainingsminuten pro Woche nach Art"></canvas></div>
        <div class="legend">${TYPES.filter((t) => d.weeks.some((w) => w[t])).map((t) => `<span><i style="background:${typeColor(t)}"></i>${TYPE_LABEL[t]}</span>`).join('')}</div></section>

      <section class="card fade-in"><div class="chart-head"><div><div class="card-title">${ico('gauge', 'sm')}Belastung akut / chronisch</div>
          <div class="big">${lastAcwr ? fmt(lastAcwr.ratio, 2) : '–'}<small>Verhältnis</small></div></div>
          ${acwrStatus ? `<span class="status ${acwrStatus[0]}">${ico(acwrStatus[0] === 'good' ? 'check' : 'warn', 'sm')}${esc(acwrStatus[1])}</span>` : ''}</div>
        <div class="chart-box short"><canvas id="ch-acwr" role="img" aria-label="Akute und chronische Belastung"></canvas></div>
        <div class="legend"><span><i style="background:${c.s4}"></i>akut (7 Tage)</span><span><i style="background:${c.s1}"></i>chronisch (28 Tage)</span></div>
        <p class="small muted" style="margin:8px 0 0">Ideal ist ein Verhältnis von 0,8–1,3. Darüber steigt das Verletzungsrisiko.</p></section>

      ${ratingsCard(d.ratings)}
      ${zonesCard(d.zones)}
      ${d.records.length ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('trophy', 'sm')}Neue Bestwerte (30 Tage)</div></div>
        ${d.records.map((r) => `<a class="trophy" href="#/training/uebung/${r.exercise_id}" style="color:inherit;font-weight:inherit">${ico('trophy', 'sm')}<span><b>${esc(r.name)}</b> – geschätztes Maximum ${kg(r.e1rm)} kg (vorher ${kg(r.before)} kg) · ${esc(dayLabel(r.day, { day: 'numeric', month: 'short' }))}</span></a>`).join('')}</section>` : ''}

      ${d.body_parts.length ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('dumbbell', 'sm')}Sätze pro Körperteil</div><span class="tag">${days} Tage</span></div>
        <div class="zones">${d.body_parts.slice(0, 10).map((b) => `<div class="zone"><span>${esc(b.part)}</span><div class="bar"><i style="width:${Math.min(100, (b.sets / d.body_parts[0].sets) * 100)}%;background:${c.s1}"></i></div><span class="num" style="text-align:right">${fmt(b.sets)}</span></div>`).join('')}</div>
        <p class="small muted" style="margin:10px 0 0">Richtwert für Muskelaufbau: ca. 10–20 harte Sätze pro Muskelgruppe und Woche.</p></section>` : ''}

      ${d.runs.count ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('run', 'sm')}Laufen</div><span class="tag">90 Tage</span></div>
        <div class="mini-grid" style="margin-bottom:10px"><div><b>${d.runs.count}</b><span>Läufe</span></div><div><b>${esc(d.runs.best_pace || '–')}</b><span>beste Ø-Pace /km</span></div><div><b>${fmt(d.runs.longest_km, 1)}</b><span>längster (km)</span></div></div>
        <div class="chart-box short"><canvas id="ch-pace" role="img" aria-label="Pace der letzten Läufe"></canvas></div>
        <p class="small muted" style="margin:8px 0 0">Läufe kommen über Apple Health (Strava-App → Health → Kurzbefehl) bzw. Fitbit. Puls je Minute von der Uhr.</p></section>` : ''}

      ${d.top_exercises.length ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('spark', 'sm')}Deine Übungen</div><span class="tag">aus Lyfta</span></div>
        <p class="small muted" style="margin:0 0 6px">Was du oft machst, bevorzugt der Coach. Mit „mag ich“ und „lieber nicht“ kannst du das ändern.</p>
        <ul class="list">${d.top_exercises.map((e) => `<li><span class="grow tap" data-ex="${e.id}" style="cursor:pointer"><b>${esc(e.name)}</b><div class="small muted">${esc(e.body_parts || '')} · ${e.sessions}× · ${esc(e.usage)}</div></span>
          <span class="pref" style="flex:none"><button class="btn sm" data-pref="${e.id}" data-v="1" aria-pressed="${e.preference > 0}" aria-label="mag ich">${ico('thumbup', 'sm')}</button><button class="btn sm" data-pref="${e.id}" data-v="-1" aria-pressed="${e.preference < 0}" aria-label="mag ich nicht">${ico('thumbdown', 'sm')}</button></span></li>`).join('')}</ul></section>` : ''}

      <div class="section-title" style="display:flex;justify-content:space-between;align-items:baseline">Alle Trainings<button class="linkbtn small" id="woHidden" type="button">Ausgeblendete</button></div>
      <div class="chipsrow">${[['all', 'Alle'], ['strength', 'Kraft'], ['run', 'Lauf'], ['yoga', 'Yoga'], ['other', 'Sonstiges']].map(([k, l]) => `<button data-filter="${k}" aria-pressed="${filter === k}">${l}</button>`).join('')}</div>
      <section class="card fade-in">${list.length ? `<ul class="list">${list.map((t) => `<li class="tap" data-w="${t.id}"><span class="badge-ico" style="color:${typeColor(t.type)}">${ico(TYPE_ICON[t.type] || 'pulse', 'sm')}</span>
        <span class="grow"><b>${esc(t.activity)}</b><div class="small muted">${esc(dayLabel(t.day, { weekday: 'short', day: 'numeric', month: 'short' }))} · ${esc(t.start)}${t.distance_km ? ' · ' + fmt(t.distance_km, 1) + ' km' : ''}${t.pace ? ' · ' + esc(t.pace) + ' /km' : ''}${t.avg_hr ? ' · Ø ' + fmt(t.avg_hr) + ' bpm' : ''}</div>
        <div class="small muted">${esc(t.sources.map(srcLabel).join(' + '))} ${D.woTags(t)}</div></span><span class="num secondary">${fmt(t.duration_min)} min</span>${scoreBadge(t.score)}${ico('next', 'sm chev')}</li>`).join('')}</ul>` : '<div class="empty">Keine Trainings in diesem Zeitraum</div>'}</section>`;

    $app.querySelectorAll('[data-days]').forEach((b) => b.addEventListener('click', () => { state.trainDays = Number(b.dataset.days); renderTraining([]); }));
    $app.querySelectorAll('[data-filter]').forEach((b) => b.addEventListener('click', () => { state.trainFilter = b.dataset.filter; renderTraining([]); }));
    $app.querySelectorAll('[data-w]').forEach((el) => el.addEventListener('click', () => { location.hash = '#/training/w/' + el.dataset.w; }));
    $app.querySelectorAll('[data-ex]').forEach((el) => el.addEventListener('click', () => { location.hash = '#/training/uebung/' + el.dataset.ex; }));
    $app.querySelectorAll('[data-pref]').forEach((b) => b.addEventListener('click', async () => {
      const v = b.getAttribute('aria-pressed') === 'true' ? 0 : Number(b.dataset.v);
      try { await post('exercise_pref', { id: Number(b.dataset.pref), preference: v }); b.parentElement.querySelectorAll('button').forEach((x) => x.setAttribute('aria-pressed', v !== 0 && Number(x.dataset.v) === v)); toast(v ? 'Gemerkt' : 'Zurückgesetzt'); } catch (e) { toast(e.message); }
    }));
    const ls = document.getElementById('lyftaSync');
    if (ls) ls.onclick = async () => { const done = spin(ls, 'Lade …'); try { const r = await post('lyfta_sync'); toast(r.message); renderTraining([]); } catch (e) { toast(e.message, 6000); done(); } };
    state.onRefresh = () => renderTraining([]);
    document.getElementById('woAdd').onclick = () => D.workoutForm(null);
    document.getElementById('woHidden').onclick = () => D.hiddenSheet(() => renderTraining([]));
    D.dupesCard(document.getElementById('woDupes'), () => renderTraining([]));

    // Diagramme
    const wk = d.weeks;
    const o = D.baseOptions();
    D.chart(document.getElementById('ch-weeks'), {
      type: 'bar',
      data: { labels: wk.map((w) => parseDay(w.week).toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric' })),
        datasets: TYPES.filter((t) => wk.some((w) => w[t])).map((t) => ({ label: TYPE_LABEL[t], data: wk.map((w) => w[t] || 0), backgroundColor: typeColor(t), borderColor: c.surface, borderWidth: { top: 2 }, borderSkipped: 'start', maxBarThickness: 22 })) },
      options: { ...o, scales: { x: { ...o.scales.x, stacked: true }, y: { ...o.scales.y, stacked: true } },
        plugins: { ...o.plugins, tooltip: { ...o.plugins.tooltip, callbacks: { title: (it) => 'Woche ab ' + it[0].label, label: (ctx) => `${ctx.dataset.label}: ${fmt(ctx.parsed.y)} min` } } } },
    });
    const ao = D.baseOptions();
    D.chart(document.getElementById('ch-acwr'), {
      type: 'line',
      data: { labels: d.acwr.map((x) => parseDay(x.day).toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric' })),
        datasets: [
          { label: 'akut', data: d.acwr.map((x) => x.acute), borderColor: c.s4, backgroundColor: c.s4, borderWidth: 2, pointRadius: 0, tension: 0.3 },
          { label: 'chronisch', data: d.acwr.map((x) => x.chronic), borderColor: c.s1, backgroundColor: c.s1, borderWidth: 2, pointRadius: 0, tension: 0.3, borderDash: [5, 4] },
        ] },
      options: { ...ao, plugins: { ...ao.plugins, tooltip: { ...ao.plugins.tooltip, callbacks: { label: (ctx) => `${ctx.dataset.label}: ${fmt(ctx.parsed.y, 1)} / Tag`, afterBody: (it) => { const r = d.acwr[it[0].dataIndex].ratio; return r != null ? `Verhältnis ${fmt(r, 2)}` : ''; } } } } },
    });
    drawRatings(d.ratings);
    drawEfficiency(d.zones);
    if (d.runs.count) {
      const runs = [...d.runs.list].reverse();
      const po = D.baseOptions();
      po.scales.y.reverse = true;
      po.scales.y.ticks.callback = (v) => D.mmss(v);
      D.chart(document.getElementById('ch-pace'), {
        type: 'line',
        data: { labels: runs.map((r) => parseDay(r.date).toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric' })),
          datasets: [{ data: runs.map((r) => r.pace_s), borderColor: c.s4, backgroundColor: c.s4, borderWidth: 2, pointRadius: 3, pointBorderColor: c.surface, tension: 0.3 }] },
        options: { ...po, plugins: { ...po.plugins, tooltip: { ...po.plugins.tooltip, displayColors: false, callbacks: { label: (ctx) => { const r = runs[ctx.dataIndex]; return `${r.pace} /km · ${fmt(r.km, 1)} km${r.avg_hr ? ' · Ø ' + r.avg_hr + ' bpm' : ''}`; } } } } },
      });
    }
  }

  // ------------------------------------------------------------------ Ein Training im Detail
  async function renderWorkout(id) {
    $app.innerHTML = topbar() + '<div class="skeleton"></div><div class="skeleton"></div>';
    const w = await api('workout', { params: { id } });
    const c = C();
    const hr = w.hr || {};
    const zoneCols = [alpha(c.s1, 0.45), c.s1, c.s2, c.s4, c.critical];
    const zoneTotal = (hr.zones || []).reduce((a, z) => a + z.minutes, 0) || 1;
    $app.innerHTML = `${topbar()}
      <button class="backlink" type="button">${ico('prev', 'sm')}Zurück</button>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">${esc(dayLabel(w.day))} · ${esc(w.start)}</div><h1 style="font-size:28px">${esc(w.activity)}</h1>
        <div class="small muted" style="margin-top:4px">${esc(w.sources.map(srcLabel).join(' + '))} ${D.woTags(w)}</div></div>
        <span class="badge-ico" style="width:48px;height:48px;border-radius:15px;display:grid;place-items:center;background:var(--surface-1);border:1px solid var(--border);color:${typeColor(w.type)}">${ico(TYPE_ICON[w.type] || 'pulse')}</span></header>
      <div class="mini-grid fade-in" style="margin-bottom:14px">
        <div><b>${fmt(w.duration_min)} min</b><span>Dauer</span></div>
        <div><b>${hr.avg ? fmt(hr.avg) : '–'}</b><span>Ø Puls</span></div>
        <div><b>${hr.max ? fmt(hr.max) : '–'}</b><span>max. Puls</span></div>
        ${w.distance_km ? `<div><b>${fmt(w.distance_km, 2)}</b><span>km</span></div><div><b>${esc(w.pace || '–')}</b><span>Ø Pace /km</span></div>` : ''}
        <div><b>${w.energy_kcal ? fmt(w.energy_kcal) : '–'}</b><span>kcal</span></div>
        ${w.lyfta ? `<div><b>${fmt(w.lyfta.volume)}</b><span>kg Volumen</span></div>` : ''}
        <div><b>${fmt(w.load)}</b><span>Belastung</span></div>
        ${hr.recovery_2min != null && hr.recovery_2min > 0 ? `<div><b>−${hr.recovery_2min}</b><span>Puls 2 min danach</span></div>` : ''}
      </div>

      <div id="woManage"></div>
      ${ratingCard(w)}
      ${runSection(w.run)}
      <div id="woExtra"></div>
      ${hr.series && hr.series.length ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('pulse', 'sm')}Puls je Minute</div><span class="tag">max ${hr.max_hr} bpm</span></div>
        <div class="chart-box"><canvas id="ch-whr" role="img" aria-label="Pulsverlauf des Trainings"></canvas></div>
        <div class="card-title" style="margin:16px 0 8px">${ico('target', 'sm')}Zeit in Pulszonen</div>
        <div class="zones">${hr.zones.map((z, i) => `<div class="zone"><span><b>${z.zone}</b> <span class="muted">ab ${z.from_bpm}</span></span><div class="bar"><i style="width:${(z.minutes / zoneTotal) * 100}%;background:${zoneCols[i]}"></i></div><span class="num" style="text-align:right">${z.minutes} min</span></div>`).join('')}</div>
        <p class="small muted" style="margin:8px 0 0">${hr.zones.map((z) => `${z.zone} ${z.label}`).join(' · ')}</p></section>`
        : `<section class="card" id="woNoHr"><p class="small muted" style="margin:0">Für dieses Training gibt es keine Minuten-Pulswerte (Uhr nicht getragen oder noch nicht abgerufen).</p></section>`}

      ${w.plan_vs_actual && w.plan_vs_actual.rows.length ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('target', 'sm')}Plan vs. gemacht</div><span class="tag">${esc(w.plan_vs_actual.planned_kind)}</span></div>
        <table class="data"><thead><tr><th></th><th>Plan</th><th>Gemacht</th><th></th></tr></thead><tbody>
        ${w.plan_vs_actual.rows.map((r) => `<tr><td>${esc(r.label)}${r.note ? `<div class="small muted">${esc(r.note)}</div>` : ''}</td><td>${esc(r.plan)}</td><td><b>${esc(r.actual)}</b></td><td>${r.ok ? `<span class="ok-ico">${ico('check', 'sm')}</span>` : `<span class="bad-ico">${ico('warn', 'sm')}</span>`}</td></tr>`).join('')}</tbody></table></section>` : ''}

      ${w.lyfta ? w.lyfta.exercises.map((e) => `<section class="card fade-in"><div class="card-head" style="margin-bottom:6px"><a href="#/training/uebung/${e.exercise_id}" style="color:inherit"><b style="font-size:17px">${esc(e.name)}</b> ${ico('next', 'sm')}</a>
          ${e.prev_e1rm && e.best_e1rm ? `<span class="tag ${e.best_e1rm > e.prev_e1rm ? 'lime' : ''}">${e.best_e1rm > e.prev_e1rm ? '▲' : (e.best_e1rm < e.prev_e1rm ? '▼' : '=')} ${kg(e.best_e1rm)} kg 1RM</span>` : ''}</div>
          <div class="small muted" style="margin-bottom:6px">${esc(e.body_parts || '')}${e.muscles ? ' · ' + esc(e.muscles) : ''}</div>
          <table class="data"><thead><tr><th>Satz</th><th>Gewicht</th><th>Wdh.</th><th>RIR</th><th>1RM ≈</th></tr></thead><tbody>
          ${e.sets.map((s) => `<tr><td>${s.type ? '<span class="muted">W</span>' : s.set_no}${s.record ? ` <span class="pr">${ico('trophy', 'sm')}</span>` : ''}</td><td>${s.weight ? kg(s.weight) + ' kg' : '–'}</td><td>${s.reps ?? (s.duration_s ? s.duration_s + ' s' : '–')}</td><td>${s.rir ?? '–'}</td><td>${s.e1rm ? kg(s.e1rm) : '–'}</td></tr>`).join('')}</tbody></table>
          <div class="stat-line"><span>Volumen <b>${fmt(e.volume)} kg</b></span>${e.prev_e1rm ? `<span>letztes Mal 1RM ≈ <b>${kg(e.prev_e1rm)} kg</b></span>` : ''}</div></section>`).join('') : ''}

      ${w.yoga ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('lotus', 'sm')}${esc(w.yoga.title)}</div><span class="tag">${w.yoga.status === 'done' ? 'komplett' : 'teilweise'}</span></div>
        <ul class="list">${w.yoga.done.map((p) => `<li><span class="grow">${esc(p.name)}${p.side ? ` <span class="muted">(${esc(p.side)})</span>` : ''}</span><span class="num secondary">${p.held} s</span></li>`).join('')}</ul></section>` : ''}

      ${w.plan && !w.plan_vs_actual?.rows?.length ? `<section class="card"><div class="card-head"><div class="card-title">${ico('target', 'sm')}Plan an diesem Tag</div></div><b>${esc(w.plan.kind)} · ${esc(w.plan.focus)}</b>${sessionList(w.plan.session)}</section>` : ''}`;
    $app.querySelector('.backlink').addEventListener('click', () => history.back());
    bindRating(w);
    D.workoutManage(w.id, document.getElementById('woManage'), () => renderWorkout(id));
    // Update 14: GPS-Linie (ohne Karte), Garmin-Werte, Verlauf, Abschnitte, Zonen, Erholung, ähnliche Aktivitäten
    if (D.explore) D.explore.workoutExtra(id, document.getElementById('woExtra'));

    if (hr.series && hr.series.length) {
      const o = D.baseOptions();
      const zoneLines = hr.zones.slice(1).map((z) => z.from_bpm);
      o.plugins.tooltip.displayColors = false;
      o.plugins.tooltip.callbacks = { label: (ctx) => `${fmt(ctx.parsed.y)} bpm` };
      const inside = (t) => t >= hr.start && t <= hr.end;
      D.chart(document.getElementById('ch-whr'), {
        type: 'line',
        data: { labels: hr.series.map((p) => p[0]), datasets: [
          { data: hr.series.map((p) => p[1]), borderColor: c.s4, borderWidth: 2, pointRadius: 0, tension: 0.25, fill: 'start',
            backgroundColor: alpha(c.s4.startsWith('#') ? c.s4 : '#d9621f', 0.12), segment: { borderColor: (ctx) => inside(hr.series[ctx.p0DataIndex][0]) ? c.s4 : c.muted } },
          ...zoneLines.map((v) => ({ data: hr.series.map(() => v), borderColor: c.grid, borderWidth: 1, borderDash: [3, 4], pointRadius: 0, pointHoverRadius: 0, fill: false })),
        ] },
        options: { ...o, plugins: { ...o.plugins, tooltip: { ...o.plugins.tooltip, filter: (it) => it.datasetIndex === 0 } } },
      });
    }
  }

  // ------------------------------------------------------------------ Bewertung eines Trainings
  function ratingCard(w) {
    const r = w.rating;
    if (!r) return '';
    const c = C();
    const col = { good: c.good, ok: c.ok, warning: c.warning, critical: c.critical, none: c.muted }[scoreCls(r.score)];
    const list = (arr, icon, cls) => (arr || []).map((t) => `<li style="display:flex;gap:8px;padding:5px 0"><span class="${cls}">${ico(icon, 'sm')}</span><span>${esc(t)}</span></li>`).join('');
    return `<section class="card fade-in" id="ratingCard">
      <div class="card-head"><div class="card-title">${ico('trophy', 'sm')}Bewertung</div><span class="status ${scoreCls(r.score)}">${esc(r.label || '')}</span></div>
      <div style="display:flex;gap:16px;align-items:center">
        <div style="width:92px;height:92px;border-radius:50%;flex:none;display:grid;place-items:center;background:conic-gradient(${col} ${(r.score || 0) * 3.6}deg, var(--surface-3) 0)">
          <div style="width:74px;height:74px;border-radius:50%;background:var(--surface-1);display:grid;place-items:center;text-align:center">
            <div><div class="num" style="font-size:28px;font-weight:700;line-height:1">${scoreTxt(r.score)}</div><div class="small muted">von ${scale()}</div></div></div></div>
        <div class="zones" style="flex:1">${(r.parts || []).map((p) => `<div class="zone" style="grid-template-columns:1fr 70px 30px"><span class="small">${esc(p.label)}</span><div class="bar"><i style="width:${p.value}%;background:${col}"></i></div><span class="num small" style="text-align:right">${scale() === 10 ? fmt(p.value / 10, 1) : p.value}</span></div>`).join('')}</div>
      </div>
      ${(r.good || []).length ? `<div class="card-title" style="margin:14px 0 2px">Gut gemacht</div><ul style="list-style:none;padding:0;margin:0">${list(r.good, 'check', 'ok-ico')}</ul>` : ''}
      ${(r.improve || []).length ? `<div class="card-title" style="margin:12px 0 2px">Verbessern</div><ul style="list-style:none;padding:0;margin:0">${list(r.improve, 'warn', 'bad-ico')}</ul>` : ''}
      ${(r.next || []).length ? `<div class="card-title" style="margin:12px 0 2px">Nächstes Mal</div><ul style="list-style:none;padding:0;margin:0">${list(r.next, 'next', 'muted')}</ul>` : ''}
      ${r.excluded ? `<p class="small secondary">${esc(r.note_override || '')}</p>` : ''}
      ${r.recovery ? `<div class="card-title" style="margin:12px 0 2px">Erholung${r.load ? ` · Belastung ${fmt(r.load)}` : ''}</div><p class="small secondary" style="margin:2px 0 0">${esc(r.recovery)}</p>` : ''}
      <div class="card-title" style="margin:16px 0 8px">Wie anstrengend war's für dich? (1 = sehr leicht, 10 = maximal)</div>
      <div class="daypick" style="grid-template-columns:repeat(10,1fr)">${[1, 2, 3, 4, 5, 6, 7, 8, 9, 10].map((n) => `<button type="button" data-rpe="${n}" aria-pressed="${r.rpe === n}">${n}</button>`).join('')}</div>
      <input id="rpeNote" maxlength="300" placeholder="Notiz (optional), z. B. „Beine schwer“" value="${esc(r.note || '')}" style="margin-top:8px">
      ${checkBlock(r)}
      ${r.overrides && Object.keys(r.overrides).length ? `<p class="small secondary" style="margin:10px 0 0">${ico('edit', 'sm')} Deine Korrekturen: ${esc(overrideText(r.overrides))}</p>` : ''}
      ${(r.versions || []).length > 1 ? `<details class="table" style="margin-top:10px"><summary class="small">Versionen (${r.versions.length})</summary><table class="data"><thead><tr><th>Version</th><th>Regeln</th><th>Gegenprüf.</th><th>Grund</th></tr></thead><tbody>
        ${r.versions.map((v) => `<tr><td>v${v.version} · ${esc(relTime(v.at))}</td><td><b>${v.score != null ? scoreTxt(v.score) : '–'}</b></td><td>${v.check_score != null ? scoreTxt(v.check_score) : '–'}${v.status === 'abweichung' ? ' (Abweichung)' : ''}</td><td style="text-align:left;padding-left:8px">${esc(v.reason || '')}</td></tr>`).join('')}</tbody></table></details>` : ''}
      <button class="btn ghost block" id="rerateBtn" style="margin-top:12px">${ico('refresh', 'sm')}Bewertung neu starten / korrigieren</button>
      <p class="small muted" style="margin:8px 0 0">Doppelt geprüft: Regeln + unabhängige Gegenrechnung. Die KI wird nur gefragt, wenn sich beide widersprechen.</p>
    </section>`;
  }

  function overrideText(o) {
    return [o.duration_min ? `Dauer ${fmt(o.duration_min)} min` : '', o.plan_day ? `gehört zum Plan vom ${dayLabel(o.plan_day, { day: 'numeric', month: 'numeric' })}` : '',
      o.aborted ? 'abgebrochen' : '', o.excluded ? 'falsche Daten – nicht gewertet' : '', o.note || ''].filter(Boolean).join(' · ');
  }

  /** Ergebnis der Doppelprüfung anzeigen */
  function checkBlock(r) {
    const ch = r.check;
    if (!ch) return '';
    const fails = (ch.checks || []).filter((x) => !x.ok);
    if (ch.status === 'ok') {
      return `<div class="trophy" style="margin-top:12px">${ico('check', 'sm')}<span>Doppelt geprüft: Gegenrechnung ${ch.score != null ? scoreTxt(ch.score) : '–'} passt zur Bewertung.</span></div>`;
    }
    return `<div class="warn">${ico('warn', 'sm')}<div><b>Die Prüfungen sind sich nicht einig</b> (Regeln ${scoreTxt(r.score)}, Gegenrechnung ${ch.score != null ? scoreTxt(ch.score) : '–'}${ch.ai ? `, KI ${scoreTxt(ch.ai.score)}` : ''}).
      <div style="margin-top:4px">${esc(ch.question)}</div>
      ${fails.length > 1 ? `<ul style="margin:6px 0 0;padding-left:18px">${fails.slice(1).map((x) => `<li>${esc(x.text)}</li>`).join('')}</ul>` : ''}
      ${ch.ai ? `<div style="margin-top:6px"><b>Zweite Meinung (KI):</b> ${esc(ch.ai.comment)}</div>` : ''}
      <div class="small" style="margin-top:6px">Stimmt alles? Dann bleibt die Bewertung. Sonst unten korrigieren.</div></div></div>`;
  }

  /** Bewertung neu starten – mit Korrekturen (Dauer, Anstrengung, abgebrochen, falsche Daten/Zuordnung) */
  function rerateSheet(w, after) {
    const o = (w.rating && w.rating.overrides) || {};
    D.sheet(`<h2>Bewertung neu starten</h2>
      <div class="chat" style="padding:0 0 8px"><div class="msg assistant">Was stimmt nicht? Ändere nur, was falsch ist – alles andere bleibt. Danach rechne ich neu und prüfe doppelt.</div></div>
      <form id="rrf">
        <div class="row"><label class="field"><span>Echte Dauer (min)</span><input name="duration_min" type="number" min="1" max="360" value="${o.duration_min || ''}" placeholder="${fmt(w.duration_min)}"></label>
          <label class="field"><span>Anstrengung 1–10</span><input name="rpe" type="number" min="1" max="10" value="${w.rating && w.rating.rpe ? w.rating.rpe : ''}"></label></div>
        <label class="field"><span>Gehört zum Plan von (falls falsch zugeordnet)</span><input name="plan_day" type="date" value="${o.plan_day || ''}"></label>
        <label class="toggle-row"><span>Training abgebrochen</span><input type="checkbox" name="aborted" ${o.aborted ? 'checked' : ''}></label>
        <label class="toggle-row"><span>Falsche Daten – nicht bewerten</span><input type="checkbox" name="excluded" ${o.excluded ? 'checked' : ''}></label>
        <label class="field"><span>Was war los? (kurz)</span><input name="note" maxlength="300" value="${esc(o.note || '')}" placeholder="z. B. Uhr zu spät gestartet, Gewichte waren 20 kg statt 30"></label>
        <button class="btn primary block">Neu bewerten</button></form>`, (el) => {
      el.querySelector('#rrf').addEventListener('submit', async (e) => {
        e.preventDefault();
        const f = e.target;
        const corr = { duration_min: f.duration_min.value || null, plan_day: f.plan_day.value || null, aborted: f.aborted.checked, excluded: f.excluded.checked, note: f.note.value };
        if (f.rpe.value) corr.rpe = Number(f.rpe.value);
        const old = w.rating ? w.rating.score : null;
        try {
          const r = await post('workout_rerate', { id: w.id, corrections: corr, reason: 'Korrigiert: ' + (f.note.value || 'Angaben geändert') });
          D.closeSheet();
          toast(`Neu bewertet: ${old != null ? scoreTxt(old) : '–'} → ${r.rating.score != null ? scoreTxt(r.rating.score) : 'nicht gewertet'}`, 5000);
          w.rating = r.rating; after();
        } catch (ex) { toast(ex.message, 5000); }
      });
    });
  }

  function bindRating(w) {
    const card = document.getElementById('ratingCard');
    if (!card) return;
    const save = async (rpe) => {
      try {
        const r = await post('workout_rpe', { id: w.id, rpe, note: card.querySelector('#rpeNote').value });
        w.rating = r.rating;
        card.outerHTML = ratingCard(w);
        bindRating(w);
        toast('Gespeichert – Bewertung aktualisiert');
      } catch (e) { toast(e.message, 5000); }
    };
    card.querySelectorAll('[data-rpe]').forEach((b) => b.addEventListener('click', () => save(Number(b.dataset.rpe))));
    card.querySelector('#rpeNote').addEventListener('change', () => save(w.rating.rpe));
    card.querySelector('#rerateBtn').addEventListener('click', () => rerateSheet(w, () => { card.outerHTML = ratingCard(w); bindRating(w); }));
  }

  function ratingsCard(r) {
    if (!r || !r.list.length) return '';
    return `<section class="card fade-in"><div class="chart-head"><div><div class="card-title">${ico('trophy', 'sm')}Trainingsbewertungen</div>
        <div class="big">${scoreTxt(r.avg)}<small>/${scale()} Ø</small></div></div><div class="trend"><span class="muted">${r.list.length} Trainings</span></div></div>
      <div class="chart-box short"><canvas id="ch-ratings" role="img" aria-label="Bewertungen der Trainings"></canvas></div></section>`;
  }
  function drawRatings(r) {
    if (!r || !r.list.length) return;
    const c = C();
    const o = D.baseOptions();
    o.scales.y.min = 0; o.scales.y.max = scale();
    o.plugins.tooltip.displayColors = false;
    o.plugins.tooltip.callbacks = { title: (it) => r.list[it[0].dataIndex].activity, label: (ctx) => `${scoreTxt(r.list[ctx.dataIndex].score)} / ${scale()}${r.list[ctx.dataIndex].rpe ? ' · gefühlt ' + r.list[ctx.dataIndex].rpe + '/10' : ''}` };
    const col = { good: c.good, ok: c.ok, warning: c.warning, critical: c.critical };
    D.chart(document.getElementById('ch-ratings'), { type: 'bar', data: { labels: r.list.map((x) => parseDay(x.day).toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric' })),
      datasets: [{ data: r.list.map((x) => scale() === 10 ? x.score / 10 : x.score), backgroundColor: r.list.map((x) => col[scoreCls(x.score)]), borderRadius: 4, maxBarThickness: 16 }] }, options: o });
  }

  function zonesCard(z) {
    if (!z || (!z.pace.length && !z.distribution)) return '';
    const c = C();
    const dist = z.distribution;
    return `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('run', 'sm')}Deine Laufzonen</div>${z.reference_pace ? `<span class="tag">5 km ≈ ${esc(z.reference_pace)} /km</span>` : ''}</div>
      ${z.pace.length ? `<table class="data"><thead><tr><th>Zone</th><th>Pace /km</th><th>Puls</th></tr></thead><tbody>
        ${z.pace.map((p) => `<tr><td><b>${esc(p.name)}</b><div class="small muted">${esc(p.use)}</div></td><td>${esc(p.pace)}</td><td>${esc(p.hr)}</td></tr>`).join('')}</tbody></table>
        <p class="small muted" style="margin:6px 0 0">Grundlage: ${esc(z.basis)}. Puls nach ${esc(z.hr.method)}. Wird mit jedem Lauf neu berechnet.</p>`
        : '<p class="small muted" style="margin:0">Für Pace-Zonen braucht dirks3n Läufe ab 3 km (am besten auf der Charge 6 gestartet).</p>'}
      ${dist ? `<div class="card-title" style="margin:16px 0 8px">Verteilung der letzten 4 Wochen (${fmt(z.minutes)} min Ausdauer)</div>
        <div style="display:flex;height:14px;border-radius:7px;overflow:hidden;gap:2px">
          <i style="width:${dist.easy}%;background:${c.s2}"></i><i style="width:${dist.moderate}%;background:${c.warning}"></i><i style="width:${dist.hard}%;background:${c.s4}"></i></div>
        <div class="legend"><span><i style="background:${c.s2}"></i>locker ${dist.easy} %</span><span><i style="background:${c.warning}"></i>mittel ${dist.moderate} %</span><span><i style="background:${c.s4}"></i>hart ${dist.hard} %</span><span class="muted">Ziel ≈ 80 / 5 / 15</span></div>
        <p class="small secondary" style="margin:8px 0 0">${esc(z.advice)}</p>` : ''}
      ${z.efficiency.length >= 3 ? `<div class="card-title" style="margin:16px 0 4px">Aerobe Effizienz (Meter pro Herzschlag)${z.efficiency_trend_pct != null ? ` · <span style="color:${z.efficiency_trend_pct >= 0 ? 'var(--good)' : 'var(--warning)'}">${z.efficiency_trend_pct > 0 ? '+' : ''}${fmt(z.efficiency_trend_pct, 1)} %</span>` : ''}</div>
        <div class="chart-box short"><canvas id="ch-eff" role="img" aria-label="Aerobe Effizienz"></canvas></div>
        <p class="small muted" style="margin:6px 0 0">Steigt der Wert, läufst du bei gleichem Puls schneller – du wirst fitter.</p>` : ''}
    </section>`;
  }
  function drawEfficiency(z) {
    if (!z || z.efficiency.length < 3) return;
    const c = C();
    const o = D.baseOptions();
    o.plugins.tooltip.displayColors = false;
    o.plugins.tooltip.callbacks = { label: (ctx) => `${fmt(ctx.parsed.y, 2)} m/Schlag` };
    D.chart(document.getElementById('ch-eff'), { type: 'line', data: { labels: z.efficiency.map((x) => parseDay(x.day).toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric' })),
      datasets: [{ data: z.efficiency.map((x) => x.value), borderColor: c.s2, backgroundColor: c.s2, borderWidth: 2, pointRadius: 2, tension: 0.3 }] }, options: o });
  }

  // ------------------------------------------------------------------ Lauf: km-Splits & Runden (von der Uhr)
  function runSection(r) {
    if (!r) return '';
    if (!r.has_watch_data) {
      return `<section class="card fade-in"><div class="card-title">${ico('run', 'sm')}Kilometer-Splits</div>
        <p class="small muted" style="margin:8px 0 0">Für Splits, Runden, Kadenz und Höhenmeter den Lauf <b>auf der Charge 6 starten</b> (Übung „Laufen“). Die Strava-App kann parallel weiterlaufen – dirks3n zählt den Lauf nur einmal.</p></section>`;
    }
    const c = C();
    const chips = [
      r.cadence ? ['steps', `${r.cadence} Schritte/min`] : null,
      r.elev_m != null ? ['up', `${fmt(r.elev_m)} Hm`] : null,
      r.stride_cm ? ['run', `${fmt(r.stride_cm / 100, 2)} m Schrittlänge`] : null,
      r.ground_ms ? ['timer', `${r.ground_ms} ms Bodenkontakt`] : null,
      r.vo2max ? ['gauge', `VO₂max ${fmt(r.vo2max, 1)}`] : null,
      r.pauses ? ['pause', `${r.pauses} Pause${r.pauses > 1 ? 'n' : ''}`] : null,
    ].filter(Boolean);
    const sm = r.summary || {};
    const full = r.splits.filter((x) => x.pace_s);
    const fastest = full.length ? Math.min(...full.map((x) => x.pace_s)) : 0;
    const slowest = full.length ? Math.max(...full.map((x) => x.pace_s)) : 0;
    const barW = (p) => slowest === fastest ? 80 : 35 + ((slowest - p) / (slowest - fastest)) * 65;
    const lapFast = r.laps.length ? r.laps.filter((l) => l.pace_s).map((l) => l.pace_s).sort((a, b) => a - b) : [];
    const lapMedian = lapFast.length ? lapFast[Math.floor(lapFast.length / 2)] : 0;
    return `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('run', 'sm')}Kilometer-Splits</div>${r.gps ? '<span class="tag">GPS</span>' : ''}</div>
      ${chips.length ? `<div class="chips" style="margin-top:0">${chips.map(([i, t]) => `<span class="chip">${ico(i)}<b>${esc(t)}</b></span>`).join('')}</div>` : ''}
      ${sm.fastest ? `<div class="stat-line" style="margin:0 0 10px"><span>schnellster km <b>#${sm.fastest.no} · ${esc(sm.fastest.pace)}</b></span><span>langsamster <b>#${sm.slowest.no} · ${esc(sm.slowest.pace)}</b></span>
        <span>${sm.negative_split ? `<b>2. Hälfte ${Math.abs(sm.half_diff_s)} s/km schneller</b>` : (sm.half_diff_s > 3 ? `2. Hälfte <b>${sm.half_diff_s} s/km langsamer</b>` : '<b>gleichmäßige Hälften</b>')}</span><span>Tempo <b>${esc(sm.evenness)}</b></span></div>` : ''}
      ${r.splits.length ? `<table class="data"><thead><tr><th>km</th><th style="width:45%">Pace</th><th>Zeit</th><th>Puls</th>${r.splits.some((x) => x.elev_m != null) ? '<th>Hm</th>' : ''}</tr></thead><tbody>
        ${r.splits.map((x) => `<tr><td>${x.km && x.km < 0.95 ? fmt(x.km, 2) : x.no}</td>
          <td><div style="display:flex;align-items:center;gap:6px"><div style="flex:1;height:8px;border-radius:4px;background:var(--surface-3);overflow:hidden"><i style="display:block;height:100%;width:${x.pace_s ? barW(x.pace_s) : 0}%;background:${x.pace_s === fastest ? c.s2 : c.s4};border-radius:4px"></i></div><b>${esc(x.pace || '–')}</b></div></td>
          <td>${esc(x.time)}</td><td>${x.hr ?? '–'}</td>${r.splits.some((y) => y.elev_m != null) ? `<td>${x.elev_m != null ? fmt(x.elev_m) : '–'}</td>` : ''}</tr>`).join('')}</tbody></table>`
        : '<p class="small muted" style="margin:0">Kürzer als 1 km – keine Splits.</p>'}
      ${r.laps.length > 1 ? `<div class="card-title" style="margin:16px 0 6px">${ico('flag', 'sm')}Runden (auf der Uhr gedrückt)</div>
        <table class="data"><thead><tr><th>#</th><th>Dauer</th><th>Strecke</th><th>Pace</th><th>Puls</th></tr></thead><tbody>
        ${r.laps.map((l) => `<tr${l.pace_s && l.pace_s < lapMedian - 20 ? ' style="font-weight:700"' : ''}><td>${l.no}</td><td>${esc(l.time)}</td><td>${l.km != null ? fmt(l.km * 1000) + ' m' : '–'}</td><td>${esc(l.pace || '–')}</td><td>${l.hr ?? '–'}</td></tr>`).join('')}</tbody></table>
        <p class="small muted" style="margin:6px 0 0">Fett = schnelle Runden (z. B. Intervalle).</p>` : ''}
    </section>`;
  }

  // ------------------------------------------------------------------ Übung im Verlauf
  async function renderExercise(id) {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const d = await api('exercise_progress', { params: { id } });
    const c = C();
    const e = d.exercise;
    const s = d.sessions;
    $app.innerHTML = `${topbar()}
      <button class="backlink" type="button">${ico('prev', 'sm')}Zurück</button>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">${esc(e.body_parts || 'Übung')}</div><h1 style="font-size:28px">${esc(e.name)}</h1>
        <div class="small muted" style="margin-top:4px">${esc([e.muscles, e.equipment].filter(Boolean).join(' · '))}</div></div></header>
      <div class="mini-grid" style="margin-bottom:14px">
        <div><b>${d.records.top_weight != null ? kg(d.records.top_weight) : '–'}</b><span>max. kg</span></div>
        <div><b>${d.records.e1rm != null ? kg(d.records.e1rm) : '–'}</b><span>1RM geschätzt</span></div>
        <div><b>${d.records.sessions}</b><span>Einheiten</span></div>
      </div>
      ${s.length >= 2 ? `<section class="card"><div class="card-head"><div class="card-title">${ico('chart', 'sm')}Entwicklung</div></div>
        <div class="chart-box"><canvas id="ch-ex" role="img" aria-label="Verlauf"></canvas></div>
        <div class="legend"><span><i style="background:${c.s1}"></i>1RM geschätzt</span><span><i style="background:${c.s2}"></i>schwerster Satz</span><span><i style="background:${alpha(c.s3, 0.35)}"></i>Volumen</span></div></section>` : '<section class="card"><p class="small muted" style="margin:0">Ab zwei Einheiten siehst du hier deinen Verlauf.</p></section>'}
      <section class="card"><div class="card-head"><div class="card-title">${ico('clock', 'sm')}Einheiten</div></div>
        <table class="data"><thead><tr><th>Datum</th><th>bester Satz</th><th>1RM ≈</th><th>Volumen</th></tr></thead><tbody>
        ${[...s].reverse().map((x) => `<tr><td>${esc(dayLabel(x.day, { day: 'numeric', month: 'short', year: '2-digit' }))}</td><td>${esc(x.best_set)}</td><td>${x.e1rm ? kg(x.e1rm) : '–'}</td><td>${fmt(x.volume)}</td></tr>`).join('')}</tbody></table></section>
      <section class="card"><div class="card-title" style="margin-bottom:10px">Soll der Coach diese Übung einplanen?</div>
        <div class="pref"><button class="btn" data-v="1" aria-pressed="${e.preference > 0}">${ico('thumbup', 'sm')}Gerne</button><button class="btn" data-v="0" aria-pressed="${e.preference === 0}">Automatisch</button><button class="btn" data-v="-1" aria-pressed="${e.preference < 0}">${ico('thumbdown', 'sm')}Lieber nicht</button></div></section>`;
    $app.querySelector('.backlink').addEventListener('click', () => history.back());
    $app.querySelectorAll('.pref [data-v]').forEach((b) => b.addEventListener('click', async () => {
      await post('exercise_pref', { id, preference: Number(b.dataset.v) });
      $app.querySelectorAll('.pref [data-v]').forEach((x) => x.setAttribute('aria-pressed', x === b));
      toast('Gemerkt');
    }));
    if (s.length >= 2) {
      const o = D.baseOptions();
      D.chart(document.getElementById('ch-ex'), {
        data: { labels: s.map((x) => parseDay(x.day).toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric' })), datasets: [
          { type: 'line', label: '1RM', data: s.map((x) => x.e1rm || null), borderColor: c.s1, backgroundColor: c.s1, borderWidth: 2, pointRadius: 2, tension: 0.3, yAxisID: 'y' },
          { type: 'line', label: 'schwerster Satz', data: s.map((x) => x.top_weight || null), borderColor: c.s2, backgroundColor: c.s2, borderWidth: 2, pointRadius: 2, tension: 0.3, borderDash: [5, 4], yAxisID: 'y' },
          { type: 'bar', label: 'Volumen', data: s.map((x) => x.volume), backgroundColor: alpha(c.s3, 0.25), yAxisID: 'y2', maxBarThickness: 14 },
        ] },
        options: { ...o, scales: { x: o.scales.x, y: { ...o.scales.y, position: 'left' }, y2: { ...o.scales.y, position: 'right', grid: { display: false } } },
          plugins: { ...o.plugins, tooltip: { ...o.plugins.tooltip, callbacks: { label: (ctx) => `${ctx.dataset.label}: ${fmt(ctx.parsed.y, ctx.datasetIndex === 2 ? 0 : 1)} kg` } } } },
      });
    }
  }

  Object.assign(D, { trainHistory: renderTraining, trainWorkout: renderWorkout, trainExercise: renderExercise });
})();
