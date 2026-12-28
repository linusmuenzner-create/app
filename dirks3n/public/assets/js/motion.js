/* dirks3n – Bewegung und kleine Effekte (Update 12)
 * Läuft automatisch über jede neu gezeichnete Ansicht (MutationObserver auf #app und Sheets):
 *  - gestaffeltes Erscheinen (.stg > *), Zahlen zählen hoch ([data-count]),
 *  - Ringe/Balken füllen sich ([data-p] → --p, [data-v] → --v),
 *  - gleitender Indikator in .segment und .subnav, Druck-Welle auf Knöpfen,
 *  - Neigung zum Zeiger (.tilt, nur Maus/Trackpad), Meilenstein-Effekt (D3.milestone).
 * Animiert werden nur transform und opacity (Ausnahme: Strichlänge von SVG-Ringen/Häkchen).
 * Stufen: data-motion = voll | reduziert | aus (Einstellungen), "Bewegung reduzieren" von iOS wird beachtet.
 */
(function () {
  'use strict';
  const D = window.D3;
  const root = document.documentElement;

  // ------------------------------------------------------------------ Stufe
  const mq = window.matchMedia('(prefers-reduced-motion: reduce)');
  function level() {
    const m = root.dataset.motion || 'voll';
    if (m === 'aus') return 0;
    if (m === 'reduziert' || mq.matches || root.dataset.lowpower === '1') return 1;
    return 2;
  }

  // ------------------------------------------------------------------ Zahlen hochzählen
  const nf = (v, dec) => Number(v).toLocaleString('de-DE', { minimumFractionDigits: dec, maximumFractionDigits: dec });
  function countUp(el) {
    const to = parseFloat(el.dataset.count);
    if (!Number.isFinite(to)) return;
    const dec = parseInt(el.dataset.dec || '0', 10);
    const prev = el._shown;
    el._shown = to;
    if (level() < 2 || prev === to) { el.textContent = nf(to, dec); return; }
    const from = prev == null ? 0 : prev;
    if (prev != null) { el.closest('.bignum')?.classList.remove('bump'); void el.offsetWidth; el.closest('.bignum')?.classList.add('bump'); }
    const dur = Math.min(900, 380 + Math.abs(to - from) * 6);
    const t0 = performance.now();
    const ease = (t) => 1 - Math.pow(1 - t, 3);
    const step = (t) => {
      const k = Math.min(1, (t - t0) / dur);
      el.textContent = nf(from + (to - from) * ease(k), dec);
      if (k < 1) requestAnimationFrame(step);
    };
    requestAnimationFrame(step);
  }

  // ------------------------------------------------------------------ Füllen (Ringe, Balken, Wochenbalken)
  function fill(el) {
    const set = () => {
      if (el.dataset.p != null) el.style.setProperty('--p', Math.max(0, Math.min(1, parseFloat(el.dataset.p) || 0)));
      if (el.dataset.v != null) el.style.setProperty('--v', Math.max(0, Math.min(1, parseFloat(el.dataset.v) || 0)));
    };
    if (level() === 0 || el._filled) { set(); el._filled = true; return; }
    el._filled = true;
    requestAnimationFrame(() => requestAnimationFrame(set)); // erst 0 zeichnen, dann füllen → Übergang läuft
  }

  // ------------------------------------------------------------------ Gleitender Indikator (Segment, Tabs)
  function indicator(box) {
    let ind = box.querySelector(':scope > .seg-ind');
    const on = box.querySelector(':scope > [aria-pressed="true"], :scope > a.on, :scope > [aria-selected="true"]');
    if (!on) { if (ind) ind.style.opacity = '0'; return; }
    if (!ind) { ind = document.createElement('i'); ind.className = 'seg-ind'; ind.setAttribute('aria-hidden', 'true'); box.prepend(ind); box.classList.add('has-ind'); ind.style.transition = 'none'; }
    ind.style.opacity = '1';
    ind.style.width = on.offsetWidth + 'px';
    ind.style.transform = `translateX(${on.offsetLeft}px)`;
    if (ind.style.transition === 'none') requestAnimationFrame(() => { ind.style.transition = ''; });
  }
  function watchIndicator(box) {
    if (box._ind) return;
    box._ind = true;
    indicator(box);
    // Klick auf einen Eintrag: Indikator sofort hinüberschieben (auch wenn die Ansicht danach neu zeichnet)
    box.addEventListener('click', (e) => {
      const b = e.target.closest('button, a');
      if (!b || b.parentElement !== box) return;
      box.querySelectorAll(':scope > button').forEach((x) => x.setAttribute('aria-pressed', x === b ? 'true' : 'false'));
      if (b.tagName === 'A') box.querySelectorAll(':scope > a').forEach((x) => x.classList.toggle('on', x === b));
      indicator(box);
    });
    new MutationObserver(() => indicator(box)).observe(box, { attributes: true, subtree: true, attributeFilter: ['aria-pressed', 'class'] });
    // Größe ändert sich (Schrift geladen, iPad gedreht, Seitenleiste auf/zu): Indikator neu ausrichten, sonst steht er daneben
    if (window.ResizeObserver) new ResizeObserver(() => indicator(box)).observe(box);
    if (box.classList.contains('subnav')) {
      const on = box.querySelector('a.on');
      if (on && box.scrollWidth > box.clientWidth) box.scrollLeft = Math.max(0, on.offsetLeft - 24);
    }
  }
  window.addEventListener('resize', () => document.querySelectorAll('.has-ind').forEach(indicator));

  // ------------------------------------------------------------------ Gestaffelt erscheinen
  function stagger(box) {
    if (box._stg) return;
    box._stg = true;
    [...box.children].forEach((c, i) => c.style.setProperty('--i', Math.min(i, 12)));
  }

  // ------------------------------------------------------------------ Neigung zum Zeiger (Maus/Trackpad am iPad)
  const fine = window.matchMedia('(hover: hover) and (pointer: fine)');
  function tilt(el) {
    if (el._tilt || !fine.matches) return;
    el._tilt = true;
    el.addEventListener('pointermove', (e) => {
      if (level() < 2 || e.pointerType !== 'mouse') return;
      const r = el.getBoundingClientRect();
      const x = (e.clientX - r.left) / r.width - 0.5;
      const y = (e.clientY - r.top) / r.height - 0.5;
      el.style.setProperty('--ry', (x * 4).toFixed(2) + 'deg');
      el.style.setProperty('--rx', (-y * 4).toFixed(2) + 'deg');
    });
    el.addEventListener('pointerleave', () => { el.style.removeProperty('--rx'); el.style.removeProperty('--ry'); });
  }

  // ------------------------------------------------------------------ Alles auf einmal über einen Bereich laufen lassen
  function enhance(scope) {
    const s = scope || document;
    s.querySelectorAll('.stg').forEach(stagger);
    s.querySelectorAll('[data-count]').forEach((el) => { if (el._shown !== parseFloat(el.dataset.count)) countUp(el); });
    s.querySelectorAll('[data-p], [data-v]').forEach((el) => { const k = el.dataset.p + '|' + el.dataset.v; if (el._lastP !== k) { el._lastP = k; fill(el); } });
    s.querySelectorAll('.segment, .subnav').forEach(watchIndicator);
    s.querySelectorAll('.tilt').forEach(tilt);
  }
  let queued = false;
  const queue = () => { if (queued) return; queued = true; requestAnimationFrame(() => { queued = false; enhance(document); }); };
  new MutationObserver(queue).observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-count', 'data-p', 'data-v'] });

  // ------------------------------------------------------------------ Druck-Welle von der Berührungsstelle
  const RIPPLE = '.btn, .pill, .stepper button, .seltile, .chk, .xbtn, .backbtn, .bcard.tap, a.bcard, button.bcard';
  document.addEventListener('pointerdown', (e) => {
    if (level() < 2) return;
    const el = e.target.closest(RIPPLE);
    if (!el || el.disabled || el.getAttribute('aria-disabled') === 'true') return;
    const r = el.getBoundingClientRect();
    const size = Math.max(r.width, r.height) * 2.2;
    const sp = document.createElement('span');
    sp.className = 'rpl';
    sp.style.cssText = `width:${size}px;height:${size}px;left:${e.clientX - r.left - size / 2}px;top:${e.clientY - r.top - size / 2}px`;
    if (getComputedStyle(el).position === 'static') el.style.position = 'relative';
    el.appendChild(sp);
    setTimeout(() => sp.remove(), 600);
  }, { passive: true });

  // ------------------------------------------------------------------ Meilenstein (Kapitel fertig, Serie, Wochenziel)
  function milestone(el) {
    if (!el) return;
    el.classList.remove('ms-glow'); void el.offsetWidth; el.classList.add('ms-glow');
    if (level() < 2) return;
    const b = document.createElement('span');
    b.className = 'ms-burst';
    b.setAttribute('aria-hidden', 'true');
    let h = '';
    for (let k = 0; k < 14; k++) h += `<i style="--k:${k};--a:${Math.round((360 / 14) * k + Math.random() * 12)}deg;--d:${38 + Math.round(Math.random() * 22)}px"></i>`;
    b.innerHTML = h;
    el.classList.add('ms-host');
    el.appendChild(b);
    setTimeout(() => b.remove(), 900);
    try { navigator.vibrate?.(12); } catch (e) { /* egal */ }
  }

  // ------------------------------------------------------------------ Energiesparmodus erkennen (vorsichtig)
  // iOS drosselt im Energiesparmodus die Bildrate auf 30 Bilder/s. Messen wir dauerhaft ~30, schalten wir
  // (nur bei Einstellung "Voll") auf "Reduziert". Kein Treffer, wenn das Gerät nur kurz beschäftigt ist.
  function detectLowPower() {
    if (root.dataset.motion !== 'voll' || document.hidden) return;
    let n = 0; const t = [];
    const f = (ts) => { t.push(ts); if (++n < 40) requestAnimationFrame(f); else {
      const d = t.slice(1).map((v, i) => v - t[i]).sort((a, b) => a - b);
      const med = d[Math.floor(d.length / 2)];
      root.dataset.lowpower = med > 28 && med < 40 ? '1' : '0';
    } };
    requestAnimationFrame(f);
  }
  setTimeout(detectLowPower, 2500);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) setTimeout(detectLowPower, 800); });

  // ------------------------------------------------------------------ View Transitions für Seitenwechsel
  function transition(update) {
    if (level() < 2 || !document.startViewTransition) return update();
    let done;
    const p = new Promise((r) => { done = r; });
    document.startViewTransition(async () => { await update(); done(); });
    return p;
  }

  Object.assign(D, { enhance, countUp, milestone, motionLevel: level, viewTransition: transition, indicator });
})();
