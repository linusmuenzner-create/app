/* dirks3n – Profil & Einstellungen, Mitteilungen */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, state, esc, fmt, toast, api, post, spin, ico, topbar, relTime, goalList, setTheme, sheet, closeSheet } = D;

  function fitbitCard(g) {
    if (!g.configured) {
      const issues = g.config_issues || [];
      return `<section class="card"><div class="card-head"><div class="card-title">${ico('watch', 'sm')}Fitbit</div><span class="tag">nicht eingerichtet</span></div>
        <p class="small secondary" style="margin:0 0 8px">Der Knopf „Mit Google verbinden“ erscheint, sobald in <b>private/config.php</b> alles stimmt. Das fehlt noch:</p>
        ${issues.length ? issues.map((i) => `<div class="warn" style="margin-top:6px">${ico('warn', 'sm')}<span>${esc(i)}</span></div>`).join('') : '<p class="small muted">Konfiguration unvollständig (siehe docs/GOOGLE-HEALTH.md).</p>'}</section>`;
    }
    if (!g.connected && !g.reauth) {
      return `<section class="card"><div class="card-head"><div class="card-title">${ico('watch', 'sm')}Fitbit</div><span class="tag">nicht verbunden</span></div>
        <p class="small secondary" style="margin:0 0 14px">Verbinde deine Charge 6 über dein Google-Konto. dirks3n liest nur – es schreibt nichts zurück.</p>
        <a class="btn primary block" href="google-connect.php">${ico('link', 'sm')}Mit Google verbinden</a></section>`;
    }
    const dev = (g.devices || []).find((x) => x.type === 'TRACKER') || (g.devices || [])[0];
    return `<section class="card">
      <div class="card-head"><div class="card-title">${ico('watch', 'sm')}Fitbit</div>${g.reauth ? `<span class="status warning">${ico('warn', 'sm')}Abgelaufen</span>` : `<span class="status good">${ico('check', 'sm')}Verbunden</span>`}</div>
      ${g.reauth ? `<div class="warn" style="margin:0 0 14px">${ico('warn', 'sm')}<span>Google verlangt eine neue Zustimmung (im Testmodus alle 7 Tage). Einmal neu verbinden – die Daten bleiben erhalten.</span></div>` : ''}
      <dl class="kv">
        <dt>Gerät</dt><dd>${esc(dev ? dev.name : 'Fitbit')}</dd>
        ${dev && dev.battery != null ? `<dt>Akku</dt><dd>${fmt(dev.battery)} %</dd>` : ''}
        ${dev && dev.last_sync ? `<dt>Uhr → Fitbit-App</dt><dd>${esc(relTime(dev.last_sync))}</dd>` : ''}
        <dt>Fitbit-App → dirks3n</dt><dd>${g.last_sync ? esc(relTime(g.last_sync)) : 'noch nie'}</dd>
        <dt>Verlauf (${fmt(g.backfill_days)} Tage)</dt><dd>${fmt(g.backfill_percent)} %</dd>
      </dl>
      ${g.backfill_percent < 100 ? `<div class="progress" style="margin:-6px 0 14px"><i style="width:${g.backfill_percent}%"></i></div>` : ''}
      ${g.missing_scopes && g.missing_scopes.length ? `<div class="warn" style="margin:0 0 14px">${ico('warn', 'sm')}<span>Nicht freigegeben: ${esc(g.missing_scopes.join(', '))}. Neu verbinden und alle Häkchen setzen.</span></div>` : ''}
      ${g.error && !g.reauth ? `<p class="small muted" style="margin:0 0 12px">${esc(g.error)}</p>` : ''}
      <p class="small muted" style="margin:0 0 12px">Neue Werte kommen erst, wenn die Uhr mit der Fitbit-App am iPhone synchronisiert hat (App im Hintergrund lassen, Bluetooth an).</p>
      ${g.reauth ? `<a class="btn primary block" href="google-connect.php">${ico('link', 'sm')}Neu verbinden</a>`
        : `<div class="row"><button class="btn" id="gSync" type="button">${ico('refresh', 'sm')}Alles abrufen</button><button class="btn danger" id="gDisconnect" type="button">${ico('unlink', 'sm')}Trennen</button></div>`}
    </section>`;
  }

  function aiCard(ai) {
    const gem = ai.provider === 'gemini';
    const status = ai.available ? `<span class="status good">${ico('check', 'sm')}Aktiv</span>` : `<span class="status warning">${ico('warn', 'sm')}Pause</span>`;
    const usage = gem
      ? `<dl class="kv" style="margin-bottom:6px"><dt>Anfragen heute</dt><dd>${fmt(ai.requests_today)} / ${fmt(ai.daily_limit)}</dd><dt>Modell</dt><dd style="overflow-wrap:anywhere">${esc(ai.model)}</dd></dl>
         <div class="progress"><i style="width:${Math.min(100, (ai.requests_today / (ai.daily_limit || 1)) * 100)}%"></i></div>`
      : `<dl class="kv" style="margin-bottom:6px"><dt>Budget diesen Monat</dt><dd>${fmt(ai.spent_usd, 2)} $ / ${fmt(ai.budget_usd, 2)} $</dd></dl>
         <div class="progress"><i style="width:${Math.min(100, (ai.spent_usd / (ai.budget_usd || 1)) * 100)}%"></i></div>`;
    const photos = Object.entries(ai.photo_labels || {}).map(([k, label]) => `<label class="toggle-row"><span>${esc(label)} an die KI senden</span>
      <input type="checkbox" data-photo="${esc(k)}" ${ai.photo_consent && ai.photo_consent[k] ? 'checked' : ''}></label>`).join('');
    return `<section class="card">
        <div class="card-head"><div class="card-title">${ico('spark', 'sm')}KI-Coach · ${esc(ai.provider_label)}</div>${status}</div>
        ${ai.reason ? `<div class="warn" style="margin:0 0 12px">${ico('warn', 'sm')}<span>${esc(ai.reason)}. Bis dahin plant dirks3n mit festen Regeln.</span></div>` : ''}
        ${usage}
        <button class="btn block" id="aiTest" type="button" style="margin-top:12px">${ico('refresh', 'sm')}Verbindung testen</button>
        <div class="card-title" style="margin:16px 0 6px">${ico('target', 'sm')}Datenschutz</div>
        <p class="small secondary" style="margin:0 0 8px">An die KI gehen nur Kennzahlen (Schlaf, HRV, Puls, Belastung), deine Ziele, Übungsnamen und Termin-Uhrzeiten – kein Name, keine Zugangsdaten, keine Arzt- oder Ortsnamen. Fotos nur, wenn du sie hier freigibst:</p>
        ${photos}
        ${gem ? '<p class="small muted" style="margin:10px 0 0">Kostenloser Gemini-Tarif: Google darf Eingaben laut Bedingungen zur Produktverbesserung nutzen. Details: docs/GEMINI.md</p>' : ''}
      </section>`;
  }

  function pushCard(p) {
    const standalone = window.navigator.standalone === true || window.matchMedia('(display-mode: standalone)').matches;
    const supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
    const perm = supported ? Notification.permission : 'unsupported';
    let body;
    if (!p.supported) body = '<p class="small secondary" style="margin:0">Der Server unterstützt keine Push-Verschlüsselung (OpenSSL zu alt). Bitte PHP 8.1+ wählen.</p>';
    else if (!standalone && /iPhone|iPad/.test(navigator.userAgent)) body = `<p class="small secondary" style="margin:0">Auf dem iPhone gehen Mitteilungen nur, wenn dirks3n <b>vom Home-Bildschirm</b> geöffnet wird: Safari → Teilen → „Zum Home-Bildschirm“. Dann dort hier aktivieren.</p>`;
    else if (!supported) body = '<p class="small secondary" style="margin:0">Dieser Browser unterstützt keine Mitteilungen.</p>';
    else if (perm === 'denied') body = '<p class="small secondary" style="margin:0">Mitteilungen sind blockiert. iPhone: Einstellungen → Mitteilungen → dirks3n → erlauben.</p>';
    else body = `<p class="small secondary" style="margin:0 0 12px">Erinnerungen für Gewohnheiten, Vorschläge vom Coach und der Monatsbericht. ${p.devices ? `Aktiv auf ${p.devices} Gerät(en).` : ''}</p>
      <div class="row"><button class="btn primary" id="pushOn" type="button">${ico('bell', 'sm')}${p.devices ? 'Dieses Gerät erneut anmelden' : 'Mitteilungen aktivieren'}</button>${p.devices ? `<button class="btn" id="pushTest" type="button">Test senden</button>` : ''}</div>`;
    return `<section class="card"><div class="card-head"><div class="card-title">${ico('bell', 'sm')}Mitteilungen aufs iPhone</div>${p.devices ? `<span class="status good">${ico('check', 'sm')}An</span>` : '<span class="tag">aus</span>'}</div>${body}</section>`;
  }

  function themeCard() {
    const seg = (key, opts) => `<div class="segment" style="margin:0" data-pref="${key}">${opts.map(([k, l]) => `<button type="button" data-v="${k}" aria-pressed="${D.getPref(key) === k}">${l}</button>`).join('')}</div>`;
    const sub = (t) => `<div class="eyebrow" style="margin:16px 0 8px">${t}</div>`;
    return `<section class="card" data-area="neutral"><div class="card-head"><div class="card-title">${ico('sun', 'sm')}Darstellung</div><a class="small" href="#/styleguide">Styleguide</a></div>
      ${sub('Hell oder dunkel')}${seg('theme', [['dark', 'Dunkel'], ['light', 'Hell'], ['auto', 'System']])}
      ${sub('Farbstil')}${seg('palette', [['bunt', 'Bunt'], ['ruhig', 'Ruhig']])}
      <p class="small muted" style="margin:6px 0 0">Bunt: jeder Bereich hat seine Farbe. Ruhig: nur eine Akzentfarbe.</p>
      ${sub('Animationen')}${seg('motion', [['voll', 'Voll'], ['reduziert', 'Reduziert'], ['aus', 'Aus']])}
      <p class="small muted" style="margin:6px 0 0">„Bewegung reduzieren“ am iPhone schaltet automatisch auf Reduziert.</p>
      ${sub('Dichte')}${seg('density', [['luftig', 'Luftig'], ['kompakt', 'Kompakt']])}
      ${sub('Trainingsbewertung anzeigen als')}
      <div class="segment" style="margin:0">${[['100', '1–100'], ['10', '1–10']].map(([k, l]) => `<button data-scale="${k}" aria-pressed="${String(D.scale()) === k}">${l}</button>`).join('')}</div></section>`;
  }

  async function renderSettings(args = []) {
    // Update 14: Unterseiten aus anderen Dateien (Körper, Datenkatalog …) – vorher hat koerper.js diese Route überschrieben und z. B. „Prioritäten“ ging aufs Profil
    if (args[0] && D.settingsPages && D.settingsPages[args[0]]) return D.settingsPages[args[0]](args.slice(1));
    if (args[0] === 'prioritaeten') return renderPriorities();
    if (args[0] === 'garmin' && D.garminPage) return D.garminPage();
    $app.innerHTML = topbar() + '<div class="skeleton"></div><div class="skeleton"></div>';
    const s = await api('settings');
    const p = s.profile;
    const field = (name, label, type = 'text', extra = '') => `<label class="field"><span>${label}</span><input name="${name}" type="${type}" value="${esc(p[name] ?? '')}" ${extra}></label>`;
    const versionOk = (v) => { const [maj, min] = String(v).split('.').map(Number); return maj > 8 || (maj === 8 && min >= 1); };
    const fb = s.football;
    $app.innerHTML = `${topbar()}
      <header class="header fade-in"><div><div class="eyebrow">Ziele · Quellen · Konto</div><h1>Profil<span class="accent">.</span></h1></div></header>

      <section class="card"><div class="card-head"><div class="card-title">${ico('target', 'sm')}Ziele</div><a class="linkbtn" href="#/ziele" style="padding:0">Im Chat ändern</a></div>
        ${(s.goals || []).length ? goalList(s.goals) : '<p class="small muted" style="margin:0">Noch keine Ziele – tippe auf „Im Chat ändern“.</p>'}</section>

      <section class="card"><div class="card-head"><div class="card-title">${ico('ball', 'sm')}Fußball</div><button class="linkbtn" id="fbEdit">Ändern</button></div>
        <p class="small secondary" style="margin:0">${fb ? (fb.plays ? `${esc(fb.position || 'Spieler')} · ${esc({ saison: 'Saison läuft', winterpause: 'Winterpause', sommerpause: 'Sommerpause', keine: 'keine Spiele' }[fb.season] || '')} · Training ${fb.trainings.length}× pro Woche${fb.match ? ' · Spiel ' + D.WD[fb.match.weekday - 1] + ' ' + fb.match.from : ''}` : 'Spielt gerade nicht') : 'Noch nicht eingetragen'}</p></section>

      <a class="card tap" href="#/einstellungen/garmin" style="display:flex;gap:12px;align-items:center;color:inherit;font-weight:inherit">${ico('watch')}<span style="flex:1"><b>Garmin</b><br><span class="small secondary">Persönlicher API-Schlüssel, Verbindung testen, Datei-Import</span></span>${ico('next', 'sm')}</a>
      <a class="card tap" href="#/einstellungen/strava" style="display:flex;gap:12px;align-items:center;color:inherit;font-weight:inherit">${ico('run')}<span style="flex:1"><b>Strava</b><br><span class="small secondary">Läufe von Strava (nur lesen), Anleitung zum Einrichten</span></span>${ico('next', 'sm')}</a>
      <a class="card tap" href="#/einstellungen/garmin-import" style="display:flex;gap:12px;align-items:center;color:inherit;font-weight:inherit">${ico('upload')}<span style="flex:1"><b>Dateien importieren</b><br><span class="small secondary">FIT- und CSV-Dateien, falls die Garmin-API etwas nicht liefert</span></span>${ico('next', 'sm')}</a>
      <a class="card tap" href="#/einstellungen/kurzbefehl" style="display:flex;gap:12px;align-items:center;color:inherit;font-weight:inherit">${ico('phone')}<span style="flex:1"><b>Apple-Health-Kurzbefehl</b><br><span class="small secondary">Token für den iPhone-Kurzbefehl (nur einmal sichtbar)</span></span>${ico('next', 'sm')}</a>
      <a class="card tap" href="#/einstellungen/ki-gesundheit" style="display:flex;gap:12px;align-items:center;color:inherit;font-weight:inherit">${ico('lock')}<span style="flex:1"><b>KI und Gesundheitswerte</b><br><span class="small secondary">Standard: aus. Zeigt genau, was gesendet würde</span></span>${ico('next', 'sm')}</a>

      ${fitbitCard(s.google || {})}

      <section class="card"><div class="card-head"><div class="card-title">${ico('dumbbell', 'sm')}Lyfta</div>${s.lyfta.configured ? `<span class="status good">${ico('check', 'sm')}Verbunden</span>` : '<span class="tag">nicht eingerichtet</span>'}</div>
        ${s.lyfta.configured ? `<dl class="kv"><dt>Trainings</dt><dd>${fmt(s.lyfta.workouts)}</dd><dt>Deine Übungen</dt><dd>${fmt(s.lyfta.exercises)}</dd><dt>Abgerufen</dt><dd>${s.lyfta.last_sync ? esc(relTime(s.lyfta.last_sync)) : 'noch nie'}</dd></dl>
          <button class="btn block" id="lyftaFull" type="button">${ico('refresh', 'sm')}Kompletten Verlauf neu laden</button>`
          : '<p class="small secondary" style="margin:0">API-Schlüssel in <b>private/config.php</b> eintragen: <code>lyfta_api_key</code> (Anleitung: docs/LYFTA.md). Er bleibt nur auf dem Server.</p>'}</section>

      <section class="card" id="athleteBox"><div class="card-head"><div class="card-title">${ico('dumbbell', 'sm')}Training & Coach</div></div><div class="skeleton" style="height:80px;margin:0"></div></section>

      ${pushCard(s.push)}
      ${themeCard()}
      <a class="card tap" href="#/profil/prioritaeten" style="display:flex;gap:12px;align-items:center;color:inherit;font-weight:inherit">${ico('swap')}<span style="flex:1"><b>Prioritäten</b><br><span class="small secondary">Was gewinnt, wenn sich Termine, Lernen, Training und Arbeit überschneiden?</span></span>${ico('next', 'sm')}</a>
      <a class="card tap" href="#/gewohnheiten" style="display:flex;gap:12px;align-items:center;color:inherit;font-weight:inherit">${ico('habit')}<span style="flex:1"><b>Gewohnheiten verwalten</b><br><span class="small secondary">Anlegen, Erinnerungen, Monatsberichte</span></span>${ico('next', 'sm')}</a>

      <form id="profileForm">
        <section class="card">
          <div class="card-head"><div class="card-title">${ico('user', 'sm')}Über dich</div></div>
          <label class="field"><span>Trainingserfahrung</span><select name="experience">
            ${['Einsteiger', 'Fortgeschrittener Anfänger', 'Fortgeschritten', 'Sehr erfahren'].map((o) => `<option ${p.experience === o ? 'selected' : ''}>${o}</option>`).join('')}</select></label>
          ${field('sports', 'Sportarten')}
          ${field('equipment', 'Ausstattung (z. B. Gym + zu Hause Sandsack, Seil, Pratzen)')}
          <div class="row">${field('sleep_target_h', 'Schlafziel (h)', 'number', 'step="0.25" min="5" max="11"')}${field('session_max_min', 'Max. Dauer (min)', 'number', 'step="5" min="15" max="240"')}</div>
          <div class="row">${field('height_cm', 'Größe (cm)', 'number', 'min="100" max="230"')}${field('birth_year', 'Geburtsjahr', 'number', 'min="1930" max="2015"')}</div>
          <label class="field"><span>Geschlecht</span><select name="sex">${[['', '–'], ['m', 'männlich'], ['w', 'weiblich'], ['d', 'divers']].map(([v, l]) => `<option value="${v}" ${p.sex === v ? 'selected' : ''}>${l}</option>`).join('')}</select></label>
          <label class="field"><span>Hinweise für den Coach (Verletzungen, Vorlieben …)</span><textarea name="notes">${esc(p.notes)}</textarea></label>
        </section>
        <section class="card">
          <div class="card-head"><div class="card-title">${ico('calendar', 'sm')}Externe Kalender (optional)</div></div>
          <label class="field"><span>Private Kalender-Links (ICS), einer pro Zeile</span><textarea name="calendar_urls" placeholder="webcal://p01-caldav.icloud.com/…">${esc((s.calendar_urls || []).join('\n'))}</textarea></label>
          <button type="button" class="btn block" id="calSync">${ico('refresh', 'sm')}Kalender jetzt laden</button>
        </section>
        <button class="btn primary block" type="submit">Speichern</button>
      </form>

      <section class="card" style="margin-top:14px">
        <div class="card-head"><div class="card-title">${ico('phone', 'sm')}iPhone-Kurzbefehl (Apple Health)</div></div>
        <p class="small secondary" style="margin-top:0">Für Läufe aus Strava/Apple Health, Gewicht & als Ersatzquelle. Anleitung: docs/KURZBEFEHL.md</p>
        <div class="small muted">Adresse (URL)</div><div class="code" style="margin:4px 0 10px">${esc(s.ingest_url)}</div>
        <div class="small muted">Header „Authorization“</div><div class="code" id="tokenBox" style="margin:4px 0 12px">Bearer ••••••••••••</div>
        <div class="row"><button class="btn" id="showToken" type="button">Anzeigen</button><button class="btn" id="copyToken" type="button">Kopieren</button></div>
      </section>

      ${aiCard(s.ai)}

      <section class="card">
        <div class="card-head"><div class="card-title">${ico('server', 'sm')}Server & Abruf</div></div>
        <dl class="kv" style="margin:0">
          <dt>Cronjob zuletzt</dt><dd>${s.cron.last_run ? esc(relTime(s.cron.last_run)) : '<span class="bad">noch nie</span>'}</dd>
          <dt>Google-Webhook</dt><dd>${s.cron.webhook ? (s.cron.webhook_last ? 'zuletzt ' + esc(relTime(s.cron.webhook_last)) : 'eingerichtet, noch keine Meldung') : 'nicht eingerichtet (optional)'}</dd>
          <dt>PHP</dt><dd>${esc(s.server.php)} ${versionOk(s.server.php) ? ico('check', 'sm ok') : '<span class="bad">mind. 8.1 nötig</span>'}</dd>
          <dt>Max. Laufzeit</dt><dd>${esc(s.server.max_execution_time)} s ${s.server.max_execution_time === 0 || s.server.max_execution_time >= 60 ? ico('check', 'sm ok') : '<span class="bad">60 s empfohlen</span>'}</dd>
          <dt>Speicher / Upload</dt><dd>${esc(s.server.memory_limit)} / ${esc(s.server.upload_max_filesize)}</dd>
          <dt>HTTPS</dt><dd>${s.server.https ? 'aktiv' : '<span class="bad">nicht aktiv</span>'}</dd>
        </dl>
      </section>
      <section class="card" id="safetyBox"><div class="card-head"><div class="card-title">${ico('shield', 'sm')}Sicherung & Selbsttest</div></div><div class="skeleton" style="height:60px;margin:0"></div></section>
      <button class="btn ghost block" id="pwChange" style="margin-bottom:8px">${ico('lock', 'sm')}Passwort ändern</button>
      <button class="btn ghost block" id="logout">${ico('logout', 'sm')}Abmelden</button>`;

    athleteCard();
    safetyCard();
    const tokenText = 'Bearer ' + s.ingest_token;
    document.getElementById('showToken').onclick = () => { document.getElementById('tokenBox').textContent = tokenText; };
    document.getElementById('copyToken').onclick = async () => { try { await navigator.clipboard.writeText(tokenText); toast('Kopiert'); } catch (e) { document.getElementById('tokenBox').textContent = tokenText; toast('Bitte manuell kopieren'); } };
    document.getElementById('pwChange').onclick = () => sheet(`<h2>Passwort ändern</h2><form id="pwf">
      <label class="field"><span>Aktuelles Passwort</span><input type="password" name="current" autocomplete="current-password" required></label>
      <label class="field"><span>Neues Passwort (mind. 10 Zeichen)</span><input type="password" name="new" autocomplete="new-password" minlength="10" required></label>
      <label class="field"><span>Neues Passwort wiederholen</span><input type="password" name="new2" autocomplete="new-password" minlength="10" required></label>
      <p class="small muted">Danach sind andere Geräte abgemeldet und müssen sich neu anmelden.</p><button class="btn primary block">Ändern</button></form>`, (el) => {
      el.querySelector('#pwf').addEventListener('submit', async (e) => { e.preventDefault(); const f = e.target;
        if (f.new.value !== f.new2.value) { toast('Die beiden neuen Passwörter sind nicht gleich.'); return; }
        const done = spin(f.querySelector('button'), 'Ändere …');
        try { const r = await post('password_change', { current: f.current.value, new: f.new.value }); if (r.csrf) state.csrf = r.csrf; closeSheet(); toast('Passwort geändert'); } catch (ex) { toast(ex.message, 6000); done(); } });
    });
    document.getElementById('logout').onclick = async () => { await post('logout'); state.day = null; D.renderLogin(); };
    document.getElementById('fbEdit').onclick = () => D.footballSheet(fb || undefined, renderSettings);
    document.getElementById('calSync').onclick = async (e) => { const done = spin(e.currentTarget); try { await saveSettings(); const r = await post('calendar_sync'); toast(r.message, 4500); } catch (ex) { toast(ex.message, 5000); } done(); };
    document.getElementById('aiTest').onclick = async (e) => { const done = spin(e.currentTarget, 'Teste …'); try { const r = await post('ai_test'); toast(r.message, 8000); } catch (ex) { toast(ex.message, 6000); } done(); };
    $app.querySelectorAll('[data-photo]').forEach((cb) => cb.addEventListener('change', async () => {
      try { await post('ai_photo_consent', { purpose: cb.dataset.photo, allowed: cb.checked }); toast(cb.checked ? 'Freigegeben' : 'Nicht mehr freigegeben'); } catch (ex) { cb.checked = !cb.checked; toast(ex.message, 5000); }
    }));
    $app.querySelectorAll('[data-pref] button').forEach((b) => b.addEventListener('click', () => { D.setPref(b.parentElement.dataset.pref, b.dataset.v); }));
    $app.querySelectorAll('[data-scale]').forEach((b) => b.addEventListener('click', () => { try { localStorage.setItem('d3-scale', b.dataset.scale); } catch (e) { /* privat */ } renderSettings(); }));
    const lf = document.getElementById('lyftaFull');
    if (lf) lf.onclick = async () => { const done = spin(lf, 'Lade …'); try { const r = await post('lyfta_sync', { full: true }); toast(r.message, 5000); renderSettings(); } catch (e) { toast(e.message, 6000); done(); } };
    const gs = document.getElementById('gSync');
    if (gs) gs.onclick = async () => { const done = spin(gs, 'Lade …'); try { const r = await post('google_sync'); toast(r.message, 5000); renderSettings(); } catch (ex) { toast(ex.message, 5000); done(); } };
    const gd = document.getElementById('gDisconnect');
    if (gd) gd.onclick = async () => { if (!window.confirm('Fitbit-Verbindung wirklich trennen? Bereits geladene Daten bleiben erhalten.')) return; try { await post('google_disconnect'); toast('Getrennt'); } catch (ex) { toast(ex.message, 5000); } renderSettings(); };
    const po = document.getElementById('pushOn');
    if (po) po.onclick = () => enablePush(s.push.public_key, po);
    const pt = document.getElementById('pushTest');
    if (pt) pt.onclick = async () => { try { const r = await post('push_test'); toast(r.message, 5000); } catch (e) { toast(e.message, 5000); } };
    document.getElementById('profileForm').addEventListener('submit', async (e) => { e.preventDefault(); try { await saveSettings(); toast('Gespeichert'); } catch (ex) { toast(ex.message, 5000); } });
  }

  /** Geräte, Trainingsorte, Beschwerden – das weiß der Coach (Übungstausch, Planung) */
  async function athleteCard() {
    const box = document.getElementById('athleteBox');
    if (!box) return;
    try {
      const d = await api('athlete');
      const a = d.athlete;
      const prefs = d.prefs || {};
      box.innerHTML = `<div class="card-head"><div class="card-title">${ico('dumbbell', 'sm')}Training & Coach</div></div>
        <p class="small secondary" style="margin:0 0 10px">Damit Coach und Übungstausch nur vorschlagen, was du wirklich machen kannst.</p>
        <div class="small muted" style="margin-bottom:6px">Geräte, die du hast</div>
        <div class="chips">${Object.entries(d.equipment_options).map(([k, v]) => `<label class="chip check"><input type="checkbox" name="eq" value="${esc(k)}" ${a.equipment.includes(k) ? 'checked' : ''}> ${esc(v)}</label>`).join('')}</div>
        <label class="field"><span>Trainingsorte</span><input id="atLoc" value="${esc(a.locations || '')}" maxlength="200" placeholder="z. B. Studio, zu Hause"></label>
        <label class="field"><span>Beschwerden / Verletzungen (eine pro Zeile)</span><textarea id="atInj" rows="2" maxlength="800">${esc((a.injuries || []).join('\n'))}</textarea></label>
        <label class="field"><span>Was der Coach sich gemerkt hat (eine pro Zeile)</span><textarea id="atFacts" rows="3" maxlength="1600">${esc((a.facts || []).join('\n'))}</textarea></label>
        ${(prefs.dislike || []).length ? `<div class="small muted" style="margin:6px 0">Nicht mehr einplanen (tippen zum Entfernen)</div><div class="chips">${prefs.dislike.map((n) => `<button type="button" class="chip" data-undislike="${esc(n)}">${esc(n)} ${ico('x', 'sm')}</button>`).join('')}</div>` : ''}
        <button class="btn block" id="atSave" type="button" style="margin-top:10px">${ico('check', 'sm')}Speichern</button>`;
      const lines = (id) => document.getElementById(id).value.split('\n').map((x) => x.trim()).filter(Boolean);
      document.getElementById('atSave').onclick = async (e) => {
        const done = spin(e.currentTarget);
        try {
          await post('athlete', { equipment: [...box.querySelectorAll('[name=eq]:checked')].map((x) => x.value), locations: document.getElementById('atLoc').value, injuries: lines('atInj'), facts: lines('atFacts') });
          toast('Gespeichert – der Coach weiß Bescheid');
        } catch (ex) { toast(ex.message, 5000); }
        done();
      };
      box.querySelectorAll('[data-undislike]').forEach((b) => b.addEventListener('click', async () => {
        try { await post('exercise_choice', { name: b.dataset.undislike, pref: 0 }); b.remove(); toast('Wird wieder eingeplant'); } catch (ex) { toast(ex.message, 5000); }
      }));
    } catch (e) { box.innerHTML = `<p class="small">${esc(e.message)}</p>`; }
  }

  /** Datenbank-Sicherungen und Selbsttest der Planänderungen */
  async function safetyCard() {
    const box = document.getElementById('safetyBox');
    if (!box) return;
    const draw = (d, test) => {
      box.innerHTML = `<div class="card-head"><div class="card-title">${ico('shield', 'sm')}Sicherung & Selbsttest</div><span class="tag">Schema ${d.schema_version}</span></div>
        <p class="small secondary" style="margin:0 0 10px">Vor jedem Umbau der Datenbank legt dirks3n automatisch eine Sicherung an (die letzten 8 bleiben).</p>
        ${d.backups.length ? `<ul class="list">${d.backups.map((b) => `<li><span class="grow small">${esc(b.at)} · ${fmt(b.size_kb)} KB</span><a class="linkbtn" href="api.php?a=backup_download&name=${encodeURIComponent(b.name)}" download>Laden</a></li>`).join('')}</ul>` : '<p class="small muted">Noch keine Sicherung.</p>'}
        <div class="row" style="margin-top:10px"><button class="btn sm" id="bkNew" type="button">${ico('upload', 'sm')}Jetzt sichern</button><button class="btn sm" id="stRun" type="button">${ico('check', 'sm')}Selbsttest starten</button></div>
        ${test ? `<div class="verify ${test.ok ? 'ok' : 'bad'}" style="margin-top:12px">${ico(test.ok ? 'check' : 'warn', 'sm')}<div><b>${test.passed}/${test.total} bestanden</b>
          ${(() => { const rows = test.results.map((r) => `<div class="small ${r.ok ? 'muted' : ''}">${r.ok ? 'OK' : 'FEHLER'} · ${esc(r.name)}${r.detail ? ' – ' + esc(r.detail) : ''}</div>`).join('');
            return test.ok ? `<details><summary class="small">Alle Prüfungen anzeigen</summary>${rows}</details>` : rows; })()}
          <div class="small muted">${esc(test.note || '')}</div></div></div>` : ''}`;
      document.getElementById('bkNew').onclick = async (e) => { const done = spin(e.currentTarget); try { const r = await post('backup_create'); toast('Sicherung angelegt'); draw({ ...d, backups: r.backups }, test); } catch (ex) { toast(ex.message, 6000); done(); } };
      document.getElementById('stRun').onclick = async (e) => { const done = spin(e.currentTarget, 'Teste …'); try { const r = await post('selftest'); draw(d, r); } catch (ex) { toast(ex.message, 6000); done(); } };
    };
    try { draw(await api('backups'), null); } catch (e) { box.innerHTML = `<p class="small">${esc(e.message)}</p>`; }
  }

  async function saveSettings() {
    const fd = new FormData(document.getElementById('profileForm'));
    const profile = {};
    ['experience', 'sports', 'equipment', 'sleep_target_h', 'session_max_min', 'height_cm', 'birth_year', 'sex', 'notes'].forEach((k) => { profile[k] = fd.get(k); });
    const urls = String(fd.get('calendar_urls') || '').split('\n').map((u) => u.trim()).filter(Boolean);
    return post('settings', { profile, calendar_urls: urls });
  }

  function b64ToU8(b64) {
    const pad = '='.repeat((4 - (b64.length % 4)) % 4);
    const raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from(raw, (c) => c.charCodeAt(0));
  }
  async function enablePush(publicKey, btn) {
    const done = spin(btn, 'Aktiviere …');
    try {
      const perm = await Notification.requestPermission();
      if (perm !== 'granted') throw new Error('Mitteilungen wurden nicht erlaubt');
      const reg = await navigator.serviceWorker.ready;
      let sub = await reg.pushManager.getSubscription();
      if (sub) await sub.unsubscribe();
      sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64ToU8(publicKey) });
      await post('push_subscribe', { subscription: sub.toJSON() });
      toast('Mitteilungen sind an');
      renderSettings();
    } catch (e) { toast(e.message, 6000); done(); }
  }

  // ------------------------------------------------------------------ Mitteilungen (Glocke)
  async function renderNotifications() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const d = await api('notifications');
    if (d.unread) await post('notifications', {});
    state.unread = 0;
    const KICON = { habit_report: 'chart', plan_change: 'spark', reminder: 'bell', info: 'spark' };
    $app.innerHTML = `${topbar()}
      <header class="header"><div><div class="eyebrow">Neuigkeiten</div><h1>Mitteilungen<span class="accent">.</span></h1></div></header>
      <section class="card">${d.items.length ? `<ul class="list">${d.items.map((n) => `<li class="${n.url ? 'tap' : ''}" data-url="${esc(n.url)}"><span class="badge-ico">${ico(KICON[n.kind] || 'bell', 'sm')}</span>
        <span class="grow">${n.read ? '' : '<span class="dot"></span>'}<b>${esc(n.title)}</b>${n.body ? `<div class="small secondary">${esc(n.body)}</div>` : ''}<div class="small muted">${esc(relTime(n.created_at))}</div></span>${n.url ? ico('next', 'sm chev') : ''}</li>`).join('')}</ul>` : '<div class="empty">Keine Mitteilungen</div>'}</section>`;
    $app.querySelectorAll('[data-url]').forEach((el) => el.addEventListener('click', () => { if (el.dataset.url) location.hash = el.dataset.url.replace(/^#?/, '#').replace('##', '#'); }));
  }

  /** Prioritäten: ziehen oder Pfeile – oben gewinnt bei Überschneidungen */
  async function renderPriorities() {
    $app.innerHTML = topbar() + '<div class="skeleton"></div>';
    const d = await api('priorities');
    let order = d.order.slice();
    const CCV = { termine: '--c-event', arbeit: '--c-work', verein: '--c-football', kraft: '--c-train', lernen: '--c-learn', yoga: '--c-yoga', zusatz: '--c-train', habits: '--text-tertiary' };
    const HELP = {
      termine: 'Schule, Arzt, Verabredungen – deine eigenen Termine werden nie verschoben',
      arbeit: 'Schichten und Arbeitszeiten (immer fix)',
      verein: 'Pflicht-Einheiten aus dem Vereinsplan, Fußballtraining und Spiele',
      kraft: 'Krafttraining aus deinem Plan / Lyfta',
      lernen: 'Lerneinheiten aus dem TMS-Plan nach deinen Sonntags-Zeiten',
      yoga: 'Yoga und Mobility',
      zusatz: 'Läufe, Intervalle und andere zusätzliche Einheiten',
      habits: 'Gewohnheiten mit Uhrzeit (werden nie über etwas gelegt)',
    };
    const draw = () => {
      $app.innerHTML = `${topbar()}<a class="backlink" href="#/profil">${ico('prev', 'sm')}Profil</a>
        <header class="header" style="margin-top:4px"><div><div class="eyebrow">Einstellungen</div><h1>Prioritäten<span class="accent">.</span></h1></div></header>
        <p class="small secondary">Oben = wichtiger. Überschneiden sich zwei Dinge, gewinnt das obere. Das untere wird zuerst in die nächste passende Lücke am selben Tag gelegt, dann gekürzt (Lernen mind. 25 min, Kraft mind. 30 min), Training notfalls auf einen anderen Tag der Woche. Lernen wird nie still auf einen anderen Tag gepackt – dann siehst du einen Rückstand mit Vorschlag. Schlaf, Essen und Wegzeiten sind feste Regeln. Deine eigenen Termine und alles, was du als „fix“ markierst, werden nie verschoben. Jede automatische Änderung kannst du im Kalender unter „Planer“ annehmen oder zurücknehmen.</p>
        <ul class="prio-list" id="pl">${order.map((k, i) => `<li data-k="${k}" style="--cc:var(${CCV[k]})"><span class="nr">${i + 1}</span><span class="grip" aria-hidden="true">⋮⋮</span><span class="grow"><b>${esc(d.groups[k])}</b><div class="small secondary">${esc(HELP[k])}</div></span>
          <button class="iconbtn" data-up="${i}" ${i === 0 ? 'disabled' : ''} aria-label="nach oben">${ico('up', 'sm')}</button><button class="iconbtn" data-down="${i}" ${i === order.length - 1 ? 'disabled' : ''} aria-label="nach unten">${ico('down', 'sm')}</button></li>`).join('')}</ul>
        <button class="btn primary block" id="psave" style="margin-top:14px">Speichern</button>`;
      $app.querySelectorAll('[data-up]').forEach((b) => b.addEventListener('click', () => { const i = Number(b.dataset.up); [order[i - 1], order[i]] = [order[i], order[i - 1]]; draw(); }));
      $app.querySelectorAll('[data-down]').forEach((b) => b.addEventListener('click', () => { const i = Number(b.dataset.down); [order[i + 1], order[i]] = [order[i], order[i + 1]]; draw(); }));
      // Ziehen mit Finger oder Maus
      const list = document.getElementById('pl');
      list.querySelectorAll('.grip').forEach((g) => g.addEventListener('pointerdown', (e) => {
        const li = g.closest('li'); const items = [...list.children]; const h = li.offsetHeight + 8; const y0 = e.clientY; let from = items.indexOf(li); let to = from;
        li.classList.add('drag'); g.setPointerCapture(e.pointerId);
        const move = (ev) => { const dy = ev.clientY - y0; li.style.transform = `translateY(${dy}px)`; to = Math.max(0, Math.min(items.length - 1, from + Math.round(dy / h)));
          items.forEach((x, k) => { if (x === li) return; let sh = 0; if (from < to && k > from && k <= to) sh = -h; if (from > to && k < from && k >= to) sh = h; x.style.transform = sh ? `translateY(${sh}px)` : ''; x.style.transition = 'transform .15s'; }); };
        const up = () => { g.removeEventListener('pointermove', move); g.removeEventListener('pointerup', up); g.removeEventListener('pointercancel', up);
          const k = order.splice(from, 1)[0]; order.splice(to, 0, k); draw(); };
        g.addEventListener('pointermove', move); g.addEventListener('pointerup', up); g.addEventListener('pointercancel', up);
      }));
      document.getElementById('psave').onclick = async (e) => { const done = spin(e.currentTarget, 'Speichere …');
        try { const r = await post('priorities', { order }); order = r.order; toast('Gespeichert – Kalender und Lernplan richten sich danach'); } catch (ex) { toast(ex.message, 6000); } done(); };
    };
    draw();
  }

  D.register('profil', renderSettings);
  D.register('einstellungen', renderSettings);
  D.register('mitteilungen', renderNotifications);
})();
