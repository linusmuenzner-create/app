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

  function toast(msg, ms = 3200) {
    $toast.textContent = msg;
    $toast.hidden = false;
    clearTimeout(toast._t);
    toast._t = setTimeout(() => { $toast.hidden = true; }, ms);
  }

  const APP_V = 26; // gleiche Zahl wie D3_APP_VERSION (PHP) und ?v= in index.html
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

  // ------------------------------------------------------------------ Icons (eigene Linien-Icons)
  const P = {
    prev: '<path d="M15 18l-6-6 6-6"/>',
    next: '<path d="M9 18l6-6-6-6"/>',
    up: '<path d="M6 15l6-6 6 6"/>',
    down: '<path d="M6 9l6 6 6-6"/>',
    refresh: '<path d="M20 11a8 8 0 1 0-2.3 5.7"/><path d="M20 4v7h-7"/>',
    check: '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
    info: '<circle cx="12" cy="12" r="8.5"/><path d="M12 11v5.5M12 7.8h.01"/>',
    x: '<path d="M6 6l12 12M18 6 6 18"/>',
    plus: '<path d="M12 5v14M5 12h14"/>',
    minus: '<path d="M5 12h14"/>',
    edit: '<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="M13.5 6.5l4 4"/>',
    trash: '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
    warn: '<path d="M12 9v4M12 17h.01"/><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/>',
    dash: '<path d="M6 12h12"/>',
    dumbbell: '<path d="M6.5 6.5v11M17.5 6.5v11M3.5 9v6M20.5 9v6M6.5 12h11"/>',
    run: '<circle cx="15" cy="4.5" r="2"/><path d="M8 21l3-6 3 2v5"/><path d="M6 12l3-3.5 4 1 3 3.5 3 .5"/><path d="M11 15l-1-6.5"/>',
    bolt: '<path d="M13 2 4 14h7l-1 8 9-12h-7l1-8z"/>',
    stretch: '<circle cx="12" cy="4.5" r="2"/><path d="M4 9.5c3 1 5.5 1.5 8 1.5s5-.5 8-1.5M12 11v4l-4 6M12 15l4 6"/>',
    lotus: '<circle cx="12" cy="5" r="2"/><path d="M12 8v5M6 11l6 2 6-2M4 19c2.5-3 5-4 8-4s5.5 1 8 4M7 19h10"/>',
    walk: '<circle cx="13" cy="4.5" r="2"/><path d="M10 21l2-6 3 2.5V21M8.5 13.5 10 8.5l3.5 1 2 3.5 2.5 1M10 8.5 7 11"/>',
    ball: '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5l3.6 2.6-1.4 4.3H9.8L8.4 10.1z"/><path d="M12 7.5V3.6M15.6 10.1l3.7-1.2M14.2 14.4l2.3 3.2M9.8 14.4l-2.3 3.2M8.4 10.1 4.7 8.9"/>',
    glove: '<path d="M8 20h8v-3l2-2.5V9a3 3 0 0 0-3-3h-1V5a2 2 0 0 0-2-2H9.5A2.5 2.5 0 0 0 7 5.5V13l-1.5-1.5a1.8 1.8 0 0 0-2.5 2.5L8 19z"/><path d="M7 10h8"/>',
    jump: '<circle cx="12" cy="4" r="2"/><path d="M12 7v6M7 9l5 2 5-2M9 21l3-8 3 8"/><path d="M4 21h4M16 21h4"/>',
    bars: '<path d="M4 10v4M8 7v10M12 4v16M16 8v8M20 11v2"/>',
    moon: '<path d="M20 14.5A8.5 8.5 0 1 1 9.5 4a7 7 0 0 0 10.5 10.5z"/>',
    sun: '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
    heart: '<path d="M12 20s-7.5-4.4-9.2-9.2C1.6 7.4 3.8 4 7.2 4c2 0 3.6 1.1 4.8 2.8C13.2 5.1 14.8 4 16.8 4c3.4 0 5.6 3.4 4.4 6.8C19.5 15.6 12 20 12 20z"/>',
    pulse: '<path d="M2 12h4l2.5-6 4 12 3-8 1.5 2H22"/>',
    wave: '<path d="M2 12c2.5 0 2.5-6 5-6s2.5 12 5 12 2.5-12 5-12 2.5 6 5 6"/>',
    lungs: '<path d="M12 4v8M12 12c-1 1-2 1.5-3 1.5M12 12c1 1 2 1.5 3 1.5"/><path d="M8.5 7C5 8 3 13 3.5 18c.2 1.6 2 2 3.5 1.5L9 18.5V9.5C9 8 8.9 7 8.5 7zM15.5 7c3.5 1 5.5 6 5 11-.2 1.6-2 2-3.5 1.5L15 18.5V9.5c0-1.5.1-2.5.5-2.5z"/>',
    drop: '<path d="M12 3c3 4 6 7.5 6 11a6 6 0 0 1-12 0c0-3.5 3-7 6-11z"/>',
    thermo: '<path d="M10 14V5a2 2 0 0 1 4 0v9a4 4 0 1 1-4 0z"/><path d="M12 9v7"/>',
    steps: '<path d="M8.5 3.5c1.7 0 2.8 1.8 2.8 4.2 0 2-1 3.3-2.8 3.3S5.7 9.7 5.7 7.7c0-2.4 1.1-4.2 2.8-4.2zM6.2 13.2l4.6-.5.4 2.6c.3 1.6-.7 2.9-2.2 3s-2.6-1-2.8-2.5z"/><path d="M15.5 6.5c1.7 0 2.8 1.8 2.8 4.2 0 2-1 3.3-2.8 3.3s-2.8-1.3-2.8-3.3c0-2.4 1.1-4.2 2.8-4.2zM13.2 16.2l4.6-.5.4 2.6c.3 1.6-.7 2.9-2.2 3s-2.6-1-2.8-2.5z"/>',
    flame: '<path d="M12 22c4 0 7-2.8 7-6.8 0-4.5-4-7-4.6-11.2C11 6 8.8 9 9.5 12.5 7.8 11.7 7 10 7 8.5 5.6 10 5 12.3 5 15.2 5 19.2 8 22 12 22z"/>',
    scale: '<rect x="3" y="3" width="18" height="18" rx="5"/><path d="M8.5 9.5a5 5 0 0 1 7 0L13 12.5"/>',
    calendar: '<rect x="3.5" y="5" width="17" height="15.5" rx="3"/><path d="M3.5 10h17M8 3v4M16 3v4"/>',
    clock: '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
    timer: '<circle cx="12" cy="13" r="8"/><path d="M12 9v4l2.5 1.5M9.5 2.5h5"/>',
    gauge: '<path d="M4 17a8 8 0 1 1 16 0"/><path d="M12 17l4-5"/>',
    watch: '<rect x="6.5" y="6" width="11" height="12" rx="3"/><path d="M9 6V3h6v3M9 18v3h6v-3"/><path d="M12 10v2.5l1.5 1"/>',
    link: '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>',
    unlink: '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1M3 3l18 18"/>',
    target: '<circle cx="12" cy="12" r="8.5"/><circle cx="12" cy="12" r="4.5"/><circle cx="12" cy="12" r=".8"/>',
    phone: '<rect x="6.5" y="2.5" width="11" height="19" rx="2.5"/><path d="M11 18.5h2"/>',
    camera: '<path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/>',
    bowl: '<path d="M3 11h18a9 9 0 0 1-18 0z"/><path d="M9 7c0-1.5 1.5-1.5 1.5-3M14 7c0-1.5 1.5-1.5 1.5-3"/>',
    search: '<circle cx="11" cy="11" r="6.5"/><path d="M20 20l-4.2-4.2"/>',
    list: '<path d="M9 6h11M9 12h11M9 18h11M4.5 6h.01M4.5 12h.01M4.5 18h.01"/>',
    medal: '<circle cx="12" cy="15" r="5"/><path d="M8.5 3h7l-2 7.3M10.5 10.3 8.5 3"/>',
    spark: '<path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8z"/>',
    server: '<rect x="3.5" y="4" width="17" height="7" rx="2"/><rect x="3.5" y="13" width="17" height="7" rx="2"/><path d="M7.5 7.5h.01M7.5 16.5h.01"/>',
    logout: '<path d="M15 4h3a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-3M10 16l-4-4 4-4M6 12h10"/>',
    bell: '<path d="M6 16V11a6 6 0 1 1 12 0v5l1.5 2h-15z"/><path d="M10 20.5a2 2 0 0 0 4 0"/>',
    chat: '<path d="M4 6.5A2.5 2.5 0 0 1 6.5 4h11A2.5 2.5 0 0 1 20 6.5v8a2.5 2.5 0 0 1-2.5 2.5H10l-4.5 3.5V17A2.5 2.5 0 0 1 4 14.5z"/><path d="M8.5 9.5h7M8.5 12.5h4.5"/>',
    user: '<circle cx="12" cy="8" r="4"/><path d="M4 21c1.6-4 4.6-6 8-6s6.4 2 8 6"/>',
    habit: '<circle cx="12" cy="12" r="8.5"/><path d="M8 12.3l2.8 2.7L16.5 9"/>',
    play: '<path d="M7 4.5v15l12-7.5z"/>',
    pause: '<path d="M8 5v14M16 5v14"/>',
    skip: '<path d="M5 5l10 7-10 7zM19 5v14"/>',
    back: '<path d="M19 5 9 12l10 7zM5 5v14"/>',
    upload: '<path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v3a1.5 1.5 0 0 0 1.5 1.5h13A1.5 1.5 0 0 0 20 19v-3"/>',
    trophy: '<path d="M8 4h8v5a4 4 0 0 1-8 0z"/><path d="M8 6H5a3 3 0 0 0 3 4M16 6h3a3 3 0 0 1-3 4M12 13v4M8.5 20.5h7M10 17h4v3.5h-4z"/>',
    flag: '<path d="M5 21V4M5 4h11l-2 4 2 4H5"/>',
    chart: '<path d="M4 20V11M10 20V5M16 20v-6M21 20H3"/>',
    book: '<path d="M4 5.5A1.5 1.5 0 0 1 5.5 4H11v16H5.5A1.5 1.5 0 0 1 4 18.5zM20 5.5A1.5 1.5 0 0 0 18.5 4H13v16h5.5a1.5 1.5 0 0 0 1.5-1.5z"/>',
    leaf: '<path d="M5 19c0-8 5-13 15-14-1 10-6 15-14 15"/><path d="M5 19c3-4 6-7 10-9"/>',
    snow: '<path d="M12 3v18M4.2 7.5l15.6 9M4.2 16.5l15.6-9"/><path d="M9.5 4.5 12 6l2.5-1.5M9.5 19.5 12 18l2.5 1.5"/>',
    tooth: '<path d="M7 4c-2.2 0-3.5 1.8-3 4.5.4 2.2 1.5 3.4 2 6 .4 2.4.8 5.5 2.2 5.5 1.6 0 1.4-4.5 3.8-4.5s2.2 4.5 3.8 4.5c1.4 0 1.8-3.1 2.2-5.5.5-2.6 1.6-3.8 2-6 .5-2.7-.8-4.5-3-4.5-1.8 0-3 1-5 1s-3.2-1-5-1z"/>',
    pill: '<rect x="3" y="8.5" width="18" height="7" rx="3.5" transform="rotate(-35 12 12)"/><path d="M9.6 8.6l4.8 6.8"/>',
    lock: '<rect x="5" y="10.5" width="14" height="10" rx="2.5"/><path d="M8 10.5V8a4 4 0 0 1 8 0v2.5"/>',
    star: '<path d="M12 3.5l2.6 5.3 5.9.9-4.3 4.1 1 5.8L12 16.9l-5.2 2.7 1-5.8L3.5 9.7l5.9-.9z"/>',
    thumbup: '<path d="M7 11v9H4v-9zM7 11l4-7c1.5 0 2.5 1 2.2 2.6L12.6 10H18a2 2 0 0 1 2 2.3l-1.2 6A2 2 0 0 1 16.8 20H7"/>',
    thumbdown: '<path d="M7 13V4H4v9zM7 13l4 7c1.5 0 2.5-1 2.2-2.6L12.6 14H18a2 2 0 0 0 2-2.3l-1.2-6A2 2 0 0 0 16.8 4H7"/>',
    home: '<path d="M4 11 12 4l8 7v8.5a1.5 1.5 0 0 1-1.5 1.5H15v-6H9v6H5.5A1.5 1.5 0 0 1 4 19.5z"/>',
    undo: '<path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>',
    swap: '<path d="M7 4 3 8l4 4M3 8h14M17 20l4-4-4-4M21 16H7"/>',
    shield: '<path d="M12 3 4.5 6v5.5c0 4.6 3.2 8.2 7.5 9.5 4.3-1.3 7.5-4.9 7.5-9.5V6z"/>',
  };
  const ico = (name, cls = '') => `<svg class="ico ${cls}" viewBox="0 0 24 24" aria-hidden="true">${P[name] || ''}</svg>`;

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

  // ------------------------------------------------------------------ Bottom-Sheet
  function sheet(html, onMount) {
    closeSheet();
    const bg = document.createElement('div');
    bg.className = 'sheet-bg';
    const el = document.createElement('div');
    el.className = 'sheet';
    el.setAttribute('role', 'dialog');
    el.innerHTML = `<div class="grab"></div>${html}`;
    document.body.append(bg, el);
    bg.addEventListener('click', closeSheet);
    el.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', closeSheet));
    if (onMount) onMount(el);
    return el;
  }
  function closeSheet() { document.querySelectorAll('.sheet, .sheet-bg').forEach((x) => x.remove()); }

  // ------------------------------------------------------------------ Kopfzeile mit Glocke, Coach, Profil
  function topbar() {
    return `<div class="topbar"><div class="brand">dirks<span>3</span>n</div><div class="acts">
      <a class="topbtn" href="#/mitteilungen" aria-label="Mitteilungen">${ico('bell')}${state.unread ? `<span class="badge">${state.unread}</span>` : ''}</a>
      <a class="topbtn" href="#/profil" aria-label="Profil">${ico('user')}</a></div></div>`;
  }

  /** Unternavigation innerhalb eines Tabs (z. B. Training: Übersicht / Mobility & Yoga) */
  function subnav(items, active) {
    return `<nav class="subnav">${items.map(([href, label]) => `<a href="${href}" class="${href === active ? 'on' : ''}">${esc(label)}</a>`).join('')}</nav>`;
  }
  const TRAINING_NAV = [['#/training', 'Heute'], ['#/training/verein', 'Verein'], ['#/training/woche', 'Woche'], ['#/training/plan', 'Plan'], ['#/training/uebungen', 'Übungen'], ['#/training/verlauf', 'Verlauf'], ['#/yoga', 'Mobility']];

  // ------------------------------------------------------------------ Bildschirm anlassen (Yoga-Timer)
  let wakeLock = null;
  async function keepAwake(on) {
    try {
      if (on && 'wakeLock' in navigator && !wakeLock) { wakeLock = await navigator.wakeLock.request('screen'); wakeLock.addEventListener('release', () => { wakeLock = null; }); }
      if (!on && wakeLock) { await wakeLock.release(); wakeLock = null; }
    } catch (e) { /* nicht unterstützt */ }
  }

  // ------------------------------------------------------------------ Hell / Dunkel
  function applyTheme() {
    let t = 'dark'; // Standard: dunkel (Stil B)
    try { t = localStorage.getItem('d3-theme') || 'dark'; } catch (e) { /* privat */ }
    const eff = t === 'auto' ? (window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark') : t;
    document.documentElement.setAttribute('data-theme', eff);
    const meta = document.querySelector('meta[name="theme-color"]');
    if (meta) meta.setAttribute('content', css('--bg') || '#0a0e13');
    return t;
  }
  function setTheme(t) {
    try { localStorage.setItem('d3-theme', t); } catch (e) { /* privat */ }
    applyTheme();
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
        if (sess.needsGoals) location.hash = '#/ziele';
        else if (!location.hash || location.hash === '#/') location.hash = '#/heute';
        route();
      } catch (ex) {
        err.textContent = ex.message;
        err.hidden = false;
      }
    });
  }

  // ------------------------------------------------------------------ Router
  const TAB_OF = { heute: 'heute', training: 'training', yoga: 'training', kalender: 'kalender', statistik: 'statistik', tag: 'statistik', gewohnheiten: 'heute', lernen: 'lernen', einstufung: 'lernen', wochenplanung: 'kalender', coach: 'coach', ernaehrung: 'heute', essen: 'heute' };

  async function route() {
    const parts = (location.hash.replace('#/', '') || 'heute').split('?')[0].split('/').map(decodeURIComponent);
    state.curHash = location.hash;
    destroyCharts();
    closeSheet();
    state.onRefresh = null;
    if (route._cleanup) { try { route._cleanup(); } catch (e) { /* egal */ } route._cleanup = null; }
    $tabbar.hidden = false;
    const tab = TAB_OF[parts[0]] || '';
    const AREA = { training: 'train', yoga: 'yoga', lernen: 'learn', einstufung: 'learn', kalender: 'cal', wochenplanung: 'cal', statistik: 'stats', tag: 'stats', essen: 'food', ernaehrung: 'food' };
    document.body.dataset.area = AREA[parts[0]] || '';
    $tabbar.querySelectorAll('a').forEach((a) => a.classList.toggle('active', a.dataset.tab === tab));
    window.scrollTo(0, 0);
    const fn = routes[parts[0]] || routes.heute;
    $app.classList.remove('page-in'); void $app.offsetWidth; $app.classList.add('page-in');
    try { await fn(parts.slice(1)); } catch (e) {
      $app.innerHTML = `${topbar()}<div class="errbox">${ico('warn')}<div><b>Das hat nicht geklappt</b><div class="small secondary">${esc(e.message)}</div>
        <button class="btn sm" id="retryRoute" style="margin-top:10px">${ico('refresh', 'sm')}Nochmal versuchen</button></div></div>`;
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
  const onLeave = (fn) => { route._cleanup = fn; };

  async function boot() {
    applyTheme();
    setTimeout(hideSplash, 1200); // spätestens nach 1,2 s weg
    try {
      const s = await api('session');
      state.csrf = s.csrf;
      // Veraltete App-Dateien (iPhone-Zwischenspeicher): einmal frisch laden
      if (s.v && s.v !== APP_V && !sessionStorage.getItem('d3-reloaded-' + s.v)) {
        sessionStorage.setItem('d3-reloaded-' + s.v, '1');
        try { const r = await navigator.serviceWorker?.getRegistration(); if (r) await r.update(); } catch (e) { /* egal */ }
        location.reload(); return;
      }
      if (!s.loggedIn) return renderLogin(s.hasUser);
      if (s.needsGoals) { location.hash = '#/ziele'; route(); return; }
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
  function confetti(ms = 2200) {
    if (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    const cv = document.createElement('canvas');
    cv.className = 'confetti';
    const dpr = window.devicePixelRatio || 1;
    cv.width = innerWidth * dpr; cv.height = innerHeight * dpr;
    document.body.appendChild(cv);
    const ctx = cv.getContext('2d'); ctx.scale(dpr, dpr);
    const cols = [css('--c-learn'), css('--c-train'), css('--c-food'), css('--c-cal'), css('--accent-dot')].filter(Boolean);
    const parts = Array.from({ length: 140 }, () => ({ x: innerWidth / 2 + (Math.random() - 0.5) * 80, y: innerHeight * 0.35, vx: (Math.random() - 0.5) * 9, vy: -Math.random() * 9 - 3,
      r: Math.random() * Math.PI, vr: (Math.random() - 0.5) * 0.3, w: 5 + Math.random() * 5, h: 8 + Math.random() * 6, c: cols[Math.floor(Math.random() * cols.length)] || '#a855f7' }));
    const t0 = performance.now();
    (function frame(t) {
      ctx.clearRect(0, 0, innerWidth, innerHeight);
      parts.forEach((p) => { p.vy += 0.22; p.vx *= 0.99; p.x += p.vx; p.y += p.vy; p.r += p.vr;
        ctx.save(); ctx.translate(p.x, p.y); ctx.rotate(p.r); ctx.fillStyle = p.c; ctx.globalAlpha = Math.max(0, 1 - (t - t0) / ms); ctx.fillRect(-p.w / 2, -p.h / 2, p.w, p.h); ctx.restore(); });
      if (t - t0 < ms) requestAnimationFrame(frame); else cv.remove();
    })(t0);
  }

  window.D3 = {
    math, confetti,
    subnav, TRAINING_NAV,
    $app, $tabbar, state, esc, fmt, hm, isoDay, parseDay, addDays, today, dayLabel, signed, mmss, kg, WD, relTime, toast, api, post, spin,
    P, ico, KIND, TYPE_ICON, TYPE_LABEL, BLOCK_ICON, srcLabel, C, css, alpha, statusOf, destroyCharts, chartDefaults, baseOptions, chart,
    sparkline, tile, figureSvg, figureAnim, scale, scoreTxt, scoreCls, scoreBadge, poses, sheet, closeSheet, topbar, keepAwake, applyTheme, setTheme, renderLogin, route, register, onLeave, boot,
  };
  document.addEventListener('DOMContentLoaded', () => boot());
})();
