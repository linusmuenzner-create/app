/* dirks3n – Kalender: Woche mit Terminen, Plänen und Planänderungen; Termine eintragen */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, fmt, toast, api, post, ico, topbar, sheet, closeSheet, dayLabel, addDays, today, KIND, changeCard, bindChanges, spin, parseDay } = D;
  const CAT_ICON = { football_match: 'ball', football_training: 'ball', sport: 'dumbbell', termin: 'calendar', other: 'spark', lernen: 'flag' };

  async function renderCalendar() {
    const ref = state.calDay || today();
    $app.innerHTML = topbar() + '<div class="skeleton" style="height:70px;background:none"></div><div class="skeleton" style="height:400px"></div>';
    const w = await api('calendar_week', { params: { day: ref } });
    const sun = addDays(w.monday, 6);
    const pending = w.pending || [];
    $app.innerHTML = `${topbar()}
      <header class="header fade-in"><div><div class="eyebrow">Woche · Pläne · Änderungen</div><h1>Kalender<span class="accent">.</span></h1></div>
        <button class="btn primary sm" id="addEv">${ico('plus', 'sm')}Termin</button></header>
      ${pending.length ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('spark', 'sm')}Offene Vorschläge vom Coach</div></div>${pending.map((c) => changeCard(c)).join('')}</section>` : ''}
      <div class="weeknav"><button class="iconbtn" id="wPrev" aria-label="Vorige Woche">${ico('prev')}</button>
        <span class="lbl">${esc(dayLabel(w.monday, { day: 'numeric', month: 'short' }))} – ${esc(dayLabel(sun, { day: 'numeric', month: 'short', year: 'numeric' }))}</span>
        <button class="iconbtn" id="wNext" aria-label="Nächste Woche">${ico('next')}</button></div>
      <section class="card fade-in">${w.days.map((d) => dayBlock(d)).join('')}</section>
      <div class="row" style="margin-bottom:14px"><a class="btn ghost" href="#/coach">${ico('chat', 'sm')}Dem Coach sagen</a><button class="btn ghost" id="fbBtn">${ico('ball', 'sm')}Fußball-Rhythmus</button></div>
      <button class="btn ghost block" id="icsSync">${ico('refresh', 'sm')}Externe Kalender (ICS) neu laden</button>
      <div class="legend" style="justify-content:center;margin-top:14px">${Object.entries(w.categories).map(([k, l]) => `<span class="cat-${k}"><i style="background:var(--cc)"></i>${esc(l)}</span>`).join('')}</div>`;

    document.getElementById('wPrev').onclick = () => { state.calDay = addDays(w.monday, -7); renderCalendar(); };
    document.getElementById('wNext').onclick = () => { state.calDay = addDays(w.monday, 7); renderCalendar(); };
    document.getElementById('addEv').onclick = () => eventSheet({ day: ref >= today() ? ref : today() }, w.categories);
    document.getElementById('fbBtn').onclick = () => D.footballSheet(w.football || undefined, renderCalendar);
    const ics = document.getElementById('icsSync');
    ics.onclick = async () => { const done = spin(ics, 'Lade …'); try { const r = await post('calendar_sync'); toast(r.message, 4500); renderCalendar(); } catch (e) { toast(e.message, 5000); done(); } };
    $app.querySelectorAll('[data-ev]').forEach((el) => el.addEventListener('click', () => {
      const d = w.days.find((x) => x.day === el.dataset.day);
      const ev = d.events.find((e) => String(e.id) === el.dataset.ev);
      if (ev.origin === 'study' || ev.category === 'lernen') location.hash = '#/lernen/plan';
      else if (ev.editable) eventSheet(ev, w.categories, el.dataset.day);
      else toast('Importierter Termin – bitte im Ursprungskalender ändern');
    }));
    $app.querySelectorAll('[data-addday]').forEach((b) => b.addEventListener('click', () => eventSheet({ day: b.dataset.addday }, w.categories)));
    bindChanges($app, renderCalendar);
    state.onRefresh = renderCalendar;
  }

  function dayBlock(d) {
    const isToday = d.day === today();
    const dec = d.decision;
    const k = dec ? (KIND[dec.kind] || { icon: 'pulse' }) : null;
    const applied = (d.changes || []).filter((c) => c.status === 'applied');
    return `<div class="daycol ${isToday ? 'today' : ''}">
      <div class="dh"><b>${esc(dayLabel(d.day, { weekday: 'long', day: 'numeric', month: 'numeric' }))}${isToday ? ' · heute' : ''}</b>
        <span style="display:flex;gap:6px;align-items:center">${d.football ? `<span class="md ${d.football === 'MD' ? 'MD' : ''}">${esc(d.football)}</span>` : ''}<button class="iconbtn" data-addday="${d.day}" aria-label="Termin am ${esc(d.day)} hinzufügen" style="width:30px;height:30px">${ico('plus', 'sm')}</button></span></div>
      ${d.events.map((e) => `<div class="ev cat-${esc(e.category)}" data-ev="${e.id}" data-day="${d.day}"><span class="catbar"></span><span class="t">${e.all_day ? 'ganzt.' : esc(e.start_at.slice(11, 16))}</span>
        <span class="grow">${esc(e.title)}${e.repeat_weekly ? ' <span class="muted small">· jede Woche</span>' : ''}${e.origin === 'coach' ? ' <span class="muted small">· Coach</span>' : ''}${e.origin === 'ics' ? ' <span class="muted small">· extern</span>' : ''}${e.origin === 'study' ? ' <span class="muted small">· Lernplan</span>' : ''}</span>${ico(CAT_ICON[e.category] || 'calendar', 'sm')}</div>`).join('')}
      ${dec ? `<div class="plan-pill ${dec.train ? '' : 'rest'}">${ico(k.icon, 'sm')}<span><b>${esc(dec.kind)}</b>${dec.focus && dec.focus !== dec.kind ? ' · ' + esc(dec.focus) : ''}${dec.train && dec.intensity ? ' · ' + esc(dec.intensity) : ''}${dec.duration_min ? ' · ' + dec.duration_min + ' min' : ''}${dec.engine === 'coach' ? ' · geändert' : ''}</span></div>` : ''}
      ${applied.map((c) => `<div class="small muted" style="margin-top:4px">${ico('refresh', 'sm')} ${c.initiator === 'user' ? 'Deine Änderung' : 'Coach-Vorschlag übernommen'}: ${esc(D.planLine(c.old))} → <b>${esc(D.planLine(c.new))}</b></div>`).join('')}
      ${(d.workouts || []).map((wo) => `<div class="small secondary" style="margin-top:4px">${ico('check', 'sm')} ${esc(wo.activity)} · ${esc(wo.start)} · ${fmt(wo.duration_min)} min</div>`).join('')}
      ${!d.events.length && !dec && !(d.workouts || []).length ? '<div class="small muted">–</div>' : ''}
    </div>`;
  }

  function eventSheet(ev, cats, occDay) {
    const isNew = !ev.id;
    const day = ev.day || (ev.start_at || '').slice(0, 10) || today();
    const from = ev.start_at ? ev.start_at.slice(11, 16) : '18:00';
    const to = ev.end_at ? ev.end_at.slice(11, 16) : '';
    sheet(`<h2>${isNew ? 'Neuer Termin' : 'Termin bearbeiten'}</h2>
      <form id="ef">
        <label class="field"><span>Art</span><select name="category">${Object.entries(cats).map(([k, l]) => `<option value="${k}" ${(ev.category || 'sport') === k ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></label>
        <label class="field"><span>Titel (optional)</span><input name="title" value="${esc(ev.title || '')}" maxlength="200" placeholder="z. B. Pokalspiel, Laufgruppe, Physio"></label>
        <div class="row"><label class="field"><span>Tag</span><input name="day" type="date" value="${esc(ev.series_start ? ev.series_start.slice(0, 10) : day)}" required></label></div>
        <div class="row"><label class="field"><span>Von</span><input name="from" type="time" value="${esc(from)}"></label><label class="field"><span>Bis</span><input name="to" type="time" value="${esc(to)}"></label></div>
        <label class="toggle-row"><span>Ganztägig</span><input type="checkbox" name="all_day" ${ev.all_day ? 'checked' : ''}></label>
        <label class="toggle-row"><span>Jede Woche wiederholen</span><input type="checkbox" name="repeat_weekly" ${ev.repeat_weekly ? 'checked' : ''}></label>
        <label class="field" id="untilBox" style="margin-top:8px"><span>Wiederholen bis (optional)</span><input name="repeat_until" type="date" value="${esc(ev.repeat_until || '')}"></label>
        <label class="field" style="margin-top:8px"><span>Notiz (optional)</span><input name="notes" value="${esc(ev.notes || '')}" maxlength="500"></label>
        <p class="small muted">Fußballspiele und -trainings steuern die Belastung drumherum (kein schweres Beintraining am Tag vor dem Spiel, Erholung danach).</p>
        <button class="btn primary block" type="submit">Speichern</button>
        ${!isNew ? `<div class="row" style="margin-top:10px">${ev.repeat_weekly && occDay ? `<button type="button" class="btn" id="delOne">Nur am ${esc(dayLabel(occDay, { day: 'numeric', month: 'numeric' }))} entfernen</button>` : ''}<button type="button" class="btn danger" id="delAll">${ico('trash', 'sm')}${ev.repeat_weekly ? 'Ganze Serie löschen' : 'Löschen'}</button></div>` : ''}
      </form>`, (el) => {
      const f = el.querySelector('#ef');
      const vis = () => { el.querySelector('#untilBox').hidden = !f.repeat_weekly.checked; };
      f.repeat_weekly.addEventListener('change', vis); vis();
      f.addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(f);
        try {
          const r = await post('event_save', { id: ev.id || 0, category: fd.get('category'), title: fd.get('title'), day: fd.get('day'), from: fd.get('from'), to: fd.get('to'),
            all_day: f.all_day.checked, repeat_weekly: f.repeat_weekly.checked, repeat_until: fd.get('repeat_until'), notes: fd.get('notes') });
          closeSheet();
          toast(r.pending && r.pending.length ? 'Gespeichert – der Coach hat einen Vorschlag für deinen Plan' : 'Gespeichert', 4500);
          state.calDay = fd.get('day');
          if (location.hash.startsWith('#/kalender')) renderCalendar(); else location.hash = '#/kalender';
        } catch (ex) { toast(ex.message, 5000); }
      });
      const one = el.querySelector('#delOne');
      if (one) one.onclick = async () => { await post('event_delete', { id: ev.id, only_day: occDay }); closeSheet(); renderCalendar(); };
      const all = el.querySelector('#delAll');
      if (all) all.onclick = async () => { if (!window.confirm('Wirklich löschen?')) return; await post('event_delete', { id: ev.id }); closeSheet(); renderCalendar(); };
    });
  }

  D.register('kalender', renderCalendar);
  D.eventSheet = eventSheet;
  void parseDay;
})();
