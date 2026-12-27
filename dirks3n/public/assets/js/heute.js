/* dirks3n – Heute (Start): Bereitschaft, Plan, Gewohnheiten, Yoga, Werte, Fußball-Fragen */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, fmt, hm, addDays, dayLabel, signed, relTime, toast, api, post, spin, ico, KIND, TYPE_ICON, C, statusOf, tile, topbar, sheet, closeSheet, sessionList, changeCard, bindChanges, goalList, srcLabel, scoreBadge } = D;

  function greeting() {
    const h = new Date().getHours();
    return h < 11 ? 'Guten Morgen' : h < 17 ? 'Hallo' : 'Guten Abend';
  }

  async function renderToday() {
    const day = state.day || null;
    $app.innerHTML = topbar() + '<div style="height:92px"></div>' + D.ui.skeleton([300, 220, 160]);
    let d;
    try { d = await api('today', { params: day ? { day } : {} }); } catch (e) {
      $app.innerHTML = `${topbar()}<header class="hhead"><h1>Heute</h1></header>${D.ui.error(e.message)}`;
      document.getElementById('stRetry').onclick = renderToday;
      return;
    }
    draw(d);
  }

  // ------------------------------------------------------------------ Update 12: Startseite als Bento-Raster
  // Jede Karte hat eine feste ID. Reihenfolge und Sichtbarkeit stehen in ui_prefs.cards (Einstellungen → "Karten anpassen").
  const WDS = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
  const wdShort = (day, back) => WDS[new Date(addDays(day, -back) + 'T12:00:00').getDay()];
  const lbl = (icon, text, right = '') => `<div class="lbl"><span class="ib">${ico(icon)}</span>${esc(text)}${right}</div>`;
  const num = (v, dec = 0) => (v == null ? '–' : `<span data-count="${v}" data-dec="${dec}">${fmt(v, dec)}</span>`);
  const wrap = (id, cls, html) => (html ? `<div class="bwrap ${cls}" data-card="${id}">${html}</div>` : '');
  /** 7 Tagesbalken (heute rechts), Skala = größter Wert oder Mindestskala */
  function weekBars(vals, day, minScale) {
    const max = Math.max(minScale, ...vals.filter((v) => v != null));
    return `<div class="wbars" aria-hidden="true">${vals.map((v, i) => `<div class="wb ${i === 6 ? 'today' : ''} ${v == null ? 'none' : ''}"><i><b data-v="${v == null ? 0 : (v / max).toFixed(3)}"></b></i><span>${wdShort(day, 6 - i)}</span></div>`).join('')}</div>`;
  }

  const CARDS = [
    { id: 'readiness', name: 'Bereitschaft', on: true },
    { id: 'training', name: 'Training heute', on: true },
    { id: 'learn', name: 'Lernen heute', on: true },
    { id: 'sleep', name: 'Schlaf', on: true },
    { id: 'move', name: 'Bewegung', on: true },
    { id: 'water', name: 'Wasser', on: true },
    { id: 'streak', name: 'Serie', on: true },
    { id: 'mood', name: 'Kurz-Check (Stimmung, Energie, Muskelkater)', on: true },
    { id: 'habits', name: 'Gewohnheiten', on: true },
    { id: 'learnweek', name: 'Wochenziel Lernen', on: true },
    { id: 'next', name: 'Nächster Termin', on: true },
    { id: 'line', name: 'Eine Zeile am Tag', on: false },
    { id: 'yoga', name: 'Yoga und Mobility', on: true },
    { id: 'nutri', name: 'Ernährung', on: true },
    { id: 'goals', name: 'Ziele', on: true },
    { id: 'workouts', name: 'Trainings des Tages', on: true },
    { id: 'values', name: 'Weitere Werte', on: true },
    { id: 'hr', name: 'Puls-Verlauf', on: true },
  ];
  /** Gespeicherte Reihenfolge + neue Karten (die es beim Speichern noch nicht gab) hinten anhängen */
  function cardOrder() {
    const saved = ((state.ui && state.ui.cards) || []).filter((c) => CARDS.some((k) => k.id === c.id));
    const out = saved.map((c) => ({ ...CARDS.find((k) => k.id === c.id), on: !!c.on }));
    CARDS.forEach((k) => { if (!out.some((c) => c.id === k.id)) out.push({ ...k }); });
    return out;
  }

  function draw(d) {
    D.destroyCharts();
    state.unread = d.unread || 0;
    if (!state.day) state.day = d.day;
    const isToday = d.is_today;
    const g = d.google || {};
    const pt = d.study && d.study.pt;

    const banners = [
      g.reauth ? `<div class="banner">${ico('warn')}<div class="grow">Die Fitbit-Verbindung ist abgelaufen. Bis dahin nutzt dirks3n Apple Health.</div><a class="btn primary" href="google-connect.php">Neu verbinden</a></div>` : '',
      d.football_setup ? `<section class="ncard" data-area="train" id="fbCard"><button class="nc-x" type="button" id="fbLater2" aria-label="Später fragen">${ico('x')}</button>
        <div class="nc-top"><span class="tile-ico">${ico('ball')}</span><div><b>Spielst du Fußball?</b><p>Trage Trainings- und Spieltage ein, dann plant dirks3n drumherum.</p></div></div>
        <div class="nc-acts"><button class="btn primary" type="button" id="fbSetup">Eintragen</button><button class="btn ghost" type="button" id="fbLater">Später</button><button class="btn ghost" type="button" id="fbNever">Nie wieder fragen</button></div></section>` : '',
      d.week_planning ? `<a class="banner lime" href="#/wochenplanung">${ico('calendar')}<div class="grow"><b>Sonntag: Woche planen</b><br><span class="small">Termine eingeben, Lernstunden festlegen – dirks3n plant Lernen, Training und Yoga drumherum.</span></div>${ico('next', 'sm')}</a>` : '',
      ...(d.pending_changes || []).map((ch) => changeCard(ch, { compact: true })),
      plannerCard(d),
      isToday && pt && pt.available && !pt.done_id ? (pt.open_id
        ? `<a class="banner" href="#/einstufung">${ico('play')}<div class="grow"><b>Einstufungstest läuft</b><br><span class="small secondary">Weitermachen – die Zeit läuft.</span></div>${ico('next', 'sm')}</a>`
        : `<a class="banner" href="#/einstufung">${ico('flag')}<div class="grow"><b>Einstufungstest (90 min)</b><br><span class="small secondary">Danach richtet sich dein Lernplan.</span></div>${ico('next', 'sm')}</a>`) : '',
    ].join('');

    const R = renderers(d);
    // Update 14: 7 feste Blöcke in logischer Reihenfolge (Kopf, Zustand, Heute dran, Training, Lernen, Auffälligkeiten, Woche).
    // Alles zum Eintragen (Wasser, Stimmung, Gewohnheiten, Ernährung …) steht darunter im aufklappbaren Bereich.
    const u = d.u14;
    const hidden = new Set((u && u.layout.hidden) || []);
    const blocks = u ? [
      zustandBlock(d, u, R),
      agendaBlock(d, u),
      `<section class="hb" data-block="training">${trainingAdvice(u)}${R.training()}</section>`,
      hidden.has('lernen') ? '' : (R.learn() ? `<section class="hb" data-block="lernen">${R.learn()}</section>` : ''),
      hidden.has('auffaellig') || !u.insights.length ? '' : `<section class="hb card" data-block="auffaellig" data-ins-card><div class="card-title">${ico('warn', 'sm')}Auffälligkeiten</div><ul class="ins-list">${u.insights.map((x) => D.explore.insightHtml(x)).join('')}</ul></section>`,
      hidden.has('woche') ? '' : weekBlock(d, u),
    ].filter(Boolean).join('') : '';
    const moreIds = ['water', 'mood', 'habits', 'nutri', 'yoga', 'line', 'next', 'learnweek', 'streak', 'goals', 'workouts'];
    const more = moreIds.map((id) => (R[id] ? R[id]() : '')).filter((h) => h && h.trim()).join('');
    const cards = u ? '' : cardOrder().filter((c) => c.on).map((c) => R[c.id] ? R[c.id]() : '').filter((h) => h && h.trim()).slice(0, 6).join('');
    const sy = u ? u.sync : null;
    const syncTxt = sy && sy.level !== 'grau' ? (sy.min < 1 ? 'gerade eben' : sy.min < 60 ? `vor ${sy.min} Min.` : sy.min < 1440 ? `vor ${Math.round(sy.min / 60)} Std.` : `vor ${Math.round(sy.min / 1440)} Tagen`) : 'noch keine Daten';

    $app.innerHTML = `
      <div class="aurora" aria-hidden="true"></div>
      ${topbar()}
      <div id="ptr" class="ptr"></div>
      <header class="hhead fade-in">
        <div class="hhead-top">
          <div class="eyebrow">${esc(dayLabel(d.day))}</div>
          <div class="daynav" role="group" aria-label="Tag wechseln">
            <button id="prevDay" type="button" aria-label="Vorheriger Tag">${ico('prev')}</button>
            <button id="todayBtn" class="dn-today" type="button" aria-label="${isToday ? 'Datum wählen' : 'Zurück zu heute'}">${isToday ? ico('calendar') : 'Heute'}</button>
            <button id="nextDay" type="button" aria-label="Nächster Tag" ${isToday ? 'disabled' : ''}>${ico('next')}</button>
            <input type="date" id="dayPick" tabindex="-1" aria-hidden="true" value="${esc(d.day)}" max="${esc(new Date().toLocaleDateString('sv-SE'))}">
          </div>
        </div>
        <div class="eyebrow">Tagesprotokoll</div><h1>${isToday ? esc(greeting()) : esc(dayLabel(d.day, { weekday: 'long' }))}</h1>
        ${isToday ? `<div class="updated"><span class="syncdot ${sy ? sy.level : ''}" role="img" aria-label="Datenstand ${sy ? sy.level : ''}"></span><span>${u ? 'Daten ' + esc(syncTxt) : (d.last_updated ? 'Aktualisiert ' + esc(relTime(d.last_updated)) : 'Noch keine Daten')}</span><button id="refreshBtn" type="button">${ico('refresh', 'sm')}Jetzt aktualisieren</button></div>` : ''}
        ${isToday && u && u.garmin && u.garmin.band && u.garmin.band.warn ? `<a class="h-bandwarn" href="#/einstellungen/garmin/vollstaendigkeit">${esc(u.garmin.band.text)} ${esc(u.garmin.band.hint)}</a>` : ''}
      </header>
      ${banners ? `<div class="h-banners">${banners}</div>` : ''}
      ${u ? `<div class="h14" id="bento">${blocks}</div>
      ${more ? `<details class="h-more" id="hMore"><summary>${ico('plus', 'sm')}<span class="grow">Eintragen und mehr<small>Wasser, Stimmung, Gewohnheiten, Ernährung, Termine</small></span>${ico('down', 'sm')}</summary><div class="bento-wrap"><div class="bento stg">${more}</div></div></details>` : ''}`
        : `<div class="bento-wrap"><div class="bento stg" id="bento">${cards}</div></div>`}
      <div class="h-foot">
        <button class="pill ghost" id="cardsEdit" type="button">${ico('sliders', 'sm')}Heute bearbeiten</button>
        <div class="footer-info">
          ${g.connected ? `<span class="dot"></span>Fitbit: ${d.sync.google ? esc(relTime(d.sync.google.received_at)) : 'noch nie'}<br>` : ''}
          ${d.lyfta && d.lyfta.configured ? `Lyfta: ${d.sync.lyfta ? esc(relTime(d.sync.lyfta)) : 'noch nie'} · ` : ''}Apple Health: ${d.sync.health ? esc(relTime(d.sync.health.received_at)) : 'noch nie'}
        </div>
      </div>`;

    $app.querySelectorAll('#bento > *').forEach((el, i) => el.style.setProperty('--i', Math.min(i, 12)));
    D.ui.animRings($app);
    document.getElementById('prevDay').onclick = () => { state.day = addDays(d.day, -1); renderToday(); };
    document.getElementById('nextDay').onclick = () => { if (!isToday) { state.day = addDays(d.day, 1); renderToday(); } };
    const pick = document.getElementById('dayPick');
    document.getElementById('todayBtn').onclick = () => {
      if (!isToday) { state.day = null; renderToday(); return; }
      try { pick.showPicker(); } catch (e) { pick.focus(); pick.click(); }
    };
    pick.onchange = () => { if (pick.value) { state.day = pick.value; renderToday(); } };
    if (d.readiness && d.readiness.card) D.ui.bindReadiness($app, d.readiness.card);
    if (isToday) loadSuggestion();
    document.getElementById('cardsEdit').onclick = () => (u ? editSheet(d) : cardsSheet(d));
    if (u) D.explore.bindInsights($app);
    const hm = document.getElementById('hMore');
    if (hm) { try { hm.open = localStorage.getItem('d3-hmore') === '1'; } catch (e) { /* egal */ } hm.addEventListener('toggle', () => { try { localStorage.setItem('d3-hmore', hm.open ? '1' : '0'); } catch (e) { /* egal */ } }); }
    $app.querySelectorAll('[data-href]').forEach((el) => el.addEventListener('click', () => { location.hash = el.dataset.href; }));
    const btn = document.getElementById('decideBtn');
    if (btn) btn.onclick = () => decide(d, btn);
    const dv = document.getElementById('dutyVar');
    if (dv) dv.onclick = async () => {
      const done = D.spin(dv);
      try { await D.post('club_variant', { id: Number(dv.dataset.unit), variant: dv.dataset.v }); D.toast(dv.dataset.v ? 'Leichtere Variante übernommen' : 'Normale Einheit'); renderToday(); } catch (e) { D.toast(e.message, 5000); done(); }
    };
    const md = document.getElementById('manualDone');
    if (md) md.onclick = () => D.sheet(`<h2>Training erledigt</h2><p class="small secondary">Für Trainings ohne Uhr oder Lyfta. Die Bewertung ist dann gröber.</p><form id="mdf">
      <label class="field"><span>Was?</span><input name="activity" value="${esc((d.decision && (d.decision.focus || d.decision.kind)) || 'Training')}" maxlength="60"></label>
      <label class="field"><span>Minuten</span><input name="minutes" type="number" min="5" max="300" value="${d.decision && d.decision.duration_min ? d.decision.duration_min : 45}"></label>
      <button class="btn primary block">Speichern</button></form>`, (el) => {
      el.querySelector('#mdf').addEventListener('submit', async (e) => { e.preventDefault(); const f = e.target; try { await post('workout_manual', { activity: f.activity.value, minutes: Number(f.minutes.value) }); D.closeSheet(); toast('Eingetragen – Anstrengung kannst du in der Bewertung angeben'); renderToday(); } catch (ex) { toast(ex.message, 5000); } });
    });
    const lb = document.getElementById('lyftaPush');
    if (lb) lb.onclick = async () => { const done = spin(lb, 'Übertrage …'); try { const r = await post('lyfta_push', { day: d.day }); toast(r.message, 5000); renderToday(); } catch (e) { toast(e.message, 6000); done(); } };
    const fb = document.getElementById('fbSetup');
    if (fb) fb.onclick = () => footballSheet(null, renderToday);
    const fbHide = async (body, msg) => { const c = document.getElementById('fbCard'); if (c) c.remove(); try { await post('football', body); toast(msg); } catch (e) { toast(e.message, 5000); } };
    ['fbLater', 'fbLater2'].forEach((id) => { const b = document.getElementById(id); if (b) b.onclick = () => fbHide({ later: 1 }, 'Ich frage in einer Woche nochmal.'); });
    const fn = document.getElementById('fbNever');
    if (fn) fn.onclick = () => fbHide({ skip: 1 }, 'Ich frage nicht mehr. Unter Profil → Fußball kannst du es jederzeit eintragen.');
    const rb = document.getElementById('refreshBtn');
    if (rb) rb.onclick = () => refresh(rb);
    if (isToday) state.onRefresh = () => refresh(null);
    bindChanges($app, renderToday);
    D.bindSwaps($app, renderToday);
    if (d.nutrition && D.bindNutrition && $app.querySelector('[data-card="nutri"]')) D.bindNutrition($app, d.nutrition, () => renderToday());
    const hb = document.getElementById('habitsBox');
    if (hb && D.habitList) D.habitList(hb, d.habits, d.day, (h) => { d.habits = h; });
    bindWater(d);
    bindMood(d);
    bindLine(d);
    if (d.hr_intraday && d.hr_intraday.length && document.getElementById('ch-hr')) drawIntraday(d.hr_intraday);
  }

  // ------------------------------------------------------------------ Update 14: Blöcke der Startseite
  const partOfDay = () => { const h = new Date().getHours(); return h < 11 ? 'morgen' : h >= 18 ? 'abend' : 'tag'; };
  const nowHM = () => new Date().toTimeString().slice(0, 5);

  function zustandBlock(d, u, R) {
    const q = u.quality;
    const noGarmin = !u.garmin.configured && q.level === 'keine';
    const pod = d.is_today ? partOfDay() : 'tag';
    const mini = `<div class="h-mini">${u.mini.map((m) => `<a class="h-mini-i" href="#/koerper/m/${esc(m.key)}"><span class="n">${esc(m.key === 'body_battery' && m.now ? 'Body Battery jetzt' : m.name)}</span><b>${esc(m.text || '–')}</b><span class="c ${m.cmp === 'normal' ? '' : 'off'}">${esc(m.cmp || (m.value == null ? 'keine Daten' : 'noch kein Normalwert'))}</span></a>`).join('')}</div>`;
    const note = noGarmin ? `<div class="h-note">${ico('watch', 'sm')}<span class="grow"><b>Garmin nicht verbunden</b><br><span class="small secondary">Ohne Uhrdaten gibt es keine Bereitschaft.</span></span><a class="btn sm primary" href="#/einstellungen/garmin">Verbinden</a></div>`
      : (q.level === 'teilweise' ? `<p class="small secondary h-part">${ico('info', 'sm')}Unvollständig: ${esc(q.missing.join(', '))} fehlt heute.</p>` : '');
    const intro = pod === 'morgen' ? 'So startest du in den Tag' : pod === 'abend' ? 'So war dein Tag bisher' : 'Dein Zustand';
    return `<section class="hb" data-block="zustand"><div class="hb-h">${esc(intro)}</div>${note}${noGarmin ? '' : R.readiness()}${mini}</section>`;
  }

  function agendaBlock(d, u) {
    const ag = u.agenda; const now = nowHM(); const today = d.is_today;
    const items = ag.items;
    const next = today ? items.find((x) => x.end > now && x.status !== 'erledigt' && x.kind !== 'erledigt') : null;
    const pod = today ? partOfDay() : 'tag';
    const past = today ? items.filter((x) => x.end <= now) : [];
    const shown = items;
    let markerDone = !today;
    const rows = shown.map((x) => {
      let mk = '';
      if (!markerDone && x.start > now) { mk = `<li class="ag-now" aria-label="Jetzt ${now}"><span>Jetzt ${now}</span></li>`; markerDone = true; }
      return `${mk}<li class="ag-i k-${esc(x.kind)} ${x === next ? 'next' : ''} ${x.conflict ? 'conflict' : ''} ${today && x.end <= now ? 'past' : ''}"><a href="${esc(x.link)}">
        <span class="ag-t">${esc(x.start)}<small>${esc(x.end)}</small></span><span class="grow"><b>${esc(x.title)}</b><small>${esc(x.sub || '')}${x.conflict ? ' · <span class="ag-c">überschneidet sich</span>' : ''}</small></span>${x === next ? '<span class="tag">als Nächstes</span>' : ''}</a></li>`;
    }).join('') + (!markerDone && today ? `<li class="ag-now"><span>Jetzt ${now}</span></li>` : '');
    const summary = today && pod === 'abend' ? `<p class="small secondary">${past.length} von ${items.length} Punkten liegen hinter dir.${d.values && d.values.steps != null ? ` ${fmt(d.values.steps)} Schritte.` : ''}</p>` : '';
    return `<section class="hb card" data-block="agenda"><div class="card-head"><div class="card-title">${ico('calendar', 'sm')}Heute dran</div><a class="lbl-r" href="#/kalender">Kalender</a></div>
      ${ag.all_day.length ? `<p class="small secondary">Ganztägig: ${ag.all_day.map((x) => esc(x.title)).join(', ')}</p>` : ''}
      ${ag.conflicts ? `<p class="small ag-warn">${ico('warn', 'sm')}${ag.conflicts} Termine überschneiden sich.</p>` : ''}
      ${items.length ? `<ul class="ag-list">${rows}</ul>${summary}` : `<p class="small secondary">Heute steht nichts mit Uhrzeit an.</p>`}
      <div class="ag-acts"><a class="pill" href="#/kalender">${ico('calplus', 'sm')}Termin</a><a class="pill" href="#/lernen">${ico('book', 'sm')}Lernen</a><a class="pill" href="#/koerper/tag/${esc(d.day)}">${ico('clock', 'sm')}Tagesverlauf</a></div></section>`;
  }

  function trainingAdvice(u) {
    const a = u.advice;
    if (!a) return '';
    return `<div class="h-adv ${a.key ? 'k-' + a.key : ''}"><span class="hb-h">Training heute</span><b>${esc(a.label)}</b><span class="small secondary">${esc(a.text)}</span></div>`;
  }

  function weekBlock(d, u) {
    const w = u.week; const vals = w.days.map((x) => x.value);
    const has = vals.some((v) => v != null);
    const mx = Math.max(...vals.filter((v) => v != null), 1);
    const WD = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
    return `<section class="hb card" data-block="woche"><div class="card-head"><div class="card-title">${ico('chart', 'sm')}Woche: ${esc(w.name)}</div><a class="lbl-r" href="#/koerper/m/${esc(w.key)}?r=woche">Details</a></div>
      ${has && unitNote(w.meta) ? `<p class="small muted" style="margin:0">${esc(unitNote(w.meta))}</p>` : ''}
      ${has ? `<div class="wk7" role="img" aria-label="${esc(w.name)} der letzten 7 Tage">${w.days.map((x, i) => `<a class="wk7-d ${i === 6 ? 'today' : ''} ${x.value == null ? 'none' : ''}" href="#/koerper/tag/${x.day}" aria-label="${esc(WD[new Date(x.day + 'T12:00:00').getDay()])}: ${esc(x.text || 'keine Daten')}">
        <span class="wk7-v">${x.value == null ? '–' : esc(short(w.meta, x.value))}</span><i><b style="height:${x.value == null ? 0 : Math.max(4, (x.value / mx) * 100).toFixed(0)}%"></b></i><span class="wk7-l">${WD[new Date(x.day + 'T12:00:00').getDay()]}</span></a>`).join('')}</div>`
        : `<p class="small secondary">In den letzten 7 Tagen keine Werte für ${esc(w.name)}.</p>`}</section>`;
  }

  /** Kurze Zahl für schmale Balken: Minuten als Stunden, große Zahlen in Tausend */
  const unitNote = (m) => (m.fmt === 'min' || m.u === 'min' ? 'in Stunden' : (m.u ? 'in ' + m.u : ''));
  function short(m, v) {
    const de = (x, dec) => Number(x).toLocaleString('de-DE', { maximumFractionDigits: dec, minimumFractionDigits: 0 });
    if (m.fmt === 'min' || m.u === 'min') return de(v / 60, 1);
    if (Math.abs(v) >= 10000) return de(v / 1000, 1) + 'k';
    return de(v, Math.abs(v) < 10 ? 1 : 0);
  }

  function editSheet(d) {
    const u = d.u14; const L = u.layout;
    const opts = (sel) => u.metrics.map((m) => `<option value="${esc(m.key)}" ${m.key === sel ? 'selected' : ''}>${esc(m.n)}</option>`).join('');
    sheet(`<h2>Heute bearbeiten</h2><p class="small secondary">Kopf, Zustand, Heute dran und Training stehen immer oben. Die anderen Blöcke kannst du ausblenden.</p>
      <form id="heF">
        ${[['lernen', 'Lernen heute'], ['auffaellig', 'Auffälligkeiten (nur wenn es welche gibt)'], ['woche', 'Wochenüberblick']].map(([k, l]) => `<label class="toggle-row"><span>${l}</span><input type="checkbox" name="show_${k}" ${L.hidden.includes(k) ? '' : 'checked'}></label>`).join('')}
        <h3>Drei Kennzahlen unter der Bereitschaft</h3>
        ${[0, 1, 2].map((i) => `<label class="field"><span>Kennzahl ${i + 1}</span><select name="mini${i}">${opts(L.mini[i])}</select></label>`).join('')}
        <h3>Wochenüberblick zeigt</h3><label class="field"><span>Kennzahl</span><select name="week">${opts(L.week)}</select></label>
        <button class="btn primary block">Speichern</button></form>`, (el) => {
      el.querySelector('#heF').addEventListener('submit', async (e) => {
        e.preventDefault(); const f = e.target;
        const heute = { hidden: ['lernen', 'auffaellig', 'woche'].filter((k) => !f['show_' + k].checked), mini: [f.mini0.value, f.mini1.value, f.mini2.value], week: f.week.value };
        try { await D.explore.savePrefs({ heute }); D.closeSheet(); toast('Gespeichert'); renderToday(); } catch (ex) { toast(ex.message); }
      });
    });
  }

  /** Update 15: Trainingsvorschlag mit Begründung und Kalender-Entwurf (annehmen oder ablehnen) in der Bereitschaftskarte */
  async function loadSuggestion() {
    const host = document.getElementById('rdySug');
    if (!host) return;
    const [b, m] = await Promise.all([api('bereitschaft', { params: { days: 7 } }).catch(() => null), api('muster').catch(() => null)]);
    if (!document.body.contains(host)) return;
    const s = b && b.suggestion;
    const dr = ((b && b.drafts) || []).filter((x) => x.status === 'entwurf');
    const top = ((m && m.patterns && m.patterns.cards) || []).slice(0, 3);
    host.innerHTML = (s ? `<div class="rdy-sug"><p style="margin:0"><b>${esc(s.label)}.</b> ${esc(s.text)}</p>
      ${dr.map((x) => `<div class="an-draft"><div class="grow small"><b>${esc(x.title)}</b> · ${esc(String(x.start_at).slice(11, 16))} bis ${esc(String(x.end_at).slice(11, 16))}</div><div class="row" style="gap:6px"><button class="pill sm" type="button" data-dec="${x.id}" data-acc="0">Ablehnen</button><button class="pill sm solid" type="button" data-dec="${x.id}" data-acc="1">In Kalender</button></div></div>`).join('')}</div>` : '')
      + (top.length ? `<div class="rdy-sug"><span class="small secondary">Was deine Daten zeigen</span>${top.map((c) => `<p class="small" style="margin:0">${esc(c.text)}</p>`).join('')}<a class="small" href="#/koerper/zusammenhaenge" style="min-height:44px;display:flex;align-items:center">Alle Zusammenhänge mit Belegen</a></div>` : '');
    host.querySelectorAll('[data-dec]').forEach((x) => x.addEventListener('click', async (e) => {
      e.stopPropagation();
      try { await post('vorschlag', { id: Number(x.dataset.dec), accept: x.dataset.acc === '1' }); toast(x.dataset.acc === '1' ? 'Im Kalender eingetragen' : 'Abgelehnt'); loadSuggestion(); } catch (ex) { toast(ex.message, 5000); }
    }));
  }

  /** Die einzelnen Karten. Leerer String = Karte entfällt an diesem Tag (z. B. keine Trainings). */
  function renderers(d) {
    const c = C();
    const r = d.readiness;
    const st = statusOf(r.score);
    const v = d.values || {};
    const f = r.facts || {};
    const isToday = d.is_today;
    const sp = d.spark || {};
    const dayLink = `#/tag/${d.day}`;
    const log = d.day_log || {};
    return {
      readiness() {
        // Update 14: gemeinsamer Baustein (auch auf „Körper“), Statuszeile aus allen Kennzahlen
        const cd = r.card || { score: r.score, status: { text: r.label, cls: 'none' }, metrics: [], summary: '' };
        const extra = (d.football && d.football.phase ? `<p class="small secondary" style="margin:0">${ico('ball', 'sm')} ${esc(footballText(d.football))}</p>` : '') + (isToday ? '<div id="rdySug" aria-live="polite"></div>' : '');
        return wrap('readiness', 'b-w', D.ui.readiness(cd, { extra }));
      },
      training() {
        return `<div class="bwrap b-w" data-card="training" data-area="train">${d.done_today && d.done_today.rating ? doneCard(d) : decisionCard(d)}</div>`;
      },
      learn() {
        const ss = ((d.study && d.study.sessions) || []).filter((s) => s.kind !== 'pause' && s.status !== 'verpasst');
        if (!isToday) return '';
        const done = ss.filter((s) => s.status !== 'geplant').length;
        const p = ss.length ? done / ss.length : 0;
        return `<section class="bcard b-w" data-card="learn" data-area="learn">
          ${lbl('book', 'Lernen heute', `<a class="lbl-r" href="#/lernen">Öffnen</a>`)}
          ${ss.length ? `<div class="row" style="gap:16px;align-items:center">
              <div class="pring ${p >= 1 ? 'done' : ''}" style="--size:76px" data-p="${p.toFixed(3)}" role="img" aria-label="${done} von ${ss.length} Lernblöcken erledigt">
                <svg viewBox="0 0 36 36"><circle class="tr" cx="18" cy="18" r="15.9" pathLength="100" style="--sw:3.2"/><circle class="fg" cx="18" cy="18" r="15.9" pathLength="100" style="--sw:3.2"/></svg>
                <span class="c">${done}<small>von ${ss.length}</small></span></div>
              <div class="grow">${ss.slice(0, 3).map((s) => D.sessRow ? D.sessRow(s) : '').join('')}${ss.length > 3 ? `<a class="small" href="#/lernen">+${ss.length - 3} weitere</a>` : ''}</div>
            </div>`
            : `<p class="bsub" style="margin:0">Heute ist kein Lernblock geplant.</p><div class="bc-foot"><a class="pill" href="#/lernen">${ico('book', 'sm')}Zum Lernplan</a></div>`}
        </section>`;
      },
      sleep() {
        const m = v.sleep_min;
        const vals = sp.sleep_min || [];
        return `<a class="bcard" data-card="sleep" data-area="sleep" href="${dayLink}" aria-label="Schlaf, Details">
          ${lbl('moon', 'Schlaf')}
          <div class="bignum">${m != null ? `${Math.floor(m / 60)}<span class="unit">h</span>${String(Math.round(m % 60)).padStart(2, '0')}<span class="unit">min</span>` : '–'}</div>
          <div class="bsub">${m != null ? `Tief ${fmt(v.sleep_deep_min)} · REM ${fmt(v.sleep_rem_min)} min` : 'Keine Schlafdaten'}</div>
          ${vals.some((x) => x != null) ? weekBars(vals, d.day, 480) : ''}
        </a>`;
      },
      move() {
        const vals = sp.steps || [];
        return `<a class="bcard" data-card="move" data-area="nutri" href="${dayLink}" aria-label="Bewegung, Details">
          ${lbl('steps', 'Bewegung')}
          <div class="bignum">${num(v.steps)}<span class="unit">Schritte</span></div>
          <div class="bsub">${v.active_kcal != null ? `aktiv ${fmt(v.active_kcal)} kcal` : (isToday && d.yesterday.steps != null ? `gestern ${fmt(d.yesterday.steps)}` : 'Keine Daten')}</div>
          ${vals.some((x) => x != null) ? weekBars(vals, d.day, 6000) : ''}
        </a>`;
      },
      water() {
        if (!log.available) return '';
        const ml = log.water_ml || 0;
        const goal = log.water_goal_ml;
        return `<section class="bcard" data-card="water" data-area="cal" id="waterCard">
          ${lbl('water', 'Wasser', `<button class="lbl-r" id="waterGoal" type="button" aria-label="Wasserziel ändern">Ziel ${fmt(goal / 1000, goal % 1000 ? 2 : 0)} l</button>`)}
          <div class="bignum"><span id="waterL" data-count="${ml / 1000}" data-dec="2">${fmt(ml / 1000, 2)}</span><span class="unit">l</span></div>
          <div class="pbar2" id="waterBar" data-p="${Math.min(1, ml / goal).toFixed(3)}"><i></i></div>
          ${isToday || d.day < (D.today ? D.today() : d.day) ? `<div class="bc-foot water-ctl">
            <button class="pill" id="waterMinus" type="button" aria-label="Ein Glas weniger" ${ml <= 0 ? 'disabled' : ''}>${ico('minus', 'sm')}</button>
            <button class="pill on grow" id="waterPlus" type="button" aria-label="Ein Glas (250 ml) dazu">${ico('plus', 'sm')}Glas</button>
          </div>` : ''}
        </section>`;
      },
      streak() {
        const ys = (d.yoga && d.yoga.streak) || {};
        const hs = ((d.habits && d.habits.items) || []).map((h) => ({ name: h.name, n: h.streak || 0 })).sort((a, b) => b.n - a.n)[0];
        const rows = [];
        if (ys.current) rows.push({ name: 'Yoga', n: ys.current });
        if (hs && hs.n > 1) rows.push({ name: hs.name, n: hs.n });
        rows.sort((a, b) => b.n - a.n);
        const top = rows[0];
        return `<section class="bcard ${top ? '' : 'is-empty'}" data-card="streak" data-area="habits">
          ${lbl('flame', 'Serie')}
          <div class="bignum">${top ? num(top.n) : '0'}<span class="unit">${top && top.n === 1 ? 'Tag' : 'Tage'}</span></div>
          <div class="bsub">${top ? esc(top.name) + ' in Folge' + (rows[1] ? ` · ${esc(rows[1].name)} ${rows[1].n}` : '') : 'Heute starten: Yoga oder eine Gewohnheit abhaken.'}</div>
        </section>`;
      },
      mood() {
        if (!log.available) return '';
        const row = (key, label, words) => `<div class="mood-row"><div class="bsub">${label}</div><div class="seltiles" role="group" aria-label="${label}">
          ${words.map((w, i) => `<button type="button" class="seltile" data-${key}="${i + 1}" aria-pressed="${log[key] === i + 1}" aria-label="${label}: ${w}"><b>${i + 1}</b><small>${w}</small></button>`).join('')}</div></div>`;
        return `<section class="bcard b-w" data-card="mood" data-area="coach" id="moodCard">
          ${lbl('smile', 'Kurz-Check', '<span class="lbl-r">nur für dich</span>')}
          ${row('mood', 'Stimmung', ['mies', 'mäßig', 'okay', 'gut', 'super'])}
          ${row('energy', 'Energie', ['leer', 'müde', 'okay', 'wach', 'voll'])}
          ${row('soreness', 'Muskelkater', ['keiner', 'leicht', 'spürbar', 'deutlich', 'stark'])}
        </section>`;
      },
      habits() {
        return `<div class="bwrap b-w" data-card="habits" data-area="habits" id="habitsBox"></div>`;
      },
      learnweek() {
        const lw = d.learn_week;
        if (!lw) return '';
        const p = lw.planned ? lw.done / lw.planned : 0;
        const h = (m) => `${Math.floor(m / 60)}:${String(m % 60).padStart(2, '0')}`;
        return `<a class="bcard ${lw.planned ? '' : 'is-empty'}" data-card="learnweek" data-area="learn" href="#/lernen" aria-label="Wochenziel Lernen">
          ${lbl('target', 'Wochenziel')}
          ${lw.planned ? `<div class="bignum">${h(lw.done)}<span class="unit">von ${h(lw.planned)} h</span></div>
            <div class="pbar2" data-p="${Math.min(1, p).toFixed(3)}"><i></i></div>
            <div class="dots" aria-hidden="true">${lw.days.map((x) => `<i class="${x.planned && x.done >= x.planned ? 'f' : ''}"></i>`).join('')}</div>`
            : `<div class="bignum">0<span class="unit">h geplant</span></div><div class="bsub">Am Sonntag legst du dein Wochenpensum fest.</div>`}
        </a>`;
      },
      next() {
        const now = new Date().toTimeString().slice(0, 5);
        const ev = d.events || [];
        const timed = ev.filter((e) => !e.all_day && (!isToday || e.end > now));
        const nx = timed[0];
        const allDay = ev.filter((e) => e.all_day);
        let when = '';
        if (nx && isToday) {
          const [hh, mm] = nx.start.split(':').map(Number);
          const diff = hh * 60 + mm - (new Date().getHours() * 60 + new Date().getMinutes());
          when = diff <= 0 ? 'läuft gerade' : diff < 60 ? `in ${diff} min` : `um ${nx.start} Uhr`;
        }
        return `<a class="bcard ${nx || allDay.length ? '' : 'is-empty'}" data-card="next" data-area="cal" href="#/kalender" aria-label="Termine im Kalender">
          ${lbl('calendar', isToday ? 'Nächster Termin' : 'Termine')}
          ${nx ? `<div class="next-t">${esc(nx.title)}</div><div class="bsub">${esc(nx.start)}–${esc(nx.end)}${when ? ' · ' + when : ''}${nx.location ? ' · ' + esc(nx.location) : ''}</div>`
            : allDay.length ? `<div class="next-t">${esc(allDay[0].title)}</div><div class="bsub">ganztägig</div>`
            : `<div class="next-t muted">${isToday ? 'Heute nichts mehr' : 'Keine Termine'}</div><div class="bsub">Im Kalender eintragen oder dem Coach sagen.</div>`}
          ${timed.length > 1 ? `<div class="bc-foot"><span class="chip2">+${timed.length - 1} weitere</span></div>` : ''}
        </a>`;
      },
      line() {
        if (!log.available) return '';
        return `<section class="bcard b-w" data-card="line" data-area="coach">
          ${lbl('edit', 'Eine Zeile am Tag', '<span class="lbl-r">nur für dich</span>')}
          <input id="dayLine" type="text" maxlength="280" placeholder="Ein Satz zu heute …" value="${esc(log.line || '')}" aria-label="Eine Zeile zu diesem Tag" enterkeyhint="done">
        </section>`;
      },
      yoga() {
        return isToday ? `<div class="bwrap b-w" data-card="yoga" data-area="yoga">${yogaCard(d)}</div>` : '';
      },
      nutri() {
        return d.nutrition && D.nutritionCard ? wrap('nutri', 'b-w', D.nutritionCard(d.nutrition)) : '';
      },
      goals() {
        return d.goals && d.goals.length
          ? wrap('goals', 'b-w', `<section class="card"><div class="card-head"><div class="card-title">${ico('target', 'sm')}Deine Ziele</div><a class="linkbtn" href="#/ziele" style="padding:0">Ändern</a></div>${goalList(d.goals)}</section>`)
          : (isToday ? wrap('goals', 'b-w', `<a class="banner lime" href="#/ziele">${ico('target')}<div class="grow"><b>Ziele festlegen</b> – damit plant dirks3n gezielt für dich.</div>${ico('next', 'sm')}</a>`) : '');
      },
      workouts() {
        if (!d.workouts.length) return '';
        return wrap('workouts', 'b-w', `<section class="card" data-area="train"><div class="card-head"><div class="card-title">${ico('timer', 'sm')}Trainings ${isToday ? 'heute' : ''}</div></div><ul class="list">
          ${d.workouts.map((w) => `<li class="tap" data-href="#/training/w/${w.id}"><span class="badge-ico">${ico(TYPE_ICON[w.type] || 'pulse', 'sm')}</span><span class="grow">${esc(w.activity)}<div class="small muted">${esc(w.start)} Uhr${w.avg_hr ? ' · Ø ' + fmt(w.avg_hr) + ' bpm' : ''}${w.distance_km ? ' · ' + fmt(w.distance_km, 1) + ' km' : ''} · ${esc(w.sources.map(srcLabel).join(' + '))}</div></span><span class="secondary num">${fmt(w.duration_min)} min</span>${scoreBadge(w.score)}${ico('next', 'sm chev')}</li>`).join('')}
        </ul>${isToday && d.workouts.some((w) => w.rpe == null && ['strength', 'run', 'hiit', 'cardio', 'yoga'].includes(w.type)) ? `<p class="small secondary" style="margin:10px 0 0">${ico('trophy', 'sm')} Training antippen → Bewertung ansehen und sagen, wie anstrengend es war.</p>` : ''}</section>`);
      },
      values() {
        const tiles = [
          tile('HRV', 'wave', fmt(v.hrv), 'ms', f.hrv && f.hrv.baseline7 ? `${signed(f.hrv.change_pct)} % zum 7-T-Schnitt` : '', sp.hrv, c.s2, dayLink),
          tile('Ruhepuls', 'heart', fmt(v.resting_hr), 'bpm', f.resting_hr && f.resting_hr.baseline7 ? `${signed(f.resting_hr.diff_bpm, 1)} zum 7-T-Schnitt` : '', sp.resting_hr, c.s4, dayLink),
          tile('Aktiv', 'flame', fmt(v.active_kcal), 'kcal', v.basal_kcal != null ? `gesamt ${fmt((v.active_kcal || 0) + v.basal_kcal)} kcal` : '', sp.active_kcal, c.s4, dayLink),
          v.hr_avg != null ? tile('Puls Ø', 'pulse', fmt(v.hr_avg), 'bpm', `${fmt(v.hr_min)}–${fmt(v.hr_max)} bpm`, sp.hr_avg, c.s1, dayLink) : tile('Gewicht', 'scale', fmt(v.weight, 1), 'kg', v.body_fat != null ? `Körperfett ${fmt(v.body_fat, 1)} %` : '', sp.weight, c.s1),
          v.spo2 != null ? tile('SpO₂', 'drop', fmt(v.spo2, 1), '%', 'Sauerstoff im Schlaf', sp.spo2, c.s3, dayLink) : '',
          v.resp_rate != null ? tile('Atemfrequenz', 'lungs', fmt(v.resp_rate, 1), '/min', 'im Schlaf', sp.resp_rate, c.s2, dayLink) : '',
          v.skin_temp != null ? tile('Hauttemp.', 'thermo', signed(v.skin_temp, 1), '°C', 'zur persönlichen Basis', sp.skin_temp, c.s4, dayLink) : '',
        ].join('');
        return `<div class="bwrap b-full" data-card="values"><div class="section-title">Weitere Werte <a class="linkbtn" href="${dayLink}">Details ${ico('next', 'sm')}</a></div><div class="tiles">${tiles}</div></div>`;
      },
      hr() {
        if (!d.hr_intraday || !d.hr_intraday.length) return '';
        return wrap('hr', 'b-full', `<a class="card" href="${dayLink}" style="display:block;color:inherit;font-weight:inherit">
          <div class="card-head"><div class="card-title">${ico('pulse', 'sm')}Puls ${isToday ? 'heute' : ''}</div><span class="tag">Fitbit · antippen für Minuten</span></div>
          <div class="chart-box" style="height:150px"><canvas id="ch-hr" role="img" aria-label="Herzfrequenz-Verlauf"></canvas></div>
        </a>`);
      },
    };
  }

  // ------------------------------------------------------------------ Wasser: ein Tipp = ein Glas, sofort sichtbar
  function bindWater(d) {
    const card = document.getElementById('waterCard');
    if (!card) return;
    const log = d.day_log;
    const show = () => {
      const ml = log.water_ml || 0;
      const l = card.querySelector('#waterL');
      l.dataset.count = ml / 1000;
      D.countUp(l);
      const bar = card.querySelector('#waterBar');
      bar.dataset.p = Math.min(1, ml / log.water_goal_ml).toFixed(3);
      bar.style.setProperty('--p', bar.dataset.p);
      const minus = card.querySelector('#waterMinus');
      if (minus) minus.disabled = ml <= 0;
    };
    let queue = Promise.resolve();
    const change = (delta) => {
      const before = log.water_ml || 0;
      log.water_ml = Math.max(0, before + delta);
      show();
      if (before < log.water_goal_ml && log.water_ml >= log.water_goal_ml) { D.milestone(card); toast('Wasserziel geschafft'); }
      queue = queue.then(() => post('day_log', { day: d.day, water_add: delta })).then((r) => { log.water_ml = r.log.water_ml; show(); })
        .catch((e) => { log.water_ml = before; show(); toast(e.message, 4000); });
    };
    const plus = card.querySelector('#waterPlus');
    const minus = card.querySelector('#waterMinus');
    if (plus) plus.onclick = () => change(log.glass_ml);
    if (minus) minus.onclick = () => change(-log.glass_ml);
    card.querySelector('#waterGoal').onclick = () => {
      let goal = log.water_goal_ml;
      D.sheet(`<h2>Wasserziel</h2><p class="small secondary">Wie viel möchtest du am Tag trinken? Ein Glas sind ${log.glass_ml} ml.</p>
        <div class="row" style="justify-content:center;margin:16px 0"><div class="stepper"><button type="button" id="wgM" aria-label="weniger">${ico('minus')}</button><output id="wgV">${fmt(goal / 1000, 2)} l</output><button type="button" id="wgP" aria-label="mehr">${ico('plus')}</button></div></div>
        <button class="btn primary block" id="wgS">Speichern</button>`, (el) => {
        const out = el.querySelector('#wgV');
        const set = (g) => { goal = Math.max(500, Math.min(6000, g)); out.textContent = fmt(goal / 1000, 2) + ' l'; };
        el.querySelector('#wgM').onclick = () => set(goal - 250);
        el.querySelector('#wgP').onclick = () => set(goal + 250);
        el.querySelector('#wgS').onclick = async () => {
          try { const r = await post('water_goal', { ml: goal }); log.water_goal_ml = r.log.water_goal_ml; D.closeSheet(); renderToday(); } catch (e) { toast(e.message, 4000); }
        };
      });
    };
  }

  // ------------------------------------------------------------------ Stimmung / Energie: ein Tipp, nochmal tippen = leeren
  function bindMood(d) {
    const card = document.getElementById('moodCard');
    if (!card) return;
    const log = d.day_log;
    card.querySelectorAll('[data-mood],[data-energy],[data-soreness]').forEach((b) => b.addEventListener('click', async () => {
      const key = b.dataset.mood ? 'mood' : b.dataset.energy ? 'energy' : 'soreness';
      const val = Number(b.dataset[key]);
      const before = log[key];
      const next = before === val ? null : val;
      log[key] = next;
      card.querySelectorAll(`[data-${key}]`).forEach((x) => x.setAttribute('aria-pressed', String(Number(x.dataset[key]) === next)));
      try { await post('day_log', { day: d.day, [key]: next }); }
      catch (e) { log[key] = before; card.querySelectorAll(`[data-${key}]`).forEach((x) => x.setAttribute('aria-pressed', String(Number(x.dataset[key]) === before))); toast(e.message, 4000); }
    }));
  }

  function bindLine(d) {
    const inp = document.getElementById('dayLine');
    if (!inp) return;
    let last = inp.value;
    const save = async () => {
      if (inp.value.trim() === last.trim()) return;
      try { const r = await post('day_log', { day: d.day, line: inp.value }); last = r.log.line || ''; d.day_log.line = last; toast('Gespeichert'); } catch (e) { toast(e.message, 4000); }
    };
    inp.addEventListener('blur', save);
    inp.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); inp.blur(); } });
  }

  // ------------------------------------------------------------------ Karten anpassen: an/aus und Reihenfolge
  function cardsSheet(d) {
    let list = cardOrder();
    let timer = null;
    const save = () => {
      state.ui = { ...(state.ui || {}), cards: list.map((c) => ({ id: c.id, on: c.on })) };
      clearTimeout(timer);
      timer = setTimeout(() => post('ui_prefs', { cards: state.ui.cards }).catch(() => toast('Offline – wird beim nächsten Mal gespeichert')), 500);
    };
    const paint = (el) => {
      el.querySelector('#cardList').innerHTML = list.map((c, i) => `<li data-i="${i}">
        <span class="grow t">${esc(c.name)}</span>
        <button class="iconbtn" type="button" data-up="${i}" aria-label="${esc(c.name)} nach oben" ${i === 0 ? 'disabled' : ''}>${ico('up', 'sm')}</button>
        <button class="iconbtn" type="button" data-down="${i}" aria-label="${esc(c.name)} nach unten" ${i === list.length - 1 ? 'disabled' : ''}>${ico('down', 'sm')}</button>
        <input type="checkbox" class="switch" data-on="${i}" ${c.on ? 'checked' : ''} aria-label="${esc(c.name)} anzeigen">
      </li>`).join('');
    };
    sheet(`<h2>Karten anpassen</h2><p class="small secondary">Was auf „Heute“ zu sehen ist und in welcher Reihenfolge. Gilt auf iPhone und iPad.</p>
      <ul class="list2 cards-edit" id="cardList"></ul>
      <div class="row" style="margin-top:12px"><button class="btn" type="button" id="cardsReset">Standard</button><button class="btn primary" type="button" id="cardsDone">Fertig</button></div>`, (el) => {
      paint(el);
      el.addEventListener('click', (e) => {
        const up = e.target.closest('[data-up]'); const dn = e.target.closest('[data-down]');
        if (!up && !dn) return;
        const i = Number((up || dn).dataset[up ? 'up' : 'down']);
        const j = up ? i - 1 : i + 1;
        [list[i], list[j]] = [list[j], list[i]];
        paint(el); save();
        el.querySelector(`[data-${up ? 'up' : 'down'}="${j}"]`)?.focus();
      });
      el.addEventListener('change', (e) => { const s = e.target.closest('[data-on]'); if (!s) return; list[Number(s.dataset.on)].on = s.checked; save(); });
      el.querySelector('#cardsReset').onclick = () => { list = CARDS.map((c) => ({ ...c })); paint(el); save(); };
      el.querySelector('#cardsDone').onclick = () => D.closeSheet();
    }, { onClose: () => { if (location.hash.startsWith('#/tagebuch')) draw(d); } });
  }

  async function refresh(btn) {
    const done = btn ? spin(btn, 'Aktualisiere …') : () => {};
    try { const r = await post('refresh'); toast(r.message); draw(r); } catch (e) { toast(e.message, 5000); done(); const p = document.getElementById('ptr'); if (p) p.classList.remove('show'); }
  }

  function footballText(fb) {
    const m = { 'MD': 'Heute ist Spieltag', 'MD-1': 'Morgen ist Spiel', 'MD-2': 'In 2 Tagen ist Spiel', 'MD+1': 'Gestern war Spiel', 'MD+2': 'Vorgestern war Spiel' };
    return [m[fb.phase] || '', (fb.training_today || []).length ? 'Training ' + fb.training_today.join(', ') : ''].filter(Boolean).join(' · ');
  }

  function decisionCard(d) {
    const dec = d.decision;
    if (!dec) {
      return `<section class="card" data-area="train">
        <div class="card-head"><div class="card-title">${ico('target')}Plan für heute</div></div>
        <div class="plan-title">Noch kein Plan</div>
        <p class="reason" style="margin-top:8px">${d.is_today ? 'Sobald deine Schlafdaten da sind, plant dirks3n automatisch. Oder du lässt jetzt sofort planen.' : 'Für diesen Tag gibt es keinen Plan.'}</p>
        ${d.is_today ? `<button class="btn primary block" id="decideBtn" style="margin-top:14px">${ico('spark', 'sm')}Jetzt planen</button>` : ''}
      </section>`;
    }
    const det = dec.details || {};
    const session = det.session || [];
    const warnings = det.warnings || [];
    const k = KIND[dec.kind] || { icon: 'pulse', cls: '' };
    const hasLyfta = session.some((s) => s.lyfta_id || s.lyfta_name);
    const pushed = d.lyfta && d.lyfta.pushed;
    const engine = { ai: 'Coach', rules: 'Regeln', coach: 'Coach · geändert', user: 'von dir geändert' }[dec.engine] || dec.engine;
    const sessions = d.sessions || [];
    const main = sessions[0];
    const extras = sessions.slice(1);
    const pl = planLabel(dec, main);
    return `<section class="card fade-in" data-area="train">
      <div class="card-head"><div class="card-title">${ico('target')}${dec.train ? 'Plan für heute' : 'Heute ist Erholung'}</div><span class="tag">${esc(engine)}</span></div>
      <div class="plan-top">
        <div class="kind-ico ${k.cls}">${ico(k.icon)}</div>
        <div class="pt-txt"><div class="plan-cat">${esc(pl.cat)}</div><div class="plan-title">${esc(pl.title)}</div>${puTag(det.plan_unit)}</div>
      </div>
      <div class="chips">
        ${dec.train && dec.intensity ? D.ui.chip('gauge', `<b>${esc(dec.intensity)}</b>`) : ''}
        ${pl.dur ? D.ui.chip('timer', `<b>${esc(pl.dur)}</b>`) : ''}
        ${main && main.time ? D.ui.chip('clock', `<b>${esc(main.time)}–${esc(main.end)}</b>`) : (dec.time_hint ? D.ui.chip('clock', `<b>${esc(dec.time_hint)}</b>`) : '')}
      </div>
      <p class="reason">${esc(dec.reasoning)}</p>
      ${warnings.map((w) => `<div class="warn">${ico('warn', 'sm')}<span>${esc(w)}</span></div>`).join('')}
      ${d.is_today && det.health && det.health.unit_id ? `<div class="row" style="margin:8px 0 4px;gap:8px;flex-wrap:wrap">
        <button class="btn sm" id="dutyVar" data-unit="${det.health.unit_id}" data-v="${(det.plan_unit && det.plan_unit.variant) === 'leicht' ? '' : 'leicht'}">${(det.plan_unit && det.plan_unit.variant) === 'leicht' ? 'Normale Einheit' : 'Leichtere Variante übernehmen'}</button>
        <a class="btn sm ghost" href="#/training/verein">${ico('swap', 'sm')}Verschieben</a></div>` : ''}
      ${sessionList(session, d.is_today ? { day: d.day, nr: 1 } : null)}
      <div class="engine"><span>Aktualisiert ${esc(relTime(dec.updated_at))}</span>${d.is_today ? `<span>${d.regenerations_left}× neu planbar</span>` : ''}</div>
      ${d.is_today && hasLyfta && d.lyfta && d.lyfta.configured ? (pushed
        ? `<div class="trophy">${ico('check', 'sm')}<span>In Lyfta angelegt: <b>${esc(pushed.title)}</b> – Programm „dirks3n“</span></div>`
        : `<button class="btn dark block" id="lyftaPush" style="margin-top:12px">${ico('upload', 'sm')}In Lyfta übernehmen</button>`) : ''}
      ${d.is_today && d.regenerations_left > 0 ? `<button class="btn ghost block" id="decideBtn" style="margin-top:8px">${ico('refresh', 'sm')}Neu planen</button>` : ''}
      ${d.is_today ? `<a class="btn ghost block" href="#/coach" style="margin-top:8px">${ico('chat', 'sm')}Mit dem Coach ändern</a>` : ''}
      ${d.is_today && dec.train && !d.workouts.some((w) => w.type !== 'yoga' && w.duration_min >= 15) ? `<button class="btn ghost block" id="manualDone" style="margin-top:8px">${ico('check', 'sm')}Training erledigt (ohne Uhr)</button>` : ''}
    </section>${extras.map((x) => extraCard(d, x)).join('')}`;
  }

  /**
   * Update 14: Kategorie, Titel ohne Dauer und EINE Dauerangabe.
   * Dauer der Einheit = Zahl im Titel (z. B. „Lauf 45 Min“) oder duration_min; Zeitblock = Start bis Ende im Kalender.
   * Ist der Block länger (Aufwärmen, Weg, Umziehen), steht dort „45 Min. Lauf + 30 Min. Rahmen“.
   */
  const CAT = { 'Lauf': 'Laufen', 'Intervalle': 'Laufen', 'Tempolauf': 'Laufen', 'Kraft': 'Kraft', 'Fußball': 'Fußball', 'Yoga/Mobilität': 'Mobility', 'Aktive Erholung': 'Erholung', 'Ruhetag': 'Erholung', 'Rad': 'Rad', 'Schwimmen': 'Schwimmen' };
  function planLabel(x, block) {
    const kind = String(x.kind || '');
    const raw = String(x.focus || kind || 'Training');
    const m = raw.match(/(\d+)\s*(?:min\.?|minuten)\b\.?/i);
    let title = raw.replace(/[\s·,–-]*\d+\s*(?:min\.?|minuten)\b\.?/ig, '').replace(/\s{2,}/g, ' ').trim() || kind || 'Training';
    const toMin = (t) => { const p = String(t || '').split(':'); return p.length === 2 ? Number(p[0]) * 60 + Number(p[1]) : null; };
    const blockMin = block && block.time && block.end ? toMin(block.end) - toMin(block.time) : null;
    const core = m ? Number(m[1]) : (x.duration_min ? Math.round(x.duration_min) : null);
    let dur = '';
    if (core && blockMin && blockMin - core >= 5) dur = `${core} Min. ${title.split(' ')[0]} + ${blockMin - core} Min. Rahmen`;
    else if (core) dur = `${core} Min.`;
    else if (blockMin) dur = `${blockMin} Min.`;
    return { cat: CAT[kind] || kind || 'Training', title, dur };
  }

  /** Kennzeichnung: Pflicht aus dem Vereinsplan (ruhiges Symbol, keine Emojis) */
  function puTag(pu) {
    if (!pu || pu.skipped) return '';
    return `<a class="vp-tag ${pu.duty ? '' : 'own'}" href="#/training/verein" style="margin-top:4px">${pu.duty ? ico('shield', 'sm') + 'Pflicht · Vereinsplan' : 'Vereinsplan-Tag · eigene Routine'}</a>`;
  }

  /** Weitere Einheit am selben Tag (z. B. Kraft morgens + Lauf abends) */
  function extraCard(d, x) {
    const k = KIND[x.kind] || { icon: 'pulse', cls: '' };
    const pl = planLabel(x, x);
    return `<section class="card fade-in" data-area="train">
      <div class="card-head"><div class="card-title">${ico('target')}Einheit ${x.nr}</div></div>
      <div class="plan-top"><div class="kind-ico ${k.cls}">${ico(k.icon)}</div>
        <div class="pt-txt"><div class="plan-cat">${esc(pl.cat)}</div><div class="plan-title">${esc(pl.title)}</div>${puTag(x.plan_unit)}</div></div>
      <div class="chips">${x.train && x.intensity ? D.ui.chip('gauge', `<b>${esc(x.intensity)}</b>`) : ''}${pl.dur ? D.ui.chip('timer', `<b>${esc(pl.dur)}</b>`) : ''}${x.time ? D.ui.chip('clock', `<b>${esc(x.time)}–${esc(x.end)}</b>`) : ''}</div>
      ${x.reasoning ? `<p class="reason">${esc(x.reasoning)}</p>` : ''}
      ${sessionList(x.session || [], d.is_today ? { day: d.day, nr: x.nr } : null)}
    </section>`;
  }

  /** Nach dem Training: Bewertung statt Plan */
  function doneCard(d) {
    const w = d.done_today.workout;
    const r = d.done_today.rating;
    const dec = d.decision;
    const c = C();
    const col = { good: c.good, ok: c.ok, warning: c.warning, critical: c.critical, none: c.muted }[D.scoreCls(r.score)];
    return `<section class="card fade-in">
      <div class="card-head"><div class="card-title">${ico('trophy', 'sm')}Training erledigt</div><span class="status ${D.scoreCls(r.score)}">${esc(r.label || '')}</span></div>
      <a href="#/training/w/${w.id}" style="display:flex;gap:16px;align-items:center;color:inherit;font-weight:inherit">
        <div style="width:84px;height:84px;border-radius:50%;flex:none;display:grid;place-items:center;background:conic-gradient(${col} ${(r.score || 0) * 3.6}deg, var(--surface-3) 0)">
          <div style="width:68px;height:68px;border-radius:50%;background:var(--surface-1);display:grid;place-items:center;text-align:center"><div><div class="num" style="font-size:26px;font-weight:700;line-height:1">${D.scoreTxt(r.score)}</div><div class="small muted">von ${D.scale()}</div></div></div></div>
        <div class="grow"><div style="font-weight:700;font-size:17px">${esc(w.activity)}</div><div class="small secondary">${fmt(w.duration_min)} min${w.avg_hr ? ' · Ø ' + fmt(w.avg_hr) + ' bpm' : ''}${r.load ? ' · Belastung ' + fmt(r.load) : ''}</div></div>${ico('next', 'sm')}</a>
      ${r.check && r.check.status === 'abweichung' ? `<div class="warn">${ico('warn', 'sm')}<span>${esc(r.check.question)} <a href="#/training/w/${w.id}">Prüfen</a></span></div>` : ''}
      ${(r.good || []).slice(0, 2).map((t) => `<div class="small" style="display:flex;gap:8px;padding:6px 0 0"><span class="ok-ico">${ico('check', 'sm')}</span><span>${esc(t)}</span></div>`).join('')}
      ${(r.improve || []).slice(0, 2).map((t) => `<div class="small" style="display:flex;gap:8px;padding:6px 0 0"><span class="bad-ico">${ico('warn', 'sm')}</span><span>${esc(t)}</span></div>`).join('')}
      ${r.recovery ? `<div class="trophy" style="margin-top:12px">${ico('heart', 'sm')}<span>${esc(r.recovery)}</span></div>` : ''}
      ${dec ? `<details style="margin-top:12px"><summary class="small secondary">Heutiger Plan: ${esc(dec.focus || dec.kind)}</summary>${D.sessionList((dec.details || {}).session || [])}</details>` : ''}
    </section>`;
  }

  /** Lernen heute: bis der neue Lernplan steht nur der Hinweis auf den Einstufungstest */
  // Update 10: Hinweis, wenn der Planer etwas geändert hat oder etwas offen ist (antippen → Planer)
  function plannerCard(d) {
    const p = d.planner;
    if (!p || (!p.news && !p.backlog && !p.conflicts)) return '';
    const parts = [];
    if (p.news) parts.push(`${p.news} Änderung${p.news === 1 ? '' : 'en'}`);
    if (p.backlog) parts.push(`${p.backlog} Rückstand${p.backlog === 1 ? '' : 'e'} zum Entscheiden`);
    if (p.conflicts) parts.push(`${p.conflicts} Konflikt${p.conflicts === 1 ? '' : 'e'}`);
    setTimeout(() => { const b = document.getElementById('homePlanner'); if (b) b.onclick = () => D.plannerSheet && D.plannerSheet(null, () => D.route()); }, 0);
    return `<button class="cal-conflict cal-planner ${p.backlog || p.conflicts ? 'warn' : ''}" id="homePlanner">${ico(p.backlog || p.conflicts ? 'warn' : 'calendar', 'sm')}<span>Planer: ${esc(parts.join(' · '))}</span>${ico('next', 'sm')}</button>`;
  }

  function yogaCard(d) {
    if (!d.is_today) return '';
    const y = (d.yoga && d.yoga.plan) || null;
    const s = (d.yoga && d.yoga.streak) || {};
    const done = s.done_today;
    return `<a class="card" href="#/yoga" style="display:flex;gap:14px;align-items:center;color:inherit;font-weight:inherit">
      <div class="kind-ico easy">${ico('lotus')}</div>
      <div style="flex:1;min-width:0"><div class="small muted">Yoga & Mobility</div>
        <div style="font-weight:700;font-size:17px">${done ? 'Heute erledigt' : (y ? `${y.minutes} min · ${esc(focusName(y.focus))}` : '30 min · Fußballer-Mix')}</div>
        <div class="small secondary">${s.current ? `Serie: ${s.current} ${s.current === 1 ? 'Tag' : 'Tage'}` : 'Starte deine Serie'}${y && y.note ? ' · ' + esc(y.note) : ''}</div></div>
      ${ico('next', 'sm')}</a>`;
  }
  const FOCUS = { football: 'Fußballer-Mix', hips: 'Hüfte & Leiste', hamstrings: 'Beinrückseite', back: 'Rücken', calves_ankles: 'Waden & Sprunggelenke', recovery: 'Regeneration', activation: 'Aktivierung' };
  const focusName = (f) => FOCUS[f] || f;

  async function decide(d, btn) {
    let note = '';
    if (d.decision) {
      note = window.prompt('Möchtest du etwas dazu sagen? (optional, z. B. „Bin erkältet“, „Nur 30 Minuten Zeit“, „Lieber Laufen“)', '');
      if (note === null) return;
    }
    const done = spin(btn, 'Plane …');
    try { await post('decide', { day: d.day, note }); toast('Neuer Plan ist da'); } catch (e) { toast(e.message, 5000); done(); return; }
    renderToday();
  }

  function drawIntraday(rows) {
    const c = C();
    const o = D.baseOptions();
    o.plugins.tooltip.callbacks = {
      label: (ctx) => `Ø ${fmt(ctx.parsed.y)} bpm`,
      afterLabel: (ctx) => `Spanne ${fmt(rows[ctx.dataIndex][2])}–${fmt(rows[ctx.dataIndex][3])} bpm`,
    };
    o.plugins.tooltip.filter = (item) => item.datasetIndex === 2;
    o.plugins.tooltip.displayColors = false;
    D.chart(document.getElementById('ch-hr'), {
      type: 'line',
      data: {
        labels: rows.map((r) => r[0]),
        datasets: [
          { data: rows.map((r) => r[3]), borderWidth: 0, pointRadius: 0, pointHoverRadius: 0, fill: false, tension: 0.3 },
          { data: rows.map((r) => r[2]), borderWidth: 0, pointRadius: 0, pointHoverRadius: 0, fill: '-1', backgroundColor: c.s1soft, tension: 0.3 },
          { data: rows.map((r) => r[1]), borderColor: c.s1, borderWidth: 2, pointRadius: 0, pointHoverRadius: 5, pointHoverBackgroundColor: c.s1, pointHoverBorderColor: c.surface, pointHoverBorderWidth: 2, tension: 0.3, fill: false },
        ],
      },
      options: o,
    });
  }

  // ------------------------------------------------------------------ Fußball-Fragen (Startseite / Profil)
  async function footballSheet(current, after) {
    let fb = current;
    if (fb === null) { try { fb = (await api('football')).football; } catch (e) { fb = null; } }
    fb = fb || { plays: true, season: 'saison', trainings: [{ weekday: 2, from: '19:00', to: '20:30' }, { weekday: 4, from: '19:00', to: '20:30' }], match: { weekday: 7, from: '15:00' }, position: '' };
    const wd = ['', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
    const wdSel = (name, val) => `<select name="${name}">${wd.slice(1).map((n, i) => `<option value="${i + 1}" ${Number(val) === i + 1 ? 'selected' : ''}>${n}</option>`).join('')}</select>`;
    const trRow = (t, i) => `<div class="row tr" style="margin-bottom:8px">${wdSel('wd' + i, t.weekday)}<input name="from${i}" type="time" value="${esc(t.from)}"><input name="to${i}" type="time" value="${esc(t.to || '')}"></div>`;
    sheet(`<h2>Dein Fußball</h2>
      <form id="fbForm">
        <label class="toggle-row" style="border:0;padding-top:0"><span>Ich spiele im Verein</span><input type="checkbox" name="plays" ${fb.plays ? 'checked' : ''}></label>
        <div id="fbMore">
          <label class="field"><span>Position (optional)</span><input name="position" value="${esc(fb.position || '')}" placeholder="z. B. Außenverteidiger"></label>
          <label class="field"><span>Gerade</span><select name="season">${[['saison', 'Saison läuft'], ['winterpause', 'Winterpause'], ['sommerpause', 'Sommerpause'], ['keine', 'Spiele gerade nicht']].map(([k, l]) => `<option value="${k}" ${fb.season === k ? 'selected' : ''}>${l}</option>`).join('')}</select></label>
          <div class="small secondary" style="margin:4px 0 6px">Mannschaftstraining (Tag, von, bis)</div>
          <div id="trList">${(fb.trainings || []).map(trRow).join('')}</div>
          <button type="button" class="linkbtn" id="addTr">${ico('plus', 'sm')}Trainingstag hinzufügen</button>
          <div class="small secondary" style="margin:12px 0 6px">Spieltag (meistens)</div>
          <div class="row" style="margin-bottom:8px">${wdSel('mwd', fb.match ? fb.match.weekday : 7)}<input name="mfrom" type="time" value="${esc(fb.match ? fb.match.from : '15:00')}"></div>
          <label class="toggle-row"><span>Kein fester Spieltag</span><input type="checkbox" name="nomatch" ${fb.match ? '' : 'checked'}></label>
          <label class="field" style="margin-top:8px"><span>Saisonende (optional – bis dahin wiederholen)</span><input name="season_end" type="date" value="${esc(fb.season_end || '')}"></label>
          <p class="small muted">Die Termine erscheinen jede Woche im Kalender. Einzelne Termine (z. B. Pokalspiel, Ausfall) änderst du im Kalender oder sagst es dem Coach.</p>
        </div>
        <div class="row" style="margin-top:12px"><button class="btn primary" type="submit">Speichern</button>${current === null ? '<button class="btn" type="button" id="fbSkip">Ich spiele nicht</button>' : ''}</div>
      </form>`, (el) => {
      const form = el.querySelector('#fbForm');
      const more = el.querySelector('#fbMore');
      const toggle = () => { more.hidden = !form.plays.checked; };
      form.plays.addEventListener('change', toggle); toggle();
      let n = (fb.trainings || []).length;
      el.querySelector('#addTr').onclick = () => { el.querySelector('#trList').insertAdjacentHTML('beforeend', trRow({ weekday: 3, from: '19:00', to: '20:30' }, n++)); };
      const skip = el.querySelector('#fbSkip');
      if (skip) skip.onclick = async () => { await post('football', { skip: true }); closeSheet(); if (after) after(); };
      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(form);
        const trainings = [];
        for (let i = 0; i < n; i++) if (fd.get('wd' + i) && fd.get('from' + i)) trainings.push({ weekday: Number(fd.get('wd' + i)), from: fd.get('from' + i), to: fd.get('to' + i) });
        const body = { plays: form.plays.checked, position: fd.get('position'), season: fd.get('season'), trainings,
          match: fd.get('nomatch') ? null : { weekday: Number(fd.get('mwd')), from: fd.get('mfrom') }, season_end: fd.get('season_end') };
        if (!body.plays) { await post('football', { plays: false, skip: false, season: 'keine' }); closeSheet(); toast('Gespeichert'); if (after) after(); return; }
        try { await post('football', body); closeSheet(); toast('Gespeichert – steht jetzt im Kalender'); if (after) after(); } catch (ex) { toast(ex.message, 5000); }
      });
    });
  }

  // Update 16: alte Startseite bleibt vollständig als „Tagesprotokoll“ (Mehr) erhalten
  D.register('tagebuch', renderToday);
  Object.assign(D, { footballSheet, focusName, FOCUS });
})();
