/* dirks3n – Grundgerüst der App (ohne Framework, ohne Build-Schritt)
 * Stellt window.D3 bereit: API, Hilfsfunktionen, Icons, Diagramm-Grundlagen, Router.
 * Die Ansichten (heute.js, training.js, …) melden sich über D3.route('name', fn) an.
 */
(function () {
  'use strict';

  const $app = document.getElementById('app');
  const $tabbar = document.getElementById('tabbar');
  const $toast = document.getElementById('toast');
  const state = { csrf: '', charts: [], day: null, range: 30, unread: 0, onRefresh: null, poses: null };
  const routes = {};

  // ------------------------------------------------------------------ Hilfen
  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const fmt = (n, d = 0) => (n === null || n === undefined || Number.isNaN(Number(n))) ? '–' : Number(n).toLocaleString('de-DE', { minimumFractionDigits: d, maximumFractionDigits: d });
  const hm = (min) => { if (min == null) return '–'; const h = Math.floor(min / 60); const m = Math.round(min % 60); return `${h}:${String(m).padStart(2, '0')}`; };
  const isoDay = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  const parseDay = (s) => { const [y, m, d] = String(s).slice(0, 10).split('-').map(Number); return new Date(y, m - 1, d); };
  const addDays = (s, n) => { const d = parseDay(s); d.setDate(d.getDate() + n); return isoDay(d); };
  const today = () => isoDay(new Date());
  const dayLabel = (s, opts = { weekday: 'long', day: 'numeric', month: 'long' }) => parseDay(s).toLocaleDateString('de-DE', opts);
  const signed = (n, d = 0) => (n == null ? '–' : (n > 0 ? '+' : '') + fmt(n, d));
  const mmss = (sec) => { sec = Math.max(0, Math.round(sec)); return `${Math.floor(sec / 60)}:${String(sec % 60).padStart(2, '0')}`; };
  const kg = (w) => (w == null ? '' : fmt(w, Number.isInteger(w) ? 0 : (Math.round(w * 10) === w * 10 ? 1 : 2)));
  const WD = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];

  function relTime(s) {
    if (!s) return '';
    const t = new Date(String(s).replace(' ', 'T'));
    const diff = (Date.now() - t.getTime()) / 60000;
    if (diff < 1) return 'gerade eben';
    if (diff < 60) return `vor ${Math.round(diff)} min`;
    if (diff < 24 * 60 && t.getDate() === new Date().getDate()) return `heute ${t.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })}`;
    return t.toLocaleString('de-DE', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
  }

  /** Kurze Meldung unten. Mit { undo: fn } erscheint "Rückgängig" (statt Bestätigungsdialog). */
  // ------------------------------------------------------------------ Meldungen (zentral): Toast oben, Meldung in der Karte, Sheet für lange Texte
  // Nie als schwebende Blase über dem Inhalt. Toast: oben unter der Statusleiste, volle Breite, Symbol + Text + X, schließt nach 5 s.
  // Ist ein Sheet oder Dialog offen, erscheint die Meldung oben im Sheet (der Toast läge sonst darunter).
  const KIND_ICO = { error: 'warn', warn: 'warn', ok: 'check', info: 'info' };
  const guessKind = (msg) => (/(nicht|fehl|ungültig|abgelehnt|bitte|kein[e]? |zu groß|zu kurz|error|fehler)/i.test(msg) ? 'error' : /(gespeichert|fertig|erledigt|gelöscht|übernommen|markiert|kopiert|danke)/i.test(msg) ? 'ok' : 'info');
  function noticeHtml({ kind = 'info', title = '', text = '', action = '', detail = '', id = '', dismiss = true } = {}) {
    return `<div class="notice n-${esc(kind)}" role="${kind === 'error' ? 'alert' : 'status'}"${id ? ` id="${esc(id)}"` : ''}>
      <span class="n-ico">${ico(KIND_ICO[kind] || 'info', 'sm')}</span>
      <div class="n-body">${title ? `<b class="n-title">${esc(title)}</b>` : ''}${text ? `<p class="n-text">${esc(text)}</p>` : ''}${action ? `<p class="n-action">${esc(action)}</p>` : ''}
        ${detail ? `<details class="n-detail"><summary>Details</summary><pre>${esc(detail)}</pre></details>` : ''}</div>
      ${dismiss ? `<button type="button" class="n-x" data-dismiss aria-label="Meldung schließen">${ico('x', 'sm')}</button>` : ''}</div>`;
  }
  /** Meldung direkt unter dem auslösenden Element (oder oben in einem Container) zeigen; ersetzt eine frühere Meldung an derselben Stelle */
  function notice(anchor, opts) {
    if (!anchor) return null;
    const holder = anchor.matches && anchor.matches('.notice-slot') ? anchor : null;
    const next = holder ? holder.firstElementChild : anchor.nextElementSibling;
    if (next && next.classList.contains('notice')) next.remove();
    const tpl = document.createElement('div'); tpl.innerHTML = noticeHtml(typeof opts === 'string' ? { text: opts, kind: guessKind(opts) } : opts);
    const el = tpl.firstElementChild;
    if (holder) holder.prepend(el); else anchor.insertAdjacentElement('afterend', el);
    // Tippt man gerade in ein Feld, bleibt das Feld sichtbar (Tastatur!); sonst wird die Meldung ins Bild gerollt
    const f = document.activeElement;
    if (f && f.matches && f.matches('input, textarea, select') && f.closest('.sheet, .dlg, .popover, #app') === el.closest('.sheet, .dlg, .popover, #app')) f.scrollIntoView({ block: 'nearest' });
    else el.scrollIntoView({ block: 'nearest', behavior: D3motionOn() ? 'smooth' : 'auto' });
    return el;
  }
  document.addEventListener('click', (e) => { const x = e.target.closest('.notice [data-dismiss]'); if (x) x.closest('.notice').remove(); });

  // Tastatur (iOS): sichtbarer Bereich aus visualViewport. Fokussierte Felder rollen über die Tastatur, Sheets rücken nach oben.
  /** Tastaturhöhe setzen (iOS: aus visualViewport). Sheets rücken über die Tastatur, das fokussierte Feld wird sichtbar gerollt. */
  function keyboard(h) {
    document.documentElement.style.setProperty('--kb', Math.max(0, Math.round(h)) + 'px');
    const f = document.activeElement;
    if (!f || !f.matches || !f.matches('input, textarea, select, [contenteditable]')) return;
    const vh = window.visualViewport ? window.visualViewport.height : window.innerHeight;
    requestAnimationFrame(() => { const r = f.getBoundingClientRect(); if (r.bottom > Math.min(vh, window.innerHeight - h) - 12 || r.top < 0) f.scrollIntoView({ block: 'center', behavior: 'auto' }); });
  }
  if (window.visualViewport) {
    const vv = window.visualViewport;
    const kb = () => keyboard(window.innerHeight - vv.height - vv.offsetTop);
    vv.addEventListener('resize', kb); vv.addEventListener('scroll', kb);
    document.addEventListener('focusin', () => setTimeout(kb, 300));
  }
  // Statusleiste (iOS): Manche iOS-Versionen legen die Vollbild-App unter die Statusleiste, melden aber 0 als Höhe.
  // Dann deckt nichts den Text ab, und iOS verwischt ihn dort. Ersatzwert nach Gerätegröße, nur im Hochformat-Vollbild.
  function safeTopFallback() {
    const pr = document.createElement('div');
    pr.style.cssText = 'position:fixed;top:0;left:0;width:1px;height:env(safe-area-inset-top);visibility:hidden;pointer-events:none';
    document.body.appendChild(pr); const envH = pr.offsetHeight; pr.remove();
    const standalone = navigator.standalone === true || (window.matchMedia && matchMedia('(display-mode: standalone)').matches);
    const portrait = window.innerHeight > window.innerWidth;
    const full = Math.abs(window.innerHeight - screen.height) <= 1 || Math.abs(window.innerHeight - screen.width) <= 1 && !portrait;
    let fb = 0;
    if (envH === 0 && standalone && portrait && full && /iPhone|iPad|iPod|Macintosh/.test(navigator.userAgent) && 'ontouchend' in document) {
      const long = Math.max(screen.width, screen.height); const short = Math.min(screen.width, screen.height);
      fb = short >= 700 ? 24 : ({ 956: 62, 874: 62, 932: 59, 852: 59, 926: 47, 844: 47, 896: 48, 812: 44, 736: 20, 667: 20, 568: 20 })[long] || 54;
    }
    document.documentElement.style.setProperty('--sb-fallback', fb + 'px');
  }
  safeTopFallback();
  window.addEventListener('resize', safeTopFallback); window.addEventListener('orientationchange', () => setTimeout(safeTopFallback, 300));

  // Breite Tabellen: sichtbarer Hinweis "seitwärts wischen", nur wenn sie wirklich breiter sind
  let twT = null;
  const markWide = () => document.querySelectorAll('.an-tw, .zg-tw').forEach((w) => {
    const wide = w.scrollWidth > w.clientWidth + 1; w.classList.toggle('is-wide', wide);
    if (wide && !(w.nextElementSibling && w.nextElementSibling.classList.contains('tw-hint'))) w.insertAdjacentHTML('afterend', '<p class="tw-hint">Tabelle ist breiter: seitwärts wischen.</p>');
  });
  new MutationObserver(() => { clearTimeout(twT); twT = setTimeout(markWide, 150); }).observe(document.getElementById('app'), { childList: true, subtree: true });
  window.addEventListener('resize', () => { clearTimeout(twT); twT = setTimeout(markWide, 150); });

  function toast(msg, ms = 5000, opts = null) {
    if (ms && typeof ms === 'object') { opts = ms; ms = opts.ms || 0; }
    msg = String(msg == null ? '' : msg);
    const kind = (opts && opts.kind) || guessKind(msg);
    const undo = opts && typeof opts.undo === 'function' ? opts.undo : null;
    // Offenes Sheet/Dialog: Meldung oben im Sheet statt Toast dahinter
    const top = [...document.querySelectorAll('.sheet, .dlg, .popover')].pop();
    if (top && !undo) {
      let slot = top.querySelector(':scope > .notice-slot');
      if (!slot) { slot = document.createElement('div'); slot.className = 'notice-slot'; const x = top.querySelector(':scope > .sheet-x'); if (x) x.after(slot); else top.prepend(slot); }
      notice(slot, { kind, text: msg }); return;
    }
    // Lange Texte gehören in ein Sheet, nicht in einen Toast
    if (msg.length > 160 && !undo) { sheet(`<h2>${kind === 'error' ? 'Hinweis' : 'Info'}</h2>${noticeHtml({ kind, text: msg, dismiss: false })}<button type="button" class="btn block" data-close>OK</button>`); return; }
    $toast.className = `toast n-${kind}`;
    $toast.innerHTML = `<span class="n-ico">${ico(KIND_ICO[kind] || 'info', 'sm')}</span><span class="t-msg">${esc(msg)}</span>${undo ? '<button type="button" class="t-undo">Rückgängig</button>' : ''}<button type="button" class="n-x" aria-label="Meldung schließen">${ico('x', 'sm')}</button>`;
    $toast.setAttribute('role', kind === 'error' ? 'alert' : 'status');
    $toast.hidden = true; void $toast.offsetWidth; $toast.hidden = false; // Einblend-Animation neu starten
    $toast.querySelector('.n-x').addEventListener('click', () => { $toast.hidden = true; clearTimeout(toast._t); }, { once: true });
    if (undo) $toast.querySelector('.t-undo').addEventListener('click', async () => {
      $toast.hidden = true; clearTimeout(toast._t);
      try { await undo(); } catch (e) { toast(e.message || 'Rückgängig hat nicht geklappt.', { kind: 'error' }); }
    }, { once: true });
    clearTimeout(toast._t);
    toast._t = setTimeout(() => { $toast.hidden = true; }, Math.max(5000, ms || 0));
  }

  const APP_V = 44; // gleiche Zahl wie D3_APP_VERSION (PHP) und ?v= in index.html
  async function api(action, { method = 'GET', body = null, params = {} } = {}, retried = false) {
    const qs = new URLSearchParams({ a: action, ...params }).toString();
    let res;
    try {
      res = await fetch(`api.php?${qs}`, {
        method,
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf },
        body: body ? JSON.stringify(body) : (method === 'POST' ? '{}' : null),
      });
    } catch (e) {
      // Safari meldet nur „Load failed“ – verständliche Meldung statt Fachbegriff
      throw new Error(navigator.onLine === false ? 'Keine Internetverbindung. Bitte später noch einmal versuchen.' : 'Server gerade nicht erreichbar. Bitte noch einmal versuchen.');
    }
    let data = {};
    try { data = await res.json(); } catch (e) { /* leer */ }
    if (res.status === 401 && action !== 'login') { renderLogin(); throw new Error('Nicht angemeldet'); }
    // Sicherheits-Token veraltet (z. B. lange im Hintergrund, anderer Tab): neues holen und einmal wiederholen
    if (res.status === 403 && !retried && /Sicherheits-Token/.test(data.error || '')) {
      try {
        const s = await fetch('api.php?a=session', { credentials: 'same-origin' }).then((r) => r.json());
        if (s.csrf) { state.csrf = s.csrf; if (!s.loggedIn) { renderLogin(s.hasUser); throw new Error('Nicht angemeldet'); } return api(action, { method, body, params }, true); }
      } catch (e) { if (e.message === 'Nicht angemeldet') throw e; }
    }
    if (!res.ok) throw new Error(data.error || `Fehler ${res.status}`);
    return data;
  }
  /** POST mit Doppelklick-Schutz: gleiche Anfrage, die noch läuft, wird nicht ein zweites Mal geschickt */
  const inflight = new Map();
  const post = (action, body = {}, params = {}) => {
    const key = action + '|' + JSON.stringify(body) + '|' + JSON.stringify(params);
    if (inflight.has(key)) return inflight.get(key);
    const p = api(action, { method: 'POST', body, params }).finally(() => inflight.delete(key));
    inflight.set(key, p);
    return p;
  };

  function spin(btn, text = 'Lädt …') {
    const html = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = `<span class="spinner" style="width:16px;height:16px;border-width:2px"></span> ${esc(text)}`;
    return () => { btn.disabled = false; btn.innerHTML = html; };
  }

  // ------------------------------------------------------------------ Trainingsbewertung (intern 1–100, Anzeige 1–100 oder 1–10)
  function scale() { try { return localStorage.getItem('d3-scale') === '10' ? 10 : 100; } catch (e) { return 100; } }
  const scoreTxt = (s) => (s == null ? '–' : (scale() === 10 ? (s / 10).toLocaleString('de-DE', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) : String(Math.round(s))));
  const scoreCls = (s) => (s == null ? 'none' : s >= 85 ? 'good' : s >= 70 ? 'ok' : s >= 55 ? 'warning' : 'critical');
  const scoreBadge = (s) => (s == null ? '' : `<span class="score-badge ${scoreCls(s)}" title="Bewertung">${scoreTxt(s)}</span>`);

  // ------------------------------------------------------------------ Symbole (SVG-Sprite aus icons.js, Lucide-Stil)
  const ico = (name, cls = '') => `<svg class="ico ${cls}" viewBox="0 0 24 24" aria-hidden="true"><use href="#i-${name}"/></svg>`;

  const KIND = {
    'Kraft': { icon: 'dumbbell', cls: '' }, 'Plyometrik': { icon: 'jump', cls: '' }, 'Calisthenics': { icon: 'stretch', cls: '' },
    'Lauf': { icon: 'run', cls: '' }, 'Intervalle': { icon: 'bolt', cls: '' }, 'Boxen': { icon: 'glove', cls: '' },
    'Fußball': { icon: 'ball', cls: '' }, 'Yoga/Mobilität': { icon: 'lotus', cls: 'easy' }, 'Aktive Erholung': { icon: 'walk', cls: 'easy' },
    'Ruhetag': { icon: 'moon', cls: 'rest' },
    // ältere Pläne
    'Ausdauer': { icon: 'run', cls: '' }, 'HIIT': { icon: 'bolt', cls: '' }, 'Mobilität': { icon: 'lotus', cls: 'easy' },
  };
  const TYPE_ICON = { strength: 'dumbbell', run: 'run', yoga: 'lotus', cardio: 'run', hiit: 'bolt', mobility: 'lotus', walk: 'walk', other: 'pulse' };
  const TYPE_LABEL = { strength: 'Kraft', run: 'Lauf', yoga: 'Yoga', cardio: 'Ausdauer', hiit: 'HIIT/Boxen', mobility: 'Mobilität', walk: 'Gehen', other: 'Sonstiges' };
  const BLOCK_ICON = { uebung: 'dumbbell', aufwaermen: 'flame', lauf: 'run', intervall: 'bolt', runde: 'glove', cooldown: 'wave', info: 'spark' };
  const SRC_LABEL = { lyfta: 'Lyfta', google: 'Fitbit', dirks3n: 'dirks3n', apple: 'Apple Health', manual: 'von Hand', manuell: 'von Hand', '': 'Apple Health' };
  const srcLabel = (s) => SRC_LABEL[s] ?? (s ? s : 'Apple Health');

  // ------------------------------------------------------------------ Farben aus dem Design (hell/dunkel)
  const css = (name) => getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  function C() {
    return {
      s1: css('--series-1'), s2: css('--series-2'), s3: css('--series-3'), s4: css('--series-4'), s1soft: css('--series-1-soft'),
      text: css('--text-secondary'), muted: css('--text-muted'), grid: css('--grid'), surface: css('--surface-1'),
      good: css('--good'), ok: css('--ok'), warning: css('--warning'), critical: css('--critical'), lime: css('--accent-dot'), cyan: css('--series-1'), learn: css('--c-learn'), yoga: css('--c-yoga'), train: css('--c-train'), food: css('--c-food'), stats: css('--c-stats'), cal: css('--c-cal'), area: getComputedStyle(document.body).getPropertyValue('--area').trim() || css('--accent-dot'), football: css('--c-football'),
      inverse: css('--inverse-bg'), inverseText: css('--inverse-text'),
    };
  }
  const alpha = (hex, a) => { const h = hex.replace('#', ''); const n = parseInt(h.length === 3 ? h.split('').map((x) => x + x).join('') : h, 16); return `rgba(${(n >> 16) & 255},${(n >> 8) & 255},${n & 255},${a})`; };

  function statusOf(score) {
    const c = C();
    if (score == null) return { cls: 'none', icon: 'dash', grad: [c.muted, c.muted], glow: 'transparent' };
    if (score >= 75) return { cls: 'good', icon: 'check', grad: [c.good, c.good], glow: 'transparent' };
    if (score >= 60) return { cls: 'ok', icon: 'check', grad: [c.ok, c.ok], glow: 'transparent' };
    if (score >= 45) return { cls: 'warning', icon: 'warn', grad: [c.warning, c.warning], glow: 'transparent' };
    return { cls: 'critical', icon: 'warn', grad: [c.critical, c.critical], glow: 'transparent' };
  }

  // ------------------------------------------------------------------ Diagramme
  function destroyCharts() { state.charts.forEach((c) => c.destroy()); state.charts = []; }
  function chartDefaults() {
    if (!window.Chart) return;
    const D = window.Chart.defaults;
    D.locale = 'de-DE';
    D.font.family = getComputedStyle(document.body).fontFamily;
    D.font.size = 11;
    D.color = C().muted;
  }
  function baseOptions() {
    const c = C();
    return {
      responsive: true, maintainAspectRatio: false, animation: { duration: 450 },
      interaction: { mode: 'index', intersect: false },
      plugins: {
        legend: { display: false },
        tooltip: { backgroundColor: c.inverse, titleColor: c.inverseText, bodyColor: c.inverseText, padding: 10, cornerRadius: 12, displayColors: true, boxPadding: 4, usePointStyle: true },
      },
      scales: {
        x: { grid: { display: false }, ticks: { color: c.muted, maxRotation: 0, autoSkip: true, maxTicksLimit: 6 }, border: { color: c.grid } },
        y: { grid: { color: c.grid }, ticks: { color: c.muted, maxTicksLimit: 5 }, border: { display: false } },
      },
    };
  }
  function chart(el, cfg) {
    if (!el || !window.Chart) return null;
    chartDefaults();
    const ch = new window.Chart(el, cfg);
    state.charts.push(ch);
    return ch;
  }

  /** Mini-Verlauf (7 Tage) als SVG */
  function sparkline(vals, color) {
    const pts = (vals || []).map((v, i) => [i, v]).filter((p) => p[1] != null);
    if (pts.length < 2) return '<svg class="spark" viewBox="0 0 100 28"></svg>';
    const n = Math.max(1, (vals.length || 7) - 1);
    const ys = pts.map((p) => p[1]);
    const min = Math.min(...ys); const max = Math.max(...ys); const span = max - min || 1;
    const x = (i) => 2 + (i / n) * 96; const y = (v) => 24 - ((v - min) / span) * 20;
    const line = pts.map((p, k) => `${k ? 'L' : 'M'}${x(p[0]).toFixed(1)} ${y(p[1]).toFixed(1)}`).join(' ');
    const last = pts[pts.length - 1];
    const id = 'sg' + Math.random().toString(36).slice(2, 7);
    return `<svg class="spark" viewBox="0 0 100 28" preserveAspectRatio="none" aria-hidden="true">
      <defs><linearGradient id="${id}" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="${color}" stop-opacity=".28"/><stop offset="1" stop-color="${color}" stop-opacity="0"/></linearGradient></defs>
      <path d="${line} L${x(last[0]).toFixed(1)} 28 L${x(pts[0][0]).toFixed(1)} 28 Z" fill="url(#${id})"/>
      <path d="${line}" fill="none" stroke="${color}" stroke-width="1.8" vector-effect="non-scaling-stroke" stroke-linecap="round" stroke-linejoin="round"/>
    </svg>`;
  }

  function tile(label, icon, val, unit, delta, spark, color, href) {
    const inner = `<div class="label">${ico(icon)}${esc(label)}</div>
      <div class="val">${esc(val)}${unit && val !== '–' ? `<small>${esc(unit)}</small>` : ''}</div>
      <div class="delta">${esc(delta || '')}</div>${sparkline(spark, color)}`;
    return href ? `<a class="tile" href="${href}" style="color:inherit;font-weight:inherit">${inner}</a>` : `<div class="tile">${inner}</div>`;
  }

  // ------------------------------------------------------------------ Yoga-Figuren (eigene Strichfiguren)
  function figureSvg(f, mirror = false, cls = '') {
    if (!f) return '';
    const X = (x) => (mirror ? 100 - x : x);
    const pt = (q) => `${X(q[0]).toFixed(1)},${q[1].toFixed(1)}`;
    const limb = (from, j, c) => `<polyline class="${c}" points="${pt(from)} ${pt(j[0])} ${pt(j[1])}"/>`;
    let s = `<svg viewBox="0 0 100 100" class="pose-fig ${cls}" aria-hidden="true"><line class="ground" x1="4" y1="91.5" x2="96" y2="91.5"/>`;
    if (f.wall) s += `<line class="ground" x1="${X(f.wall)}" y1="10" x2="${X(f.wall)}" y2="91.5"/>`;
    s += limb(f.n, f.a2, 'far') + limb(f.p, f.l2, 'far');
    s += `<polyline class="body" points="${pt(f.h)} ${pt(f.n)} ${pt(f.p)}"/>`;
    s += limb(f.p, f.l1, 'body') + limb(f.n, f.a1, 'body');
    s += `<circle class="head" cx="${X(f.h[0]).toFixed(1)}" cy="${f.h[1]}" r="5.2"/></svg>`;
    return s;
  }
  /**
   * Animierte Strichfigur (eigene SVG-Animation, kein Video):
   * Posen in Bewegung wechseln fließend zwischen zwei Stellungen, gehaltene Posen „atmen“ sanft.
   * Bei „Bewegung reduzieren“ (iPhone-Einstellung) bleibt die Figur still.
   */
  function figureAnim(f, f2, mirror = false, cls = '') {
    if (!f) return '';
    if (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) return figureSvg(f, mirror, cls);
    const breathe = !f2;
    if (breathe) {
      // Einatmen: Kopf und Brust heben sich leicht, Arme in der Luft gehen mit
      const up = (q, d) => [q[0], q[1] - d];
      const arm = (a) => (a[1][1] >= 88 ? a : [up(a[0], 0.9), up(a[1], 0.9)]);
      f2 = { ...f, h: up(f.h, 1.3), n: up(f.n, 1.3), a1: arm(f.a1), a2: arm(f.a2) };
    }
    const X = (x) => (mirror ? 100 - x : x);
    const pt = (q) => `${X(q[0]).toFixed(1)},${q[1].toFixed(1)}`;
    const dur = breathe ? '5s' : '3.6s';
    const spl = 'keyTimes="0;0.5;1" calcMode="spline" keySplines="0.45 0 0.55 1;0.45 0 0.55 1"';
    const anim = (attr, a, b) => `<animate attributeName="${attr}" values="${a};${b};${a}" dur="${dur}" repeatCount="indefinite" ${spl}/>`;
    const limb = (from, j, from2, j2, c) => { const a = `${pt(from)} ${pt(j[0])} ${pt(j[1])}`; const b = `${pt(from2)} ${pt(j2[0])} ${pt(j2[1])}`;
      return `<polyline class="${c}" points="${a}">${anim('points', a, b)}</polyline>`; };
    let s = `<svg viewBox="0 0 100 100" class="pose-fig ${cls}" aria-hidden="true"><line class="ground" x1="4" y1="91.5" x2="96" y2="91.5"/>`;
    if (f.wall) s += `<line class="ground" x1="${X(f.wall)}" y1="10" x2="${X(f.wall)}" y2="91.5"/>`;
    s += limb(f.n, f.a2, f2.n, f2.a2, 'far') + limb(f.p, f.l2, f2.p, f2.l2, 'far');
    const b1 = `${pt(f.h)} ${pt(f.n)} ${pt(f.p)}`; const b2 = `${pt(f2.h)} ${pt(f2.n)} ${pt(f2.p)}`;
    s += `<polyline class="body" points="${b1}">${anim('points', b1, b2)}</polyline>`;
    s += limb(f.p, f.l1, f2.p, f2.l1, 'body') + limb(f.n, f.a1, f2.n, f2.a1, 'body');
    s += `<circle class="head" cx="${X(f.h[0]).toFixed(1)}" cy="${f.h[1]}" r="5.2">${anim('cx', X(f.h[0]).toFixed(1), X(f2.h[0]).toFixed(1))}${anim('cy', f.h[1], f2.h[1])}</circle></svg>`;
    return s;
  }
  async function poses() {
    if (!state.poses) state.poses = (await api('yoga_poses')).poses;
    return state.poses;
  }

  // ------------------------------------------------------------------ Fenster-Ebenen (Bottom Sheet, Popover, Dialog)
  // Jede offene Ebene liegt im Browserverlauf: "Zurück" (auch die Wischgeste) schließt nur die Ebene,
  // nie die App. Schließen außerdem durch Tippen daneben, Escape, Schließen-Knopf, bei Sheets Wischen nach unten.
  const layers = [];
  function pushLayer(layer) {
    layers.push(layer);
    const st = history.state || {};
    if (st.d3stale) history.replaceState({ d3l: layers.length }, '');
    else history.pushState({ d3l: layers.length }, '');
  }
  function dropLayer(layer, viaHistory) {
    const i = layers.indexOf(layer);
    if (i < 0) return;
    layers.splice(i, 1);
    if (!viaHistory && history.state && history.state.d3l) history.replaceState({ d3stale: 1 }, '');
    const els = [layer.el, layer.bg].filter(Boolean);
    const animated = D3motionOn() && layer.anim;
    if (animated) {
      els.forEach((x) => x.classList.add('closing'));
      setTimeout(() => els.forEach((x) => x.remove()), 230);
    } else els.forEach((x) => x.remove());
    if (layer.onClose) try { layer.onClose(); } catch (e) { /* egal */ }
    if (layer.returnFocus && document.contains(layer.returnFocus)) try { layer.returnFocus.focus({ preventScroll: true }); } catch (e) { /* egal */ }
  }
  const D3motionOn = () => (document.documentElement.dataset.motion || 'voll') !== 'aus';
  window.addEventListener('popstate', (e) => {
    if (layers.length) { dropLayer(layers[layers.length - 1], true); return; }
    if (e.state && (e.state.d3stale || e.state.d3l)) history.back(); // übrig gebliebener Eintrag einer geschlossenen Ebene: überspringen
  });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && layers.length) { e.preventDefault(); dropLayer(layers[layers.length - 1], false); }
  });
  /** Wischen nach unten schließt ein Sheet (nur wenn es ganz oben ist; am iPad-Dialog aus) */
  function swipeToClose(el, close) {
    let y0 = null; let dy = 0; let t0 = 0; let id = null;
    el.addEventListener('pointerdown', (e) => {
      if (window.matchMedia('(min-width: 700px)').matches) return;
      if (e.target.closest('input, textarea, select, button, a, [contenteditable], .no-swipe')) return;
      if (el.scrollTop > 0 && !e.target.closest('.grab')) return;
      y0 = e.clientY; dy = 0; t0 = performance.now(); id = e.pointerId;
    });
    el.addEventListener('pointermove', (e) => {
      if (y0 === null || e.pointerId !== id) return;
      dy = Math.max(0, e.clientY - y0);
      if (dy > 6) { el.style.transition = 'none'; el.style.animation = 'none'; el.style.transform = `translate(-50%, ${dy}px)`; }
    });
    const end = (e) => {
      if (y0 === null || (e && e.pointerId !== id)) return;
      const v = dy / Math.max(1, performance.now() - t0);
      y0 = null;
      if (dy > 110 || (dy > 40 && v > 0.6)) { el.style.setProperty('--drag', dy + 'px'); el.style.transform = ''; el.style.transition = ''; el.style.animation = ''; close(); }
      else if (dy > 0) { el.style.transition = 'transform var(--dur-3) var(--ease-spring)'; el.style.transform = 'translate(-50%, 0)'; setTimeout(() => { el.style.transition = ''; }, 350); }
      dy = 0;
    };
    el.addEventListener('pointerup', end);
    el.addEventListener('pointercancel', end);
  }

  // ------------------------------------------------------------------ Bottom-Sheet (iPhone unten, ab 700 px als Fenster in der Mitte)
  function sheet(html, onMount, opts = {}) {
    const old = layers.find((l) => l.kind === 'sheet');
    if (old) { dropLayer(old, true); old.el.remove(); if (old.bg) old.bg.remove(); }
    const bg = document.createElement('div');
    bg.className = 'sheet-bg';
    const el = document.createElement('div');
    el.className = 'sheet';
    el.setAttribute('role', 'dialog');
    el.setAttribute('aria-modal', 'true');
    el.tabIndex = -1;
    el.innerHTML = `<div class="grab" aria-hidden="true"></div><button type="button" class="xbtn sheet-x" data-close aria-label="Schließen">${ico('x')}</button>${html}`;
    const h = el.querySelector('h2');
    if (h) { h.id = h.id || 'sh' + Date.now(); el.setAttribute('aria-labelledby', h.id); }
    document.body.append(bg, el);
    const layer = { kind: 'sheet', el, bg, anim: true, onClose: opts.onClose, returnFocus: document.activeElement };
    if (old) { layers.push(layer); history.replaceState({ d3l: layers.length }, ''); } else pushLayer(layer);
    const t0 = performance.now(); bg.addEventListener('click', () => { if (performance.now() - t0 > 400) dropLayer(layer, false); }); // Geister-Klick nach Touch ignorieren
    el.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', () => dropLayer(layer, false)));
    swipeToClose(el, () => dropLayer(layer, false));
    if (onMount) onMount(el);
    if (!el.contains(document.activeElement)) try { el.focus({ preventScroll: true }); } catch (e) { /* egal */ }
    return el;
  }
  function closeSheet() { layers.filter((l) => l.kind === 'sheet' || l.kind === 'pop').reverse().forEach((l) => dropLayer(l, false)); }

  // ------------------------------------------------------------------ Popover (am iPad/Desktop direkt am Element, am iPhone als Sheet)
  function popover(anchor, html, onMount, opts = {}) {
    if (!window.matchMedia('(min-width: 700px)').matches && !opts.always) return sheet(html, onMount, opts);
    layers.filter((l) => l.kind === 'pop').forEach((l) => dropLayer(l, true));
    const bg = document.createElement('div');
    bg.className = 'popover-bg';
    const el = document.createElement('div');
    el.className = 'popover';
    el.setAttribute('role', 'dialog');
    el.tabIndex = -1;
    el.innerHTML = `<button type="button" class="xbtn sheet-x" data-close aria-label="Schließen" style="position:absolute;top:8px;right:8px">${ico('x')}</button>${html}`;
    document.body.append(bg, el);
    const r = anchor.getBoundingClientRect ? anchor.getBoundingClientRect() : anchor;
    const w = el.offsetWidth; const hh = el.offsetHeight; const vw = window.innerWidth; const vh = window.innerHeight;
    let left = r.right + 10; let origin = 'left';
    if (left + w > vw - 12) { left = r.left - w - 10; origin = 'right'; }
    if (left < 12) { left = Math.min(Math.max(12, r.left), vw - w - 12); origin = 'center'; }
    let top = Math.min(Math.max(12, r.top), vh - hh - 12);
    el.style.left = left + 'px'; el.style.top = top + 'px';
    el.style.setProperty('--origin', `${origin} ${Math.max(0, Math.min(hh, r.top - top + 12))}px`);
    const layer = { kind: 'pop', el, bg, anim: true, onClose: opts.onClose, returnFocus: document.activeElement };
    pushLayer(layer);
    const t0 = performance.now(); bg.addEventListener('click', () => { if (performance.now() - t0 > 400) dropLayer(layer, false); }); // Geister-Klick nach Touch ignorieren
    el.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', () => dropLayer(layer, false)));
    if (onMount) onMount(el);
    if (!el.contains(document.activeElement)) try { el.focus({ preventScroll: true }); } catch (e) { /* egal */ }
    return el;
  }

  // ------------------------------------------------------------------ Dialog – nur für wirklich Unumkehrbares
  function confirmDlg(title, text, okLabel = 'OK', { danger = true } = {}) {
    return new Promise((resolve) => {
      const bg = document.createElement('div'); bg.className = 'dlg-bg';
      const el = document.createElement('div'); el.className = 'dlg'; el.setAttribute('role', 'alertdialog'); el.setAttribute('aria-modal', 'true');
      el.innerHTML = `<h2>${esc(title)}</h2><p>${esc(text)}</p><div class="row"><button type="button" class="btn" data-no>Abbrechen</button><button type="button" class="btn ${danger ? 'danger' : 'primary'}" data-yes>${esc(okLabel)}</button></div>`;
      document.body.append(bg, el);
      let result = false;
      const layer = { kind: 'dlg', el, bg, anim: false, onClose: () => resolve(result), returnFocus: document.activeElement };
      pushLayer(layer);
      const t0 = performance.now(); bg.addEventListener('click', () => { if (performance.now() - t0 > 400) dropLayer(layer, false); }); // Geister-Klick nach Touch ignorieren
      el.querySelector('[data-no]').addEventListener('click', () => dropLayer(layer, false));
      el.querySelector('[data-yes]').addEventListener('click', () => { result = true; dropLayer(layer, false); });
      el.querySelector('[data-no]').focus();
    });
  }
  const topLayer = () => layers[layers.length - 1] || null;

  // ------------------------------------------------------------------ Kopfzeile mit Glocke, Coach, Profil
  function topbar() {
    const back = isRootRoute() ? '' : `<button class="topbtn tb-back" type="button" aria-label="Zurück">${ico('prev')}</button>`;
    return `<div class="topbar">${back}<a class="brand" href="#/heute" aria-label="dirks3n Startseite"><img src="assets/icons/icon-192.png" alt="" width="36" height="36">dirks3n</a><div class="acts">
      <a class="topbtn" href="#/mitteilungen" aria-label="Mitteilungen">${ico('bell')}${state.unread ? `<span class="badge">${state.unread}</span>` : ''}</a>
      <a class="topbtn" href="#/profil" aria-label="Profil">${ico('user')}</a></div></div>`;
  }

  /** Unternavigation innerhalb eines Tabs (z. B. Training: Übersicht / Mobility & Yoga) */
  function subnav(items, active) {
    return `<nav class="subnav">${items.map(([href, label]) => `<a href="${href}" class="${href === active ? 'on' : ''}">${esc(label)}</a>`).join('')}</nav>`;
  }
  // Update 14: Körper und Statistik sind ein Bereich
  const BODY_NAV = [['#/koerper', 'Überblick'], ['#/koerper/training', 'Training'], ['#/koerper/erholung', 'Erholung'], ['#/koerper/lernen', 'Lernen'], ['#/koerper/schlaf', 'Schlaf'], ['#/koerper/verlauf', 'Verlauf'], ['#/koerper/zusammenhaenge', 'Zusammenhänge & Muster']];
  const TRAINING_NAV = [['#/training', 'Heute'], ['#/yoga', 'Mobility'], ['#/training/plan', 'Plan'], ['#/training/laeufe', 'Läufe'], ['#/training/zonen', 'Lauf-Zonen'], ['#/training/kraft', 'Kraft'], ['#/training/last', 'Belastung & Erholung'], ['#/training/berichte', 'Wochenberichte']];

  // ------------------------------------------------------------------ Bildschirm anlassen (Yoga-Timer)
  let wakeLock = null;
  async function keepAwake(on) {
    try {
      if (on && 'wakeLock' in navigator && !wakeLock) { wakeLock = await navigator.wakeLock.request('screen'); wakeLock.addEventListener('release', () => { wakeLock = null; }); }
      if (!on && wakeLock) { await wakeLock.release(); wakeLock = null; }
    } catch (e) { /* nicht unterstützt */ }
  }

  // ------------------------------------------------------------------ Hell / Dunkel
  // Darstellung: Theme (dark/light/auto), Farbstil (bunt/ruhig), Animationen (voll/reduziert/aus), Dichte (luftig/kompakt)
  const PREFS = { theme: ['d3-theme16', 'auto'], motion: ['d3-motion', 'voll'], density: ['d3-density', 'luftig'] };
  const getPref = (k) => { try { return localStorage.getItem(PREFS[k][0]) || PREFS[k][1]; } catch (e) { return PREFS[k][1]; } };
  function applyTheme() {
    const t = getPref('theme');
    const eff = t === 'auto' ? (window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark') : t;
    const r = document.documentElement;
    r.setAttribute('data-theme', eff);
    r.setAttribute('data-motion', getPref('motion'));
    r.setAttribute('data-density', getPref('density'));
    // Statusleiste und Browserleiste passend zum Theme (ein Tag ohne media, damit die Wahl in der App gilt)
    document.querySelectorAll('meta[name="theme-color"][media]').forEach((m) => m.remove());
    let meta = document.querySelector('meta[name="theme-color"]');
    if (!meta) { meta = document.createElement('meta'); meta.name = 'theme-color'; document.head.appendChild(meta); }
    meta.setAttribute('content', eff === 'light' ? '#F2F1ED' : '#0E0E10');
    return t;
  }
  /** Einstellung setzen, sofort anwenden und (still) auf dem Server sichern */
  function setPref(k, v, sync = true) {
    if (!PREFS[k]) return;
    try { localStorage.setItem(PREFS[k][0], v); } catch (e) { /* privat */ }
    applyTheme();
    if (sync && state.csrf) post('ui_prefs', { [k]: v }).catch(() => { /* offline: bleibt lokal */ });
  }
  const setTheme = (t) => setPref('theme', t);
  /** Beim Start: Server-Einstellungen übernehmen (gleiches Aussehen auf iPhone und iPad) */
  function adoptPrefs(ui) {
    state.ui = ui || {};
    if (!ui) return;
    let changed = false;
    Object.keys(PREFS).forEach((k) => { if (ui[k] && ui[k] !== getPref(k)) { try { localStorage.setItem(PREFS[k][0], ui[k]); changed = true; } catch (e) { /* privat */ } } });
    if (changed) applyTheme();
  }
  window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => { applyTheme(); if (state.csrf) route(); });

  // ------------------------------------------------------------------ Nach unten ziehen = aktualisieren
  (function pullToRefresh() {
    let startY = null; let pulled = 0;
    const ind = () => document.getElementById('ptr');
    window.addEventListener('touchstart', (e) => { if (window.scrollY <= 0 && state.onRefresh && !document.querySelector('.sheet, .yoga-player')) startY = e.touches[0].clientY; }, { passive: true });
    window.addEventListener('touchmove', (e) => {
      if (startY == null) return;
      pulled = e.touches[0].clientY - startY;
      const el = ind();
      if (el) { el.classList.toggle('show', pulled > 30); el.textContent = pulled > 80 ? 'Loslassen zum Aktualisieren' : 'Zum Aktualisieren ziehen'; }
    }, { passive: true });
    window.addEventListener('touchend', () => {
      const el = ind();
      if (startY != null && pulled > 80 && state.onRefresh) { if (el) el.innerHTML = '<span class="spinner" style="width:16px;height:16px;border-width:2px"></span>'; state.onRefresh(); }
      else if (el) el.classList.remove('show');
      startY = null; pulled = 0;
    });
  })();

  // ------------------------------------------------------------------ Login
  function renderLogin(hasUser = true) {
    destroyCharts();
    $tabbar.hidden = true;
    $app.innerHTML = `
      <div class="login fade-in">
        <div class="wordmark">dirks<span>3</span>n</div>
        <p class="tagline">Trainiere klug. Erhole dich besser.</p>
        ${hasUser ? '' : '<p class="error">Noch kein Benutzer angelegt – bitte zuerst <a href="setup.php">die Einrichtung</a> abschließen.</p>'}
        <form id="loginForm" class="card">
          <label class="field"><span>Benutzername</span><input name="username" autocomplete="username" autocapitalize="none" required></label>
          <label class="field"><span>Passwort</span><input name="password" type="password" autocomplete="current-password" required></label>
          <div id="loginErr" class="error" hidden></div>
          <button class="btn primary block" type="submit">Anmelden</button>
        </form>
      </div>`;
    document.getElementById('loginForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      const f = new FormData(e.target);
      const err = document.getElementById('loginErr');
      err.hidden = true;
      try {
        const r = await api('login', { method: 'POST', body: { username: f.get('username'), password: f.get('password') } });
        state.csrf = r.csrf;
        const sess = await api('session');
        adoptPrefs(sess.ui);
        if (sess.needsGoals) location.hash = '#/ziele/chat';
        else if (!location.hash || location.hash === '#/') location.hash = '#/heute';
        route();
      } catch (ex) {
        err.textContent = ex.message;
        err.hidden = false;
      }
    });
  }

  // ------------------------------------------------------------------ Navigation (Tab-Leiste unten / Seitenleiste ab 700 px)
  // Eine Liste für beide Formen. TEIL 2 ändert hier nur die Einträge.
  // Update 13 (A6): Heute, Lernen, Training, Körper, Kalender, Coach, Statistik. iPhone: 4 Tabs + „Mehr“ (Rest im Blatt), iPad: alles in der Seitenleiste.
  // Update 16: fünf Haupttabs Heute, Lernen, Training, Körper, Mehr. iPad-Seitenleiste zeigt zusätzlich die wichtigsten Mehr-Einträge.
  const NAV = [
    { tab: 'heute', href: '#/heute', label: 'Heute', icon: 'home' },
    { tab: 'lernen', href: '#/lernen', label: 'Lernen', icon: 'book' },
    { tab: 'training', href: '#/training', label: 'Training', icon: 'dumbbell' },
    { tab: 'koerper', href: '#/koerper', label: 'Körper', icon: 'heart' },
    { tab: 'mehr', href: '#/mehr', label: 'Mehr', icon: 'grid' },
  ];
  const NAV_SIDE = [
    { tab: 'kalender', href: '#/kalender', label: 'Kalender', icon: 'calendar' },
    { tab: 'coach', href: '#/coach', label: 'Coach', icon: 'chat' },
    { tab: 'ziele', href: '#/ziele', label: 'Ziele', icon: 'target' },
    { tab: 'gewohnheiten', href: '#/gewohnheiten', label: 'Habits', icon: 'habit' },
  ];
  const NAV_FOOT = [
    { tab: 'profil', href: '#/profil', label: 'Einstellungen', icon: 'settings' },
  ];
  // Seite -> Haupttab (unten). Alles aus „Mehr“ markiert unten „Mehr“, in der Seitenleiste den eigenen Eintrag.
  const TAB_OF = { heute: 'heute', lernen: 'lernen', einstufung: 'lernen', training: 'training', yoga: 'training', koerper: 'koerper', statistik: 'koerper', tag: 'koerper',
    mehr: 'mehr', kalender: 'mehr', wochenplanung: 'mehr', coach: 'mehr', ziele: 'mehr', gewohnheiten: 'mehr', profil: 'mehr', einstellungen: 'mehr', mitteilungen: 'mehr', essen: 'mehr', ernaehrung: 'mehr', styleguide: 'mehr', tagebuch: 'mehr' };
  const SIDE_OF = { kalender: 'kalender', wochenplanung: 'kalender', coach: 'coach', ziele: 'ziele', gewohnheiten: 'gewohnheiten', profil: 'profil', einstellungen: 'profil' };
  const AREA_OF = {};
  const WIDE = { heute: 1, kalender: 1, wochenplanung: 1, statistik: 1, koerper: 1, styleguide: 1 }; // dürfen auf großen Bildschirmen breit werden
  const navItem = (n, i, cls = '') => `<a class="nav-i${cls}" href="${n.href}" data-tab="${n.tab}" title="${esc(n.label)}" ${i < 9 ? `aria-keyshortcuts="Meta+${i + 1}"` : ''}><i class="nav-c">${ico(n.icon)}</i><span>${esc(n.label)}</span></a>`;
  function buildNav() {
    $tabbar.innerHTML = `<a class="nav-brand" href="#/heute" aria-label="dirks3n Startseite"><img src="assets/icons/icon-192.png" alt="" width="36" height="36"><span>dirks3n</span></a>
      <div class="nav-items">${NAV.map((n, i) => navItem(n, i, n.tab === 'mehr' ? ' nav-mehr' : '')).join('')}</div>
      <div class="nav-sec">Mehr</div>
      <div class="nav-items nav-side">${NAV_SIDE.map((n) => navItem(n, 99, ' nav-more-item')).join('')}</div>
      <div class="nav-foot">${NAV_FOOT.map((n) => navItem(n, 99, ' nav-more-item')).join('')}
        <button type="button" class="nav-toggle" id="navToggle" aria-label="Seitenleiste ein- oder ausklappen">${ico('sidebar')}<span>Einklappen</span></button></div>`;
    $tabbar.addEventListener('click', (e) => {
      const a = e.target.closest('a.nav-i');
      if (!a) return;
      // Tipp auf den aktiven Bereich: nach oben bzw. zur Startansicht des Bereichs
      if (a.classList.contains('active')) {
        if (location.hash === a.getAttribute('href')) { e.preventDefault(); window.scrollTo({ top: 0, behavior: D3motion() ? 'smooth' : 'auto' }); }
      }
    });
    document.getElementById('navToggle').addEventListener('click', () => {
      const open = document.documentElement.dataset.side !== 'open';
      try { localStorage.setItem('d3-side', open ? 'open' : 'closed'); } catch (e) { /* privat */ }
      applySide();
    });
  }
  const D3motion = () => (document.documentElement.dataset.motion || 'voll') === 'voll' && !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  /** Seitenleiste: gespeicherte Wahl, sonst ab 1100 px offen, darunter eingeklappt */
  function applySide() {
    let v = null; try { v = localStorage.getItem('d3-side'); } catch (e) { /* privat */ }
    const open = v ? v === 'open' : window.innerWidth >= 1100;
    document.documentElement.dataset.side = open ? 'open' : 'closed';
    const t = document.querySelector('#navToggle span'); if (t) t.textContent = open ? 'Einklappen' : 'Ausklappen';
    requestAnimationFrame(moveNavInd);
    setTimeout(moveNavInd, 340);
  }
  function moveNavInd() {
    const ind = $tabbar.querySelector('.nav-ind');
    const on = [...$tabbar.querySelectorAll('.nav-items .nav-i.active')].find((x) => x.offsetParent !== null);
    if (!ind) return;
    if (!on) { ind.style.opacity = '0'; return; }
    ind.style.opacity = '1';
    ind.style.setProperty('--ind-c', getComputedStyle(on).getPropertyValue('--accent'));
    if (window.innerWidth >= 700) { ind.style.width = ''; ind.style.transform = `translateY(${on.offsetTop}px)`; }
    else { ind.style.width = on.offsetWidth + 'px'; ind.style.transform = `translateX(${on.offsetLeft}px)`; }
  }
  window.addEventListener('resize', () => { clearTimeout(moveNavInd._t); moveNavInd._t = setTimeout(applySide, 120); });
  function setActiveNav(tab, page) {
    const side = SIDE_OF[page] || '';
    $tabbar.querySelectorAll('a.nav-i').forEach((a) => {
      const t = a.dataset.tab;
      // Seitenleiste (iPad): eigener Eintrag hat Vorrang; unten (iPhone) markiert .active-m den Tab „Mehr“
      a.classList.toggle('active', side ? t === side : t === tab);
      a.classList.toggle('active-m', t === 'mehr' && tab === 'mehr');
      if (a.classList.contains('active')) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
    });
  }
  function navBadge(tab, n) {
    const a = $tabbar.querySelector(`a.nav-i[data-tab="${tab}"]`);
    if (!a) return;
    let b = a.querySelector('.nav-badge');
    if (!n) { if (b) b.remove(); return; }
    if (!b) { b = document.createElement('span'); b.className = 'nav-badge'; a.appendChild(b); }
    b.textContent = n > 9 ? '9+' : String(n);
  }
  // Tastenkürzel (iPad mit Tastatur, Mac): Cmd/Strg + 1…6 wechselt den Bereich
  document.addEventListener('keydown', (e) => {
    if (!(e.metaKey || e.ctrlKey) || e.altKey || !state.csrf || $tabbar.hidden) return;
    const k = parseInt(e.key, 10);
    if (k >= 1 && k <= NAV.length) { e.preventDefault(); location.hash = NAV[k - 1].href; }
  });

  // ------------------------------------------------------------------ Router
  // ------------------------------------------------------------------ Raus kommt man überall (3b)
  const ROOTS = new Set(['', '#', '#/', '#/heute', '#/training', '#/lernen', '#/kalender', '#/statistik', '#/koerper', '#/coach', '#/profil', '#/mehr']);
  function isRootRoute() { return ROOTS.has(location.hash); }
  const trail = [];   // eigene Verlaufsliste: weiß, ob „Zurück“ in der App bleibt
  function noteTrail(h) {
    if (trail.length > 1 && trail[trail.length - 2] === h) trail.pop(); else if (trail[trail.length - 1] !== h) trail.push(h);
    if (trail.length > 50) trail.shift();
  }
  /** Zurück: im App-Verlauf, sonst zur Startseite des Tabs (nie aus der App heraus) */
  function goBack() {
    if (topLayer()) { closeSheet(); return; }
    if (trail.length > 1) { history.back(); return; }
    const tab = TAB_OF[(location.hash.replace(/^#\/?/, '').split('/')[0]) || 'heute'] || 'heute';
    const n = NAV.concat(NAV_FOOT).find((x) => x.tab === tab);
    location.hash = n ? n.href : '#/heute';
  }
  document.addEventListener('click', (e) => { if (e.target.closest('.tb-back')) { e.preventDefault(); goBack(); } });
  // Wischen vom linken Rand nach rechts = Zurück (wie in iOS-Apps; die Home-Bildschirm-App hat das sonst nicht)
  (function edgeSwipe() {
    let x0 = null; let y0 = 0;
    document.addEventListener('touchstart', (e) => {
      const t = e.touches[0];
      x0 = (e.touches.length === 1 && t.clientX <= 20 && !$tabbar.hidden) ? t.clientX : null; y0 = t.clientY;
    }, { passive: true });
    document.addEventListener('touchend', (e) => {
      if (x0 == null) return;
      const t = e.changedTouches[0]; const dx = t.clientX - x0; const dy = Math.abs(t.clientY - y0);
      x0 = null;
      if (dx > 80 && dy < 60 && (topLayer() || !isRootRoute())) goBack();
    }, { passive: true });
  })();

  async function route() {
    const parts = (location.hash.replace('#/', '') || 'heute').split('?')[0].split('/').map(decodeURIComponent);
    const prevHash = state.curHash;
    state.curHash = location.hash;
    noteTrail(location.hash);
    destroyCharts();
    closeSheet();
    state.onRefresh = null;
    if (route._cleanup) { try { route._cleanup(); } catch (e) { /* egal */ } route._cleanup = null; }
    if (!$tabbar.firstChild) { buildNav(); applySide(); }
    $tabbar.hidden = false;
    const fn = routes[parts[0]] || routes.heute;
    const swap = () => {
      document.body.dataset.area = AREA_OF[parts[0]] || '';
      $app.classList.toggle('wide', !!WIDE[parts[0]]);
      setActiveNav(TAB_OF[parts[0]] || '', parts[0]);
      window.scrollTo(0, 0);
      return fn(parts.slice(1));
    };
    let p;
    try {
      const vt = prevHash && prevHash !== location.hash && D3motion() && document.startViewTransition && !document.hidden;
      if (vt) {
        // Nur der Wechsel bis zum ersten Zeichnen (meist Skeleton) wird überblendet, das Laden danach nicht
        const t = document.startViewTransition(() => { p = swap(); });
        t.ready.catch(() => {}); t.finished.catch(() => {}); // übersprungene Überblendung (schnelles Wechseln) ist kein Fehler
        await t.updateCallbackDone.catch(() => {});
      } else {
        $app.classList.remove('page-in'); void $app.offsetWidth; $app.classList.add('page-in');
        p = swap();
      }
      await p;
      if ($app.querySelector('.backlink, .backbtn')) $app.querySelectorAll('.tb-back').forEach((b) => b.remove()); // Seite hat schon ein eigenes Zurück
    } catch (e) {
      $app.innerHTML = `${topbar()}<div class="state err"><span class="ib">${ico('warn')}</span><b>Das hat nicht geklappt</b><p>${esc(e.message)}</p>
        <button class="btn sm" id="retryRoute">${ico('refresh', 'sm')}Nochmal versuchen</button></div>`;
      const r = document.getElementById('retryRoute'); if (r) r.onclick = () => route();
    }
    hideSplash();
  }
  function hideSplash() {
    const sp = document.getElementById('splash');
    if (sp && !sp.classList.contains('out')) { sp.classList.add('out'); setTimeout(() => sp.remove(), 400); }
  }
  /** Ansicht registrieren; cleanup wird beim Verlassen aufgerufen */
  const register = (name, fn) => { routes[name] = fn; };
  const onLeave = (fn) => { const prev = route._cleanup; route._cleanup = prev ? () => { try { prev(); } finally { fn(); } } : fn; }; // mehrere Aufräum-Funktionen je Seite

  async function boot() {
    applyTheme();
    setTimeout(hideSplash, 1200); // spätestens nach 1,2 s weg
    try {
      const s = await api('session');
      state.csrf = s.csrf;
      adoptPrefs(s.ui);
      // Veraltete App-Dateien (iPhone-Zwischenspeicher): einmal frisch laden
      if (s.v && s.v !== APP_V && !sessionStorage.getItem('d3-reloaded-' + s.v)) {
        sessionStorage.setItem('d3-reloaded-' + s.v, '1');
        try { const r = await navigator.serviceWorker?.getRegistration(); if (r) await r.update(); } catch (e) { /* egal */ }
        location.reload(); return;
      }
      if (!s.loggedIn) return renderLogin(s.hasUser);
      if (s.needsGoals) { location.hash = '#/ziele/chat'; route(); return; }
      if (!location.hash) location.hash = '#/heute';
      route();
    } catch (e) {
      $app.innerHTML = `<div class="card">Server nicht erreichbar: ${esc(e.message)}</div>`;
    }
  }

  window.addEventListener('hashchange', () => {
    if (!state.csrf) return;
    // Vollbild-Ansicht (Yoga-Player, Einstufungstest): Zurück-Geste darf die Adresse nicht unbemerkt ändern
    if ($tabbar.hidden) { if (state.curHash && location.hash !== state.curHash) history.replaceState(null, '', state.curHash); return; }
    if (location.hash === '#/heute') state.day = null;
    route();
  });

  // Beim Zurückkehren in die App die Heute-Ansicht auffrischen (höchstens jede Minute)
  document.addEventListener('visibilitychange', () => {
    // Nach längerer Pause: neue Version auf dem Server? Dann Hinweis zum Neuladen
    if (document.visibilityState === 'visible' && state.csrf && Date.now() - (state.vCheck || 0) > 30 * 60000) {
      state.vCheck = Date.now();
      fetch('api.php?a=session', { credentials: 'same-origin' }).then((r) => r.json()).then((s) => {
        if (s.csrf) state.csrf = s.csrf;
        if (s.v && s.v !== APP_V && !document.getElementById('vBanner')) {
          const b = document.createElement('button');
          b.id = 'vBanner'; b.className = 'v-banner'; b.textContent = 'Neue Version verfügbar – tippen zum Aktualisieren';
          b.onclick = async () => { try { const r = await navigator.serviceWorker?.getRegistration(); if (r) await r.update(); } catch (e) { /* egal */ } location.reload(); };
          document.body.appendChild(b);
        }
      }).catch(() => {});
    }
    if (document.visibilityState === 'visible' && (location.hash === '#/heute' || !location.hash) && state.csrf && !$tabbar.hidden) {
      if (Date.now() - (route._last || 0) > 60000) { route._last = Date.now(); route(); }
    }
  });

  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('sw.js').catch(() => {});
    navigator.serviceWorker.addEventListener('message', (e) => { if (e.data && e.data.url) location.hash = e.data.url.replace(/^.*#/, '#'); });
  }

  // ------------------------------------------------------------------ Formeln (KaTeX, lokal, erst bei Bedarf geladen)
  let katexLoading = null;
  function loadKatex() {
    if (window.renderMathInElement) return Promise.resolve();
    if (katexLoading) return katexLoading;
    const add = (tag, attrs) => new Promise((ok, bad) => { const el = document.createElement(tag); Object.assign(el, attrs); el.onload = ok; el.onerror = bad; document.head.appendChild(el); });
    katexLoading = add('link', { rel: 'stylesheet', href: 'assets/vendor/katex/katex.min.css?v=0.16.11' })
      .then(() => add('script', { src: 'assets/vendor/katex/katex.min.js?v=0.16.11' }))
      .then(() => add('script', { src: 'assets/vendor/katex/auto-render.min.js?v=0.16.11' }))
      .catch(() => { katexLoading = null; });
    return katexLoading;
  }
  /** Rendert $…$ und $$…$$ in einem Element (z. B. Karteikarte, Frage) */
  async function math(el) {
    if (!el || !/\$|\\\(|\\\[/.test(el.textContent)) return;
    await loadKatex();
    if (!window.renderMathInElement) return;
    try {
      window.renderMathInElement(el, { delimiters: [{ left: '$$', right: '$$', display: true }, { left: '$', right: '$', display: false }, { left: '\\(', right: '\\)', display: false }, { left: '\\[', right: '\\]', display: true }], throwOnError: false });
    } catch (e) { /* Formel bleibt als Text stehen */ }
  }

  // ------------------------------------------------------------------ Konfetti (Level-up, Abzeichen)
  /** Update 13: kein Vollbild-Konfetti mehr – stattdessen der dezente Meilenstein-Effekt (Ring leuchtet, kleine Partikel) */
  function confetti() {
    const el = document.querySelector('#app .done-card, #app .bnum, #app .card, #app .page-h');
    if (window.D3 && window.D3.milestone && el) window.D3.milestone(el);
  }


  window.D3 = {
    math, confetti,
    subnav, TRAINING_NAV, BODY_NAV,
    $app, $tabbar, state, esc, fmt, hm, isoDay, parseDay, addDays, today, dayLabel, signed, mmss, kg, WD, relTime, toast, api, post, spin,
    ico, KIND, TYPE_ICON, TYPE_LABEL, BLOCK_ICON, srcLabel, C, css, alpha, statusOf, destroyCharts, chartDefaults, baseOptions, chart,
    sparkline, tile, figureSvg, figureAnim, scale, scoreTxt, scoreCls, scoreBadge, poses, sheet, closeSheet, popover, notice, noticeHtml, keyboard, confirmDlg, topLayer, topbar, goBack, keepAwake, applyTheme, setTheme, setPref, getPref, renderLogin, route, register, onLeave, boot, NAV, navBadge, setActiveNav,
  };
  document.addEventListener('DOMContentLoaded', () => boot());
})();
