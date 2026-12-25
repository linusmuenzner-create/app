# dirks3n Designsystem (Update 12)

Stil: **Bento-Dashboard, dunkel zuerst.** Fast schwarzer, leicht bläulicher Hintergrund, Karten minimal heller,
1-Pixel-Haarlinien, große Zahlen, kleine Mono-Beschriftung in Großbuchstaben, je Bereich eine leuchtende Farbe.
Alle Werte stehen in `public/assets/css/tokens.css`. Im Code gibt es keine festen Farben oder Größen mehr
(Ausnahme: alte Bildschirme, die Schritt für Schritt umgebaut werden, laufen über die alten Namen, die auf die neuen Tokens zeigen).

Live ansehen: in der App `#/styleguide` (Profil, Darstellung, Link "Styleguide").

## Dateien

| Datei | Inhalt |
|---|---|
| `assets/css/tokens.css` | Schriften (@font-face), Farben, Größen, Abstände, Radien, Schatten, Bewegung, Hell/Ruhig/Dichte/Animationsstufen, alte Namen |
| `assets/css/app.css` | Bildschirm-Stile (alt und neu), nutzt nur Tokens |
| `assets/css/components.css` | die Bausteine unten |
| `assets/js/icons.js` | Symbol-Sprite (erzeugt mit `private/tools/build-icons.js`) |
| `assets/js/motion.js` | Animationen: hochzählen, füllen, gestaffelt, Indikator, Welle, Meilenstein, Neigung, View Transitions |
| `assets/js/theme.js` | setzt Theme, Farbstil, Animationen, Dichte vor dem ersten Zeichnen |
| `assets/js/styleguide.js` | interne Seite `#/styleguide` |

## Schalter am `<html>`-Element

| Attribut | Werte | Einstellung |
|---|---|---|
| `data-theme` | `dark`, `light` (System wird von theme.js aufgelöst) | Dunkel / Hell / System |
| `data-palette` | `bunt`, `ruhig` | Farbstil |
| `data-motion` | `voll`, `reduziert`, `aus` | Animationen |
| `data-density` | `luftig`, `kompakt` | Dichte |

Gespeichert im Browser (`localStorage`, damit nichts aufblitzt) und auf dem Server (`d3_settings`, Schlüssel `ui_prefs`,
API `ui_prefs`), damit iPhone und iPad gleich aussehen. Keine Datenbank-Änderung nötig.

## Farben

Basis (dunkel): Hintergrund `#0B0D14`, Fläche `#10131C`, Karte `#151926`, Karte erhöht `#1B2030`, Rand `rgba(255,255,255,.07)`.
Text: `#F2F4FA` / `#A7AEC3` / `#858CA3`.

**Eine Abweichung vom Auftrag:** Das gedämpfte Grau `#6F768C` hatte auf Karten nur Kontrast 3,9 (AA braucht 4,5).
Ich habe es auf `#858CA3` angehoben (5,2 auf Karte, 4,8 auf Karte erhöht).

Bereichsfarben (je mit zweitem Ton für den Verlauf):

| Bereich | Token | Dunkel | Hell | Kontrast dunkel auf Karte |
|---|---|---|---|---|
| Lernen | `--a-learn` | #8B7CFF | #5B4BD6 | 5,4 |
| Training | `--a-train` | #FF7A59 | #B83A18 | 6,8 |
| Kalender | `--a-cal` | #4DA3FF | #1866C2 | 6,7 |
| Statistik | `--a-stats` | #2EE6C5 | #08735F | 11,0 |
| Coach | `--a-coach` | #FF5FA8 | #C2185B | 6,2 |
| Ernährung | `--a-nutri` | #B6F04A | #4A7A0A | 13,0 |
| Schlaf | `--a-sleep` | #7D8BFF (statt #6C7BFF, für AA) | #3F4ED0 | 5,9 |
| Habits | `--a-habits` | #FFC857 | #8A6200 | 11,4 |

Status: Erfolg `#3DDC97`, Warnung `#FFB020`, Fehler `#FF5C6C` (hell: `#0F7546`, `#8F5A00`, `#C8283A`).
Schrift auf gefüllten bunten Flächen: `--c-ink` (dunkel `#0B0D14`, hell weiß). Alle Paare ≥ 4,5 geprüft.

