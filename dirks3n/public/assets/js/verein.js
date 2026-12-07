/* dirks3n – Vereinsplan (Update 8): Pflicht-Einheiten, Erfüllung, Verschieben, Lyfta-Routinen, Archiv */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, fmt, toast, api, post, ico, topbar, sheet, closeSheet, dayLabel, today, spin } = D;
  const NAV = () => D.TRAINING_NAV;
  const WD = ['', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
  const KIND_ICON = { Kraft: 'dumbbell', Lauf: 'run', Intervalle: 'bolt', 'Yoga/Mobilität': 'lotus' };
  const STATUS = { offen: ['offen', 'none'], erledigt: ['erledigt', 'good'], verpasst: ['verpasst', 'critical'], ausgelassen: ['bewusst ausgelassen', 'warning'] };
  const AMPEL = { auf_kurs: ['auf Kurs', 'good', 'check'], offen: ['offen', 'warning', 'clock'], verpasst: ['verpasst', 'critical', 'warn'] };
  const head = (title, eyebrow) => `${topbar()}<header class="header fade-in"><div><div class="eyebrow">${esc(eyebrow)}</div><h1>${esc(title)}</h1></div></header>${D.subnav(NAV(), '#/training/verein')}`;
  const skel = () => { $app.innerHTML = topbar() + '<div class="skeleton" style="height:44px"></div><div class="skeleton" style="height:160px"></div><div class="skeleton"></div>'; };
  const wdOf = (day) => WD[((new Date(day + 'T12:00:00')).getDay() + 6) % 7 + 1];
  const dshort = (day) => `${wdOf(day)} ${day.slice(8, 10)}.${day.slice(5, 7)}.`;
  const dutyTag = (duty) => duty ? `<span class="vp-tag">${ico('shield', 'sm')}Pflicht</span>` : '<span class="vp-tag own">eigene Routine</span>';
  const pbar = (pct) => `<div class="pbar"><i style="width:${Math.max(0, Math.min(100, pct))}%"></i></div>`;

  // ------------------------------------------------------------------ Ablauf einer Einheit
  function blocksHtml(def) {
    if (def.routine) return '<p class="small muted" style="margin:4px 0 0">Deine Lyfta-Routine (unten bei „Deine Kraft-Routinen“).</p>';
    return `<ol class="vp-blocks">${def.blocks.map((b) => `<li><b>${esc(b.name)}</b>${b.detail ? `<span class="small secondary"> · ${esc(b.detail)}</span>` : ''}${b.unclear ? ' <span class="tag warning">unklar</span>' : ''}</li>`).join('')}</ol>`;
  }

  const shortTitle = (t) => t.replace(/^Kraft: /, '').replace('High-Speed-Running', 'Sprint + 60 m').replace(' Min', '′').replace('Arme/Schultern', 'Arme').replace('Brust/Rücken', 'Brust');
  function weekGrid(plan) {
    return `<div class="vp-grid">${[1, 2, 3, 4, 5, 6, 7].map((d) => {
      const keys = plan.week[d] || [];
      const rest = (plan.rest_days || []).includes(d);
      return `<div class="vp-cell ${rest ? 'rest' : ''}"><b>${WD[d]}</b>${keys.length ? keys.map((k) => `<span class="${plan.units[k].duty ? 'duty' : ''}">${esc(shortTitle(plan.units[k].title))}</span>`).join('') : `<span class="muted">${rest ? 'Pause' : '–'}</span>`}</div>`;
    }).join('')}</div>`;
  }

  function routinesHtml(routines) {
    if (!routines.length) return '';
    return `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('dumbbell', 'sm')}Deine Kraft-Routinen (Lyfta)</div></div>
      <p class="small secondary" style="margin:0 0 8px">Statt Kraft A/B/C des Vereins. Gewichte schlägt die App aus deinem Lyfta-Verlauf vor. Die Lyfta-Schnittstelle liefert keine Routinen – deshalb sind sie hier hinterlegt und mit deinen Trainings abgeglichen.</p>
      ${routines.map((r) => `<details class="explain"><summary><b>${esc(r.name)}</b> · ${r.sets} Sätze · ca. ${r.minutes} min${r.last_workout ? ` <span class="small muted">· zuletzt ${esc(dayLabel(r.last_workout.date, { day: 'numeric', month: 'numeric' }))}</span>` : ''}</summary>
        <ul class="list">${r.exercises.map((e) => `<li><span class="grow"><b>${esc(e.name)}</b><div class="small secondary">${e.sets} × ${esc(e.reps)}${e.from_lyfta ? ' (aus Lyfta übernommen)' : ''}</div>
          ${e.last ? `<div class="small muted">Zuletzt ${esc(e.last.text)}</div>` : `<div class="small muted">${e.in_lyfta ? 'Noch nicht trainiert' : 'In Lyfta noch nicht gefunden – wird beim Übertragen gesucht'}</div>`}
          ${e.diff ? `<div class="small" style="color:var(--warning)">${esc(e.diff)}</div>` : ''}</span></li>`).join('')}</ul></details>`).join('')}
    </section>`;
  }

  const RULES = `<details class="explain"><summary>Nach welchen Regeln verschiebt der Coach?</summary>
    <ul class="small" style="margin:8px 0 0;padding-left:18px;line-height:1.5">
      <li><b>Pflicht fällt nie weg.</b> Kollidiert eine Einheit mit Terminen oder Lernzeit, legt der Coach sie auf einen anderen Tag derselben Woche und sagt dir Bescheid.</li>
      <li><b>Schnelle Läufe frisch:</b> Beine-Kraft mindestens 48 h vor Sprints und 60-m-Läufen (also nicht am selben Tag oder am Vortag). Nach schwerem Beintraining sind Schnelligkeit und Sprungkraft 1–2 Tage messbar geringer, und das Zerrungsrisiko steigt.</li>
      <li>Beine am Tag nach den Sprints geht, aber oft mit müden Beinen – dann eher etwas weniger Gewicht.</li>
      <li>Höchstens eine Laufeinheit und höchstens zwei Einheiten pro Tag. Der Ruhetag bleibt frei (außer du legst selbst etwas darauf).</li>
      <li>Das sind Faustregeln, keine Dogmen: Du kannst selbst anders entscheiden, die App sagt dir dann nur, worauf du achten solltest.</li>
    </ul></details>`;

  // ------------------------------------------------------------------ Hauptansicht
  async function renderVerein(args) {
    if (args[0] === 'vorschau') return renderPreview();
    if (args[0] === 'import') return renderImport();
    if (args[0] === 'import-vorschau') return state.vpImport ? renderPreview(state.vpImport, 'Importierter Plan') : renderImport();
    if (args[0] === 'plan' && args[1]) return renderArchive(Number(args[1]));
    skel();
    const d = await api('club', { params: state.vpMonday ? { monday: state.vpMonday } : {} });
    if (!d.available) { $app.innerHTML = head('Vereinsplan', 'Training') + '<div class="card">Die Datenbank wird gerade aktualisiert. Bitte die App einmal neu laden.</div>'; return; }
    if (!d.active) return renderEmpty(d);
    const a = d.active; const w = d.week;
    const [al, acls, aico] = AMPEL[w.ampel];
    const units = w.units;
    const byDay = {};
    units.forEach((u) => { (byDay[u.day] = byDay[u.day] || []).push(u); });
    const days = [];
    for (let i = 0; i < 7; i++) { const dd = D.addDays(w.monday, i); days.push(dd); }
    $app.innerHTML = `${head('Vereinsplan', a.club || 'Training')}
      <section class="card hero fade-in">
        <div class="card-head"><div class="card-title">${ico('shield', 'sm')}${esc(a.name)}</div><span class="status ${a.days_left > 0 ? 'none' : 'good'}">${a.days_left > 0 ? `noch ${a.days_left} ${a.days_left === 1 ? 'Tag' : 'Tage'}` : 'beendet'}</span></div>
        <p class="secondary" style="margin:0 0 10px">Pflicht bis einschließlich ${esc(dshort(a.valid_to))} Danach folgt ein neuer Plan vom Verein.</p>
        <div class="mini-grid"><div><b>${a.total_done}/${a.total}</b><span>Pflicht gesamt</span></div><div><b>${w.done}/${w.duty}</b><span>diese Woche</span></div><div><b>${a.days_left}</b><span>Tage übrig</span></div></div>
        ${pbar(a.total ? a.total_done / a.total * 100 : 0)}
      </section>

      <section class="card fade-in">
        <div class="card-head">
          <div class="vp-weeknav"><button class="iconbtn" id="vpPrev" aria-label="Woche davor">${ico('prev', 'sm')}</button>
            <div class="card-title">Woche ab ${esc(dayLabel(w.monday, { day: 'numeric', month: 'numeric' }))}</div>
            <button class="iconbtn" id="vpNext" aria-label="Nächste Woche">${ico('next', 'sm')}</button></div>
          <span class="status ${acls}">${ico(aico, 'sm')}${al}</span></div>
        <p class="small secondary" style="margin:0 0 6px">${w.done} erledigt · ${w.open} offen${w.missed ? ` · <b style="color:var(--critical)">${w.missed} verpasst</b>` : ''}</p>
        <div class="vp-days">${days.map((dd) => {
          const list = byDay[dd] || [];
          const rest = (a.plan.rest_days || []).includes(((new Date(dd + 'T12:00:00')).getDay() + 6) % 7 + 1);
          return `<div class="vp-day ${dd === today() ? 'today' : ''} ${dd < today() ? 'past' : ''}"><div class="vp-date"><b>${wdOf(dd)}</b><span>${dd.slice(8, 10)}.</span></div><div class="grow">
            ${list.length ? list.map(unitRow).join('') : `<div class="small muted" style="padding:6px 0">${rest ? 'Ruhetag' : 'frei'}</div>`}</div></div>`;
        }).join('')}</div>
        ${RULES}
      </section>

      <section class="card fade-in">
        <div class="card-head"><div class="card-title">${ico('list', 'sm')}Der Plan</div></div>
        ${weekGrid(a.plan)}
        ${Object.entries(a.plan.units).filter(([, u]) => !u.routine).map(([, u]) => `<details class="explain"><summary><b>${esc(u.title)}</b> ${u.duty ? dutyTag(true) : ''} <span class="small muted">· ca. ${u.minutes} min</span></summary>${blocksHtml(u)}</details>`).join('')}
        ${(a.plan.notes || []).length ? `<ul class="small secondary" style="margin:10px 0 0;padding-left:18px">${a.plan.notes.map((n) => `<li>${esc(n)}</li>`).join('')}</ul>` : ''}
        <p class="small muted" style="margin:8px 0 0">Quelle: ${esc(a.source || '–')}</p>
      </section>

      ${routinesHtml(d.routines)}

      <section class="card fade-in">
        <div class="card-head"><div class="card-title">${ico('book', 'sm')}Pläne</div><a class="btn sm ghost" href="#/training/verein/import">${ico('upload', 'sm')}Plan importieren</a></div>
        <ul class="list">${d.plans.map((p) => `<li><a class="grow" href="#/training/verein/plan/${p.id}" style="color:inherit"><b>${esc(p.name)}</b><div class="small muted">${esc(dshort(p.valid_from))} – ${esc(dshort(p.valid_to))} · ${p.status === 'aktiv' ? 'aktiv' : 'Archiv'} · Pflicht ${p.duty_done}/${p.duty}</div></a>${ico('next', 'sm chev')}</li>`).join('')}</ul>
      </section>`;

    document.getElementById('vpPrev').onclick = () => { state.vpMonday = w.prev; renderVerein([]); };
    document.getElementById('vpNext').onclick = () => { state.vpMonday = w.next; renderVerein([]); };
    $app.querySelectorAll('[data-unit]').forEach((b) => b.addEventListener('click', () => unitSheet(units.find((u) => u.id === Number(b.dataset.unit)))));
    state.onRefresh = () => renderVerein([]);
  }

  function unitRow(u) {
    const [sl, scls] = u.overdue ? ['nicht erledigt', 'warning'] : STATUS[u.status];
    const moved = u.day !== u.planned_day;
    return `<button class="vp-unit ${u.duty ? 'duty' : ''}" data-unit="${u.id}">
      <span class="dotico">${ico(KIND_ICON[u.def.kind] || 'dumbbell', 'sm')}</span>
      <span class="grow"><b>${esc(u.def.title)}</b>${u.variant === 'leicht' ? ' <span class="small muted">(leichter)</span>' : ''}
        <span class="vp-meta">${dutyTag(u.duty)}${u.time ? `<span class="small muted">${esc(u.time)} Uhr · ${u.def.minutes} min</span>` : `<span class="small muted">${u.def.minutes} min</span>`}</span>
        ${moved ? `<span class="small secondary vp-moved">${ico('swap', 'sm')}von ${esc(dshort(u.planned_day))}${u.moved_by === 'coach' ? ' (Coach)' : ''}${u.moved_reason ? ': ' + esc(u.moved_reason) : ''}</span>` : ''}
        ${u.conflict ? `<span class="small vp-moved" style="color:var(--warning)">${ico('warn', 'sm')}${esc(u.conflict)} – bitte selbst entscheiden</span>` : ''}
        ${u.match && u.match.text && u.status !== 'erledigt' ? `<span class="small vp-moved" style="color:var(--area)">${ico('link', 'sm')}${esc(u.match.text)}</span>` : ''}
      </span>
      <span class="status ${scls}">${sl}</span></button>`;
  }

  // ------------------------------------------------------------------ Einheit: erledigt, verschieben, leichter
  function unitSheet(u) {
    const isSprint = u.def.match && u.def.match.type === 'sprint';
    const man = u.manual || {};
    const times = man.times || [];
    sheet(`<h2>${esc(u.def.title)}</h2>
      <p class="small secondary" style="margin:-4px 0 10px">${dutyTag(u.duty)} ${esc(dayLabel(u.day, { weekday: 'long', day: 'numeric', month: 'long' }))}${u.time ? ' · ' + esc(u.time) + ' Uhr' : ''}</p>
      ${blocksHtml(u.def)}
      ${u.match && u.match.text ? `<div class="vp-match">${ico('link', 'sm')}<div><b>${u.status === 'erledigt' ? 'Verknüpftes Training' : 'Passendes Training gefunden'}</b><div class="small">${esc(u.match.text)}</div>${(u.match.checks || []).map((c) => `<div class="small" style="color:var(--${c.ok ? 'good' : 'warning'})">${ico(c.ok ? 'check' : 'warn', 'sm')}${esc(c.text)}</div>`).join('')}
        <div class="wo-btns" style="margin-top:6px">${u.match.workout_id ? `<a class="btn sm ghost" href="#/training/w/${u.match.workout_id}" data-close>Ansehen</a>` : ''}<button class="btn sm ghost" id="vpReject" type="button">Nicht dieses Training</button></div>
        ${u.status !== 'erledigt' ? '<div class="small muted" style="margin-top:4px">Stimmt es? Dann unten auf „Erledigt“ – erst dann zählt die Einheit.</div>' : ''}</div></div>` : ''}
      <div class="wo-btns" style="margin:6px 0 4px"><button class="btn sm" id="vpPick" type="button">${ico('link', 'sm')}Training zuordnen</button><button class="btn sm" id="vpAdd" type="button">${ico('plus', 'sm')}Training eintragen</button></div>
      ${isSprint ? `<div class="card-title" style="margin:14px 0 6px">Deine Zeiten (6 × 60 m, Ziel 9,5 s)</div>
        <p class="small muted" style="margin:0 0 6px">Bei 60 m und Sprints ist GPS zu ungenau – trag die Zeiten ein, wenn du gestoppt hast.</p>
        <div class="vp-times">${[0, 1, 2, 3, 4, 5].map((i) => `<input inputmode="decimal" placeholder="${i + 1}." value="${times[i] != null ? String(times[i]).replace('.', ',') : ''}" data-t="${i}" aria-label="Lauf ${i + 1} in Sekunden">`).join('')}</div>
        <label class="field" style="margin-top:8px"><span>Sprints geschafft (von 8)</span><input type="number" min="0" max="20" id="vpSpr" value="${man.sprints_done ?? ''}"></label>` : ''}
      <label class="field" style="margin-top:8px"><span>Notiz (optional)</span><input id="vpNote" maxlength="300" value="${esc(man.note || '')}"></label>
      <div class="vp-actions">
        ${u.status !== 'erledigt' ? `<button class="btn primary block" data-st="erledigt">${ico('check', 'sm')}Erledigt</button>` : `<button class="btn block" data-st="offen">Doch nicht erledigt</button>`}
        ${u.status !== 'erledigt' ? `<button class="btn block" id="vpMove">${ico('swap', 'sm')}Verschieben</button>` : ''}
        ${u.duty && u.status !== 'erledigt' ? `<button class="btn block ghost" id="vpVar">${u.variant === 'leicht' ? 'Zurück zur normalen Einheit' : 'Leichtere Variante'}</button>` : ''}
        ${u.status === 'offen' ? `<button class="btn block ghost" data-st="ausgelassen">Bewusst auslassen</button>` : ''}
        ${u.status === 'ausgelassen' || u.status === 'verpasst' ? `<button class="btn block ghost" data-st="offen">Wieder öffnen</button>` : ''}
      </div>
      ${u.duty ? '<p class="small muted" style="margin:10px 0 0">Bei Krankheit, Schmerzen oder Verletzung: lieber leichter oder auslassen und mit deinem Trainer sprechen. Die Entscheidung liegt bei dir.</p>' : ''}`, (el) => {
      el.querySelectorAll('[data-st]').forEach((b) => b.addEventListener('click', async () => {
        if (b.dataset.st === 'ausgelassen' && u.duty && !confirm('Pflicht-Einheit bewusst auslassen? Sie zählt dann als nicht erfüllt. Sprich das am besten mit deinem Trainer ab.')) return;
        const manual = { note: el.querySelector('#vpNote').value };
        if (isSprint) { manual.times = [...el.querySelectorAll('[data-t]')].map((i) => i.value); manual.sprints_done = el.querySelector('#vpSpr').value; }
        const done = spin(b);
        try { await post('club_status', { id: u.id, status: b.dataset.st, manual }); closeSheet(); toast(b.dataset.st === 'erledigt' ? 'Gespeichert – stark' : 'Gespeichert'); renderVerein([]); } catch (e) { toast(e.message, 5000); done(); }
      }));
      const mv = el.querySelector('#vpMove'); if (mv) mv.onclick = () => moveSheet(u);
      const rj = el.querySelector('#vpReject'); if (rj) rj.onclick = async () => { try { await post('club_assign', { id: u.id, workout_id: 0 }); closeSheet(); toast('Zuordnung gelöst – wird nicht mehr vorgeschlagen'); renderVerein([]); } catch (e) { toast(e.message, 5000); } };
      el.querySelector('#vpPick').onclick = () => pickSheet(u);
      el.querySelector('#vpAdd').onclick = () => D.workoutForm(null, { unitId: u.id, type: { lauf30: 'lauf', lauf45: 'lauf', hsr: 'hsr' }[u.key] || (u.def.routine ? 'kraft' : 'sonstiges'), after: () => renderVerein([]) });
      const vr = el.querySelector('#vpVar'); if (vr) vr.onclick = async () => {
        try { await post('club_variant', { id: u.id, variant: u.variant === 'leicht' ? '' : 'leicht' }); closeSheet(); toast(u.variant === 'leicht' ? 'Normale Einheit' : 'Leichtere Variante übernommen'); renderVerein([]); } catch (e) { toast(e.message, 5000); }
      };
    });
  }

  /** Training dieser Woche von Hand einer Einheit zuordnen */
  async function pickSheet(u) {
    let r;
    try { r = await api('club_choices', { params: { id: u.id } }); } catch (e) { toast(e.message, 5000); return; }
    sheet(`<h2>Training zuordnen</h2><p class="small secondary" style="margin:-4px 0 10px">${esc(u.def.title)} – Trainings dieser Woche aus allen Quellen.</p>
      ${r.list.length ? `<ul class="list">${r.list.map((w) => `<li><span class="grow"><b>${esc(w.activity)}</b> <span class="small muted">${esc(w.source)}</span>
        <div class="small muted">${esc(dayLabel(w.start.slice(0, 10), { weekday: 'short', day: 'numeric', month: 'numeric' }))} · ${esc(w.start.slice(11, 16))} · ${fmt(w.minutes)} min${w.km ? ' · ' + fmt(w.km, 2) + ' km' : ''}</div></span>
        ${w.linked ? '<span class="status good">verknüpft</span>' : `<button class="btn sm primary" data-w="${w.id}">Zuordnen</button>`}</li>`).join('')}</ul>` : '<div class="empty">Diese Woche noch keine Trainings</div>'}`, (el) => {
      el.querySelectorAll('[data-w]').forEach((b) => b.addEventListener('click', async () => {
        const done = spin(b);
        try { await post('club_assign', { id: u.id, workout_id: Number(b.dataset.w), confirm: false }); closeSheet(); const nu = (await api('club')).week.units.find((x) => x.id === u.id); toast('Zugeordnet – bitte prüfen und bestätigen'); renderVerein([]); if (nu) unitSheet(nu); } catch (e) { toast(e.message, 5000); done(); }
      }));
    });
  }

  async function moveSheet(u) {
    let opts;
    try { opts = await api('club_options', { params: { id: u.id } }); } catch (e) { toast(e.message, 5000); return; }
    sheet(`<h2>Verschieben</h2><p class="small secondary" style="margin:-4px 0 10px">${esc(u.def.title)} – nur innerhalb dieser Woche.</p>
      <ul class="list">${opts.map((o) => `<li><span class="grow"><b>${esc(dayLabel(o.day, { weekday: 'long', day: 'numeric', month: 'numeric' }))}</b>
        ${o.errors.map((x) => `<div class="small" style="color:var(--critical)">${esc(x)}</div>`).join('')}${o.hints.map((x) => `<div class="small" style="color:var(--warning)">${esc(x)}</div>`).join('')}</span>
        ${o.ok ? `<button class="btn sm primary" data-day="${o.day}">Hierhin</button>` : ''}</li>`).join('')}</ul>`, (el) => {
      el.querySelectorAll('[data-day]').forEach((b) => b.addEventListener('click', async () => {
        const done = spin(b);
        try { const r = await post('club_move', { id: u.id, day: b.dataset.day }); closeSheet(); toast('Verschoben' + (r.hints && r.hints.length ? ' – ' + r.hints[0] : ''), 5000); renderVerein([]); } catch (e) { toast(e.message, 6000); done(); }
      }));
    });
  }

  // ------------------------------------------------------------------ Kein Plan / Vorschau / Archiv
  function renderEmpty(d) {
    $app.innerHTML = `${head('Vereinsplan', 'Training')}
      <section class="card hero fade-in"><div class="card-title" style="margin-bottom:8px">${ico('shield', 'sm')}Pflicht-Plan vom Verein</div>
        <p style="margin:0 0 12px">Hier legst du den Vorbereitungsplan deines Vereins an. Der Coach baut die Pflicht-Einheiten fest ein und plant alles andere darum herum.</p>
        ${d.next ? `<p class="small secondary">Nächster Plan: ${esc(d.next.name)} ab ${esc(dshort(d.next.valid_from))}.</p>` : ''}
        <a class="btn primary block" href="#/training/verein/vorschau">${ico('list', 'sm')}${esc(d.builtin)} ansehen</a>
        <a class="btn block" href="#/training/verein/import" style="margin-top:8px">${ico('upload', 'sm')}Neuen Plan importieren (PDF/Fotos)</a></section>
      ${d.plans.length ? `<section class="card"><div class="card-title">Archiv</div><ul class="list">${d.plans.map((p) => `<li><a class="grow" href="#/training/verein/plan/${p.id}" style="color:inherit"><b>${esc(p.name)}</b><div class="small muted">${esc(dshort(p.valid_from))} – ${esc(dshort(p.valid_to))} · Pflicht ${p.duty_done}/${p.duty}</div></a></li>`).join('')}</ul></section>` : ''}`;
  }

  async function renderPreview(planData, title) {
    skel();
    let pv;
    try { pv = await post('club_preview', planData ? { plan: planData } : {}); } catch (e) { $app.innerHTML = head('Vorschau', 'Vereinsplan') + `<div class="errbox">${ico('warn')}<div>${esc(e.message)}</div></div>`; return; }
    const p = pv.plan;
    const start = p.valid_from > today() ? p.valid_from : today();
    $app.innerHTML = `${head(title || 'Vorschau', 'Vereinsplan prüfen')}
      <section class="card fade-in">
        <div class="card-title" style="margin-bottom:6px">${ico('shield', 'sm')}${esc(p.name)}</div>
        <p class="secondary" style="margin:0 0 10px">${esc(p.club)} · ${esc(dshort(p.valid_from))} bis ${esc(dshort(p.valid_to))} · ${pv.duty_count} Pflicht-Einheiten</p>
        ${weekGrid(p)}
        ${Object.entries(p.units).map(([, u]) => `<details class="explain" ${u.routine ? '' : 'open'}><summary><b>${esc(u.title)}</b> ${dutyTag(u.duty)} <span class="small muted">· ca. ${u.minutes} min · ${esc(u.intensity)}</span></summary>${blocksHtml(u)}</details>`).join('')}
        ${(p.notes || []).length ? `<ul class="small secondary" style="margin:10px 0 0;padding-left:18px">${p.notes.map((n) => `<li>${esc(n)}</li>`).join('')}</ul>` : ''}
        ${(p.unclear || []).length ? `<div class="card-title" style="margin:12px 0 4px">Unklare Stellen</div>${p.unclear.map((x) => `<div class="small ${x.resolved ? 'muted' : ''}" style="${x.resolved ? '' : 'color:var(--warning)'}">${ico(x.resolved ? 'check' : 'warn', 'sm')}<b>${esc(x.where)}:</b> ${esc(x.text)}${x.resolved ? ' (geklärt)' : ''}</div>`).join('')}` : ''}
        <p class="small muted" style="margin:8px 0 0">Quelle: ${esc(p.source)}</p>
      </section>
      ${planData ? editorHtml(p) : ''}
      ${routinesHtml(Object.values(pv.routines))}
      <section class="card fade-in">
        <div class="card-title" style="margin-bottom:8px">Speichern</div>
        ${pv.open_questions.length ? `<p style="color:var(--warning);margin:0 0 8px">Erst die ${pv.open_questions.length} unklaren Stellen klären.</p>` : ''}
        <label class="field"><span>Gilt ab</span><input type="date" id="vpFrom" value="${start}" min="${p.valid_from}" max="${p.valid_to}"></label>
        <div class="segment" style="margin:8px 0"><button data-mode="ersetzen" aria-pressed="true">Ersetzt alten Plan</button><button data-mode="ergaenzen" aria-pressed="false">Ergänzt ihn</button></div>
        <p class="small muted" style="margin:0 0 10px">Ersetzen: Offene Einheiten des alten Plans ab diesem Tag entfallen, alles Erledigte bleibt im Archiv.</p>
        <button class="btn primary block" id="vpSave" ${pv.open_questions.length ? 'disabled' : ''}>${ico('check', 'sm')}Speichern und aktivieren</button>
      </section>`;
    if (planData) bindEditor(p, title);
    let mode = 'ersetzen';
    $app.querySelectorAll('[data-mode]').forEach((b) => b.addEventListener('click', () => { mode = b.dataset.mode; $app.querySelectorAll('[data-mode]').forEach((x) => x.setAttribute('aria-pressed', String(x === b))); }));
    document.getElementById('vpSave').onclick = async (e) => {
      const done = spin(e.currentTarget, 'Speichere …');
      try { const r = await post('club_activate', { plan: planData ? p : undefined, from: document.getElementById('vpFrom').value, mode }); toast(`Plan aktiv – ${r.units} Einheiten im Kalender`, 5000); state.vpMonday = null; state.vpImport = null; location.hash = '#/training/verein'; }
      catch (ex) { toast(ex.message, 6000); done(); }
    };
  }

  // ------------------------------------------------------------------ Import aus PDF/Fotos
  function fileToB64(file) {
    if (file.type === 'application/pdf') return new Promise((res, rej) => { const r = new FileReader(); r.onload = () => res({ mime: 'application/pdf', data: String(r.result).split(',')[1] }); r.onerror = rej; r.readAsDataURL(file); });
    return new Promise((res, rej) => {
      const img = new Image(); const url = URL.createObjectURL(file);
      img.onload = () => { const max = 2000; const k = Math.min(1, max / Math.max(img.width, img.height)); const c = document.createElement('canvas'); c.width = Math.round(img.width * k); c.height = Math.round(img.height * k);
        c.getContext('2d').drawImage(img, 0, 0, c.width, c.height); URL.revokeObjectURL(url); res({ mime: 'image/jpeg', data: c.toDataURL('image/jpeg', 0.85).split(',')[1] }); };
      img.onerror = () => rej(new Error('Bild konnte nicht gelesen werden')); img.src = url;
    });
  }

  function renderImport() {
    $app.innerHTML = `${head('Plan importieren', 'Vereinsplan')}
      <section class="card fade-in">
        <p style="margin:0 0 10px">Fotografiere die Seiten des neuen Plans oder wähle die PDF. Die KI überträgt ihn, du prüfst alles in der Vorschau und korrigierst, bevor etwas gespeichert wird.</p>
        <p class="small secondary" style="margin:0 0 12px">An Gemini gehen nur die Plan-Seiten und dein Hinweis – keine Gesundheitsdaten, kein Name. Unleserliche oder geschwärzte Stellen werden markiert und als Frage gezeigt.</p>
        <label class="btn block" style="margin-bottom:10px">${ico('camera', 'sm')}Fotos oder PDF wählen<input type="file" id="vpFiles" accept="image/*,application/pdf" multiple hidden></label>
        <div id="vpList" class="small secondary" style="margin-bottom:10px">Noch nichts ausgewählt (bis 8 Seiten).</div>
        <label class="field"><span>Hinweis (optional)</span><input id="vpHint" maxlength="300" placeholder="z. B. „gilt ab 29.12., Seite 2 ist die Kraft-Seite“"></label>
        <label class="check-row" style="display:flex;gap:8px;align-items:flex-start;margin:4px 0 12px"><input type="checkbox" id="vpConsent" style="width:auto;margin-top:3px"><span class="small">Ich bin einverstanden, dass diese Plan-Seiten zum Auslesen an Gemini gehen.</span></label>
        <button class="btn primary block" id="vpRead" disabled>${ico('next', 'sm')}Plan auslesen</button>
        <div id="vpSt" class="small muted" style="margin-top:10px"></div>
      </section>`;
    let files = [];
    const inp = document.getElementById('vpFiles'); const btn = document.getElementById('vpRead'); const cons = document.getElementById('vpConsent');
    const upd = () => { btn.disabled = !files.length || !cons.checked; };
    inp.addEventListener('change', () => { files = [...inp.files].slice(0, 8); document.getElementById('vpList').textContent = files.length ? files.map((f) => f.name).join(', ') : 'Noch nichts ausgewählt.'; upd(); });
    cons.addEventListener('change', upd);
    btn.onclick = async () => {
      const st = document.getElementById('vpSt');
      const done = spin(btn, 'Lese den Plan …');
      try {
        st.textContent = 'Bereite die Seiten vor …';
        const payload = await Promise.all(files.map(fileToB64));
        st.textContent = 'Gemini liest den Plan – das dauert bis zu einer Minute.';
        const r = await post('club_import', { files: payload, hint: document.getElementById('vpHint').value, consent: true });
        state.vpImport = r.plan;
        location.hash = '#/training/verein/import-vorschau';
      } catch (e) { st.innerHTML = `<span style="color:var(--critical)">${esc(e.message)}</span>`; done(); }
    };
  }

  /** Korrigieren: Name, Zeitraum, Einheiten (Titel, Pflicht, Tage, Dauer, Ablauf), unklare Stellen klären */
  function editorHtml(p) {
    const wdays = [1, 2, 3, 4, 5, 6, 7];
    const daysOf = (k) => wdays.filter((d) => (p.week[d] || []).includes(k));
    return `<section class="card fade-in vp-edit"><div class="card-title" style="margin-bottom:8px">${ico('edit', 'sm')}Korrigieren</div>
      <label class="field"><span>Name</span><input id="peName" value="${esc(p.name)}"></label>
      <div class="wo-grid"><label class="field"><span>Gültig von</span><input type="date" id="peFrom" value="${p.valid_from}"></label><label class="field"><span>bis</span><input type="date" id="peTo" value="${p.valid_to}"></label></div>
      <div class="small secondary" style="margin:0 0 4px">Ruhetage</div><div class="vp-wds" data-rest>${wdays.map((d) => `<label><input type="checkbox" value="${d}" ${p.rest_days.includes(d) ? 'checked' : ''}>${WD[d]}</label>`).join('')}</div>
      ${Object.entries(p.units).map(([k, u]) => `<div class="vp-eunit" data-k="${esc(k)}">
        <div class="wo-grid"><label class="field"><span>Einheit</span><input class="t" value="${esc(u.title)}"></label><label class="field"><span>Dauer (min)</span><input class="m" inputmode="numeric" value="${u.minutes}"></label></div>
        <div class="vp-wds" data-days>${wdays.map((d) => `<label><input type="checkbox" value="${d}" ${daysOf(k).includes(d) ? 'checked' : ''}>${WD[d]}</label>`).join('')}</div>
        <label class="check-row small" style="display:flex;gap:8px;margin:6px 0"><input type="checkbox" class="duty" style="width:auto" ${u.duty ? 'checked' : ''}>Pflicht</label>
        ${(u.blocks || []).map((b, i) => `<div class="vp-eblock${b.unclear ? ' unclear' : ''}" data-b="${i}"><input class="bn" value="${esc(b.name)}" aria-label="Name"><input class="bd" value="${esc(b.detail || '')}" placeholder="Detail" aria-label="Detail"></div>`).join('')}
        <button class="linkbtn danger small" data-del="${esc(k)}" type="button">Einheit entfernen</button></div>`).join('')}
      ${(p.unclear || []).length ? `<div class="card-title" style="margin:10px 0 4px">Unklare Stellen klären</div>${p.unclear.map((x, i) => `<div class="vp-eq" data-q="${i}"><div class="small"><b>${esc(x.where)}:</b> ${esc(x.text)}</div>
        <input class="qa" placeholder="Deine Klärung (optional, kommt in die Hinweise)"><label class="check-row small" style="display:flex;gap:8px;margin:4px 0 8px"><input type="checkbox" class="qr" style="width:auto" ${x.resolved ? 'checked' : ''}>geklärt</label></div>`).join('')}` : ''}
      <button class="btn block" id="peApply">${ico('refresh', 'sm')}Änderungen in die Vorschau übernehmen</button></section>`;
  }

  function bindEditor(p, title) {
    const root = $app.querySelector('.vp-edit');
    const removed = new Set();
    root.querySelectorAll('[data-del]').forEach((b) => b.addEventListener('click', () => { removed.add(b.dataset.del); b.closest('.vp-eunit').remove(); }));
    root.querySelector('#peApply').onclick = () => {
      const np = JSON.parse(JSON.stringify(p));
      np.name = root.querySelector('#peName').value.trim() || np.name;
      np.valid_from = root.querySelector('#peFrom').value || np.valid_from;
      np.valid_to = root.querySelector('#peTo').value || np.valid_to;
      np.rest_days = [...root.querySelectorAll('[data-rest] input:checked')].map((i) => Number(i.value));
      np.week = { 1: [], 2: [], 3: [], 4: [], 5: [], 6: [], 7: [] };
      removed.forEach((k) => delete np.units[k]);
      root.querySelectorAll('.vp-eunit').forEach((el) => {
        const k = el.dataset.k; const u = np.units[k]; if (!u) return;
        u.title = el.querySelector('.t').value.trim() || u.title;
        u.minutes = Number(el.querySelector('.m').value) || u.minutes;
        u.duty = el.querySelector('.duty').checked;
        el.querySelectorAll('[data-b]').forEach((bb) => { const b = u.blocks[Number(bb.dataset.b)]; if (!b) return; const nn = bb.querySelector('.bn').value.trim(); const nd = bb.querySelector('.bd').value.trim();
          if (nn !== b.name || nd !== (b.detail || '')) delete b.unclear; b.name = nn || b.name; b.detail = nd; });
        el.querySelectorAll('[data-days] input:checked').forEach((i) => np.week[Number(i.value)].push(k));
      });
      root.querySelectorAll('[data-q]').forEach((el) => {
        const q = np.unclear[Number(el.dataset.q)]; const a = el.querySelector('.qa').value.trim();
        q.resolved = el.querySelector('.qr').checked || a !== '';
        if (a) np.notes.push(`${q.where}: ${a}`);
      });
      state.vpImport = np;
      renderPreview(np, title);
      window.scrollTo(0, 0);
    };
  }

  async function renderArchive(id) {
    skel();
    const d = await api('club_plan', { params: { id } });
    const duty = d.units.filter((u) => u.duty);
    const done = duty.filter((u) => u.status === 'erledigt').length;
    $app.innerHTML = `${head(d.name, 'Vereinsplan')}
      <section class="card fade-in"><p class="secondary" style="margin:0 0 8px">${esc(d.club)} · ${esc(dshort(d.valid_from))} – ${esc(dshort(d.valid_to))}</p>
        <div class="mini-grid"><div><b>${done}/${duty.length}</b><span>Pflicht erledigt</span></div><div><b>${duty.filter((u) => u.status === 'verpasst').length}</b><span>verpasst</span></div><div><b>${duty.filter((u) => u.day !== u.planned_day).length}</b><span>verschoben</span></div></div>
        ${pbar(duty.length ? done / duty.length * 100 : 0)}</section>
      <section class="card fade-in"><ul class="list">${d.units.map((u) => { const [sl, sc] = STATUS[u.status]; return `<li><span class="grow"><b>${esc(u.def.title)}</b> ${u.duty ? dutyTag(true) : ''}<div class="small muted">${esc(dshort(u.day))}${u.day !== u.planned_day ? ' (geplant ' + esc(dshort(u.planned_day)) + ')' : ''}</div></span><span class="status ${sc}">${sl}</span></li>`; }).join('')}</ul></section>`;
  }

  D.trainVerein = renderVerein;
  D.clubPreview = renderPreview;
})();
