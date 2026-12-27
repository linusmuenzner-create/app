/* dirks3n – Update 16: Training-Tab neu (Heute mit Wochenring, Plan Woche/Monat, Läufe, Belastung & Erholung, Wochenberichte) */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, fmt, toast, api, post, ico, topbar, sheet, closeSheet, dayLabel, addDays, today, parseDay } = D;
  const nf = (v, d = 0) => (v == null || Number.isNaN(Number(v)) ? '–' : Number(v).toLocaleString('de-DE', { minimumFractionDigits: d, maximumFractionDigits: d }));
  const pace = (s) => (s ? `${Math.floor(s / 60)}:${String(Math.round(s % 60)).padStart(2, '0')}` : '–');
  const dtxt = (d, o = { day: 'numeric', month: 'short' }) => (d ? new Date(d + 'T12:00:00').toLocaleDateString('de-DE', o) : '');
  const T = () => D.TRAINING_NAV;
  const head = (title, active, intro = '') => `${topbar()}<header class="page-h"><div class="eyebrow">Training</div><h1>${esc(title)}</h1>${intro ? `<p>${esc(intro)}</p>` : ''}</header>${D.subnav(T(), active)}`;
  const errBox = (e, again) => { $app.innerHTML = topbar() + D.ui.error(e.message); const b = document.getElementById('stRetry'); if (b) b.onclick = again; };
  const chart = (id, opts) => { const el = document.getElementById(id); if (el && D.explore && opts.labels.length) D.explore.xchart(el, opts); };
  const mondayOf = (d) => addDays(d, -((parseDay(d).getDay() + 6) % 7));
  const KINDS = ['Kraft', 'Lauf', 'Intervalle', 'Yoga/Mobilität', 'Plyometrik', 'Calisthenics', 'Boxen', 'Aktive Erholung'];
  const NEEDS_ITEMS = ['Kraft', 'Plyometrik', 'Calisthenics', 'Lauf', 'Intervalle', 'Boxen'];
  function csv(rows, name) {
    const s = rows.map((r) => r.map((v) => { const x = v == null ? '' : String(v); return /[;"\n]/.test(x) ? `"${x.replace(/"/g, '""')}"` : x; }).join(';')).join('\n');
    const url = URL.createObjectURL(new Blob(['\ufeff' + s], { type: 'text/csv;charset=utf-8' }));
    const a = document.createElement('a'); a.href = url; a.download = name; document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 2000);
  }
  const csvBtn = (id) => `<button class="pill sm" type="button" id="${id}">${ico('download', 'sm')}CSV</button>`;
  const onCsv = (id, fn) => { const b = document.getElementById(id); if (b) b.onclick = fn; };
  const info = (title, text) => `<button class="an-info" type="button" data-info16="${esc(title)}" data-text="${esc(text)}" aria-label="So wird ${esc(title)} berechnet">${ico('info', 'sm')}</button>`;
  const bindInfo = () => $app.querySelectorAll('[data-info16]').forEach((b) => b.addEventListener('click', (e) => {
    e.preventDefault(); e.stopPropagation();
    sheet(`<h2>${esc(b.dataset.info16)}</h2><p class="secondary" style="white-space:pre-line">${esc(b.dataset.text)}</p><button class="btn block" type="button" id="i16x">Schließen</button>`, (el) => { el.querySelector('#i16x').onclick = () => closeSheet(); });
  }));
  /** Wert mit Vergleich zum Vorzeitraum */
  const delta = (cur, prev, opts = {}) => {
    if (cur == null || prev == null || prev === 0) return '<span class="cmp">kein Vergleich</span>';
    const d = cur - prev; const good = opts.lowerBetter ? d < 0 : d > 0;
    const txt = opts.fmt ? opts.fmt(Math.abs(d)) : nf(Math.abs(d), opts.dec || 0);
    if (Math.abs(d) < (opts.tol || 0.0001)) return '<span class="cmp">wie davor</span>';
    return `<span class="cmp ${opts.neutral ? '' : good ? 'lv-good' : 'lv-warn'}">${d > 0 ? '+' : '−'}${txt}${opts.unit ? ' ' + opts.unit : ''} zum Vorzeitraum</span>`;
  };
  const kpi = (label, val, unit, cmp) => `<div class="ktile"><span class="eyebrow">${esc(label)}</span><div class="h-num">${val}${unit ? `<small>${esc(unit)}</small>` : ''}</div>${cmp || ''}</div>`;

  // ================================================================== Wochenring
  function ring(r) {
    const R = [46, 34]; const pct = [r.pct, r.load_pct];
    const lab = `Diese Woche: ${r.done} von ${r.planned} geplanten Einheiten erledigt${r.load_goal ? `, Last ${r.load} von etwa ${r.load_goal}` : ''}`;
    return `<svg class="wring" viewBox="0 0 110 110" role="img" aria-label="${esc(lab)}">${R.map((rad, i) => { const c = 2 * Math.PI * rad; const p = pct[i] == null ? 0 : Math.max(0, Math.min(100, pct[i]));
      return `<circle class="wt" cx="55" cy="55" r="${rad}"/><circle class="wv w${i}" cx="55" cy="55" r="${rad}" stroke-dasharray="${c.toFixed(1)}" stroke-dashoffset="${(c * (1 - p / 100)).toFixed(1)}" transform="rotate(-90 55 55)"/>`; }).join('')}</svg>`;
  }
  function weekCard(r, targetsBtn) {
    const loads = r.days.map((x) => x.load);
    const max = Math.max(1, ...loads.filter((v) => v != null));
    return `<section class="card in16"><div class="card-head"><div class="card-title">${ico('target', 'sm')}Diese Woche</div>${targetsBtn ? `<button class="btn sm ghost" type="button" id="tgEdit16">${ico('edit', 'sm')}Ziele</button>` : ''}</div>
      <div class="wring-wrap">${ring(r)}<div class="wring-leg">
        <div><i class="w0"></i><span>Einheiten</span><b class="num">${r.done}<small>/${r.planned}</small></b></div>
        <div><i class="w1"></i><span>Last</span><b class="num">${nf(r.load)}<small>${r.load_goal ? '/' + nf(r.load_goal) : ''}</small></b></div>
        <p class="small muted">${esc(r.load_text)}</p></div></div>
      <div class="wbars" role="img" aria-label="Last je Tag: ${r.days.map((x) => `${x.wd} ${x.load == null ? 'keine Daten' : nf(x.load)}`).join(', ')}">${r.days.map((x) => `<div class="${x.today ? 'today' : x.future ? 'future' : x.done && x.done >= x.planned && x.planned ? 'done' : ''}">
        <span class="bar"><i style="height:${x.load == null ? 0 : Math.max(6, Math.round(x.load / max * 100))}%"></i></span><span class="wd">${esc(x.wd)}</span><span class="pl">${x.planned ? `${x.done}/${x.planned}` : ''}</span></div>`).join('')}</div></section>`;
  }

  // ================================================================== Training > Heute
  async function renderToday() {
    $app.innerHTML = head('Training', '#/training') + D.ui.skeleton([220, 200, 160]);
    let r; let hub;
    try { [r, hub] = await Promise.all([api('train_ring'), api('training_hub')]); } catch (e) { return errBox(e, renderToday); }
    const t = r.today; const L = hub.load; const ch = hub.challenge;
    const mob = (hub.rings || []).find((x) => /mobil/i.test(x.label));
    const draw = () => {
      $app.innerHTML = `${head('Training', '#/training')}
      ${weekCard(r, !!D.trainTargetsSheet)}
      <section class="card in16"><div class="card-head"><div class="card-title">${ico('calendar', 'sm')}Heute ansteht</div>${t.total ? `<span class="small secondary">${t.done} von ${t.total} erledigt</span>` : ''}</div>
        ${t.units.length ? t.units.map((u) => D.home.unitHtml(u, today())).join('') : '<p class="secondary" style="margin:0">Heute ist kein Training geplant. Erholung zählt auch.</p>'}
        ${t.extra.length ? `<div class="eyebrow" style="margin:14px 0 4px">Zusätzlich erledigt</div>${t.extra.map((x) => `<a class="zrow" href="#/training/w/${x.id}"><span class="grow"><span class="t">${esc(x.activity)}</span><span class="s" style="display:block">${esc(x.start || '')} · ${x.duration_min} min${x.avg_hr ? ' · Puls ' + x.avg_hr : ''} · ${esc(x.source)}</span></span><span class="v">${x.score != null ? x.score : ''}</span></a>`).join('')}` : ''}
        <p class="small muted" style="margin:10px 0 0">Nach dem Training erkennt die App die Einheit selbst (Garmin, Strava, Lyfta: gleicher Tag, passende Art und Dauer). Die ausführliche Bewertung zeigt Dauer, Intensität, Zonen, Last, Vergleich und Erholung.</p></section>
      <section class="card in16"><div class="card-head"><div class="card-title">${ico('lotus', 'sm')}Mobility</div><a class="small" href="#/yoga">Alle Übungen</a></div>
        ${mob ? `<p style="margin:0 0 8px"><b class="num">${nf(mob.value)}</b> von ${nf(mob.goal)} Minuten diese Woche</p><div class="pbar"><i style="width:${Math.min(100, mob.pct)}%"></i></div>` : '<p class="secondary" style="margin:0">Noch kein Wochenziel für Mobility.</p>'}
        <div class="row" style="margin-top:12px;gap:8px;flex-wrap:wrap"><a class="btn primary" href="#/yoga">Mobility starten</a></div></section>
      <a class="card in16" href="#/training/last" style="display:block;color:inherit"><div class="card-head"><div class="card-title">${ico('gauge', 'sm')}Belastung & Erholung</div>${ico('next', 'sm chev')}</div>
        <div class="mini-grid"><div><b>${L.readiness.score ?? '–'}</b><span>Bereitschaft</span></div><div><b>${fmt(L.acute)}</b><span>Last 7 Tage</span></div><div><b>${fmt(L.chronic)}</b><span>Ø 4 Wochen</span></div></div>
        <p class="secondary" style="margin:10px 0 0">${esc(L.text)}.</p></a>
      <section class="card in16"><div class="card-head"><div class="card-title">${ico('flag', 'sm')}Monats-Challenge</div><span class="tag">${ch.done ? 'geschafft' : `noch ${ch.days_left} Tage`}</span></div>
        <div class="ms-top"><b>${esc(ch.label)}</b><span class="num"><b>${fmt(ch.value, ch.unit === 'km' ? 1 : 0)}</b> / ${fmt(ch.goal)}${ch.unit ? ' ' + ch.unit : ''}</span></div>
        <div class="pbar ${ch.done ? 'ok' : ''}"><i style="width:${Math.min(100, ch.pct)}%"></i></div><p class="small muted" style="margin:8px 0 0">Ziel: ${esc(ch.basis)}.</p></section>`;
      const tg = document.getElementById('tgEdit16'); if (tg) tg.onclick = () => D.trainTargetsSheet(hub.targets, renderToday);
      $app.querySelectorAll('.tt-fix').forEach((b) => b.addEventListener('click', () => D.home.fixUnit(t, today(), b.dataset.uid, (nt) => { r.today = nt; renderToday(); })));
    };
    draw();
    state.onRefresh = renderToday;
  }

  // ================================================================== Plan: Woche | Monat | Vorlagen
  const planSeg = (mode) => `<div class="seg16" role="tablist">${[['woche', 'Woche'], ['monat', 'Monat'], ['vorlagen', 'Vorlagen']].map(([k, l]) => `<a role="tab" href="#/training/plan/${k}" aria-selected="${mode === k}">${l}</a>`).join('')}</div>`;
  function renderPlan(args = []) {
    const mode = args[0] || state.planMode || 'woche';
    state.planMode = mode;
    if (mode === 'vorlagen') return D.trainPlanTemplates ? D.trainPlanTemplates() : renderWeek();
    if (mode === 'monat') return renderMonth();
    return renderWeek();
  }
  function draftsHtml(drafts) {
    if (!drafts || !drafts.length) return '';
    return `<section class="card in16"><div class="card-head"><div class="card-title">${ico('chat', 'sm')}Entwürfe vom Coach</div></div>
      ${drafts.map((c) => `<div class="an-draft"><div class="grow">${c.items.map((i) => `<div><b>${esc(i.op_label)}</b> · ${esc(dtxt(i.day, { weekday: 'short', day: 'numeric', month: 'short' }))}<div class="small secondary">${esc(i.text)}</div></div>`).join('')}</div>
        <div class="row" style="gap:8px"><button class="pill sm" type="button" data-dec16="${c.id}" data-acc="0">Ablehnen</button><button class="pill sm solid" type="button" data-dec16="${c.id}" data-acc="1">Übernehmen</button></div></div>`).join('')}
      <p class="small muted">Zusätzliche Einheiten kommen vom Coach nur als Entwurf. Erst „Übernehmen“ trägt sie ein. Pflicht-Einheiten werden nie verändert.</p></section>`;
  }
  function bindDrafts(after) {
    $app.querySelectorAll('[data-dec16]').forEach((b) => b.addEventListener('click', async () => {
      b.disabled = true;
      try { await post('plan_change', { id: Number(b.dataset.dec16), accept: b.dataset.acc === '1' }); toast(b.dataset.acc === '1' ? 'Übernommen' : 'Abgelehnt'); after(); } catch (e) { toast(e.message, 5000); b.disabled = false; }
    }));
  }
  async function moveUnit(day, nr, toDay, after) {
    if (day === toDay) return;
    try { await post('plan_ops', { ops: [{ op: 'move_session', day, session: nr, to_day: toDay }], reason: 'In der App verschoben', day }); toast('Verschoben. Rückgängig im Coach-Verlauf.'); after(); }
    catch (e) { toast(e.message, 6000); }
  }
  function moveSheet(day, nr, title, after) {
    const days = []; for (let i = 0; i < 14; i++) { const d = addDays(today(), i); if (d !== day) days.push(d); }
    sheet(`<h3>„${esc(title)}“ verschieben</h3><p class="small secondary">Neuer Tag (die nächsten 14 Tage). Pflicht-Einheiten lassen sich hier nicht verschieben.</p>
      <div class="opts">${days.map((d) => `<button type="button" class="opt" data-to="${d}"><span>${esc(dtxt(d, { weekday: 'long', day: 'numeric', month: 'long' }))}</span></button>`).join('')}</div>`,
    (el) => el.querySelectorAll('[data-to]').forEach((b) => b.addEventListener('click', () => { closeSheet(); moveUnit(day, nr, b.dataset.to, after); })));
  }
  function newUnitSheet(day, after) {
    const max = addDays(today(), 28);
    sheet(`<h3>Neue Einheit</h3><form id="nu16" class="evform"><div class="group">
      <div class="cell"><span class="grow">Tag</span><input name="day" type="date" min="${today()}" max="${max}" value="${day && day >= today() ? day : today()}" required></div>
      <div class="cell"><span class="grow">Art</span><select name="kind">${KINDS.map((k) => `<option>${esc(k)}</option>`).join('')}</select></div>
      <div class="cell"><span class="grow">Dauer (min)</span><input name="minutes" type="number" min="5" max="180" value="45" style="width:90px"></div>
      <div class="cell"><span class="grow">Intensität</span><select name="intensity"><option>leicht</option><option selected>mittel</option><option>hart</option></select></div>
      <div class="cell"><span class="grow">Uhrzeit (optional)</span><input name="time" type="time"></div>
      <div class="cell" style="display:block"><span class="small secondary">Übungen oder Blöcke, eine pro Zeile (bei Kraft, Lauf, Intervallen nötig)</span><textarea name="items" rows="3" style="width:100%"></textarea></div></div>
      <button class="btn primary block">Einplanen</button></form>`, (el) => el.querySelector('#nu16').addEventListener('submit', async (e) => {
      e.preventDefault(); const f = e.target; const items = f.items.value.split('\n').map((x) => x.trim()).filter(Boolean);
      if (NEEDS_ITEMS.includes(f.kind.value) && !items.length) return toast('Bitte mindestens eine Übung oder einen Block eintragen');
      try { await post('plan_ops', { ops: [{ op: 'add_session', day: f.day.value, kind: f.kind.value, minutes: Number(f.minutes.value), intensity: f.intensity.value, time: f.time.value, items }], reason: 'In der App angelegt', day: f.day.value }); closeSheet(); toast('Eingeplant'); after(); }
      catch (ex) { toast(ex.message, 6000); }
    }));
  }
  function unitRow(u, day) {
    const meta = [u.time ? `${u.time}${u.end ? '–' + u.end : ''}` : null, u.duration_min ? `${u.duration_min} min` : null, u.intensity || null].filter(Boolean).join(' · ');
    return `<div class="pu ${u.duty ? 'is-duty' : ''}" ${u.movable ? `draggable="true" data-drag="${day}|${u.nr}"` : ''}>
      <span class="grow"><b>${esc(u.title)}</b><span class="small secondary" style="display:block">${esc(meta)}${u.duty ? ` · <span class="duty">${ico('shield', 'sm')}Pflicht, fest</span>` : ''}${u.match ? ' · Spiel' : ''}</span></span>
      ${u.movable ? `<button type="button" class="iconbtn sm" data-mv="${day}|${u.nr}|${esc(u.title)}" aria-label="${esc(u.title)} verschieben">${ico('swap', 'sm')}</button>` : ''}</div>`;
  }
  function bindDrag(after) {
    let src = null;
    $app.querySelectorAll('[data-drag]').forEach((el) => el.addEventListener('dragstart', (e) => { src = el.dataset.drag; e.dataTransfer.setData('text/plain', src); el.classList.add('dragging'); }));
    $app.querySelectorAll('[data-drop]').forEach((el) => {
      el.addEventListener('dragover', (e) => { if (src && el.dataset.drop >= today()) { e.preventDefault(); el.classList.add('drop-on'); } });
      el.addEventListener('dragleave', () => el.classList.remove('drop-on'));
      el.addEventListener('drop', (e) => { e.preventDefault(); el.classList.remove('drop-on'); if (!src) return; const [d, nr] = src.split('|'); src = null; moveUnit(d, Number(nr), el.dataset.drop, after); });
    });
    $app.querySelectorAll('[data-mv]').forEach((b) => b.addEventListener('click', () => { const [d, nr, title] = b.dataset.mv.split('|'); moveSheet(d, Number(nr), title, after); }));
  }
  async function renderWeek() {
    const mon = state.planWeek || mondayOf(today());
    $app.innerHTML = head('Plan', '#/training/plan') + planSeg('woche') + D.ui.skeleton([300, 160]);
    let d; try { d = await api('train_plan', { params: { from: mon, to: addDays(mon, 6) } }); } catch (e) { return errBox(e, renderWeek); }
    const w = d.weeks[0] || { planned: 0, planned_min: 0, duty: 0, load: null };
    const conf = d.days.reduce((n, x) => n + x.conflicts.length, 0);
    $app.innerHTML = `${head('Plan', '#/training/plan')}${planSeg('woche')}
      <div class="row" style="justify-content:space-between;margin:4px 0 10px;gap:8px">
        <button class="btn sm ghost" data-wk="-7">${ico('prev', 'sm')}Vorher</button><b>${esc(dtxt(mon))} – ${esc(dtxt(addDays(mon, 6)))}</b>
        <button class="btn sm ghost" data-wk="7">Nächste${ico('next', 'sm')}</button></div>
      <div class="ktiles">${kpi('Geplant', w.planned, w.planned === 1 ? 'Einheit' : 'Einheiten')}${kpi('Minuten', nf(w.planned_min), 'min')}${kpi('Pflicht', w.duty, 'fest')}${kpi('Last erledigt', w.load == null ? 'keine Daten' : nf(w.load), w.load == null ? '' : 'Punkte')}</div>
      ${conf ? `<div class="alert" style="margin-top:12px"><span>${conf} ${conf === 1 ? 'Konflikt' : 'Konflikte'} in dieser Woche, unten markiert.</span></div>` : ''}
      ${draftsHtml(d.drafts)}
      <section class="card in16" style="padding:4px 0">${d.days.map((x) => `<div class="pday ${x.day === today() ? 'is-today' : ''} ${x.day < today() ? 'past' : ''}" data-drop="${x.day}">
        <div class="wday-d"><span>${esc(dayLabel(x.day, { weekday: 'short' }))}</span><b>${parseDay(x.day).getDate()}</b></div>
        <div class="grow">${x.units.map((u) => unitRow(u, x.day)).join('') || '<span class="small muted">frei</span>'}
          ${x.conflicts.map((c) => `<p class="small lv-warn" style="margin:4px 0 0">${esc(c)}</p>`).join('')}
          ${x.load != null && x.load > 0 ? `<span class="small muted">Last erledigt: ${nf(x.load)}</span>` : ''}</div></div>`).join('')}</section>
      <div class="row" style="gap:8px;flex-wrap:wrap"><button class="btn primary" type="button" id="nu16b">${ico('plus', 'sm')}Neue Einheit</button><a class="btn" href="#/training/verein">Vereinsplan (Pflicht)</a><a class="btn ghost" href="#/coach">Coach fragen</a></div>
      <p class="small muted">Verschieben: Einheit ziehen (iPad, Computer) oder auf ${ico('swap', 'sm')} tippen. Pflicht-Einheiten des Vereins sind fest und lassen sich nur unter Vereinsplan mit den Wochen-Regeln verschieben.</p>`;
    $app.querySelectorAll('[data-wk]').forEach((b) => b.addEventListener('click', () => { state.planWeek = addDays(mon, Number(b.dataset.wk)); renderWeek(); }));
    document.getElementById('nu16b').onclick = () => newUnitSheet(mon > today() ? mon : today(), renderWeek);
    bindDrag(renderWeek); bindDrafts(renderWeek);
    state.onRefresh = renderWeek;
  }
  async function renderMonth() {
    const base = state.planMonth || today().slice(0, 7) + '-01';
    const first = mondayOf(base);
    const monthEnd = `${base.slice(0, 7)}-${String(new Date(Number(base.slice(0, 4)), Number(base.slice(5, 7)), 0).getDate()).padStart(2, '0')}`;
    const end = addDays(mondayOf(monthEnd), 6);
    $app.innerHTML = head('Plan', '#/training/plan') + planSeg('monat') + D.ui.skeleton([360]);
    let d; try { d = await api('train_plan', { params: { from: first, to: end } }); } catch (e) { return errBox(e, renderMonth); }
    const byDay = Object.fromEntries(d.days.map((x) => [x.day, x]));
    const shift = (n) => { const y = Number(base.slice(0, 4)); const m = Number(base.slice(5, 7)) - 1 + n; const dt = new Date(y, m, 1); state.planMonth = `${dt.getFullYear()}-${String(dt.getMonth() + 1).padStart(2, '0')}-01`; renderMonth(); };
    const title = new Date(base + 'T12:00:00').toLocaleDateString('de-DE', { month: 'long', year: 'numeric' });
    let grid = '';
    d.weeks.forEach((w) => {
      grid += `<div class="mrow">`;
      for (let i = 0; i < 7; i++) {
        const day = addDays(w.monday, i); const x = byDay[day] || { units: [], level: 0, conflicts: [] };
        const out = day.slice(0, 7) !== base.slice(0, 7);
        grid += `<button type="button" class="mcell lv${x.level} ${out ? 'out' : ''} ${day === today() ? 'is-today' : ''}" data-mday="${day}" aria-label="${esc(dtxt(day, { weekday: 'long', day: 'numeric', month: 'long' }))}: ${x.units.length} geplant${x.load != null ? ', Last ' + nf(x.load) : ''}${x.conflicts.length ? ', Konflikt' : ''}">
          <span class="dn">${parseDay(day).getDate()}</span><span class="dots">${x.units.slice(0, 3).map((u) => `<i class="${u.duty ? 'duty' : ''}"></i>`).join('')}</span>${x.conflicts.length ? '<span class="cf" aria-hidden="true">!</span>' : ''}</button>`;
      }
      grid += `<div class="msum">Woche: Last <b class="num">${w.load == null ? 'keine Daten' : nf(w.load)}</b> · ${w.planned} geplant${w.duty ? ` (${w.duty} Pflicht)` : ''}</div></div>`;
    });
    $app.innerHTML = `${head('Plan', '#/training/plan')}${planSeg('monat')}
      <div class="row" style="justify-content:space-between;margin:4px 0 10px;gap:8px"><button class="btn sm ghost" data-mo="-1">${ico('prev', 'sm')}Vorher</button><b>${esc(title)}</b><button class="btn sm ghost" data-mo="1">Nächster${ico('next', 'sm')}</button></div>
      <section class="card in16"><div class="mhead">${['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'].map((x) => `<span>${x}</span>`).join('')}</div>${grid}
        <div class="mleg small secondary"><span><i class="lv1"></i>wenig</span><span><i class="lv2"></i>mittel</span><span><i class="lv3"></i>viel Last</span><span><i class="dot"></i>geplant</span><span><i class="dot duty"></i>Pflicht</span></div>
        <p class="small secondary" style="margin:10px 0 0">Trend der Wochenlast: <b>${esc(d.trend || 'zu wenige Wochen')}</b>. Farbstufen nach deinen eigenen Tageswerten in diesem Zeitraum (Drittel).</p></section>
      ${draftsHtml(d.drafts)}
      <div class="row" style="gap:8px"><button class="btn primary" type="button" id="nu16m">${ico('plus', 'sm')}Neue Einheit</button></div>`;
    $app.querySelectorAll('[data-mo]').forEach((b) => b.addEventListener('click', () => shift(Number(b.dataset.mo))));
    $app.querySelectorAll('[data-mday]').forEach((b) => b.addEventListener('click', () => {
      const x = byDay[b.dataset.mday];
      sheet(`<h3>${esc(dtxt(x.day, { weekday: 'long', day: 'numeric', month: 'long' }))}</h3>
        ${x.units.length ? x.units.map((u) => unitRow(u, x.day)).join('') : '<p class="secondary">Nichts geplant.</p>'}
        ${x.conflicts.map((c) => `<p class="small lv-warn">${esc(c)}</p>`).join('')}
        <p class="small secondary">Last erledigt: ${x.load == null ? 'keine Daten' : nf(x.load)}</p>
        <div class="row" style="gap:8px;flex-wrap:wrap">${x.day >= today() ? '<button class="btn primary" type="button" id="mNew">Neue Einheit</button>' : ''}<a class="btn" href="#/tag/${x.day}">Tag ansehen</a></div>`, (el) => {
        el.querySelectorAll('[data-mv]').forEach((m) => m.addEventListener('click', () => { const [dd, nr, t] = m.dataset.mv.split('|'); closeSheet(); moveSheet(dd, Number(nr), t, renderMonth); }));
        const n = el.querySelector('#mNew'); if (n) n.onclick = () => { closeSheet(); newUnitSheet(x.day, renderMonth); };
      });
    }));
    document.getElementById('nu16m').onclick = () => newUnitSheet(today(), renderMonth);
    bindDrafts(renderMonth);
    state.onRefresh = renderMonth;
  }

  // ================================================================== Läufe
  const PERIODS = [['7t', '7 T'], ['4w', '4 W'], ['3m', '3 M'], ['6m', '6 M'], ['jahr', 'Jahr'], ['alles', 'Alles'], ['frei', 'Frei']];
  async function renderRuns() {
    const p = state.run16 || { p: '3m', type: '' };
    $app.innerHTML = head('Läufe', '#/training/laeufe') + D.ui.skeleton([120, 220, 260]);
    const params = { p: p.p }; if (p.p === 'frei') { params.from = p.from; params.to = p.to; } if (p.type) params.type = p.type;
    let d; try { d = await api('laeufe16', { params }); } catch (e) { return errBox(e, renderRuns); }
    const k = d.kpis; const pk = d.prev.kpis; const tr = d.trends;
    const per = `${dtxt(d.period.from, { day: 'numeric', month: 'short', year: 'numeric' })} – ${dtxt(d.period.to, { day: 'numeric', month: 'short', year: 'numeric' })}`;
    const V = { verbessert: 'lv-good', verschlechtert: 'lv-warn', stagniert: '', 'zu wenige Daten': 'muted' };
    const types = Object.entries(d.types);
    $app.innerHTML = `${head('Läufe', '#/training/laeufe', 'Garmin und Strava zusammengeführt. Steigungen herausgerechnet (GAP).')}
      <div class="chipsrow" role="group" aria-label="Zeitraum">${PERIODS.map(([v, l]) => `<button type="button" data-per="${v}" aria-pressed="${p.p === v}">${l}</button>`).join('')}</div>
      <p class="small secondary" style="margin:6px 0 0">${esc(per)}${d.period.key !== 'alles' ? ` · Vergleich mit ${esc(dtxt(d.prev.from))} – ${esc(dtxt(d.prev.to))}` : ''}</p>
      ${!k.n ? `<section class="card">${D.ui.empty({ icon: 'run', title: 'Keine Läufe im Zeitraum', text: 'Sobald Garmin oder Strava Läufe liefern, erscheinen hier Kennzahlen und Verläufe.' })}</section>` : `
      <div class="ktiles" style="margin-top:12px">
        ${kpi('Läufe', k.n, '', delta(k.n, pk.n, { neutral: true }))}${kpi('Kilometer', nf(k.km, 1), 'km', delta(k.km, pk.km, { dec: 1, unit: 'km', neutral: true }))}
        ${kpi('Pro Woche', nf(k.km_week, 1), 'km', delta(k.km_week, pk.km_week, { dec: 1, unit: 'km', neutral: true }))}${kpi('Zeit', nf(k.hours, 1), 'h', delta(k.hours, pk.hours, { dec: 1, unit: 'h', neutral: true }))}
        ${kpi('Ø Tempo', pace(k.pace_s), '/km', delta(k.pace_s, pk.pace_s, { lowerBetter: true, fmt: (v) => Math.round(v) + ' s', tol: 1 }))}${kpi('Ø Puls', k.avg_hr ?? '–', 'bpm', delta(k.avg_hr, pk.avg_hr, { neutral: true, unit: 'bpm' }))}
        ${kpi('Effizienz (EF)', nf(k.ef, 2), '', delta(k.ef, pk.ef, { dec: 3, tol: 0.005 }))}${kpi('Entkopplung', k.decoupling == null ? 'keine Daten' : nf(k.decoupling, 1), k.decoupling == null ? '' : '%', delta(k.decoupling, pk.decoupling, { lowerBetter: true, dec: 1, unit: '%' }))}
        ${kpi('VO2max', d.vo2max ? nf(d.vo2max.now, 1) : 'nicht geliefert', '', d.vo2max ? delta(d.vo2max.now, d.vo2max.first, { dec: 1, tol: 0.2 }).replace('zum Vorzeitraum', 'im Zeitraum') : '')}${kpi('Höhenmeter', nf(k.elev), 'm', delta(k.elev, pk.elev, { neutral: true, unit: 'm' }))}
      </div>
      <section class="card in16"><div class="card-head"><div class="card-title">${ico('trend', 'sm')}Verbesserungs-Bilanz</div>${info('Verbesserungs-Bilanz', 'Je Merkmal: erstes gegen letztes Drittel des Zeitraums (Puls bei festem Tempo, Tempo bei festem Puls, EF) oder Zeitraum gegen Vorzeitraum (Entkopplung, 5-km-Bestzeit, Wochenumfang). VO2max: erster gegen letzten Garmin-Wert. Unter 1 % Veränderung gilt als stagniert.')}</div>
        <p style="margin:0 0 8px"><b>${esc(d.balance.text)}</b></p>
        <div class="bal16">${d.balance.items.map((i) => `<div><span>${esc(i.name)}</span><b class="${V[i.verdict] || ''}">${esc(i.verdict)}</b></div>`).join('')}</div></section>
      <section class="card in16"><div class="card-head"><div class="card-title">${ico('check', 'sm')}Easy-Check</div>${info('Easy-Check', 'Lockere Läufe und Dauerläufe (Typ automatisch oder von dir gesetzt): mit Pulsverlauf mindestens 70 % der Zeit in Zone 1 und 2, sonst mittlerer Puls höchstens Obergrenze Zone 2.')}</div>
        <p style="margin:0">${esc(d.easy.text)}</p>${d.easy.too_hard.length ? `<div class="chips" style="margin-top:8px">${d.easy.too_hard.slice(0, 8).map((x) => `<a class="chip" href="#/training/lauf/${x.id}">${esc(dtxt(x.day))} · ${esc(x.why)}</a>`).join('')}</div>` : ''}</section>
      <section class="card in16"><div class="card-head"><div class="card-title">${ico('trophy', 'sm')}Bestzeiten</div>${info('Bestzeiten', 'Schnellster Abschnitt über 1, 5 und 10 km innerhalb eines Laufs, aus der Zeitreihe (Sekundenwerte von Garmin oder Strava). Ohne Zeitreihe keine Bestzeit.')}</div>
        <div class="tbl-wrap"><table class="tbl16"><thead><tr><th>Strecke</th><th>Zeitraum</th><th>Vorzeitraum</th><th>Beste (2 Jahre)</th></tr></thead><tbody>
        ${d.best.map((b, i) => `<tr><td>${esc(b.name)}</td><td>${b.time ? `<a href="#/training/lauf/${b.id}">${esc(b.time)}</a>` : '–'}</td><td>${d.best_prev[i].time || '–'}</td><td>${d.best_all[i].time ? `<a href="#/training/lauf/${d.best_all[i].id}">${esc(d.best_all[i].time)}</a> <small class="muted">${esc(dtxt(d.best_all[i].day))}</small>` : '–'}</td></tr>`).join('')}</tbody></table></div></section>
      <section class="card in16"><div class="card-head"><div class="card-title">${ico('flag', 'sm')}Renn-Prognosen</div>${info('Prognosen', tr.predictions.basis)}</div>
        <div class="tbl-wrap"><table class="tbl16"><thead><tr><th>Strecke</th><th>Garmin</th><th>Eigene Schätzung</th></tr></thead><tbody>${tr.predictions.list.map((x) => `<tr><td>${esc(x.name)}</td><td>${esc(x.garmin_text)}</td><td>${esc(x.own_text || '–')}</td></tr>`).join('')}</tbody></table></div></section>
      <div class="sec-h"><h2>Verläufe</h2></div>
      <section class="card in16"><div class="card-head"><div class="card-title">Wochenkilometer</div>${csvBtn('c16wkCsv')}</div><p class="small ${tr.ramp.level === 'bad' ? 'lv-bad' : tr.ramp.level === 'warn' ? 'lv-warn' : 'secondary'}" style="margin:0">${esc(tr.ramp.text)}</p><div id="c16wk"></div></section>
      <section class="card in16"><div class="card-head"><div class="card-title">Tempo locker gegen hart</div>${info('Tempo locker gegen hart', 'Median des steigungsbereinigten Tempos je Woche, getrennt nach Lauftyp: locker und Dauerlauf gegen Tempo und Intervall.')}</div><div id="c16ph"></div></section>
      <section class="card in16"><div class="card-head"><div class="card-title">Puls bei ${esc(tr.fix_pace.pace)} /km</div>${info('Puls bei festem Tempo', tr.fix_pace.how + '\nSinkt der Wert, bist du fitter.')}</div><div id="c16fp"></div></section>
      <section class="card in16"><div class="card-head"><div class="card-title">Tempo bei Puls ${tr.fix_hr.hr}</div>${info('Tempo bei festem Puls', tr.fix_hr.how + '\nWird es schneller, bist du fitter.')}</div><div id="c16fh"></div></section>
      <section class="card in16"><div class="card-head"><div class="card-title">Effizienzfaktor</div>${info('Effizienzfaktor', tr.ef.how)}</div><div id="c16ef"></div></section>
      <section class="card in16"><div class="card-head"><div class="card-title">Zonenverteilung</div>${info('Verteilung', 'Zeit in deinen Pulszonen aus allen Läufen im Zeitraum. Locker = Zone 1 und 2. Richtwert: etwa 80 % locker.')}</div>
        ${tr.distribution.pct ? `<div class="dist16" role="img" aria-label="${tr.distribution.pct.locker} % locker, ${tr.distribution.pct.mittel} % mittel, ${tr.distribution.pct.hart} % hart, Ziel ${tr.distribution.target} % locker">
          <span class="lo" style="width:${tr.distribution.pct.locker}%"></span><span class="mi" style="width:${tr.distribution.pct.mittel}%"></span><span class="hi" style="width:${tr.distribution.pct.hart}%"></span><i class="target" style="left:${tr.distribution.target}%"></i></div>
          <p class="small" style="margin:6px 0 0">${tr.distribution.pct.locker} % locker · ${tr.distribution.pct.mittel} % mittel · ${tr.distribution.pct.hart} % hart · Ziel ${tr.distribution.target} % locker (Strich)</p>` : ''}<p class="small secondary">${esc(tr.distribution.text)}</p></section>
      <section class="card in16"><div class="card-head"><div class="card-title">Kadenz</div></div><div id="c16cad"></div></section>
      <section class="card in16"><div class="card-head"><div class="card-title">Schrittlänge</div></div><div id="c16st"></div></section>
      <section class="card in16"><div class="card-head"><div class="card-title">Höhenmeter je Lauf</div></div><div id="c16el"></div></section>
      ${tr.vo2max.length ? `<section class="card in16"><div class="card-head"><div class="card-title">VO2max (Garmin)</div><a class="small" href="#/ziele">Ziel ansehen</a></div><div id="c16vo"></div></section>` : ''}
      <section class="card in16"><div class="card-head"><div class="card-title">${ico('run', 'sm')}Kilometer je Schuh</div></div><p class="small secondary" style="margin:0">${esc(d.shoes.text)}</p></section>`}
      <div class="sec-h"><h2>Alle Läufe</h2>${k.n ? csvBtn('c16runs') : ''}</div>
      <div class="chipsrow" role="group" aria-label="Lauftyp"><button type="button" data-rt="" aria-pressed="${!p.type}">Alle</button>${types.map(([v, l]) => `<button type="button" data-rt="${v}" aria-pressed="${p.type === v}">${esc(l)}${d.type_count[v] ? ' ' + d.type_count[v] : ''}</button>`).join('')}</div>
      <section class="card xp-list">${d.runs.length ? d.runs.slice(0, state.run16All ? 400 : 15).map((r) => `<a class="zrow" href="#/training/lauf/${r.id}"><span class="grow"><span class="t">${esc(dtxt(r.day, { weekday: 'short', day: 'numeric', month: 'short' }))} · ${nf(r.km, 1)} km · ${esc(r.rtype.label)}${r.rtype.auto ? '' : ' (von dir)'}</span><br><span class="s">${esc(r.pace || '–')} /km · Puls ${r.avg_hr || '–'} · EF ${nf(r.ef, 2)} · ${esc(r.source || '')}</span></span>${ico('next', 'sm')}</a>`).join('') : '<p class="secondary" style="padding:12px">Keine Läufe für diesen Filter.</p>'}</section>
      ${d.runs.length > 15 && !state.run16All ? `<button class="pill" type="button" id="c16more">Alle ${d.runs.length} Läufe zeigen</button>` : ''}`;
    bindInfo();
    $app.querySelectorAll('[data-per]').forEach((b) => b.addEventListener('click', () => {
      const v = b.dataset.per;
      if (v !== 'frei') { state.run16 = { ...p, p: v }; return renderRuns(); }
      sheet(`<h3>Freier Zeitraum</h3><form id="fr16" class="evform"><div class="group"><div class="cell"><span class="grow">Von</span><input type="date" name="from" value="${esc(p.from || addDays(today(), -60))}" max="${today()}" required></div>
        <div class="cell"><span class="grow">Bis</span><input type="date" name="to" value="${esc(p.to || today())}" max="${today()}" required></div></div><button class="btn primary block">Anzeigen</button></form>`,
      (el) => el.querySelector('#fr16').addEventListener('submit', (e) => { e.preventDefault(); state.run16 = { ...p, p: 'frei', from: e.target.from.value, to: e.target.to.value }; closeSheet(); renderRuns(); }));
    }));
    $app.querySelectorAll('[data-rt]').forEach((b) => b.addEventListener('click', () => { state.run16 = { ...p, type: b.dataset.rt }; renderRuns(); }));
    const more = document.getElementById('c16more'); if (more) more.onclick = () => { state.run16All = true; renderRuns(); };
    onCsv('c16runs', () => csv([['Tag', 'Typ', 'km', 'Minuten', 'Tempo', 'GAP', 'Puls', 'EF', 'Entkopplung %', 'Kadenz', 'Höhenmeter', 'Quelle'], ...d.runs.map((r) => [r.day, r.rtype.label, r.km, r.min, r.pace, r.gap, r.avg_hr, r.ef, r.decoupling ? r.decoupling.pct : '', r.cadence, r.elev_up, r.source])], 'laeufe.csv'));
    if (!k.n) return;
    const c = D.C(); const s1 = c.s1 || '#888'; const s2 = c.s2 || '#555';
    const line = (id, pts, label, color, fmtv, yTick) => chart(id, { labels: pts.map((x) => dtxt(x.day)), fullLabels: pts.map((x) => dtxt(x.day, { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' })), sets: [{ label, data: pts.map((x) => x.v), color, fmt: fmtv }], aria: label + ' je Lauf', yTick, onPick: pts[0] && pts[0].id ? (i) => { location.hash = '#/training/lauf/' + pts[i].id; } : undefined });
    const wk = tr.weeks;
    const trend = wk.map((_, i) => { const a = wk.slice(Math.max(0, i - 3), i + 1).map((w) => w.km); return Math.round(a.reduce((x, y) => x + y, 0) / a.length * 10) / 10; });
    chart('c16wk', { labels: wk.map((w) => dtxt(w.from)), fullLabels: wk.map((w) => 'Woche ab ' + dtxt(w.from, { day: 'numeric', month: 'long' })), sets: [{ label: 'km', data: wk.map((w) => w.km), color: s1, type: 'bar', fmt: (v) => nf(v, 1) + ' km' }, { label: 'Trend (4 Wochen)', data: trend, color: c.accent || s2, fmt: (v) => nf(v, 1) + ' km' }], aria: 'Wochenkilometer mit Trend' });
    onCsv('c16wkCsv', () => csv([['Woche ab', 'km', 'Trend 4 Wochen'], ...wk.map((w, i) => [w.from, w.km, trend[i]])], 'wochenkilometer.csv'));
    chart('c16ph', { labels: d.pace_weeks.map((w) => dtxt(w.week)), fullLabels: d.pace_weeks.map((w) => 'Woche ab ' + dtxt(w.week, { day: 'numeric', month: 'long' })), sets: [{ label: 'locker', data: d.pace_weeks.map((w) => w.easy), color: s1, fmt: (v) => pace(v) + ' /km' }, { label: 'Tempo/Intervall', data: d.pace_weeks.map((w) => w.hard), color: c.accent || s2, fmt: (v) => pace(v) + ' /km' }], aria: 'Tempo locker gegen hart je Woche', yTick: (v) => pace(v) });
    line('c16fp', tr.fix_pace.points, 'Puls', s1, (v) => v + ' bpm');
    line('c16fh', tr.fix_hr.points, 'Tempo', s1, (v) => pace(v) + ' /km', (v) => pace(v));
    line('c16ef', tr.ef.points, 'EF', s1, (v) => nf(v, 3));
    line('c16cad', d.cadence, 'Kadenz', s1, (v) => v + ' Schritte/min');
    line('c16st', d.stride, 'Schrittlänge', s1, (v) => v + ' cm');
    line('c16el', d.elev, 'Höhenmeter', s2, (v) => v + ' m');
    if (tr.vo2max.length) line('c16vo', tr.vo2max, 'VO2max', c.accent || s1, (v) => nf(v, 1));
    ['c16cad', 'c16st', 'c16el'].forEach((id, i) => { const pts = [d.cadence, d.stride, d.elev][i]; if (!pts.length) { const el = document.getElementById(id); if (el) el.innerHTML = '<p class="small secondary">keine Daten</p>'; } });
    state.onRefresh = renderRuns;
  }

  /** Lauftyp auf der Detailseite eines Laufs */
  function runTypeCard(r) {
    if (!r.rtype) return '';
    return `<section class="card in16"><div class="card-head"><div class="card-title">${ico('tag', 'sm')}Lauftyp</div></div>
      <p style="margin:0"><b>${esc(r.rtype.label)}</b> <span class="small secondary">${r.rtype.auto ? '(automatisch erkannt)' : '(von dir gesetzt)'}</span></p><p class="small secondary">${esc(r.rtype.why)}</p>
      <div class="chipsrow" role="group" aria-label="Lauftyp ändern">${Object.entries(r.rtypes || {}).map(([v, l]) => `<button type="button" data-settype="${v}" aria-pressed="${!r.rtype.auto && r.rtype.type === v}">${esc(l)}</button>`).join('')}${r.rtype.auto ? '' : '<button type="button" data-settype="">Automatisch</button>'}</div></section>`;
  }
  function bindRunType(r, again) {
    $app.querySelectorAll('[data-settype]').forEach((b) => b.addEventListener('click', async () => {
      try { await post('run_type', { id: r.id, type: b.dataset.settype }); toast('Lauftyp gespeichert'); again(); } catch (e) { toast(e.message); }
    }));
  }

  // ================================================================== Belastung & Erholung
  async function renderLoad() {
    $app.innerHTML = head('Belastung & Erholung', '#/training/last') + D.ui.skeleton([160, 280, 160]);
    let d; try { d = await api('train_load'); } catch (e) { return errBox(e, renderLoad); }
    const n = d.now;
    const lv = { ok: '', warn: 'lv-warn', bad: 'lv-bad' };
    $app.innerHTML = `${head('Belastung & Erholung', '#/training/last', 'Fitness, Ermüdung und Form aus deiner täglichen Trainingslast, letzte 12 Wochen.')}
      ${!n ? `<section class="card">${D.ui.empty({ icon: 'gauge', title: 'Keine Lastdaten', text: 'Sobald Trainings mit Last ankommen (Garmin, Strava, Lyfta), erscheinen hier Fitness, Ermüdung und Form.' })}</section>` : `
      ${d.warmup ? `<div class="alert"><span>Erst ${d.history_days} Tage Lastdaten. Der Fitnesswert braucht etwa 42 Tage Vorlauf und ist bis dahin zu niedrig.</span></div>` : ''}
      <div class="ktiles" style="margin-top:12px">
        ${kpi('Fitness (CTL)', nf(n.ctl), '', '<span class="cmp">langfristige Last</span>')}${kpi('Ermüdung (ATL)', nf(n.atl), '', '<span class="cmp">letzte Tage</span>')}
        ${kpi('Form (TSB)', (n.tsb > 0 ? '+' : '') + nf(n.tsb), '', `<span class="cmp ${lv[n.label.level] || ''}">${esc(n.label.text)}</span>`)}${kpi('Rampe', d.ramp.pct != null ? (d.ramp.pct > 0 ? '+' : '') + d.ramp.pct : '–', d.ramp.pct != null ? '% / Woche' : '', `<span class="cmp ${lv[d.ramp.level] || ''}">${d.ramp.level === 'bad' ? 'zu schnell' : d.ramp.level === 'warn' ? 'grenzwertig' : d.ramp.level === 'ok' ? 'im Rahmen' : 'keine Daten'}</span>`)}
      </div>
      <section class="card in16"><div class="card-head"><div class="card-title">Fitness, Ermüdung, Form</div><span>${info('Belastungsmodell', d.how)}${csvBtn('c16pmcCsv')}</span></div><div id="c16pmc"></div>
        <p class="small muted" style="margin:8px 0 0">Linien: Fitness und Ermüdung. Balken (rechte Achse): Form. Form über 0 heißt frisch, deutlich unter −30 heißt sehr müde.</p></section>
      <section class="card in16"><div class="card-head"><div class="card-title">${ico('trend', 'sm')}Rampe</div></div><p class="${lv[d.ramp.level] || ''}" style="margin:0">${esc(d.ramp.text)}</p></section>
      <section class="card in16"><div class="card-head"><div class="card-title">${ico('moon', 'sm')}Erholungszeit</div></div>
        ${d.recovery.have ? `<div class="h-num">${d.recovery.hours_left}<small>Stunden</small></div>` : ''}<p class="small secondary" style="margin:6px 0 0">${esc(d.recovery.text)}</p>
        ${d.recovery.have ? `<a class="small" href="#/training/w/${d.recovery.workout_id}">Zum Training</a>` : ''}</section>`}
      <div class="row" style="gap:8px;flex-wrap:wrap"><a class="btn" href="#/training/bereitschaft">Bereitschaft im Detail</a><a class="btn ghost" href="#/koerper/erholung">Körper: Erholung</a></div>`;
    bindInfo();
    if (!n) return;
    const c = D.C();
    chart('c16pmc', { labels: d.days.map((x) => dtxt(x.day)), fullLabels: d.days.map((x) => dtxt(x.day, { weekday: 'short', day: 'numeric', month: 'long' })),
      sets: [{ label: 'Fitness', data: d.days.map((x) => x.ctl), color: c.s1 || '#555', fmt: (v) => nf(v, 1) }, { label: 'Ermüdung', data: d.days.map((x) => x.atl), color: c.accent || '#e8614a', fmt: (v) => nf(v, 1) },
        { label: 'Form', data: d.days.map((x) => x.tsb), color: c.muted || '#999', type: 'bar', axis: 'y2', fmt: (v) => (v > 0 ? '+' : '') + nf(v, 1) }], aria: 'Fitness, Ermüdung und Form der letzten 12 Wochen', onPick: (i) => { location.hash = '#/tag/' + d.days[i].day; } });
    onCsv('c16pmcCsv', () => csv([['Tag', 'Last', 'Fitness CTL', 'Ermüdung ATL', 'Form TSB'], ...d.days.map((x) => [x.day, x.load, x.ctl, x.atl, x.tsb])], 'belastung.csv'));
    state.onRefresh = renderLoad;
  }

  // ================================================================== Wochenberichte
  async function renderReports() {
    $app.innerHTML = head('Wochenberichte', '#/training/berichte') + D.ui.skeleton([240, 240]);
    let d; try { d = await api('train_weeks', { params: { n: 8 } }); } catch (e) { return errBox(e, renderReports); }
    const fact = (l, v, u) => `<div><span>${esc(l)}</span><b>${v == null ? '<span class="muted">keine Daten</span>' : v + (u ? ` <small>${esc(u)}</small>` : '')}</b></div>`;
    $app.innerHTML = `${head('Wochenberichte', '#/training/berichte', 'Jede Woche kurz zusammengefasst, mit einer Empfehlung nach festen Regeln (keine KI).')}
      ${d.weeks.map((w) => { const f = w.facts; return `<section class="card in16"><div class="card-head"><div class="card-title">KW ${w.kw} · ${esc(dtxt(w.monday))} – ${esc(dtxt(w.end))}</div>${w.partial ? '<span class="tag">läuft</span>' : ''}</div>
        <p class="rec16"><b>${esc(w.recommendation.text)}</b></p>${(w.recommendation.more || []).map((m) => `<p class="small secondary" style="margin:4px 0 0">${esc(m)}</p>`).join('')}
        <div class="facts16">${fact('Einheiten', f.sessions)}${fact('Minuten', f.minutes)}${fact('Lauf-km', nf(f.km, 1))}${fact('Last', f.load, f.load_prev_avg ? 'Ø davor ' + f.load_prev_avg : '')}
          ${fact('Plan erledigt', f.planned ? `${f.planned_done} / ${f.planned}` : 'nichts geplant')}${fact('Laufzeit locker', f.easy_pct != null ? f.easy_pct : null, f.easy_pct != null ? '%' : '')}
          ${fact('Schlaf', f.sleep_h != null ? nf(f.sleep_h, 1) : null, 'h')}${fact('HRV', f.hrv, 'ms')}${fact('Ruhepuls', f.resting_hr, 'bpm')}</div></section>`; }).join('')}
      <div class="row" style="gap:8px;flex-wrap:wrap"><a class="btn" href="#/training/kraft">Kraft-Wochenbericht</a><a class="btn ghost" href="#/training/verlauf">Alle Trainings</a><a class="btn ghost" href="#/training/woche">Woche im Detail</a></div>`;
    state.onRefresh = renderReports;
  }

  D.training16 = { planSeg, renderToday, renderPlan, renderRuns, renderLoad, renderReports, runTypeCard, bindRunType };
})();
