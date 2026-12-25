/* dirks3n – Einstufungstest 90 min: Vorbereitung, Test (eine Aufgabe pro Bildschirm), Auswertung, Export */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, $tabbar, state, esc, fmt, toast, api, post, spin, ico, topbar, sheet, closeSheet, C, keepAwake, mmss } = D;
  const LS = 'd3-pt-queue';
  const POS = 'd3-pt-pos';
  const CONF = [['sicher', 'sicher'], ['eher', 'eher sicher'], ['geraten', 'geraten']];
  const ERR = { wissen: 'Wissenslücke', rechnen: 'Rechenfehler', verstaendnis: 'Falsch verstanden', zeit: 'Zeit', fluechtigkeit: 'Flüchtigkeit', taktik: 'Falsche Strategie' };

  // ------------------------------------------------------------------ Speichern mit Warteschlange (falls Netz weg)
  const queue = {
    load() { try { return JSON.parse(localStorage.getItem(LS) || '[]'); } catch (e) { return []; } },
    save(q) { try { localStorage.setItem(LS, JSON.stringify(q)); } catch (e) { /* egal */ } },
    push(item) { const q = this.load(); q.push({ ...item, ts: Date.now() }); this.save(q); },
  };
  let flushing = false;
  async function flush() {
    if (flushing) return;
    flushing = true;
    try {
      let q = queue.load();
      while (q.length) {
        const { ts, ...item } = q[0];
        try { await post('pt_answer', { ...item, age: ts ? Math.max(0, Math.round((Date.now() - ts) / 1000)) : 0 }); }
        catch (e) { if (/Netz|fetch|Failed|NetworkError|Fehler 5/i.test(e.message)) break; }   // Netz weg → später nochmal; fachliche Fehler verwerfen
        q.shift(); queue.save(q);
      }
      setNet(!q.length);
    } finally { flushing = false; }
  }
  function setNet(ok) { const el = document.getElementById('ptNet'); if (el) el.hidden = ok; }
  window.addEventListener('online', flush);

  // ------------------------------------------------------------------ Einstieg
  async function renderPT(args) {
    const sub = args[0] || '';
    if (sub === 'ergebnis') return renderResult(Number(args[1]));
    if (sub === 'aufgabe') return renderTask(args[1]);
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const d = await api('pt');
    if (!d.overview.available) { $app.innerHTML = topbar() + '<div class="card">Der Test wird gerade eingerichtet. Bitte die App einmal neu laden.</div>'; return; }
    if (d.state && d.state.status === 'laeuft') return runTest(d.state);
    if (d.state && d.state.status === 'bereit') return renderPrecheck(d.state);
    renderIntro(d.overview);
  }

  function rulesHtml() {
    return `<ul class="pt-rules">
      <li>${ico('timer', 'sm')}<span><b>Nicht pausierbar.</b> Jede Gruppe hat ihre eigene Zeit, danach startet sofort die nächste – wie im echten Test.</span></li>
      <li>${ico('check', 'sm')}<span><b>Immer eine Antwort geben.</b> Falsche Antworten kosten keine Punkte.</span></li>
      <li>${ico('gauge', 'sm')}<span><b>Sicherheit angeben</b> (sicher, eher sicher, geraten). So trennt die Auswertung Wissen von Glück.</span></li>
      <li>${ico('flag', 'sm')}<span>Aufgaben markieren und innerhalb der Gruppe zurückspringen ist erlaubt.</span></li>
      <li>${ico('refresh', 'sm')}<span>Alles wird sofort gespeichert. Stürzt die App ab, mach sie einfach wieder auf – die Zeit läuft auf dem Server weiter.</span></li>
    </ul>`;
  }

  function renderIntro(o) {
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <header class="header fade-in"><div><div class="eyebrow">TMSnat · Ausgangsniveau messen</div><h1>Einstufungstest</h1></div></header>
      <section class="card fade-in hero">
        <div class="mini-grid"><div><b>48</b><span>Aufgaben</span></div><div><b>90 min</b><span>reine Testzeit</span></div><div><b>5</b><span>Gruppen</span></div></div>
        <div class="group" style="margin-top:12px">${o.groups.map((g) => `<div class="cell"><span class="grow"><b>${esc(g.short)}</b> <span class="small muted">${esc(g.name)}</span></span><span class="num secondary">${g.tasks} · ${g.minutes} min</span></div>`).join('')}</div>
        ${o.done_id ? `<a class="btn block" href="#/einstufung/ergebnis/${o.done_id}" style="margin-top:14px">${ico('chart', 'sm')}Letztes Ergebnis ansehen (${o.done_pct} %)</a>` : ''}
        <button class="btn primary block" id="ptCreate" style="margin-top:10px">${ico('play', 'sm')}${o.done_id ? 'Neuen Durchgang vorbereiten' : 'Test vorbereiten'}</button>
        <p class="small muted" style="margin:10px 0 0">Textverständnis und Fakten lernen kommen später als eigener Zusatztest.</p>
      </section>
      <section class="card fade-in"><div class="card-title" style="margin-bottom:8px">${ico('info', 'sm')}So läuft es</div>${rulesHtml()}</section>
      <section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('book', 'sm')}Woher die Aufgaben kommen</div>
        <p class="small" style="margin:0">Alle Aufgaben wurden für dich im Stil des TMSnat erstellt (Label <b>NACHBAU</b>) – keine offiziellen Originalaufgaben. Schwierigkeit: etwa je ein Drittel leicht, mittel, schwer.
        Jede Lösung und jeder Lösungsweg ist vorab geprüft, die Auswertung braucht keine KI.</p>
        ${o.done_id ? '<p class="small" style="margin:8px 0 0;color:var(--warning)">Achtung: Ein zweiter Durchgang nutzt dieselben Aufgaben. Er misst dann nicht mehr dein Ausgangsniveau.</p>' : ''}</section>`;
    document.getElementById('ptCreate').onclick = async (e) => {
      const done = spin(e.currentTarget, 'Bereite vor …');
      try { const s = await post('pt_create'); renderPrecheck(s); } catch (ex) { toast(ex.message, 6000); done(); }
    };
  }

  // ------------------------------------------------------------------ Vorab: „Kenne ich schon?“
  function renderPrecheck(s) {
    const byGrp = {};
    s.precheck.forEach((t) => { (byGrp[t.grp] = byGrp[t.grp] || []).push(t); });
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <header class="header fade-in"><div><div class="eyebrow">Vor dem Start</div><h1>Kennst du eine Aufgabe?</h1></div></header>
      <section class="card fade-in"><p style="margin:0 0 6px">Hier stehen nur die <b>Themen</b> (nicht die Aufgaben). Hast du genau so eine Aufgabe schon geübt, tippe „kenne ich“ – sie wird durch eine Reserveaufgabe ersetzt.
        Im Zweifel nichts antippen.</p><p class="small muted" style="margin:0">Reserve übrig: ${Object.entries(s.reserve_left).map(([g, n]) => `${g.toUpperCase()} ${n}`).join(' · ') || 'keine'}</p></section>
      ${Object.entries(byGrp).map(([g, list]) => `<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${esc(g)}</div><ul class="list">
        ${list.map((t) => `<li><span class="grow">${esc(t.topic)}${t.subject ? `<div class="small muted">${esc(t.subject)}</div>` : ''}</span><button class="btn sm ghost" data-known="${t.id}">kenne ich</button></li>`).join('')}</ul></section>`).join('')}
      <section class="card fade-in hero"><div class="card-title" style="margin-bottom:8px">${ico('play', 'sm')}Bereit?</div>${rulesHtml()}
        <p class="small muted">Plane 90 Minuten ohne Störung ein, Handy auf „Nicht stören“, Papier und Stift bereit (kein Taschenrechner). Vor dem Start wird automatisch eine Datenbank-Sicherung angelegt.</p>
        <button class="btn primary block" id="ptStart">${ico('play', 'sm')}Test jetzt starten</button></section>`;
    $app.querySelectorAll('[data-known]').forEach((b) => b.addEventListener('click', async () => {
      if (!confirm('Diese Aufgabe gegen eine Reserveaufgabe tauschen?')) return;
      try { const n = await post('pt_known', { id: s.id, task_id: Number(b.dataset.known) }); toast('Ersetzt'); renderPrecheck(n); } catch (ex) { toast(ex.message, 6000); }
    }));
    document.getElementById('ptStart').onclick = async (e) => {
      if (!confirm('Test starten? Die Zeit läuft dann ohne Pause (90 Minuten).')) return;
      const done = spin(e.currentTarget, 'Sichere und starte …');
      try { const n = await post('pt_start', { id: s.id }); runTest(n); } catch (ex) { toast(ex.message, 6000); done(); }
    };
  }

  // ------------------------------------------------------------------ Test
  function runTest(initial) {
    let s = initial;
    let idx = 0;
    let shownAt = Date.now();
    let deadline = 0;
    let lastGroup = null;
    let ticker = null;
    let heartbeat = null;
    const local = {};   // task_id → {answer, confidence, flagged}

    $tabbar.hidden = true;
    keepAwake(true);
    const warn = (e) => { e.preventDefault(); e.returnValue = ''; };
    window.addEventListener('beforeunload', warn);
    const onVis = () => { if (!document.hidden && location.hash.startsWith('#/einstufung')) { flush(); refreshQuiet(); } };
    D.onLeave(() => { clearInterval(ticker); clearInterval(heartbeat); sendTime(); keepAwake(false); window.removeEventListener('beforeunload', warn); document.removeEventListener('visibilitychange', onVis); $tabbar.hidden = false; });
    // Router ignoriert Hash-Wechsel bei versteckter Tableiste – deshalb vorher einblenden
    const toResult = (id) => { clearInterval(ticker); clearInterval(heartbeat); window.removeEventListener('beforeunload', warn); $tabbar.hidden = false; location.hash = '#/einstufung/ergebnis/' + id; };

    const cur = () => (s.tasks || [])[idx];
    function takeTime() {
      const now = Date.now();
      const sec = Math.round((now - shownAt) / 1000);
      shownAt = now;
      return Math.min(sec, 900);
    }
    function save(extra) {
      const t = cur(); if (!t) return;
      const item = { id: s.id, task_id: t.id, add_seconds: takeTime(), ...extra };
      queue.push(item);
      flush();
    }
    function sendTime() { if (cur() && s.current !== null) save({}); }

    async function refresh() {
      try { s = await api('pt_state', { params: { id: s.id } }); } catch (e) { setNet(false); return; }
      setup();
    }

    function setup() {
      if (s.status === 'fertig') return toResult(s.id);
      if (s.current === null) return renderEnd();
      const g = s.groups[s.current];
      if (lastGroup !== s.current) {
        if (lastGroup !== null) toast(`Neue Gruppe: ${g.short} – ${g.minutes} min`, 4000);
        const first = lastGroup === null;
        lastGroup = s.current; idx = 0;
        if (first) { try { const m = JSON.parse(sessionStorage.getItem(POS) || 'null'); if (m && m.id === s.id && m.g === s.current) idx = Math.min(m.i, (s.tasks || []).length - 1); } catch (e) { /* egal */ } }
        (s.tasks || []).forEach((t) => { local[t.id] = { answer: t.answer?.answer ?? null, confidence: t.answer?.confidence ?? null, flagged: !!t.answer?.flagged }; });
      }
      deadline = Date.now() + g.remaining_sec * 1000;
      shownAt = Date.now();
      draw();
    }

    function draw() {
      const g = s.groups[s.current];
      const t = cur();
      const a = local[t.id] || {};
      const n = s.tasks.length;
      try { sessionStorage.setItem(POS, JSON.stringify({ id: s.id, g: s.current, i: idx })); } catch (e) { /* egal */ }
      $app.innerHTML = `
        <div class="pt-top">
          <div class="pt-top-row"><span class="pt-grp">${esc(g.short)} · Gruppe ${s.current + 1}/${s.groups.length}</span>
            <span class="pt-timer num" id="ptTimer">–</span><button class="iconbtn" id="ptLeave" aria-label="Test verlassen">${ico('x')}</button></div>
          <div class="pt-dots">${s.tasks.map((x, i) => { const la = local[x.id] || {}; return `<button class="pt-dot ${i === idx ? 'on' : ''} ${la.answer ? 'done' : ''} ${la.flagged ? 'flag' : ''}" data-go="${i}" aria-label="Aufgabe ${i + 1}">${i + 1}</button>`; }).join('')}</div>
          <div class="pt-net" id="ptNet" hidden>${ico('warn', 'sm')}Keine Verbindung – Antworten werden gespeichert, sobald das Netz wieder da ist.</div>
        </div>
        <article class="pt-task fade-in">
          <div class="pt-task-head"><b>Aufgabe ${idx + 1}</b><span class="muted"> von ${n}</span><span class="pt-label">${t.label === 'original' ? 'ORIGINAL' : 'NACHBAU'}</span></div>
          <div class="pt-stem">${t.stem}</div>
          <div class="pt-opts">${t.options.map((o, i) => { const L = 'ABCDE'[i]; return `<button class="pt-opt ${a.answer === L ? 'on' : ''}" data-ans="${L}"><b>${L}</b><span>${o}</span></button>`; }).join('')}</div>
          <div class="pt-conf"><span class="small muted">Wie sicher?</span><div class="segment">${CONF.map(([k, l]) => `<button data-conf="${k}" aria-pressed="${a.confidence === k}">${l}</button>`).join('')}</div></div>
          <div class="pt-tools">
            <button class="btn sm ghost ${a.flagged ? 'on' : ''}" id="ptFlag">${ico('flag', 'sm')}${a.flagged ? 'Markiert' : 'Markieren'}</button>
            ${(s.reserve_left[g.grp] || 0) > 0 ? '<button class="btn sm ghost" id="ptKnown">Kenne ich schon</button>' : ''}
          </div>
        </article>
        <div class="pt-nav">
          <button class="btn" id="ptPrev" ${idx === 0 ? 'disabled' : ''}>${ico('prev', 'sm')}Zurück</button>
          ${idx < n - 1 ? `<button class="btn primary" id="ptNext">Weiter${ico('next', 'sm')}</button>` : `<button class="btn primary" id="ptEnd">Gruppe abgeben</button>`}
        </div>`;
      document.getElementById('ptLeave').onclick = async () => {
        flush();
        // Kein toter Winkel: raus geht immer. Antworten sind gespeichert, die Testzeit läuft aber weiter (wie in der echten Prüfung).
        if (!(await D.confirmDlg('Test verlassen?', 'Deine Antworten sind gespeichert. Die Zeit läuft weiter – du kannst über Lernen jederzeit zurück in den Test.', 'Verlassen'))) return;
        $tabbar.hidden = false;
        location.hash = '#/lernen';
      };
      window.scrollTo(0, 0);
      tick();
      setNet(!queue.load().length);
      $app.querySelectorAll('[data-go]').forEach((b) => b.addEventListener('click', () => go(Number(b.dataset.go))));
      $app.querySelectorAll('[data-ans]').forEach((b) => b.addEventListener('click', () => {
        local[t.id].answer = b.dataset.ans;
        save({ answer: b.dataset.ans });
        $app.querySelectorAll('[data-ans]').forEach((x) => x.classList.toggle('on', x === b));
        const dot = $app.querySelector(`[data-go="${idx}"]`); if (dot) dot.classList.add('done');
      }));
      $app.querySelectorAll('[data-conf]').forEach((b) => b.addEventListener('click', () => {
        local[t.id].confidence = b.dataset.conf;
        save({ confidence: b.dataset.conf });
        $app.querySelectorAll('[data-conf]').forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
      }));
      document.getElementById('ptFlag').onclick = () => { local[t.id].flagged = !local[t.id].flagged; save({ flagged: local[t.id].flagged }); draw(); };
      const kn = document.getElementById('ptKnown');
      if (kn) kn.onclick = async () => {
        if (!confirm('Diese Aufgabe kennst du schon? Sie wird durch eine Reserveaufgabe ersetzt (die Zeit läuft weiter).')) return;
        sendTime();
        try { s = await post('pt_known', { id: s.id, task_id: t.id }); const nt = s.tasks[idx]; local[nt.id] = { answer: null, confidence: null, flagged: false }; setup(); toast('Ersetzt'); } catch (e) { toast(e.message, 6000); }
      };
      document.getElementById('ptPrev').onclick = () => go(idx - 1);
      const nx = document.getElementById('ptNext'); if (nx) nx.onclick = () => go(idx + 1);
      const en = document.getElementById('ptEnd'); if (en) en.onclick = endGroup;
    }

    function go(i) {
      const t = cur();
      const la = local[t.id] || {};
      if (la.answer && !la.confidence && i > idx) toast('Tipp: Sicherheit angeben – hilft der Auswertung', 2500);
      sendTime();
      idx = Math.max(0, Math.min(s.tasks.length - 1, i));
      draw();
    }

    async function endGroup() {
      const open = s.tasks.filter((x) => !(local[x.id] || {}).answer).length;
      const isLast = s.current === s.groups.length - 1;
      if (!confirm(open ? `${open} Aufgabe(n) ohne Antwort – falsche Antworten kosten nichts, also lieber raten! Trotzdem abgeben?` : `Gruppe ${s.groups[s.current].short} abgeben?${isLast ? '' : ' Die nächste Gruppe startet sofort.'}`)) return;
      sendTime();
      await flush();
      try { s = await post('pt_end_group', { id: s.id }); } catch (e) { toast(e.message, 5000); return; }
      setup();
    }

    function tick() {
      const el = document.getElementById('ptTimer');
      if (!el) return;
      const rest = Math.max(0, Math.round((deadline - Date.now()) / 1000));
      el.textContent = mmss(rest);
      el.classList.toggle('low', rest <= 120);
      if (rest <= 0) { clearInterval(ticker); sendTime(); flush().then(refresh); }
    }

    async function renderEnd() {
      clearInterval(ticker);
      $app.innerHTML = `<section class="card fade-in hero" style="margin-top:30px"><div class="card-title" style="margin-bottom:8px">${ico('check', 'sm')}Alle Gruppen geschafft</div>
        <p style="margin:0 0 12px">Jetzt wird ausgewertet. Das dauert nur einen Moment.</p><button class="btn primary block" id="ptFin">Auswerten</button>
        <div class="pt-net" id="ptNet" hidden>${ico('warn', 'sm')}Noch nicht alle Antworten gesendet – bitte Verbindung prüfen.</div></section>`;
      const fin = async () => {
        await flush();
        if (queue.load().length) { setNet(false); return; }
        try { const r = await post('pt_finish', { id: s.id }); toResult(r.id); }
        catch (e) { toast(e.message, 6000); }
      };
      document.getElementById('ptFin').onclick = fin;
      fin();
    }

    ticker = setInterval(tick, 500);
    heartbeat = setInterval(() => { if (cur() && s.current !== null) { sendTime(); refreshQuiet(); } }, 20000);
    async function refreshQuiet() {   // Server-Uhr abgleichen, Gruppenwechsel erkennen
      try {
        const n = await api('pt_state', { params: { id: s.id } });
        if (n.current !== s.current || n.status !== s.status) { s = n; setup(); return; }
        deadline = Date.now() + n.groups[n.current].remaining_sec * 1000;
      } catch (e) { setNet(false); }
    }
    document.addEventListener('visibilitychange', onVis);
    flush();
    setup();
  }

  // ------------------------------------------------------------------ Auswertung
  const AMPEL = { auf_kurs: ['auf Kurs', 'good', 'check'], gefaehrdet: ['gefährdet', 'warning', 'warn'], ausser_kurs: ['außer Kurs', 'critical', 'warn'], kein_ziel: ['kein Ziel', 'none', 'target'] };

  async function renderResult(id) {
    $tabbar.hidden = false;
    $app.innerHTML = topbar() + '<div class="skeleton"></div><div class="skeleton"></div>';
    const r = await api('pt_result', { params: { id } });
    const t = r.total; const p = r.projection; const f = r.forecast;
    const amp = AMPEL[f ? f.status : (p.target == null ? 'kein_ziel' : (p.low >= p.target ? 'auf_kurs' : (p.points >= p.target ? 'gefaehrdet' : 'ausser_kurs')))];
    const groups = Object.entries(r.per_group);
    const wrong = r.tasks.filter((x) => !x.ok).length;
    const guessedOk = r.tasks.filter((x) => x.ok && x.confidence === 'geraten').length;
    state.ptFilter = state.ptFilter || 'falsch';

    $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <header class="header fade-in"><div><div class="eyebrow">Einstufungstest · ${esc(D.dayLabel(r.finished_at.slice(0, 10), { day: 'numeric', month: 'long', year: 'numeric' }))}</div><h1>Dein Ergebnis</h1></div></header>

      <section class="card fade-in hero pt-hero">
        <div class="card-head"><div class="card-title">${ico('target', 'sm')}Gesamt</div><span class="status ${amp[1]}">${ico(amp[2], 'sm')}${amp[0]}</span></div>
        <div class="pt-big"><b class="num">${t.correct}</b><span>von ${t.n} richtig · ${t.pct} %</span></div>
        <div class="mini-grid" style="margin-top:10px">
          <div><b>${t.knowledge_pct} %</b><span>ohne Raten</span></div>
          <div><b>${t.k_low}–${t.k_high} %</b><span>Bereich</span></div>
          <div><b>${t.guessed}</b><span>geraten</span></div></div>
        <div class="pt-proj">
          <div class="small secondary">Hochgerechnet auf den TMSnat: <b>${p.points} von 156</b> (Bandbreite ${p.low}–${p.high})${p.target != null ? ` · dein Ziel: <b>${p.target}</b> (${p.target_pct} %)` : ''}</div>
          ${p.target != null ? `<div class="pt-scale"><i class="band" style="left:${p.low / 1.56}%;width:${(p.high - p.low) / 1.56}%"></i><i class="mid" style="left:${p.points / 1.56}%"></i><i class="goal" style="left:${p.target / 1.56}%"></i></div>
            <div class="small">${p.gap > 0 ? `Abstand zum Ziel: <b>${p.gap} Punkte</b>` : `Du liegst <b>${-p.gap} Punkte</b> über dem Ziel`}${f ? ` · Prognose für den Testtag mit deinem Lernplan: ${f.low}–${f.high}` : ''}</div>` : ''}
        </div>
        <p class="small muted" style="margin:10px 0 0">Ehrlich: Dieser Test ist ein Ausgangspunkt. Bei 6 Aufgaben pro Gruppe bedeutet eine Aufgabe schon 17 Prozentpunkte – die Messung wird mit jedem weiteren Test genauer.
          Textverständnis und Fakten lernen (${p.untested} Punkte) sind nicht getestet und mit deinem Schnitt angenommen.</p>
      </section>

      <section class="card fade-in"><div class="card-title" style="margin-bottom:8px">${ico('spark', 'sm')}Kurz zusammengefasst</div>
        ${r.summary.map((x) => `<p class="pt-sum">${esc(x)}</p>`).join('')}</section>

      <section class="card fade-in"><div class="card-head"><div class="card-title">${ico('chart', 'sm')}Gruppen im Überblick</div></div>
        <div class="chart-box tall"><canvas id="chRadar" role="img" aria-label="Netzdiagramm der Gruppen"></canvas></div>
        <div class="legend"><span><i style="background:var(--c-learn)"></i>richtig</span><span><i style="background:var(--c-stats)"></i>Wissen (ohne Raten)</span></div>
        <ul class="list" style="margin-top:6px">${groups.map(([k, g]) => `<li class="tap" data-filter-grp="${k}"><span class="grow"><b>${esc(g.short)}</b> <span class="small muted">${esc(g.name)}</span>
          <div class="small secondary">${g.correct}/${g.n} richtig · Wissen ${g.knowledge_pct} % · wahrscheinlich ${g.low}–${g.high} % <span class="muted">(${esc(g.precision)})</span></div>
          <div class="pbar"><i style="width:${g.pct}%"></i></div></span><b class="num">${g.pct} %</b></li>`).join('')}</ul></section>

      <section class="card fade-in"><div class="card-head"><div class="card-title">${ico('timer', 'sm')}Zeit: Soll und Ist</div></div>
        <div class="chart-box"><canvas id="chTime" role="img" aria-label="Zeit pro Aufgabe"></canvas></div>
        <div class="legend"><span><i style="background:var(--text-muted)"></i>Soll pro Aufgabe</span><span><i style="background:var(--c-learn)"></i>deine Zeit pro Aufgabe</span></div>
        ${groups.filter(([, g]) => g.end_reason === 'zeit').length ? `<p class="small" style="margin:8px 0 0">Zeit abgelaufen in: ${groups.filter(([, g]) => g.end_reason === 'zeit').map(([, g]) => esc(g.short)).join(', ')}</p>` : ''}</section>

      ${Object.keys(r.subjects).length ? `<section class="card fade-in"><div class="card-title" style="margin-bottom:8px">${ico('book', 'sm')}Naturwissenschaften nach Fach</div>
        ${Object.values(r.subjects).map((x) => `<div class="ov-goal"><div class="ov-goal-top"><span>${esc(x.name)}</span><b class="num">${x.correct} / ${x.n}</b></div><div class="pbar"><i style="width:${Math.round(x.correct / x.n * 100)}%"></i></div></div>`).join('')}
        <details class="table" style="margin-top:10px"><summary>Alle Themen</summary><ul class="list">${r.topics.map((x) => `<li><span class="grow">${esc(x.topic)}<div class="small muted">${esc(x.grp)}${x.subject ? ' · ' + esc(x.subject) : ''}</div></span>${x.ok ? `<span style="color:var(--good)">${ico('check', 'sm')}</span>` : `<span style="color:var(--critical)">${ico('x', 'sm')}</span>`}</li>`).join('')}</ul></details></section>` : ''}

      <section class="card fade-in"><div class="card-title" style="margin-bottom:8px">${ico('warn', 'sm')}Fehlertypen</div>
        <div id="errTypes"></div><p class="small muted" style="margin:6px 0 0">Vorschläge der App – unten bei jeder Aufgabe kannst du den Typ selbst festlegen.</p></section>

      <section class="card fade-in"><div class="card-head"><div class="card-title">${ico('list', 'sm')}Aufgaben durchgehen</div></div>
        <div class="segment" id="ptFilter">${[['falsch', `Falsch (${wrong})`], ['geraten', `Richtig geraten (${guessedOk})`], ['alle', 'Alle']].map(([k, l]) => `<button data-f="${k}" aria-pressed="${state.ptFilter === k}">${l}</button>`).join('')}</div>
        <div id="ptList"></div></section>

      <section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('link', 'sm')}Ergebnis exportieren</div>
        <p class="small" style="margin:0 0 10px">Für deinen Chat mit Claude: alle Zahlen, Zeiten, Fehlertypen, Fächer und Themen (keine Aufgabentexte, keine persönlichen Daten).</p>
        <button class="btn primary block" id="ptExport">${ico('link', 'sm')}Ergebnis kopieren</button>
        <button class="btn block" id="ptDownload" style="margin-top:8px">Als Datei speichern (JSON)</button></section>
      <p class="small muted" style="text-align:center">Falsche und geratene Aufgaben stehen jetzt im Fehler-Log und kommen dort zur Wiederholung.</p>`;

    // Diagramme
    const c = C();
    const labels = groups.map(([, g]) => g.short);
    const o = D.baseOptions();
    D.chart(document.getElementById('chRadar'), { type: 'radar', data: { labels, datasets: [
      { label: 'richtig', data: groups.map(([, g]) => g.pct), borderColor: c.learn, backgroundColor: D.alpha(c.learn, 0.18), pointBackgroundColor: c.learn, borderWidth: 2 },
      { label: 'Wissen', data: groups.map(([, g]) => g.knowledge_pct), borderColor: c.stats, backgroundColor: D.alpha(c.stats, 0.10), pointBackgroundColor: c.stats, borderWidth: 2, borderDash: [5, 4] }] },
      options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } },
        scales: { r: { min: 0, max: 100, ticks: { stepSize: 25, color: c.muted, backdropColor: 'transparent' }, grid: { color: c.grid }, angleLines: { color: c.grid }, pointLabels: { color: c.text, font: { size: 13, weight: '600' } } } } } });
    const ot = D.baseOptions();
    ot.plugins.tooltip.callbacks = { label: (ctx) => `${ctx.dataset.label}: ${ctx.parsed.y} s` };
    D.chart(document.getElementById('chTime'), { type: 'bar', data: { labels, datasets: [
      { label: 'Soll', data: groups.map(([, g]) => g.task_target_sec), backgroundColor: D.alpha(c.muted, 0.45), borderRadius: 4, maxBarThickness: 22 },
      { label: 'Ist', data: groups.map(([, g]) => g.avg_sec || 0), backgroundColor: groups.map(([, g]) => ((g.avg_sec || 0) > g.task_target_sec * 1.1 ? c.warning : c.learn)), borderRadius: 4, maxBarThickness: 22 }] }, options: ot });

    const drawErr = () => {
      const counts = {};
      r.tasks.filter((x) => !x.ok).forEach((x) => { const k = x.error_type || x.suggest; counts[k] = (counts[k] || 0) + 1; });
      const max = Math.max(1, ...Object.values(counts));
      document.getElementById('errTypes').innerHTML = Object.keys(counts).length ? Object.entries(counts).sort((a, b) => b[1] - a[1]).map(([k, n]) => `<div class="ov-goal"><div class="ov-goal-top"><span>${esc(r.error_type_names[k] || k)}</span><b class="num">${n}</b></div><div class="pbar"><i style="width:${n / max * 100}%"></i></div></div>`).join('') : '<p class="small" style="margin:0">Keine falschen Aufgaben.</p>';
    };
    drawErr();

    const drawList = (grpFilter) => {
      let list = r.tasks;
      if (state.ptFilter === 'falsch') list = list.filter((x) => !x.ok);
      if (state.ptFilter === 'geraten') list = list.filter((x) => x.ok && x.confidence === 'geraten');
      if (grpFilter) list = list.filter((x) => x.grp === grpFilter);
      document.getElementById('ptList').innerHTML = list.length ? list.map((x) => reviewItem(x, r)).join('') : '<p class="small muted" style="margin:10px 0 0">Keine Aufgaben in dieser Auswahl.</p>';
      document.querySelectorAll('[data-et]').forEach((b) => b.addEventListener('click', async () => {
        const [tid, type] = b.dataset.et.split(':');
        try {
          await post('pt_error_type', { id, task_id: Number(tid), type });
          const it = r.tasks.find((y) => y.task_id === Number(tid)); it.error_type = type;
          b.parentElement.querySelectorAll('[data-et]').forEach((y) => y.classList.toggle('on', y === b));
          drawErr();
        } catch (e) { toast(e.message, 5000); }
      }));
    };
    drawList(null);
    document.querySelectorAll('#ptFilter [data-f]').forEach((b) => b.addEventListener('click', () => {
      state.ptFilter = b.dataset.f;
      document.querySelectorAll('#ptFilter [data-f]').forEach((y) => y.setAttribute('aria-pressed', String(y === b)));
      drawList(null);
    }));
    document.querySelectorAll('[data-filter-grp]').forEach((el) => el.addEventListener('click', () => {
      state.ptFilter = 'alle';
      document.querySelectorAll('#ptFilter [data-f]').forEach((y) => y.setAttribute('aria-pressed', String(y.dataset.f === 'alle')));
      drawList(el.dataset.filterGrp);
      document.getElementById('ptList').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }));

    const getExport = async () => {
      const e = await api('pt_export', { params: { id } });
      return 'Mein Ergebnis im Einstufungstest (TMSnat-Vorbereitung). Bitte stimme meinen Lernplan darauf ab.\n\n' + JSON.stringify(e, null, 2);
    };
    // iPhone/Safari kopiert nur direkt im Klick – daher den Text vorher laden
    let exportText = null;
    getExport().then((t) => { exportText = t; }).catch(() => {});
    const showCopySheet = (text) => sheet(`<h2>Ergebnis</h2><p class="small">Kopieren ging nicht automatisch. Text markieren und kopieren:</p><textarea class="pt-export" readonly>${esc(text)}</textarea>`, (el) => { const ta = el.querySelector('textarea'); ta.focus(); ta.select(); });
    document.getElementById('ptExport').onclick = async (ev) => {
      let text = exportText;
      if (!text) {
        const done = spin(ev.currentTarget, 'Lade …');
        try { text = exportText = await getExport(); } catch (e) { toast(e.message, 5000); done(); return; }
        done();
      }
      (navigator.clipboard ? navigator.clipboard.writeText(text) : Promise.reject(new Error('kein Zugriff'))).then(() => toast('Kopiert – jetzt im Chat mit Claude einfügen')).catch(() => showCopySheet(text));
    };
    document.getElementById('ptDownload').onclick = async () => {
      try {
        const text = JSON.stringify(await api('pt_export', { params: { id } }), null, 2);
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([text], { type: 'application/json' }));
        a.download = `einstufung-${r.finished_at.slice(0, 10)}.json`;
        document.body.appendChild(a); a.click(); a.remove();
      } catch (e) { toast(e.message, 5000); }
    };
  }

  function reviewItem(x, r) {
    const t = x.task;
    const conf = { sicher: 'sicher', eher: 'eher sicher', geraten: 'geraten' }[x.confidence] || 'keine Angabe';
    const slow = x.seconds > x.target_sec * 1.5;
    return `<details class="pt-rev ${x.ok ? 'ok' : 'bad'}"><summary>
        <span class="pt-rev-ico">${x.ok ? ico('check', 'sm') : ico('x', 'sm')}</span>
        <span class="grow"><b>${esc(r.groups_meta[x.grp].short)} ${x.no}</b> · ${esc(t.topic)}<div class="small muted">${t.subject_name ? esc(t.subject_name) + ' · ' : ''}${['', 'leicht', 'mittel', 'schwer'][t.difficulty]} · ${conf} · ${x.seconds} s ${slow ? '<span style="color:var(--warning)">(Soll ' + x.target_sec + ' s)</span>' : ''}</div></span></summary>
      <div class="pt-stem">${t.stem}</div>
      <div class="pt-opts review">${t.options.map((o, i) => { const L = 'ABCDE'[i]; const cls = L === t.correct ? 'right' : (L === x.answer ? 'wrong' : ''); return `<div class="pt-opt ${cls}"><b>${L}</b><span>${o}</span>${L === t.correct ? '<em>richtig</em>' : (L === x.answer ? '<em>deine Antwort</em>' : '')}</div>`; }).join('')}</div>
      ${!x.answer ? '<p class="small" style="color:var(--warning)">Keine Antwort gegeben – raten hätte im Schnitt 20 % Trefferchance gebracht.</p>' : ''}
      <div class="pt-sol"><b>Lösungsweg</b><p>${t.solution}</p>
        ${x.answer && x.answer !== t.correct && t.wrong[x.answer] ? `<b>Warum ${x.answer} falsch ist</b><p>${t.wrong[x.answer]}</p>` : ''}</div>
      ${!x.ok ? `<div class="small muted" style="margin:10px 0 6px">Fehlertyp ${x.error_type ? '' : '(Vorschlag markiert)'}</div>
        <div class="chips">${Object.entries(ERR).map(([k, l]) => `<button class="chip ${(x.error_type || x.suggest) === k ? 'on' : ''}" data-et="${x.task_id}:${k}">${l}</button>`).join('')}</div>` : ''}
    </details>`;
  }

  // ------------------------------------------------------------------ Einzelne Aufgabe (aus dem Fehler-Log)
  async function renderTask(code) {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const t = await api('pt_task', { params: { code } });
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen/fehler">${ico('prev', 'sm')}Fehler-Log</a>
      <header class="header fade-in"><div><div class="eyebrow">${esc(t.code)} · ${esc(t.topic)}</div><h1 style="font-size:26px">Aufgabe wiederholen</h1></div></header>
      <article class="pt-task card fade-in"><div class="pt-stem">${t.stem}</div>
        <div class="pt-opts">${t.options.map((o, i) => `<button class="pt-opt" data-ans="${'ABCDE'[i]}"><b>${'ABCDE'[i]}</b><span>${o}</span></button>`).join('')}</div>
        <div id="tSol" hidden class="pt-sol"><b>Lösungsweg</b><p>${t.solution}</p></div></article>`;
    $app.querySelectorAll('[data-ans]').forEach((b) => b.addEventListener('click', () => {
      $app.querySelectorAll('[data-ans]').forEach((x) => { x.disabled = true; if (x.dataset.ans === t.correct) x.classList.add('right'); else if (x === b) x.classList.add('wrong'); });
      document.getElementById('tSol').hidden = false;
      toast(b.dataset.ans === t.correct ? 'Richtig' : 'Leider falsch – schau dir den Lösungsweg an', 3000);
    }));
  }

  D.register('einstufung', renderPT);
})();
