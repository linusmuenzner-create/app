#!/usr/bin/env node
/* dirks3n – layout-audit
 * Prüft jede Seite, jeden Untertab, Pop-ups, Sheets, Meldungen und Toasts auf Layout-Fehler.
 * Läuft lokal mit Playwright (nicht auf dem Server). Ergebnis: LAYOUT-BERICHT.md + markierte Screenshots.
 *
 *   node tools/layout-audit/layout-audit.js --base http://127.0.0.1:8080 [--empty http://127.0.0.1:8081] [--out docs/layout-audit] [--quick] [--workers 4]
 *
 * Varianten: hell/dunkel; 393×852, 320×568, 744×1133, 1024×1366; Daten voll, teilweise (jede zweite Abfrage fehlt),
 * leer (eigene leere Datenbank), Netzfehler, lange Texte, große Schrift (130 %); Garmin-Fehler und Pop-ups extra.
 * Prüfungen: Überlappung (nicht Eltern/Kind), Abschneiden (scrollWidth/scrollHeight), verdeckt (elementFromPoint, auch
 * unter Tab-Leiste/Kopf), Tippfläche 44×44, Kontrast (axe), Unschärfe (blur/backdrop/text-shadow/mask auf Text),
 * waagrechtes Scrollen, z-index nur aus den Ebenen, absolut ohne relativen Container, feste Kartenhöhen (CSS).
 * Ausnahmen: layout-audit.config.json (jede mit Grund).
 */
const fs = require('fs');
const path = require('path');
let chromium;
try { ({ chromium } = require('playwright')); } catch (e) { console.error('Playwright fehlt: npm i -D playwright'); process.exit(2); }

const arg = (k, d) => { const i = process.argv.indexOf('--' + k); return i > 0 ? (process.argv[i + 1] && !process.argv[i + 1].startsWith('--') ? process.argv[i + 1] : true) : d; };
const BASE = arg('base', 'http://127.0.0.1:8080');
const EMPTY = arg('empty', '');
const QUICK = !!arg('quick', false);
const WORKERS = +arg('workers', 4);
const OUT = path.resolve(arg('out', path.join(__dirname, '../../docs/layout-audit')));
const TITLE = arg('title', 'Layout-Bericht');
const USER = process.env.LA_USER || 'test'; const PASS = process.env.LA_PASS || 'test12345678';
const CFG = JSON.parse(fs.readFileSync(path.join(__dirname, 'layout-audit.config.json'), 'utf8'));
const AXE_PATH = process.env.AXE_PATH || (() => { try { return require.resolve('axe-core/axe.min.js'); } catch (e) { return ''; } })();
const AXE = AXE_PATH ? fs.readFileSync(AXE_PATH, 'utf8') : '';
const CSS_DIR = path.join(__dirname, '../../public/assets/css');
fs.mkdirSync(path.join(OUT, 'shots'), { recursive: true });
for (const f of fs.readdirSync(path.join(OUT, 'shots'))) fs.unlinkSync(path.join(OUT, 'shots', f)); // alte Bilder weg

const SIZES = { iphone: [393, 852], klein: [320, 568], ipadmini: [744, 1133], ipad13: [1024, 1366] };
const THEMES = ['light', 'dark'];
const LONG = 'Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichenverleihung';

// ------------------------------------------------------------------ Aufträge
const jobs = [];
const routes = CFG.routes;
for (const theme of THEMES) {
  for (const sz of QUICK ? ['iphone', 'klein'] : Object.keys(SIZES)) for (const r of routes) jobs.push({ theme, sz, state: 'voll', route: r, axe: sz === 'iphone' });
  if (!QUICK) {
    for (const r of routes) {
      jobs.push({ theme, sz: 'iphone', state: 'teilweise', route: r });
      jobs.push({ theme, sz: 'iphone', state: 'netzfehler', route: r });
      jobs.push({ theme, sz: 'klein', state: 'lang', route: r });
      jobs.push({ theme, sz: 'iphone', state: 'gross', route: r, axe: true });
      if (EMPTY) { jobs.push({ theme, sz: 'iphone', state: 'leer', route: r }); jobs.push({ theme, sz: 'klein', state: 'leer', route: r }); }
    }
  }
  for (const sz of QUICK ? ['iphone', 'klein'] : Object.keys(SIZES)) {
    for (const pop of ['toast', 'toast-lang', 'meldung', 'sheet', 'sheet-tastatur', 'popover', 'dialog', 'garmin-fehler', 'diagramm-tooltip']) jobs.push({ theme, sz, state: 'popup', route: pop, axe: sz === 'iphone' });
  }
}

// --filter klein:lang,iphone:voll  (nur diese Größe:Zustand-Paare; zum schnellen Nachprüfen)
const FILTER = arg('filter', '');
if (FILTER) { const keep = String(FILTER).split(','); const all = jobs.splice(0); all.filter((j) => keep.includes(`${j.sz}:${j.state}`) || keep.includes(j.state) || keep.includes(j.sz)).forEach((j) => jobs.push(j)); }

