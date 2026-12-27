/* dirks3n – Coach-Chat (Termine, Planänderungen) und Ziel-Chat */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, toast, api, post, ico, topbar, changeCard, bindChanges, goalList, dayLabel } = D;

  function composer(placeholder, enabled) {
    return `<form class="composer" id="composer">
      <textarea id="chatIn" rows="1" placeholder="${esc(placeholder)}" ${enabled ? '' : 'disabled'} maxlength="1500"></textarea>
      <button class="btn primary" type="submit" aria-label="Senden" ${enabled ? '' : 'disabled'}>${ico('next')}</button></form>`;
  }
  function bindComposer(onSend) {
    const input = document.getElementById('chatIn');
    input.addEventListener('input', () => { input.style.height = 'auto'; input.style.height = Math.min(140, input.scrollHeight) + 'px'; });
    input.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey && window.matchMedia('(pointer:fine)').matches) { e.preventDefault(); document.getElementById('composer').requestSubmit(); } });
    document.getElementById('composer').addEventListener('submit', async (e) => {
      e.preventDefault();
      const text = input.value.trim();
      if (!text) return;
      input.value = ''; input.style.height = 'auto';
      const chat = document.getElementById('chat');
      chat.insertAdjacentHTML('beforeend', `<div class="msg user">${esc(text)}</div><div class="msg assistant typing" id="typing"><span class="spinner" style="width:14px;height:14px;border-width:2px;vertical-align:-2px"></span> Coach schreibt …</div>`);
      window.scrollTo(0, document.body.scrollHeight);
      try { await onSend(text); }
      catch (ex) {
        const t = document.getElementById('typing');
        if (t) {
          t.removeAttribute('id');
          t.classList.remove('typing');
          t.innerHTML = `${esc(ex.message)}<br><button class="btn sm primary" type="button" style="margin-top:8px">${ico('refresh', 'sm')}Nochmal senden</button>`;
          t.querySelector('button').addEventListener('click', () => { t.previousElementSibling?.remove(); t.remove(); input.value = text; document.getElementById('composer').requestSubmit(); });
        } else toast(ex.message, 6000);
      }
    });
    return input;
  }

  // ------------------------------------------------------------------ Coach
  async function renderCoach() {
    $app.innerHTML = topbar() + '<div class="skeleton" style="height:120px"></div>';
    const d = await api('coach');
    const weekly = location.hash.includes('woche');
    const inChat = new Set(d.messages.flatMap((m) => (m.changes || []).map((c) => c.batch)));
    const top = d.pending.filter((c) => !inChat.has(c.batch)); // Vorschläge, die schon im Chat stehen, nicht doppelt zeigen
    $app.innerHTML = `${topbar()}
      <header class="header fade-in"><div><div class="eyebrow">Kalender · Plan · Fragen</div><h1>Coach<span class="accent">.</span></h1></div>
        <button class="btn ghost sm" id="resetCoach">Neu beginnen</button></header>
      ${top.length ? `<section class="card">${top.map((c) => changeCard(c)).join('')}</section>` : ''}
      <div class="chat" id="chat"></div>
      ${composer(d.ai ? 'z. B. „Samstag 15 Uhr Spiel, Donnerstag kein Training“' : (d.ai_reason || 'KI nicht verfügbar'), d.ai)}`;
    draw(d.messages);
    const input = bindComposer(async (text) => { const r = await post('coach_send', { message: text }); draw(r.messages); });
    if (weekly) { input.value = 'Lass uns die Woche planen. Diese Woche habe ich: '; input.focus(); }
    document.getElementById('resetCoach').onclick = async () => { if (!window.confirm('Chatverlauf löschen? Termine und Pläne bleiben.')) return; await post('coach_reset'); renderCoach(); };
    bindChanges($app, renderCoach);
  }

  function draw(messages) {
    const chat = document.getElementById('chat');
    if (!chat) return;
    chat.innerHTML = messages.map((m) => {
      let html = `<div class="msg ${m.role === 'user' ? 'user' : 'assistant'}${(m.errors || []).length ? ' err' : ''}">${esc(m.content)}</div>`;
      const extra = (m.events || []).map((e) => e.action === 'rerated' ? `<a class="evnote" href="#/training/w/${e.workout_id}">${ico('trophy', 'sm')}<span>Neu bewertet: <b>${esc(e.title)}</b></span></a>`
        : e.action === 'moved' ? `<div class="evnote">${ico('calendar', 'sm')}<span>Lernblock verschoben: <b>${esc(e.title)}</b> · ${esc(e.start_at)}</span></div>` : `<div class="evnote">${ico(e.action === 'deleted' ? 'trash' : 'calendar', 'sm')}<span>${e.action === 'deleted' ? 'Gelöscht' : 'Eingetragen'}: <b>${esc(e.title)}</b> · ${esc(dayLabel(e.start_at.slice(0, 10), { weekday: 'short', day: 'numeric', month: 'numeric' }))} ${esc(e.start_at.slice(11, 16))}${e.repeat ? ' · jede Woche' : ''}</span></div>`).join('')
        + (m.changes || []).map((c) => changeCard(c)).join('')
        + (m.swap && m.swap.options ? `<div class="swapbox"><div class="small secondary">Statt <b>${esc(m.swap.exercise)}</b>:</div><div class="opt-list">${m.swap.options.map((o) =>
          `<button class="opt" data-swap='${esc(JSON.stringify({ day: m.swap.day, session: m.swap.session, exercise: m.swap.exercise, new: o.name }))}'><b>${esc(o.name)}</b><span class="small muted">${esc(o.equipment || '')}${o.known ? ' · schon gemacht' : ''}${o.disliked ? ' · früher abgelehnt' : ''}</span></button>`).join('')}</div></div>` : '')
        + (m.workouts || []).map((p) => D.workoutProposal(p)).join('')
        + (m.avail_prefill ? `<button class="btn sm primary" type="button" data-prefill='${esc(JSON.stringify(m.avail_prefill))}'>${ico('book', 'sm')}Im Lern-Check-in prüfen</button>` : '');
      if (extra) html += `<div class="msg-extra">${extra}</div>`;
      return html;
    }).join('');
    bindChanges(chat, renderCoach);
    D.bindWorkoutProposals(chat, renderCoach);
    chat.querySelectorAll('[data-prefill]').forEach((b) => b.addEventListener('click', () => {
      const p = JSON.parse(b.dataset.prefill);
      try { sessionStorage.setItem('d3_avail_prefill', JSON.stringify(p)); } catch (e) { /* privat: Formular bleibt leer */ }
      D.state.wpWeek = p.week;
      location.hash = '#/wochenplanung';
    }));
    chat.querySelectorAll('[data-swap]').forEach((b) => b.addEventListener('click', async () => {
      const o = JSON.parse(b.dataset.swap);
      b.disabled = true;
      try {
        await post('plan_ops', { day: o.day, reason: 'Im Coach-Chat ausgewählt', ops: [{ type: 'swap_exercise', day: o.day, session: o.session, exercise: o.exercise, new: o.new, remember: true }] });
        toast(`${o.new} ist eingeplant`);
        renderCoach();
      } catch (e) { toast(e.message, 6000); b.disabled = false; }
    }));
    if (!messages.some((m) => m.role === 'user')) {
      chat.insertAdjacentHTML('beforeend', `<div class="quick">${['Diese Woche: Di + Do Training 19 Uhr, Sa 15 Uhr Spiel', 'Heute lieber locker', 'Ich habe heute nur 30 Minuten', 'Was steht diese Woche an?'].map((q) => `<button type="button" data-q="${esc(q)}">${esc(q)}</button>`).join('')}</div>`);
      chat.querySelectorAll('[data-q]').forEach((b) => b.addEventListener('click', () => { const i = document.getElementById('chatIn'); i.value = b.dataset.q; i.focus(); }));
    }
    window.scrollTo(0, document.body.scrollHeight);
  }

  // ------------------------------------------------------------------ Ziele
  async function renderGoals() {
    $app.innerHTML = '<div class="skeleton" style="height:70px;background:none"></div><div class="skeleton" style="height:120px"></div>';
    const d = await api('goals');
    const first = !d.goals.length;
    $app.innerHTML = `${topbar()}
      <header class="header fade-in"><div><div class="eyebrow">${first ? 'Willkommen bei dirks3n' : 'Ziele ändern'}</div><h1>Deine Ziele<span class="accent">.</span></h1></div>
        ${first ? '<button class="btn ghost sm" id="skipGoals">Später</button>' : '<button class="btn ghost sm" id="resetGoals">Neu beginnen</button>'}</header>
      ${d.goals.length ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('target', 'sm')}Aktuell gespeichert</div></div>${goalList(d.goals)}</section>` : ''}
      <div class="chat" id="chat"></div>
      ${composer(d.ai ? 'Schreib deine Ziele …' : (d.ai_reason || 'KI nicht verfügbar'), d.ai)}`;
    drawGoalChat(d.messages);
    bindComposer(async (text) => { const r = await post('goal_chat', { message: text }); drawGoalChat(r.messages); });
    const sk = document.getElementById('skipGoals');
    if (sk) sk.onclick = async () => { await post('goals_skip'); location.hash = '#/heute'; };
    const rs = document.getElementById('resetGoals');
    if (rs) rs.onclick = async () => { if (!window.confirm('Gespräch neu beginnen? Deine gespeicherten Ziele bleiben, bis du neue bestätigst.')) return; await post('goals_reset'); renderGoals(); };
  }

  function drawGoalChat(messages) {
    const chat = document.getElementById('chat');
    if (!chat) return;
    const lastProposal = [...messages].reverse().find((m) => m.proposal);
    chat.innerHTML = messages.map((m) => {
      let html = `<div class="msg ${m.role === 'user' ? 'user' : 'assistant'}">${esc(m.content)}</div>`;
      if (m.proposal && m === lastProposal) {
        const c = m.proposal.constraints || {};
        const extra = [c.minutes_per_day ? `max. ${c.minutes_per_day} min pro Tag` : '', c.injuries ? `Beschwerden: ${c.injuries}` : '', c.equipment || ''].filter(Boolean).join(' · ');
        html += `<div class="proposal fade-in"><div class="card-head"><div class="card-title">${ico('target', 'sm')}Vorschlag</div><span class="tag">bitte prüfen</span></div>
          ${goalList(m.proposal.goals)}${extra ? `<p class="small muted" style="margin:8px 0 0">${esc(extra)}</p>` : ''}
          <button class="btn primary block" data-confirm="${m.id}" style="margin-top:12px">${ico('check', 'sm')}Ziele bestätigen</button>
          <p class="small muted" style="margin:8px 0 0;text-align:center">Etwas anders? Schreib es einfach unten.</p></div>`;
      }
      return html;
    }).join('');
    chat.querySelectorAll('[data-confirm]').forEach((b) => b.addEventListener('click', async () => {
      b.disabled = true;
      try { await post('goal_confirm', { message_id: Number(b.dataset.confirm) }); toast('Ziele gespeichert'); renderGoals(); }
      catch (ex) { toast(ex.message, 5000); b.disabled = false; }
    }));
    window.scrollTo(0, document.body.scrollHeight);
  }

  D.register('coach', renderCoach);
  D.register('ziele', (args = []) => (args[0] === 'chat' || !D.zielbild ? renderGoals(args.slice(1)) : D.zielbild(args)));
})();
