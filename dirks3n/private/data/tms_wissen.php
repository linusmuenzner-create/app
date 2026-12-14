<?php
declare(strict_types=1);

/**
 * TMSnat-Wissensbasis (mitgelieferte Startversion).
 *
 * Alles in eigenen Worten zusammengefasst. Recherche am 14.12.2026 über eine Websuche: Die Seiten konnten nicht
 * direkt geöffnet werden (Netzwerk-Sperre der Arbeitsumgebung), daher stammen die Angaben aus den Such-
 * zusammenfassungen dieser Seiten. Deshalb ist bei jedem Eintrag eine Sicherheit angegeben.
 *
 * Wichtig: Für den TMSnat gibt es (Stand Recherche) KEINEN offiziellen Themenkatalog. Die Themen orientieren sich am
 * offiziellen HAM-Nat-Themenkatalog (Stand Juli 2024), aus dem der TMSnat-Naturwissenschaftsteil hervorgegangen ist.
 * Wichtigkeiten 1–5 sind deshalb fast immer GESCHÄTZT (Feld 'est' => true) und begründet.
 *
 * Aufbau für Updates: Diese Struktur kann als JSON-Datei importiert werden (Lernen → Wissensbasis → Update einspielen).
 * Pflichtfelder: meta.version, meta.date, topics, items, strategies, sources.
 */
