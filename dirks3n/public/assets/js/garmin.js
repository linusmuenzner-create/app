/* dirks3n – Einstellungen > Garmin (Update 13, Etappe A0)
 * Schlüssel (nur maskiert sichtbar), Ablaufdatum mit Warnung, API-Beschreibung einlesen, „Verbindung testen“ = Entdeckungslauf,
 * Tabelle „Das liefert Garmin für dein Cirqa“. Der Schlüssel geht nur einmal beim Speichern an den Server und kommt nie zurück.
 */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, fmt, toast, api, post, spin, ico, topbar, relTime } = D;

  const stateTag = (s) => `<span class="avail ${s === 'ja' ? 'yes' : s === 'teilweise' ? 'part' : 'no'}">${s === 'ja' ? ico('check', 'sm') + 'ja' : s === 'teilweise' ? 'teilweise' : 'nein'}</span>`;
  const statusTxt = (st) => (st == null ? 'nicht geprüft' : st >= 200 && st < 300 ? `ok (${st})` : `Fehler ${st}`);

  function keyCard(g) {
    const k = g.key;
    const warn = k.warn === 'abgelaufen' ? `<div class="warn">${ico('warn', 'sm')}<span>Der Schlüssel ist abgelaufen. Bitte in Garmin Connect einen neuen erzeugen.</span></div>`
      : k.warn === 'rot' ? `<div class="warn">${ico('warn', 'sm')}<span>Der Schlüssel läuft in ${k.days_left} Tag${k.days_left === 1 ? '' : 'en'} ab.</span></div>`
      : k.warn === 'gelb' ? `<div class="hint warn">${ico('clock', 'sm')}<span>Der Schlüssel läuft in ${k.days_left} Tagen ab (${esc(D.dayLabel(k.expires, { day: 'numeric', month: 'long' }))}).</span></div>` : '';
    return `<section class="bcard" data-area="body"><div class="lbl"><span class="ib">${ico('lock')}</span>Persönlicher API-Schlüssel</div>
      ${!g.crypto ? `<div class="warn">${ico('warn', 'sm')}<span>Verschlüsselung fehlt: In private/config.php muss <code>encryption_key</code> stehen. Ohne ihn speichert die App keinen Schlüssel.</span></div>` : ''}
      ${k.has_key ? `<dl class="kv"><dt>Gespeichert</dt><dd class="mono">${esc(k.masked)}</dd><dt>Seit</dt><dd>${esc(k.saved_at || '–')}</dd><dt>Läuft ab</dt><dd>${k.expires ? esc(D.dayLabel(k.expires, { day: 'numeric', month: 'long', year: 'numeric' })) : 'nicht eingetragen'}</dd></dl>${warn}` :
        '<p class="bsub">Erzeuge in Garmin Connect (im Browser) einen persönlichen API-Schlüssel und füge ihn hier ein. Er wird nur einmal angezeigt.</p>'}
      <form id="gkForm" class="evform2" autocomplete="off">
        <label class="field"><span>${k.has_key ? 'Neuen Schlüssel einfügen (ersetzt den alten)' : 'Schlüssel einfügen'}</span>
          <input name="key" type="password" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="Schlüssel aus Garmin Connect" inputmode="text"></label>
        <label class="field"><span>Ablaufdatum (siehst du beim Erzeugen: 30, 90, 180 Tage oder 1 Jahr)</span><input name="expires" type="date" value="${esc(k.expires || '')}"></label>
        <div class="ev-acts"><button class="btn primary" type="submit">Speichern</button>${k.has_key ? `<button class="btn danger" type="button" id="gkDel">${ico('trash', 'sm')}Schlüssel löschen</button>` : ''}</div>
      </form>
      <p class="small muted" style="margin:8px 0 0">Der Schlüssel wird verschlüsselt gespeichert, nie ins Protokoll geschrieben und nie wieder angezeigt. Dein Garmin-Passwort braucht die App nicht.</p>
    </section>`;
  }

  function specCard(g) {
    return `<section class="bcard" data-area="body"><div class="lbl"><span class="ib">${ico('note')}</span>API-Beschreibung von Garmin</div>
      <p class="bsub">Damit die App weiß, welche Daten Garmin anbietet, liest sie die offizielle Beschreibung ein: Auf developer.garmin.com bei der Personal API die Swagger-/OpenAPI-Datei (JSON) herunterladen und hier auswählen.</p>
      ${g.spec ? `<dl class="kv"><dt>Eingelesen</dt><dd>${esc(g.spec.name)} · ${esc(g.spec.at)}</dd><dt>Abfragen</dt><dd>${fmt(g.spec.endpoints)}</dd></dl>` : ''}
      <label class="btn block file-btn">${ico('upload', 'sm')}${g.spec ? 'Neue Datei einlesen' : 'Datei auswählen'}<input type="file" id="gSpecFile" accept=".json,application/json" hidden></label>
      <details class="ev-more"><summary>Adressen von Hand eintragen</summary>
        <form id="gCfg" class="evform2">
          <label class="field"><span>Token-Adresse</span><input name="token_url" type="url" inputmode="url" value="${esc(g.token_url)}" placeholder="https://…"></label>
          <label class="field"><span>Basis-Adresse der Daten</span><input name="base_url" type="url" inputmode="url" value="${esc(g.base_url)}" placeholder="https://…"></label>
          <div class="ev-row"><label class="field"><span>Abruf tagsüber alle (min)</span><input name="interval_day_min" type="number" inputmode="numeric" min="15" max="240" value="${g.intervals.day}"></label>
          <label class="field"><span>nachts alle (min)</span><input name="interval_night_min" type="number" inputmode="numeric" min="30" max="720" value="${g.intervals.night}"></label></div>
          <button class="btn" type="submit">Speichern</button>
        </form>
      </details>
      ${g.token_style ? `<p class="small muted" style="margin:8px 0 0">Token-Tausch funktioniert mit: ${esc(g.token_style)}</p>` : ''}
    </section>`;
  }

  function discoveryCard(g, fresh) {
    const d = fresh || g.discovery;
    const ready = g.key.has_key && g.spec;
    return `<section class="bcard b-full" data-area="body" id="gDisc"><div class="lbl"><span class="ib">${ico('search')}</span>Das liefert Garmin für dein Cirqa</div>
      ${d ? `<p class="bsub">Letzter Test: ${esc(d.at || d.run_id)}${d.from ? ` · Zeitraum ${esc(d.from)} bis ${esc(d.to)}` : ''}</p>
        <table class="avail-t"><thead><tr><th>Daten</th><th>Verfügbar</th><th>Hinweis</th></tr></thead><tbody>
        ${d.availability.map((a) => `<tr><td>${esc(a.label)}</td><td>${stateTag(a.state)}</td><td class="small secondary">${esc(a.note || (a.where || []).join(', '))}</td></tr>`).join('')}</tbody></table>
        <details class="ev-more"><summary>Einzelne Abfragen (${d.endpoints.length})</summary>
          <ul class="list2 ep-list">${d.endpoints.map((e) => `<li><div class="grow"><div class="t">${esc(e.label)} <span class="mono small muted">${esc(e.path)}</span></div>
            <div class="s">${esc(statusTxt(e.status))} · ${fmt(e.records)} Datensätze${e.oldest ? ` · ältester ${esc(e.oldest)}` : ''}${e.max_days ? ` · bis ${e.max_days} Tage je Abfrage` : ''}${e.note ? ` · ${esc(e.note)}` : ''}</div>
            ${Object.keys(e.fields || {}).length ? `<div class="s mono fieldlist">${Object.entries(e.fields).slice(0, 40).map(([f, t]) => `${esc(f)} <i>${esc(t)}</i>`).join(' · ')}</div>` : ''}</div></li>`).join('')}</ul></details>`
        : `<p class="bsub">${ready ? 'Noch nicht getestet.' : 'Erst Schlüssel speichern und die API-Beschreibung einlesen.'}</p>`}
      <button class="btn primary block" id="gTest" ${ready ? '' : 'disabled'}>${ico('refresh', 'sm')}Verbindung testen</button>
      <button class="btn block" id="gSync" style="margin-top:8px" ${ready ? '' : 'disabled'}>${ico('upload', 'sm')}Jetzt abrufen</button>
      <p class="small muted" style="margin:8px 0 0">Der Test ruft jede Abfrage einmal für die letzten 30 Tage auf (dauert bis zu 2 Minuten). Gespeichert werden Feldnamen und Anzahl, im Protokoll stehen keine Messwerte.</p>
    </section>`;
  }

  function fallbackCard() {
    return `<section class="bcard" data-area="body"><div class="lbl"><span class="ib">${ico('swap')}</span>Wenn die Garmin-API nicht geht</div>
      <ul class="list2"><li><span class="grow"><b>Garmin-Datei importieren</b><br><span class="small secondary">FIT-Dateien oder ZIP aus dem Garmin-Export, CSV aus Garmin Connect</span></span><a class="pill" href="#/einstellungen/garmin-import">Öffnen</a></li>
      <li><span class="grow"><b>Apple Health als Brücke</b><br><span class="small secondary">Garmin Connect schreibt Schlaf, Puls, Schritte und Trainings nach Apple Health; ein Kurzbefehl schickt sie täglich hierher.</span></span><a class="pill" href="#/einstellungen/kurzbefehl">Anleitung</a></li></ul>
    </section>`;
  }

  async function page() {
    $app.innerHTML = topbar() + '<div class="skel" style="height:220px"></div>';
    let g = await api('garmin_status');
    const draw = (fresh) => {
      $app.innerHTML = `${topbar()}<header class="page-h"><div class="eyebrow">Einstellungen · Verbindungen</div><h1>Garmin</h1></header>
        <a class="card cat-link" href="#/einstellungen/datenkatalog"><span class="tile-ico">${ico('search')}</span><span class="grow"><b>Datenkatalog</b><span class="small secondary">Was kommt wirklich an, seit wann, aus welcher Quelle</span></span>${ico('next', 'sm')}</a>
        <div class="bento-wrap"><div class="bento cols-2">${keyCard(g)}${specCard(g)}${discoveryCard(g, fresh)}${fallbackCard()}</div></div>`;
      bind();
    };
    const bind = () => {
      const f = document.getElementById('gkForm');
      f.addEventListener('submit', async (e) => {
        e.preventDefault();
        const done = spin(f.querySelector('[type=submit]'));
        try {
          g = await post('garmin_key', { key: f.key.value, expires: f.expires.value });
          f.key.value = '';
          toast('Gespeichert');
          draw();
        } catch (ex) { done(); toast(ex.message, 5000); }
      });
      const del = document.getElementById('gkDel');
      if (del) del.onclick = async () => {
        if (!(await D.confirmDlg('Schlüssel löschen?', 'Die App kann dann keine Garmin-Daten mehr holen. Gespeicherte Daten bleiben.', 'Löschen'))) return;
        g = await post('garmin_key', { delete: true }); toast('Schlüssel gelöscht'); draw();
      };
      document.getElementById('gSpecFile').addEventListener('change', async (e) => {
        const file = e.target.files[0]; if (!file) return;
        if (file.size > 3 * 1024 * 1024) { toast('Die Datei ist zu groß (höchstens 3 MB).', 5000); return; }
        try {
          const r = await post('garmin_spec', { spec: await file.text(), name: file.name });
          g = r;
          toast(`${r.import.endpoints} Abfragen eingelesen${r.import.missing.length ? ` – es fehlt noch: ${r.import.missing.join(', ')}` : ''}`, 5000);
          draw();
        } catch (ex) { toast(ex.message, 6000); }
      });
      const c = document.getElementById('gCfg');
      c.addEventListener('submit', async (e) => {
        e.preventDefault();
        try { g = await post('garmin_cfg', Object.fromEntries(new FormData(c))); toast('Gespeichert'); draw(); } catch (ex) { toast(ex.message, 5000); }
      });
      document.getElementById('gSync').onclick = async (e) => {
        const done = spin(e.currentTarget);
        try { const r = await post('garmin_sync'); done(); toast(r.message || (r.ok ? 'Fertig' : 'Fehler'), 6000); } catch (ex) { done(); toast(ex.message, 6000); }
      };
      document.getElementById('gTest').onclick = async (e) => {
        const done = spin(e.currentTarget);
        try {
          const r = await post('garmin_test');
          g = r;
          if (r.fail) { done(); toast(r.fail, 7000); return; }
          toast('Test fertig');
          draw(r.run ? { ...r.run, at: 'gerade eben' } : null);
        } catch (ex) { done(); toast(ex.message, 6000); }
      };
    };
    draw();
  }

  D.garminPage = page;
})();