// ------------------------------------------------------------------ statische CSS-Prüfung
function cssScan() {
  const out = [];
  for (const f of fs.readdirSync(CSS_DIR).filter((x) => x.endsWith('.css'))) {
    const src = fs.readFileSync(path.join(CSS_DIR, f), 'utf8').replace(/\/\*[\s\S]*?\*\//g, (m) => m.replace(/[^\n]/g, ' '));
    const lines = src.split('\n');
    lines.forEach((ln, i) => {
      const z = ln.match(/z-index\s*:\s*([^;}]+)/g) || [];
      z.forEach((d) => { if (!/var\(--z-[a-z]+\)/.test(d)) out.push({ route: `CSS ${f}:${i + 1}`, variant: 'statisch', el: ln.trim().slice(0, 70), type: 'z-index ohne Ebene', detail: d }); });
    });
    // feste Höhe/Breite an Karten
    const re = /([^{}]+)\{([^}]*)\}/g; let m;
    while ((m = re.exec(src))) {
      const sel = m[1].trim(); const body = m[2];
      if (!/(^|[\s,>+~])\.(b?card|tile|bento)(?![\w-])(?![^,]*(::?(before|after)|\s[.#\w]))/.test(sel)) continue;
      const fixed = body.match(/(^|;|\s)(height|width)\s*:\s*(\d+(\.\d+)?)(px|rem)/);
      if (fixed) out.push({ route: `CSS ${f}:${src.slice(0, m.index).split('\n').length}`, variant: 'statisch', el: sel.slice(0, 70), type: 'feste Kartengröße', detail: fixed[0].trim() });
    }
  }
  return out;
}

// ------------------------------------------------------------------ Prüfung im Browser
function inPage(cfg) {
  const out = [];
  const W = cfg.vw || innerWidth; const H = innerHeight; // feste Breite: mobile Emulation vergrößert innerWidth, wenn etwas übersteht
  const matches = (el, list) => list.some((x) => { if (x.maxWidth && W > x.maxWidth) return false; try { return el.closest(x.sel) || el.matches(x.sel); } catch (e) { return false; } });
  const desc = (el) => {
    const part = (e) => { let s = e.tagName.toLowerCase(); if (e.id) s += '#' + e.id; const c = [...e.classList].filter((x) => !/^(is-|on$|active)/.test(x)).slice(0, 2); if (c.length) s += '.' + c.join('.'); return s; };
    const chain = []; let e = el; for (let i = 0; e && e !== document.body && i < 3; i++, e = e.parentElement) chain.unshift(part(e));
    const t = (el.innerText || el.value || el.getAttribute('aria-label') || '').trim().replace(/\s+/g, ' ').slice(0, 40);
    return chain.join(' > ') + (t ? ` „${t}“` : '');
  };
  const visible = (el) => el.checkVisibility ? el.checkVisibility({ opacityProperty: true, visibilityProperty: true }) : !!el.offsetParent;
  const layerOf = (el) => { for (let e = el; e && e !== document.documentElement; e = e.parentElement) { const p = getComputedStyle(e).position; if (p === 'fixed' || p === 'sticky') return e; } return null; };
  const clipRect = (el) => {
    let r = el.getBoundingClientRect(); let L = r.left; let T = r.top; let R = r.right; let B = r.bottom;
    for (let e = el.parentElement; e && e !== document.documentElement; e = e.parentElement) {
      const s = getComputedStyle(e);
      if (s.overflowX !== 'visible' || s.overflowY !== 'visible') { const q = e.getBoundingClientRect(); if (s.overflowX !== 'visible') { L = Math.max(L, q.left); R = Math.min(R, q.right); } if (s.overflowY !== 'visible') { T = Math.max(T, q.top); B = Math.min(B, q.bottom); } }
      if (s.position === 'fixed') break;
    }
    return { left: L, top: T, right: R, bottom: B, width: R - L, height: B - T };
  };
  const scope = cfg.scope ? document.querySelector(cfg.scope) : document.body;
  if (!scope) return [{ type: 'Prüfung', el: cfg.scope, detail: 'Element zum Prüfen nicht gefunden' }];
  const add = (el, type, detail) => { out.push({ el: desc(el), type, detail, rect: (() => { const r = el.getBoundingClientRect(); return { x: r.left + scrollX, y: r.top + scrollY, w: r.width, h: r.height }; })() }); };
  const all = [...scope.querySelectorAll('*')].filter((e) => !e.closest('#la-mark'));

  // 1) Unschärfe auf Text, z-index, absolut ohne relativen Container
  const ZOK = new Set(['auto', '-1', '0', '1', '10', '20', '30', '40', '50']);
  for (const el of all) {
    if (!visible(el)) continue;
    const s = getComputedStyle(el); const hasText = (el.innerText || '').trim().length > 0;
    if (hasText) {
      const why = [];
      if (/blur\(/.test(s.filter)) why.push('filter: ' + s.filter);
      if (s.backdropFilter && s.backdropFilter !== 'none') why.push('backdrop-filter: ' + s.backdropFilter);
      if (s.webkitBackdropFilter && s.webkitBackdropFilter !== 'none' && !why.length) why.push('backdrop-filter: ' + s.webkitBackdropFilter);
      if (s.textShadow && s.textShadow !== 'none') why.push('text-shadow');
      const mask = s.webkitMaskImage || s.maskImage; if (mask && mask !== 'none') why.push('mask-image (blendet Text aus)');
      if (why.length) add(el, 'Unschärfe auf Text', why.join(', '));
    }
    if (!ZOK.has(s.zIndex)) add(el, 'z-index ohne Ebene', 'z-index ' + s.zIndex);
    if (s.position === 'absolute' && !el.closest('svg')) { const op = el.offsetParent; if (!op || op === document.body || op === document.documentElement) add(el, 'absolut ohne relativen Container', 'offsetParent ' + (op ? op.tagName : 'keiner')); }
  }

  // 2) Waagrechtes Scrollen
  if (!cfg.scope && Math.max(document.scrollingElement.scrollWidth, innerWidth) > W + 1) out.push({ el: 'Seite', type: 'waagrechtes Scrollen', detail: `Seite ${Math.max(document.scrollingElement.scrollWidth, innerWidth)}px breit bei ${W}px; ragt heraus: ${all.filter((e) => e.getBoundingClientRect().right > W + 1 && e.getBoundingClientRect().width > 0).slice(-3).map(desc).join(' · ') || 'nichts sichtbar'}` });
  for (const el of all) {
    if (!visible(el)) continue; const s = getComputedStyle(el);
    if ((s.overflowX === 'auto' || s.overflowX === 'scroll') && el.scrollWidth > el.clientWidth + 1 && !matches(el, cfg.hscrollAllowed)) add(el, 'waagrechtes Scrollen', `Inhalt ${el.scrollWidth}px in ${el.clientWidth}px`);
  }

  // 3) Abgeschnitten
  for (const el of all) {
    if (!visible(el) || !(el.innerText || '').trim() || matches(el, cfg.clipAllowed)) continue;
    const s = getComputedStyle(el);
    if (el.clientWidth <= 1 || el.clientHeight <= 1 || el.closest('.sr-only, .visually-hidden')) continue; // nur für Vorleseprogramme
    const ell = s.textOverflow === 'ellipsis' && el.title; // gekürzt mit voller Text als title
    const overflowsVisibly = (axis) => {
      const b = el.getBoundingClientRect(); const lim = axis === 'x' ? b.left + el.clientLeft + el.clientWidth + 1 : b.top + el.clientTop + el.clientHeight + 1;
      const w = document.createTreeWalker(el, NodeFilter.SHOW_TEXT); let t; let k = 0;
      while ((t = w.nextNode()) && k++ < 400) {
        if (!t.nodeValue.trim() || !visible(t.parentElement)) continue;
        const rg = document.createRange(); rg.selectNodeContents(t);
        for (const r of rg.getClientRects()) if ((axis === 'x' ? r.right : r.bottom) > lim && r.width > 0) return true;
      }
      return false;
    };
    if ((s.overflowX === 'hidden' || s.overflowX === 'clip') && el.scrollWidth > el.clientWidth + 2 && !ell && el.clientWidth > 0 && overflowsVisibly('x')) add(el, 'abgeschnitten', `Text ${el.scrollWidth}px breit, sichtbar ${el.clientWidth}px${s.textOverflow === 'ellipsis' ? ' (… ohne vollen Text)' : ''}`);
    if ((s.overflowY === 'hidden' || s.overflowY === 'clip') && el.scrollHeight > el.clientHeight + 2 && el.clientHeight > 0 && s.webkitLineClamp === 'none' && !ell && overflowsVisibly('y')) add(el, 'abgeschnitten', `Text ${el.scrollHeight}px hoch, sichtbar ${el.clientHeight}px`);
  }
  // Text über den Bildschirmrand
  const tw = document.createTreeWalker(scope, NodeFilter.SHOW_TEXT, { acceptNode: (n) => (n.nodeValue.trim() && n.parentElement && !n.parentElement.closest('script,style,#la-mark,svg,canvas') ? 1 : 2) });
  const texts = []; let n;
  while ((n = tw.nextNode())) {
    const el = n.parentElement; if (!visible(el)) continue;
    const rg = document.createRange(); rg.selectNodeContents(n);
    for (const r of rg.getClientRects()) {
      if (r.width < 1 || r.height < 1) continue;
      const c = clipRect(el); if (c.width <= 0 || c.height <= 0) continue;
      if (r.right > W + 1 && c.right > W + 1 && !matches(el, cfg.hscrollAllowed)) add(el, 'abgeschnitten', `Text ragt ${Math.round(r.right - W)}px über den rechten Rand`);
      texts.push({ el, r: { left: Math.max(r.left, c.left), top: Math.max(r.top, c.top), right: Math.min(r.right, c.right), bottom: Math.min(r.bottom, c.bottom) }, layer: layerOf(el) });
    }
  }
  // 4) Überlappung: Text und Bedienelemente, die nicht Eltern/Kind sind, in derselben Ebene
  const ctrls = [...scope.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea, img, [role=button], summary')].filter((e) => visible(e) && !e.closest('#la-mark'));
  const items = texts.filter((t) => t.r.right - t.r.left > 0 && t.r.bottom - t.r.top > 0).map((t) => ({ ...t, kind: 'Text' }));
  for (const e of ctrls) { const c = clipRect(e); if (c.width > 0 && c.height > 0) items.push({ el: e, r: c, layer: layerOf(e), kind: 'Bedienelement' }); }
  items.sort((a, b) => a.r.top - b.r.top);
  const seen = new Set();
  for (let i = 0; i < items.length; i++) {
    const A = items[i]; if (matches(A.el, cfg.overlapIgnore)) continue;
    for (let j = i + 1; j < items.length && items[j].r.top < A.r.bottom; j++) {
      const B = items[j]; if (A.el === B.el || A.layer !== B.layer || matches(B.el, cfg.overlapIgnore)) continue;
      if (A.el.contains(B.el) || B.el.contains(A.el)) continue;
      const ow = Math.min(A.r.right, B.r.right) - Math.max(A.r.left, B.r.left); const oh = Math.min(A.r.bottom, B.r.bottom) - Math.max(A.r.top, B.r.top);
      if (ow > 2 && oh > 2) {
        const k = desc(A.el) + '|' + desc(B.el); if (seen.has(k)) continue; seen.add(k);
        add(A.el, 'Überlappung', `${A.kind} überlappt ${B.kind} ${desc(B.el)} (${Math.round(ow)}×${Math.round(oh)} px)`);
      }
    }
  }
  // 5) Tippflächen 44×44
  for (const e of ctrls) {
    if (e.tagName === 'IMG' || matches(e, cfg.tapExempt) || e.disabled) continue;
    const r = e.getBoundingClientRect();
    if (r.width < 43.5 || r.height < 43.5) add(e, 'Tippfläche zu klein', `${Math.round(r.width)}×${Math.round(r.height)} px`);
  }
  return out;
}

// verdeckt: an drei Scroll-Positionen prüfen (oben: nichts unter Kopf/Statusleiste, unten: nichts unter der Tab-Leiste)
async function coveredCheck(p, cfg) {
  const res = [];
  const max = await p.evaluate(() => document.scrollingElement.scrollHeight - innerHeight);
  const pos = max > 4 ? [0, Math.round(max / 2), max] : [0];
  for (const y of pos) {
    await p.evaluate((yy) => window.scrollTo(0, yy), y); await p.waitForTimeout(120);
    const r = await p.evaluate(({ cfg, atTop, atBottom }) => {
      const out = [];
      const matches = (el, list) => list.some((x) => { try { return el.closest(x.sel); } catch (e) { return false; } });
      const layerOf = (el) => { for (let e = el; e && e !== document.documentElement; e = e.parentElement) { const p = getComputedStyle(e).position; if (p === 'fixed' || p === 'sticky') return e; } return null; };
      const desc = (el) => { const c = [...el.classList].slice(0, 2).join('.'); const t = (el.innerText || el.getAttribute('aria-label') || '').trim().replace(/\s+/g, ' ').slice(0, 40); return el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (c ? '.' + c : '') + (t ? ` „${t}“` : ''); };
      const els = [...document.querySelectorAll('main button, main a[href], main input, main select, main textarea, main h1, main h2, main h3, main p, main .t, main b, main label, #app button, #app a[href], #app input, #app h1, #app h2, #app p')]
        .filter((e) => (e.checkVisibility ? e.checkVisibility({ opacityProperty: true, visibilityProperty: true }) : true) && !layerOf(e) && !matches(e, cfg.overlapIgnore));
      const seen = new Set();
      for (const el of els) {
        const b0 = el.getBoundingClientRect(); let L = b0.left; let T = b0.top; let R = b0.right; let B = b0.bottom;
        for (let e = el.parentElement; e && e !== document.documentElement; e = e.parentElement) { const s = getComputedStyle(e); if (s.overflowX !== 'visible' || s.overflowY !== 'visible') { const q = e.getBoundingClientRect(); if (s.overflowX !== 'visible') { L = Math.max(L, q.left); R = Math.min(R, q.right); } if (s.overflowY !== 'visible') { T = Math.max(T, q.top); B = Math.min(B, q.bottom); } } }
        const b = { left: L, top: T, right: R, bottom: B, width: R - L, height: B - T };
        if (b.width < 2 || b.height < 2) continue;
        const pts = [[b.left + b.width / 2, b.top + Math.min(b.height / 2, 10)], [b.left + Math.min(8, b.width / 2), b.bottom - Math.min(b.height / 2, 6)]];
        for (const [x, y] of pts) {
          if (x < 0 || y < 0 || x >= innerWidth || y >= innerHeight) continue;
          const hit = document.elementFromPoint(x, y);
          if (!hit || hit === el || el.contains(hit) || hit.contains(el) || hit.closest('#la-mark')) continue;
          if (hit.tagName === 'LABEL' && hit.contains(el)) continue;
          const L = layerOf(hit);
          if (L) {
            const lr = L.getBoundingClientRect(); const isBottom = lr.top > innerHeight / 2; const isTop = !isBottom;
            if (L.closest('.sheet, .dlg, .popover, .toast, .v-banner, .sheet-bg, .dlg-bg, .popover-bg')) continue; // Pop-up offen: Inhalt darunter ist gewollt verdeckt
            if ((isBottom && !atBottom) || (isTop && !atTop)) continue; // man kann weiterscrollen
            const k = desc(el); if (seen.has(k)) break; seen.add(k);
            out.push({ el: desc(el), type: isBottom ? 'verdeckt von Tab-Leiste' : 'verdeckt vom Kopf', detail: `liegt unter ${desc(L)}`, rect: { x: b.left + scrollX, y: b.top + scrollY, w: b.width, h: b.height } });
          } else {
            if (getComputedStyle(hit).pointerEvents === 'none') continue;
            const k = desc(el) + desc(hit); if (seen.has(k)) break; seen.add(k);
            out.push({ el: desc(el), type: 'verdeckt', detail: `unter ${desc(hit)}`, rect: { x: b.left + scrollX, y: b.top + scrollY, w: b.width, h: b.height } });
          }
          break;
        }
      }
      return out;
    }, { cfg, atTop: y === 0, atBottom: y === pos[pos.length - 1] });
    res.push(...r);
  }
  await p.evaluate(() => window.scrollTo(0, 0));
  return res;
}

async function axeCheck(p, scope) {
  if (!AXE) return [];
  if (!(await p.evaluate(() => !!window.axe))) await p.addScriptTag({ content: AXE });
  return p.evaluate(async (sc) => {
    const r = await axe.run((sc && document.querySelector(sc)) || document, { runOnly: ['wcag2a', 'wcag2aa'], resultTypes: ['violations'] });
    return r.violations.flatMap((v) => v.nodes.slice(0, 6).map((n) => { const el = document.querySelector(n.target[0]); const b = el ? el.getBoundingClientRect() : { left: 0, top: 0, width: 0, height: 0 };
      return { el: n.target.join(' ').slice(0, 90) + (el && el.innerText ? ` „${el.innerText.trim().slice(0, 30)}“` : ''), type: v.id === 'color-contrast' ? 'Kontrast (axe)' : 'axe: ' + v.id, detail: (n.failureSummary || v.help).replace(/\s+/g, ' ').slice(0, 160), rect: { x: b.left + scrollX, y: b.top + scrollY, w: b.width, h: b.height } }; }));
  }, scope || null);
}

// ------------------------------------------------------------------ Pop-ups
async function openPopup(p, kind) {
  const X = LONG + ' ' + 'Ein langer Hinweistext, der über mehrere Zeilen geht und trotzdem lesbar bleiben muss. '.repeat(2);
  if (kind === 'toast') { await p.evaluate(() => window.D3.toast('Gespeichert')); return '#toast'; }
  if (kind === 'toast-lang') { await p.evaluate((x) => window.D3.toast(x.slice(0, 150)), X); return '#toast'; }
  if (kind === 'meldung') {
    await p.evaluate((x) => { const c = document.querySelector('#app .bcard, #app .card'); window.D3.notice(c.firstElementChild, { kind: 'error', title: 'Nicht gespeichert', text: x, action: 'Bitte noch einmal tippen.', detail: 'HTTP 400 · ' + x }); }, X);
    return '.notice';
  }
  if (kind === 'sheet' || kind === 'sheet-tastatur') {
    await p.evaluate((x) => window.D3.sheet(`<h2>Eintrag bearbeiten</h2><p>${x}</p><label class="field"><span>Titel</span><input id="laIn" value="${x.slice(0, 30)}"></label><label class="field"><span>Notiz</span><textarea rows="3">${x}</textarea></label><div class="ev-acts"><button class="btn primary" type="button">Speichern</button><button class="btn" type="button" data-close>Abbrechen</button></div>`), X);
    if (kind === 'sheet-tastatur') { await p.focus('#laIn'); await p.waitForTimeout(450); /* nach dem Fokus-Abgleich mit visualViewport */ await p.evaluate(() => { if (window.D3.keyboard) window.D3.keyboard(300); else document.documentElement.style.setProperty('--kb', '300px'); }); await p.waitForTimeout(200); }
    await p.evaluate(() => window.D3.toast('Titel fehlt. Bitte eintragen.'));
    return '.sheet';
  }
  if (kind === 'popover') {
    await p.evaluate((x) => { const a = document.querySelector('#app .btn, #app button'); window.D3.popover(a, `<h3>Info</h3><p>${x.slice(0, 200)}</p><button class="btn block" data-close>OK</button>`, null, { always: true }); }, X);
    return '.popover';
  }
  if (kind === 'dialog') { p.evaluate(() => { window.D3.confirmDlg('Wirklich löschen?', 'Das lässt sich nicht rückgängig machen. ' + 'Alle Einträge dieses Tages werden entfernt. '.repeat(2), 'Löschen'); }).catch(() => {}); return '.dlg'; }
  return null;
}

// ------------------------------------------------------------------ Lauf
async function run() {
  const findings = cssScan(); const shots = [];
  const queue = jobs.slice(); let done = 0; const t0 = Date.now();
  const b = await chromium.launch();
  async function ctxFor(base, theme, sz) {
    const [w, h] = SIZES[sz];
    const ctx = await b.newContext({ viewport: { width: w, height: h }, deviceScaleFactor: 1, hasTouch: w < 700, isMobile: w < 700 });
    const p = await ctx.newPage();
    await p.goto(base + '/'); await p.evaluate((t) => { localStorage.setItem('d3-theme16', t); localStorage.setItem('d3-motion', 'aus'); }, theme); await p.reload();
    await p.waitForTimeout(600);
    if (await p.$('#loginForm')) { await p.fill('input[name=username]', USER); await p.fill('input[name=password]', PASS); await p.click('#loginForm button'); await p.waitForTimeout(1500); }
    return { ctx, p };
  }
  const settle = async (p) => { await p.waitForFunction(() => !document.querySelector('#app .skel, #app .skeleton'), null, { timeout: 7000 }).catch(() => {}); await p.waitForTimeout(450); };
  const cache = new Map();
  async function worker(id) {
    while (queue.length) {
      const j = queue.shift();
      const base = j.state === 'leer' ? EMPTY : BASE;
      const key = `${base}|${j.theme}|${j.sz}`;
      if (!cache.has(key + id)) cache.set(key + id, await ctxFor(base, j.theme, j.sz));
      const { p } = cache.get(key + id);
      const variant = `${j.theme === 'light' ? 'hell' : 'dunkel'} · ${j.sz} ${SIZES[j.sz].join('×')} · ${j.state}`;
      const page = j.state === 'popup' ? 'Pop-up: ' + j.route : j.route;
      try {
        await p.unrouteAll({ behavior: 'ignoreErrors' }).catch(() => {});
        await p.evaluate(() => { document.documentElement.style.fontSize = ''; document.documentElement.style.removeProperty('--kb'); document.querySelectorAll('.sheet,.sheet-bg,.popover,.popover-bg,.dlg,.dlg-bg,#la-mark,.notice').forEach((x) => x.remove()); const t = document.getElementById('toast'); if (t) t.hidden = true; });
        if (j.state === 'teilweise') await p.route('**/api.php?a=*', (r) => { const a = new URL(r.request().url()).searchParams.get('a') || ''; let h = 0; for (const c of a) h = (h * 31 + c.charCodeAt(0)) >>> 0; if (r.request().method() === 'GET' && a !== 'session' && h % 2) return r.fulfill({ status: 500, contentType: 'application/json', body: '{"error":"Testfehler: Daten fehlen"}' }); return r.continue(); });
        if (j.state === 'netzfehler') await p.route('**/api.php?a=*', (r) => (new URL(r.request().url()).searchParams.get('a') === 'session' ? r.continue() : r.abort('internetdisconnected')));
        let scope = null;
        if (j.state === 'popup') {
          if (j.route === 'garmin-fehler') {
            const real = await p.evaluate(() => fetch('api.php?a=garmin_status').then((r) => r.json()));
            const info = { code: 'unbekannt', title: 'Garmin kennt den Schlüssel nicht', text: 'Garmin sagt: Schlüssel unbekannt oder ungültig. Meist ist er beim Kopieren unvollständig geworden.', action: 'In Garmin Connect einen neuen Schlüssel erstellen, komplett kopieren und hier einfügen.', status: 400, content_type: 'application/json', at: '2026-12-28 10:15', detail: '{"error":"invalid_api_key","message":"' + LONG + '"}', fallback: true };
            const st = { ...real, key: { ...(real.key || {}), has_key: true, masked: '••••••_000', length: 52, last_error: info } };
            await p.route('**/api.php?a=garmin_status*', (r) => r.fulfill({ contentType: 'application/json', body: JSON.stringify(st) }));
            await p.route('**/api.php?a=garmin_test*', (r) => r.fulfill({ contentType: 'application/json', body: JSON.stringify({ ...st, fail: info.title, fail_info: info }) }));
            await p.evaluate(() => { location.hash = '#/einstellungen/garmin'; }); await settle(p);
            const bt = await p.$('#gTest'); if (bt && await bt.isEnabled()) { await bt.click(); await p.waitForTimeout(800); }
          } else if (j.route === 'diagramm-tooltip') {
            await p.evaluate(() => { location.hash = '#/koerper/schlaf'; }); await settle(p);
            const cv = await p.$('.xchart canvas, canvas');
            if (cv) { await cv.scrollIntoViewIfNeeded(); const bb = await cv.boundingBox(); await p.mouse.move(bb.x + bb.width - 6, bb.y + bb.height / 2); await p.waitForTimeout(400); scope = null; }
          } else {
            await p.evaluate(() => { location.hash = '#/heute'; }); await settle(p);
            scope = await openPopup(p, j.route); await p.waitForTimeout(450);
          }
        } else {
          await p.evaluate((r) => { location.hash = r; }, j.route); await settle(p);
          if (j.state === 'gross') { await p.evaluate(() => { document.documentElement.style.fontSize = '130%'; }); await p.waitForTimeout(300); }
          if (j.state === 'lang') {
            await p.evaluate((L) => { document.querySelectorAll('#app h1, #app h2, #app h3, #app .card-title, #app .lbl, #app .t, #app li b, #app .btn, #app dd, #app td').forEach((e, i) => { if (i % 2 === 0) { const t = [...e.childNodes].reverse().find((n) => n.nodeType === 3 && n.nodeValue.trim()); if (t) t.nodeValue += ' ' + L; } }); }, LONG);
            await p.waitForTimeout(200);
          }
        }
        let f = await p.evaluate(inPage, { ...CFG, scope, vw: SIZES[j.sz][0] });
        if (j.state === 'popup' && scope) {
          // Pop-up-Regeln: Overlay vorhanden, nicht über der Tab-Leiste, nicht außerhalb des Bildschirms
          const pr = await p.evaluate((sc) => {
            const out = []; const el = document.querySelector(sc); if (!el) return [{ el: sc, type: 'Pop-up', detail: 'nicht geöffnet' }];
            const r = el.getBoundingClientRect(); const tb = document.getElementById('tabbar'); const tr = tb && !tb.hidden ? tb.getBoundingClientRect() : null;
            if (r.left < 0 || r.right > innerWidth + 0.5 || r.top < 0 || r.bottom > innerHeight + 0.5) out.push({ el: sc, type: 'Pop-up außerhalb', detail: `${Math.round(r.left)},${Math.round(r.top)} ${Math.round(r.width)}×${Math.round(r.height)}` });
            if (sc === '#toast') { if (tr && tr.height && r.bottom > tr.top && r.top < tr.bottom && r.right > tr.left && r.left < tr.right && getComputedStyle(tb).display !== 'none') out.push({ el: sc, type: 'Toast über Tab-Leiste', detail: '' }); if (parseFloat(getComputedStyle(el).borderRadius) > 20) out.push({ el: sc, type: 'Meldung als Blase', detail: 'border-radius ' + getComputedStyle(el).borderRadius }); }
            if (['.sheet', '.popover', '.dlg'].includes(sc)) { const bg = document.querySelector(sc + '-bg'); if (!bg) out.push({ el: sc, type: 'Pop-up ohne Overlay', detail: '' }); else { const c = getComputedStyle(bg).backgroundColor; if (/rgba\(0, 0, 0, 0\)|transparent/.test(c)) out.push({ el: sc + '-bg', type: 'Pop-up ohne Overlay', detail: 'Hintergrund durchsichtig' }); } if (!el.querySelector('[data-close], .sheet-x, [data-no]')) out.push({ el: sc, type: 'Pop-up ohne Schließen', detail: '' }); }
            if (sc === '.sheet' && document.activeElement && document.activeElement.id === 'laIn') { const kb = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--kb')) || 0; const ir = document.activeElement.getBoundingClientRect(); if (ir.bottom > innerHeight - kb) out.push({ el: '#laIn', type: 'von Tastatur verdeckt', detail: `Feld unten ${Math.round(ir.bottom)} px, Tastatur ab ${Math.round(innerHeight - kb)} px` }); }
            return out;
          }, scope);
          f.push(...pr);
          // Schließen per Escape
          if (['.sheet', '.popover', '.dlg'].includes(scope) && scope !== '.dlg') { await p.keyboard.press('Escape'); await p.waitForTimeout(350); if (await p.$(scope + ':not(.closing)')) f.push({ el: scope, type: 'Pop-up schließt nicht', detail: 'Escape' }); }
        }
        if (!scope) f.push(...await coveredCheck(p, CFG));
        if (j.axe) f.push(...await axeCheck(p, scope && scope !== '.notice' ? scope : null));
        if (j.state === 'popup' && scope && ['.sheet', '.popover', '.dlg'].includes(scope)) await p.evaluate(() => document.querySelectorAll('.sheet,.sheet-bg,.popover,.popover-bg,.dlg,.dlg-bg').forEach((x) => x.remove()));
        // Ausnahmen bei axe/verdeckt ebenfalls anwenden
        f = f.filter((x) => x.el);
        if (f.length) {
          const sid = `${shots.length + 1}`.padStart(4, '0') + '-' + (page.replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '') || 'seite') + `-${j.theme}-${j.sz}-${j.state}`;
          await p.evaluate((list) => {
            const m = document.createElement('div'); m.id = 'la-mark'; m.style.cssText = 'position:absolute;left:0;top:0;width:0;height:0;pointer-events:none;z-index:50';
            list.forEach((x, i) => { if (!x.rect || !x.rect.w) return; const d = document.createElement('div'); d.style.cssText = `position:absolute;left:${x.rect.x - 2}px;top:${x.rect.y - 2}px;width:${x.rect.w + 4}px;height:${x.rect.h + 4}px;outline:2px solid #e00;background:rgba(255,0,0,.08)`; const n = document.createElement('b'); n.textContent = i + 1; n.style.cssText = 'position:absolute;left:-2px;top:-16px;background:#e00;color:#fff;font:700 11px/14px sans-serif;padding:0 3px'; d.append(n); m.append(d); });
            document.body.append(m);
          }, f);
          await p.screenshot({ path: path.join(OUT, 'shots', sid + '.jpg'), type: 'jpeg', quality: 60, fullPage: !scope });
          await p.evaluate(() => { const m = document.getElementById('la-mark'); if (m) m.remove(); });
          f.forEach((x, i) => findings.push({ route: page, variant, el: x.el, type: x.type, detail: x.detail, shot: `shots/${sid}.jpg`, nr: i + 1 }));
          shots.push(sid);
        }
      } catch (e) { findings.push({ route: page, variant, el: '-', type: 'Prüfung abgebrochen', detail: String(e.message).split('\n')[0].slice(0, 160) }); }
      done++; if (done % 20 === 0) process.stdout.write(`  ${done}/${jobs.length} (${Math.round((Date.now() - t0) / 1000)} s)\n`);
    }
  }
  await Promise.all([...Array(WORKERS)].map((_, i) => worker(i)));
  await b.close();
  write(findings);
}

function write(findings) {
  // gleiche Fehler auf derselben Seite über Varianten zusammenfassen
  const groups = new Map(); const used = new Set();
  for (const f of findings) {
    const k = [f.route, f.el.replace(/ „.*$/, ''), f.type].join('|');
    if (!groups.has(k)) groups.set(k, { ...f, variants: [] });
    const g = groups.get(k); g.count = (g.count || 0) + 1; if (g.variants.some((v) => v.startsWith(f.variant))) continue;
    // nur das erste Bild je Fehler verlinken (hält den Bericht klein); weitere Varianten als Text
    g.variants.push(f.variant + (f.shot && !g.variants.length ? ` ([Bild](${f.shot}) Nr. ${f.nr})` : ''));
    if (f.shot && g.variants.length === 1) used.add(path.basename(f.shot));
  }
  const list = [...groups.values()].sort((a, b) => a.route.localeCompare(b.route) || a.type.localeCompare(b.type));
  const byType = {}; list.forEach((g) => { byType[g.type] = (byType[g.type] || 0) + 1; });
  const esc = (s) => String(s || '').replace(/\|/g, '\\|').replace(/\n/g, ' ');
  let md = `# ${TITLE}\n\nErzeugt von \`tools/layout-audit/layout-audit.js\` am ${new Date().toISOString().slice(0, 16).replace('T', ' ')} UTC.\n\n`;
  md += `Geprüft: ${jobs.length} Ansichten (${CFG.routes.length} Seiten und Untertabs, 9 Pop-up-Fälle; hell und dunkel; ${QUICK ? '393×852 und 320×568' : '393×852, 320×568, 744×1133, 1024×1366'}; Daten ${QUICK ? 'voll' : 'voll, teilweise, leer' + (EMPTY ? '' : ' (ohne leere DB)') + ', Netzfehler, lange Texte, Schrift 130 %'}).\n\n`;
  md += `Prüfungen: Überlappung, abgeschnitten, verdeckt (auch unter Tab-Leiste und Kopf), Tippfläche 44×44, Kontrast (axe), Unschärfe auf Text, waagrechtes Scrollen, z-index nur aus Ebenen, absolut ohne relativen Container, feste Kartengröße, Pop-up-Regeln (Overlay, Schließen, nicht über der Tab-Leiste, keine Blase, Tastatur).\n\n`;
  if (!list.length) md += '## Ergebnis\n\n**Keine Fehler gefunden. Der Bericht ist leer.**\n';
  else {
    md += `## Ergebnis: ${list.length} Fehler (${findings.length} Fundstellen über alle Varianten)\n\n| Fehlerart | Anzahl |\n|---|---|\n${Object.entries(byType).sort((a, b) => b[1] - a[1]).map(([t, n]) => `| ${t} | ${n} |`).join('\n')}\n\n`;
    md += `## Einzelne Fehler\n\n| Seite | Element | Fehlerart | Detail | Varianten (Screenshot, rote Markierung mit Nummer) |\n|---|---|---|---|---|\n`;
    md += list.map((g) => `| ${esc(g.route)} | ${esc(g.el)}${g.count > g.variants.length ? ` (und ähnliche, ${g.count} Fundstellen)` : ''} | ${esc(g.type)} | ${esc(g.detail)} | ${g.variants.length > 4 ? esc(g.variants.slice(0, 3).join('; ')) + `; und ${g.variants.length - 3} weitere` : esc(g.variants.join('; '))} |`).join('\n') + '\n';
  }
  fs.writeFileSync(path.join(OUT, 'LAYOUT-BERICHT.md'), md);
  for (const f of fs.readdirSync(path.join(OUT, 'shots'))) if (!used.has(f)) fs.unlinkSync(path.join(OUT, 'shots', f));
  fs.writeFileSync(path.join(OUT, 'befunde.json'), JSON.stringify(findings, null, 1));
  console.log(`${list.length} Fehler (${findings.length} Fundstellen) -> ${path.join(OUT, 'LAYOUT-BERICHT.md')}`);
  Object.entries(byType).forEach(([t, n]) => console.log(`  ${t}: ${n}`));
}

run().catch((e) => { console.error(e); process.exit(1); });
