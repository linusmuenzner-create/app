/* dirks3n – Lernen → Wissensbasis (Update 10): Themen mit Wichtigkeit, Formeln/Begriffe mit Karten-Bewertung,
 * Strategien je Untertest, Quellen, Widersprüche, Version/Alter, Update-Import und Karten-Vorschläge.
 */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, api, post, ico, topbar, toast, spin, subnav } = D;
  const TABS = [['themen', 'Themen'], ['strategien', 'Strategien'], ['test', 'Testaufbau'], ['quellen', 'Quellen'], ['update', 'Update']];
  const CONF = { hoch: 'Sicherheit hoch', mittel: 'Sicherheit mittel', niedrig: 'Sicherheit niedrig' };
  const EVID = { studie: 'durch Studien belegt', offiziell: 'offizielle Regel', erfahrung: 'Erfahrung von Anbietern' };
  const stars = (n) => `<span class="kb-imp" title="Wichtigkeit ${n} von 5" aria-label="Wichtigkeit ${n} von 5">${[1, 2, 3, 4, 5].map((i) => `<i class="${i <= n ? 'on' : ''}"></i>`).join('')}</span>`;
  const srcList = (s) => (s && s.length ? `<div class="small muted">Quellen: ${s.map((x) => (x.url ? `<a href="${esc(x.url)}" target="_blank" rel="noopener noreferrer">${esc(x.name)}</a>` : esc(x.name))).join(' · ')}</div>` : '<div class="small muted">Keine Quelle – eigene Einschätzung</div>');

  async function render(args) {
    const tab = TABS.some(([k]) => k === args[1]) ? args[1] : 'themen';
    $app.innerHTML = topbar() + subnav(D.LEARN_NAV, '#/lernen/wissen') + '<div class="skeleton"></div>';
    const d = await api('kb');
    const head = `${topbar()}${subnav(D.LEARN_NAV, '#/lernen/wissen')}
      <header class="header fade-in"><div><div class="eyebrow">Version ${esc(d.meta.version)} · Stand ${esc(D.dayLabel(d.meta.date, { day: 'numeric', month: 'long', year: 'numeric' }))}</div><h1>Wissensbasis<span class="accent">.</span></h1></div></header>
      ${d.age.stale ? `<div class="warn">${ico('warn', 'sm')}<span>${esc(d.age.warning)}</span></div>` : ''}
      <nav class="chips kb-tabs">${TABS.map(([k, l]) => `<a class="chip ${k === tab ? 'on' : ''}" href="#/lernen/wissen/${k}">${esc(l)}</a>`).join('')}</nav>`;
    const body = { themen: topics, strategien: strategies, test: structure, quellen: sources, update }[tab](d);
    $app.innerHTML = head + body;
    bind(tab, d);
  }

  function topics(d) {
    const books = {};
    d.topics.forEach((t) => { (books[t.book] = books[t.book] || { name: t.book_name, list: [] }).list.push(t); });
    return `<p class="small secondary">Für den TMSnat gibt es keinen offiziellen Themenkatalog. Die Wichtigkeit (1 bis 5) ist deshalb eine begründete Schätzung – vor allem aus dem offiziellen HAM-Nat-Katalog und Erfahrungen von Anbietern. Der Lernplan liest wichtige Abschnitte früher.</p>
      ${d.proposals ? `<section class="card fade-in"><div class="card-head"><div class="card-title">${ico('list', 'sm')}Karten-Vorschläge</div><span class="tag">${d.proposals}</span></div>
        <p class="small secondary" style="margin:0 0 8px">Formeln und Begriffe, die als „unbedingt“ oder „lohnt sich“ bewertet sind und die du noch nicht als Karte hast.</p>
        <button class="btn block" id="kbProp">${ico('plus', 'sm')}Vorschläge ansehen</button></section>` : ''}
      ${Object.entries(books).map(([b, g]) => `<section class="card fade-in f-${esc(b)} kb-book"><div class="card-title" style="margin-bottom:8px">${esc(g.name)} <span class="small muted">· geschätzter Anteil ${Math.round((d.book_share[b] || 0) * 100)} % von Nat</span></div>
        ${g.list.sort((a, c) => c.importance - a.importance).map((t) => `<details class="kb-topic"><summary>${stars(t.importance)}<span class="grow"><b>${esc(t.title)}</b><div class="small secondary">${esc(t.sub)}</div></span></summary>
          <div class="kb-body"><p class="small" style="margin:0 0 6px"><b>Warum ${t.importance}?</b> ${esc(t.why)}</p>
          <div class="small muted">${esc(CONF[t.conf] || t.conf)}${t.estimated ? ' · geschätzt' : ''} · Buchabschnitte ${esc(t.codes.join(', '))}</div>${srcList(t.sources)}
          ${t.items.length ? `<ul class="list kb-items">${t.items.map((i) => `<li><span class="grow"><b>${esc(i.front)}</b><div class="small">${esc(i.back)}</div><div class="small muted">${esc(i.kind_name)} · ${esc(i.why)}</div></span><span class="tag kb-r-${esc(i.rating)}">${esc(i.rating_name)}</span></li>`).join('')}</ul>` : ''}</div></details>`).join('')}</section>`).join('')}
      ${d.contradictions.length ? `<section class="card fade-in"><div class="card-title" style="margin-bottom:8px">${ico('swap', 'sm')}Widersprüche zwischen Quellen</div>
        ${d.contradictions.map((c) => `<div class="kb-contra"><b>${esc(c.topic)}</b><div class="small">A: ${esc(c.a)}</div><div class="small">B: ${esc(c.b)}</div><div class="small secondary">So macht es die App: ${esc(c.handling)}</div>${srcList(c.sources)}</div>`).join('')}</section>` : ''}`;
  }

  function strategies(d) {
    const by = {};
    d.strategies.forEach((s) => { (by[s.subtest] = by[s.subtest] || { name: s.subtest_name, list: [] }).list.push(s); });
    return `<p class="small secondary">Strategien je Untertest. Dabei steht, wie gut sie belegt sind: durch Studien, durch offizielle Regeln oder nur durch Erfahrung von Vorbereitungsanbietern.</p>
      ${Object.entries(by).map(([k, g]) => `<section class="card fade-in f-${esc(k)}"><div class="card-title" style="margin-bottom:8px">${esc(g.name)}</div>
        ${g.list.map((s) => `<div class="kb-strat"><b>${esc(s.title)}</b><p class="small" style="margin:4px 0">${esc(s.text)}</p>
          ${s.steps.length ? `<ol class="small kb-steps">${s.steps.map((x) => `<li>${esc(x)}</li>`).join('')}</ol>` : ''}
          <div class="small muted">${esc(EVID[s.evidence] || s.evidence)}</div>${srcList(s.sources)}</div>`).join('')}</section>`).join('')}
      ${(d.drills || []).length ? `<section class="card fade-in"><div class="card-title" style="margin-bottom:4px">${ico('spark', 'sm')}Kurzübungen</div>
        <p class="small secondary" style="margin:0 0 8px">Eigene Übungsformen (keine Original-TMS-Aufgaben). Der Plan nutzt sie, um deine eingetragene Lernzeit genau zu füllen – schwächster Untertest zuerst.</p>
        ${d.drills.map((x) => `<div class="kb-strat"><b>${esc(x.subtest_name)}: ${esc(x.title)}</b> <span class="small muted">${x.minutes} min</span><p class="small" style="margin:4px 0">${esc(x.text)}</p>${srcList(x.sources)}</div>`).join('')}</section>` : ''}`;
  }

  function structure(d) {
    return `<section class="card fade-in"><div class="card-title" style="margin-bottom:8px">${ico('list', 'sm')}Aufbau des TMSnat</div>
      <ul class="list">${d.structure.map((s) => `<li><span class="grow"><b>${esc(s.name)}</b><div class="small secondary">${esc(s.note)}</div><div class="small muted">${esc(CONF[s.conf] || '')}</div></span><span class="secondary num">${s.tasks} Aufg. · ${s.minutes} min</span></li>`).join('')}</ul></section>
      <section class="card fade-in"><div class="card-title" style="margin-bottom:8px">${ico('info', 'sm')}Wichtige Fakten</div>
      ${d.facts.map((f) => `<div class="kb-contra"><b>${esc(f.topic)}</b>${f.speculative ? ' <span class="tag">unsicher</span>' : ''}<div class="small">${esc(f.text)}</div><div class="small muted">${esc(CONF[f.conf] || '')}</div>${srcList(f.sources)}</div>`).join('')}</section>
      <section class="card fade-in"><div class="card-title" style="margin-bottom:8px">${ico('warn', 'sm')}Was offen ist</div>
      <ul class="small kb-steps">${(d.meta.gaps || []).map((g) => `<li>${esc(g)}</li>`).join('')}</ul></section>`;
  }

  function sources(d) {
    const T = { offiziell: 'offiziell', studie: 'Studie', nachschlagewerk: 'Nachschlagewerk', anbieter: 'Anbieter' };
    return `<p class="small secondary">${esc(d.meta.method)} Abgerufen am ${esc(D.dayLabel(d.retrieved, { day: 'numeric', month: 'long', year: 'numeric' }))}. Seriosität: 3 = offiziell oder wissenschaftlich, 1 = einzelner Anbieter.</p>
      <section class="card fade-in"><ul class="list">${d.sources.sort((a, b) => b.serious - a.serious).map((s) => `<li><span class="grow"><b>${s.url ? `<a href="${esc(s.url)}" target="_blank" rel="noopener noreferrer">${esc(s.name)}</a>` : esc(s.name)}</b><div class="small muted">${esc(T[s.type] || s.type)}</div></span><span class="tag">Seriosität ${s.serious}</span></li>`).join('')}</ul></section>`;
  }

  function update(d) {
    return `<section class="card fade-in"><div class="card-title" style="margin-bottom:6px">${ico('upload', 'sm')}Update einspielen</div>
      <p class="small secondary" style="margin:0 0 8px">Eine neue Version als JSON-Datei auswählen. Du siehst erst eine Vorschau mit den Änderungen. Vor dem Übernehmen wird automatisch eine Sicherung gemacht, und die alte Version bleibt gespeichert.</p>
      <input type="file" id="kbFile" accept="application/json,.json">
      <div id="kbPrev"></div>
      <a class="btn ghost block" href="api.php?a=kb_export" style="margin-top:10px">${ico('down', 'sm')}Aktuelle Version als Vorlage herunterladen</a></section>
      <section class="card fade-in"><div class="card-title" style="margin-bottom:8px">${ico('refresh', 'sm')}Versionen</div>
      <ul class="list">${d.versions.map((v) => `<li><span class="grow"><b>${esc(v.version)}</b> vom ${esc(v.date)}<div class="small muted">${v.origin === 'import' ? 'eingespielt' : 'mitgeliefert'} am ${esc(v.created_at.slice(0, 10))}</div></span>
        ${v.active ? '<span class="tag">aktiv</span>' : `<button class="btn sm ghost" data-act="${v.id}">Aktivieren</button>`}</li>`).join('')}</ul></section>`;
  }

  function bind(tab, d) {
    const pb = document.getElementById('kbProp');
    if (pb) pb.onclick = () => proposals();
    if (tab !== 'update') return;
    let json = '';
    document.getElementById('kbFile').addEventListener('change', async (e) => {
      const f = e.target.files[0]; if (!f) return;
      if (f.size > 2000000) { toast('Datei zu groß (höchstens 2 MB).', 5000); return; }
      json = await f.text();
      const box = document.getElementById('kbPrev');
      try {
        const p = await post('kb_import', { json, apply: false });
        box.innerHTML = `<div class="kb-prev"><b>Version ${esc(p.version)} vom ${esc(p.date)}</b> (jetzt: ${esc(p.current.version)} vom ${esc(p.current.date)})
          <div class="small">${p.counts.topics} Themen · ${p.counts.items} Formeln/Begriffe · ${p.counts.strategies} Strategien · ${p.counts.sources} Quellen</div>
          ${p.changes.length ? `<div class="small" style="margin-top:6px"><b>Geänderte Wichtigkeiten:</b><br>${p.changes.slice(0, 20).map((c) => `${esc(c.topic)}: ${c.from === null ? 'neu' : c.from} → ${c.to === null ? 'entfällt' : c.to}`).join('<br>')}</div>` : ''}
          ${p.errors.length ? `<div class="small" style="color:var(--critical);margin-top:6px"><b>Fehler:</b> ${p.errors.map(esc).join('; ')}</div>` : ''}
          ${p.warnings.length ? `<div class="small" style="color:var(--warning);margin-top:6px">${p.warnings.slice(0, 10).map(esc).join('<br>')}</div>` : ''}
          ${p.errors.length ? '' : `<button class="btn primary block" id="kbApply" style="margin-top:10px">Übernehmen</button>`}</div>`;
        const ab = document.getElementById('kbApply');
        if (ab) ab.onclick = async () => {
          if (!confirm('Neue Version übernehmen? Die alte bleibt gespeichert und kann wieder aktiviert werden.')) return;
          const done = spin(ab, '');
          try { await post('kb_import', { json, apply: true }); toast('Wissensbasis aktualisiert – der Lernplan wird neu verteilt'); render(['wissen', 'update']); } catch (ex) { toast(ex.message, 6000); done(); }
        };
      } catch (ex) { box.innerHTML = `<p class="small" style="color:var(--critical)">${esc(ex.message)}</p>`; }
    });
    $app.querySelectorAll('[data-act]').forEach((b) => b.addEventListener('click', async () => {
      if (!confirm('Diese Version aktivieren?')) return;
      const done = spin(b, '');
      try { await post('kb_activate', { id: Number(b.dataset.act) }); toast('Version aktiviert'); render(['wissen', 'update']); } catch (ex) { toast(ex.message, 6000); done(); }
    }));
  }

  async function proposals() {
    const { proposals: list } = await api('kb_proposals');
    D.sheet(`<h2 style="margin:0 0 6px">Karten-Vorschläge</h2><p class="small secondary" style="margin:0 0 10px">Haken setzen und übernehmen. Die Karten landen in deinen Karteikarten (heute fällig) und laufen dann mit der normalen Wiederholung.</p>
      <div class="row" style="gap:8px;margin-bottom:8px"><button class="btn sm ghost" id="kbAll">Alle „Unbedingt“ wählen</button></div>
      <form id="kbForm"><ul class="list">${list.map((p) => `<li><label class="row grow" style="gap:10px;align-items:flex-start"><input type="checkbox" name="k" value="${esc(p.key)}" data-r="${esc(p.rating)}">
        <span class="grow"><b>${esc(p.front)}</b><div class="small">${esc(p.back)}</div><div class="small muted">${esc(p.book_name)} · ${esc(p.topic)} · ${esc(p.kind_name)}</div></span><span class="tag kb-r-${esc(p.rating)}">${esc(p.rating_name)}</span></label></li>`).join('')}</ul>
      <button class="btn primary block" type="submit" style="margin-top:10px">Ausgewählte als Karten anlegen</button></form>`);
    document.getElementById('kbAll').onclick = () => document.querySelectorAll('#kbForm [data-r="unbedingt"]').forEach((c) => { c.checked = true; });
    document.getElementById('kbForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      const keys = [...e.target.querySelectorAll('[name=k]:checked')].map((c) => c.value);
      if (!keys.length) { toast('Nichts ausgewählt'); return; }
      const done = spin(e.target.querySelector('[type=submit]'), '');
      try { const r = await post('kb_cards', { keys }); D.closeSheet(); toast(`${r.added} Karte${r.added === 1 ? '' : 'n'} angelegt${r.duplicates ? `, ${r.duplicates} schon vorhanden` : ''}`); render(['wissen']); } catch (ex) { toast(ex.message, 6000); done(); }
    });
  }

  D.learnKnowledge = render;
})();
