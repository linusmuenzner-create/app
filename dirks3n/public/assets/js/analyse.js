/* dirks3n – Update 15: Bereitschaft (Details, Gewichte, Verlauf), Zusammenhänge, Läufe, Lauf-Zonen, Kraft, Strava */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, api, post, ico, topbar, toast } = D;
  const nf = (v, d = 0) => (v == null || Number.isNaN(Number(v)) ? '–' : Number(v).toLocaleString('de-DE', { minimumFractionDigits: d, maximumFractionDigits: d }));
  const pace = (s) => (s ? `${Math.floor(s / 60)}:${String(Math.round(s % 60)).padStart(2, '0')}` : '–');
  const dtxt = (d, o = { day: 'numeric', month: 'short' }) => (d ? new Date(d + 'T12:00:00').toLocaleDateString('de-DE', o) : '');
  const T = () => D.TRAINING_NAV;
  const head = (title, eyebrow, active, intro = '') => `${topbar()}<header class="page-h"><div class="eyebrow">${esc(eyebrow)}</div><h1>${esc(title)}</h1>${intro ? `<p>${esc(intro)}</p>` : ''}</header>${D.subnav(T(), active)}`;
  const errBox = (e, again) => { $app.innerHTML = topbar() + D.ui.error(e.message); const b = document.getElementById('stRetry'); if (b) b.onclick = again; };
  const chip = (t, cls = '') => `<span class="an-chip ${cls}">${esc(t)}</span>`;
  const conf = (c) => chip('Konfidenz ' + c, c === 'hoch' ? 'good' : c === 'mittel' ? 'warn' : 'muted');
  /** Info-Punkt: Berechnung, Quelle, Zeitpunkt, Konfidenz */
  const info = (title, text) => `<button class="an-info" type="button" data-info="${esc(title)}" data-text="${esc(text)}" aria-label="So wird ${esc(title)} berechnet">${ico('info', 'sm')}</button>`;
  const bindInfo = (root = $app) => root.querySelectorAll('[data-info]').forEach((b) => b.addEventListener('click', (e) => {
    e.preventDefault(); e.stopPropagation();
    D.sheet(`<h2>${esc(b.dataset.info)}</h2><p class="secondary" style="white-space:pre-line">${esc(b.dataset.text)}</p><button class="btn block" type="button" id="anInfoX">Schließen</button>`, (el) => { el.querySelector('#anInfoX').onclick = () => D.closeSheet(); });
  }));
  /** CSV aus Zeilen erzeugen und herunterladen */
  function csv(rows, name) {
    const s = rows.map((r) => r.map((v) => { const x = v == null ? '' : String(v); return /[;"\n]/.test(x) ? `"${x.replace(/"/g, '""')}"` : x; }).join(';')).join('\n');
    const url = URL.createObjectURL(new Blob(['\ufeff' + s], { type: 'text/csv;charset=utf-8' }));
    const a = document.createElement('a'); a.href = url; a.download = name; document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 2000);
  }
  const csvBtn = (id) => `<button class="pill sm" type="button" id="${id}">${ico('download', 'sm')}CSV</button>`;
  const onCsv = (id, fn) => { const b = document.getElementById(id); if (b) b.onclick = fn; };
  const chart = (id, opts) => { const el = document.getElementById(id); if (el && D.explore && opts.labels.length) D.explore.xchart(el, opts); };
  const tableHtml = (headr, rows) => `<div class="an-tw" tabindex="0" role="region" aria-label="Tabelle"><table class="avail-t"><thead><tr>${headr.map((h) => `<th>${esc(h)}</th>`).join('')}</tr></thead><tbody>${rows.map((r) => `<tr>${r.map((c) => `<td>${c}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
  const lvl = { good: 'lv-good', warn: 'lv-warn', bad: 'lv-bad' };
  const empty = (title, text) => `<section class="card">${D.ui.empty({ icon: 'info', title, text })}</section>`;
  /** kleines Streudiagramm (SVG) mit Achsenbeschriftung */
  function scatter(points, xl, yl, mark) {
    if (!points || points.length < 2) return '';
    const xs = points.map((p) => p[0]); const ys = points.map((p) => p[1]);
    const x0 = Math.min(...xs); const x1 = Math.max(...xs); const y0 = Math.min(...ys); const y1 = Math.max(...ys);
    const X = (v) => 30 + ((v - x0) / Math.max(1e-9, x1 - x0)) * 260; const Y = (v) => 110 - ((v - y0) / Math.max(1e-9, y1 - y0)) * 100;
    const m = mark != null && mark >= y0 && mark <= y1 ? `<line x1="30" x2="290" y1="${Y(mark).toFixed(1)}" y2="${Y(mark).toFixed(1)}" class="an-mark"/>` : '';
    return `<svg class="an-scatter" viewBox="0 0 300 130" role="img" aria-label="Streudiagramm ${esc(xl)} gegen ${esc(yl)}, ${points.length} Punkte">
      <line x1="30" y1="110" x2="290" y2="110" class="ax"/><line x1="30" y1="10" x2="30" y2="110" class="ax"/>${m}
      ${points.map((p) => `<circle cx="${X(p[0]).toFixed(1)}" cy="${Y(p[1]).toFixed(1)}" r="2.6"/>`).join('')}
      <text x="160" y="126" text-anchor="middle">${esc(xl)}</text><text x="4" y="8">${esc(yl)}</text></svg>`;
  }
  const zbar = (sec, labels) => { const t = sec.reduce((a, b) => a + b, 0); if (!t) return '<p class="small secondary">Keine Pulsdaten.</p>';
    return `<div class="zbar" role="img" aria-label="${sec.map((s, i) => `Zone ${i + 1}: ${Math.round(s / t * 100)} %`).join(', ')}">${sec.map((s, i) => (s ? `<span class="z${i + 1}" style="width:${s / t * 100}%"></span>` : '')).join('')}</div>
      <div class="zleg small">${sec.map((s, i) => `<span><i class="z${i + 1}"></i>${esc(labels ? labels[i] : 'Z' + (i + 1))} ${Math.round(s / t * 100)} % (${nf(s / 60)} min)</span>`).join('')}</div>`; };

  // ================================================================== Bereitschaft
  function partialHtml(p) {
    if (!p) return '';
    const tile = (name, x, sub) => `<div class="an-tile"><span class="small secondary">${esc(name)}</span><b class="num">${x.score == null ? '–' : x.score}</b><span class="small muted">${esc(sub || x.text || '')}</span></div>`;
    const kr = (p.kraft && p.kraft.groups) || [];
    return `<div class="an-tiles">${tile('Ausdauer', p.ausdauer)}${kr.map((g) => tile('Kraft ' + g.name, g)).join('')}${tile('Beweglichkeit', p.beweglichkeit)}</div>`;
  }
  function suggestionHtml(s, drafts) {
    if (!s) return '';
    const dr = (drafts || []).filter((x) => x.status === 'entwurf');
    return `<section class="card" id="anSug"><div class="card-head"><div class="card-title">${ico('target')}Vorschlag: ${esc(s.label)}</div></div>
      <p>${esc(s.text)}</p>${(s.notes || []).map((n) => `<p class="small secondary">${esc(n)}</p>`).join('')}
      ${dr.map((x) => `<div class="an-draft"><div class="grow"><b>${esc(x.title)}</b><div class="small secondary">${esc(String(x.start_at).slice(11, 16))} bis ${esc(String(x.end_at).slice(11, 16))} · ${esc(x.reason || '')}</div></div>
        <div class="row" style="gap:8px"><button class="pill sm" type="button" data-dec="${x.id}" data-acc="0">Ablehnen</button><button class="pill sm solid" type="button" data-dec="${x.id}" data-acc="1">In Kalender</button></div></div>`).join('')}
      ${dr.length ? '<p class="small muted">Entwurf: erst „In Kalender“ trägt ihn ein. Pflicht-Termine werden nie verändert.</p>' : ''}</section>`;
  }
  function bindDrafts(after) {
    $app.querySelectorAll('[data-dec]').forEach((b) => b.addEventListener('click', async () => {
      try { await post('vorschlag', { id: Number(b.dataset.dec), accept: b.dataset.acc === '1' }); toast(b.dataset.acc === '1' ? 'Im Kalender eingetragen' : 'Abgelehnt'); after(); } catch (e) { toast(e.message, 5000); }
    }));
  }
  function checkHtml(c) {
    if (!c || !c.available) return '';
    const btns = (k, label) => `<div class="an-check"><span class="small secondary">${esc(label)}</span><div class="row" style="gap:6px">${[1, 2, 3, 4, 5].map((v) => `<button class="pill sm" type="button" data-ck="${k}" data-v="${v}" aria-pressed="${c[k] === v}">${v}</button>`).join('')}</div></div>`;
    const where = (c.sore_where || '').split(',');
    return `<section class="card"><div class="card-head"><div class="card-title">${ico('check')}Kurz-Check heute</div>${info('Kurz-Check', 'Energie, Muskelkater und Stimmung von 1 (schlecht beziehungsweise kein Kater bei Muskelkater = 1) bis 5. Die Angaben fließen mit 5 % in die Bereitschaft ein. Muskelkater an einer Stelle senkt die Teilbereitschaft dieser Muskelgruppe.')}</div>
      ${btns('energy', 'Energie (1 = leer, 5 = voller Energie)')}${btns('soreness', 'Muskelkater (1 = keiner, 5 = stark)')}${btns('mood', 'Stimmung (1 = schlecht, 5 = sehr gut)')}
      <div class="an-check"><span class="small secondary">Wo?</span><div class="chipsrow" style="flex-wrap:wrap">${[['beine', 'Beine'], ['ruecken', 'Rücken'], ['brust', 'Brust'], ['schultern', 'Schultern'], ['arme', 'Arme'], ['rumpf', 'Rumpf']].map(([k, n]) => `<button type="button" data-where="${k}" aria-pressed="${where.includes(k)}">${n}</button>`).join('')}</div></div></section>`;
  }
  function bindCheck(c, after) {
    $app.querySelectorAll('[data-ck]').forEach((b) => b.addEventListener('click', async () => {
      const k = b.dataset.ck; const v = c[k] === Number(b.dataset.v) ? null : Number(b.dataset.v);
      try { await post('day_log', { day: D.today(), [k]: v }); c[k] = v; after(); } catch (e) { toast(e.message); }
    }));
    $app.querySelectorAll('[data-where]').forEach((b) => b.addEventListener('click', async () => {
      const cur = (c.sore_where || '').split(',').filter(Boolean); const k = b.dataset.where;
      const next = cur.includes(k) ? cur.filter((x) => x !== k) : [...cur, k];
      try { await post('day_log', { day: D.today(), sore_where: next.join(',') }); c.sore_where = next.join(','); after(); } catch (e) { toast(e.message); }
    }));
  }

  async function renderReadiness() {
    $app.innerHTML = head('Bereitschaft', 'Training', '#/training/bereitschaft') + D.ui.skeleton([260, 160, 200]);
    let d; try { d = await api('bereitschaft', { params: { days: 120 } }); } catch (e) { return errBox(e, renderReadiness); }
    const r = d.r; const cd = d.card; const w = d.weights;
    $app.innerHTML = `${head('Bereitschaft', 'Training', '#/training/bereitschaft', 'Wie erholt du heute bist, verglichen mit deinem eigenen Normalwert. Ohne KI berechnet.')}
      ${D.ui.readiness(cd, { area: 'train' })}
      ${suggestionHtml(d.suggestion, d.drafts)}
      ${checkHtml(d.check)}
      ${D.ui.secHead('Alle Eingaben')}
      <section class="card"><p class="small secondary" style="margin-top:0">${esc(cd.how)} ${info('Bereitschaft', `${cd.how}\n\nJede Eingabe bekommt 0 bis 100 Punkte: 75 entspricht deiner Baseline, je 1 robuste Streuung Abweichung 15 Punkte. Auffällig (gelb) ab 0,75 Streuungen in die ungünstige Richtung, deutlich (rot) ab 1,5.\n\nDatenquelle: Garmin-Tageswerte und deine Einträge. Stand: ${d.day}. Gewichte Version ${cd.weights_version}.`)}</p>
        <div class="an-rows">${(cd.all || []).map((c) => { const p = (cd.parts || []).find((x) => x.key === c.key);
          return `<div class="an-row"><div class="an-rt"><b>${esc(c.name)}</b><span class="num">${esc(c.value_text || 'fehlt')}</span></div><div class="an-rs"><span class="small ${lvl[c.level] || 'muted'}">${esc(c.cmp || 'kein Messwert')}</span><span class="small muted">${c.level ? c.score + ' Punkte · ' + (p ? 'zählt ' + nf(p.weight, 1) + ' %' : 'nicht genutzt') : 'nicht genutzt'}</span></div></div>`; }).join('')}</div>
        ${r.missing && r.missing.length ? `<p class="small muted">Fehlt: ${esc(r.missing.join(', '))}.</p>` : ''}
        <p class="small muted">${esc(r.disclaimer || '')}</p></section>
      ${D.ui.secHead('Teilbereitschaft')}
      <section class="card">${partialHtml(r.partial)}<p class="small muted">Ausdauer: Herz-Kreislauf und Schlaf. Kraft je Muskelgruppe: harte Sätze der letzten 72 Stunden (Lyfta), Läufe und Fußball belasten die Beine. Beweglichkeit und Verletzungsrisiko: Muskelkater, Belastungssprung und harte Tage in Folge.</p></section>
      ${D.ui.secHead('Verlauf')}
      <section class="card"><div id="anRdyChart"></div><div class="row" style="justify-content:flex-end">${csvBtn('anRdyCsv')}</div></section>
      ${D.ui.secHead('Gewichte')}
      <section class="card"><p class="small secondary" style="margin-top:0">${esc(w.rules)}</p>
        ${tableHtml(['Eingabe', 'Start', 'Aktuell'], w.rows.map((x) => [esc(x.name), nf(x.default, 1) + ' %', `<b>${nf(x.current, 1)} %</b>${x.current !== x.default ? ` <span class="small ${x.current > x.default ? 'lv-good' : 'lv-warn'}">(${x.current > x.default ? '+' : ''}${nf(x.current - x.default, 1)})</span>` : ''}`]))}
        <p class="small muted">${w.learned_at ? 'Zuletzt angepasst: ' + esc(w.learned_at) : 'Noch nicht angepasst (Lernen beginnt nach 8 Wochen Daten).'}</p>
        <div class="row" style="gap:8px;flex-wrap:wrap"><button class="pill" type="button" id="anLearn">${ico('refresh', 'sm')}Jetzt prüfen</button><button class="pill" type="button" id="anReset">Auf Startwerte zurücksetzen</button></div>
        ${w.log.length ? `<details class="an-det"><summary>Änderungsprotokoll (${w.log.length})</summary>${w.log.slice(0, 20).map((l) => `<p class="small"><b>${esc(l.at)}</b> · ${esc(l.kind)}${(l.changes || []).length ? ': ' + l.changes.map((c) => `${esc(c.name || c.key)} ${nf(c.from * 100, 1)} → ${nf(c.to * 100, 1)} % (ρ ${nf(c.rho, 2)}, ${c.n} Tage)`).join('; ') : ''}</p>`).join('')}</details>` : ''}</section>`;
    D.ui.bindReadiness($app, cd); bindInfo(); bindDrafts(renderReadiness); bindCheck(d.check, renderReadiness);
    const h = d.history || [];
    chart('anRdyChart', { labels: h.map((x) => dtxt(x.day)), fullLabels: h.map((x) => dtxt(x.day, { weekday: 'short', day: 'numeric', month: 'long' })), sets: [{ label: 'Bereitschaft', data: h.map((x) => x.score), color: D.C().accent || '#4cb6e8', fmt: (v) => (v == null ? 'unvollständig' : v) }], aria: 'Bereitschaft im Verlauf', onPick: (i) => { location.hash = '#/koerper/tag/' + h[i].day; } });
    onCsv('anRdyCsv', () => csv([['Tag', 'Bereitschaft'], ...h.map((x) => [x.day, x.score])], 'bereitschaft.csv'));
    document.getElementById('anLearn').onclick = async () => { try { const x = await post('bereitschaft_weights', { op: 'learn' }); toast(x.learn.done ? 'Gewichte angepasst' : (x.learn.reason || 'Keine Änderung'), 5000); renderReadiness(); } catch (e) { toast(e.message); } };
    document.getElementById('anReset').onclick = async () => { if (!(await D.confirmDlg('Gewichte zurücksetzen?', 'Alle gelernten Anpassungen gehen verloren. Das Protokoll bleibt.', 'Zurücksetzen'))) return; try { await post('bereitschaft_weights', { op: 'reset' }); toast('Zurückgesetzt'); renderReadiness(); } catch (e) { toast(e.message); } };
  }

  // ================================================================== Zusammenhänge (Körper)
  const cutTxt = (k, v) => (/_min$/.test(k) ? (v >= 60 ? `${Math.floor(v / 60)} h ${String(Math.round(v % 60)).padStart(2, '0')} min` : `${nf(v)} min`) : k === 'sleep_bedtime' ? `${String(Math.floor(v / 60) % 24).padStart(2, '0')}:${String(Math.round(v % 60)).padStart(2, '0')} Uhr` : nf(v, v < 10 ? 1 : 0));
  async function renderPatterns() {
    const nav = () => D.subnav(D.BODY_NAV, '#/koerper/zusammenhaenge');
    $app.innerHTML = topbar() + nav() + D.ui.skeleton([220, 220]);
    let d; try { d = await api('muster'); } catch (e) { return errBox(e, renderPatterns); }
    const p = d.patterns; const ef = d.effects;
    const card = (c) => `<section class="card an-pat" data-key="${esc(c.key)}">
        <div class="card-head"><div class="card-title">${esc(c.x_name)} und ${esc(c.y_name)}</div>${info('dieses Muster', c.how + '\n\nKorrigiert für ' + p.tested + ' gleichzeitig geprüfte Paarungen (Benjamini-Hochberg, angepasster p-Wert ' + nf(c.p_adj, 4) + '). Zeitraum ' + p.from + ' bis ' + p.to + '.')}</div>
        <p>${esc(c.text)}</p>
        <div class="row" style="gap:6px;flex-wrap:wrap">${conf(c.confidence)}${chip(c.lag_text)}${chip(c.n + ' Tage')}${chip('ρ ' + nf(c.rho, 2))}</div>
        ${scatter((c.points || []).map((x) => [x[1], x[2]]), c.x_name, c.y_name)}
        ${c.groups && c.groups.lo ? `<div class="an-grp"><div><span class="small secondary">Unter ${esc(cutTxt(c.x, c.groups.cut))}</span><b>${nf(c.groups.lo.mean, 1)}</b><span class="small muted">${c.groups.lo.n} Tage</span></div><div><span class="small secondary">Darüber</span><b>${nf(c.groups.hi.mean, 1)}</b><span class="small muted">${c.groups.hi.n} Tage</span></div></div>` : ''}
        <div class="row" style="justify-content:flex-end;gap:8px">${csvBtn('csv-' + c.key)}<button class="pill sm" type="button" data-hide="${esc(c.key)}">Nicht mehr zeigen</button></div></section>`;
    $app.innerHTML = `${topbar()}<header class="page-h"><div class="eyebrow">Körper</div><h1>Zusammenhänge</h1><p>Muster in deinen eigenen Daten. Ein Muster ist kein Beweis für Ursache und Wirkung.</p></header>${nav()}
      ${p.cards.length ? p.cards.map(card).join('') : empty('Noch kein sicheres Muster', `Geprüft: ${p.tested} Paarungen. Gezeigt wird nur, was stark ist (ρ mindestens 0,3), nach Korrektur für viele Tests bestehen bleibt und in beiden Hälften des Zeitraums gilt.`)}
      <p class="small muted">${esc(p.note)}</p>
      ${p.hidden && p.hidden.length ? `<p class="small">Ausgeblendet: ${p.hidden.map((k) => `<button class="pill sm" type="button" data-show="${esc(k)}">${esc(k)} wieder zeigen</button>`).join(' ')}</p>` : ''}
      ${D.ui.secHead('Wie wirkt welches Training auf dich?')}
      <section class="card"><div class="an-rows">${ef.items.map((x) => `<div class="an-row"><div class="an-rt"><b>${esc(x.name)}</b><span class="small muted">${x.n} Trainings</span></div><span class="small">${esc(x.text)}</span>${x.recovery_text ? `<span class="small secondary">${esc(x.recovery_text)}</span>` : ''}</div>`).join('')}</div>
        <p class="small muted">${esc(ef.note)}</p></section>
      ${p.candidates && p.candidates.length ? `<details class="an-det"><summary>Alle geprüften Paarungen (${p.candidates.length})</summary>${tableHtml(['Paarung', 'Versatz', 'Tage', 'ρ', 'p (korr.)', 'stabil'], p.candidates.map((c) => [esc(c.key), c.lag ? '+' + c.lag + ' Tag' : 'gleicher Tag', c.n, nf(c.rho, 2), nf(c.p_adj, 3), c.stable ? 'ja' : 'nein']))}</details>` : ''}`;
    bindInfo();
    p.cards.forEach((c) => onCsv('csv-' + c.key, () => csv([['Tag', c.x_name, c.y_name + ' (' + c.lag_text + ')'], ...(c.points || [])], 'muster-' + c.key + '.csv')));
    $app.querySelectorAll('[data-hide]').forEach((b) => b.addEventListener('click', async () => { try { await post('muster_hide', { key: b.dataset.hide, hide: true }); toast('Ausgeblendet'); renderPatterns(); } catch (e) { toast(e.message); } }));
    $app.querySelectorAll('[data-show]').forEach((b) => b.addEventListener('click', async () => { try { await post('muster_hide', { key: b.dataset.show, hide: false }); renderPatterns(); } catch (e) { toast(e.message); } }));
  }

  // ================================================================== Läufe
  async function renderRuns() {
    $app.innerHTML = head('Läufe', 'Training', '#/training/laeufe') + D.ui.skeleton([200, 260, 200]);
    const days = Number(D.state.runDays || 180);
    let d; try { d = await api('laeufe', { params: { days } }); } catch (e) { return errBox(e, renderRuns); }
    const tr = (t, better) => (t ? `<span class="${t.verdict === 'besser' ? 'lv-good' : t.verdict === 'schlechter' ? 'lv-warn' : 'muted'}">${t.pct > 0 ? '+' : ''}${nf(t.pct, 1)} % (${esc(t.verdict)})</span>` : '<span class="muted">zu wenige Läufe</span>');
    const pr = d.predictions;
    $app.innerHTML = `${head('Läufe', 'Training', '#/training/laeufe', 'Garmin und Strava zusammengeführt. Steigungen sind herausgerechnet (GAP).')}
      <div class="chipsrow">${[[90, '3 Monate'], [180, '6 Monate'], [365, 'Jahr'], [730, 'Alles']].map(([v, l]) => `<button type="button" data-days="${v}" aria-pressed="${days === v}">${l}</button>`).join('')}</div>
      ${!d.n ? empty('Keine Läufe im Zeitraum', 'Sobald Garmin oder Strava Läufe liefern, erscheinen hier Trends.') : `
      <section class="card"><div class="card-head"><div class="card-title">${ico('pulse')}Puls bei ${esc(d.fix_pace.pace)} /km</div>${info('Puls bei festem Tempo', d.fix_pace.how + '\nSinkt der Wert, bist du fitter.')}</div>
        <p class="small">Trend: ${tr(d.fix_pace.trend)}</p><div id="anFixP"></div>
        <form class="row an-fix" id="anFixF" style="gap:8px"><label class="small">Tempo <input name="pace" inputmode="numeric" value="${esc(d.fix_pace.pace)}" size="5"></label><label class="small">Puls <input name="hr" inputmode="numeric" value="${d.fix_hr.hr}" size="4"></label><button class="pill sm">Übernehmen</button></form></section>
      <section class="card"><div class="card-head"><div class="card-title">${ico('run')}Tempo bei Puls ${d.fix_hr.hr}</div>${info('Tempo bei festem Puls', d.fix_hr.how + '\nWird es schneller, bist du fitter.')}</div><p class="small">Trend: ${tr(d.fix_hr.trend)}</p><div id="anFixH"></div></section>
      <section class="card"><div class="card-head"><div class="card-title">${ico('gauge')}Effizienzfaktor</div>${info('Effizienzfaktor', d.ef.how)}</div><p class="small">Trend: ${tr(d.ef.trend)}</p><div id="anEf"></div></section>
      <section class="card"><div class="card-head"><div class="card-title">${ico('calendar')}Wochenkilometer</div>${info('Wochenrampe', 'Letzte volle Woche gegen den Schnitt der 4 Wochen davor. Über 15 % gelb, über 30 % rot: Sprünge im Umfang sind ein häufiger Grund für Überlastungsverletzungen.')}</div>
        <p class="small ${lvl[d.ramp.level] || ''}">${esc(d.ramp.text)}</p><div id="anWk"></div><div class="row" style="justify-content:flex-end">${csvBtn('anWkCsv')}</div></section>
      <section class="card"><div class="card-head"><div class="card-title">${ico('chart')}Intensitätsverteilung</div>${info('Verteilung', 'Zeit in deinen Pulszonen aus allen Läufen im Zeitraum. Locker = Zone 1 und 2, mittel = Zone 3, hart = Zone 4 und 5. Polarisiert: viel locker, etwas hart, wenig mittel. Pyramidal: von locker nach hart abnehmend.')}</div>
        ${d.distribution.pct ? `<p><b>${esc(d.distribution.type)}</b>: ${d.distribution.pct.locker} % locker, ${d.distribution.pct.mittel} % mittel, ${d.distribution.pct.hart} % hart</p>${zbar((d.distribution.zones_min || []).map((m) => m * 60))}` : ''}<p class="small secondary">${esc(d.distribution.text)}</p></section>
      ${d.vo2max.length ? `<section class="card"><div class="card-head"><div class="card-title">${ico('heart')}VO2max (Garmin)</div></div><div id="anVo2"></div></section>` : ''}
      <section class="card"><div class="card-head"><div class="card-title">${ico('trophy')}Renn-Prognosen</div>${info('Prognosen', pr.basis)}</div>
        ${tableHtml(['Strecke', 'Garmin', 'Eigene Schätzung'], pr.list.map((x) => [esc(x.name), esc(x.garmin_text), esc(x.own_text || '–')]))}<p class="small muted">${esc(pr.basis)}</p></section>
      <section class="card"><div class="card-head"><div class="card-title">${ico('sun')}Temperatur</div></div><p class="small secondary">${esc(d.temperature.text)}</p></section>
      ${D.ui.secHead('Alle Läufe')}
      <section class="card xp-list" id="anRunList">${d.runs.slice(0, D.state.runAll ? 300 : 12).map((r) => `<a class="zrow" href="#/training/lauf/${r.id}"><span class="grow"><span class="t">${esc(dtxt(r.day, { weekday: 'short', day: 'numeric', month: 'short' }))} · ${nf(r.km, 1)} km</span><br><span class="s">${esc(r.pace || '–')} /km${r.gap && r.gap !== r.pace ? ' (GAP ' + esc(r.gap) + ')' : ''} · Puls ${r.avg_hr || '–'} · EF ${nf(r.ef, 2)}${r.decoupling ? ' · Drift ' + nf(r.decoupling.pct, 1) + ' %' : ''} · ${esc(r.source || '')}</span></span>${ico('next', 'sm')}</a>`).join('')}</section>
      <div class="row" style="justify-content:space-between;gap:8px">${d.runs.length > 12 && !D.state.runAll ? `<button class="pill" type="button" id="anRunMore">Alle ${d.runs.length} Läufe zeigen</button>` : '<span></span>'}${csvBtn('anRunsCsv')}</div>`}`;
    bindInfo();
    $app.querySelectorAll('[data-days]').forEach((b) => b.addEventListener('click', () => { D.state.runDays = Number(b.dataset.days); renderRuns(); }));
    if (!d.n) return;
    const c = D.C();
    const pts = (arr, lab, color, fmt) => chart(lab, { labels: arr.map((x) => dtxt(x.day)), sets: [{ label: lab === 'anFixP' ? 'Puls' : lab === 'anFixH' ? 'Tempo' : lab === 'anVo2' ? 'VO2max' : 'EF', data: arr.map((x) => x.v), color, fmt }], aria: 'Verlauf', yTick: lab === 'anFixH' ? (v) => pace(v) : undefined });
    pts(d.fix_pace.points, 'anFixP', c.critical || '#ff5c6c', (v) => v + ' bpm');
    pts(d.fix_hr.points, 'anFixH', c.s1 || '#4cb6e8', (v) => pace(v) + ' /km');
    pts(d.ef.points, 'anEf', c.good || '#3ddc97', (v) => nf(v, 3));
    if (d.vo2max.length) pts(d.vo2max, 'anVo2', c.s2 || '#ffb020', (v) => nf(v, 1));
    chart('anWk', { labels: d.weeks.map((w) => dtxt(w.from)), fullLabels: d.weeks.map((w) => 'Woche ab ' + dtxt(w.from, { day: 'numeric', month: 'long' })), sets: [{ label: 'km', data: d.weeks.map((w) => w.km), color: c.s1 || '#4cb6e8', type: 'bar', fmt: (v) => nf(v, 1) + ' km' }], aria: 'Wochenkilometer' });
    onCsv('anWkCsv', () => csv([['Woche ab', 'km'], ...d.weeks.map((w) => [w.from, w.km])], 'wochenkilometer.csv'));
    const more = document.getElementById('anRunMore'); if (more) more.onclick = () => { D.state.runAll = true; renderRuns(); };
    onCsv('anRunsCsv', () => csv([['Tag', 'km', 'Minuten', 'Tempo', 'GAP', 'Puls', 'EF', 'Entkopplung %', 'Temperatur', 'Quelle'], ...d.runs.map((r) => [r.day, r.km, r.min, r.pace, r.gap, r.avg_hr, r.ef, r.decoupling ? r.decoupling.pct : '', r.temp, r.source])], 'laeufe.csv'));
    document.getElementById('anFixF').addEventListener('submit', async (e) => {
      e.preventDefault(); const f = e.target; const m = String(f.pace.value).match(/^(\d{1,2}):(\d{2})$/);
      if (!m) return toast('Tempo als m:ss eingeben, z. B. 5:30');
      try { await api('laeufe', { params: { days, pace: Number(m[1]) * 60 + Number(m[2]), hr: Number(f.hr.value) } }); renderRuns(); } catch (ex) { toast(ex.message); }
    });
  }

  async function renderRun(id) {
    $app.innerHTML = head('Lauf', 'Training', '#/training/laeufe') + D.ui.skeleton([200, 260, 200]);
    let r; try { r = await api('lauf', { params: { id } }); } catch (e) { return errBox(e, () => renderRun(id)); }
    const z = r.zones_used || {}; const dc = r.decoupling;
    const stat = (l, v, i) => `<div><dt>${esc(l)}${i || ''}</dt><dd>${v}</dd></div>`;
    $app.innerHTML = `${topbar()}<header class="page-h"><div class="eyebrow">${esc(dtxt(r.day, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }))}</div><h1>${esc(r.title)} · ${nf(r.km, 2)} km</h1>
        <p class="small">Quelle: ${r.sources.map((s) => esc(s.label) + (s.main ? ' (Hauptquelle)' : ' (verknüpft)')).join(', ')}${r.samples_source ? ' · Verlauf aus ' + esc(r.samples_source) : ''}</p></header>${D.subnav(T(), '#/training/laeufe')}
      <section class="card"><div class="xm-stats-wrap"><dl class="xm-stats">
        ${stat('Tempo', esc(r.pace || '–') + ' <small>/km</small>')}${stat('GAP', esc(r.gap || '–') + ' <small>/km</small>', info('GAP', 'Steigungsbereinigtes Tempo: Jede Sekunde wird mit dem Energieaufwand der Steigung umgerechnet (Minetti 2002, Steigung über 50 m geglättet). So läuft ein Hügellauf nicht „zu langsam“.'))}
        ${stat('Puls', (r.avg_hr || '–') + ' <small>bpm, max ' + (r.max_hr || '–') + '</small>')}${stat('Effizienz', nf(r.ef, 3), info('Effizienzfaktor', 'Steigungsbereinigte Geschwindigkeit in Meter pro Minute geteilt durch den mittleren Puls (nur Abschnitte in Bewegung).'))}
        ${stat('Höhe', r.elev_up != null ? '+' + r.elev_up + ' / −' + r.elev_down + ' <small>m</small>' : 'nicht geliefert')}${stat('Kadenz', r.cadence ? r.cadence + ' <small>Schritte/min</small>' : 'nicht geliefert')}
        ${stat('Schrittlänge', r.stride_cm ? r.stride_cm + ' <small>cm</small>' : 'nicht geliefert')}${stat('Temperatur', r.temp != null ? nf(r.temp, 1) + ' <small>°C</small>' : 'nicht geliefert')}
        ${stat('Trainingseffekt', r.te_aerobic != null ? nf(r.te_aerobic, 1) + (r.te_anaerobic != null ? ' / ' + nf(r.te_anaerobic, 1) : '') : 'nicht geliefert')}${stat('Erholung', r.recovery_h != null ? nf(r.recovery_h) + ' <small>h</small>' : 'nicht geliefert')}
      </dl></div>${r.missing_text ? `<p class="small muted">${esc(r.missing_text)}.</p>` : ''}</section>
      ${r.series ? `<section class="card"><div class="card-head"><div class="card-title">${ico('chart')}Puls und Tempo</div></div><div id="anRunCh"></div></section>
        <section class="card"><div class="card-head"><div class="card-title">${ico('chart')}Höhenprofil</div></div><div id="anRunEl"></div></section>` : ''}
      <section class="card"><div class="card-head"><div class="card-title">${ico('pulse')}Aerobe Entkopplung</div>${info('Entkopplung', 'Effizienz (Tempo je Pulsschlag) der ersten gegen die zweite Hälfte. Bei Läufen ab 40 Minuten werden die ersten 10 Minuten (Einlaufen) weggelassen. Unter 5 % gut, 5 bis 8 % an der Grenze, über 8 % deutliche Drift.')}</div>
        ${dc ? `<p><b class="${dc.rating === 'gut' ? 'lv-good' : dc.rating === 'mittel' ? 'lv-warn' : 'lv-bad'}">${nf(dc.pct, 1)} %</b> (erste Hälfte ${nf(dc.ef1, 3)}, zweite ${nf(dc.ef2, 3)})</p><p class="small secondary">${esc(dc.text)}</p>` : '<p class="small secondary">Nicht berechenbar: braucht mindestens 20 Minuten Lauf mit Puls- und Tempo-Verlauf.</p>'}</section>
      ${r.zones ? `<section class="card"><div class="card-head"><div class="card-title">${ico('gauge')}Zonen</div><a class="small" href="#/training/zonen">Deine Zonen</a></div>
        <p class="small secondary">Puls</p>${zbar(r.zones.hr, (z.hr || []).map((x) => 'Z' + x.z + ' ' + x.name))}${(z.pace || []).length ? `<p class="small secondary">Tempo</p>${zbar(r.zones.pace, z.pace.map((x) => 'Z' + x.z + ' ' + x.name))}` : ''}</section>` : ''}
      ${r.splits && r.splits.length ? `<section class="card"><div class="card-head"><div class="card-title">${ico('list')}Kilometer</div>${csvBtn('anSplCsv')}</div>
        ${tableHtml(['km', 'Tempo', 'GAP', 'Puls', 'Höhe', 'Kadenz'], r.splits.map((s) => [s.km + (s.len && s.len < 1 ? ` <small>(${nf(s.len, 2)})</small>` : ''), esc(s.pace || '–'), esc(s.gap || '–'), s.hr || '–', s.elev != null ? (s.elev > 0 ? '+' : '') + s.elev + ' m' : '–', s.cad || '–']))}</section>` : ''}
      <section class="card"><div class="card-head"><div class="card-title">${ico('swap')}Vergleich</div></div><p class="small secondary">${esc(r.similar.text)}</p></section>
      ${D.training16 ? D.training16.runTypeCard(r) : ''}
      ${r.strava_id ? `<p class="small muted">Auf Strava: Aktivität ${esc(r.strava_id)} (Segmente und Kudos siehst du in der Strava-App).</p>` : ''}`;
    bindInfo();
    if (D.training16) D.training16.bindRunType(r, () => renderRun(id));
    if (r.series) {
      const s = r.series; const c = D.C(); const lab = s.t.map((t) => Math.round(t / 60));
      chart('anRunCh', { labels: lab, fullLabels: s.t.map((t, i) => `Minute ${Math.round(t / 60)} · ${nf(s.dist[i], 2)} km`), sets: [{ label: 'Puls', data: s.hr, color: c.critical || '#ff5c6c', fmt: (v) => v + ' bpm' }, { label: 'GAP', data: s.gap, color: c.s1 || '#4cb6e8', axis: 'y2', fmt: (v) => pace(v) + ' /km' }], aria: 'Puls und steigungsbereinigtes Tempo', y2Tick: (v) => pace(v) });
      if (s.elev.some((v) => v != null)) chart('anRunEl', { labels: s.dist.map((x) => nf(x, 1)), fullLabels: s.dist.map((x) => nf(x, 2) + ' km'), sets: [{ label: 'Höhe', data: s.elev, color: c.s2 || '#ffb020', fmt: (v) => nf(v) + ' m' }], aria: 'Höhenprofil' });
      else { const el = document.getElementById('anRunEl'); if (el) el.innerHTML = '<p class="small secondary">Höhe: nicht geliefert.</p>'; }
    }
    onCsv('anSplCsv', () => csv([['km', 'Sekunden', 'Tempo', 'GAP', 'Puls', 'Höhe', 'Kadenz'], ...r.splits.map((x) => [x.km, x.sec, x.pace, x.gap, x.hr, x.elev, x.cad])], 'lauf-' + r.day + '-splits.csv'));
  }

  // ================================================================== Lauf-Zonen
  async function renderZones() {
    $app.innerHTML = head('Lauf-Zonen', 'Training', '#/training/zonen') + D.ui.skeleton([260, 200, 200]);
    let d; try { d = await api('zonen'); } catch (e) { return errBox(e, renderZones); }
    const cur = d.current; const b = cur.basis; const est = d.estimate; const det = est ? est.detail : null;
    const FN = { hfmax: 'HFmax', lthr: 'LTHR', tp: 'Schwellentempo', rest: 'Ruhepuls' };
    const fv = (k, v) => (v == null ? '–' : k === 'tp' ? pace(v) + ' /km' : v + ' bpm');
    const maxHr = cur.hr.length ? cur.hr[cur.hr.length - 1].to || 200 : 200; const minHr = cur.hr.length ? cur.hr[0].from : 100;
    const methods = (m) => Object.values(m || {}).map((x) => `<li>${esc(x.text)}: <b>${esc(String(x.value))}</b></li>`).join('');
    const runs = (arr) => (arr || []).map((x) => `<a class="pill sm" href="#/training/lauf/${x.id}">${esc(dtxt(x.day))} · ${x.v || x.hr || ''}</a>`).join(' ');
    const u = d.usage;
    const sh = d.share28 || { pct: null, target: ['', '', '', '', ''], target_note: '' };
    const ZP = [['Erholung, Einlaufen, Auslaufen', 'sehr leicht, Nasenatmung möglich'], ['Grundlagenausdauer, Fettstoffwechsel', 'locker, ganze Sätze sprechen'], ['Tempodauerlauf, gemischter Bereich', 'zügig, nur kurze Sätze'], ['Laktatschwelle anheben', 'hart, nur einzelne Wörter'], ['VO2max, kurze Intervalle', 'sehr hart, nicht sprechen']];
    $app.innerHTML = `${head('Lauf-Zonen', 'Training', '#/training/zonen', 'Aus deinen Läufen berechnet und vorsichtig angepasst. Die App ändert in Garmin nichts.')}
      ${d.pending ? `<section class="card an-pend"><div class="card-head"><div class="card-title">${ico('info')}Neue Schätzung</div></div>
        ${Object.entries(d.pending.fields).map(([k, p]) => `<div class="an-draft"><div class="grow"><b>${FN[k]}: ${fv(k, p.from)} → ${fv(k, p.to)}</b> <span class="small">(${p.pct > 0 ? '+' : ''}${nf(p.pct, 1)} %)</span><div class="small secondary">Nicht automatisch übernommen: ${esc(p.why)}.</div></div><button class="pill sm solid" type="button" data-acc="${k}">Übernehmen</button></div>`).join('')}</section>` : ''}
      <section class="card"><div class="card-head"><div class="card-title">${ico('gauge')}Basiswerte</div><span>${chip(cur.source)} ${conf(d.confidence)}</span></div>
        <div class="ktiles">${Object.keys(FN).map((k) => `<div class="ktile"><span class="eyebrow">${esc(FN[k])}${d.manual.includes(k) ? ' (von dir)' : ''}</span><div class="h-num">${b[k] == null ? '<span class="muted">keine Daten</span>' : (k === 'tp' ? pace(b[k]) + '<small>/km</small>' : b[k] + '<small>bpm</small>')}</div></div>`).join('')}</div></section>
      <section class="card"><div class="card-head"><div class="card-title">${ico('list')}Deine Zonen</div>${info('Zonentabelle', 'Puls und Tempo zuerst. Prozent bezogen auf deine Laktatschwelle (LTHR) und deine maximale Herzfrequenz (HFmax). Anteil: Laufzeit der letzten 28 Tage je Zone (' + (sh.runs || 0) + ' Läufe mit Puls). ' + sh.target_note)}</div>
        <div class="tbl-wrap" tabindex="0" role="region" aria-label="Deine Zonen"><table class="tbl16 ztbl"><thead><tr><th>Zone</th><th>Puls bpm</th><th>Tempo min/km</th><th>% LTHR · % HFmax</th><th>Anteil 28 T · Ziel</th><th>Zweck</th><th>Garmin</th><th>Gefühl</th></tr></thead><tbody>
        ${cur.hr.map((z, i) => { const pz = cur.pace[i]; const to = z.to || (b.hfmax || z.from); const pct = (base) => (base ? `${Math.round(z.from / base * 100)}–${Math.round(to / base * 100)}` : '–');
          return `<tr><td><b>Z${z.z}</b> ${esc(z.name)}</td><td class="num"><b>${esc(z.range)}</b></td><td class="num">${pz ? esc(pz.range) : '–'}</td><td class="num">${pct(b.lthr)} · ${pct(b.hfmax)}</td>
            <td class="num">${sh.pct ? `<b>${sh.pct[i]} %</b>` : '–'} · ${esc(sh.target[i])} %</td><td>${esc(ZP[i][0])}</td><td class="num">${d.garmin.have ? esc(String(d.garmin.rows[i].garmin)) : 'nicht geliefert'}</td><td>${esc(ZP[i][1])}</td></tr>`; }).join('')}</tbody></table></div>
        <p class="small muted">Tempo steigungsbereinigt. Garmin-Zonen nur, wenn du sie unten eingetragen hast.</p></section>
      <section class="card"><div class="card-head"><div class="card-title">${ico('heart')}Pulszonen grafisch</div><span>${chip(cur.source)} ${conf(d.confidence)}</span></div>
        <div class="an-zones">${cur.hr.map((z) => `<div class="an-zrow"><span class="an-zl"><i class="zdot z${z.z}"></i>Z${z.z} ${esc(z.name)}</span><span class="an-zb"><span class="z${z.z}" style="margin-left:${((z.from - minHr) / Math.max(1, maxHr - minHr) * 100).toFixed(1)}%;width:${(((z.to || maxHr) - z.from + 1) / Math.max(1, maxHr - minHr) * 100).toFixed(1)}%"></span></span><b class="num">${esc(z.range)}</b></div>`).join('')}</div>
        ${cur.pace.length ? `<p class="small secondary" style="margin-top:12px">Tempozonen (min/km, steigungsbereinigt)</p>${tableHtml(['Zone', 'Tempo'], cur.pace.map((z) => [`<i class="zdot z${z.z}"></i>Z${z.z} ${esc(z.name)}`, esc(z.range)]))}` : '<p class="small muted">Tempozonen: Schwellentempo fehlt noch.</p>'}
        <p class="small muted">Modell: ${cur.model === 'karvonen' ? 'Herzfrequenzreserve (Karvonen)' : cur.model === 'lthr' ? 'Prozent der Laktatschwelle (LTHR)' : 'Prozent der HFmax (LTHR fehlt noch)'} · aus ${d.runs} Läufen der letzten 90 Tage</p></section>
      ${D.ui.secHead('Änderungsprotokoll')}
      <section class="card">${d.log.length ? d.log.slice(0, 30).map((l) => `<div class="an-log"><p class="small"><b>${esc(l.at)}</b> · ${esc(l.kind)}${(l.changes || []).length ? ': ' + l.changes.map((c) => `${esc(FN[c.field] || c.field)} ${fv(c.field, c.from)} → ${fv(c.field, c.to)}`).join(', ') : ''}</p>${(l.zones || []).map((z) => `<p class="small secondary" style="margin:0">${esc(z)}</p>`).join('')}<p class="small muted" style="margin:0">${esc(l.reason || '')}</p></div>`).join('') : '<p class="small secondary">Noch keine Änderungen.</p>'}</section>
      ${D.ui.secHead('Belege und neue Schätzung')}
      <section class="card">${tableHtml(['Wert', 'Gilt', 'Neue Schätzung', ''], Object.keys(FN).map((k) => [esc(FN[k]) + (d.manual.includes(k) ? ' <small>(von dir)</small>' : ''), `<b>${fv(k, b[k])}</b>`, est ? fv(k, est.basis[k]) : '–', det && det[k] ? info(FN[k], (det[k].how || '') + (det[k].note ? '\n\n' + det[k].note : '') + (det[k].method ? '\n\nMethode: ' + det[k].method : '')) : '']))}
        ${det ? `<details class="an-det"><summary>Belege</summary>
          <p class="small"><b>HFmax</b>: ${esc(det.hfmax.method)}${det.hfmax.measured && det.hfmax.measured !== det.hfmax.value ? ' (gemessen ' + det.hfmax.measured + ')' : ''}. Altersgrenzen: ${det.hfmax.age.tanaka} (Tanaka), ${det.hfmax.age.fox} (220 minus Alter).</p><p>${runs(det.hfmax.from)}</p>${det.hfmax.note ? `<p class="small lv-warn">${esc(det.hfmax.note)}</p>` : ''}
          <p class="small"><b>LTHR</b></p><ul class="small">${methods(det.lthr.methods) || '<li>' + esc(det.lthr.how) + '</li>'}</ul><p>${(det.lthr.from || []).map((x) => `<a class="pill sm" href="#/training/lauf/${x.id}">${esc(dtxt(x.day))} · 20 min Ø ${x.hr}</a>`).join(' ')}</p>
          ${det.lthr.knee ? scatter(det.lthr.knee.points.map((p) => [p[1], p[0]]), 'Puls', 'Tempo (s/km)') + '<p class="small muted">Jeder Punkt eine Minute aus deinen Läufen. Knick bei ' + det.lthr.knee.hr + ' bpm.</p>' : ''}
          <p class="small"><b>Schwellentempo</b></p><ul class="small">${methods(det.tp.methods) || '<li>' + esc(det.tp.how) + '</li>'}</ul>
          ${det.tp.cs ? `<p class="small muted">Kritische Geschwindigkeit ${pace(1000 / det.tp.cs.cs)} /km, D′ ${det.tp.cs.d_prime} m.</p>` : ''}</details>` : ''}
        ${(d.history || []).length > 1 ? `<div id="anZHist"></div>` : ''}</section>
      ${D.ui.secHead('Eigene Werte und Zurücksetzen')}
      <section class="card"><form id="anZForm" class="an-form">
        <label>Modell <select name="model"><option value="lthr" ${d.model === 'lthr' ? 'selected' : ''}>Prozent der Laktatschwelle (Standard)</option><option value="karvonen" ${d.model === 'karvonen' ? 'selected' : ''}>Herzfrequenzreserve (Karvonen)</option></select></label>
        <div class="an-grid"><label>HFmax <input name="hfmax" inputmode="numeric" placeholder="${b.hfmax || ''}"></label><label>LTHR <input name="lthr" inputmode="numeric" placeholder="${b.lthr || ''}"></label>
        <label>Schwellentempo <input name="tp" placeholder="${b.tp ? pace(b.tp) : 'm:ss'}"></label><label>Ruhepuls <input name="rest" inputmode="numeric" placeholder="${b.rest || ''}"></label></div>
        <p class="small muted">Leere Felder bleiben automatisch. Eingetragene Werte ändert die App nicht mehr, bis du zurücksetzt.</p>
        <div class="row" style="gap:8px;flex-wrap:wrap"><button class="pill solid">Speichern</button><button class="pill" type="button" id="anZRecalc">Jetzt neu schätzen</button><button class="pill" type="button" id="anZReset">Zurücksetzen</button></div></form>
        <details class="an-det"><summary>Regeln</summary><ul class="small">${d.rules.map((x) => `<li>${esc(x)}</li>`).join('')}</ul></details></section>
      ${D.ui.secHead('Vergleich mit Garmin')}
      <section class="card"><p class="small secondary">${esc(d.garmin.text)}</p>
        ${d.garmin.have ? tableHtml(['Zone', 'Deine', 'Garmin', 'Abweichung'], d.garmin.rows.map((x) => ['Z' + x.z, x.mine, x.garmin, (x.diff > 0 ? '+' : '') + x.diff])) : ''}
        ${d.garmin_values.lthr ? `<p class="small">Garmin-Laktatschwelle: ${d.garmin_values.lthr} bpm${d.garmin_values.tp ? ', ' + pace(d.garmin_values.tp) + ' /km' : ''}</p>` : '<p class="small muted">Garmin-Laktatschwelle: nicht geliefert.</p>'}
        <form id="anGZ" class="an-form"><span class="small secondary">Untergrenzen der Garmin-Zonen in bpm</span><div class="an-gz">${[1, 2, 3, 4, 5].map((i) => `<input name="z${i}" inputmode="numeric" placeholder="Z${i}" aria-label="Garmin Zone ${i} Untergrenze" value="${d.garmin.have ? d.garmin.rows[i - 1].garmin : ''}">`).join('')}</div><button class="pill">Garmin-Zonen speichern</button></form></section>
      ${D.ui.secHead('Wie du trainierst')}
      <section class="card"><div class="card-head"><div class="card-title">${ico('chart')}Verteilung je Woche</div>${info('Verteilung', 'Zeit in deinen Pulszonen je Woche, Ziel ' + ((u.weeks[0] || {}).target || 80) + ' % locker (Zone 1 und 2).')}</div>
        ${u.weeks.length ? u.weeks.slice(-6).reverse().map((w) => `<p class="small" style="margin:8px 0 0"><b>${esc(String(w.key).replace(/^\d{4}-W0?/, 'KW '))}</b> ${w.pct ? `${w.pct.locker} % locker · ${w.pct.mittel} % mittel · ${w.pct.hart} % hart` : ''}</p>${w.zones_min ? zbar(w.zones_min.map((m) => m * 60)) : ''}<p class="small muted" style="margin:0">${esc(w.text)}</p>`).join('') : '<p class="small secondary">Noch keine Läufe mit Pulsverlauf.</p>'}</section>
      <section class="card"><div class="card-head"><div class="card-title">${ico('run')}Tempo in Zone 2</div>${info('Zone-2-Tempo', u.zone2_pace.how)}</div>
        ${u.zone2_pace.trend ? `<p class="small">Trend: <span class="${u.zone2_pace.trend.verdict === 'besser' ? 'lv-good' : u.zone2_pace.trend.verdict === 'schlechter' ? 'lv-warn' : ''}">${pace(u.zone2_pace.trend.from)} → ${pace(u.zone2_pace.trend.to)} /km (${esc(u.zone2_pace.trend.verdict)})</span></p>` : '<p class="small secondary">Zu wenige Läufe mit mindestens 3 Minuten in Zone 2.</p>'}<div id="anZ2"></div></section>
`;
    bindInfo();
    $app.querySelectorAll('[data-acc]').forEach((x) => x.addEventListener('click', async () => { try { await post('zonen_save', { op: 'accept', field: x.dataset.acc }); toast('Übernommen'); renderZones(); } catch (e) { toast(e.message); } }));
    document.getElementById('anZForm').addEventListener('submit', async (e) => {
      e.preventDefault(); const f = e.target; const values = {};
      ['hfmax', 'lthr', 'tp', 'rest'].forEach((k) => { if (f[k].value.trim()) values[k] = f[k].value.trim(); });
      try { await post('zonen_save', { op: 'manual', values: Object.assign(values, { model: f.model.value }) }); toast('Gespeichert'); renderZones(); } catch (ex) { toast(ex.message, 5000); }
    });
    document.getElementById('anZRecalc').onclick = async () => { try { await post('zonen_save', { op: 'recalc' }); toast('Neu geschätzt'); renderZones(); } catch (e) { toast(e.message); } };
    document.getElementById('anZReset').onclick = async () => { if (!(await D.confirmDlg('Zonen zurücksetzen?', 'Deine eingetragenen Werte werden gelöscht und die Zonen neu aus deinen Läufen geschätzt. Das Protokoll bleibt.', 'Zurücksetzen'))) return; try { await post('zonen_save', { op: 'reset' }); renderZones(); } catch (e) { toast(e.message); } };
    document.getElementById('anGZ').addEventListener('submit', async (e) => { e.preventDefault(); const f = e.target; try { await post('zonen_save', { op: 'garmin', from: [1, 2, 3, 4, 5].map((i) => Number(f['z' + i].value)) }); toast('Gespeichert'); renderZones(); } catch (ex) { toast(ex.message, 5000); } });
    const c = D.C();
    if ((d.history || []).length > 1) chart('anZHist', { labels: d.history.map((h) => h.month), sets: [{ label: 'HFmax', data: d.history.map((h) => h.hfmax), color: c.critical || '#ff5c6c' }, { label: 'LTHR', data: d.history.map((h) => h.lthr), color: c.s2 || '#ffb020' }], aria: 'Entwicklung von HFmax und LTHR' });
    if (u.zone2_pace.points.length) chart('anZ2', { labels: u.zone2_pace.points.map((x) => dtxt(x.day)), sets: [{ label: 'Tempo Zone 2', data: u.zone2_pace.points.map((x) => x.v), color: c.s1 || '#4cb6e8', fmt: (v) => pace(v) + ' /km' }], aria: 'Tempo in Zone 2', yTick: (v) => pace(v) });
  }

  // ================================================================== Kraft
  const kraftSeg = (v) => `<div class="seg16" role="tablist">${[['', 'Überblick'], ['uebungen', 'Übungen'], ['muskeln', 'Muskelgruppen'], ['rekorde', 'Rekorde']].map(([k, l]) => `<a role="tab" href="#/training/kraft${k ? '/' + k : ''}" aria-selected="${v === k}">${l}</a>`).join('')}</div>`;
  async function renderStrength(view = '') {
    $app.innerHTML = head('Kraft', 'Training', '#/training/kraft') + kraftSeg(view) + D.ui.skeleton([200, 260, 200]);
    let d; try { d = await api('kraft'); } catch (e) { return errBox(e, () => renderStrength(view)); }
    const V = (k) => view === k;
    const recs = d.exercises.flatMap((x) => (x.records || []).map((r) => ({ name: x.name, day: r.day, what: r.what }))).sort((a, b) => (a.day < b.day ? 1 : -1));
    const best = d.exercises.filter((x) => x.best_e1rm).sort((a, b) => b.best_e1rm - a.best_e1rm);
    const rep = d.report; const bal = d.balance;
    const heat = (m) => { const r = Math.min(1, m.sets / m.target_max); return `<div class="an-heat ${m.status === 'zu wenig' ? 'lo' : m.status === 'zu viel' ? 'hi' : m.status === 'knapp' ? 'mid' : 'ok'}" style="--h:${r.toFixed(2)}"><b>${esc(m.name)}</b><span class="num">${nf(m.sets, 1)}</span><span class="small">${esc(m.status)}${m.focus.length ? ' · ' + esc(m.focus.join(', ')) : ''}</span></div>`; };
    const muscleOpts = (sel) => d.muscles.map((m) => `<option value="${esc(m.key)}" ${sel.includes(m.key) ? 'selected' : ''}>${esc(m.name)}</option>`).join('');
    $app.innerHTML = `${head('Kraft', 'Training', '#/training/kraft', 'Aus deinen Lyfta-Sätzen. Harte Sätze je Muskel sind der wichtigste Wert für Muskelaufbau.')}${kraftSeg(view)}
      ${V('rekorde') && d.has_data ? `${D.ui.secHead('Bester geschätzter 1RM je Übung')}
      <section class="card"><div class="tbl-wrap" tabindex="0" role="region" aria-label="Beste 1RM"><table class="tbl16"><thead><tr><th>Übung</th><th>1RM</th><th>zuletzt</th></tr></thead><tbody>${best.map((x) => `<tr><td>${esc(x.name)}</td><td><b>${nf(x.best_e1rm, 1)}</b> kg</td><td>${esc(dtxt(x.last))}</td></tr>`).join('')}</tbody></table></div>
        <p class="small muted">Geschätzt aus Gewicht und Wiederholungen (Brzycki oder Epley), kein echter Maximalversuch.</p></section>
      ${D.ui.secHead('Rekorde (neueste zuerst)')}
      <section class="card">${recs.length ? recs.slice(0, 40).map((r) => `<div class="zrow"><span class="grow"><span class="t">${esc(r.name)}</span><br><span class="s">${esc(dtxt(r.day, { day: 'numeric', month: 'short', year: 'numeric' }))} · ${esc((r.what || []).join(', '))}</span></span></div>`).join('') : '<p class="secondary">Noch keine Rekorde.</p>'}</section>` : ''}
      ${!d.has_data ? empty('Noch keine Kraftdaten', 'Sobald Lyfta Trainings liefert, siehst du hier Sätze je Muskel, 1RM, Rekorde, Plateaus und Balance.') : ''}
      ${V('') && d.unknown.length ? `<section class="card an-pend"><div class="card-head"><div class="card-title">${ico('info')}Unbekannte Übungen (${d.unknown.length})</div></div>
        <p class="small secondary">Diese Übungen zählen erst, wenn du die Muskeln bestätigst. Der Vorschlag kommt aus den Angaben von Lyfta, geraten wird nichts.</p>
        ${d.unknown.map((u, i) => `<form class="an-map" data-map="${i}"><b>${esc(u.name)}</b> <span class="small muted">${u.sets} Sätze</span>
          <div class="an-grid"><label class="small">Hauptmuskeln <select name="primary" multiple size="4">${muscleOpts(u.suggest.primary || [])}</select></label><label class="small">Mitbeteiligt <select name="secondary" multiple size="4">${muscleOpts(u.suggest.secondary || [])}</select></label></div>
          <label class="small">Bewegung <select name="movement"><option value="">–</option>${Object.entries(d.movements).map(([k, v]) => `<option value="${k}" ${u.suggest.movement === k ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select></label>
          <button class="pill sm solid">Bestätigen</button></form>`).join('')}</section>` : ''}
      ${d.has_data && V('') ? `
      <section class="card"><div class="card-head"><div class="card-title">${ico('calendar')}Diese Woche</div></div><p>${esc(rep.text)}</p>
        ${rep.records.length ? `<p class="small"><b>Rekorde:</b> ${rep.records.map(esc).join(' · ')}</p>` : ''}
        <p class="small"><b>Nächste Woche:</b></p><ul class="small">${rep.next.map((x) => `<li>${esc(x)}</li>`).join('')}</ul></section>
      ${D.ui.secHead('Wochen')}
      <section class="card"><p class="small secondary" style="margin-top:0">Harte Sätze je Woche</p><div id="anKW"></div><p class="small secondary">Volumen (kg × Wiederholungen)</p><div id="anKV"></div><div class="row" style="justify-content:flex-end">${csvBtn('anKWCsv')}</div></section>
      <div class="row" style="gap:8px;flex-wrap:wrap"><a class="btn" href="#/training/kraft/muskeln">Muskelgruppen</a><a class="btn" href="#/training/kraft/rekorde">Rekorde</a><a class="btn ghost" href="#/training/kraft/uebungen">Übungen</a></div>` : ''}
      ${d.has_data && V('muskeln') ? `
      ${D.ui.secHead('Muskeln (harte Sätze diese Woche)')}
      <section class="card"><div class="an-heatgrid">${bal.muscles.map(heat).join('')}</div>
        <p class="small muted">${esc(bal.rule)} ${info('Harte Sätze', 'Ein Satz ist hart, wenn du höchstens 4 Wiederholungen vor dem Muskelversagen aufhörst (RIR aus Lyfta), oder, falls RIR fehlt, mit mindestens 60 % deines besten 1RM trainierst. Hauptmuskel zählt 1, mitbeteiligte Muskeln 0,5. Ziel: 8 bis 20 harte Sätze pro Muskel und Woche.')}</p></section>
      <section class="card"><div class="card-head"><div class="card-title">${ico('swap')}Balance</div></div>
        <p>Druck zu Zug: <b>${bal.push_pull != null ? nf(bal.push_pull, 2) : '–'}</b> (${nf(bal.push, 1)} zu ${nf(bal.pull, 1)} Sätze) · Oberkörper zu Beine: <b>${bal.upper_lower != null ? nf(bal.upper_lower, 2) : '–'}</b></p>
        ${bal.notes.map((n) => `<p class="small lv-warn">${esc(n)}</p>`).join('')}<p class="small muted">${esc(bal.left_right)}</p></section>
      ` : ''}
      ${d.has_data && V('') ? `
      ${D.ui.secHead('Übungen: Empfehlung und Plateau')}
      <section class="card xp-list">${d.exercises.slice(0, 40).map((x) => `<details class="an-ex"><summary><span class="grow"><b>${esc(x.name)}</b><br><span class="small secondary">${x.n} Einheiten · zuletzt ${esc(dtxt(x.last))}${x.best_e1rm ? ' · 1RM ≈ ' + nf(x.best_e1rm, 1) + ' kg' : ''}</span></span>${x.plateau.is ? chip('Plateau', 'warn') : ''}${x.records.length ? chip(x.records.length + ' PR', 'good') : ''}</summary>
          <p class="small"><b>${esc(x.advice.text)}</b></p><p class="small muted">Regel: ${esc(x.advice.rule)}</p><p class="small secondary">${esc(x.plateau.text)}</p>
          ${tableHtml(['Tag', 'Sätze', 'Top', '1RM', 'Volumen'], x.sessions.slice(-8).reverse().map((s) => [esc(dtxt(s.day)), s.sets + ' (' + s.hard + ' hart)', nf(s.top_weight, 1) + ' × ' + s.reps_at_top, s.e1rm ? nf(s.e1rm, 1) + ' <small>' + esc(s.method) + '</small>' : '–', nf(s.volume)]))}
          <p class="small muted">Muskeln: ${esc((x.map.primary || []).join(', ') || 'unbekannt')}${(x.map.secondary || []).length ? ' (mit: ' + esc(x.map.secondary.join(', ')) + ')' : ''} · ${esc(x.map.source)}</p></details>`).join('')}</section>
      <p class="small muted">${esc(d.formulas)}</p>` : ''}`;
    bindInfo();
    $app.querySelectorAll('[data-map]').forEach((f) => f.addEventListener('submit', async (e) => {
      e.preventDefault(); const u = d.unknown[Number(f.dataset.map)]; const sel = (n) => [...f[n].selectedOptions].map((o) => o.value);
      if (!sel('primary').length) return toast('Bitte mindestens einen Hauptmuskel wählen');
      try { await post('kraft_map', { name: u.name, primary: sel('primary'), secondary: sel('secondary'), movement: f.movement.value }); toast('Gespeichert, zählt jetzt mit'); renderStrength(view); } catch (ex) { toast(ex.message); }
    }));
    if (d.has_data && V('')) {
      const c = D.C();
      chart('anKW', { labels: d.weeks.map((w) => dtxt(w.from)), fullLabels: d.weeks.map((w) => 'Woche ab ' + dtxt(w.from, { day: 'numeric', month: 'long' })), sets: [{ label: 'Harte Sätze', data: d.weeks.map((w) => w.hard), color: c.s1 || '#4cb6e8', type: 'bar' }], aria: 'Harte Sätze je Woche' });
      chart('anKV', { labels: d.weeks.map((w) => dtxt(w.from)), fullLabels: d.weeks.map((w) => 'Woche ab ' + dtxt(w.from, { day: 'numeric', month: 'long' })), sets: [{ label: 'Volumen', data: d.weeks.map((w) => w.volume), color: c.s2 || '#ffb020', fmt: (v) => nf(v) + ' kg' }], aria: 'Volumen je Woche' });
      onCsv('anKWCsv', () => csv([['Woche ab', 'Einheiten', 'Sätze', 'harte Sätze', 'Volumen kg', 'Dichte kg/min'], ...d.weeks.map((w) => [w.from, w.sessions, w.sets, w.hard, w.volume, w.density])], 'kraft-wochen.csv'));
    }
  }

  // ================================================================== Strava (Einstellungen)
  async function renderStrava() {
    $app.innerHTML = topbar() + D.ui.skeleton([200, 300]);
    let s; try { s = await api('strava'); } catch (e) { return errBox(e, renderStrava); }
    $app.innerHTML = `${topbar()}<header class="page-h"><div class="eyebrow">Einstellungen</div><h1>Strava</h1><p>Deine Läufe von Strava, nur lesend. Derselbe Lauf aus Garmin und Strava wird zu einem zusammengeführt.</p></header>
      <section class="card"><div class="card-head"><div class="card-title">${ico('link')}Status</div>${chip(s.connected ? 'verbunden' : s.configured ? 'nicht verbunden' : 'nicht eingerichtet', s.connected ? 'good' : 'muted')}</div>
        ${s.connected ? `<p class="small">Verbunden seit ${esc(s.connected_at || '')}. ${s.activities} Aktivitäten gespeichert${s.oldest ? ', älteste ' + esc(dtxt(s.oldest, { day: 'numeric', month: 'short', year: 'numeric' })) : ''}. Verlauf ${s.history_done ? 'vollständig' : 'wird nachgeladen'}.</p>
          <p class="small muted">Letzter Abruf: ${esc(s.last_sync || 'noch nie')} · heute ${s.requests_today} Abrufe (Strava erlaubt 1000 am Tag)</p>${s.last_error ? `<p class="small lv-warn">${esc(s.last_error)}</p>` : ''}
          <div class="row" style="gap:8px;flex-wrap:wrap"><button class="pill" type="button" id="stSync">${ico('refresh', 'sm')}Jetzt abrufen</button><button class="pill" type="button" id="stOff">Trennen</button></div>`
        : s.configured ? `<a class="btn primary" href="strava-connect.php">Mit Strava verbinden</a><p class="small muted">Du wirst zu Strava weitergeleitet und bestätigst dort „Aktivitäten lesen“.</p>` : '<p class="small secondary">Erst die eigene Strava-App anlegen (Schritte unten), dann Client-ID und Client-Secret eintragen.</p>'}</section>
      ${D.ui.secHead('Einrichten')}
      <section class="card"><ol class="an-steps small">
        <li>Auf dem Computer <b>strava.com/settings/api</b> öffnen und mit deinem Strava-Konto anmelden.</li>
        <li>Eine App anlegen: Name z. B. „dirks3n privat“, Kategorie „Training“, Website: deine App-Adresse.</li>
        <li>Bei <b>Authorization Callback Domain</b> genau das eintragen: <code>${esc(s.callback_domain)}</code></li>
        <li>Ein Logo hochladen (Strava verlangt eins, irgendein Bild genügt).</li>
        <li>Danach zeigt Strava <b>Client ID</b> (nur Ziffern) und <b>Client Secret</b> (40 Zeichen, auf „Show“ tippen). Beides hier eintragen.</li>
        <li>„Mit Strava verbinden“ tippen und bei Strava bestätigen.</li></ol>
        <p class="small muted">Das Secret wird verschlüsselt auf dem Server gespeichert und nie wieder angezeigt. Dein Strava-Passwort bekommt die App nie.</p>
        ${s.from_config ? '<p class="small">Client-ID und Secret stehen in private/config.php.</p>' : `<form id="stForm" class="an-form"><div class="an-grid"><label>Client ID <input name="client_id" inputmode="numeric" autocomplete="off" value="${esc(s.client_id)}"></label>
          <label>Client Secret <input name="client_secret" type="password" autocomplete="off" placeholder="${s.secret_set ? 'gespeichert, leer lassen' : '40 Zeichen'}"></label></div><button class="pill solid">Speichern</button></form>`}</section>`;
    const f = document.getElementById('stForm');
    if (f) f.addEventListener('submit', async (e) => { e.preventDefault(); try { await post('strava_save', { op: 'app', client_id: f.client_id.value, client_secret: f.client_secret.value }); toast('Gespeichert'); renderStrava(); } catch (ex) { toast(ex.message, 5000); } });
    const sy = document.getElementById('stSync'); if (sy) sy.onclick = async () => { sy.classList.add('is-loading'); try { const r = await post('strava_save', { op: 'sync' }); toast(r.sync.message, 5000); renderStrava(); } catch (e) { toast(e.message); sy.classList.remove('is-loading'); } };
    const off = document.getElementById('stOff'); if (off) off.onclick = async () => { if (!(await D.confirmDlg('Strava trennen?', 'Die Verbindung wird gelöscht. Bereits gespeicherte Läufe bleiben.', 'Trennen'))) return; try { await post('strava_save', { op: 'disconnect' }); renderStrava(); } catch (e) { toast(e.message); } };
  }

  D.settingsPages = Object.assign(D.settingsPages || {}, { strava: renderStrava });
  D.analyse = { kraftSeg, renderReadiness, renderPatterns, renderRuns, renderRun, renderZones, renderStrength, partialHtml, suggestionHtml, bindDrafts };
})();
