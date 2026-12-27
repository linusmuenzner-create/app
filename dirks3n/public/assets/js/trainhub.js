/* dirks3n – Training-Tab: Heute · Woche · Plan · Übungen (Verlauf steckt in training.js, Mobility in yoga.js) */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, fmt, kg, toast, api, post, ico, topbar, sheet, closeSheet, dayLabel, addDays, today, parseDay, TYPE_ICON, scoreBadge } = D;
  const NAV = () => D.TRAINING_NAV;
  const head = (title, eyebrow, active) => `${topbar()}<header class="header fade-in"><div><div class="eyebrow">${esc(eyebrow)}</div><h1>${esc(title)}</h1></div></header>${D.subnav(NAV(), active)}`;
  const skel = () => { $app.innerHTML = topbar() + '<div class="skeleton" style="height:44px"></div><div class="skeleton" style="height:180px"></div><div class="skeleton"></div>'; };
  const KIND_ICON = { Kraft: 'dumbbell', Lauf: 'run', Intervalle: 'bolt', 'Yoga/Mobilität': 'lotus', Plyometrik: 'jump', Calisthenics: 'dumbbell', Boxen: 'glove', 'Aktive Erholung': 'walk', Ruhetag: 'moon' };

  // ------------------------------------------------------------------ Ringe (wie eine Uhr: drei Ringe für die Woche)
  function ringsSvg(rings) {
    const R = [52, 39, 26];
    return `<svg class="rings" viewBox="0 0 120 120" role="img" aria-label="${rings.map((r) => `${r.label} ${r.pct} %`).join(', ')}">
      ${rings.map((r, i) => { const c = 2 * Math.PI * R[i]; return `<circle class="rt" cx="60" cy="60" r="${R[i]}"/>
        <circle class="rv r${i}" cx="60" cy="60" r="${R[i]}" stroke-dasharray="${c.toFixed(1)}" style="--off:${(c * (1 - r.pct / 100)).toFixed(1)};--full:${c.toFixed(1)}"/>`; }).join('')}
    </svg>`;
  }
  function ringsLegend(rings) {
    return `<div class="ring-legend">${rings.map((r, i) => `<div><i class="r${i}"></i><span>${esc(r.label)}</span><b class="num">${fmt(r.value)}<small>/${fmt(r.goal)}${r.unit ? ' ' + r.unit : ''}</small></b>${r.pct >= 100 ? ico('check', 'sm ok-ico') : ''}</div>`).join('')}</div>`;
  }
  const progress = (pct, cls = '') => `<div class="pbar ${cls}"><i style="width:${Math.max(0, Math.min(100, pct))}%"></i></div>`;

  // ------------------------------------------------------------------ Heute
  async function renderHub() {
    skel();
    const d = await api('training_hub');
    const t = d.today || { status: 'rest', plans: [], done: [] };
    const L = d.load; const lv = d.level; const ch = d.challenge; const st = d.streak;
    $app.innerHTML = `${head('Training', dayLabel(today()), '#/training')}
      <section class="card fade-in">
        <div class="card-head"><div class="card-title">${ico('calendar', 'sm')}Heute</div>${t.status === 'done' ? `<span class="status good">${ico('check', 'sm')}erledigt</span>` : ''}</div>
        ${t.plans.length ? t.plans.map((p) => `<a class="trow" href="#/heute"><span class="dotico">${ico(KIND_ICON[p.kind] || 'dumbbell', 'sm')}</span>
            <span class="grow"><b>${esc(p.kind)}${p.focus ? ' · ' + esc(p.focus) : ''}</b>${p.plan_unit && p.plan_unit.duty ? ` <span class="vp-tag">${ico('shield', 'sm')}Pflicht</span>` : ''}<div class="small muted">${p.time ? esc(p.time) + ' Uhr · ' : ''}${fmt(p.duration_min)} min · ${esc(p.intensity)}</div></span>${ico('next', 'sm chev')}</a>`).join('')
          : `<p class="secondary" style="margin:0">${t.done.length ? 'Kein weiteres Training geplant.' : 'Heute ist kein Training geplant – Erholung zählt auch.'}</p>`}
        ${t.done.map((w) => `<a class="trow" href="#/training/w/${w.id}"><span class="dotico">${ico(TYPE_ICON[w.type] || 'pulse', 'sm')}</span><span class="grow"><b>${esc(w.activity)}</b><div class="small muted">${esc(w.start)} · ${fmt(w.minutes)} min</div></span>${scoreBadge(w.score)}</a>`).join('')}
      </section>

      <section class="card fade-in">
        <div class="card-head"><div class="card-title">${ico('target', 'sm')}Diese Woche</div><button class="btn sm ghost" id="tgEdit">${ico('edit', 'sm')}Ziele</button></div>
        <div class="ring-wrap">${ringsSvg(d.rings)}${ringsLegend(d.rings)}</div>
        <div class="chips" style="margin-top:12px">
          <span class="chip">${ico('flame')}<b>${st.weeks}</b> ${st.weeks === 1 ? 'Woche' : 'Wochen'} in Folge</span>
          <span class="chip">${ico('star')}Level <b>${lv.level}</b></span>
          ${st.best > st.weeks ? `<span class="chip">Rekord <b>${st.best}</b></span>` : ''}
        </div>
        <div class="small muted" style="margin-top:10px">Level ${lv.level + 1} in ${fmt(lv.missing)} Punkten</div>${progress(lv.pct)}
        <p class="small muted" style="margin:8px 0 0">Ziel ist dein Wochenplan. Eine Serie zählt volle Wochen – Ruhetage brechen sie nicht.</p>
      </section>

      <section class="card fade-in">
        <div class="card-head"><div class="card-title">${ico('gauge', 'sm')}Belastung & Erholung</div><span class="status ${L.status}">${L.acwr != null ? fmt(L.acwr, 2) : '–'}</span></div>
        <div class="mini-grid"><div><b>${L.readiness.score ?? '–'}</b><span>Erholung</span></div><div><b>${fmt(L.acute)}</b><span>Last 7 Tage</span></div><div><b>${fmt(L.chronic)}</b><span>Ø 4 Wochen</span></div></div>
        <p class="secondary" style="margin:10px 0 0">${esc(L.text)}${L.last_hard_h != null ? ` · letzte harte Einheit vor ${L.last_hard_h < 48 ? fmt(L.last_hard_h) + ' h' : fmt(L.last_hard_h / 24) + ' Tagen'}` : ''}.</p>
        ${L.muscles.length ? `<div class="card-title" style="margin:14px 0 6px">Muskeln</div><div class="mus">${L.muscles.map((m) => `<div><span>${esc(m.part)}</span>${progress(m.pct, m.ready ? 'ok' : 'wait')}<span class="small ${m.ready ? 'muted' : 'secondary'}">${m.ready ? 'erholt' : 'noch ' + fmt(m.need_h - m.hours) + ' h'}</span></div>`).join('')}</div>` : ''}
      </section>

      ${D.nutritionCard ? D.nutritionCard(d.nutrition) : ''}

      <section class="card fade-in">
        <div class="card-head"><div class="card-title">${ico('flag', 'sm')}Monats-Challenge</div><span class="tag">${ch.done ? 'geschafft' : `noch ${ch.days_left} Tage`}</span></div>
        <div class="ms-top"><b>${esc(ch.label)}</b><span class="num"><b>${fmt(ch.value, ch.unit === 'km' ? 1 : 0)}</b> / ${fmt(ch.goal)}${ch.unit ? ' ' + ch.unit : ''}</span></div>
        ${progress(ch.pct, ch.done ? 'ok' : '')}
        <p class="small muted" style="margin:8px 0 0">Ziel: ${esc(ch.basis)}. Jeden Monat eine neue.</p>
      </section>

      <section class="card fade-in">
        <div class="card-head"><div class="card-title">${ico('trophy', 'sm')}Bestleistungen & Meilensteine</div></div>
        ${d.records.length ? d.records.map((r) => `<a class="trophy" href="#/training/uebung/${r.exercise_id}" style="color:inherit">${ico('trophy', 'sm')}<span><b>${esc(r.name)}</b> · 1RM ≈ ${kg(r.e1rm)} kg <span class="muted">(vorher ${kg(r.before)})</span></span></a>`).join('')
          : '<p class="small muted" style="margin:0 0 6px">Keine neue Bestleistung in den letzten 30 Tagen.</p>'}
        ${d.milestones.next.map((m) => `<div class="ms"><div class="ms-top"><span>${esc(m.label)}</span><span class="num small"><b>${fmt(m.value, m.unit === 't' || m.unit === 'km' ? 1 : 0)}</b> / ${fmt(m.goal)} ${esc(m.unit)}</span></div>${progress(m.pct)}</div>`).join('')}
        ${d.milestones.reached.length ? `<div class="chips" style="margin-top:12px">${d.milestones.reached.map((m) => `<span class="chip">${ico('medal')}<b>${fmt(m.value)}${m.unit ? ' ' + esc(m.unit) : ''}</b> ${esc(m.label)}</span>`).join('')}</div>` : ''}
      </section>`;
    document.getElementById('tgEdit').onclick = () => targetsSheet(d.targets);
    if (D.bindNutrition) D.bindNutrition($app, d.nutrition, () => renderHub());
    state.onRefresh = renderHub;
  }

  function targetsSheet(t, after) {
    sheet(`<h2>Wochenziele</h2><p class="small secondary" style="margin-top:-4px">Gelten nur, wenn für die Woche nichts geplant ist – sonst ist der Plan das Ziel.</p>
      <form id="tgf" class="evform"><div class="group">
        <div class="cell"><span class="grow">Einheiten pro Woche</span><input name="sessions" type="number" min="1" max="14" value="${t.sessions}" style="width:90px"></div>
        <div class="cell"><span class="grow">Minuten pro Woche</span><input name="minutes" type="number" min="30" max="1500" step="10" value="${t.minutes}" style="width:90px"></div>
        <div class="cell"><span class="grow">Mobility-Minuten</span><input name="mobility" type="number" min="0" max="600" step="5" value="${t.mobility}" style="width:90px"></div>
      </div><button class="btn primary block">Speichern</button></form>`, (el) => {
      el.querySelector('#tgf').addEventListener('submit', async (e) => {
        e.preventDefault(); const f = e.target;
        try { await post('train_targets', { sessions: f.sessions.value, minutes: f.minutes.value, mobility: f.mobility.value }); closeSheet(); toast('Gespeichert'); (after || renderHub)(); } catch (ex) { toast(ex.message, 5000); }
      });
    });
  }

  // ------------------------------------------------------------------ Woche
  const STATUS = { done: ['good', 'check', 'erledigt'], missed: ['warning', 'x', 'ausgelassen'], today: ['ok', 'dash', 'heute'], planned: ['none', 'dash', 'geplant'], rest: ['none', 'moon', 'frei'] };
  async function renderWeek() {
    skel();
    const thisMon = addDays(today(), -((parseDay(today()).getDay() + 6) % 7));
    const mon = state.trainWeek || thisMon;
    const d = await api('training_hub', { params: { view: 'week', monday: mon } });
    const end = addDays(d.monday, 6);
    $app.innerHTML = `${head('Woche', `${dayLabel(d.monday, { day: 'numeric', month: 'short' })} – ${dayLabel(end, { day: 'numeric', month: 'short' })}`, '#/training/woche')}
      <div class="row" style="justify-content:space-between;margin-bottom:10px">
        <button class="btn sm ghost" data-wk="-7">${ico('prev', 'sm')}Vorher</button>
        ${d.monday !== thisMon ? `<button class="btn sm ghost" data-wk="0">Diese Woche</button>` : ''}
        <button class="btn sm ghost" data-wk="7">Nächste${ico('next', 'sm')}</button></div>
      <section class="card fade-in"><div class="ring-wrap">${ringsSvg(d.rings)}${ringsLegend(d.rings)}</div></section>
      <section class="card fade-in" style="padding:6px 0">${d.days.map((x) => { const s = STATUS[x.status];
        return `<div class="wday ${x.day === today() ? 'is-today' : ''}"><div class="wday-d"><span>${esc(dayLabel(x.day, { weekday: 'short' }))}</span><b>${parseDay(x.day).getDate()}</b></div>
          <div class="grow">${x.plans.map((p) => `<div class="small"><b>${esc(p.kind)}</b>${p.focus ? ' · ' + esc(p.focus) : ''} <span class="muted">${p.time ? esc(p.time) + ' · ' : ''}${fmt(p.duration_min)} min</span></div>`).join('')}
            ${x.done.map((w) => `<a class="small wdone" href="#/training/w/${w.id}">${ico(TYPE_ICON[w.type] || 'pulse', 'sm')}${esc(w.activity)} · ${fmt(w.minutes)} min${w.km ? ' · ' + fmt(w.km, 1) + ' km' : ''}</a>`).join('')}
            ${!x.plans.length && !x.done.length ? '<span class="small muted">Ruhetag</span>' : ''}</div>
          <span class="status ${s[0]} small" title="${s[2]}">${ico(s[1], 'sm')}</span></div>`; }).join('')}</section>
      <p class="small muted">Training verschieben: im Kalender ziehen oder dem Coach schreiben.</p>`;
    $app.querySelectorAll('[data-wk]').forEach((b) => b.addEventListener('click', () => {
      const n = Number(b.dataset.wk); state.trainWeek = n === 0 ? null : addDays(d.monday, n); renderWeek();
    }));
    state.onRefresh = renderWeek;
  }

  // ------------------------------------------------------------------ Plan + Vorlagen
  async function renderPlan() {
    skel();
    const d = await api('training_hub', { params: { view: 'plan' } });
    const SRC = { lyfta: 'Lyfta', history: 'aus Verlauf', csv: 'CSV' };
    $app.innerHTML = `${head('Plan', 'Vorlagen und die nächsten 14 Tage', '#/training/plan')}${D.training16.planSeg('vorlagen')}
      <section class="card fade-in" style="padding:6px 0">${d.days.map((x) => `<div class="wday ${x.day === today() ? 'is-today' : ''}">
        <div class="wday-d"><span>${esc(dayLabel(x.day, { weekday: 'short' }))}</span><b>${parseDay(x.day).getDate()}</b></div>
        <div class="grow">${x.sessions.filter((s) => s.train).map((s) => `<div class="small"><b>${esc(s.kind)}</b>${s.focus ? ' · ' + esc(s.focus) : ''}<div class="muted">${s.time ? esc(s.time) + ' Uhr · ' : ''}${fmt(s.duration_min)} min · ${esc(s.intensity)}${s.exercises ? ' · ' + s.exercises + ' Übungen' : ''}</div></div>`).join('') || '<span class="small muted">frei</span>'}</div>
        <button class="iconbtn sm" data-tday="${x.day}" aria-label="Vorlage einplanen">${ico('plus', 'sm')}</button></div>`).join('')}</section>

      <div class="sec">Vorlagen</div>
      <section class="card fade-in">
        ${d.templates.length ? `<div class="group">${d.templates.map((t) => `<div class="cell tap" data-tpl="${t.id}"><span class="grow"><b>${esc(t.name)}</b>
            <div class="small muted">${t.count} Übungen · ca. ${t.minutes} min · ${esc(SRC[t.source] || t.source)}${t.used ? ` · ${t.used}× genutzt` : ''}</div></span>${ico('next', 'sm chev')}</div>`).join('')}</div>`
          : `<div class="empty" style="padding:14px 0">${ico('list')}<div>Noch keine Vorlagen</div><div class="small muted">Hol sie aus deinem Lyfta-Verlauf oder lade den CSV-Export hoch.</div></div>`}
        <div class="row" style="margin-top:12px;flex-wrap:wrap">
          <button class="btn sm" id="tplRef">${ico('refresh', 'sm')}${d.lyfta.configured ? 'Aus Lyfta + Verlauf holen' : 'Aus Verlauf holen'}</button>
          <label class="btn sm">${ico('upload', 'sm')}CSV importieren<input type="file" id="tplCsv" accept=".csv,text/csv" hidden></label>
        </div>
        <p class="small muted" style="margin:10px 0 0">CSV: in der Lyfta-App unter Profil → Einstellungen → Daten exportieren. Als Vorlage gilt je Trainingsname das letzte Training.</p>
      </section>`;
    const refresh = async (btn) => {
      const done = D.spin(btn, 'Hole …');
      try { const r = await post('templates_refresh', { lyfta: d.lyfta.configured });
        toast([r.history ? `${r.history} aus dem Verlauf` : '', r.lyfta ? r.lyfta.message : ''].filter(Boolean).join(' · ') || 'Nichts Neues gefunden', 5000); renderPlan();
      } catch (e) { toast(e.message, 6000); done(); }
    };
    document.getElementById('tplRef').onclick = (e) => refresh(e.currentTarget);
    document.getElementById('tplCsv').addEventListener('change', async (e) => {
      const f = e.target.files[0]; if (!f) return;
      if (f.size > 3e6) { toast('Datei zu groß (max. 3 MB)'); return; }
      try { const r = await post('templates_csv', { text: await f.text() }); toast(r.message, 4000); renderPlan(); } catch (ex) { toast(ex.message, 6000); }
    });
    $app.querySelectorAll('[data-tpl]').forEach((el) => el.addEventListener('click', () => templateSheet(d.templates.find((t) => t.id === Number(el.dataset.tpl)), null)));
    $app.querySelectorAll('[data-tday]').forEach((b) => b.addEventListener('click', () => {
      if (!d.templates.length) { toast('Erst Vorlagen holen (unten)'); return; }
      sheet(`<h2>Vorlage für ${esc(dayLabel(b.dataset.tday, { weekday: 'long', day: 'numeric', month: 'numeric' }))}</h2><div class="group">${d.templates.map((t) => `<div class="cell tap" data-pick="${t.id}"><span class="grow"><b>${esc(t.name)}</b><div class="small muted">${t.count} Übungen · ca. ${t.minutes} min</div></span>${ico('next', 'sm chev')}</div>`).join('')}</div>`,
        (el) => el.querySelectorAll('[data-pick]').forEach((p) => p.addEventListener('click', () => templateSheet(d.templates.find((t) => t.id === Number(p.dataset.pick)), b.dataset.tday))));
    }));
    state.onRefresh = renderPlan;
  }

  function templateSheet(t, day) {
    sheet(`<h2>${esc(t.name)}</h2>
      <div class="group">${t.exercises.map((e) => `<div class="cell"><span class="grow">${esc(e.name)}</span><span class="num secondary">${e.sets}×${e.reps || '–'}${e.weight ? ' · ' + kg(e.weight) + ' kg' : ''}</span></div>`).join('')}</div>
      <form id="tsf" class="evform" style="margin-top:12px"><div class="group">
        <div class="cell"><span class="grow">Tag</span><input type="date" name="day" value="${day || today()}" min="${today()}" required></div>
        <label class="cell"><span class="grow">Zusätzlich (bestehende Einheit bleibt)</span><input type="checkbox" class="switch" name="extra"></label></div>
        <button class="btn primary block">${ico('calendar', 'sm')}Einplanen</button>
        <button type="button" class="btn ghost block" id="tdel" style="margin-top:8px">${ico('trash', 'sm')}Vorlage löschen</button></form>
      <p class="small muted">Wird wie eine eigene Änderung gespeichert – mit Prüfung und „Rückgängig“.</p>`, (el) => {
      el.querySelector('#tsf').addEventListener('submit', async (e) => {
        e.preventDefault(); const f = e.target; const btn = f.querySelector('.primary'); btn.disabled = true;
        try {
          const r = await post('template_schedule', { id: t.id, day: f.day.value, extra: f.extra.checked });
          closeSheet();
          const ok = !r.verify || r.verify.ok;
          toast(ok ? `Eingeplant: ${dayLabel(f.day.value, { weekday: 'long' })} – Plan und Kalender geprüft` : 'Eingeplant, aber nicht überall angekommen – siehe Coach', 5000);
          renderPlan();
        } catch (ex) { toast(ex.message, 6000); btn.disabled = false; }
      });
      el.querySelector('#tdel').onclick = async () => { if (!confirm('Vorlage löschen?')) return; await post('template_delete', { id: t.id }); closeSheet(); renderPlan(); };
    });
  }

  // ------------------------------------------------------------------ Übungen
  async function renderExercises() {
    skel();
    const d = await api('training_hub', { params: { view: 'exercises' } });
    const f = state.exFilter || { q: '', part: '' };
    const draw = () => {
      const q = f.q.toLowerCase();
      const list = d.list.filter((e) => (!q || e.name.toLowerCase().includes(q)) && (!f.part || (e.body_parts || '').includes(f.part)));
      document.getElementById('exList').innerHTML = list.length ? `<div class="group">${list.map((e) => `<div class="cell">
          <a class="grow" href="#/training/uebung/${e.id}" style="color:inherit"><b>${esc(e.name)}</b><div class="small muted">${esc(e.body_parts || '')} · ${e.sessions}×${e.last ? ' · zuletzt ' + esc(dayLabel(e.last, { day: 'numeric', month: 'short' })) : ''}${e.e1rm ? ' · 1RM ≈ ' + kg(e.e1rm) + ' kg' : ''}</div></a>
          <span class="pref" style="flex:none"><button class="btn sm" data-pref="${e.id}" data-v="1" aria-pressed="${e.preference > 0}" aria-label="mag ich">${ico('thumbup', 'sm')}</button><button class="btn sm" data-pref="${e.id}" data-v="-1" aria-pressed="${e.preference < 0}" aria-label="lieber nicht">${ico('thumbdown', 'sm')}</button></span></div>`).join('')}</div>`
        : `<div class="empty">${ico('search')}<div>${d.list.length ? 'Nichts gefunden' : 'Noch keine Übungen – sie kommen aus deinen Lyfta-Trainings.'}</div></div>`;
      document.querySelectorAll('[data-pref]').forEach((b) => b.addEventListener('click', async () => {
        const v = b.getAttribute('aria-pressed') === 'true' ? 0 : Number(b.dataset.v);
        try { await post('exercise_pref', { id: Number(b.dataset.pref), preference: v }); const e = d.list.find((x) => x.id === Number(b.dataset.pref)); e.preference = v; draw(); toast(v ? 'Gemerkt – der Coach richtet sich danach' : 'Zurückgesetzt'); } catch (ex) { toast(ex.message); }
      }));
    };
    $app.innerHTML = `${head('Kraft', `${d.list.length} Übungen aus deinen Trainings`, '#/training/kraft')}${D.analyse.kraftSeg ? D.analyse.kraftSeg('uebungen') : ''}
      <div class="searchbox">${ico('search', 'sm')}<input id="exQ" type="search" placeholder="Übung suchen" value="${esc(f.q)}"></div>
      <div class="chipsrow" style="margin-top:8px"><button data-part="" aria-pressed="${!f.part}">Alle</button>${d.parts.slice(0, 12).map((p) => `<button data-part="${esc(p)}" aria-pressed="${f.part === p}">${esc(p)}</button>`).join('')}</div>
      <div id="exList"></div>
      ${d.prefs.dislike.length ? `<p class="small muted">Plant der Coach nicht ein: ${esc(d.prefs.dislike.join(', '))}. Ändern unter Profil → Training & Coach.</p>` : ''}`;
    document.getElementById('exQ').addEventListener('input', (e) => { f.q = e.target.value; state.exFilter = f; draw(); });
    $app.querySelectorAll('[data-part]').forEach((b) => b.addEventListener('click', () => {
      f.part = b.dataset.part; state.exFilter = f;
      $app.querySelectorAll('[data-part]').forEach((x) => x.setAttribute('aria-pressed', x === b)); draw();
    }));
    draw();
    state.onRefresh = renderExercises;
  }

  // ------------------------------------------------------------------ Router für den Training-Tab
  function route(args) {
    const [a, b] = args;
    if (a === 'w' && b) return D.trainWorkout(Number(b));
    if (a === 'uebung' && b) return D.trainExercise(Number(b));
    if (a === 'verein') return D.trainVerein(args.slice(1));
    if (a === 'woche') return renderWeek();
    if (a === 'plan') return D.training16.renderPlan(args.slice(1));
    if (a === 'uebungen') return renderExercises();
    if (a === 'mobility') { location.replace('#/yoga'); return undefined; }
    if (a === 'last') return D.training16.renderLoad();
    if (a === 'berichte') return D.training16.renderReports();
    if (a === 'verlauf') return D.trainHistory();
    if (a === 'bereitschaft') return D.analyse.renderReadiness();
    if (a === 'laeufe') return D.training16.renderRuns();
    if (a === 'lauf' && b) return D.analyse.renderRun(Number(b));
    if (a === 'zonen') return D.analyse.renderZones();
    if (a === 'kraft') return b === 'uebungen' ? renderExercises() : D.analyse.renderStrength(b || '');
    if (a === 'alt') return renderHub();
    return D.training16.renderToday();
  }
  D.trainTargetsSheet = targetsSheet;
  D.trainPlanTemplates = renderPlan;
  D.register('training', route);
})();
