<?php
declare(strict_types=1);

/**
 * Stoffstruktur für den TMSnat (Startwerte). Wird einmal in d3_tms_units übernommen und ist danach
 * in der App (Lernen → Stoff prüfen) änderbar. Seitenzahlen in Klammern in deiner Liste = geschätztes Ende ('est' => true).
 *
 * Nat-Bücher: [Kapitel, Titel, von, bis, [[Code, Titel, von, bis, est?], ...]]
 */
return [
    'books' => [
        'bio' => ['name' => 'Biologie', 'intro' => [7, 8], 'chapters' => [
            ['2', 'Die menschliche Zelle', 9, 54, [
                ['2.1', 'Die ersten Zellen', 10, 19], ['2.2', 'Zellmembran, Stofftransport, Zellkontakte', 20, 27],
                ['2.3', 'Zytosol und Zytoskelett', 28, 31], ['2.4', 'Zellorganellen', 32, 40], ['2.5', 'Enzyme und Zellstoffwechsel', 41, 54]]],
            ['3', 'Zellzyklus und Zelltod', 55, 64, [['3.1', 'Zellzyklus', 56, 61], ['3.2', 'Zelltod', 62, 64]]],
            ['4', 'Der menschliche Körper', 65, 150, [
                ['4.1', 'Zelltypen und Gewebe', 67, 75], ['4.2', 'Skelett', 76, 81], ['4.3', 'Verdauungstrakt', 82, 92],
                ['4.4', 'Herz-Kreislauf-System', 93, 102], ['4.5', 'Atmung', 103, 110], ['4.6', 'Nervensystem', 111, 124],
                ['4.7', 'Sinnesorgane', 125, 136], ['4.8', 'Endokrines System', 137, 143], ['4.9', 'Harnsystem', 144, 150]]],
            ['5', 'Immunbiologie', 151, 176, [
                ['5.1', 'Angeborenes Immunsystem', 153, 157], ['5.2', 'Adaptives Immunsystem', 158, 165],
                ['5.3', 'Erkrankungen des Immunsystems', 166, 169], ['5.4', 'Blutgruppen und Vererbung', 170, 176]]],
            ['6', 'Fortpflanzung', 177, 218, [
                ['6.1', 'Fortpflanzungssystem', 178, 190], ['6.2', 'Keimzellreifung', 191, 200],
                ['6.3', 'Befruchtung, Embryonalentwicklung, Schwangerschaft', 201, 218]]],
            ['7', 'Genetik', 219, 286, [
                ['7.1', 'DNA und RNA', 220, 226], ['7.2', 'Replikation und Reparatur', 227, 231], ['7.3', 'Vom Gen zum Protein', 232, 242],
                ['7.4', 'Genexpressionskontrolle, Epigenetik, Gentechnik', 243, 267], ['7.5', 'Krebsentstehung', 268, 278], ['7.6', 'Humangenetik', 279, 286]]],
            ['8', 'Vererbung und Evolution', 287, 330, [
                ['8.1', 'Erbgänge und Mendel', 289, 301], ['8.2', 'Chromosomale und nicht-chromosomale Vererbung', 302, 309],
                ['8.3', 'Mutationen', 310, 313], ['8.4', 'Evolution', 314, 321], ['8.5', 'Phylogenetik', 322, 330, true]]],
        ]],
        'chemie' => ['name' => 'Chemie', 'intro' => [7, 8], 'chapters' => [
            ['2', 'Atomaufbau', 9, 28, [['2.1', 'Grundlagen', 11, 15], ['2.2', 'Radioaktivität', 16, 21], ['2.3', 'Elektronenhülle', 22, 28]]],
            ['3', 'Stoffeigenschaften', 29, 44, [['3.1', 'Chemische Teilchen', 30, 32], ['3.2', 'Stoffklassen', 33, 38], ['3.3', 'Stofftransport', 39, 44]]],
            ['4', 'Periodensystem', 45, 56, [['4.1', 'Ordnungsprinzip', 48, 51], ['4.2', 'Periodische Eigenschaften', 52, 56]]],
            ['5', 'Reaktionen und Berechnungen', 57, 92, [
                ['5.1', 'Stöchiometrie', 58, 67], ['5.2', 'Konzentrationsberechnungen', 68, 74], ['5.3', 'Reaktionsgeschwindigkeit', 75, 78],
                ['5.4', 'Thermodynamik', 79, 85], ['5.5', 'Chemisches Gleichgewicht', 86, 92]]],
            ['6', 'Bindungen', 93, 118, [
                ['6.1', 'Ionenbindungen', 95, 101], ['6.2', 'Kovalente Bindungen', 102, 109], ['6.3', 'Metallische Bindungen', 110, 112],
                ['6.4', 'Intermolekulare Kräfte', 113, 118]]],
            ['7', 'Redox', 119, 134, [['7.1', 'Redox-Reaktionen', 120, 128], ['7.2', 'Oxidationszahlen', 129, 134]]],
            ['8', 'Säuren und Basen', 135, 162, [['8.1', 'Säure-Konzepte', 137, 145], ['8.2', 'Säure-Base-Gleichgewicht', 146, 155], ['8.3', 'Salze und Puffer', 156, 162]]],
            ['9', 'Organische Chemie', 163, 188, [['9.1', 'Kohlenwasserstoffe', 165, 174], ['9.2', 'Funktionelle Gruppen', 175, 188]]],
            ['10', 'Naturstoffe', 189, 220, [
                ['10.1', 'Kohlenhydrate', 190, 196], ['10.2', 'Aminosäuren und Proteine', 197, 202], ['10.3', 'Nukleinsäuren', 203, 206],
                ['10.4', 'Lipide', 207, 211], ['10.5', 'Vitamine', 212, 220, true]]],
        ]],
        'physik' => ['name' => 'Physik', 'intro' => [7, 8], 'chapters' => [
            ['2', 'Größen und Einheiten', 9, 16, [['2.1', 'Grundgrößen', 10, 12], ['2.2', 'Abgeleitete Größen', 13, 16]]],
            ['3', 'Mechanik', 17, 50, [
                ['3.1', 'Grundgesetze', 18, 21], ['3.2', 'Spezifische Kräfte', 22, 28], ['3.3', 'Translation und Rotation', 29, 33],
                ['3.4', 'Hebel und Drehmoment', 34, 39], ['3.5', 'Arbeit, Energie, Leistung, Impuls, Erhaltungssätze', 40, 44], ['3.6', 'Flüssigkeiten', 45, 50]]],
            ['4', 'Schwingungen und Wellen', 51, 78, [
                ['4.1', 'Schwingungen', 53, 59], ['4.2', 'Wellen', 60, 63], ['4.3', 'Überlagerung', 64, 66], ['4.4', 'Welleneffekte', 67, 69], ['4.5', 'Akustik', 70, 78]]],
            ['5', 'Wärmelehre', 79, 94, [
                ['5.1', 'Grundbegriffe', 80, 84], ['5.2', 'Wärme und Arbeit', 85, 87], ['5.3', 'Hauptsätze', 88, 90], ['5.4', 'Gasgleichung und Zustandsgleichung', 91, 94]]],
            ['6', 'Elektrizitätslehre', 95, 122, [
                ['6.1', 'Grundbegriffe', 96, 101], ['6.2', 'Ohmsches Gesetz', 102, 104], ['6.3', 'Kirchhoffsche Regeln', 105, 107], ['6.4', 'Schaltungen', 108, 111],
                ['6.5', 'Wechselstrom', 112, 114], ['6.6', 'Magnetfeld', 115, 119], ['6.7', 'Elektromagnetische Wellen', 120, 122]]],
            ['7', 'Optik', 123, 145, [
                ['7.1', 'Geometrische Optik', 124, 127], ['7.2', 'Linsen und optische Geräte', 128, 132], ['7.3', 'Spiegel', 133, 135],
                ['7.4', 'Optik des Auges', 136, 140], ['7.5', 'Welle-Teilchen-Dualismus', 141, 145, true]]],
        ]],
        'mathe' => ['name' => 'Mathematik', 'intro' => [7, 8], 'chapters' => [
            ['2', 'Rechenoperationen und Gleichungen', 9, 70, [
                ['2.1', 'Grundbegriffe', 11, 11], ['2.2', 'Rechenoperationen', 12, 15], ['2.3', 'Rechenregeln', 16, 21], ['2.4', 'Negative Zahlen und Betrag', 22, 25],
                ['2.5', 'Bruchrechnung', 26, 31], ['2.6', 'Potenzen', 32, 40], ['2.7', 'Logarithmus', 41, 45], ['2.8', 'Gleichungen und Ungleichungen', 46, 55],
                ['2.9', 'Mengen und Intervalle', 56, 58], ['2.10', 'Dreisatz', 59, 62], ['2.11', 'Prozentrechnung', 63, 70]]],
            ['3', 'Winkel, Flächen, Volumina', 71, 96, [
                ['3.1', 'Grundbegriffe', 73, 74], ['3.2', 'Winkel', 75, 77], ['3.3', 'Flächen', 78, 84], ['3.4', 'Körper', 85, 91], ['3.5', 'Sinus und Cosinus', 92, 96]]],
            ['4', 'Wahrscheinlichkeit und Statistik', 97, 116, [['4.1', 'Grundbegriffe', 99, 99], ['4.2', 'Wahrscheinlichkeitsrechnung', 100, 107], ['4.3', 'Statistik', 108, 116]]],
            ['5', 'Vektoren', 117, 132, [['5.1', 'Grundbegriffe', 119, 122], ['5.2', 'Grundrechenarten', 123, 127], ['5.3', 'Betrag', 128, 132]]],
            ['6', 'Funktionen', 133, 160, [
                ['6.1', 'Grundbegriffe', 135, 137], ['6.2', 'Umgang mit Funktionen', 138, 141], ['6.3', 'Wichtige Funktionen', 142, 149],
                ['6.4', 'Transformation', 150, 152], ['6.5', 'Differentialrechnung', 153, 160, true]]],
        ]],
    ],

    /** Strategie-Bücher: Einleitung, Lösungen ab Seite, Simulationen [Nr, von, bis] */
    'strategy' => [
        'mng' => ['intro' => [5, 8], 'solutions' => 117, 'reserved' => [6, 7],
            'sims' => [[1, 11, 21], [2, 22, 37], [3, 38, 52], [4, 53, 66], [5, 67, 81], [6, 82, 101], [7, 102, 116]]],
        'qfp' => ['intro' => [5, 8], 'solutions' => 85, 'reserved' => [6, 7],
            'sims' => [[1, 11, 18], [2, 19, 29], [3, 30, 40], [4, 41, 49], [5, 50, 60], [6, 61, 72], [7, 73, 84]]],
        'fl' => ['intro' => [7, 10], 'solutions' => 63, 'reserved' => [21, 22, 23, 24], 'count' => 24],
        'tv' => ['intro' => [7, 10], 'solutions' => 159, 'reserved' => [11, 12], 'sims' => [
            [1, 13, 24, ['Herz Funktion II', 'Niere Funktion', 'Lunge Anatomie', 'Herz Anatomie'], ['4.4', '4.5', '4.9']],
            [2, 25, 36, ['Leber Anatomie', 'Milz', 'Schilddrüse', 'Thymus']],
            [3, 37, 48, ['Calcium-Homöostase', 'Pankreas Anatomie', 'Nebennieren', 'Schilddrüsenhormone'], ['4.8']],
            [4, 49, 60, ['Gehirn', 'Fettstoffwechsel', 'Eisenstoffwechsel', 'Natriumregulation']],
            [5, 61, 72, ['weiblicher Zyklus', 'DNA-Replikation', 'extrapyramidales System', 'Herz-Kreislauf-System'], ['6.1', '7.2']],
            [6, 73, 84, ['Pro- und Eukaryoten', 'Herz Funktion I', 'quantitative Echtzeit-PCR', 'Pankreas Funktion']],
            [7, 85, 96, ['Insulin', 'Rückenmark Anatomie', 'Unterarm', 'Blutsenkung']],
            [8, 97, 108, ['Rückenmark Feinbau', 'Hoden', 'Niere Anatomie', 'RAA-System']],
            [9, 109, 120, ['Hypophyse', 'Kehlkopf', 'Blutgruppen', 'Androgene'], ['5.4']],
            [10, 121, 132, ['Körpergewicht', 'vegetatives Nervensystem I', 'Blutgerinnung', 'muskuläre Erregung']],
            [11, 133, 144, ['Steroidhormone', 'vegetatives Nervensystem II', 'enterisches Nervensystem', 'Atemregulation']],
            [12, 145, 158, ['psychoaktive Substanzen', 'Somatotropin', 'NO-Synthase', 'menschliches Auge']],
        ]],
        'dt' => ['intro' => [5, 8], 'solutions' => 151, 'reserved' => [6, 7],
            'sims' => [[1, 11, 30], [2, 31, 50], [3, 51, 70], [4, 71, 90], [5, 91, 110], [6, 111, 130], [7, 131, 150]]],
        'aps' => ['intro' => [5, 8], 'solutions' => 51, 'reserved' => [9, 10],
            'sims' => [[1, 11, 14], [2, 15, 18], [3, 19, 22], [4, 23, 26], [5, 27, 30], [6, 31, 34], [7, 35, 38], [8, 39, 42], [9, 43, 46], [10, 47, 50]]],
    ],
];
