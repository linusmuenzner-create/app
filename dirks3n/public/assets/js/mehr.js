/* dirks3n – Update 16: Seite „Mehr“ (fünfter Haupttab). Alles, was keinen eigenen Haupttab hat. */
(function () {
  'use strict';
  const D = window.D3;
  const { $app, esc, ico, topbar } = D;
  const GROUPS = [
    ['Planen', [
      ['#/kalender', 'calendar', 'Kalender', 'Woche, Tag, Termine eintragen und verschieben'],
      ['#/wochenplanung', 'caldays', 'Wochenplanung', 'Sonntags die Woche planen'],
      ['#/gewohnheiten', 'habit', 'Habits', 'Gewohnheiten einrichten, Serien, Bericht'],
    ]],
    ['Coach', [
      ['#/coach', 'chat', 'Coach', 'Fragen stellen, Plan ändern lassen'],
      ['#/ziele', 'target', 'Ziele', 'VO2max, Gewicht, Körperfett, Fußball, TMSnat'],
      ['#/ziele/chat', 'edit', 'Zielabfrage', 'Ziele im Gespräch neu festlegen'],
    ]],
    ['Tag', [
      ['#/tagebuch', 'note', 'Tagesprotokoll', 'Kurz-Check, Wasser, eine Zeile am Tag, Puls-Verlauf'],
      ['#/essen', 'bowl', 'Ernährung', 'Mahlzeiten und Foto-Schätzung (wie bisher)'],
      ['#/mitteilungen', 'bell', 'Mitteilungen', 'Hinweise vom Coach und der App'],
    ]],
    ['Daten', [
      ['#/einstellungen/garmin', 'watch', 'Garmin', 'Schlüssel, Verbindung, Vollständigkeit'],
      ['#/einstellungen/strava', 'run', 'Strava', 'Läufe aus Strava'],
      ['#/einstellungen/garmin-import', 'upload', 'Import', 'Garmin-Dateien hochladen'],
      ['#/einstellungen/datenkatalog', 'list', 'Datenkatalog', 'Alle Kennzahlen und ihre Herkunft'],
      ['#/profil', 'download', 'Export und Sicherung', 'Datenbank-Sicherung, Selbsttest (in den Einstellungen)'],
    ]],
    ['App', [
      ['#/profil', 'settings', 'Einstellungen', 'Darstellung (hell, dunkel, automatisch), Fußball, Profil'],
      ['#/einstufung', 'flag', 'Einstufungstest', 'Der Test vom Anfang mit Ergebnis'],
      ['#/styleguide', 'grid', 'Styleguide', 'Alle Bausteine der Oberfläche'],
    ]],
  ];
  function render() {
    $app.innerHTML = `${topbar()}<header class="header"><div><div class="eyebrow">Alles Weitere</div><h1>Mehr</h1></div></header>
      ${GROUPS.map(([g, items]) => `<div class="eyebrow" style="margin:20px 4px 8px">${esc(g)}</div><div class="mehr-list">${items.map(([h, i, t, s]) =>
        `<a class="mehr-i" href="${h}"><span class="nav-c">${ico(i)}</span><span><b>${esc(t)}</b><small>${esc(s)}</small></span>${ico('next', 'sm chev')}</a>`).join('')}</div>`).join('')}`;
  }
  D.register('mehr', render);
  D.MEHR_GROUPS = GROUPS;
})();