return [
    'meta' => [
        'version' => '1.0',
        'date' => '2026-12-14',
        'stale_months' => 4,
        'method' => 'Websuche am 14.12.2026 mit Zusammenfassungen der Fundstellen; Seiten selbst nicht abrufbar. Alles in eigenen Worten.',
        'scope' => 'TMSnat (erster Termin 8./9. Mai 2027): Aufbau, Wertung, Themen der Naturwissenschaften, Formeln/Begriffe, Strategien je Untertest, Lernmethoden.',
        'gaps' => [
            'Kein offizieller TMSnat-Themenkatalog gefunden – Themen aus dem HAM-Nat-Katalog 2024 abgeleitet.',
            'Gewichtung der Fächer im Untertest Naturwissenschaften nur aus Anbieter-Schätzungen.',
            'Ob ein Taschenrechner erlaubt ist, wurde nicht in einer offiziellen Quelle bestätigt (die App plant ohne).',
            'Welche Konstanten im Test gegeben werden, ist offen – im HAM-Nat musste man sie auswendig können.',
            'Beispielaufgaben der Anbieter sind Nachbauten, keine Originalaufgaben.',
        ],
    ],

    /** Quellen: Seriosität 3 = offiziell/wissenschaftlich, 2 = Nachschlagewerk/etablierter Anbieter, 1 = einzelner Anbieter/Blog */
    'sources' => [
        'tms'      => ['TMS-Informationen (offiziell, ITB Consulting/Uni Heidelberg)', 'https://www.tms-info.org', 'offiziell', 3],
        'atz'      => ['Auswahltestzentrale UKE – Themenkatalog HAM-Nat (Stand Juli 2024)', 'https://www.auswahltestzentrale.de', 'offiziell', 3],
        'wiki'     => ['Wikipedia: HAM-Nat', 'https://de.wikipedia.org/wiki/HAM-Nat', 'nachschlagewerk', 2],
        'medgurus' => ['Medgurus (Vorbereitungsanbieter)', 'https://medgurus.de', 'anbieter', 2],
        'buddies'  => ['TMS Buddies (Vorbereitungsanbieter)', 'https://tmsbuddies.de', 'anbieter', 2],
        'medirech' => ['Medirechner (Infoportal)', 'https://medirechner.de', 'anbieter', 1],
        'tmsnatv'  => ['tmsnatvorbereitung.de (Anbieter)', 'https://tmsnatvorbereitung.de', 'anbieter', 1],
        'm2u'      => ['med2university (Anbieter HAM-Nat/TMSnat)', 'https://www.med2university.de', 'anbieter', 1],
        'studimed' => ['studimed.de (Infoportal)', 'https://www.studimed.de', 'anbieter', 1],
        'elsevier' => ['Elsevier Student Hub (Verlag)', 'https://www.elsevier.com/de-de', 'anbieter', 2],
        'praktarzt'=> ['praktischArzt (Infoportal)', 'https://www.praktischarzt.de', 'anbieter', 1],
        'premed'   => ['PreMed (Anbieter)', 'https://www.premed.de', 'anbieter', 1],
        'howtomed' => ['howtomed (Anbieter)', 'https://howtomed.de', 'anbieter', 1],
        'medcoach' => ['Medcoaches (Anbieter)', 'https://medcoaches.de', 'anbieter', 1],
        'hamnatv'  => ['hamnatvorbereitung.de (Anbieter)', 'https://hamnatvorbereitung.de', 'anbieter', 1],
        'dmsa'     => ['dein-medizinstudium.at (Infoportal)', 'https://www.dein-medizinstudium.at', 'anbieter', 1],
        'dunlosky' => ['Dunlosky u. a. 2013 und Folgestudien zu Lerntechniken (Metaanalysen)', 'https://doi.org/10.3389/feduc.2021.581216', 'studie', 3],
        'yang'     => ['Yang u. a. 2021, Metaanalyse Testen im Unterricht', 'https://pmc.ncbi.nlm.nih.gov/articles/PMC10950551', 'studie', 3],
        'carpenter'=> ['Übersicht zu verteiltem Lernen (Cognitive Research, 2017)', 'https://cognitiveresearchjournal.springeropen.com/articles/10.1186/s41235-017-0087-y', 'studie', 3],
    ],
    'retrieved' => '2026-12-14',

    /** Testaufbau. conf: hoch | mittel | niedrig */
    'structure' => [
        ['nw',  'Naturwissenschaften (Bio, Chemie, Physik, Mathe)', 40, 60, 'hoch', ['tms', 'medgurus', 'buddies'], 'Fachwissen auf Schulniveau, Multiple Choice.'],
        ['mng', 'Medizinisch-naturwissenschaftliches Grundverständnis', 20, 50, 'hoch', ['tms', 'medgurus'], 'Texte lesen und Aussagen ableiten – Vorwissen hilft, wird aber nicht direkt geprüft.'],
        ['qfp', 'Quantitative und formale Probleme', 20, 50, 'hoch', ['tms', 'medgurus'], 'Rechnen mit Formeln aus dem Aufgabentext, ohne Rechner.'],
        ['fl',  'Fakten lernen', 20, 13, 'hoch', ['tms', 'medgurus'], '6 Minuten einprägen, später 7 Minuten Wiedergabe (dazwischen andere Untertests).'],
        ['tv',  'Textverständnis', 20, 50, 'hoch', ['tms', 'medgurus'], 'Lange Fachtexte, je Text mehrere Fragen.'],
        ['dt',  'Diagramme und Tabellen', 20, 50, 'hoch', ['tms', 'medgurus'], 'Schaubilder richtig lesen und Aussagen prüfen.'],
        ['aps', 'Arithmetisches Problemlösen', 16, 25, 'mittel', ['medgurus', 'buddies'], 'Kurze Rechenaufgaben aus dem Alltag/Medizin, etwa 90 Sekunden je Aufgabe.'],
    ],

    /** Allgemeine Fakten: [Thema, Aussage, conf, Quellen, spekulativ?] */
    'facts' => [
        ['Umfang', '7 Untertests mit zusammen 156 Aufgaben, etwa 5 Stunden reine Bearbeitungszeit plus Pause.', 'mittel', ['tms', 'medgurus', 'buddies'], false],
        ['Wertung', 'Falsche Antworten geben keinen Abzug – jede Aufgabe ankreuzen, auch geraten.', 'hoch', ['medgurus', 'buddies', 'tms'], false],
        ['Wertung', 'Ergebnis als Standardwert (Mittel 100, Streuung 10, etwa 70 bis 130); Testversionen werden untereinander angeglichen.', 'mittel', ['tms', 'medirech'], false],
        ['Hilfsmittel', 'Taschenrechner, Formelsammlung und Periodensystem sind nach Anbieterangaben nicht erlaubt.', 'mittel', ['praktarzt', 'dmsa', 'm2u'], false],
        ['Termine', 'Erster TMSnat am 8./9. Mai 2027, Anmeldung etwa Anfang Februar bis Anfang März 2027.', 'mittel', ['tms', 'medirech'], false],
        ['Termine', 'Zweiter Termin voraussichtlich 6./7. November 2027, Anmeldung im August.', 'niedrig', ['medirech'], true],
        ['Herkunft', 'Der TMSnat löst den HAM-Nat ab; dessen Themenkatalog (Juli 2024) ist die beste verfügbare Orientierung für den Naturwissenschaftsteil.', 'mittel', ['studimed', 'wiki', 'atz'], false],
        ['Gewichtung Nat', 'Anbieter schätzen von 40 Aufgaben etwa 12–15 Bio, 10–12 Chemie, 8–10 Physik, 5–7 Mathe.', 'niedrig', ['buddies', 'tmsnatv'], true],
    ],

    /** Anteil der Fächer im Untertest Nat (Mittel der Schätzungen, nur Orientierung) */
    'book_share' => ['bio' => 0.34, 'chemie' => 0.28, 'physik' => 0.23, 'mathe' => 0.15],

    /**
     * Themen: [Buch, Schlüssel, Titel, Unterthemen, Wichtigkeit 1–5, Begründung, Sicherheit, geschätzt?, Quellen, Abschnitte im Buch]
     * Wichtigkeit: 5 = sehr oft/Grundlage für vieles, 1 = selten/nicht im Katalog.
     */
    'topics' => [
        // Biologie
        ['bio', 'zelle', 'Zellbiologie', 'Pro- und Eukaryoten, Organellen, Membran und Stofftransport', 5, 'Eigener Schwerpunkt im HAM-Nat-Katalog und Grundlage für viele MedNat- und Textverständnis-Texte.', 'mittel', true, ['atz', 'medgurus'], ['2.1', '2.2', '2.3', '2.4']],
        ['bio', 'stoffw', 'Stoffwechsel und Enzyme', 'Enzymwirkung und Regulation, ATP, NAD+, Glykolyse, Citratzyklus, Atmungskette', 4, 'Im Katalog ausdrücklich genannt; typische Wissensfragen (Ort, Bilanz, Regulation).', 'mittel', true, ['atz'], ['2.5']],
        ['bio', 'teilung', 'Zellzyklus, Mitose und Meiose', 'Phasen, Chromosomensatz, Keimzellbildung, Zelltod', 5, 'Im Katalog genannt und eng mit Genetik verknüpft; Fragen zu Chromosomenzahl sind beliebt.', 'mittel', true, ['atz', 'buddies'], ['3.1', '3.2', '6.2']],
        ['bio', 'organe', 'Organsysteme (Herz-Kreislauf, Atmung, Verdauung, Niere, Skelett)', 'Aufbau und Grundfunktion', 3, 'Im Katalog nur am Rand, aber häufiges Thema der MedNat- und Textverständnis-Texte.', 'niedrig', true, ['medgurus'], ['4.1', '4.2', '4.3', '4.4', '4.5', '4.9']],
        ['bio', 'nerven', 'Nerven, Sinne, Hormone', 'Erregungsleitung, Synapse, Sinnesorgane, Hormonregelkreise', 4, 'Im Katalog als "Sinne und Signalweiterleitung" genannt; Regelkreise auch in MedNat.', 'mittel', true, ['atz', 'buddies'], ['4.6', '4.7', '4.8']],
        ['bio', 'immun', 'Immunsystem', 'Angeborene und erworbene Abwehr, Erkrankungen', 2, 'Nicht ausdrücklich im Katalog; eher Textthema als Wissensfrage.', 'niedrig', true, [], ['5.1', '5.2', '5.3']],
        ['bio', 'blutgr', 'Blutgruppen und ihre Vererbung', 'AB0, Rhesus, Kodominanz', 4, 'Im Katalog sowohl bei Zellbiologie als auch bei Genetik genannt.', 'mittel', true, ['atz'], ['5.4']],
        ['bio', 'fortpfl', 'Fortpflanzung und Entwicklung', 'Geschlechtsorgane, Befruchtung, Embryonalentwicklung', 2, 'Nur Keimzellen sind im Katalog genannt (siehe Zellteilung).', 'niedrig', true, [], ['6.1', '6.3']],
        ['bio', 'molgen', 'Molekulargenetik', 'DNA/RNA, Replikation, Transkription, Translation, genetischer Code', 5, 'Im Katalog genannt; Basenpaarung und Code sind klassische, gut lernbare Punkte.', 'mittel', true, ['atz', 'buddies'], ['7.1', '7.2', '7.3']],
        ['bio', 'gentech', 'Genregulation und Gentechnik', 'Epigenetik, PCR, Klonierung', 3, 'Gentechnik steht im Katalog; Methoden tauchen auch als Textthema auf.', 'niedrig', true, ['atz'], ['7.4']],
        ['bio', 'krebs', 'Krebsentstehung', 'Onkogene, Tumorsuppressoren', 2, 'Nicht ausdrücklich im Katalog.', 'niedrig', true, [], ['7.5']],
        ['bio', 'klassgen', 'Klassische Genetik und Stammbäume', 'Mendel-Regeln, Erbgänge, Stammbaumanalyse, Hardy-Weinberg', 5, 'Im Katalog genannt; Stammbäume und Kreuzungsschemata lassen sich gut als Aufgaben stellen.', 'mittel', true, ['atz', 'buddies'], ['7.6', '8.1', '8.2']],
        ['bio', 'mutation', 'Mutationen', 'Gen-, Chromosomen-, Genommutationen', 3, 'Teil der Genetik, im Katalog nicht einzeln hervorgehoben.', 'niedrig', true, [], ['8.3']],
        ['bio', 'evol', 'Evolution', 'Selektion, Artbildung, Stammbäume', 2, 'Im Katalog genannt, aber nach Anbieterberichten selten gefragt.', 'niedrig', true, ['atz'], ['8.4', '8.5']],
        // Chemie
        ['chemie', 'atom', 'Atombau und Periodensystem', 'Kern, Hülle, Ordnungs- und Massenzahl, Isotope, Elektronegativität, Trends im PSE', 4, 'Im Katalog genannt; ohne Periodensystem im Test müssen Trends sitzen.', 'mittel', true, ['atz', 'dmsa'], ['2.1', '2.3', '4.1', '4.2']],
        ['chemie', 'radio', 'Radioaktivität', 'Zerfallsarten, Halbwertszeit', 3, 'Im Katalog beim Atombau genannt; Halbwertszeit ist eine einfache Rechenaufgabe.', 'mittel', true, ['atz'], ['2.2']],
        ['chemie', 'stoffe', 'Stoffeigenschaften und Stoffklassen', 'Teilchen, Gemische, Trennverfahren', 2, 'Grundlagen; im Katalog nicht hervorgehoben.', 'niedrig', true, [], ['3.1', '3.2', '3.3']],
        ['chemie', 'stoech', 'Stöchiometrie und Konzentration', 'Stoffmenge, molare Masse, Konzentration, Verdünnen, Reaktionsgleichungen ausgleichen', 5, 'Im Katalog als "Chemisches Rechnen" genannt; verbindet Chemie mit Rechnen und taucht auch in QFP auf.', 'mittel', true, ['atz', 'buddies'], ['5.1', '5.2']],
        ['chemie', 'energie', 'Reaktionsgeschwindigkeit und Energie', 'Aktivierungsenergie, Katalyse, exo-/endotherm', 3, 'Im Katalog bei den Reaktionen genannt.', 'niedrig', true, ['atz'], ['5.3', '5.4']],
        ['chemie', 'mwg', 'Chemisches Gleichgewicht', 'Massenwirkungsgesetz, Prinzip von Le Chatelier', 4, 'Im Katalog ausdrücklich genannt (MWG); Grundlage für Säuren/Basen.', 'mittel', true, ['atz'], ['5.5']],
        ['chemie', 'bindung', 'Chemische Bindung und zwischenmolekulare Kräfte', 'Ionen-, Atombindung, Wasserstoffbrücken, Van-der-Waals', 4, 'Im Katalog genannt; erklärt Siede- und Löslichkeitsfragen.', 'mittel', true, ['atz'], ['6.1', '6.2', '6.4']],
        ['chemie', 'metall', 'Metallbindung', 'Elektronengas', 1, 'Nicht im Katalog genannt.', 'niedrig', true, [], ['6.3']],
        ['chemie', 'redox', 'Redoxreaktionen', 'Oxidationszahlen, Oxidation/Reduktion, Redoxgleichungen', 4, 'Im Katalog genannt; Oxidationszahlen sind ein gut lernbares Werkzeug.', 'mittel', true, ['atz'], ['7.1', '7.2']],
        ['chemie', 'saeure', 'Säuren, Basen, Puffer', 'pH, Autoprotolyse, Ionenprodukt, Säurestärke, Puffer, Löslichkeitsprodukt', 5, 'Im Katalog ausführlich genannt; für Medizin (Blut-pH) besonders wichtig.', 'mittel', true, ['atz', 'buddies'], ['8.1', '8.2', '8.3']],
        ['chemie', 'organik', 'Organische Chemie', 'Kohlenwasserstoffe, funktionelle Gruppen, Isomerie, Aromaten', 4, 'Im Katalog genannt (Alkane bis Carbonsäuren, Isomerie).', 'mittel', true, ['atz'], ['9.1', '9.2']],
        ['chemie', 'natur', 'Naturstoffe', 'Kohlenhydrate, Aminosäuren/Proteine, Nukleinsäuren, Fette', 3, 'Im Katalog genannt; Überschneidung mit Biologie.', 'mittel', true, ['atz'], ['10.1', '10.2', '10.3', '10.4']],
        ['chemie', 'vitamin', 'Vitamine', 'Überblick', 1, 'Nicht im Katalog genannt.', 'niedrig', true, [], ['10.5']],
        // Physik
        ['physik', 'einheit', 'Größen und Einheiten', 'SI-Einheiten, Vorsilben, Umrechnen, Winkel', 5, 'Im Katalog genannt und Werkzeug für jede Rechenaufgabe (auch QFP/AP).', 'mittel', true, ['atz', 'm2u'], ['2.1', '2.2']],
        ['physik', 'mechanik', 'Mechanik', 'Bewegung, Kraft, Arbeit, Energie, Leistung, Impuls, Drehbewegung, Hebel, Feder', 5, 'Größter Physik-Block im Katalog; viele Formeln, die man ohne Formelsammlung können muss.', 'mittel', true, ['atz', 'm2u'], ['3.1', '3.2', '3.3', '3.4', '3.5']],
        ['physik', 'fluid', 'Druck und Flüssigkeiten', 'Druck, Dichte, Auftrieb, Strömung', 4, 'Im Katalog genannt (Druck/Dichte); medizinisch relevant (Blutdruck, Strömung).', 'mittel', true, ['atz'], ['3.6']],
        ['physik', 'wellen', 'Schwingungen und Wellen', 'Frequenz, Wellenlänge, Interferenz', 3, 'Im Katalog bei Wellen/Optik genannt.', 'niedrig', true, ['atz'], ['4.1', '4.2', '4.3', '4.4']],
        ['physik', 'akustik', 'Akustik', 'Schall, Schallpegel in dB', 3, 'Im Katalog genannt (dB); Logarithmus-Aufgaben möglich.', 'niedrig', true, ['atz'], ['4.5']],
        ['physik', 'waerme', 'Wärmelehre', 'Temperatur, Wärmekapazität, Hauptsätze', 3, 'Im Katalog genannt.', 'niedrig', true, ['atz'], ['5.1', '5.2', '5.3']],
        ['physik', 'gas', 'Gasgleichung', 'Allgemeine Gasgleichung, Zustandsänderungen', 4, 'Im Katalog ausdrücklich genannt; Verbindung zur Chemie (Stoffmenge).', 'mittel', true, ['atz'], ['5.4']],
        ['physik', 'strom', 'Elektrizität', 'Ladung, Feld, Coulomb, Ohm, Schaltungen, elektrische Leistung', 4, 'Im Katalog genannt; Schaltungen sind beliebte Rechenaufgaben.', 'mittel', true, ['atz'], ['6.1', '6.2', '6.3', '6.4']],
        ['physik', 'wechsel', 'Wechselstrom, Magnetfeld, elektromagnetische Wellen', 'Amplitude, Frequenz, Spektrum', 2, 'Im Katalog nur Wechselstrom-Grundbegriffe.', 'niedrig', true, ['atz'], ['6.5', '6.6', '6.7']],
        ['physik', 'optik', 'Optik', 'Reflexion, Brechung, Linsen, Linsengleichung, Auge', 4, 'Im Katalog genannt; Linsengleichung und Brechkraft sind typische Rechenaufgaben.', 'mittel', true, ['atz'], ['7.1', '7.2', '7.4']],
        ['physik', 'spiegel', 'Spiegel und Welle-Teilchen', 'Hohlspiegel, Dualismus', 1, 'Nicht hervorgehoben.', 'niedrig', true, [], ['7.3', '7.5']],
        // Mathematik
        ['mathe', 'grund', 'Rechnen ohne Rechner', 'Rechenregeln, negative Zahlen, Brüche, Gleichungen', 4, 'Ohne Taschenrechner Grundlage für Nat, QFP und AP.', 'mittel', true, ['praktarzt', 'medgurus'], ['2.1', '2.2', '2.3', '2.4', '2.5', '2.8']],
        ['mathe', 'potlog', 'Potenzen und Logarithmus', 'Zehnerpotenzen, Potenz- und Logarithmusgesetze', 5, 'Im Katalog genannt und nötig für pH, dB und Einheiten.', 'mittel', true, ['atz'], ['2.6', '2.7']],
        ['mathe', 'prozent', 'Dreisatz und Prozent', 'Verhältnisse, Prozent, Promille', 5, 'Im Katalog genannt; Kern von AP und QFP.', 'mittel', true, ['atz', 'medgurus'], ['2.10', '2.11']],
        ['mathe', 'mengen', 'Mengen und Intervalle', 'Schreibweisen', 1, 'Nicht im Katalog genannt.', 'niedrig', true, [], ['2.9']],
        ['mathe', 'geo', 'Flächen und Volumen', 'Winkel, Flächen, Körper', 3, 'Im Katalog genannt.', 'niedrig', true, ['atz'], ['3.1', '3.2', '3.3', '3.4']],
        ['mathe', 'trigo', 'Sinus und Cosinus', 'Grundwerte', 2, 'Nur für Optik/Kräftezerlegung nötig.', 'niedrig', true, [], ['3.5']],
        ['mathe', 'stoch', 'Wahrscheinlichkeit, Kombinatorik, Statistik', 'Laplace, Baumdiagramm, Mittelwert, Median', 4, 'Im Katalog genannt; auch in AP nach Anbieterangaben häufig.', 'mittel', true, ['atz', 'medgurus'], ['4.1', '4.2', '4.3']],
        ['mathe', 'vektor', 'Vektoren', 'Grundrechnen, Betrag', 1, 'Nicht im HAM-Nat-Katalog.', 'mittel', true, ['atz'], ['5.1', '5.2', '5.3']],
        ['mathe', 'funkt', 'Funktionen', 'Lineare, Exponential-, Logarithmusfunktion, Graphen', 2, 'Nicht im Katalog, hilft aber beim Lesen von Diagrammen.', 'niedrig', true, [], ['6.1', '6.2', '6.3', '6.4', '6.5']],
    ],

    /**
     * Formeln, Konstanten, Begriffe, Regeln: [Buch, Thema, Art, Vorderseite, Rückseite, Karte, Begründung]
     * Art: formel | konstante | begriff | regel. Karte: unbedingt | lohnt | optional
     */
    'items' => [
        // Physik
        ['physik', 'einheit', 'regel', 'Vorsilben von nano bis Giga', 'n = 10^-9, µ = 10^-6, m = 10^-3, k = 10^3, M = 10^6, G = 10^9', 'unbedingt', 'Fast jede Rechenaufgabe braucht das Umrechnen.'],
        ['physik', 'einheit', 'regel', 'Liter, Kubikmeter, Milliliter', '1 L = 1 dm³ = 10^-3 m³, 1 mL = 1 cm³', 'unbedingt', 'Häufige Fehlerquelle bei Konzentration und Dichte.'],
        ['physik', 'mechanik', 'formel', 'Geschwindigkeit und Beschleunigung', 'v = s / t, a = Δv / Δt', 'unbedingt', 'Grundlage der Mechanik.'],
        ['physik', 'mechanik', 'formel', 'Weg bei gleichmäßiger Beschleunigung aus dem Stand', 's = ½ · a · t²', 'unbedingt', 'Freier Fall und Bremswege.'],
        ['physik', 'mechanik', 'formel', 'Grundgesetz der Mechanik', 'F = m · a, Gewichtskraft F = m · g', 'unbedingt', 'Wird ständig gebraucht.'],
        ['physik', 'mechanik', 'konstante', 'Erdbeschleunigung g', '≈ 9,81 m/s², zum Kopfrechnen ≈ 10 m/s²', 'unbedingt', 'Im HAM-Nat auswendig nötig; für den TMSnat offen.'],
        ['physik', 'mechanik', 'formel', 'Arbeit, Leistung', 'W = F · s, P = W / t', 'unbedingt', 'Typische Rechenaufgabe.'],
        ['physik', 'mechanik', 'formel', 'Kinetische und potentielle Energie', 'E_kin = ½ · m · v², E_pot = m · g · h', 'unbedingt', 'Energieerhaltung ist ein Standardtrick.'],
        ['physik', 'mechanik', 'formel', 'Impuls', 'p = m · v (bleibt bei Stößen erhalten)', 'lohnt', 'Im Katalog genannt.'],
        ['physik', 'mechanik', 'formel', 'Hebelgesetz und Drehmoment', 'F1 · l1 = F2 · l2, M = F · r', 'unbedingt', 'Hebel sind medizinisch (Gelenke) beliebt.'],
        ['physik', 'mechanik', 'formel', 'Federkraft (Hooke)', 'F = D · s', 'lohnt', 'Im Katalog genannt (Feder).'],
        ['physik', 'mechanik', 'formel', 'Kreisbewegung', 'ω = 2π · f, v = ω · r, f = 1 / T', 'lohnt', 'Rotation steht im Katalog.'],
        ['physik', 'fluid', 'formel', 'Druck und Dichte', 'p = F / A, ρ = m / V', 'unbedingt', 'Grundgrößen, oft mit Einheiten-Falle.'],
        ['physik', 'fluid', 'formel', 'Hydrostatischer Druck', 'p = ρ · g · h', 'lohnt', 'Blutdruck/Tauchen.'],
        ['physik', 'wellen', 'formel', 'Wellengleichung', 'c = λ · f', 'unbedingt', 'Kurz und häufig.'],
        ['physik', 'wellen', 'konstante', 'Lichtgeschwindigkeit', '≈ 3 · 10^8 m/s', 'lohnt', 'Für Rechnungen mit Licht.'],
        ['physik', 'akustik', 'regel', 'Schallpegel in dB', '+10 dB = zehnfache Intensität, +3 dB ≈ doppelte Intensität', 'lohnt', 'Logarithmus-Denken.'],
        ['physik', 'waerme', 'formel', 'Wärmemenge', 'Q = c · m · ΔT', 'lohnt', 'Im Katalog genannt.'],
        ['physik', 'waerme', 'regel', 'Celsius und Kelvin', 'T in K = ϑ in °C + 273', 'unbedingt', 'Gasgleichung geht nur mit Kelvin.'],
        ['physik', 'gas', 'formel', 'Allgemeine Gasgleichung', 'p · V = n · R · T', 'unbedingt', 'Im Katalog ausdrücklich genannt.'],
        ['physik', 'gas', 'konstante', 'Allgemeine Gaskonstante', 'R ≈ 8,31 J / (mol · K)', 'lohnt', 'Nur nötig, wenn sie nicht gegeben ist.'],
        ['physik', 'strom', 'formel', 'Ohmsches Gesetz und Leistung', 'U = R · I, P = U · I', 'unbedingt', 'Grundlage für Schaltungen.'],
        ['physik', 'strom', 'regel', 'Reihen- und Parallelschaltung', 'Reihe: R = R1 + R2; parallel: 1/R = 1/R1 + 1/R2', 'unbedingt', 'Klassische Aufgabe.'],
        ['physik', 'strom', 'formel', 'Ladung', 'Q = I · t', 'lohnt', 'Einfach, aber oft vergessen.'],
        ['physik', 'strom', 'regel', 'Coulomb-Kraft', 'F wächst mit dem Produkt der Ladungen und fällt mit dem Quadrat des Abstands', 'lohnt', 'Verhältnisrechnung ohne Zahlen.'],
        ['physik', 'optik', 'formel', 'Linsengleichung und Brechkraft', '1/f = 1/g + 1/b, D = 1/f (in Dioptrien, f in m)', 'unbedingt', 'Auge und Brille.'],
        ['physik', 'optik', 'regel', 'Brechung', 'n1 · sin α1 = n2 · sin α2; ins dichtere Medium zum Lot hin', 'lohnt', 'Im Katalog genannt.'],
        // Chemie
        ['chemie', 'stoech', 'formel', 'Stoffmenge', 'n = m / M', 'unbedingt', 'Grundformel des chemischen Rechnens.'],
        ['chemie', 'stoech', 'formel', 'Konzentration und Verdünnen', 'c = n / V, c1 · V1 = c2 · V2', 'unbedingt', 'Sehr häufig, auch in QFP.'],
        ['chemie', 'stoech', 'konstante', 'Avogadro-Konstante', '≈ 6,0 · 10^23 Teilchen pro mol', 'unbedingt', 'Teilchenzahl-Aufgaben.'],
        ['chemie', 'stoech', 'konstante', 'Molares Volumen eines Gases', '≈ 22,4 L/mol bei 0 °C und Normaldruck', 'lohnt', 'Abkürzung statt Gasgleichung.'],
        ['chemie', 'stoech', 'regel', 'Reaktionsgleichung ausgleichen', 'Links und rechts gleich viele Atome jeder Sorte und gleiche Gesamtladung', 'unbedingt', 'Wird auch von der Foto-Prüfung kontrolliert.'],
        ['chemie', 'atom', 'regel', 'Trends im Periodensystem', 'Elektronegativität steigt nach rechts oben (Fluor am höchsten), Atomradius nach links unten', 'unbedingt', 'Ohne PSE im Test auswendig nötig.'],
        ['chemie', 'atom', 'begriff', 'Ordnungszahl, Massenzahl, Isotop', 'Ordnungszahl = Protonen; Massenzahl = Protonen + Neutronen; Isotope: gleiche Protonen-, andere Neutronenzahl', 'unbedingt', 'Grundbegriffe.'],
        ['chemie', 'radio', 'regel', 'Halbwertszeit', 'Nach n Halbwertszeiten ist noch (½)^n übrig', 'unbedingt', 'Schnelle Punkte.'],
        ['chemie', 'radio', 'begriff', 'Alpha-, Beta-, Gammastrahlung', 'α: Heliumkern (Masse −4, Ordnungszahl −2); β−: Elektron (Ordnungszahl +1); γ: nur Energie', 'lohnt', 'Zerfallsgleichungen.'],
        ['chemie', 'mwg', 'formel', 'Massenwirkungsgesetz', 'K = Produkte hoch Koeffizienten geteilt durch Edukte hoch Koeffizienten', 'unbedingt', 'Im Katalog genannt.'],
        ['chemie', 'mwg', 'regel', 'Le Chatelier', 'Ein Gleichgewicht weicht einem äußeren Zwang aus', 'unbedingt', 'Verständnisfrage, häufig.'],
        ['chemie', 'energie', 'regel', 'Katalysator', 'Senkt die Aktivierungsenergie, verändert das Gleichgewicht nicht', 'unbedingt', 'Klassische Falle.'],
        ['chemie', 'energie', 'begriff', 'Exotherm und endotherm', 'Exotherm: Energie wird frei (ΔH < 0); endotherm: Energie wird aufgenommen (ΔH > 0)', 'lohnt', 'Vorzeichen merken.'],
        ['chemie', 'saeure', 'formel', 'pH-Wert', 'pH = −log c(H3O+); pH + pOH = 14 bei 25 °C', 'unbedingt', 'Logarithmus plus Chemie.'],
        ['chemie', 'saeure', 'regel', 'pH-Sprung bei Verdünnung', 'Starke Säure zehnfach verdünnt: pH steigt um 1', 'unbedingt', 'Schnell rechenbar.'],
        ['chemie', 'saeure', 'formel', 'Puffergleichung', 'pH = pKs + log(c(A−) / c(HA))', 'lohnt', 'Puffer stehen im Katalog.'],
        ['chemie', 'saeure', 'begriff', 'Säure und Base nach Brønsted', 'Säure gibt Protonen ab, Base nimmt sie auf', 'unbedingt', 'Grundbegriff.'],
        ['chemie', 'redox', 'regel', 'Oxidationszahlen', 'Element 0; O meist −2; H meist +1; Summe = Ladung des Teilchens', 'unbedingt', 'Werkzeug für alle Redox-Fragen.'],
        ['chemie', 'redox', 'begriff', 'Oxidation und Reduktion', 'Oxidation = Elektronenabgabe (Oxidationszahl steigt), Reduktion = Elektronenaufnahme', 'unbedingt', 'Grundbegriff.'],
        ['chemie', 'bindung', 'regel', 'Bindungsart aus EN-Differenz', 'Groß (über etwa 1,7): Ionenbindung; mittel: polar; klein: unpolar', 'lohnt', 'Häufige Verständnisfrage.'],
        ['chemie', 'organik', 'begriff', 'Funktionelle Gruppen', 'Hydroxy (Alkohol), Carbonyl (Aldehyd/Keton), Carboxy (Säure), Ester, Amino', 'unbedingt', 'Erkennen auf einen Blick.'],
        ['chemie', 'organik', 'begriff', 'Isomerie', 'Gleiche Summenformel, andere Struktur (Konstitution) oder andere Raumlage (Stereo)', 'lohnt', 'Im Katalog genannt.'],
        // Biologie
        ['bio', 'molgen', 'regel', 'Basenpaarung', 'DNA: A–T, G–C; RNA: A–U', 'unbedingt', 'Sehr häufig.'],
        ['bio', 'molgen', 'begriff', 'Transkription und Translation', 'Transkription: DNA → mRNA im Zellkern; Translation: mRNA → Protein am Ribosom', 'unbedingt', 'Ort und Ablauf werden gern gefragt.'],
        ['bio', 'molgen', 'begriff', 'Codon', '3 Basen kodieren eine Aminosäure; Code ist redundant', 'unbedingt', 'Grundbegriff.'],
        ['bio', 'teilung', 'regel', 'Mitose und Meiose', 'Mitose: 2n → 2n (gleiche Tochterzellen); Meiose: 2n → n (4 Keimzellen)', 'unbedingt', 'Zahlenfragen zu Chromosomen.'],
        ['bio', 'teilung', 'konstante', 'Chromosomen beim Menschen', '46 (2n), Keimzellen 23 (n)', 'unbedingt', 'Schnelle Punkte.'],
        ['bio', 'klassgen', 'regel', 'Mendel-Regeln', 'Uniformität (F1 gleich), Spaltung 3 : 1, unabhängige Neukombination 9 : 3 : 3 : 1', 'unbedingt', 'Klassiker.'],
        ['bio', 'klassgen', 'formel', 'Hardy-Weinberg', 'p + q = 1, p² + 2pq + q² = 1', 'lohnt', 'Im Katalog genannt.'],
        ['bio', 'klassgen', 'regel', 'Stammbaum lesen', 'Gesunde Eltern mit krankem Kind: rezessiv. Fast nur Männer betroffen: X-chromosomal rezessiv', 'unbedingt', 'Typische Aufgabe.'],
        ['bio', 'blutgr', 'regel', 'AB0-System', 'A und B kodominant, 0 rezessiv; Gruppe 0 hat Antikörper gegen A und B', 'unbedingt', 'Doppelt im Katalog.'],
        ['bio', 'stoffw', 'begriff', 'Orte der Zellatmung', 'Glykolyse im Zytosol; Citratzyklus und Atmungskette im Mitochondrium', 'unbedingt', 'Häufige Wissensfrage.'],
        ['bio', 'stoffw', 'konstante', 'ATP aus einem Glucosemolekül', 'Heute meist etwa 30–32 ATP angegeben (ältere Bücher: 36–38)', 'lohnt', 'Widerspruch zwischen Quellen – siehe Widersprüche.'],
        ['bio', 'stoffw', 'begriff', 'Enzym', 'Biokatalysator (meist Protein), senkt die Aktivierungsenergie, arbeitet substratspezifisch', 'unbedingt', 'Grundbegriff.'],
        ['bio', 'nerven', 'konstante', 'Ruhemembranpotential', 'etwa −70 mV', 'lohnt', 'Erregungsleitung.'],
        ['bio', 'nerven', 'begriff', 'Negative Rückkopplung', 'Ein Hormon hemmt seine eigene Ausschüttung über die übergeordnete Drüse', 'unbedingt', 'Hormonregelkreise auch in MedNat.'],
        ['bio', 'zelle', 'begriff', 'Prokaryot und Eukaryot', 'Prokaryoten: kein Zellkern, keine Organellen mit Membran, 70S-Ribosomen; Eukaryoten: Zellkern, 80S', 'unbedingt', 'Im Katalog genannt.'],
        ['bio', 'zelle', 'begriff', 'Diffusion und Osmose', 'Diffusion: Teilchen wandern von hoher zu niedriger Konzentration; Osmose: Wasser wandert durch eine halbdurchlässige Membran', 'unbedingt', 'Stofftransport.'],
        // Mathe
        ['mathe', 'potlog', 'regel', 'Potenzgesetze', 'a^m · a^n = a^(m+n), a^m / a^n = a^(m−n), (a^m)^n = a^(m·n)', 'unbedingt', 'Rechnen mit Zehnerpotenzen.'],
        ['mathe', 'potlog', 'regel', 'Logarithmusgesetze', 'log(a · b) = log a + log b, log(a^n) = n · log a', 'unbedingt', 'pH und dB.'],
        ['mathe', 'potlog', 'konstante', 'Wichtige Logarithmen', 'log 2 ≈ 0,3; log 3 ≈ 0,48; log 5 ≈ 0,7', 'lohnt', 'Ohne Rechner hilfreich.'],
        ['mathe', 'prozent', 'formel', 'Prozentrechnung', 'Prozentwert = Grundwert · Prozentsatz / 100', 'unbedingt', 'Kern von AP.'],
        ['mathe', 'stoch', 'regel', 'Und / Oder bei Wahrscheinlichkeiten', 'Unabhängig und: multiplizieren; sich ausschließend oder: addieren', 'unbedingt', 'Baumdiagramme.'],
        ['mathe', 'stoch', 'formel', 'Laplace-Wahrscheinlichkeit', 'P = günstige / mögliche Fälle', 'unbedingt', 'Grundlage.'],
        ['mathe', 'stoch', 'begriff', 'Mittelwert und Median', 'Mittelwert: Summe / Anzahl; Median: mittlerer Wert der sortierten Liste', 'lohnt', 'Auch für Diagramme.'],
        ['mathe', 'geo', 'formel', 'Kreis, Zylinder, Kugel', 'Kreis: π r²; Zylinder: π r² h; Kugel: 4/3 π r³', 'lohnt', 'Im Katalog genannt.'],
        ['mathe', 'grund', 'regel', 'Schätzen statt genau rechnen', 'Zahlen runden (z. B. 48 · 19 ≈ 50 · 20 = 1000) und an den Antworten prüfen', 'unbedingt', 'Spart ohne Rechner viel Zeit.'],
    ],

    /** Strategien: [Untertest, Titel, Text, Schritte, Beleg, Quellen] Beleg: erfahrung (Anbieter) | studie | offiziell */
    'strategies' => [
        ['allg', 'Immer ankreuzen', 'Es gibt keinen Punktabzug für falsche Antworten. Am Ende jeder Aufgabengruppe alles Offene raten.', [], 'offiziell', ['tms', 'medgurus']],
        ['allg', 'Unter echten Bedingungen simulieren', 'Simulationen mit echter Zeit, ohne Rechner und ohne Pausen machen; danach jeden Fehler einordnen.', ['Zeit stoppen', 'Ohne Hilfsmittel', 'Fehler nach Ursache sortieren'], 'erfahrung', ['medgurus', 'buddies']],
        ['allg', 'Selbst abfragen statt nur lesen', 'Sich selbst testen (Karten, Fragen) bringt deutlich mehr als wiederholtes Lesen oder Markieren.', [], 'studie', ['dunlosky', 'yang']],
        ['allg', 'Verteilt wiederholen', 'Wiederholungen über Tage und Wochen verteilen statt alles am Stück – eines der am besten belegten Ergebnisse der Lernforschung.', [], 'studie', ['carpenter', 'dunlosky']],
        ['allg', 'Mischen mit Augenmaß', 'Aufgabentypen zu mischen kann helfen, die Studienlage ist aber dünner als beim Abfragen und Verteilen.', [], 'studie', ['dunlosky']],
        ['nw', 'Wissen zuerst, dann Tempo', 'Erst Lücken mit dem Buch schließen, dann Aufgaben unter Zeit. 60 Minuten für 40 Aufgaben heißt 90 Sekunden je Aufgabe.', ['Unbekanntes überspringen und markieren', 'Rechenaufgaben grob überschlagen'], 'erfahrung', ['buddies']],
        ['mng', 'Aktiv lesen, Skizze bei Bedarf', 'Text aktiv lesen und bei Regelkreisen oder Signalketten eine kleine Skizze mit Plus/Minus für Förderung und Hemmung machen. Anbieter sind uneinig, ob immer oder nur bei Bedarf skizziert werden soll.', ['Frage zuerst: Was soll ableitbar sein?', 'Text lesen', 'Skizze bei Regelkreisen', 'Jede Aussage am Text prüfen'], 'erfahrung', ['medgurus', 'buddies', 'howtomed']],
        ['mng', 'Auf Signalwörter achten', 'Wörter wie "immer", "nur", "nie" und "nicht" kippen Aussagen. Gefragt ist, was aus dem Text folgt – nicht, was man weiß.', [], 'erfahrung', ['buddies', 'medcoach']],
        ['qfp', 'Formel aus dem Text, Einheiten mitführen', 'Die nötige Formel steht meist im Text. Einheiten mitrechnen, Zahlen runden und Antwortmöglichkeiten einsetzen, wenn das schneller ist.', ['Gesuchte Größe markieren', 'Formel umstellen', 'Mit Zehnerpotenzen überschlagen', 'Antworten einsetzen'], 'erfahrung', ['medgurus']],
        ['fl', 'Bilder und Geschichten (Loci)', 'Jede Person an einen festen Ort auf einem vertrauten Weg setzen und Merkmale in ein auffälliges Bild packen. Bildwörter für häufige Diagnosen vorher fest vorbereiten.', ['Feste Route mit 15 Orten üben', 'Bildliste für Berufe und Diagnosen anlegen', '6 Minuten Zeit voll nutzen'], 'erfahrung', ['medgurus', 'buddies']],
        ['tv', 'Zeitbudget je Text', 'Etwa 12 Minuten je Text einplanen, den schwersten Text zuletzt. Beim Lesen markieren und Zusammenhänge kurz skizzieren.', ['Fragen kurz überfliegen', 'Text mit Markierungen lesen', 'Antworten am Text belegen'], 'erfahrung', ['medgurus', 'buddies']],
        ['dt', 'Erst die Frage, dann das Diagramm', 'Zuerst Frage und Aussagen lesen, dann Achsen, Einheiten und Legende prüfen. Falsche Aussagen ausschließen.', ['Frage lesen', 'Achsen und Einheiten prüfen', 'Ausschlussprinzip'], 'erfahrung', ['medgurus', 'buddies']],
        ['aps', 'Fünf Schritte und Überschlagen', 'Lesen, Größen sammeln, Rechenweg festlegen, rechnen, ankreuzen. Grob überschlagen und auf die Rundungsrichtung achten; Ablenker in den Antworten erkennen.', ['Lesen', 'Gegebene Größen notieren', 'Rechenweg wählen', 'Überschlagen', 'Ankreuzen'], 'erfahrung', ['medgurus']],
    ],

    /**
     * Kurzübungen (eigene Übungsformen, keine Testaufgaben): [Untertest, Schlüssel, Titel, Minuten, Anleitung, Schritte, Quellen der Strategie]
     * Der Planer nutzt sie, um die am Sonntag eingetragene Zeit genau zu füllen. Material sind nur schon bearbeitete Simulationen
     * (NACHBAU aus deinen Übungsbüchern) – reservierte Simulationen für die Generalproben werden nie angefasst.
     */
    'drills' => [
        ['aps', 'kopf90', 'Kopfrechnen im 90-Sekunden-Takt', 20, 'Rechne 10 Aufgaben aus schon bearbeiteten AP-Simulationen noch einmal – ohne Rechner, je 90 Sekunden. Erst überschlagen, dann genau.', ['Aufgaben auswählen (gern die falschen)', 'Timer: 90 s je Aufgabe', 'Überschlag notieren, dann rechnen', 'Abweichung Überschlag/Ergebnis prüfen'], ['medgurus']],
        ['aps', 'einheiten', 'Einheiten und Dreisatz', 15, '15 Umrechnungen ohne Rechner: mg/g/kg, mL/L, Prozent, Promille, Konzentrationen (mg/mL).', ['5 Masse-Umrechnungen', '5 Volumen/Konzentration', '5 Prozent/Promille', 'Fehler auf eine Karte schreiben'], ['medgurus']],
        ['qfp', 'umstellen', 'Formeln umstellen', 20, 'Nimm 6 Formeln aus der Wissensbasis (z. B. p = F / A, c = n / V, p · V = n · R · T) und stelle jede nach jeder Größe um. Danach je eine Zahlenaufgabe selbst ausdenken und lösen.', ['6 Formeln wählen', 'Nach jeder Größe umstellen', 'Mit Zahlen prüfen'], ['medgurus']],
        ['qfp', 'nachrechnen', 'Falsche Quanti-Aufgaben nachrechnen', 25, 'Die falschen Aufgaben deiner letzten Quanti-Simulation ohne Lösung neu rechnen, danach Lösungsweg vergleichen und die Fehlerursache notieren.', ['Falsche Aufgaben heraussuchen', 'Neu rechnen (ohne Lösung)', 'Mit Lösung vergleichen', 'Ursache im Fehler-Log eintragen'], ['medgurus']],
        ['fl', 'loci', 'Loci-Route trainieren', 15, 'Geh deine feste Route mit 15 Orten im Kopf ab und lege 5 Steckbriefe aus einer schon bearbeiteten FL-Simulation darauf ab. Nach 10 Minuten aus dem Kopf abfragen.', ['Route einmal abgehen', '5 Steckbriefe als Bilder ablegen', '10 min etwas anderes', 'Abfragen und Lücken notieren'], ['medgurus', 'buddies']],
        ['tv', 'skizze', 'Text als Skizze', 25, 'Einen schon bearbeiteten TV-Text in 8 Minuten als Skizze zusammenfassen (Begriffe, Pfeile, plus/minus). Danach die Fragen nur mit der Skizze beantworten.', ['8 min Skizze', 'Text weglegen', 'Fragen mit Skizze beantworten', 'Was fehlte in der Skizze?'], ['medgurus', 'buddies']],
        ['mng', 'regelkreis', 'Regelkreis skizzieren', 20, 'Einen Hormon-Regelkreis aus dem Bio-Buch (4.8) mit Förderung (+) und Hemmung (−) skizzieren. Dann 5 Aussagen selbst formulieren und für jede entscheiden: folgt aus der Skizze oder nicht.', ['Regelkreis wählen', 'Skizze mit + und −', '5 Aussagen formulieren', 'Auf "nur", "immer", "nicht" achten'], ['medgurus', 'buddies']],
        ['dt', 'achsen', 'Achsen zuerst', 15, '5 Diagramme aus schon bearbeiteten DiaTab-Simulationen: je 30 Sekunden Achsen, Einheiten, Legende und eine Kernaussage notieren. Dann eine falsche Aussage selbst bauen.', ['5 Diagramme', 'Je 30 s: Achsen, Einheiten, Kernaussage', 'Eine Falschaussage formulieren'], ['medgurus', 'buddies']],
        ['nw', 'fehlerfragen', 'Falsche Nat-Fragen wiederholen', 20, 'Alle Nat-Fragen, die du zuletzt falsch hattest, noch einmal beantworten. Bei jeder Antwort die Begründung laut sagen.', ['Karten → Fragen → falsch beantwortet', 'Begründung laut formulieren', 'Unsichere als schwierig markieren'], ['dunlosky']],
    ],

    /** Widersprüche: [Thema, Aussage A, Aussage B, Quellen, Umgang in der App] */
    'contradictions' => [
        ['Zahl der Untertests', '7 Untertests, 156 Aufgaben', 'Manche Anbieter zählen 8 Untertests bzw. 176 Aufgaben (anders gezählt oder mit Einstreuaufgaben)', ['tms', 'medgurus', 'buddies'], 'Die App rechnet mit 7 Untertests und 156 Aufgaben.'],
        ['Höchstpunktzahl', '156 Punkte', '158 Punkte', ['medirech', 'buddies'], 'Die App rechnet mit 156; ohne Einfluss auf das Lernen.'],
        ['Taschenrechner', 'Nicht erlaubt (HAM-Nat-Regeln, Anbieter)', 'Für den TMSnat nicht offiziell bestätigt gefunden', ['praktarzt', 'dmsa'], 'Die App plant ohne Rechner – das ist die sichere Seite.'],
        ['Gewichtung in Nat', 'Bio 12–15, Chemie 10–12, Physik 8–10, Mathe 5–7 von 40', 'Andere Anbieter: Physik und Chemie ähnlich stark wie Bio', ['buddies', 'hamnatv'], 'Die App nutzt den Mittelwert und markiert ihn als Schätzung.'],
        ['ATP-Ausbeute', 'etwa 30–32 ATP je Glucose', '36–38 ATP (ältere Darstellung)', [], 'Karte nennt beide Werte; im Test die Antwortmöglichkeiten beachten.'],
        ['Skizzen in MedNat', 'Immer skizzieren', 'Nur skizzieren, wenn man ohne nicht weiterkommt', ['medgurus', 'buddies'], 'Strategie-Karte beschreibt beide; selbst in Simulationen testen.'],
        ['Konstanten', 'Müssen auswendig gekonnt werden (HAM-Nat)', 'Für den TMSnat unbekannt', ['m2u', 'praktarzt'], 'Wichtige Konstanten sind als Karte mit "lohnt sich" markiert.'],
    ],
];
