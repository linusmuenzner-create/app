/* dirks3n – Gewohnheiten: Heute-Liste, Verwalten, Detail (Serie, Kalender), Monatsbericht */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, fmt, toast, api, post, ico, topbar, sheet, closeSheet, dayLabel, today, C, WD, parseDay } = D;
  const PART_ICON = { morning: 'sun', midday: 'clock', evening: 'moon', anytime: 'habit' };

  const valTxt = (v) => fmt(v, Number.isInteger(v) ? 0 : 1);

  /** Liste auf der Startseite (abhaken mit einem Tipp, Zähler) */
  function habitList(box, data, day, onUpdate) {
    if (!box) return;
    const items = (data && data.items) || [];
    if (!items.length) {
      box.innerHTML = `<a class="card fade-in" href="#/gewohnheiten" style="display:flex;gap:12px;align-items:center;color:inherit;font-weight:inherit">
        <span class="badge-ico" style="width:40px;height:40px;border-radius:13px;display:grid;place-items:center;background:var(--surface-2)">${ico('habit')}</span>
        <span style="flex:1"><b>Gewohnheiten</b><br><span class="small secondary">Lege Routinen an – z. B. Wasser trinken, Dehnen, früh schlafen.</span></span>${ico('plus', 'sm')}</a>`;
      return;
    }
    const pct = data.total ? Math.round((data.done / data.total) * 100) : 0;
    let lastPart = '';
    const parts = data.parts || {};
    const rows = items.map((h) => {
      const head = h.part_of_day !== lastPart ? `<div class="part-label">${esc(parts[h.part_of_day] || '')}</div>` : '';
      lastPart = h.part_of_day;
      const sub = [
        h.time ? h.time + ' Uhr' : '',
        h.schedule_type === 'per_week' ? `${h.week_done}/${h.times_per_week} diese Woche` : '',
        h.streak > 1 ? `${h.streak} Tage in Folge` : '',
        h.auto_done ? 'automatisch' : '',
        h.target_value && !h.done ? `Ziel ${valTxt(h.target_value)} ${esc(h.target_unit)}` : '',
      ].filter(Boolean).map((x) => `<span>${x}</span>`).join('');
      const control = h.target_value && h.target_value > 1
        ? `<div class="counter"><button data-dec="${h.id}" aria-label="weniger">−</button><span class="v">${valTxt(h.value)}<small class="muted">/${valTxt(h.target_value)}</small></span><button data-inc="${h.id}" aria-label="mehr">+</button></div>
           <button class="tick ${h.done ? 'on' : ''}" data-tick="${h.id}" aria-label="erledigt">${ico('check')}</button>`
        : `<button class="tick ${h.done ? 'on' : ''}" data-tick="${h.id}" aria-label="${esc(h.name)} erledigt">${ico('check')}</button>`;
      return `${head}<div class="habit ${h.done ? 'done' : ''}" style="--hc:${esc(h.color)}"><span class="em">${ico(h.icon || h.emoji || 'habit')}</span>
        <div class="grow"><div class="nm">${esc(h.name)}</div><div class="sub">${sub}</div></div>${control}</div>`;
    }).join('');
    box.innerHTML = `<section class="card fade-in">
      <div class="card-head"><div class="card-title">${ico('habit', 'sm')}Gewohnheiten</div><a class="linkbtn" href="#/gewohnheiten" style="padding:0">Verwalten</a></div>
      <div class="habit-progress"><b class="num" style="font-size:18px;color:var(--text-primary)">${data.done} von ${data.total}</b> erledigt<div class="progress"><i style="width:${pct}%"></i></div></div>
      ${rows}</section>`;
    const send = async (body) => {
      try { const r = await post('habit_log', { day, ...body }); if (onUpdate) onUpdate(r); habitList(box, r, day, onUpdate); }
      catch (e) { toast(e.message, 4000); }
    };
    const byId = (id) => items.find((x) => x.id === Number(id));
    box.querySelectorAll('[data-tick]').forEach((b) => b.addEventListener('click', () => {
      const h = byId(b.dataset.tick);
      b.classList.toggle('on');
      if (navigator.vibrate) navigator.vibrate(10);
      send({ id: h.id, done: !h.done });
    }));
    box.querySelectorAll('[data-inc],[data-dec]').forEach((b) => b.addEventListener('click', () => {
      const h = byId(b.dataset.inc || b.dataset.dec);
      const step = h.target_value >= 20 ? Math.round(h.target_value / 10) : (h.target_value % 1 || h.target_value <= 5 ? 0.5 : 1);
      send({ id: h.id, value: Math.max(0, h.value + (b.dataset.inc ? step : -step)) });
    }));
  }

  // ------------------------------------------------------------------ Verwalten
  async function renderHabits(args) {
    if (args[0] === 'bericht') return renderReport(args[1]);
    if (args[0]) return renderDetail(Number(args[0]));
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const d = await api('habits');
    const active = d.habits.filter((h) => !h.archived);
    const archived = d.habits.filter((h) => h.archived);
    const sched = (h) => h.schedule_type === 'daily' ? 'täglich' : (h.schedule_type === 'per_week' ? `${h.times_per_week}× pro Woche` : h.weekdays.map((w) => WD[w - 1]).join(', '));
    const row = (h) => `<li class="tap" data-id="${h.id}" style="--hc:${esc(h.color)}"><span class="badge-ico" style="color:${esc(h.color)};background:color-mix(in srgb, ${esc(h.color)} 16%, transparent)">${ico(h.icon || h.emoji || 'habit', 'sm')}</span>
      <span class="grow"><b>${esc(h.name)}</b><div class="small muted">${esc(sched(h))} · ${esc(d.parts[h.part_of_day])}${h.time_of_day ? ' ' + h.time_of_day : ''}${h.reminder ? ' · Erinnerung' : ''}${h.auto_source ? ' · automatisch' : ''}</div></span>${ico('next', 'sm chev')}</li>`;
    $app.innerHTML = `${topbar()}
      <header class="header"><div><div class="eyebrow">Routinen</div><h1>Gewohnheiten<span class="accent">.</span></h1></div>
        <button class="btn primary sm" id="newHabit">${ico('plus', 'sm')}Neu</button></header>
      ${!d.push.devices && active.some((h) => h.reminder) ? `<a class="banner" href="#/profil">${ico('bell')}<div class="grow">Für Erinnerungen bitte im Profil die <b>Mitteilungen aktivieren</b>.</div></a>` : ''}
      <section class="card">${active.length ? `<ul class="list">${active.map(row).join('')}</ul>` : '<p class="muted" style="margin:0">Noch keine Gewohnheiten. Tippe auf „Neu“.</p>'}</section>
      ${d.reports.length ? `<div class="section-title">Monatsberichte</div><section class="card"><ul class="list">${d.reports.map((r) => `<li class="tap" data-report="${r.month}"><span class="badge-ico">${ico('chart', 'sm')}</span><span class="grow">${esc(r.label)}</span><span class="num secondary">${r.rate != null ? r.rate + ' %' : ''}</span>${ico('next', 'sm chev')}</li>`).join('')}</ul></section>` : ''}
      <a class="btn ghost block" href="#/gewohnheiten/bericht/${today().slice(0, 7)}" style="margin-bottom:14px">${ico('chart', 'sm')}Diesen Monat bisher ansehen</a>
      ${archived.length ? `<details class="card"><summary class="small muted">Archiviert (${archived.length})</summary><ul class="list" style="margin-top:8px">${archived.map(row).join('')}</ul></details>` : ''}`;
    document.getElementById('newHabit').onclick = () => editor(null, d, () => renderHabits([]));
    $app.querySelectorAll('[data-id]').forEach((el) => el.addEventListener('click', () => { location.hash = '#/gewohnheiten/' + el.dataset.id; }));
    $app.querySelectorAll('[data-report]').forEach((el) => el.addEventListener('click', () => { location.hash = '#/gewohnheiten/bericht/' + el.dataset.report; }));
  }

  function editor(h, meta, after) {
    h = h || { name: '', emoji: 'habit', color: meta.colors[0], schedule_type: 'daily', weekdays: [1, 2, 3, 4, 5], times_per_week: 3, part_of_day: 'anytime', time_of_day: '', reminder: false, target_value: null, target_unit: '', auto_source: '', auto_threshold: null };
    const ICONS = ['habit', 'drop', 'lotus', 'stretch', 'book', 'moon', 'leaf', 'walk', 'run', 'dumbbell', 'snow', 'sun', 'phone', 'tooth', 'pill', 'edit', 'heart', 'clock'];
    h.emoji = h.icon || h.emoji || 'habit';
    sheet(`<h2>${h.id ? 'Gewohnheit bearbeiten' : 'Neue Gewohnheit'}</h2>
      <form id="hf">
        <label class="field"><span>Name</span><input name="name" value="${esc(h.name)}" maxlength="80" required placeholder="z. B. 3 Liter Wasser"></label>
        <div class="small secondary" style="margin-bottom:6px">Symbol</div>
        <div class="row" style="gap:6px;margin-bottom:12px">${ICONS.map((e) => `<button type="button" class="btn sm" data-emoji="${e}" aria-label="Symbol ${e}" aria-pressed="${h.emoji === e}" style="flex:none;width:42px;padding:0;${h.emoji === e ? 'outline:2px solid var(--accent-dot)' : ''}">${ico(e, 'sm')}</button>`).join('')}</div>
        <div class="small secondary" style="margin-bottom:6px">Farbe</div>
        <div class="swatches" style="margin-bottom:14px">${meta.colors.map((c) => `<button type="button" data-color="${c}" aria-pressed="${h.color === c}" style="background:${c}" aria-label="Farbe ${c}"></button>`).join('')}</div>
        <label class="field"><span>Wie oft?</span><select name="schedule_type">
          <option value="daily" ${h.schedule_type === 'daily' ? 'selected' : ''}>Täglich</option>
          <option value="weekdays" ${h.schedule_type === 'weekdays' ? 'selected' : ''}>An bestimmten Wochentagen</option>
          <option value="per_week" ${h.schedule_type === 'per_week' ? 'selected' : ''}>X-mal pro Woche</option></select></label>
        <div id="wdBox" class="daypick" style="margin:-4px 0 12px">${WD.map((w, i) => `<button type="button" data-wd="${i + 1}" aria-pressed="${h.weekdays.includes(i + 1)}">${w}</button>`).join('')}</div>
        <label class="field" id="tpwBox"><span>Wie oft pro Woche?</span><input name="times_per_week" type="number" min="1" max="7" value="${h.times_per_week || 3}"></label>
        <div class="row"><label class="field"><span>Tageszeit</span><select name="part_of_day">${Object.entries(meta.parts).map(([k, l]) => `<option value="${k}" ${h.part_of_day === k ? 'selected' : ''}>${l}</option>`).join('')}</select></label>
          <label class="field"><span>Uhrzeit (optional)</span><input name="time_of_day" type="time" value="${esc(h.time_of_day || '')}"></label></div>
        <label class="toggle-row"><span>Erinnerung aufs iPhone</span><input type="checkbox" name="reminder" ${h.reminder ? 'checked' : ''}></label>
        <div class="row" style="margin-top:10px"><label class="field"><span>Tagesziel (optional)</span><input name="target_value" type="number" step="0.5" min="0" value="${h.target_value ?? ''}" placeholder="z. B. 3"></label>
          <label class="field"><span>Einheit</span><input name="target_unit" value="${esc(h.target_unit)}" placeholder="Liter, Seiten …"></label></div>
        <label class="field"><span>Automatisch abhaken</span><select name="auto_source">${Object.entries(meta.auto).map(([k, a]) => `<option value="${k}" ${h.auto_source === k ? 'selected' : ''}>${a.label}${a.default ? ` (ab ${a.default} ${a.unit})` : ''}</option>`).join('')}</select></label>
        <label class="field" id="thrBox"><span>Schwelle</span><input name="auto_threshold" type="number" step="0.5" value="${h.auto_threshold ?? ''}" placeholder="Standard"></label>
        <button class="btn primary block" type="submit">Speichern</button>
        ${h.id ? `<div class="row" style="margin-top:10px"><button type="button" class="btn" id="archBtn">${h.archived ? 'Wiederherstellen' : 'Archivieren'}</button><button type="button" class="btn danger" id="delBtn">${ico('trash', 'sm')}Löschen</button></div>` : ''}
      </form>`, (el) => {
      const f = el.querySelector('#hf');
      let emoji = h.emoji; let color = h.color; const wds = new Set(h.weekdays);
      const vis = () => {
        el.querySelector('#wdBox').hidden = f.schedule_type.value !== 'weekdays';
        el.querySelector('#tpwBox').hidden = f.schedule_type.value !== 'per_week';
        el.querySelector('#thrBox').hidden = !f.auto_source.value;
      };
      f.schedule_type.addEventListener('change', vis); f.auto_source.addEventListener('change', vis); vis();
      el.querySelectorAll('[data-emoji]').forEach((b) => b.addEventListener('click', () => { emoji = b.dataset.emoji; el.querySelectorAll('[data-emoji]').forEach((x) => { x.style.outline = x === b ? '2px solid var(--accent-dot)' : ''; }); }));
      el.querySelectorAll('[data-color]').forEach((b) => b.addEventListener('click', () => { color = b.dataset.color; el.querySelectorAll('[data-color]').forEach((x) => x.setAttribute('aria-pressed', x === b)); }));
      el.querySelectorAll('[data-wd]').forEach((b) => b.addEventListener('click', () => { const n = Number(b.dataset.wd); if (wds.has(n)) wds.delete(n); else wds.add(n); b.setAttribute('aria-pressed', wds.has(n)); }));
      f.addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(f);
        const body = { id: h.id || 0, name: fd.get('name'), emoji, color, schedule_type: fd.get('schedule_type'), weekdays: [...wds], times_per_week: Number(fd.get('times_per_week')),
          part_of_day: fd.get('part_of_day'), time_of_day: fd.get('time_of_day'), reminder: f.reminder.checked, target_value: fd.get('target_value'), target_unit: fd.get('target_unit'),
          auto_source: fd.get('auto_source'), auto_threshold: fd.get('auto_threshold') };
        try { await post('habit_save', body); closeSheet(); toast('Gespeichert'); after(); } catch (ex) { toast(ex.message, 5000); }
      });
      const ab = el.querySelector('#archBtn');
      if (ab) ab.onclick = async () => { await post('habit_archive', { id: h.id, archived: !h.archived }); closeSheet(); location.hash = '#/gewohnheiten'; };
      const db = el.querySelector('#delBtn');
      if (db) db.onclick = async () => { if (!window.confirm('Gewohnheit und alle Einträge löschen? (Archivieren behält den Verlauf.)')) return; await post('habit_delete', { id: h.id }); closeSheet(); location.hash = '#/gewohnheiten'; };
    });
  }

  // ------------------------------------------------------------------ Detail
  async function renderDetail(id) {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const [d, meta] = await Promise.all([api('habit_detail', { params: { id } }), api('habits')]);
    const h = d.habit;
    const cal = d.calendar;
    // Kalender ab Montag ausrichten
    const first = parseDay(cal[0].day);
    const pad = (first.getDay() + 6) % 7;
    const cells = Array(pad).fill('<i class="none"></i>').concat(cal.map((c) => `<i class="${c.status}" title="${esc(dayLabel(c.day, { day: 'numeric', month: 'short' }))}${c.value ? ' · ' + valTxt(c.value) : ''}"></i>`));
    $app.innerHTML = `${topbar()}
      <button class="backlink" type="button">${ico('prev', 'sm')}Zurück</button>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">Gewohnheit</div><h1>${esc(h.name)}</h1></div>
        <button class="btn sm" id="editH">${ico('edit', 'sm')}Bearbeiten</button></header>
      <div class="mini-grid" style="margin-bottom:14px">
        <div><b>${d.streak.current}</b><span>aktuelle Serie (${esc(d.streak.unit)})</span></div>
        <div><b>${d.streak.longest}</b><span>längste Serie</span></div>
        <div><b>${d.rate != null ? d.rate + ' %' : '–'}</b><span>Erfolgsquote (90 T.)</span></div>
      </div>
      <section class="card" style="--hc:${esc(h.color)}">
        <div class="card-head"><div class="card-title">${ico('calendar', 'sm')}Letzte 90 Tage</div></div>
        <div class="heat" style="margin-bottom:6px">${WD.map((w) => `<span class="small muted" style="text-align:center">${w}</span>`).join('')}</div>
        <div class="heat">${cells.join('')}</div>
        <div class="legend"><span><i style="background:${esc(h.color)}"></i>erledigt</span><span><i style="border:1.5px dashed var(--border-strong)"></i>verpasst</span><span><i style="background:var(--surface-2)"></i>frei</span></div>
      </section>`;
    $app.querySelector('.backlink').addEventListener('click', () => history.back());
    document.getElementById('editH').onclick = () => editor(h, meta, () => renderDetail(id));
  }

  // ------------------------------------------------------------------ Monatsbericht
  async function renderReport(month) {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const r = await api('habit_report', { params: { month } });
    const s = r.stats || {};
    const c = C();
    const diff = s.overall_rate != null && s.prev_rate != null ? s.overall_rate - s.prev_rate : null;
    $app.innerHTML = `${topbar()}
      <button class="backlink" type="button">${ico('prev', 'sm')}Zurück</button>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">Monatsbericht${r.preview ? ' · bisher' : ''}</div><h1>${esc(r.label)}<span class="accent">.</span></h1></div></header>
      <div class="mini-grid" style="margin-bottom:14px">
        <div><b>${s.overall_rate != null ? s.overall_rate + ' %' : '–'}</b><span>erledigt</span></div>
        <div><b>${diff != null ? (diff >= 0 ? '+' : '') + diff : '–'}</b><span>Punkte zum Vormonat</span></div>
        <div><b>${s.miss_weekdays && s.miss_weekdays[0] && s.miss_weekdays[0].misses ? esc(s.miss_weekdays[0].weekday.slice(0, 2)) : '–'}</b><span>meiste Auslasser</span></div>
      </div>
      ${r.summary ? `<section class="card"><div class="card-head"><div class="card-title">${ico('spark', 'sm')}Fazit & Tipps</div></div><p class="reason" style="white-space:pre-line">${esc(r.summary)}</p></section>` : ''}
      ${(s.daily || []).length ? `<section class="card"><div class="card-head"><div class="card-title">${ico('chart', 'sm')}Erledigt pro Tag</div></div><div class="chart-box short"><canvas id="ch-rep"></canvas></div></section>` : ''}
      <section class="card"><div class="card-head"><div class="card-title">${ico('habit', 'sm')}Je Gewohnheit</div></div>
        ${(s.habits || []).length ? `<table class="data"><thead><tr><th>Gewohnheit</th><th>Quote</th><th>erledigt</th><th>Serie</th></tr></thead><tbody>
        ${s.habits.map((h) => `<tr><td>${esc(h.name)}</td><td><b>${h.rate != null ? h.rate + ' %' : '–'}</b></td><td>${h.done}/${h.due}</td><td>${h.longest_streak ?? '–'}</td></tr>`).join('')}</tbody></table>` : '<p class="muted small">Keine Daten.</p>'}
      </section>
      ${r.preview ? '<p class="small muted" style="text-align:center">Der fertige Bericht mit Tipps kommt am 1. des nächsten Monats (Mitteilung + Push).</p>' : ''}`;
    $app.querySelector('.backlink').addEventListener('click', () => history.back());
    if ((s.daily || []).length) {
      const o = D.baseOptions();
      o.scales.y.min = 0; o.scales.y.max = 100;
      o.plugins.tooltip.callbacks = { label: (ctx) => `${ctx.parsed.y} %` };
      o.plugins.tooltip.displayColors = false;
      D.chart(document.getElementById('ch-rep'), { type: 'bar', data: { labels: s.daily.map((x) => parseDay(x.day).getDate() + '.'), datasets: [{ data: s.daily.map((x) => x.rate), backgroundColor: c.s2, borderRadius: 4, maxBarThickness: 14 }] }, options: o });
    }
  }

  D.register('gewohnheiten', renderHabits);
  D.habitList = habitList;
})();
