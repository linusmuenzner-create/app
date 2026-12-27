/* dirks3n – Update 16: Startseite „Heute“
 * Kopf (Logo, Home, Datum, Sync-Punkt, Kalender) + Wochenleiste + fünf feste Blöcke in dieser Reihenfolge:
 * 1 Bereitschaft / Body Battery  2 Körperdaten  3 Training heute  4 Kalender heute  5 Habits.
 * Ausnahme: Hinweisstreifen für Dringendes (ausblendbar). Alles andere liegt in den Tabs.
 */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, fmt, ico, api, post, toast, sheet, closeSheet, dayLabel, today } = D;
  const LS = 'd3-alerts-hidden';

  const hidden = () => { try { return JSON.parse(localStorage.getItem(LS) || '[]'); } catch (e) { return []; } };
  const hide = (id) => { try { localStorage.setItem(LS, JSON.stringify([...hidden(), id].slice(-60))); } catch (e) { /* privat */ } };

  function syncText(s) {
    if (!s || s.min == null) return 'noch keine Daten';
    if (s.min < 1) return 'gerade eben';
    if (s.min < 60) return `vor ${s.min} Min.`;
    const h = Math.floor(s.min / 60);
    return h < 48 ? `vor ${h} Std.` : `vor ${Math.floor(h / 24)} Tagen`;
  }
  const SYNC_LBL = { gruen: 'aktuell', gelb: 'etwas älter', rot: 'veraltet', grau: 'keine Daten' };

  function head(d) {
    const s = d.sync || {};
    return `<header class="h16-head">
      <a class="brand-lnk" href="#/heute" aria-label="Startseite"><img class="brand-logo" src="assets/icons/icon-192.png" alt="" width="40" height="40"></a>
      <div class="h16-t"><h1>Home</h1><span>${esc(dayLabel(d.day, { weekday: 'short', day: 'numeric', month: 'long' }))}</span></div>
      <a class="h16-sync" href="#/einstellungen/garmin/vollstaendigkeit" aria-label="Datenstand: ${esc(SYNC_LBL[s.level] || '')}, ${esc(syncText(s))}"><i class="sd ${esc(s.level || 'grau')}"></i>${esc(syncText(s))}</a>
      <a class="topbtn" href="#/kalender" aria-label="Kalender öffnen">${ico('calendar')}</a>
    </header>`;
  }

  function weekStrip(d) {
    return `<div class="wk" role="group" aria-label="Tag wählen">${d.week.map((w) => `<button type="button" data-day="${w.day}" class="${esc(w.state)}${w.day === d.day ? ' sel' : ''}"
      aria-label="${esc(dayLabel(w.day, { weekday: 'long', day: 'numeric', month: 'long' }))}${w.done ? ', Training erledigt' : ''}" ${w.day === d.day ? 'aria-current="date"' : ''}>${esc(w.wd)}<b>${w.dnum}</b></button>`).join('')}</div>`;
  }

  function alerts(d) {
    const h = hidden();
    const list = (d.alerts || []).filter((a) => !h.includes(a.id));
    if (!list.length) return '';
    return `<div class="alerts">${list.map((a) => `<div class="alert" data-id="${esc(a.id)}"><a href="${esc(a.link)}">${esc(a.text)}</a><button type="button" class="al-x" aria-label="Hinweis ausblenden">${ico('x', 'sm')}</button></div>`).join('')}</div>`;
  }

  /** Halbring: 0 bis 100 */
  function hring(score, label) {
    const r = 70, c = Math.PI * r;
    const has = score != null;
    const off = has ? c * (1 - Math.max(0, Math.min(100, score)) / 100) : c;
    return `<div class="hring accent" role="img" aria-label="${has ? `Bereitschaft ${score} von 100, ${esc(label)}` : 'Bereitschaft unvollständig'}">
      <svg viewBox="0 0 160 92"><path class="tr" d="M10 82 A70 70 0 0 1 150 82"/><path class="vl" d="M10 82 A70 70 0 0 1 150 82" stroke-dasharray="${c.toFixed(1)}" stroke-dashoffset="${c.toFixed(1)}" data-off="${off.toFixed(1)}"/></svg>
      <div class="mid">${has ? `<b>${score}</b>` : '<b class="muted">Unvollständig</b>'}<span>${esc(has ? label : 'Daten fehlen')}</span></div></div>`;
  }

  function block1(d) {
    const r = d.readiness; const bb = r.bb || {};
    return `<a class="card in16 b16" href="#/koerper/erholung" aria-label="Bereitschaft und Body Battery, Details öffnen">
      <div class="lbl-row"><span class="eyebrow">Trainingsbereitschaft</span>${ico('next', 'sm chev')}</div>
      <div class="rdy16">${hring(r.score, r.status)}
        <div class="bb"><span class="eyebrow">Body Battery</span>
          ${bb.now != null ? `<div class="h-num">${bb.now}<small>jetzt</small></div>` : '<div class="h-num muted">keine Daten</div>'}
          <span class="small secondary">${bb.morning != null ? `Morgens ${bb.morning}` : 'Morgenwert: keine Daten'}${bb.now_at ? ` · Stand ${esc(bb.now_at)}` : ''}</span></div></div>
      ${r.incomplete && r.missing && r.missing.length ? `<p class="small secondary" style="margin:12px 0 0">Es fehlt: ${esc(r.missing.join(', '))}.</p>` : ''}
      ${r.reasons.length ? `<ul class="reasons">${r.reasons.map((x) => `<li class="${esc(x.tone || '')}">${esc(x.t)}</li>`).join('')}</ul>` : ''}</a>`;
  }

  function bars(vals) {
    const nums = vals.filter((v) => v != null);
    const max = nums.length ? Math.max(...nums) : 0;
    return `<div class="vbars" aria-hidden="true">${vals.map((v, i) => v == null ? '<i class="none"></i>'
      : `<i class="${i === vals.length - 1 ? 'now' : 'v'}" style="height:${max > 0 ? Math.max(10, Math.round(v / max * 100)) : 10}%;animation-delay:${i * 30}ms"></i>`).join('')}</div>`;
  }

  function block2(d) {
    return `<div class="sec-h"><h2>Körperdaten</h2><a href="#/koerper">Alle</a></div>
      <div class="ktiles six">${d.tiles.map((t) => `<a class="ktile in16" href="${esc(t.link)}" aria-label="${esc(t.name)}: ${t.text ? esc(t.text) : 'keine Daten'}">
        <span class="eyebrow">${esc(t.name)}</span>
        ${t.text ? `<div class="h-num">${esc(t.text)}</div>` : '<div class="h-num muted">keine Daten</div>'}
        ${t.extra ? `<span class="small secondary">${esc(t.extra)}</span>` : ''}
        ${bars(t.bars)}
        <span class="cmp">${esc(t.cmp || (t.baseline != null ? 'heute noch kein Wert' : 'noch kein Schnitt'))}</span></a>`).join('')}</div>`;
  }

  function startLink(u) {
    const k = (u.kind || '').toLowerCase();
    if (k.includes('yoga') || k.includes('mobil')) return '#/yoga';
    return '#/training';
  }

  function unitHtml(u, day) {
    const meta = [u.time ? `${u.time}${u.end ? '–' + u.end : ''} Uhr` : null, u.duration_min ? `${u.duration_min} min` : null, u.intensity || null].filter(Boolean).join(' · ');
    const r = u.result;
    return `<div class="tu" data-uid="${esc(u.uid)}">
      <div class="grow"><b>${esc(u.title)}</b>
        <div class="meta">${esc(meta)}${u.duty ? ` <span class="duty">${ico('shield', 'sm')}Pflicht</span>` : ''}</div>
        ${u.done && r ? `<div class="match"><span class="donebadge">${ico('check', 'sm')}Erledigt</span>
          <div class="kv"><span><b>${r.duration_min}</b> min</span>${r.avg_hr ? `<span>Puls <b>${r.avg_hr}</b></span>` : ''}${r.load != null ? `<span>Belastung <b>${fmt(r.load)}</b></span>` : ''}${r.distance_km ? `<span><b>${fmt(r.distance_km, 1)}</b> km</span>` : ''}${r.score != null ? `<span>Bewertung <b>${r.score}</b></span>` : ''}</div>
          ${r.sentence ? `<div>${esc(r.sentence)}</div>` : ''}
          <div class="small muted" style="margin-top:4px">${esc(u.match_text || '')}</div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px"><a class="btn sm" href="#/training/w/${r.id}">Ausführliche Bewertung</a><button type="button" class="btn sm ghost tt-fix" data-uid="${esc(u.uid)}">Zuordnung ändern</button></div></div>`
        : `${u.how === 'gelöst' ? '<div class="small muted" style="margin-top:4px">Von dir als nicht erledigt markiert.</div>' : ''}
           <div style="margin-top:6px"><button type="button" class="btn sm ghost tt-fix" data-uid="${esc(u.uid)}">Training zuordnen</button></div>`}
      </div>
      ${u.done ? '' : `<a class="btn primary" href="${startLink(u)}">Start</a>`}</div>`;
  }

  function block3(d) {
    const t = d.training;
    return `<section class="card in16"><div class="card-head"><div class="card-title">${ico('dumbbell', 'sm')}Training heute</div>${t.total ? `<span class="small secondary">${t.done} von ${t.total} erledigt</span>` : ''}</div>
      ${t.units.length ? t.units.map((u) => unitHtml(u, d.day)).join('') : `<p class="secondary" style="margin:0">${d.is_today ? 'Heute ist kein Training geplant.' : 'Kein Training geplant.'}</p>`}
      ${t.extra.length ? `<div class="eyebrow" style="margin:14px 0 4px">Zusätzlich erledigt</div>${t.extra.map((r) => `<a class="zrow" href="#/training/w/${r.id}"><span class="grow"><span class="t">${esc(r.activity)}</span><span class="s" style="display:block">${esc(r.start || '')} · ${r.duration_min} min${r.avg_hr ? ' · Puls ' + r.avg_hr : ''} · ${esc(r.source)}</span></span><span class="v">${r.score != null ? r.score : ''}</span></a>`).join('')}` : ''}
    </section>`;
  }

  function block4(d) {
    const a = d.agenda || { items: [], all_day: [] };
    const now = d.is_today ? d.now : null;
    let nextIdx = -1;
    if (now) nextIdx = a.items.findIndex((x) => x.start > now && x.kind !== 'erledigt');
    let rows = ''; let nowDone = !now;
    a.items.forEach((x, i) => {
      if (!nowDone && x.start > now) { rows += `<div class="now" aria-label="Jetzt ${esc(now)}"><span class="t">${esc(now)}</span><hr></div>`; nowDone = true; }
      const past = now && x.end <= now;
      rows += `<a class="${past ? 'past' : ''}${i === nextIdx ? ' next' : ''}" href="${esc(x.link || '#/kalender')}"><span class="t">${esc(x.start)}</span><i class="d"></i>
        <span class="x"><b>${esc(x.title)}</b><small>${esc(x.end ? x.start + '–' + x.end : '')}${x.sub ? ' · ' + esc(x.sub) : ''}${x.conflict ? ' · Überschneidung' : ''}</small></span></a>`;
    });
    if (!nowDone) rows += `<div class="now"><span class="t">${esc(now)}</span><hr></div>`;
    return `<section class="card in16"><div class="card-head"><div class="card-title">${ico('calendar', 'sm')}Kalender heute</div><a class="small" href="#/kalender">Öffnen</a></div>
      ${a.all_day && a.all_day.length ? `<div class="chips" style="margin-top:0">${a.all_day.map((x) => `<span class="chip">${esc(x.title)}</span>`).join('')}</div>` : ''}
      ${a.items.length ? `<div class="tl">${rows}</div>` : `<p class="secondary" style="margin:0">Keine Termine${d.is_today ? ' heute' : ''}.</p>`}</section>`;
  }

  function block5(d) {
    const h = d.habits || { items: [] };
    return `<section class="card in16"><div class="card-head"><div class="card-title">${ico('habit', 'sm')}Habits</div>${h.total ? `<span class="small secondary">${h.done} von ${h.total}</span>` : `<a class="small" href="#/gewohnheiten">Einrichten</a>`}</div>
      ${h.items.length ? `<div class="hpills">${h.items.map((x) => `<button type="button" class="hpill${x.done ? ' on' : ''}" data-habit="${x.id}" aria-pressed="${x.done}">
        <i>${ico('check', 'sm')}</i>${esc(x.name)}${x.streak > 1 ? ` <small>${x.streak} Tage</small>` : ''}</button>`).join('')}</div>`
        : `<p class="secondary" style="margin:0">Für heute sind keine Habits eingerichtet.</p>`}</section>`;
  }

  function skeleton() {
    return `<div class="sk16" style="height:56px"></div><div class="sk16" style="height:64px"></div><div class="sk16" style="height:236px"></div>
      <div class="ktiles six">${'<div class="sk16" style="height:150px;margin:0"></div>'.repeat(6)}</div><div class="sk16" style="height:140px"></div>`;
  }

  async function render() {
    const day = state.homeDay && state.homeDay !== today() ? state.homeDay : null;
    if (!$app.querySelector('.h16')) $app.innerHTML = `<div class="h16">${skeleton()}</div>`;
    let d;
    try { d = await api('home', { params: day ? { day } : {} }); } catch (e) {
      $app.innerHTML = `<div class="h16">${D.ui.error(e.message)}</div>`;
      const b = document.getElementById('stRetry'); if (b) b.onclick = render;
      return;
    }
    state.unread = d.unread || 0;
    draw(d);
  }

  function draw(d) {
    $app.innerHTML = `<div class="h16">${head(d)}${weekStrip(d)}${alerts(d)}${block1(d)}${block2(d)}<div class="two16">${block3(d)}${block4(d)}</div>${block5(d)}</div>`;
    requestAnimationFrame(() => $app.querySelectorAll('.hring .vl').forEach((p) => { p.style.strokeDashoffset = p.dataset.off; }));
    $app.querySelectorAll('.wk button').forEach((b) => b.addEventListener('click', () => { state.homeDay = b.dataset.day; render(); }));
    $app.querySelectorAll('.al-x').forEach((b) => b.addEventListener('click', () => { const el = b.closest('.alert'); hide(el.dataset.id); el.remove(); }));
    $app.querySelectorAll('.hpill').forEach((b) => b.addEventListener('click', async () => {
      const on = b.getAttribute('aria-pressed') !== 'true';
      b.classList.toggle('on', on); b.setAttribute('aria-pressed', String(on));
      try { await post('habit_log', { day: d.day, id: Number(b.dataset.habit), done: on }); }
      catch (e) { b.classList.toggle('on', !on); b.setAttribute('aria-pressed', String(!on)); toast(e.message); }
    }));
    $app.querySelectorAll('.tt-fix').forEach((b) => b.addEventListener('click', () => fixSheet(d, b.dataset.uid)));
    state.onRefresh = render;
  }

  /** Zuordnung korrigieren: anderes Training, keins, oder wieder automatisch */
  function fixUnit(train, day, uid, onDone) {
    const u = train.units.find((x) => x.uid === uid);
    if (!u) return;
    const opts = [...train.choices.map((c) => [c.id, c.text]), [0, 'Nicht erledigt (keinem Training zuordnen)'], [-1, 'Automatisch erkennen lassen']];
    sheet(`<h3>${esc(u.title)}</h3><p class="small secondary">Welches Training gehört zu dieser Einheit? Jedes Training zählt nur für eine Einheit.</p>
      <div class="opts">${opts.map(([id, t]) => `<button type="button" class="opt" data-w="${id}" aria-pressed="${(u.workout_id || (u.how === 'gelöst' ? 0 : null)) === id}"><span>${esc(t)}</span></button>`).join('')}</div>`,
    (el) => el.querySelectorAll('[data-w]').forEach((b) => b.addEventListener('click', async () => {
      b.disabled = true;
      try { const t = await post('tt_assign', { day, uid, workout_id: Number(b.dataset.w) }); closeSheet(); onDone(t); toast('Zuordnung gespeichert'); }
      catch (e) { toast(e.message); b.disabled = false; }
    })));
  }
  function fixSheet(d, uid) { fixUnit(d.training, d.day, uid, (t) => { d.training = t; draw(d); }); }

  D.register('heute', render);
  D.home = { render, unitHtml, fixUnit, bars };
})();
