/* dirks3n – Update 16: Ziele (Mehr > Coach > Ziele). Ehrlich: Wunsch bleibt, Plan folgt dem realistischen Weg. */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, api, post, ico, topbar, toast, sheet, closeSheet } = D;
  const n1 = (v) => (v == null ? '–' : Number(v).toLocaleString('de-DE', { maximumFractionDigits: 1, minimumFractionDigits: 1 }));
  const dmy = (d) => (d ? new Date(d + 'T12:00:00').toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric', year: 'numeric' }) : '');
  const PATH = { vorsichtig: 'Vorsichtig', wahrscheinlich: 'Wahrscheinlich', ehrgeizig: 'Ehrgeizig' };
  const bar = (now, target, min) => { if (now == null) return ''; const p = Math.max(0, Math.min(100, ((now - min) / (target - min)) * 100)); return `<div class="zg-bar" role="img" aria-label="${Math.round(p)} Prozent des Weges"><i style="width:${p}%"></i></div>`; };

  async function render() {
    $app.innerHTML = topbar() + D.ui.skeleton([90, 220, 220, 160]);
    let v; try { v = await api('zielbild'); } catch (e) { $app.innerHTML = topbar() + D.ui.error(e.message); return; }
    draw(v);
  }

  function draw(v) {
    const { vo2, body: b, football: f, tms, focus, rules, targets: t } = v;
    $app.innerHTML = `${topbar()}
      <header class="page-h"><div class="eyebrow">Mehr · Coach</div><h1>Ziele</h1><p>Deine Wünsche bleiben gespeichert. Daneben steht ehrlich, was realistisch ist und womit der Coach plant.</p></header>
      <section class="card in16 zg-focus"><div class="eyebrow">Wochenfokus</div><p class="zg-lead">${esc(focus.text)}</p></section>

      <section class="card in16"><div class="card-head"><div class="card-title">${ico('heart', 'sm')}VO2max</div><button class="btn sm ghost" type="button" data-edit="vo2max">Ziel ändern</button></div>
        <div class="zg-row"><div><span class="eyebrow">Jetzt</span><div class="h-num">${vo2.now == null ? '<span class="muted">keine Daten</span>' : n1(vo2.now)}</div></div>
          <div><span class="eyebrow">Dein Wunsch</span><div class="h-num">${n1(vo2.target)}</div><span class="small secondary">${esc(vo2.class)}</span></div></div>
        ${bar(vo2.now, vo2.target, 35)}
        ${vo2.target >= 65 ? `<div class="zg-warn"><b>Ehrlich gesagt:</b> ${esc(vo2.honest)}</div>` : `<p class="small secondary">${esc(vo2.honest)}</p>`}
        <p>${esc(vo2.text)}</p>
        ${vo2.paths.length ? `<div class="zg-tw" tabindex="0" role="region" aria-label="Wege"><table class="ztbl zg-paths"><caption class="sr-only">Wege für VO2max</caption><thead><tr><th>Weg</th><th>pro Jahr</th><th>in 12 Monaten</th></tr></thead><tbody>
          ${vo2.paths.map((p) => `<tr${p.name === 'wahrscheinlich' ? ' class="on"' : ''}><td>${PATH[p.name]}</td><td>+${p.pct_year} %</td><td><b>${n1(p.in_12m)}</b></td></tr>`).join('')}</tbody></table></div>
          <p class="small muted">Annahme: Steigerung pro Jahr bei regelmäßigem Ausdauertraining. Der Coach plant mit „wahrscheinlich“.${vo2.trend ? ` Dein Trend der letzten 90 Tage: ${vo2.trend.pct > 0 ? '+' : ''}${vo2.trend.pct} %.` : ''}</p>` : ''}</section>

      <section class="card in16"><div class="card-head"><div class="card-title">${ico('scale', 'sm')}Gewicht und Körperfett</div><button class="btn sm ghost" type="button" data-edit="body">Ziel ändern</button></div>
        <div class="zg-row"><div><span class="eyebrow">Gewicht</span><div class="h-num">${b.weight == null ? '<span class="muted">keine Daten</span>' : n1(b.weight) + '<small>kg</small>'}</div><span class="small secondary">${esc(b.weight_source || '')}</span></div>
          <div><span class="eyebrow">Ziel</span><div class="h-num">${n1(b.target_weight)}<small>kg</small></div></div></div>
        <div class="zg-row"><div><span class="eyebrow">Körperfett</span><div class="h-num">${b.body_fat == null ? '<span class="muted">keine Daten</span>' : n1(b.body_fat) + '<small>%</small>'}</div></div>
          <div><span class="eyebrow">Ziel</span><div class="h-num">${n1(b.target_bf)}<small>%</small></div></div></div>
        ${b.lean != null ? `<div class="zg-tw" tabindex="0" role="region" aria-label="Zusammensetzung"><table class="ztbl"><caption class="sr-only">Zusammensetzung jetzt und Ziel</caption><thead><tr><th></th><th>Jetzt</th><th>Ziel</th><th>Differenz</th></tr></thead><tbody>
          <tr><td>Fettfreie Masse</td><td>${n1(b.lean)} kg</td><td>${n1(b.target_lean)} kg</td><td><b>${b.lean_needed > 0 ? '+' : ''}${n1(b.lean_needed)} kg</b></td></tr>
          <tr><td>Fett</td><td>${n1(b.fat_now)} kg</td><td>${n1(b.target_fat)} kg</td><td>${b.fat_change > 0 ? '+' : ''}${n1(b.fat_change)} kg</td></tr></tbody></table></div>
          <p><b>Einordnung:</b> ${esc(b.realism)}.${b.paths.length && b.lean_needed > 0 ? ' Bei ' + b.paths.map((p) => `${n1(p.kg_month)} kg Muskelzuwachs pro Monat etwa ${p.months} Monate`).join(', ') + '.' : ''}</p>` : `<p>${esc(b.text)}</p>`}
        <div class="zg-warn"><b>Messung:</b> ${esc(b.warning)}</div></section>

      <section class="card in16"><div class="card-head"><div class="card-title">${ico('ball', 'sm')}Fußball Rückrunde</div><button class="btn sm ghost" type="button" id="zgFb">Eintragen</button></div>
        ${f.restart ? `<div class="zg-row"><div><span class="eyebrow">Rückrundenstart</span><div class="h-num">${f.days_left >= 0 ? f.days_left + '<small>Tage</small>' : '<small>läuft</small>'}</div><span class="small secondary">${dmy(f.restart)}</span></div>
          <div><span class="eyebrow">Phase jetzt</span><div class="zg-phase">${esc(f.phase ? f.phase.name : 'noch vor der Vorbereitung')}</div></div></div>` : ''}
        <p>${esc(f.text)}</p>
        ${f.phase ? `<p class="small">${esc(f.phase.focus)}</p>` : ''}
        ${f.phases.length ? `<ol class="zg-ph">${f.phases.map((p) => `<li class="${f.phase && f.phase.key === p.key ? 'on' : ''}"><b>${esc(p.name)}</b> <span class="small secondary">${dmy(p.from)} bis ${dmy(p.to)}</span><br><span class="small">${esc(p.focus)}</span></li>`).join('')}</ol>` : ''}
        <dl class="zg-dl"><dt>Trainingstage</dt><dd>${f.trainings.length ? esc(f.trainings.join(', ')) : '<span class="muted">noch offen</span>'}</dd><dt>Spieltag</dt><dd>${f.match ? esc(f.match) : '<span class="muted">noch offen</span>'}</dd></dl>
        ${f.open.length ? `<p class="small muted">Noch offen: ${esc(f.open.join(', '))}. Bis dahin nimmt der Coach nichts an.</p>` : ''}</section>

      <section class="card in16"><div class="card-head"><div class="card-title">${ico('book', 'sm')}TMSnat</div></div>
        <div class="zg-row"><div><span class="eyebrow">Noch</span><div class="h-num">${Math.max(0, tms.days_left)}<small>Tage</small></div><span class="small secondary">${tms.weeks_left} Wochen</span></div>
          <div><span class="eyebrow">Termin</span><div class="zg-phase">${dmy(tms.date)}</div></div></div>
        <a class="btn sm" href="#/lernen">Zum Lernen</a></section>

      <section class="card in16"><div class="card-head"><div class="card-title">${ico('shield', 'sm')}Regeln des Coaches</div></div>
        <ul class="zg-rules">${rules.map((r) => `<li>${esc(r)}</li>`).join('')}</ul>
        <a class="btn sm ghost" href="#/ziele/chat">Ziele im Gespräch neu festlegen</a></section>`;

    $app.querySelectorAll('[data-edit]').forEach((btn) => btn.addEventListener('click', () => editSheet(btn.dataset.edit, t)));
    document.getElementById('zgFb').onclick = () => fbSheet(t, f);
    D.state.onRefresh = render;
  }

  function editSheet(kind, t) {
    const field = (name, label, val, step, unit) => `<label class="fld"><span>${label}</span><span class="row" style="gap:8px;align-items:center"><input name="${name}" inputmode="decimal" value="${esc(String(val).replace('.', ','))}" style="flex:1" step="${step}"> ${unit}</span></label>`;
    sheet(`<h3>${kind === 'vo2max' ? 'VO2max-Ziel' : 'Körper-Ziel'}</h3><form id="zgF">
      ${kind === 'vo2max' ? field('vo2max', 'Wunsch-VO2max', t.vo2max, 0.5, 'ml/kg/min') : field('weight', 'Zielgewicht', t.weight, 0.5, 'kg') + field('body_fat', 'Ziel-Körperfett', t.body_fat, 0.5, '%')}
      <p class="small secondary">Der Wunsch bleibt gespeichert, auch wenn er unrealistisch ist. Die Einordnung daneben bleibt ehrlich.</p>
      <button class="btn primary block">Speichern</button></form>`, (el) => el.querySelector('#zgF').addEventListener('submit', async (e) => {
      e.preventDefault();
      const body = Object.fromEntries(new FormData(e.target).entries());
      try { const v = await post('zielbild_save', body); closeSheet(); toast('Gespeichert'); draw(v); } catch (ex) { toast(ex.message, 5000); }
    }));
  }

  function fbSheet(t, f) {
    sheet(`<h3>Fußball Rückrunde</h3><form id="zgFbF">
      <label class="fld"><span>Rückrundenstart (erstes Spiel)</span><input type="date" name="football_restart" value="${esc(t.football_restart || '')}"></label>
      <p class="small secondary">Leer lassen, solange es noch nicht feststeht. Ohne Datum plant der Coach keine Vorbereitung.</p>
      <button class="btn primary block">Speichern</button></form>
      <button class="btn block" type="button" id="zgFbDays" style="margin-top:8px">Trainingstage und Spieltag ${f.trainings.length || f.match ? 'ändern' : 'eintragen'}</button>`, (el) => {
      el.querySelector('#zgFbF').addEventListener('submit', async (e) => {
        e.preventDefault();
        try { const v = await post('zielbild_save', { football_restart: e.target.football_restart.value }); closeSheet(); toast('Gespeichert'); draw(v); } catch (ex) { toast(ex.message, 5000); }
      });
      el.querySelector('#zgFbDays').onclick = async () => {
        closeSheet();
        let cur; try { cur = (await api('football')).football; } catch (e) { cur = undefined; }
        if (D.footballSheet) D.footballSheet(cur || undefined, render); else toast('Fußball-Einstellungen unter Profil');
      };
    });
  }

  D.zielbild = render;
})();
