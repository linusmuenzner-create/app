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
    if (sub === 'upload') return renderUpload(Number(args[2]) || 0, args[3] || '');
    if (sub === 'unit') return renderUnit(Number(args[2]) || 0);
    if (sub === 'wiederholen') return renderReview();
    if (sub === 'test') return renderTest(args);
    if (sub === 'wissen') return renderMap();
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
    const cc = d.cards || null;
    const goals = d.day_status && d.day_status.learn_day ? `<div class="nw-sep"></div>${dayChecklist(d.day_status)}` : '';
    $app.innerHTML = `${topbar()}${nav('#/lernen')}
      <header class="header fade-in"><div><div class="eyebrow">Lernphase Naturwissenschaft · bis ${esc(fmtDay(s.end, { day: 'numeric', month: 'long' }))}</div><h1>Lernen<span class="accent">.</span></h1></div></header>
      ${warn ? `<section class="card fade-in">${warn}</section>` : ''}
      ${relmapCard(d.relmap_pending)}
      ${d.relevance_unknown ? `<div class="card fade-in nw-hint"><span class="small">Bei ${d.relevance_unknown} Kapiteln ist die Relevanz noch unbekannt. Die Foto-Analyse liest sie vom Kapitelauftakt; bis dahin rechnet der Plan mit „mittel“. <a href="#/lernen/nw/plan">Selbst festlegen</a></span></div>` : ''}
      <section class="card fade-in"><div class="card-head"><div class="card-title">${ico('book', 'sm')}${started ? 'Heute' : 'Erster Lerntag ' + esc(fmtDay(s.start))}</div>${todaySess.length ? `<span class="tag">${todaySess.reduce((a, x) => a + x.minutes, 0)} min</span>` : ''}</div>
        ${todaySess.length ? todaySess.map((x) => D.sessRow(x)).join('') : started ? `<p class="small secondary" style="margin:0">${dayNote(today(), d)}</p>` : ''}
        ${!started && d.plan[s.start] ? planDay(s.start, d.plan[s.start]) : ''}
        ${started && !todaySess.length && nextDay ? `<div class="small secondary" style="margin-top:8px">Nächster Lerntag: ${esc(fmtDay(nextDay))}</div>${planDay(nextDay, d.plan[nextDay])}` : ''}${goals}</section>
      ${cc ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('refresh', 'sm')}Wiederholen</div>${d.analysing ? `<span class="tag">${d.analysing} Analyse läuft</span>` : ''}</div>
        <div class="nw-stats"><div><b class="num">${cc.due}</b><span>Karten fällig</span></div><div><b class="num">${cc.cards}</b><span>aktive Karten</span></div>
          <div><b class="num">${d.map ? d.map.rot : 0}</b><span>Unterkapitel rot</span></div><div><b class="num">${cc.reported}</b><span>gemeldet, pausiert</span></div></div>
        <div class="row" style="gap:8px;margin-top:12px"><a class="btn ${cc.due ? 'primary' : 'ghost'} grow" href="#/lernen/nw/wiederholen">${ico('refresh', 'sm')}Wiederholen</a><a class="btn ghost grow" href="#/lernen/nw/wissen">${ico('chart', 'sm')}Wissenskarte</a></div></section>` : ''}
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
    bindRelmap(renderHome);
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
      ${rows.map((r) => `<div class="nw-row ${r.status === 'erledigt' ? 'done' : ''}"><span class="grow"><span class="small muted">${esc(r.subject)} · Kap. ${esc(r.chapter_nr)}</span><br><a href="#/lernen/nw/unit/${r.unit_id}" class="nw-ulink">${esc(r.title)}</a>${r.part_of > 1 ? ` <span class="small muted">(Teil ${r.part_no}/${r.part_of})</span>` : ''}</span>
        <span class="small secondary num">S. ${r.page_from}–${r.page_to}<br>${r.est_min} min</span>${day <= today() ? `<a class="iconbtn" href="#/lernen/nw/upload/${r.unit_id}/${r.page_from}-${r.page_to}" aria-label="Seiten fotografieren">${ico('camera', 'sm')}</a>` : ''}</div>`).join('')}</div>`;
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
        <label class="field" style="margin-top:8px"><span>Originalfotos nach der Analyse</span><select id="keep">${[['bis_pruefung', 'nach Analyse und Prüfung löschen (empfohlen)'], ['immer', 'behalten (für eine spätere Neu-Analyse)']].map(([k, l]) => `<option value="${k}" ${s.keep_photos === k ? 'selected' : ''}>${l}</option>`).join('')}</select></label></section>
      ${d.cards ? korpusCard(d.korpus_last) : ''}`;
    bindKorpus();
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

  // ------------------------------------------------------------------ Fotos je Unterkapitel (Update 11 e)
  const PSTAT = { neu: 'wird gelesen', ok: '', neu_foto: 'neu fotografieren', fremd: 'fremde Seite', doppelt: 'doppelt' };

  async function sha1Hex(file) {
    try {
      const buf = await crypto.subtle.digest('SHA-1', await file.arrayBuffer());
      return Array.from(new Uint8Array(buf)).map((b) => b.toString(16).padStart(2, '0')).join('');
    } catch (e) { return ''; }   // ohne HTTPS nicht verfügbar – dann prüft der Server
  }

  /** Im Browser verkleinern (max. 2000 px, JPEG): spart Datenvolumen, entfernt Ortsdaten */
  function compress(file) {
    return new Promise((res, rej) => {
      const url = URL.createObjectURL(file);
      const im = new Image();
      im.onload = () => {
        URL.revokeObjectURL(url);
        const f = Math.min(1, 2000 / Math.max(im.naturalWidth, im.naturalHeight));
        const c = document.createElement('canvas');
        c.width = Math.round(im.naturalWidth * f); c.height = Math.round(im.naturalHeight * f);
        c.getContext('2d').drawImage(im, 0, 0, c.width, c.height);
        const data = c.toDataURL('image/jpeg', 0.85);
        res({ data: data.slice(data.indexOf(',') + 1), bytes: Math.round(data.length * 0.75) });
      };
      im.onerror = () => { URL.revokeObjectURL(url); rej(new Error('Foto lässt sich nicht öffnen')); };
      im.src = url;
    });
  }

  async function renderUpload(unitId, range) {
    $app.innerHTML = topbar() + nav('#/lernen') + '<div class="skeleton"></div>';
    const m = /^(\d+)-(\d+)$/.exec(range);
    let g;
    try { g = await post('nw_upload_start', m ? { unit_id: unitId, from: Number(m[1]), to: Number(m[2]) } : { unit_id: unitId }); } catch (e) { $app.innerHTML = `${topbar()}${nav('#/lernen')}<div class="card"><p>${esc(e.message)}</p><a class="btn ghost" href="#/lernen">Zurück</a></div>`; return; }
    drawUpload(g, []);
  }

  function drawUpload(g, queue) {
    const c = g.check;
    const busy = queue.some((q) => q.state === 'laedt' || q.state === 'wartet');
    const gem = g.gemini;
    const gemNote = !gem.consent ? `Die Seitenzahlen liest Gemini (kostenloser Tarif). Dafür fehlt noch deine Zustimmung: <a href="#/lernen/nw/einstellungen">Einstellungen</a>. Fotos werden trotzdem schon gespeichert.`
      : !gem.configured ? 'Kein Gemini-Schlüssel in config.php – Seitenzahlen bitte von Hand eintragen.'
      : gem.reason ? `${esc(gem.reason)}. Die Fotos warten und werden automatisch gelesen.` : '';
    const done = ['bereit', 'analyse', 'fertig'].includes(g.status);
    $app.innerHTML = `${topbar()}${nav('#/lernen')}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">${esc(g.unit ? g.unit.subject + ' · Kap. ' + g.unit.chapter : '')}</div><h1>${esc(g.unit ? g.unit.title : 'Fotos')}</h1></div></header>
      <section class="card fade-in"><div class="card-head"><div class="card-title">${ico('camera', 'sm')}Seiten ${g.expected_from}–${g.expected_to}</div><span class="tag">${g.pages.length} von ${g.expected} Fotos</span></div>
        <p class="small secondary" style="margin:0 0 10px">Ein Foto pro Seite, die Seitenzahl muss lesbar sein. Höchstens ${g.limit} Fotos. Bricht der Upload ab: einfach dieselben Fotos noch einmal auswählen – schon hochgeladene werden übersprungen.</p>
        ${gemNote ? `<div class="warn">${ico('info', 'sm')}<span>${gemNote}</span></div>` : ''}
        ${done ? '' : `<input type="file" id="nwFiles" accept="image/*" multiple hidden>
        <div class="row" style="gap:8px;flex-wrap:wrap"><button class="btn primary grow" id="nwPick" ${busy ? 'disabled' : ''}>${ico('camera', 'sm')}Fotos auswählen</button>
          ${g.pages.length && !busy && (g.status === 'offen' || g.queued) ? `<button class="btn ghost grow" id="nwFinish">${ico('check', 'sm')}Fertig – Seiten prüfen</button>` : ''}</div>`}
        ${queue.length ? `<div class="nw-bar" style="margin-top:12px"><span style="width:${pct(queue.filter((q) => q.state === 'ok' || q.state === 'doppelt').length, queue.length)}%"></span></div>
          <ul class="list small" style="margin-top:6px">${queue.map((q) => `<li><span class="grow">${esc(q.name)}</span><span class="${q.state === 'fehler' ? 'nw-bad' : 'secondary'}">${esc(q.msg || q.state)}</span></li>`).join('')}</ul>
          ${queue.some((q) => q.state === 'fehler') && !busy ? `<button class="btn ghost block" id="nwRetry" style="margin-top:8px">${ico('refresh', 'sm')}Fehlgeschlagene erneut senden</button>` : ''}` : ''}
      </section>
      ${c ? checkCard(g) : ''}
      ${g.pages.length ? `<section class="card fade-in"><div class="card-title" style="margin-bottom:8px">${ico('camera', 'sm')}Hochgeladene Fotos</div><div class="nw-grid">
        ${g.pages.map((p) => `<figure class="nw-ph ${p.status}"><div class="nw-thumb">${p.has_file ? `<img src="api.php?a=nw_page_image&id=${p.id}" alt="Foto ${p.seq}" loading="lazy">` : '<span class="small muted">gelöscht</span>'}</div>
          <figcaption><b>${p.page !== null ? 'S. ' + p.page : 'S. ?'}</b>${p.manual ? ' <span class="small muted">(von dir)</span>' : ''}<br><span class="small ${p.status === 'ok' ? 'muted' : 'nw-bad'}">${esc(p.status !== 'ok' && p.error ? p.error : (PSTAT[p.status] ?? p.status))}</span>
          ${done ? '' : `<div class="row" style="gap:4px;margin-top:4px"><button class="btn ghost sm" data-setp="${p.id}" data-cur="${p.page ?? ''}">Seitenzahl</button><button class="iconbtn" data-del="${p.id}" aria-label="Foto löschen">${ico('trash', 'sm')}</button></div>`}</figcaption></figure>`).join('')}</div></section>` : ''}`;
    const pick = document.getElementById('nwPick');
    const inp = document.getElementById('nwFiles');
    if (pick) pick.onclick = () => inp.click();
    if (inp) inp.onchange = () => { const files = Array.from(inp.files || []); inp.value = ''; if (files.length) runQueue(g, files.map((f) => ({ file: f, name: f.name || 'Foto', state: 'wartet', msg: 'wartet' }))); };
    const retry = document.getElementById('nwRetry');
    if (retry) retry.onclick = () => runQueue(g, queue.map((q) => (q.state === 'fehler' ? { ...q, state: 'wartet', msg: 'wartet' } : q)));
    const fin = document.getElementById('nwFinish');
    if (fin) fin.onclick = async () => {
      const stop = spin(fin, 'Lese Seitenzahlen …');
      try { const ng = await post('nw_upload_finish', { id: g.id }); drawUpload(ng, []); } catch (e) { toast(e.message, 6000); stop(); }
    };
    $app.querySelectorAll('[data-del]').forEach((b) => b.addEventListener('click', async () => {
      if (!confirm('Dieses Foto löschen?')) return;
      try { drawUpload(await post('nw_upload_page_delete', { page_id: Number(b.dataset.del) }), queue); } catch (e) { toast(e.message, 5000); }
    }));
    $app.querySelectorAll('[data-setp]').forEach((b) => b.addEventListener('click', async () => {
      const v = prompt(`Seitenzahl auf diesem Foto (${g.expected_from}–${g.expected_to}):`, b.dataset.cur);
      if (v === null) return;
      try { drawUpload(await post('nw_upload_page_set', { page_id: Number(b.dataset.setp), page: v.trim() === '' ? null : Number(v) }), queue); } catch (e) { toast(e.message, 5000); }
    }));
    const conf = document.getElementById('nwConfirm');
    if (conf) conf.onclick = async () => {
      const incomplete = conf.dataset.incomplete === '1';
      if (incomplete && !confirm('Wirklich ohne die fehlenden Seiten weitermachen? Für diese Seiten gibt es dann keine Karten.')) return;
      try { drawUpload(await post('nw_upload_confirm', { id: g.id, accept_incomplete: incomplete }), []); toast('Gespeichert'); } catch (e) { toast(e.message, 6000); }
    };
    const rel = document.getElementById('nwReload');
    if (rel) rel.onclick = async () => { try { drawUpload(await api('nw_upload', { params: { id: g.id } }), []); } catch (e) { toast(e.message); } };
  }

  function checkCard(g) {
    const c = g.check;
    if (g.status === 'lesen') return `<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('clock', 'sm')}Seitenzahlen werden gelesen</div>
      <p class="small secondary" style="margin:0 0 8px">${g.queued} Foto(s) warten. Das passiert im Hintergrund – du kannst die App schließen.</p><button class="btn ghost" id="nwReload">${ico('refresh', 'sm')}Aktualisieren</button></section>`;
    const items = [];
    if (c.missing.length) items.push(`<li class="nw-bad">Es fehlen Seiten: <b>${esc(c.ranges)}</b></li>`);
    if (c.unreadable.length) items.push(`<li class="nw-bad">${c.unreadable.length} Foto(s) nicht lesbar – neu fotografieren oder die Seitenzahl eintragen.</li>`);
    if (c.duplicates.length) items.push(`<li>${c.duplicates.length} Seite(n) doppelt (Foto ${c.duplicates.map((x) => x.seq).join(', ')}). Doppelte werden nicht ausgewertet.</li>`);
    if (c.foreign.length) items.push(`<li>Fremde Seite(n): ${c.foreign.map((x) => 'S. ' + x.page).join(', ')} – gehören nicht zu S. ${g.expected_from}–${g.expected_to} und werden nicht ausgewertet.</li>`);
    if (!c.order_ok) items.push('<li class="muted">Die Fotos kamen nicht in Seitenreihenfolge – kein Problem, sie werden nach Seitenzahl sortiert.</li>');
    if (['bereit', 'analyse', 'fertig'].includes(g.status)) return `<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('check', 'sm')}Seiten vollständig${g.confirmed ? ' (von dir bestätigt)' : ''}</div>
      ${items.length ? `<ul class="small">${items.join('')}</ul>` : ''}<p class="small secondary" style="margin:0 0 10px">${g.status === 'fertig' ? 'Die Analyse ist fertig: Lernziele, Karten und Übungsfragen stehen bereit.' : `${c.found} Seiten sind da. Jetzt liest die Analyse die Lernziele und erstellt die Karten – das läuft im Hintergrund, du kannst die App schließen.`}</p>
      ${g.unit ? `<a class="btn primary block" href="#/lernen/nw/unit/${g.unit.id}">${ico('list', 'sm')}Zum Unterkapitel: Lernziele und Karten</a>` : ''}</section>`;
    return `<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('list', 'sm')}Seitenprüfung: ${c.found} von ${c.expected}</div>
      <ul class="small">${items.join('') || '<li>Alles da.</li>'}</ul>
      <div class="row" style="gap:8px;flex-wrap:wrap">${c.complete ? `<button class="btn primary grow" id="nwConfirm" data-incomplete="0">${ico('check', 'sm')}Seiten bestätigen</button>` : `<button class="btn ghost grow" id="nwConfirm" data-incomplete="1">Ohne fehlende Seiten weitermachen</button>`}</div></section>`;
  }

  async function runQueue(g, queue) {
    const known = new Set(g.pages.map((p) => p.sha1));
    let cur = g;
    for (const q of queue) {
      if (q.state !== 'wartet') continue;
      q.state = 'laedt'; q.msg = 'wird vorbereitet …'; drawUpload(cur, queue);
      try {
        const sha = q.sha || (q.sha = await sha1Hex(q.file));
        if (sha && known.has(sha)) { q.state = 'doppelt'; q.msg = 'schon hochgeladen'; continue; }
        const img = q.img || (q.img = await compress(q.file));
        let err = null;
        for (let attempt = 0; attempt < 3; attempt++) {
          q.msg = attempt ? `neuer Versuch ${attempt + 1} …` : `lädt (${Math.round(img.bytes / 1024)} KB) …`; drawUpload(cur, queue);
          try {
            const r = await post('nw_upload_page', { id: g.id, mime: 'image/jpeg', data: img.data, src_sha1: sha });
            cur = r.upload; known.add(sha);
            q.state = r.duplicate ? 'doppelt' : 'ok';
            q.msg = r.duplicate ? 'schon hochgeladen' : (r.quality && r.quality.problems && r.quality.problems.length ? 'hochgeladen – ' + r.quality.problems.join(', ') : 'hochgeladen');
            q.img = null; err = null;
            break;
          } catch (e) {
            err = e;
            if (/Höchstens|abgeschlossen|kein gültiges|beschädigt|zu groß/.test(e.message)) break;   // Wiederholen hilft nicht
            await new Promise((r) => setTimeout(r, 1000 * 3 ** attempt));
          }
        }
        if (err) { q.state = 'fehler'; q.msg = err.message; }
      } catch (e) { q.state = 'fehler'; q.msg = e.message; }
    }
    drawUpload(cur, queue);
  }

  // ================================================================== Update 11 f–k
  const CTYPE = { frage: 'Frage', begriff: 'Begriff', luecke: 'Lückentext', prozess: 'Ablauf', formel: 'Formel', nachbau: 'NACHBAU' };
  const AMP = { gruen: 'grün', gelb: 'gelb', rot: 'rot', grau: 'noch offen' };
  const ampDot = (a) => `<span class="nw-amp ${esc(a)}" aria-hidden="true"></span>`;
  const RES = { richtig: 'richtig', unsicher: 'richtig, aber unsicher', falsch: 'falsch' };

  /** Tages-Checkliste: Seiten hochgeladen, Lernziele abgefragt, Abschlusstest */
  function dayChecklist(ds) {
    if (!ds || !ds.learn_day) return '';
    const st = ds.steps;
    const row = (ok, text) => `<li class="${ok ? 'ok' : ''}">${ico(ok ? 'check' : 'clock', 'sm')}<span>${text}</span></li>`;
    return `<ul class="nw-check">${row(st.pages, `Seiten hochgeladen (${ds.uploaded} von ${ds.units} Unterkapiteln)`)}
      ${row(st.goals, ds.goals ? `Lernziele abgefragt (${Math.min(ds.goals_asked, ds.goals)} von ${ds.goals})` : 'Lernziele abgefragt (kommen nach der Foto-Analyse)')}
      ${row(st.test, '20-Minuten-Abschlusstest beendet')}</ul>
      <p class="small ${ds.done ? '' : 'secondary'}" style="margin:6px 0 0">${ds.done ? '<b>Lerntag geschafft.</b>' : 'Der Tag zählt als geschafft, wenn alle drei Punkte erledigt sind.'}</p>`;
  }

  function relmapCard(m) {
    if (!m) return '';
    return `<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('info', 'sm')}Relevanz einmal bestätigen</div>
      <p class="small" style="margin:0 0 6px">Auf dem Kapitelauftakt stand: <b>${esc(m.text || '–')}</b>${m.dots ? ` (${m.dots} Punkte)` : ''}. Die App hat das als <b>${esc(REL[m.value] || '?')}</b> gelesen.</p>
      <p class="small secondary" style="margin:0 0 10px">Stimmt diese Zuordnung (3 Punkte / „hohe Relevanz“ = hoch, 2 = mittel, 1 = niedrig)? Danach fragt die App nicht mehr.</p>
      <div class="row" style="gap:8px"><button class="btn primary grow" data-relmap="1">${ico('check', 'sm')}Ja, stimmt</button><button class="btn ghost grow" data-relmap="0">Nein</button></div></section>`;
  }
  function bindRelmap(after) {
    $app.querySelectorAll('[data-relmap]').forEach((b) => b.addEventListener('click', async () => {
      const ok = b.dataset.relmap === '1';
      try { await post('nw_relmap', { ok }); toast(ok ? 'Bestätigt' : 'Gemerkt – lege die Relevanz im Plan selbst fest'); after(); } catch (e) { toast(e.message, 5000); }
    }));
  }

  // ------------------------------------------------------------------ Unterkapitel: Lernziele, Karten, Übungsfragen
  async function renderUnit(id) {
    $app.innerHTML = topbar() + nav('#/lernen') + '<div class="skeleton" style="height:200px"></div>';
    let d;
    try { d = await api('nw_unit', { params: { id } }); } catch (e) { $app.innerHTML = `${topbar()}${nav('#/lernen')}<div class="card"><p>${esc(e.message)}</p></div>`; return; }
    const u = d.unit; const a = d.analysis;
    const passed = d.goals.filter((g) => g.passed).length;
    const anaCard = !d.upload ? `<section class="card fade-in"><p class="small secondary" style="margin:0 0 10px">Noch keine Fotos. Lernziele und Karten entstehen aus den Fotos deiner Buchseiten.</p>
        <a class="btn primary block" href="#/lernen/nw/upload/${u.id}/${u.page_from}-${u.page_to}">${ico('camera', 'sm')}Seiten fotografieren</a></section>`
      : a && a.status === 'analyse' ? `<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('clock', 'sm')}Analyse läuft: ${esc(a.step_name)}</div>
        <p class="small secondary" style="margin:0 0 8px">${a.next_try ? `Nächster Versuch ${esc(a.next_try.slice(11, 16))} Uhr. ` : ''}${esc(a.note || 'Läuft im Hintergrund – du kannst die App schließen.')}</p>
        <button class="btn ghost" id="uReload">${ico('refresh', 'sm')}Aktualisieren</button></section>`
      : a && a.status === 'fehler' ? `<section class="card fade-in"><div class="card-title nw-bad" style="margin-bottom:6px">${ico('warn', 'sm')}Analyse abgebrochen</div>
        <p class="small" style="margin:0 0 8px">${esc(a.note || 'Unbekannter Fehler')}</p><button class="btn primary" id="uRetry">${ico('refresh', 'sm')}Erneut versuchen</button></section>`
      : a && a.status !== 'fertig' ? `<section class="card fade-in"><p class="small secondary" style="margin:0 0 8px">Die Fotos sind noch nicht vollständig bestätigt.</p><a class="btn ghost block" href="#/lernen/nw/upload/${u.id}/${u.page_from}-${u.page_to}">${ico('camera', 'sm')}Zu den Fotos</a></section>` : '';
    $app.innerHTML = `${topbar()}${nav('#/lernen')}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">${esc(u.subject)} · Kap. ${esc(u.chapter_nr)} · S. ${u.page_from}–${u.page_to} · Relevanz ${esc(REL[u.relevance] || 'unbekannt')}</div><h1 style="font-size:26px">${esc(u.title)}</h1></div></header>
      ${anaCard}
      ${!d.relmap.answered && d.relmap.last ? relmapCard(d.relmap.last) : ''}
      <section class="card fade-in"><div class="card-head"><div class="card-title">${ico('target', 'sm')}Lernziele</div><span class="tag">${passed} von ${d.goals.length} abgefragt</span></div>
        ${d.goals.length ? `<ul class="nw-goals">${d.goals.map((g) => `<li class="${g.passed ? 'ok' : ''}">${ico(g.passed ? 'check' : 'target', 'sm')}<span class="grow">${esc(g.text)}<br><span class="small muted">Operator: ${esc(g.operator || '–')}${g.page ? ' · S. ' + g.page : ''} · ${g.cards} Karten${g.questions ? ` · ${g.questions} Übungsfragen` : ''}</span></span></li>`).join('')}</ul>
          <p class="small secondary" style="margin:8px 0 0">Das Unterkapitel gilt erst als gelernt, wenn jedes Lernziel mindestens einmal richtig abgefragt wurde. Status jetzt: <b>${esc(u.status)}</b>.</p>` : '<p class="small muted" style="margin:0">Noch keine Lernziele erfasst.</p>'}
        ${d.coverage !== null ? `<p class="small muted" style="margin:6px 0 0">Abdeckung laut Lückenprüfung: ca. ${d.coverage} % (Schätzung der KI) · ${d.items} erfasste Inhalte</p>` : ''}</section>
      <section class="card fade-in"><div class="card-head"><div class="card-title">${ico('list', 'sm')}Karten</div><span class="tag">${d.cards.length}</span></div>
        ${d.cards.length ? d.cards.map(cardRow).join('') : '<p class="small muted" style="margin:0">Noch keine Karten.</p>'}</section>
      ${d.questions.length ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('list', 'sm')}Übungsfragen</div><span class="tag">${d.questions.length}</span></div>
        <p class="small secondary" style="margin:0 0 8px">${esc(d.mc_label)}. Fünf Antworten, genau eine richtig. Eine Frage wird erst benutzt, wenn die zweite Prüfung dieselbe Lösung findet. Sie zählt nie für Prozent- oder Rang-Aussagen.</p>
        ${d.questions.map(qRow).join('')}</section>` : ''}`;
    const re = () => renderUnit(id);
    bindRelmap(re);
    const rl = document.getElementById('uReload'); if (rl) rl.onclick = re;
    const rt = document.getElementById('uRetry');
    if (rt) rt.onclick = async () => { const stop = spin(rt, 'Startet …'); try { await post('nw_analyse_retry', { upload_id: d.upload.id }); re(); } catch (e) { toast(e.message, 6000); stop(); } };
    bindItemActions(re);
  }

  function cardRow(c) {
    const st = c.status === 'gemeldet' ? `<span class="tag nw-bad">gemeldet${c.note ? ': ' + esc(c.note) : ''} – pausiert</span>` : '';
    return `<div class="nw-card ${c.status}"><div class="small muted">${esc(CTYPE[c.type] || c.type)}${c.goal ? ' · Lernziel: ' + esc(c.goal) : ''}${c.page ? ' · S. ' + c.page : ''}${c.edited ? ' · von dir bearbeitet' : ''}</div>
      <div><b>${esc(c.front)}</b></div><div class="secondary">${esc(c.back)}</div>
      ${c.source ? `<div class="small muted nw-src">Quelle: „${esc(c.source)}“</div>` : ''}${st}
      <div class="row nw-acts">${c.status === 'gemeldet' ? `<button class="btn ghost sm" data-recheck="c:${c.id}">Prüfen lassen</button><button class="btn ghost sm" data-release="c:${c.id}">Freigeben</button>` : `<button class="btn ghost sm" data-report="c:${c.id}">Melden</button>`}
        <button class="btn ghost sm" data-edit="${c.id}">Bearbeiten</button><button class="iconbtn" data-cdel="${c.id}" aria-label="Karte löschen">${ico('trash', 'sm')}</button></div></div>`;
  }

  function qRow(q) {
    const st = q.status === 'aktiv' ? '' : q.status === 'gemeldet' ? `<span class="tag nw-bad">gemeldet${q.note ? ': ' + esc(q.note) : ''}</span>` : `<span class="tag">pausiert – ${q.checked === 'falsch' ? 'Prüfung fand eine andere Lösung' : 'noch nicht geprüft'}</span>`;
    return `<div class="nw-card ${q.status}"><div class="small muted">${esc(q.label)}${q.page ? ' · S. ' + esc(q.page) : ''}</div><div><b>${esc(q.stem)}</b></div>
      <ol class="nw-opts" type="A">${(q.options || []).map((o, i) => `<li class="${i === q.correct ? 'right' : ''}">${esc(o)}${i === q.correct ? ' <span class="small">(richtig)</span>' : ''}</li>`).join('')}</ol>
      ${q.explanation ? `<div class="small secondary">${esc(q.explanation)}</div>` : ''}${st}
      <div class="row nw-acts">${q.status !== 'aktiv' ? `<button class="btn ghost sm" data-recheck="q:${q.id}">Prüfen lassen</button>` : `<button class="btn ghost sm" data-report="q:${q.id}">Melden</button>`}
        ${q.status === 'gemeldet' && q.checked === 'ok' ? `<button class="btn ghost sm" data-release="q:${q.id}">Freigeben</button>` : ''}</div></div>`;
  }

  function bindItemActions(after) {
    const kv = (s) => { const [k, i] = s.split(':'); return { kind: k, id: Number(i) }; };
    $app.querySelectorAll('[data-report]').forEach((b) => b.addEventListener('click', async () => {
      const note = prompt('Was stimmt nicht? (kurz, optional)', '');
      if (note === null) return;
      try { await post('nw_report', { ...kv(b.dataset.report), note }); toast('Gemeldet – pausiert, bis sie geprüft ist'); after(); } catch (e) { toast(e.message, 5000); }
    }));
    $app.querySelectorAll('[data-release]').forEach((b) => b.addEventListener('click', async () => {
      try { await post('nw_release', kv(b.dataset.release)); toast('Wieder aktiv'); after(); } catch (e) { toast(e.message, 5000); }
    }));
    $app.querySelectorAll('[data-recheck]').forEach((b) => b.addEventListener('click', async () => {
      const stop = spin(b, 'Prüft …');
      try { const r = await post('nw_recheck', kv(b.dataset.recheck)); toast(r.ok ? 'Geprüft: stimmt – wieder aktiv' : 'Geprüft: ' + (r.reason || 'stimmt nicht') + ' – bitte bearbeiten oder löschen', 7000); after(); } catch (e) { toast(e.message, 6000); stop(); }
    }));
    $app.querySelectorAll('[data-cdel]').forEach((b) => b.addEventListener('click', async () => {
      if (!confirm('Diese Karte löschen? Sie taucht dann in keiner Wiederholung mehr auf.')) return;
      try { await post('nw_card_delete', { id: Number(b.dataset.cdel) }); toast('Gelöscht'); after(); } catch (e) { toast(e.message, 5000); }
    }));
    $app.querySelectorAll('[data-edit]').forEach((b) => b.addEventListener('click', async () => {
      let c;
      try { c = await api('nw_card', { params: { id: Number(b.dataset.edit) } }); } catch (e) { toast(e.message); return; }
      sheet(`<h3 style="margin:4px 0 10px">Karte bearbeiten</h3><form id="ceF">
        <label class="field"><span>Vorderseite</span><textarea name="front" rows="3" required>${esc(c.front)}</textarea></label>
        <label class="field"><span>Rückseite</span><textarea name="back" rows="4" required>${esc(c.back)}</textarea></label>
        <p class="small muted" style="margin:0 0 10px">Eine bearbeitete Karte gilt als geprüft und ist sofort wieder aktiv.</p>
        <div class="row" style="gap:8px"><button type="button" class="btn ghost grow" data-close>Abbrechen</button><button class="btn primary grow">Speichern</button></div></form>`, (el) => {
        el.querySelector('#ceF').addEventListener('submit', async (e) => {
          e.preventDefault(); const fd = new FormData(e.target);
          try { await post('nw_card_save', { id: c.id, front: fd.get('front'), back: fd.get('back') }); closeSheet(); toast('Gespeichert'); after(); } catch (ex) { toast(ex.message, 5000); }
        });
      });
    }));
  }

  // ------------------------------------------------------------------ Wiederholen (Spaced Repetition)
  async function renderReview(filter) {
    filter = filter || { subject: 0, rel: 0 };
    $app.innerHTML = topbar() + nav('#/lernen') + '<div class="skeleton" style="height:240px"></div>';
    const d = await api('nw_review', { params: { subject: filter.subject, rel: filter.rel, n: 30 } });
    const queue = d.cards.slice();
    let done = 0; let wrong = 0;
    const chips = (k, list) => list.map(([v, l]) => `<button data-f="${k}:${v}" aria-pressed="${filter[k] === v}">${esc(l)}</button>`).join('');
    const head = `${topbar()}${nav('#/lernen')}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">${d.counts.due} fällig · ${d.counts.cards} aktive Karten${d.counts.reported ? ` · ${d.counts.reported} gemeldet` : ''}</div><h1>Wiederholen<span class="accent">.</span></h1></div></header>
      <div class="chipsrow">${chips('subject', [[0, 'Alle Fächer'], ...d.subjects.map((s) => [s.id, s.name])])}</div>
      <div class="chipsrow">${chips('rel', [[0, 'Jede Relevanz'], [3, 'hoch'], [2, 'mittel'], [1, 'niedrig']])}</div>`;
    const bindF = () => $app.querySelectorAll('[data-f]').forEach((b) => b.addEventListener('click', () => { const [k, v] = b.dataset.f.split(':'); renderReview({ ...filter, [k]: Number(v) }); }));
    const draw = () => {
      const c = queue[0];
      if (!c) {
        $app.innerHTML = `${head}<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('check', 'sm')}${done ? 'Fertig für jetzt' : 'Nichts fällig'}</div>
          <p class="small secondary" style="margin:0">${done ? `${done} Karten wiederholt, ${wrong} davon falsch. Falsche Karten kommen morgen wieder.` : 'Gerade ist keine Karte fällig. Neue Karten entstehen nach der Foto-Analyse.'}</p></section>
          <a class="btn ghost block" href="#/lernen/nw/wissen">${ico('chart', 'sm')}Wissenskarte ansehen</a>`;
        bindF(); return;
      }
      $app.innerHTML = `${head}<div class="small muted" style="margin:0 2px 6px">${esc(c.unit || '')} · ${esc(CTYPE[c.type] || c.type)} · Relevanz ${esc(REL[c.relevance] || '')} · Stufe ${c.stage}${c.page ? ' · S. ' + c.page : ''}</div>
        <div class="fc-wrap"><div class="fc" id="fc" role="button" tabindex="0" aria-label="Karte umdrehen"><div class="face"><small>${c.goal ? 'Lernziel' : 'Inhalt'}</small><div>${esc(c.front)}</div></div><div class="face back"><div>${esc(c.back)}</div></div></div></div>
        <div id="rate">${rateRow(false)}</div>
        <div class="row" style="justify-content:space-between;margin-top:8px"><span class="small muted">${queue.length} in dieser Runde</span><button class="linkbtn" id="rvRep">Karte melden</button></div>`;
      bindF();
      const fc = document.getElementById('fc');
      const flip = () => { fc.classList.add('flip'); document.getElementById('rate').innerHTML = rateRow(true); bindRate(); };
      fc.addEventListener('click', flip);
      fc.addEventListener('keydown', (e) => { if (e.key === ' ' || e.key === 'Enter') { e.preventDefault(); flip(); } });
      const bindRate = () => document.querySelectorAll('[data-rate]').forEach((b) => b.addEventListener('click', async () => {
        const r = b.dataset.rate;
        try { await post('nw_answer', { kind: 'c', id: c.id, result: r }); } catch (e) { toast(e.message, 5000); return; }
        done++; if (r === 'falsch') wrong++;
        queue.shift(); draw();
      }));
      document.getElementById('rvRep').onclick = async () => {
        const note = prompt('Was stimmt an dieser Karte nicht? (optional)', '');
        if (note === null) return;
        try { await post('nw_report', { kind: 'c', id: c.id, note }); toast('Gemeldet – pausiert, bis sie geprüft ist'); queue.shift(); draw(); } catch (e) { toast(e.message, 5000); }
      };
    };
    draw();
  }
  function rateRow(open) {
    if (!open) return '<p class="small secondary" style="text-align:center;margin:0">Erst selbst antworten, dann die Karte antippen.</p>';
    return `<div class="nw-rate"><button class="btn ghost" data-rate="falsch">Falsch</button><button class="btn ghost" data-rate="unsicher">Richtig, aber unsicher</button><button class="btn primary" data-rate="richtig">Richtig</button></div>`;
  }

  // ------------------------------------------------------------------ Tests: 20 Minuten, Sonntag, Abschluss
  const TEST_NAME = { abschluss20: '20-Minuten-Abschlusstest', sonntag: 'Sonntagstest', final: 'Großer Abschlusstest', frei: 'Kurztest' };
  async function renderTest(args) {
    $app.innerHTML = topbar() + '<div class="skeleton" style="height:240px"></div>';
    let t;
    try {
      if (args[2] === 't') t = await api('nw_test', { params: { id: Number(args[3]) } });
      else {
        t = await post('nw_test_start', args[2] === 'frei' ? { n: 10 } : { session_id: Number(args[2]) });
        history.replaceState(null, '', '#/lernen/nw/test/t/' + t.id);
      }
    } catch (e) { $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a><div class="card"><p>${esc(e.message)}</p></div>`; return; }
    if (t.status === 'fertig') return drawResult(t);
    if (!t.items.length) {
      $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a><section class="card"><div class="card-title" style="margin-bottom:6px">${ico('info', 'sm')}Noch nichts abzufragen</div>
        <p class="small secondary" style="margin:0 0 10px">Es gibt noch keine Karten. Sie entstehen, sobald die Fotos der Seiten analysiert sind.</p><button class="btn ghost" id="tFin">Test trotzdem abschließen</button></section>`;
      document.getElementById('tFin').onclick = async () => { try { drawResult(await post('nw_test_finish', { id: t.id, used_min: 0 })); } catch (e) { toast(e.message); } };
      return;
    }
    const key = 'd3-nwtest-' + t.id;
    let started; try { started = Number(localStorage.getItem(key)) || 0; if (!started) { started = Date.now(); localStorage.setItem(key, String(started)); } } catch (e) { started = Date.now(); }
    let iv = null;
    const draw = () => {
      const it = t.items.find((x) => !x.answer);
      if (!it) return finish(true);
      const nr = t.items.indexOf(it) + 1;
      $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
        <header class="header" style="margin-top:4px"><div><div class="eyebrow">${esc(TEST_NAME[t.type] || 'Test')} · ${t.minutes} min</div><h1 style="font-size:24px">Frage ${nr} von ${t.total}</h1></div><div class="nw-clock num" id="tClock"></div></header>
        <div class="nw-bar" style="margin-bottom:10px"><span style="width:${pct(t.answered, t.total)}%"></span></div>
        <div class="small muted" style="margin:0 2px 6px">${esc(it.unit || '')}${it.page ? ' · S. ' + esc(it.page) : ''}</div>
        ${it.k === 'q' ? `<section class="card"><div class="small muted" style="margin-bottom:4px">${esc(it.label)}</div><div style="font-size:17px;margin-bottom:10px"><b>${esc(it.stem)}</b></div>
            <div class="nw-mc">${it.options.map((o, i) => `<button class="btn ghost" data-opt="${i}"><b>${'ABCDE'[i]}</b> ${esc(o)}</button>`).join('')}</div>
            <label class="toggle-row" style="margin-top:10px"><span>Ich bin mir unsicher</span><input type="checkbox" class="switch" id="tUns"></label></section>`
          : `<div class="fc-wrap"><div class="fc" id="fc" role="button" tabindex="0" aria-label="Karte umdrehen"><div class="face"><small>${it.goal ? 'Lernziel' : 'Inhalt'}</small><div>${esc(it.front)}</div></div><div class="face back"><div>${esc(it.back)}</div></div></div></div><div id="rate">${rateRow(false)}</div>`}
        <button class="btn ghost block" id="tStop" style="margin-top:14px">${ico('check', 'sm')}Test jetzt beenden</button>`;
      tick(); clearInterval(iv); iv = setInterval(tick, 1000);
      const send = async (body) => { try { t = await post('nw_test_answer', { id: t.id, i: it.i, ...body }); } catch (e) { toast(e.message, 5000); return null; } return t; };
      if (it.k === 'q') {
        $app.querySelectorAll('[data-opt]').forEach((b) => b.addEventListener('click', async () => {
          const r = await send({ option: Number(b.dataset.opt), unsure: document.getElementById('tUns').checked });
          if (!r) return;
          const a = r.items.find((x) => x.i === it.i);
          $app.querySelectorAll('[data-opt]').forEach((x) => { x.disabled = true; const i = Number(x.dataset.opt); if (i === a.correct) x.classList.add('nw-right'); else if (i === a.answer.option) x.classList.add('nw-wrong'); });
          const box = document.createElement('div'); box.className = 'card';
          box.innerHTML = `<p style="margin:0 0 6px"><b>${a.answer.result === 'falsch' ? 'Leider falsch.' : a.answer.result === 'unsicher' ? 'Richtig – als unsicher vermerkt.' : 'Richtig.'}</b></p>${a.explanation ? `<p class="small secondary" style="margin:0 0 10px">${esc(a.explanation)}</p>` : ''}<button class="btn primary block" id="tNext">Weiter</button>`;
          $app.querySelector('.nw-mc').closest('.card').after(box);
          document.getElementById('tNext').onclick = draw;
          try { box.scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (e) { /* alt */ }
        }));
      } else {
        const fc = document.getElementById('fc');
        const flip = () => { fc.classList.add('flip'); document.getElementById('rate').innerHTML = rateRow(true); $app.querySelectorAll('[data-rate]').forEach((b) => b.addEventListener('click', async () => { if (await send({ result: b.dataset.rate })) draw(); })); };
        fc.addEventListener('click', flip);
        fc.addEventListener('keydown', (e) => { if (e.key === ' ' || e.key === 'Enter') { e.preventDefault(); flip(); } });
      }
      document.getElementById('tStop').onclick = () => finish(false);
    };
    const tick = () => {
      const el = document.getElementById('tClock'); if (!el) { clearInterval(iv); return; }
      const left = t.minutes * 60 - Math.round((Date.now() - started) / 1000);
      el.textContent = (left < 0 ? '+' : '') + mmss(Math.abs(left));
      el.classList.toggle('over', left < 0);
    };
    const mmss = (s) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
    const finish = async (all) => {
      if (!all && !confirm(`Test beenden? ${t.total - t.answered} Fragen bleiben unbeantwortet und zählen nicht.`)) return;
      clearInterval(iv);
      try {
        const r = await post('nw_test_finish', { id: t.id, used_min: Math.max(1, Math.round((Date.now() - started) / 60000)) });
        try { localStorage.removeItem(key); } catch (e) { /* privat */ }
        drawResult(r);
      } catch (e) { toast(e.message, 6000); }
    };
    draw();
  }

  function drawResult(t) {
    const r = t.result || { n: 0 };
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">${esc(TEST_NAME[t.type] || 'Test')} · ${esc(fmtDay(t.day, { weekday: 'short', day: 'numeric', month: 'long' }))}</div><h1>Ergebnis<span class="accent">.</span></h1></div></header>
      <section class="card fade-in"><div class="nw-score">${ampDot(r.ampel || 'grau')}<b class="num">${r.pct ?? '–'}${r.pct !== null && r.pct !== undefined ? ' %' : ''}</b><span class="small secondary">${esc(AMP[r.ampel] || '')}</span></div>
        <div class="nw-stats"><div><b class="num">${r.richtig || 0}</b><span>richtig</span></div><div><b class="num">${r.unsicher || 0}</b><span>richtig, aber unsicher</span></div><div><b class="num">${r.falsch || 0}</b><span>falsch</span></div><div><b class="num">${r.skipped || 0}</b><span>nicht beantwortet</span></div></div>
        <p class="small muted" style="margin:10px 0 0">Wertung: richtig = 1, unsicher = 0,5. Ab 85 % grün, ab 60 % gelb, darunter rot. Nur deine eigenen Karten und Übungsfragen – keine Aussage über TMS-Prozentränge.</p></section>
      ${(r.units || []).length ? `<section class="card fade-in"><div class="card-title" style="margin-bottom:8px">${ico('chart', 'sm')}Je Unterkapitel</div>
        ${r.units.map((u) => `<a class="nw-row" href="#/lernen/nw/unit/${u.id}">${ampDot(u.ampel)}<span class="grow">${esc(u.title)}<br><span class="small muted">S. ${u.page_from}–${u.page_to} · ${u.richtig} richtig, ${u.unsicher} unsicher, ${u.falsch} falsch</span></span><span class="num">${u.pct} %</span></a>`).join('')}</section>` : ''}
      ${(r.repair || []).length ? `<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('refresh', 'sm')}Reparaturliste</div>
        <p class="small secondary" style="margin:0 0 6px">Diese Unterkapitel noch einmal durchgehen; ihre Karten kommen in den nächsten Tagen bevorzugt.</p>
        <ul class="small">${r.repair.map((u) => `<li>${esc(u.title)} (S. ${u.page_from}–${u.page_to})</li>`).join('')}</ul></section>` : ''}
      ${(r.wrong || []).length ? `<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('x', 'sm')}Falsch beantwortet</div>
        <ul class="small">${r.wrong.map((w) => `<li>${esc(w.text)} <span class="muted">· ${esc(w.unit || '')}</span></li>`).join('')}</ul></section>` : ''}
      <div class="row" style="gap:8px;margin-top:10px"><a class="btn ghost grow" href="#/lernen/nw/wissen">${ico('chart', 'sm')}Wissenskarte</a><a class="btn primary grow" href="#/lernen">Fertig</a></div>`;
  }

  // ------------------------------------------------------------------ Wissenskarte
  async function renderMap() {
    $app.innerHTML = topbar() + nav('#/lernen') + '<div class="skeleton" style="height:240px"></div>';
    const d = await api('nw_map');
    const c = d.counts;
    const bySub = {};
    d.units.forEach((u) => { (bySub[u.subject] = bySub[u.subject] || []).push(u); });
    $app.innerHTML = `${topbar()}${nav('#/lernen')}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">Lernphase Naturwissenschaft</div><h1>Wissenskarte<span class="accent">.</span></h1></div></header>
      <section class="card fade-in"><div class="nw-stats">
        <div><b class="num">${c.gruen}</b><span>${ampDot('gruen')} grün (ab ${d.thresholds[0]} %)</span></div><div><b class="num">${c.gelb}</b><span>${ampDot('gelb')} gelb (ab ${d.thresholds[1]} %)</span></div>
        <div><b class="num">${c.rot}</b><span>${ampDot('rot')} rot</span></div><div><b class="num">${d.unsure_total}</b><span>richtig, aber unsicher</span></div></div>
        <p class="small muted" style="margin:10px 0 0">Grundlage: die letzten 12 Antworten je Unterkapitel. „Unsicher“ wird getrennt gezählt und halb gewertet.${c.grau ? ` ${c.grau} gelernte Unterkapitel sind noch ohne Abfrage.` : ''}</p></section>
      ${d.repair.length ? `<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('refresh', 'sm')}Reparaturliste</div>
        ${d.repair.map((u) => `<a class="nw-row" href="#/lernen/nw/unit/${u.id}">${ampDot('rot')}<span class="grow">${esc(u.title)}<br><span class="small muted">${esc(u.subject)} · S. ${u.page_from}–${u.page_to} · Relevanz ${esc(REL[u.relevance] || '?')}</span></span><span class="num">${u.pct} %</span></a>`).join('')}</section>` : ''}
      ${Object.keys(bySub).map((s) => `<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${esc(s)}</div>
        ${bySub[s].map((u) => `<a class="nw-row" href="#/lernen/nw/unit/${u.id}">${ampDot(u.ampel)}<span class="grow">${esc(u.title)}<br><span class="small muted">Kap. ${esc(u.chapter)} · ${u.n ? `${u.richtig} richtig, ${u.unsicher} unsicher, ${u.falsch} falsch` : 'noch nicht abgefragt'}</span></span><span class="num">${u.pct !== null ? u.pct + ' %' : '–'}</span></a>`).join('')}</section>`).join('') || '<section class="card"><p class="small muted" style="margin:0">Noch nichts gelernt oder abgefragt.</p></section>'}
      ${d.tests.length ? `<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('clock', 'sm')}Letzte Tests</div>
        ${d.tests.map((x) => `<a class="nw-row" href="#/lernen/nw/test/t/${x.id}"><span class="grow">${esc(TEST_NAME[x.type] || x.type)}</span><span class="small secondary">${esc(fmtDay(x.day))}</span></a>`).join('')}</section>` : ''}
      <a class="btn ghost block" href="#/lernen/nw/test/frei">${ico('target', 'sm')}Kurztest mit 10 Fragen</a>`;
  }

  // ------------------------------------------------------------------ Genauigkeitstest (Korpus)
  function korpusCard(last) {
    const row = (c) => `<li class="${c.ok ? '' : 'nw-bad'}">${c.ok ? 'OK' : 'FEHLT'} – ${esc(c.name)}${c.detail !== undefined && c.detail !== '' ? ` <span class="muted">(${esc(typeof c.detail === 'string' ? c.detail : JSON.stringify(c.detail))})</span>` : ''}</li>`;
    return `<section class="card" id="korpusCard"><div class="card-title" style="margin-bottom:6px">${ico('shield', 'sm')}Genauigkeitstest der Foto-Analyse</div>
      <p class="small secondary" style="margin:0 0 8px">Schickt zwei echte Testfotos (Bio-Buch S. 10 und 11) durch die komplette Analyse und vergleicht mit den bekannten richtigen Antworten (Seitenzahl, 3 Lernziele wörtlich, Operatoren, Relevanz, mindestens 3 Karten je Lernziel). Danach wird alles zurückgesetzt. Kostet etwa 5 Gemini-Anfragen.</p>
      ${last ? `<p class="small" style="margin:0 0 4px"><b>Letzter Lauf ${esc(last.at || '')}: ${last.passed} von ${last.total} bestanden</b>${last.endpoint_test ? ' <span class="muted">(Test-Schnittstelle, nicht das echte Gemini)</span>' : ''}</p><ul class="small" style="margin:0 0 8px">${(last.checks || []).map(row).join('')}</ul>` : ''}
      <button class="btn ghost" id="korpusRun">${ico('refresh', 'sm')}Test jetzt laufen lassen</button></section>`;
  }
  function bindKorpus() {
    const b = document.getElementById('korpusRun'); if (!b) return;
    b.onclick = async () => {
      if (!confirm('Den Genauigkeitstest jetzt laufen lassen? Er braucht etwa 5 Gemini-Anfragen vom Tageslimit.')) return;
      const stop = spin(b, 'Läuft – bis zu 2 Minuten …');
      try { const r = await post('nw_korpus', { live: true }); document.getElementById('korpusCard').outerHTML = korpusCard(r); bindKorpus(); toast(`${r.passed} von ${r.total} bestanden`); } catch (e) { toast(e.message, 7000); stop(); }
    };
  }

  D.learnNw = render;
})();
