/* dirks3n – Ernährung: Kalorien + Eiweiß, Schnelleingabe und Foto-Schätzung */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, fmt, toast, api, post, ico, topbar, sheet, closeSheet, dayLabel, today, spin } = D;

  // ------------------------------------------------------------------ Karte (Startseite und Training → Heute)
  function bar(label, val, goal, pct, unit, cls) {
    return `<div class="nbar ${cls}"><div class="nbar-top"><span>${label}</span><span class="num"><b>${fmt(val)}</b> / ${fmt(goal)} ${unit}</span></div>
      <div class="nbar-track"><i style="width:${Math.min(100, pct)}%"></i></div></div>`;
  }

  function nutritionCard(n, opts = {}) {
    if (!n || !n.available) return '';
    const left = n.targets.kcal - n.kcal;
    return `<section class="card fade-in nutri" id="nutriCard" data-area="nutri">
      <div class="card-head"><div class="card-title">${ico('bowl', 'sm')}Ernährung heute</div>
        ${opts.list ? "" : `<a class="small" href="#/essen">Details ${ico("next", "sm")}</a>`}</div>
      ${bar('Kalorien', n.kcal, n.targets.kcal, n.kcal_pct, 'kcal', 'k')}
      ${bar('Eiweiß', n.protein, n.targets.protein, n.protein_pct, 'g', 'p')}
      <p class="small muted" style="margin:8px 0 0">${n.entries.length ? (left > 0 ? `Noch etwa ${fmt(left)} kcal bis zum Ziel.` : 'Kalorienziel erreicht.') : 'Noch nichts eingetragen.'}</p>
      <div class="row" style="margin-top:10px">
        <button class="btn sm" data-nutri="quick">${ico('plus', 'sm')}Eintragen</button>
        <button class="btn sm" data-nutri="photo">${ico('camera', 'sm')}Foto schätzen</button>
      </div>
      ${opts.list && n.entries.length ? entryList(n.entries) : ''}
    </section>`;
  }

  function entryList(list) {
    return `<div class="group" style="margin-top:12px">${list.map((e) => `<div class="cell">
      <span class="grow"><b>${esc(e.label || 'Ohne Namen')}</b><div class="small muted">${esc(e.time)} · ${fmt(e.protein)} g Eiweiß${e.source === 'photo' ? ' · geschätzt' : ''}</div></span>
      <span class="num">${fmt(e.kcal)} kcal</span>
      <button class="iconbtn sm" data-ndel="${e.id}" aria-label="Löschen">${ico('trash', 'sm')}</button></div>`).join('')}</div>`;
  }

  /** Buttons in einem Bereich verbinden; after(n) bekommt den neuen Tagesstand */
  function bindNutrition(root, n, after) {
    root.querySelectorAll('[data-nutri]').forEach((b) => b.addEventListener('click', () => {
      if (b.dataset.nutri === 'photo') photoFlow(n, after); else quickSheet(n, null, after);
    }));
    root.querySelectorAll('[data-ndel]').forEach((b) => b.addEventListener('click', async () => {
      b.disabled = true;
      try { const r = await post('nutrition_delete', { id: Number(b.dataset.ndel) }); toast('Gelöscht'); after(r); } catch (e) { toast(e.message, 5000); b.disabled = false; }
    }));
  }

  // ------------------------------------------------------------------ Schnelleingabe
  function quickSheet(n, pre, after) {
    const p = pre || {};
    const recent = (n && n.recent) || [];
    sheet(`<h2>${pre ? 'Schätzung prüfen' : 'Essen eintragen'}</h2>
      ${pre && pre.items && pre.items.length ? `<div class="small secondary" style="margin:-4px 0 10px">${pre.items.map((i) => `${esc(i.name)}${i.amount ? ` (${esc(i.amount)})` : ''}`).join(', ')}</div>` : ''}
      ${pre ? `<div class="banner" style="margin-bottom:10px">${ico('spark', 'sm')}<div class="grow small">KI-Schätzung, Sicherheit: <b>${esc(pre.confidence)}</b>. ${esc(pre.note || '')} Korrigier die Zahlen, wenn du es besser weißt.</div></div>` : ''}
      ${!pre && recent.length ? `<div class="small muted" style="margin-bottom:6px">Schon mal gegessen – antippen:</div><div class="chipsrow">${recent.map((r, i) => `<button type="button" data-rec="${i}">${esc(r.label)} · ${fmt(r.kcal)}</button>`).join('')}</div>` : ''}
      <form id="nf" class="evform">
        <div class="group"><input class="plain" name="label" maxlength="160" placeholder="Was? (z. B. Haferflocken mit Milch)" value="${esc(p.label || '')}"></div>
        <div class="group">
          <div class="cell"><span class="grow">Kalorien</span><input name="kcal" type="number" inputmode="numeric" min="0" max="5000" value="${p.kcal ?? ''}" placeholder="kcal" style="width:110px"></div>
          <div class="cell"><span class="grow">Eiweiß (g)</span><input name="protein" type="number" inputmode="decimal" min="0" max="400" step="1" value="${p.protein ?? ''}" placeholder="g" style="width:110px"></div>
          <div class="cell"><span class="grow">Uhrzeit</span><input name="time" type="time" value="${new Date().toTimeString().slice(0, 5)}"></div>
        </div>
        <input type="hidden" name="carbs" value="${p.carbs ?? ''}"><input type="hidden" name="fat" value="${p.fat ?? ''}">
        <button class="btn primary block">${ico('check', 'sm')}Speichern</button>
      </form>`, (el) => {
      el.querySelectorAll('[data-rec]').forEach((b) => b.addEventListener('click', () => {
        const r = recent[Number(b.dataset.rec)]; const f = el.querySelector('#nf');
        f.label.value = r.label; f.kcal.value = r.kcal; f.protein.value = r.protein;
      }));
      el.querySelector('#nf').addEventListener('submit', async (e) => {
        e.preventDefault();
        const f = e.target; const btn = f.querySelector('button'); btn.disabled = true;
        try {
          const r = await post('nutrition_add', { label: f.label.value, kcal: f.kcal.value, protein: f.protein.value, time: f.time.value,
            carbs: f.carbs.value, fat: f.fat.value, source: pre ? 'photo' : 'quick' });
          closeSheet(); toast('Eingetragen'); after(r);
        } catch (ex) { toast(ex.message, 5000); btn.disabled = false; }
      });
    });
  }

  // ------------------------------------------------------------------ Foto → Schätzung
  function shrink(file) {
    // Auf max. 1024 px verkleinern: spart KI-Kontingent und Datenvolumen
    return new Promise((resolve, reject) => {
      const img = new Image();
      img.onload = () => {
        const s = Math.min(1, 1024 / Math.max(img.width, img.height));
        const c = document.createElement('canvas'); c.width = Math.round(img.width * s); c.height = Math.round(img.height * s);
        c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
        URL.revokeObjectURL(img.src);
        resolve(c.toDataURL('image/jpeg', 0.8).split(',')[1]);
      };
      img.onerror = () => reject(new Error('Foto konnte nicht gelesen werden'));
      img.src = URL.createObjectURL(file);
    });
  }

  function photoFlow(n, after) {
    if (n && !n.photo_consent) {
      sheet(`<h2>Essensfotos freigeben?</h2>
        <p class="secondary">Für die Schätzung wird nur das Foto (verkleinert) und dein optionaler Hinweis an die KI geschickt – keine Namen, keine anderen Daten. Gespeichert wird nur das Ergebnis, nicht das Foto.</p>
        <button class="btn primary block" id="okc">${ico('check', 'sm')}Freigeben</button>
        <button class="btn ghost block" data-close style="margin-top:8px">Lieber nicht – Zahlen selbst eintragen</button>`, (el) => {
        el.querySelector('#okc').onclick = async () => {
          try { await post('ai_photo_consent', { purpose: 'food_photo', allowed: true }); n.photo_consent = true; closeSheet(); photoFlow(n, after); } catch (e) { toast(e.message, 5000); }
        };
      });
      return;
    }
    sheet(`<h2>Foto schätzen</h2>
      <p class="small secondary" style="margin-top:-4px">Foto von oben, ganzer Teller im Bild. Die KI schätzt – du bestätigst.</p>
      <label class="btn block" style="margin-bottom:10px">${ico('camera', 'sm')}Foto aufnehmen oder wählen<input type="file" id="nph" accept="image/*" capture="environment" hidden></label>
      <input id="nhint" maxlength="200" placeholder="Hinweis (optional), z. B. „200 g Reis, mit Öl“">
      <div id="nst" class="small muted" style="margin-top:10px"></div>`, (el) => {
      el.querySelector('#nph').addEventListener('change', async (e) => {
        const file = e.target.files[0]; if (!file) return;
        const st = el.querySelector('#nst');
        st.innerHTML = `Schätze … (dauert ein paar Sekunden)`;
        try {
          const data = await shrink(file);
          const r = await post('nutrition_photo', { mime: 'image/jpeg', data, hint: el.querySelector('#nhint').value });
          quickSheet(n, r, after);
        } catch (ex) { st.innerHTML = `<span style="color:var(--critical)">${esc(ex.message)}</span>`; }
      });
    });
  }

  // ------------------------------------------------------------------ Seite „Ernährung“
  async function renderFood() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div><div class="skeleton"></div>';
    const n = await api('nutrition', { params: { day: today() } });
    if (!n.available) { $app.innerHTML = topbar() + '<div class="empty">Ernährung wird beim nächsten Laden eingerichtet.</div>'; return; }
    const h = n.history || [];
    const max = Math.max(n.targets.kcal * 1.2, ...h.map((d) => d.kcal || 0));
    const logged = h.filter((d) => d.kcal !== null);
    $app.innerHTML = `${topbar()}
      <button class="backlink" type="button">${ico('prev', 'sm')}Zurück</button>
      <header class="header"><div><div class="eyebrow">${esc(dayLabel(today()))}</div><h1>Ernährung</h1></div></header>
      ${nutritionCard(n, { list: true })}
      <section class="card fade-in"><div class="card-head"><div class="card-title">${ico('chart', 'sm')}Letzte 14 Tage</div>
        ${logged.length ? `<span class="tag">Ø ${fmt(logged.reduce((a, d) => a + d.kcal, 0) / logged.length)} kcal · ${fmt(logged.reduce((a, d) => a + d.protein, 0) / logged.length)} g</span>` : ''}</div>
        <div class="nweek">${h.map((d) => `<div title="${esc(d.day)}"><div class="nweek-bar"><i style="height:${d.kcal ? Math.round(d.kcal / max * 100) : 0}%" class="${d.kcal && d.kcal >= n.targets.kcal * 0.9 ? 'ok' : ''}"></i>
          <span class="goal" style="bottom:${Math.round(n.targets.kcal / max * 100)}%"></span></div><span>${D.parseDay(d.day).getDate()}</span></div>`).join('')}</div>
        <p class="small muted" style="margin:8px 0 0">Linie = Ziel. Leere Tage = nichts eingetragen (zählt nicht als 0).</p></section>
      <section class="card"><div class="card-head"><div class="card-title">${ico('target', 'sm')}Deine Ziele</div><button class="btn sm ghost" id="ntg">${ico('edit', 'sm')}Ändern</button></div>
        <div class="mini-grid"><div><b>${fmt(n.targets.kcal)}</b><span>kcal/Tag</span></div><div><b>${fmt(n.targets.protein)} g</b><span>Eiweiß/Tag</span></div></div>
        <p class="small muted" style="margin:8px 0 0">${esc(n.targets.auto ? 'Automatisch ' + n.targets.basis : 'Von dir eingestellt.')}</p></section>`;
    $app.querySelector('.backlink').addEventListener('click', () => history.back());
    bindNutrition($app, n, () => renderFood());
    document.getElementById('ntg').onclick = () => sheet(`<h2>Ernährungsziele</h2>
      <form id="ntf" class="evform"><div class="group">
        <div class="cell"><span class="grow">Kalorien pro Tag</span><input name="kcal" type="number" min="1000" max="6000" value="${n.targets.kcal}" style="width:110px"></div>
        <div class="cell"><span class="grow">Eiweiß pro Tag (g)</span><input name="protein" type="number" min="30" max="400" value="${n.targets.protein}" style="width:110px"></div></div>
        <button class="btn primary block">Speichern</button>
        <button type="button" class="btn ghost block" id="nauto" style="margin-top:8px">Automatisch aus Gewicht</button></form>`, (el) => {
      el.querySelector('#ntf').addEventListener('submit', async (e) => { e.preventDefault(); await post('nutrition_targets', { kcal: e.target.kcal.value, protein: e.target.protein.value }); closeSheet(); renderFood(); });
      el.querySelector('#nauto').onclick = async () => { await post('nutrition_targets', { auto: true }); closeSheet(); renderFood(); };
    });
    D.state.onRefresh = renderFood;
  }

  D.register('essen', renderFood);
  Object.assign(D, { nutritionCard, bindNutrition });
})();
