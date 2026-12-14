/* dirks3n – Sonntags-Planung: Termine erkennen, Woche ansehen, bestätigen */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, toast, api, post, spin, ico, topbar, sheet, closeSheet, dayLabel, addDays } = D;

  async function renderWeekPlan() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const w = await api('weekplan', { params: state.wpWeek ? { week: state.wpWeek } : {} });
    const ci = await api('tms_checkin_data', { params: { week: w.week_start } }).catch(() => null);
    const cats = w.categories;
    const evRow = (e, i) => `<li class="cat-${esc(e.category)}"><span class="catbar"></span><span class="grow"><b>${esc(e.title)}</b><div class="small muted">${esc(dayLabel(e.day, { weekday: 'short', day: 'numeric', month: 'numeric' }))} ${e.all_day ? 'ganztägig' : esc(e.from) + (e.to ? '–' + esc(e.to) : '')} · ${esc(cats[e.category] || '')}</div></span><button class="iconbtn" data-rm="${i}">${ico('x', 'sm')}</button></li>`;
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/heute">${ico('prev', 'sm')}Heute</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">Woche ab ${esc(dayLabel(w.week_start, { day: 'numeric', month: 'long' }))} · ${w.status === 'bestaetigt' ? 'bestätigt' : 'Entwurf'}</div><h1>Woche planen<span class="accent">.</span></h1></div></header>
      <div class="weeknav"><button class="iconbtn" id="wpPrev" aria-label="Woche zurück">${ico('prev')}</button><span class="lbl">${esc(dayLabel(w.week_start, { day: 'numeric', month: 'short' }))} – ${esc(dayLabel(addDays(w.week_start, 6), { day: 'numeric', month: 'short' }))}</span><button class="iconbtn" id="wpNext" aria-label="Woche vor">${ico('next')}</button></div>
      <div class="chat" style="padding-bottom:10px">
        ${ci && ci.active ? checkinHtml(ci) : ''}
        <div class="msg assistant">Welche Termine stehen nächste Woche an? Schule/Uni, Fußball, Spiele, Arzt, privat … schreib einfach frei.</div>
        <form class="proposal" id="wp1"><textarea id="wpText" placeholder="z. B. Mo–Fr Schule bis 13 Uhr, Di und Do 19 Uhr Training, Mi 16 Uhr Zahnarzt, Sa 15 Uhr Spiel in Musterstadt">${esc(w.text)}</textarea>
          <button class="btn primary block" style="margin-top:8px">${ico('spark', 'sm')}Termine erkennen</button></form>
        ${w.questions.length ? `<div class="msg assistant">${w.questions.map(esc).join('<br>')}<br><span class="small muted">Antwort einfach oben ergänzen und nochmal „Termine erkennen“.</span></div>` : ''}
        ${w.events.length || w.status !== 'neu' ? `<div class="proposal"><div class="card-title" style="margin-bottom:6px">${ico('calendar', 'sm')}Erkannte Termine (${w.events.length})</div><ul class="list">${w.events.map(evRow).join('')}</ul>
          <button class="linkbtn" id="addEv">${ico('plus', 'sm')}Termin ergänzen</button></div>` : ''}
        ${w.status !== 'neu' ? `<form class="proposal" id="wp2"><button class="btn primary block">${ico('spark', 'sm')}Wochenplan erstellen</button></form>` : ''}
        ${w.days.length ? `<div class="proposal"><div class="card-title" style="margin-bottom:6px">${ico('check', 'sm')}Wochenplan zur Bestätigung</div>
          ${(w.warnings || []).map((x) => `<div class="warn">${ico('warn', 'sm')}<span>${esc(x)}</span></div>`).join('')}
          ${w.days.map((d) => `<div class="daycol"><div class="dh"><b>${esc(d.weekday)}</b></div>
            ${[...d.events.map((e) => `<div class="wp-line">${ico('calendar', 'sm')}<span>${esc(e.from)} ${esc(e.title)}</span></div>`), ...d.new_events.map((e) => `<div class="wp-line new">${ico('plus', 'sm')}<span>${e.all_day ? '' : esc(e.from)} ${esc(e.title)} <span class="tag">neu</span></span></div>`)].join('')}
            ${(d.study || []).filter((x) => x.status !== 'verpasst').map((x) => `<div class="wp-line learn">${ico('book', 'sm')}<span>${esc(x.time || '')} ${esc(x.title)} · ${x.minutes} min</span></div>`).join('')}
            <div class="wp-line train">${ico('dumbbell', 'sm')}<span>${esc(d.training.text)}</span></div><div class="wp-line muted">${ico('lotus', 'sm')}<span>Yoga ${d.training.yoga} min · ${d.habits} Gewohnheiten</span></div></div>`).join('')}
          <p class="small muted">Das Training entscheidet die KI weiterhin jeden Morgen nach Schlaf & HRV – hier siehst du die Richtung je nach Terminen.</p>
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
    if (f2) f2.addEventListener('submit', async (e) => { e.preventDefault(); const b = f2.querySelector('button'); const done = spin(b, 'Plane …'); try { await post('weekplan_build', { week: w.week_start }); renderWeekPlan(); } catch (ex) { toast(ex.message, 7000); done(); } });
    const cf = document.getElementById('ciForm');
    if (cf) {
      let rating = ci.checkin ? ci.checkin.rating : 3;
      cf.querySelectorAll('[data-r]').forEach((b) => b.addEventListener('click', () => { rating = Number(b.dataset.r); cf.querySelectorAll('[data-r]').forEach((x) => x.setAttribute('aria-pressed', String(x === b))); }));
      // Update 10: einfach schreiben („Mo 90, Di 17–18:30, Sa frei“) → Felder ausfüllen; gespeichert wird erst mit „Lernwoche planen“
      const apply = (p, from) => {
        Object.entries(p.avail || {}).forEach(([d, m]) => { cf['av' + d].value = m; cf['av' + d].classList.add('prefilled'); });
        for (let i = 1; i <= 7; i++) if (p.avail && p.avail[i] !== undefined) { const wn = (p.windows || {})[i]; cf['wf' + i].value = wn ? wn[0] : ''; cf['wt' + i].value = wn ? wn[1] : ''; }
        if (p.windows && Object.keys(p.windows).length) cf.querySelector('#ciWin').open = true;
        const n = Object.keys(p.avail || {}).length;
        document.getElementById('ciParseOut').innerHTML = `<div class="${(p.unparsed || []).length ? 'warn' : 'small'}">${(p.unparsed || []).length ? ico('warn', 'sm') : ''}<span>${n} Tag${n === 1 ? '' : 'e'} übernommen${from ? ' ' + esc(from) : ''}. ${(p.unparsed || []).length ? 'Nicht verstanden: „' + (p.unparsed || []).map(esc).join('“, „') + '“. ' : ''}Bitte prüfen und dann „Lernwoche planen“.</span></div>`;
      };
      document.getElementById('ciParse').onclick = async () => {
        const txt = cf.ciText.value.trim(); if (!txt) return;
        try { const p = await post('tms_checkin_parse', { text: txt }); if (!Object.keys(p.avail || {}).length) { toast('Keine Tage erkannt. Beispiel: Mo 90, Di 17-18:30, Sa frei', 6000); return; } apply(p); } catch (ex) { toast(ex.message, 6000); }
      };
      let pre = null;
      try { pre = JSON.parse(sessionStorage.getItem('d3_avail_prefill') || 'null'); } catch (e) { pre = null; }
      if (pre && pre.week === w.week_start) { try { sessionStorage.removeItem('d3_avail_prefill'); } catch (e) { /* egal */ } cf.ciText.value = pre.text || ''; apply(pre, 'aus dem Coach-Chat'); cf.scrollIntoView({ block: 'center' }); }
      cf.addEventListener('submit', async (e) => {
        e.preventDefault(); const b = cf.querySelector('button[type=submit]'); const done = spin(b, 'Plane die Lernwoche …');
        const avail = {}; for (let i = 1; i <= 7; i++) avail[i] = Number(cf['av' + i].value);
        const windows = {}; for (let i = 1; i <= 7; i++) { const f = cf['wf' + i].value, t = cf['wt' + i].value; if (f && t) windows[i] = [f, t]; }
        const hard = [...cf.querySelectorAll('[name=hard]:checked')].map((x) => Number(x.value));
        try { const r = await post('tms_checkin', { week: w.week_start, avail, windows, hard, rating, note: cf.note.value }); toast(`Lernwoche geplant: ${r.sessions || 0} Einheiten${r.conflicts ? `, ${r.conflicts} Konflikte` : ''}`, 5000); window.D3.celebrate && window.D3.celebrate({ xp: [{ xp: 10 }] }); renderWeekPlan(); } catch (ex) { toast(ex.message, 7000); done(); }
      });
    }
    const ok = document.getElementById('wpOk');
    if (ok) ok.onclick = async () => { const done = spin(ok, 'Trage ein …'); try { await post('weekplan_confirm', { week: w.week_start }); toast('Woche steht im Kalender'); renderWeekPlan(); } catch (ex) { toast(ex.message, 7000); done(); } };
  }

  /** Lern-Check-in (Sonntag): Rückblick, schwere Abschnitte, Lernzeit der neuen Woche */
  function checkinHtml(ci) {
    const WDN = ['', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
    const pct = ci.last.planned ? Math.round(ci.last.done / ci.last.planned * 100) : 0;
    return `<div class="msg assistant">Kurzer Lern-Check-in: Letzte Woche hast du ${Math.round(ci.last.done / 6) / 10} von ${Math.round(ci.last.planned / 6) / 10} Stunden gelernt (${pct} %). Wie lief es?</div>
      <form class="proposal" id="ciForm">${ci.checkin ? '<p class="small" style="margin:0 0 6px"><b>Schon ausgefüllt</b> – du kannst es ändern.</p>' : ''}
        <div class="segment" style="margin-bottom:8px">${[1, 2, 3, 4, 5].map((r) => `<button type="button" data-r="${r}" aria-pressed="${(ci.checkin ? ci.checkin.rating : 3) === r}">${['', 'schlecht', 'mäßig', 'okay', 'gut', 'super'][r]}</button>`).join('')}</div>
        ${ci.units.length ? `<div class="small secondary" style="margin-bottom:4px">Was war schwer? (kommt öfter zur Wiederholung)</div><div class="chips">${ci.units.map((u) => `<label class="chip check"><input type="checkbox" name="hard" value="${u.id}" ${u.hard ? 'checked' : ''}>${esc(u.label)}</label>`).join('')}</div>` : ''}
        <div class="small secondary" style="margin:8px 0 4px">Lernzeit nächste Woche (Minuten pro Tag)</div>
        <label class="field" style="margin-bottom:6px"><span>Einfach schreiben (optional)</span><textarea name="ciText" rows="2" maxlength="800" placeholder="z. B. Mo 90, Di 17-18:30, Mi 1,5 h, Sa frei, So 2 h"></textarea></label>
        <button type="button" class="btn sm ghost" id="ciParse">${ico('check', 'sm')}Übernehmen</button><div id="ciParseOut" style="margin-top:6px"></div>
        <div class="vp-times" style="grid-template-columns:repeat(7,1fr)">${[1, 2, 3, 4, 5, 6, 7].map((i) => `<label style="text-align:center;font-size:12px">${WDN[i]}<input name="av${i}" type="number" inputmode="numeric" min="0" max="600" step="5" value="${ci.avail[i]}"></label>`).join('')}</div>
        <p class="small muted" style="margin:4px 0 0">Der Plan füllt genau diese Minuten (ohne die Pausen zwischen den Blöcken).</p>
        <details id="ciWin" style="margin-top:6px"${ci.windows && Object.values(ci.windows).some((x) => x.set) ? ' open' : ''}><summary class="small secondary">Uhrzeiten nur für diese Woche (optional)</summary>
          ${[1, 2, 3, 4, 5, 6, 7].map((i) => { const x = (ci.windows || {})[i] || { set: false, win: ['', ''] }; return `<div class="row ci-win"><span class="small" style="width:28px">${WDN[i]}</span><input type="time" name="wf${i}" value="${x.set ? esc(x.win[0]) : ''}" aria-label="${WDN[i]} von"><span class="small muted">bis</span><input type="time" name="wt${i}" value="${x.set ? esc(x.win[1]) : ''}" aria-label="${WDN[i]} bis"><span class="small muted ci-std">${x.set ? '' : 'sonst ' + esc(x.win[0]) + '–' + esc(x.win[1])}</span></div>`; }).join('')}
        </details>
        <label class="field" style="margin-top:8px"><span>Notiz (optional)</span><input name="note" maxlength="500" value="${esc(ci.checkin ? ci.checkin.note : '')}" placeholder="z. B. Mittwoch Klausur, wenig Zeit"></label>
        <button type="submit" class="btn primary block">${ico('book', 'sm')}Lernwoche planen</button></form>`;
  }

  D.register('wochenplanung', renderWeekPlan);
})();
