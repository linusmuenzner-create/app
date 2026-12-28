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

  /** Fehler von Garmin als Meldung in der Karte: Titel, Text, nächste Handlung, Details einklappbar */
  function errNotice(e, id) {
    const det = [e.status ? `HTTP ${e.status}` : '', e.content_type ? `Format: ${e.content_type}` : '', e.at ? `Zeit: ${e.at}` : '', e.detail ? `Antwort von Garmin: ${e.detail}` : 'Antwort von Garmin: (leer)'].filter(Boolean).join('\n');
    return D.noticeHtml({ kind: 'error', id, title: e.title || 'Garmin-Fehler', text: e.text || '', action: e.action || '', detail: e.status != null ? det : '' }) +
      (e.fallback ? `<p class="small" style="margin:-2px 0 10px"><a href="#/einstellungen/garmin-import">Garmin-Datei importieren</a> · <a href="#/einstellungen/kurzbefehl">Apple-Health-Kurzbefehl</a></p>` : '');
  }
  /** Länge und Form schon beim Einfügen prüfen (der Server prüft beim Speichern noch einmal) */
  function shapeText(raw) {
    if (!raw) return '';
    const invisible = /[\u200B-\u200D\u2060\uFEFF\u00AD\u00A0\s]/.test(raw) || /^["'“„«]|["'”»]$/.test(raw.trim()) || /^apikey\s/i.test(raw.trim());
    const k = raw.replace(/[\u200B-\u200D\u2060\uFEFF\u00AD\u00A0\s]+/g, '').replace(/^(Authorization:)?(ApiKey|Bearer)[:=]?/i, '').replace(/^["'`“„«‘<]+|["'`”»’>]+$/g, '');
    if (k.length < 20) return `${k.length} Zeichen. Der Schlüssel sieht abgeschnitten aus.`;
    if (/[^\x21-\x7E]/.test(k)) return `${k.length} Zeichen. Er enthält Zeichen, die in einem Schlüssel nicht vorkommen.`;
    if (/(\.\.\.|…)$/.test(k)) return 'Der Schlüssel endet mit „…“. Er wurde gekürzt kopiert.';
    return `${k.length} Zeichen, sieht vollständig aus.${invisible ? ' Leerzeichen und unsichtbare Zeichen entferne ich beim Speichern.' : ''}`;
  }
  function keyCard(g) {
    const k = g.key;
    const warn = k.warn === 'abgelaufen' ? `<div class="warn">${ico('warn', 'sm')}<span>Der Schlüssel ist abgelaufen. Bitte in Garmin Connect einen neuen erzeugen.</span></div>`
      : k.warn === 'rot' ? `<div class="warn">${ico('warn', 'sm')}<span>Der Schlüssel läuft in ${k.days_left} Tag${k.days_left === 1 ? '' : 'en'} ab.</span></div>`
      : k.warn === 'gelb' ? `<div class="hint warn">${ico('clock', 'sm')}<span>Der Schlüssel läuft in ${k.days_left} Tagen ab (${esc(D.dayLabel(k.expires, { day: 'numeric', month: 'long' }))}).</span></div>` : '';
    return `<section class="bcard" data-area="body"><div class="lbl"><span class="ib">${ico('lock')}</span>Persönlicher API-Schlüssel</div>
      ${!g.crypto ? `<div class="warn">${ico('warn', 'sm')}<span>Verschlüsselung fehlt: In private/config.php muss <code>encryption_key</code> stehen. Ohne ihn speichert die App keinen Schlüssel.</span></div>` : ''}
      ${k.has_key ? `<dl class="kv"><dt>Gespeichert</dt><dd class="mono">${esc(k.masked)}</dd>${k.length ? `<dt>Länge</dt><dd>${k.length} Zeichen</dd>` : ''}<dt>Seit</dt><dd>${esc(k.saved_at || '–')}</dd><dt>Läuft ab</dt><dd>${k.expires ? esc(D.dayLabel(k.expires, { day: 'numeric', month: 'long', year: 'numeric' })) : 'nicht eingetragen'}</dd></dl>${warn}` :
        '<p class="bsub">Erzeuge in Garmin Connect (im Browser) einen persönlichen API-Schlüssel und füge ihn hier ein. Er wird nur einmal angezeigt.</p>'}
      ${k.last_error ? errNotice(k.last_error, 'gkErr') : ''}
      <form id="gkForm" class="evform2" autocomplete="off">
        <label class="field"><span>${k.has_key ? 'Neuen Schlüssel einfügen (ersetzt den alten)' : 'Schlüssel einfügen'}</span>
          <input name="key" type="password" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="Schlüssel aus Garmin Connect" inputmode="text" aria-describedby="gkShape"></label>
        <p class="small secondary" id="gkShape" aria-live="polite" style="margin:-4px 0 4px"></p>
        <label class="field"><span>Ablaufdatum (siehst du beim Erzeugen: 30, 90, 180 Tage oder 1 Jahr)</span><input name="expires" type="date" value="${esc(k.expires || '')}"></label>
        <div class="ev-acts"><button class="btn primary" type="submit">Speichern</button>${k.has_key ? `<button class="btn danger" type="button" id="gkDel">${ico('trash', 'sm')}Schlüssel löschen</button>` : ''}</div>
      </form>
      <p class="small muted" style="margin:8px 0 0">Der Schlüssel wird verschlüsselt gespeichert, nie ins Protokoll geschrieben und nie wieder angezeigt. Dein Garmin-Passwort braucht die App nicht.</p>
    </section>`;
  }

  function specCard(g) {
    return `<section class="bcard" data-area="body"><div class="lbl"><span class="ib">${ico('note')}</span>API-Beschreibung von Garmin</div>
      <p class="bsub">${g.spec && /^eingebaut/.test(g.spec.name) ? 'Die Abfragen der Garmin Connect Personal API sind fest eingebaut. Du musst keine Datei hochladen. Nur falls Garmin die Schnittstelle ändert, kannst du hier eine neue Beschreibung (JSON) einlesen.' : 'Damit die App weiß, welche Daten Garmin anbietet, liest sie die offizielle Beschreibung ein: Auf developer.garmin.com bei der Personal API die Swagger-/OpenAPI-Datei (JSON) herunterladen und hier auswählen.'}</p>
      ${g.spec ? `<dl class="kv"><dt>Quelle</dt><dd>${esc(g.spec.name)} · ${esc(g.spec.at)}</dd><dt>Abfragen</dt><dd>${fmt(g.spec.endpoints)}</dd></dl>` : ''}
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
        : `<p class="bsub">${ready ? 'Noch nicht getestet.' : (g.spec ? 'Erst den Schlüssel speichern.' : 'Erst Schlüssel speichern und die API-Beschreibung einlesen.')}</p>`}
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
        <a class="card cat-link" href="#/einstellungen/garmin/vollstaendigkeit"><span class="tile-ico">${ico('check')}</span><span class="grow"><b>Vollständigkeit</b><span class="small secondary">Kommt alles an? Lücken, Abrufe pro Tag, neue Felder, Diagnose-Bericht</span></span>${ico('next', 'sm')}</a>
        <a class="card cat-link" href="#/einstellungen/datenkatalog"><span class="tile-ico">${ico('search')}</span><span class="grow"><b>Datenkatalog</b><span class="small secondary">Was kommt wirklich an, seit wann, aus welcher Quelle</span></span>${ico('next', 'sm')}</a>
        <div class="bento-wrap"><div class="bento cols-2">${keyCard(g)}${specCard(g)}${discoveryCard(g, fresh)}${fallbackCard()}</div></div>`;
      bind();
    };
    const bind = () => {
      const f = document.getElementById('gkForm');
      const shape = document.getElementById('gkShape');
      f.key.addEventListener('input', () => { shape.textContent = shapeText(f.key.value); });
      f.addEventListener('submit', async (e) => {
        e.preventDefault();
        const done = spin(f.querySelector('[type=submit]'));
        try {
          g = await post('garmin_key', { key: f.key.value, expires: f.expires.value });
          f.key.value = '';
          draw();
          const c = (g.cleaned || []).length ? ` Entfernt: ${g.cleaned.join(', ')}.` : '';
          D.notice(document.querySelector('#gkForm .ev-acts'), { kind: 'ok', text: 'Gespeichert.' + c + ' Tippe jetzt auf „Verbindung testen“.' });
        } catch (ex) { done(); D.notice(f.querySelector('.ev-acts'), { kind: 'error', title: 'Nicht gespeichert', text: ex.message }); }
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
        const at = e.currentTarget;
        try { const r = await post('garmin_sync'); done(); D.notice(at, { kind: r.ok ? 'ok' : 'error', text: r.message || (r.ok ? 'Fertig' : 'Abruf hat nicht geklappt.') }); } catch (ex) { done(); D.notice(at, { kind: 'error', text: ex.message }); }
      };
      document.getElementById('gTest').onclick = async (e) => {
        const done = spin(e.currentTarget);
        try {
          const r = await post('garmin_test');
          g = r;
          if (r.fail) { done(); draw(); const i = r.fail_info || { title: 'Test nicht möglich', text: r.fail };
            const slot = document.getElementById('gTest'); slot.insertAdjacentHTML('afterend', errNotice(i, 'gTestErr')); document.getElementById('gTestErr').scrollIntoView({ block: 'nearest' }); return; }
          toast('Test fertig');
          draw(r.run ? { ...r.run, at: 'gerade eben' } : null);
        } catch (ex) { done(); D.notice(document.getElementById('gTest'), { kind: 'error', title: 'Test nicht möglich', text: ex.message, action: 'Internetverbindung prüfen und noch einmal tippen.' }); }
      };
    };
    draw();
  }

  // ================================================================== Update 15: Einstellungen > Garmin > Vollständigkeit
  const lvlTag = (r) => `<span class="avail ${r.level === 'ja' ? 'yes' : r.level === 'teilweise' ? 'part' : 'no'}">${esc(r.status)}</span>`;
  const dShort = (d) => { const [, m, t] = String(d).split('-'); return `${+t}.${+m}.`; };
  const gapTxt = (g) => {
    if (!g.length) return '';
    const shown = g.slice(0, 6).map(dShort).join(', ');
    return `${g.length} ${g.length === 1 ? 'Tag fehlt' : 'Tage fehlen'}: ${shown}${g.length > 6 ? ' …' : ''}`;
  };

  function fullCards(o) {
    const b = o.band || {};
    const maxReq = Math.max(1, ...(o.requests_per_day || []).map((r) => +r.n));
    const head = `<section class="bcard" data-area="body"><div class="lbl"><span class="ib">${ico('refresh')}</span>Stand</div>
      <ul class="list2">
        <li><span class="grow"><b>Dein Band</b><br><span class="small ${b.warn ? 'gv-warn' : 'secondary'}">${esc(b.text || 'Band zuletzt synchronisiert: noch nie')}</span>${b.warn && b.hint ? `<br><span class="small">${esc(b.hint)}</span>` : ''}</span></li>
        <li><span class="grow"><b>Abruf durch die App</b><br><span class="small secondary">${esc(o.light ? o.light.text : '')}</span></span></li>
        <li><span class="grow"><b>Takt</b><br><span class="small secondary">tagsüber alle ${o.interval.day} Min., nachts alle ${o.interval.night} Min.; stündlich die letzten 3 Tage, nachts 14 Tage, wöchentlich 90 Tage</span></span></li>
        ${o.fails ? `<li><span class="grow"><b>Fehlversuche in Folge: ${o.fails}</b><br><span class="small secondary">${esc(o.last_error || '')}</span></span></li>` : o.last_error ? `<li><span class="grow"><b>Letzter Hinweis</b><br><span class="small secondary">${esc(o.last_error)}</span></span></li>` : ''}
      </ul>
      <div class="small muted" style="margin-top:10px">Abrufe pro Tag (heute ${o.requests_today})</div>
      <div class="reqbars">${(o.requests_per_day || []).map((r) => `<div title="${esc(r.d)}: ${r.n} Abrufe${+r.n429 ? `, ${r.n429}× zu viele (429)` : ''}${+r.n5xx ? `, ${r.n5xx}× Server-Fehler` : ''}"><i style="height:${Math.max(4, Math.round(+r.n / maxReq * 48))}px" class="${+r.n429 || +r.n5xx ? 'bad' : ''}"></i><span>${dShort(r.d)}</span><b>${r.n}</b></div>`).join('') || '<p class="small muted">Noch keine Abrufe protokolliert.</p>'}</div>
    </section>`;
    const hist = o.history || {};
    const histCard = `<section class="bcard" data-area="body"><div class="lbl"><span class="ib">${ico('calendar')}</span>Verlauf nachladen</div>
      <div class="pbar2 ${hist.done ? 'p-ok' : ''}" style="--p:${(hist.pct || 0) / 100}"><i></i></div>
      <p class="small secondary" style="margin:6px 0 0">${hist.done ? 'Fertig.' : `${hist.pct || 0} % – läuft nachts und in Pausen mit, damit der Live-Abruf nicht gebremst wird.`}${hist.oldest ? ` Ältester Tag mit Daten: ${esc(hist.oldest)}.` : ''}</p>
      <ul class="list2" style="margin-top:8px">${(o.passes || []).map((p) => `<li><span class="grow"><b>${esc(p.name)}</b></span><span class="small secondary">${p.running ? 'läuft' : p.finished ? esc(relTime(p.finished)) : 'noch nie'}</span></li>`).join('')}
      ${o.child_queue ? `<li><span class="grow"><b>Warten auf Einzelabruf</b> <span class="small secondary">(Aktivitätsdetails, FIT-Dateien)</span></span><span class="small secondary">${o.child_queue}</span></li>` : ''}</ul>
    </section>`;
    const matrix = `<section class="bcard span-2" data-area="body"><div class="lbl"><span class="ib">${ico('check')}</span>Was kommt an (letzte 30 Tage)</div>
      <table class="avail-t"><thead><tr><th>Datenart</th><th>Tage</th><th>Status</th></tr></thead><tbody>
      ${o.matrix.map((r) => `<tr><td><b>${esc(r.name)}</b>${r.gaps.length ? `<br><span class="small secondary">${esc(gapTxt(r.gaps))}</span>` : ''}${r.last_day && r.level !== 'ja' ? `<br><span class="small muted">zuletzt ${esc(r.last_day)}</span>` : ''}</td><td class="mono">${r.days}/${r.window}</td><td class="gv-st">${lvlTag(r)}</td></tr>`).join('')}
      </tbody></table>
      <p class="small muted" style="margin:0 0 10px">„Noch nie geliefert“ heißt: Garmin hat für dein Band bisher nichts geschickt. Die App rechnet dafür nichts aus.</p>
      <button class="btn primary block" id="gvRepair" ${o.configured ? '' : 'disabled'}>${ico('refresh', 'sm')}Jetzt nachladen${o.gap_days.length ? ` (${o.gap_days.length} ${o.gap_days.length === 1 ? 'Tag' : 'Tage'})` : ''}</button>
      ${o.repair_queue.length ? `<p class="small secondary" style="margin:6px 0 0">In der Warteschlange: ${o.repair_queue.length} Tage, werden in den nächsten Läufen geholt.</p>` : ''}
    </section>`;
    const eps = `<section class="bcard span-2" data-area="body"><div class="lbl"><span class="ib">${ico('list')}</span>Abfragen</div>
      <ul class="list2">${o.endpoints.map((e) => `<li><span class="grow"><b>${esc(e.label)}</b> <span class="small muted">${esc(e.kind)}</span><br><span class="small secondary mono">${esc(e.path)}</span>${e.error ? `<br><span class="small gv-warn">${esc(e.error)}</span>` : ''}</span>
        <span class="small secondary" style="text-align:right">${!e.enabled ? 'aus' : e.status == null ? 'nie' : statusTxt(e.status)}${e.at ? `<br>${esc(relTime(e.at))}` : ''}${e.records != null ? `<br>${e.records} Datensätze` : ''}</span></li>`).join('') || '<li class="small muted">Noch keine API-Beschreibung eingelesen.</li>'}</ul>
    </section>`;
    const fields = `<section class="bcard span-2" data-area="body"><div class="lbl"><span class="ib">${ico('search')}</span>Neue Felder entdeckt <span class="small muted">(${o.fields_new.length} von ${o.fields_total})</span></div>
      <p class="small secondary" style="margin:0 0 8px">Garmin schickt Felder, die die App noch nicht auswertet. Sie werden trotzdem gespeichert. Zahlen kannst du als eigene Kennzahl freigeben.</p>
      <ul class="list2">${o.fields_new.slice(0, 40).map((f) => `<li><span class="grow"><b class="mono">${esc(f.path)}</b><br><span class="small secondary">${esc(f.dtype)} · ${esc(f.ftype)} · ${f.seen}× gesehen</span></span>
        ${/zahl/i.test(f.ftype) ? `<button class="pill" data-rel="${esc(f.dtype)}|${esc(f.path)}">Freigeben</button>` : ''}<button class="pill ghost" data-ign="${esc(f.dtype)}|${esc(f.path)}">Ausblenden</button></li>`).join('') || '<li class="small muted">Keine neuen Felder.</li>'}</ul>
      ${o.fields_released.length ? `<div class="small muted" style="margin-top:10px">Freigegeben: ${o.fields_released.map((f) => esc(f.path)).join(', ')}</div>` : ''}
    </section>`;
    const cmp = `<section class="bcard span-2" data-area="body"><div class="lbl"><span class="ib">${ico('swap')}</span>Tag vergleichen</div>
      <p class="small secondary" style="margin:0 0 8px">Wähle einen Tag und lege die Garmin-Connect-App daneben. Stimmt etwas nicht, tippe auf den Wert und melde die Abweichung.</p>
      <form id="gvCmp" class="row" style="gap:8px"><input type="date" name="day" aria-label="Tag zum Vergleichen" value="${D.addDays(D.today(), -1)}" max="${D.today()}" style="flex:1"><button class="btn" type="submit">Anzeigen</button></form>
      <div id="gvCmpOut"></div>
      ${o.reports.length ? `<div class="small muted" style="margin-top:10px">Gemeldet: ${o.reports.map((r) => `${esc(r.day)} ${esc(r.metric)} (App: ${esc(r.app_value)})`).join(' · ')}</div>` : ''}
    </section>`;
    const diag = `<section class="bcard span-2" data-area="body"><div class="lbl"><span class="ib">${ico('upload')}</span>Diagnose-Bericht</div>
      <p class="small secondary" style="margin:0 0 8px">Fasst zusammen, was ankommt und was fehlt. Enthält keinen Schlüssel, kein Token und keine Messwerte. Du kannst ihn kopieren und an Claude schicken.</p>
      <button class="btn block" id="gvDiag">Bericht erstellen</button><div id="gvDiagOut"></div>
    </section>`;
    return `<div class="bento-wrap"><div class="bento cols-2">${head}${histCard}${matrix}${eps}${fields}${cmp}${diag}</div></div>`;
  }

  async function fullPage() {
    $app.innerHTML = topbar() + '<div class="skel" style="height:320px"></div>';
    let o;
    try { o = await api('garmin_full'); } catch (ex) { $app.innerHTML = topbar() + `<p class="empty">${esc(ex.message)}</p>`; return; }
    const draw = () => {
      $app.innerHTML = `${topbar()}<header class="page-h"><div class="eyebrow">Einstellungen · Garmin</div><h1>Vollständigkeit</h1></header>${fullCards(o)}`;
      bind();
    };
    const bind = () => {
      document.getElementById('gvRepair').onclick = async (e) => {
        const done = spin(e.currentTarget);
        try { const r = await post('garmin_repair', {}); o = r; toast(r.run ? r.run.message : 'Fertig', 6000); draw(); } catch (ex) { done(); toast(ex.message, 6000); }
      };
      $app.querySelectorAll('[data-rel]').forEach((b) => b.onclick = async () => {
        const [dtype, path] = b.dataset.rel.split('|');
        const name = prompt('Name der neuen Kennzahl', path.split('.').pop());
        if (name === null) return;
        const unit = prompt('Einheit (leer lassen, wenn keine)', '') ?? '';
        try { o = await post('garmin_field', { dtype, path, name, unit }); toast('Freigegeben – Werte erscheinen nach dem nächsten Abruf'); draw(); } catch (ex) { toast(ex.message, 6000); }
      });
      $app.querySelectorAll('[data-ign]').forEach((b) => b.onclick = async () => {
        const [dtype, path] = b.dataset.ign.split('|');
        try { o = await post('garmin_field', { dtype, path, do: 'ignore' }); draw(); } catch (ex) { toast(ex.message, 6000); }
      });
      const f = document.getElementById('gvCmp');
      f.addEventListener('submit', async (e) => {
        e.preventDefault();
        const out = document.getElementById('gvCmpOut');
        out.innerHTML = '<div class="skel" style="height:120px"></div>';
        try {
          const c = await api('garmin_compare', { day: f.day.value });
          out.innerHTML = Object.entries(c.groups).map(([g, rows]) => `<details class="table"${g === 'aktivitaet' || g === 'schlaf' ? ' open' : ''}><summary>${esc((c.group_names || {})[g] || g)}</summary>
            <table class="data"><tbody>${rows.map((r) => `<tr><td>${esc(r.name)}${r.source ? `<br><span class="small muted">${esc(r.source)}</span>` : ''}</td><td>${r.value === null ? '<span class="muted">nicht vorhanden</span>' : esc(r.text)}</td><td><button class="pill ghost" data-rep="${esc(r.key)}" aria-label="Abweichung bei ${esc(r.name)} melden">Melden</button></td></tr>`).join('')}</tbody></table></details>`).join('')
            + `<p class="small secondary">Trainings an diesem Tag: ${c.workouts.length ? c.workouts.map((w) => `${esc(w.activity)} ${esc(String(w.start_at).slice(11, 16))} (${esc(w.source)})`).join(', ') : 'keine'}. Rohdaten von Garmin: ${c.raw_types.length ? esc(c.raw_types.join(', ')) : 'keine'}.</p>`;
          out.querySelectorAll('[data-rep]').forEach((b) => b.onclick = async () => {
            const note = prompt('Was zeigt Garmin Connect für diesen Wert? (z. B. „9.120 Schritte“)', '');
            if (note === null) return;
            try { await post('garmin_report', { day: f.day.value, metric: b.dataset.rep, note }); toast('Abweichung gespeichert. Sie steht auch im Diagnose-Bericht.'); } catch (ex) { toast(ex.message, 6000); }
          });
        } catch (ex) { out.innerHTML = `<p class="small gv-warn">${esc(ex.message)}</p>`; }
      });
      document.getElementById('gvDiag').onclick = async (e) => {
        const done = spin(e.currentTarget);
        try {
          const r = await api('garmin_diagnosis');
          done();
          const out = document.getElementById('gvDiagOut');
          out.innerHTML = `<textarea readonly rows="12" class="mono diag-t">${esc(r.text)}</textarea><button class="btn block" id="gvCopy" style="margin-top:8px">Kopieren</button>`;
          document.getElementById('gvCopy').onclick = async () => {
            try { await navigator.clipboard.writeText(r.text); toast('Kopiert'); } catch { out.querySelector('textarea').select(); toast('Markiert – jetzt mit Kopieren übernehmen'); }
          };
        } catch (ex) { done(); D.notice(document.getElementById('gTest'), { kind: 'error', title: 'Test nicht möglich', text: ex.message, action: 'Internetverbindung prüfen und noch einmal tippen.' }); }
      };
    };
    draw();
  }

  D.garminPage = page;
  D.settingsPages = Object.assign(D.settingsPages || {}, { garmin: (rest = []) => (rest[0] === 'vollstaendigkeit' ? fullPage() : page()) });
})();
