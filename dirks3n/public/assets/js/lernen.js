/* dirks3n – Lernen (TMSnat): Onboarding, Plan, Quellen & Material, Tests mit Antwortbogen, Tracking, Prognose */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, fmt, toast, api, post, spin, ico, topbar, sheet, closeSheet, dayLabel, today, addDays, parseDay, C, WD, keepAwake, mmss, relTime } = D;

  const LABEL = { original: ['Original', 'good'], eigen: ['Nachbau (App)', 'ok'], nachbau: ['Nachbau', 'warning'], gemischt: ['Original + Nachbau', 'ok'], fehlt: ['fehlt', 'critical'] };
  const labelChip = (l) => (l && LABEL[l] ? `<span class="lbl-chip ${LABEL[l][1]}">${LABEL[l][0]}</span>` : '');
  const AMPEL = { auf_kurs: ['Auf Kurs', 'good', 'check'], gefaehrdet: ['Gefährdet', 'warning', 'warn'], ausser_kurs: ['Außer Kurs', 'critical', 'warn'], kein_ziel: ['Kein Ziel gesetzt', 'none', 'target'] };
  const SUBS = ['nw', 'mng', 'qfp', 'fl', 'tv', 'dt', 'aps'];
  let FORMAT = null;
  const short = (k) => (FORMAT && FORMAT[k] ? FORMAT[k][1] : (k === 'alt' ? 'entfällt' : 'Allg.'));
  const subName = (k) => (FORMAT && FORMAT[k] ? FORMAT[k][0] : (k === 'alt' ? 'Entfällt im TMSnat' : 'Allgemein'));
  const LEARN_NAV = [['#/lernen', 'Heute'], ['#/lernen/plan', 'Plan'], ['#/lernen/themen', 'Themen'], ['#/lernen/tests', 'Tests'], ['#/lernen/auswertung', 'Auswertung']];
  const lnav = (active) => D.subnav(LEARN_NAV, active);
  const back = (href = '#/lernen') => `<a class="backlink" href="${href}">${ico('prev', 'sm')}Lernen</a>`;

  async function renderLearn(args) {
    const sub = args[0] || '';
    const map = { start: renderOnboarding, quellen: renderSources, themen: renderTopics, fehler: renderErrors, faellig: renderDue, tests: renderTests,
      test: () => renderTest(Number(args[1])), plan: renderPlan, auswertung: renderReview, timer: () => renderTimer(args[1] ? Number(args[1]) : null), prognose: renderForecast };
    // Einstufungstest ist Pflicht: vorher sind nur Einrichtung, Quellen, Timer und der Test selbst offen
    if (!['start', 'quellen', 'test', 'timer'].includes(sub)) {
      let g = state.learnGate;
      if (!g) {
        $app.innerHTML = topbar() + '<div class="skeleton" style="height:70px;background:none"></div><div class="skeleton"></div>';
        g = await api('study_gate');
        if (g.onboarding_done && g.placement.done) state.learnGate = g;
      }
      if (!g.onboarding_done) return renderOnboarding();
      if (!g.placement.done) return renderGate(g);
    }
    if (map[sub]) return map[sub]();
    $app.innerHTML = topbar() + '<div class="skeleton" style="height:70px;background:none"></div><div class="skeleton"></div>';
    const d = await api('study');
    FORMAT = d.format;
    if (!d.profile.onboarding_done || (d.profile.goal_version || 0) < 7) return renderOnboarding();
    const f = d.forecast;
    const a = AMPEL[f.status];
    const c = C();
    $app.innerHTML = `${topbar()}
      <header class="header fade-in"><div><div class="eyebrow">TMSnat · ${esc(dayLabel(d.profile.test_date, { day: 'numeric', month: 'long', year: 'numeric' }))} · noch ${fmt(f.weeks_left, 0)} Wochen</div><h1>Lernen<span class="accent">.</span></h1></div>
        <a class="btn primary sm" href="#/lernen/timer">${ico('timer', 'sm')}Timer</a></header>
      ${lnav('#/lernen')}
      ${ptCard(d.pt)}
      <section class="card fade-in"><div class="card-head"><div class="card-title">${ico('calendar', 'sm')}Heute</div><span class="tag">${fmt(d.today_minutes)} / ${fmt(d.today.reduce((s, b) => s + b.minutes, 0))} min</span></div>
        ${d.today.length ? blockList(d.today) : `<p class="small muted" style="margin:0">Heute nichts geplant. ${d.week.days.some((x) => x.blocks.length) ? '' : 'Lernplan für diese Woche erstellen:'}</p>`}
        ${!d.week.days.some((x) => x.blocks.length) ? `<button class="btn primary block" id="genWeek" style="margin-top:10px">${ico('spark', 'sm')}Lernwoche planen</button>` : ''}
      </section>

      ${gameCard(d.game)}
      <a class="card fade-in hero" href="#/lernen/prognose" style="display:block;color:inherit;font-weight:inherit">
        <div class="card-head"><div class="card-title">${ico('target', 'sm')}Prognose am Testtag</div><span class="status ${a[1]}">${ico(a[2], 'sm')}${a[0]}</span></div>
        <button class="btn sm ghost" id="goalEdit" style="margin:-4px 0 6px">${ico('edit', 'sm')}Ziel ändern</button>
        <div class="big num" style="font-size:34px;font-weight:700">${f.low}–${f.high}<small class="muted" style="font-size:14px;font-weight:500"> von ${f.total} richtig</small></div>
        <div class="small secondary">wahrscheinlich ca. ${f.mid}${f.target ? ` · dein Ziel: ${f.target} (${d.profile.target_pct ?? Math.round(f.target / 1.56)} %)` : ''}</div>
        ${f.target ? `<div style="position:relative;height:10px;border-radius:5px;background:var(--surface-3);margin:12px 0 4px">
          <i style="position:absolute;left:${f.low / f.total * 100}%;width:${(f.high - f.low) / f.total * 100}%;top:0;bottom:0;border-radius:5px;background:var(--${a[1] === 'none' ? 'ok' : a[1]})"></i>
          <i style="position:absolute;left:${f.target / f.total * 100}%;top:-4px;bottom:-4px;width:3px;border-radius:2px;background:var(--text-primary)"></i></div>` : ''}
        ${f.actions.map((x) => `<div class="warn">${ico('next', 'sm')}<span>${esc(x)}</span></div>`).join('')}
        <p class="small muted" style="margin:8px 0 0">${esc(f.honesty)}</p>
      </a>

      <div class="mini-grid fade-in" style="margin-bottom:14px">
        <a href="#/lernen/faellig" style="color:inherit;font-weight:inherit"><b>${d.due}</b><span>heute fällig</span></a>
        <div><b>${d.score.score ?? '–'}</b><span>Lernkraft</span></div>
        <a href="#/lernen/tests" style="color:inherit;font-weight:inherit"><b>${d.next_test ? esc(dayLabel(d.next_test.day, { day: 'numeric', month: 'numeric' })) : '–'}</b><span>${d.next_test ? esc(d.next_test.title) : 'nächster Test'}</span></a>
      </div>

      ${d.original_check.warnings.length ? `<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('warn', 'sm')}Originale</div>${d.original_check.warnings.map((w) => `<div class="small secondary" style="padding:3px 0">${esc(w)}</div>`).join('')}</section>` : ''}

      ${d.history.length >= 2 ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('chart', 'sm')}Lernkraft & Lernzeit</div><span class="tag">90 Tage</span></div>
        <div class="chart-box short"><canvas id="ch-learn"></canvas></div>
        <div class="legend"><span><i style="background:${c.s3}"></i>Lernkraft</span><span><i style="background:${D.alpha(c.s1, 0.35)}"></i>Minuten</span></div></section>` : ''}

      <div class="nav-grid fade-in">
        ${[['quellen', 'link', 'Quellen & Material'], ['fehler', 'warn', 'Fehler-Log'], ['faellig', 'refresh', 'Heute fällig'], ['prognose', 'target', 'Prognose'],
          ['timer', 'timer', 'Lerntimer'], ['start', 'edit', 'Ziele & Zeiten']]
          .map(([h, i, l]) => `<a class="card" href="#/lernen/${h}">${ico(i)}<span>${l}</span></a>`).join('')}
      </div>
      <a class="btn ghost block" href="#/wochenplanung">${ico('calendar', 'sm')}Woche planen (Sonntags-Planung)</a>`;

    bindBlocks($app, () => renderLearn([]));
    const ge = document.getElementById('goalEdit'); if (ge) ge.onclick = (e) => { e.preventDefault(); e.stopPropagation(); goalSheet(() => renderLearn([])); };
    const g = document.getElementById('genWeek');
    if (g) g.onclick = async () => { const done = spin(g, 'Plane …'); try { await post('study_generate', { day: today() }); toast('Lernwoche geplant'); renderLearn([]); } catch (e) { toast(e.message, 6000); done(); } };
    if (d.history.length >= 2) {
      const o = D.baseOptions();
      D.chart(document.getElementById('ch-learn'), { data: { labels: d.history.map((x) => parseDay(x.day).toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric' })), datasets: [
        { type: 'line', label: 'Lernkraft', data: d.history.map((x) => x.score), borderColor: c.s3, backgroundColor: c.s3, borderWidth: 2, pointRadius: 0, tension: 0.3, yAxisID: 'y', spanGaps: true },
        { type: 'bar', label: 'Minuten', data: d.history.map((x) => x.minutes), backgroundColor: D.alpha(c.s1, 0.35), yAxisID: 'y2', maxBarThickness: 10 }] },
        options: { ...o, scales: { x: o.scales.x, y: { ...o.scales.y, min: 0, max: 100 }, y2: { ...o.scales.y, position: 'right', grid: { display: false } } } } });
    }
  }

  /** Karte zum Einstufungstest 90 min (bis er gemacht ist ganz oben) */
  function ptCard(pt) {
    if (!pt || !pt.available) return '';
    if (pt.open_id) return `<a class="card fade-in hero pt-card" href="#/einstufung"><div class="card-title">${ico('play', 'sm')}Einstufungstest läuft</div><p style="margin:6px 0 0">Weitermachen – die Zeit läuft.</p></a>`;
    if (pt.done_id) return `<a class="card fade-in pt-card done" href="#/einstufung/ergebnis/${pt.done_id}"><div class="card-head"><div class="card-title">${ico('chart', 'sm')}Einstufungstest</div><span class="tag">${pt.done_pct} % · Wissen ${pt.done_knowledge_pct} %</span></div><p class="small" style="margin:4px 0 0">Ergebnis, Lösungswege und Export ansehen</p></a>`;
    return `<a class="card fade-in hero pt-card" href="#/einstufung"><div class="card-title">${ico('flag', 'sm')}Einstufungstest (90 min)</div>
      <p style="margin:6px 0 10px">48 Aufgaben in 5 Gruppen – misst genau, wo du startest. Danach richtet sich dein Lernplan danach.</p><span class="btn primary">${ico('play', 'sm')}Zum Test</span></a>`;
  }

  // ------------------------------------------------------------------ Pflicht-Einstufung (sperrt den Rest)
  function renderGate(g) {
    const p = g.placement.preview || { parts: [], warnings: [], tasks: 0, minutes: 0 };
    FORMAT = g.format || FORMAT;
    const missing = p.parts.filter((x) => !x.tasks);
    $app.innerHTML = `${topbar()}
      <header class="header fade-in"><div><div class="eyebrow">Pflicht vor dem Lernplan</div><h1>Einstufung</h1></div></header>
      <section class="card fade-in hero">
        <div class="card-title" style="margin-bottom:8px">${ico('flag', 'sm')}Erst wissen, wo du stehst</div>
        <p style="margin:0 0 10px">Bevor der Coach deinen Lernplan baut, machst du einen <b>Einstufungstest von etwa einer Stunde</b> –
          alle sieben Untertests, kurz angetestet, unter Zeitdruck. Daraus plant er, was du zuerst übst.</p>
        <div class="mini-grid"><div><b>${p.tasks}</b><span>Aufgaben</span></div><div><b>${p.minutes} min</b><span>reine Testzeit</span></div><div><b>7</b><span>Untertests</span></div></div>
        ${g.placement.open_id ? `<a class="btn primary block" href="#/lernen/test/${g.placement.open_id}" style="margin-top:14px">${ico('play', 'sm')}Weitermachen</a>`
          : `<button class="btn primary block" id="gateGo" style="margin-top:14px" ${p.tasks ? '' : 'disabled'}>${ico('play', 'sm')}Einstufung anlegen</button>`}
        <p class="small muted" style="margin:10px 0 0">Die Aufgaben kommen aus deinen echten Quellen (die App nennt dir Buch und Aufgabennummern) – nichts ist von der KI erfunden. Du kannst zwischendurch pausieren.</p>
      </section>
      <section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('list', 'sm')}So ist der Test aufgebaut</div>
        <div class="group">${p.parts.map((x) => `<div class="cell"><span class="grow"><b>${esc(x.short)}</b> ${labelChip(x.label)}<div class="small muted">${x.tasks ? esc(x.instruction) : 'Keine Aufgaben eingetragen'}</div></span><span class="num secondary">${x.tasks ? fmt(x.minutes, x.minutes % 1 ? 1 : 0) + ' min' : '–'}</span></div>`).join('')}</div>
        ${p.warnings.map((w) => `<div class="warn">${ico('warn', 'sm')}<span>${esc(w)}</span></div>`).join('')}
        ${missing.length ? `<a class="btn block" href="#/lernen/quellen" style="margin-top:10px">${ico('link', 'sm')}Quellen ergänzen (${missing.map((x) => x.short).join(', ')} fehlt)</a>` : ''}
      </section>
      <section class="card fade-in locked"><div class="card-title" style="margin-bottom:6px">${ico('lock', 'sm')}Danach frei</div>
        <div class="chips">${['Lernplan vom Coach', 'Themen', 'Tests', 'Auswertung', 'Prognose'].map((l) => `<span class="chip">${ico('lock')}${l}</span>`).join('')}</div>
        <p class="small muted" style="margin:8px 0 0">Hast du schon den langen Einstufungstest (2,5 h) gemacht, zählt der – dann siehst du diese Seite nicht.</p></section>`;
    const go = document.getElementById('gateGo');
    if (go) go.onclick = async () => { const done = spin(go, 'Lege an …'); try { const t = await post('study_test_create', { kind: 'einstufung1h' }); location.hash = '#/lernen/test/' + t.id; } catch (e) { toast(e.message, 7000); done(); } };
    $app.querySelector('.header').insertAdjacentHTML('afterend', ptCard(g.pt));
  }

  // ------------------------------------------------------------------ Ruhige Spielelemente
  function gameCard(gm) {
    if (!gm) return '';
    const bar = (pct, cls = '') => `<div class="pbar ${cls}"><i style="width:${Math.max(0, Math.min(100, pct))}%"></i></div>`;
    return `<section class="card fade-in learn-game">
      <div class="card-head"><div class="card-title">${ico('star', 'sm')}Dranbleiben</div><span class="tag">Level ${gm.level.level}</span></div>
      <div class="lg-row"><div><b class="num">${gm.streak}</b><span>${gm.streak === 1 ? 'Lerntag' : 'Lerntage'} in Folge</span></div>
        <div><b class="num">${fmt(gm.week.minutes)}<small>/${fmt(gm.week.planned)}</small></b><span>Minuten diese Woche</span></div>
        <div><b class="num">${fmt(gm.hours, 1)}</b><span>Stunden gesamt</span></div></div>
      ${gm.week.planned ? bar(gm.week.pct, gm.week.pct >= 100 ? 'ok' : '') : ''}
      <div class="small muted" style="margin-top:10px">Level ${gm.level.level + 1} in ${fmt(gm.level.missing)} Punkten (1 je Lernminute, 2 je richtige Testaufgabe)</div>${bar(gm.level.pct)}
      ${gm.next.map((m) => `<div class="ms"><div class="ms-top"><span>${fmt(m.goal)} ${esc(m.label)}</span><span class="num small">${fmt(m.value, m.value % 1 ? 1 : 0)} / ${fmt(m.goal)}</span></div>${bar(m.value / m.goal * 100)}</div>`).join('')}
      <p class="small muted" style="margin:8px 0 0">Freie Tage ohne Plan brechen die Serie nicht.</p>
    </section>`;
  }

  // ------------------------------------------------------------------ Lernblöcke (Liste, Ergebnis, Verschieben)
  function blockList(blocks) {
    return `<div class="blocks">${blocks.map((b) => `<div class="sblock ${b.status}" data-block="${b.id}">
      <div class="sb-top"><span class="sb-time num">${b.time || '–'}</span><span class="grow"><b>${esc(b.kind === 'test' ? (b.title || b.kind_name) : b.kind_name)}</b>${b.short ? ' · ' + esc(b.short) : ''} ${labelChip(b.label)}
        <div class="small muted">${b.minutes} min${b.task_target ? ` · ${b.task_target} Aufgaben` : ''}${b.status === 'erledigt' ? ` · erledigt${b.total ? ` ${b.correct}/${b.total}` : ''}` : ''}</div></span>
        ${b.status === 'erledigt' ? `<span class="ok-ico">${ico('check')}</span>` : ''}</div>
      ${b.instruction ? `<div class="small secondary" style="margin:6px 0 0">${esc(b.instruction)}</div>` : ''}
      ${b.link ? `<a class="small" href="${esc(b.link)}" target="_blank" rel="noopener">${ico('link', 'sm')} Quelle öffnen</a>` : ''}
      ${b.reason ? `<div class="small muted" style="margin-top:4px">Verschoben: ${esc(b.reason)}</div>` : ''}
      ${b.status === 'geplant' ? `<div class="row" style="margin-top:8px">${b.kind === 'test'
        ? `<button class="btn sm primary" data-test-block="${b.id}">${ico('flag', 'sm')}Test öffnen</button>`
        : `<a class="btn sm primary" href="#/lernen/timer/${b.id}">${ico('play', 'sm')}Starten</a><button class="btn sm" data-result="${b.id}">Ergebnis</button>`}
        <button class="btn sm" data-move="${b.id}">Verschieben</button></div>` : ''}
    </div>`).join('')}</div>`;
  }

  function bindBlocks(root, after) {
    root.querySelectorAll('[data-result]').forEach((b) => b.addEventListener('click', () => resultSheet(Number(b.dataset.result), after)));
    root.querySelectorAll('[data-move]').forEach((b) => b.addEventListener('click', () => moveSheet(Number(b.dataset.move), after)));
    root.querySelectorAll('[data-test-block]').forEach((b) => b.addEventListener('click', async () => {
      const done = spin(b, 'Stelle zusammen …');
      try { const t = await post('study_block_test', { id: Number(b.dataset.testBlock) }); location.hash = '#/lernen/test/' + t.id; } catch (e) { toast(e.message, 7000); done(); }
    }));
  }

  /** Nach dem Block: Wie lief's? */
  function resultSheet(id, after, usedMin) {
    const causes = { wissen: 'Wissen', zeit: 'Zeit', fluechtigkeit: 'Flüchtigkeit', taktik: 'Taktik' };
    sheet(`<h2>Wie lief der Block?</h2><form id="rf">
      <div class="row"><label class="field"><span>Richtig</span><input name="correct" type="number" min="0" inputmode="numeric"></label><label class="field"><span>von</span><input name="total" type="number" min="0" inputmode="numeric"></label>
        <label class="field"><span>Minuten</span><input name="used_min" type="number" min="1" value="${usedMin || ''}"></label></div>
      <div class="small secondary" style="margin-bottom:6px">Wie sicher fühlst du dich? (1–5)</div>
      <div class="daypick" style="grid-template-columns:repeat(5,1fr);margin-bottom:12px">${[1, 2, 3, 4, 5].map((n) => `<button type="button" data-conf="${n}">${n}</button>`).join('')}</div>
      <label class="field"><span>Hauptursache der Fehler</span><select name="cause"><option value="">–</option>${Object.entries(causes).map(([k, l]) => `<option value="${k}">${l}</option>`).join('')}</select></label>
      <label class="field"><span>Was war unklar? (kurz, optional)</span><input name="unclear" maxlength="300"></label>
      <button class="btn primary block">Speichern</button>
      <button class="btn block" type="button" id="skipB" style="margin-top:8px">Nicht geschafft (ausgelassen)</button></form>`, (el) => {
      let conf = null;
      el.querySelectorAll('[data-conf]').forEach((b) => b.addEventListener('click', () => { conf = Number(b.dataset.conf); el.querySelectorAll('[data-conf]').forEach((x) => x.setAttribute('aria-pressed', x === b)); }));
      el.querySelector('#rf').addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(e.target);
        try {
          const r = await post('study_block_result', { id, correct: fd.get('correct'), total: fd.get('total'), used_min: fd.get('used_min'), confidence: conf, cause: fd.get('cause'), unclear: fd.get('unclear') });
          closeSheet(); toast(['Gespeichert', ...(r.messages || [])].join(' '), 6000); if (after) after();
        } catch (ex) { toast(ex.message, 5000); }
      });
      el.querySelector('#skipB').onclick = async () => { await post('study_block_result', { id, status: 'ausgelassen' }); closeSheet(); toast('Wird morgen früh neu eingeplant'); if (after) after(); };
    });
  }

  function moveSheet(id, after) {
    sheet(`<h2>Block verschieben</h2><form id="mf"><div class="row"><label class="field"><span>Tag</span><input name="day" type="date" value="${addDays(today(), 1)}" required></label>
      <label class="field"><span>Uhrzeit (leer = nächste freie)</span><input name="time" type="time"></label></div>
      <label class="field"><span>Grund (optional)</span><input name="reason" maxlength="200"></label><button class="btn primary block">Verschieben</button></form>`, (el) => {
      el.querySelector('#mf').addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(e.target);
        try { await post('study_block_move', { id, day: fd.get('day'), time: fd.get('time'), reason: fd.get('reason') }); closeSheet(); toast('Verschoben – steht im Kalender'); if (after) after(); } catch (ex) { toast(ex.message, 5000); }
      });
    });
  }

  // ------------------------------------------------------------------ Onboarding (Chat-Stil, ohne KI)
  /** Rohpunkte vs. Standardwert – kurz und ehrlich erklärt */
  function goalExplain() {
    return `<details class="explain" open><summary>${ico('info', 'sm')}Prozent ist nicht gleich Testergebnis</summary>
      <p>Dein Prozentziel zählt <b>Rohpunkte</b>: wie viele der 156 Aufgaben du richtig hast. Für die Studienplatzvergabe zählt aber dein
      <b>Standardwert</b> – er vergleicht dich mit allen anderen am selben Termin. Dazu gibt es einen <b>Prozentrang</b> (wie viel Prozent gleich gut oder schlechter waren).</p>
      <p>Eine offizielle Umrechnung von Rohpunkten in den Standardwert gibt es für den TMSnat erst nach dem ersten Termin. Dein Prozentziel ist also ein gutes Arbeitsziel, aber kein garantierter Standardwert.</p>
      <p class="small muted">Offiziell: <a href="https://www.tmsnat.org" target="_blank" rel="noopener">tmsnat.org</a> · Beispiel einer Landesregel (nur der Standardwert zählt):
      <a href="https://bravors.brandenburg.de/fm/76/GVBl_II_15_2026_Anlage%205.pdf" target="_blank" rel="noopener">Verordnung Brandenburg 2026, Anlage 5</a></p></details>`;
  }

  /** Prozentziel schnell ändern – zeigt sofort Punkte, Prognose und Abstand */
  async function goalSheet(onDone) {
    const d = await api('study');
    const p = d.profile; const f = d.forecast;
    const pct0 = p.target_pct ?? (p.target_correct ? Math.round(p.target_correct / 156 * 100) : 75);
    const line = (pct) => {
      const t = Math.round(156 * pct / 100);
      if (!f) return `${t} von 156 Punkten`;
      const gap = t - f.mid;
      const st = f.low >= t ? ['auf Kurs', 'good'] : (f.mid >= t ? ['gefährdet', 'warning'] : ['außer Kurs', 'critical']);
      return `<b>${t} von 156 Punkten</b><br>Prognose heute: ${f.low}–${f.high} (wahrscheinlich ${f.mid})<br>${gap > 0 ? `Abstand: noch <b>${gap} Punkte</b>` : `Du liegst <b>${-gap} Punkte</b> über dem Ziel`} · <span class="status ${st[1]}">${st[0]}</span>`;
    };
    sheet(`<h2>Dein Ziel</h2><form id="gsf"><div class="pct-pick"><input type="range" name="pct" min="30" max="100" value="${pct0}" id="gsR"><div class="pct-out"><b class="num" id="gsV">${pct0} %</b></div></div>
      <p id="gsL" style="margin:8px 0 14px">${line(pct0)}</p>${goalExplain().replace(' open>', '>')}<button class="btn primary block" style="margin-top:12px">Ziel speichern</button></form>`, (el) => {
      const r = el.querySelector('#gsR');
      r.oninput = () => { el.querySelector('#gsV').textContent = r.value + ' %'; el.querySelector('#gsL').innerHTML = line(Number(r.value)); };
      el.querySelector('#gsf').addEventListener('submit', async (e) => { e.preventDefault(); await post('study_profile', { target_pct: Number(r.value) }); closeSheet(); toast('Ziel gespeichert'); if (onDone) onDone(); });
    });
  }

  async function renderOnboarding() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const d = await api('study_profile');
    const p = d.profile;
    const nachbau = d.sources.filter((s) => s.label === 'nachbau').map((s) => s.name);
    const pts = (pct) => Math.round(156 * pct / 100);
    const pct0 = p.target_pct ?? (p.target_correct ? Math.round(p.target_correct / 156 * 100) : 75);
    const steps = [
      { q: 'Hallo! Bevor du den Einstufungstest machst, kurz zu deinem Ziel. Wann ist dein Testtermin, und wo möchtest du studieren? Der erste TMSnat ist für den 8./9. Mai 2027 geplant.',
        f: `<label class="field"><span>Testtermin</span><input type="date" name="test_date" value="${esc(p.test_date)}" required></label>
            <label class="field"><span>Studienort / Uni (optional)</span><input name="uni" value="${esc(p.uni)}" placeholder="z. B. Humanmedizin Heidelberg"></label>` },
      { q: 'Wie viel Prozent der erreichbaren Punkte willst du holen? Jede der 156 gewerteten Aufgaben zählt 1 Punkt, falsche Antworten kosten nichts.',
        f: `<div class="pct-pick"><input type="range" name="target_pct" min="30" max="100" step="1" value="${pct0}" id="pctR"><div class="pct-out"><b class="num" id="pctV">${pct0} %</b><span id="pctP">entspricht ${pts(pct0)} von 156 Punkten</span></div></div>
            ${goalExplain()}
            <label class="field"><span>Wunsch-Ergebnis in eigenen Worten (optional)</span><input name="target_note" value="${esc(p.target_note)}"></label>` },
      { q: 'Ab wann lernst du intensiv?', f: `<input type="date" name="start_date" value="${esc(p.start_date)}" required>` },
      { q: 'Wie viel Zeit hast du zum Lernen? Und was ist fest (Schule, Arbeit, Fußball, Wege)? Termine aus dem Kalender werden automatisch freigehalten.',
        f: `<div class="row"><label class="field"><span>Stunden pro Woche</span><input type="number" name="weekly_hours" min="1" max="60" step="0.5" value="${p.weekly_hours}"></label>
            <label class="field"><span>Höchstens pro Tag (min)</span><input type="number" name="daily_max_min" min="15" max="600" step="15" value="${p.daily_max_min || 180}"></label></div>
            <div class="row"><label class="field"><span>Max. Blocklänge (min)</span><input type="number" name="max_block_min" min="20" max="180" step="5" value="${p.max_block_min}"></label>
            <label class="field"><span>Wegzeit pro Strecke (min)</span><input type="number" name="commute_min" min="0" max="180" step="5" value="${p.commute_min || 0}"></label></div>
            <label class="field"><span>Feste Zeiten (Schule/Arbeit, Fußball …)</span><textarea name="fixed_note" placeholder="z. B. Mo–Fr Schule 8–15 Uhr, Di/Do Fußball 18–20 Uhr">${esc(p.fixed_note || '')}</textarea></label>
            <div class="small secondary" style="margin:4px 0 6px">Lernzeit-Fenster (Tag, von, bis)</div><div id="wins"></div>
            <button type="button" class="linkbtn" id="addWin">${ico('plus', 'sm')}Fenster hinzufügen</button>
            <p class="small muted">Leer lassen = Standard (werktags 15:30–18 und 19:30–21 Uhr, am Wochenende 9:30–12:30 und 14–17 Uhr).</p>` },
      { q: 'Welche Materialien hast du? (Offizielle Quellen sind immer dabei.)',
        f: nachbau.map((n) => `<label class="toggle-row"><span>${esc(n)}</span><input type="checkbox" name="mat" value="${esc(n)}" ${!p.materials.length || p.materials.includes(n) ? 'checked' : ''}></label>`).join('') },
      { q: 'Wie sicher fühlst du dich in den Untertests (1 = gar nicht, 5 = sehr) – und wie hast du bisher gelernt?',
        f: SUBS.map((k) => `<div class="conf-row"><span>${esc(d.coverage.subtests.find((x) => x.key === k).name)}</span><select name="c_${k}">${[1, 2, 3, 4, 5].map((n) => `<option ${(p.confidence[k] || 3) === n ? 'selected' : ''}>${n}</option>`).join('')}</select></div>`).join('')
          + `<label class="field" style="margin-top:10px"><span>Bisher gelernt (kurz)</span><textarea name="history">${esc(p.history)}</textarea></label>` },
    ];
    let step = 0;
    const answers = [];
    const draw = () => {
      const done = step >= steps.length;
      $app.innerHTML = `${topbar()}${back()}
        <header class="header" style="margin-top:4px"><div><div class="eyebrow">Einrichtung · ${Math.min(step + 1, steps.length)}/${steps.length}</div><h1>TMSnat-Ziel<span class="accent">.</span></h1></div></header>
        <div class="chat" style="padding-bottom:20px">
          ${steps.slice(0, step).map((s, i) => `<div class="msg assistant">${esc(s.q)}</div><div class="msg user">${esc(answers[i] || 'übersprungen')}</div>`).join('')}
          ${done ? '' : `<div class="msg assistant">${esc(steps[step].q)}</div><form class="proposal" id="obf">${steps[step].f}<button class="btn primary block" style="margin-top:12px">${step === steps.length - 1 ? 'Fertig' : 'Weiter'}</button></form>`}
        </div><div id="obResult"></div>`;
      if (done) return finish();
      const form = document.getElementById('obf');
      if (step === 1) {
        const r = document.getElementById('pctR');
        r.oninput = () => { document.getElementById('pctV').textContent = r.value + ' %'; document.getElementById('pctP').textContent = `entspricht ${pts(Number(r.value))} von 156 Punkten`; };
      }
      if (step === 3) {
        const wins = document.getElementById('wins');
        const row = (w) => `<div class="row win" style="margin-bottom:6px"><select name="wd">${WD.map((n, i) => `<option value="${i + 1}" ${Number(w.weekday) === i + 1 ? 'selected' : ''}>${n}</option>`).join('')}</select>
          <input type="time" name="from" value="${esc(w.from)}"><input type="time" name="to" value="${esc(w.to)}"><button type="button" class="iconbtn" data-rm>${ico('x', 'sm')}</button></div>`;
        wins.innerHTML = (p.windows || []).map(row).join('');
        const bindRm = () => wins.querySelectorAll('[data-rm]').forEach((b) => { b.onclick = () => b.parentElement.remove(); });
        bindRm();
        document.getElementById('addWin').onclick = () => { wins.insertAdjacentHTML('beforeend', row({ weekday: 1, from: '16:00', to: '18:00' })); bindRm(); };
      }
      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(form);
        const body = {};
        let summary = '';
        if (step === 0) { body.test_date = fd.get('test_date'); body.uni = fd.get('uni'); summary = dayLabel(body.test_date, { day: 'numeric', month: 'long', year: 'numeric' }) + (body.uni ? ' · ' + body.uni : ''); }
        if (step === 1) { Object.assign(body, { target_pct: Number(fd.get('target_pct')), target_note: fd.get('target_note') }); summary = `${body.target_pct} % = ${pts(body.target_pct)} von 156 Punkten`; }
        if (step === 2) { body.start_date = fd.get('start_date'); summary = 'ab ' + dayLabel(body.start_date, { day: 'numeric', month: 'long' }); }
        if (step === 3) {
          body.weekly_hours = fd.get('weekly_hours'); body.max_block_min = fd.get('max_block_min');
          body.daily_max_min = fd.get('daily_max_min'); body.commute_min = fd.get('commute_min'); body.fixed_note = fd.get('fixed_note');
          body.windows = [...form.querySelectorAll('.win')].map((r) => ({ weekday: Number(r.querySelector('[name=wd]').value), from: r.querySelector('[name=from]').value, to: r.querySelector('[name=to]').value }));
          summary = `${body.weekly_hours} h/Woche · ${body.windows.length || 'Standard-'} Zeitfenster`;
        }
        if (step === 4) { body.materials = fd.getAll('mat'); summary = body.materials.length + ' Materialien'; }
        if (step === 5) { body.confidence = {}; SUBS.forEach((k) => { body.confidence[k] = Number(fd.get('c_' + k)); }); body.history = fd.get('history'); body.onboarding_done = true; body.goal_done = true; state.learnGate = null; summary = SUBS.map((k) => short(k) + ' ' + body.confidence[k]).join(' · '); }
        try { await post('study_profile', body); answers[step] = summary; step++; draw(); window.scrollTo(0, document.body.scrollHeight); } catch (ex) { toast(ex.message, 5000); }
      });
    };
    const finish = async () => {
      const r = await api('study_profile');
      const cov = r.coverage;
      const ST = { ok: ['Original vorhanden', 'good'], anzahl_fehlt: ['Original da – Anzahl Aufgaben eintragen', 'warning'], nur_nachbau: ['nur Nachbau', 'warning'], luecke: ['Lücke', 'critical'] };
      document.getElementById('obResult').innerHTML = `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('check', 'sm')}Passung deiner Materialien zum TMSnat</div></div>
        <table class="data"><thead><tr><th>Untertest</th><th>Aufg./min</th><th>Stand</th></tr></thead><tbody>
        ${cov.subtests.map((s) => `<tr><td><b>${esc(s.short)}</b><div class="small muted">${esc(s.original_sources.join(', ') || '–')}</div>${s.hint ? `<div class="small secondary">${esc(s.hint)}</div>` : ''}</td><td>${s.tasks} / ${fmt(s.minutes)}</td><td><span class="status ${ST[s.status][1]}" style="font-size:12px">${ST[s.status][0]}</span></td></tr>`).join('')}</tbody></table>
        <p class="small secondary">Entfällt im TMSnat (nicht oder nur minimal einplanen): ${esc(cov.dropped_subtests.join(', '))}. Bücher dazu markiert die App als „entfällt“.</p>
        <p class="small muted">Format: ${esc(cov.format_source)}</p></section>
        <section class="card"><div class="card-title" style="margin-bottom:8px">Nächste Schritte</div>
          <a class="btn primary block" href="#/lernen">Weiter zum Einstufungstest</a>
          <a class="btn block" href="#/lernen/quellen" style="margin-top:8px">Struktur deiner Materialien eintragen</a></section>`;
    };
    draw();
  }

  // ------------------------------------------------------------------ Quellen & Material-Struktur
  async function renderSources() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const d = await api('study_sources');
    FORMAT = d.format;
    const group = (label) => d.sources.filter((s) => s.label === label);
    const srcCard = (s) => `<section class="card ${s.active ? '' : 'muted-card'}">
      <div class="card-head" style="margin-bottom:6px;flex-wrap:nowrap;align-items:flex-start"><div style="flex:1;min-width:0"><b>${esc(s.name)}</b> ${labelChip(s.label)} ${s.reserve_sim ? '<span class="tag">für Probedurchläufe</span>' : ''} ${s.active ? '' : '<span class="tag">inaktiv</span>'}
        <div class="small muted">${esc(s.publisher)} · ${s.subtests.map(short).join(', ') || '–'}${s.tasks_total ? ` · ${s.tasks_total} Aufgaben` : ''}</div></div>
        <button class="iconbtn" data-edit-src="${s.id}" aria-label="Bearbeiten">${ico('edit', 'sm')}</button></div>
      ${s.link ? `<a class="small" href="${esc(s.link)}" target="_blank" rel="noopener">${ico('link', 'sm')} ${esc(s.link.replace(/^https?:\/\//, '').slice(0, 50))}</a>` : ''}
      ${s.notes ? `<div class="small secondary" style="margin-top:4px">${esc(s.notes)}</div>` : ''}
      ${s.items.length ? `<ul class="list" style="margin-top:8px">${s.items.map((i) => `<li class="tap" data-item="${i.id}" data-src="${s.id}"><span class="grow">${esc(i.title)}
        <div class="small muted">${esc(short(i.subtest))} · ${esc(d.item_kinds[i.kind] || i.kind)}${i.task_count ? ` · ${i.task_count} Aufg. (${i.used} genutzt)` : ''}${i.reserved ? ' · reserviert für Probedurchlauf' : ''} · ${esc(d.statuses[i.status])}</div></span>${ico('next', 'sm chev')}</li>`).join('')}</ul>` : ''}
      <div class="row" style="margin-top:8px"><button class="btn sm" data-add-item="${s.id}">${ico('plus', 'sm')}Eintrag</button><button class="btn sm" data-import="${s.id}">Liste einfügen</button><button class="btn sm" data-photo="${s.id}">Foto</button></div>
    </section>`;
    const ST = { ok: 'good', anzahl_fehlt: 'warning', nur_nachbau: 'warning', luecke: 'critical' };
    $app.innerHTML = `${topbar()}${back()}
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">nur Struktur · keine Inhalte</div><h1>Quellen<span class="accent">.</span></h1></div><button class="btn primary sm" id="newSrc">${ico('plus', 'sm')}Quelle</button></header>
      <section class="card"><div class="card-title" style="margin-bottom:8px">${ico('target', 'sm')}Abdeckung & freie Aufgaben</div>
        <table class="data"><thead><tr><th>Untertest</th><th>Orig. frei</th><th>Probedl.</th><th>Nachbau</th></tr></thead><tbody>
        ${d.coverage.subtests.map((s) => `<tr><td><span class="status ${ST[s.status]}" style="font-size:13px">${esc(s.short)}</span></td><td>${d.pool[s.key].original_free}</td><td>${d.pool[s.key].original_reserved}</td><td>${d.pool[s.key].nachbau_free}</td></tr>`).join('')}</tbody></table>
        <p class="small muted" style="margin:8px 0 0">Trag pro Quelle die Aufgabensets mit Anzahl ein (z. B. „Textverständnis | TV | 18“). Die App vergibt daraus konkrete Aufgabennummern – nie doppelt. Für 3 Probedurchläufe werden Originale zurückgehalten (Spalte „Probedl.“).</p></section>
      <div class="section-title">Original (offiziell)</div>${group('original').map(srcCard).join('')}
      <div class="section-title">Nachbau (testnah)</div>${group('nachbau').map(srcCard).join('')}`;
    const after = () => renderSources();
    document.getElementById('newSrc').onclick = () => sourceSheet({ label: 'nachbau', subtests: [], active: true }, after);
    $app.querySelectorAll('[data-edit-src]').forEach((b) => b.addEventListener('click', () => sourceSheet(d.sources.find((s) => s.id === Number(b.dataset.editSrc)), after)));
    $app.querySelectorAll('[data-add-item]').forEach((b) => b.addEventListener('click', () => itemSheet({ source_id: Number(b.dataset.addItem), subtest: 'nw', kind: 'aufgaben', status: 'offen' }, d, after)));
    $app.querySelectorAll('[data-item]').forEach((el) => el.addEventListener('click', () => itemSheet(d.sources.find((s) => s.id === Number(el.dataset.src)).items.find((i) => i.id === Number(el.dataset.item)), d, after)));
    $app.querySelectorAll('[data-import]').forEach((b) => b.addEventListener('click', () => importSheet(Number(b.dataset.import), '', after)));
    $app.querySelectorAll('[data-photo]').forEach((b) => b.addEventListener('click', () => photoPick(Number(b.dataset.photo), d.photo_ok, after)));
  }

  function sourceSheet(s, after) {
    sheet(`<h2>${s.id ? 'Quelle bearbeiten' : 'Neue Quelle'}</h2><form id="sf">
      <label class="field"><span>Label</span><select name="label"><option value="original" ${s.label === 'original' ? 'selected' : ''}>Original (offiziell)</option><option value="nachbau" ${s.label === 'nachbau' ? 'selected' : ''}>Nachbau (testnah)</option></select></label>
      <label class="field"><span>Name</span><input name="name" value="${esc(s.name || '')}" required></label>
      <label class="field"><span>Anbieter</span><input name="publisher" value="${esc(s.publisher || '')}"></label>
      <label class="field"><span>Link</span><input name="link" value="${esc(s.link || '')}" placeholder="https://…"></label>
      <div class="small secondary" style="margin-bottom:6px">Untertests</div>
      <div class="daypick" style="grid-template-columns:repeat(4,1fr);margin-bottom:12px">${SUBS.map((k) => `<button type="button" data-sub="${k}" aria-pressed="${(s.subtests || []).includes(k)}">${short(k)}</button>`).join('')}</div>
      <label class="field"><span>Umfang / Notiz</span><input name="notes" value="${esc(s.notes || '')}"></label>
      <label class="toggle-row"><span>Für die 3 Probedurchläufe reservieren</span><input type="checkbox" name="reserve_sim" ${s.reserve_sim ? 'checked' : ''}></label>
      <label class="toggle-row"><span>Aktiv (habe ich)</span><input type="checkbox" name="active" ${s.active !== false ? 'checked' : ''}></label>
      <button class="btn primary block" style="margin-top:10px">Speichern</button>${s.id ? '<button type="button" class="btn danger block" id="delSrc" style="margin-top:8px">Löschen</button>' : ''}</form>`, (el) => {
      const subs = new Set(s.subtests || []);
      el.querySelectorAll('[data-sub]').forEach((b) => b.addEventListener('click', () => { const k = b.dataset.sub; if (subs.has(k)) subs.delete(k); else subs.add(k); b.setAttribute('aria-pressed', subs.has(k)); }));
      el.querySelector('#sf').addEventListener('submit', async (e) => {
        e.preventDefault();
        const f = e.target;
        try { await post('study_source_save', { id: s.id || 0, label: f.label.value, name: f.name.value, publisher: f.publisher.value, link: f.link.value, notes: f.notes.value, subtests: [...subs], reserve_sim: f.reserve_sim.checked, active: f.active.checked }); closeSheet(); after(); }
        catch (ex) { toast(ex.message, 5000); }
      });
      const del = el.querySelector('#delSrc');
      if (del) del.onclick = async () => { if (!window.confirm('Quelle löschen?')) return; try { await post('study_source_delete', { id: s.id }); closeSheet(); after(); } catch (ex) { toast(ex.message, 6000); } };
    });
  }

  function itemSheet(it, d, after) {
    sheet(`<h2>${it.id ? 'Eintrag bearbeiten' : 'Neuer Eintrag'}</h2><form id="itf">
      <label class="field"><span>Titel (Kapitel, Modul, Aufgabenset)</span><input name="title" value="${esc(it.title || '')}" required></label>
      <div class="row"><label class="field"><span>Untertest</span><select name="subtest">${[...SUBS, 'alt', 'allg'].map((k) => `<option value="${k}" ${it.subtest === k ? 'selected' : ''}>${esc(subName(k))}</option>`).join('')}</select></label>
        <label class="field"><span>Art</span><select name="kind">${Object.entries(d.item_kinds).map(([k, l]) => `<option value="${k}" ${it.kind === k ? 'selected' : ''}>${l}</option>`).join('')}</select></label></div>
      <div class="row"><label class="field"><span>Anzahl Aufgaben</span><input name="task_count" type="number" min="0" value="${it.task_count || ''}"></label><label class="field"><span>Dauer (min, optional)</span><input name="minutes" type="number" min="0" value="${it.minutes || ''}"></label></div>
      <label class="field"><span>Status</span><select name="status">${Object.entries(d.statuses).map(([k, l]) => `<option value="${k}" ${it.status === k ? 'selected' : ''}>${l}</option>`).join('')}</select></label>
      <button class="btn primary block">Speichern</button>${it.id ? '<button type="button" class="btn danger block" id="delIt" style="margin-top:8px">Löschen</button>' : ''}</form>`, (el) => {
      el.querySelector('#itf').addEventListener('submit', async (e) => {
        e.preventDefault();
        const f = e.target;
        try { await post('study_item_save', { id: it.id || 0, source_id: it.source_id, title: f.title.value, subtest: f.subtest.value, kind: f.kind.value, task_count: f.task_count.value, minutes: f.minutes.value, status: f.status.value }); closeSheet(); after(); }
        catch (ex) { toast(ex.message, 5000); }
      });
      const del = el.querySelector('#delIt');
      if (del) del.onclick = async () => { try { await post('study_item_delete', { id: it.id }); closeSheet(); after(); } catch (ex) { toast(ex.message, 6000); } };
    });
  }

  function importSheet(sourceId, preset, after) {
    sheet(`<h2>Liste einfügen</h2><p class="small secondary">Eine Zeile pro Eintrag: <b>Titel | Untertest | Aufgaben | Minuten</b><br>Untertest als Kürzel: NW, MNG, QFP, FL, TV, DT, APS (ALT = entfällt).</p>
      <textarea id="imp" style="min-height:180px" placeholder="Textverständnis | TV | 18&#10;Kapitel 3 Genetik | NW&#10;Muster zuordnen | ALT">${esc(preset)}</textarea>
      <button class="btn primary block" id="doImp" style="margin-top:10px">Übernehmen</button>`, (el) => {
      el.querySelector('#doImp').onclick = async () => {
        try { const r = await post('study_import', { source_id: sourceId, text: el.querySelector('#imp').value }); closeSheet(); toast(`${r.added} Einträge übernommen${r.skipped.length ? `, ${r.skipped.length} übersprungen` : ''}`); after(); }
        catch (ex) { toast(ex.message, 5000); }
      };
    });
  }

  function photoPick(sourceId, ok, after) {
    if (!ok) { toast('Bitte zuerst im Profil „Inhaltsverzeichnis-Fotos an die KI senden“ freigeben – oder die Liste einfügen.', 7000); return; }
    const inp = document.createElement('input');
    inp.type = 'file'; inp.accept = 'image/*';
    inp.onchange = async () => {
      const file = inp.files[0];
      if (!file) return;
      toast('Foto wird gelesen …', 15000);
      try {
        const data = await shrink(file);
        const r = await post('study_photo', { source_id: sourceId, mime: 'image/jpeg', data });
        importSheet(sourceId, r.preview, after);
        toast(`${r.count} Kapitel erkannt – bitte prüfen und übernehmen`);
      } catch (ex) { toast(ex.message, 7000); }
    };
    inp.click();
  }

  /** Foto auf max. 1600 px verkleinern (spart Upload & Gemini-Kontingent) */
  function shrink(file) {
    return new Promise((resolve, reject) => {
      const img = new Image();
      img.onload = () => {
        const s = Math.min(1, 1600 / Math.max(img.width, img.height));
        const cv = document.createElement('canvas');
        cv.width = Math.round(img.width * s); cv.height = Math.round(img.height * s);
        cv.getContext('2d').drawImage(img, 0, 0, cv.width, cv.height);
        resolve(cv.toDataURL('image/jpeg', 0.85).split(',')[1]);
      };
      img.onerror = () => reject(new Error('Foto konnte nicht geladen werden'));
      img.src = URL.createObjectURL(file);
    });
  }

  // ------------------------------------------------------------------ Themen-Landkarte
  async function renderTopics() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const d = await api('study_sources');
    FORMAT = d.format;
    const items = d.sources.filter((s) => s.active).flatMap((s) => s.items.map((i) => ({ ...i, source: s.name, label: s.label })));
    const filter = state.topicFilter || 'all';
    const show = items.filter((i) => filter === 'all' || i.subtest === filter);
    const counts = (st) => items.filter((i) => i.status === st).length;
    const COL = { offen: 'var(--surface-3)', in_arbeit: 'var(--ok)', sicher: 'var(--good)', wiederholen: 'var(--warning)', entfaellt: 'var(--border-strong)' };
    $app.innerHTML = `${topbar()}
      <header class="header fade-in"><div><div class="eyebrow">${items.length} Themen & Kapitel</div><h1>Themen<span class="accent">.</span></h1></div></header>
      ${lnav('#/lernen/themen')}
      <div class="mini-grid" style="margin-bottom:12px;grid-template-columns:repeat(4,1fr)">${['offen', 'in_arbeit', 'sicher', 'wiederholen'].map((s) => `<div><b>${counts(s)}</b><span>${esc(d.statuses[s])}</span></div>`).join('')}</div>
      <div class="chipsrow">${['all', ...SUBS, 'alt'].map((k) => `<button data-f="${k}" aria-pressed="${filter === k}">${k === 'all' ? 'Alle' : esc(short(k))}</button>`).join('')}</div>
      ${show.length ? `<div class="topic-grid">${show.map((i) => `<button class="topic" data-t="${i.id}" style="--tc:${COL[i.status]}"><span class="small muted">${esc(short(i.subtest))} ${labelChip(i.label)}</span><span class="small muted" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${esc(i.source)}</span><b>${esc(i.title)}</b>
        <span class="small">${esc(d.statuses[i.status])}${i.confidence ? ` · Sicherheit ${i.confidence}/5` : ''}${i.srs_due ? ' · fällig ' + esc(dayLabel(i.srs_due, { day: 'numeric', month: 'numeric' })) : ''}</span></button>`).join('')}</div>`
        : '<section class="card"><p class="muted small" style="margin:0">Noch keine Themen – bei den Quellen die Struktur eintragen.</p><a class="btn block" href="#/lernen/quellen" style="margin-top:10px">Zu den Quellen</a></section>'}`;
    $app.querySelectorAll('[data-f]').forEach((b) => b.addEventListener('click', () => { state.topicFilter = b.dataset.f; renderTopics(); }));
    $app.querySelectorAll('[data-t]').forEach((b) => b.addEventListener('click', () => {
      const it = items.find((i) => i.id === Number(b.dataset.t));
      sheet(`<h2>${esc(it.title)}</h2><p class="small secondary">${esc(it.source)} · ${esc(subName(it.subtest))}</p>
        <div class="small secondary" style="margin-bottom:6px">Status</div><div class="daypick" style="grid-template-columns:repeat(3,1fr);margin-bottom:12px">${Object.entries(d.statuses).map(([k, l]) => `<button type="button" data-st="${k}" aria-pressed="${it.status === k}">${l}</button>`).join('')}</div>
        <div class="small secondary" style="margin-bottom:6px">Sicherheitsgefühl</div><div class="daypick" style="grid-template-columns:repeat(5,1fr)">${[1, 2, 3, 4, 5].map((n) => `<button type="button" data-c="${n}" aria-pressed="${it.confidence === n}">${n}</button>`).join('')}</div>
        <button class="btn primary block" data-close style="margin-top:14px">Fertig</button>`, (el) => {
        el.querySelectorAll('[data-st]').forEach((x) => x.addEventListener('click', async () => { await post('study_item_state', { id: it.id, status: x.dataset.st }); el.querySelectorAll('[data-st]').forEach((y) => y.setAttribute('aria-pressed', y === x)); }));
        el.querySelectorAll('[data-c]').forEach((x) => x.addEventListener('click', async () => { await post('study_item_state', { id: it.id, confidence: Number(x.dataset.c) }); el.querySelectorAll('[data-c]').forEach((y) => y.setAttribute('aria-pressed', y === x)); }));
        el.querySelector('[data-close]').addEventListener('click', () => renderTopics());
      });
    }));
  }

  // ------------------------------------------------------------------ Fehler-Log & Heute fällig
  const causeChip = (c, causes) => `<span class="tag">${esc(causes[c] || c)}</span>`;
  async function renderErrors() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const d = await api('study_errors', { params: { all: state.errAll ? '1' : '' } });
    const byCause = {};
    d.errors.forEach((e) => { byCause[e.cause] = (byCause[e.cause] || 0) + 1; });
    $app.innerHTML = `${topbar()}${back()}
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">${d.errors.length} Einträge</div><h1>Fehler-Log<span class="accent">.</span></h1></div><button class="btn primary sm" id="addErr">${ico('plus', 'sm')}Fehler</button></header>
      <div class="chips">${Object.entries(byCause).map(([k, n]) => `<span class="chip"><b>${n}</b> ${esc(d.causes[k])}</span>`).join('')}</div>
      <div class="segment">${[['', 'Offen'], ['1', 'Alle']].map(([k, l]) => `<button data-all="${k}" aria-pressed="${(state.errAll ? '1' : '') === k}">${l}</button>`).join('')}</div>
      <section class="card">${d.errors.length ? `<ul class="list">${d.errors.map((e) => `<li><span class="grow"><b>${esc(e.short)}</b> ${labelChip(e.label)} ${causeChip(e.cause, d.causes)}<div class="small">${esc(e.ref)}${e.item ? ' · ' + esc(e.item) : ''}</div>
        ${e.note && e.note.startsWith('pt:') ? `<a class="btn sm" href="#/einstufung/aufgabe/${esc(e.note.split(':')[1])}" style="margin:6px 0">${ico('refresh', 'sm')}Aufgabe nochmal lösen</a>` : (e.note ? `<div class="small secondary">${esc(e.note)}</div>` : '')}<div class="small muted">${e.resolved ? 'gelöst' : 'wiederholen am ' + esc(dayLabel(e.due, { day: 'numeric', month: 'numeric' }))} · ${e.reps}× wiederholt</div></span></li>`).join('')}</ul>` : `<div class="empty">${ico('check')}<b>Keine offenen Fehler</b>Alles wiederholt.</div>`}</section>`;
    $app.querySelectorAll('[data-all]').forEach((b) => b.addEventListener('click', () => { state.errAll = b.dataset.all === '1'; renderErrors(); }));
    document.getElementById('addErr').onclick = () => sheet(`<h2>Fehler eintragen</h2><form id="ef">
      <div class="row"><label class="field"><span>Untertest</span><select name="subtest">${SUBS.map((k) => `<option value="${k}">${esc(short(k))}</option>`).join('')}</select></label>
        <label class="field"><span>Label</span><select name="label"><option value="original">Original</option><option value="nachbau">Nachbau</option></select></label></div>
      <label class="field"><span>Aufgabe (Quelle + Nummer)</span><input name="ref" maxlength="80" placeholder="z. B. Lernplattform 1, NW 2025 Nr. 14"></label>
      <label class="field"><span>Ursache</span><select name="cause">${Object.entries(d.causes).map(([k, l]) => `<option value="${k}">${l}</option>`).join('')}</select></label>
      <label class="field"><span>Was lerne ich daraus? (kurz)</span><input name="note" maxlength="300"></label><button class="btn primary block">Speichern</button></form>`, (el) => {
      el.querySelector('#ef').addEventListener('submit', async (e) => { e.preventDefault(); const fd = new FormData(e.target); await post('study_error_add', Object.fromEntries(fd)); closeSheet(); toast('Eingetragen – morgen zur Wiederholung'); renderErrors(); });
    });
  }

  async function renderDue() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const d = await api('study_due');
    $app.innerHTML = `${topbar()}${back()}
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">verteilte Wiederholung</div><h1>Heute fällig<span class="accent">.</span></h1></div></header>
      <p class="small secondary">Erst selbst versuchen (ohne Lösung), dann ehrlich einschätzen. Gekonnt → nächster Abstand (1, 3, 7, 14, 30 Tage), nicht gekonnt → morgen wieder.</p>
      <section class="card"><div class="card-title" style="margin-bottom:8px">${ico('warn', 'sm')}Fehler (${d.errors.length})</div>
        ${d.errors.length ? `<ul class="list">${d.errors.map((e) => `<li><span class="grow"><b>${esc(e.short)}</b> ${labelChip(e.label)}<div class="small">${esc(e.ref)}</div>${e.note ? `<div class="small secondary">${esc(e.note)}</div>` : ''}</span>
          <span class="row" style="flex:none;gap:6px"><button class="btn sm primary" data-eok="${e.id}">Gekonnt</button><button class="btn sm" data-eno="${e.id}">Nochmal</button></span></li>`).join('')}</ul>` : '<p class="small muted" style="margin:0">Nichts fällig.</p>'}</section>
      <section class="card"><div class="card-title" style="margin-bottom:8px">${ico('target', 'sm')}Kapitel & Themen (${d.items.length})</div>
        ${d.items.length ? `<ul class="list">${d.items.map((i) => `<li><span class="grow"><b>${esc(i.title)}</b><div class="small muted">${esc(i.source)} · ${esc(short(i.subtest))}</div><div class="small secondary">Kernpunkte ohne Unterlagen aufschreiben, dann prüfen.</div></span>
          <select data-irev="${i.id}" style="width:auto"><option value="">Wie sicher?</option>${[1, 2, 3, 4, 5].map((n) => `<option>${n}</option>`).join('')}</select></li>`).join('')}</ul>` : '<p class="small muted" style="margin:0">Nichts fällig.</p>'}</section>`;
    $app.querySelectorAll('[data-eok],[data-eno]').forEach((b) => b.addEventListener('click', async () => { await post('study_error_review', { id: Number(b.dataset.eok || b.dataset.eno), ok: !!b.dataset.eok }); renderDue(); }));
    $app.querySelectorAll('[data-irev]').forEach((s) => s.addEventListener('change', async () => { if (!s.value) return; await post('study_item_review', { id: Number(s.dataset.irev), confidence: Number(s.value) }); toast('Gemerkt – nächste Wiederholung geplant'); renderDue(); }));
  }

  // ------------------------------------------------------------------ Tests
  async function renderTests() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const d = await api('study');
    FORMAT = d.format;
    const c = C();
    const done = d.tests;
    $app.innerHTML = `${topbar()}
      <header class="header fade-in"><div><div class="eyebrow">nur echte Aufgaben · App = Antwortbogen</div><h1>Tests<span class="accent">.</span></h1></div></header>
      ${lnav('#/lernen/tests')}
      <section class="card"><div class="card-title" style="margin-bottom:8px">${ico('flag', 'sm')}Neuer Test</div>
        <div class="row">${[['einstufung1h', 'Einstufung (~1 h)'], ['kurz', 'Kurztest (90 min)'], ['simulation', 'Probedurchlauf (298 min)'], ['einstufung', 'Einstufung lang (~2,5 h)']].map(([k, l]) => `<button class="btn sm" data-new="${k}">${l}</button>`).join('')}</div>
        <p class="small muted" style="margin:8px 0 0">Einstufung und Kurztests bestehen nur aus Originalen. Fehlen welche, zeigt die App „nur Nachbau verfügbar“ und wertet getrennt aus. Für die Probedurchläufe sind Originale reserviert.</p></section>
      ${d.open_tests.length ? `<section class="card"><div class="card-title" style="margin-bottom:8px">Offen</div><ul class="list">${d.open_tests.map((t) => `<li class="tap" data-open="${t.id}"><span class="grow"><b>${esc(t.name)}</b><div class="small muted">${t.minutes} min · ${t.tasks} Aufgaben · ${t.labels.map((l) => (LABEL[l] || [l])[0]).join(', ')}</div></span>${ico('next', 'sm chev')}</li>`).join('')}</ul></section>` : ''}
      ${done.length >= 2 ? `<section class="card"><div class="card-title" style="margin-bottom:8px">${ico('chart', 'sm')}Entwicklung je Untertest (%)</div><div class="chart-box"><canvas id="ch-tests"></canvas></div></section>` : ''}
      <section class="card"><div class="card-title" style="margin-bottom:8px">Ergebnisse</div>${done.length ? `<ul class="list">${done.map((t) => `<li class="tap" data-open="${t.id}"><span class="grow"><b>${esc(t.name)}</b>
        <div class="small muted">${esc(dayLabel(t.finished_at.slice(0, 10), { day: 'numeric', month: 'short' }))}${t.original_pct != null ? ` · Original ${t.original_pct} %` : ''}</div></span><b class="num">${t.pct} %</b>${ico('next', 'sm chev')}</li>`).join('')}</ul>` : '<p class="small muted" style="margin:0">Noch kein Test.</p>'}</section>`;
    $app.querySelectorAll('[data-open]').forEach((el) => el.addEventListener('click', () => { location.hash = '#/lernen/test/' + el.dataset.open; }));
    $app.querySelectorAll('[data-new]').forEach((b) => b.addEventListener('click', () => newTest(b.dataset.new)));
    if (done.length >= 2) {
      const list = [...done].reverse();
      const cols = [c.s1, c.s2, c.s3, c.s4, c.warning, c.yoga, c.critical];
      D.chart(document.getElementById('ch-tests'), { type: 'line', data: { labels: list.map((t) => parseDay(t.finished_at.slice(0, 10)).toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric' })),
        datasets: SUBS.map((k, i) => ({ label: short(k), data: list.map((t) => (t.per_subtest || {})[k] ?? null), borderColor: cols[i], backgroundColor: cols[i], borderWidth: 2, pointRadius: 3, spanGaps: true, tension: 0.2 })) },
        options: { ...D.baseOptions(), plugins: { ...D.baseOptions().plugins, legend: { display: true, position: 'bottom', labels: { boxWidth: 10 } } } } });
    }
  }

  async function newTest(kind) {
    const p = await api('study_test_preview', { params: { kind } });
    sheet(`<h2>${esc({ einstufung1h: 'Einstufungstest (ca. 1 h)', einstufung: 'Einstufungstest (lang)', kurz: 'Kurztest', simulation: 'Probedurchlauf' }[kind])}</h2>
      <p class="small secondary">${p.tasks} Aufgaben · ca. ${p.minutes} min${kind === 'einstufung' ? ' (auch an 2 Tagen möglich)' : ''}${kind === 'simulation' ? ' + 60 min Pause' : ''}</p>
      <ul class="list">${p.parts.map((x) => `<li><span class="grow"><b>${esc(x.short)}</b> ${labelChip(x.label)} · ${x.tasks} Aufg. · ${fmt(x.minutes, x.minutes % 1 ? 1 : 0)} min<div class="small secondary">${esc(x.instruction)}</div></span></li>`).join('')}</ul>
      ${p.warnings.map((w) => `<div class="warn">${ico('warn', 'sm')}<span>${esc(w)}</span></div>`).join('')}
      <button class="btn primary block" id="mk" style="margin-top:12px">Test anlegen</button>
      <p class="small muted">Beim Anlegen werden die Aufgaben fest vergeben (kommen nicht doppelt). Verwerfen gibt sie wieder frei, solange nichts eingetragen ist.</p>`, (el) => {
      el.querySelector('#mk').onclick = async () => { try { const t = await post('study_test_create', { kind }); closeSheet(); location.hash = '#/lernen/test/' + t.id; } catch (e) { toast(e.message, 7000); } };
    });
  }

  /** Test durchführen: Timer pro Untertest, digitaler Antwortbogen, Lösungsschlüssel, Auswertung */
  async function renderTest(id) {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const t = await api('study_test', { params: { id } });
    if (t.status === 'fertig') return drawResult(t);
    const timers = state.testTimers = state.testTimers || {};
    const lastTap = {};
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen/tests">${ico('prev', 'sm')}Tests</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">${t.parts.reduce((s, p) => s + p.tasks, 0)} Aufgaben · ${Math.round(t.parts.reduce((s, p) => s + p.minutes, 0))} min</div><h1 style="font-size:28px">${esc(t.name)}</h1></div></header>
      <p class="small secondary">Löse die Aufgaben bei der Quelle unter Zeitdruck. Tippe hier deine Antwort (A–E). Danach Lösungsschlüssel eingeben oder richtig/falsch markieren. Immer eine Antwort geben – falsche Antworten kosten nach bisherigen Infos keine Punkte.</p>
      ${t.parts.map((p) => p.tasks ? `<section class="card test-part" data-part="${p.no}">
        <div class="card-head"><div><b>${p.no}. ${esc(p.name)}</b> ${labelChip(p.label)}<div class="small secondary">${esc(p.instruction)}</div></div></div>
        <div class="timer-row"><span class="num ptimer" id="pt${p.no}">${mmss(p.minutes * 60)}</span><button class="btn sm primary" data-start="${p.no}">${ico('play', 'sm')}Start</button></div>
        <div class="sheet-grid">${Array.from({ length: p.tasks }, (_, i) => i + 1).map((n) => { const a = (t.answers[p.no] || {})[n] || {};
          const srcNo = taskSource(p, n);
          return `<div class="ans-row ${a.correct === 1 ? 'right' : (a.correct === 0 ? 'wrong' : '')}" data-task="${n}"><span class="ans-no">${n}<small>${esc(srcNo)}</small></span>
            ${['A', 'B', 'C', 'D', 'E'].map((L) => `<button type="button" data-ans="${L}" aria-pressed="${a.answer === L}">${L}</button>`).join('')}
            <button type="button" class="mark" data-ok="1" aria-pressed="${a.correct === 1}" aria-label="richtig">${ico('check', 'sm')}</button><button type="button" class="mark" data-ok="0" aria-pressed="${a.correct === 0}" aria-label="falsch">${ico('x', 'sm')}</button>
            ${a.correct === 0 ? `<select data-cause style="grid-column:1/-1">${['', 'wissen', 'zeit', 'fluechtigkeit', 'taktik'].map((c) => `<option value="${c}" ${a.cause === c ? 'selected' : ''}>${c ? t.causes[c] : 'Fehlerursache?'}</option>`).join('')}</select>` : ''}
          </div>`; }).join('')}</div>
        <div class="row" style="margin-top:8px"><input data-key placeholder="Lösungsschlüssel, z. B. BDAEC…" style="flex:2"><button class="btn sm" data-applykey="${p.no}">Abgleichen</button></div>
      </section>` : `<section class="card"><b>${esc(p.short)}</b> ${labelChip('fehlt')}<div class="small muted">${esc(p.instruction)}</div></section>`).join('')}
      <button class="btn primary block" id="finishTest">${ico('check', 'sm')}Test auswerten</button>
      <button class="btn ghost block" id="cancelTest" style="margin-top:8px">Test verwerfen</button>`;
    keepAwake(true);
    D.onLeave(() => { keepAwake(false); Object.values(timers).forEach((x) => clearInterval(x.iv)); });
    // Timer je Teil (Countdown, Ton am Ende)
    $app.querySelectorAll('[data-start]').forEach((b) => b.addEventListener('click', () => {
      const no = Number(b.dataset.start);
      const p = t.parts[no - 1];
      const key = `${id}-${no}`;
      if (timers[key] && timers[key].running) { timers[key].running = false; b.innerHTML = ico('play', 'sm') + 'Weiter'; return; }
      timers[key] = timers[key] || { left: p.minutes * 60, running: false };
      timers[key].running = true;
      timers[key].last = Date.now();
      lastTap[no] = Date.now();
      b.innerHTML = ico('pause', 'sm') + 'Pause';
      clearInterval(timers[key].iv);
      timers[key].iv = setInterval(() => {
        const tm = timers[key];
        if (!tm.running) return;
        const now = Date.now(); tm.left -= (now - tm.last) / 1000; tm.last = now;
        const el = document.getElementById('pt' + no);
        if (el) { el.textContent = mmss(Math.max(0, tm.left)); el.classList.toggle('late', tm.left <= 0); }
        if (tm.left <= 0 && !tm.rang) { tm.rang = true; beep(); toast(`Zeit für ${p.short} ist um – noch offene Aufgaben schnell tippen (raten!).`, 6000); }
      }, 500);
    }));
    $app.querySelectorAll('.test-part').forEach((sec) => {
      const no = Number(sec.dataset.part);
      sec.querySelectorAll('.ans-row').forEach((row) => {
        const task = Number(row.dataset.task);
        row.querySelectorAll('[data-ans]').forEach((b) => b.addEventListener('click', async () => {
          const secs = lastTap[no] ? Math.round((Date.now() - lastTap[no]) / 1000) : null;
          lastTap[no] = Date.now();
          row.querySelectorAll('[data-ans]').forEach((x) => x.setAttribute('aria-pressed', x === b));
          try { await post('study_test_answer', { id, part: no, task, data: { answer: b.dataset.ans, ...(secs ? { seconds: secs } : {}) } }); } catch (e) { toast(e.message); }
        }));
        row.querySelectorAll('[data-ok]').forEach((b) => b.addEventListener('click', async () => {
          const ok = Number(b.dataset.ok);
          await post('study_test_answer', { id, part: no, task, data: { correct: ok } });
          renderTest(id);
        }));
        const cs = row.querySelector('[data-cause]');
        if (cs) cs.addEventListener('change', () => post('study_test_answer', { id, part: no, task, data: { cause: cs.value } }));
      });
      const kb = sec.querySelector('[data-applykey]');
      kb.addEventListener('click', async () => { try { await post('study_test_key', { id, part: no, key: sec.querySelector('[data-key]').value }); toast('Abgeglichen – Schlüssel wird nicht gespeichert'); renderTest(id); } catch (e) { toast(e.message, 6000); } });
    });
    document.getElementById('finishTest').onclick = async () => { try { const r = await post('study_test_finish', { id }); drawResult(r); window.scrollTo(0, 0); } catch (e) { toast(e.message, 6000); } };
    document.getElementById('cancelTest').onclick = async () => { if (!window.confirm('Test verwerfen? Die Aufgaben werden wieder frei.')) return; try { await post('study_test_cancel', { id }); location.hash = '#/lernen/tests'; } catch (e) { toast(e.message, 6000); } };
  }

  /** Aufgabennummer in der Quelle zu Aufgabe n des Teils */
  function taskSource(p, n) {
    let k = n;
    for (const s of p.segments) {
      const len = s.to - s.from + 1;
      if (k <= len) return `Nr. ${s.from + k - 1}`;
      k -= len;
    }
    return '';
  }

  let actx = null;
  function beep() {
    try { actx = actx || new (window.AudioContext || window.webkitAudioContext)(); const o = actx.createOscillator(); const g = actx.createGain(); o.frequency.value = 880; o.connect(g).connect(actx.destination); g.gain.value = 0.25; o.start(); o.stop(actx.currentTime + 0.4); } catch (e) { /* kein Ton */ }
  }

  function drawResult(t) {
    const r = t.result;
    const c = C();
    const per = Object.values(r.per_subtest);
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen/tests">${ico('prev', 'sm')}Tests</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">${esc(t.finished_at ? dayLabel(t.finished_at.slice(0, 10)) : '')}</div><h1 style="font-size:28px">${esc(t.name)}</h1></div></header>
      <div class="mini-grid" style="margin-bottom:14px"><div><b>${r.correct}/${r.total}</b><span>richtig</span></div><div><b>${r.original_pct ?? '–'} %</b><span>Original</span></div><div><b>${r.nachbau_pct ?? '–'}${r.nachbau_pct != null ? ' %' : ''}</b><span>Nachbau (getrennt)</span></div></div>
      <section class="card"><div class="card-title" style="margin-bottom:8px">${ico('chart', 'sm')}Je Untertest</div>
        <table class="data"><thead><tr><th>Untertest</th><th>richtig</th><th>%</th><th>s/Aufg.</th></tr></thead><tbody>
        ${per.map((x) => `<tr><td>${esc(x.short)} ${labelChip(x.label)}</td><td>${x.correct}/${x.total}</td><td><b>${x.pct}</b></td><td>${x.sec_per_task ?? '–'}<span class="muted"> / ${x.target_sec}</span></td></tr>`).join('')}</tbody></table>
        <p class="small muted" style="margin:6px 0 0">s/Aufg. = deine Zeit pro Aufgabe / Zielzeit im echten Test.</p></section>
      ${r.compare && r.compare.length ? `<section class="card"><div class="card-title" style="margin-bottom:8px">Vergleich zum letzten Test</div>${r.compare.map((x) => `<div class="zone" style="grid-template-columns:50px 1fr 70px"><b>${esc(x.subtest)}</b><div class="bar"><i style="width:${x.now}%;background:${x.now >= x.before ? c.good : c.warning}"></i></div><span class="num small">${x.before} → ${x.now} %</span></div>`).join('')}</section>` : ''}
      <section class="card"><div class="card-title" style="margin-bottom:8px">Fehlerursachen</div><div class="chips">${Object.entries(r.causes).filter(([, n]) => n).map(([k, n]) => `<span class="chip"><b>${n}</b> ${esc(t.causes[k])}</span>`).join('') || '<span class="muted small">keine</span>'}</div>
        ${r.strengths.length ? `<p class="small" style="margin:6px 0 0">Stärken: <b>${esc(r.strengths.join(', '))}</b></p>` : ''}${r.weaknesses.length ? `<p class="small" style="margin:4px 0 0">Schwächen (mehr Zeit im Plan): <b>${esc(r.weaknesses.join(', '))}</b></p>` : ''}
        <p class="small muted" style="margin:8px 0 0">Falsche Aufgaben stehen jetzt im Fehler-Log und kommen zur Wiederholung. Prognose und Lernplan sind aktualisiert.</p></section>
      <a class="btn primary block" href="#/lernen/prognose">${ico('target', 'sm')}Neue Prognose ansehen</a>`;
    keepAwake(false);
  }

  // ------------------------------------------------------------------ Prognose
  async function renderForecast() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const d = await api('study');
    FORMAT = d.format;
    const f = d.forecast;
    const a = AMPEL[f.status];
    const c = C();
    const hist = d.history.filter((x) => x.forecast_mid != null);
    $app.innerHTML = `${topbar()}${back()}
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">ehrlich · mit Bandbreite</div><h1>Prognose<span class="accent">.</span></h1></div><span class="status ${a[1]}">${ico(a[2], 'sm')}${a[0]}</span></header>
      <section class="card"><div class="big num" style="font-size:34px;font-weight:700">${f.low}–${f.high}<small class="muted" style="font-size:14px"> von ${f.total}</small></div>
        <p class="small secondary">Mittlere Schätzung ${f.mid}${f.target ? ` · Ziel ${f.target} · fehlen ca. ${Math.max(0, f.target - f.mid)}` : ''} · noch ${fmt(f.weeks_left, 0)} Wochen</p>
        ${f.actions.map((x) => `<div class="warn">${ico('next', 'sm')}<span>${esc(x)}</span></div>`).join('')}<p class="small muted">${esc(f.honesty)}</p></section>
      ${hist.length >= 2 ? `<section class="card"><div class="card-title" style="margin-bottom:8px">Verlauf der Prognose</div><div class="chart-box"><canvas id="ch-fc"></canvas></div></section>` : ''}
      <section class="card"><div class="card-title" style="margin-bottom:8px">${ico('chart', 'sm')}Je Untertest – wo bringt die nächste Stunde am meisten?</div>
        <table class="data"><thead><tr><th>Untertest</th><th>jetzt</th><th>Testtag</th><th>Pkt/h</th></tr></thead><tbody>
        ${Object.values(f.subtests).map((s) => `<tr><td>${esc(s.short)}${s.assumed ? ' <span class="muted small">(Selbsteinsch.)</span>' : ''}</td><td>${s.now_pct} %</td><td><b>${s.end_pct} %</b><div class="small muted">≈ ${fmt(s.expected, 1)}/${s.tasks}</div></td><td>${fmt(s.points_per_hour, 2)}</td></tr>`).join('')}</tbody></table>
        <p class="small muted" style="margin:8px 0 0">Pkt/h = geschätzte zusätzliche richtige Aufgaben pro Lernstunde (Annahme: Wissen steigt schneller als Logik; wird mit deinen Tests genauer). Jede Aufgabe zählt gleich viel – Taktik: nie eine Aufgabe leer lassen.</p></section>`;
    if (hist.length >= 2) {
      const o = D.baseOptions();
      o.scales.y.min = 0; o.scales.y.max = f.total;
      D.chart(document.getElementById('ch-fc'), { type: 'line', data: { labels: hist.map((x) => parseDay(x.day).toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric' })), datasets: [
        { data: hist.map((x) => x.forecast_high), borderWidth: 0, pointRadius: 0, fill: false },
        { data: hist.map((x) => x.forecast_low), borderWidth: 0, pointRadius: 0, fill: '-1', backgroundColor: c.s1soft },
        { label: 'Prognose', data: hist.map((x) => x.forecast_mid), borderColor: c.s1, borderWidth: 2, pointRadius: 2 },
        ...(f.target ? [{ label: 'Ziel', data: hist.map(() => f.target), borderColor: c.critical, borderDash: [5, 4], borderWidth: 1.5, pointRadius: 0 }] : [])] }, options: o });
    }
  }

  // ------------------------------------------------------------------ Lernplan
  async function renderPlan() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const ref = state.planWeek || today();
    const w = await api('study_week', { params: { day: ref } });
    const curMon = w.week_start;
    $app.innerHTML = `${topbar()}
      <header class="header fade-in"><div><div class="eyebrow">${esc(w.phase_name)}${w.engine ? ' · ' + (w.engine === 'ai' ? 'Coach' : 'Regeln') : ''}</div><h1>Lernplan<span class="accent">.</span></h1></div></header>
      ${lnav('#/lernen/plan')}
      <div class="weeknav"><button class="iconbtn" id="pw">${ico('prev')}</button><span class="lbl">${esc(dayLabel(curMon, { day: 'numeric', month: 'short' }))} – ${esc(dayLabel(addDays(curMon, 6), { day: 'numeric', month: 'short' }))}${w.goal_hours ? ` · Ziel ${fmt(w.goal_hours, 1)} h` : ''}</span><button class="iconbtn" id="nw">${ico('next')}</button></div>
      ${w.focus ? `<section class="card"><p class="reason" style="margin:0">${esc(w.focus)}</p></section>` : ''}
      ${(w.warnings || []).map((x) => `<div class="warn">${ico('warn', 'sm')}<span>${esc(x)}</span></div>`).join('')}
      ${w.days.map((d) => `<section class="card"><div class="card-head" style="margin-bottom:6px"><b>${esc(dayLabel(d.day, { weekday: 'long', day: 'numeric', month: 'numeric' }))}</b><span class="tag">${fmt(d.minutes_done)} / ${fmt(d.blocks.reduce((s, b) => s + b.minutes, 0))} min</span></div>
        ${d.blocks.length ? blockList(d.blocks) : '<div class="small muted">frei</div>'}</section>`).join('')}
      <div class="row" style="margin-bottom:14px"><input id="hrs" type="number" min="0" max="60" step="0.5" placeholder="Stunden (optional)" style="flex:1"><button class="btn" id="regen">${ico('refresh', 'sm')}Woche neu planen</button></div>
      <section class="card"><div class="card-title" style="margin-bottom:8px">${ico('flag', 'sm')}Fahrplan bis zum Test</div>
        <ul class="list">${w.roadmap.map((r) => `<li><span class="time">${esc(dayLabel(r.week_start, { day: 'numeric', month: 'numeric' }))}</span><span class="grow"><b>${esc(r.phase_name)}</b> · ${fmt(r.goal_hours, 1)} h<div class="small muted">${esc(r.milestone)}</div></span><span class="num small">${r.done_hours ? fmt(r.done_hours, 1) + ' h' : ''}</span></li>`).join('')}</ul></section>`;
    document.getElementById('pw').onclick = () => { state.planWeek = addDays(curMon, -7); renderPlan(); };
    document.getElementById('nw').onclick = () => { state.planWeek = addDays(curMon, 7); renderPlan(); };
    document.getElementById('regen').onclick = async (e) => {
      const done = spin(e.currentTarget, 'Plane …');
      try { await post('study_generate', { day: curMon, force: true, hours: document.getElementById('hrs').value }); toast('Neu geplant (erledigte Blöcke bleiben)'); renderPlan(); } catch (ex) { toast(ex.message, 6000); done(); }
    };
    bindBlocks($app, renderPlan);
  }

  // ------------------------------------------------------------------ Auswertung
  async function renderReview() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const period = state.reviewPeriod || 'week';
    const r = await api('study_review', { params: { period } });
    const c = C();
    const b = r.body;
    $app.innerHTML = `${topbar()}
      <header class="header fade-in"><div><div class="eyebrow">${esc(dayLabel(r.from, { day: 'numeric', month: 'short' }))} – ${esc(dayLabel(r.to, { day: 'numeric', month: 'short' }))}</div><h1>Auswertung<span class="accent">.</span></h1></div></header>
      ${lnav('#/lernen/auswertung')}
      <div class="segment">${[['week', 'Woche'], ['month', 'Monat']].map(([k, l]) => `<button data-p="${k}" aria-pressed="${period === k}">${l}</button>`).join('')}</div>
      <div class="mini-grid" style="margin-bottom:14px"><div><b>${fmt(r.done_min / 60, 1)} h</b><span>gelernt</span></div><div><b>${fmt(r.plan_min / 60, 1)} h</b><span>geplant</span></div><div><b>${r.original_tasks}/${r.original_tasks + r.nachbau_tasks}</b><span>Aufg. Original</span></div></div>
      ${r.days.length ? `<section class="card"><div class="card-title" style="margin-bottom:8px">Lernzeit vs. Plan</div><div class="chart-box short"><canvas id="ch-rv"></canvas></div></section>` : ''}
      <section class="card"><div class="card-title" style="margin-bottom:8px">Je Untertest</div>${Object.keys(r.per_subtest).length ? `<table class="data"><thead><tr><th></th><th>min (Plan)</th><th>richtig</th></tr></thead><tbody>
        ${Object.values(r.per_subtest).map((x) => `<tr><td><b>${esc(x.short)}</b></td><td>${x.done_min} (${x.plan_min})</td><td>${x.pct != null ? x.pct + ' %' : '–'}</td></tr>`).join('')}</tbody></table>` : '<p class="small muted" style="margin:0">Noch keine Daten.</p>'}</section>
      ${r.tips.length ? `<section class="card"><div class="card-title" style="margin-bottom:8px">${ico('spark', 'sm')}Tipps</div>${r.tips.map((t) => `<div class="small" style="padding:4px 0">${esc(t)}</div>`).join('')}</section>` : ''}
      <section class="card"><div class="card-title" style="margin-bottom:8px">${ico('moon', 'sm')}Schlaf, Erholung & Lernleistung</div>
        ${b.note ? `<p class="small muted" style="margin:0">${esc(b.note)}</p>` : `
        <dl class="kv" style="margin:0"><dt>Trefferquote nach < 6,5 h Schlaf</dt><dd>${b.after_short_sleep ?? '–'} %</dd><dt>nach ≥ 7 h Schlaf</dt><dd>${b.after_good_sleep ?? '–'} %</dd>
        ${b.sleep ? `<dt>Zusammenhang Schlaf und Treffer</dt><dd>${b.sleep.r > 0 ? '+' : ''}${fmt(b.sleep.r, 2)} (${b.sleep.n} Tage)</dd>` : ''}${b.readiness ? `<dt>Bereitschaft und Treffer</dt><dd>${b.readiness.r > 0 ? '+' : ''}${fmt(b.readiness.r, 2)}</dd>` : ''}
        <dt>Beste Lernzeit</dt><dd>${esc(b.best_time || '–')}</dd></dl>`}</section>`;
    $app.querySelectorAll('[data-p]').forEach((x) => x.addEventListener('click', () => { state.reviewPeriod = x.dataset.p; renderReview(); }));
    if (r.days.length) {
      const o = D.baseOptions();
      D.chart(document.getElementById('ch-rv'), { type: 'bar', data: { labels: r.days.map((x) => parseDay(x.day).toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric' })), datasets: [
        { label: 'Plan', data: r.days.map((x) => x.plan_minutes), backgroundColor: c.s1soft, maxBarThickness: 18 },
        { label: 'Gelernt', data: r.days.map((x) => x.minutes), backgroundColor: c.s2, maxBarThickness: 18 }] }, options: o });
    }
  }

  // ------------------------------------------------------------------ Lerntimer (Fokus, Pausen zählen nicht)
  async function renderTimer(blockId) {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const [d, src] = await Promise.all([api('study'), api('study_sources')]);
    FORMAT = d.format;
    const block = blockId ? d.week.days.flatMap((x) => x.blocks).find((b) => b.id === blockId) : null;
    const items = src.sources.filter((s) => s.active).flatMap((s) => s.items.filter((i) => i.status !== 'entfaellt').map((i) => ({ ...i, source: s.name })));
    const tm = state.studyTimer = state.studyTimer && state.studyTimer.blockId === blockId ? state.studyTimer : { blockId, focus: 25, brk: 5, phase: 'bereit', left: 25 * 60, net: 0, startedAt: null, last: null };
    const draw = () => {
      $app.innerHTML = `${topbar()}${back()}
        <header class="header" style="margin-top:4px"><div><div class="eyebrow">${block ? esc(block.kind_name + ' · ' + block.short) : 'freie Lernzeit'}</div><h1>Lerntimer<span class="accent">.</span></h1></div></header>
        ${block ? `<section class="card"><div class="small secondary">${esc(block.instruction)}</div></section>` : ''}
        <section class="card" style="text-align:center">
          <div class="small muted" style="text-transform:uppercase;letter-spacing:.1em">${tm.phase === 'pause' ? 'Pause – zählt nicht' : (tm.phase === 'fokus' ? 'Fokus' : 'Bereit')}</div>
          <div class="num" id="tmClock" style="font-size:64px;font-weight:700;line-height:1.1">${mmss(tm.left)}</div>
          <div class="small secondary">netto gelernt: <b id="tmNet">${fmt(tm.net / 60, 0)}</b> min</div>
          <div class="row" style="margin-top:12px"><button class="btn primary" id="tmGo">${tm.phase === 'fokus' && !tm.paused ? ico('pause', 'sm') + 'Pause' : ico('play', 'sm') + (tm.phase === 'bereit' ? 'Start' : 'Weiter')}</button><button class="btn" id="tmEnd">${ico('check', 'sm')}Beenden</button></div>
        </section>
        <section class="card"><div class="row"><label class="field"><span>Fokus (min)</span><input type="number" id="tmF" value="${tm.focus}" min="5" max="120"></label><label class="field"><span>Pause (min)</span><input type="number" id="tmB" value="${tm.brk}" min="1" max="30"></label></div>
          ${block ? '' : `<label class="field"><span>Untertest</span><select id="tmSub">${SUBS.map((k) => `<option value="${k}">${esc(short(k))}</option>`).join('')}</select></label>
          <label class="field"><span>Material (optional)</span><select id="tmItem"><option value="">–</option>${items.map((i) => `<option value="${i.id}">${esc(short(i.subtest))} · ${esc(i.title)} (${esc(i.source)})</option>`).join('')}</select></label>`}
          <p class="small muted" style="margin:0">Pomodoro: ${tm.focus} min Fokus, ${tm.brk} min Pause. Nur Fokuszeit zählt als Lernzeit.</p></section>`;
      document.getElementById('tmF').onchange = (e) => { tm.focus = Number(e.target.value) || 25; if (tm.phase === 'bereit') { tm.left = tm.focus * 60; draw(); } };
      document.getElementById('tmB').onchange = (e) => { tm.brk = Number(e.target.value) || 5; };
      document.getElementById('tmGo').onclick = () => {
        if (tm.phase === 'bereit') { tm.phase = 'fokus'; tm.startedAt = tm.startedAt || new Date(); tm.paused = false; }
        else if (tm.phase === 'fokus') tm.paused = !tm.paused;
        else if (tm.phase === 'pause') { tm.phase = 'fokus'; tm.left = tm.focus * 60; tm.paused = false; }
        tm.last = Date.now();
        keepAwake(true);
        draw();
      };
      document.getElementById('tmEnd').onclick = async () => {
        clearInterval(tm.iv); keepAwake(false);
        const min = Math.round(tm.net / 60);
        if (min < 1) { toast('Unter 1 Minute – nicht gespeichert'); state.studyTimer = null; location.hash = '#/lernen'; return; }
        const pad = (n) => String(n).padStart(2, '0');
        const s = tm.startedAt;
        const startedAt = `${s.getFullYear()}-${pad(s.getMonth() + 1)}-${pad(s.getDate())} ${pad(s.getHours())}:${pad(s.getMinutes())}:${pad(s.getSeconds())}`;
        try {
          await post('study_session', { started_at: startedAt, minutes: tm.net / 60, subtest: block ? block.subtest : document.getElementById('tmSub').value,
            item_id: block ? block.item_id : (Number(document.getElementById('tmItem').value) || null), block_id: block ? block.id : null });
          state.studyTimer = null;
          if (block) resultSheet(block.id, () => { location.hash = '#/lernen'; }, min);
          else { toast(`${min} min gespeichert`); location.hash = '#/lernen'; }
        } catch (e) { toast(e.message, 5000); }
      };
    };
    clearInterval(tm.iv);
    tm.iv = setInterval(() => {
      if (tm.phase === 'bereit' || tm.paused) { tm.last = Date.now(); return; }
      const now = Date.now(); const dt = (now - (tm.last || now)) / 1000; tm.last = now;
      tm.left -= dt;
      if (tm.phase === 'fokus') tm.net += dt;
      if (tm.left <= 0) {
        beep();
        if (tm.phase === 'fokus') { tm.phase = 'pause'; tm.left = tm.brk * 60; toast('Pause! Aufstehen, trinken, kurz bewegen.'); }
        else { tm.phase = 'fokus'; tm.left = tm.focus * 60; toast('Weiter geht’s'); }
        draw();
      }
      const cl = document.getElementById('tmClock'); if (cl) cl.textContent = mmss(Math.max(0, tm.left));
      const nt = document.getElementById('tmNet'); if (nt) nt.textContent = fmt(tm.net / 60, 0);
    }, 500);
    D.onLeave(() => { clearInterval(tm.iv); keepAwake(false); });
    draw();
  }

  // ------------------------------------------------------------------ Sonntags-Planung
  async function renderWeekPlan() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const w = await api('weekplan', { params: state.wpWeek ? { week: state.wpWeek } : {} });
    const cats = w.categories;
    const evRow = (e, i) => `<li class="cat-${esc(e.category)}"><span class="catbar"></span><span class="grow"><b>${esc(e.title)}</b><div class="small muted">${esc(dayLabel(e.day, { weekday: 'short', day: 'numeric', month: 'numeric' }))} ${e.all_day ? 'ganztägig' : esc(e.from) + (e.to ? '–' + esc(e.to) : '')} · ${esc(cats[e.category] || '')}</div></span><button class="iconbtn" data-rm="${i}">${ico('x', 'sm')}</button></li>`;
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/heute">${ico('prev', 'sm')}Heute</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">Woche ab ${esc(dayLabel(w.week_start, { day: 'numeric', month: 'long' }))} · ${w.status === 'bestaetigt' ? 'bestätigt' : 'Entwurf'}</div><h1>Woche planen<span class="accent">.</span></h1></div></header>
      <div class="weeknav"><button class="iconbtn" id="wpPrev" aria-label="Woche zurück">${ico('prev')}</button><span class="lbl">${esc(dayLabel(w.week_start, { day: 'numeric', month: 'short' }))} – ${esc(dayLabel(addDays(w.week_start, 6), { day: 'numeric', month: 'short' }))}</span><button class="iconbtn" id="wpNext" aria-label="Woche vor">${ico('next')}</button></div>
      <div class="chat" style="padding-bottom:10px">
        <div class="msg assistant">Welche Termine stehen nächste Woche an? Schule/Uni, Fußball, Spiele, Arzt, privat … schreib einfach frei.</div>
        <form class="proposal" id="wp1"><textarea id="wpText" placeholder="z. B. Mo–Fr Schule bis 13 Uhr, Di und Do 19 Uhr Training, Mi 16 Uhr Zahnarzt, Sa 15 Uhr Spiel in Musterstadt">${esc(w.text)}</textarea>
          <button class="btn primary block" style="margin-top:8px">${ico('spark', 'sm')}Termine erkennen</button></form>
        ${w.questions.length ? `<div class="msg assistant">${w.questions.map(esc).join('<br>')}<br><span class="small muted">Antwort einfach oben ergänzen und nochmal „Termine erkennen“.</span></div>` : ''}
        ${w.events.length || w.status !== 'neu' ? `<div class="proposal"><div class="card-title" style="margin-bottom:6px">${ico('calendar', 'sm')}Erkannte Termine (${w.events.length})</div><ul class="list">${w.events.map(evRow).join('')}</ul>
          <button class="linkbtn" id="addEv">${ico('plus', 'sm')}Termin ergänzen</button></div>` : ''}
        ${w.status !== 'neu' ? `<div class="msg assistant">Wie viele Stunden willst du nächste Woche lernen?${w.study_active ? ` Vorschlag aus dem Lernplan: <b>${fmt(w.suggested_hours, 1)} h</b>.` : ' (Lern-Tab noch nicht eingerichtet – dann plane ich nur Termine und Training.)'}</div>
          <form class="proposal" id="wp2"><div class="row"><input type="number" id="wpH" min="0" max="60" step="0.5" value="${w.study_hours || w.suggested_hours}"><button class="btn primary">${ico('spark', 'sm')}Wochenplan erstellen</button></div></form>` : ''}
        ${w.days.length ? `<div class="proposal"><div class="card-title" style="margin-bottom:6px">${ico('check', 'sm')}Wochenplan zur Bestätigung</div>
          ${(w.warnings || []).map((x) => `<div class="warn">${ico('warn', 'sm')}<span>${esc(x)}</span></div>`).join('')}
          ${w.days.map((d) => `<div class="daycol"><div class="dh"><b>${esc(d.weekday)}</b><span class="small muted">${d.study_min} min Lernen</span></div>
            ${[...d.events.map((e) => `<div class="wp-line">${ico('calendar', 'sm')}<span>${esc(e.from)} ${esc(e.title)}</span></div>`), ...d.new_events.map((e) => `<div class="wp-line new">${ico('plus', 'sm')}<span>${e.all_day ? '' : esc(e.from)} ${esc(e.title)} <span class="tag">neu</span></span></div>`)].join('')}
            ${d.study.map((b) => `<div class="wp-line learn">${ico('book', 'sm')}<span>${esc(b.time || '–')} ${esc(b.kind === 'test' ? (b.title || b.kind_name) : b.kind_name + (b.short ? ' · ' + b.short : ''))} (${b.minutes} min)</span></div>`).join('')}
            <div class="wp-line train">${ico('dumbbell', 'sm')}<span>${esc(d.training.text)}</span></div><div class="wp-line muted">${ico('lotus', 'sm')}<span>Yoga ${d.training.yoga} min · ${d.habits} Gewohnheiten</span></div></div>`).join('')}
          <p class="small muted">Das Training entscheidet die KI weiterhin jeden Morgen nach Schlaf & HRV – hier siehst du die Richtung je nach Terminen und Lernlast.</p>
          ${w.status !== 'bestaetigt' ? `<button class="btn primary block" id="wpOk">${ico('check', 'sm')}Bestätigen – in den Kalender</button>` : '<p class="small"><b>Bestätigt.</b> Ändern? Sag es dem Coach – er zeigt Alt und Neu.</p>'}</div>` : ''}
      </div>`;
    document.getElementById('wpPrev').onclick = () => { state.wpWeek = addDays(w.week_start, -7); renderWeekPlan(); };
    document.getElementById('wpNext').onclick = () => { state.wpWeek = addDays(w.week_start, 7); renderWeekPlan(); };
    document.getElementById('wp1').addEventListener('submit', async (e) => {
      e.preventDefault();
      const b = e.target.querySelector('button'); const done = spin(b, 'Lese …');
      try { await post('weekplan_parse', { week: w.week_start, text: document.getElementById('wpText').value }); renderWeekPlan(); } catch (ex) { toast(ex.message, 7000); done(); }
    });
    $app.querySelectorAll('[data-rm]').forEach((b) => b.addEventListener('click', async () => { const ev = w.events.filter((_, i) => i !== Number(b.dataset.rm)); await post('weekplan_events', { week: w.week_start, events: ev }); renderWeekPlan(); }));
    const add = document.getElementById('addEv');
    if (add) add.onclick = () => sheet(`<h2>Termin ergänzen</h2><form id="af"><label class="field"><span>Titel</span><input name="title" required></label>
      <div class="row"><label class="field"><span>Tag</span><input type="date" name="day" value="${w.week_start}" required></label><label class="field"><span>Von</span><input type="time" name="from"></label><label class="field"><span>Bis</span><input type="time" name="to"></label></div>
      <label class="field"><span>Art</span><select name="category">${Object.entries(cats).filter(([k]) => k !== 'lernen').map(([k, l]) => `<option value="${k}">${l}</option>`).join('')}</select></label><button class="btn primary block">Hinzufügen</button></form>`, (el) => {
      el.querySelector('#af').addEventListener('submit', async (e) => { e.preventDefault(); const fd = new FormData(e.target); await post('weekplan_events', { week: w.week_start, events: [...w.events, Object.fromEntries(fd)] }); closeSheet(); renderWeekPlan(); });
    });
    const f2 = document.getElementById('wp2');
    if (f2) f2.addEventListener('submit', async (e) => { e.preventDefault(); const b = f2.querySelector('button'); const done = spin(b, 'Plane …'); try { await post('weekplan_build', { week: w.week_start, hours: document.getElementById('wpH').value }); renderWeekPlan(); } catch (ex) { toast(ex.message, 7000); done(); } });
    const ok = document.getElementById('wpOk');
    if (ok) ok.onclick = async () => { const done = spin(ok, 'Trage ein …'); try { await post('weekplan_confirm', { week: w.week_start }); toast('Woche steht im Kalender'); renderWeekPlan(); } catch (ex) { toast(ex.message, 7000); done(); } };
  }

  D.register('lernen', renderLearn);
  D.register('wochenplanung', renderWeekPlan);
  D.studyBlockList = blockList;
  D.bindStudyBlocks = bindBlocks;
  void relTime; void WD;
})();
