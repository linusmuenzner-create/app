/* dirks3n – Update 16: Lernen > Fragen (TMSnat-ähnliche Übungsfragen, 5 Antworten, 1 richtig) */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, api, post, ico, topbar, toast, sheet, closeSheet } = D;
  const nav = () => D.subnav(D.LEARN_NAV, '#/lernen/fragen');
  const L = 'ABCDE';
  const REL = { 1: 'niedrig', 2: 'mittel', 3: 'hoch' };
  const DIFF = { 1: 'leicht', 2: 'mittel', 3: 'schwer' };
  const HIT = [['', 'Alle'], ['neu', 'Neu'], ['lt50', 'unter 50 %'], ['50_80', '50 bis 80 %'], ['gt80', 'über 80 %']];
  const filt = () => (state.fq = state.fq || {});
  const kpi = (l, v, u) => `<div class="ktile"><span class="eyebrow">${esc(l)}</span><div class="h-num">${v == null ? '<span class="muted">–</span>' : v}${u ? `<small>${esc(u)}</small>` : ''}</div></div>`;
  const sel = (name, label, opts, cur) => `<label class="fq-f"><span class="small secondary">${esc(label)}</span><select name="${name}"><option value="">Alle</option>${opts.map(([v, t]) => `<option value="${esc(String(v))}" ${String(cur || '') === String(v) ? 'selected' : ''}>${esc(t)}</option>`).join('')}</select></label>`;

  async function render(args = []) {
    if (args[0] === 'runde' && state.fqRound) return drawQuestion();
    const f = filt();
    $app.innerHTML = topbar() + nav() + D.ui.skeleton([120, 200, 260]);
    let d; try { d = await api('nw_questions', { params: f }); } catch (e) { $app.innerHTML = topbar() + nav() + D.ui.error(e.message); return; }
    const k = d.kpis;
    const chapters = d.chapters.filter((c) => !f.subject || String(c.subject_id) === String(f.subject));
    const units = d.units.filter((u) => (!f.subject || String(u.subject_id) === String(f.subject)) && (!f.chapter || String(u.chapter_id) === String(f.chapter)));
    const active = Object.values(f).filter(Boolean).length;
    $app.innerHTML = `${topbar()}${nav()}
      <header class="page-h"><div class="eyebrow">Lernen</div><h1>Fragen</h1><p>Übungsfragen im TMSnat-Stil: 5 Antworten, genau eine richtig. Von der KI aus deinen Buchseiten erstellt und geprüft. Keine echten Prüfungsfragen.</p></header>
      <div class="ktiles">${kpi('Fragen', k.total)}${kpi('Trefferquote', k.quote, k.quote == null ? '' : '%')}${kpi('Diese Woche', k.week_n, k.week_quote != null ? `Antworten · ${k.week_quote} %` : 'Antworten')}${kpi('Fällig', k.due)}
        ${kpi('Zuletzt falsch', k.wrong)}${kpi('Schwache Themen', k.weak)}${kpi('Markiert', k.marked)}${kpi('Gemeldet', k.reported)}</div>
      <section class="card in16"><div class="card-head"><div class="card-title">${ico('target', 'sm')}Runde starten</div><span class="small secondary">${d.count} ${d.count === 1 ? 'Frage passt' : 'Fragen passen'} zum Filter</span></div>
        <div class="fq-modes">${Object.entries(d.modes).map(([m, l]) => `<button type="button" class="btn ${m === 'ueben' ? 'primary' : ''}" data-mode="${m}">${esc(l)}</button>`).join('')}</div>
        <p class="small muted" style="margin:8px 0 0">Üben: mit Erklärung und Quelle nach jeder Frage. Zeit-Modus: etwa 1 Minute je Frage, Erklärungen erst am Ende. Jede Antwort zählt für Wiederholung, Statistik und Zielnähe.</p></section>
      <details class="card in16 fq-filter" ${active ? 'open' : ''}><summary><b>Filter</b>${active ? ` <span class="tag">${active} aktiv</span>` : ''}</summary>
        <form id="fqF" class="fq-grid">
          ${sel('subject', 'Fach', d.subjects.map((x) => [x.id, `${x.name} (${x.n})`]), f.subject)}
          ${sel('chapter', 'Kapitel', chapters.map((x) => [x.id, `${x.name} (${x.n})`]), f.chapter)}
          ${sel('unit', 'Unterkapitel', units.map((x) => [x.id, `${x.name} (${x.n})`]), f.unit)}
          ${sel('rel', 'Relevanz', Object.entries(REL), f.rel)}
          ${sel('diff', 'Schwierigkeit', Object.entries(DIFF), f.diff)}
          ${sel('type', 'Typ', Object.entries(d.types), f.type)}
          <label class="fq-f"><span class="small secondary">Trefferquote</span><select name="hit">${HIT.map(([v, t]) => `<option value="${v}" ${String(f.hit || '') === v ? 'selected' : ''}>${t}</option>`).join('')}</select></label>
          <label class="fq-chk"><input type="checkbox" name="marked" value="1" ${f.marked ? 'checked' : ''}> nur markierte</label>
          <label class="fq-chk"><input type="checkbox" name="reported" value="1" ${f.reported ? 'checked' : ''}> gemeldete anzeigen</label>
        </form><button type="button" class="btn ghost sm" id="fqReset">Filter zurücksetzen</button></details>
      ${d.weak.length ? `<section class="card in16"><div class="card-head"><div class="card-title">${ico('flag', 'sm')}Schwache Themen</div></div>
        ${d.weak.map((w) => `<button type="button" class="zrow fq-weak" data-weak="${w.unit_id}"><span class="grow"><span class="t">${esc(w.unit)}</span><br><span class="s">${esc(w.subject)} · ${w.ok} von ${w.n} richtig</span></span><span class="v">${w.quote} %</span></button>`).join('')}</section>` : ''}
      <div class="sec-h"><h2>${f.reported ? 'Gemeldete Fragen' : 'Fragen'}</h2></div>
      <section class="card xp-list">${d.list.length ? d.list.slice(0, state.fqAll ? 200 : 30).map((q) => `<div class="zrow"><span class="grow"><span class="t">${esc(q.stem)}</span><br>
          <span class="s">${esc(q.subject)} · ${esc(q.unit)} · ${esc(d.types[q.type] || q.type)} · ${esc(DIFF[q.difficulty] || '')}${q.n ? ` · ${q.quote} % von ${q.n}` : ' · neu'}${q.status === 'gemeldet' ? ' · gemeldet: ' + esc(q.report_note) : ''}</span></span>
          <button type="button" class="iconbtn sm" data-mark="${q.id}" aria-pressed="${q.marked}" aria-label="${q.marked ? 'Markierung entfernen' : 'Markieren'}">${ico(q.marked ? 'star' : 'star', 'sm')}</button></div>`).join('')
        : `<p class="secondary" style="padding:12px">${k.total ? 'Keine Fragen für diesen Filter.' : 'Noch keine Übungsfragen. Sie entstehen beim Import deiner Buchseiten (Lernen > Import).'}</p>`}</section>
      ${d.list.length > 30 && !state.fqAll ? '<button class="pill" type="button" id="fqMore">Alle zeigen</button>' : ''}`;
    const form = document.getElementById('fqF');
    form.addEventListener('change', (e) => {
      const fd = new FormData(form); const nf = {};
      for (const [kk, v] of fd.entries()) if (v) nf[kk] = v;
      if (e.target.name === 'subject') { delete nf.chapter; delete nf.unit; }
      if (e.target.name === 'chapter') delete nf.unit;
      state.fq = nf; render();
    });
    document.getElementById('fqReset').onclick = () => { state.fq = {}; render(); };
    const more = document.getElementById('fqMore'); if (more) more.onclick = () => { state.fqAll = true; render(); };
    $app.querySelectorAll('[data-mode]').forEach((b) => b.addEventListener('click', () => start(b.dataset.mode, f)));
    $app.querySelectorAll('[data-weak]').forEach((b) => b.addEventListener('click', () => start('ueben', { ...f, unit: b.dataset.weak })));
    $app.querySelectorAll('[data-mark]').forEach((b) => b.addEventListener('click', async () => {
      const on = b.getAttribute('aria-pressed') !== 'true';
      try { await post('nw_q_mark', { id: Number(b.dataset.mark), on }); b.setAttribute('aria-pressed', String(on)); toast(on ? 'Markiert' : 'Markierung entfernt'); } catch (e) { toast(e.message); }
    }));
    state.onRefresh = render;
  }

  async function start(mode, f) {
    const clean = { ...f }; delete clean.reported;
    let r; try { r = await post('nw_q_session', { mode, filter: clean, n: mode === 'zeit' ? 20 : 15 }); } catch (e) { return toast(e.message, 5000); }
    if (!r.questions.length) return toast(r.empty_text, 5000);
    state.fqRound = { mode, label: r.label, qs: r.questions, i: 0, answers: [], limit: r.time_limit_s, started: Date.now() };
    location.hash = '#/lernen/fragen/runde';
  }

  let timer = null;
  function stopTimer() { if (timer) { clearInterval(timer); timer = null; } }
  function left() { const R = state.fqRound; return R.limit ? Math.max(0, R.limit - Math.floor((Date.now() - R.started) / 1000)) : null; }
  const mmss = (s) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;

  function drawQuestion() {
    const R = state.fqRound;
    if (!R) { location.hash = '#/lernen/fragen'; return; }
    if (R.i >= R.qs.length || (R.limit && left() === 0)) return summary();
    const q = R.qs[R.i]; const ans = R.answers[R.i];
    const exam = R.mode === 'zeit';
    $app.innerHTML = `${topbar()}
      <div class="fq-top"><button type="button" class="btn sm ghost" id="fqQuit">${ico('x', 'sm')}Beenden</button><span class="small secondary">${esc(R.label)} · ${R.i + 1} von ${R.qs.length}</span>${R.limit ? `<b class="num" id="fqClock" aria-live="off">${mmss(left())}</b>` : '<span></span>'}</div>
      <div class="pbar"><i style="width:${(R.i / R.qs.length) * 100}%"></i></div>
      <section class="card in16 fq-q"><span class="tag">${esc(q.label)}</span><p class="small secondary" style="margin:8px 0 0">${esc(q.subject)} · ${esc(q.chapter)} · ${esc(q.unit)}</p>
        <h2 class="fq-stem">${esc(q.stem)}</h2>
        <div class="fq-opts" role="group" aria-label="Antworten">${q.options.map((o, i) => { let cls = '';
          if (ans != null && !exam) cls = i === q.correct ? 'ok' : i === ans ? 'bad' : '';
          return `<button type="button" class="fq-opt ${cls}" data-o="${i}" ${ans != null ? 'disabled' : ''} aria-pressed="${ans === i}"><b>${L[i]}</b><span>${esc(o)}</span></button>`; }).join('')}</div>
        ${ans != null && !exam ? `<div class="fq-exp ${ans === q.correct ? 'ok' : 'bad'}"><b>${ans === q.correct ? 'Richtig.' : `Falsch. Richtig ist ${L[q.correct]}.`}</b>
          ${q.explanation ? `<p>${esc(q.explanation)}</p>` : ''}<p class="small secondary">Quelle: ${esc(q.source || 'Buchseite')}${q.page ? ', Seite ' + q.page : ''}</p></div>` : ''}
        <div class="row" style="gap:8px;flex-wrap:wrap;margin-top:12px">
          <button type="button" class="btn sm ghost" id="fqRep">${ico('flag', 'sm')}Fehler melden</button>
          <button type="button" class="btn sm ghost" id="fqMark" aria-pressed="${q.marked}">${ico('star', 'sm')}${q.marked ? 'Markiert' : 'Markieren'}</button>
          ${ans != null && !exam ? '<button type="button" class="btn primary" id="fqNext" style="margin-left:auto">Weiter</button>' : ''}</div></section>`;
    document.getElementById('fqQuit').onclick = () => summary();
    $app.querySelectorAll('[data-o]').forEach((b) => b.addEventListener('click', async () => {
      const i = Number(b.dataset.o); R.answers[R.i] = i;
      post('nw_answer', { kind: 'q', id: q.id, result: i === q.correct ? 'richtig' : 'falsch', context: 'wdh' }).catch((e) => toast('Antwort nicht gespeichert: ' + e.message, 5000));
      if (exam) { R.i++; drawQuestion(); } else drawQuestion();
    }));
    const nx = document.getElementById('fqNext'); if (nx) { nx.onclick = () => { R.i++; drawQuestion(); }; nx.focus(); }
    document.getElementById('fqRep').onclick = () => sheet(`<h3>Fehler melden</h3><p class="small secondary">Die Frage wird aus den Runden genommen, bis sie neu geprüft ist.</p>
      <form id="fqRF"><textarea name="note" rows="3" style="width:100%" placeholder="Was stimmt nicht? (z. B. zwei Antworten richtig, Tippfehler)"></textarea><button class="btn primary block" style="margin-top:8px">Melden</button></form>`,
    (el) => el.querySelector('#fqRF').addEventListener('submit', async (e) => { e.preventDefault(); try { await post('nw_report', { kind: 'q', id: q.id, note: e.target.note.value }); closeSheet(); toast('Gemeldet. Danke.'); } catch (ex) { toast(ex.message); } }));
    document.getElementById('fqMark').onclick = async (e) => {
      try { await post('nw_q_mark', { id: q.id, on: !q.marked }); q.marked = !q.marked; e.currentTarget.setAttribute('aria-pressed', String(q.marked)); e.currentTarget.lastChild.textContent = q.marked ? 'Markiert' : 'Markieren'; } catch (ex) { toast(ex.message); }
    };
    stopTimer();
    if (R.limit) timer = setInterval(() => { const el = document.getElementById('fqClock'); if (!el || !location.hash.includes('/fragen/runde')) return stopTimer(); const s = left(); el.textContent = mmss(s); if (s === 0) { stopTimer(); summary(); } }, 1000);
    state.onRefresh = null;
  }

  function summary() {
    stopTimer();
    const R = state.fqRound; if (!R) return render();
    const done = R.answers.map((a, i) => ({ q: R.qs[i], a })).filter((x) => x.a != null);
    const ok = done.filter((x) => x.a === x.q.correct).length;
    const wrong = done.filter((x) => x.a !== x.q.correct);
    $app.innerHTML = `${topbar()}${nav()}
      <header class="page-h"><div class="eyebrow">${esc(R.label)}</div><h1>${ok} von ${done.length} richtig</h1>
        <p>${done.length ? Math.round(ok / done.length * 100) + ' % Trefferquote' : 'Keine Frage beantwortet'}${R.limit ? ` · ${mmss(Math.min(R.limit, Math.floor((Date.now() - R.started) / 1000)))} Minuten gebraucht` : ''}${done.length < R.qs.length ? ` · ${R.qs.length - done.length} nicht beantwortet` : ''}</p></header>
      ${wrong.length ? `<div class="sec-h"><h2>Falsch beantwortet</h2></div>${wrong.map((x) => `<section class="card in16"><b>${esc(x.q.stem)}</b>
        <p class="small" style="margin:6px 0 0">Deine Antwort: ${L[x.a]} ${esc(x.q.options[x.a] || '')}<br>Richtig: <b>${L[x.q.correct]} ${esc(x.q.options[x.q.correct] || '')}</b></p>
        ${x.q.explanation ? `<p class="small secondary">${esc(x.q.explanation)}</p>` : ''}<p class="small muted">Quelle: ${esc(x.q.source || 'Buchseite')}${x.q.page ? ', Seite ' + x.q.page : ''}</p></section>`).join('')}` : ''}
      <div class="row" style="gap:8px;flex-wrap:wrap"><a class="btn primary" href="#/lernen/fragen" id="fqBack">Zu den Fragen</a>${wrong.length ? '<button class="btn" type="button" id="fqAgain">Fehler-Runde</button>' : ''}</div>`;
    state.fqRound = null;
    const ag = document.getElementById('fqAgain'); if (ag) ag.onclick = () => start('fehler', filt());
    if (location.hash !== '#/lernen/fragen/runde') return;
    history.replaceState(null, '', '#/lernen/fragen/ende');
  }

  D.fragen16 = { render };
})();