**Bereich setzen:** `data-area="learn"` (oder train, cal, stats, coach, nutri, sleep, habits, food, yoga, neutral) an einem
Element. Darin zeigen `--accent`, `--accent-2`, `--accent-soft`, `--accent-line`, `--accent-grad`, `--accent-glow` auf
diese Farbe. Der Router setzt den Bereich automatisch am `<body>`.

**Ruhig:** alle Bereichsfarben werden zu einem Violett-Blau (`#8C93FF`, hell `#4D55D6`).

**Regel:** Große Flächen bleiben dunkel. Farbe sitzt auf Zahlen, Ringen, Balken, Chips, aktiven Tabs und Hauptknöpfen.
Informationen nie nur über Farbe (immer auch Text oder Symbol).

## Schrift (lokal, OFL, siehe `docs/licenses.md`)

| Rolle | Schrift | Token | Einsatz |
|---|---|---|---|
| Text und Bedienung | Inter (variabel) | `--font-text` | Fließtext, Knöpfe, Titel |
| Kleinbeschriftung | JetBrains Mono 500 | `--font-mono` | "SCHLAF", "BEWEGUNG", Achsen, Uhrzeiten im Kalender |
| Große Zahlen | Barlow Condensed 600 | `--font-num` | 4,5 h, 5 / 20 Seiten, Ringe |

Größen in `rem` (`--fs-label` 11 px bis `--fs-num-xl` 64 px). Auf iPhone/iPad folgt die Grundgröße über
`font: -apple-system-body` der iOS-Einstellung "Textgröße" (Standard 17 px statt 16 px, also alles etwa 6 % größer).
Je Rolle nur ein Schnitt, nur lateinische Zeichen (plus Erweiterung für Barlow) → schnell.

## Form, Abstand, Schatten

Radien: `--r-sm` 10, `--r-md` 16, `--r-lg` 24, `--r-pill`. Abstände: 4-Pixel-Raster `--s-1` (4) bis `--s-16` (64).
`--gap` zwischen Bento-Karten (12, kompakt 8), `--pad-card` (16, kompakt 12). Mindest-Tippfläche `--tap` = 44 px.
Schatten: `--shadow-1` (Karte), `--shadow-2`, `--shadow-pop` (Fenster), `--shadow-lift` (gezogener Kalenderblock), `--accent-glow`.

## Bewegung

Tokens: `--dur-1` 150 ms, `--dur-2` 220, `--dur-3` 320, `--dur-4` 400; Kurven `--ease-out`, `--ease-in-out`,
`--ease-spring` (echte Feder über `linear()`, sonst Überschwing-Bezier), `--stagger` 40 ms, `--rise` 10 px.

| Effekt | Wie | Wo |
|---|---|---|
| Gestaffelt erscheinen | `.stg` am Eltern-Element | Karten, Listen |
| Zahl zählt hoch, springt bei Änderung | `<span data-count="7.4" data-dec="1">` in `.bignum` | alle großen Zahlen |
| Ring/Balken füllt sich mit Überschwingen | `data-p="0.6"` an `.pring`, `.pbar2`; `data-v` an Wochenbalken | Fortschritt |
| Häkchen zeichnet sich | `.chk.on` | Habits, Lernblöcke |
| Druck-Effekt + Welle | automatisch an `.btn`, `.pill`, Stepper, Kacheln | überall |
| Gleitender Indikator | automatisch in `.segment` und `.subnav` | Schalter, Tabs |
| Seitenwechsel | `D3.viewTransition(fn)` (View Transitions API, sonst ohne) | Router |
| Sheets/Popover federn | CSS-Animation, Schließen mit Gegenanimation | Fenster |
| Meilenstein | `D3.milestone(el)`: Ring leuchtet, 14 kleine Partikel, nie Vollbild | Kapitel fertig, Serie, Wochenziel |
| Skeleton-Schimmer | `.skeleton`, `.skel` | Laden |
| Neigung zum Zeiger | `.tilt` (nur Maus/Trackpad) | Bento-Karten |
| Aurora | `<div class="aurora"><i></i><i></i><i></i></div>` | nur Startseite |

Regeln: nur `transform` und `opacity` animieren. **Ausnahme:** Ringe und Häkchen zeichnen sich über
`stroke-dashoffset` (kleine SVGs, kein Layout, sehr günstig). Keine Animation hält eine Aktion auf.

