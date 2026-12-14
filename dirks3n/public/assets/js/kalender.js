/* dirks3n – Kalender wie Apple Kalender
 * Ansichten Tag · Woche · Monat · Jahr · Liste. Zeitraster mit Jetzt-Linie, Wischen zum Blättern,
 * Tippen/Gedrückthalten zum Anlegen, Gedrückthalten + Ziehen zum Verschieben, unten ziehen für die Länge.
 * Ebenen (Termine, Training, Yoga, Lernen, Fußball, Extern) lassen sich ausblenden. Überschneidungen werden markiert.
 */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, toast, api, post, ico, topbar, sheet, closeSheet, dayLabel, addDays, today, changeCard, bindChanges, spin, parseDay, isoDay } = D;

  const HOUR = 48;            // Pixel pro Stunde im Raster
  const SNAP = 15;            // Minuten-Raster beim Ziehen
  const VIEWS = [['day', 'Tag'], ['week', 'Woche'], ['month', 'Monat'], ['year', 'Jahr'], ['list', 'Liste']];
  const LAYER_ICON = { termin: 'calendar', training: 'dumbbell', yoga: 'lotus', lernen: 'book', football: 'ball', extern: 'link', arbeit: 'clock' };
  const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
  const WDS = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];

  const store = {
    get(k, d) { try { const v = localStorage.getItem('d3-cal-' + k); return v == null ? d : JSON.parse(v); } catch (e) { return d; } },
    set(k, v) { try { localStorage.setItem('d3-cal-' + k, JSON.stringify(v)); } catch (e) { /* privat */ } },
  };
  const cal = state.cal || (state.cal = { view: store.get('view', 'week'), ref: today(), hidden: new Set(store.get('hidden', [])) });
  let data = null;   // letzte Antwort von calendar_range
  let scrollTop = null;

  // ------------------------------------------------------------------ Hilfen
  const pad = (n) => String(n).padStart(2, '0');
  const minOf = (dt) => Number(dt.slice(11, 13)) * 60 + Number(dt.slice(14, 16));
  const hhmm = (m) => `${pad(Math.floor(m / 60) % 24)}:${pad(m % 60)}`;
  const mondayOf = (day) => { const d = parseDay(day); const wd = (d.getDay() + 6) % 7; return addDays(day, -wd); };
  const monthStart = (day) => day.slice(0, 8) + '01';
  function rangeOf(view, ref) {
    if (view === 'day') return [ref, ref];
    if (view === 'week') { const m = mondayOf(ref); return [m, addDays(m, 6)]; }
    if (view === 'month') { const s = mondayOf(monthStart(ref)); return [s, addDays(s, 41)]; }
    if (view === 'year') return [ref.slice(0, 4) + '-01-01', ref.slice(0, 4) + '-12-31'];
    return [ref, addDays(ref, 30)];
  }
  function title(view, ref) {
    const d = parseDay(ref);
    if (view === 'year') return `<b>${d.getFullYear()}</b>`;
    if (view === 'week') {
      const m = mondayOf(ref); const s = addDays(m, 6); const a = parseDay(m); const b = parseDay(s);
      return a.getMonth() === b.getMonth() ? `<b>${MONTHS[a.getMonth()]}</b> ${a.getFullYear()}` : `<b>${MONTHS[a.getMonth()].slice(0, 3)} – ${MONTHS[b.getMonth()].slice(0, 3)}</b> ${b.getFullYear()}`;
    }
    return `<b>${MONTHS[d.getMonth()]}</b> ${d.getFullYear()}`;
  }
  function shift(dir) {
    const r = cal.ref;
    if (cal.view === 'day') cal.ref = addDays(r, dir);
    else if (cal.view === 'week') cal.ref = addDays(r, 7 * dir);
    else if (cal.view === 'list') cal.ref = addDays(r, 30 * dir);
    else if (cal.view === 'month') { const d = parseDay(monthStart(r)); d.setMonth(d.getMonth() + dir); cal.ref = isoDay(d); }
    else { const d = parseDay(r); d.setFullYear(d.getFullYear() + dir); cal.ref = isoDay(d); }
    scrollTop = document.querySelector('.cal-scroll') ? document.querySelector('.cal-scroll').scrollTop : null;
    render();
  }
  const visible = (e) => !cal.hidden.has(e.layer);
  const eventsOn = (day) => (data ? data.events : []).filter((e) => visible(e) && e.start_at.slice(0, 10) <= day && (e.end_at.slice(0, 10) > day || (e.end_at.slice(0, 10) === day && e.start_at.slice(0, 10) === day) || (e.all_day && e.start_at.slice(0, 10) === day)));
  const timedOn = (day) => eventsOn(day).filter((e) => !e.all_day && e.start_at.slice(0, 10) === day);
  const alldayOn = (day) => eventsOn(day).filter((e) => e.all_day || e.start_at.slice(0, 10) !== e.end_at.slice(0, 10) && e.start_at.slice(0, 10) !== day);
  const feel = (el) => { if (navigator.vibrate) { try { navigator.vibrate(8); } catch (e) { /* egal */ } } if (el) { el.classList.remove('check-pop'); void el.offsetWidth; el.classList.add('check-pop'); } };

  // ------------------------------------------------------------------ Seite
  async function render() {
    const [from, to] = rangeOf(cal.view, cal.ref);
    const first = !document.getElementById('calRoot');
    if (first) $app.innerHTML = topbar() + '<div class="skeleton" style="height:56px;background:none"></div><div class="skeleton" style="height:520px"></div>';
    try {
      const [cr, sc] = await Promise.all([api('calendar_range', { params: { from, to, pending: 1 } }), api('schedule').catch(() => null)]);
      data = cr; data.schedule = sc;
    } catch (e) {
      $app.innerHTML = `${topbar()}<div class="errbox">${ico('warn')}<div><b>Kalender nicht geladen</b><div class="small secondary">${esc(e.message)}</div><button class="btn sm" id="calRetry" style="margin-top:10px">${ico('refresh', 'sm')}Nochmal</button></div></div>`;
      document.getElementById('calRetry').onclick = render;
      return;
    }
    const conflicts = data.events.filter((e) => visible(e) && e.conflicts.length && e.start_at.slice(0, 10) >= today());
    const pending = data.pending || [];
    $app.innerHTML = `${topbar()}<div id="calRoot">
      <header class="cal-head">
        <h1 class="cal-title">${title(cal.view, cal.ref)}</h1>
        <div class="cal-acts">
          <button class="btn sm ghost" id="calToday">Heute</button>
          <button class="iconbtn" id="calMore" aria-label="Kalender-Einstellungen">${ico('gauge')}</button>
          <button class="iconbtn accent" id="calAdd" aria-label="Neuer Termin">${ico('plus')}</button>
        </div>
      </header>
      <div class="segment cal-views">${VIEWS.map(([k, l]) => `<button data-view="${k}" aria-pressed="${cal.view === k}">${l}</button>`).join('')}</div>
      <div class="cal-layers">${Object.entries(data.layers).map(([k, l]) => `<button class="layer l-${k}" data-layer="${k}" aria-pressed="${!cal.hidden.has(k)}"><i></i>${esc(l)}</button>`).join('')}</div>
      ${pending.length ? `<button class="cal-conflict cal-pending" id="calPend">${ico('spark', 'sm')}<span>${pending.length === 1 ? 'Ein Vorschlag vom Coach' : `${pending.length} Vorschläge vom Coach`} – ansehen</span>${ico('next', 'sm')}</button>` : ''}
      ${plannerButton(data.schedule, 'calPlan')}
      ${conflicts.length ? `<button class="cal-conflict" id="calConf">${ico('warn', 'sm')}<span>${conflicts.length === 2 ? 'Eine Überschneidung' : `${Math.ceil(conflicts.length / 2)} Überschneidung${conflicts.length > 2 ? 'en' : ''}`} ab heute</span>${ico('next', 'sm')}</button>` : ''}
      <div id="calBody" class="cal-body">${body()}</div>
    </div>`;
    bind();
  }

  function body() {
    if (cal.view === 'week') return gridView(Array.from({ length: 7 }, (_, i) => addDays(mondayOf(cal.ref), i)));
    if (cal.view === 'day') return dayStrip() + gridView([cal.ref]);
    if (cal.view === 'month') return monthView();
    if (cal.view === 'year') return yearView();
    return listView();
  }

  // ------------------------------------------------------------------ Zeitraster (Tag / Woche)
  function dayStrip() {
    const m = mondayOf(cal.ref);
    return `<div class="cal-strip">${Array.from({ length: 7 }, (_, i) => { const d = addDays(m, i); const n = eventsOn(d).length;
      return `<button data-goday="${d}" class="${d === cal.ref ? 'on' : ''} ${d === today() ? 'today' : ''}"><span>${WDS[i]}</span><b>${parseDay(d).getDate()}</b><i class="${n ? 'has' : ''}"></i></button>`; }).join('')}</div>`;
  }

  function lanes(list) {
    // Überlappende Termine nebeneinander (wie Apple): Gruppen bilden, Spalten verteilen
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
    const start = minOf(e.start_at);
    const end = e.end_at.slice(0, 10) > day ? 1440 : minOf(e.end_at);
    const top = start / 60 * HOUR;
    const h = Math.max(18, (end - start) / 60 * HOUR - 2);
    const tr = (e.travel_min || 0) / 60 * HOUR;
    const w = 100 / it.cols;
    const short = h < 34;
    return `<div class="cev l-${e.layer} ${e.conflicts.length ? 'conflict' : ''} ${e.movable ? 'movable' : ''}" data-key="${esc(e.key)}" style="top:${top}px;height:${h}px;left:calc(${it.col * w}% + 1px);width:calc(${w}% - 3px)">
      ${tr ? `<div class="cev-travel" style="height:${tr}px;top:-${tr}px" title="Wegzeit ${e.travel_min} min"></div>` : ''}
      <div class="cev-in"><b>${esc(e.title)}</b>${short ? '' : `<span>${esc(e.start_at.slice(11, 16))}${e.location ? ' · ' + esc(e.location) : ''}</span>`}</div>
      ${e.movable ? '<div class="rs" aria-hidden="true"></div>' : ''}
    </div>`;
  }

  function gridView(days) {
    const isDay = days.length === 1;
    const hours = Array.from({ length: 24 }, (_, h) => `<div class="hl" style="top:${h * HOUR}px"><span>${h ? pad(h) + ':00' : ''}</span></div>`).join('');
    const allday = days.map((d) => alldayOn(d).map((e) => `<button class="cad l-${e.layer}" data-key="${esc(e.key)}">${esc(e.title)}</button>`).join(''));
    const fb = (d) => (data.days[d] || {}).football;
    return `<div class="cal-grid-wrap ${isDay ? 'is-day' : ''}" style="--cols:${days.length}">
      ${isDay ? '' : `<div class="cal-dh"><span></span>${days.map((d) => `<button class="${d === today() ? 'today' : ''}" data-goday="${d}"><span>${WDS[(parseDay(d).getDay() + 6) % 7]}</span><b>${parseDay(d).getDate()}</b></button>`).join('')}</div>`}
      ${allday.some((x) => x) || days.some(fb) ? `<div class="cal-ad"><span class="small muted">ganzt.</span>${days.map((d, i) => `<div>${fb(d) ? `<span class="fbtag">${esc(fb(d))}</span>` : ''}${allday[i]}</div>`).join('')}</div>` : ''}
      <div class="cal-scroll"><div class="cal-grid" style="height:${24 * HOUR}px">
        ${hours}
        ${days.map((d) => `<div class="cal-col ${d === today() ? 'today' : ''}" data-day="${d}">${lanes(timedOn(d)).map((it) => evBox(it, d)).join('')}</div>`).join('')}
        ${days.includes(today()) ? `<div class="nowline" id="nowLine" style="top:${(new Date().getHours() * 60 + new Date().getMinutes()) / 60 * HOUR}px;--ci:${days.indexOf(today())}"><i></i></div>` : ''}
      </div></div>
    </div>`;
  }

  // ------------------------------------------------------------------ Monat / Jahr / Liste
  function monthView() {
    const s = mondayOf(monthStart(cal.ref));
    const mon = cal.ref.slice(0, 7);
    return `<div class="cal-month"><div class="mh">${WDS.map((w) => `<span>${w}</span>`).join('')}</div><div class="mg">${Array.from({ length: 42 }, (_, i) => {
      const d = addDays(s, i); const list = eventsOn(d);
      return `<button class="mc ${d.slice(0, 7) !== mon ? 'out' : ''} ${d === today() ? 'today' : ''}" data-goday="${d}"><b>${parseDay(d).getDate()}</b>
        ${list.slice(0, 3).map((e) => `<span class="mchip l-${e.layer} ${e.conflicts.length ? 'conflict' : ''}">${esc(e.title)}</span>`).join('')}${list.length > 3 ? `<span class="more">+${list.length - 3}</span>` : ''}</button>`;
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
        <div class="group">${list.map((e) => `<button class="cell evrow" data-key="${esc(e.key)}"><span class="lbar l-${e.layer}"></span>
          <div class="grow"><div class="tt">${esc(e.title)}</div><div class="st">${esc(data.layers[e.layer])}${e.location ? ' · ' + esc(e.location) : ''}${e.conflicts.length ? ` · <span class="bad">überschneidet sich mit ${esc(e.conflicts[0])}</span>` : ''}</div></div>
          <div class="tm">${e.all_day ? '<b>ganztägig</b>' : `<b>${esc(e.start_at.slice(11, 16))}</b>${esc(e.end_at.slice(11, 16))}`}</div></button>`).join('')}</div>`);
    }
    return out.length ? out.join('') : `<div class="empty">${ico('calendar')}<b>Nichts geplant</b>In den nächsten 30 Tagen stehen keine Einträge an.</div>`;
  }

  // ------------------------------------------------------------------ Bedienung
  function bind() {
    document.querySelectorAll('[data-view]').forEach((b) => b.addEventListener('click', () => { cal.view = b.dataset.view; store.set('view', cal.view); render(); }));
    document.querySelectorAll('[data-layer]').forEach((b) => b.addEventListener('click', () => {
      const k = b.dataset.layer; if (cal.hidden.has(k)) cal.hidden.delete(k); else cal.hidden.add(k);
      store.set('hidden', [...cal.hidden]); b.setAttribute('aria-pressed', !cal.hidden.has(k));
      document.getElementById('calBody').innerHTML = body(); bindBody();
    }));
    document.getElementById('calToday').onclick = () => { cal.ref = today(); scrollTop = null; render(); };
    document.getElementById('calAdd').onclick = () => eventSheet(null, { day: cal.view === 'day' ? cal.ref : (cal.ref >= today() ? cal.ref : today()) });
    document.getElementById('calMore').onclick = settingsSheet;
    const cf = document.getElementById('calConf');
    if (cf) cf.onclick = () => { cal.view = 'list'; cal.ref = today(); store.set('view', 'list'); render(); };
    const pl = document.getElementById('calPlan');
    if (pl) pl.onclick = () => plannerSheet(data.schedule, render);
    const pd = document.getElementById('calPend');
    if (pd) pd.onclick = () => sheet(`<h2>Vorschläge vom Coach</h2><p class="small muted">Erst wenn du übernimmst, ändert sich dein Plan.</p>${(data.pending || []).map((c) => changeCard(c, { compact: true })).join('')}`,
      (root) => bindChanges(root, () => { closeSheet(); render(); }));
    bindBody();
    state.onRefresh = render;
  }

  function bindBody() {
    document.querySelectorAll('[data-goday]').forEach((b) => b.addEventListener('click', () => { cal.ref = b.dataset.goday; cal.view = 'day'; store.set('view', 'day'); render(); }));
    document.querySelectorAll('[data-gomonth]').forEach((b) => b.addEventListener('click', () => { cal.ref = b.dataset.gomonth; cal.view = 'month'; store.set('view', 'month'); render(); }));
    document.querySelectorAll('.cad[data-key], .evrow[data-key]').forEach((b) => b.addEventListener('click', () => openEvent(b.dataset.key)));
    swipe(document.getElementById('calBody'));
    const sc = document.querySelector('.cal-scroll');
    if (sc) {
      const now = new Date().getHours() * 60 + new Date().getMinutes();
      sc.scrollTop = scrollTop != null ? scrollTop : Math.max(0, ((cal.view === 'day' && cal.ref !== today()) || !document.getElementById('nowLine') ? 7 * 60 : now - 90) / 60 * HOUR);
      scrollTop = null;
      gridPointer(sc);
      tickNow();
    }
  }

  /** Jetzt-Linie jede Minute nachziehen */
  function tickNow() {
    clearInterval(tickNow.t);
    tickNow.t = setInterval(() => {
      const l = document.getElementById('nowLine');
      if (!l) { clearInterval(tickNow.t); return; }
      l.style.top = `${(new Date().getHours() * 60 + new Date().getMinutes()) / 60 * HOUR}px`;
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
      x0 = null;
      if (Math.abs(dx) > 70 && Math.abs(dx) > Math.abs(dy) * 1.6) shift(dx < 0 ? 1 : -1);
    }, { passive: true });
  }

  // Ziehen & Antippen im Raster
  let drag = null; let dragDone = false;
  document.addEventListener('touchmove', (e) => { if (drag && drag.active) e.preventDefault(); }, { passive: false });

  function gridPointer(sc) {
    const grid = sc.querySelector('.cal-grid');
    const cols = [...grid.querySelectorAll('.cal-col')];
    const colAt = (x) => cols.find((c) => { const r = c.getBoundingClientRect(); return x >= r.left && x < r.right; }) || null;
    const minAt = (y) => { const r = grid.getBoundingClientRect(); return Math.max(0, Math.min(1440 - SNAP, Math.round((y - r.top) / HOUR * 60 / SNAP) * SNAP)); };

    grid.addEventListener('pointerdown', (e) => {
      if (e.button > 0) return;
      dragDone = false;
      const evEl = e.target.closest('.cev');
      const resize = !!e.target.closest('.rs');
      const st = { x: e.clientX, y: e.clientY, t: Date.now(), evEl, resize, moved: false, active: false, pid: e.pointerId };
      drag = st;
      if (evEl && evEl.classList.contains('movable')) {
        const startDrag = () => {
          if (drag !== st || st.moved) return;
          const ev = find(evEl.dataset.key);
          st.active = true; st.ev = ev;
          st.origTop = parseFloat(evEl.style.top); st.origH = parseFloat(evEl.style.height);
          st.origCol = evEl.parentElement; st.dayShift = 0; st.dMin = 0;
          evEl.classList.add('dragging'); feel(evEl);
          try { grid.setPointerCapture(st.pid); } catch (x) { /* egal */ }
        };
        if (resize) startDrag(); else st.timer = setTimeout(startDrag, 380);
      } else if (!evEl) {
        st.timer = setTimeout(() => { if (drag === st && !st.moved) { st.long = true; feel(); } }, 480);
      }
    });
    grid.addEventListener('pointermove', (e) => {
      const st = drag; if (!st || e.pointerId !== st.pid) return;
      const dx = e.clientX - st.x; const dy = e.clientY - st.y;
      if (!st.active) { if (Math.abs(dx) > 8 || Math.abs(dy) > 8) { st.moved = true; clearTimeout(st.timer); } return; }
      e.preventDefault();
      const el = st.evEl;
      const dMin = Math.round(dy / HOUR * 60 / SNAP) * SNAP;
      st.dMin = dMin;
      if (st.resize) {
        el.style.height = `${Math.max(HOUR / 4, st.origH + dMin / 60 * HOUR)}px`;
      } else {
        el.style.top = `${Math.max(0, st.origTop + dMin / 60 * HOUR)}px`;
        const col = cols.length > 1 ? colAt(e.clientX) : null;
        if (col && col !== el.parentElement) { col.appendChild(el); el.style.left = '1px'; el.style.width = 'calc(100% - 3px)'; }
      }
      const s = st.resize ? minOf(st.ev.start_at) : Math.max(0, minOf(st.ev.start_at) + dMin);
      const en = st.resize ? Math.max(s + SNAP, minOf(st.ev.end_at) + dMin) : s + (minOf(st.ev.end_at) - minOf(st.ev.start_at));
      const lab = el.querySelector('.cev-in span') || el.querySelector('.cev-in b');
      if (lab) lab.dataset.time = `${hhmm(s)}–${hhmm(en)}`;
      el.dataset.time = `${hhmm(s)}–${hhmm(en)}`;
    });
    const end = async (e) => {
      const st = drag; if (!st || e.pointerId !== st.pid) return;
      clearTimeout(st.timer); drag = null;
      if (st.active) {
        dragDone = true;
        const el = st.evEl; el.classList.remove('dragging');
        const ev = st.ev;
        const newDay = el.parentElement.dataset.day;
        const len = minOf(ev.end_at) - minOf(ev.start_at) + (ev.end_at.slice(0, 10) > ev.start_at.slice(0, 10) ? 1440 : 0);
        const s = st.resize ? minOf(ev.start_at) : Math.max(0, minOf(ev.start_at) + st.dMin);
        const en = st.resize ? Math.max(s + SNAP, s + len + st.dMin) : s + len;
        if (newDay === ev.start_at.slice(0, 10) && s === minOf(ev.start_at) && en === s + len) { render(); return; }
        const startStr = `${newDay} ${hhmm(s)}`;
        const endStr = en >= 1440 ? `${addDays(newDay, 1)} ${hhmm(en - 1440)}` : `${newDay} ${hhmm(en)}`;
        await moveEvent(ev, startStr, endStr);
        return;
      }
      if (st.moved || e.type === 'pointercancel') return;
      if (st.evEl) { openEvent(st.evEl.dataset.key); return; }
      // Tippen oder Gedrückthalten auf freie Stelle = neuer Termin
      const col = colAt(st.x); if (!col) return;
      const m = Math.floor(minAt(st.y) / 30) * 30;
      eventSheet(null, { day: col.dataset.day, from: hhmm(m), to: hhmm(Math.min(1439, m + 60)) });
    };
    grid.addEventListener('pointerup', end);
    grid.addEventListener('pointercancel', end);
  }

  const find = (key) => data.events.find((e) => e.key === key);

  async function moveEvent(ev, start, end) {
    const go = async (scope) => {
      try {
        const r = await post('event_move', { id: ev.id, occ_start: ev.start_at, start, end, scope });
        const bad = r.change && r.change.verify && !r.change.verify.ok;
        toast(r.kind === 'plan' ? (bad ? 'Verschoben, aber nicht überall angekommen' : 'Training verschoben – im Plan geprüft') : (r.kind === 'study' ? 'Lernblock verschoben' : 'Verschoben'), bad ? 6000 : 2500);
      } catch (e) { toast(e.message, 6000); }
      scrollTop = document.querySelector('.cal-scroll') ? document.querySelector('.cal-scroll').scrollTop : null;
      render();
    };
    if (ev.repeat_rule) {
      sheet(`<h2>Wiederholten Termin verschieben</h2><p class="small secondary">„${esc(ev.title)}“ gehört zu einer Serie.</p>
        <div class="opt-list"><button class="opt" data-scope="one"><b>Nur diesen Termin</b></button><button class="opt" data-scope="all"><b>Alle Termine der Serie</b></button></div>
        <button class="btn ghost block" id="mvCancel" style="margin-top:12px">Abbrechen</button>`, (el) => {
        el.querySelectorAll('[data-scope]').forEach((b) => b.addEventListener('click', () => { closeSheet(); go(b.dataset.scope); }));
        el.querySelector('#mvCancel').onclick = () => { closeSheet(); render(); };
      });
      return;
    }
    await go('one');
  }

  // ------------------------------------------------------------------ Termin ansehen / bearbeiten
  function openEvent(key) {
    const ev = find(key); if (!ev) return;
    if (ev.editable) { eventSheet(ev); return; }
    const when = ev.all_day ? 'ganztägig' : `${ev.start_at.slice(11, 16)} – ${ev.end_at.slice(11, 16)}`;
    const sm = ev.origin === 'study' && /^tms-(\d+)$/.exec(ev.uid || '');
    const link = ev.origin === 'plan' ? ['#/heute', 'Zum Plan'] : (ev.origin === 'study' ? [sm ? '#/lernen/einheit/' + sm[1] : '#/lernen', 'Lerneinheit öffnen'] : null);
    sheet(`<div class="ev-detail l-${ev.layer}"><span class="lbar"></span><div><h2>${esc(ev.title)}</h2>
      <div class="secondary">${esc(dayLabel(ev.start_at.slice(0, 10), { weekday: 'long', day: 'numeric', month: 'long' }))} · ${esc(when)}</div></div></div>
      ${ev.location ? `<p class="small">${esc(ev.location)}</p>` : ''}
      ${ev.notes ? `<p class="small secondary">${esc(ev.notes)}</p>` : ''}
      ${ev.conflicts.length ? `<div class="verify bad">${ico('warn', 'sm')}<div class="small">Überschneidet sich mit ${ev.conflicts.map(esc).join(', ')}</div></div>` : ''}
      ${ev.why ? `<div class="why-box"><b>Warum hier?</b><div class="small">${esc(ev.why)}</div></div>` : ''}
      <p class="small muted">${ev.origin === 'ics' ? 'Importiert aus deinem Apple-/externen Kalender – bitte dort ändern.' : 'Wird automatisch verwaltet. Uhrzeit ändern: hier unten oder im Kalender gedrückt halten und ziehen.'}</p>
      ${ev.movable && !ev.all_day ? `<form id="mvf" class="row"><label class="field"><span>Tag</span><input type="date" name="day" value="${esc(ev.start_at.slice(0, 10))}" min="${today()}"></label>
        <label class="field"><span>Beginn</span><input type="time" name="from" value="${esc(ev.start_at.slice(11, 16))}" step="300"></label></form>
        <button class="btn block" id="mvSave">${ico('clock', 'sm')}Verschieben</button>` : ''}
      ${link ? `<a class="btn ghost block" href="${link[0]}" style="margin-top:8px">${esc(link[1])}</a>` : ''}`, (el) => {
      const b = el.querySelector('#mvSave');
      if (b) b.onclick = async () => {
        const f = el.querySelector('#mvf');
        const len = minOf(ev.end_at) - minOf(ev.start_at);
        const s = minOf(f.day.value + ' ' + f.from.value);
        closeSheet();
        await moveEvent(ev, `${f.day.value} ${f.from.value}`, `${f.day.value} ${hhmm(Math.min(1439, s + Math.max(SNAP, len)))}`);
      };
    });
  }

  const REMIND = [['', 'Keine'], ['0', 'Zum Beginn'], ['5', '5 min vorher'], ['10', '10 min vorher'], ['15', '15 min vorher'], ['30', '30 min vorher'], ['60', '1 Std. vorher'], ['120', '2 Std. vorher'], ['1440', '1 Tag vorher']];
  const TRAVEL = [0, 5, 10, 15, 20, 30, 45, 60, 90, 120];

  function eventSheet(ev, preset = {}) {
    const isNew = !ev;
    ev = ev || {};
    const cats = (data && data.categories) || {};
    const repeats = (data && data.repeats) || { '': 'Nie', weekly: 'Wöchentlich' };
    const day = preset.day || (ev.series_start || ev.start_at || today()).slice(0, 10);
    const endDay = ev.end_at ? (ev.series_start ? day : ev.end_at.slice(0, 10)) : day;
    const from = preset.from || (ev.start_at ? ev.start_at.slice(11, 16) : '18:00');
    const to = preset.to || (ev.end_at ? ev.end_at.slice(11, 16) : '19:00');
    const cat = ev.category || preset.category || 'termin';
    sheet(`<h2>${isNew ? 'Neuer Termin' : 'Termin bearbeiten'}</h2>
      <form id="ef" class="evform">
        <div class="group">
          <input name="title" class="plain" value="${esc(ev.title || '')}" maxlength="200" placeholder="Titel" ${isNew ? 'autofocus' : ''}>
          <input name="location" class="plain" value="${esc(ev.location || '')}" maxlength="200" placeholder="Ort">
        </div>
        <div class="group">
          <label class="cell"><span class="grow">Ganztägig</span><input type="checkbox" name="all_day" class="switch" ${ev.all_day ? 'checked' : ''}></label>
          <div class="cell"><span class="grow">Beginnt</span><input type="date" name="day" value="${esc(day)}" required><input type="time" name="from" value="${esc(from)}" step="300" class="tonly"></div>
          <div class="cell"><span class="grow">Endet</span><input type="date" name="end_day" value="${esc(endDay)}"><input type="time" name="to" value="${esc(to)}" step="300" class="tonly"></div>
        </div>
        <div class="group">
          <label class="cell"><span class="grow">Wiederholen</span><select name="repeat_rule">${Object.entries(repeats).map(([k, l]) => `<option value="${k}" ${(ev.repeat_rule || '') === k ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></label>
          <label class="cell" id="untilRow"><span class="grow">Endet am</span><input type="date" name="repeat_until" value="${esc(ev.repeat_until || '')}"></label>
          <label class="cell"><span class="grow">Wegzeit</span><select name="travel_min">${TRAVEL.map((t) => `<option value="${t}" ${(ev.travel_min || 0) === t ? 'selected' : ''}>${t ? (t >= 60 ? `${t / 60} Std.` : `${t} min`) : 'Keine'}</option>`).join('')}</select></label>
          <label class="cell"><span class="grow">Erinnerung</span><select name="reminder_min">${REMIND.map(([k, l]) => `<option value="${k}" ${String(ev.reminder_min ?? '') === k ? 'selected' : ''}>${l}</option>`).join('')}</select></label>
          <label class="cell"><span class="grow">Kalender</span><select name="category">${Object.entries(cats).filter(([k]) => k !== 'lernen' || ev.category === 'lernen').map(([k, l]) => `<option value="${k}" ${cat === k ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></label>
        </div>
        <div class="group" id="fixRow"><label class="cell"><span class="grow">Fix (wird nie automatisch verschoben)</span><input type="checkbox" name="fixed" class="switch" ${(ev.id ? ev.fixed : cat === 'arbeit') ? 'checked' : ''}></label></div>
        <div class="group"><textarea name="notes" class="plain" rows="2" maxlength="500" placeholder="Notiz">${esc(ev.notes || '')}</textarea></div>
        <p class="small muted" style="margin:0 4px 12px">Fußballspiele und -trainings steuern die Belastung drumherum. Die Wegzeit wird bei der Planung freigehalten. Arbeit/Schichten: „Wiederholen“ wöchentlich nutzen.</p>
        <button class="btn primary block" type="submit">${isNew ? 'Hinzufügen' : 'Speichern'}</button>
        ${!isNew ? `<div class="row" style="margin-top:10px">${ev.repeat_rule ? `<button type="button" class="btn" id="delOne">Nur diesen löschen</button>` : ''}<button type="button" class="btn danger" id="delAll">${ico('trash', 'sm')}${ev.repeat_rule ? 'Ganze Serie löschen' : 'Löschen'}</button></div>` : ''}
      </form>`, (el) => {
      const f = el.querySelector('#ef');
      const vis = () => {
        el.querySelector('#untilRow').hidden = !f.repeat_rule.value;
        el.querySelectorAll('.tonly').forEach((x) => { x.hidden = f.all_day.checked; });
      };
      f.repeat_rule.addEventListener('change', vis); f.all_day.addEventListener('change', vis); vis();
      f.category.addEventListener('change', () => { if (!ev.id) f.fixed.checked = f.category.value === 'arbeit'; });
      f.day.addEventListener('change', () => { if (f.end_day.value < f.day.value) f.end_day.value = f.day.value; });
      f.addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(f);
        const btn = f.querySelector('[type=submit]'); const done = spin(btn);
        try {
          const r = await post('event_save', { id: ev.id || 0, category: fd.get('category'), title: fd.get('title'), location: fd.get('location'), day: fd.get('day'), end_day: fd.get('end_day'),
            from: fd.get('from'), to: fd.get('to'), all_day: f.all_day.checked, repeat_rule: fd.get('repeat_rule'), repeat_until: fd.get('repeat_until'),
            reminder_min: fd.get('reminder_min'), travel_min: Number(fd.get('travel_min')), notes: fd.get('notes'), fixed: f.fixed.checked });
          closeSheet();
          toast(r.pending && r.pending.length ? 'Gespeichert – der Coach hat einen Vorschlag für deinen Plan' : 'Gespeichert', 3500);
          if (location.hash.startsWith('#/kalender')) { scrollTop = document.querySelector('.cal-scroll') ? document.querySelector('.cal-scroll').scrollTop : null; render(); } else location.hash = '#/kalender';
        } catch (ex) { toast(ex.message, 5000); done(); }
      });
      const one = el.querySelector('#delOne');
      if (one) one.onclick = async () => { await post('event_delete', { id: ev.id, only_day: ev.start_at.slice(0, 10) }); closeSheet(); render(); };
      const all = el.querySelector('#delAll');
      if (all) all.onclick = async () => { if (!window.confirm('Wirklich löschen?')) return; await post('event_delete', { id: ev.id }); closeSheet(); render(); };
    });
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
        if (!e.target.checked && !window.confirm('Abo ausschalten? Der Link funktioniert dann nicht mehr.')) { e.target.checked = true; return; }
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
