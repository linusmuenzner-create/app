/* dirks3n – Bereich „Körper“ (Update 13, A4–A6): Bereitschaft mit Gründen, Schlaf, Belastung, Fitness-Alter, Datenqualität, Quellen.
 * Dazu die Einstellungs-Seiten #/einstellungen/garmin-import (FIT/CSV), #/einstellungen/kurzbefehl (Apple Health) und #/einstellungen/ki-gesundheit.
 * Alles Schätzungen, keine medizinische Beratung. Nichts wird erfunden: ohne Daten steht dort, was fehlt.
 */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, api, post, ico, topbar, toast, spin, sheet } = D;
  const hm = (m) => (m == null ? '–' : `${Math.floor(m / 60)} h ${String(Math.round(m % 60)).padStart(2, '0')}`);
  const LIGHT = { gruen: 'ok', gelb: 'warn', rot: 'bad', grau: 'off' };
  const SRC = { garmin: 'Garmin', google: 'Fitbit / Google', garmin_csv: 'CSV-Import', apple: 'Apple Health', '': 'Kurzbefehl' };
  const backTo = (href, label) => `<a class="backlink" href="${href}">${ico('prev', 'sm')}${esc(label)}</a>`;

  function ring(score) {
    const v = score == null ? 0 : score;
    const c = 2 * Math.PI * 42;
    return `<svg class="ring" viewBox="0 0 100 100" role="img" aria-label="Bereitschaft ${score == null ? 'unbekannt' : score}"><circle cx="50" cy="50" r="42" class="ring-bg"/>${score == null ? '' : `<circle cx="50" cy="50" r="42" class="ring-fg" stroke-dasharray="${(v / 100) * c} ${c}" transform="rotate(-90 50 50)"/>`}
      <text x="50" y="56" text-anchor="middle" class="ring-t">${score == null ? '–' : score}</text></svg>`;
  }

  async function renderBody() {
    $app.innerHTML = topbar() + '<div class="skeleton" style="height:220px"></div>';
    let d;
    try { d = await api('body'); } catch (e) { $app.innerHTML = topbar() + `<div class="card"><p>${esc(e.message)}</p></div>`; return; }
    const r = d.readiness; const fa = d.fitness_age; const ld = r.load || {}; const debt = r.sleep_debt || {};
    const vals = (k) => Object.values(d.trend[k] || {});
    const last = (k) => { const v = vals(k); return v.length ? v[v.length - 1] : null; };
    $app.innerHTML = `${topbar()}
      <header class="page-h"><div class="eyebrow">Körper</div><h1>Wie geht es dir heute?</h1><p>${esc(r.disclaimer || 'Schätzung aus deinen Daten, keine medizinische Beratung.')}</p></header>
      <div class="bento-wrap"><div class="bento cols-2">
        <section class="bcard b-w" data-area="body"><div class="lbl"><span class="ib">${ico('gauge')}</span>Bereitschaft</div>
          <div class="ready-row">${ring(r.score)}<div class="grow"><b class="ready-l">${esc(r.label)}</b>${r.recommendation ? `<p class="bsub">${esc(r.recommendation.text)}</p>` : `<p class="bsub">${esc(r.note || '')}</p>`}
            ${r.garmin != null ? `<p class="small muted">Garmin Training Readiness: ${Math.round(r.garmin)}</p>` : ''}</div></div>
          ${r.reasons.length ? `<ul class="why">${r.reasons.map((x) => `<li class="${x.good ? 'w-good' : 'w-bad'}">${ico(x.good ? 'check' : 'warn', 'sm')}<span>${esc(x.text)}</span></li>`).join('')}</ul>` : ''}</section>
        <section class="bcard" data-area="body"><div class="lbl"><span class="ib">${ico('bed')}</span>Schlaf</div>
          <div class="bignum"><span>${esc(hm(last('sleep_min')))}</span></div><p class="bsub">${esc(debt.text || '')}</p>${D.sparkline(vals('sleep_min'))}</section>
        <section class="bcard" data-area="body"><div class="lbl"><span class="ib">${ico('bolt')}</span>Belastung</div>
          ${ld.ramp != null ? `<div class="bignum"><span>${String(ld.ramp).replace('.', ',')}</span><small>Faktor</small></div><p class="bsub">Letzte 7 Tage im Vergleich zum 4-Wochen-Schnitt. 0,8 bis 1,3 gilt als gleichmäßig.</p>` : `<p class="bsub">Der Faktor kommt ab ${14} Tagen mit Daten.</p>`}${D.sparkline(vals('training_load'))}</section>
        <section class="bcard" data-area="body"><div class="lbl"><span class="ib">${ico('pulse')}</span>Normalwerte (28 Tage)</div>
          <dl class="kv">${[['hrv', 'HRV', 'ms'], ['resting_hr', 'Ruhepuls', ''], ['sleep_min', 'Schlaf', 'min'], ['steps', 'Schritte', '']].map(([k, l, u]) => { const b = r.baselines[k]; return `<dt>${l}</dt><dd>${b.value != null ? esc(String(Math.round(b.value))) + (u ? ' ' + u : '') : `<span class="muted small">${esc(b.note)}</span>`}</dd>`; }).join('')}</dl></section>
        <section class="bcard" data-area="body"><div class="lbl"><span class="ib">${ico('run')}</span>Fitness-Alter</div>
          ${fa.ready ? `<div class="bignum"><span>${fa.low === fa.high ? fa.low : fa.low + '–' + fa.high}</span> <small>Jahre</small></div><p class="bsub">Du bist ${fa.age}. ${esc(fa.text)}</p>
            <details class="ev-more"><summary>So gerechnet</summary><ul class="small">${fa.estimates.map((e) => `<li><b>${esc(e.method)}:</b> ${e.age ?? '–'} Jahre. ${esc(e.detail)}</li>`).join('')}</ul><p class="small muted">Quellen: docs/QUELLEN.md</p></details>` : `<p class="bsub">${esc(fa.text)}</p>`}</section>
        <section class="bcard" data-area="body"><div class="lbl"><span class="ib">${ico('brain')}</span>Lernen und Schlaf</div><p class="bsub">${esc(d.pattern.text)}</p></section>
        <section class="bcard b-full" data-area="body"><div class="lbl"><span class="ib">${ico('watch')}</span>Datenquellen</div>
          <p class="src-light"><i class="dot ${LIGHT[d.garmin.color] || 'off'}"></i>Garmin: ${esc(d.garmin.text)}</p>
          ${d.quality.sources.length ? `<ul class="list2">${d.quality.sources.map((s) => `<li><span class="grow">${esc(SRC[s.source] || s.source)}</span><span class="small muted">${s.n} Werte, zuletzt ${esc((s.last || '').slice(8, 10) + '.' + (s.last || '').slice(5, 7) + '. ' + (s.last || '').slice(11, 16))}</span></li>`).join('')}</ul>` : ''}
          ${d.quality.notes.length ? `<ul class="small secondary">${d.quality.notes.map((n) => `<li>${esc(n)}</li>`).join('')}</ul>` : '<p class="small secondary">In den letzten 14 Tagen keine Lücken.</p>'}
          <p class="small muted">Fehlende Tage zählen nie als 0, sie werden ausgelassen.</p>
          <div class="chips"><a class="pill" href="#/profil/garmin">Garmin</a><a class="pill" href="#/einstellungen/garmin-import">Datei-Import</a><a class="pill" href="#/einstellungen/kurzbefehl">Apple-Health-Kurzbefehl</a><a class="pill" href="#/einstellungen/ki-gesundheit">KI-Freigabe</a><a class="pill" href="#/statistik">Statistik</a></div></section>
      </div></div>`;
  }

  // ------------------------------------------------------------------ Datei-Import (FIT, CSV)
  async function renderImport() {
    $app.innerHTML = `${topbar()}${backTo('#/koerper', 'Körper')}
      <header class="page-h"><div class="eyebrow">Einstellungen · Garmin</div><h1>Dateien importieren</h1><p>Falls die Garmin-API etwas nicht liefert: Aktivitäten als FIT-Datei („Original exportieren“ in Garmin Connect) oder als CSV. Dieselbe Datei zweimal zu importieren schadet nicht.</p></header>
      <section class="card"><label class="btn primary block file-btn">${ico('upload', 'sm')}FIT- oder CSV-Dateien wählen<input type="file" id="hiF" accept=".fit,.csv,text/csv,application/octet-stream" multiple hidden></label>
        <div id="hiRes"></div></section>
      <section class="card"><div class="card-title">${ico('info', 'sm')}Was verstanden wird</div><ul class="small secondary">
        <li>FIT-Aktivität: Sportart, Start, Dauer, Distanz, Kalorien, Ø- und Max-Puls.</li>
        <li>CSV aus Garmin Connect (Aktivitäten): Aktivitätstyp, Datum, Zeit, Distanz, Kalorien, Ø Herzfrequenz – deutsch oder englisch, Komma oder Semikolon.</li>
        <li>Eigene Tages-CSV: Spalte „Datum“ plus z. B. Schritte, Ruhepuls, HRV, Schlaf_h oder Schlaf_min, Gewicht, VO2max, Fitnessalter. Leere Zellen bleiben leer (nicht 0).</li></ul></section>`;
    document.getElementById('hiF').addEventListener('change', async (e) => {
      const box = document.getElementById('hiRes');
      const files = [];
      for (const f of e.target.files) {
        if (f.size > 5 * 1024 * 1024) { toast(`${f.name}: zu groß (höchstens 5 MB)`, 5000); continue; }
        const buf = new Uint8Array(await f.arrayBuffer());
        let bin = ''; for (let i = 0; i < buf.length; i += 0x8000) bin += String.fromCharCode.apply(null, buf.subarray(i, i + 0x8000));
        files.push({ name: f.name, b64: btoa(bin) });
      }
      if (!files.length) return;
      box.innerHTML = '<div class="skeleton" style="height:60px"></div>';
      try {
        const r = await post('health_import', { files });
        box.innerHTML = r.results.map((x) => `<div class="imres ok"><b>${esc(x.name)}</b> <span class="small secondary">${esc(x.kind)}: ${x.workouts} Trainings, ${x.samples} Werte</span>${x.items && x.items.length ? `<ul class="small">${x.items.map((i) => `<li>${esc(i)}</li>`).join('')}</ul>` : ''}${x.errors && x.errors.length ? `<ul class="warns small">${x.errors.map((i) => `<li>${esc(i)}</li>`).join('')}</ul>` : ''}</div>`).join('')
          + r.errors.map((m) => `<div class="imres bad">${esc(m)}</div>`).join('');
      } catch (ex) { box.innerHTML = `<p class="warn">${esc(ex.message)}</p>`; }
      e.target.value = '';
    });
  }

  // ------------------------------------------------------------------ Kurzbefehl-Token (Apple Health)
  async function renderShortcut() {
    $app.innerHTML = topbar() + '<div class="skeleton" style="height:200px"></div>';
    const st = await api('ingest_token');
    const draw = (s, fresh) => {
      $app.innerHTML = `${topbar()}${backTo('#/koerper', 'Körper')}
        <header class="page-h"><div class="eyebrow">Einstellungen</div><h1>Apple-Health-Kurzbefehl</h1><p>Der Kurzbefehl auf dem iPhone schickt Schlaf, HRV, Ruhepuls und Schritte an deine App. Er meldet sich mit einem Token an. Gespeichert wird davon nur ein Fingerabdruck – das Token selbst siehst du genau einmal.</p></header>
        <section class="card">
          ${fresh ? `<div class="warn" style="margin-bottom:10px">${ico('lock', 'sm')}<span>Jetzt kopieren und in den Kurzbefehl einfügen. Später wird es nicht mehr angezeigt.</span></div><div class="tokbox mono" id="tok">${esc(fresh)}</div><button class="btn primary block" id="tokCopy">${ico('note', 'sm')}Token kopieren</button>` : ''}
          <dl class="kv"><dt>Token</dt><dd>${s.set ? esc(s.masked) + (s.at ? ` <span class="small muted">seit ${esc(s.at)}</span>` : '') : '<span class="muted">noch keins</span>'}</dd>
            <dt>Adresse</dt><dd class="mono small">${esc(s.url)}</dd><dt>Grenze</dt><dd>${s.rate} Aufrufe je Stunde</dd>${s.legacy ? '<dt>Altes Token</dt><dd class="small">aus config.php, funktioniert weiter</dd>' : ''}</dl>
          <div class="ev-acts"><button class="btn ${s.set ? '' : 'primary'}" id="tokNew">${ico('refresh', 'sm')}${s.set ? 'Neues Token (altes wird ungültig)' : 'Token erzeugen'}</button>${s.set ? `<button class="btn ghost" id="tokDel">${ico('trash', 'sm')}Löschen</button>` : ''}</div></section>
        <section class="card"><div class="card-title">${ico('phone', 'sm')}Im Kurzbefehl</div><ol class="small secondary"><li>Aktion „Inhalte von URL abrufen“: Adresse wie oben, Methode POST.</li><li>Header: <span class="mono">Authorization</span> = <span class="mono">Bearer</span> + Leerzeichen + Token.</li><li>Ausführliche Anleitung: docs/KURZBEFEHL.md.</li></ol></section>`;
      const c = document.getElementById('tokCopy'); if (c) c.onclick = () => D.copyText ? D.copyText(fresh) : navigator.clipboard.writeText(fresh);
      document.getElementById('tokNew').onclick = async () => {
        if (s.set && !(await D.confirmDlg('Neues Token erzeugen?', 'Das bisherige Token funktioniert danach nicht mehr. Du musst es im Kurzbefehl ersetzen.', 'Neu erzeugen'))) return;
        const r = await post('ingest_token', {}); draw(r, r.token);
      };
      const del = document.getElementById('tokDel'); if (del) del.onclick = async () => { if (await D.confirmDlg('Token löschen?', 'Der Kurzbefehl kann dann keine Daten mehr senden.', 'Löschen')) draw(await post('ingest_token', { delete: true })); };
    };
    draw(st, null);
  }

  // ------------------------------------------------------------------ KI-Freigabe
  async function renderAi() {
    $app.innerHTML = topbar() + '<div class="skeleton" style="height:200px"></div>';
    const draw = (s) => {
      $app.innerHTML = `${topbar()}${backTo('#/koerper', 'Körper')}
        <header class="page-h"><div class="eyebrow">Einstellungen · KI</div><h1>KI darf meine Gesundheitskennzahlen sehen</h1><p>Standard: aus. Dann bekommen Tagesentscheidung und Coach keine Schlaf-, HRV- oder Pulswerte. Die Bereitschaft wird trotzdem in der App berechnet (auf deinem Server, ohne KI).</p></header>
        <section class="card"><label class="toggle-row big"><input type="checkbox" id="aiOk" ${s.allowed ? 'checked' : ''}> <b>Gesundheitskennzahlen an die KI geben</b></label>
          <p class="small secondary">Wenn an: nur diese gerundeten Werte, ohne Namen, ohne Uhrzeiten, ohne Rohdaten:</p>
          <pre class="mono small aiprev">${esc(JSON.stringify(s.preview, null, 2))}</pre>
          <p class="small muted">Genau dieser Block geht an Gemini (kostenlose Stufe). Google kann Eingaben der kostenlosen Stufe zur Verbesserung nutzen.</p></section>`;
      document.getElementById('aiOk').addEventListener('change', async (e) => { try { draw(await post('body_ai', { allowed: e.target.checked })); toast(e.target.checked ? 'Freigegeben' : 'Nicht mehr freigegeben'); } catch (ex) { toast(ex.message); } });
    };
    draw(await api('body_ai'));
  }

  D.register('koerper', () => renderBody());
  D.register('einstellungen', (args) => {
    if (args[0] === 'garmin-import') return renderImport();
    if (args[0] === 'kurzbefehl') return renderShortcut();
    if (args[0] === 'ki-gesundheit') return renderAi();
    if (args[0] === 'garmin' && D.garminPage) return D.garminPage();
    location.replace('#/profil');
  });
})();
