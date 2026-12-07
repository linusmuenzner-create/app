/* dirks3n – Yoga & Mobility: Tagesplan, geführter Timer, Posen, Serie, Beweglichkeitstests */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, fmt, toast, api, post, ico, topbar, sheet, closeSheet, dayLabel, today, C, figureSvg, poses, keepAwake, mmss, sparkline, parseDay } = D;

  const TABS = [['heute', 'Heute'], ['programme', 'Programme'], ['bibliothek', 'Bibliothek'], ['tests', 'Tests']];

  async function renderYoga(args) {
    if (args[0] === 'start') return startPlayer();
    const tab = TABS.some(([k]) => k === args[0]) ? args[0] : (state.yogaTab || 'heute');
    state.yogaTab = tab;
    $app.innerHTML = topbar() + '<div class="skeleton" style="height:70px;background:none"></div><div class="skeleton"></div>';
    const params = {};
    if (state.yogaFocus) params.focus = state.yogaFocus;
    if (state.yogaMin) params.minutes = state.yogaMin;
    const [d, P] = await Promise.all([api('yoga', { params }), poses()]);
    state.yogaPlan = d.plan;
    const st = d.stats || {};
    const streak = st.streak || {};
    const head = `${topbar()}
      <header class="header fade-in"><div><div class="eyebrow">Training</div><h1>Mobility & Yoga</h1></div></header>
      ${D.subnav(D.TRAINING_NAV, '#/yoga')}
      <div class="segment" style="margin-bottom:14px">${TABS.map(([k, l]) => `<button data-ytab="${k}" aria-pressed="${tab === k}">${l}</button>`).join('')}</div>`;
    let body = '';
    if (tab === 'heute') body = todayTab(d, P, st, streak);
    else if (tab === 'programme') body = programsTab(d);
    else if (tab === 'bibliothek') body = '<div id="libBox"><div class="skeleton"></div></div>';
    else body = testsTab(d, st);
    $app.innerHTML = head + body;
    $app.querySelectorAll('[data-ytab]').forEach((b) => b.addEventListener('click', () => { state.yogaTab = b.dataset.ytab; renderYoga([]); }));
    $app.querySelectorAll('[data-focus]').forEach((b) => b.addEventListener('click', () => { state.yogaFocus = b.dataset.focus; renderYoga([]); }));
    $app.querySelectorAll('[data-min]').forEach((b) => b.addEventListener('click', () => { state.yogaMin = Number(b.dataset.min); renderYoga([]); }));
    $app.querySelectorAll('[data-pose]').forEach((b) => b.addEventListener('click', () => poseSheet(P[b.dataset.pose], P)));
    $app.querySelectorAll('[data-test]').forEach((b) => b.addEventListener('click', () => testSheet(d.tests.find((t) => t.key === b.dataset.test))));
    $app.querySelectorAll('[data-prog]').forEach((b) => b.addEventListener('click', async () => {
      const key = b.dataset.prog || null;
      if (!key && !confirm('Programm beenden? Der Fortschritt geht verloren.')) return;
      try { await post('yoga_program', { key }); state.yogaFocus = null; state.yogaMin = null; toast(key ? 'Programm gestartet – die heutige Einheit kommt daraus' : 'Programm beendet'); state.yogaTab = 'heute'; renderYoga([]); } catch (e) { toast(e.message, 5000); }
    }));
    const sy = document.getElementById('startYoga');
    if (sy) sy.onclick = () => { unlockAudio(); location.hash = '#/yoga/start'; };
    if (tab === 'bibliothek') libraryTab(P);
    if (tab === 'tests') drawTests(d);
    state.onRefresh = () => renderYoga([]);
  }

  function todayTab(d, P, st, streak) {
    const c = C();
    const p = d.plan;
    const items = [];
    p.steps.forEach((s) => { const last = items[items.length - 1]; if (last && last.key === s.key) last.sides++; else items.push({ key: s.key, hold: s.hold, sides: s.side ? 1 : 0 }); });
    const pr = d.program;
    const first = P[items[0] ? items[0].key : 'breath'];
    return `<div class="mini-grid fade-in" style="margin-bottom:14px">
        <div><b>${streak.current || 0}</b><span>Tage in Folge</span></div>
        <div><b>${streak.longest || 0}</b><span>längste Serie</span></div>
        <div><b>${fmt(st.minutes_30d || 0)}</b><span>Minuten (30 T.)</span></div>
      </div>
      ${pr ? `<a class="card fade-in prog-mini" href="#/yoga/programme"><div class="ms-top"><span>${ico('flag', 'sm')} <b>${esc(pr.name)}</b></span><span class="num small">${pr.done_sessions}/${pr.sessions}</span></div>
        <div class="pbar ${pr.done ? 'ok' : ''}"><i style="width:${pr.pct}%"></i></div>${pr.done_today ? '<div class="small muted" style="margin-top:6px">Heute schon erledigt.</div>' : ''}</a>` : ''}
      <section class="card fade-in">
        <div class="card-head"><div class="card-title">${ico('lotus', 'sm')}${streak.done_today ? 'Heute schon erledigt – noch eine Runde?' : 'Deine Einheit heute'}</div>
          ${p.from_coach ? '<span class="tag lime">Tipp vom Coach</span>' : (p.from_program ? '<span class="tag">aus Programm</span>' : '')}</div>
        <div class="yoga-hero"><div class="fig">${D.figureAnim(first.figure, first.figure2, false, 'accent')}</div>
          <div><div class="plan-title">${esc(p.title)}</div>
          <div class="chips"><span class="chip">${ico('timer')}<b>${p.minutes} min</b></span><span class="chip">${ico('stretch')}<b>${items.length} Posen</b></span></div></div></div>
        ${p.coach_note ? `<p class="reason" style="margin-bottom:10px">${esc(p.coach_note)}</p>` : ''}
        <div class="small secondary" style="margin:4px 0 6px">Fokus</div>
        <div class="chipsrow" style="margin-bottom:6px">${Object.entries(d.focus_options).map(([k, l]) => `<button data-focus="${k}" aria-pressed="${p.focus === k}">${esc(l)}</button>`).join('')}</div>
        <div class="small secondary" style="margin:4px 0 6px">Dauer</div>
        <div class="segment" style="margin-bottom:12px">${[10, 15, 20, 30, 40].map((m) => `<button data-min="${m}" aria-pressed="${Math.abs(p.minutes - m) <= 2}">${m}</button>`).join('')}</div>
        <ul class="list">${items.map((it) => { const pose = P[it.key]; return `<li class="tap" data-pose="${it.key}"><span class="pose-thumb">${figureSvg(pose.figure, false, 'accent')}</span>
          <span class="grow"><b>${esc(pose.name)}</b><div class="small muted">${it.sides ? `je Seite ${it.hold} s` : `${it.hold} s`}${pose.dynamic ? ' · in Bewegung' : ''} · ${esc(pose.targets.join(', '))}</div></span>${ico('next', 'sm chev')}</li>`; }).join('')}</ul>
        <button class="btn primary block" id="startYoga" style="margin-top:14px">${ico('play', 'sm')}Einheit starten</button>
        <p class="small muted" style="margin:8px 0 0;text-align:center">Ton an & iPhone nicht stumm – der Timer sagt dir jede Pose an.</p>
      </section>
      <section class="card fade-in"><div class="heat" style="grid-template-columns:repeat(14,1fr)">${(st.calendar || []).map((x) => `<i class="${x.minutes ? 'done' : (x.day === today() ? 'open' : 'free')}" style="--hc:${c.s3}" title="${esc(dayLabel(x.day, { day: 'numeric', month: 'short' }))}: ${x.minutes} min"></i>`).join('')}</div>
        <div class="small muted" style="margin-top:6px">Letzte 4 Wochen</div></section>`;
  }

  function programsTab(d) {
    const pr = d.program;
    return `${pr ? `<section class="card fade-in hero"><div class="card-head"><div class="card-title">${ico('flag', 'sm')}Läuft gerade</div><span class="tag">${pr.done_sessions}/${pr.sessions} Einheiten</span></div>
        <div class="plan-title">${esc(pr.name)}</div><p class="small secondary" style="margin:4px 0 10px">${esc(pr.description)}</p>
        <div class="pbar ${pr.done ? 'ok' : ''}"><i style="width:${pr.pct}%"></i></div>
        <p class="small muted" style="margin:10px 0 0">${pr.done ? 'Geschafft. Miss jetzt deine Beweglichkeit neu (Tab „Tests“).' : `Nächste Einheit: ${esc(pr.next.focus_name)}, ${pr.next.minutes} min – steht unter „Heute“. Jede Einheit ab 5 min zählt, höchstens eine pro Tag.`}</p>
        <button class="btn ghost block" data-prog="" style="margin-top:10px">${pr.done ? 'Programm abschließen' : 'Programm beenden'}</button></section>` : ''}
      <div class="sec">Programme</div>
      <div class="group">${d.programs.map((x) => `<div class="cell"><span class="grow"><b>${esc(x.name)}</b>
          <div class="small muted">${x.sessions} Einheiten · ${x.minutes.join('–')} min${x.finished ? ` · ${x.finished}× geschafft` : ''}</div><div class="small secondary">${esc(x.description)}</div></span>
          ${x.active ? '<span class="tag lime">aktiv</span>' : `<button class="btn sm" data-prog="${x.key}">Starten</button>`}</div>`).join('')}</div>
      <p class="small muted">Hat der Coach für heute eine Einheit vorgesehen, gilt seine. Jede abgeschlossene Einheit zählt trotzdem fürs Programm.</p>`;
  }

  async function libraryTab(P0) {
    const box = document.getElementById('libBox');
    const L = await api('yoga_library');
    const P = L.poses;
    const f = state.libFilter || { by: 'family', val: '' };
    const draw = () => {
      const opts = f.by === 'family' ? L.families.map((x) => [x, x]) : (f.by === 'position' ? Object.entries(L.positions) : Object.entries(L.targets));
      let list = Object.values(P);
      if (f.val) list = list.filter((p) => (f.by === 'family' ? p.family === f.val : f.by === 'position' ? p.position === f.val : p.target_keys.includes(f.val)));
      if (f.by === 'family') list.sort((a, b) => (a.family || 'zz').localeCompare(b.family || 'zz') || (a.step || 0) - (b.step || 0));
      box.innerHTML = `<div class="segment" style="margin-bottom:8px">${[['family', 'Stufen'], ['position', 'Position'], ['target', 'Ziel']].map(([k, l]) => `<button data-by="${k}" aria-pressed="${f.by === k}">${l}</button>`).join('')}</div>
        <div class="chipsrow"><button data-val="" aria-pressed="${!f.val}">Alle</button>${opts.map(([k, l]) => `<button data-val="${esc(k)}" aria-pressed="${f.val === k}">${esc(l)}</button>`).join('')}</div>
        <div class="pose-grid fade-in">${list.map((p) => `<button class="p ${p.unlocked ? '' : 'locked'}" data-lp="${p.key}" type="button"><div class="fig">${figureSvg(p.figure)}</div>
          <span class="pn">${esc(p.name)}</span>${p.step ? `<span class="pstep">${p.unlocked ? '' : ico('lock')}Stufe ${p.step}/${p.steps}</span>` : ''}${p.times ? `<span class="pstep">${p.times}× gemacht</span>` : ''}</button>`).join('')}</div>
        <p class="small muted">Stufen: die nächste ist frei, wenn du die vorige 3-mal gehalten hast. Gesperrte Posen kannst du trotzdem ansehen.</p>`;
      box.querySelectorAll('[data-by]').forEach((b) => b.addEventListener('click', () => { f.by = b.dataset.by; f.val = ''; state.libFilter = f; draw(); }));
      box.querySelectorAll('[data-val]').forEach((b) => b.addEventListener('click', () => { f.val = b.dataset.val; state.libFilter = f; draw(); }));
      box.querySelectorAll('[data-lp]').forEach((b) => b.addEventListener('click', () => poseSheet(P[b.dataset.lp], P)));
    };
    draw();
  }

  function testsTab(d, st) {
    const c = C();
    return `<section class="card fade-in"><p class="small muted" style="margin:0 0 6px">Einmal im Monat messen – so siehst du, ob Mobility wirkt.</p>
        <ul class="list">${d.tests.map((t) => { const last = t.values[t.values.length - 1]; const first = t.values[0];
          return `<li class="tap" data-test="${t.key}"><span class="grow"><b>${esc(t.label)}</b><div class="small muted">${last ? `${esc(dayLabel(last.day, { day: 'numeric', month: 'short' }))}${t.values.length > 1 ? ` · seit Start ${(last.value - first.value) >= 0 ? '+' : ''}${fmt(last.value - first.value, 1)} ${esc(t.unit)}` : ''}` : 'noch kein Wert'}</div></span>
          <span style="width:70px">${sparkline(t.values.slice(-8).map((v) => v.value), c.s3)}</span><span class="num" style="min-width:56px;text-align:right">${last ? fmt(last.value, 1) + ' ' + esc(t.unit) : '–'}</span></li>`; }).join('')}</ul></section>
      ${d.tests.some((t) => t.values.length >= 2) ? `<section class="card fade-in"><div class="card-title" style="margin-bottom:8px">${ico('chart', 'sm')}Fortschritt seit der ersten Messung (%)</div><div class="chart-box short"><canvas id="ch-mob"></canvas></div></section>` : ''}
      ${(st.history || []).length ? `<div class="sec">Letzte Einheiten</div><section class="card"><ul class="list">${st.history.map((h) => `<li><span class="badge-ico">${ico('lotus', 'sm')}</span><span class="grow">${esc(h.title)}<div class="small muted">${esc(dayLabel(h.day, { weekday: 'short', day: 'numeric', month: 'short' }))}${h.status === 'partial' ? ' · teilweise' : ''}</div></span><span class="num secondary">${h.minutes} min</span></li>`).join('')}</ul></section>` : ''}`;
  }

  /** Alle Tests in einem Diagramm: Veränderung in % zur ersten Messung (bei „kleiner = besser“ umgedreht) */
  function drawTests(d) {
    const el = document.getElementById('ch-mob');
    if (!el) return;
    const c = C();
    const cols = [c.s1, c.s2, c.s3, c.s4, c.warning, c.critical];
    const days = [...new Set(d.tests.flatMap((t) => t.values.map((v) => v.day)))].sort();
    const o = D.baseOptions();
    D.chart(el, { type: 'line', data: { labels: days.map((x) => parseDay(x).toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric' })),
      datasets: d.tests.filter((t) => t.values.length >= 2).map((t, i) => { const base = t.values[0].value || 1; return { label: t.label, spanGaps: true, borderColor: cols[i % 6], backgroundColor: cols[i % 6], borderWidth: 2, pointRadius: 3, tension: 0.3,
        data: days.map((x) => { const v = t.values.find((y) => y.day === x); if (!v) return null; const ch = (v.value - base) / Math.abs(base) * 100; return Math.round(t.higher_is_better ? ch : -ch); }) }; }) },
      options: { ...o, plugins: { ...o.plugins, legend: { display: true, position: 'bottom', labels: { boxWidth: 10 } } } } });
  }

  function poseSheet(pose, P) {
    const link = (k, l) => (k && P && P[k] ? `<button class="btn sm" data-goto="${k}">${l}: ${esc(P[k].name)}</button>` : '');
    sheet(`<div class="pose-big">${D.figureAnim(pose.figure, pose.figure2, false, 'accent')}</div>
      <h2>${esc(pose.name)}</h2>
      <div class="chips" style="margin-top:0">${pose.targets.map((t) => `<span class="chip">${esc(t)}</span>`).join('')}<span class="chip">${ico('timer')}<b>${pose.hold} s${pose.sided ? ' je Seite' : ''}</b></span>
        ${pose.family ? `<span class="chip">${esc(pose.family)} · Stufe <b>${pose.step}/${pose.steps}</b></span>` : ''}</div>
      <p class="reason">${esc(pose.instruction)}</p>
      <div class="warn" style="background:var(--surface-2);border-color:var(--border);color:var(--text-secondary)">${ico('spark', 'sm')}<span><b>Leichter:</b> ${esc(pose.modification)}</span></div>
      ${pose.easier || pose.harder ? `<div class="row" style="margin-top:10px;flex-wrap:wrap">${link(pose.easier, 'Leichter')}${link(pose.harder, 'Nächste Stufe')}</div>` : ''}
      <p class="small muted" style="margin-top:12px">Nie in den Schmerz gehen – Dehnung ja, Stechen nein.</p>
      <button class="btn block" data-close style="margin-top:8px">Schließen</button>`, (el) => {
      el.querySelectorAll('[data-goto]').forEach((b) => b.addEventListener('click', () => poseSheet(P[b.dataset.goto], P)));
    });
  }

  function testSheet(t) {
    sheet(`<h2>${esc(t.label)}</h2><p class="small secondary">${esc(t.how)}</p>
      ${t.values.length >= 2 ? '<div class="chart-box short"><canvas id="ch-test"></canvas></div>' : ''}
      <form id="tf" class="row" style="margin-top:12px;align-items:flex-end">
        <label class="field" style="margin:0"><span>Wert (${esc(t.unit)})</span><input name="value" inputmode="decimal" required></label>
        <label class="field" style="margin:0"><span>Datum</span><input name="day" type="date" value="${today()}"></label>
        <button class="btn primary" type="submit" style="flex:0 0 auto">Speichern</button></form>
      ${t.values.length ? `<ul class="list" style="margin-top:14px">${[...t.values].reverse().slice(0, 12).map((v) => `<li><span class="grow">${esc(dayLabel(v.day, { day: 'numeric', month: 'short', year: 'numeric' }))}</span><b class="num">${fmt(v.value, 1)} ${esc(t.unit)}</b><button class="iconbtn" data-del="${v.id}" aria-label="löschen">${ico('trash', 'sm')}</button></li>`).join('')}</ul>` : ''}`, (el) => {
      if (t.values.length >= 2) {
        const c = C();
        const o = D.baseOptions();
        o.plugins.tooltip.displayColors = false;
        D.chart(el.querySelector('#ch-test'), { type: 'line', data: { labels: t.values.map((v) => parseDay(v.day).toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric' })),
          datasets: [{ data: t.values.map((v) => v.value), borderColor: c.s3, backgroundColor: c.s3, borderWidth: 2, pointRadius: 3, tension: 0.3 }] }, options: o });
      }
      el.querySelector('#tf').addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(e.target);
        try { await post('mobility_test', { key: t.key, value: fd.get('value'), day: fd.get('day') }); closeSheet(); toast('Gespeichert'); renderYoga([]); } catch (ex) { toast(ex.message, 5000); }
      });
      el.querySelectorAll('[data-del]').forEach((b) => b.addEventListener('click', async () => { await post('mobility_test', { delete: Number(b.dataset.del) }); closeSheet(); renderYoga([]); }));
    });
  }

  // ------------------------------------------------------------------ Ton & Ansage
  let audioCtx = null;
  function unlockAudio() {
    try { if (!audioCtx) audioCtx = new (window.AudioContext || window.webkitAudioContext)(); if (audioCtx.state === 'suspended') audioCtx.resume(); } catch (e) { /* kein Ton */ }
    try { if ('speechSynthesis' in window) { const u = new SpeechSynthesisUtterance(' '); u.volume = 0; window.speechSynthesis.speak(u); } } catch (e) { /* egal */ }
  }
  function beep(freq = 880, ms = 180, times = 1) {
    if (!audioCtx) return;
    for (let i = 0; i < times; i++) {
      const t = audioCtx.currentTime + i * (ms / 1000 + 0.08);
      const o = audioCtx.createOscillator(); const g = audioCtx.createGain();
      o.frequency.value = freq; o.type = 'sine';
      g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(0.35, t + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, t + ms / 1000);
      o.connect(g).connect(audioCtx.destination); o.start(t); o.stop(t + ms / 1000 + 0.05);
    }
  }
  let voice = null;
  function say(text) {
    if (!('speechSynthesis' in window) || state.yogaMute) return;
    try {
      if (!voice) voice = window.speechSynthesis.getVoices().find((v) => v.lang && v.lang.toLowerCase().startsWith('de')) || null;
      window.speechSynthesis.cancel();
      const u = new SpeechSynthesisUtterance(text);
      u.lang = 'de-DE'; if (voice) u.voice = voice; u.rate = 1.0;
      window.speechSynthesis.speak(u);
    } catch (e) { /* kein Ton */ }
  }

  // ------------------------------------------------------------------ Geführter Timer
  const sideTxt = (s) => (s === 'rechts' ? 'rechte Seite' : (s === 'links' ? 'linke Seite' : ''));

  async function startPlayer() {
    const plan = state.yogaPlan;
    if (!plan) { location.hash = '#/yoga'; return; }
    const P = await poses();
    const steps = plan.steps;
    const done = steps.map((s) => ({ key: s.key, side: s.side, held: 0 }));
    const startedAt = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    const startedStr = `${startedAt.getFullYear()}-${pad(startedAt.getMonth() + 1)}-${pad(startedAt.getDate())} ${pad(startedAt.getHours())}:${pad(startedAt.getMinutes())}:${pad(startedAt.getSeconds())}`;
    let i = 0; let phase = 'prep'; let phaseLeft = 0; let paused = false; let last = Date.now(); let active = 0; let finished = false; let warned = false;
    const total = steps.reduce((a, s) => a + s.hold + s.transition, 0);
    let elapsedPlan = 0;

    D.$tabbar.hidden = true;
    keepAwake(true);
    const wrap = document.createElement('div');
    wrap.className = 'yoga-player';
    document.body.appendChild(wrap);
    const circ = 2 * Math.PI * 47;

    function beginStep(k) {
      i = k; phase = 'prep'; warned = false;
      const s = steps[i];
      phaseLeft = i === 0 ? 10 : s.transition;
      const pose = P[s.key];
      say(`${i === 0 ? 'Los gehts. ' : ''}${pose.name}${s.side ? ', ' + sideTxt(s.side) : ''}`);
      draw();
    }
    function draw() {
      const s = steps[i];
      const pose = P[s.key];
      const next = steps[i + 1] ? P[steps[i + 1].key] : null;
      const holdPct = phase === 'hold' ? 1 - phaseLeft / s.hold : 0;
      wrap.classList.toggle('prep', phase === 'prep');
      wrap.innerHTML = `<div class="top"><button class="iconbtn" id="yClose" aria-label="Beenden">${ico('x')}</button>
          <span class="small muted">${i + 1} / ${steps.length} · noch ${mmss(total - elapsedPlan)}</span>
          <button class="iconbtn" id="yMute" aria-label="Ansage an/aus">${ico(state.yogaMute ? 'minus' : 'bell')}</button></div>
        <div class="overall"><i style="width:${(elapsedPlan / total) * 100}%"></i></div>
        <div class="stage">
          <div class="fig">${D.figureAnim(pose.figure, pose.figure2, s.side === 'links', 'accent')}
            <div class="ringwrap"><svg viewBox="0 0 100 100"><circle cx="50" cy="50" r="47" fill="none" stroke="var(--accent-dot)" stroke-width="2.5" stroke-linecap="round" stroke-dasharray="${circ}" stroke-dashoffset="${circ * (1 - holdPct)}"/></svg></div></div>
          <div class="pname">${esc(pose.name)}</div>
          <div class="side">${esc(sideTxt(s.side))}</div>
          <div class="phase">${phase === 'prep' ? 'Gleich geht’s los – in Position gehen' : (paused ? 'Pause' : (pose.dynamic ? 'In Bewegung bleiben' : 'Halten & atmen'))}</div>
          <div class="clock">${mmss(phaseLeft)}</div>
          <div class="howto">${esc(pose.instruction)}</div>
          ${next ? `<div class="nextup">Danach: ${esc(next.name)}${steps[i + 1].side ? ' (' + esc(steps[i + 1].side) + ')' : ''}</div>` : ''}
        </div>
        <div class="ctrls"><button class="btn" id="yPrev" aria-label="Zurück">${ico('back')}</button>
          <button class="btn primary" id="yPlay">${paused ? ico('play') + 'Weiter' : ico('pause') + 'Pause'}</button>
          <button class="btn" id="yNext" aria-label="Überspringen">${ico('skip')}</button></div>`;
      wrap.querySelector('#yPlay').onclick = () => { paused = !paused; last = Date.now(); if (!paused) unlockAudio(); draw(); };
      wrap.querySelector('#yNext').onclick = () => { nextStep(); };
      wrap.querySelector('#yPrev').onclick = () => { if (phase === 'hold' && phaseLeft < s.hold - 3) { phaseLeft = s.hold; draw(); } else if (i > 0) beginStep(i - 1); };
      wrap.querySelector('#yMute').onclick = () => { state.yogaMute = !state.yogaMute; draw(); };
      wrap.querySelector('#yClose').onclick = () => { if (active < 60 || window.confirm('Einheit beenden? Was du bisher gemacht hast, wird gespeichert.')) finish(true); };
    }
    function nextStep() {
      if (i + 1 >= steps.length) { finish(false); return; }
      beginStep(i + 1);
    }
    function tick() {
      if (finished) return;
      const now = Date.now();
      const dt = (now - last) / 1000;
      last = now;
      if (paused || dt <= 0) return;
      const step = Math.min(dt, 5); // nach längerer Hintergrundzeit nicht alles überspringen
      phaseLeft -= step;
      active += step;
      elapsedPlan = Math.min(total, elapsedPlan + step);
      const s = steps[i];
      if (phase === 'hold') {
        done[i].held += step;
        if (!warned && s.hold >= 30 && phaseLeft <= 10 && phaseLeft > 9) { warned = true; beep(660, 120); }
      }
      if (phaseLeft <= 0) {
        if (phase === 'prep') { phase = 'hold'; phaseLeft = s.hold; beep(880, 160); }
        else { beep(1040, 140, 2); nextStep(); return; }
      }
      const clock = wrap.querySelector('.clock');
      if (clock) {
        clock.textContent = mmss(phaseLeft);
        const ring = wrap.querySelector('.ringwrap circle');
        if (ring) ring.setAttribute('stroke-dashoffset', String(circ * (1 - (phase === 'hold' ? 1 - phaseLeft / s.hold : 0))));
        const ph = wrap.querySelector('.phase');
        if (ph) ph.textContent = phase === 'prep' ? 'Gleich geht’s los – in Position gehen' : (P[s.key].dynamic ? 'In Bewegung bleiben' : 'Halten & atmen');
        const ov = wrap.querySelector('.overall i'); if (ov) ov.style.width = (elapsedPlan / total) * 100 + '%';
      }
    }
    const timer = setInterval(tick, 250);
    const onVis = () => { if (document.visibilityState === 'visible') keepAwake(true); };
    document.addEventListener('visibilitychange', onVis);
    D.onLeave(() => { cleanup(); });

    function cleanup() {
      finished = true;
      clearInterval(timer);
      document.removeEventListener('visibilitychange', onVis);
      keepAwake(false);
      try { window.speechSynthesis.cancel(); } catch (e) { /* egal */ }
      wrap.remove();
      D.$tabbar.hidden = false;
    }
    async function finish(early) {
      if (finished) return;
      finished = true;
      clearInterval(timer);
      if (!early) { beep(880, 200, 3); say('Geschafft. Gut gemacht!'); }
      const held = done.filter((x) => x.held > 3).map((x) => ({ key: x.key, side: x.side, held: Math.round(x.held) }));
      let res = null;
      if (active >= 60) {
        try { res = await post('yoga_finish', { plan: { focus: plan.focus, seconds: plan.seconds, steps: plan.steps }, done: held, started_at: startedStr, actual_sec: Math.round(active) }); }
        catch (e) { toast(e.message, 6000); }
      }
      wrap.innerHTML = `<div class="stage">
          <div class="done-mark">${ico('check', 'lg')}</div>
          <div class="pname">${early ? 'Einheit beendet' : 'Geschafft!'}</div>
          <p class="reason">${fmt(active / 60, 0)} Minuten · ${held.length} Posen${res && res.streak ? ` · Serie: ${res.streak.current} ${res.streak.current === 1 ? 'Tag' : 'Tage'}` : ''}</p>
          ${active < 60 ? '<p class="small muted">Unter 1 Minute – nicht gespeichert.</p>' : '<p class="small muted">Gespeichert. Zählt als Mobility-Training (nicht doppelt, falls die Uhr mitläuft).</p>'}
        </div><button class="btn primary block" id="yDone">Fertig</button>`;
      wrap.querySelector('#yDone').onclick = () => { cleanup(); location.hash = '#/yoga'; };
    }
    beginStep(0);
  }

  D.register('yoga', renderYoga);
})();
