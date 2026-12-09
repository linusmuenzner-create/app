/* dirks3n – Sonntags-Planung: Termine erkennen, Woche ansehen, bestätigen */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, toast, api, post, spin, ico, topbar, sheet, closeSheet, dayLabel, addDays } = D;

  async function renderWeekPlan() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const w = await api('weekplan', { params: state.wpWeek ? { week: state.wpWeek } : {} });
    const cats = w.categories;
    const evRow = (e, i) => `<li class="cat-${esc(e.category)}"><span class="catbar"></span><span class="grow"><b>${esc(e.title)}</b><div class="small muted">${esc(dayLabel(e.day, { weekday: 'short', day: 'numeric', month: 'numeric' }))} ${e.all_day ? 'ganztägig' : esc(e.from) + (e.to ? '–' + esc(e.to) : '')} · ${esc(cats[e.category] || '')}</div></span><button class="iconbtn" data-rm="${i}">${ico('x', 'sm')}</button></li>`;
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/heute">${ico('prev', 'sm')}Heute</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">Woche ab ${esc(dayLabel(w.week_start, { day: 'numeric', month: 'long' }))} · ${w.status === 'bestaetigt' ? 'bestätigt' : 'Entwurf'}</div><h1>Woche planen<span class="accent">.</span></h1></div></header>
      <div class="weeknav"><button class="iconbtn" id="wpPrev" aria-label="Woche zurück">${ico('prev')}</button><span class="lbl">${esc(dayLabel(w.week_start, { day: 'numeric', month: 'short' }))} – ${esc(dayLabel(addDays(w.week_start, 6), { day: 'numeric', month: 'short' }))}</span><button class="iconbtn" id="wpNext" aria-label="Woche vor">${ico('next')}</button></div>
      <div class="chat" style="padding-bottom:10px">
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
    const ok = document.getElementById('wpOk');
    if (ok) ok.onclick = async () => { const done = spin(ok, 'Trage ein …'); try { await post('weekplan_confirm', { week: w.week_start }); toast('Woche steht im Kalender'); renderWeekPlan(); } catch (ex) { toast(ex.message, 7000); done(); } };
  }

  D.register('wochenplanung', renderWeekPlan);
})();
