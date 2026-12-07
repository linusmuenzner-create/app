/* dirks3n – gemeinsame Bausteine (Plan, Planänderungen, Ziele) */
(function () {
  'use strict';
  const { esc, fmt, ico, KIND, BLOCK_ICON, kg, dayLabel, post, toast } = window.D3;

  /** Übungen/Blöcke eines Plans */
  function sessionList(session, swap = null) {
    if (!session || !session.length) return '';
    let n = 0;
    return `<ul class="session">${session.map((s) => {
      const isEx = s.block === 'uebung';
      if (isEx) n++;
      const badge = isEx ? `<span class="bi">${n}</span>` : `<span class="bi">${ico(BLOCK_ICON[s.block] || 'spark')}</span>`;
      let detail = s.detail || '';
      if (!detail && s.minutes) detail = `${fmt(s.minutes, s.minutes % 1 ? 1 : 0)} min`;
      if (s.pace && !detail.includes(s.pace)) detail += `${detail ? ' · ' : ''}${s.pace} /km`;
      return `<li>${badge}<span class="nm">${esc(s.name)}${s.last ? `<small>Zuletzt: ${esc(s.last)}</small>` : ''}</span><span class="dt">${esc(detail)}</span>${swap && isEx ? `<button class="iconbtn sm swapbtn" type="button" aria-label="${esc(s.name)} tauschen" data-swapex="${esc(s.name)}" data-day="${esc(swap.day)}" data-nr="${swap.nr}">${ico('swap', 'sm')}</button>` : ''}</li>`;
    }).join('')}</ul>`;
  }

  function planLine(p) {
    if (!p) return '–';
    return [p.kind, p.focus && p.focus !== p.kind ? p.focus : '', p.train && p.intensity ? p.intensity : '', p.duration_min ? `${p.duration_min} min` : ''].filter(Boolean).join(' · ');
  }

  /** Karte für eine Planänderung (Batch: mehrere Schritte, alt → neu, Prüfung, Rückgängig, bestätigen/ablehnen) */
  const STATUS_TXT = { applied: 'übernommen', rejected: 'abgelehnt', undone: 'rückgängig gemacht', gemischt: 'teilweise' };
  function changeCard(c, { compact = false } = {}) {
    if (!c || !c.items) return '';
    const status = c.status === 'applied' && c.initiator === 'user' ? 'auf deinen Wunsch übernommen' : (c.status === 'applied' && c.initiator === 'coach' ? 'bestätigt' : STATUS_TXT[c.status] || '');
    const v = c.verify;
    const fails = v ? v.checks.filter((x) => !x.ok) : [];
    const items = c.items.map((it) => {
      const detail = !compact && it.new && it.new.session && it.new.session.length && ['set_plan', 'add_session'].includes(it.op)
        ? `<details><summary class="small muted">Neuer Plan im Detail</summary>${sessionList(it.new.session)}</details>` : '';
      return `<li class="chg-item"><div class="chg-op">${esc(it.op_label)} · ${esc(dayLabel(it.day, { weekday: 'short', day: 'numeric', month: 'numeric' }))}</div>
        <div class="oldnew"><span class="old">${esc(planLine(it.old))}</span><span>${ico('next', 'sm')}</span><b>${esc(it.new ? planLine(it.new) : 'entfällt')}</b></div>
        ${it.text && !['set_plan', 'add_session', 'delete_session'].includes(it.op) ? `<div class="small secondary">${esc(it.text)}</div>` : ''}${detail}</li>`;
    }).join('');
    const reason = c.items.map((i) => i.reason).filter(Boolean)[0] || '';
    return `<div class="change ${esc(c.status)}" data-change="${c.id}">
      <div class="card-head" style="margin:0">
        <div class="card-title">${ico(c.initiator === 'coach' ? 'spark' : 'user', 'sm')}${c.initiator === 'coach' ? 'Vorschlag vom Coach' : 'Deine Änderung'}</div>
        ${status ? `<span class="tag">${esc(status)}</span>` : ''}
      </div>
      ${reason ? `<p class="small secondary" style="margin:8px 0 0">${esc(reason)}</p>` : ''}
      <ul class="chg-list">${items}</ul>
      ${v && c.status === 'applied' ? (fails.length
        ? `<div class="verify bad">${ico('warn', 'sm')}<div><b>Nicht vollständig angekommen</b>${fails.map((x) => `<div class="small">${esc(x.text)}</div>`).join('')}<div class="small">Mach die Änderung rückgängig oder probier es nochmal.</div></div></div>`
        : `<details class="verify ok"><summary>${ico('check', 'sm')}Geprüft: Plan, Kalender und Startseite stimmen</summary>${v.checks.map((x) => `<div class="small muted">${esc(x.text)}</div>`).join('')}</details>`) : ''}
      ${c.status === 'proposed' ? `<div class="row" style="margin-top:10px"><button class="btn sm primary" data-accept="${c.id}">${ico('check', 'sm')}Übernehmen</button><button class="btn sm" data-reject="${c.id}">Ablehnen</button></div>` : ''}
      ${c.can_undo && c.batch ? `<div class="row" style="margin-top:10px"><button class="btn sm ghost" data-undo="${esc(c.batch)}">${ico('undo', 'sm')}Rückgängig</button></div>` : ''}
    </div>`;
  }

  function bindChanges(root, after) {
    const fresh = (sel) => [...root.querySelectorAll(sel)].filter((b) => !b.dataset.bound && (b.dataset.bound = '1'));
    fresh('[data-accept],[data-reject]').forEach((b) => b.addEventListener('click', async () => {
      const id = Number(b.dataset.accept || b.dataset.reject);
      const accept = !!b.dataset.accept;
      b.disabled = true;
      try {
        const r = await post('plan_change', { id, accept });
        const bad = r.change && r.change.verify && !r.change.verify.ok;
        toast(accept ? (bad ? 'Übernommen, aber nicht überall angekommen – siehe Karte' : 'Plan übernommen und geprüft') : 'Abgelehnt', bad ? 6000 : 2500);
        if (after) after();
      } catch (e) { toast(e.message, 5000); b.disabled = false; }
    }));
    fresh('[data-undo]').forEach((b) => b.addEventListener('click', async () => {
      b.disabled = true;
      try { await post('plan_undo', { batch: b.dataset.undo }); toast('Rückgängig gemacht'); if (after) after(); }
      catch (e) { toast(e.message, 6000); b.disabled = false; }
    }));
  }

  function bindSwaps(root, after) {
    [...root.querySelectorAll('[data-swapex]')].filter((b) => !b.dataset.bound && (b.dataset.bound = '1')).forEach((b) => b.addEventListener('click', () => swapSheet(b.dataset.day, Number(b.dataset.nr), b.dataset.swapex, after)));
  }

  /** Übung tauschen: Alternativen laden, auswählen, sofort übernehmen (Wahl wird gemerkt) */
  async function swapSheet(day, nr, exercise, after) {
    const { sheet, closeSheet, api } = window.D3;
    sheet(`<h2>${esc(exercise)} tauschen</h2><div class="skeleton" style="height:120px"></div>`);
    let opts = [];
    try { opts = (await api('plan_alternatives', { params: { day, session: nr, exercise } })).options; }
    catch (e) { sheet(`<h2>${esc(exercise)} tauschen</h2><p class="small">${esc(e.message)}</p>`); return; }
    sheet(`<h2>${esc(exercise)} tauschen</h2>
      <p class="small secondary">Gleiches Bewegungsmuster, passend zu deinen Geräten. Sätze und Wiederholungen bleiben.</p>
      ${opts.length ? `<div class="opt-list">${opts.map((o) => `<button class="opt" data-new="${esc(o.name)}"><b>${esc(o.name)}</b><span class="small muted">${esc(o.equipment || '')}${o.known ? ' · schon gemacht' : ''}${o.disliked ? ' · früher abgelehnt' : ''}</span></button>`).join('')}</div>`
        : '<p class="small">Keine passende Alternative gefunden. Sag dem Coach, welche Übung du möchtest.</p>'}
      <label class="check small" style="margin-top:12px"><input type="checkbox" id="swDislike" checked> „${esc(exercise)}“ künftig nicht mehr einplanen</label>`);
    document.querySelectorAll('.sheet [data-new]').forEach((b) => b.addEventListener('click', async () => {
      b.disabled = true;
      try {
        const r = await post('plan_ops', { day, reason: 'Übung in der App getauscht', ops: [{ type: 'swap_exercise', day, session: nr, exercise, new: b.dataset.new, remember: document.getElementById('swDislike').checked }] });
        closeSheet();
        const bad = r.change && r.change.verify && !r.change.verify.ok;
        toast(bad ? 'Getauscht, aber nicht überall angekommen' : `${b.dataset.new} ist eingeplant`, bad ? 6000 : 2500);
        if (after) after(r);
      } catch (e) { toast(e.message, 6000); b.disabled = false; }
    }));
  }

  const fmtDate = (d) => d ? window.D3.parseDay(d).toLocaleDateString('de-DE', { day: 'numeric', month: 'short', year: 'numeric' }) : '';
  const goalLine = (g) => [g.target && `Ziel: ${g.target}`, g.baseline && `jetzt: ${g.baseline}`, g.deadline && `bis ${fmtDate(g.deadline)}`].filter(Boolean).join(' · ');
  function goalList(goals) {
    return `<div class="goal-strip">${(goals || []).map((g, i) => `<div class="goal-item"><div class="goal-prio ${i === 0 ? 'p1' : ''}">${i + 1}</div>
      <div><div class="t">${esc(g.title)}</div><div class="d">${esc(g.category_label || '')}${goalLine(g) ? ' · ' + esc(goalLine(g)) : ''}</div></div></div>`).join('')}</div>`;
  }

  Object.assign(window.D3, { sessionList, planLine, changeCard, bindChanges, goalList, swapSheet, bindSwaps });
})();
