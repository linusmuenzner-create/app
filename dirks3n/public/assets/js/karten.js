/* dirks3n – Karteikarten & Fragen (Phase 6/7): Modi Karteikarten, Lernen, Schreiben, Test, Zuordnen,
 * Karten/Fragen bearbeiten, Tests (Übung, Zwischentest, Wochen-Boss). Formeln mit KaTeX ($…$).
 */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, api, post, ico, topbar, toast, spin, sheet, closeSheet, subnav } = D;

  const MODES = [['karteikarten', 'Karteikarten', 'list', 'Umdrehen und wischen'], ['lernen', 'Lernen', 'spark', 'Passt sich an: erst Auswahl, dann selbst schreiben'],
    ['schreiben', 'Schreiben', 'edit', 'Antwort tippen, Tippfehler werden toleriert'], ['test', 'Test', 'target', 'Gemischter Test mit Ergebnis'], ['zuordnen', 'Zuordnen', 'timer', 'Paare finden auf Zeit']];
  const qs = () => new URLSearchParams((location.hash.split('?')[1]) || '');
  /** Filter aus der Adresse; „bio:2“ wird zu Buch + Kapitel */
  function filters() {
    const q = qs(); const f = {};
    ['book', 'chapter', 'due', 'difficult', 'wrong', 'flagged'].forEach((k) => { if (q.get(k)) f[k] = q.get(k); });
    if (f.chapter && f.chapter.includes(':')) { const [b, c] = f.chapter.split(':'); f.book = b; f.chapter = c; }
    return f;
  }
  const fkey = (f) => [f.book || 'alle', f.chapter || '', f.due ? 'f' : '', f.difficult ? 's' : ''].join('-');
  const toQs = (f) => { const p = new URLSearchParams(); Object.entries(f).forEach(([k, v]) => { if (v) p.set(k, v); }); const s = p.toString(); return s ? '?' + s : ''; };
  const shuffle = (a) => { a = a.slice(); for (let i = a.length - 1; i > 0; i--) { const j = Math.floor(Math.random() * (i + 1)); [a[i], a[j]] = [a[j], a[i]]; } return a; };
  const norm = (t) => String(t || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/ß/g, 'ss').replace(/[^a-z0-9]+/g, ' ').trim();
  function lev(a, b) {
    if (a === b) return 0; if (!a.length) return b.length; if (!b.length) return a.length;
    let prev = Array.from({ length: b.length + 1 }, (_, i) => i);
    for (let i = 1; i <= a.length; i++) { const cur = [i]; for (let j = 1; j <= b.length; j++) cur[j] = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1)); prev = cur; }
    return prev[b.length];
  }
  /** Tippfehler-tolerant: ≥ 80 % gleich = richtig */
  function similar(given, expected) {
    const a = norm(given); const b = norm(expected);
    if (!a) return { ok: false, score: 0 };
    if (a === b || (b.includes(a) && a.length >= 0.7 * b.length)) return { ok: true, score: 1 };
    const s = 1 - lev(a.slice(0, 200), b.slice(0, 200)) / Math.max(a.length, b.length);
    return { ok: s >= 0.8, score: s, typo: s >= 0.8 };
  }
  const answer = (type, id, correct, grade, mode, ms) => post('tms_answer', { type, id, correct, grade, mode, ms }).catch(() => {});
  const back = `<a class="backlink" href="#/lernen/karten">${ico('prev', 'sm')}Karten</a>`;

  async function learnCards(args) {
    const sub = args[0];
    if (sub === 'test') return renderQuiz(Number(args[1]));
    const mode = args[1] || '';
    if (sub === 'fragen' || mode === 'fragen') return renderQuestionList();
    if (mode === 'liste') return renderCardList();
    if (MODES.some((m) => m[0] === mode)) return renderMode(mode);
    return renderOverview();
  }
  D.learnCards = learnCards;

  // ------------------------------------------------------------------ Übersicht mit Filtern
  async function renderOverview() {
    $app.innerHTML = topbar() + subnav(D.LEARN_NAV, '#/lernen/karten') + '<div class="skeleton"></div>';
    const f = filters();
    const d = await api('tms_cards', { params: { ...f } });
    const c = d.counts;
    const books = [...new Set(d.chapters.map((x) => x.book))];
    const chs = d.chapters.filter((x) => !f.book || x.book === f.book);
    $app.innerHTML = `${topbar()}${subnav(D.LEARN_NAV, '#/lernen/karten')}
      <header class="header"><div><div class="eyebrow">${c.cards} Karten · ${c.questions} Fragen · ${c.due} fällig</div><h1>Karten<span class="accent">.</span></h1></div></header>
      <section class="card"><div class="row" style="gap:8px;flex-wrap:wrap">
        <label class="field" style="flex:1;min-width:120px"><span>Fach</span><select id="fb"><option value="">Alle</option>${books.map((b) => `<option value="${b}" ${f.book === b ? 'selected' : ''}>${esc(d.chapters.find((x) => x.book === b).key.split(':')[0] === b ? { bio: 'Biologie', chemie: 'Chemie', physik: 'Physik', mathe: 'Mathematik' }[b] : b)}</option>`).join('')}</select></label>
        <label class="field" style="flex:1.4;min-width:140px"><span>Kapitel</span><select id="fc"><option value="">Alle</option>${chs.map((x) => `<option value="${esc(x.chapter)}" ${f.chapter === x.chapter && f.book === x.book ? 'selected' : ''} data-b="${x.book}">${esc(x.book.slice(0, 3))} ${esc(x.chapter)} ${esc(x.title)}</option>`).join('')}</select></label></div>
        <div class="chips" style="margin-top:4px"><button class="chip ${f.due ? 'on' : ''}" id="fd">fällig heute</button><button class="chip ${f.difficult ? 'on' : ''}" id="fs">schwierig</button></div>
        <p class="small muted" style="margin:6px 0 0">${d.cards.length} Karten passen zum Filter.</p></section>
      <div class="badge-grid" style="grid-template-columns:1fr 1fr">${MODES.map(([k, l, i, t]) => `<a class="b" href="#/lernen/karten/${k}${toQs(f)}" style="color:inherit;text-align:left;padding:12px">${ico(i)}<b>${l}</b><span class="muted">${t}</span></a>`).join('')}
        <button class="b" id="qz" style="text-align:left;padding:12px;border:0;font:inherit;font-size:12px;color:inherit;cursor:pointer">${ico('flag')}<b>Fragen üben</b><span class="muted">20 Fragen aus deiner Datenbank</span></button></div>
      <div class="row" style="gap:8px;margin-top:12px;flex-wrap:wrap"><a class="btn ghost" href="#/lernen/karten/liste${toQs(f)}">${ico('edit', 'sm')}Karten bearbeiten</a><a class="btn ghost" href="#/lernen/karten/fragen${toQs(f)}">${ico('edit', 'sm')}Fragen bearbeiten</a>
        ${c.flagged ? `<a class="btn ghost" href="#/lernen/karten/liste?flagged=1">${ico('warn', 'sm')}Falsch generiert (${c.flagged})</a>` : ''}</div>
      ${!c.cards && !c.questions ? `<div class="empty" style="margin-top:14px">${ico('upload')}<b>Noch keine Karten</b>Nach jeder Lese-Einheit: „Analyse-Prompt kopieren“, in deinem Claude-Chat einfügen, Antwort zurück in die App – dann landen Fragen und Karten hier.</div>` : ''}`;
    const go = (nf) => { location.hash = '#/lernen/karten' + toQs(nf); };
    document.getElementById('fb').onchange = (e) => go({ ...f, book: e.target.value, chapter: '' });
    document.getElementById('fc').onchange = (e) => { const o = e.target.selectedOptions[0]; go({ ...f, book: o && o.dataset.b ? o.dataset.b : f.book, chapter: e.target.value }); };
    document.getElementById('fd').onclick = () => go({ ...f, due: f.due ? '' : '1' });
    document.getElementById('fs').onclick = () => go({ ...f, difficult: f.difficult ? '' : '1' });
    document.getElementById('qz').onclick = async (e) => { const done = spin(e.currentTarget, '');
      try { const q = await post('tms_quiz_start', { kind: 'uebung', n: 20, book: f.book || '', chapter: f.chapter || '', difficult: f.difficult || '' }); location.hash = '#/lernen/test/' + q.id; } catch (ex) { toast(ex.message, 7000); done(); } };
  }

  async function loadDeck(f, n = 30) {
    const d = await api('tms_cards', { params: { ...f } });
    let cards = d.cards;
    if (!f.due) cards = shuffle(cards);
    return cards.slice(0, n);
  }
  const emptyDeck = (f) => `${topbar()}${back}<div class="empty">${ico('check')}<b>${f.due ? 'Nichts fällig' : 'Keine Karten'}</b>${f.due ? 'Alle fälligen Karten sind erledigt. Stark!' : 'Für diesen Filter gibt es noch keine Karten.'}</div>`;
  const doneScreen = (title, text, f) => `${topbar()}${back}<div class="done-mark" style="margin-top:30px">${ico('check')}</div><h2 style="text-align:center">${esc(title)}</h2><p style="text-align:center" class="secondary">${text}</p>
    <a class="btn primary block" href="#/lernen/karten${toQs(f)}">Zurück zur Übersicht</a>`;

  function cardTools(c) {
    return `<div class="row" style="gap:6px;justify-content:center;margin-top:10px"><button class="btn sm ghost" data-t="diff">${ico('star', 'sm')}${c.difficult ? 'nicht mehr schwierig' : 'schwierig'}</button>
      <button class="btn sm ghost" data-t="flag">${ico('warn', 'sm')}falsch generiert</button><button class="btn sm ghost" data-t="edit">${ico('edit', 'sm')}</button></div>`;
  }
  function bindTools(el, c, onChange) {
    el.querySelectorAll('[data-t]').forEach((b) => b.addEventListener('click', async (e) => {
      e.stopPropagation();
      const t = b.dataset.t;
      if (t === 'diff') { c.difficult = c.difficult ? 0 : 1; await post('tms_card_save', { id: c.id, difficult: c.difficult }); toast(c.difficult ? 'Als schwierig markiert' : 'Markierung entfernt'); b.innerHTML = ico('star', 'sm') + (c.difficult ? 'nicht mehr schwierig' : 'schwierig'); }
      if (t === 'flag') { if (!confirm('Diese Karte als „falsch generiert“ melden? Sie wird ausgeblendet (nicht gelöscht) und du kannst sie später korrigieren.')) return; await post('tms_card_save', { id: c.id, flagged: 1 }); toast('Gemeldet und ausgeblendet'); onChange && onChange('flag'); }
      if (t === 'edit') editCard(c, () => onChange && onChange('edit'));
    }));
  }

  // ------------------------------------------------------------------ Modi
  async function renderMode(mode) {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const f = filters();
    if (mode === 'zuordnen') return renderMatch(f);
    const cards = await loadDeck(f, mode === 'test' ? 15 : 30);
    if (!cards.length) { $app.innerHTML = emptyDeck(f); return; }
    if (mode === 'karteikarten') return flipMode(cards, f);
    if (mode === 'schreiben') return writeMode(cards, f);
    if (mode === 'lernen') return adaptiveMode(cards, f);
    if (mode === 'test') return testMode(cards, f);
  }

  /** Karteikarten: antippen = umdrehen, wischen rechts = gewusst, links = nochmal */
  function flipMode(cards, f) {
    let i = 0; let right = 0; let t0 = Date.now();
    const show = () => {
      if (i >= cards.length) { $app.innerHTML = doneScreen('Stapel geschafft', `${right} von ${cards.length} gewusst.`, f); return; }
      const c = cards[i]; t0 = Date.now();
      $app.innerHTML = `${topbar()}${back}<div class="row" style="justify-content:space-between;margin:6px 2px"><span class="small secondary">${i + 1} / ${cards.length}</span><span class="small secondary">${esc(c.book_name)} ${esc(c.chapter)}</span></div>
        <div class="pbar"><i style="width:${i / cards.length * 100}%"></i></div>
        <div class="fc-wrap f-${esc(c.book)}"><div class="fc" id="fc"><div class="face"><small>${esc(c.art)}</small><div>${esc(c.vorne)}</div></div><div class="face back"><div>${esc(c.hinten)}</div></div></div></div>
        <p class="small muted" style="text-align:center;margin:0 0 8px">Antippen zum Umdrehen · nach rechts wischen = gewusst · nach links = nochmal</p>
        <div class="grade-row" id="gr" style="visibility:hidden"><button class="btn ghost" data-g="1">Nochmal</button><button class="btn ghost" data-g="3">Schwer</button><button class="btn ghost" data-g="4">Gut</button><button class="btn primary" data-g="5">Leicht</button></div>
        ${cardTools(c)}`;
      const fc = document.getElementById('fc'); D.math(fc);
      const gr = document.getElementById('gr');
      fc.addEventListener('click', () => { fc.classList.toggle('flip'); gr.style.visibility = 'visible'; });
      const rate = (g) => { answer('c', c.id, g >= 3, g, 'flip', Date.now() - t0); if (g >= 3) right++; else cards.push(c); i++; show(); };
      gr.querySelectorAll('[data-g]').forEach((b) => b.addEventListener('click', () => rate(Number(b.dataset.g))));
      let sx = null;
      fc.addEventListener('touchstart', (e) => { sx = e.touches[0].clientX; }, { passive: true });
      fc.addEventListener('touchend', (e) => { if (sx == null) return; const dx = e.changedTouches[0].clientX - sx; sx = null;
        if (Math.abs(dx) > 70) { fc.classList.add(dx > 0 ? 'swipe-r' : 'swipe-l'); setTimeout(() => rate(dx > 0 ? 4 : 1), 220); } });
      bindTools($app, c, (what) => { if (what === 'flag') { cards.splice(i, 1); show(); } else show(); });
    };
    show();
  }

  /** Schreiben: Antwort tippen, tolerant prüfen */
  function writeMode(cards, f) {
    let i = 0; let right = 0;
    const show = () => {
      if (i >= cards.length) { $app.innerHTML = doneScreen('Fertig', `${right} von ${cards.length} richtig geschrieben.`, f); return; }
      const c = cards[i]; const t0 = Date.now();
      $app.innerHTML = `${topbar()}${back}<div class="small secondary" style="margin:6px 2px">${i + 1} / ${cards.length} · ${esc(c.book_name)}</div><div class="pbar"><i style="width:${i / cards.length * 100}%"></i></div>
        <div class="fc-wrap f-${esc(c.book)}"><div class="fc" style="min-height:150px"><div class="face"><div>${esc(c.vorne)}</div></div></div></div>
        <form id="wf"><label class="field"><span>Deine Antwort</span><textarea name="a" rows="3" autocapitalize="off" autocomplete="off"></textarea></label><button class="btn primary block">Prüfen</button></form><div id="res"></div>${cardTools(c)}`;
      D.math($app.querySelector('.fc'));
      $app.querySelector('[name=a]').focus();
      document.getElementById('wf').addEventListener('submit', (e) => {
        e.preventDefault(); const given = e.target.a.value; const r = similar(given, c.hinten);
        const res = document.getElementById('res');
        const fin = (ok) => { answer('c', c.id, ok, ok ? 4 : 1, 'write', Date.now() - t0); if (ok) right++; else cards.push(c); i++; show(); };
        res.innerHTML = `<div class="ampel-card ${r.ok ? 'gruen' : 'rot'}"><div class="grow"><b>${r.ok ? (r.typo ? 'Richtig (kleiner Tippfehler)' : 'Richtig') : 'Nicht ganz'}</b><div class="small">Lösung: <span id="sol">${esc(c.hinten)}</span></div></div></div>
          <div class="row" style="gap:8px">${r.ok ? '' : '<button class="btn ghost grow" id="ov">Ich hatte recht</button>'}<button class="btn primary grow" id="nx">Weiter</button></div>`;
        D.math(res);
        e.target.querySelector('button').disabled = true;
        document.getElementById('nx').onclick = () => fin(r.ok);
        const ov = document.getElementById('ov'); if (ov) ov.onclick = () => fin(true);
      });
      bindTools($app, c, (what) => { if (what === 'flag') { cards.splice(i, 1); } show(); });
    };
    show();
  }

  /** Lernen (adaptiv): erst Auswahl aus 4, dann selbst schreiben; Falsches kommt wieder */
  function adaptiveMode(cards, f) {
    const pool = cards.slice(0, 15);
    const stage = new Map(pool.map((c) => [c.id, 0]));
    const first = new Map();
    let queue = pool.slice();
    const total = pool.length * 2;
    const progress = () => [...stage.values()].reduce((a, s) => a + s, 0);
    const show = () => {
      if (!queue.length) {
        const ok = [...first.values()].filter(Boolean).length;
        $app.innerHTML = doneScreen('Runde geschafft', `${pool.length} Karten gelernt, ${ok} davon beim ersten Mal gewusst.`, f); return;
      }
      const c = queue[0]; const st = stage.get(c.id); const t0 = Date.now();
      const after = (ok) => {
        if (!first.has(c.id)) { first.set(c.id, ok); answer('c', c.id, ok, ok ? 4 : 1, 'learn', Date.now() - t0); }
        queue.shift();
        if (ok) { stage.set(c.id, st + 1); if (st + 1 < 2) queue.splice(Math.min(queue.length, 3), 0, c); }
        else queue.splice(Math.min(queue.length, 2), 0, c);
      };
      const head = `${topbar()}${back}<div class="small secondary" style="margin:6px 2px">${st === 0 ? 'Auswählen' : 'Selbst schreiben'} · ${esc(c.book_name)}</div><div class="pbar"><i style="width:${progress() / total * 100}%"></i></div>
        <div class="fc-wrap f-${esc(c.book)}"><div class="fc" style="min-height:140px"><div class="face"><div>${esc(c.vorne)}</div></div></div></div>`;
      if (st === 0) {
        const others = shuffle(cards.filter((x) => x.id !== c.id && norm(x.hinten) !== norm(c.hinten))).slice(0, 3).map((x) => x.hinten);
        const opts = shuffle([c.hinten, ...others]);
        $app.innerHTML = `${head}<div class="q-opts">${opts.map((o, k) => `<button class="pt-opt" data-k="${k}"><b>${String.fromCharCode(65 + k)}</b><span>${esc(o)}</span></button>`).join('')}</div><div id="res"></div>`;
        D.math($app);
        $app.querySelectorAll('[data-k]').forEach((b) => b.addEventListener('click', () => {
          const ok = opts[Number(b.dataset.k)] === c.hinten;
          $app.querySelectorAll('[data-k]').forEach((x) => { x.disabled = true; if (opts[Number(x.dataset.k)] === c.hinten) x.classList.add('right'); });
          if (!ok) b.classList.add('wrong');
          after(ok);
          document.getElementById('res').innerHTML = `<button class="btn primary block" id="nx" style="margin-top:8px">Weiter</button>`;
          document.getElementById('nx').onclick = show;
          if (ok) setTimeout(() => { if (document.getElementById('nx')) show(); }, 700);
        }));
      } else {
        $app.innerHTML = `${head}<form id="wf"><label class="field"><span>Antwort</span><input name="a" autocapitalize="off" autocomplete="off"></label><button class="btn primary block">Prüfen</button></form><div id="res"></div>`;
        D.math($app); $app.querySelector('[name=a]').focus();
        document.getElementById('wf').addEventListener('submit', (e) => {
          e.preventDefault(); const r = similar(e.target.a.value, c.hinten);
          e.target.querySelector('button').disabled = true;
          document.getElementById('res').innerHTML = `<div class="ampel-card ${r.ok ? 'gruen' : 'rot'}"><div class="grow"><b>${r.ok ? 'Richtig' : 'Noch nicht'}</b><div class="small">Lösung: ${esc(c.hinten)}</div></div></div>
            <div class="row" style="gap:8px">${r.ok ? '' : '<button class="btn ghost grow" id="ov">Ich hatte recht</button>'}<button class="btn primary grow" id="nx">Weiter</button></div>`;
          D.math(document.getElementById('res'));
          let decided = false;
          const go = (ok) => { if (decided) return; decided = true; after(ok); show(); };
          document.getElementById('nx').onclick = () => go(r.ok);
          const ov = document.getElementById('ov'); if (ov) ov.onclick = () => go(true);
        });
      }
    };
    show();
  }

  /** Test: gemischt aus Auswahl, Richtig/Falsch und Schreiben – Ergebnis am Ende */
  function testMode(cards, f) {
    const items = cards.map((c, k) => {
      const type = cards.length < 4 ? 'tf' : ['mc', 'tf', 'write'][k % 3];
      if (type === 'mc') return { c, type, opts: shuffle([c.hinten, ...shuffle(cards.filter((x) => x.id !== c.id)).slice(0, 3).map((x) => x.hinten)]) };
      if (type === 'tf') { const truth = Math.random() < 0.5 || cards.length < 2; const shown = truth ? c.hinten : shuffle(cards.filter((x) => x.id !== c.id))[0].hinten; return { c, type, truth: truth || norm(shown) === norm(c.hinten), shown }; }
      return { c, type };
    });
    const res = [];
    let i = 0;
    const show = () => {
      if (i >= items.length) {
        const ok = res.filter((r) => r.ok).length;
        $app.innerHTML = `${topbar()}${back}<header class="header"><div><div class="eyebrow">Test</div><h1>${ok} / ${items.length}<span class="accent">.</span></h1></div></header>
          <section class="card">${res.map((r) => `<div class="unit-row"><span class="ampel ${r.ok ? 'gruen' : 'rot'}"></span><span class="grow"><b>${esc(r.c.vorne)}</b><div class="small secondary">${esc(r.c.hinten)}</div></span></div>`).join('')}</section>
          <a class="btn primary block" href="#/lernen/karten${toQs(f)}">Zurück</a>`;
        D.math($app); if (ok === items.length && items.length >= 5) D.confetti(1500);
        return;
      }
      const it = items[i]; const c = it.c; const t0 = Date.now();
      const done = (ok) => { res.push({ c, ok }); answer('c', c.id, ok, ok ? 4 : 1, 'test', Date.now() - t0); i++; show(); };
      let body = '';
      if (it.type === 'mc') body = `<div class="q-opts">${it.opts.map((o, k) => `<button class="pt-opt" data-k="${k}"><b>${String.fromCharCode(65 + k)}</b><span>${esc(o)}</span></button>`).join('')}</div>`;
      if (it.type === 'tf') body = `<div class="pt-text" style="margin:8px 0">${esc(it.shown)}</div><div class="row" style="gap:8px"><button class="btn ghost grow" data-tf="1">Richtig</button><button class="btn ghost grow" data-tf="0">Falsch</button></div>`;
      if (it.type === 'write') body = `<form id="wf"><input name="a" autocapitalize="off" autocomplete="off" placeholder="Antwort"><button class="btn primary block" style="margin-top:8px">Weiter</button></form>`;
      $app.innerHTML = `${topbar()}${back}<div class="small secondary" style="margin:6px 2px">Frage ${i + 1} / ${items.length}</div><div class="pbar"><i style="width:${i / items.length * 100}%"></i></div>
        <div class="fc-wrap f-${esc(c.book)}"><div class="fc" style="min-height:120px"><div class="face"><div>${esc(c.vorne)}</div></div></div></div>${body}`;
      D.math($app);
      $app.querySelectorAll('[data-k]').forEach((b) => b.addEventListener('click', () => done(it.opts[Number(b.dataset.k)] === c.hinten)));
      $app.querySelectorAll('[data-tf]').forEach((b) => b.addEventListener('click', () => done((b.dataset.tf === '1') === it.truth)));
      const wf = document.getElementById('wf'); if (wf) { wf.a.focus(); wf.addEventListener('submit', (e) => { e.preventDefault(); done(similar(e.target.a.value, c.hinten).ok); }); }
    };
    show();
  }

  /** Zuordnen: 6 Paare auf Zeit, Bestzeit wird gespeichert */
  async function renderMatch(f) {
    const key = fkey(f);
    const d = await api('tms_deck', { params: { ...f, n: 6, key } });
    const cards = d.cards.filter((c, k, a) => a.findIndex((x) => norm(x.hinten) === norm(c.hinten)) === k);
    if (cards.length < 3) { $app.innerHTML = `${topbar()}${back}<div class="empty">${ico('info')}<b>Zu wenige Karten</b>Zum Zuordnen braucht es mindestens 3 Karten in diesem Filter.</div>`; return; }
    const tiles = shuffle([...cards.map((c) => ({ id: c.id, side: 'v', text: c.vorne })), ...cards.map((c) => ({ id: c.id, side: 'h', text: c.hinten }))]);
    let sel = null; let left = cards.length; let miss = 0; const t0 = Date.now();
    $app.innerHTML = `${topbar()}${back}<div class="row" style="justify-content:space-between;margin:6px 2px"><b class="num" id="mt">0,0 s</b><span class="small secondary">Bestzeit: ${d.best ? (d.best / 1000).toFixed(1).replace('.', ',') + ' s' : '–'}</span></div>
      <div class="match-grid">${tiles.map((t, k) => `<button data-k="${k}">${esc(t.text)}</button>`).join('')}</div>`;
    D.math($app);
    const iv = setInterval(() => { const el = document.getElementById('mt'); if (el) el.textContent = ((Date.now() - t0) / 1000).toFixed(1).replace('.', ',') + ' s'; }, 100);
    D.onLeave(() => clearInterval(iv));
    $app.querySelectorAll('[data-k]').forEach((b) => b.addEventListener('click', async () => {
      const t = tiles[Number(b.dataset.k)];
      if (b.classList.contains('ok')) return;
      if (!sel) { sel = { t, b }; b.classList.add('sel'); return; }
      if (sel.b === b) { b.classList.remove('sel'); sel = null; return; }
      if (sel.t.id === t.id && sel.t.side !== t.side) {
        b.classList.add('ok'); sel.b.classList.add('ok'); sel = null; left--;
        if (!left) {
          clearInterval(iv); const ms = Date.now() - t0 + miss * 1000;
          const r = await post('tms_match_best', { key, ms }).catch(() => ({}));
          if (r.new_record) D.confetti(1500);
          $app.innerHTML = doneScreen(r.new_record ? 'Neue Bestzeit' : 'Geschafft', `${(ms / 1000).toFixed(1).replace('.', ',')} s${miss ? ` (inkl. ${miss} s Strafzeit)` : ''}. Bestzeit: ${((r.best || ms) / 1000).toFixed(1).replace('.', ',')} s.`, f);
          $app.insertAdjacentHTML('beforeend', `<a class="btn ghost block" href="#/lernen/karten/zuordnen${toQs(f)}" style="margin-top:8px">Nochmal</a>`);
        }
      } else {
        miss++; const a = sel.b; a.classList.remove('sel'); a.classList.add('bad'); b.classList.add('bad'); sel = null;
        setTimeout(() => { a.classList.remove('bad'); b.classList.remove('bad'); }, 400);
      }
    }));
  }

  // ------------------------------------------------------------------ Listen und Bearbeiten
  function editCard(c, after) {
    sheet(`<h2>Karte bearbeiten</h2><form id="ef"><label class="field"><span>Vorderseite</span><textarea name="vorne" rows="3">${esc(c.vorne)}</textarea></label>
      <label class="field"><span>Rückseite</span><textarea name="hinten" rows="4">${esc(c.hinten)}</textarea></label>
      <label class="fix-flag"><input type="checkbox" name="difficult" ${c.difficult ? 'checked' : ''}> schwierig</label>
      <label class="fix-flag" style="margin-top:6px"><input type="checkbox" name="flagged" ${c.flagged ? 'checked' : ''}> falsch generiert (ausgeblendet)</label>
      <p class="small muted">Formeln: $a^2 + b^2$ wird schön dargestellt.</p>
      <button class="btn primary block">Speichern</button><button type="button" class="btn ghost block" id="del" style="margin-top:8px;color:var(--critical)">${ico('trash', 'sm')}Löschen</button></form>`, (el) => {
      el.querySelector('#ef').addEventListener('submit', async (e) => { e.preventDefault(); const f = e.target;
        try { const r = await post('tms_card_save', { id: c.id, vorne: f.vorne.value, hinten: f.hinten.value, difficult: f.difficult.checked, flagged: f.flagged.checked }); Object.assign(c, r.card); closeSheet(); toast('Gespeichert'); after && after(); } catch (ex) { toast(ex.message, 6000); } });
      el.querySelector('#del').onclick = async () => { if (!confirm('Diese Karte wirklich löschen? Das lässt sich nicht rückgängig machen.')) return;
        try { await post('tms_item_delete', { type: 'c', id: c.id, confirmed: true }); closeSheet(); toast('Gelöscht'); after && after(); } catch (ex) { toast(ex.message, 6000); } };
    });
  }
  function editQuestion(q, after) {
    sheet(`<h2>Frage bearbeiten</h2><form id="ef"><label class="field"><span>Frage</span><textarea name="frage" rows="3">${esc(q.frage)}</textarea></label>
      ${q.typ === 'mc' ? `<label class="field"><span>Antwortmöglichkeiten (eine pro Zeile)</span><textarea name="optionen" rows="5">${esc(q.optionen.join('\n'))}</textarea></label>` : ''}
      <label class="field"><span>Lösung</span><textarea name="loesung" rows="2">${esc(q.loesung)}</textarea></label>
      <label class="field"><span>Erklärung</span><textarea name="erklaerung" rows="4">${esc(q.erklaerung || '')}</textarea></label>
      <label class="fix-flag"><input type="checkbox" name="difficult" ${q.difficult ? 'checked' : ''}> schwierig</label>
      <label class="fix-flag" style="margin-top:6px"><input type="checkbox" name="flagged" ${q.flagged ? 'checked' : ''}> falsch generiert (ausgeblendet)</label>
      <button class="btn primary block" style="margin-top:10px">Speichern</button><button type="button" class="btn ghost block" id="del" style="margin-top:8px;color:var(--critical)">${ico('trash', 'sm')}Löschen</button></form>`, (el) => {
      el.querySelector('#ef').addEventListener('submit', async (e) => { e.preventDefault(); const f = e.target;
        const body = { id: q.id, frage: f.frage.value, loesung: f.loesung.value, erklaerung: f.erklaerung.value, difficult: f.difficult.checked, flagged: f.flagged.checked };
        if (f.optionen) body.optionen = f.optionen.value.split('\n');
        try { const r = await post('tms_question_save', body); Object.assign(q, r.question); closeSheet(); toast('Gespeichert'); after && after(); } catch (ex) { toast(ex.message, 6000); } });
      el.querySelector('#del').onclick = async () => { if (!confirm('Diese Frage wirklich löschen? Das lässt sich nicht rückgängig machen.')) return;
        try { await post('tms_item_delete', { type: 'q', id: q.id, confirmed: true }); closeSheet(); toast('Gelöscht'); after && after(); } catch (ex) { toast(ex.message, 6000); } };
    });
  }

  async function renderCardList() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const f = filters();
    const d = await api('tms_cards', { params: { ...f } });
    $app.innerHTML = `${topbar()}${back}<header class="header" style="margin-top:4px"><div><div class="eyebrow">${d.cards.length} Karten${f.flagged ? ' · falsch generiert' : ''}</div><h1>Karten<span class="accent">.</span></h1></div></header>
      <input id="srch" placeholder="Suchen …" style="margin-bottom:10px">
      <section class="card" id="lst">${d.cards.map((c) => `<div class="unit-row tap" data-c="${c.id}"><span class="ampel" style="background:var(--f-${esc(c.book)})"></span><span class="grow"><b>${esc(c.vorne)}</b><div class="small secondary">${esc(c.hinten)}</div></span>
        <span class="pg small">${c.difficult ? ico('star', 'sm') : ''}${c.due_today ? 'fällig' : esc(c.due || '')}</span></div>`).join('') || '<p class="small muted">Keine Karten.</p>'}</section>`;
    D.math(document.getElementById('lst'));
    document.getElementById('srch').addEventListener('input', (e) => { const s = norm(e.target.value); $app.querySelectorAll('[data-c]').forEach((r) => { r.hidden = s && !norm(r.textContent).includes(s); }); });
    $app.querySelectorAll('[data-c]').forEach((r) => r.addEventListener('click', () => editCard(d.cards.find((c) => c.id === Number(r.dataset.c)), renderCardList)));
  }

  async function renderQuestionList() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const f = filters();
    const d = await api('tms_questions', { params: { ...f } });
    $app.innerHTML = `${topbar()}${back}<header class="header" style="margin-top:4px"><div><div class="eyebrow">${d.questions.length} Fragen${f.wrong ? ' · zuletzt falsch beantwortet' : ''}</div><h1>Fragen<span class="accent">.</span></h1></div></header>
      ${d.questions.length ? `<button class="btn primary block" id="qz" style="margin-bottom:10px">${ico('play', 'sm')}Diese Fragen üben</button>` : ''}
      <input id="srch" placeholder="Suchen …" style="margin-bottom:10px">
      <section class="card" id="lst">${d.questions.map((q) => `<div class="unit-row tap" data-q="${q.id}"><span class="ampel" style="background:var(--f-${esc(q.book)})"></span><span class="grow"><b>${esc(q.frage)}</b><div class="small secondary">${esc(q.loesung)}</div></span>${q.origin_label ? `<span class="tag ki">${esc(q.origin_label)}</span>` : ''}<span class="tag">${esc(q.typ)}</span></div>`).join('') || '<p class="small muted">Keine Fragen.</p>'}</section>`;
    D.math(document.getElementById('lst'));
    document.getElementById('srch').addEventListener('input', (e) => { const s = norm(e.target.value); $app.querySelectorAll('[data-q]').forEach((r) => { r.hidden = s && !norm(r.textContent).includes(s); }); });
    $app.querySelectorAll('[data-q]').forEach((r) => r.addEventListener('click', () => editQuestion(d.questions.find((q) => q.id === Number(r.dataset.q)), renderQuestionList)));
    const qz = document.getElementById('qz');
    if (qz) qz.onclick = async () => { const done = spin(qz, ''); try { const q = await post('tms_quiz_start', { kind: 'uebung', n: 20, book: f.book || '', chapter: f.chapter || '', wrong: f.wrong || '' }); location.hash = '#/lernen/test/' + q.id; } catch (ex) { toast(ex.message, 7000); done(); } };
  }

  // ------------------------------------------------------------------ Test-Durchlauf (Übung, Zwischentest, Wochen-Boss)
  const QUIZ_NAME = { uebung: 'Fragen üben', zwischentest: 'Zwischentest', boss: 'Wochen-Boss' };
  async function renderQuiz(id, idx) {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const q = await api('tms_quiz', { params: { id } });
    if (q.status === 'fertig') return quizResult(q);
    let i = idx ?? Math.max(0, q.items.findIndex((x) => !x.answered));
    if (i < 0) i = 0;
    const allDone = q.items.every((x) => x.answered);
    const it = q.items[i];
    const t0 = Date.now();
    const dots = `<div class="pt-dots">${q.items.map((x, k) => `<button class="pt-dot ${x.answered ? 'done' : ''} ${k === i ? 'on' : ''}" data-i="${k}">${k + 1}</button>`).join('')}</div>`;
    const sol = (x) => `<div class="pt-sol"><b>Lösung:</b> ${esc(x.loesung)}${x.erklaerung ? `<p>${esc(x.erklaerung)}</p>` : ''}</div>`;
    let body = '';
    if (it.typ === 'mc') {
      const a = it.answered;
      body = `<div class="pt-opts ${a ? 'review' : ''}">${it.optionen.map((o, k) => { let cls = ''; if (a) { if (o === a.given) cls = a.ok ? 'right' : 'wrong'; } return `<button class="pt-opt ${cls}" data-o="${k}" ${a ? 'disabled' : ''}><b>${String.fromCharCode(65 + k)}</b><span>${esc(o)}</span></button>`; }).join('')}</div>${a ? sol(it) : ''}`;
    } else {
      body = it.answered ? `<div class="pt-text">${esc(it.answered.given || '(keine Antwort)')}</div><div class="ampel-card ${it.answered.ok ? 'gruen' : 'rot'}" style="margin-top:8px"><b>${it.answered.ok ? 'Richtig' : 'Falsch'}</b></div>${sol(it)}`
        : `<label class="field"><span>Deine Antwort${it.typ === 'rechnen' ? ' (mit Rechenweg)' : ''}</span><textarea id="ga" rows="3"></textarea></label><button class="btn ghost block" id="shw">Lösung zeigen</button><div id="selfgrade"></div>`;
    }
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <div class="row" style="justify-content:space-between;margin:6px 2px"><b>${esc(QUIZ_NAME[q.kind] || 'Test')}</b><span class="small secondary">${q.items.filter((x) => x.answered).length} / ${q.items.length}</span></div>${dots}
      <section class="card f-${esc(it.book)}" style="border-left:4px solid var(--fc);margin-top:10px"><div class="small secondary">${esc(it.book_name)} · Kap. ${esc(it.chapter)} · ${it.typ === 'mc' ? 'Multiple Choice' : it.typ === 'rechnen' ? 'Rechnen' : 'Frei'}</div>
        ${it.origin_label ? `<span class="tag ki">${esc(it.origin_label)}</span>` : ''}<div class="pt-stem" style="margin-top:6px">${esc(it.frage)}</div>${body}
        <div class="row" style="gap:6px;margin-top:10px"><button class="btn sm ghost" id="qd">${ico('star', 'sm')}${it.difficult ? 'nicht mehr schwierig' : 'schwierig'}</button><button class="btn sm ghost" id="qf">${ico('warn', 'sm')}falsch generiert</button></div></section>
      <div class="pt-nav"><button class="btn ghost" id="pv" ${i === 0 ? 'disabled' : ''}>${ico('prev', 'sm')}Zurück</button>
        ${allDone ? `<button class="btn primary" id="fin">${ico('check', 'sm')}Auswerten</button>` : `<button class="btn primary" id="nx">${i === q.items.length - 1 ? 'Zur ersten offenen' : 'Weiter'}${ico('next', 'sm')}</button>`}</div>
      ${!allDone ? `<button class="linkbtn" id="fin2" style="display:block;margin:0 auto">Jetzt auswerten (offene zählen als falsch)</button>` : ''}`;
    D.math($app);
    const goto = (k) => renderQuiz(id, k);
    $app.querySelectorAll('[data-i]').forEach((b) => b.addEventListener('click', () => goto(Number(b.dataset.i))));
    document.getElementById('pv').onclick = () => goto(i - 1);
    const nx = document.getElementById('nx');
    if (nx) nx.onclick = () => { const next = q.items.findIndex((x, k) => k > i && !x.answered); goto(next >= 0 ? next : Math.max(0, q.items.findIndex((x) => !x.answered))); };
    const finish = async (btn) => { const done = spin(btn, 'Werte aus …'); try { const r = await post('tms_quiz_finish', { quiz: id }); D.celebrate({ game: r.game, xp: [] }); quizResult(r); } catch (e) { toast(e.message, 7000); done(); } };
    const fin = document.getElementById('fin'); if (fin) fin.onclick = () => finish(fin);
    const fin2 = document.getElementById('fin2'); if (fin2) fin2.onclick = () => { if (confirm('Test jetzt auswerten? Offene Fragen zählen als nicht beantwortet.')) finish(fin2); };
    const send = async (body) => { try { await post('tms_quiz_answer', { quiz: id, qid: it.id, ms: Date.now() - t0, ...body }); goto(i); } catch (e) { toast(e.message, 6000); } };
    $app.querySelectorAll('[data-o]').forEach((b) => b.addEventListener('click', () => { $app.querySelectorAll('[data-o]').forEach((x) => { x.disabled = true; }); send({ option: Number(b.dataset.o) }); }));
    const shw = document.getElementById('shw');
    if (shw) shw.onclick = () => {
      shw.hidden = true;
      const sg = document.getElementById('selfgrade');
      sg.innerHTML = `${sol(it)}<p class="small secondary" style="margin:8px 0 6px">Vergleiche ehrlich mit deiner Antwort:</p><div class="row" style="gap:8px"><button class="btn ghost grow" data-s="0">Falsch</button><button class="btn primary grow" data-s="1">Richtig</button></div>`;
      D.math(sg);
      sg.querySelectorAll('[data-s]').forEach((b) => b.addEventListener('click', () => send({ self_ok: b.dataset.s === '1', given: document.getElementById('ga').value })));
    };
    document.getElementById('qd').onclick = async () => { await post('tms_question_save', { id: it.id, difficult: !it.difficult }); toast(it.difficult ? 'Markierung entfernt' : 'Als schwierig markiert'); goto(i); };
    document.getElementById('qf').onclick = async () => { if (!confirm('Diese Frage als „falsch generiert“ melden? Sie wird ausgeblendet, nicht gelöscht.')) return; await post('tms_question_save', { id: it.id, flagged: 1 }); toast('Gemeldet'); };
  }

  async function quizResult(q) {
    const r = q.result || {};
    // Nat-Fragen-Einheit gleich mit abhaken
    try { const sid = sessionStorage.getItem('d3-quiz-session'); if (sid && q.kind === 'uebung') { sessionStorage.removeItem('d3-quiz-session'); await post('tms_session_done', { id: Number(sid) }); } } catch (e) { /* egal */ }
    $app.innerHTML = `${topbar()}<a class="backlink" href="#/lernen">${ico('prev', 'sm')}Lernen</a>
      <header class="header" style="margin-top:4px"><div><div class="eyebrow">${esc(QUIZ_NAME[q.kind] || 'Test')} · ausgewertet</div><h1>${r.correct ?? 0} / ${r.n ?? q.items.length}<span class="accent">.</span></h1></div></header>
      <section class="card"><div class="card-title" style="margin-bottom:6px">${ico('spark', 'sm')}Zusammenfassung</div>${(r.summary || []).map((s) => `<p style="margin:0 0 6px">${esc(s)}</p>`).join('')}</section>
      <section class="card"><div class="card-title" style="margin-bottom:6px">${ico('list', 'sm')}Alle Fragen</div>
        ${q.items.map((x) => `<details class="pt-rev ${x.answered && x.answered.ok ? 'ok' : 'bad'}"><summary><span class="pt-rev-ico">${ico(x.answered && x.answered.ok ? 'check' : 'x', 'sm')}</span><span class="grow">${esc(x.frage)}</span></summary>
          <div class="pt-sol"><b>Lösung:</b> ${esc(x.loesung)}${x.erklaerung ? `<p>${esc(x.erklaerung)}</p>` : ''}${x.answered && x.answered.given ? `<p class="small secondary">Deine Antwort: ${esc(x.answered.given)}</p>` : ''}</div></details>`).join('')}</section>
      <a class="btn primary block" href="#/lernen">Zurück zum Lernen</a>`;
    D.math($app);
    if (q.kind === 'boss' && r.correct >= 8) D.confetti();
  }
})();
