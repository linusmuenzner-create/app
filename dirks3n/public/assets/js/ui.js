/* dirks3n – gemeinsame Bausteine (Plan, Planänderungen, Ziele) */
(function () {
  'use strict';
  const { esc, fmt, ico, KIND, BLOCK_ICON, kg, dayLabel, post, toast } = window.D3;

  /** Übungen/Blöcke eines Plans */
  function sessionList(session) {
    if (!session || !session.length) return '';
    let n = 0;
    return `<ul class="session">${session.map((s) => {
      const isEx = s.block === 'uebung';
      if (isEx) n++;
      const badge = isEx ? `<span class="bi">${n}</span>` : `<span class="bi">${ico(BLOCK_ICON[s.block] || 'spark')}</span>`;
      let detail = s.detail || '';
      if (!detail && s.minutes) detail = `${fmt(s.minutes, s.minutes % 1 ? 1 : 0)} min`;
      if (s.pace && !detail.includes(s.pace)) detail += `${detail ? ' · ' : ''}${s.pace} /km`;
      return `<li>${badge}<span class="nm">${esc(s.name)}${s.last ? `<small>Zuletzt: ${esc(s.last)}</small>` : ''}</span><span class="dt">${esc(detail)}</span></li>`;
    }).join('')}</ul>`;
  }

  function planLine(p) {
    if (!p) return '–';
    return [p.kind, p.focus && p.focus !== p.kind ? p.focus : '', p.train && p.intensity ? p.intensity : '', p.duration_min ? `${p.duration_min} min` : ''].filter(Boolean).join(' · ');
  }

  /** Karte für eine Planänderung (alt → neu, Grund, bestätigen/ablehnen) */
  function changeCard(c, { compact = false } = {}) {
    const statusTxt = c.status === 'proposed' ? '' : (c.status === 'applied' ? (c.initiator === 'user' ? 'auf deinen Wunsch übernommen' : 'bestätigt') : 'abgelehnt');
    const k = KIND[c.new?.kind] || { icon: 'pulse' };
    return `<div class="change ${c.status}" data-change="${c.id}">
      <div class="card-head" style="margin:0">
        <div class="card-title">${ico(c.initiator === 'coach' ? 'spark' : 'user', 'sm')}${c.initiator === 'coach' ? 'Vorschlag vom Coach' : 'Deine Änderung'} · ${esc(dayLabel(c.day, { weekday: 'short', day: 'numeric', month: 'numeric' }))}</div>
        ${statusTxt ? `<span class="tag">${esc(statusTxt)}</span>` : ''}
      </div>
      ${c.reason ? `<p class="small secondary" style="margin:8px 0 0">${esc(c.reason)}</p>` : ''}
      <div class="oldnew"><span class="old">${esc(planLine(c.old))}</span><span>${ico('next', 'sm')}</span><b>${ico(k.icon, 'sm')} ${esc(planLine(c.new))}</b></div>
      ${!compact && c.new && c.new.session && c.new.session.length ? `<details><summary class="small muted">Neuer Plan im Detail</summary>${sessionList(c.new.session)}</details>` : ''}
      ${c.status === 'proposed' ? `<div class="row" style="margin-top:10px"><button class="btn sm primary" data-accept="${c.id}">${ico('check', 'sm')}Übernehmen</button><button class="btn sm" data-reject="${c.id}">Ablehnen</button></div>` : ''}
    </div>`;
  }

  function bindChanges(root, after) {
    root.querySelectorAll('[data-accept],[data-reject]').forEach((b) => b.addEventListener('click', async () => {
      const id = Number(b.dataset.accept || b.dataset.reject);
      const accept = !!b.dataset.accept;
      b.disabled = true;
      try { await post('plan_change', { id, accept }); toast(accept ? 'Plan übernommen' : 'Abgelehnt'); if (after) after(); }
      catch (e) { toast(e.message, 5000); b.disabled = false; }
    }));
  }

  const fmtDate = (d) => d ? window.D3.parseDay(d).toLocaleDateString('de-DE', { day: 'numeric', month: 'short', year: 'numeric' }) : '';
  const goalLine = (g) => [g.target && `Ziel: ${g.target}`, g.baseline && `jetzt: ${g.baseline}`, g.deadline && `bis ${fmtDate(g.deadline)}`].filter(Boolean).join(' · ');
  function goalList(goals) {
    return `<div class="goal-strip">${(goals || []).map((g, i) => `<div class="goal-item"><div class="goal-prio ${i === 0 ? 'p1' : ''}">${i + 1}</div>
      <div><div class="t">${esc(g.title)}</div><div class="d">${esc(g.category_label || '')}${goalLine(g) ? ' · ' + esc(goalLine(g)) : ''}</div></div></div>`).join('')}</div>`;
  }

  Object.assign(window.D3, { sessionList, planLine, changeCard, bindChanges, goalList });
})();