Stufen: **Voll**; **Reduziert** (nur kurze Ein-/Ausblendungen, keine Bewegungswege, kein Hochzählen, keine Partikel,
keine Aurora); **Aus** (nur Farbwechsel). iOS "Bewegung reduzieren" (`prefers-reduced-motion`) schaltet automatisch
auf Reduziert. Den Energiesparmodus kann ein Browser nicht direkt abfragen. Die App misst deshalb vorsichtig die Bildrate:
Liegt sie dauerhaft bei etwa 30 Bildern pro Sekunde (so drosselt iOS im Energiesparmodus), gilt Reduziert, solange "Voll" eingestellt ist.

## Symbole

Lucide (ISC) als eingebettetes SVG-Sprite, Aufruf `D3.ico('name', 'sm'|'lg')` → `<svg class="ico"><use href="#i-name"/></svg>`.
Liste: `#/styleguide` → Symbole. Eigene Symbole nur für Sportarten ohne Lucide-Gegenstück (run, walk, stretch, lotus, jump, lungs, tooth).
Neu bauen: `node private/tools/build-icons.js <lucide-static/icons>`.

## Bausteine (components.css)

Jeder mit Normal, Tippen, Fokus (sichtbarer Ring in Akzentfarbe), Deaktiviert, Laden, Leer, Fehler.

| Baustein | Klasse | Hinweis |
|---|---|---|
| Bento-Raster | `.bento-wrap > .bento` | Container Queries: 2 Spalten, ab 600 px Breite 3, ab 860 px 4, ab 1160 px 5. Größen `.b-w` breit, `.b-t` hoch, `.b-l` groß, `.b-full` |
| Karte | `.bcard` (+ `.is-active`, `.is-empty`, `.is-error`, `.is-loading`) | genau eine Aufgabe je Karte |
| Karten-Kopf | `.lbl` mit `.ib` (Symbol-Kachel) und `.lbl-r` | Mono-Großbuchstaben |
| Große Zahl | `.bignum` (+ `.xl`, `.sm`, `.accent`), `.unit`, `.of`, `.bsub` | |
| Pille | `.pill` (+ `.on`, `.solid`, `.ghost`, `.is-loading`) | +5, +10, −1 |
| Stepper | `.stepper` mit zwei Knöpfen und `<output>` | 44-px-Knöpfe |
| Segmentschalter | `.segment` (+ `.accent`, `.sm`) | Indikator gleitet |
| Auswahlkachel | `.seltiles > .seltile` mit `.mb` Mini-Balken | Stimmung, Energie |
| Fortschrittsbalken | `.pbar2[data-p]` (+ `.thin`, `.p-ok`, `.p-warn`, `.p-bad`, `.is-loading`) | |
| Fortschrittsring | `.pring[data-p]` mit SVG (pathLength 100) | |
| Wochenbalken | `.wbars > .wb` (+ `.today`) mit `<i><b data-v>` | heute in Akzentfarbe |
| Liste | `.list2` (`li.done` durchgestrichen) | |
| Häkchen | `.chk` (+ `.on`) | zeichnet sich |
| Chip | `.chip2` (+ `.accent`, `.c-ok`, `.c-warn`, `.c-bad`) | |
| Schalter | `input.switch` | |
| Tabs | `.subnav` | Indikator gleitet |
| Bottom Sheet | `D3.sheet(html, onMount)` | iPhone unten, ab 700 px Fenster in der Mitte; X-Knopf, Tippen daneben, Wischen nach unten, Escape, Zurück |
| Popover | `D3.popover(anker, html, onMount)` | ab 700 px am Element, sonst Sheet |
| Toast mit Rückgängig | `D3.toast('Gelöscht', { undo: fn })` | 6 s sichtbar |
| Dialog | `await D3.confirmDlg(titel, text, 'Löschen')` | nur für Unumkehrbares |
| Eingabefeld | `label.field > span + input` (`aria-invalid` für Fehler) | min. 16 px Schrift (kein iOS-Zoom) |
| Skeleton | `.skeleton`, `.skel` (+ `.num`, `.line`, `.circle`) | |
| Leer/Fehler | `.state` (+ `.err`) | sagt, was als Nächstes zu tun ist |
| Seitenkopf | `.phead` | gleich in allen Bereichen |
| Hinweiszeile | `.hint` | ausblendbar |

## Fenster und Ausstiege (Grundlage für Abschnitt 3b)

