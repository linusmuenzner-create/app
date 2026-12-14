/* dirks3n – Lernen → Foto-Analyse (Update 10): Fotos nach einer Seite/Simulation, Qualitätsprüfung im Browser,
 * Auswertung mit Gemini (2 Stufen + feste Regeln), Prüfansicht neben dem Foto, Probemodus, Genauigkeitsbericht.
 */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, api, post, ico, topbar, toast, spin, subnav } = D;
  const MAX = 4;
  const STATUS = { neu: 'neu', wartet: 'wartet auf Gemini', pruefen: 'bitte prüfen', gespeichert: 'gespeichert', verworfen: 'abgeschlossen', fehler: 'nicht ausgewertet', abgelaufen: 'abgelaufen' };
  const confCls = (c) => (c >= 70 ? 'hi' : c >= 40 ? 'mid' : 'lo');
  const confTxt = (c) => (c >= 70 ? 'sicher' : c >= 40 ? 'unsicher' : 'sehr unsicher');

  // ------------------------------------------------------------------ Bildvorverarbeitung + Qualität (im Browser)
  function loadImage(file) {
    return new Promise((res, rej) => {
      const url = URL.createObjectURL(file);
      const im = new Image();
      im.onload = () => { URL.revokeObjectURL(url); res(im); };
      im.onerror = () => { URL.revokeObjectURL(url); rej(new Error('Foto lässt sich nicht öffnen')); };
      im.src = url;
    });
  }

  /** Graustufen + Kennzahlen: Helligkeit, Kontrast (Schrift vs. Papier), Schärfe, Schräglage */
  function measure(canvas) {
    const w = 400; const h = Math.max(1, Math.round(canvas.height * w / canvas.width));
    const c = document.createElement('canvas'); c.width = w; c.height = h;
    const x = c.getContext('2d'); x.drawImage(canvas, 0, 0, w, h);
    const d = x.getImageData(0, 0, w, h).data;
    const g = new Float32Array(w * h); const hist = new Array(256).fill(0); let sum = 0;
    for (let i = 0; i < w * h; i++) { const v = 0.299 * d[i * 4] + 0.587 * d[i * 4 + 1] + 0.114 * d[i * 4 + 2]; g[i] = v; sum += v; hist[v | 0]++; }
    const pct = (p) => { let a = 0; for (let v = 0; v < 256; v++) { a += hist[v]; if (a >= p * w * h) return v; } return 255; };
    let lm = 0; let ln = 0; const lap = [];
    const ang = new Array(180).fill(0);
    for (let yy = 1; yy < h - 1; yy++) for (let xx = 1; xx < w - 1; xx++) {
      const i = yy * w + xx;
      const l = 4 * g[i] - g[i - 1] - g[i + 1] - g[i - w] - g[i + w]; lap.push(l); lm += l; ln++;
      const gx = g[i + 1 - w] + 2 * g[i + 1] + g[i + 1 + w] - g[i - 1 - w] - 2 * g[i - 1] - g[i - 1 + w];
      const gy = g[i - 1 + w] + 2 * g[i + w] + g[i + 1 + w] - g[i - 1 - w] - 2 * g[i - w] - g[i + 1 - w];
      const mag = Math.hypot(gx, gy);
      if (mag > 120) { let a = Math.round(Math.atan2(gy, gx) * 180 / Math.PI); a = ((a % 180) + 180) % 180; ang[a] += mag; }
    }
    lm /= Math.max(1, ln); let lv = 0; for (const l of lap) lv += (l - lm) * (l - lm);
    // Schräglage: Kanten von Textzeilen haben eine Gradientenrichtung um 90°; Abweichung davon = Neigung
    let best = 90; let bv = -1; for (let a = 60; a <= 120; a++) { const v = ang[a - 1] + ang[a] + ang[a + 1]; if (v > bv) { bv = v; best = a; } }
    const q = { brightness: Math.round(sum / (w * h)), contrast: pct(0.98) - pct(0.002), sharpness: Math.round(lv / Math.max(1, ln) / 10 * 10) / 10, tilt: best - 90, px: [canvas.width, canvas.height], problems: [] };
    if (Math.min(canvas.width, canvas.height) < 700) q.problems.push('zu klein');
    if (q.brightness < 55) q.problems.push('zu dunkel');
    if (q.contrast < 70) q.problems.push(q.brightness > 248 ? 'überbelichtet' : 'zu wenig Kontrast');
    if (q.sharpness < 15) q.problems.push('unscharf');
    if (Math.abs(q.tilt) > 6) q.problems.push(`schief (etwa ${Math.abs(q.tilt)}°)`);
    return q;
  }

  /** Verkleinern (max. 1800 px), optional drehen und Kontrast verbessern; gibt JPEG ohne Metadaten zurück */
  function prepare(im, rot, enhance) {
    const s = Math.min(1, 1800 / Math.max(im.naturalWidth, im.naturalHeight));
    const w = Math.round(im.naturalWidth * s); const h = Math.round(im.naturalHeight * s);
    const c = document.createElement('canvas');
    const side = rot % 180 !== 0;
    c.width = side ? h : w; c.height = side ? w : h;
    const x = c.getContext('2d');
    x.translate(c.width / 2, c.height / 2); x.rotate(rot * Math.PI / 180); x.drawImage(im, -w / 2, -h / 2, w, h);
    if (enhance) {
      const id = x.getImageData(0, 0, c.width, c.height); const d = id.data;
      const hist = new Array(256).fill(0); const n = c.width * c.height;
      for (let i = 0; i < n; i++) hist[(0.299 * d[i * 4] + 0.587 * d[i * 4 + 1] + 0.114 * d[i * 4 + 2]) | 0]++;
      const pct = (p) => { let a = 0; for (let v = 0; v < 256; v++) { a += hist[v]; if (a >= p * n) return v; } return 255; };
      const lo = pct(0.01); const hi = Math.max(lo + 30, pct(0.95));
      for (let i = 0; i < n; i++) { const v = 0.299 * d[i * 4] + 0.587 * d[i * 4 + 1] + 0.114 * d[i * 4 + 2]; const o = Math.max(0, Math.min(255, (v - lo) * 255 / (hi - lo))); d[i * 4] = d[i * 4 + 1] = d[i * 4 + 2] = o; }
      x.putImageData(id, 0, 0);
    }
    return c;
  }

  // ------------------------------------------------------------------ Übersicht
  async function render(args) {
    if (args[1] === 'neu') return renderNew(Number(args[2]) || 0);
    if (args[1] && /^\d+$/.test(args[1])) return renderJob(Number(args[1]));
    $app.innerHTML = topbar() + subnav(D.LEARN_NAV, '') + '<div class="skeleton"></div>';
    const d = await api('photo_jobs');
    const g = d.gemini;
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">Gemini · heute ${g.requests_today} von ${g.daily_limit} Anfragen</div><h1>Foto-Analyse<span class="accent">.</span></h1></div></header>
      ${!g.configured ? `<div class="warn">${ico('warn', 'sm')}<span>Kein Gemini-Schlüssel in config.php. Die Foto-Analyse nutzt nur Gemini (kostenloser Tarif).</span></div>` : !g.available ? `<div class="warn">${ico('clock', 'sm')}<span>${esc(g.reason)}. Neue Fotos werden gespeichert und automatisch ausgewertet, sobald wieder Anfragen frei sind.</span></div>` : ''}
      <section class="card fade-in"><div class="card-title" style="margin-bottom:8px">${ico('camera', 'sm')}Neu auswerten</div>
        <p class="small secondary" style="margin:0 0 10px">Am besten direkt aus einer erledigten Lerneinheit („Foto auswerten“). Hier ohne Einheit – zum Beispiel im Probemodus, der nichts speichert.</p>
        <div class="row" style="gap:8px;flex-wrap:wrap"><a class="btn primary" href="#/lernen/foto/neu/0?probe=1">${ico('target', 'sm')}Probemodus</a><a class="btn ghost" href="#/lernen/foto/neu/0">${ico('camera', 'sm')}Ohne Einheit</a></div></section>
      ${d.jobs.length ? `<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('list', 'sm')}Letzte Auswertungen</div><ul class="list">${d.jobs.map((j) => `<li class="tap" data-href="#/lernen/foto/${j.id}"><span class="grow"><b>${esc(j.label)}</b>${j.trial ? ' <span class="tag">Probe</span>' : ''}<div class="small muted">${esc(j.created_at.slice(0, 16).replace('T', ' '))} · ${esc(STATUS[j.status] || j.status)}</div></span>${ico('next', 'sm chev')}</li>`).join('')}</ul></section>` : ''}
      ${reportCard(d.report)}
      <section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('info', 'sm')}Was die Foto-Analyse kann – und was nicht</div>
        <ul class="small kb-steps">
          <li>Sie liest gedruckte Seiten meist gut; Handschrift, Schatten, gewölbte Seiten und Formeln mit Indizes sind fehleranfälliger.</li>
          <li>Rechnungen, Einheiten und Reaktionsgleichungen werden zusätzlich mit festen Regeln geprüft – das findet Rechen- und Abschreibfehler, aber keine falschen Begriffe.</li>
          <li>Richtig oder falsch bei Simulationen entscheidet deine eingetragene Lösung, nicht die KI. Die KI liest nur die Kreuze und schätzt die Ursache.</li>
          <li>Die Sicherheit ist eine Schätzung. Auch „sicher“ kann falsch sein – darum prüfst du alles, bevor es gespeichert wird.</li>
          <li>Kostenloser Gemini-Tarif: pro Auswertung 2 Anfragen. Ist das Limit erreicht, wartet die Auswertung bis zum nächsten Tag. Kein Ersatz durch eine bezahlte KI.</li>
          <li>Fotos werden verkleinert, ohne Ortsdaten gespeichert, nur an Gemini geschickt und spätestens nach 24 Stunden gelöscht.</li></ul></section>`;
    $app.querySelectorAll('[data-href]').forEach((li) => li.addEventListener('click', () => { location.hash = li.dataset.href; }));
    const ev = document.getElementById('evalRun');
    if (ev) ev.onclick = async () => {
      if (!confirm('Die Testsammlung schickt 5 Testbilder (dazu 4 nur für die Qualitätsprüfung) an Gemini (etwa 10 Anfragen vom Tageslimit). Starten?')) return;
      const done = spin(ev, 'Läuft …');
      try { await post('photo_eval', {}); toast('Testsammlung fertig'); render(['foto']); } catch (e) { toast(e.message, 6000); done(); }
    };
  }

  function reportCard(r) {
    const row = (l, x) => `<li><span class="grow">${esc(l)}</span><span class="secondary num">${x ? `${x.pct} % <span class="muted">(${x.right}/${x.n})</span>` : '–'}</span></li>`;
    const ev = r.eval;
    return `<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('chart', 'sm')}Genauigkeit</div>
      <p class="small secondary" style="margin:0 0 8px">Aus deinen Bewertungen im Probemodus und deinen Meldungen. ${r.hint ? esc(r.hint) : ''}</p>
      ${r.total ? `<ul class="list">${row('Insgesamt richtig', r.total)}${Object.entries(r.by_conf).map(([k, v]) => row('Sicherheit ' + k, v)).join('')}
        ${Object.entries(r.by_check).map(([k, v]) => (v ? row(k, v) : '')).join('')}${Object.entries(r.by_rule).map(([k, v]) => (v ? row(k, v) : '')).join('')}</ul>` : ''}
      <div class="kb-prev"><b>Testsammlung</b> ${ev ? `vom ${esc(ev.at)}: ${ev.passed}/${ev.total} Prüfungen bestanden (${ev.pct} %)${ev.reading ? ` · Kreuze richtig gelesen ${ev.reading.right}/${ev.reading.n}` : ''}
        ${ev.endpoint_test ? '<div class="small" style="color:var(--warning)">Lief gegen einen Test-Nachbau von Gemini – misst die Abläufe, nicht die echte Lesequalität.</div>' : `<div class="small muted">Modelle: ${esc(ev.model)}</div>`}
        <details class="small" style="margin-top:6px"><summary>Einzelne Fälle</summary>${ev.cases.map((c) => `<div style="margin-top:6px"><b>${esc(c.title)}</b>${c.checks.map(([t, ok]) => `<div>${ok ? ico('check', 'sm ok') : ico('x', 'sm')} ${esc(t)}</div>`).join('')}</div>`).join('')}</details>`
        : '<span class="small muted">noch nicht ausgeführt</span>'}
        <p class="small muted" style="margin:6px 0">Erzeugte, saubere Testbilder mit bekannter Lösung. Echte Handyfotos sind schwerer – dafür ist der Probemodus da.</p>
        <button class="btn sm ghost" id="evalRun">${ico('play', 'sm')}Testsammlung ausführen</button></div></section>`;
  }

  // ------------------------------------------------------------------ Neue Auswertung
  async function renderNew(sessionId) {
    const probe = /probe=1/.test(location.hash);
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const [d, s] = await Promise.all([api('photo_jobs'), sessionId ? api('tms_session', { params: { id: sessionId } }).then((r) => r.session) : Promise.resolve(null)]);
    const nat = s ? !!d.books[s.book] : true;
    const pics = [];
    $app.innerHTML = `${topbar()}<a class="backlink" href="${s ? '#/lernen/einheit/' + s.id : '#/lernen/foto'}">${ico('prev', 'sm')}${s ? 'Einheit' : 'Foto-Analyse'}</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">${probe ? 'Probemodus – nichts wird gespeichert' : 'Foto-Analyse'}</div><h1 style="font-size:26px">${esc(s ? s.title : 'Fotos auswerten')}</h1></div></header>
      ${!d.consent ? `<section class="card"><p class="small" style="margin:0 0 8px">Lern-Fotos werden zur Auswertung an Google Gemini geschickt (verkleinert, ohne Ortsdaten) und danach gelöscht. Einmal zustimmen?</p><button class="btn primary block" id="fcons">Zustimmen</button></section>` : ''}
      <form id="ff" class="card">
        ${s ? '' : `<div class="segment" id="fmode"><button type="button" data-m="nat" aria-pressed="true">Buchseite (Nat)</button><button type="button" data-m="strategie" aria-pressed="false">Simulation</button></div>
          <select name="book" class="f-nat">${Object.entries(d.books).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('')}</select>
          <select name="subtest" class="f-str hidden">${Object.entries(d.subtests).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('')}</select>
          <input name="label" maxlength="200" placeholder="Was ist auf dem Foto? (z. B. Physik S. 40–42)">`}
        <div class="f-str"><label class="small secondary">Richtige Lösung aus dem Lösungsteil (z. B. „1B 2D 3C …“) – damit werden Fehler sicher erkannt</label>
          <textarea name="answer_key" rows="3" maxlength="2000" placeholder="1B 2D 3C 4C 5E"></textarea></div>
        <label class="btn block" style="margin:10px 0">${ico('camera', 'sm')}Fotos aufnehmen oder wählen (bis ${MAX})<input type="file" id="fpick" accept="image/*" multiple hidden></label>
        <div id="fprev" class="photo-grid"></div>
        <label class="row small" style="gap:8px;margin:8px 0"><input type="checkbox" name="enhance" checked> Kontrast verbessern (empfohlen bei Buchseiten)</label>
        <input name="hint" maxlength="300" placeholder="Hinweis (optional), z. B. „Aufgabe 4 habe ich geraten“">
        <button class="btn primary block" type="submit" style="margin-top:10px">${ico('spark', 'sm')}${probe ? 'Probe auswerten' : 'Auswerten'}</button>
        <p class="small muted" style="margin:8px 0 0">Dauert etwa 20–60 Sekunden. Gemini heute: ${d.gemini.requests_today} von ${d.gemini.daily_limit} Anfragen (eine Auswertung braucht 2).</p></form>`;
    let mode = nat ? 'nat' : 'strategie';
    const showMode = () => { $app.querySelectorAll('.f-nat').forEach((e) => e.classList.toggle('hidden', mode !== 'nat')); $app.querySelectorAll('.f-str').forEach((e) => e.classList.toggle('hidden', mode !== 'strategie')); };
    showMode();
    const seg = document.getElementById('fmode');
    if (seg) seg.querySelectorAll('button').forEach((b) => b.addEventListener('click', () => { mode = b.dataset.m; seg.querySelectorAll('button').forEach((x) => x.setAttribute('aria-pressed', String(x === b))); showMode(); }));
    const cons = document.getElementById('fcons');
    if (cons) cons.onclick = async () => { try { await post('ai_photo_consent', { purpose: 'study_photo', allowed: true }); cons.closest('section').remove(); toast('Zugestimmt'); } catch (e) { toast(e.message, 5000); } };
    const prev = document.getElementById('fprev');
    const draw = () => {
      prev.innerHTML = pics.map((p, i) => `<div class="ph ${p.q.problems.length ? 'bad' : ''}"><img src="${p.thumb}" alt="Foto ${i + 1}">
        <div class="small">${p.q.problems.length ? ico('warn', 'sm') + esc(p.q.problems.join(', ')) : ico('check', 'sm ok') + 'Qualität gut'}</div>
        <div class="row" style="gap:6px"><button type="button" class="btn sm ghost" data-rot="${i}">${ico('refresh', 'sm')}Drehen</button><button type="button" class="btn sm ghost" data-del="${i}">${ico('trash', 'sm')}</button></div></div>`).join('');
      prev.querySelectorAll('[data-rot]').forEach((b) => b.addEventListener('click', () => { const p = pics[+b.dataset.rot]; p.rot = (p.rot + 90) % 360; update(p); }));
      prev.querySelectorAll('[data-del]').forEach((b) => b.addEventListener('click', () => { pics.splice(+b.dataset.del, 1); draw(); }));
    };
    const update = (p) => { const c = prepare(p.im, p.rot, false); p.q = measure(c); p.thumb = c.toDataURL('image/jpeg', 0.5); draw(); };
    document.getElementById('fpick').addEventListener('change', async (e) => {
      for (const f of [...e.target.files].slice(0, MAX - pics.length)) {
        try { const im = await loadImage(f); const p = { im, rot: 0 }; pics.push(p); update(p); } catch (ex) { toast(ex.message, 4000); }
      }
      e.target.value = '';
    });
    document.getElementById('ff').addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!pics.length) { toast('Bitte zuerst ein Foto wählen'); return; }
      const f = e.target;
      const bad = pics.filter((p) => p.q.problems.length);
      let force = false;
      if (bad.length) {
        if (!confirm(`Bei ${bad.length} Foto${bad.length === 1 ? '' : 's'} ist die Qualität schlecht (${bad[0].q.problems.join(', ')}). Ein neues Foto ist besser. Trotzdem auswerten?`)) return;
        force = true;
      }
      const done = spin(f.querySelector('[type=submit]'), 'Wertet aus …');
      const images = pics.map((p) => ({ mime: 'image/jpeg', data: prepare(p.im, p.rot, f.enhance.checked).toDataURL('image/jpeg', 0.85).split(',')[1] }));
      const body = { images, trial: probe ? 1 : 0, force: force ? 1 : 0, hint: f.hint.value, answer_key: f.answer_key ? f.answer_key.value : '' };
      if (s) body.session_id = s.id; else Object.assign(body, { mode, book: f.book.value, subtest: f.subtest.value, label: f.label.value });
      try {
        const r = await post('photo_new', body);
        if (r.job.quality_problems) { toast('Qualität zu schlecht: ' + r.job.quality_problems.join('; '), 7000); done(); return; }
        location.hash = '#/lernen/foto/' + r.job.id;
      } catch (ex) { toast(ex.message, 7000); done(); }
    });
  }

  // ------------------------------------------------------------------ Prüfansicht
  async function renderJob(id) {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const { job: j } = await api('photo_job', { params: { id } });
    const res = j.result || { items: [] };
    const open = j.status === 'pruefen';
    const photos = j.images.length ? `<div class="photo-side">${j.images.map((im) => `<a href="api.php?a=photo_image&id=${j.id}&n=${im.n}" target="_blank" rel="noopener"><img loading="lazy" src="api.php?a=photo_image&id=${j.id}&n=${im.n}" alt="Foto ${im.n + 1}"></a>`).join('')}</div>`
      : `<p class="small muted">${j.images_deleted ? 'Die Fotos sind bereits gelöscht (Datenschutz).' : ''}</p>`;
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen/foto">${ico('prev', 'sm')}Foto-Analyse</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">${j.trial ? 'Probemodus · ' : ''}${esc(STATUS[j.status] || j.status)}${j.models.length ? ' · ' + esc(j.models.join(' + ')) : ''}</div><h1 style="font-size:24px">${esc(j.label)}</h1></div></header>
      ${j.note ? `<div class="warn">${ico('info', 'sm')}<span>${esc(j.note)}</span></div>` : ''}
      ${j.status === 'wartet' ? `<button class="btn block" id="jRetry">${ico('refresh', 'sm')}Jetzt erneut versuchen</button>` : ''}
      <div class="photo-review">${photos}<div class="photo-items">
        ${res.summary ? `<section class="card"><div class="card-title" style="margin-bottom:4px">Zusammenfassung</div><p class="small" style="margin:0">${esc(res.summary)}</p>${(res.unsure || []).length ? `<p class="small muted" style="margin:6px 0 0">Unsicher gelesen: ${res.unsure.map(esc).join('; ')}</p>` : ''}</section>` : ''}
        ${open && !j.trial ? `<p class="small secondary">Vorausgewählt ist, was ab ${j.preselect} % Sicherheit hat und keine Regel verletzt. Prüfe jeden Punkt am Foto und korrigiere, wenn nötig.</p>` : ''}
        ${j.trial && res.items.length ? '<p class="small secondary">Probemodus: Markiere jeden Punkt als richtig oder falsch. Daraus entsteht dein Genauigkeitsbericht. Gespeichert wird nichts.</p>' : ''}
        <form id="jf">${res.items.map((it) => itemCard(it, j, open)).join('')}
        ${open && !j.trial ? `<div class="row" style="gap:8px;margin-top:10px"><button class="btn primary grow" type="submit">${ico('check', 'sm')}Ausgewählte speichern</button><button class="btn ghost" type="button" id="jDisc">Verwerfen</button></div>` : ''}
        ${open && j.trial ? `<button class="btn primary block" type="button" id="jTrial" style="margin-top:10px">Probe beenden (Fotos löschen)</button>` : ''}</form></div></div>`;
    bindJob(j);
  }

  function itemCard(it, j, open) {
    const c = it.conf;
    const chk = it.check ? `<div class="small ${it.check.verdict === 'falsch' ? 'bad-t' : 'muted'}">Zweite Prüfung: ${esc(it.check.verdict)}${it.check.reason ? ' – ' + esc(it.check.reason) : ''}${it.check.fix ? ` <b>Korrektur: ${esc(it.check.fix)}</b>` : ''}</div>` : '<div class="small muted">Keine zweite Prüfung</div>';
    const rules = (it.rules || []).map((r) => `<div class="small ${r.ok === false ? 'bad-t' : ''}">${r.ok === true ? ico('check', 'sm ok') : r.ok === false ? ico('x', 'sm') : ico('info', 'sm')} ${esc(r.name)}: ${esc(r.text)}</div>`).join('');
    const fb = j.feedback[it.ref];
    const editable = open && !j.trial;
    const field = (name, val, rows = 2) => (editable ? `<textarea name="${it.ref}.${name}" rows="${rows}" maxlength="1000">${esc(val || '')}</textarea>` : `<div class="small">${esc(val || '')}</div>`);
    let body = '';
    if (it.kind === 'frage') {
      body = `<div class="small muted">Lernfrage (KI) · ${esc({ frei: 'Freitext', mc: 'Auswahl', rechnen: 'Rechnen' }[it.typ])}${it.seite ? ' · S. ' + esc(it.seite) : ''}</div>
        <label class="small secondary">Frage</label>${field('frage', it.frage)}
        ${it.optionen.length ? `<div class="small">${it.optionen.map((o) => `<div>${o === it.loesung ? ico('check', 'sm ok') : '–'} ${esc(o)}</div>`).join('')}</div>` : ''}
        <label class="small secondary">Lösung</label>${field('loesung', it.loesung, 1)}
        <label class="small secondary">Erklärung</label>${field('erklaerung', it.erklaerung)}`;
    } else if (it.kind === 'gleichung') {
      body = `<div class="small muted">Reaktionsgleichung → Karte</div><div class="formula">${esc(it.text)}</div>${it.beschreibung ? `<div class="small">${esc(it.beschreibung)}</div>` : ''}`;
    } else {
      const st = it.richtig === true ? 'richtig' : it.richtig === false ? 'falsch' : 'nicht erkannt';
      body = `<div class="row aufg-head" style="gap:8px;align-items:center;flex-wrap:wrap"><b>Aufgabe ${it.nr}</b><span class="tag ${it.richtig === false ? 'bad' : ''}">${st}</span><span class="small muted">angekreuzt ${esc(it.antwort_foto || '–')} · richtig ${esc(it.loesung || '?')}</span></div>
        ${it.richtig === false ? `<label class="small secondary">Ursache</label>${editable ? `<select name="${it.ref}.ursache">${Object.entries(j.causes).map(([k, v]) => `<option value="${k}" ${k === it.ursache ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select>` : `<div class="small">${esc(j.causes[it.ursache] || '')}</div>`}
          <label class="small secondary">Woran lag es?</label>${field('erklaerung', it.erklaerung)}
          ${it.uebung && it.uebung.frage ? `<div class="small muted" style="margin-top:6px">Übung (KI) – neue Aufgabe zum selben Fehler</div>${field('uebung_frage', it.uebung.frage)}${field('uebung_loesung', it.uebung.loesung, 1)}` : ''}` : (it.erklaerung && it.richtig === null ? `<div class="small">${esc(it.erklaerung)}</div>` : '')}`;
    }
    const formula = it.formel || it.ausdruck;
    const relevant = it.kind !== 'aufgabe' || it.richtig === false;
    return `<section class="card photo-item ${it.take || j.trial || !open ? '' : 'off'}" data-ref="${it.ref}"><div class="card-head">
        ${editable && relevant ? `<label class="row" style="gap:8px"><input type="checkbox" name="${it.ref}.take" ${it.take ? 'checked' : ''}> übernehmen</label>` : '<span></span>'}
        <span class="conf ${confCls(c)}" title="Sicherheit">${c} % · ${confTxt(c)}</span></div>
      ${body}
      ${formula && editable && relevant ? `<label class="row small formula-ok" style="gap:8px;margin-top:6px"><input type="checkbox" name="${it.ref}.formel_ok"> Formel am Foto geprüft: <span class="formula">${esc(it.formel || it.ausdruck)}${it.wert != null ? ' = ' + esc(String(it.wert)) + ' ' + esc(it.einheit || '') : ''}</span></label>` : (formula ? `<div class="formula small">${esc(it.formel || it.ausdruck)}</div>` : '')}
      <div class="checks">${chk}${rules}</div>
      ${relevant || j.trial ? `<div class="row" style="gap:6px;margin-top:8px">${j.trial ? `<button type="button" class="btn sm ${fb === 'richtig' ? 'primary' : 'ghost'}" data-fb="richtig">${ico('thumbup', 'sm')}richtig</button><button type="button" class="btn sm ${fb === 'falsch' ? 'primary' : 'ghost'}" data-fb="falsch">${ico('thumbdown', 'sm')}falsch</button>`
        : `<button type="button" class="btn sm ghost" data-fb="falsch">${ico('flag', 'sm')}${fb === 'falsch' ? 'Gemeldet' : 'Fehler melden'}</button>`}</div>` : ''}</section>`;
  }

  function bindJob(j) {
    const f = document.getElementById('jf');
    const retry = document.getElementById('jRetry');
    if (retry) retry.onclick = async () => { const done = spin(retry, 'Wertet aus …'); try { await post('photo_retry', { id: j.id }); renderJob(j.id); } catch (e) { toast(e.message, 6000); done(); } };
    $app.querySelectorAll('.photo-item [type=checkbox][name$=".take"]').forEach((cb) => cb.addEventListener('change', () => cb.closest('.photo-item').classList.toggle('off', !cb.checked)));
    $app.querySelectorAll('[data-fb]').forEach((b) => b.addEventListener('click', async () => {
      const ref = b.closest('[data-ref]').dataset.ref;
      let note = '';
      if (!j.trial) { note = prompt('Was ist falsch? (optional)') || ''; }
      try {
        const r = await post('photo_feedback', { id: j.id, ref, verdict: b.dataset.fb, note });
        if (j.trial) { b.parentElement.querySelectorAll('[data-fb]').forEach((x) => x.classList.toggle('primary', x === b)); b.parentElement.querySelectorAll('[data-fb]').forEach((x) => x.classList.toggle('ghost', x !== b)); }
        else { b.innerHTML = ico('flag', 'sm') + 'Gemeldet'; toast(r.flagged ? 'Gemeldet – die gespeicherte Frage ist gesperrt' : 'Gemeldet – danke'); }
      } catch (e) { toast(e.message, 5000); }
    }));
    const disc = document.getElementById('jDisc');
    if (disc) disc.onclick = async () => { if (!confirm('Auswertung verwerfen? Die Fotos werden gelöscht.')) return; await post('photo_discard', { id: j.id }); toast('Verworfen'); location.hash = '#/lernen/foto'; };
    const tr = document.getElementById('jTrial');
    if (tr) tr.onclick = async () => {
      const open = j.result.items.filter((it) => !j.feedback[it.ref]).length;
      if (open && !confirm(`${open} Punkte sind noch nicht bewertet. Trotzdem beenden?`)) return;
      await post('photo_trial_done', { id: j.id }); toast('Probe beendet, Fotos gelöscht'); location.hash = '#/lernen/foto';
    };
    if (f && j.status === 'pruefen' && !j.trial) f.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(f);
      const items = j.result.items.map((it) => {
        const g = (k) => fd.get(`${it.ref}.${k}`);
        return { ref: it.ref, take: !!g('take'), formel_ok: !!g('formel_ok'), frage: g('frage') ?? undefined, loesung: g('loesung') ?? undefined, erklaerung: g('erklaerung') ?? undefined,
          ursache: g('ursache') ?? undefined, uebung_frage: g('uebung_frage') ?? undefined, uebung_loesung: g('uebung_loesung') ?? undefined };
      });
      if (!items.some((x) => x.take)) { toast('Nichts ausgewählt – zum Beenden „Verwerfen“ tippen'); return; }
      const done = spin(f.querySelector('[type=submit]'), '');
      try {
        const r = await post('photo_save', { id: j.id, items });
        const s = r.saved;
        toast([s.fragen && `${s.fragen} Lernfragen`, s.karten && `${s.karten} Karten`, s.fehler && `${s.fehler} Fehler`, s.uebungen && `${s.uebungen} Übungen`].filter(Boolean).join(', ') + ' gespeichert', 5000);
        renderJob(j.id);
      } catch (ex) { toast(ex.message, 7000); done(); }
    });
  }

  D.learnPhoto = render;
})();
