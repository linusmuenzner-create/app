/* dirks3n – Trainings von Hand eintragen und bearbeiten, Dubletten, Coach-Vorschläge (Update 8) */
(function () {
  'use strict';
  const D = window.D3;
  const { esc, fmt, toast, api, post, ico, sheet, closeSheet, dayLabel, spin, srcLabel } = D;

  const TYPES = [['kraft', 'Krafttraining'], ['lauf', 'Lauf'], ['sprints', 'Sprints'], ['hsr', 'High Speed Running'], ['fussball', 'Fußball Training'], ['spiel', 'Fußballspiel'],
    ['yoga', 'Yoga/Mobility'], ['rumpf', 'Rumpf'], ['sonstiges', 'Sonstiges']];
  const pad = (n) => String(n).padStart(2, '0');
  const localIso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
  const num = (v) => (v == null || v === '' ? '' : String(v).replace('.', ','));
  const paceOf = (min, km) => { const m = parseFloat(String(min).replace(',', '.')); const k = parseFloat(String(km).replace(',', '.')); if (!(m > 0) || !(k > 0.3)) return ''; const s = Math.round(m * 60 / k); return `${Math.floor(s / 60)}:${pad(s % 60)}`; };

  /** Kennzeichen für Listen: von Hand / bearbeitet */
  D.woTags = (t) => (t.manual ? '<span class="tag wo-tag">von Hand</span>' : '') + (t.edited ? '<span class="tag wo-tag">bearbeitet</span>' : '');

  // ------------------------------------------------------------------ Formular (neu oder ändern)
  /**
   * w: null = neues Training, sonst Daten aus wo_get. opts: { unitId, day, after }
   */
  D.workoutForm = function (w, opts = {}) {
    const isNew = !w;
    const start = w ? w.start_at.slice(0, 16).replace(' ', 'T') : localIso(new Date(Date.now() - 60 * 60000));
    const v = w || { type: opts.type || 'lauf', duration_min: '', distance_km: '', avg_hr: '', rpe: '', note: '', location: '', intervals: [] };
    const iv = (v.intervals && v.intervals.length ? v.intervals : [{ reps: 6, distance_m: 60, times: [] }]);
    const ivRow = (x, i) => `<div class="wo-iv" data-iv="${i}"><input inputmode="numeric" class="r" value="${x.reps || ''}" aria-label="Wiederholungen" placeholder="6"><span>×</span>
      <input inputmode="numeric" class="m" value="${x.distance_m || ''}" aria-label="Meter" placeholder="60"><span>m</span>
      <input inputmode="decimal" class="t" value="${esc((x.times || []).map(num).join(' '))}" aria-label="Zeiten in Sekunden" placeholder="Zeiten, z. B. 9,4 9,6 9,5"></div>`;
    sheet(`<h2>${isNew ? 'Training eintragen' : 'Training bearbeiten'}</h2>
      ${!isNew && !w.manual ? `<p class="small secondary" style="margin:-4px 0 10px">Das Original von ${esc(w.source_label)} bleibt unverändert gespeichert. Deine Änderung liegt darüber (Kennzeichen „bearbeitet“) und lässt sich jederzeit zurücksetzen. Eine neue Synchronisation überschreibt sie nicht.</p>` : ''}
      ${isNew ? '<p class="small secondary" style="margin:-4px 0 10px">Für Trainings ohne Uhr, Strava oder Lyfta. Der Coach rechnet von Hand eingetragene Werte etwas vorsichtiger.</p>' : ''}
      <form id="woF" class="wo-form">
        <label class="field"><span>Art</span><select name="type">${TYPES.map(([k, l]) => `<option value="${k}" ${v.type === k ? 'selected' : ''}>${l}</option>`).join('')}</select></label>
        <label class="field"><span>Beginn</span><input type="datetime-local" name="start" value="${start}" required></label>
        <div class="wo-grid">
          <label class="field"><span>Dauer (min)</span><input inputmode="decimal" name="duration_min" value="${num(v.duration_min)}" ${isNew ? 'required' : ''}></label>
          <label class="field"><span>Distanz (km)</span><input inputmode="decimal" name="distance_km" value="${num(v.distance_km)}"></label>
          <label class="field"><span>Pace (min/km)</span><input name="pace" placeholder="4:45" value="${esc(v.pace || '')}"></label>
          <label class="field"><span>Ø Puls</span><input inputmode="numeric" name="avg_hr" value="${v.avg_hr || ''}"></label>
        </div>
        <label class="field"><span>Anstrengung (1 = sehr leicht, 10 = maximal)</span><select name="rpe"><option value="">–</option>${[1, 2, 3, 4, 5, 6, 7, 8, 9, 10].map((n) => `<option ${Number(v.rpe) === n ? 'selected' : ''}>${n}</option>`).join('')}</select></label>
        <div id="woIv" ${['sprints', 'hsr'].includes(v.type) ? '' : 'hidden'}><div class="card-title" style="margin:2px 0 6px">Intervalle</div>
          <div id="woIvRows">${iv.map(ivRow).join('')}</div>
          <button type="button" class="btn sm ghost" id="woIvAdd">${ico('plus', 'sm')}Weitere Serie</button>
          <p class="small muted" style="margin:6px 0 10px">Bei 60 m und Sprints ist GPS zu ungenau – trag die gestoppten Zeiten in Sekunden ein.</p></div>
        <label class="field"><span>Ort (optional)</span><input name="location" maxlength="120" value="${esc(v.location || '')}"></label>
        <label class="field"><span>Notiz (optional)</span><input name="note" maxlength="300" value="${esc(v.note || '')}"></label>
        <label class="field" id="woUnitF" hidden><span>Pflicht-Einheit (Vereinsplan)</span><select name="unit_id"></select></label>
        <button class="btn primary block" type="submit">${ico('check', 'sm')}${isNew ? 'Eintragen' : 'Änderung speichern'}</button>
      </form>`, (el) => {
      const f = el.querySelector('#woF');
      const ivBox = el.querySelector('#woIv');
      f.type.addEventListener('change', () => { ivBox.hidden = !['sprints', 'hsr'].includes(f.type.value); });
      el.querySelector('#woIvAdd').onclick = () => { const rows = el.querySelector('#woIvRows'); if (rows.children.length < 4) rows.insertAdjacentHTML('beforeend', ivRow({}, rows.children.length)); };
      // Pace ↔ Distanz: Pace anzeigen, wenn Dauer + Distanz da sind
      const upd = () => { const p = paceOf(f.duration_min.value, f.distance_km.value); if (p) f.pace.placeholder = p; };
      f.duration_min.addEventListener('input', upd); f.distance_km.addEventListener('input', upd); upd();
      // Pflicht-Einheiten der Woche zum Verknüpfen
      const loadUnits = async () => {
        const day = f.start.value.slice(0, 10);
        if (!day) return;
        try {
          const r = await api('wo_units', { params: { day } });
          const box = el.querySelector('#woUnitF');
          box.hidden = !r.units.length;
          const cur = opts.unitId || (w && w.duty_unit) || '';
          f.unit_id.innerHTML = '<option value="">keine</option>' + r.units.map((u) => `<option value="${u.id}" ${Number(cur) === u.id ? 'selected' : ''}>${esc(dayLabel(u.day, { weekday: 'short', day: 'numeric', month: 'numeric' }))} · ${esc(u.title)}${u.duty ? ' (Pflicht)' : ''}${u.status === 'erledigt' ? ' · erledigt' : ''}</option>`).join('');
        } catch (e) { /* ohne Vereinsplan */ }
      };
      f.start.addEventListener('change', loadUnits); loadUnits();
      f.addEventListener('submit', async (e) => {
        e.preventDefault();
        const b = f.querySelector('[type=submit]');
        const body = { type: f.type.value, start: f.start.value, duration_min: f.duration_min.value, distance_km: f.distance_km.value, avg_hr: f.avg_hr.value,
          rpe: f.rpe.value, note: f.note.value, location: f.location.value, pace: f.pace.value };
        if (!ivBox.hidden) body.intervals = [...el.querySelectorAll('[data-iv]')].map((r) => ({ reps: r.querySelector('.r').value, distance_m: r.querySelector('.m').value, times: r.querySelector('.t').value.trim().split(/[\s;]+/).filter(Boolean) }));
        else if (!isNew) body.intervals = [];
        if (f.unit_id.value) body.unit_id = f.unit_id.value;
        if (!isNew) { body.id = w.id; if (!body.duration_min) delete body.duration_min; }
        const done = spin(b);
        try {
          const r = await post(isNew ? 'wo_add' : 'wo_update', body);
          closeSheet();
          toast(isNew ? 'Eingetragen' : 'Gespeichert – als „bearbeitet“ markiert');
          if (opts.after) opts.after(r); else location.hash = '#/training/w/' + r.id;
        } catch (ex) { toast(ex.message, 6000); done(); }
      });
    });
  };

  // ------------------------------------------------------------------ Karte im Training-Detail
  D.workoutManage = async function (id, mount, after) {
    let w;
    try { w = await api('wo_get', { params: { id } }); } catch (e) { return; }
    const o = w.original || {};
    const diff = w.edited ? [['duration_min', 'Dauer', (x) => fmt(x) + ' min'], ['distance_km', 'Distanz', (x) => fmt(x, 2) + ' km'], ['activity', 'Art', (x) => x], ['start_at', 'Beginn', (x) => String(x).slice(11, 16)], ['avg_hr', 'Puls', (x) => fmt(x)]]
      .filter(([k]) => o[k] != null && String(o[k]) !== String(k === 'duration_min' ? w.duration_min : w[k]) && !(k === 'start_at' && String(o[k]).slice(0, 16) === String(w.start_at).slice(0, 16)))
      .map(([k, l, f]) => `${l}: ${esc(f(o[k]))} → <b>${esc(f(k === 'duration_min' ? w.duration_min : w[k]))}</b>`) : [];
    mount.innerHTML = `<section class="card fade-in wo-manage"><div class="card-head"><div class="card-title">${ico('edit', 'sm')}Deine Daten</div>
        <span>${w.manual ? '<span class="tag wo-tag">von Hand</span>' : ''}${w.edited ? '<span class="tag wo-tag">bearbeitet</span>' : ''}${w.hidden ? '<span class="tag wo-tag">ausgeblendet</span>' : ''}</span></div>
      ${w.edited ? `<p class="small" style="margin:0 0 6px">Original von ${esc(w.source_label)} bleibt gespeichert.${diff.length ? '<br>' + diff.join('<br>') : ''}</p>` : `<p class="small muted" style="margin:0 0 6px">Quelle: ${esc(w.source_label)}${w.manual ? '' : ' – Änderungen liegen als eigene Version über dem Original.'}</p>`}
      ${w.note ? `<p class="small" style="margin:0 0 6px">Notiz: ${esc(w.note)}</p>` : ''}
      ${w.intervals && w.intervals.length ? `<p class="small" style="margin:0 0 6px">${w.intervals.map((x) => `${x.reps} × ${x.distance_m || '?'} m${x.times ? ': ' + x.times.map((t) => fmt(t, 1)).join(' / ') + ' s' : ''}`).join('<br>')}</p>` : ''}
      ${w.hidden ? '<p class="small" style="margin:0 0 6px;color:var(--warning)">Ausgeblendet – zählt nicht in Belastung, Statistik und Vereinsplan.</p>' : ''}
      <div class="wo-btns">
        <button class="btn sm" id="woEdit">${ico('edit', 'sm')}Bearbeiten</button>
        ${w.edited && !w.manual ? `<button class="btn sm ghost" id="woReset">${ico('refresh', 'sm')}Original wiederherstellen</button>` : ''}
        ${w.manual ? `<button class="btn sm ghost" id="woDel">${ico('trash', 'sm')}Löschen</button>`
          : `<button class="btn sm ghost" id="woHide">${w.hidden ? 'Wieder einblenden' : 'Ausblenden'}</button>`}
      </div></section>`;
    const re = after || (() => D.go ? D.go() : location.reload());
    mount.querySelector('#woEdit').onclick = () => D.workoutForm(w, { after: re });
    const rs = mount.querySelector('#woReset');
    if (rs) rs.onclick = async () => { if (!confirm('Deine Änderungen verwerfen und die Originaldaten wieder anzeigen?')) return; try { await post('wo_reset', { id: w.id }); toast('Original wiederhergestellt'); re(); } catch (e) { toast(e.message, 5000); } };
    const dl = mount.querySelector('#woDel');
    if (dl) dl.onclick = async () => { if (!confirm('Dieses von Hand eingetragene Training löschen?')) return; try { await post('wo_delete', { id: w.id }); toast('Gelöscht'); location.hash = '#/training/verlauf'; } catch (e) { toast(e.message, 5000); } };
    const hd = mount.querySelector('#woHide');
    if (hd) hd.onclick = async () => {
      if (!w.hidden && !confirm('Ausblenden? Das Training bleibt gespeichert, zählt aber nirgends mehr. Wieder einblenden geht über „Ausgeblendete“ im Verlauf.')) return;
      try { await post('wo_hide', { id: w.id, hide: !w.hidden }); toast(w.hidden ? 'Wieder eingeblendet' : 'Ausgeblendet'); re(); } catch (e) { toast(e.message, 5000); }
    };
  };

  // ------------------------------------------------------------------ Mögliche Doppelte (zur Bestätigung)
  const briefLine = (x) => `<b>${esc(x.activity)}</b> <span class="small muted">${esc(x.source)}</span><div class="small muted">${esc(dayLabel(x.start.slice(0, 10), { weekday: 'short', day: 'numeric', month: 'numeric' }))} · ${esc(x.start.slice(11, 16))} · ${fmt(x.minutes)} min${x.km ? ' · ' + fmt(x.km, 2) + ' km' : ''}${x.avg_hr ? ' · Ø ' + x.avg_hr + ' bpm' : ''}</div>`;
  D.dupesCard = async function (mount, after) {
    let r;
    try { r = await api('wo_dupes'); } catch (e) { return; }
    if (!r.pairs.length) { mount.innerHTML = ''; return; }
    mount.innerHTML = `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('link', 'sm')}Mögliche Doppelte</div><span class="tag">${r.pairs.length}</span></div>
      <p class="small muted" style="margin:0 0 8px">Diese Trainings überschneiden sich zeitlich. Gezählt wird bis zu deiner Entscheidung nur eines. Ist es dasselbe Training, wähle, welche Version gilt.</p>
      ${r.pairs.map((p) => `<div class="wo-pair"><div>${briefLine(p.a)}</div><div>${briefLine(p.b)}</div>
        <div class="wo-btns"><button class="btn sm" data-pair="${p.a.id},${p.b.id},1,${p.a.id}">Dasselbe – ${esc(p.a.source)} gilt</button>
          <button class="btn sm" data-pair="${p.a.id},${p.b.id},1,${p.b.id}">Dasselbe – ${esc(p.b.source)} gilt</button>
          <button class="btn sm ghost" data-pair="${p.a.id},${p.b.id},0,0">Zwei Trainings</button></div></div>`).join('')}</section>`;
    mount.querySelectorAll('[data-pair]').forEach((b) => b.addEventListener('click', async () => {
      const [a, bb, same, keep] = b.dataset.pair.split(',').map(Number);
      const done = spin(b);
      try { await post('wo_pair', { a, b: bb, same: !!same, keep }); toast(same ? 'Zusammengeführt – zählt einmal' : 'Beide zählen'); after ? after() : D.dupesCard(mount); } catch (e) { toast(e.message, 5000); done(); }
    }));
  };

  /** Ausgeblendete und zusammengeführte Trainings – wieder einblenden oder trennen */
  D.hiddenSheet = async function (after) {
    let r;
    try { r = await api('wo_hidden'); } catch (e) { toast(e.message); return; }
    sheet(`<h2>Ausgeblendet und zusammengeführt</h2>
      ${r.list.length ? `<ul class="list">${r.list.map((x) => `<li><span class="grow">${briefLine(x)}<div class="small muted">${x.hidden ? 'ausgeblendet' : 'mit einem anderen zusammengeführt'}</div></span>
        <button class="btn sm" data-${x.hidden ? 'show' : 'split'}="${x.id}">${x.hidden ? 'Einblenden' : 'Trennen'}</button></li>`).join('')}</ul>` : '<div class="empty">Nichts ausgeblendet</div>'}`, (el) => {
      el.querySelectorAll('[data-show]').forEach((b) => b.addEventListener('click', async () => { try { await post('wo_hide', { id: Number(b.dataset.show), hide: false }); toast('Wieder eingeblendet'); closeSheet(); if (after) after(); } catch (e) { toast(e.message, 5000); } }));
      el.querySelectorAll('[data-split]').forEach((b) => b.addEventListener('click', async () => { try { await post('wo_split', { id: Number(b.dataset.split) }); toast('Getrennt – beide zählen'); closeSheet(); if (after) after(); } catch (e) { toast(e.message, 5000); } }));
    });
  };

  // ------------------------------------------------------------------ Coach-Chat: Vorschlag alt/neu bestätigen
  D.workoutProposal = function (p) {
    const keys = [...new Set([...Object.keys(p.old || {}), ...Object.keys(p.new || {})])];
    const rows = keys.map((k) => {
      const a = (p.old || {})[k]; const b = (p.new || {})[k];
      const changed = p.old && a !== b;
      return `<tr><td class="muted">${esc(k)}</td>${p.old ? `<td>${esc(a ?? '–')}</td>` : ''}<td>${changed ? `<b>${esc(b ?? '–')}</b>` : esc(b ?? '–')}</td></tr>`;
    }).join('');
    const st = { offen: '', gespeichert: '<span class="status good">gespeichert</span>', verworfen: '<span class="status none">verworfen</span>', rueckgaengig: '<span class="status none">rückgängig gemacht</span>' }[p.status] || '';
    return `<div class="proposal wo-prop" data-wprop="${esc(p.token)}"><div class="card-head"><div class="card-title">${ico(p.mode === 'add' ? 'plus' : 'edit', 'sm')}${p.mode === 'add' ? 'Training eintragen?' : 'Training ändern?'}</div>${st}</div>
      <table class="data"><thead><tr><th></th>${p.old ? '<th>bisher</th><th>neu</th>' : '<th></th>'}</tr></thead><tbody>${rows}</tbody></table>
      ${p.dupe && p.status === 'offen' ? `<p class="small" style="margin:6px 0 0;color:var(--warning)">${ico('warn', 'sm')}Zur gleichen Zeit gibt es schon: ${esc(p.dupe.activity)} (${esc(p.dupe.source)}, ${p.dupe.minutes} min). Dann ist es vermutlich dasselbe Training.</p>` : ''}
      ${p.status === 'offen' ? `<div class="wo-btns" style="margin-top:8px"><button class="btn sm primary" data-wp="1">${ico('check', 'sm')}Speichern</button><button class="btn sm ghost" data-wp="0">Verwerfen</button></div>` : ''}
      ${p.status === 'gespeichert' ? `<div class="wo-btns" style="margin-top:8px">${p.workout_id ? `<a class="btn sm" href="#/training/w/${p.workout_id}">Ansehen</a>` : ''}<button class="btn sm ghost" data-wundo="1">Rückgängig</button></div>` : ''}</div>`;
  };
  D.bindWorkoutProposals = function (root, after) {
    root.querySelectorAll('[data-wprop]').forEach((box) => {
      const token = box.dataset.wprop;
      box.querySelectorAll('[data-wp]').forEach((b) => b.addEventListener('click', async () => {
        const done = spin(b);
        try { await post('wo_proposal', { token, accept: b.dataset.wp === '1' }); toast(b.dataset.wp === '1' ? 'Training gespeichert' : 'Verworfen'); after(); } catch (e) { toast(e.message, 5000); done(); }
      }));
      const u = box.querySelector('[data-wundo]');
      if (u) u.addEventListener('click', async () => { try { await post('wo_proposal_undo', { token }); toast('Rückgängig gemacht'); after(); } catch (e) { toast(e.message, 5000); } });
    });
  };
})();
