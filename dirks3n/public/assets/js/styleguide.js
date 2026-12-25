/* dirks3n – interne Seite #/styleguide (Update 12)
 * Zeigt alle Tokens und Bausteine mit ihren Zuständen, in Dunkel und Hell nebeneinander,
 * und eine Größen-Vorschau (iPhone, iPad hoch, iPad quer). Enthält keine echten Daten.
 */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, ico, toast, sheet } = D;

  const AREAS = [['learn', 'Lernen'], ['train', 'Training'], ['cal', 'Kalender'], ['stats', 'Statistik'], ['coach', 'Coach'], ['nutri', 'Ernährung'], ['sleep', 'Schlaf'], ['habits', 'Habits']];
  const sw = (v, label) => `<div><i style="background:var(${v})"></i><span>${esc(label)}<br>${v}</span></div>`;
  const chkSvg = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>';
  const mb = (n) => `<span class="mb">${[1, 2, 3, 4].map((i) => `<i class="${i <= n ? 'f' : ''}"></i>`).join('')}</span>`;

  function gallery() {
    return `
    <div class="sg-sec">Bento-Karten (je Bereich)</div>
    <div class="bento-wrap"><div class="bento stg">
      <section class="bcard" data-area="sleep"><div class="lbl"><span class="ib">${ico('moon')}</span>Schlaf</div>
        <div class="bignum"><span data-count="7.4" data-dec="1">0</span><span class="unit">h</span></div>
        <div class="wbars" style="--h:44px">${[.6, .8, .5, .9, .7, .85, .74].map((v, i) => `<div class="wb ${i === 6 ? 'today' : ''}"><i><b data-v="${v}"></b></i><span>${'MDMDFSS'[i]}</span></div>`).join('')}</div>
        <div class="bsub">Beispielwerte (Styleguide)</div></section>
      <section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('book')}</span>Lesen</div>
        <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap"><div class="pring" data-p="0.25" style="--size:64px"><svg viewBox="0 0 36 36"><circle class="tr" cx="18" cy="18" r="15" pathLength="100"/><circle class="fg" cx="18" cy="18" r="15" pathLength="100"/></svg><span class="c">25<small>%</small></span></div>
        <div class="bignum sm"><span data-count="5">0</span><span class="of">/ 20</span><span class="unit">Seiten</span></div></div>
        <div class="bc-foot"><button class="pill" type="button">+5</button><button class="pill" type="button">+10</button><button class="pill ghost" type="button">−1</button></div></section>
      <section class="bcard b-w" data-area="train"><div class="lbl"><span class="ib">${ico('dumbbell')}</span>Training heute<span class="lbl-r">breit</span></div>
        <div class="bignum"><span data-count="45">0</span><span class="unit">min</span></div>
        <div class="pbar2" data-p="0.6"><i></i></div><div class="bsub">Karte mit genau einer Aufgabe</div></section>
      <section class="bcard" data-area="nutri"><div class="lbl"><span class="ib">${ico('water')}</span>Wasser</div>
        <div class="stepper"><button type="button" aria-label="weniger">${ico('minus')}</button><output>6</output><button type="button" aria-label="mehr">${ico('plus')}</button></div>
        <div class="dots">${[1, 2, 3, 4, 5, 6, 7, 8].map((i) => `<i class="${i <= 6 ? 'f' : ''}"></i>`).join('')}</div></section>
      <section class="bcard" data-area="habits"><div class="lbl"><span class="ib">${ico('flame')}</span>Serie</div>
        <div class="bignum"><span data-count="12">0</span><span class="unit">Tage</span></div><div class="bsub">ruhiger Status</div></section>
      <section class="bcard b-w" data-area="coach"><div class="lbl"><span class="ib">${ico('smile')}</span>Stimmung</div>
        <div class="seltiles">${['mies', 'naja', 'okay', 'gut', 'super'].map((l, i) => `<button class="seltile" type="button" aria-pressed="${i === 3}">${mb(i)}${l}</button>`).join('')}</div></section>
      <section class="bcard" data-area="cal"><div class="lbl"><span class="ib">${ico('calendar')}</span>Nächster Termin</div>
        <div class="bignum sm">16:00</div><div class="bsub">Beispiel</div></section>
      <section class="bcard" data-area="stats"><div class="lbl"><span class="ib">${ico('chart')}</span>Statistik</div>
        <div class="bignum accent"><span data-count="82">0</span><span class="unit">%</span></div></section>
    </div></div>

    <div class="sg-sec">Zustände einer Karte</div>
    <div class="bento-wrap"><div class="bento">
      <section class="bcard" data-area="learn"><div class="lbl"><span class="ib">${ico('book')}</span>Normal</div><div class="bignum">42</div></section>
      <section class="bcard is-active" data-area="learn"><div class="lbl"><span class="ib">${ico('book')}</span>Aktiv</div><div class="bignum">42</div></section>
      <section class="bcard is-empty" data-area="learn"><div class="lbl"><span class="ib">${ico('book')}</span>Leer</div><div class="bignum">–</div><div class="bsub">Noch keine Daten. Trag den ersten Wert ein.</div></section>
      <section class="bcard is-error" data-area="learn"><div class="state err" style="padding:8px"><span class="ib">${ico('warn')}</span><b>Fehler</b><p>Konnte nicht laden.</p></div></section>
      <section class="bcard" data-area="learn"><span class="skel" style="width:40%"></span><span class="skel num"></span><span class="skel line"></span><span class="skel line s"></span></section>
    </div></div>

    <div class="sg-sec">Knöpfe</div>
    <div class="sg-row"><button class="btn primary" type="button">Hauptaktion</button><button class="btn" type="button">Normal</button><button class="btn ghost" type="button">Leise</button><button class="btn danger" type="button">Löschen</button><button class="btn" type="button" disabled>Deaktiviert</button><button class="btn sm" type="button">Klein</button></div>
    <div class="sg-row"><button class="pill" type="button">Pille</button><button class="pill on" type="button">An</button><button class="pill solid" type="button">Gefüllt</button><button class="pill" type="button" disabled>Aus</button><button class="pill is-loading" type="button">Lädt</button>
      <button class="xbtn" type="button" aria-label="Schließen">${ico('x')}</button><button class="backbtn" type="button" aria-label="Zurück">${ico('prev')}</button></div>

    <div class="sg-sec">Segmentschalter und Tabs (gleitender Indikator)</div>
    <div class="segment"><button type="button" aria-pressed="false">Tag</button><button type="button" aria-pressed="true">Woche</button><button type="button" aria-pressed="false">Monat</button></div>
    <div class="segment accent sm"><button type="button" aria-pressed="true">Voll</button><button type="button" aria-pressed="false">Reduziert</button><button type="button" aria-pressed="false">Aus</button></div>
    <nav class="subnav"><a href="javascript:void 0" class="on">Heute</a><a href="javascript:void 0">Plan</a><a href="javascript:void 0">Karten</a><a href="javascript:void 0">Tests</a><a href="javascript:void 0">Wissen</a></nav>

    <div class="sg-sec">Liste mit Häkchen</div>
    <div class="card"><ul class="list2">
      <li><button class="chk" type="button" role="checkbox" aria-checked="false" aria-label="Erledigt">${chkSvg}</button><div class="grow"><div class="t">Offen</div><div class="s">Tippen zum Abhaken</div></div><span class="chip2 accent">Lernen</span></li>
      <li class="done"><button class="chk on" type="button" role="checkbox" aria-checked="true" aria-label="Erledigt">${chkSvg}</button><div class="grow"><div class="t">Erledigt</div><div class="s">durchgestrichen</div></div><span class="chip2 c-ok"><span class="dot"></span>gut</span></li>
      <li><button class="chk" type="button" disabled aria-label="Deaktiviert">${chkSvg}</button><div class="grow"><div class="t">Deaktiviert</div></div><span class="chip2 c-warn">knapp</span><span class="chip2 c-bad">fehlt</span></li>
    </ul></div>

    <div class="sg-sec">Eingabe und Schalter</div>
    <div class="card">
      <label class="field"><span>Eingabefeld</span><input placeholder="Platzhalter"></label>
      <label class="field"><span>Fehler</span><input aria-invalid="true" value="ungültig"></label>
      <label class="field"><span>Deaktiviert</span><input disabled value="gesperrt"></label>
      <label class="toggle-row" style="border:0">Schalter an <input class="switch" type="checkbox" checked></label>
      <label class="toggle-row">Schalter aus <input class="switch" type="checkbox"></label>
    </div>

    <div class="sg-sec">Fortschritt</div>
    <div class="card"><div class="pbar2" data-p="0.35"><i></i></div><br><div class="pbar2 p-ok" data-p="0.9"><i></i></div><br><div class="pbar2 p-warn thin" data-p="0.5"><i></i></div><br><div class="pbar2 is-loading"><i></i></div></div>

    <div class="sg-sec">Leer und Fehler</div>
    <div class="bento-wrap"><div class="bento">
      <div class="card b-w state"><span class="ib">${ico('inbox')}</span><b>Noch nichts da</b><p>Leere Zustände sagen freundlich, was als Nächstes zu tun ist.</p><button class="btn sm primary" type="button">Ersten Eintrag anlegen</button></div>
      <div class="card b-w state err"><span class="ib">${ico('warn')}</span><b>Das hat nicht geklappt</b><p>Fehler nennen den Grund und einen Ausweg.</p><button class="btn sm" type="button">${ico('refresh', 'sm')}Nochmal</button></div>
    </div></div>`;
  }

  async function render() {
    $app.innerHTML = `
      <div class="phead" data-area="neutral"><div><div class="eyebrow">Intern</div><h1>Styleguide</h1></div><div class="acts"><a class="xbtn" href="#/profil" aria-label="Schließen">${ico('x')}</a></div></div>
      <p class="secondary" style="max-width:var(--line-max)">Alle Bausteine mit ihren Zuständen. Darstellung umschalten wirkt nur hier und wird nicht gespeichert.</p>
      <div class="sg-row">
        <div class="segment accent sm" style="margin:0" id="sgMotion">${['voll', 'reduziert', 'aus'].map((m) => `<button type="button" data-m="${m}" aria-pressed="${D.getPref('motion') === m}">${m[0].toUpperCase() + m.slice(1)}</button>`).join('')}</div>
        <div class="segment sm" style="margin:0" id="sgPal">${['bunt', 'ruhig'].map((m) => `<button type="button" data-m="${m}" aria-pressed="${D.getPref('palette') === m}">${m[0].toUpperCase() + m.slice(1)}</button>`).join('')}</div>
        <button class="btn sm" type="button" id="sgReplay">${ico('refresh', 'sm')}Animationen erneut</button>
      </div>

      <div class="sg-sec">Farben</div>
      <div class="sg-sw">${sw('--c-bg', 'Hintergrund')}${sw('--c-surface', 'Fläche')}${sw('--c-card', 'Karte')}${sw('--c-card-2', 'Karte erhöht')}${sw('--c-text', 'Text')}${sw('--c-text-2', 'Text 2')}${sw('--c-text-3', 'gedämpft')}</div><br>
      <div class="sg-sw">${AREAS.map(([k, l]) => `<div><i style="background:linear-gradient(135deg,var(--a-${k}),var(--a-${k}-2))"></i><span>${l}<br>--a-${k}</span></div>`).join('')}</div><br>
      <div class="sg-sw">${sw('--c-success', 'Erfolg')}${sw('--c-warning', 'Warnung')}${sw('--c-danger', 'Fehler')}</div>

      <div class="sg-sec">Schrift</div>
      <div class="card"><div class="eyebrow">Mono-Beschriftung · JetBrains Mono</div>
        <div class="bignum xl" style="margin:8px 0">4,5<span class="unit">h</span></div><div class="eyebrow">Große Zahl · Barlow Condensed</div>
        <h2 style="margin:16px 0 4px;font-size:var(--fs-2xl)">Titel in Inter</h2><p class="secondary" style="margin:0;max-width:var(--line-max)">Fließtext und Bedienung in Inter. Größen in rem, damit die iOS-Schriftgröße greift.</p></div>

      <div class="sg-sec">Symbole (${(window.D3_ICONS || []).length})</div>
      <div class="card"><div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(76px,1fr));gap:8px">${(window.D3_ICONS || []).map((n) => `<div style="text-align:center;font:500 10px var(--font-mono);color:var(--c-text-3)">${ico(n, 'lg')}<div>${n}</div></div>`).join('')}</div></div>

      <div class="sg-sec">Fenster</div>
      <div class="sg-row"><button class="btn" type="button" id="sgSheet">Bottom Sheet</button><button class="btn" type="button" id="sgPop">Popover</button><button class="btn" type="button" id="sgToast">Toast mit Rückgängig</button><button class="btn" type="button" id="sgDlg">Dialog</button><button class="btn" type="button" id="sgMs">Meilenstein</button></div>

      <div class="sg-sec">Dunkel</div>
      <div class="th-dark" style="background:var(--c-bg);color:var(--c-text);padding:16px;border-radius:var(--r-lg);border:1px solid var(--c-border)">${gallery()}</div>
      <div class="sg-sec">Hell</div>
      <div class="th-light" style="background:var(--c-bg);color:var(--c-text);padding:16px;border-radius:var(--r-lg);border:1px solid var(--c-border)">${gallery()}</div>

      <div class="sg-sec">Größen</div>
      <p class="small secondary">Die Startseite in drei Fensterbreiten (verkleinert).</p>
      <button class="btn sm" type="button" id="sgSizes">Größen-Vorschau laden</button><div id="sgFrames" class="sg-row" style="align-items:flex-start;margin-top:12px"></div>`;

    const local = (key, v) => { document.documentElement.setAttribute('data-' + key, v); };
    $app.querySelectorAll('#sgMotion button').forEach((b) => b.addEventListener('click', () => local('motion', b.dataset.m)));
    $app.querySelectorAll('#sgPal button').forEach((b) => b.addEventListener('click', () => local('palette', b.dataset.m)));
    D.onLeave(() => D.applyTheme());
    $app.querySelector('#sgReplay').addEventListener('click', () => {
      $app.querySelectorAll('[data-count]').forEach((el) => { el._shown = null; });
      $app.querySelectorAll('[data-p],[data-v]').forEach((el) => { el._lastP = null; el._filled = false; el.style.removeProperty('--p'); el.style.removeProperty('--v'); });
      $app.querySelectorAll('.stg').forEach((el) => { el._stg = false; const c = el.innerHTML; el.innerHTML = c; });
      D.enhance($app);
    });
    $app.querySelectorAll('.chk:not(:disabled)').forEach((b) => b.addEventListener('click', () => { const on = !b.classList.contains('on'); b.classList.toggle('on', on); b.setAttribute('aria-checked', on); b.closest('li').classList.toggle('done', on); }));
    $app.querySelectorAll('.seltiles').forEach((g) => g.addEventListener('click', (e) => { const t = e.target.closest('.seltile'); if (!t) return; g.querySelectorAll('.seltile').forEach((x) => x.setAttribute('aria-pressed', x === t)); }));
    $app.querySelectorAll('.stepper').forEach((st) => { const o = st.querySelector('output'); const bs = st.querySelectorAll('button');
      bs[0].addEventListener('click', () => { o.textContent = Math.max(0, +o.textContent - 1); }); bs[1].addEventListener('click', () => { o.textContent = +o.textContent + 1; }); });
    $app.querySelector('#sgSheet').addEventListener('click', () => sheet(`<h2>Bottom Sheet</h2><p class="secondary">Schließt mit Tippen daneben, Wischen nach unten, Escape oder dem Knopf oben rechts.</p><button class="btn primary block" data-close type="button">Fertig</button>`));
    $app.querySelector('#sgPop').addEventListener('click', (e) => D.popover(e.currentTarget, '<b>Popover</b><p class="small secondary" style="margin:6px 48px 0 0">Am iPad und Mac direkt am Element, am iPhone als Bottom Sheet.</p>'));
    $app.querySelector('#sgToast').addEventListener('click', () => toast('Block gelöscht', { undo: () => toast('Wiederhergestellt') }));
    $app.querySelector('#sgDlg').addEventListener('click', () => D.confirmDlg('Wirklich löschen?', 'Dialoge gibt es nur für Unumkehrbares. Sonst: Rückgängig im Toast.', 'Löschen').then((ok) => toast(ok ? 'Bestätigt' : 'Abgebrochen')));
    $app.querySelector('#sgMs').addEventListener('click', () => D.milestone($app.querySelector('.th-dark .pring') || $app.querySelector('.pring')));
    $app.querySelector('#sgSizes').addEventListener('click', () => {
      const box = $app.querySelector('#sgFrames');
      box.innerHTML = [[393, 852], [820, 1180], [1180, 820]].map(([w, h]) => { const k = 300 / w;
        return `<div><div class="eyebrow">${w} × ${h}</div><div style="width:${w * k}px;height:${h * k}px;overflow:hidden;border-radius:12px;border:1px solid var(--c-border)"><iframe title="Vorschau ${w}" src="./#/heute" style="width:${w}px;height:${h}px;border:0;transform:scale(${k});transform-origin:0 0"></iframe></div></div>`; }).join('');
    });
  }

  D.register('styleguide', render);
})();
