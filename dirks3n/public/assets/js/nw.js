/* dirks3n – Lernphase Naturwissenschaft (Update 11): Auftrag heute, Fortschritt, Plan bis 30.1., Import, freie Tage, Einstellungen.
 * Ruhig und klar: keine XP, keine Abzeichen in dieser Ansicht.
 */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, api, post, ico, topbar, dayLabel, today, toast, spin, subnav, sheet, closeSheet } = D;
  const nav = (active) => subnav(D.LEARN_NAV, active);
  const REL = { 3: 'hoch', 2: 'mittel', 1: 'niedrig' };
  const fmtDay = (d, o) => dayLabel(d, o || { weekday: 'short', day: 'numeric', month: 'numeric' });
  const pct = (a, b) => (b ? Math.round((a / b) * 100) : 0);

  async function render(args) {
    const sub = args[1];
    if (sub === 'plan') return renderPlan();
    if (sub === 'einstellungen') return renderSettings();
    if (sub === 'import') return renderImport();
    return renderHome();
  }

  // ------------------------------------------------------------------ Übersicht
  async function renderHome() {
    $app.innerHTML = topbar() + nav('#/lernen') + '<div class="skeleton" style="height:150px"></div>';
    const d = await api('nw');
    if (!d.imported) return renderMissing(d);
    const p = d.progress; const s = d.settings;
    const warn = (d.warnings || []).map((w) => `<div class="warn">${ico('warn', 'sm')}<span><b>${esc(fmtDay(w.day))}:</b> ${esc(w.text)}</span></div>`).join('');
    const started = today() >= s.start;
    const todaySess = (d.today_sessions || []).filter((x) => x.kind.startsWith('nw_'));
    const nextDay = Object.keys(d.plan).filter((x) => x >= today()).sort()[0];
    const goals = '';
    $app.innerHTML = `${topbar()}${nav('#/lernen')}
      <header class="header fade-in"><div><div class="eyebrow">Lernphase Naturwissenschaft · bis ${esc(fmtDay(s.end, { day: 'numeric', month: 'long' }))}</div><h1>Lernen<span class="accent">.</span></h1></div></header>
      ${warn ? `<section class="card fade-in">${warn}</section>` : ''}
      ${d.relevance_unknown ? `<div class="card fade-in nw-hint"><span class="small">Bei ${d.relevance_unknown} Kapiteln ist die Relevanz noch unbekannt. Die Foto-Analyse liest sie vom Kapitelauftakt; bis dahin rechnet der Plan mit „mittel“. <a href="#/lernen/nw/plan">Selbst festlegen</a></span></div>` : ''}
      <section class="card fade-in"><div class="card-head"><div class="card-title">${ico('book', 'sm')}${started ? 'Heute' : 'Erster Lerntag ' + esc(fmtDay(s.start))}</div>${todaySess.length ? `<span class="tag">${todaySess.reduce((a, x) => a + x.minutes, 0)} min</span>` : ''}</div>
        ${todaySess.length ? todaySess.map((x) => D.sessRow(x)).join('') : started ? `<p class="small secondary" style="margin:0">${dayNote(today(), d)}</p>` : ''}
        ${!started && d.plan[s.start] ? planDay(s.start, d.plan[s.start]) : ''}
        ${started && !todaySess.length && nextDay ? `<div class="small secondary" style="margin-top:8px">Nächster Lerntag: ${esc(fmtDay(nextDay))}</div>${planDay(nextDay, d.plan[nextDay])}` : ''}${goals}</section>
      <section class="card fade-in"><div class="card-title" style="margin-bottom:10px">${ico('chart', 'sm')}Fortschritt</div>
        <div class="nw-bar" aria-label="Seiten gelernt"><span style="width:${pct(p.pages_done, p.pages_total)}%"></span></div>
        <div class="nw-stats">
          <div><b class="num">${p.pages_done}</b><span>von ${p.pages_total} Seiten</span></div>
          <div><b class="num">${p.units_done}</b><span>von ${p.units_total} Unterkapiteln</span></div>
          <div><b class="num">${d.days.remaining_learn}</b><span>Lerntage übrig</span></div>
          <div><b class="num">${d.days.spare_days}</b><span>Reserve-Tage</span></div>
        </div>
        ${p.pages_per_day !== null ? `<p class="small secondary" style="margin:10px 0 0">Nötig: etwa ${String(p.pages_per_day).replace('.', ',')} Seiten pro Lerntag (Mo–Sa, ohne freie Tage).${d.last_run && d.last_run.buffer_days ? ` An ${d.last_run.buffer_days} Tagen wird ein Teil des Puffers gebraucht, weil Unterkapitel nicht geteilt werden.` : ''}</p>` : ''}
        <div class="nw-subjects">${d.subjects.map((x) => `<div class="nw-sub"><span class="grow">${esc(x.name)}</span><span class="small secondary">${x.done}/${x.units} · ${x.pages} S.</span></div>`).join('')}</div></section>
      <section class="card fade-in"><div class="card-head"><div class="card-title">${ico('calendar', 'sm')}Die nächsten Tage</div><a class="linkbtn" href="#/lernen/nw/plan">Ganzer Plan</a></div>
        ${Object.keys(d.plan).filter((x) => x > today()).sort().slice(0, 4).map((x) => planDay(x, d.plan[x], true)).join('') || '<p class="small muted">Nichts geplant.</p>'}</section>
      <div class="row" style="gap:8px;margin-top:10px"><a class="btn ghost grow" href="#/lernen/nw/einstellungen">${ico('settings', 'sm')}Einstellungen & freie Tage</a><a class="btn ghost grow" href="#/lernen/nw/import">${ico('upload', 'sm')}Lernplan-Import</a></div>`;
  }

  function dayNote(day, d) {
    const f = (d.free_days || []).find((x) => x.day === day && x.free);
    if (f) return `Heute ist frei (${esc(f.reason)}). Kein Lernauftrag.`;
    if (new Date(day + 'T12:00:00').getDay() === 0) return 'Sonntag: kein neuer Stoff. Der Sonntagstest steht im Plan, sobald es gelernten Stoff gibt.';
    return 'Heute ist nichts geplant.';
  }

  function planDay(day, rows, withDay) {
    const total = rows.reduce((a, r) => a + r.est_min, 0);
    return `<div class="nw-day">${withDay ? `<div class="nw-dh"><b>${esc(fmtDay(day))}</b><span class="small muted">${rows.length} Unterkapitel · ca. ${total} min + Test</span></div>` : ''}
      ${rows.map((r) => `<div class="nw-row ${r.status === 'erledigt' ? 'done' : ''}"><span class="grow"><span class="small muted">${esc(r.subject)} · Kap. ${esc(r.chapter_nr)}</span><br>${esc(r.title)}${r.part_of > 1 ? ` <span class="small muted">(Teil ${r.part_no}/${r.part_of})</span>` : ''}</span>
        <span class="small secondary num">S. ${r.page_from}–${r.page_to}<br>${r.est_min} min</span></div>`).join('')}</div>`;
  }

  // ------------------------------------------------------------------ Lernplan fehlt
  function renderMissing(d) {
    $app.innerHTML = `${topbar()}${nav('#/lernen')}
      <header class="header fade-in"><div><div class="eyebrow">Lernphase Naturwissenschaft</div><h1>Lernplan fehlt<span class="accent">.</span></h1></div></header>
      <section class="card fade-in"><p style="margin:0 0 8px">Damit die App planen kann, braucht sie die Struktur deiner Bücher: Fach, Kapitel, Unterkapitel und Seiten. Es wird nichts erfunden.</p>
        <p class="small secondary" style="margin:0 0 12px">Zeitraum: ${esc(fmtDay(d.settings.start, { day: 'numeric', month: 'long' }))} bis ${esc(fmtDay(d.settings.end, { day: 'numeric', month: 'long' }))} · ${d.days.total.lern} Lerntage, ${d.days.total.sonntag} Sonntage, ${d.days.total.frei} freie Tage.</p>
        <a class="btn primary block" href="#/lernen/nw/import">${ico('upload', 'sm')}Lernplan importieren</a></section>`;
  }

  // ------------------------------------------------------------------ Import
  async function renderImport() {
    $app.innerHTML = `${topbar()}${nav('#/lernen')}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">Lernphase Naturwissenschaft</div><h1>Lernplan-Import<span class="accent">.</span></h1></div></header>
      <section class="card"><p class="small secondary" style="margin:0 0 8px">JSON oder CSV mit den Feldern <code>fach, buch, kapitel_nr, kapitel_titel, kapitel_relevanz, unterkapitel_titel, seite_von, seite_bis</code>.
        Ein erneuter Import behält deinen Fortschritt (Zuordnung über Fach, Kapitel-Nr. und Unterkapitel-Titel).</p>
        <label class="btn ghost block" style="margin-bottom:8px">${ico('upload', 'sm')}Datei wählen<input type="file" id="nwFile" accept=".json,.csv,.txt,application/json,text/csv" hidden></label>
        <textarea id="nwText" class="prompt-box" rows="8" placeholder='{"fach":"Biologie","buch":"…","kapitel":[{"nr":1,"titel":"…","relevanz":3,"seite_von":10,"seite_bis":40,"unterkapitel":[{"titel":"…","seite_von":11,"seite_bis":16}]}]}'></textarea>
        <button class="btn primary block" id="nwCheck" style="margin-top:8px">${ico('search', 'sm')}Prüfen und Vorschau</button>
        <div class="row" style="gap:8px;margin-top:8px"><button class="btn ghost grow" id="nwStoff">${ico('book', 'sm')}Vorhandenen Stoff laden</button><a class="btn ghost grow" href="api.php?a=nw_export">${ico('download', 'sm')}Aktuellen Plan exportieren</a></div>
        <p class="small muted" style="margin:6px 0 0">„Vorhandenen Stoff laden“ übernimmt die Abschnitte aus Update 9 (Bio, Chemie, Physik, Mathe) als Vorlage. Bitte prüfen oder im Claude-Chat an dein Inhaltsverzeichnis anpassen, bevor du übernimmst.</p>
        <div id="nwPrev"></div></section>`;
    const ta = document.getElementById('nwText');
    let origin = 'import';
    document.getElementById('nwFile').addEventListener('change', async (e) => { const f = e.target.files[0]; if (!f) return; ta.value = await f.text(); origin = 'import'; check(); });
    document.getElementById('nwStoff').onclick = async (e) => { const done = spin(e.currentTarget, 'Lade …'); try { const r = await api('nw_from_stoff'); ta.value = r.text; origin = 'stoff'; done(); check(); } catch (ex) { toast(ex.message, 6000); done(); } };
    document.getElementById('nwCheck').onclick = () => check();
    async function check(apply) {
      const out = document.getElementById('nwPrev');
      const b = document.getElementById('nwCheck'); const done = spin(b, apply ? 'Übernehme …' : 'Prüfe …');
      try {
        const r = await post('nw_import', { text: ta.value, apply: !!apply, origin });
        done();
        if (r.applied) { toast('Lernplan übernommen – der Plan wird verteilt'); await post('nw_regenerate').catch(() => {}); location.hash = '#/lernen'; return; }
        const sm = r.summary;
        out.innerHTML = `<div class="nw-prev">${r.errors.length ? `<div class="card-title" style="margin:12px 0 6px;color:var(--critical)">${r.error_count} Fehler</div><ul class="small nw-err">${r.errors.map((x) => `<li>${esc(x)}</li>`).join('')}</ul>` : `<div class="card-title" style="margin:12px 0 6px">${ico('check', 'sm')}Keine Fehler</div>`}
          ${r.warnings.length ? `<ul class="small nw-warn">${r.warnings.map((x) => `<li>${esc(x)}</li>`).join('')}</ul>` : ''}
          <table class="nw-table"><thead><tr><th>Fach</th><th>Kap.</th><th>Unterkap.</th><th>Seiten</th></tr></thead><tbody>${sm.subjects.map((x) => `<tr><td>${esc(x.name)}</td><td class="num">${x.chapters}</td><td class="num">${x.units}</td><td class="num">${x.pages}</td></tr>`).join('')}</tbody></table>
          <p class="small secondary">${sm.units} Unterkapitel, ${sm.pages} Seiten. Längstes Unterkapitel: ${sm.longest} Seiten (Foto-Limit ${sm.longest + 3}). Neu: ${sm.new}, schon vorhanden: ${sm.kept}${sm.gone ? `, nicht mehr enthalten: ${sm.gone}` : ''}.</p>
          ${r.ok ? `<button class="btn primary block" id="nwApply">${ico('check', 'sm')}Übernehmen und planen</button>` : ''}</div>`;
        const a = document.getElementById('nwApply'); if (a) a.onclick = () => check(true);
      } catch (ex) { toast(ex.message, 7000); done(); }
    }
  }

  // ------------------------------------------------------------------ Ganzer Plan + Stoff (Relevanz, Kompaktmodus)
  async function renderPlan() {
    $app.innerHTML = topbar() + nav('#/lernen/nw/plan') + '<div class="skeleton"></div>';
    const [d, u] = await Promise.all([api('nw'), api('nw_units')]);
    if (!d.imported) return renderMissing(d);
    const days = Object.keys(d.plan).sort();
    const chapters = {};
    u.chapters.forEach((c) => { chapters[c.id] = c; });
    const bySub = {};
    u.units.filter((x) => x.active).forEach((x) => { (bySub[x.subject] = bySub[x.subject] || {}); (bySub[x.subject][x.chapter_id] = bySub[x.subject][x.chapter_id] || []).push(x); });
    $app.innerHTML = `${topbar()}${nav('#/lernen/nw/plan')}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">bis ${esc(fmtDay(d.settings.end, { day: 'numeric', month: 'long' }))}</div><h1>Lernplan<span class="accent">.</span></h1></div>
        <button class="btn ghost sm" id="nwRe">${ico('refresh', 'sm')}Neu verteilen</button></header>
      <div class="segment" style="margin-bottom:10px"><button type="button" data-t="tage" aria-pressed="true">Tage</button><button type="button" data-t="stoff" aria-pressed="false">Stoff & Relevanz</button></div>
      <div id="nwTage">${days.map((x) => `<section class="card ${x < today() ? 'nw-past' : ''}">${planDay(x, d.plan[x], true)}</section>`).join('') || '<p class="small muted">Nichts geplant.</p>'}</div>
      <div id="nwStoffV" hidden>${Object.entries(bySub).map(([sn, chs]) => `<section class="card"><div class="card-title" style="margin-bottom:6px">${esc(sn)}</div>
        ${Object.entries(chs).map(([cid, list]) => { const c = chapters[cid]; return `<div class="nw-ch"><div class="nw-chh"><span class="grow"><b>Kap. ${esc(c.nr)}</b> ${esc(c.title)}</span>
          <select data-rel="${cid}" aria-label="Relevanz Kapitel ${esc(c.nr)}"><option value="">Relevanz ?</option>${[3, 2, 1].map((r) => `<option value="${r}" ${Number(c.relevance) === r ? 'selected' : ''}>${REL[r]}</option>`).join('')}</select></div>
          <div class="small muted" style="margin:-2px 0 4px">${c.relevance_src === 'foto' ? 'aus dem Foto gelesen' : c.relevance_src === 'import' ? 'aus dem Import' : c.relevance_src === 'bestaetigt' ? 'von dir festgelegt' : 'noch unbekannt – Plan rechnet mit „mittel“'}</div>
          ${list.map((x) => `<div class="nw-row ${x.status === 'gelernt' ? 'done' : ''}"><span class="grow">${esc(x.title)}${x.compact ? ' <span class="tag">kompakt</span>' : ''}</span><span class="small secondary num">S. ${x.page_from}–${x.page_to}</span>
            ${x.relevance === 1 || x.compact ? `<button class="linkbtn" data-compact="${x.id}" data-on="${x.compact ? 0 : 1}">${x.compact ? 'normal' : 'kompakt'}</button>` : ''}</div>`).join('')}</div>`; }).join('')}</section>`).join('')}
        <p class="small muted">Kompaktmodus (nur bei niedriger Relevanz): nur Lernziele und Kernbegriffe, etwa ein Drittel der Zeit.</p></div>`;
    $app.querySelectorAll('[data-t]').forEach((b) => b.addEventListener('click', () => {
      $app.querySelectorAll('[data-t]').forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
      document.getElementById('nwTage').hidden = b.dataset.t !== 'tage'; document.getElementById('nwStoffV').hidden = b.dataset.t !== 'stoff';
    }));
    $app.querySelectorAll('[data-rel]').forEach((sel) => sel.addEventListener('change', async () => {
      try { await post('nw_relevance', { chapter_id: Number(sel.dataset.rel), relevance: sel.value }); toast('Relevanz gespeichert – der Plan wird angepasst'); } catch (e) { toast(e.message, 6000); }
    }));
    $app.querySelectorAll('[data-compact]').forEach((b) => b.addEventListener('click', async () => {
      const on = b.dataset.on === '1';
      if (on && !confirm('Dieses Unterkapitel im Kompaktmodus lernen (nur Lernziele und Kernbegriffe)?')) return;
      try { await post('nw_compact', { unit_id: Number(b.dataset.compact), on, confirm: true }); await post('nw_regenerate'); renderPlan(); } catch (e) { toast(e.message, 6000); }
    }));
    document.getElementById('nwRe').onclick = async (e) => { const done = spin(e.currentTarget, ''); try { const r = await post('nw_regenerate'); toast(`Neu verteilt${r.conflicts ? ` – ${r.conflicts} Hinweis(e)` : ''}`); renderPlan(); } catch (ex) { toast(ex.message, 6000); done(); } };
  }

  // ------------------------------------------------------------------ Einstellungen & freie Tage
  async function renderSettings() {
    $app.innerHTML = topbar() + nav('#/lernen') + '<div class="skeleton"></div>';
    const d = await api('nw');
    const s = d.settings; const up = d.upload;
    $app.innerHTML = `${topbar()}${nav('#/lernen')}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">Lernphase Naturwissenschaft</div><h1>Einstellungen<span class="accent">.</span></h1></div></header>
      <section class="card"><div class="card-title" style="margin-bottom:8px">${ico('calendar', 'sm')}Freie Tage</div>
        <p class="small secondary" style="margin:0 0 8px">Kein Lernauftrag, kein Test, kein Lernblock. Fällige Karten verschieben sich ohne Strafe.</p>
        <ul class="list">${d.free_days.map((f) => `<li><span class="grow"><b>${esc(fmtDay(f.day, { weekday: 'short', day: 'numeric', month: 'short' }))}</b> ${esc(f.reason)}<div class="small muted">${f.kind === 'feiertag' ? 'Feiertag (Baden-Württemberg)' : f.kind === 'optional' ? 'kein gesetzlicher Feiertag' : 'eigener freier Tag'}</div></span>
          ${f.kind === 'feiertag' ? '<span class="tag">frei</span>' : f.kind === 'optional' ? `<input type="checkbox" class="switch" data-opt="${f.day}" aria-label="${esc(f.reason)} frei" ${f.free ? 'checked' : ''}>` : `<button class="iconbtn" data-rm="${f.day}" aria-label="Entfernen">${ico('x', 'sm')}</button>`}</li>`).join('')}</ul>
        <form id="fdAdd" class="row" style="gap:8px;margin-top:8px;flex-wrap:wrap"><input type="date" name="day" min="${s.start}" max="${s.end}" required style="flex:1 1 140px"><input name="reason" placeholder="Grund (z. B. Urlaub, krank)" maxlength="120" style="flex:2 1 160px"><button class="btn sm primary">Hinzufügen</button></form></section>
      <form class="card" id="nwSet"><div class="card-title" style="margin-bottom:8px">${ico('settings', 'sm')}Planung</div>
        <div class="row"><label class="field"><span>Start</span><input type="date" name="start" value="${s.start}" max="${s.end}"></label><label class="field"><span>Ende</span><input type="date" value="${s.end}" disabled></label></div>
        <div class="row"><label class="field"><span>Fest verplant (%)</span><input type="number" name="buffer" min="60" max="100" step="1" value="${Math.round(s.buffer * 100)}"></label>
          <label class="field"><span>Abschlusstest (min)</span><input type="number" name="test_min" min="5" max="60" value="${s.test_min}"></label></div>
        <label class="field"><span>Minuten pro Seite (Standard)</span><input type="number" name="min_per_page" min="1" max="15" step="0.5" value="${s.min_per_page}"></label>
        <p class="small muted" style="margin:-4px 0 8px">${s.mpp_calibrated ? `Aus deinen echten Zeiten kalibriert: ${String(s.mpp_calibrated.mpp).replace('.', ',')} min pro Seite (${s.mpp_calibrated.n} Blöcke). <button type="button" class="linkbtn" id="calReset">zurücksetzen</button>` : 'Wird nach den ersten 3 erledigten Unterkapiteln aus deinen echten Zeiten kalibriert.'}</p>
        <div class="small secondary" style="margin:4px 0">Fachfaktoren (Aufwand pro Seite)</div>
        <div class="row" style="flex-wrap:wrap">${d.subjects.map((x) => `<label class="field" style="flex:1 1 100px"><span>${esc(x.name)}</span><input type="number" step="0.05" min="0.5" max="2.5" data-fac="${esc(x.name)}" value="${x.factor}"></label>`).join('') || '<span class="small muted">nach dem Import</span>'}</div>
        <div class="small secondary" style="margin:4px 0">Reihenfolge der Fächer</div>
        <ol class="nw-order">${d.subjects.map((x, i) => `<li data-id="${x.id}"><span class="grow">${esc(x.name)}</span><button type="button" class="iconbtn" data-up="${i}" aria-label="nach oben" ${i === 0 ? 'disabled' : ''}>${ico('prev', 'sm')}</button></li>`).join('')}</ol>
        <label class="field"><span>Fotos pro Upload (automatisch ${up.auto}${up.longest ? `: längstes Unterkapitel ${up.longest.pages} S. + Auftakt + 3` : ''})</span><input type="number" name="upload_limit" min="5" max="80" value="${up.manual ?? ''}" placeholder="${up.auto}"></label>
        <button class="btn primary block">${ico('check', 'sm')}Speichern und neu planen</button></form>
      <section class="card"><div class="card-title" style="margin-bottom:6px">${ico('lock', 'sm')}Fotos und Datenschutz</div>
        <p class="small" style="margin:0 0 8px">Im kostenlosen Gemini-Tarif kann Google die gesendeten Inhalte zur Verbesserung seiner Produkte nutzen. Deine Buchseiten gingen dann dorthin. Ohne dein Einverständnis bleibt die Foto-Analyse aus; die Alternative wäre ein bezahlter Tarif.</p>
        <label class="toggle-row"><span>Ich akzeptiere das für meine Buchseiten</span><input type="checkbox" id="ftOk" ${s.free_tier_ok ? 'checked' : ''}></label>
        <label class="field" style="margin-top:8px"><span>Originalfotos nach der Analyse</span><select id="keep">${[['bis_pruefung', 'behalten, bis die Prüfung abgeschlossen ist'], ['immer', 'immer behalten'], ['sofort', 'sofort löschen']].map(([k, l]) => `<option value="${k}" ${s.keep_photos === k ? 'selected' : ''}>${l}</option>`).join('')}</select></label></section>`;
    $app.querySelectorAll('[data-opt]').forEach((c) => c.addEventListener('change', async () => { try { await post('nw_free_day', { day: c.dataset.opt, free: c.checked }); toast(c.checked ? 'Frei' : 'Lerntag'); } catch (e) { toast(e.message, 6000); c.checked = !c.checked; } }));
    $app.querySelectorAll('[data-rm]').forEach((b) => b.addEventListener('click', async () => { if (!confirm('Freien Tag entfernen? Der Tag wird wieder ein Lerntag.')) return; try { await post('nw_free_day', { day: b.dataset.rm, free: false }); renderSettings(); } catch (e) { toast(e.message, 6000); } }));
    document.getElementById('fdAdd').addEventListener('submit', async (e) => { e.preventDefault(); const fd = new FormData(e.target); try { await post('nw_free_day', { day: fd.get('day'), free: true, reason: fd.get('reason') }); toast('Freier Tag eingetragen – der Plan wird angepasst'); renderSettings(); } catch (ex) { toast(ex.message, 6000); } });
    $app.querySelectorAll('[data-up]').forEach((b) => b.addEventListener('click', () => { const li = b.closest('li'); if (li.previousElementSibling) li.parentNode.insertBefore(li, li.previousElementSibling); }));
    const cr = document.getElementById('calReset'); if (cr) cr.onclick = async () => { await post('nw_settings', { reset_calibration: true }); renderSettings(); };
    document.getElementById('ftOk').addEventListener('change', async (e) => { await post('nw_settings', { free_tier_ok: e.target.checked }); toast(e.target.checked ? 'Einverständnis gespeichert' : 'Foto-Analyse bleibt aus'); });
    document.getElementById('keep').addEventListener('change', async (e) => { await post('nw_settings', { keep_photos: e.target.value }); toast('Gespeichert'); });
    document.getElementById('nwSet').addEventListener('submit', async (e) => {
      e.preventDefault(); const f = e.target; const b = f.querySelector('button.primary'); const done = spin(b, 'Plane …');
      const factors = {}; f.querySelectorAll('[data-fac]').forEach((i) => { factors[slug(i.dataset.fac)] = i.value; });
      const order = [...f.querySelectorAll('.nw-order li')].map((li) => Number(li.dataset.id));
      try {
        await post('nw_settings', { start: f.start.value, buffer: Number(f.buffer.value) / 100, test_min: f.test_min.value, min_per_page: f.min_per_page.value, factors, order, upload_limit: f.upload_limit.value });
        const r = await post('nw_regenerate'); toast(`Gespeichert und neu verteilt${r.conflicts ? ` – ${r.conflicts} Hinweis(e)` : ''}`); location.hash = '#/lernen';
      } catch (ex) { toast(ex.message, 7000); done(); }
    });
  }

  const slug = (s) => s.toLowerCase().replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'fach';

  D.learnNw = render;
})();
