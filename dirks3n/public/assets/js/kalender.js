/* dirks3n – Kalender (Update 12)
 * Kopf mit Zeitraum, Pfeilen, „Diese Woche“ und Tag/Woche/Monat. Schnelleingabe in normalen Sätzen
 * („Zahnarzt Dienstag 16 Uhr“) mit Vorschau „Verstanden als: …“ (Parser im Browser, KI nur als Rückfall).
 * Raster 6–22 Uhr (frühere/spätere Stunden aufklappbar), Jetzt-Linie, Blöcke mit Verlauf und leuchtendem Rand,
 * erledigte Blöcke durchgestrichen. Tippen auf freie Stelle = neuer Termin (1 h, 15-min-Raster),
 * Tippen auf Block = Popover (iPad) bzw. Sheet (iPhone), Ziehen = verschieben/Länge ändern (mit Rückgängig).
 * iPhone hochkant: „Woche“ zeigt 3 Tage, quer und ab 700 px 7 Tage; ab 1100 px Seitenleiste rechts.
 */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, toast, api, post, ico, topbar, sheet, closeSheet, dayLabel, addDays, today, changeCard, bindChanges, spin, parseDay, isoDay } = D;
  const NL = window.D3NL;

  const HOUR = 52;            // Pixel pro Stunde im Raster
  const SNAP = 15;            // Minuten-Raster
  const VIEWS = [['day', 'Tag'], ['week', 'Woche'], ['month', 'Monat']];
  const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
  const WDS = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
  const CAT_ORDER = ['termin', 'sport', 'football_training', 'football_match', 'yoga', 'arbeit', 'other'];
  const CAT_LAYER = { termin: 'termin', other: 'termin', sport: 'training', football_training: 'football', football_match: 'football', yoga: 'yoga', arbeit: 'arbeit', lernen: 'lernen' };
  const DURS = [15, 30, 45, 60, 90, 120, 180];

  const store = {
    get(k, d) { try { const v = localStorage.getItem('d3-cal-' + k); return v == null ? d : JSON.parse(v); } catch (e) { return d; } },
    set(k, v) { try { localStorage.setItem('d3-cal-' + k, JSON.stringify(v)); } catch (e) { /* privat */ } },
  };
  const firstView = () => { const v = store.get('view', null); if (v) return ['day', 'week', 'month', 'year', 'list'].includes(v) ? v : 'week'; return window.innerWidth < 700 ? 'day' : 'week'; };
  const cal = state.cal || (state.cal = { view: firstView(), ref: today(), hidden: new Set(store.get('hidden', [])), early: false, late: false });
  let data = null;   // letzte Antwort von calendar_range
  let scrollTop = null;
  let inbox = null;  // Gedanken ohne Termin
  const pendingDel = new Map(); // key → Timer (Löschen mit Rückgängig)

  // ------------------------------------------------------------------ Hilfen
  const pad = (n) => String(n).padStart(2, '0');
  const minOf = (dt) => Number(dt.slice(11, 13)) * 60 + Number(dt.slice(14, 16));
  const hhmm = (m) => `${pad(Math.floor(m / 60) % 24)}:${pad(m % 60)}`;
  const mondayOf = (day) => { const d = parseDay(day); const wd = (d.getDay() + 6) % 7; return addDays(day, -wd); };
  const monthStart = (day) => day.slice(0, 8) + '01';
  const kw = (day) => { const d = parseDay(day); const t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate())); const n = t.getUTCDay() || 7; t.setUTCDate(t.getUTCDate() + 4 - n); const y0 = new Date(Date.UTC(t.getUTCFullYear(), 0, 1)); return Math.ceil(((t - y0) / 86400000 + 1) / 7); };
  const narrow = () => window.innerWidth < 700 && !(window.innerWidth > window.innerHeight && window.innerWidth >= 600);
  const weekCols = () => (narrow() ? 3 : 7);
  const tm = (s) => Number(String(s).slice(0, 2)) * 60 + Number(String(s).slice(3, 5)); // "HH:MM" → Minuten
  const hm = (m) => `${Math.floor(m / 60)}:${pad(Math.round(m % 60))}`;

  /** Tage, die das Raster zeigt */
  function gridDays() {
    if (cal.view === 'day') return [cal.ref];
    if (weekCols() === 3) return [cal.ref, addDays(cal.ref, 1), addDays(cal.ref, 2)];
    const m = mondayOf(cal.ref); return Array.from({ length: 7 }, (_, i) => addDays(m, i));
  }
  /** Zeitraum für die Abfrage: sichtbare Tage + ganze Woche (für Gewohnheiten, Zahlen, Lernpensum) */
  function fetchRange() {
    const ref = cal.ref;
    if (cal.view === 'month') { const s = mondayOf(monthStart(ref)); return [s, addDays(s, 41)]; }
    if (cal.view === 'year') return [ref.slice(0, 4) + '-01-01', ref.slice(0, 4) + '-12-31'];
    if (cal.view === 'list') return [ref, addDays(ref, 30)];
    const days = gridDays(); const m = mondayOf(ref);
    return [days[0] < m ? days[0] : m, days[days.length - 1] > addDays(m, 6) ? days[days.length - 1] : addDays(m, 6)];
  }
  function rangeTitle() {
    const d = parseDay(cal.ref);
    if (cal.view === 'year') return { big: String(d.getFullYear()), small: 'Jahr' };
    if (cal.view === 'month' || cal.view === 'list') return { big: MONTHS[d.getMonth()], small: String(d.getFullYear()) };
    if (cal.view === 'day') return { big: dayLabel(cal.ref, { weekday: 'short', day: 'numeric', month: 'short' }), small: `KW ${kw(cal.ref)} · ${d.getFullYear()}` };
    const days = gridDays(); const a = parseDay(days[0]); const b = parseDay(days[days.length - 1]);
    const big = a.getMonth() === b.getMonth() ? `${a.getDate()}.–${b.getDate()}. ${MONTHS[a.getMonth()].slice(0, 3)}` : `${a.getDate()}. ${MONTHS[a.getMonth()].slice(0, 3)} – ${b.getDate()}. ${MONTHS[b.getMonth()].slice(0, 3)}`;
    return { big, small: `KW ${kw(days[0])} · ${b.getFullYear()}` };
  }
  const todayLabel = () => (cal.view === 'month' ? 'Dieser Monat' : cal.view === 'week' && weekCols() === 7 ? 'Diese Woche' : 'Heute');
  function shift(dir) {
    const r = cal.ref;
    if (cal.view === 'day') cal.ref = addDays(r, dir);
    else if (cal.view === 'week') cal.ref = addDays(r, (weekCols() === 3 ? 3 : 7) * dir);
    else if (cal.view === 'list') cal.ref = addDays(r, 30 * dir);
    else if (cal.view === 'month') { const d = parseDay(monthStart(r)); d.setMonth(d.getMonth() + dir); cal.ref = isoDay(d); }
    else { const d = parseDay(r); d.setFullYear(d.getFullYear() + dir); cal.ref = isoDay(d); }
    keepScroll();
    render();
  }
  const keepScroll = () => { const sc = document.querySelector('.cal-scroll'); scrollTop = sc ? sc.scrollTop : null; };
  const visible = (e) => !cal.hidden.has(e.layer) && !pendingDel.has(e.key);
  const eventsOn = (day) => (data ? data.events : []).filter((e) => visible(e) && e.start_at.slice(0, 10) <= day && (e.end_at.slice(0, 10) > day || (e.end_at.slice(0, 10) === day && e.start_at.slice(0, 10) === day) || (e.all_day && e.start_at.slice(0, 10) === day)));
  const timedOn = (day) => eventsOn(day).filter((e) => !e.all_day && e.start_at.slice(0, 10) === day);
  const alldayOn = (day) => eventsOn(day).filter((e) => e.all_day || (e.start_at.slice(0, 10) !== e.end_at.slice(0, 10) && e.start_at.slice(0, 10) !== day));
  const feel = (el) => { try { navigator.vibrate?.(8); } catch (e) { /* egal */ } if (el) { el.classList.remove('check-pop'); void el.offsetWidth; el.classList.add('check-pop'); } };
  const find = (key) => data.events.find((e) => e.key === key);
  const seen = (k) => ((state.ui && state.ui.seen) || []).includes(k);
  const markSeen = (k) => { const s = [...new Set([...((state.ui && state.ui.seen) || []), k])]; state.ui = { ...(state.ui || {}), seen: s }; post('ui_prefs', { seen: s }).catch(() => {}); };

  // Stunden-Fenster: 6–22 Uhr, aufklappbar
  const H0 = () => (cal.early ? 0 : 6);
  const H1 = () => (cal.late ? 24 : 22);
  const topOf = (min) => (min - H0() * 60) / 60 * HOUR;

  // ------------------------------------------------------------------ Seite
  async function render() {
    const [from, to] = fetchRange();
    const first = !document.getElementById('calRoot');
    if (first) $app.innerHTML = topbar() + `<div class="cal2"><div class="skel" style="height:64px;margin-bottom:12px"></div><div class="skel" style="height:56px;margin-bottom:12px"></div><div class="skel" style="height:520px"></div></div>`;
    try {
      const [cr, sc] = await Promise.all([api('calendar_range', { params: { from, to, pending: 1 } }), api('schedule').catch(() => null)]);
      data = cr; data.schedule = sc;
      if (inbox === null) api('cal_inbox').then((r) => { inbox = r.items || []; const box = document.getElementById('calInbox'); if (box) box.outerHTML = inboxCard(); bindSide(); }).catch(() => { inbox = []; });
    } catch (e) {
      $app.innerHTML = `${topbar()}<div class="state err"><span class="ib">${ico('warn')}</span><b>Kalender nicht geladen</b><div class="small secondary">${esc(e.message)}</div><button class="btn sm" id="calRetry">${ico('refresh', 'sm')}Nochmal</button></div>`;
      document.getElementById('calRetry').onclick = render;
      return;
    }
    const conflicts = data.events.filter((e) => visible(e) && e.conflicts.length && e.start_at.slice(0, 10) >= today());
    const pending = data.pending || [];
    const t = rangeTitle();
    const isGrid = cal.view === 'day' || cal.view === 'week';
    $app.innerHTML = `${topbar()}<div id="calRoot" class="cal2" data-area="cal">
      <header class="cal-head2">
        <div class="cal-range"><h1 id="calTitle" ${cal.view === 'month' ? 'role="button" tabindex="0" aria-label="Jahresansicht"' : ''}>${esc(t.big)}</h1><span class="cal-kw">${esc(t.small)}</span></div>
        <div class="cal-nav">
          <button class="iconbtn" id="calPrev" aria-label="Zurück">${ico('prev')}</button>
          <button class="pill" id="calToday">${todayLabel()}</button>
          <button class="iconbtn" id="calNext" aria-label="Weiter">${ico('next')}</button>
        </div>
        <div class="cal-tools">
          <div class="segment sm cal-views" role="group" aria-label="Ansicht">${VIEWS.map(([k, l]) => `<button data-view="${k}" aria-pressed="${cal.view === k}">${l}</button>`).join('')}</div>
          <button class="iconbtn" id="calList" aria-label="Liste der nächsten 30 Tage" aria-pressed="${cal.view === 'list'}">${ico('list')}</button>
          <button class="iconbtn" id="calDump" aria-label="Gedanken ausleeren">${ico('inbox')}</button>
          <button class="iconbtn" id="calMore" aria-label="Kalender-Einstellungen">${ico('settings')}</button>
        </div>
      </header>
      <form class="cal-quick" id="calQuickF" autocomplete="off">
        <span class="ib" aria-hidden="true">${ico('calplus')}</span>
        <input id="calQuick" type="text" enterkeyhint="done" maxlength="300" placeholder="${window.innerWidth < 560 ? 'Zahnarzt Dienstag 16 Uhr …' : 'Schreib es, wie du es sagen würdest: Zahnarzt Dienstag 16 Uhr'}" aria-label="Neuer Termin in einem Satz. Schreib es, wie du es sagen würdest, zum Beispiel: Zahnarzt Dienstag 16 Uhr" aria-describedby="calQPrev">
        <button class="iconbtn accent" type="submit" aria-label="Termin anlegen">${ico('plus')}</button>
        <div class="cal-qprev" id="calQPrev" aria-live="polite" hidden></div>
      </form>
      ${!seen('cal_hint') ? `<div class="hint" id="calHint">${ico('info', 'sm')}<span><b>So geht's:</b> Freie Stelle antippen = neuer Termin. Termin gedrückt halten und ziehen = verschieben, unterer Rand = Länge. Oder oben einfach hinschreiben.</span><button class="pill ghost" type="button" id="calHintOk">Verstanden</button></div>` : ''}
      <div class="cal-alerts">
        ${pending.length ? `<button class="cal-conflict cal-pending" id="calPend">${ico('spark', 'sm')}<span>${pending.length === 1 ? 'Ein Vorschlag vom Coach' : `${pending.length} Vorschläge vom Coach`} – ansehen</span>${ico('next', 'sm')}</button>` : ''}
        ${plannerButton(data.schedule, 'calPlan')}
        ${conflicts.length ? `<button class="cal-conflict" id="calConf">${ico('warn', 'sm')}<span>${conflicts.length === 2 ? 'Eine Überschneidung' : `${Math.ceil(conflicts.length / 2)} Überschneidungen`} ab heute – als Hinweis, nichts wird verschoben</span>${ico('next', 'sm')}</button>` : ''}
        ${isGrid ? learnCheck() : ''}
      </div>
      <div class="cal-main ${isGrid ? 'has-side' : ''}">
        <div class="cal-center"><div id="calBody" class="cal-body">${body()}</div></div>
        ${isGrid ? `<aside class="cal-side">${sideCards()}</aside>` : ''}
      </div>
    </div>`;
    bind();
  }

  function body() {
    if (cal.view === 'week' || cal.view === 'day') return (cal.view === 'day' || weekCols() === 3 ? dayStrip() : '') + gridView(gridDays());
    if (cal.view === 'month') return monthView();
    if (cal.view === 'year') return yearView();
    return listView();
  }

  // ------------------------------------------------------------------ Lernpensum live prüfen
  function learnCheck() {
    const l = data.learn;
    if (!l || (!l.target && !l.planned)) return '';
    const diff = l.target ? l.planned - l.target : 0;
    const cls = !l.target ? '' : diff >= 0 ? 'ok' : diff >= -30 ? 'warn' : 'bad';
    const txt = l.target
      ? (diff >= 0 ? `Lernen diese Woche: ${hm(l.planned)} h im Kalender, Pensum ${hm(l.target)} h – passt.` : `Lernen diese Woche: ${hm(l.planned)} h im Kalender, Pensum ${hm(l.target)} h – es fehlen ${hm(-diff)} h.`)
      : `Lernen diese Woche: ${hm(l.planned)} h im Kalender (noch kein Pensum vom Sonntag).`;
    return `<a class="cal-learn ${cls}" href="#/lernen">${ico('book', 'sm')}<span>${esc(txt)}</span><span class="small muted">${hm(l.done)} h erledigt</span></a>`;
  }

  // ------------------------------------------------------------------ Seitenkarten: Gewohnheiten, Woche in Zahlen, Gedanken, Ebenen
  function sideCards() {
    return `${habitsCard()}${numbersCard()}${inboxCard()}
      <section class="bcard cal-layers2"><div class="lbl"><span class="ib">${ico('sliders')}</span>Ebenen</div>
        <div class="pills">${Object.entries(data.layers).map(([k, l]) => `<button class="pill layer l-${k}" data-layer="${k}" aria-pressed="${!cal.hidden.has(k)}"><i></i>${esc(l)}</button>`).join('')}</div></section>`;
  }
  function weekDays() { const m = mondayOf(cal.ref); return Array.from({ length: 7 }, (_, i) => addDays(m, i)); }
  function habitsCard() {
    const hs = data.habits || [];
    const days = weekDays();
    if (!hs.length) return `<section class="bcard is-empty" data-area="habits"><div class="lbl"><span class="ib">${ico('habit')}</span>Gewohnheiten diese Woche</div><p class="bsub" style="margin:0">Noch keine Gewohnheiten.</p><div class="bc-foot"><a class="pill" href="#/gewohnheiten">${ico('plus', 'sm')}Anlegen</a></div></section>`;
    return `<section class="bcard" data-area="habits"><div class="lbl"><span class="ib">${ico('habit')}</span>Gewohnheiten diese Woche<a class="lbl-r" href="#/gewohnheiten">Alle</a></div>
      <div class="hw-head" aria-hidden="true"><span></span>${days.map((d) => `<span class="${d === today() ? 'today' : ''}">${WDS[(parseDay(d).getDay() + 6) % 7]}</span>`).join('')}</div>
      ${hs.slice(0, 8).map((h) => `<div class="hw-row"><span class="hw-n">${esc(h.name)}</span>${days.map((d) => { const st = h.days[d] || ''; return `<i class="hw-d ${st}" title="${esc(dayLabel(d, { weekday: 'short', day: 'numeric', month: 'numeric' }))}: ${st === 'done' ? 'erledigt' : st === 'due' ? 'offen' : 'nicht dran'}"></i>`; }).join('')}</div>`).join('')}
    </section>`;
  }
  function numbersCard() {
    const days = weekDays();
    const ev = (data.events || []).filter((e) => !pendingDel.has(e.key) && e.start_at.slice(0, 10) >= days[0] && e.start_at.slice(0, 10) <= days[6]);
    const len = (e) => (e.all_day ? 0 : Math.max(0, (new Date(e.end_at.replace(' ', 'T')) - new Date(e.start_at.replace(' ', 'T'))) / 60000));
    const sum = (f) => Math.round(ev.filter(f).reduce((a, e) => a + len(e), 0));
    const termine = ev.filter((e) => ['termin', 'extern', 'arbeit'].includes(e.layer)).length;
    const train = sum((e) => ['training', 'football', 'yoga'].includes(e.layer));
    const learn = sum((e) => e.layer === 'lernen');
    const freeEve = days.filter((d) => !ev.some((e) => !e.all_day && e.start_at.slice(0, 10) === d && minOf(e.end_at) > 18 * 60 && e.layer !== 'lernen')).length;
    const cell = (v, unit, label) => `<div class="wn"><div class="bignum sm">${v}<span class="unit">${unit}</span></div><div class="bsub">${label}</div></div>`;
    return `<section class="bcard" data-area="stats"><div class="lbl"><span class="ib">${ico('chart')}</span>Die Woche in Zahlen</div>
      <div class="wn-grid">${cell(`<span data-count="${termine}">${termine}</span>`, '', 'Termine')}${cell(hm(train), 'h', 'Training')}${cell(hm(learn), 'h', 'Lernen')}${cell(`<span data-count="${freeEve}">${freeEve}</span>`, '', 'freie Abende')}</div></section>`;
  }
  function inboxCard() {
    const it = inbox || [];
    const grp = (b, label) => { const xs = it.filter((x) => x.bucket === b); return xs.length ? `<div class="bsub">${label}</div><ul class="list2 ib-list">${xs.map((x) => `<li><span class="grow t">${esc(x.text)}</span><button class="iconbtn" data-plan="${esc(x.id)}" aria-label="${esc(x.text)} einplanen">${ico('calplus', 'sm')}</button><button class="iconbtn" data-drop="${esc(x.id)}" aria-label="${esc(x.text)} entfernen">${ico('x', 'sm')}</button></li>`).join('')}</ul>` : ''; };
    return `<section class="bcard ${it.length ? '' : 'is-empty'}" id="calInbox" data-area="coach"><div class="lbl"><span class="ib">${ico('inbox')}</span>Gedanken ohne Termin<button class="lbl-r" type="button" id="calDump2">Ausleeren</button></div>
      ${it.length ? grp('woche', 'Diese Woche') + grp('spaeter', 'Später') : '<p class="bsub" style="margin:0">Alles, was dir im Kopf herumgeht: aufschreiben, sortieren, später einplanen.</p>'}</section>`;
  }

  // ------------------------------------------------------------------ Zeitraster (Tag / 3 Tage / Woche)
  function dayStrip() {
    const m = mondayOf(cal.ref);
    const days = gridDays();
    return `<div class="cal-strip" role="group" aria-label="Woche">${Array.from({ length: 7 }, (_, i) => { const d = addDays(m, i); const n = eventsOn(d).length;
      return `<button data-goday="${d}" class="${days.includes(d) ? 'on' : ''} ${d === today() ? 'today' : ''}" aria-label="${esc(dayLabel(d))}"><span>${WDS[i]}</span><b>${parseDay(d).getDate()}</b><i class="${n ? 'has' : ''}"></i></button>`; }).join('')}</div>`;
  }

  function lanes(list) {
    // Überlappende Termine nebeneinander: Gruppen bilden, Spalten verteilen
    const items = list.map((e) => ({ e, s: minOf(e.start_at) - (e.travel_min || 0), en: Math.max(minOf(e.start_at) + 15, e.end_at.slice(0, 10) > e.start_at.slice(0, 10) ? 1440 : minOf(e.end_at)) }))
      .sort((a, b) => a.s - b.s || b.en - a.en);
    const out = [];
    let group = []; let groupEnd = -1;
    const flush = () => {
      const cols = [];
      group.forEach((it) => { let c = cols.findIndex((end) => end <= it.s); if (c < 0) { c = cols.length; cols.push(0); } cols[c] = it.en; it.col = c; });
      group.forEach((it) => { it.cols = cols.length; out.push(it); });
      group = []; groupEnd = -1;
    };
    items.forEach((it) => { if (group.length && it.s >= groupEnd) flush(); group.push(it); groupEnd = Math.max(groupEnd, it.en); });
    if (group.length) flush();
    return out;
  }

  function evBox(it, day) {
    const e = it.e;
    const start = Math.max(minOf(e.start_at), H0() * 60);
    const end = Math.min(e.end_at.slice(0, 10) > day ? 1440 : minOf(e.end_at), H1() * 60);
    if (end <= start) return '';
    const top = topOf(start);
    const h = Math.max(22, (end - start) / 60 * HOUR - 2);
    const tr = Math.min((e.travel_min || 0) / 60 * HOUR, top);
    const w = 100 / it.cols;
    const short = h < 40;
    const pin = e.layer === 'lernen' && e.pinned ? `<span class="cev-pin" title="Von dir verschoben – bleibt fest">${ico('pin', 'sm')}</span>` : '';
    return `<div class="cev l-${e.layer} ${e.conflicts.length ? 'conflict' : ''} ${e.movable ? 'movable' : ''} ${e.done ? 'done' : ''}" data-key="${esc(e.key)}" role="button" tabindex="0"
      aria-label="${esc(e.title)}, ${esc(e.start_at.slice(11, 16))} bis ${esc(e.end_at.slice(11, 16))}${e.done ? ', erledigt' : ''}${e.conflicts.length ? ', überschneidet sich' : ''}"
      style="top:${top}px;height:${h}px;left:calc(${it.col * w}% + 2px);width:calc(${w}% - 4px)">
      ${tr ? `<div class="cev-travel" style="height:${tr}px;top:-${tr}px" title="Wegzeit ${e.travel_min} min"></div>` : ''}
      <div class="cev-in">${pin}<b>${esc(e.title)}</b>${short ? '' : `<span>${esc(e.start_at.slice(11, 16))}–${esc(e.end_at.slice(11, 16))}${e.location ? ' · ' + esc(e.location) : ''}</span>`}</div>
      ${e.movable ? '<div class="rs" aria-hidden="true"></div>' : ''}
    </div>`;
  }

  function gridView(days) {
    const isDay = days.length === 1;
    const h0 = H0(); const h1 = H1();
    const hours = Array.from({ length: h1 - h0 }, (_, i) => { const h = h0 + i; return `<div class="hl" style="top:${i * HOUR}px"><span>${i ? pad(h) + ':00' : ''}</span></div>`; }).join('');
    const habitPills = (d) => (data.habits || []).filter((h) => h.days[d] === 'due' || h.days[d] === 'done').slice(0, 3)
      .map((h) => `<button class="cad hab ${h.days[d] === 'done' ? 'is-done' : ''}" data-habit="${h.id}" data-day="${d}" aria-pressed="${h.days[d] === 'done'}" aria-label="${esc(h.name)} ${h.days[d] === 'done' ? 'erledigt' : 'abhaken'}">${h.days[d] === 'done' ? ico('check', 'sm') : ''}${esc(h.name)}</button>`).join('');
    const allday = days.map((d) => alldayOn(d).map((e) => `<button class="cad l-${e.layer} ${e.done ? 'is-done' : ''}" data-key="${esc(e.key)}">${esc(e.title)}</button>`).join('') + habitPills(d));
    const fb = (d) => (data.days[d] || {}).football;
    const before = days.reduce((n, d) => n + timedOn(d).filter((e) => minOf(e.start_at) < h0 * 60 && (e.end_at.slice(0, 10) > d || minOf(e.end_at) <= h0 * 60)).length, 0);
    const after = days.reduce((n, d) => n + timedOn(d).filter((e) => minOf(e.start_at) >= h1 * 60).length, 0);
    const nowM = new Date().getHours() * 60 + new Date().getMinutes();
    const showNow = days.includes(today()) && nowM >= h0 * 60 && nowM < h1 * 60;
    return `<div class="cal-grid-wrap ${isDay ? 'is-day' : ''}" style="--cols:${days.length}">
      ${isDay ? '' : `<div class="cal-dh"><span></span>${days.map((d) => `<button class="${d === today() ? 'today' : ''}" data-goday="${d}" aria-label="${esc(dayLabel(d))}"><span>${WDS[(parseDay(d).getDay() + 6) % 7]}</span><b>${parseDay(d).getDate()}</b></button>`).join('')}</div>`}
      ${allday.some((x) => x) || days.some(fb) ? `<div class="cal-ad"><span class="small muted">ganzt.</span>${days.map((d, i) => `<div>${fb(d) ? `<span class="fbtag">${esc(fb(d))}</span>` : ''}${allday[i]}</div>`).join('')}</div>` : ''}
      <button class="cal-more-h" id="calEarly" type="button">${ico('up', 'sm')}${cal.early ? 'Frühe Stunden ausblenden' : `Frühere Stunden${before ? ` · ${before} Termin${before === 1 ? '' : 'e'}` : ''}`}</button>
      <div class="cal-scroll" tabindex="0" aria-label="Tagesansicht, scrollbar"><div class="cal-grid" style="height:${(h1 - h0) * HOUR}px">
        ${hours}
        ${days.map((d) => `<div class="cal-col ${d === today() ? 'today' : ''} ${d < today() ? 'past' : ''}" data-day="${d}">${lanes(timedOn(d)).map((it) => evBox(it, d)).join('')}</div>`).join('')}
        ${showNow ? `<div class="nowline" id="nowLine" style="top:${topOf(nowM)}px;--ci:${days.indexOf(today())}"><i></i></div>` : ''}
      </div></div>
      <button class="cal-more-h" id="calLate" type="button">${ico('down', 'sm')}${cal.late ? 'Späte Stunden ausblenden' : `Spätere Stunden${after ? ` · ${after} Termin${after === 1 ? '' : 'e'}` : ''}`}</button>
    </div>`;
  }

  // ------------------------------------------------------------------ Monat / Jahr / Liste
  function monthView() {
    const s = mondayOf(monthStart(cal.ref));
    const mon = cal.ref.slice(0, 7);
    return `<div class="cal-month"><div class="mh">${WDS.map((w) => `<span>${w}</span>`).join('')}</div><div class="mg">${Array.from({ length: 42 }, (_, i) => {
      const d = addDays(s, i); const list = eventsOn(d);
      return `<button class="mc ${d.slice(0, 7) !== mon ? 'out' : ''} ${d === today() ? 'today' : ''}" data-goday="${d}" aria-label="${esc(dayLabel(d))}, ${list.length} Einträge"><b>${parseDay(d).getDate()}</b>
        ${list.slice(0, 3).map((e) => `<span class="mchip l-${e.layer} ${e.conflicts.length ? 'conflict' : ''} ${e.done ? 'is-done' : ''}">${esc(e.title)}</span>`).join('')}${list.length > 3 ? `<span class="more">+${list.length - 3}</span>` : ''}</button>`;
    }).join('')}</div></div>`;
  }

  function yearView() {
    const y = Number(cal.ref.slice(0, 4));
    const has = new Set();
    data.events.filter(visible).forEach((e) => has.add(e.start_at.slice(0, 10)));
    return `<div class="cal-year">${MONTHS.map((m, mi) => {
      const first = `${y}-${pad(mi + 1)}-01`; const s = mondayOf(first);
      return `<button class="ym" data-gomonth="${first}"><b class="${today().slice(0, 7) === first.slice(0, 7) ? 'cur' : ''}">${m}</b><div class="yg">${Array.from({ length: 42 }, (_, i) => {
        const d = addDays(s, i);
        return d.slice(0, 7) === first.slice(0, 7) ? `<i class="${d === today() ? 'today' : ''} ${has.has(d) ? 'has' : ''}">${parseDay(d).getDate()}</i>` : '<i></i>';
      }).join('')}</div></button>`;
    }).join('')}</div>`;
  }

  function listView() {
    const out = [];
    for (let i = 0; i <= 30; i++) {
      const d = addDays(cal.ref, i); const list = eventsOn(d);
      if (!list.length) continue;
      out.push(`<div class="sec"><span>${esc(dayLabel(d, { weekday: 'long', day: 'numeric', month: 'long' }))}${d === today() ? ' · heute' : ''}</span>${(data.days[d] || {}).football ? `<span class="fbtag">${esc(data.days[d].football)}</span>` : ''}</div>
        <div class="group">${list.map((e) => `<button class="cell evrow ${e.done ? 'is-done' : ''}" data-key="${esc(e.key)}"><span class="lbar l-${e.layer}"></span>
          <div class="grow"><div class="tt">${esc(e.title)}</div><div class="st">${esc(data.layers[e.layer])}${e.location ? ' · ' + esc(e.location) : ''}${e.conflicts.length ? ` · <span class="bad">überschneidet sich mit ${esc(e.conflicts[0])}</span>` : ''}</div></div>
          <div class="tm">${e.all_day ? '<b>ganztägig</b>' : `<b>${esc(e.start_at.slice(11, 16))}</b>${esc(e.end_at.slice(11, 16))}`}</div></button>`).join('')}</div>`);
    }
    return out.length ? out.join('') : `<div class="state">${ico('calendar')}<b>Nichts geplant</b><span class="small secondary">In den nächsten 30 Tagen stehen keine Einträge an.</span></div>`;
  }

  // ------------------------------------------------------------------ Bedienung
  function setView(v) { cal.view = v; store.set('view', v); keepScroll(); render(); }
  function bind() {
    document.querySelectorAll('[data-view]').forEach((b) => b.addEventListener('click', () => setView(b.dataset.view)));
    document.getElementById('calList').onclick = () => setView(cal.view === 'list' ? 'week' : 'list');
    document.getElementById('calPrev').onclick = () => shift(-1);
    document.getElementById('calNext').onclick = () => shift(1);
    document.getElementById('calToday').onclick = () => { cal.ref = today(); scrollTop = null; render(); };
    document.getElementById('calMore').onclick = settingsSheet;
    document.getElementById('calDump').onclick = dumpSheet;
    const ti = document.getElementById('calTitle');
    if (ti && cal.view === 'month') { const go = () => setView('year'); ti.onclick = go; ti.onkeydown = (e) => { if (e.key === 'Enter') go(); }; }
    const hint = document.getElementById('calHintOk');
    if (hint) hint.onclick = () => { markSeen('cal_hint'); document.getElementById('calHint').remove(); };
    const cf = document.getElementById('calConf');
    if (cf) cf.onclick = () => { cal.ref = today(); setView('list'); };
    const pl = document.getElementById('calPlan');
    if (pl) pl.onclick = () => plannerSheet(data.schedule, render);
    const pd = document.getElementById('calPend');
    if (pd) pd.onclick = () => sheet(`<h2>Vorschläge vom Coach</h2><p class="small muted">Erst wenn du übernimmst, ändert sich dein Plan.</p>${(data.pending || []).map((c) => changeCard(c, { compact: true })).join('')}`,
      (root) => bindChanges(root, () => { closeSheet(); render(); }));
    bindQuick();
    bindBody();
    bindSide();
    state.onRefresh = render;
    bindKeys();
  }

  function bindSide() {
    document.querySelectorAll('[data-layer]').forEach((b) => { b.onclick = () => {
      const k = b.dataset.layer; if (cal.hidden.has(k)) cal.hidden.delete(k); else cal.hidden.add(k);
      store.set('hidden', [...cal.hidden]); b.setAttribute('aria-pressed', !cal.hidden.has(k));
      keepScroll(); document.getElementById('calBody').innerHTML = body(); bindBody();
    }; });
    const d2 = document.getElementById('calDump2');
    if (d2) d2.onclick = dumpSheet;
    document.querySelectorAll('[data-plan]').forEach((b) => { b.onclick = () => {
      const it = (inbox || []).find((x) => x.id === b.dataset.plan); if (!it) return;
      const p = NL ? NL.parse(it.text) : { title: it.text };
      eventSheet(null, { title: p.title || it.text, day: p.day || (cal.ref >= today() ? cal.ref : today()), from: p.from, to: p.to, all_day: p.all_day && !!p.day, inboxId: it.id });
    }; });
    document.querySelectorAll('[data-drop]').forEach((b) => { b.onclick = () => {
      const before = [...(inbox || [])];
      inbox = before.filter((x) => x.id !== b.dataset.drop);
      saveInbox();
      toast('Entfernt', { undo: () => { inbox = before; saveInbox(); } });
    }; });
  }
  function saveInbox() {
    const box = document.getElementById('calInbox'); if (box) box.outerHTML = inboxCard();
    bindSide();
    return post('cal_inbox', { items: inbox }).then((r) => { inbox = r.items; }).catch((e) => toast(e.message, 4000));
  }

  function bindBody() {
    document.querySelectorAll('[data-goday]').forEach((b) => b.addEventListener('click', () => { cal.ref = b.dataset.goday; if (cal.view !== 'week' || weekCols() === 7) { cal.view = 'day'; store.set('view', 'day'); } keepScroll(); render(); }));
    document.querySelectorAll('[data-gomonth]').forEach((b) => b.addEventListener('click', () => { cal.ref = b.dataset.gomonth; setView('month'); }));
    document.querySelectorAll('.cad[data-key], .evrow[data-key]').forEach((b) => b.addEventListener('click', () => openEvent(b.dataset.key, b)));
    document.querySelectorAll('.cad[data-habit]').forEach((b) => b.addEventListener('click', () => toggleHabit(b)));
    document.querySelectorAll('.cev').forEach((b) => b.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openEvent(b.dataset.key, b); } }));
    const ce = document.getElementById('calEarly'); if (ce) ce.onclick = () => { cal.early = !cal.early; keepScroll(); document.getElementById('calBody').innerHTML = body(); bindBody(); };
    const cl = document.getElementById('calLate'); if (cl) cl.onclick = () => { cal.late = !cal.late; keepScroll(); document.getElementById('calBody').innerHTML = body(); bindBody(); };
    swipe(document.getElementById('calBody'));
    const sc = document.querySelector('.cal-scroll');
    if (sc) {
      const now = new Date().getHours() * 60 + new Date().getMinutes();
      const target = scrollTop != null ? scrollTop : Math.max(0, topOf(document.getElementById('nowLine') ? now - 90 : Math.max(H0() * 60, 8 * 60)));
      sc.scrollTop = target;
      scrollTop = null;
      gridPointer(sc);
      tickNow();
    }
  }

  async function toggleHabit(b) {
    const done = b.getAttribute('aria-pressed') !== 'true';
    b.setAttribute('aria-pressed', String(done)); b.classList.toggle('is-done', done); feel(b);
    const h = (data.habits || []).find((x) => x.id === Number(b.dataset.habit));
    if (h) h.days[b.dataset.day] = done ? 'done' : 'due';
    try { await post('habit_log', { day: b.dataset.day, id: Number(b.dataset.habit), done }); }
    catch (e) { toast(e.message, 4000); if (h) h.days[b.dataset.day] = done ? 'due' : 'done'; }
    keepScroll(); document.getElementById('calBody').innerHTML = body(); bindBody();
    const side = document.querySelector('.cal-side'); if (side) { side.innerHTML = sideCards(); bindSide(); }
  }

  /** Jetzt-Linie jede Minute nachziehen */
  function tickNow() {
    clearInterval(tickNow.t);
    tickNow.t = setInterval(() => {
      const l = document.getElementById('nowLine');
      if (!l) { clearInterval(tickNow.t); return; }
      l.style.top = `${topOf(new Date().getHours() * 60 + new Date().getMinutes())}px`;
    }, 60000);
    D.onLeave(() => clearInterval(tickNow.t));
  }

  /** Waagerecht wischen = vor/zurück blättern */
  function swipe(el) {
    if (!el) return;
    let x0 = null; let y0 = 0;
    el.addEventListener('touchstart', (e) => { if (drag) return; x0 = e.touches[0].clientX; y0 = e.touches[0].clientY; }, { passive: true });
    el.addEventListener('touchend', (e) => {
      if (x0 == null || drag || dragDone) { x0 = null; return; }
      const dx = e.changedTouches[0].clientX - x0; const dy = e.changedTouches[0].clientY - y0;
      if (x0 < 24) { x0 = null; return; } // Wischen vom linken Rand = Zurück (App-weit)
      x0 = null;
      if (Math.abs(dx) > 70 && Math.abs(dx) > Math.abs(dy) * 1.6) shift(dx < 0 ? 1 : -1);
    }, { passive: true });
  }

  /** Tastatur (iPad mit Tastatur, Mac): Pfeile blättern, T = heute, N oder Cmd+N = neuer Termin, Cmd+K = Schnelleingabe */
  function bindKeys() {
    if (bindKeys.on) return;
    bindKeys.on = true;
    const h = (e) => {
      if (!document.getElementById('calRoot') || document.querySelector('.sheet, .popover, .dlg')) return;
      const typing = /^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement?.tagName || '');
      const mod = e.metaKey || e.ctrlKey;
      if (mod && e.key.toLowerCase() === 'k') { e.preventDefault(); document.getElementById('calQuick')?.focus(); return; }
      if (mod && e.key.toLowerCase() === 'n') { e.preventDefault(); eventSheet(null, { day: cal.ref >= today() ? cal.ref : today() }); return; }
      if (typing || mod || e.altKey) return;
      if (e.key === 'ArrowLeft') shift(-1);
      else if (e.key === 'ArrowRight') shift(1);
      else if (e.key === 't' || e.key === 'T') { cal.ref = today(); render(); }
      else if (e.key === 'n' || e.key === 'N') eventSheet(null, { day: cal.ref >= today() ? cal.ref : today() });
    };
    document.addEventListener('keydown', h);
    D.onLeave(() => { document.removeEventListener('keydown', h); bindKeys.on = false; });
  }

  // ------------------------------------------------------------------ Ziehen & Antippen im Raster
  let drag = null; let dragDone = false;
  document.addEventListener('touchmove', (e) => { if (drag && drag.active) e.preventDefault(); }, { passive: false });
  document.addEventListener('click', (e) => { if (dragDone && e.target.closest('.cal-grid')) { e.stopPropagation(); e.preventDefault(); } }, true);

  function gridPointer(sc) {
    const grid = sc.querySelector('.cal-grid');
    const cols = [...grid.querySelectorAll('.cal-col')];
    const colAt = (x) => cols.find((c) => { const r = c.getBoundingClientRect(); return x >= r.left && x < r.right; }) || null;
    const minAt = (y) => { const r = grid.getBoundingClientRect(); return Math.max(H0() * 60, Math.min(H1() * 60 - SNAP, H0() * 60 + Math.floor((y - r.top) / HOUR * 60 / SNAP) * SNAP)); };
    let auto = 0;
    const autoScroll = (st) => {
      cancelAnimationFrame(auto);
      const r = sc.getBoundingClientRect();
      const edge = 44; const y = st.lastY;
      const v = y < r.top + edge ? -Math.ceil((r.top + edge - y) / 4) : y > r.bottom - edge ? Math.ceil((y - (r.bottom - edge)) / 4) : 0;
      if (!v || drag !== st || !st.active) return;
      sc.scrollTop += v;
      update(st);
      auto = requestAnimationFrame(() => autoScroll(st));
    };
    const update = (st) => {
      const el = st.evEl;
      const dy = st.lastY - st.y + (sc.scrollTop - st.scroll0);
      const dMin = Math.round(dy / HOUR * 60 / SNAP) * SNAP;
      st.dMin = dMin;
      if (st.resize) el.style.height = `${Math.max(HOUR / 4, st.origH + dMin / 60 * HOUR)}px`;
      else el.style.top = `${st.origTop + dMin / 60 * HOUR}px`;
      const s = st.resize ? minOf(st.ev.start_at) : Math.max(0, minOf(st.ev.start_at) + dMin);
      const len = minOf(st.ev.end_at) - minOf(st.ev.start_at);
      const en = st.resize ? Math.max(s + SNAP, minOf(st.ev.end_at) + dMin) : s + len;
      el.dataset.time = `${hhmm(s)}–${hhmm(Math.min(en, 1439))}`;
    };

    grid.addEventListener('pointerdown', (e) => {
      if (e.button > 0) return;
      dragDone = false;
      const evEl = e.target.closest('.cev');
      const resize = !!e.target.closest('.rs');
      const st = { x: e.clientX, y: e.clientY, lastY: e.clientY, t: Date.now(), evEl, resize, moved: false, active: false, pid: e.pointerId, touch: e.pointerType === 'touch' };
      drag = st;
      if (evEl && evEl.classList.contains('movable')) {
        const startDrag = () => {
          if (drag !== st || st.moved) return;
          const ev = find(evEl.dataset.key);
          if (!ev) return;
          st.active = true; st.ev = ev; st.scroll0 = sc.scrollTop;
          st.origTop = parseFloat(evEl.style.top); st.origH = parseFloat(evEl.style.height);
          st.dMin = 0;
          evEl.classList.add('dragging'); feel(evEl);
          try { grid.setPointerCapture(st.pid); } catch (x) { /* egal */ }
        };
        // Maus: sofort ziehen; Finger: kurz gedrückt halten (sonst scrollt man)
        if (resize || !st.touch) st.timer = setTimeout(startDrag, resize ? 0 : 120); else st.timer = setTimeout(startDrag, 380);
      }
    });
    grid.addEventListener('pointermove', (e) => {
      const st = drag; if (!st || e.pointerId !== st.pid) return;
      const dx = e.clientX - st.x; const dy = e.clientY - st.y;
      if (!st.active) { if (Math.abs(dx) > 8 || Math.abs(dy) > 8) { st.moved = true; clearTimeout(st.timer); } return; }
      e.preventDefault();
      st.lastY = e.clientY;
      update(st);
      const el = st.evEl;
      if (!st.resize && cols.length > 1) { const col = colAt(e.clientX); if (col && col !== el.parentElement) { col.appendChild(el); el.style.left = '2px'; el.style.width = 'calc(100% - 4px)'; } }
      autoScroll(st);
    });
    const end = async (e) => {
      const st = drag; if (!st || e.pointerId !== st.pid) return;
      clearTimeout(st.timer); cancelAnimationFrame(auto); drag = null;
      if (st.active) {
        dragDone = true; setTimeout(() => { dragDone = false; }, 350);
        const el = st.evEl; el.classList.remove('dragging');
        const ev = st.ev;
        const newDay = el.parentElement.dataset.day;
        const len = minOf(ev.end_at) - minOf(ev.start_at) + (ev.end_at.slice(0, 10) > ev.start_at.slice(0, 10) ? 1440 : 0);
        const s = st.resize ? minOf(ev.start_at) : Math.max(0, Math.min(1440 - SNAP, minOf(ev.start_at) + st.dMin));
        const en = st.resize ? Math.max(s + SNAP, s + len + st.dMin) : s + len;
        if (newDay === ev.start_at.slice(0, 10) && s === minOf(ev.start_at) && en === s + len) { keepScroll(); document.getElementById('calBody').innerHTML = body(); bindBody(); return; }
        const startStr = `${newDay} ${hhmm(s)}`;
        const endStr = en >= 1440 ? `${addDays(newDay, 1)} ${hhmm(en - 1440)}` : `${newDay} ${hhmm(en)}`;
        await moveEvent(ev, startStr, endStr, true);
        return;
      }
      if (st.moved || e.type === 'pointercancel') return;
      if (st.evEl) { openEvent(st.evEl.dataset.key, st.evEl); return; }
      // Tippen auf freie Stelle = neuer Termin (1 Stunde, 15-Minuten-Raster)
      const col = colAt(st.x); if (!col) return;
      const m = minAt(st.y);
      eventSheet(null, { day: col.dataset.day, from: hhmm(m), to: hhmm(Math.min(1439, m + 60)) });
    };
    grid.addEventListener('pointerup', end);
    grid.addEventListener('pointercancel', end);
  }

  /** Verschieben: sofort sichtbar, dann speichern; Rückgängig im Hinweis */
  async function moveEvent(ev, start, end, undoable = false) {
    const old = { start: ev.start_at.slice(0, 16), end: ev.end_at.slice(0, 16) };
    const go = async (scope) => {
      try {
        const r = await post('event_move', { id: ev.id, occ_start: ev.start_at, start, end, scope });
        const bad = r.change && r.change.verify && !r.change.verify.ok;
        const msg = r.kind === 'plan' ? (bad ? 'Verschoben, aber nicht überall angekommen' : 'Training verschoben – im Plan geprüft') : (r.kind === 'study' ? 'Lernblock verschoben – bleibt jetzt fest' : 'Verschoben');
        if (undoable && !bad && old.start.slice(0, 10) >= today()) {
          toast(msg, { undo: async () => {
            await post('event_move', { id: ev.id, occ_start: start.replace('T', ' ') + ':00', start: old.start, end: old.end, scope });
            keepScroll(); await render(); toast('Zurückgesetzt');
          } });
        } else toast(msg, bad ? 6000 : 2500);
      } catch (e) { toast(e.message, 6000); }
      keepScroll();
      render();
    };
    if (ev.repeat_rule) {
      sheet(`<h2>Wiederholten Termin verschieben</h2><p class="small secondary">„${esc(ev.title)}“ gehört zu einer Serie.</p>
        <div class="opt-list"><button class="opt" data-scope="one"><b>Nur diesen Termin</b></button><button class="opt" data-scope="all"><b>Alle Termine der Serie</b></button></div>`, (el) => {
        el.querySelectorAll('[data-scope]').forEach((b) => b.addEventListener('click', () => { closeSheet(); go(b.dataset.scope); }));
      }, { onClose: () => { if (!document.querySelector('.sheet')) { keepScroll(); document.getElementById('calBody') && (document.getElementById('calBody').innerHTML = body(), bindBody()); } } });
      return;
    }
    await go('one');
  }

  // ------------------------------------------------------------------ Termin ansehen (Popover am iPad, Sheet am iPhone)
  function openEvent(key, anchor) {
    const ev = find(key); if (!ev) return;
    const when = ev.all_day ? 'ganztägig' : `${ev.start_at.slice(11, 16)} – ${ev.end_at.slice(11, 16)}`;
    const sm = ev.origin === 'study' && /^tms-(\d+)$/.exec(ev.uid || '');
    const link = ev.origin === 'plan' ? ['#/heute', 'Zum Plan'] : (ev.origin === 'study' ? [sm ? '#/lernen/einheit/' + sm[1] : '#/lernen', 'Lerneinheit öffnen'] : null);
    const html = `<div class="ev-detail l-${ev.layer}"><span class="lbar"></span><div><h2 class="${ev.done ? 'is-done' : ''}">${esc(ev.title)}</h2>
      <div class="secondary">${esc(dayLabel(ev.start_at.slice(0, 10), { weekday: 'long', day: 'numeric', month: 'long' }))} · ${esc(when)}</div>
      <div class="small muted">${esc(data.layers[ev.layer] || '')}${ev.repeat_rule ? ' · wiederholt sich' : ''}${ev.layer === 'lernen' && ev.pinned ? ' · von dir verschoben, bleibt fest' : ''}${ev.done ? ' · erledigt' : ''}</div></div></div>
      ${ev.location ? `<p class="small">${ico('pin', 'sm')} ${esc(ev.location)}</p>` : ''}
      ${ev.notes ? `<p class="small secondary">${esc(ev.notes)}</p>` : ''}
      ${ev.conflicts.length ? `<div class="hint warn">${ico('warn', 'sm')}<span>Überschneidet sich mit ${ev.conflicts.map(esc).join(', ')}. Nur ein Hinweis – du entscheidest.</span></div>` : ''}
      ${ev.why ? `<div class="why-box"><b>Warum hier?</b><div class="small">${esc(ev.why)}</div></div>` : ''}
      ${!ev.editable ? `<p class="small muted">${ev.origin === 'ics' ? 'Importiert aus deinem Apple-/externen Kalender – bitte dort ändern.' : 'Wird automatisch verwaltet. Uhrzeit ändern: im Kalender gedrückt halten und ziehen, oder hier unten.'}</p>` : ''}
      ${!ev.editable && ev.movable && !ev.all_day ? `<form id="mvf" class="row" style="gap:8px"><label class="field"><span>Tag</span><input type="date" name="day" value="${esc(ev.start_at.slice(0, 10))}" min="${today()}"></label>
        <label class="field"><span>Beginn</span><input type="time" name="from" value="${esc(ev.start_at.slice(11, 16))}" step="300"></label></form>
        <button class="btn block" id="mvSave">${ico('clock', 'sm')}Verschieben</button>` : ''}
      <div class="ev-acts">
        ${ev.editable ? `<button class="btn primary" id="evEdit">${ico('edit', 'sm')}Bearbeiten</button>
          <button class="btn" id="evDone" aria-pressed="${ev.done}">${ico('check', 'sm')}${ev.done ? 'Nicht erledigt' : 'Erledigt'}</button>
          <button class="btn danger" id="evDel">${ico('trash', 'sm')}Löschen</button>` : ''}
        ${link ? `<a class="btn ghost" href="${link[0]}">${esc(link[1])}</a>` : ''}
      </div>`;
    const mount = (el) => {
      const b = el.querySelector('#mvSave');
      if (b) b.onclick = async () => {
        const f = el.querySelector('#mvf');
        const len = minOf(ev.end_at) - minOf(ev.start_at);
        const s = minOf(f.day.value + ' ' + f.from.value);
        closeSheet();
        await moveEvent(ev, `${f.day.value} ${f.from.value}`, `${f.day.value} ${hhmm(Math.min(1439, s + Math.max(SNAP, len)))}`, true);
      };
      const ed = el.querySelector('#evEdit'); if (ed) ed.onclick = () => { closeSheet(); eventSheet(ev); };
      const dn = el.querySelector('#evDone'); if (dn) dn.onclick = () => { closeSheet(); setDone(ev, !ev.done); };
      const dl = el.querySelector('#evDel'); if (dl) dl.onclick = () => { closeSheet(); deleteEvent(ev, ev.repeat_rule ? null : undefined); };
    };
    if (anchor && anchor.getBoundingClientRect) D.popover(anchor, html, mount); else sheet(html, mount);
  }

  async function setDone(ev, done) {
    ev.done = done; keepScroll(); document.getElementById('calBody').innerHTML = body(); bindBody();
    const el = document.querySelector(`.cev[data-key="${CSS.escape(ev.key)}"]`); if (el && done) feel(el);
    try {
      await post('event_done', { id: ev.id, day: ev.start_at.slice(0, 10), done });
      toast(done ? 'Erledigt' : 'Wieder offen', { undo: () => setDone(ev, !done) });
    } catch (e) { ev.done = !done; keepScroll(); document.getElementById('calBody').innerHTML = body(); bindBody(); toast(e.message, 5000); }
  }

  /** Löschen mit Rückgängig: sofort ausblenden, erst nach 6 s wirklich löschen */
  function deleteEvent(ev, onlyDay) {
    const doIt = (scopeDay) => {
      pendingDel.set(ev.key, setTimeout(async () => {
        pendingDel.delete(ev.key);
        try { await post('event_delete', { id: ev.id, ...(scopeDay ? { only_day: scopeDay } : {}) }); } catch (e) { toast(e.message, 5000); }
        if (document.getElementById('calRoot')) { keepScroll(); render(); }
      }, 6000));
      keepScroll(); document.getElementById('calBody').innerHTML = body(); bindBody();
      toast(scopeDay ? 'Termin an diesem Tag gelöscht' : (ev.repeat_rule ? 'Serie gelöscht' : 'Termin gelöscht'), {
        ms: 5800, undo: () => { clearTimeout(pendingDel.get(ev.key)); pendingDel.delete(ev.key); keepScroll(); document.getElementById('calBody').innerHTML = body(); bindBody(); },
      });
    };
    if (ev.repeat_rule && onlyDay === null) {
      sheet(`<h2>Wiederholten Termin löschen</h2><p class="small secondary">„${esc(ev.title)}“ gehört zu einer Serie.</p>
        <div class="opt-list"><button class="opt" data-del="one"><b>Nur an diesem Tag</b></button><button class="opt" data-del="all"><b>Die ganze Serie</b></button></div>`, (el) => {
        el.querySelectorAll('[data-del]').forEach((b) => b.addEventListener('click', () => { closeSheet(); doIt(b.dataset.del === 'one' ? ev.start_at.slice(0, 10) : null); }));
      });
      return;
    }
    doIt(onlyDay || null);
  }

  // ------------------------------------------------------------------ Schnelleingabe in einem Satz
  function bindQuick() {
    const f = document.getElementById('calQuickF');
    const inp = document.getElementById('calQuick');
    const prev = document.getElementById('calQPrev');
    let parsed = null; let t = 0;
    const show = () => {
      const v = inp.value.trim();
      if (!v || !NL) { prev.hidden = true; parsed = null; return; }
      parsed = NL.parse(v);
      const miss = parsed.missing.length ? ` <span class="q-miss">Fehlt: ${parsed.missing.join(', ')}</span>` : '';
      prev.innerHTML = `<button type="button" class="q-prev" id="calQEdit"><span class="muted">Verstanden als:</span> <b>${esc(NL.describe(parsed))}</b>${miss}<span class="q-edit">${ico('edit', 'sm')}Anpassen</span></button>`;
      prev.hidden = false;
      prev.querySelector('#calQEdit').onclick = () => openParsed(parsed);
    };
    inp.addEventListener('input', () => { clearTimeout(t); t = setTimeout(show, 120); });
    inp.addEventListener('keydown', (e) => { if (e.key === 'Escape') { inp.value = ''; show(); inp.blur(); e.stopPropagation(); } });
    f.addEventListener('submit', async (e) => {
      e.preventDefault();
      const v = inp.value.trim(); if (!v) { inp.focus(); return; }
      show();
      let p = parsed;
      if (!p || p.confidence < 0.6 || !p.day || !p.title) {
        // KI-Rückfall (nur der Satz geht an die KI)
        const btn = f.querySelector('[type=submit]'); const done = spin(btn);
        try { const r = await post('event_parse', { text: v }); p = r.event; }
        catch (ex) { done(); openParsed(p || { title: v }); toast(ex.message, 5000); return; }
        done();
        if (!p.day || !p.title) { openParsed(p); return; }
        prev.innerHTML = `<div class="q-prev"><span class="muted">Verstanden als (KI):</span> <b>${esc(NL.describe(p))}</b></div>`;
      }
      await quickSave(p);
      inp.value = ''; prev.hidden = true;
    });
  }
  const payloadOf = (p) => ({ id: 0, title: p.title, day: p.day, end_day: p.day, from: p.all_day ? '00:00' : p.from, to: p.all_day ? '23:59' : p.to, all_day: !!p.all_day,
    repeat_rule: p.repeat_rule || '', category: p.category || 'termin', reminder_min: p.reminder_min == null ? '' : p.reminder_min, location: p.location || '', notes: '', travel_min: 0 });
  async function quickSave(p) {
    try {
      const r = await post('event_save', payloadOf(p));
      cal.ref = p.day; if (cal.view === 'month' || cal.view === 'year') { /* Ansicht behalten */ }
      keepScroll(); await render();
      const el = document.querySelector(`.cev[data-key^="${r.event.id}@"]`); if (el) { el.classList.add('is-new'); feel(el); }
      toast(`Eingetragen: ${p.title}`, { undo: async () => { await post('event_delete', { id: r.event.id }); keepScroll(); render(); } });
    } catch (e) { toast(e.message, 5000); openParsed(p); }
  }
  const openParsed = (p) => eventSheet(null, { title: p.title || '', day: p.day || (cal.ref >= today() ? cal.ref : today()), from: p.from, to: p.to, duration: p.duration, all_day: !!p.all_day && !!p.day,
    repeat_rule: p.repeat_rule, category: p.category, reminder_min: p.reminder_min, location: p.location });

  // ------------------------------------------------------------------ Gedanken ausleeren (eine Zeile = ein Gedanke) und sortieren
  function dumpSheet() {
    sheet(`<h2>Gedanken ausleeren</h2><p class="small secondary">Schreib alles auf, was dir im Kopf herumgeht – eine Zeile pro Gedanke. Danach sortierst du: Termin, diese Woche oder später.</p>
      <textarea id="dumpTxt" rows="7" placeholder="Zahnarzt anrufen&#10;Geschenk für Mama bis Freitag&#10;Physio Dienstag 15 Uhr&#10;Fahrrad reparieren" aria-label="Gedanken, eine Zeile pro Gedanke"></textarea>
      <button class="btn primary block" id="dumpSort" style="margin-top:12px">${ico('list', 'sm')}Sortieren</button>
      <div id="dumpOut"></div>`, (el) => {
      const ta = el.querySelector('#dumpTxt');
      try { ta.value = sessionStorage.getItem('d3-dump') || ''; } catch (e) { /* egal */ }
      ta.addEventListener('input', () => { try { sessionStorage.setItem('d3-dump', ta.value); } catch (e) { /* egal */ } });
      el.querySelector('#dumpSort').onclick = () => {
        const lines = ta.value.split('\n').map((x) => x.trim()).filter(Boolean).slice(0, 40);
        if (!lines.length) { ta.focus(); return; }
        const rows = lines.map((text) => {
          const p = NL ? NL.parse(text) : { day: null };
          const hasDate = !!p.day && p.confidence >= 0.6 && (p.from || /\d|heute|morgen|montag|dienstag|mittwoch|donnerstag|freitag|samstag|sonntag|woche/i.test(text));
          const soon = /diese woche|bis (mo|di|mi|do|fr|sa|so)|bald|dringend|heute|morgen/i.test(text);
          return { text, p, bucket: hasDate ? 'termin' : soon ? 'woche' : 'spaeter', canDate: hasDate };
        });
        const out = el.querySelector('#dumpOut');
        const paint = () => {
          out.innerHTML = `<ul class="list2 dump-list">${rows.map((r, i) => `<li><div class="grow"><div class="t">${esc(r.text)}</div>${r.bucket === 'termin' ? `<div class="s">${esc(NL.describe(r.p))}</div>` : ''}</div>
            <div class="segment sm" role="group" aria-label="Sortieren: ${esc(r.text)}">
              <button type="button" data-row="${i}" data-b="termin" aria-pressed="${r.bucket === 'termin'}" ${r.canDate ? '' : 'disabled'}>Termin</button>
              <button type="button" data-row="${i}" data-b="woche" aria-pressed="${r.bucket === 'woche'}">Woche</button>
              <button type="button" data-row="${i}" data-b="spaeter" aria-pressed="${r.bucket === 'spaeter'}">Später</button></div></li>`).join('')}</ul>
            <button class="btn primary block" id="dumpSave">Übernehmen</button>`;
          out.querySelectorAll('[data-row]').forEach((b) => { b.onclick = () => { rows[+b.dataset.row].bucket = b.dataset.b; paint(); }; });
          out.querySelector('#dumpSave').onclick = async (ev) => {
            const done = spin(ev.currentTarget);
            let n = 0;
            try {
              for (const r of rows.filter((x) => x.bucket === 'termin')) { await post('event_save', payloadOf(r.p)); n++; }
              const add = rows.filter((x) => x.bucket !== 'termin').map((x) => ({ text: x.text, bucket: x.bucket }));
              if (add.length) { inbox = [...(inbox || []), ...add]; const r = await post('cal_inbox', { items: inbox }); inbox = r.items; }
              try { sessionStorage.removeItem('d3-dump'); } catch (e) { /* egal */ }
              closeSheet();
              toast(`${n} Termin${n === 1 ? '' : 'e'} eingetragen, ${add.length} Gedanke${add.length === 1 ? '' : 'n'} gemerkt`);
              keepScroll(); render();
            } catch (e) { done(); toast(e.message, 5000); }
          };
        };
        paint();
      };
    });
  }

  // ------------------------------------------------------------------ Termin anlegen / bearbeiten
  const REMIND = [['', 'Keine'], ['0', 'Zum Beginn'], ['5', '5 min vorher'], ['10', '10 min vorher'], ['15', '15 min vorher'], ['30', '30 min vorher'], ['60', '1 Std. vorher'], ['120', '2 Std. vorher'], ['1440', '1 Tag vorher']];
  const TRAVEL = [0, 5, 10, 15, 20, 30, 45, 60, 90, 120];
  const REP_KIND = [['', 'Nie'], ['daily', 'Täglich'], ['wd', 'An Wochentagen'], ['biweekly', 'Alle 2 Wochen'], ['monthly', 'Monatlich'], ['yearly', 'Jährlich']];
  const DRAFT = 'd3-ev-draft';

  function eventSheet(ev, preset = {}) {
    const isNew = !ev;
    ev = ev || {};
    const cats = (data && data.categories) || { termin: 'Termin' };
    let saved = false;
    let draft = null;
    let keepDraftFn = null;
    if (isNew && !preset.title) { try { draft = JSON.parse(sessionStorage.getItem(DRAFT) || 'null'); } catch (e) { draft = null; } }
    const src = draft || {};
    const day = src.day || preset.day || (ev.series_start || ev.start_at || today()).slice(0, 10);
    const from = src.from || preset.from || (ev.start_at ? ev.start_at.slice(11, 16) : '18:00');
    let dur = Number(src.dur) || preset.duration || (preset.from && preset.to ? Math.max(15, tm(preset.to) - tm(preset.from)) : 0)
      || (ev.start_at && !ev.all_day ? Math.max(15, Math.round((new Date(ev.end_at.replace(' ', 'T')) - new Date(ev.start_at.replace(' ', 'T'))) / 60000)) : 60);
    const allDay = src.all_day ?? (preset.all_day ?? !!ev.all_day);
    const cat = src.category || preset.category || ev.category || 'termin';
    const rule = src.repeat_rule ?? preset.repeat_rule ?? ev.repeat_rule ?? '';
    const wdOfDay = (d) => ((parseDay(d).getDay() + 6) % 7) + 1;
    let wdSel = rule.startsWith('wd:') ? rule.slice(3).split('').map(Number) : (rule === 'weekly' ? [wdOfDay(day)] : [wdOfDay(day)]);
    const kind = rule.startsWith('wd:') || rule === 'weekly' ? 'wd' : rule;
    const remind = String(src.reminder_min ?? preset.reminder_min ?? ev.reminder_min ?? '');
    const catList = CAT_ORDER.filter((k) => cats[k]).concat(cat === 'lernen' ? ['lernen'] : []);
    sheet(`<h2>${isNew ? 'Neuer Termin' : 'Termin bearbeiten'}</h2>
      ${draft ? `<div class="hint" id="draftHint">${ico('undo', 'sm')}<span>Entwurf wiederhergestellt.</span><button class="pill ghost" type="button" id="draftDrop">Verwerfen</button></div>` : ''}
      <form id="ef" class="evform2" novalidate>
        <input name="title" class="ev-title" value="${esc(src.title ?? preset.title ?? ev.title ?? '')}" maxlength="200" placeholder="Titel" aria-label="Titel" ${isNew ? 'autofocus' : ''}>
        <div class="ev-row">
          <label class="field"><span>Datum</span><input type="date" name="day" value="${esc(day)}" required></label>
          <label class="toggle-row ev-allday"><span>Ganztägig</span><input type="checkbox" name="all_day" class="switch" ${allDay ? 'checked' : ''}></label>
        </div>
        <div class="ev-row ev-time">
          <label class="field"><span>Beginn</span><input type="time" name="from" value="${esc(from)}" step="300"></label>
          <div class="field"><span>Dauer</span><div class="pills ev-durs" role="group" aria-label="Dauer">${DURS.map((m) => `<button type="button" class="pill" data-dur="${m}" aria-pressed="${dur === m}">${m < 60 ? m + ' min' : (m % 60 ? (m / 60).toLocaleString('de-DE') : m / 60) + ' h'}</button>`).join('')}
            <input type="number" name="dur" min="5" max="1440" step="5" value="${dur}" aria-label="Dauer in Minuten" class="ev-durin"></div>
            <small class="muted" id="evEnd"></small></div>
        </div>
        <div class="field"><span>Wiederholen</span>
          <select name="rep_kind" aria-label="Wiederholen">${REP_KIND.map(([k, l]) => `<option value="${k}" ${kind === k ? 'selected' : ''}>${l}</option>`).join('')}</select>
          <div class="wdpick" id="wdPick" role="group" aria-label="Wochentage">${WDS.map((w, i) => `<button type="button" class="wdc" data-wd="${i + 1}" aria-pressed="${wdSel.includes(i + 1)}" aria-label="${['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'][i]}">${w.charAt(0)}</button>`).join('')}</div>
          <label class="field" id="untilRow"><span>Wiederholen bis (optional)</span><input type="date" name="repeat_until" value="${esc(ev.repeat_until || '')}"></label>
        </div>
        <div class="field"><span>Kategorie</span><div class="pills ev-cats" role="radiogroup" aria-label="Kategorie">${catList.map((k) => `<button type="button" class="pill layer l-${CAT_LAYER[k] || 'termin'}" role="radio" data-cat="${k}" aria-checked="${cat === k}" aria-pressed="${cat === k}"><i></i>${esc(cats[k] || k)}</button>`).join('')}</div></div>
        <label class="field"><span>Erinnerung</span><select name="reminder_min">${REMIND.map(([k, l]) => `<option value="${k}" ${remind === k ? 'selected' : ''}>${l}</option>`).join('')}</select></label>
        <label class="field"><span>Notiz</span><textarea name="notes" rows="2" maxlength="500" placeholder="Notiz">${esc(src.notes ?? ev.notes ?? '')}</textarea></label>
        <details class="ev-more"><summary>Mehr: Ort, Wegzeit, fest</summary>
          <label class="field"><span>Ort</span><input name="location" value="${esc(src.location ?? preset.location ?? ev.location ?? '')}" maxlength="200" placeholder="Ort"></label>
          <label class="field"><span>Wegzeit (wird bei der Planung freigehalten)</span><select name="travel_min">${TRAVEL.map((t) => `<option value="${t}" ${(ev.travel_min || 0) === t ? 'selected' : ''}>${t ? (t >= 60 ? `${t / 60} Std.` : `${t} min`) : 'Keine'}</option>`).join('')}</select></label>
          <label class="toggle-row"><span>Fest (wird nie automatisch verschoben)</span><input type="checkbox" name="fixed" class="switch" ${(ev.id ? ev.fixed : cat === 'arbeit') ? 'checked' : ''}></label>
        </details>
        <div class="ev-acts">
          <button class="btn primary" type="submit">Speichern</button>
          ${!isNew ? `<button type="button" class="btn" id="efDone">${ico('check', 'sm')}${ev.done ? 'Nicht erledigt' : 'Erledigt'}</button>
            <button type="button" class="btn danger" id="efDel">${ico('trash', 'sm')}Löschen</button>` : ''}
        </div>
      </form>`, (el) => {
      const f = el.querySelector('#ef');
      const setDur = (m) => { dur = Math.max(5, Math.min(1440, m)); f.dur.value = dur; el.querySelectorAll('[data-dur]').forEach((b) => b.setAttribute('aria-pressed', String(Number(b.dataset.dur) === dur))); endTxt(); };
      const endTxt = () => { const s = tm((f.from.value || '00:00')); const e = s + dur; el.querySelector('#evEnd').textContent = f.all_day.checked ? '' : `bis ${hhmm(e % 1440)} Uhr${e >= 1440 ? ' (nächster Tag)' : ''}`; };
      const vis = () => {
        el.querySelector('.ev-time').hidden = f.all_day.checked;
        const k = f.rep_kind.value;
        el.querySelector('#wdPick').hidden = k !== 'wd';
        el.querySelector('#untilRow').hidden = !k;
        endTxt();
      };
      el.querySelectorAll('[data-dur]').forEach((b) => b.addEventListener('click', () => setDur(Number(b.dataset.dur))));
      f.dur.addEventListener('input', () => setDur(Number(f.dur.value) || 60));
      f.from.addEventListener('input', endTxt);
      el.querySelectorAll('[data-wd]').forEach((b) => b.addEventListener('click', () => {
        const w = Number(b.dataset.wd);
        wdSel = wdSel.includes(w) ? wdSel.filter((x) => x !== w) : [...wdSel, w].sort();
        if (!wdSel.length) wdSel = [w];
        el.querySelectorAll('[data-wd]').forEach((x) => x.setAttribute('aria-pressed', String(wdSel.includes(Number(x.dataset.wd)))));
      }));
      let curCat = cat;
      el.querySelectorAll('[data-cat]').forEach((b) => b.addEventListener('click', () => {
        curCat = b.dataset.cat;
        el.querySelectorAll('[data-cat]').forEach((x) => { const on = x.dataset.cat === curCat; x.setAttribute('aria-checked', String(on)); x.setAttribute('aria-pressed', String(on)); });
        if (!ev.id) f.fixed.checked = curCat === 'arbeit';
      }));
      f.rep_kind.addEventListener('change', vis); f.all_day.addEventListener('change', vis);
      f.day.addEventListener('change', () => { if (f.rep_kind.value === 'wd' && wdSel.length === 1) { wdSel = [wdOfDay(f.day.value)]; el.querySelectorAll('[data-wd]').forEach((x) => x.setAttribute('aria-pressed', String(wdSel.includes(Number(x.dataset.wd))))); } });
      vis();
      const values = () => {
        const k = f.rep_kind.value;
        const repeat = k === 'wd' ? (wdSel.length === 1 && wdSel[0] === wdOfDay(f.day.value) ? 'weekly' : 'wd:' + wdSel.join('')) : k;
        const s = tm((f.from.value || '18:00')); const e = s + dur;
        return { id: ev.id || 0, category: curCat, title: f.title.value.trim(), location: f.location.value, day: f.day.value,
          end_day: f.all_day.checked ? f.day.value : (e >= 1440 ? addDays(f.day.value, 1) : f.day.value),
          from: f.from.value || '18:00', to: hhmm(e % 1440), all_day: f.all_day.checked, repeat_rule: repeat, repeat_until: f.repeat_until.value,
          reminder_min: f.reminder_min.value, travel_min: Number(f.travel_min.value), notes: f.notes.value, fixed: f.fixed.checked };
      };
      // Entwurf: beim Schließen ohne Speichern merken (nur neue Termine)
      const keepDraft = () => {
        if (!isNew || saved) return;
        const v = values();
        if (!v.title && !v.notes) { try { sessionStorage.removeItem(DRAFT); } catch (e) { /* egal */ } return; }
        try { sessionStorage.setItem(DRAFT, JSON.stringify({ title: v.title, day: v.day, from: v.from, dur, all_day: v.all_day, category: v.category, repeat_rule: v.repeat_rule, reminder_min: v.reminder_min, notes: v.notes, location: v.location })); } catch (e) { /* egal */ }
      };
      keepDraftFn = keepDraft;
      const dd = el.querySelector('#draftDrop');
      if (dd) dd.onclick = () => { try { sessionStorage.removeItem(DRAFT); } catch (e) { /* egal */ } saved = true; closeSheet(); eventSheet(null, preset); };
      f.addEventListener('submit', async (e) => {
        e.preventDefault();
        const v = values();
        if (!v.title) { f.title.focus(); f.title.setAttribute('aria-invalid', 'true'); toast('Bitte einen Titel eingeben'); return; }
        const btn = f.querySelector('[type=submit]'); const done = spin(btn);
        try {
          const r = await post('event_save', v);
          saved = true;
          try { sessionStorage.removeItem(DRAFT); } catch (x) { /* egal */ }
          if (preset.inboxId && inbox) { inbox = inbox.filter((x) => x.id !== preset.inboxId); post('cal_inbox', { items: inbox }).catch(() => {}); }
          closeSheet();
          toast(r.pending && r.pending.length ? 'Gespeichert – der Coach hat einen Vorschlag für deinen Plan' : 'Gespeichert', 3500);
          if (location.hash.startsWith('#/kalender')) { keepScroll(); render(); } else location.hash = '#/kalender';
        } catch (ex) { toast(ex.message, 5000); done(); }
      });
      const fd = el.querySelector('#efDone'); if (fd) fd.onclick = () => { saved = true; closeSheet(); setDone(ev, !ev.done); };
      const fl = el.querySelector('#efDel'); if (fl) fl.onclick = () => { saved = true; closeSheet(); deleteEvent(ev, ev.repeat_rule ? null : undefined); };
    }, { onClose: () => { if (keepDraftFn) keepDraftFn(); } });
  }

  // ------------------------------------------------------------------ Einstellungen (Fußball, Import, Abo)
  async function settingsSheet() {
    sheet('<h2>Kalender</h2><div class="skeleton" style="height:160px"></div>');
    let f = null;
    try { f = await api('ical_feed'); } catch (e) { f = { on: false }; }
    sheet(`<h2>Kalender</h2>
      <div class="group">
        <button class="cell" id="setFb"><span class="dotico football">${ico('ball', 'sm')}</span><span class="grow"><span class="tt">Fußball-Rhythmus</span><div class="st">Trainingstage und Spieltag</div></span>${ico('next', 'sm chev')}</button>
        <button class="cell" id="setIcs"><span class="dotico event">${ico('refresh', 'sm')}</span><span class="grow"><span class="tt">Apple-Kalender importieren</span><div class="st">${f.import_urls ? `${f.import_urls} Link(s) – jetzt neu laden` : 'Noch kein Link – im Profil eintragen'}</div></span></button>
        <a class="cell" href="#/wochenplanung"><span class="dotico learn">${ico('calendar', 'sm')}</span><span class="grow"><span class="tt">Woche planen</span><div class="st">Termine erkennen, Lernstunden festlegen</div></span>${ico('next', 'sm chev')}</a>
      </div>
      <div class="sec"><span>In Apple Kalender anzeigen (Abo)</span></div>
      <div class="group"><label class="cell"><span class="grow"><span class="tt">Abo-Link</span><div class="st">Training, Lernen und eigene Termine im iPhone-Kalender (nur lesen)</div></span><input type="checkbox" class="switch" id="feedOn" ${f.on ? 'checked' : ''}></label>
        ${f.on ? `<div class="cell"><div class="grow"><div class="code" id="feedUrl">${esc(f.url)}</div><div class="row" style="margin-top:8px"><button class="btn sm" id="feedCopy">Kopieren</button><a class="btn sm" href="${esc(f.url)}">In Kalender öffnen</a></div></div></div>` : ''}</div>
      <p class="small muted" style="margin:0 4px">Gut: alles auf einen Blick im iPhone-Kalender und auf der Uhr. Aber: Apple aktualisiert Abos nur alle 15–60 Minuten, ändern geht nur in dirks3n, und jeder mit dem Link sieht die Titel. Ausschalten macht den Link sofort ungültig.</p>`, (el) => {
      el.querySelector('#setFb').onclick = () => { closeSheet(); D.footballSheet(undefined, render); };
      el.querySelector('#setIcs').onclick = async (e) => { if (!f.import_urls) { location.hash = '#/profil'; return; } const done = spin(e.currentTarget); try { const r = await post('calendar_sync'); toast(r.message, 4500); closeSheet(); render(); } catch (ex) { toast(ex.message, 5000); done(); } };
      el.querySelector('#feedOn').onchange = async (e) => {
        if (!e.target.checked && !(await D.confirmDlg('Abo ausschalten?', 'Der Link funktioniert dann nicht mehr. Wenn du das Abo wieder einschaltest, bekommst du einen neuen Link.', 'Ausschalten'))) { e.target.checked = true; return; }
        await post('ical_feed', { on: e.target.checked }); settingsSheet();
      };
      const cp = el.querySelector('#feedCopy');
      if (cp) cp.onclick = async () => { try { await navigator.clipboard.writeText(f.url); toast('Kopiert'); } catch (e) { toast('Bitte manuell kopieren'); } };
    });
  }


  D.register('kalender', () => { scrollTop = null; return render(); });

  // ------------------------------------------------------------------ Planer (Regelwerk): Änderungen, Rückstände, Konflikte
  function plannerCounts(sc) {
    if (!sc) return { news: 0, conf: 0, back: 0 };
    return { news: sc.log.filter((l) => l.status === 'neu' && l.action !== 'rueckstand').length, conf: sc.conflicts.length, back: sc.backlog.length };
  }
  function plannerButton(sc, id) {
    const c = plannerCounts(sc);
    if (!c.news && !c.conf && !c.back) return '';
    const parts = [];
    if (c.news) parts.push(`${c.news} Änderung${c.news === 1 ? '' : 'en'} vom Planer`);
    if (c.back) parts.push(`${c.back} Rückstand${c.back === 1 ? '' : 'e'}`);
    if (c.conf) parts.push(`${c.conf} Konflikt${c.conf === 1 ? '' : 'e'}`);
    return `<button class="cal-conflict cal-planner ${c.conf || c.back ? 'warn' : ''}" id="${id}">${ico(c.conf || c.back ? 'warn' : 'calendar', 'sm')}<span>${esc(parts.join(' · '))}</span>${ico('next', 'sm')}</button>`;
  }
  const fmtAt = (at) => (at ? `${dayLabel(at.slice(0, 10), { weekday: 'short', day: 'numeric', month: 'numeric' })} ${at.slice(11, 16)}` : '');

  async function plannerSheet(sc, onDone) {
    if (!sc) { try { sc = await api('schedule'); } catch (e) { toast(e.message); return; } }
    const props = {};
    sc.log.filter((l) => l.action === 'rueckstand' && l.status === 'neu').forEach((l) => { props[l.uid] = l; });
    const news = sc.log.filter((l) => l.status === 'neu' && l.action !== 'rueckstand');
    const done = sc.log.filter((l) => l.status !== 'neu').slice(0, 8);
    const backRow = (b) => {
      const p = props['tms-' + b.id];
      return `<div class="plan-item warn" data-back="${b.id}"><div class="grow"><b>${esc(b.title)}</b>
        <div class="small secondary">${b.minutes} min · eigentlich ${esc(dayLabel(b.day, { weekday: 'short', day: 'numeric', month: 'numeric' }))}</div>
        ${p ? `<div class="small">${esc(p.reason)}</div>` : ''}
        <div class="row" style="margin-top:8px;gap:6px;flex-wrap:wrap">
          ${p && p.to ? `<button class="btn sm primary" data-accept="${p.id}">${esc(fmtAt(p.to))} übernehmen</button>` : ''}
          <button class="btn sm" data-pick="${b.id}">Anderen Tag wählen</button></div>
        <form class="row hidden" data-form="${b.id}" style="margin-top:8px;gap:6px"><input type="date" name="day" min="${today()}" value="${esc(p && p.to ? p.to.slice(0, 10) : today())}">
          <input type="time" name="time" step="300" value="${esc(p && p.to ? p.to.slice(11, 16) : '17:00')}"><button class="btn sm primary">Einplanen</button></form></div></div>`;
    };
    const logRow = (l, act) => `<div class="plan-item ${l.action === 'konflikt' ? 'warn' : ''}"><div class="grow">
        <div class="small muted">${esc(l.action_label)} · ${esc(l.group_label)}</div><b>${esc(l.title)}</b>
        <div class="small secondary">${esc(fmtAt(l.from))}${l.to ? ' → ' + esc(fmtAt(l.to)) : ''}${l.to_min && l.to_min !== l.from_min ? ` · ${l.to_min} statt ${l.from_min} min` : ''}</div>
        <div class="small">${esc(l.reason)}</div>
        ${act ? `<div class="row" style="margin-top:8px;gap:6px"><button class="btn sm" data-ok="${l.id}">Passt</button>
          ${['verschoben', 'gekuerzt'].includes(l.action) ? `<button class="btn sm ghost" data-undo="${l.id}">Zurücknehmen</button>` : ''}
          ${l.action === 'konflikt' ? `<a class="btn sm ghost" href="#/kalender" data-close>Im Kalender lösen</a>` : ''}</div>` : `<div class="small muted">${l.status === 'ok' ? 'Angenommen' : 'Zurückgenommen'}</div>`}</div></div>`;
    sheet(`<h2>Planer</h2>
      <p class="small secondary">Das Regelwerk ordnet jeden Morgen und bei jeder Änderung den Tag und die Woche neu – ohne Überschneidungen und nach deinen <a href="#/profil/prioritaeten" data-close>Prioritäten</a>. Deine eigenen Termine bleiben immer, wo sie sind.</p>
      ${sc.conflicts.length ? `<h3 class="sec">Offene Konflikte</h3>${sc.conflicts.map((c) => `<div class="plan-item warn"><div class="grow"><div class="small muted">${esc(dayLabel(c.day, { weekday: 'long', day: 'numeric', month: 'numeric' }))}</div><div class="small">${esc(c.text)}</div></div></div>`).join('')}` : ''}
      ${sc.backlog.length ? `<h3 class="sec">Rückstände (Lernen)</h3><p class="small muted">An diesen Tagen war für die Einheit kein Platz. Nichts wird still auf andere Tage gepackt – du entscheidest.</p>${sc.backlog.map(backRow).join('')}` : ''}
      ${news.length ? `<h3 class="sec">Vom Planer geändert</h3>${news.map((l) => logRow(l, true)).join('')}` : ''}
      ${!sc.conflicts.length && !sc.backlog.length && !news.length ? '<p class="small">Alles im grünen Bereich: keine Überschneidungen, keine offenen Änderungen.</p>' : ''}
      ${done.length ? `<details class="small" style="margin-top:12px"><summary>Zuletzt entschieden</summary>${done.map((l) => logRow(l, false)).join('')}</details>` : ''}
      <button class="btn ghost block" id="plRun" style="margin-top:12px">${ico('refresh', 'sm')}Woche jetzt neu prüfen</button>`, (root) => {
      const after = async (p, msg) => { try { await p; toast(msg); closeSheet(); if (onDone) onDone(); } catch (e) { toast(e.message, 6000); } };
      root.querySelectorAll('[data-close]').forEach((a) => a.addEventListener('click', () => closeSheet()));
      root.querySelectorAll('[data-ok]').forEach((b) => b.addEventListener('click', () => after(post('schedule_decide', { id: Number(b.dataset.ok), decision: 'ok' }), 'Angenommen')));
      root.querySelectorAll('[data-undo]').forEach((b) => b.addEventListener('click', () => after(post('schedule_decide', { id: Number(b.dataset.undo), decision: 'undo' }), 'Zurückgenommen – die Überschneidung ist jetzt bewusst erlaubt')));
      root.querySelectorAll('[data-accept]').forEach((b) => b.addEventListener('click', () => after(post('schedule_decide', { id: Number(b.dataset.accept), decision: 'accept' }), 'Eingeplant')));
      root.querySelectorAll('[data-pick]').forEach((b) => b.addEventListener('click', () => { root.querySelector(`[data-form="${b.dataset.pick}"]`).classList.remove('hidden'); }));
      root.querySelectorAll('[data-form]').forEach((f) => f.addEventListener('submit', (e) => { e.preventDefault();
        after(post('backlog_place', { id: Number(f.dataset.form), day: f.day.value, time: f.time.value }), 'Eingeplant'); }));
      root.querySelector('#plRun').onclick = (e) => { const d = spin(e.currentTarget, 'Prüfe …');
        post('schedule_run').then((r) => { d(); toast(r.changes.length ? `${r.changes.length} Änderung${r.changes.length === 1 ? '' : 'en'}` : 'Keine Überschneidungen gefunden'); closeSheet(); if (onDone) onDone(); }).catch((ex) => { d(); toast(ex.message, 6000); }); };
    });
  }
  D.plannerSheet = plannerSheet;
  D.plannerButton = plannerButton;

  D.eventSheet = (ev) => eventSheet(ev && ev.id ? ev : null, ev && !ev.id ? ev : {});
})();
