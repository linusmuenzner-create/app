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

  // ------------------------------------------------------------------ Update 14: Standardbausteine (überall verwenden)
  const attr = (o) => Object.entries(o || {}).filter(([, v]) => v != null && v !== false).map(([k, v]) => ` ${k}="${esc(String(v))}"`).join('');
  const ui = {
    /** Karte: Label links mit Icon-Kachel, rechts optional Status/Aktion, darunter der Inhalt. Höhe ergibt sich aus dem Inhalt. */
    card({ icon, label, right = '', body = '', area, cls = '', id, attrs } = {}) {
      return `<section class="card ${cls}"${attr({ id, 'data-area': area, ...(attrs || {}) })}>${label ? `<div class="card-head"><div class="card-title">${icon ? ico(icon) : ''}${esc(label)}</div>${right}</div>` : ''}${body}</section>`;
    },
    /** Ring: quadratisch, viewBox 0 0 120 120, Zahl exakt in der Mitte. size s/m/l. value null = „–“ */
    ring({ value, max = 100, size = 'l', color = 'var(--accent)', of = 'von 100', label = '' } = {}) {
      const pct = value == null ? 0 : Math.max(0, Math.min(1, value / max));
      return `<div class="ringc ${size}" role="img" aria-label="${esc(label || (value == null ? 'kein Wert' : `${value} ${of}`))}">
        <svg viewBox="0 0 120 120" aria-hidden="true"><circle class="r-track" cx="60" cy="60" r="52" fill="none" stroke-width="10"/>
        <circle class="r-val" cx="60" cy="60" r="52" fill="none" stroke-width="10" stroke="${esc(color)}" pathLength="100" stroke-dasharray="100" stroke-dashoffset="${(100 - pct * 100).toFixed(1)}" data-target="${(100 - pct * 100).toFixed(1)}" ${value == null ? 'visibility="hidden"' : ''}/></svg>
        <div class="r-c"><span class="r-n ${value == null ? 'dash' : ''}">${value == null ? '–' : esc(String(value))}</span>${of && value != null ? `<span class="r-of">${esc(of)}</span>` : ''}</div></div>`;
    },
    /** Ältere Aufrufe: Ringe zeichnen sich per CSS-Animation selbst ein, hier nichts mehr nötig */
    animRings() {},
    /** Kennzahl: Name, Wert mit Einheit, Vergleich zur eigenen Baseline, Skala mit Baseline in der Mitte */
    metric(m) {
      const lv = { good: 'lv-good', warn: 'lv-warn', bad: 'lv-bad' }[m.level] || '';
      const pos = m.pos == null ? null : Math.round((m.pos + 1) * 50);
      return `<div class="metric ${m.value == null ? 'missing' : ''}">
        <span class="m-name">${esc(m.name)}</span><span class="m-val">${esc(m.value_text)}</span>
        ${pos != null ? `<span class="m-scale" role="img" aria-label="${esc(m.name)}: ${esc(m.cmp || '')}"><i class="${lv}" style="left:${pos}%"></i></span>` : ''}
        ${m.cmp ? `<span class="m-cmp ${lv}">${esc(m.cmp)}</span>` : ''}</div>`;
    },
    /** Bereitschaftskarte (Heute und Körper nutzen dieselbe): Ring, Status aus allen Kennzahlen, Kennzahlen mit Baseline */
    readiness(cd, { id = 'rdyCard', area = 'stats', extra = '', cls = 'card lg', tag = 'section' } = {}) {
      const c = window.D3.C();
      const stt = cd.status || { text: 'Unvollständig', cls: 'none' };
      const col = { good: c.good, ok: c.good, warning: c.warning, critical: c.critical, none: c.muted }[stt.cls] || c.muted;
      const sIco = { good: 'check', ok: 'check', warning: 'warn', critical: 'warn', none: 'info' }[stt.cls] || 'info';
      return `<${tag} class="${cls}" data-area="${esc(area)}" id="${esc(id)}">
        <div class="card-head"><div class="card-title">${ico('gauge')}Bereitschaft</div></div>
        <div class="rdy">
          <div class="rdy-top">
            ${ui.ring({ value: cd.score, color: col, label: cd.score == null ? 'Bereitschaft: unvollständig' : `Bereitschaft ${cd.score} von 100` })}
            <div class="rdy-txt">
              <div class="rdy-status ${esc(stt.cls)}">${ico(sIco, 'sm')}${esc(stt.text)}</div>
              ${cd.summary ? `<p>${esc(cd.summary)}</p>` : ''}
              <button class="rdy-more" type="button" data-explain>${ico('info', 'sm')}Erklärung</button>
            </div>
          </div>
          ${cd.warning ? `<div class="rdy-warn" role="note">${ico('warn', 'sm')}<span><b>${esc(cd.warning.title)}</b><br><span class="small">${esc(cd.warning.text)}</span></span></div>` : ''}
          ${(cd.partial || []).length ? `<div class="rdy-part" aria-label="Teilbereitschaft">${cd.partial.map((p) => `<span class="rdy-pt"><span class="small secondary">${esc(p.name)}</span><b class="num">${p.score}</b></span>`).join('')}</div>` : ''}
          ${(cd.metrics || []).length ? `<div class="metrics">${cd.metrics.map(ui.metric).join('')}</div>` : ''}
          ${extra}
        </div>
      </${tag}>`;
    },
    /** Erklärung der Bereitschaft als Blatt */
    readinessSheet(cd) {
      const parts = cd.parts || [];
      window.D3.sheet(`<h2>Bereitschaft: ${esc((cd.status || {}).text || '')}</h2>
        <div class="rdy-explain">
          <p class="small secondary">Der Wert (0 bis 100) zeigt, wie erholt du heute im Vergleich zu deinem eigenen Normalwert bist. Er wird ohne KI aus deinen Messwerten berechnet.</p>
          ${cd.incomplete ? `<p><b>Unvollständig:</b> ${esc(cd.summary || '')}</p>` : ''}
          ${parts.length ? `${ui.secHead('Bestandteile')}<ul>${parts.map((p) => `<li><b>${esc(p.name)}</b>: ${p.points} von 100 Punkten, zählt ${String(p.weight).replace('.', ',')} %</li>`).join('')}</ul>` : ''}
          ${(cd.missing || []).length ? `<p class="small"><b>Fehlt:</b> ${esc(cd.missing.join(', '))}</p>` : ''}
          <p><a href="#/training/bereitschaft" data-close>Alle Eingaben, Gewichte und Verlauf</a></p>
          ${(cd.metrics || []).length ? `${ui.secHead('Deine Werte heute')}<div class="metrics" style="grid-template-columns:1fr">${cd.metrics.map(ui.metric).join('')}</div>` : ''}
          ${ui.secHead('So entsteht die Statuszeile')}
          <ul class="small secondary">
            <li>„Top erholt“ nur, wenn kein Wert auffällig ist.</li>
            <li>„Gut“ nur, wenn kein Wert deutlich auffällig ist.</li>
            <li>„Mittel“, sobald ein Wert auffällig ist (gelb).</li>
            <li>„Erholung nötig“ nur, wenn mindestens ein Wert deutlich auffällig ist (rot).</li>
            <li>Fehlen Schlaf oder HRV und Ruhepuls, oder hat die Baseline noch keine 14 Tage, steht „Unvollständig“ und es gibt keinen Score.</li>
          </ul>
          <p class="small muted">Auf der Skala ist dein Schnitt die Mitte. Der Punkt zeigt, wo der heutige Wert liegt. Keine medizinische Diagnose.</p>
        </div>
        <button class="btn block" type="button" id="rdyClose">Schließen</button>`, (el) => { el.querySelector('#rdyClose').onclick = () => window.D3.closeSheet(); el.querySelectorAll('[data-close]').forEach((a) => a.addEventListener('click', () => window.D3.closeSheet())); });
    },
    /** Karte und Erklär-Knopf verbinden */
    bindReadiness(root, cd) {
      const rc = root.querySelector('#rdyCard');
      if (rc) rc.addEventListener('click', (e) => { if (!e.target.closest('a, button:not([data-explain])')) ui.readinessSheet(cd); });
    },
    /** Chip: Icon + Text, 36 hoch */
    chip(icon, html) { return `<span class="chip">${icon ? ico(icon) : ''}<span>${html}</span></span>`; },
    /** Zeile: Icon-Kachel, Titel, Untertitel, rechts Wert oder Pfeil (mind. 56 hoch) */
    row({ icon, title, sub = '', right = '', href, area } = {}) {
      const inner = `${icon ? `<span class="tile-ico"${attr({ 'data-area': area })}>${ico(icon)}</span>` : ''}<span class="grow"><span class="t">${esc(title)}</span>${sub ? `<br><span class="s">${esc(sub)}</span>` : ''}</span>${right ? `<span class="v">${right}</span>` : (href ? ico('next', 'sm') : '')}`;
      return href ? `<a class="zrow" href="${esc(href)}">${inner}</a>` : `<div class="zrow">${inner}</div>`;
    },
    /** Abschnittskopf */
    secHead(title, link) { return `<div class="sec-h"><h2>${esc(title)}</h2>${link ? `<a href="${esc(link.href)}">${esc(link.label)}</a>` : ''}</div>`; },
    /** Leerer Zustand: Text + eine Aktion */
    empty({ icon = 'info', title, text = '', action } = {}) {
      const act = action ? (action.href ? `<a class="btn primary" href="${esc(action.href)}">${esc(action.label)}</a>` : `<button class="btn primary" type="button" id="${esc(action.id)}">${esc(action.label)}</button>`) : '';
      return `<div class="st-empty"><span class="tile-ico">${ico(icon)}</span>${title ? `<b>${esc(title)}</b>` : ''}${text ? `<p>${esc(text)}</p>` : ''}${act}</div>`;
    },
    /** Fehlerzustand mit „Nochmal versuchen“ */
    error(msg, retryId = 'stRetry') {
      return `<div class="st-error" role="alert"><span class="tile-ico">${ico('warn')}</span><b>Das hat nicht geklappt</b><p>${esc(msg || 'Unbekannter Fehler')}</p><button class="btn" type="button" id="${esc(retryId)}">${ico('refresh', 'sm')}Nochmal versuchen</button></div>`;
    },
    /** Ladezustand: Skelett mit festen Höhen, damit nichts springt */
    skeleton(heights = [120, 200, 160]) { return heights.map((h) => `<div class="skel" style="height:${Number(h)}px" aria-hidden="true"></div>`).join('') + '<span class="sr-only" role="status">Lädt …</span>'; },
  };

  Object.assign(window.D3, { sessionList, planLine, changeCard, bindChanges, goalList, swapSheet, bindSwaps, ui });
})();
