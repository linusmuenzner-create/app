/* dirks3n – Lernen (TMSnat): neuer Lernbereich. Phase 0: Einstufungstest + Fehler daraus; Lernplan folgt ab 14.12.2026 */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, api, ico, topbar, dayLabel, today } = D;

  const back = (href = '#/lernen') => `<a class="backlink" href="${href}">${ico('prev', 'sm')}Lernen</a>`;
  const daysUntil = (day) => Math.max(0, Math.round((new Date(day + 'T12:00:00') - new Date(today() + 'T12:00:00')) / 86400000));

  async function renderLearn(args) {
    if (args[0] === 'fehler') return renderMistakes();
    $app.innerHTML = topbar() + '<div class="skeleton" style="height:70px;background:none"></div><div class="skeleton"></div>';
    const d = await api('tms');
    const p = d.profile;
    const startIn = daysUntil(p.plan_start);
    $app.innerHTML = `${topbar()}
      <header class="header fade-in"><div><div class="eyebrow">TMSnat · ${esc(dayLabel(p.test_date, { day: 'numeric', month: 'long', year: 'numeric' }))} · noch ${daysUntil(p.test_date)} Tage</div><h1>Lernen<span class="accent">.</span></h1></div></header>
      ${ptCard(d.pt)}
      <section class="card fade-in"><div class="card-head"><div class="card-title">${ico('calendar', 'sm')}Dein Lernplan</div><span class="tag">${startIn > 0 ? `startet in ${startIn} Tag${startIn === 1 ? '' : 'en'}` : 'im Aufbau'}</span></div>
        <p class="small secondary" style="margin:0">Ab Montag, ${esc(dayLabel(p.plan_start, { day: 'numeric', month: 'long' }))}, bekommst du hier jeden Tag genaue Aufgaben: welches Buch, welches Kapitel, welche Seiten oder welche Simulation – plus Fragen und Karteikarten. Der Plan richtet sich nach deinem Einstufungstest.</p>
      </section>
      ${d.mistakes ? `<a class="card fade-in" href="#/lernen/fehler" style="display:flex;gap:12px;align-items:center;color:inherit;font-weight:inherit">${ico('warn')}<span class="grow"><b>Fehler aus dem Einstufungstest</b><div class="small secondary">${d.mistakes} Aufgaben zum Wiederholen</div></span>${ico('next', 'sm')}</a>` : ''}
      <a class="btn ghost block" href="#/wochenplanung">${ico('calendar', 'sm')}Woche planen (Sonntags-Planung)</a>`;
  }

  /** Karte zum Einstufungstest 90 min (bis er gemacht ist ganz oben) */
  function ptCard(pt) {
    if (!pt || !pt.available) return '';
    if (pt.open_id) return `<a class="card fade-in hero pt-card" href="#/einstufung"><div class="card-title">${ico('play', 'sm')}Einstufungstest läuft</div><p style="margin:6px 0 0">Weitermachen – die Zeit läuft.</p></a>`;
    if (pt.done_id) return `<a class="card fade-in pt-card done" href="#/einstufung/ergebnis/${pt.done_id}"><div class="card-head"><div class="card-title">${ico('chart', 'sm')}Einstufungstest</div><span class="tag">${pt.done_pct} % · Wissen ${pt.done_knowledge_pct} %</span></div><p class="small" style="margin:4px 0 0">Ergebnis, Lösungswege und Export ansehen</p></a>`;
    return `<a class="card fade-in hero pt-card" href="#/einstufung"><div class="card-title">${ico('flag', 'sm')}Einstufungstest (90 min)</div>
      <p style="margin:6px 0 10px">48 Aufgaben in 5 Gruppen – misst genau, wo du startest. Bitte bis 14.12. machen, danach richtet sich dein Lernplan danach.</p><span class="btn primary">${ico('play', 'sm')}Zum Test</span></a>`;
  }

  async function renderMistakes() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const d = await api('tms_mistakes');
    const byCause = {};
    d.mistakes.forEach((e) => { byCause[e.cause] = (byCause[e.cause] || 0) + 1; });
    $app.innerHTML = `${topbar()}${back()}
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">${d.mistakes.length} Einträge</div><h1>Fehler-Log<span class="accent">.</span></h1></div></header>
      <div class="chips">${Object.entries(byCause).map(([k, n]) => `<span class="chip"><b>${n}</b> ${esc(d.causes[k] || k)}</span>`).join('')}</div>
      <section class="card">${d.mistakes.length ? `<ul class="list">${d.mistakes.map((e) => `<li><span class="grow"><b>${esc(e.task_code)}</b> · ${esc(e.topic)}
        <div class="small secondary">${esc(e.subtest_name)} · ${esc(e.cause_name)}${e.note ? ' · ' + esc(e.note) : ''}</div>
        ${e.source === 'einstufung' ? `<a class="btn sm" href="#/einstufung/aufgabe/${encodeURIComponent(e.task_code)}" style="margin:6px 0">${ico('refresh', 'sm')}Aufgabe nochmal lösen</a>` : ''}</span></li>`).join('')}</ul>`
        : `<div class="empty">${ico('check')}<b>Keine Fehler gespeichert</b>Nach dem Einstufungstest stehen hier die falschen und geratenen Aufgaben.</div>`}</section>`;
  }

  D.register('lernen', renderLearn);
})();
