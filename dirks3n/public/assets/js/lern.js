/* dirks3n – Lern-Tab neu (Update 13, Teil B): Heute, Plan, Karten, Tests, Wissen, Import.
 * Ältere Unterseiten (Woche, Stoff, Stärken, Einstellungen, Foto, Einheiten) bleiben erreichbar und werden von lernen.js/nw.js gezeichnet.
 * Karten-Modi speichern nach jeder Antwort (Server) und den Stand der Runde (Gerät), damit Schließen oder Zurück nichts verliert.
 */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, api, post, ico, topbar, dayLabel, today, toast, spin, subnav, sheet, closeSheet } = D;
  const NAV = [['#/lernen', 'Heute'], ['#/lernen/plan', 'Plan'], ['#/lernen/karten', 'Karten'], ['#/lernen/fragen', 'Fragen'], ['#/lernen/tests', 'Tests'], ['#/lernen/wissen', 'Wissen'], ['#/lernen/import', 'Import']];
  D.LEARN_NAV = NAV;
  const nav = (a) => subnav(NAV, a);
  const fmtDay = (d, o) => dayLabel(d, o || { weekday: 'short', day: 'numeric', month: 'numeric' });
  const STAGE = { '': 'offen', gelesen: 'gelesen', geuebt: 'geübt', gesichert: 'gesichert' };
  const IMP = { offen: 'noch ohne Import', teilimport: 'Teilimport', importiert: 'importiert', fehler: 'mit Fehlern' };
  const MODES = [['flip', 'Karteikarten', 'Umdrehen und selbst bewerten', 'list'], ['lernen', 'Lernen', 'Falsche kommen gleich wieder', 'refresh'], ['schreiben', 'Schreiben', 'Antwort tippen, kleine Tippfehler zählen nicht', 'keyboard'],
    ['match', 'Zuordnen', 'Begriff und Erklärung verbinden', 'grid'], ['test', 'Test', 'Übungsfragen mit 5 Antworten', 'target'], ['blitz', 'Blitz', '60 Sekunden, so viele wie möglich', 'bolt'], ['formel', 'Formeln', 'Formeln und Größen', 'spark']];
  const copy = async (text) => { try { await navigator.clipboard.writeText(text); toast('Kopiert'); } catch (e) { sheet(`<h3>Zum Kopieren markieren</h3><textarea class="copybox" readonly rows="10">${esc(text)}</textarea>`, (el) => { const t = el.querySelector('textarea'); t.focus(); t.select(); }); } };
  D.copyText = copy;
  const pget = (k, d) => { try { const v = JSON.parse(localStorage.getItem('d3-' + k) || 'null'); return v ?? d; } catch (e) { return d; } };
  const pset = (k, v) => { try { localStorage.setItem('d3-' + k, JSON.stringify(v)); } catch (e) { /* privat */ } };

  async function render(args) {
    const sub = args[0] || '';
    if (sub === '' || sub === 'heute') return renderHome();
    if (sub === 'plan') return renderPlan();
    if (sub === 'karten' && args[1] && MODES.some((m) => m[0] === args[1])) return renderMode(args[1]);
    if (sub === 'karten' && !args[1]) return renderCards();
    if (sub === 'fragen') return D.fragen16.render(args.slice(1));
    if (sub === 'tests') return renderTests();
    if (sub === 'wissen' && !args[1]) return renderKnowledge();
    if (sub === 'import') return renderImport();
    if (sub === 'e') return renderUnit(Number(args[1]) || 0);
    if (sub === 'probe') return renderProbe(Number(args[1]) || 0);
    return D.learnOld(args);   // ältere Unterseiten
  }

  // ------------------------------------------------------------------ Heute (B1): Blöcke, Block starten, 20-Minuten-Test, eine Zahl
  async function renderHome() {
    $app.innerHTML = topbar() + nav('#/lernen') + '<div class="skeleton" style="height:180px"></div>';
    let h;
    try { h = await api('lern_home'); } catch (e) { $app.innerHTML = topbar() + nav('#/lernen') + `<div class="card"><p>${esc(e.message)}</p></div>`; return; }
    const learnBlocks = h.blocks.filter((b) => b.kind !== 'nw_test');
    const next = learnBlocks.find((b) => b.status !== 'erledigt');
    const p = h.progress;
    const free = h.day_type === 'frei';
    const x = h.phase17 || {};
    $app.innerHTML = `${topbar()}${nav('#/lernen')}
      <header class="page-h"><div class="eyebrow">${esc(fmtDay(h.today, { weekday: 'long', day: 'numeric', month: 'long' }))}${h.phase ? ' · ' + esc(h.phase.name) : ''}</div><h1>Lernen</h1></header>
      <div class="bento-wrap"><div class="bento">
        ${extras17(x)}
        <section class="bcard b-w" data-area="learn"><div class="lbl"><span class="ib">${ico('calendar')}</span>Heute dran</div>
          ${x.pause ? '<p class="bsub">Lernfreie Woche: heute nichts geplant.</p>' : free ? `<p class="bsub">Freier Tag${h.free_reason ? ' (' + esc(h.free_reason) + ')' : ''}. Kein Lernen, keine Serie geht verloren.</p>` : learnBlocks.length ? `<div class="sesslist">${learnBlocks.map((s) => D.sessRow(s)).join('')}</div>` : `<p class="bsub">${h.sunday ? 'Sonntag: kein neuer Stoff. Sonntagstest und Wochenpensum für die nächste Woche.' : 'Heute ist kein Lernblock geplant.'}</p>`}
          <div class="ev-acts" style="margin-top:12px">${next ? `<a class="btn primary" href="#/lernen/einheit/${next.id}">${ico('play', 'sm')}Block starten</a>` : ''}
            ${h.daily_test ? `<a class="btn ${h.daily_test.done ? 'ghost' : next ? '' : 'primary'}" href="#/lernen/nw/test/${h.daily_test.session_id}">${ico('timer', 'sm')}${h.daily_test.done ? '20-Minuten-Test ansehen' : '20-Minuten-Test starten'}</a>` : `<a class="btn" href="#/lernen/nw/test/frei">${ico('timer', 'sm')}Kurztest (10 Fragen)</a>`}
            ${h.sunday ? `<a class="btn" href="#/lernen/nw/pensum">${ico('caldays', 'sm')}Wochenpensum</a>` : ''}</div>
        </section>
        <section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('target')}</span>Bis zum Ziel</div>
          ${p ? `<div class="bignum"><span data-count="${p.pct}">${p.pct}</span><small>%</small></div><p class="bsub">gesichert (${p.gesichert} von ${p.pages} Seiten). Gelesen: ${p.pct_read} %.</p>` : '<p class="bsub">Noch kein Lernplan importiert.</p>'}
          <p class="small muted" style="margin:6px 0 0">${h.days_to_exam > 0 ? `Noch ${h.days_to_exam} Tage bis zum TMS (${esc(fmtDay(h.exam, { day: 'numeric', month: 'numeric', year: 'numeric' }))}).` : ''}</p>
        </section>
        <a class="bcard tap" data-area="learn" href="#/lernen/karten"><div class="lbl"><span class="ib">${ico('refresh')}</span>Fällig</div>
          <div class="bignum"><span>${h.due.cards + h.due.questions}</span></div><p class="bsub">${h.due.cards} Karten, ${h.due.questions} Fragen zur Wiederholung</p></a>
        ${h.warnings.length ? `<section class="bcard b-w" data-area="learn"><div class="lbl"><span class="ib">${ico('warn')}</span>Ehrlich gesagt</div>${h.warnings.map((w) => `<p class="bsub">${esc(w.text)}</p>`).join('')}<a class="pill" href="#/lernen/plan">Plan ansehen</a></section>` : ''}
        ${h.phases ? `<section class="bcard b-w" data-area="learn"><div class="lbl"><span class="ib">${ico('flag')}</span>Phasen</div>${phaseBars(h.phases, h.today, { exam: h.exam })}</section>` : ''}
      </div></div>`;
    D.countUp && D.countUp($app);
  }

  /** Update 17: Hinweise der Lernphase auf „Heute“ (lernfreie Woche, Importplan, erste Woche, Montag-Warnung, Ehrlichkeit) */
  function extras17(x) {
    let out = '';
    if (x.pause) out += `<section class="bcard b-full" data-area="learn"><div class="lbl"><span class="ib">${ico('moon')}</span>Lernfreie Woche</div><p class="bsub">${esc(x.pause.text)}</p>
      <div class="chips"><a class="pill" href="#/lernen/karten">Karten (freiwillig)</a><a class="pill" href="#/lernen/fragen">Fragen (freiwillig)</a><a class="pill" href="#/lernen/plan">Neuer Plan</a></div></section>`;
    if (x.switch && ['offen', 'zurueck', 'aktiv', 'auto'].includes(x.switch.state)) out += `<a class="bcard b-full tap" data-area="learn" href="#/lernen/plan"><div class="lbl"><span class="ib">${ico('swap')}</span>Neuer Lernplan ab ${esc(fmtDay(x.switch.switch_day, { day: 'numeric', month: 'numeric' }))}</div><p class="bsub">${esc(x.switch.text)}</p></a>`;
    if (x.monday_warning) out += `<section class="bcard b-full" data-area="learn"><div class="lbl"><span class="ib">${ico('warn')}</span>Wochenpensum fehlt</div><p class="bsub">${esc(x.monday_warning)}</p><a class="pill" href="#/lernen/nw/pensum">Wochenpensum</a></section>`;
    if (x.import && x.import.items && x.import.items.length) out += `<section class="bcard b-full" data-area="learn"><div class="lbl"><span class="ib">${ico('upload')}</span>Importiere heute</div>
      <ul class="list2 imp17">${x.import.items.map((i) => `<li><span class="grow"><a href="#/lernen/e/${i.unit_id}"><b>${esc(i.subject)} ${esc(i.code)}</b>&nbsp;${esc(i.title)}</a><br><span class="small secondary">für ${esc(fmtDay(i.day))}${i.late ? ' – eigentlich schon gestern fällig' : ''}</span></span></li>`).join('')}</ul>
      <a class="pill" href="#/lernen/import">Zum Import</a></section>`;
    if (x.first_week) out += `<section class="bcard b-full" data-area="learn"><div class="lbl"><span class="ib">${ico('caldays')}</span>Vorschau erste Woche (ab ${esc(fmtDay(x.first_week.monday))})</div><p class="bsub">${esc(x.first_week.text)}</p>
      <p class="small muted">Einmal am ${esc(fmtDay(x.first_week.at))} gerechnet. Das Wochenpensum mit Sonntagstest beginnt am So 10.1.</p></section>`;
    if (x.honesty) out += `<section class="bcard b-full" data-area="learn"><div class="lbl"><span class="ib">${ico('warn')}</span>Ehrlich gesagt</div><p class="bsub">${esc(x.honesty.text)}</p>
      ${x.honesty.options.length ? `<ul class="small">${x.honesty.options.map((o) => `<li>${esc(o.text)}</li>`).join('')}</ul>` : ''}<a class="pill" href="#/lernen/plan">Optionen im Plan</a></section>`;
    if (x.delta_text) out += `<section class="bcard b-full" data-area="learn"><div class="lbl"><span class="ib">${ico('refresh')}</span>Plan angepasst</div><p class="bsub">${esc(x.delta_text)}</p></section>`;
    return out;
  }

  // Markierung mittig auf den Tag, aber nie über den Rand hinaus (sonst schneidet der Balken sie ab)
  const mkLeft = (p, w) => `clamp(0px, calc(${p}% - ${w / 2}px), calc(100% - ${w}px))`;
  function phaseBars(phases, t, o = {}) {
    const start = phases[0].from, end = o.exam && o.exam > phases[phases.length - 1].to ? o.exam : phases[phases.length - 1].to;
    const span = (new Date(end) - new Date(start)) / 864e5 + 1;
    const pos = (d) => Math.max(0, Math.min(100, ((new Date(d) - new Date(start)) / 864e5 / span) * 100));
    const marks = (o.marks || []).filter((m) => m.day >= start && m.day <= end);
    const free = (o.free || []).filter((d) => d >= start && d <= end);
    return `<div class="phbar">${phases.map((p) => `<div class="ph ph${p.no}${p.active ? ' on' : ''}" style="left:${pos(p.from)}%;width:${Math.min(100 - pos(p.from), Math.max(2, pos(p.to) - pos(p.from) + 100 / span))}%" title="${esc(p.name)}"><span>${esc(p.no === 0 ? 'frei' : p.name.replace(/^Phase \d: /, ''))}</span></div>`).join('')}
      ${free.map((d) => `<i class="fd" style="left:${pos(d)}%;width:${100 / span}%" title="frei ${esc(d)}"></i>`).join('')}
      ${marks.map((m) => `<i class="mk mk-${m.kind}" style="left:${mkLeft(pos(m.day), m.kind === 'probe' ? 10 : 8)}" title="${esc(m.text)} ${esc(m.day)}"></i>`).join('')}
      ${o.exam ? `<i class="mk mk-pruefung" style="left:${mkLeft(pos(o.exam), 12)}" title="TMSnat ${esc(o.exam)}"></i>` : ''}
      <i class="now" style="left:${pos(t)}%"></i></div>
      ${marks.length || free.length ? `<div class="phleg small"><span><i class="lg lg-fd"></i>frei</span><span><i class="lg lg-sonntag"></i>Sonntagstest</span><span><i class="lg lg-probe"></i>Probetest</span><span><i class="lg lg-pruefung"></i>TMSnat</span><span><i class="lg lg-now"></i>heute</span></div>` : ''}
      <div class="phleg">${phases.map((p) => `<span><b>${p.no === 0 ? 'P0' : 'P' + p.no}</b> ${esc(fmtDay(p.from, { day: 'numeric', month: 'numeric' }))}–${esc(fmtDay(p.to, { day: 'numeric', month: 'numeric' }))}</span>`).join('')}</div>`;
  }

  // ------------------------------------------------------------------ Plan (B2, B10)
  async function renderPlan() {
    $app.innerHTML = topbar() + nav('#/lernen/plan') + '<div class="skeleton" style="height:240px"></div>';
    const [ph, chk, p17] = await Promise.all([api('lern_phases'), api('nw_check').then((r) => r.check).catch(() => null), api('lern_plan17').catch(() => null)]);
    const marks = p17 ? [...p17.weeks.flatMap((w) => w.tests.filter((t) => t.kind === 'sonntag').map((t) => ({ day: t.day, kind: 'sonntag', text: t.text }))),
      ...p17.probes.tests.map((t) => ({ day: t.day, kind: 'probe', text: 'Probetest: ' + t.label }))] : [];
    const freeDays = p17 ? p17.weeks.flatMap((w) => w.free.map((f) => f.day)) : [];
    const s = ph.settings || {};
    $app.innerHTML = `${topbar()}${nav('#/lernen/plan')}
      <header class="page-h"><div class="eyebrow">Lernen · Plan</div><h1>Phasen bis zum TMS</h1><p>Aus deinem echten Fortschritt gerechnet. Seitenfaktor aktuell ${String(ph.mpp).replace('.', ',')} min je Seite (lernt aus deinen Zeiten, Median je Fach).</p></header>
      <div class="bento-wrap"><div class="bento cols-2">
        <section class="bcard b-full" data-area="learn"><div class="lbl"><span class="ib">${ico('flag')}</span>Zeitstrahl bis zum TMSnat</div>${phaseBars(p17 ? p17.phases : ph.phases, today(), { exam: ph.exam, marks, free: freeDays })}${p17 && p17.is_preview ? '<p class="small muted" style="margin:6px 0 0">Vorschau des neuen Plans ab 4.1. (noch nicht übernommen).</p>' : ''}</section>
        ${p17 ? plan17Cards(p17) : ''}
        ${ph.phases.map((p) => `<section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('flag')}</span>${esc(p.name)}</div>
          <p class="bsub">${esc(fmtDay(p.from, { day: 'numeric', month: 'long' }))} bis ${esc(fmtDay(p.to, { day: 'numeric', month: 'long' }))} · ${p.learn_days} Lerntage, ${p.sundays} Sonntage</p>
          ${p.no < 3 ? `<dl class="kv"><dt>Fächer</dt><dd>${esc(p.subjects.join(', ') || '–')}</dd><dt>Seiten</dt><dd>${p.pages_done} von ${p.pages} erledigt</dd><dt>Ab heute</dt><dd>${p.days_left} Lerntage${p.pages_per_day != null ? ` · ${String(p.pages_per_day).replace('.', ',')} Seiten bzw. ${p.min_per_day} min je Lerntag` : ''}</dd></dl>` : '<p class="bsub">Kein neuer Stoff: Fragenpool, Tests, Probetests und Lücken nach Statistik.</p>'}</section>`).join('')}
        <section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('shield')}</span>Planprüfung</div>
          ${chk ? `<p class="bsub">${esc(chk.summary)}</p><ul class="list2">${(chk.checks || []).map((c) => `<li><span class="grow small">${c.ok ? ico('check', 'sm ok') : ico('warn', 'sm')} ${esc(c.name || c.label || '')}</span></li>`).join('')}</ul>` : '<p class="bsub">Noch kein Plan.</p>'}</section>
        <section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('sliders')}</span>Phasen einstellen</div>
          <form id="phForm" class="evform2">
            <label class="field"><span>Ende Phase 1 (nur Chemie)</span><input type="date" name="phase1_end" value="${esc(s.phase1_end || '2027-01-16')}"></label>
            <label class="field"><span>Letzter Stofftag Phase 2</span><input type="date" name="phase2_end" value="${esc(ph.phases[1] ? ph.phases[1].to : '')}"></label>
            <label class="field"><span>Ende Üben (Phase 3)</span><input type="date" name="practice_end" value="${esc(s.practice_end || '2027-05-07')}"></label>
            <label class="field"><span>Prüfung</span><input type="date" name="exam" value="${esc(ph.exam)}"></label>
            <label class="field"><span>Obergrenze je Lerntag (min)</span><input type="number" inputmode="numeric" name="day_cap" min="0" max="480" value="${ph.day_cap}"></label>
            <button class="btn primary" type="submit">Speichern und neu planen</button></form>
          <p class="small muted" style="margin:8px 0 0">Jede Änderung wird protokolliert („Plan geändert am …, Grund: …“).</p></section>
        <section class="bcard b-full" data-area="learn"><div class="lbl"><span class="ib">${ico('list')}</span>Mehr</div>
          <div class="chips"><a class="pill" href="#/lernen/nw/plan">Tag für Tag</a><a class="pill" href="#/lernen/nw/pensum">Wochenpensum</a><a class="pill" href="#/lernen/woche">Woche</a><a class="pill" href="#/lernen/nw/einstellungen">Freie Tage und Faktoren</a><a class="pill" href="#/lernen/stoff">Stoff</a><a class="pill" href="#/lernen/einstellungen">Lern-Einstellungen</a></div></section>
      </div></div>`;
    if (p17) bindPlan17(p17);
    const f = document.getElementById('phForm');
    f.addEventListener('submit', async (e) => {
      e.preventDefault();
      const done = spin(f.querySelector('[type=submit]'));
      try { await post('nw_settings', Object.fromEntries(new FormData(f))); await post('nw_regenerate', {}).catch(() => {}); toast('Gespeichert, Plan neu berechnet'); renderPlan(); } catch (ex) { done(); toast(ex.message, 6000); }
    });
  }

  // ------------------------------------------------------------------ Update 17: Planwechsel, Machbarkeit, Wochenübersicht, Plan-Versionen
  const dm = (d) => fmtDay(d, { day: 'numeric', month: 'numeric' });
  const SUBT = [['mng', 'Medizinisch-naturwissenschaftliches Grundverständnis'], ['qfp', 'Quantitative und formale Probleme'], ['fl', 'Fakten lernen'], ['tv', 'Textverständnis'], ['dt', 'Diagramme und Tabellen'], ['aps', 'Arithmetisches Problemlösen']];
  const hm = (m) => (m >= 60 ? Math.floor(m / 60) + ' h' + (m % 60 ? ' ' + (m % 60) + ' min' : '') : m + ' min');
  function plan17Cards(d) {
    const st = d.status, f = d.feasibility, inv = d.invariants;
    const btns = [st.can_apply ? '<button class="btn primary" id="swPrev">Vorschau ansehen</button>' : '', st.can_confirm ? '<button class="btn primary" id="swConfirm">Neuen Plan bestätigen</button>' : '',
      st.can_rollback ? '<button class="btn" id="swBack">Alten Plan wiederherstellen</button>' : ''].join('');
    return `<section class="bcard b-full" data-area="learn"><div class="lbl"><span class="ib">${ico('swap')}</span>Planwechsel ab ${esc(dm(st.switch_day))}</div>
        <p class="bsub">${esc(st.text)}</p><p class="small muted">Lernfreie Woche ${esc(dm(st.pause_from))}–${esc(dm(st.pause_to))}: keine Lernblöcke, keine Tests, kein Nachholen.</p>
        ${btns ? `<div class="ev-acts">${btns}</div>` : ''}<div id="swBox"></div></section>
      <section class="bcard b-full" data-area="learn"><div class="lbl"><span class="ib">${ico('gauge')}</span>Passt der Plan?${d.is_preview ? ' (Vorschau)' : ''}</div>
        ${f.ready ? `<p class="bsub"><span class="tag ${esc(f.status)}">${f.status === 'gruen' ? 'passt' : f.status === 'gelb' ? 'knapp' : 'passt nicht'}</span> ${esc(f.text)}</p>
        <div class="tbl-wrap" tabindex="0" role="region" aria-label="Machbarkeit je Phase"><table class="tbl16"><thead><tr><th>Phase</th><th>Bedarf</th><th>Verfügbar</th><th>je Lerntag</th></tr></thead><tbody>${f.phases.map((p) => `<tr><td>P${p.no} ${esc(dm(p.from))}–${esc(dm(p.to))}</td><td>${hm(p.need_min)}</td><td>${hm(p.avail_min)}</td><td>${p.per_day_need} von ${p.per_day_avail} min</td></tr>`).join('')}</tbody></table></div>
        ${f.options.length ? `<p class="small"><b>Möglichkeiten</b> (du entscheidest, die App ändert nichts allein):</p><ul class="small">${f.options.map((o) => `<li>${esc(o.text)}</li>`).join('')}</ul>` : ''}
        <p class="small secondary">${esc(f.goal.text)}</p><details class="ev-more"><summary>Annahmen</summary><p class="small">${esc(f.assumptions)}</p></details>` : `<p class="bsub">${esc(f.text || 'Noch kein Lernplan importiert.')}</p>`}</section>
      <section class="bcard b-full" data-area="learn"><div class="lbl"><span class="ib">${ico('caldays')}</span>Wochenübersicht bis ${esc(dm('2027-05-08'))}${d.is_preview ? ' (Vorschau)' : ''}</div>
        <ul class="list2 wk17">${d.weeks.map((w) => `<li class="${w.monday <= today() && today() <= w.sunday ? 'now' : ''}"><span class="grow"><b>${esc(dm(w.monday))}–${esc(dm(w.sunday))}</b> <span class="tag">P${esc(w.phase.filter((n) => /^\d$/.test(String(n))).join('/'))}</span>${w.light ? ' <span class="tag">leicht</span>' : ''}<br>
          <span class="small">${w.stoff_min ? 'Stoff ' + hm(w.stoff_min) + ' (' + esc(Object.keys(w.subjects).join(', ')) + ')' : 'kein neuer Stoff'} · gesamt ${hm(w.total_min)}${w.buffer_min ? ' · Puffer ' + w.buffer_min + ' min' : ''}</span>
          ${w.free.length ? `<br><span class="small muted">frei: ${w.free.map((x) => esc(dm(x.day))).join(', ')}</span>` : ''}${w.tests.length ? `<br><span class="small secondary">${w.tests.map((t) => esc(dm(t.day) + ' ' + t.text)).join(' · ')}</span>` : ''}</span></li>`).join('')}</ul></section>
      <section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('sliders')}</span>Selbsteinschätzung Untertests</div>
        <p class="bsub">1 = schwach, 5 = stark. Schwächere und größere Untertests kommen in der Woche zuerst dran. Leer lassen, wenn du es nicht weißt.</p>
        <form id="rateForm" class="evform2">${SUBT.map(([k, n]) => `<label class="field"><span>${esc(n)}</span><select name="${k}"><option value="">–</option>${[1, 2, 3, 4, 5].map((v) => `<option value="${v}" ${Number((d.rating || {})[k]) === v ? 'selected' : ''}>${v}</option>`).join('')}</select></label>`).join('')}
          <button class="btn" type="submit">Speichern und neu planen</button></form></section>
      <section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('shield')}</span>Die 9 Regeln${d.is_preview ? ' (Vorschau)' : ''}</div>
        <ul class="list2">${inv.list.map((r) => `<li><span class="grow small">${r.ok ? ico('check', 'sm ok') : ico('warn', 'sm')} ${esc(r.name)}${!r.ok && r.detail ? `<br><span class="secondary">${esc(r.detail)}</span>` : ''}</span></li>`).join('')}</ul></section>
      <section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('clock')}</span>Plan-Versionen</div>
        <ul class="list2">${d.versions.slice(0, 12).map((v) => `<li><span class="grow small"><b>Version ${v.id}</b>${v.id === st.old_version_id ? ' <span class="tag">alter Plan (archiviert)</span>' : ''}${v.id === st.new_version_id ? ' <span class="tag gruen">neuer Plan</span>' : ''} · ${esc(fmtDay(v.at.slice(0, 10)))} ${esc(v.at.slice(11, 16))}<br><span class="secondary">${esc(v.reason)}</span>${v.moved ? `<br><span class="muted">${v.moved} Änderungen</span>` : ''}</span></li>`).join('')}</ul></section>`;
  }

  function bindPlan17(d) {
    const box = document.getElementById('swBox');
    const rf = document.getElementById('rateForm');
    if (rf) rf.addEventListener('submit', async (e) => {
      e.preventDefault(); const done = spin(rf.querySelector('[type=submit]'));
      try { await post('nw_settings', { subtest_rating: Object.fromEntries(new FormData(rf)) }); await post('nw_regenerate', {}).catch(() => {}); toast('Gespeichert'); renderPlan(); } catch (ex) { done(); toast(ex.message, 6000); }
    });
    const pv = document.getElementById('swPrev');
    if (pv) pv.onclick = async () => {
      const done = spin(pv);
      try {
        const r = await api('lern_switch_preview');
        done();
        const L = r.list;
        const grp = (k, t) => L.counts[k] ? `<details class="ev-more"><summary>${t}: ${L.counts[k]}${L.minutes && L.minutes[k] ? ` (${hm(L.minutes[k])})` : ''}</summary><ul class="list2 small">${L.lists[k].slice(0, 80).map((e) => `<li><span class="grow">${esc(dm(e.day))}${e.time ? ' ' + esc(e.time) : ''} · ${esc(e.title)} <span class="muted">${e.minutes} min${e.why ? ' · ' + esc(e.why) : ''}</span></span></li>`).join('')}${L.lists[k].length > 80 ? `<li class="muted">… und ${L.lists[k].length - 80} weitere</li>` : ''}</ul></details>` : `<p class="small muted">${t}: keine</p>`;
        box.innerHTML = `<div class="sw17"><p class="small"><b>Vorschau</b> – noch nichts geändert. Feste Termine (Verein, Fußball) und eigene Termine bleiben.</p>
          ${grp('geloescht', 'Gelöscht (lernfreie Woche)')}${grp('ersetzt', 'Ersetzt durch den neuen Plan')}${grp('bleibt', 'Bleibt wie es ist')}
          ${L.free_days_new.length ? `<p class="small">Neue freie Tage „Lernfreie Woche“: ${L.free_days_new.map((x) => esc(dm(x))).join(', ')}</p>` : ''}
          ${r.plan ? `<p class="small">Planprüfung des neuen Plans: ${esc(r.plan.check.summary || r.plan.check.status || '')}</p>` : ''}
          <div class="ev-acts"><button class="btn primary" id="swApply">Neuen Plan übernehmen</button></div></div>`;
        document.getElementById('swApply').onclick = async () => {
          if (!(await D.confirmDlg('Neuen Plan übernehmen?', `Vorher wird ein Backup angelegt. ${L.counts.geloescht} Blöcke der lernfreien Woche werden entfernt, ${L.counts.ersetzt} Blöcke neu geplant. Bis du den neuen Plan bestätigst, kannst du den alten wiederherstellen.`, 'Übernehmen', { danger: false }))) return;
          const b = document.getElementById('swApply'); const done = spin(b); box.insertAdjacentHTML('beforeend', '<p class="small muted" id="swWait">Backup und neuer Plan werden erstellt. Das dauert einige Sekunden.</p>');
          try { await post('lern_switch_apply', { confirm: true }); toast('Neuer Plan übernommen'); renderPlan(); } catch (e) { done(); document.getElementById('swWait')?.remove(); toast(e.message, 6000); }
        };
      } catch (e) { done(); toast(e.message, 6000); }
    };
    const bk = document.getElementById('swBack');
    if (bk) bk.onclick = async () => {
      if (!(await D.confirmDlg('Alten Plan wiederherstellen?', 'Vorher wird ein Backup angelegt. Die Blöcke, freien Tage und Einstellungen von vor dem Wechsel kommen zurück. Erledigtes bleibt erledigt. Am Stichtag wird der neue Plan trotzdem automatisch aktiv.', 'Wiederherstellen'))) return;
      const done = spin(bk); box.innerHTML = '<p class="small muted">Backup wird erstellt, dann kommt der alte Plan zurück. Das dauert einige Sekunden.</p>';
      try { await post('lern_switch_rollback', { confirm: true }); toast('Alter Plan wiederhergestellt'); renderPlan(); } catch (e) { done(); box.innerHTML = ''; toast(e.message, 6000); }
    };
    const cf = document.getElementById('swConfirm');
    if (cf) cf.onclick = async () => {
      if (!(await D.confirmDlg('Neuen Plan bestätigen?', 'Danach gibt es kein „Alten Plan wiederherstellen“ mehr. Der alte Plan bleibt als Version archiviert und sichtbar.', 'Bestätigen', { danger: false }))) return;
      const done = spin(cf);
      try { await post('lern_switch_confirm', { confirm: true }); toast('Neuer Plan bestätigt'); renderPlan(); } catch (e) { done(); toast(e.message, 6000); }
    };
  }

  // ------------------------------------------------------------------ Karten (B8)
  async function renderCards() {
    $app.innerHTML = topbar() + nav('#/lernen/karten') + '<div class="skeleton" style="height:200px"></div>';
    const d = await api('lern_deck', { params: { mode: 'flip', n: 4 } });
    const f = pget('lern-filter', {});
    const run = loadRun();
    $app.innerHTML = `${topbar()}${nav('#/lernen/karten')}
      <header class="page-h"><div class="eyebrow">Lernen · Karten</div><h1>Karten</h1><p>${d.total} Karten, davon ${d.due} fällig.</p></header>
      ${run ? `<section class="card resume"><div class="grow"><b>Runde fortsetzen</b><br><span class="small secondary">${esc(MODES.find((m) => m[0] === run.mode)?.[1] || run.mode)} · ${run.idx} von ${run.ids.length}</span></div><a class="btn primary" href="#/lernen/karten/${run.mode}">Weiter</a></section>` : ''}
      <form class="filters card" id="lfF"><label class="field"><span>Fach</span><select name="subject"><option value="">alle</option>${d.subjects.map((s) => `<option value="${s.id}" ${String(f.subject) === String(s.id) ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}</select></label>
        <label class="field"><span>Relevanz</span><select name="rel"><option value="">alle</option><option value="3" ${f.rel == 3 ? 'selected' : ''}>hoch</option><option value="2" ${f.rel == 2 ? 'selected' : ''}>mittel</option><option value="1" ${f.rel == 1 ? 'selected' : ''}>niedrig</option></select></label>
        <label class="toggle-row"><input type="checkbox" name="due" ${f.due ? 'checked' : ''}> nur fällige</label>${f.unit ? '<button class="pill on" type="button" id="lfU">nur eine Einheit · aufheben</button>' : ''}</form>
      <div class="modegrid">${MODES.map(([k, n, t, i]) => `<a class="modetile" href="#/lernen/karten/${k}"><span class="ib">${ico(i)}</span><b>${esc(n)}</b><span class="small secondary">${esc(t)}</span></a>`).join('')}</div>
      <p class="small muted">Gemeldete Karten und Fragen sind ausgeschlossen, bis sie korrigiert sind.</p>`;
    document.getElementById('lfF').addEventListener('change', (e) => { const fd = Object.fromEntries(new FormData(e.currentTarget)); pset('lern-filter', { subject: fd.subject || '', rel: fd.rel || '', due: !!fd.due, unit: f.unit || '' }); localStorage.removeItem(RUN_KEY); });
    const lu = document.getElementById('lfU'); if (lu) lu.onclick = () => { pset('lern-filter', { ...f, unit: '' }); renderCards(); };
  }

  // Rundenstand auf dem Gerät (Fortsetzen nach Schließen/Zurück)
  const RUN_KEY = 'd3-lern-run';
  function loadRun() { try { const r = JSON.parse(localStorage.getItem(RUN_KEY) || 'null'); return r && Date.now() - r.at < 12 * 3600e3 && r.idx < r.ids.length ? r : null; } catch (e) { return null; } }
  function saveRun(r) { try { r.at = Date.now(); localStorage.setItem(RUN_KEY, JSON.stringify(r)); } catch (e) { /* voll */ } }
  function clearRun() { localStorage.removeItem(RUN_KEY); }

  const norm = (s) => String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/ß/g, 'ss').replace(/[^a-z0-9]+/g, ' ').trim();
  function lev(a, b) { const m = a.length, n = b.length; if (!m) return n; if (!n) return m; let prev = Array.from({ length: n + 1 }, (_, j) => j); for (let i = 1; i <= m; i++) { const cur = [i]; for (let j = 1; j <= n; j++) cur[j] = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1)); prev = cur; } return prev[n]; }
  /** Tippfehler-Toleranz: bis 20 % Abweichung = richtig, bis 35 % = fast (unsicher) */
  function grade(given, expected) {
    const g = norm(given), e = norm(expected);
    if (!g) return 'falsch';
    if (g === e || (e.length > 12 && e.includes(g) && g.length >= e.length * 0.6)) return 'richtig';
    const d = lev(g, e) / Math.max(e.length, 1);
    return d <= 0.2 ? 'richtig' : d <= 0.35 ? 'unsicher' : 'falsch';
  }
  D.lernGrade = grade;

  async function renderMode(mode) {
    const f = pget('lern-filter', {});
    $app.innerHTML = topbar() + '<div class="skeleton" style="height:320px"></div>';
    const d = await api('lern_deck', { params: { mode, subject: f.subject || '', unit: f.unit || '', rel: f.rel || '', due: f.due ? 1 : '' } });
    const items = mode === 'test' ? d.questions : mode === 'formel' ? d.formulas : d.cards;
    let run = loadRun();
    if (!run || run.mode !== mode) run = { mode, ids: items.map((x) => String(x.id)), idx: 0, res: {} };
    const byId = Object.fromEntries(items.map((x) => [String(x.id), x]));
    run.ids = run.ids.filter((id) => byId[id]);
    if (!run.ids.length) {
      $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen/karten">${ico('prev', 'sm')}Karten</a><section class="card"><p>${mode === 'formel' ? 'Noch keine Formeln importiert.' : mode === 'test' ? 'Noch keine Übungsfragen. Sie kommen über den Import (Lernen › Import).' : 'Keine Karten für diese Auswahl.'}</p></section>`;
      clearRun(); return;
    }
    saveRun(run);
    D.onLeave(() => { if (run.idx < run.ids.length) saveRun(run); });
    const send = (kind, id, result, ctx = 'karten') => post('nw_answer', { kind, id: Number(id), result, context: ctx }).catch(() => toast('Offline – Antwort wird nicht gezählt', 3000));
    const finish = () => {
      clearRun();
      const r = Object.values(run.res);
      const ok = r.filter((x) => x === 'richtig').length;
      $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen/karten">${ico('prev', 'sm')}Karten</a>
        <section class="card done-card"><div class="bignum"><span>${ok}</span><small>/ ${r.length}</small></div><p class="bsub">richtig${r.length - ok ? ` · ${r.filter((x) => x === 'unsicher').length} unsicher · ${r.filter((x) => x === 'falsch').length} falsch` : ''}</p>
        <div class="ev-acts"><a class="btn primary" href="#/lernen/karten/${mode}" onclick="localStorage.removeItem('${RUN_KEY}')">Noch eine Runde</a><a class="btn" href="#/lernen/karten">Andere Übung</a></div></section>`;
      if (D.milestone && r.length >= 10 && ok === r.length) D.milestone($app.querySelector('.done-card'));
    };
    const head = (extra = '') => `${topbar()}<div class="lp-head"><a class="backlink" href="#/lernen/karten">${ico('prev', 'sm')}${esc(MODES.find((m) => m[0] === mode)[1])}</a><span class="lp-count">${Math.min(run.idx + 1, run.ids.length)} / ${run.ids.length}</span>${extra}</div>
      <div class="lp-prog"><i style="width:${(run.idx / run.ids.length) * 100}%"></i></div>`;
    const reportBtn = (kind, id) => `<button class="btn ghost sm" data-report="${kind}:${id}">${ico('flag', 'sm')}Fehler melden</button>`;
    const bindReport = () => $app.querySelectorAll('[data-report]').forEach((b) => b.onclick = () => reportSheet(...b.dataset.report.split(':')));

    if (mode === 'match') return matchMode(run, byId, send, finish, head);
    if (mode === 'test') return testMode(run, byId, send, finish, head, reportBtn, bindReport);
    if (mode === 'blitz') return blitzMode(run, byId, send, finish, head);

    const queue = run.ids.slice();
    const step = () => {
      if (run.idx >= queue.length) return finish();
      const c = byId[queue[run.idx]];
      run.ids = queue; saveRun(run);
      if (mode === 'formel') {
        $app.innerHTML = `${head()}<section class="lp-card" id="lpC"><div class="small muted">${esc(c.unit || '')}${c.page ? ' · S. ' + c.page : ''}</div><div class="lp-front">${esc(c.name)}</div>
          <div class="lp-back" hidden><div class="formula mono">${esc(c.latex)}</div>${c.groessen && c.groessen.length ? `<dl class="kv">${c.groessen.map((g) => `<dt class="mono">${esc(g.symbol)}</dt><dd>${esc(g.bedeutung)}${g.einheit ? ' [' + esc(g.einheit) + ']' : ''}</dd>`).join('')}</dl>` : ''}${c.anwendung ? `<p class="small secondary">${esc(c.anwendung)}</p>` : ''}</div></section>
          <div class="lp-btns" id="lpB"><button class="btn primary block" id="lpFlip">Formel zeigen</button></div>`;
        document.getElementById('lpFlip').onclick = () => {
          $app.querySelector('.lp-back').hidden = false;
          document.getElementById('lpB').innerHTML = gradeBtns();
          bindGrade((r) => { run.res[c.id] = r; if (c.card_id) send('c', c.card_id, r); run.idx++; step(); });
        };
        return;
      }
      if (mode === 'schreiben') {
        $app.innerHTML = `${head()}<section class="lp-card"><div class="small muted">${esc(c.unit || '')}${c.goal ? ' · ' + esc(c.goal) : ''}</div><div class="lp-front">${esc(c.front)}</div></section>
          <form id="lpW" class="lp-write"><input name="a" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="Deine Antwort" enterkeyhint="done"><button class="btn primary" type="submit">Prüfen</button></form><div id="lpR"></div>`;
        const fw = document.getElementById('lpW'); fw.a.focus();
        fw.addEventListener('submit', (e) => {
          e.preventDefault();
          const r = grade(fw.a.value, c.back);
          fw.querySelector('button').disabled = true; fw.a.readOnly = true;
          document.getElementById('lpR').innerHTML = `<section class="lp-card ${r}"><div class="small">${r === 'richtig' ? 'Richtig' : r === 'unsicher' ? 'Fast richtig' : 'Leider falsch'}</div><div class="lp-ans">${esc(c.back)}</div></section>
            <div class="lp-btns">${r !== 'richtig' ? '<button class="btn" id="lpOv">War doch richtig</button>' : ''}<button class="btn primary" id="lpN">Weiter</button></div>`;
          let final = r;
          const ov = document.getElementById('lpOv'); if (ov) ov.onclick = () => { final = 'richtig'; ov.remove(); toast('Als richtig gezählt'); };
          document.getElementById('lpN').onclick = () => { run.res[c.id] = final; send('c', c.id, final); if (final === 'falsch' && mode === 'schreiben') { /* keine Wiederholung in dieser Runde */ } run.idx++; step(); };
        });
        return;
      }
      // flip und lernen
      $app.innerHTML = `${head()}<section class="lp-card flip" id="lpC" tabindex="0"><div class="small muted">${esc(c.unit || '')}${c.goal ? ' · ' + esc(c.goal) : ''}</div><div class="lp-front">${esc(c.front)}</div>
        <div class="lp-back" hidden><div class="lp-ans">${esc(c.back)}</div>${c.page ? `<div class="small muted">S. ${c.page}</div>` : ''}</div></section>
        <div class="lp-btns" id="lpB"><button class="btn primary block" id="lpFlip">Umdrehen</button></div><div class="lp-tools">${reportBtn('c', c.id)}</div>
        <p class="small muted lp-hint">Tippen zum Umdrehen · wischen: links falsch, rechts richtig · iPad-Tastatur: Leertaste, 1 falsch, 2 unsicher, 3 richtig</p>`;
      bindReport();
      const flip = () => { const b = $app.querySelector('.lp-back'); if (!b || !b.hidden) return; b.hidden = false; document.getElementById('lpB').innerHTML = gradeBtns(); bindGrade(rate); };
      const rate = (r) => {
        run.res[c.id] = r; send('c', c.id, r);
        if (mode === 'lernen' && r !== 'richtig') { const back = queue.splice(run.idx, 1)[0]; queue.splice(Math.min(queue.length, run.idx + 3), 0, back); delete run.res[c.id]; }
        else run.idx++;
        step();
      };
      document.getElementById('lpFlip').onclick = flip;
      const card = document.getElementById('lpC'); card.onclick = flip;
      swipe(card, (dir) => { if ($app.querySelector('.lp-back').hidden) return flip(); rate(dir > 0 ? 'richtig' : 'falsch'); });
      keys((k) => { if (k === ' ' || k === 'Enter') flip(); else if (!$app.querySelector('.lp-back')?.hidden && ['1', '2', '3'].includes(k)) rate(['falsch', 'unsicher', 'richtig'][Number(k) - 1]); });
    };
    step();
  }

  const gradeBtns = () => `<button class="btn bad" data-g="falsch">Falsch</button><button class="btn" data-g="unsicher">Unsicher</button><button class="btn good" data-g="richtig">Richtig</button>`;
  const bindGrade = (fn) => $app.querySelectorAll('[data-g]').forEach((b) => b.onclick = (e) => { e.stopPropagation(); fn(b.dataset.g); });
  function swipe(el, fn) {
    let x0 = null, y0 = 0;
    el.addEventListener('touchstart', (e) => { x0 = e.touches[0].clientX; y0 = e.touches[0].clientY; }, { passive: true });
    el.addEventListener('touchend', (e) => { if (x0 === null) return; const dx = e.changedTouches[0].clientX - x0, dy = e.changedTouches[0].clientY - y0; x0 = null; if (Math.abs(dx) > 70 && Math.abs(dx) > Math.abs(dy) * 1.5) fn(Math.sign(dx)); });
  }
  function keys(fn) {
    const h = (e) => { if (e.target.closest('input, textarea, select')) return; if ([' ', 'Enter', '1', '2', '3'].includes(e.key)) { e.preventDefault(); fn(e.key); } };
    document.addEventListener('keydown', h); D.onLeave(() => document.removeEventListener('keydown', h));
  }

  function testMode(run, byId, send, finish, head, reportBtn, bindReport) {
    const step = () => {
      if (run.idx >= run.ids.length) return finish();
      const q = byId[run.ids[run.idx]]; saveRun(run);
      $app.innerHTML = `${head()}<section class="lp-card"><div class="qlabel">${esc(q.label)}</div><div class="small muted">${esc(q.unit || '')}${q.page ? ' · S. ' + q.page : ''}</div><div class="lp-front">${esc(q.stem)}</div></section>
        <div class="optlist">${q.options.map((o, i) => `<button class="opt" data-o="${i}"><span class="ol">${'ABCDE'[i]}</span><span>${esc(o)}</span></button>`).join('')}</div>
        <label class="toggle-row small"><input type="checkbox" id="lpU"> unsicher (geraten)</label><div id="lpE"></div><div class="lp-tools">${reportBtn('q', q.id)}</div>`;
      bindReport();
      $app.querySelectorAll('.opt').forEach((b) => b.onclick = () => {
        const o = Number(b.dataset.o);
        const r = o === q.correct ? (document.getElementById('lpU').checked ? 'unsicher' : 'richtig') : 'falsch';
        $app.querySelectorAll('.opt').forEach((x) => { x.disabled = true; const i = Number(x.dataset.o); if (i === q.correct) x.classList.add('right'); else if (i === o) x.classList.add('wrong'); });
        run.res[q.id] = r; send('q', q.id, r, 'test');
        document.getElementById('lpE').innerHTML = `<section class="card"><p class="small">${esc(q.explanation || '')}</p>${q.workings ? `<p class="small mono">${esc(q.workings)}</p>` : ''}${q.source ? `<p class="small muted">Buch: „${esc(q.source)}“</p>` : ''}</section><button class="btn primary block" id="lpN">Weiter</button>`;
        document.getElementById('lpN').onclick = () => { run.idx++; step(); };
      });
    };
    step();
  }

  function matchMode(run, byId, send, finish, head) {
    const ids = run.ids.slice(run.idx, run.idx + 6);
    const left = ids.map((id) => ({ id, t: byId[id].front }));
    const right = ids.map((id) => ({ id, t: byId[id].back })).sort((a, b) => (a.t.length * 7 + a.id.length) % 11 - (b.t.length * 7 + b.id.length) % 11);
    const miss = {}; let sel = null; let left2 = ids.length;
    $app.innerHTML = `${head()}<p class="small secondary">Tippe links einen Begriff und rechts die passende Erklärung.</p><div class="match"><div>${left.map((x) => `<button class="mt l" data-id="${x.id}">${esc(x.t)}</button>`).join('')}</div><div>${right.map((x) => `<button class="mt r" data-id="${x.id}">${esc(x.t.slice(0, 140))}</button>`).join('')}</div></div>`;
    $app.querySelectorAll('.mt').forEach((b) => b.onclick = () => {
      if (b.classList.contains('l')) { $app.querySelectorAll('.mt.l').forEach((x) => x.classList.remove('sel')); b.classList.add('sel'); sel = b.dataset.id; return; }
      if (!sel) return;
      if (b.dataset.id === sel) {
        $app.querySelectorAll(`.mt[data-id="${sel}"]`).forEach((x) => { x.classList.add('ok'); x.disabled = true; });
        const r = miss[sel] ? 'unsicher' : 'richtig'; run.res[sel] = r; send('c', sel, r);
        sel = null; left2--;
        if (!left2) { run.idx += ids.length; saveRun(run); setTimeout(() => (run.idx < run.ids.length ? matchMode(run, byId, send, finish, head) : finish()), 450); }
      } else { miss[sel] = (miss[sel] || 0) + 1; b.classList.add('no'); setTimeout(() => b.classList.remove('no'), 400); if (miss[sel] >= 2) { run.res[sel] = 'falsch'; } }
    });
  }

  function blitzMode(run, byId, send, finish, head) {
    const t0 = Date.now(); const LEN = 60000;
    let timer;
    const step = () => {
      const left = Math.max(0, LEN - (Date.now() - t0));
      if (run.idx >= run.ids.length || left <= 0) { clearInterval(timer); return finish(); }
      const c = byId[run.ids[run.idx]];
      $app.innerHTML = `${head(`<span class="lp-timer" id="lpT">${Math.ceil(left / 1000)} s</span>`)}<section class="lp-card"><div class="lp-front">${esc(c.front)}</div><div class="lp-back"><div class="lp-ans small">${esc(c.back)}</div></div></section>
        <div class="lp-btns"><button class="btn bad" data-g="falsch">Wusste ich nicht</button><button class="btn good" data-g="richtig">Wusste ich</button></div><p class="small muted">Blitz zählt in der Statistik, ändert aber den Wiederholungsplan nicht.</p>`;
      bindGrade((r) => { run.res[c.id] = r; send('c', c.id, r, 'blitz'); run.idx++; step(); });
    };
    timer = setInterval(() => { const el = document.getElementById('lpT'); const l = Math.max(0, LEN - (Date.now() - t0)); if (el) el.textContent = Math.ceil(l / 1000) + ' s'; if (l <= 0) { clearInterval(timer); finish(); } }, 250);
    D.onLeave(() => clearInterval(timer));
    step();
  }

  function reportSheet(kind, id) {
    sheet(`<h3>Fehler melden</h3><p class="small secondary">Gemeldete Einträge kommen bis zur Korrektur in keinen Test. Über Import › „Fehlerbericht kopieren“ gibst du sie dem Claude-Chat.</p>
      <div class="chips" id="rpR">${[['falsch', 'falsch'], ['unklar', 'unklar'], ['mehrdeutig', 'mehrdeutig'], ['nicht_im_buch', 'nicht im Buch']].map(([k, l]) => `<button class="pill" data-r="${k}">${l}</button>`).join('')}</div>
      <label class="field"><span>Hinweis (optional)</span><input id="rpN" maxlength="300"></label><button class="btn primary block" id="rpOk" disabled>Melden</button>`, (el) => {
      let reason = '';
      el.querySelectorAll('[data-r]').forEach((b) => b.onclick = () => { reason = b.dataset.r; el.querySelectorAll('[data-r]').forEach((x) => x.classList.toggle('on', x === b)); el.querySelector('#rpOk').disabled = false; });
      el.querySelector('#rpOk').onclick = async () => { try { await post('lern_report', { kind, id: Number(id), reason, note: el.querySelector('#rpN').value }); closeSheet(); toast('Gemeldet'); } catch (e) { toast(e.message); } };
    });
  }

  // ------------------------------------------------------------------ Tests (B7)
  async function renderTests() {
    $app.innerHTML = topbar() + nav('#/lernen/tests') + '<div class="skeleton" style="height:200px"></div>';
    const [h, ov, pr] = await Promise.all([api('lern_home'), api('lern_import_overview'), api('lern_probe_list').catch(() => null)]);
    const sundaySess = h.blocks.find((b) => b.kind === 'nw_sonntag' || b.kind === 'nw_final');
    const withContent = ov.units.filter((u) => u.karten + u.fragen > 0);
    $app.innerHTML = `${topbar()}${nav('#/lernen/tests')}
      <header class="page-h"><div class="eyebrow">Lernen · Tests</div><h1>Tests</h1><p>Übungsfragen sind gekennzeichnet („Übungsfrage (KI, aus Buchseite)“) und fließen in keine Prozentrang-Aussage ein.</p></header>
      <div class="bento-wrap"><div class="bento cols-2">
        <section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('timer')}</span>20-Minuten-Test</div><p class="bsub">Heutiger Stoff, fällige und schwache Karten und Fragen (40/40/20).</p>
          ${h.daily_test ? `<a class="btn primary block" href="#/lernen/nw/test/${h.daily_test.session_id}">${h.daily_test.done ? 'Ergebnis ansehen' : 'Starten'}</a>` : `<a class="btn primary block" href="#/lernen/nw/test/frei">Freier Test (10 Fragen)</a>`}</section>
        <section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('flag')}</span>Sonntagstest</div><p class="bsub">Etwa eine Stunde über alles Gelernte, mit Auswertung und Wissenslandkarte.</p>
          ${sundaySess ? `<a class="btn primary block" href="#/lernen/nw/test/${sundaySess.id}">Sonntagstest starten</a>` : '<p class="small muted">Nur sonntags im Plan.</p>'}<a class="pill" href="#/lernen/nw/wissen">Wissenslandkarte</a></section>
        ${pr ? `<section class="bcard b-full" data-area="learn"><div class="lbl"><span class="ib">${ico('flag')}</span>Probetests bis zum TMSnat</div><p class="bsub">${esc(pr.note)}</p>
          <ul class="list2">${pr.tests.map((t) => { const s = t.sessions[0]; return `<li><span class="grow"><b>${esc(fmtDay(t.day))}</b>&nbsp;${esc(t.label)}<br><span class="small secondary">${t.blocks.map((b) => esc(b.title) + ' · ' + b.minutes + ' min').join('<br>')}</span>${t.result && t.result.pct != null ? `<br><span class="small">Ergebnis: ${t.result.pct} % (Schätzung)</span>` : ''}</span>${s ? `<a class="pill" href="#/lernen/probe/${s.id}">${s.status === 'erledigt' ? 'Auswertung' : t.day <= today() ? 'Starten' : 'Ansehen'}</a>` : '<span class="small muted">noch nicht im Kalender</span>'}</li>`; }).join('')}</ul>
          <p class="small muted">Aufgaben in der App: ${pr.bank.nw_ki} KI-Übungsfragen (${esc(pr.labels.ki)}), ${pr.bank.nw_nachbau} NACHBAU. ORIGINAL nur aus echten Testheften. Ab ${esc(dm(pr.sunday_target_from))} Ziel im Sonntagstest: ${pr.sunday_target} %.</p></section>` : ''}
        <section class="bcard b-full" data-area="learn"><div class="lbl"><span class="ib">${ico('check')}</span>Kurz-Check je Einheit</div><p class="bsub">5 bis 8 Fragen aus einer Einheit. Ab ${70} % gilt sie als „geübt“.</p>
          ${withContent.length ? `<ul class="list2">${withContent.slice(0, 60).map((u) => `<li><span class="grow"><b>${esc(u.code)}</b> ${esc(u.title)}<br><span class="small secondary">${esc(u.subject)} · ${u.karten} Karten, ${u.fragen} Fragen</span></span><button class="pill" data-check="${u.id}">Check</button></li>`).join('')}</ul>` : '<p class="small muted">Noch keine importierten Einheiten.</p>'}</section>
      </div></div>`;
    $app.querySelectorAll('[data-check]').forEach((b) => b.onclick = async () => { try { const t = await post('lern_check_start', { unit: Number(b.dataset.check) }); location.hash = '#/lernen/nw/test/t/' + t.id; } catch (e) { toast(e.message, 5000); } });
  }

  // ------------------------------------------------------------------ Wissen (B9)
  async function renderKnowledge() {
    $app.innerHTML = topbar() + nav('#/lernen/wissen') + '<div class="skeleton" style="height:200px"></div>';
    const s = await api('lern_stats');
    const z = s.zielnaehe; const p = s.progress;
    const maxN = Math.max(1, ...s.days.map((d) => d.n));
    $app.innerHTML = `${topbar()}${nav('#/lernen/wissen')}
      <header class="page-h"><div class="eyebrow">Lernen · Wissen</div><h1>Wissen und Statistik</h1></header>
      <div class="bento-wrap"><div class="bento cols-2">
        <section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('target')}</span>Zielnähe (Schätzung)</div>
          ${z.ready ? `<div class="bignum"><span>${z.low}–${z.high}</span><small>%</small></div><p class="bsub">${esc(z.text)}</p>` : `<p class="bsub">${esc(z.text)}</p><div class="pbar"><i style="width:${Math.min(100, (z.answers / z.need) * 100)}%"></i></div>`}</section>
        <section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('flame')}</span>Lernserie</div><div class="bignum"><span>${s.streak}</span><small>Tage</small></div><p class="bsub">Freie Tage zählen nicht dagegen.</p></section>
        <section class="bcard b-full" data-area="learn"><div class="lbl"><span class="ib">${ico('bars')}</span>Antworten (14 Tage)</div>
          <div class="wkbars">${s.days.map((d) => `<div class="wb${d.free ? ' free' : ''}" title="${esc(d.day)}: ${d.n}"><i style="height:${(d.n / maxN) * 100}%"></i><span>${esc(fmtDay(d.day, { weekday: 'narrow' }))}</span></div>`).join('')}</div></section>
        ${p ? `<section class="bcard b-full" data-area="learn"><div class="lbl"><span class="ib">${ico('book')}</span>Stufen je Fach (Seiten)</div>
          ${Object.entries(p.by_subject).map(([k, v]) => `<div class="stagebar"><b>${esc(k)}</b><div class="sb"><i class="g1" style="width:${(v.gelesen / Math.max(1, v.pages)) * 100}%"></i><i class="g2" style="width:${(v.geuebt / Math.max(1, v.pages)) * 100}%"></i><i class="g3" style="width:${(v.gesichert / Math.max(1, v.pages)) * 100}%"></i></div><span class="small secondary">${v.gesichert}/${v.pages}</span></div>`).join('')}
          <p class="small muted">hell = gelesen, mittel = geübt, kräftig = gesichert</p></section>` : ''}
        <section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('chart')}</span>Quote je Fach (28 Tage)</div>${s.subjects.length ? `<ul class="list2">${s.subjects.map((x) => `<li><span class="grow">${esc(x.subject)}</span><span class="tag ${x.ampel}">${x.pct ?? '–'} %</span><span class="small muted">${x.n}</span></li>`).join('')}</ul>` : '<p class="bsub">Noch keine Antworten.</p>'}</section>
        <section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('list')}</span>Karten nach Stufe</div><ul class="list2">${[0, 1, 2, 3, 4, 5].map((k) => `<li><span class="grow">Stufe ${k}${k >= 3 ? ' (gesichert)' : ''}</span><b>${s.stages[k] || 0}</b></li>`).join('')}</ul></section>
        <section class="bcard b-full" data-area="learn"><div class="chips"><a class="pill" href="#/lernen/nw/wissen">Wissenslandkarte</a><a class="pill" href="#/lernen/statistik">Statistik (alt)</a><a class="pill" href="#/lernen/ergebnis">Stärken</a><a class="pill" href="#/lernen/fehler">Fehler-Log</a></div></section>
      </div></div>`;
  }

  // ------------------------------------------------------------------ Import (B6)
  async function renderImport() {
    $app.innerHTML = topbar() + nav('#/lernen/import') + '<div class="skeleton" style="height:220px"></div>';
    const filter = pget('lern-imp-filter', '');
    const ov = await api('lern_import_overview', { params: { filter } });
    const c = ov.counts || {};
    $app.innerHTML = `${topbar()}${nav('#/lernen/import')}
      <header class="page-h"><div class="eyebrow">Lernen · Import</div><h1>Import aus dem Claude-Chat</h1><p>1. Auftrag kopieren und in den Projekt-Chat geben. 2. Die JSON-Datei hier hochladen oder die Antwort einfügen. 3. Vorschau prüfen und bestätigen.</p></header>
      <section class="card"><label class="btn block file-btn">${ico('upload', 'sm')}Dateien auswählen (mehrere möglich)<input type="file" id="imF" accept=".json,application/json,text/plain" multiple hidden></label>
        <details class="ev-more"><summary>Antwort aus dem Chat einfügen</summary><textarea id="imT" rows="6" placeholder="JSON oder die ganze Chat-Antwort"></textarea><button class="btn" id="imTB">Prüfen</button></details>
        <div id="imRes"></div></section>
      <section class="card"><div class="card-title">${ico('list', 'sm')}Einheiten <span class="small muted">${c.importiert || 0} importiert · ${c.teilimport || 0} Teilimport · ${c.fehler || 0} mit Fehlern · ${c.offen || 0} offen</span></div>
        <div class="chips"><button class="pill ${filter === '' ? 'on' : ''}" data-f="">alle</button><button class="pill ${filter === 'ohne' ? 'on' : ''}" data-f="ohne">noch ohne Import</button><button class="pill" id="imRep">${ico('flag', 'sm')}Fehlerbericht kopieren</button></div>
        <ul class="list2 imlist">${ov.units.map((u) => `<li><span class="grow"><a href="#/lernen/e/${u.id}"><b>${esc(u.code)}</b> ${esc(u.title)}</a><br><span class="small secondary">${esc(u.subject)} · S. ${esc(u.pages)} · <span class="tag ${u.status}">${esc(IMP[u.status] || u.status)}</span>${u.karten ? ` · ${u.karten} K / ${u.fragen} F` : ''}</span></span><button class="pill" data-auftrag="${u.id}">${ico('note', 'sm')}Auftrag</button></li>`).join('')}</ul></section>
      ${ov.log.length ? `<section class="card"><div class="card-title">${ico('clock', 'sm')}Protokoll</div><ul class="list2">${ov.log.map((l) => `<li><span class="grow small"><b>${esc(l.einheit_id)}</b> Teil ${esc(l.part)} · ${esc(l.mode)} · Version ${l.version} · ${esc(l.at)}<br><span class="secondary">${l.summary ? `${l.summary.karten} Karten, ${l.summary.fragen} Fragen` : ''} · ${esc(l.status)}</span></span>${l.status === 'aktiv' ? `<button class="pill" data-undo="${l.id}">${ico('undo', 'sm')}Rückgängig</button>` : ''}</li>`).join('')}</ul></section>` : ''}`;
    $app.querySelectorAll('[data-f]').forEach((b) => b.onclick = () => { pset('lern-imp-filter', b.dataset.f); renderImport(); });
    $app.querySelectorAll('[data-auftrag]').forEach((b) => b.onclick = async () => { const r = await api('lern_auftrag', { params: { unit: b.dataset.auftrag } }); copy(r.text); });
    $app.querySelectorAll('[data-undo]').forEach((b) => b.onclick = async () => {
      if (!(await D.confirmDlg('Import rückgängig machen?', 'Neue Karten und Fragen werden stillgelegt, geänderte bekommen ihren alten Text. Lernstatistik bleibt erhalten.', 'Rückgängig'))) return;
      try { await post('lern_import_undo', { id: Number(b.dataset.undo) }); toast('Rückgängig gemacht'); renderImport(); } catch (e) { toast(e.message, 5000); }
    });
    document.getElementById('imRep').onclick = async () => { const r = await api('lern_report_export'); copy(r.text); };
    const files = [];
    const show = async (list) => {
      const box = document.getElementById('imRes');
      box.innerHTML = '<div class="skeleton" style="height:80px"></div>';
      try {
        const r = await post('lern_import_check', { files: list.map((x) => ({ text: x.text, name: x.name })) });
        box.innerHTML = r.results.map((x, i) => resultCard(x, i)).join('');
        box.querySelectorAll('[data-apply]').forEach((b) => b.onclick = async () => {
          const i = Number(b.dataset.apply); const mode = b.dataset.mode || 'neu';
          const done = spin(b);
          try { const a = await post('lern_import_apply', { text: list[i].text, name: list[i].name, mode }); toast(`Importiert: ${a.counts.karten_neu} Karten, ${a.counts.fragen_neu} Fragen neu${a.status.missing.length ? ' – ' + a.status.text : ''}`, 5000); b.closest('.imres').innerHTML = `<p class="small">${ico('check', 'sm ok')} ${esc(a.unit.code)} ${esc(a.unit.title)}: ${esc(a.status.text)}</p>`; }
          catch (e) { done(); toast(e.message, 7000); }
        });
      } catch (e) { box.innerHTML = `<p class="warn">${esc(e.message)}</p>`; }
    };
    document.getElementById('imF').addEventListener('change', async (e) => {
      files.length = 0;
      for (const f of e.target.files) { if (f.size > 2e6) { toast(`${f.name}: zu groß (höchstens 2 MB)`, 5000); continue; } files.push({ name: f.name, text: await f.text() }); }
      if (files.length) show(files);
    });
    document.getElementById('imTB').onclick = () => { const t = document.getElementById('imT').value; if (t.trim()) { files.length = 0; files.push({ name: 'eingefügt', text: t }); show(files); } };
  }

  function resultCard(x, i) {
    if (!x.ok) return `<div class="imres bad"><b>${esc(x.name || 'Datei')}</b>${x.einheit_id ? ' · ' + esc(x.einheit_id) : ''}<ul class="errs">${x.errors.map((e) => `<li>${esc(e)}</li>`).join('')}</ul></div>`;
    const s = x.summary;
    return `<div class="imres ok"><b>${esc(x.unit.code)} ${esc(x.unit.title)}</b> <span class="small secondary">${esc(x.unit.subject)} · Teil ${x.part.nr} von ${x.part.of}</span>
      <dl class="kv"><dt>Relevanz</dt><dd>${s.relevanz ?? 'nicht gefunden'}${s.relevanz_text ? ' (' + esc(s.relevanz_text) + ')' : ''}</dd><dt>Inhalt</dt><dd>${s.lernziele} Lernziele, ${s.karten} Karten, ${s.fragen} Fragen, ${s.begriffe} Begriffe, ${s.formeln} Formeln, ${s.regeln} Regeln</dd><dt>Abdeckung</dt><dd>etwa ${s.abdeckung} %</dd></dl>
      <details class="ev-more"><summary>Lernziele</summary><ul class="small">${s.lernziel_texte.map((t) => `<li>${esc(t)}</li>`).join('')}</ul></details>
      ${x.warnings.length ? `<ul class="warns small">${x.warnings.map((w) => `<li>${esc(w)}</li>`).join('')}</ul>` : ''}
      <div class="ev-acts">${x.same_part ? `<button class="btn primary" data-apply="${i}" data-mode="ersetzen">Ersetzen</button><button class="btn" data-apply="${i}" data-mode="ergaenzung">Als Ergänzung</button><span class="small muted">Schon importiert. Beim Ersetzen bleibt der Lernstand gleicher Karten.</span>` : `<button class="btn primary" data-apply="${i}">Importieren</button>`}</div></div>`;
  }

  // ------------------------------------------------------------------ Update 17: Probetest durchführen (Abschnitte mit fester Zeit, Buchteile als Zahl)
  async function renderProbe(sessionId) {
    $app.innerHTML = topbar() + '<div class="skeleton" style="height:220px"></div>';
    let t;
    try { t = await post('lern_probe_start', { session_id: sessionId }); } catch (e) { $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen/tests">${ico('prev', 'sm')}Tests</a><div class="card"><p>${esc(e.message)}</p></div>`; return; }
    const tKey = 'd3-probe-t0-' + t.id;
    const t0 = Number(sessionStorage.getItem(tKey)) || Date.now();
    try { sessionStorage.setItem(tKey, String(t0)); } catch (e) { /* privat */ }
    const total = t.sections.reduce((a, x) => a + Number(x.minutes || 0), 0);
    let tick = null;
    const draw = () => {
      const done = t.status === 'fertig', S = t.summary;
      $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen/tests">${ico('prev', 'sm')}Tests</a>
        <header class="page-h"><div class="eyebrow">Probetest · ${esc(fmtDay(t.day, { weekday: 'long', day: 'numeric', month: 'long' }))}</div><h1>${done ? 'Auswertung' : 'Probetest'}</h1><p>${esc(t.note)} Feste Zeit je Untertest, wie im echten Test.</p></header>
        ${done && S ? `<section class="card"><div class="card-title">${ico('chart', 'sm')}Ergebnis</div>
          ${S.pct != null ? `<div class="bignum"><span>${S.pct}</span><small>%</small></div><p class="small">Ziel ${S.target_pct} % – ${S.reached ? 'erreicht' : 'noch nicht erreicht'}.${S.points != null ? ` ${S.points} von ${S.of} Punkten.` : ''}</p>` : '<p class="small">Noch keine Werte eingetragen.</p>'}
          <ul class="list2">${S.subtests.map((x) => `<li><span class="grow">${esc(x.name)}</span><b>${x.pct != null ? x.pct + ' %' : '–'}</b><span class="small muted">${x.right}/${x.tasks}</span></li>`).join('')}</ul>
          ${S.weakest.length ? `<p class="small">Am schwächsten: ${S.weakest.map((w) => esc(w.name)).join(', ')}.</p>` : ''}<p class="small muted">${esc(S.note)}</p></section>` : ''}
        ${t.sections.map((sec) => `<section class="card"><div class="card-head"><div class="card-title">${ico(sec.mode === 'buch' ? 'book' : 'target', 'sm')}${esc(sec.name)}</div><span class="tag">${sec.minutes} min · ${sec.tasks} Aufgaben</span></div>
          ${sec.mode === 'buch' ? `<p class="small">${esc(sec.text || '')}</p><p class="small muted">${esc(t.labels.nachbau)}</p>${bookInput(sec, sec.tasks, done)}`
            : `${sec.items.map((q) => probeItem(q, done)).join('')}${sec.missing ? `<p class="small">${esc(sec.missing_text)}</p>${bookInput(sec, sec.missing, done)}` : ''}`}</section>`).join('')}
        ${done ? '' : '<button class="btn primary block" id="pfFin">Probetest abschließen und auswerten</button>'}`;
      if (!done) {
        $app.querySelector('.page-h').insertAdjacentHTML('afterend', `<div class="card pf-clock" id="pfClock" role="timer" aria-live="off"></div>`);
        const upd = () => {
          const el = document.getElementById('pfClock'); if (!el) return;
          const m = (Date.now() - t0) / 60000; let acc = 0, cur = null;
          for (const x of t.sections) { if (m < acc + Number(x.minutes)) { cur = x; break; } acc += Number(x.minutes); }
          const left = cur ? Math.max(0, acc + Number(cur.minutes) - m) : 0;
          const mm = (v) => Math.floor(v) + ':' + String(Math.floor((v % 1) * 60)).padStart(2, '0');
          el.innerHTML = cur ? `<b>${esc(cur.name)}</b>: noch ${mm(left)} min <span class="small muted">· gesamt ${mm(Math.min(m, total))} von ${total} min</span>` : `<b>Zeit um</b> <span class="small muted">· ${total} min vorbei. Bitte abschließen.</span>`;
        };
        upd(); clearInterval(tick); tick = setInterval(upd, 1000); D.onLeave && D.onLeave(() => clearInterval(tick));
      } else clearInterval(tick);
      $app.querySelectorAll('[data-opt]').forEach((b) => b.onclick = async () => {
        try { t = await post('lern_probe_answer', { id: t.id, key: b.dataset.key, option: Number(b.dataset.opt) }); draw(); } catch (e) { toast(e.message, 5000); }
      });
      $app.querySelectorAll('[data-book]').forEach((f) => f.addEventListener('submit', async (e) => {
        e.preventDefault();
        try { t = await post('lern_probe_answer', { id: t.id, key: 'b' + f.dataset.book, correct: Number(f.querySelector('input').value) }); toast('Gespeichert'); draw(); } catch (ex) { toast(ex.message, 5000); }
      }));
      const fin = document.getElementById('pfFin');
      if (fin) fin.onclick = async () => {
        if (!(await D.confirmDlg('Probetest abschließen?', 'Danach kannst du keine Antworten mehr ändern. Fehlende Abschnitte zählen nicht mit.', 'Abschließen', { danger: false }))) return;
        try { t = await post('lern_probe_finish', { id: t.id, used_min: Math.round((Date.now() - t0) / 60000) }); draw(); window.scrollTo(0, 0); } catch (e) { toast(e.message, 5000); }
      };
    };
    draw();
  }
  function bookInput(sec, max, done) {
    return `<form class="row" data-book="${sec.index}" style="gap:8px;align-items:flex-end"><label class="field grow"><span>Richtig (0 bis ${max})</span><input type="number" inputmode="numeric" min="0" max="${max}" value="${sec.book_correct ?? ''}" ${done ? 'disabled' : ''}></label>${done ? '' : '<button class="btn" type="submit">Speichern</button>'}</form>`;
  }
  function probeItem(q, done) {
    const answered = q.answer != null; const mine = answered ? Number(q.answer.option) : -1;
    return `<div class="pq"><p class="small muted">${esc(q.label_text)}${q.page ? ' · S. ' + esc(q.page) : ''}</p><div class="pq-stem">${q.html ? q.stem : esc(q.stem)}</div>
      <div class="pq-opts">${q.options.map((o, i) => `<button class="opt${answered && i === q.correct ? ' right' : ''}${answered && i === mine && i !== q.correct ? ' wrong' : ''}" data-key="${q.key}" data-opt="${i}" ${answered || done ? 'disabled' : ''}>${String.fromCharCode(65 + i)}) ${q.html ? o : esc(o)}</button>`).join('')}</div>
      ${answered && q.explanation ? `<p class="small secondary">${q.html ? q.explanation : esc(q.explanation)}</p>` : ''}</div>`;
  }

  // ------------------------------------------------------------------ Einheit (B5: Vorschau, lesen, Karten, Check, abhaken)
  async function renderUnit(id) {
    $app.innerHTML = topbar() + '<div class="skeleton" style="height:220px"></div>';
    let d;
    try { d = await api('lern_unit', { params: { id } }); } catch (e) { $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen/import">${ico('prev', 'sm')}Import</a><div class="card"><p>${esc(e.message)}</p></div>`; return; }
    const u = d.unit;
    const steps = [['Vorschau', d.goals.length > 0], ['Lesen', ['gelesen', 'geuebt', 'gesichert'].includes(d.stage)], ['Karten', d.cards.length > 0 && d.cards.every((c) => c.stage > 0 || c.last)], ['Check', ['geuebt', 'gesichert'].includes(d.stage)], ['Gesichert', d.stage === 'gesichert']];
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen/import">${ico('prev', 'sm')}Einheiten</a>
      <header class="page-h"><div class="eyebrow">${esc(u.subject)} · ${esc(u.code)} · S. ${u.page_from}–${u.page_to}</div><h1>${esc(u.title)}</h1><p>Stufe: <b>${esc(STAGE[d.stage] || 'offen')}</b> · Import: ${esc(d.import.text)}</p></header>
      <ol class="steps">${steps.map(([n, ok]) => `<li class="${ok ? 'ok' : ''}">${ok ? ico('check', 'sm') : ''}${esc(n)}</li>`).join('')}</ol>
      <div class="bento-wrap"><div class="bento cols-2">
        <section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('target')}</span>Lernziele (Vorschau)</div>${d.goals.length ? `<ul class="list2">${d.goals.map((g) => `<li><span class="grow small">${g.passed ? ico('check', 'sm ok') : ''} ${esc(g.text)}</span></li>`).join('')}</ul>` : '<p class="bsub">Noch keine – kommen mit dem Import.</p>'}</section>
        <section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('play')}</span>Üben</div>
          <div class="ev-acts"><button class="btn primary" id="uCards" ${d.cards.length ? '' : 'disabled'}>Karten (${d.cards.length})</button><button class="btn" id="uCheck" ${d.cards.length + d.questions.length ? '' : 'disabled'}>Kurz-Check</button><button class="btn ghost" id="uAuf">${ico('note', 'sm')}Auftrag kopieren</button></div>
          <p class="small muted">Gelernt („geübt“) = gelesen + alle Karten gesehen + Check ab 70 %. „Gesichert“ nach bestandener Wiederholung.</p></section>
      </div></div>`;
    document.getElementById('uAuf').onclick = () => copy(d.auftrag);
    document.getElementById('uCards').onclick = () => { pset('lern-filter', { unit: id }); localStorage.removeItem(RUN_KEY); location.hash = '#/lernen/karten/flip'; };
    document.getElementById('uCheck').onclick = async () => { try { const t = await post('lern_check_start', { unit: id }); location.hash = '#/lernen/nw/test/t/' + t.id; } catch (e) { toast(e.message, 5000); } };
  }

  D.register('lernen', render);
})();
