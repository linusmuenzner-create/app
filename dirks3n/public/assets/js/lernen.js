/* dirks3n – Lernen (TMSnat): Dashboard, Lerneinheiten mit Timer, Import aus dem Claude-Chat,
 * Wochenplan, Stoff-Prüfansicht, Stärken/Schwächen, Einstellungen, Fehler-Log, Abzeichen.
 * Karteikarten/Tests stehen in karten.js, die Statistik in lernstat.js.
 */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, api, post, ico, topbar, dayLabel, today, addDays, toast, spin, sheet, closeSheet, subnav, mmss } = D;

  const NAV = [['#/lernen', 'Heute'], ['#/lernen/nw/plan', 'Plan'], ['#/lernen/woche', 'Woche'], ['#/lernen/karten', 'Karten'], ['#/lernen/statistik', 'Statistik'], ['#/lernen/ergebnis', 'Stärken'], ['#/lernen/stoff', 'Stoff'], ['#/lernen/wissen', 'Wissen'], ['#/lernen/einstellungen', 'Einstellungen']];
  D.LEARN_NAV = NAV;
  const nav = (active) => subnav(D.LEARN_NAV || NAV, active);
  const daysUntil = (day) => Math.max(0, Math.round((new Date(day + 'T12:00:00') - new Date(today() + 'T12:00:00')) / 86400000));
  const AMPEL = { gruen: 'grün', gelb: 'gelb', rot: 'rot' };
  const KIND_ICON = { lesen: 'book', hinweise: 'info', einleitung: 'spark', simulation: 'timer', generalprobe: 'flag', fl_ein: 'clock', fl_wieder: 'timer', karten: 'list', leicht: 'list',
    wiederholen: 'refresh', natfragen: 'target', zwischentest: 'flag', boss: 'trophy', pause: 'pause', strategie: 'spark',
    nw_lernen: 'book', nw_test: 'timer', nw_reserve: 'refresh', nw_sonntag: 'flag', nw_final: 'flag', nw_untertest: 'target', nw_reparatur: 'refresh', nw_puffer: 'shield', nw_wdh: 'refresh', nw_probe: 'flag' };
  const fcls = (s) => (s.book ? 'f-' + s.book : s.subtest ? 'f-' + s.subtest : '');
  D.fcls = fcls;

  /** XP/Level/Abzeichen nach einer Aktion anzeigen */
  function celebrate(r) {
    if (!r) return;
    const xp = (r.xp || []).reduce((a, x) => a + (x && x.xp ? x.xp : 0), 0);
    const g = r.game;
    if (g && g.level_up) { D.milestone && D.milestone(document.querySelector('.page-h, .card')); toast(`Level ${g.level} erreicht – stark!`, 4500); }
    else if (g && g.new_badges && g.new_badges.length) { D.milestone && D.milestone(document.querySelector('.page-h, .card')); toast(`Neues Abzeichen: ${g.new_badges.map((b) => b.name).join(', ')}`, 4500); }
    else if (xp) toast(`+${xp} XP`);
  }
  D.celebrate = celebrate;

  function sessRow(s, showDay = false) {
    const st = s.status === 'erledigt' ? 'done' : s.status === 'verpasst' ? 'missed' : '';
    const badge = s.status === 'erledigt' ? ico('check', 'sm ok') : s.status === 'verpasst' ? '<span class="tag">verschoben</span>' : s.needs_import ? '<span class="tag">Import offen</span>' : (s.fix ? ico('lock', 'sm') : '');
    return `<a class="sess ${fcls(s)} ${st}" href="#/lernen/einheit/${s.id}"><span class="t">${showDay ? esc(dayLabel(s.day, { weekday: 'short' })) + '<br>' : ''}${esc(s.time || '')}</span>
      <span class="grow"><span class="ttl">${esc(s.title)}</span><div class="sub">${ico(KIND_ICON[s.kind] || 'book', 'sm')} ${esc(s.kind_name)} · ${s.minutes} min${s.status === 'erledigt' && s.result && s.result.total ? ` · ${s.result.correct}/${s.result.total}` : ''}</div></span><span class="st">${badge}</span></a>`;
  }
  D.sessRow = sessRow;

  function ring(pct, size = 76) {
    const r = 32; const c = 2 * Math.PI * r; const off = c * (1 - Math.max(0, Math.min(1, pct)));
    return `<svg class="l-ring" viewBox="0 0 76 76" style="width:${size}px;height:${size}px"><circle class="t" cx="38" cy="38" r="${r}"/><circle class="v" cx="38" cy="38" r="${r}" stroke-dasharray="${c.toFixed(1)}" stroke-dashoffset="${off.toFixed(1)}"/></svg>`;
  }

  // ------------------------------------------------------------------ Dashboard
  async function renderLearn(args) {
    const sub = args[0];
    if (sub === 'fehler') return renderMistakes();
    if (sub === 'einheit') return renderSession(Number(args[1]));
    if (sub === 'woche') return renderWeek();
    if (sub === 'stoff') return renderStoff();
    if (sub === 'ergebnis') return renderScore();
    if (sub === 'einstellungen') return renderSettings();
    if (sub === 'abzeichen') return renderBadges();
    if (sub === 'karten' || sub === 'test' || sub === 'fragen') return D.learnCards(args);
    if (sub === 'statistik') return D.learnStats(args);
    if (sub === 'wissen') return D.learnKnowledge(args);
    if (sub === 'foto') return D.learnPhoto(args);
    if (sub === 'nw') return D.learnNw(args);
    $app.innerHTML = topbar() + nav('#/lernen') + '<div class="skeleton" style="height:150px"></div><div class="skeleton"></div>';
    const d = await api('tms_home');
    if (d.nw && d.nw.enabled) return D.learnNw(args); // Update 11: Lernphase Naturwissenschaft
    const p = d.profile; const g = d.game;
    const started = today() >= p.plan_start;
    const weekPct = d.week.planned_min ? d.week.done_min / d.week.planned_min : 0;
    let preview = '';
    if (!started) {
      const w = await api('tms_week', { params: { week: p.plan_start } }).catch(() => null);
      const first = w ? w.sessions.filter((s) => s.day === p.plan_start) : [];
      preview = `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('calendar', 'sm')}Dein erster Lerntag</div><span class="tag">${esc(dayLabel(p.plan_start, { weekday: 'short', day: 'numeric', month: 'short' }))}</span></div>
        <p class="small secondary" style="margin:0 0 10px">Der Plan startet in ${daysUntil(p.plan_start)} Tag${daysUntil(p.plan_start) === 1 ? '' : 'en'}. So sieht der erste Tag aus:</p>
        ${first.length ? first.map((s) => sessRow(s)).join('') : '<p class="small muted">Noch nichts geplant.</p>'}
        <a class="btn ghost block" href="#/lernen/woche">${ico('calendar', 'sm')}Ganze Woche ansehen</a></section>`;
    }
    const tr = d.on_track;
    $app.innerHTML = `${topbar()}${nav('#/lernen')}
      <header class="header fade-in"><div><div class="eyebrow">TMSnat · ${esc(dayLabel(p.test_date, { day: 'numeric', month: 'long', year: 'numeric' }))} · Phase ${esc(d.phase)}</div><h1>Lernen<span class="accent">.</span></h1></div></header>
      <section class="l-hero fade-in"><div class="l-hero-top">${ring(weekPct)}
        <div class="grow"><div class="big">${daysUntil(p.test_date)}</div><div class="lbl">Tage bis zum Test</div>
          <div class="small" style="margin-top:6px"><b>Level ${g.level}</b> · ${g.xp} XP</div><div class="l-xpbar"><i style="width:${Math.round(((g.xp - g.level_from) / Math.max(1, g.level_to - g.level_from)) * 100)}%"></i></div></div></div>
        <div class="l-stats"><div class="l-stat"><b>${g.streak.days}</b><span>Tage am Stück${g.streak.joker_used_this_week ? ' (Joker genutzt)' : ''}</span></div>
          <div class="l-stat"><b>${Math.round(d.week.done_min / 60 * 10) / 10} h</b><span>von ${Math.round(d.week.planned_min / 60 * 10) / 10} h diese Woche</span></div>
          <div class="l-stat"><b>${g.today_xp}</b><span>XP heute</span></div></div></section>
      ${d.kb && d.kb.stale ? `<a class="warn" href="#/lernen/wissen/update">${ico('warn', 'sm')}<span>${esc(d.kb.warning)}</span></a>` : ''}
      ${ptCard(d.pt)}
      <div class="ampel-card ${esc(tr.status)} fade-in"><span class="ampel ${esc(tr.status)}" style="margin-top:5px"></span><div class="grow"><b>Auf Kurs zu deinem Ziel?</b><div class="small">${esc(tr.text)}</div>
        <div class="small secondary" style="margin-top:4px">Gelesen ${tr.read} von ${tr.pages} Seiten (${tr.is_pct} %, Soll ${tr.should_pct} %) · Prognose ${tr.forecast.points} von 156 (Ziel ${tr.forecast.target}) – Schätzung, kein echter Prozentrang</div></div></div>
      ${d.open_imports ? `<div class="warn">${ico('upload', 'sm')}<span>${d.open_imports} gelesene Einheit${d.open_imports === 1 ? '' : 'en'} ohne Fragen/Karten. Tippe die Einheit an und importiere die Antwort aus deinem Claude-Chat.</span></div>` : ''}
      ${preview}
      ${started || d.today.length ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('book', 'sm')}Heute</div><span class="tag">${d.today.reduce((a, s) => a + (s.kind === 'pause' ? 0 : s.minutes), 0)} min</span></div>
        ${d.today.length ? d.today.map((s) => sessRow(s)).join('') : '<p class="small muted" style="margin:0">Heute ist nichts geplant – genieß die Pause.</p>'}</section>` : ''}
      ${d.tomorrow.length ? `<section class="card fade-in"><div class="card-title" style="margin-bottom:8px">${ico('calendar', 'sm')}Morgen</div>${d.tomorrow.map((s) => sessRow(s)).join('')}</section>` : ''}
      ${(d.backlog || []).length ? `<section class="card fade-in warn-card"><div class="card-head"><div class="card-title">${ico('warn', 'sm')}Rückstand – du entscheidest</div><span class="tag">${d.backlog.length}</span></div>
        <p class="small secondary" style="margin:0 0 8px">Für diese Einheiten war an ihrem Tag kein Platz (z. B. neuer Pflichttermin). Sie werden nicht still auf andere Tage gepackt.</p>
        ${d.backlog.slice(0, 3).map((s) => `<div class="small"><b>${esc(s.title)}</b> · ${s.minutes} min · ${esc(dayLabel(s.day, { weekday: 'short', day: 'numeric', month: 'numeric' }))}</div>`).join('')}
        <button class="btn block" id="lBack" style="margin-top:10px">Vorschläge ansehen</button></section>` : ''}
      ${movesCard(d.moves, d.conflicts)}
      <section class="card fade-in"><div class="card-head"><div class="card-title">${ico('list', 'sm')}Karteikarten & Fragen</div><span class="tag">${d.cards.due} fällig</span></div>
        <div class="row" style="gap:8px"><a class="btn primary" href="#/lernen/karten/lernen?due=1">${ico('play', 'sm')}Fällige lernen</a><a class="btn ghost" href="#/lernen/karten">Alle Modi</a></div>
        <p class="small muted" style="margin:8px 0 0">${d.cards.cards} Karten · ${d.cards.questions} Fragen · ${d.cards.learned} sicher gelernt</p></section>
      <section class="card fade-in"><div class="card-head"><div class="card-title">${ico('chart', 'sm')}Fortschritt Nat-Bücher</div><a class="small" href="#/lernen/stoff">Stoff</a></div>
        <div class="book-prog">${d.progress.map((b) => `<div class="f-${esc(b.book)}"><div class="row1"><b>${esc(b.name)}</b><span class="secondary">${b.read} / ${b.pages} S.</span></div><div class="bar"><i style="width:${b.pages ? Math.round(b.read / b.pages * 100) : 0}%"></i></div></div>`).join('')}</div></section>
      ${d.top.length && d.placement_done ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('target', 'sm')}Größter Lernbedarf</div><a class="small" href="#/lernen/ergebnis">Alle</a></div>
        <ul class="list">${d.top.map((t, i) => `<li><span class="nr" style="width:18px;font-weight:700">${i + 1}</span><span class="ampel ${esc(t.ampel)}"></span><span class="grow">${esc(t.label)}${t.unsure ? ' <span class="small muted">(unsicher)</span>' : ''}</span></li>`).join('')}</ul></section>` : ''}
      <div class="row" style="gap:8px;flex-wrap:wrap">
        <a class="btn ghost" href="#/lernen/abzeichen">${ico('medal', 'sm')}Abzeichen (${g.badges.length}/${g.badges_all.length})</a>
        ${d.mistakes ? `<a class="btn ghost" href="#/lernen/fehler">${ico('warn', 'sm')}Fehler-Log (${d.mistakes})</a>` : ''}
        <a class="btn ghost" href="#/lernen/foto">${ico('camera', 'sm')}Foto-Analyse</a>
        <a class="btn ghost" href="#/wochenplanung">${ico('calendar', 'sm')}Sonntags-Planung</a></div>`;
    bindMoves();
    const lb = document.getElementById('lBack');
    if (lb) lb.onclick = () => D.plannerSheet && D.plannerSheet(null, () => renderLearn([]));
    if (g.level_up || (g.new_badges && g.new_badges.length)) celebrate({ game: g });
    if (d.regenerated && d.regenerated.reason && d.regenerated.reason !== 'Täglicher Abgleich') toast('Plan aktualisiert: ' + d.regenerated.reason, 4000);
    D.state.onRefresh = () => renderLearn([]);
  }

  function movesCard(moves, conflicts) {
    if (!moves.length && !conflicts.length) return '';
    const where = (x) => (x ? `${dayLabel(x.day, { weekday: 'short', day: 'numeric', month: 'numeric' })}${x.time ? ' ' + x.time : ''}` : '–');
    return `<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('swap', 'sm')}Automatisch verschoben</div>
      ${moves.map((m) => `<div class="move-row"><span class="ampel" style="background:var(${m.type === 'training' ? '--c-train' : '--c-learn'})"></span><span class="grow"><b>${esc(m.title)}</b><div class="small secondary">${esc(where(m.from))} → ${esc(where(m.to))} · ${esc(m.reason)}</div></span>
        <button class="btn sm ghost" data-undo="${m.id}">${ico('undo', 'sm')}Zurück</button></div>`).join('')}
      ${conflicts.length ? `<div class="card-title" style="margin:12px 0 6px">${ico('warn', 'sm')}Konflikte</div>${conflicts.map((c) => `<div class="move-row"><span class="grow"><b>${esc(c.title)}</b><div class="small secondary">${esc(dayLabel(c.day, { weekday: 'short', day: 'numeric', month: 'numeric' }))} · ${esc(c.reason || '')}</div></span></div>`).join('')}
        <p class="small muted" style="margin:6px 0 0">Konflikte löst du, indem du einen Termin verschiebst, mehr Lernzeit einträgst (Einstellungen) oder die Prioritäten änderst.</p>` : ''}</section>`;
  }
  function bindMoves(after) {
    $app.querySelectorAll('[data-undo]').forEach((b) => b.addEventListener('click', async () => {
      const done = spin(b, '');
      try { await post('tms_move_undo', { id: Number(b.dataset.undo) }); toast('Rückgängig gemacht'); (after || (() => renderLearn([])))(); } catch (e) { toast(e.message, 6000); done(); }
    }));
  }

  function ptCard(pt) {
    if (!pt || !pt.available || (pt.done_id && today() > '2026-12-31')) return '';
    if (pt.open_id) return `<a class="card fade-in pt-card hero" href="#/einstufung"><div class="card-title">${ico('play', 'sm')}Einstufungstest läuft</div><p style="margin:6px 0 0">Weitermachen – die Zeit läuft.</p></a>`;
    if (pt.done_id) return `<a class="card fade-in pt-card done" href="#/einstufung/ergebnis/${pt.done_id}"><div class="card-head"><div class="card-title">${ico('chart', 'sm')}Einstufungstest</div><span class="tag">${pt.done_pct} %</span></div><p class="small" style="margin:4px 0 0">Ergebnis und Lösungswege ansehen</p></a>`;
    return `<a class="card fade-in hero pt-card" href="#/einstufung"><div class="card-title">${ico('flag', 'sm')}Einstufungstest (90 min)</div>
      <p style="margin:6px 0 10px">Misst, wo du startest. Danach richtet sich der Plan nach deinen Schwächen.</p><span class="btn primary">${ico('play', 'sm')}Zum Test</span></a>`;
  }

  // ------------------------------------------------------------------ Eine Lerneinheit
  const TIMER_KEY = (id) => 'd3-tms-timer-' + id;
  const getTimer = (id) => { try { return JSON.parse(localStorage.getItem(TIMER_KEY(id)) || 'null'); } catch (e) { return null; } };
  const setTimer = (id, v) => { try { if (v) localStorage.setItem(TIMER_KEY(id), JSON.stringify(v)); else localStorage.removeItem(TIMER_KEY(id)); } catch (e) { /* privat */ } };

  /** Update 10: konkreter Block – Wichtigkeit, Merkpunkte, Zielzeit, Strategie, Herkunft (ORIGINAL/NACHBAU/EIGENE ÜBUNG) */
  function blockExtra(s) {
    const r = s.ref || {};
    const out = [];
    if (s.kind === 'nw_lernen') {
      out.push(`<div class="small"><b>Kapitel:</b> ${esc(r.chapter || '')} · <b>Relevanz:</b> ${r.relevance ? { 3: 'hoch', 2: 'mittel', 1: 'niedrig' }[r.relevance] : 'noch unbekannt'}</div>`);
      out.push(`<div class="small"><b>Umfang:</b> ${r.pages} Seiten, geschätzt ${r.est} min${r.part_of > 1 ? ` (Teil ${r.part_no} von ${r.part_of})` : ''}</div>`);
      return `<div class="block-extra">${out.join('')}</div>`;
    }
    if (r.label) out.push(`<div><span class="lbl-orig">${esc(r.label)}</span> <span class="small muted">${esc(r.label_text || '')}</span></div>`);
    if (r.importance) out.push(`<div class="small"><b>Wichtigkeit für den TMS:</b> ${r.importance} von 5. ${esc(r.why || '')}</div>`);
    if (r.pages) out.push(`<div class="small"><b>Zielzeit:</b> ${r.pages} Seiten in ${s.minutes} min (etwa ${String(r.min_per_page).replace('.', ',')} min pro Seite)</div>`);
    if ((r.focus || []).length) out.push(`<div class="small"><b>Darauf achten (Wissensbasis):</b><ul>${r.focus.map((x) => `<li>${esc(x)}</li>`).join('')}</ul></div>`);
    if (r.tasks && typeof r.tasks === 'string') out.push(`<div class="small"><b>Aufgabe:</b> ${esc(r.tasks)}</div>`);
    if (r.strategy) out.push(`<div class="small"><b>Strategie: ${esc(r.strategy.title)}</b><br>${esc(r.strategy.text)}${(r.strategy.steps || []).length ? `<ol>${r.strategy.steps.map((x) => `<li>${esc(x)}</li>`).join('')}</ol>` : ''}<span class="muted">Quelle: ${esc((r.strategy.sources || []).join(', '))} · ${esc({ erfahrung: 'Erfahrungswert', studie: 'Studie', offiziell: 'offiziell' }[r.strategy.evidence] || '')}</span></div>`);
    if (r.mini) out.push(`<div class="small"><b>Mini-Übung:</b> ${esc(r.mini)}</div>`);
    if (r.strategy_hint) out.push(`<div class="small"><b>Strategie dabei:</b> ${esc(r.strategy_hint)}</div>`);
    if (s.kind === 'strategie') {
      if ((r.steps || []).length) out.push(`<div class="small"><b>Schritte:</b><ol>${r.steps.map((x) => `<li>${esc(x)}</li>`).join('')}</ol></div>`);
      if ((r.material || []).length) out.push(`<div class="small"><b>Material:</b> ${esc(r.material.join(', '))}</div>`);
      if ((r.sources || []).length) out.push(`<div class="small muted">Quelle der Übungsform: ${esc(r.sources.join(', '))}</div>`);
    }
    return out.length ? `<div class="block-extra">${out.join('')}</div>` : '';
  }

  async function renderSession(id) {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const { session: s } = await api('tms_session', { params: { id } });
    const isTimed = ['simulation', 'fl_ein', 'fl_wieder', 'generalprobe'].includes(s.kind);
    const limit = isTimed ? Number((s.ref && s.ref.limit) || s.minutes) : s.minutes;
    const open = s.status === 'geplant';
    const nwTest = ['nw_test', 'nw_sonntag', 'nw_final'].includes(s.kind);
    const probe = s.kind === 'nw_probe';
    const t = getTimer(id);
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">${esc(dayLabel(s.day, { weekday: 'long', day: 'numeric', month: 'long' }))}${s.time ? ' · ' + esc(s.time) : ''} · ${s.minutes} min</div><h1 style="font-size:26px">${esc(s.title)}</h1></div></header>
      <section class="card ${fcls(s)}" style="border-left:4px solid var(--fc, var(--c-learn))"><div class="card-head"><div class="card-title">${ico(KIND_ICON[s.kind] || 'book', 'sm')}${esc(s.kind_name)}</div><span class="tag">${s.status === 'erledigt' ? 'erledigt' : s.status === 'verpasst' ? 'verschoben' : 'geplant'}</span></div>
        <p style="margin:0">${esc(s.detail)}</p>
        ${s.unit && s.unit.est_end ? `<p class="small" style="color:var(--warning);margin:8px 0 0">Das Ende dieses Abschnitts ist geschätzt. Wenn es anders ist: in „Stoff“ korrigieren.</p>` : ''}
        ${blockExtra(s)}</section>
      ${s.kind === 'nw_probe' ? `<a class="btn ${open ? 'primary' : 'ghost'} block" href="#/lernen/probe/${s.id}" style="margin:10px 0">${ico('flag', 'sm')}${open ? 'Probetest starten' : 'Probetest und Auswertung ansehen'}</a><p class="small muted" style="margin:0 0 10px">Feste Zeit je Untertest. Auswertung danach: Schätzung, keine Garantie.</p>` : ''}
      ${nwTest ? `<a class="btn ${open ? 'primary' : 'ghost'} block" href="#/lernen/nw/test/${s.id}" style="margin:10px 0">${ico('timer', 'sm')}${open ? 'Test starten' : 'Test und Ergebnis ansehen'}</a>
        <p class="small muted" style="margin:0 0 10px">${s.kind === 'nw_test' ? 'Mischung: 40 % Stoff von heute, 40 % fällige Karten, 20 % Schwachstellen.' : `Etwa ${Math.max(3, Math.floor(s.minutes / 1.5))} Fragen (1,5 min je Frage). Rote Unterkapitel sind immer dabei.`} Der Termin wird beim Beenden automatisch abgehakt.</p>` : ''}
      ${open && !nwTest && !probe ? `<section class="card" id="timerCard"><div class="card-title">${ico('timer', 'sm')}${isTimed ? `Timer – echtes Zeitlimit ${limit} min` : 'Lernzeit'}</div>
        <div class="timer-big" id="tm">${isTimed ? mmss(limit * 60) : '0:00'}</div>
        <div class="row" style="gap:8px"><button class="btn primary grow" id="tmStart">${ico('play', 'sm')}${t ? 'Läuft' : 'Start'}</button><button class="btn ghost" id="tmReset">${ico('refresh', 'sm')}</button></div></section>` : ''}
      <div id="doneArea"></div>
      ${s.status === 'erledigt' ? resultCard(s) : ''}
      <div id="importArea"></div>
      ${s.kind === 'nw_lernen' && s.ref && s.ref.unit_id ? `<a class="btn ghost block" href="#/lernen/nw/upload/${s.ref.unit_id}/${s.ref.page_from}-${s.ref.page_to}" style="margin-top:10px">${ico('camera', 'sm')}Seiten fotografieren und hochladen</a>` : ''}
      ${['lesen', 'simulation', 'generalprobe', 'hinweise', 'einleitung'].includes(s.kind) ? `<a class="btn ghost block" href="#/lernen/foto/neu/${s.id}" style="margin-top:10px">${ico('camera', 'sm')}${s.book && ['bio', 'chemie', 'physik', 'mathe'].includes(s.book) ? 'Foto der Seite auswerten (Lernfragen)' : 'Foto der Lösungen auswerten (Fehler)'}</a>` : ''}
      ${open ? `<div class="row" style="gap:8px;margin-top:10px"><button class="btn ghost grow" id="mvBtn">${ico('calendar', 'sm')}Verschieben</button><button class="btn ghost grow" id="skipBtn">${ico('skip', 'sm')}Heute nicht</button></div>` : ''}`;

    // Timer
    let iv = null;
    const tmEl = document.getElementById('tm');
    const tick = () => {
      const tt = getTimer(id); if (!tmEl) return;
      const el = tt ? (Date.now() - tt.start) / 1000 : 0;
      if (isTimed) { const left = limit * 60 - el; tmEl.textContent = (left < 0 ? '+' : '') + mmss(Math.abs(left)); tmEl.classList.toggle('over', left < 0);
        if (left < 0 && tt && !tt.buzzed) { tt.buzzed = true; setTimer(id, tt); try { navigator.vibrate && navigator.vibrate([300, 150, 300]); } catch (e) { /* egal */ } toast('Zeit ist um – Stift weg!', 5000); } }
      else tmEl.textContent = mmss(el);
    };
    if (tmEl) {
      tick(); if (t) { iv = setInterval(tick, 500); D.keepAwake(true); }
      document.getElementById('tmStart').onclick = async () => {
        if (getTimer(id)) return;
        setTimer(id, { start: Date.now() }); iv = setInterval(tick, 500); D.keepAwake(true);
        document.getElementById('tmStart').innerHTML = ico('play', 'sm') + 'Läuft';
        post('tms_session_start', { id }).catch(() => {});
      };
      document.getElementById('tmReset').onclick = () => { if (!confirm('Timer zurücksetzen?')) return; setTimer(id, null); clearInterval(iv); D.keepAwake(false); renderSession(id); };
    }
    D.onLeave(() => { clearInterval(iv); D.keepAwake(false); });

    if (open) renderDoneForm(s, isTimed);
    if (s.kind === 'lesen' && s.status === 'erledigt') renderImport(s);

    const mv = document.getElementById('mvBtn');
    if (mv) mv.onclick = () => sheet(`<h2>Einheit verschieben</h2><p class="small secondary">Wenn du selbst verschiebst, bleibt die Einheit dort fest. Der Rest des Plans passt sich an.</p>
      <form id="mvf"><div class="row"><label class="field"><span>Tag</span><input type="date" name="day" value="${s.day < today() ? today() : s.day}" min="${today()}" required></label><label class="field"><span>Uhrzeit</span><input type="time" name="time" value="${esc(s.time || '')}"></label></div>
      <button class="btn primary block">Verschieben</button></form>`, (el) => el.querySelector('#mvf').addEventListener('submit', async (e) => {
      e.preventDefault(); const fd = new FormData(e.target); const b = e.target.querySelector('button'); const done = spin(b, 'Plane …');
      try { await post('tms_session_move', { id, day: fd.get('day'), time: fd.get('time') }); closeSheet(); toast('Verschoben'); renderSession(id); } catch (ex) { toast(ex.message, 6000); done(); }
    }));
    const sk = document.getElementById('skipBtn');
    if (sk) sk.onclick = async () => {
      if (!confirm('Heute nicht? Die Einheit kommt zurück in die Warteschlange und der Plan verteilt sie neu.')) return;
      const done = spin(sk, 'Plane neu …');
      try { await post('tms_session_skip', { id }); setTimer(id, null); toast('Neu verteilt'); location.hash = '#/lernen'; } catch (e) { toast(e.message, 6000); done(); }
    };
  }

  function resultCard(s) {
    const r = s.result || {};
    let body = `Erledigt${s.used_min ? ` in ${s.used_min} min` : ''}.`;
    if (r.total) body = `<b>${r.correct} von ${r.total}</b> richtig (${r.pct} %)${r.wrong && r.wrong.length ? ` · falsch: ${r.wrong.join(', ')}` : ''}${r.hardest ? ` · schwierigster Text: ${esc(r.hardest)}` : ''}`;
    else if (r.pages) body = `Gelesen bis S. ${r.read_to} (${r.pages} Seiten)${s.used_min ? ` in ${s.used_min} min` : ''}.`;
    else if (r.n) body = `<b>${r.correct} von ${r.n}</b> richtig (${r.pct} %).`;
    return `<section class="card"><div class="card-title">${ico('check', 'sm')}Ergebnis</div><p style="margin:6px 0 0">${body}</p></section>`;
  }

  function renderDoneForm(s, isTimed) {
    const area = document.getElementById('doneArea');
    if (['nw_test', 'nw_sonntag', 'nw_final', 'nw_probe'].includes(s.kind)) return;   // wird über den Test selbst abgehakt
    const id = s.id;
    const usedNow = () => { const t = getTimer(id); return t ? Math.max(1, Math.round((Date.now() - t.start) / 60000)) : ''; };
    const finish = async (btn, body) => {
      const done = spin(btn, 'Speichere …');
      try {
        const t = getTimer(id);
        if (t && !body.seconds && isTimed) body.seconds = Math.round((Date.now() - t.start) / 1000);
        const r = await post('tms_session_done', { id, ...body });
        setTimer(id, null); D.keepAwake(false); celebrate(r); renderSession(id);
      } catch (e) { toast(e.message, 7000); done(); }
    };
    if (s.kind === 'lesen' || s.kind === 'nw_lernen') {
      area.innerHTML = `<section class="card"><div class="card-title">${ico('check', 'sm')}Erledigt?</div>
        <form id="df"><div class="row"><label class="field"><span>Gelesen bis Seite</span><input type="number" inputmode="numeric" name="read_to" value="${s.page_to}" min="${s.page_from - 1}" max="${s.page_to}"></label>
        <label class="field"><span>Gebraucht (min)</span><input type="number" inputmode="numeric" name="used_min" value="${usedNow()}" placeholder="${s.minutes}"></label></div>
        <p class="small muted" style="margin:0 0 8px">Nicht ganz geschafft? Einfach die letzte gelesene Seite eintragen – der Rest wird neu eingeplant.</p>
        <button class="btn primary block">${ico('check', 'sm')}Erledigt</button></form></section>`;
      area.querySelector('#df').addEventListener('submit', (e) => { e.preventDefault(); const fd = new FormData(e.target); finish(e.target.querySelector('button'), { read_to: fd.get('read_to'), used_min: fd.get('used_min') }); });
    } else if (['simulation', 'fl_wieder', 'generalprobe'].includes(s.kind)) {
      const total = Number((s.ref && s.ref.tasks) || 20);
      const isTv = s.subtest === 'tv';
      area.innerHTML = `<section class="card"><div class="card-title">${ico('check', 'sm')}Ergebnis eintragen</div>
        <form id="df"><div class="row"><label class="field"><span>Richtig</span><input type="number" inputmode="numeric" name="correct" min="0" max="${total}" required></label>
        <label class="field"><span>von</span><input type="number" inputmode="numeric" name="total" value="${total}" min="1" max="80"></label>
        <label class="field"><span>Zeit (min)</span><input type="number" inputmode="numeric" name="used_min" value="${usedNow()}" placeholder="${(s.ref && s.ref.limit) || s.minutes}"></label></div>
        <div class="small secondary" style="margin:4px 0 6px">Falsche Aufgaben antippen:</div>
        <div class="numgrid" id="ng">${Array.from({ length: total }, (_, i) => `<button type="button" data-n="${i + 1}">${i + 1}</button>`).join('')}</div>
        ${isTv ? `<label class="field" style="margin-top:10px"><span>Schwierigster Text</span><input name="hardest" maxlength="120" placeholder="z. B. Text 3 Nierenfunktion"></label>` : ''}
        <button class="btn primary block" style="margin-top:12px">${ico('check', 'sm')}Speichern</button></form></section>`;
      const wrong = new Set();
      area.querySelectorAll('#ng button').forEach((b) => b.addEventListener('click', () => { const n = Number(b.dataset.n); if (wrong.has(n)) wrong.delete(n); else wrong.add(n); b.classList.toggle('on');
        const c = area.querySelector('[name=correct]'); const tot = Number(area.querySelector('[name=total]').value) || total; c.value = tot - wrong.size; }));
      area.querySelector('#df').addEventListener('submit', (e) => { e.preventDefault(); const fd = new FormData(e.target);
        const t = getTimer(id); const used = fd.get('used_min');
        finish(e.target.querySelector('button'), { correct: fd.get('correct'), total: fd.get('total'), used_min: used, seconds: t ? Math.round((Date.now() - t.start) / 1000) : (used ? Number(used) * 60 : undefined), wrong: [...wrong], hardest: fd.get('hardest') || '' }); });
    } else if (['zwischentest', 'boss', 'natfragen'].includes(s.kind)) {
      const kind = s.kind === 'natfragen' ? 'uebung' : s.kind;
      area.innerHTML = `<section class="card"><button class="btn primary block" id="qz">${ico('play', 'sm')}${s.kind === 'zwischentest' ? 'Zwischentest starten' : s.kind === 'boss' ? 'Boss-Kampf starten' : 'Fragen starten'}</button>
        ${s.kind === 'natfragen' ? `<button class="btn ghost block" id="dn" style="margin-top:8px">${ico('check', 'sm')}Ohne Fragen abhaken</button>` : ''}</section>`;
      area.querySelector('#qz').onclick = async (e) => { const done = spin(e.currentTarget, 'Stelle zusammen …');
        try { const q = await post('tms_quiz_start', { kind, session: s.kind === 'natfragen' ? null : id, n: 20 }); if (s.kind === 'natfragen') sessionStorage.setItem('d3-quiz-session', String(id)); location.hash = '#/lernen/test/' + q.id; } catch (ex) { toast(ex.message, 8000); done(); } };
      const dn = area.querySelector('#dn'); if (dn) dn.onclick = (e) => finish(e.currentTarget, { used_min: usedNow() });
    } else {
      const label = s.kind === 'einleitung' ? 'Strategie gelernt' : s.kind === 'hinweise' ? 'Gelesen' : 'Erledigt';
      const extra = s.kind === 'karten' || s.kind === 'leicht' ? `<a class="btn primary block" href="#/lernen/karten/lernen?due=1" style="margin-bottom:8px">${ico('play', 'sm')}Fällige Karten lernen</a>`
        : s.kind === 'wiederholen' && s.ref && s.ref.chapter ? `<a class="btn primary block" href="#/lernen/karten/lernen?chapter=${encodeURIComponent(s.ref.chapter)}" style="margin-bottom:8px">${ico('play', 'sm')}Karten dieses Kapitels</a>` : '';
      area.innerHTML = `<section class="card">${extra}<button class="btn ${extra ? 'ghost' : 'primary'} block" id="dn">${ico('check', 'sm')}${label}</button></section>`;
      area.querySelector('#dn').onclick = (e) => finish(e.currentTarget, { used_min: usedNow() });
    }
  }

  // ------------------------------------------------------------------ Import aus dem Claude-Chat (Phase 6)
  function renderImport(s) {
    const area = document.getElementById('importArea');
    area.innerHTML = `<section class="card"><div class="card-head"><div class="card-title">${ico('upload', 'sm')}Fragen & Karten aus deinem Claude-Chat</div>${s.import_done ? '<span class="tag">importiert</span>' : ''}</div>
      <ol class="small" style="margin:0 0 10px;padding-left:18px"><li>Prompt kopieren</li><li>In deinem Claude-Chat einfügen und die Fotos der Seiten anhängen</li><li>Die Antwort (JSON) unten einfügen</li></ol>
      <button class="btn ghost block" id="cp">${ico('chat', 'sm')}Analyse-Prompt kopieren</button>
      <div id="pw" hidden><textarea class="prompt-box" id="pt"></textarea><p class="small muted" style="margin:4px 0 0">Du kannst den Text hier noch ändern. Die Vorlage bearbeitest du in den Lern-Einstellungen.</p></div>
      <label class="field" style="margin-top:12px"><span>Antwort aus dem Chat (JSON)</span><textarea id="js" class="prompt-box" placeholder='{"fach": "…", "fragen": [...], "karten": [...]}'></textarea></label>
      <button class="btn primary block" id="pv">${ico('search', 'sm')}Prüfen und Vorschau</button><div id="prev"></div></section>`;
    area.querySelector('#cp').onclick = async (e) => {
      const b = e.currentTarget; const done = spin(b, '');
      try {
        const r = await api('tms_prompt', { params: { session: s.id } });
        const ta = area.querySelector('#pt'); ta.value = r.prompt; area.querySelector('#pw').hidden = false;
        try { await navigator.clipboard.writeText(r.prompt); toast('Prompt kopiert'); } catch (ex) { ta.select(); document.execCommand && document.execCommand('copy'); toast('Prompt markiert – bitte kopieren'); }
      } catch (ex) { toast(ex.message, 6000); }
      done();
      area.querySelector('#pt').addEventListener('input', () => {});
      area.querySelector('#cp').onclick = async () => { const v = area.querySelector('#pt').value; try { await navigator.clipboard.writeText(v); toast('Prompt kopiert'); } catch (ex) { area.querySelector('#pt').select(); toast('Markiert – bitte kopieren'); } };
    };
    area.querySelector('#pv').onclick = async (e) => {
      const text = area.querySelector('#js').value;
      if (!text.trim()) { toast('Bitte zuerst die Antwort einfügen'); return; }
      const done = spin(e.currentTarget, 'Prüfe …');
      try {
        const p = await post('tms_import_preview', { session: s.id, text });
        const prev = area.querySelector('#prev');
        const dups = p.count.dup_q + p.count.dup_c;
        prev.innerHTML = `<div style="margin-top:12px"><b>${p.count.questions} Fragen, ${p.count.cards} Karten</b>${dups ? ` <span class="small" style="color:var(--warning)">(${dups} doppelt)</span>` : ''}
          ${p.errors.length ? `<div class="warn" style="margin-top:6px">${ico('warn', 'sm')}<span>${p.errors.map(esc).join('<br>')}</span></div>` : ''}
          <div id="pvList">${p.questions.map((q) => `<div class="imp-item ${q.dup ? 'dup' : ''}"><span class="tag">${esc(q.typ)}</span> ${esc(q.frage)}${q.dup ? ' <i class="small">(gibt es schon)</i>' : ''}<div class="small secondary">Lösung: ${esc(q.loesung)}</div></div>`).join('')}
          ${p.cards.map((c) => `<div class="imp-item ${c.dup ? 'dup' : ''}"><span class="tag">${esc(c.art)}</span> <b>${esc(c.vorne)}</b> – ${esc(c.hinten)}${c.dup ? ' <i class="small">(gibt es schon)</i>' : ''}</div>`).join('')}</div>
          ${dups ? `<label class="fix-flag" style="margin-top:8px"><input type="checkbox" id="wd"> Doppelte trotzdem importieren</label>` : ''}
          <button class="btn primary block" id="imp" style="margin-top:10px">${ico('check', 'sm')}Importieren</button></div>`;
        D.math(prev);
        prev.querySelector('#imp').onclick = async (ev) => {
          const d2 = spin(ev.currentTarget, 'Speichere …');
          try { const r = await post('tms_import', { session: s.id, text, with_dups: !!(prev.querySelector('#wd') || {}).checked });
            toast(`${r.questions} Fragen und ${r.cards} Karten gespeichert${r.skipped ? `, ${r.skipped} doppelte übersprungen` : ''}`, 5000); celebrate(r); renderSession(s.id);
          } catch (ex) { toast(ex.message, 7000); d2(); }
        };
      } catch (ex) { toast(ex.message, 9000); }
      done();
    };
  }

  // ------------------------------------------------------------------ Wochenplan
  async function renderWeek(week) {
    $app.innerHTML = topbar() + nav('#/lernen/woche') + '<div class="skeleton"></div>';
    const wk = week || D.state.tmsWeek || today();
    const w = await api('tms_week', { params: { week: wk } });
    const days = {};
    for (let i = 0; i < 7; i++) days[addDays(w.monday, i)] = [];
    w.sessions.forEach((s) => { (days[s.day] = days[s.day] || []).push(s); });
    $app.innerHTML = `${topbar()}${nav('#/lernen/woche')}
      <div class="weeknav"><button class="iconbtn" id="wPrev">${ico('prev')}</button><span class="lbl">${esc(dayLabel(w.monday, { day: 'numeric', month: 'short' }))} – ${esc(dayLabel(addDays(w.monday, 6), { day: 'numeric', month: 'short' }))} · Phase ${esc(w.phase)}</span><button class="iconbtn" id="wNext">${ico('next')}</button></div>
      <section class="card"><div class="row" style="justify-content:space-between"><span><b>${Math.round(w.done_min / 6) / 10} h</b> erledigt von <b>${Math.round(w.planned_min / 6) / 10} h</b></span><button class="btn sm ghost" id="regen">${ico('refresh', 'sm')}Neu planen</button></div></section>
      ${Object.entries(days).map(([d, list]) => `<div class="card-title" style="margin:14px 2px 6px">${esc(dayLabel(d, { weekday: 'long', day: 'numeric', month: 'numeric' }))}${d === today() ? ' <span class="tag">heute</span>' : ''}</div>
        ${list.length ? list.map((s) => sessRow(s)).join('') : '<p class="small muted" style="margin:0 2px">frei</p>'}`).join('')}
      ${w.conflicts.length ? movesCard([], w.conflicts) : ''}`;
    document.getElementById('wPrev').onclick = () => { D.state.tmsWeek = addDays(w.monday, -7); renderWeek(D.state.tmsWeek); };
    document.getElementById('wNext').onclick = () => { D.state.tmsWeek = addDays(w.monday, 7); renderWeek(D.state.tmsWeek); };
    document.getElementById('regen').onclick = async (e) => {
      if (!confirm('Alle offenen, nicht festen Einheiten ab heute neu verteilen?')) return;
      const done = spin(e.currentTarget, 'Plane …');
      try { const r = await post('tms_regenerate'); toast(`${r.sessions || 0} Einheiten geplant${r.conflicts ? `, ${r.conflicts} Konflikte` : ''}`); renderWeek(wk); } catch (ex) { toast(ex.message, 7000); done(); }
    };
  }

  // ------------------------------------------------------------------ Stoff-Prüfansicht (Phase 3)
  async function renderStoff() {
    $app.innerHTML = topbar() + nav('#/lernen/stoff') + '<div class="skeleton"></div>';
    const d = await api('tms_stoff');
    const est = d.units.filter((u) => u.est_end);
    const groups = {};
    d.units.forEach((u) => { const g = u.book + '|' + (u.kind === 'abschnitt' || u.kind === 'hinweise' ? u.book : u.subtest); (groups[u.book] = groups[u.book] || []).push(u); });
    const bookName = (b, list) => d.books[b] || (d.subtests[list[0].subtest] ? d.subtests[list[0].subtest][0] : b);
    $app.innerHTML = `${topbar()}${nav('#/lernen/stoff')}
      <header class="header"><div><div class="eyebrow">Prüfansicht</div><h1>Stoff<span class="accent">.</span></h1></div></header>
      <p class="small secondary">Alle Bücher, Kapitel, Abschnitte und Simulationen mit Seiten. Tippe einen Eintrag an, um ihn zu korrigieren. Der Plan passt sich danach an.</p>
      ${est.length ? `<div class="warn">${ico('warn', 'sm')}<span>${est.length} Abschnitt${est.length === 1 ? '' : 'e'} mit <b>geschätztem Ende</b> – bitte im Buch nachsehen und die letzte Seite eintragen: ${est.map((u) => `${esc(u.book_name)} ${esc(u.code)}`).join(', ')}</span></div>` : ''}
      ${Object.entries(groups).map(([b, list]) => {
        let lastCh = null;
        return `<details class="card" ${b === 'bio' ? 'open' : ''}><summary class="card-title ${'f-' + esc(b)}" style="cursor:pointer"><span class="ampel" style="background:var(--fc, var(--c-learn))"></span> ${esc(bookName(b, list))} <span class="small muted" style="margin-left:auto">${list.length}</span></summary>
          ${list.map((u) => { const head = u.chapter && u.chapter !== lastCh ? `<div class="small" style="margin:12px 0 2px;font-weight:600">Kapitel ${esc(u.chapter)} ${esc(u.chapter_title)}</div>` : ''; lastCh = u.chapter || lastCh;
            return head + `<div class="unit-row tap" data-u="${u.id}"><span class="code">${esc(u.code)}</span><span class="grow">${esc(u.title)}${u.reserved ? ' <span class="tag">für Phase C</span>' : ''}${u.hard ? ' <span class="tag">schwer</span>' : ''}</span>
              <span class="pg">${u.page_from ?? ''}${u.page_to != null && u.page_to !== u.page_from ? '–' + u.page_to : ''}${u.est_end ? ' <span class="est">?</span>' : ''}</span>${u.done ? ico('check', 'sm ok') : ''}</div>`; }).join('')}</details>`;
      }).join('')}`;
    $app.querySelectorAll('[data-u]').forEach((r) => r.addEventListener('click', () => {
      const u = d.units.find((x) => x.id === Number(r.dataset.u));
      sheet(`<h2>${esc(u.book_name)} ${esc(u.code)}</h2><form id="uf">
        <label class="field"><span>Titel</span><input name="title" value="${esc(u.title)}" maxlength="160"></label>
        ${u.chapter ? `<label class="field"><span>Kapitel ${esc(u.chapter)} – Titel</span><input name="chapter_title" value="${esc(u.chapter_title)}" maxlength="120"></label>` : ''}
        <div class="row"><label class="field"><span>Seite von</span><input type="number" name="page_from" value="${u.page_from ?? ''}"></label><label class="field"><span>bis</span><input type="number" name="page_to" value="${u.page_to ?? ''}"></label></div>
        <label class="fix-flag"><input type="checkbox" name="est_end" ${u.est_end ? 'checked' : ''}> Ende nur geschätzt</label>
        ${u.kind === 'abschnitt' ? `<label class="fix-flag" style="margin-top:6px"><input type="checkbox" name="hard" ${u.hard ? 'checked' : ''}> Schwierig (bekommt mehr Wiederholung)</label>` : ''}
        ${u.kind === 'simulation' ? `<label class="fix-flag" style="margin-top:6px"><input type="checkbox" name="reserved" ${u.reserved ? 'checked' : ''}> Für die Generalproben (Phase C) aufheben</label>` : ''}
        <button class="btn primary block" style="margin-top:12px">Speichern</button></form>`, (el) => el.querySelector('#uf').addEventListener('submit', async (e) => {
        e.preventDefault(); const f = e.target; const b = f.querySelector('button'); const done = spin(b, 'Speichere …');
        const body = { id: u.id, title: f.title.value, page_from: f.page_from.value, page_to: f.page_to.value, est_end: f.est_end.checked };
        if (f.chapter_title) body.chapter_title = f.chapter_title.value;
        if (f.hard) body.hard = f.hard.checked;
        if (f.reserved) body.reserved = f.reserved.checked;
        try { await post('tms_stoff_save', body); closeSheet(); toast('Gespeichert – der Plan wird angepasst'); renderStoff(); } catch (ex) { toast(ex.message, 6000); done(); }
      }));
    }));
  }

  // ------------------------------------------------------------------ Stärken & Schwächen (Phase 4)
  async function renderScore() {
    $app.innerHTML = topbar() + nav('#/lernen/ergebnis') + '<div class="skeleton"></div>';
    const d = await api('tms_score');
    const f = d.forecast;
    const subs = Object.values(d.subtests);
    const byBook = {};
    Object.values(d.chapters).forEach((c) => { (byBook[c.book] = byBook[c.book] || []).push(c); });
    const pctTxt = (r) => (r == null ? '–' : Math.round(r * 100) + ' %');
    const sections = Object.values(d.sections);
    $app.innerHTML = `${topbar()}${nav('#/lernen/ergebnis')}
      <header class="header"><div><div class="eyebrow">${d.placement_done ? 'aus Einstufung, Simulationen und deinen Antworten' : 'Einstufungstest noch offen'}</div><h1>Stärken<span class="accent">.</span></h1></div></header>
      <section class="card"><div class="card-head"><div class="card-title">${ico('target', 'sm')}Prognose</div><span class="ampel ${esc(f.status)}"></span></div>
        <div class="pt-big"><b>${f.points}</b><span>von ${f.total} Punkten (Bereich ${f.low}–${f.high})</span></div>
        <div class="pt-scale"><i class="band" style="left:${f.low / f.total * 100}%;width:${(f.high - f.low) / f.total * 100}%"></i><i class="mid" style="left:${f.points / f.total * 100}%"></i><i class="goal" style="left:${f.target / f.total * 100}%"></i></div>
        <p class="small secondary" style="margin:0">Ziel: ${f.target} Punkte (${f.target_pct} %). ${esc(f.note)}</p></section>
      <section class="card"><div class="card-title" style="margin-bottom:8px">${ico('chart', 'sm')}Untertests</div><div style="height:${subs.length * 34 + 20}px"><canvas id="subChart"></canvas></div>
        <p class="small muted" style="margin:6px 0 0">Trefferquote in % (Nat aus Einstufung und deinen Fragen; Strategie aus den letzten 3 Simulationen). Weniger als 3 Aufgaben = unsicher.</p></section>
      <section class="card"><div class="card-title" style="margin-bottom:6px">${ico('flag', 'sm')}Top 10 Lernbedarf</div>
        <p class="small muted" style="margin:0 0 6px">Lernbedarf = (1 − Trefferquote) × Gewicht × Umfang</p>
        <ul class="list">${d.top.map((t, i) => `<li><span style="width:18px;font-weight:700">${i + 1}</span><span class="ampel ${esc(t.ampel)}"></span><span class="grow">${esc(t.label)}<div class="small secondary">${t.pct != null ? t.pct + ' % richtig' : 'noch keine Daten'}${t.unsure ? ' · unsicher' : ''}</div></span><span class="small num">${t.need}</span></li>`).join('')}</ul></section>
      ${d.unclear.length ? `<section class="card"><div class="card-title" style="margin-bottom:6px">${ico('info', 'sm')}Unklare Zuordnungen – bitte prüfen</div>
        ${d.unclear.map((u) => `<div class="move-row" style="flex-wrap:wrap"><span class="grow"><b>${esc(u.code)}</b>${u.checked ? ' ' + ico('check', 'sm ok') : ''}<div class="small secondary">${esc(u.why)}</div></span>
          <select data-map="${esc(u.code)}" style="max-width:100%">${sections.map((s) => `<option value="${esc(s.key)}" ${s.key === u.target ? 'selected' : ''}>${esc(s.key)} ${esc(s.title)}</option>`).join('')}</select>
          <button class="btn sm ghost" data-mapok="${esc(u.code)}">${ico('check', 'sm')}Passt</button></div>`).join('')}</section>` : ''}
      ${Object.entries(byBook).map(([b, list]) => `<section class="card f-${esc(b)}"><div class="card-title" style="margin-bottom:6px"><span class="ampel" style="background:var(--fc)"></span> ${esc(list[0].book_name)} – Ampel je Kapitel</div>
        ${list.map((c) => `<div class="unit-row tap" data-amp="${esc(c.key)}"><span class="ampel ${esc(c.ampel)}"></span><span class="code">${esc(c.chapter)}</span><span class="grow">${esc(c.title)}${c.manual ? ' <span class="tag">von dir</span>' : ''}${c.unsure ? ' <span class="small muted">unsicher</span>' : ''}</span>
          <span class="pg">${c.pct != null ? c.pct + ' %' : '–'} · ${c.n}</span></div>`).join('')}</section>`).join('')}
      <section class="card"><div class="card-title" style="margin-bottom:6px">${ico('spark', 'sm')}Strategie-Untertests</div>
        ${Object.values(d.strategy).map((s) => `<div class="unit-row"><span class="ampel ${esc(s.ampel)}"></span><span class="grow">${esc(s.short)}</span><span class="pg">${pctTxt(s.rate)}${s.unsure ? ' · unsicher' : ''}</span></div>`).join('')}</section>`;
    const c = D.C();
    D.chart(document.getElementById('subChart'), { type: 'bar', data: { labels: subs.map((s) => s.short), datasets: [{ data: subs.map((s) => Math.round((s.rate || 0) * 100)),
      backgroundColor: subs.map((s) => ((s.rate || 0) >= 0.8 ? c.good : (s.rate || 0) >= 0.5 ? c.warning : c.critical)), borderRadius: 6 }] },
      options: { ...D.baseOptions(), indexAxis: 'y', scales: { x: { min: 0, max: 100, grid: { color: c.grid }, ticks: { color: c.muted } }, y: { grid: { display: false }, ticks: { color: c.text } } } } });
    $app.querySelectorAll('[data-amp]').forEach((r) => r.addEventListener('click', () => {
      const ch = d.chapters[r.dataset.amp];
      sheet(`<h2>${esc(ch.book_name)} Kap. ${esc(ch.chapter)}</h2><p class="small secondary">Automatisch: ${esc(AMPEL[ch.ampel_auto])}. Du kannst die Ampel selbst setzen – der Plan richtet sich danach.</p>
        <div class="row" style="gap:8px;flex-wrap:wrap">${[['', 'Automatisch'], ['gruen', 'Grün'], ['gelb', 'Gelb'], ['rot', 'Rot']].map(([k, l]) => `<button class="btn ${((ch.manual ? ch.ampel : '') === k) ? 'primary' : 'ghost'}" data-c="${k}">${k ? `<span class="ampel ${k}"></span> ` : ''}${l}</button>`).join('')}</div>`, (el) => {
        el.querySelectorAll('[data-c]').forEach((b) => b.addEventListener('click', async () => { try { await post('tms_ampel_set', { key: ch.key, color: b.dataset.c }); closeSheet(); toast('Ampel gespeichert'); renderScore(); } catch (e) { toast(e.message, 6000); } }));
      });
    }));
    const setMap = async (code, target) => { try { await post('tms_map_set', { code, target }); toast('Zuordnung gespeichert'); renderScore(); } catch (e) { toast(e.message, 6000); } };
    $app.querySelectorAll('[data-map]').forEach((s) => s.addEventListener('change', () => setMap(s.dataset.map, s.value)));
    $app.querySelectorAll('[data-mapok]').forEach((b) => b.addEventListener('click', () => setMap(b.dataset.mapok, $app.querySelector(`[data-map="${b.dataset.mapok}"]`).value)));
  }

  // ------------------------------------------------------------------ Einstellungen
  async function renderSettings() {
    $app.innerHTML = topbar() + nav('#/lernen/einstellungen') + '<div class="skeleton"></div>';
    const [d, pr] = await Promise.all([api('tms_plan_settings'), api('tms_prompt_template')]);
    const s = d.settings; const WDN = ['', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
    $app.innerHTML = `${topbar()}${nav('#/lernen/einstellungen')}
      <header class="header"><div><div class="eyebrow">Lernplan</div><h1>Einstellungen<span class="accent">.</span></h1></div></header>
      <form class="card" id="tf"><div class="card-title" style="margin-bottom:8px">${ico('target', 'sm')}Ziel</div>
        <div class="row"><label class="field"><span>Ziel (% richtig)</span><input type="number" name="target_pct" min="40" max="100" value="${d.profile.target_pct}"></label><label class="field"><span>Testtag</span><input type="date" name="test_date" value="${esc(d.profile.test_date)}"></label></div>
        <button class="btn primary block">Speichern</button></form>
      <form class="card" id="sf"><div class="card-title" style="margin-bottom:4px">${ico('clock', 'sm')}Lernzeit pro Tag</div>
        <p class="small muted" style="margin:0 0 8px">Minuten, die du lernen willst, und das Zeitfenster dafür. Die App plant 10–15 % Puffer ein.</p>
        ${[1, 2, 3, 4, 5, 6, 7].map((i) => `<div class="row" style="align-items:flex-end"><label class="field" style="flex:1.2"><span>${WDN[i]}</span><input type="number" name="a${i}" min="0" max="600" step="5" value="${s.avail[i]}"></label>
          <label class="field"><span>von</span><input type="time" name="f${i}" value="${s.windows[i][0]}"></label><label class="field"><span>bis</span><input type="time" name="t${i}" value="${s.windows[i][1]}"></label></div>`).join('')}
        <button class="btn primary block">Speichern und neu planen</button></form>
      <section class="card"><div class="card-title" style="margin-bottom:6px">${ico('swap', 'sm')}Prioritäten</div>
        <p class="small secondary" style="margin:0 0 8px">Reihenfolge jetzt: ${d.priorities.map((k) => esc(d.groups[k])).join(' › ')}</p><a class="btn ghost block" href="#/profil/prioritaeten">Prioritäten ändern</a></section>
      <form class="card" id="pf"><div class="card-title" style="margin-bottom:4px">${ico('chat', 'sm')}Analyse-Prompt (Vorlage)</div>
        <p class="small muted" style="margin:0 0 8px">Platzhalter: {Fach}, {Kapitel}, {von}, {bis}. Wird beim Kopieren automatisch ausgefüllt.</p>
        <textarea class="prompt-box" name="template" style="min-height:220px">${esc(pr.template)}</textarea>
        <div class="row" style="gap:8px;margin-top:8px"><button class="btn primary grow">Speichern</button><button class="btn ghost" type="button" id="pReset">Standard</button></div></form>`;
    document.getElementById('tf').addEventListener('submit', async (e) => { e.preventDefault(); const f = e.target; const done = spin(f.querySelector('button'), 'Speichere …');
      try { await post('tms_profile', { target_pct: Number(f.target_pct.value), test_date: f.test_date.value }); toast('Gespeichert'); } catch (ex) { toast(ex.message, 6000); } done(); });
    document.getElementById('sf').addEventListener('submit', async (e) => { e.preventDefault(); const f = e.target; const done = spin(f.querySelector('button'), 'Plane …');
      const avail = {}; const windows = {};
      for (let i = 1; i <= 7; i++) { avail[i] = Number(f['a' + i].value); windows[i] = [f['f' + i].value, f['t' + i].value]; }
      try { await post('tms_plan_settings', { avail, windows }); await post('tms_regenerate'); toast('Gespeichert, Plan angepasst'); } catch (ex) { toast(ex.message, 6000); } done(); });
    document.getElementById('pf').addEventListener('submit', async (e) => { e.preventDefault(); const done = spin(e.target.querySelector('button'), '');
      try { await post('tms_prompt_template', { template: e.target.template.value }); toast('Vorlage gespeichert'); } catch (ex) { toast(ex.message, 6000); } done(); });
    document.getElementById('pReset').onclick = () => { if (confirm('Die Vorlage auf den Standard zurücksetzen?')) document.querySelector('#pf textarea').value = pr.default; };
  }

  // ------------------------------------------------------------------ Abzeichen
  async function renderBadges() {
    $app.innerHTML = topbar() + nav('') + '<div class="skeleton"></div>';
    const g = await api('tms_game');
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">Level ${g.level} · ${g.xp} XP · ${g.streak.days} Tage am Stück</div><h1>Abzeichen<span class="accent">.</span></h1></div></header>
      <p class="small secondary">XP gibt es für gelesene Seiten, Simulationen, Karten, Fragen und den Sonntags-Check-in. Pro Woche rettet dich ein Joker, wenn du einen Tag aussetzt.</p>
      <div class="badge-grid">${g.badges_all.map((b) => `<div class="b ${b.have ? '' : 'off'}">${ico(b.have ? 'medal' : 'lock')}<b>${esc(b.name)}</b><span class="muted">${esc(b.text)}</span></div>`).join('')}</div>`;
  }

  // ------------------------------------------------------------------ Fehler-Log
  async function renderMistakes() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const d = await api('tms_mistakes');
    const byCause = {};
    d.mistakes.forEach((e) => { byCause[e.cause] = (byCause[e.cause] || 0) + 1; });
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">${d.mistakes.length} Einträge</div><h1>Fehler-Log<span class="accent">.</span></h1></div></header>
      <div class="chips">${Object.entries(byCause).map(([k, n]) => `<span class="chip"><b>${n}</b> ${esc(d.causes[k] || k)}</span>`).join('')}</div>
      <a class="btn ghost block" href="#/lernen/karten/fragen?wrong=1" style="margin:8px 0">${ico('target', 'sm')}Falsch beantwortete Fragen jetzt üben</a>
      <section class="card">${d.mistakes.length ? `<ul class="list">${d.mistakes.map((e) => `<li><span class="grow"><b>${esc(e.task_code)}</b> · ${esc(e.topic)}
        <div class="small secondary">${esc(e.subtest_name)} · ${esc(e.cause_name)}${e.note ? ' · ' + esc(e.note) : ''}</div>
        ${e.source === 'einstufung' ? `<a class="btn sm" href="#/einstufung/aufgabe/${encodeURIComponent(e.task_code)}" style="margin:6px 0">${ico('refresh', 'sm')}Aufgabe nochmal lösen</a>` : ''}</span></li>`).join('')}</ul>`
        : `<div class="empty">${ico('check')}<b>Keine Fehler gespeichert</b>Nach dem Einstufungstest stehen hier die falschen und geratenen Aufgaben.</div>`}</section>`;
  }

  D.learnOld = renderLearn;   // Update 13: lern.js zeichnet die neuen Bereiche und gibt ältere Unterseiten hierher weiter
  D.register('lernen', renderLearn);
})();