Alle Fenster laufen über einen gemeinsamen Ebenen-Stapel in `core.js`. Jede Ebene bekommt einen Eintrag im
Browserverlauf. "Zurück" schließt die oberste Ebene, nie die App. Schließt man über den Knopf, bleibt ein
markierter Verlaufseintrag übrig, den die App beim nächsten "Zurück" überspringt.

## Update 13: neue Bausteine und Regeln

| Baustein | Klasse | Wo |
|---|---|---|
| „Mehr“-Knopf und -Fenster | `.nav-more`, `.more-grid`, `.more-i` | Tab-Leiste iPhone (unter 700 px). Ab 700 px ausgeblendet, die Seitenleiste zeigt alles |
| Bereitschafts-Ring | `.ring` mit `.ring-bg`, `.ring-fg`, `.ring-t` (SVG; ohne Wert nur der graue Ring) | Körper |
| Gründe-Liste | `.why` mit `li.w-good` / `li.w-bad` | Körper → Bereitschaft |
| Ampel-Punkt | `.dot` mit `.ok` / `.warn` / `.bad` / `.off` | Körper → Datenquellen |
| Einmal-Token | `.tokbox` (Monospace, Kopieren) | Einstellungen → Kurzbefehl |
| KI-Vorschau | `.aiprev` (JSON-Block) | Einstellungen → KI und Gesundheitswerte |
| großer Schalter | `.toggle-row.big` | KI-Freigabe |
| Phasen-Balken | `.phbar`, `.ph1–3`, Heute-Strich | Lernen → Heute, Plan |
| Karten-Modi | `.modegrid`, `.lp-*`, `.opt`, `.match` | Lernen → Karten |
| Wochen-/Stufen-Balken | `.wkbars`, `.stagebar` | Lernen → Wissen |
| Import-Ergebnis | `.imres.ok/.bad`, `.steps` | Lernen → Import |
| große Zahl | `.bignum` (mit `<small>` für die Einheit) | alle Bento-Karten |

Regeln:
- **Tippflächen:** mindestens `--tap` (44 px) auf Touch-Geräten (`@media (pointer: coarse)`). Mit Maus dürfen Symbolknöpfe 36 px sein.
- **Zweispaltige Raster** (`.bento.cols-2`): Karten mit `b-w` oder `b-l` gehen über die ganze Breite, damit am iPhone keine schmale zweite Spalte entsteht.
- **Bereichsfarbe Körper:** `data-area="body"` nutzt `--a-sleep`.
- **Kontrast:** aktive Pillen und Unternavigation im hellen Stil dunkler gemischt (`color-mix` mit Schwarz), damit sie 4,5 : 1 erreichen.

## Update 14: Design-Korrektur (design.css, wird als letzte Stildatei geladen)
- **Abstände:** `--space-1` bis `--space-6` = 4, 8, 12, 16, 20, 24 px.
- **Radien:** Karte 20 (`--radius-card`), Kachel/Chip 12 (`--radius-tile`), Button 14 (`--radius-btn`), Pille 999 (`--radius-pill`).
- **Schrift:**
  - Seitentitel 28/32;
  - Karten-Titel 18/24;
  - Fließtext 15/22;
  - Nebentext 13/18;
  - Label 12 Mono, Großbuchstaben, 0,12 em;
  - große Zahl 44–56;
  - Zahlen immer `tabular-nums`.
- **Farbe:** ein Akzent je Karte (Bereich über `data-area`). Nebentext dunkel #BEC3D2 / #A4AABD, hell #444B61 / #565D74 (mindestens 4,5:1).
- **Verboten:** `backdrop-filter`, `filter: blur` und `text-shadow` hinter oder auf Text.
- **Tippflächen:** mindestens 44 × 44. Einzige Ausnahme: 7-Spalten-Raster bei 320 px (siehe `DESIGN-AUDIT.md`).
- **Bausteine (`D.ui` in ui.js):**
  - `card`, `ring` (S/M/L), `metric`, `chip`, `row`, `secHead`;
  - `empty`, `error`, `skeleton`;
  - `readiness` mit `readinessSheet` und `bindReadiness`.
- **Prüfung:** Das Skript prüft Überlauf, Abschneiden, SVG, Tippflächen, axe-Kontrast, Blur und Verdeckung durch die Tab-Leiste. Ergebnis und Ausnahmen stehen in `docs/DESIGN-AUDIT.md`.
