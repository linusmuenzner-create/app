<?php
declare(strict_types=1);

/**
 * Aufgaben für den Einstufungstest (90 min, 48 Aufgaben + Reserve).
 * Selbst erstellt im Stil des TMSnat (Label NACHBAU) – keine Originalaufgaben, keine Rechte Dritter.
 * Jede Aufgabe: Gruppe, Fach, Thema, Schwierigkeit (1 leicht, 2 mittel, 3 schwer), Lösung, Lösungsweg, Hinweise zu falschen Antworten.
 * reserve = 1: Ersatz, falls du eine Aufgabe schon kennst.
 */

if (!function_exists('pt_table')) {
    /** Einfache Tabelle (erste Zeile = Kopf) */
    function pt_table(array $rows, string $caption = ''): string
    {
        $h = '<div class="pt-tablewrap"><table class="pt-table">' . ($caption !== '' ? '<caption>' . $caption . '</caption>' : '');
        foreach ($rows as $i => $r) {
            $tag = $i === 0 ? 'th' : 'td';
            $h .= '<tr>' . implode('', array_map(fn($c) => "<$tag>$c</$tag>", $r)) . '</tr>';
        }
        return $h . '</table></div>';
    }

    /** Liniendiagramm als SVG mit beschrifteten Punkten. $series = [[Name, [y...], Klasse]] */
    function pt_line(array $xLabels, array $series, float $yMin, float $yMax, string $yTitle, string $xTitle): string
    {
        $W = 340; $H = 230; $l = 44; $r = 12; $t = 16; $b = 44;
        $px = fn($i) => $l + $i * ($W - $l - $r) / max(1, count($xLabels) - 1);
        $py = fn($v) => $t + ($yMax - $v) / ($yMax - $yMin) * ($H - $t - $b);
        $s = "<svg class=\"pt-chart\" viewBox=\"0 0 $W $H\" role=\"img\">";
        for ($v = $yMin; $v <= $yMax + 0.001; $v += ($yMax - $yMin) / 5) {
            $y = round($py($v), 1);
            $s .= "<line x1=\"$l\" x2=\"" . ($W - $r) . "\" y1=\"$y\" y2=\"$y\" class=\"g\"/><text x=\"" . ($l - 6) . "\" y=\"" . ($y + 4) . "\" class=\"ya\">" . round($v) . '</text>';
        }
        foreach ($xLabels as $i => $x) $s .= '<text x="' . round($px($i), 1) . '" y="' . ($H - $b + 16) . "\" class=\"xa\">$x</text>";
        foreach ($series as [$name, $ys, $cls]) {
            $pts = implode(' ', array_map(fn($i) => round($px($i), 1) . ',' . round($py($ys[$i]), 1), array_keys($ys)));
            $s .= "<polyline points=\"$pts\" class=\"l $cls\"/>";
            foreach ($ys as $i => $v) {
                $x = round($px($i), 1); $y = round($py($v), 1);
                $s .= "<circle cx=\"$x\" cy=\"$y\" r=\"3.5\" class=\"p $cls\"/><text x=\"$x\" y=\"" . ($y - 8) . "\" class=\"v $cls\">$v</text>";
            }
        }
        $s .= '<text x="' . (($W + $l) / 2) . '" y="' . ($H - 6) . "\" class=\"xt\">$xTitle</text>";
        $s .= "<text x=\"12\" y=\"" . ($H / 2) . "\" class=\"yt\" transform=\"rotate(-90 12 " . ($H / 2) . ")\">$yTitle</text></svg>";
        $leg = implode('', array_map(fn($x) => "<span><i class=\"{$x[2]}\"></i>{$x[0]}</span>", $series));
        return $s . "<div class=\"pt-legend\">$leg</div>";
    }

    /** Gruppiertes Balkendiagramm als SVG mit Werten. $series = [[Name, [y...], Klasse]] */
    function pt_bars(array $xLabels, array $series, float $yMax, string $yTitle): string
    {
        $W = 340; $H = 230; $l = 40; $r = 8; $t = 18; $b = 34;
        $gw = ($W - $l - $r) / count($xLabels);
        $bw = min(26, ($gw - 14) / count($series));
        $py = fn($v) => $t + ($yMax - $v) / $yMax * ($H - $t - $b);
        $s = "<svg class=\"pt-chart\" viewBox=\"0 0 $W $H\" role=\"img\">";
        for ($v = 0; $v <= $yMax + 0.001; $v += $yMax / 4) {
            $y = round($py($v), 1);
            $s .= "<line x1=\"$l\" x2=\"" . ($W - $r) . "\" y1=\"$y\" y2=\"$y\" class=\"g\"/><text x=\"" . ($l - 6) . "\" y=\"" . ($y + 4) . "\" class=\"ya\">" . round($v) . '</text>';
        }
        foreach ($xLabels as $i => $x) {
            $gx = $l + $i * $gw + ($gw - $bw * count($series)) / 2;
            foreach ($series as $k => [$name, $ys, $cls]) {
                $x0 = round($gx + $k * $bw, 1); $y0 = round($py($ys[$i]), 1); $h = round($H - $b - $y0, 1);
                $s .= "<rect x=\"$x0\" y=\"$y0\" width=\"" . round($bw - 2, 1) . "\" height=\"$h\" rx=\"2\" class=\"b $cls\"/>";
                $s .= '<text x="' . round($x0 + ($bw - 2) / 2, 1) . '" y="' . ($y0 - 4) . "\" class=\"v\">{$ys[$i]}</text>";
            }
            $s .= '<text x="' . round($l + $i * $gw + $gw / 2, 1) . '" y="' . ($H - $b + 16) . "\" class=\"xa\">$x</text>";
        }
        $s .= "<text x=\"12\" y=\"" . ($H / 2) . "\" class=\"yt\" transform=\"rotate(-90 12 " . ($H / 2) . ")\">$yTitle</text></svg>";
        $leg = implode('', array_map(fn($x) => "<span><i class=\"{$x[2]}\"></i>{$x[0]}</span>", $series));
        return $s . "<div class=\"pt-legend\">$leg</div>";
    }
}

$I3 = fn(string $a, string $b, string $c) => "<ol class=\"pt-roman\"><li>$a</li><li>$b</li><li>$c</li></ol>";

return [
    // =====================================================================================
    // NATURWISSENSCHAFTLICHE KENNTNISSE (20 + 2 Reserve) – je ca. 90 Sekunden
    // =====================================================================================

    // ---------- Mathematik (4)
    ['code' => 'NW-M1', 'grp' => 'nw', 'subject' => 'mathe', 'topic' => 'Logarithmen und Potenzen', 'difficulty' => 1,
     'stem' => 'Welchen Wert hat lg(0,001 · 10<sup>5</sup>)? (lg = Logarithmus zur Basis 10)',
     'options' => ['2', '−2', '3', '−3', '5'], 'correct' => 'A',
     'solution' => 'Erst das Produkt ausrechnen: 0,001 = 10<sup>−3</sup>, also 10<sup>−3</sup> · 10<sup>5</sup> = 10<sup>2</sup> = 100. Dann lg(100) = 2, weil 10<sup>2</sup> = 100.',
     'wrong' => ['B' => 'Vorzeichenfehler: −3 + 5 ergibt +2, nicht −2.', 'C' => '3 wäre lg(1000).', 'D' => 'Das ist nur lg(0,001) – der Faktor 10⁵ fehlt.', 'E' => 'Das ist nur der Exponent von 10⁵.']],

    ['code' => 'NW-M2', 'grp' => 'nw', 'subject' => 'mathe', 'topic' => 'Ableitung (Produktregel)', 'difficulty' => 2,
     'stem' => 'Wie lautet die erste Ableitung von f(x) = x<sup>2</sup> · e<sup>x</sup>?',
     'options' => ['f′(x) = 2x · e<sup>x</sup>', 'f′(x) = x<sup>2</sup> · e<sup>x</sup>', 'f′(x) = (x<sup>2</sup> + 2x) · e<sup>x</sup>', 'f′(x) = 2x · e<sup>x</sup> + x<sup>2</sup>', 'f′(x) = (x<sup>2</sup> + 2) · e<sup>x</sup>'], 'correct' => 'C',
     'solution' => 'Produktregel: (u · v)′ = u′ · v + u · v′. Mit u = x² (u′ = 2x) und v = eˣ (v′ = eˣ): f′(x) = 2x · eˣ + x² · eˣ = (x² + 2x) · eˣ.',
     'wrong' => ['A' => 'Nur u′ · v – der zweite Summand u · v′ fehlt.', 'B' => 'Das ist nur u · v′.', 'D' => 'Beim zweiten Summanden fehlt der Faktor eˣ.', 'E' => '2 statt 2x: die Ableitung von x² ist 2x.']],

    ['code' => 'NW-M3', 'grp' => 'nw', 'subject' => 'mathe', 'topic' => 'Wahrscheinlichkeit (Gegenereignis)', 'difficulty' => 2,
     'stem' => 'Ein fairer Würfel wird zweimal geworfen. Wie groß ist die Wahrscheinlichkeit, mindestens eine Sechs zu würfeln?',
     'options' => ['1/6', '1/3', '25/36', '11/36', '5/18'], 'correct' => 'D',
     'solution' => 'Über das Gegenereignis „keine Sechs“: (5/6) · (5/6) = 25/36. Also P(mindestens eine Sechs) = 1 − 25/36 = 11/36.',
     'wrong' => ['A' => 'Das ist die Wahrscheinlichkeit für eine Sechs bei nur einem Wurf.', 'B' => '1/6 + 1/6 zählt den Fall „zwei Sechsen“ doppelt.', 'C' => 'Das ist das Gegenereignis (keine Sechs).', 'E' => '5/18 = 10/36: hier wurde der Fall „Doppelsechs“ vergessen.']],

    ['code' => 'NW-M4', 'grp' => 'nw', 'subject' => 'mathe', 'topic' => 'Exponentieller Zerfall (Halbwertszeit)', 'difficulty' => 3,
     'stem' => 'Ein Medikament hat eine Halbwertszeit von 6 Stunden. Etwa wie viel Prozent der Anfangsmenge sind nach 15 Stunden noch im Körper?',
     'options' => ['40 %', '31 %', '25 %', '18 %', '12,5 %'], 'correct' => 'D',
     'solution' => '15 h sind 2,5 Halbwertszeiten. Nach 2 Halbwertszeiten (12 h) sind 25 % übrig. Eine halbe weitere Halbwertszeit multipliziert mit (1/2)<sup>0,5</sup> ≈ 0,71: 25 % · 0,71 ≈ 17,7 %, also etwa 18 %.',
     'wrong' => ['C' => '25 % gilt nach 12 h, nicht nach 15 h.', 'E' => '12,5 % gilt erst nach 18 h (drei Halbwertszeiten).', 'B' => 'Linear halbiert (25 % + Hälfte bis 12,5 %) gedacht – Zerfall ist aber exponentiell, und selbst linear wären es 18,75 %.', 'A' => 'Viel zu hoch – das wäre etwa nach 8 h.']],

    // ---------- Physik (5)
    ['code' => 'NW-P1', 'grp' => 'nw', 'subject' => 'physik', 'topic' => 'SI-Einheiten', 'difficulty' => 1,
     'stem' => 'Wie lässt sich die Einheit Newton (N) in SI-Basiseinheiten ausdrücken?',
     'options' => ['kg · m / s', 'kg · m<sup>2</sup> / s<sup>2</sup>', 'kg · m / s<sup>2</sup>', 'kg / (m · s<sup>2</sup>)', 'J / s'], 'correct' => 'C',
     'solution' => 'F = m · a. Masse in kg, Beschleunigung in m/s². Also 1 N = 1 kg · m/s².',
     'wrong' => ['A' => 'kg · m/s ist die Einheit des Impulses.', 'B' => 'kg · m²/s² ist Joule (Energie).', 'D' => 'kg/(m · s²) ist Pascal (Druck).', 'E' => 'J/s ist Watt (Leistung).']],

    ['code' => 'NW-P2', 'grp' => 'nw', 'subject' => 'physik', 'topic' => 'Elektrizität: Parallelschaltung', 'difficulty' => 2,
     'stem' => 'Zwei Widerstände von 6 Ω und 3 Ω sind parallel an eine Spannung von 12 V angeschlossen. Wie groß ist der Gesamtstrom?',
     'options' => ['1,33 A', '2 A', '4 A', '6 A', '8 A'], 'correct' => 'D',
     'solution' => 'Parallel: 1/R = 1/6 + 1/3 = 1/6 + 2/6 = 3/6, also R = 2 Ω. I = U/R = 12 V / 2 Ω = 6 A. (Probe: 12/6 = 2 A und 12/3 = 4 A, zusammen 6 A.)',
     'wrong' => ['A' => 'Mit Reihenschaltung gerechnet: 12 V / 9 Ω.', 'B' => 'Nur der Strom durch den 6-Ω-Widerstand.', 'C' => 'Nur der Strom durch den 3-Ω-Widerstand.', 'E' => 'Rechenfehler beim Ersatzwiderstand (1,5 Ω).']],

    ['code' => 'NW-P3', 'grp' => 'nw', 'subject' => 'physik', 'topic' => 'Mechanik: freier Fall', 'difficulty' => 2,
     'stem' => 'Ein Körper fällt aus 20 m Höhe ohne Luftwiderstand aus der Ruhe. Mit welcher Geschwindigkeit trifft er auf? (g = 10 m/s²)',
     'options' => ['10 m/s', '14 m/s', '20 m/s', '40 m/s', '200 m/s'], 'correct' => 'C',
     'solution' => 'Energieerhaltung: m · g · h = ½ · m · v², also v = √(2 · g · h) = √(2 · 10 · 20) = √400 = 20 m/s.',
     'wrong' => ['B' => '√(g · h) = √200 ≈ 14 – der Faktor 2 fehlt.', 'D' => '2 · g · h ohne Wurzel wäre 400; 40 entsteht durch falsches Umformen.', 'E' => 'g · h = 200 ohne Wurzel.', 'A' => 'Das wäre aus 5 m Höhe.']],

    ['code' => 'NW-P4', 'grp' => 'nw', 'subject' => 'physik', 'topic' => 'Druck und Gasgesetz (Boyle-Mariotte)', 'difficulty' => 3,
     'stem' => 'Ein Taucher hat an der Wasseroberfläche (Luftdruck 1 bar) 6 Liter Luft in einem verschlossenen, flexiblen Beutel. Er taucht auf 30 m Tiefe. Wie groß ist das Volumen dort bei gleicher Temperatur? (Wasser erzeugt etwa 1 bar zusätzlichen Druck pro 10 m Tiefe.)',
     'options' => ['0,2 L', '1,5 L', '2 L', '3 L', '6 L'], 'correct' => 'B',
     'solution' => 'In 30 m Tiefe: 1 bar Luftdruck + 3 bar Wasserdruck = 4 bar. Bei konstanter Temperatur gilt p · V = konstant: 1 bar · 6 L = 4 bar · V, also V = 1,5 L.',
     'wrong' => ['C' => 'Nur den Wasserdruck (3 bar) genommen und den Luftdruck vergessen.', 'D' => 'Falsch: halbiert statt durch 4 geteilt.', 'E' => 'Das Volumen bleibt nicht gleich – der Beutel ist flexibel.', 'A' => '6 / 30 – die Tiefe in Metern ist kein Druck.']],

    ['code' => 'NW-P5', 'grp' => 'nw', 'subject' => 'physik', 'topic' => 'Wellen: Wellenlänge', 'difficulty' => 1,
     'stem' => 'Ein Ton hat die Frequenz 680 Hz. Die Schallgeschwindigkeit in Luft beträgt 340 m/s. Wie groß ist die Wellenlänge?',
     'options' => ['0,2 m', '0,5 m', '2 m', '5 m', '231 km'], 'correct' => 'B',
     'solution' => 'c = λ · f, also λ = c / f = 340 / 680 m = 0,5 m.',
     'wrong' => ['C' => 'Umgekehrt geteilt: f / c.', 'E' => 'Multipliziert statt geteilt (340 · 680 m).', 'A' => 'Rechenfehler.', 'D' => 'Kommafehler.']],

    // ---------- Chemie (5)
    ['code' => 'NW-C1', 'grp' => 'nw', 'subject' => 'chemie', 'topic' => 'Atombau: Isotope', 'difficulty' => 1,
     'stem' => 'Wie viele Protonen und Neutronen enthält ein Atomkern des Isotops <sup>14</sup>C (Ordnungszahl von Kohlenstoff: 6)?',
     'options' => ['14 Protonen, 6 Neutronen', '6 Protonen, 6 Neutronen', '8 Protonen, 6 Neutronen', '6 Protonen, 14 Neutronen', '6 Protonen, 8 Neutronen'], 'correct' => 'E',
     'solution' => 'Die Ordnungszahl (6) ist die Zahl der Protonen. Die Massenzahl (14) ist Protonen + Neutronen. Also 14 − 6 = 8 Neutronen.',
     'wrong' => ['A' => 'Massenzahl und Ordnungszahl vertauscht.', 'B' => 'Das wäre ¹²C.', 'C' => 'Protonen und Neutronen vertauscht.', 'D' => 'Die Massenzahl ist die Summe, nicht die Neutronenzahl.']],

    ['code' => 'NW-C2', 'grp' => 'nw', 'subject' => 'chemie', 'topic' => 'Säuren und Basen: pH-Wert', 'difficulty' => 1,
     'stem' => 'Welchen pH-Wert hat eine Salzsäure-Lösung (HCl) mit der Konzentration 0,001 mol/L? (HCl dissoziiert vollständig.)',
     'options' => ['11', '3', '2', '1', '0,001'], 'correct' => 'B',
     'solution' => 'Starke Säure: c(H₃O⁺) = 0,001 mol/L = 10⁻³ mol/L. pH = −lg(10⁻³) = 3.',
     'wrong' => ['A' => '11 wäre der pH einer 0,001-molaren starken Base (pOH = 3).', 'E' => 'Das ist die Konzentration, nicht der pH-Wert.', 'C' => 'Rechenfehler beim Logarithmus.', 'D' => 'Das wäre 0,1 mol/L.']],

    ['code' => 'NW-C3', 'grp' => 'nw', 'subject' => 'chemie', 'topic' => 'Redox: Oxidationszahlen', 'difficulty' => 2,
     'stem' => 'Welche Oxidationszahl hat Mangan (Mn) in Kaliumpermanganat (KMnO<sub>4</sub>)?',
     'options' => ['+2', '+4', '+5', '+6', '+7'], 'correct' => 'E',
     'solution' => 'K hat +1, jeder Sauerstoff −2 (4 · −2 = −8). Die Summe muss 0 sein: +1 + x − 8 = 0, also x = +7.',
     'wrong' => ['D' => '+6 hat Mn im Manganat (MnO₄²⁻), nicht im Permanganat.', 'B' => '+4 hat Mn in Braunstein (MnO₂).', 'A' => '+2 ist Mn²⁺, das Reduktionsprodukt im Sauren.', 'C' => 'Rechenfehler.']],

    ['code' => 'NW-C4', 'grp' => 'nw', 'subject' => 'chemie', 'topic' => 'Puffer (Henderson-Hasselbalch)', 'difficulty' => 3,
     'stem' => 'Ein Essigsäure/Acetat-Puffer enthält zehnmal so viel Acetat wie Essigsäure. Der pK<sub>S</sub>-Wert der Essigsäure ist 4,75. Welchen pH-Wert hat der Puffer?',
     'options' => ['3,75', '4,75', '5,75', '6,75', '7,00'], 'correct' => 'C',
     'solution' => 'pH = pKs + lg(c(Base) / c(Säure)) = 4,75 + lg(10) = 4,75 + 1 = 5,75.',
     'wrong' => ['A' => 'Verhältnis falsch herum (Säure/Base) eingesetzt.', 'B' => 'pH = pKs gilt nur bei gleichen Konzentrationen.', 'D' => 'lg(10) = 1, nicht 2.', 'E' => 'Ein Puffer ist nicht automatisch neutral.']],

    ['code' => 'NW-C5', 'grp' => 'nw', 'subject' => 'chemie', 'topic' => 'Bindungen: Dipole und Wasserstoffbrücken', 'difficulty' => 2,
     'stem' => 'Welche der folgenden Aussagen ist/sind richtig?' . $I3('Wasser (H₂O) ist ein Dipol-Molekül.', 'Methan (CH₄) ist ein Dipol-Molekül.', 'Zwischen Wassermolekülen bilden sich Wasserstoffbrückenbindungen.'),
     'options' => ['nur II', 'nur III', 'nur I und II', 'nur I und III', 'I, II und III'], 'correct' => 'D',
     'solution' => 'I richtig: Wasser ist gewinkelt, die O–H-Bindungen sind polar, die Ladungsschwerpunkte fallen nicht zusammen. II falsch: Methan ist tetraedrisch-symmetrisch, die Dipole heben sich auf (außerdem ist C–H kaum polar). III richtig: H an stark elektronegativem O bildet Wasserstoffbrücken zum freien Elektronenpaar eines anderen O.',
     'wrong' => ['C' => 'Methan ist trotz leicht polarer Bindungen kein Dipol – es ist symmetrisch.', 'E' => 'Aussage II ist falsch.', 'B' => 'Aussage I ist auch richtig.', 'A' => 'II ist falsch.']],

    // ---------- Biologie (6)
    ['code' => 'NW-B1', 'grp' => 'nw', 'subject' => 'bio', 'topic' => 'Zellatmung: Ort des Citratzyklus', 'difficulty' => 1,
     'stem' => 'Wo findet der Citratzyklus in einer menschlichen Zelle statt?',
     'options' => ['im Cytoplasma', 'in der Mitochondrienmatrix', 'an der inneren Mitochondrienmembran', 'im Zellkern', 'an den Ribosomen'], 'correct' => 'B',
     'solution' => 'Der Citratzyklus läuft in der Matrix der Mitochondrien ab. Die Glykolyse findet im Cytoplasma statt, die Atmungskette an der inneren Mitochondrienmembran.',
     'wrong' => ['A' => 'Im Cytoplasma läuft die Glykolyse.', 'C' => 'Dort sitzt die Atmungskette (oxidative Phosphorylierung).', 'D' => 'Im Kern liegt die DNA – keine Energiegewinnung.', 'E' => 'Ribosomen machen Proteinbiosynthese.']],

    ['code' => 'NW-B2', 'grp' => 'nw', 'subject' => 'bio', 'topic' => 'Genetik: autosomal-rezessiver Erbgang', 'difficulty' => 3,
     'stem' => 'Beide Eltern sind gesund, aber heterozygote Überträger einer autosomal-rezessiven Krankheit. Ihr Kind ist gesund. Wie groß ist die Wahrscheinlichkeit, dass dieses Kind ebenfalls Überträger ist?',
     'options' => ['1/4', '1/3', '1/2', '2/3', '3/4'], 'correct' => 'D',
     'solution' => 'Aa × Aa ergibt AA : Aa : aa = 1 : 2 : 1. Das Kind ist gesund, also fällt aa weg. Übrig bleiben 3 gleich wahrscheinliche Fälle (AA, Aa, aA), davon 2 Überträger: 2/3.',
     'wrong' => ['C' => '1/2 gilt für alle Kinder – die Information „gesund“ wurde nicht genutzt.', 'A' => '1/4 ist die Wahrscheinlichkeit für ein krankes Kind.', 'E' => '3/4 ist die Wahrscheinlichkeit für ein gesundes Kind.', 'B' => '1/3 ist die Wahrscheinlichkeit, dass das gesunde Kind homozygot gesund (AA) ist.']],

    ['code' => 'NW-B3', 'grp' => 'nw', 'subject' => 'bio', 'topic' => 'Meiose', 'difficulty' => 2,
     'stem' => 'Wie sieht der Chromosomensatz einer menschlichen Zelle direkt nach der ersten Reifeteilung (Meiose I) aus?',
     'options' => ['46 Chromosomen aus je 1 Chromatide', '46 Chromosomen aus je 2 Chromatiden', '23 Chromosomen aus je 2 Chromatiden', '23 Chromosomen aus je 1 Chromatide', '92 Chromosomen aus je 1 Chromatide'], 'correct' => 'C',
     'solution' => 'In Meiose I werden die homologen Chromosomen getrennt (nicht die Chromatiden). Jede Tochterzelle ist haploid (23 Chromosomen), jedes Chromosom besteht aber noch aus 2 Schwesterchromatiden. Erst Meiose II trennt die Chromatiden.',
     'wrong' => ['D' => 'Das ist der Zustand nach Meiose II.', 'B' => 'Das ist die Zelle vor der Meiose (nach der S-Phase).', 'A' => 'Das ist eine diploide Körperzelle in G1.', 'E' => 'Gibt es so nicht im normalen Zyklus.']],

    ['code' => 'NW-B4', 'grp' => 'nw', 'subject' => 'bio', 'topic' => 'Hormone: Blutzucker', 'difficulty' => 1,
     'stem' => 'Welches Hormon senkt den Blutzuckerspiegel?',
     'options' => ['Glukagon', 'Adrenalin', 'Cortisol', 'Insulin', 'Thyroxin'], 'correct' => 'D',
     'solution' => 'Insulin aus den B-Zellen der Bauchspeicheldrüse fördert die Aufnahme von Glukose in Muskel- und Fettzellen und die Speicherung als Glykogen – der Blutzucker sinkt. Glukagon, Adrenalin und Cortisol erhöhen ihn.',
     'wrong' => ['A' => 'Glukagon ist der Gegenspieler und erhöht den Blutzucker.', 'B' => 'Adrenalin erhöht den Blutzucker (Stress, Energiebereitstellung).', 'C' => 'Cortisol erhöht ihn (Gluconeogenese).', 'E' => 'Thyroxin steigert den Grundumsatz, senkt den Blutzucker nicht.']],

    ['code' => 'NW-B5', 'grp' => 'nw', 'subject' => 'bio', 'topic' => 'Nerven: Aktionspotenzial', 'difficulty' => 2,
     'stem' => 'Welche Aussage zum Aktionspotenzial einer Nervenzelle ist richtig?',
     'options' => ['Das Ruhepotenzial liegt bei etwa +70 mV.', 'Die Repolarisation entsteht vor allem durch Na⁺-Ausstrom.', 'Die Na⁺/K⁺-Pumpe transportiert pro Zyklus 3 K⁺ in die Zelle und 2 Na⁺ hinaus.', 'In der absoluten Refraktärzeit kann ein besonders starker Reiz ein neues Aktionspotenzial auslösen.', 'Die Depolarisation entsteht durch den Einstrom von Na⁺-Ionen.'], 'correct' => 'E',
     'solution' => 'Spannungsgesteuerte Na⁺-Kanäle öffnen sich, Na⁺ strömt ein und das Membranpotenzial wird positiv (Depolarisation). Die Repolarisation entsteht durch K⁺-Ausstrom.',
     'wrong' => ['A' => 'Das Ruhepotenzial ist negativ, etwa −70 mV.', 'B' => 'Repolarisation durch K⁺-Ausstrom, nicht Na⁺.', 'C' => 'Umgekehrt: 3 Na⁺ hinaus, 2 K⁺ hinein.', 'D' => 'In der absoluten Refraktärzeit ist kein neues Aktionspotenzial möglich – egal wie stark der Reiz.']],

    ['code' => 'NW-B6', 'grp' => 'nw', 'subject' => 'bio', 'topic' => 'Proteinbiosynthese: Transkription', 'difficulty' => 3,
     'stem' => 'Der codogene Strang (Matrizenstrang) eines DNA-Abschnitts lautet 3′-TAC GGA-5′. Welche mRNA entsteht bei der Transkription?',
     'options' => ['5′-AUG CCU-3′', '5′-UAC GGA-3′', '5′-ATG CCT-3′', '3′-AUG CCU-5′', '5′-UCC GUA-3′'], 'correct' => 'A',
     'solution' => 'Die mRNA ist komplementär und antiparallel zum codogenen Strang. Statt T steht in RNA U. T→A, A→U, C→G, G→C: 3′-TAC GGA-5′ ergibt 5′-AUG CCU-3′.',
     'wrong' => ['B' => 'Abgeschrieben statt komplementär gebildet.', 'C' => 'In RNA gibt es kein T, sondern U.', 'D' => 'Die Richtung stimmt nicht: die mRNA ist antiparallel, beginnt also mit 5′.', 'E' => 'Rückwärts gelesen und falsch gepaart.']],

    // ---------- Reserve NW
    ['code' => 'NW-B7', 'grp' => 'nw', 'subject' => 'bio', 'topic' => 'Genetik: AB0-Blutgruppen', 'difficulty' => 2, 'reserve' => 1,
     'stem' => 'Die Mutter hat Blutgruppe A (Genotyp A0), der Vater Blutgruppe B (Genotyp B0). Welche Blutgruppen sind bei ihren Kindern möglich?',
     'options' => ['nur AB', 'nur A und B', 'nur A, B und AB', 'A, B, AB und 0', 'nur 0'], 'correct' => 'D',
     'solution' => 'Kombinationen: A mit B ergibt AB, A mit 0 ergibt A, 0 mit B ergibt B, 0 mit 0 ergibt 0. Alle vier Blutgruppen sind möglich (je 1/4).',
     'wrong' => ['C' => 'Blutgruppe 0 ist möglich, weil beide Eltern das Allel 0 tragen.', 'A' => 'AB ist nur eine von vier Möglichkeiten.', 'B' => 'AB und 0 fehlen.', 'E' => '0 ist nur eine von vier Möglichkeiten.']],

    ['code' => 'NW-C6', 'grp' => 'nw', 'subject' => 'chemie', 'topic' => 'Elektronenkonfiguration: Edelgaskonfiguration', 'difficulty' => 1, 'reserve' => 1,
     'stem' => 'Welches Ion hat die gleiche Elektronenkonfiguration wie das Edelgas Neon (10 Elektronen)?',
     'options' => ['Cl⁻', 'K⁺', 'Na⁺', 'Ca²⁺', 'S²⁻'], 'correct' => 'C',
     'solution' => 'Natrium hat 11 Elektronen, Na⁺ also 10 – wie Neon. Cl⁻, K⁺, Ca²⁺ und S²⁻ haben je 18 Elektronen (wie Argon).',
     'wrong' => ['A' => '17 + 1 = 18 Elektronen (Argon).', 'B' => '19 − 1 = 18 (Argon).', 'D' => '20 − 2 = 18 (Argon).', 'E' => '16 + 2 = 18 (Argon).']],

    // =====================================================================================
    // MEDIZINISCH-NATURWISSENSCHAFTLICHES GRUNDVERSTÄNDNIS (6 + 1) – je ca. 150 Sekunden
    // =====================================================================================
    ['code' => 'MNG-1', 'grp' => 'mng', 'subject' => '', 'topic' => 'Kohlenmonoxid und Sauerstofftransport', 'difficulty' => 1,
     'stem' => '<p class="pt-text">Kohlenmonoxid (CO) bindet etwa 250-mal stärker an Hämoglobin als Sauerstoff. Das entstehende Carboxyhämoglobin kann keinen Sauerstoff mehr transportieren. Ein übliches Pulsoximeter misst die Sauerstoffsättigung über die Lichtabsorption bei zwei Wellenlängen. Carboxyhämoglobin absorbiert dabei ähnlich wie sauerstoffbeladenes Hämoglobin und wird deshalb vom Gerät als „gesättigt“ gezählt.</p>Welche Aussage lässt sich aus dem Text ableiten?',
     'options' => ['Bei einer CO-Vergiftung zeigt das Pulsoximeter typischerweise eine zu niedrige Sättigung an.', 'Ein normaler Messwert am Pulsoximeter schließt eine CO-Vergiftung nicht aus.', 'Kohlenmonoxid wird schwächer an Hämoglobin gebunden als Sauerstoff.', 'Carboxyhämoglobin kann Sauerstoff besser transportieren als normales Hämoglobin.', 'Das Pulsoximeter misst direkt den Sauerstoffgehalt der Luft.'], 'correct' => 'B',
     'solution' => 'Das Gerät zählt Carboxyhämoglobin als „gesättigt“. Der angezeigte Wert kann also normal sein, obwohl viel Hämoglobin durch CO blockiert ist und kaum Sauerstoff transportiert wird. Ein normaler Wert schließt eine Vergiftung deshalb nicht aus.',
     'wrong' => ['A' => 'Gegenteil: Der Wert ist eher zu hoch (falsch normal).', 'C' => 'Laut Text bindet CO 250-mal stärker.', 'D' => 'Carboxyhämoglobin transportiert gar keinen Sauerstoff.', 'E' => 'Es misst über Lichtabsorption im Blut, nicht die Luft.']],

    ['code' => 'MNG-2', 'grp' => 'mng', 'subject' => '', 'topic' => 'Niere: Clearance', 'difficulty' => 2,
     'stem' => '<p class="pt-text">Die Clearance einer Substanz gibt an, wie viel Blutplasma pro Minute vollständig von ihr befreit wird. Eine Substanz, die in den Nierenkörperchen frei filtriert und danach weder zurückgewonnen (resorbiert) noch zusätzlich ausgeschieden (sezerniert) wird, hat eine Clearance genau so groß wie die glomeruläre Filtrationsrate (GFR). Wird eine filtrierte Substanz teilweise resorbiert, ist ihre Clearance kleiner als die GFR; wird sie zusätzlich sezerniert, ist sie größer. Glukose wird beim Gesunden frei filtriert und anschließend vollständig resorbiert.</p>Welche Aussage(n) lässt/lassen sich ableiten?' . $I3('Die Glukose-Clearance eines Gesunden ist (nahezu) null.', 'Eine Substanz mit einer Clearance über der GFR muss sezerniert werden.', 'Eine Substanz mit einer Clearance genau gleich der GFR wird nicht filtriert.'),
     'options' => ['nur I', 'nur II', 'nur I und II', 'nur II und III', 'I, II und III'], 'correct' => 'C',
     'solution' => 'I: Glukose wird vollständig resorbiert, also bleibt im Urin nichts – Clearance ≈ 0. Richtig. II: Mehr als die GFR geht nur, wenn zusätzlich sezerniert wird. Richtig. III: Laut Text hat gerade eine frei filtrierte Substanz (ohne Resorption/Sekretion) eine Clearance gleich der GFR. Falsch.',
     'wrong' => ['A' => 'Aussage II ist auch ableitbar.', 'B' => 'Aussage I ist auch ableitbar.', 'D' => 'III widerspricht dem Text.', 'E' => 'III widerspricht dem Text.']],

    ['code' => 'MNG-3', 'grp' => 'mng', 'subject' => '', 'topic' => 'Enzymhemmung', 'difficulty' => 2,
     'stem' => '<p class="pt-text">Ein kompetitiver Hemmstoff bindet an das aktive Zentrum eines Enzyms und konkurriert dort mit dem Substrat. Bei sehr hoher Substratkonzentration wird der Hemmstoff verdrängt, sodass die maximale Reaktionsgeschwindigkeit wieder erreicht wird. Ein nicht-kompetitiver Hemmstoff bindet an einer anderen Stelle des Enzyms und verändert dessen Form. Er kann auch durch sehr viel Substrat nicht verdrängt werden; die maximale Reaktionsgeschwindigkeit sinkt.</p>In einem Versuch wird ein Enzym mit und ohne Hemmstoff X gemessen. Bei niedriger Substratkonzentration ist die Reaktion mit X deutlich langsamer. Bei sehr hoher Substratkonzentration ist die Geschwindigkeit mit und ohne X gleich. Was folgt daraus?',
     'options' => ['X ist ein nicht-kompetitiver Hemmstoff.', 'X ist ein kompetitiver Hemmstoff.', 'X bindet an einer anderen Stelle als dem aktiven Zentrum.', 'X senkt die maximale Reaktionsgeschwindigkeit.', 'X wirkt nur bei hoher Substratkonzentration.'], 'correct' => 'B',
     'solution' => 'Bei viel Substrat wird die gleiche Höchstgeschwindigkeit erreicht – der Hemmstoff wird also verdrängt. Das ist laut Text das Kennzeichen eines kompetitiven Hemmstoffs.',
     'wrong' => ['A' => 'Nicht-kompetitive Hemmung würde die Höchstgeschwindigkeit senken.', 'C' => 'Das beschreibt den nicht-kompetitiven Hemmstoff.', 'D' => 'Die Höchstgeschwindigkeit ist mit X gleich.', 'E' => 'Gegenteil: Er wirkt bei niedriger Substratkonzentration.']],

    ['code' => 'MNG-4', 'grp' => 'mng', 'subject' => '', 'topic' => 'X-chromosomal-rezessive Vererbung', 'difficulty' => 3,
     'stem' => '<p class="pt-text">Die Rot-Grün-Sehschwäche wird X-chromosomal-rezessiv vererbt. Männer haben ein X- und ein Y-Chromosom; ein einziges betroffenes X-Allel führt bei ihnen zur Sehschwäche. Frauen haben zwei X-Chromosomen; sie zeigen das Merkmal nur, wenn beide X-Chromosomen das Allel tragen. Frauen mit einem betroffenen X-Chromosom heißen Konduktorinnen. Söhne erhalten ihr X-Chromosom immer von der Mutter, Töchter je ein X von Mutter und Vater.</p>Welche Aussage(n) ist/sind richtig?' . $I3('Ein betroffener Vater gibt das Merkmal nie an seine Söhne weiter.', 'Alle Töchter eines betroffenen Vaters sind mindestens Konduktorinnen.', 'Bei einer Konduktorin und einem nicht betroffenen Mann ist die Wahrscheinlichkeit 50 %, dass ein Kind (Geschlecht unbekannt) die Sehschwäche hat.'),
     'options' => ['nur I', 'nur III', 'nur I und II', 'nur I und III', 'I, II und III'], 'correct' => 'C',
     'solution' => 'I: Söhne bekommen vom Vater das Y-Chromosom – richtig. II: Jede Tochter bekommt das (betroffene) X des Vaters – richtig. III: Nur Söhne können betroffen sein, und zwar mit 50 %. Söhne sind die Hälfte der Kinder, also 50 % · 50 % = 25 %. Falsch.',
     'wrong' => ['E' => 'III ist falsch: 25 %, nicht 50 %.', 'D' => 'II ist richtig, III falsch.', 'A' => 'II ist auch richtig.', 'B' => 'III ist falsch.']],

    ['code' => 'MNG-5', 'grp' => 'mng', 'subject' => '', 'topic' => 'Kreislauf: Barorezeptorreflex', 'difficulty' => 2,
     'stem' => '<p class="pt-text">Barorezeptoren in der Wand der Hauptschlagader und der Halsschlagadern messen die Dehnung der Gefäßwand. Steigt der Blutdruck, werden sie stärker gedehnt und senden mehr Signale an das Kreislaufzentrum im Hirnstamm. Daraufhin wird der Sympathikus gehemmt und der Parasympathikus aktiviert: Die Herzfrequenz sinkt und die Blutgefäße erweitern sich. Sinkt der Blutdruck, laufen die Vorgänge umgekehrt ab.</p>Beim schnellen Aufstehen aus dem Liegen sackt Blut in die Beine, und der Blutdruck im Oberkörper sinkt kurzzeitig. Welche Reaktion ist nach dem Text zu erwarten?',
     'options' => ['Die Barorezeptoren senden mehr Signale; die Herzfrequenz sinkt.', 'Die Barorezeptoren senden weniger Signale; der Parasympathikus wird aktiviert.', 'Die Barorezeptoren senden weniger Signale; die Herzfrequenz steigt und die Gefäße verengen sich.', 'Die Barorezeptoren senden mehr Signale; die Gefäße verengen sich.', 'Die Barorezeptoren reagieren nicht, weil sich der Druck nur in den Beinen ändert.'], 'correct' => 'C',
     'solution' => 'Weniger Druck heißt weniger Dehnung, also weniger Signale. „Umgekehrt“ bedeutet: Sympathikus wird aktiviert, Parasympathikus gehemmt – Herzfrequenz steigt, Gefäße verengen sich, der Blutdruck wird stabilisiert.',
     'wrong' => ['A' => 'Das ist die Reaktion auf steigenden Druck.', 'B' => 'Bei sinkendem Druck wird der Sympathikus aktiviert, nicht der Parasympathikus.', 'D' => 'Weniger Dehnung bedeutet weniger Signale.', 'E' => 'Laut Aufgabe sinkt der Druck im Oberkörper, wo die Rezeptoren sitzen.']],

    ['code' => 'MNG-6', 'grp' => 'mng', 'subject' => '', 'topic' => 'Pharmakologie: First-Pass-Effekt', 'difficulty' => 3,
     'stem' => '<p class="pt-text">Ein geschlucktes Medikament wird im Darm aufgenommen und gelangt über die Pfortader zuerst in die Leber. Dort kann ein Teil abgebaut werden, bevor das Medikament den übrigen Körperkreislauf erreicht (First-Pass-Effekt). Die Bioverfügbarkeit ist der Anteil der Dosis, der unverändert im Körperkreislauf ankommt. Wird ein Medikament unter die Zunge gelegt (sublingual), gelangt es über Venen der Mundschleimhaut direkt in den Körperkreislauf und umgeht die Pfortader. Bei einer eingeschränkten Leberfunktion ist der Abbau in der Leber vermindert.</p>Ein Medikament wird nach dem Schlucken zu 90 % aus dem Darm aufgenommen. Bei der ersten Leberpassage werden davon 70 % abgebaut. Welche Aussage(n) ist/sind richtig?' . $I3('Die orale Bioverfügbarkeit beträgt 27 %.', 'Bei sublingualer Gabe wäre die Bioverfügbarkeit höher, sofern das Medikament dort gut aufgenommen wird.', 'Bei eingeschränkter Leberfunktion wäre die orale Bioverfügbarkeit niedriger.'),
     'options' => ['nur I', 'nur I und II', 'nur I und III', 'nur II und III', 'I, II und III'], 'correct' => 'B',
     'solution' => 'I: 90 % kommen in der Leber an, 30 % davon passieren sie: 0,9 · 0,3 = 0,27 = 27 %. Richtig. II: Sublingual wird die Leber umgangen, also fällt der First-Pass-Abbau weg – höher. Richtig. III: Weniger Abbau in der Leber bedeutet, dass mehr ankommt – die Bioverfügbarkeit wäre höher, nicht niedriger. Falsch.',
     'wrong' => ['C' => 'III ist falsch: schwächere Leber baut weniger ab.', 'E' => 'III ist falsch.', 'A' => 'II ist auch richtig.', 'D' => 'I ist richtig, III falsch.']],

    ['code' => 'MNG-7', 'grp' => 'mng', 'subject' => '', 'topic' => 'Osmose: Erythrozyten', 'difficulty' => 2, 'reserve' => 1,
     'stem' => '<p class="pt-text">Wasser strömt durch eine Zellmembran immer zur Seite mit der höheren Konzentration gelöster Teilchen (Osmose). Eine Kochsalzlösung mit 0,9 % NaCl hat etwa die gleiche Teilchenkonzentration wie das Innere roter Blutkörperchen (isoton). Lösungen mit niedrigerer Konzentration heißen hypoton, mit höherer hyperton. Nehmen rote Blutkörperchen zu viel Wasser auf, können sie platzen (Hämolyse).</p>Rote Blutkörperchen werden in eine Lösung mit 0,3 % NaCl gegeben. Was ist zu erwarten?',
     'options' => ['Sie schrumpfen, weil Wasser ausströmt.', 'Sie verändern sich nicht, weil die Lösung isoton ist.', 'Sie nehmen Wasser auf, schwellen an und können platzen.', 'Sie geben NaCl ab, bis die Konzentrationen gleich sind.', 'Sie schrumpfen zuerst und platzen dann.'], 'correct' => 'C',
     'solution' => '0,3 % ist weniger als 0,9 %, also hypoton. Innen ist die Teilchenkonzentration höher, also strömt Wasser in die Zellen. Sie schwellen an und können platzen (Hämolyse).',
     'wrong' => ['A' => 'Schrumpfen passiert in hypertoner Lösung.', 'B' => 'Isoton wären 0,9 %.', 'D' => 'Der Text beschreibt Wasserbewegung, nicht Salzabgabe.', 'E' => 'Es gibt keinen Grund zu schrumpfen.']],

    // =====================================================================================
    // QUANTITATIVE UND FORMALE PROBLEME (6 + 1) – je ca. 150 Sekunden
    // =====================================================================================
    ['code' => 'QFP-1', 'grp' => 'qfp', 'subject' => '', 'topic' => 'Infusion: Tropfgeschwindigkeit', 'difficulty' => 1,
     'stem' => 'Ein Patient soll 1000 mL Infusionslösung in 8 Stunden erhalten. Das Infusionsbesteck liefert 20 Tropfen pro mL. Wie viele Tropfen pro Minute müssen etwa eingestellt werden?',
     'options' => ['21', '33', '42', '50', '125'], 'correct' => 'C',
     'solution' => '1000 mL · 20 Tropfen/mL = 20 000 Tropfen. 8 h = 480 min. 20 000 / 480 ≈ 41,7, also etwa 42 Tropfen pro Minute.',
     'wrong' => ['E' => '1000 / 8 = 125 mL pro Stunde, nicht Tropfen pro Minute.', 'A' => 'Mit 10 Tropfen/mL gerechnet.', 'B' => 'Mit 10 Stunden gerechnet.', 'D' => 'Mit 400 Minuten gerechnet.']],

    ['code' => 'QFP-2', 'grp' => 'qfp', 'subject' => '', 'topic' => 'Body-Mass-Index', 'difficulty' => 2,
     'stem' => 'Der Body-Mass-Index ist BMI = Körpermasse (kg) / Körpergröße² (m²). Ein 1,80 m großer Mann hat einen BMI von 25. Auf welches Gewicht muss er etwa abnehmen, um einen BMI von 22 zu erreichen?',
     'options' => ['etwa 64 kg', 'etwa 68 kg', 'etwa 71 kg', 'etwa 74 kg', 'etwa 77 kg'], 'correct' => 'C',
     'solution' => '1,80² = 3,24. Zielgewicht = 22 · 3,24 = 71,28 kg, also etwa 71 kg. (Aktuell wiegt er 25 · 3,24 = 81 kg.)',
     'wrong' => ['E' => 'Mit 1,80 statt 1,80² gerechnet oder grob geschätzt.', 'D' => 'Rechenfehler bei 22 · 3,24.', 'A' => 'Zu stark abgezogen.', 'B' => 'Rechenfehler.']],

    ['code' => 'QFP-3', 'grp' => 'qfp', 'subject' => '', 'topic' => 'Verdünnung (c₁ · V₁ = c₂ · V₂)', 'difficulty' => 1,
     'stem' => 'Eine Stammlösung enthält 5 mg Wirkstoff pro mL. Benötigt werden 200 mL einer Lösung mit 0,25 mg/mL. Wie viel Stammlösung muss man dafür einsetzen?',
     'options' => ['0,5 mL', '1 mL', '2 mL', '4 mL', '10 mL'], 'correct' => 'E',
     'solution' => 'Benötigte Wirkstoffmenge: 200 mL · 0,25 mg/mL = 50 mg. Stammlösung: 50 mg / (5 mg/mL) = 10 mL (und mit 190 mL Lösungsmittel auffüllen).',
     'wrong' => ['A' => 'Mit dem Kehrwert gerechnet.', 'D' => '200 / 50 – Wirkstoffmenge und Volumen verwechselt.', 'B' => 'Kommafehler.', 'C' => 'Kommafehler.']],

    ['code' => 'QFP-4', 'grp' => 'qfp', 'subject' => '', 'topic' => 'Formel einsetzen: Kreatinin-Clearance', 'difficulty' => 3,
     'stem' => 'Die Nierenfunktion kann geschätzt werden mit:<p class="pt-formula">Clearance (mL/min) = (140 − Alter) · Gewicht (kg) / (72 · Kreatinin (mg/dL))</p>Bei Frauen wird das Ergebnis zusätzlich mit 0,85 multipliziert. Wie groß ist die geschätzte Clearance bei einer 70-jährigen Frau mit 60 kg und einem Kreatinin von 1,0 mg/dL?',
     'options' => ['etwa 42 mL/min', 'etwa 50 mL/min', 'etwa 58 mL/min', 'etwa 70 mL/min', 'etwa 85 mL/min'], 'correct' => 'B',
     'solution' => '(140 − 70) · 60 = 70 · 60 = 4200. 4200 / 72 ≈ 58,3. Mal 0,85 ≈ 49,6, also etwa 50 mL/min.',
     'wrong' => ['C' => 'Der Frauen-Faktor 0,85 wurde vergessen.', 'A' => 'Zweimal mit 0,85 multipliziert.', 'D' => '140 − 70 = 70 ist nur ein Zwischenschritt.', 'E' => 'Durch 0,85 geteilt statt multipliziert.']],

    ['code' => 'QFP-5', 'grp' => 'qfp', 'subject' => '', 'topic' => 'Dosierung nach Körperoberfläche', 'difficulty' => 2,
     'stem' => 'Ein Medikament wird mit 75 mg pro m² Körperoberfläche dosiert. Der Patient hat eine Körperoberfläche von 1,8 m². Das Medikament liegt als Lösung mit 20 mg in 2 mL vor. Wie viele mL müssen aufgezogen werden?',
     'options' => ['1,35 mL', '6,75 mL', '11,5 mL', '13,5 mL', '27 mL'], 'correct' => 'D',
     'solution' => 'Dosis: 75 mg/m² · 1,8 m² = 135 mg. Konzentration: 20 mg / 2 mL = 10 mg/mL. Volumen: 135 mg / 10 mg/mL = 13,5 mL.',
     'wrong' => ['B' => 'Mit 20 mg/mL statt 10 mg/mL gerechnet.', 'E' => 'Mit 5 mg/mL gerechnet.', 'A' => 'Kommafehler (100 mg/mL).', 'C' => 'Rechenfehler bei 75 · 1,8.']],

    ['code' => 'QFP-6', 'grp' => 'qfp', 'subject' => '', 'topic' => 'Proportionalität: Hagen-Poiseuille', 'difficulty' => 3,
     'stem' => 'Bei gleicher Druckdifferenz ist der Volumenstrom durch ein Blutgefäß proportional zur vierten Potenz des Radius (V̇ ~ r<sup>4</sup>). Der Radius eines Gefäßes nimmt durch eine Ablagerung um 50 % ab. Wie ändert sich der Volumenstrom?',
     'options' => ['Er sinkt auf 1/2.', 'Er sinkt auf 1/4.', 'Er sinkt auf 1/8.', 'Er sinkt auf 1/16.', 'Er sinkt auf 1/32.'], 'correct' => 'D',
     'solution' => 'Neuer Radius = 0,5 · r. Volumenstrom ~ (0,5)<sup>4</sup> = 0,0625 = 1/16 des ursprünglichen Wertes.',
     'wrong' => ['A' => 'Linear gedacht – der Radius geht aber mit der vierten Potenz ein.', 'B' => 'Quadratisch gerechnet (Fläche).', 'C' => 'Hoch 3 gerechnet.', 'E' => 'Hoch 5 gerechnet.']],

    ['code' => 'QFP-7', 'grp' => 'qfp', 'subject' => '', 'topic' => 'Herzzeitvolumen', 'difficulty' => 2, 'reserve' => 1,
     'stem' => 'Das Herzzeitvolumen ist Schlagvolumen · Herzfrequenz. Wie groß ist es bei einem Schlagvolumen von 70 mL und einer Herzfrequenz von 72 Schlägen pro Minute?',
     'options' => ['0,50 L/min', '3,6 L/min', '5,04 L/min', '7,2 L/min', '50,4 L/min'], 'correct' => 'C',
     'solution' => '70 mL · 72/min = 5040 mL/min = 5,04 L/min.',
     'wrong' => ['E' => 'Kommafehler beim Umrechnen von mL in L.', 'A' => 'Kommafehler.', 'B' => 'Rechenfehler.', 'D' => 'Nur die Herzfrequenz umgerechnet.']],

    // =====================================================================================
    // DIAGRAMME UND TABELLEN (6 + 1) – je ca. 150 Sekunden
    // =====================================================================================
    ['code' => 'DT-1', 'grp' => 'dt', 'subject' => '', 'topic' => 'Tabelle: Impfquote und Fallzahlen', 'difficulty' => 1,
     'stem' => pt_table([['Region', 'Impfquote (%)', 'Fälle pro 100 000'], ['Nord', '92', '12'], ['Ost', '78', '35'], ['Süd', '85', '20'], ['West', '70', '48'], ['Mitte', '88', '15']], 'Impfquote und Fallzahlen einer Infektion in fünf Regionen')
        . 'Welche Aussage lässt sich aus der Tabelle ableiten?',
     'options' => ['Die Region mit der höchsten Impfquote hat die wenigsten Fälle.', 'West hat doppelt so viele Fälle wie Ost.', 'Süd hat mehr Fälle als Ost.', 'Mitte hat die zweitniedrigste Impfquote.', 'In allen Regionen liegt die Impfquote über 75 %.'], 'correct' => 'A',
     'solution' => 'Höchste Impfquote: Nord (92 %). Nord hat mit 12 auch die wenigsten Fälle. Richtig.',
     'wrong' => ['B' => '48 ist nicht das Doppelte von 35 (das wären 70).', 'C' => '20 ist weniger als 35.', 'D' => 'Mitte hat mit 88 % die zweithöchste Quote.', 'E' => 'West liegt bei 70 %.']],

    ['code' => 'DT-2', 'grp' => 'dt', 'subject' => '', 'topic' => 'Liniendiagramm: Glukosetoleranztest', 'difficulty' => 2,
     'stem' => '<p class="pt-cap">Blutzucker (mg/dl) nach Trinken einer Zuckerlösung zum Zeitpunkt 0</p>'
        . pt_line(['0', '30', '60', '90', '120'], [['gesund', [90, 140, 120, 100, 90], 's1'], ['Diabetes', [130, 210, 240, 225, 200], 's2']], 50, 300, 'mg/dl', 'Minuten')
        . 'Welche Aussage lässt sich aus dem Diagramm ableiten?',
     'options' => ['In beiden Gruppen wird der Höchstwert nach 30 Minuten erreicht.', 'Nach 120 Minuten ist der Wert der Diabetes-Gruppe mehr als doppelt so hoch wie der der gesunden Gruppe.', 'Von 0 auf 30 Minuten steigt der Wert bei Gesunden stärker als bei Diabetes.', 'Die gesunde Gruppe erreicht nach 90 Minuten wieder ihren Ausgangswert.', 'Zwischen 60 und 120 Minuten fällt der Wert der Diabetes-Gruppe um mehr als 50 mg/dl.'], 'correct' => 'B',
     'solution' => 'Nach 120 Minuten: 200 (Diabetes) gegenüber 90 (gesund). Das Doppelte von 90 ist 180, und 200 > 180. Richtig.',
     'wrong' => ['A' => 'Die Diabetes-Gruppe hat ihr Maximum (240) erst nach 60 Minuten.', 'C' => 'Gesund +50, Diabetes +80.', 'D' => 'Nach 90 Minuten 100, Ausgangswert 90 – erst nach 120 Minuten erreicht.', 'E' => '240 → 200 sind nur 40 mg/dl.']],

    ['code' => 'DT-3', 'grp' => 'dt', 'subject' => '', 'topic' => 'Tabelle: Arzneimitteleigenschaften', 'difficulty' => 2,
     'stem' => pt_table([['Wirkstoff', 'Halbwertszeit (h)', 'Eiweißbindung (%)', 'Tagesdosis (mg)'], ['Amolin', '4', '95', '400'], ['Bepril', '12', '30', '10'], ['Cexan', '24', '60', '50'], ['Dezol', '2', '90', '1200'], ['Etin', '8', '10', '300']], 'Eigenschaften von fünf Wirkstoffen')
        . 'Welche Aussage trifft zu?',
     'options' => ['Der Wirkstoff mit der längsten Halbwertszeit hat die kleinste Tagesdosis.', 'Alle Wirkstoffe mit einer Eiweißbindung über 80 % haben eine Halbwertszeit unter 5 Stunden.', 'Die Tagesdosis von Dezol ist sechsmal so hoch wie die von Etin.', 'Je höher die Eiweißbindung, desto länger die Halbwertszeit.', 'Zwei Wirkstoffe haben eine Eiweißbindung unter 30 %.'], 'correct' => 'B',
     'solution' => 'Über 80 % Eiweißbindung: Amolin (95 %, 4 h) und Dezol (90 %, 2 h). Beide unter 5 h. Richtig.',
     'wrong' => ['A' => 'Längste Halbwertszeit hat Cexan (50 mg), die kleinste Dosis aber Bepril (10 mg).', 'C' => '1200 / 300 = 4, nicht 6.', 'D' => 'Amolin hat die höchste Bindung, aber nur 4 h.', 'E' => 'Nur Etin liegt unter 30 % (Bepril genau 30 %).']],

    ['code' => 'DT-4', 'grp' => 'dt', 'subject' => '', 'topic' => 'Balkendiagramm: Raucheranteil', 'difficulty' => 3,
     'stem' => '<p class="pt-cap">Anteil der Rauchenden (%) nach Altersgruppe und Geschlecht</p>'
        . pt_bars(['18–29', '30–44', '45–64', '65+'], [['Männer', [30, 34, 28, 14], 's1'], ['Frauen', [24, 26, 22, 10], 's2']], 40, '%')
        . 'Welche Aussage(n) ist/sind richtig?' . $I3('In jeder Altersgruppe rauchen anteilig mehr Männer als Frauen.', 'Der Unterschied zwischen Männern und Frauen ist in der Gruppe 30–44 am größten.', 'Bei Frauen sinkt der Anteil mit jeder höheren Altersgruppe.'),
     'options' => ['nur I', 'nur I und II', 'nur I und III', 'nur II und III', 'I, II und III'], 'correct' => 'B',
     'solution' => 'I: 30>24, 34>26, 28>22, 14>10 – richtig. II: Unterschiede 6, 8, 6, 4 – bei 30–44 am größten, richtig. III: Von 18–29 (24) zu 30–44 (26) steigt der Anteil – falsch.',
     'wrong' => ['A' => 'II ist auch richtig.', 'C' => 'III ist falsch (24 → 26).', 'D' => 'III ist falsch.', 'E' => 'III ist falsch.']],

    ['code' => 'DT-5', 'grp' => 'dt', 'subject' => '', 'topic' => 'Tabelle: Laborwerte im Verlauf', 'difficulty' => 2,
     'stem' => pt_table([['Wert', 'Normbereich', 'Tag 1', 'Tag 2', 'Tag 3'], ['Hämoglobin (g/dl)', '13,5–17,5', '12,8', '13,1', '13,9'], ['Leukozyten (/nl)', '4–10', '14,2', '11,8', '9,6'], ['CRP (mg/l)', 'unter 5', '48', '30', '12'], ['Kalium (mmol/l)', '3,5–5,0', '3,9', '4,2', '4,4'], ['Natrium (mmol/l)', '135–145', '132', '134', '133']], 'Laborwerte eines Patienten an drei Tagen')
        . 'Welche Werte liegen an allen drei Tagen außerhalb des Normbereichs?',
     'options' => ['nur CRP', 'nur Natrium', 'CRP und Natrium', 'Leukozyten und CRP', 'Hämoglobin, CRP und Natrium'], 'correct' => 'C',
     'solution' => 'CRP: 48, 30, 12 – alle über 5. Natrium: 132, 134, 133 – alle unter 135. Leukozyten sind an Tag 3 normal (9,6), Hämoglobin an Tag 3 normal (13,9).',
     'wrong' => ['A' => 'Natrium fehlt.', 'B' => 'CRP fehlt.', 'D' => 'Leukozyten an Tag 3 normal.', 'E' => 'Hämoglobin an Tag 3 normal.']],

    ['code' => 'DT-6', 'grp' => 'dt', 'subject' => '', 'topic' => 'Studie: absolute und relative Risikoreduktion', 'difficulty' => 3,
     'stem' => pt_table([['Gruppe', 'Personen', 'Herzinfarkte in 5 Jahren'], ['Medikament', '2000', '40'], ['Placebo', '2000', '60']], 'Ergebnis einer Studie')
        . '<p class="pt-text">Absolute Risikoreduktion = Risiko unter Placebo − Risiko unter Medikament. Relative Risikoreduktion = absolute Risikoreduktion / Risiko unter Placebo. Number Needed to Treat (NNT) = 1 / absolute Risikoreduktion.</p>Welche Aussage ist richtig?',
     'options' => ['Die absolute Risikoreduktion beträgt 33 %.', 'Die NNT beträgt 100.', 'Die relative Risikoreduktion beträgt 1 %.', 'Das Risiko unter Placebo beträgt 6 %.', 'Das Medikament verhindert die Hälfte aller Herzinfarkte.'], 'correct' => 'B',
     'solution' => 'Risiko Placebo: 60/2000 = 3 %. Risiko Medikament: 40/2000 = 2 %. Absolute Reduktion: 1 % = 0,01. NNT = 1 / 0,01 = 100. (Relative Reduktion: 1 % / 3 % ≈ 33 %.)',
     'wrong' => ['A' => '33 % ist die relative, nicht die absolute Reduktion.', 'C' => '1 % ist die absolute Reduktion.', 'D' => '60/2000 = 3 %, nicht 6 %.', 'E' => 'Es werden ein Drittel (relativ), nicht die Hälfte verhindert.']],

    ['code' => 'DT-7', 'grp' => 'dt', 'subject' => '', 'topic' => 'Tabelle: Schweißverlust beim Sport', 'difficulty' => 2, 'reserve' => 1,
     'stem' => pt_table([['Aktivität', 'Schweißverlust (L pro Stunde)'], ['Gehen', '0,4'], ['Radfahren', '0,8'], ['Laufen', '1,2'], ['Fußball', '1,0'], ['Yoga', '0,3']], 'Durchschnittlicher Schweißverlust')
        . 'Bei welcher Kombination ist der gesamte Schweißverlust am größten?',
     'options' => ['2 Stunden Gehen', '1 Stunde Laufen', '1,5 Stunden Fußball', '1,5 Stunden Radfahren', '3 Stunden Yoga'], 'correct' => 'C',
     'solution' => 'Gehen 2 · 0,4 = 0,8 L; Laufen 1,2 L; Fußball 1,5 · 1,0 = 1,5 L; Radfahren 1,5 · 0,8 = 1,2 L; Yoga 3 · 0,3 = 0,9 L. Am meisten: Fußball.',
     'wrong' => ['B' => 'Höchster Wert pro Stunde, aber nur 1 Stunde (1,2 L).', 'D' => '1,2 L.', 'E' => '0,9 L.', 'A' => '0,8 L.']],

    // =====================================================================================
    // ARITHMETISCHES PROBLEMLÖSEN (10 + 1) – je ca. 90 Sekunden, ohne Taschenrechner
    // =====================================================================================
    ['code' => 'APS-1', 'grp' => 'aps', 'subject' => '', 'topic' => 'Dosierung und Tablettenbedarf', 'difficulty' => 1,
     'stem' => 'Ein Patient nimmt 14 Tage lang dreimal täglich 250 mg eines Medikaments. Die Tabletten enthalten 500 mg und dürfen halbiert werden. Wie viele Tabletten werden insgesamt benötigt?',
     'options' => ['14', '21', '28', '42', '84'], 'correct' => 'B',
     'solution' => 'Pro Tag 3 · 250 mg = 750 mg = 1,5 Tabletten. In 14 Tagen: 14 · 1,5 = 21 Tabletten.',
     'wrong' => ['D' => 'Eine Tablette pro Einnahme gerechnet (keine Halbierung).', 'A' => 'Eine Tablette pro Tag.', 'C' => 'Zwei Tabletten pro Tag.', 'E' => 'Rechenfehler.']],

    ['code' => 'APS-2', 'grp' => 'aps', 'subject' => '', 'topic' => 'Prozentrechnung: Erhöhung und Senkung', 'difficulty' => 1,
     'stem' => 'Ein Preis von 80 € wird zuerst um 25 % erhöht und danach um 20 % gesenkt. Wie hoch ist der Endpreis?',
     'options' => ['76 €', '78 €', '80 €', '84 €', '85 €'], 'correct' => 'C',
     'solution' => '80 € · 1,25 = 100 €. 100 € · 0,80 = 80 €. (Faktor 1,25 · 0,8 = 1.)',
     'wrong' => ['E' => '+25 % − 20 % = +5 % gerechnet – Prozente darf man nicht einfach addieren.', 'D' => 'Auf den falschen Grundwert bezogen.', 'A' => 'Rechenfehler.', 'B' => 'Rechenfehler.']],

    ['code' => 'APS-3', 'grp' => 'aps', 'subject' => '', 'topic' => 'Geschwindigkeit und Zeit', 'difficulty' => 2,
     'stem' => 'Eine Läuferin schafft 10 km in 50 Minuten. Wie lange braucht sie bei gleichem Tempo für einen Halbmarathon (21,1 km)?',
     'options' => ['1 h 30 min', '1 h 38 min', '1 h 42 min', '1 h 45 min 30 s', '1 h 52 min'], 'correct' => 'D',
     'solution' => 'Tempo: 50 min / 10 km = 5 min pro km. 21,1 km · 5 min = 105,5 min = 1 h 45 min 30 s.',
     'wrong' => ['A' => '90 min – zu schnell.', 'C' => '102 min: mit 21,1 · 5 falsch gerechnet.', 'B' => 'Rechenfehler.', 'E' => 'Rechenfehler.']],

    ['code' => 'APS-4', 'grp' => 'aps', 'subject' => '', 'topic' => 'Mischungsrechnung', 'difficulty' => 2,
     'stem' => '300 mL einer 10%igen Lösung werden mit 200 mL einer 25%igen Lösung desselben Stoffes gemischt. Welchen Gehalt hat die Mischung?',
     'options' => ['12,5 %', '16 %', '17,5 %', '20 %', '35 %'], 'correct' => 'B',
     'solution' => 'Stoffmenge: 300 · 0,10 = 30 und 200 · 0,25 = 50, zusammen 80 (mL-Anteile). Gesamtvolumen 500 mL. 80 / 500 = 0,16 = 16 %.',
     'wrong' => ['C' => 'Einfacher Mittelwert (10 + 25) / 2 – die Mengen sind aber verschieden.', 'E' => '10 + 25 addiert.', 'A' => 'Rechenfehler.', 'D' => 'Rechenfehler.']],

    ['code' => 'APS-5', 'grp' => 'aps', 'subject' => '', 'topic' => 'Antiproportionalität', 'difficulty' => 2,
     'stem' => 'Drei Pflegekräfte brauchen für eine Aufgabe 4 Stunden. Wie lange brauchen zwei gleich schnelle Pflegekräfte für dieselbe Aufgabe?',
     'options' => ['2 h 40 min', '3 h', '4 h 30 min', '5 h', '6 h'], 'correct' => 'E',
     'solution' => 'Gesamtarbeit: 3 · 4 = 12 Personenstunden. Mit 2 Personen: 12 / 2 = 6 Stunden.',
     'wrong' => ['A' => 'Proportional statt antiproportional gerechnet (4 · 2/3).', 'D' => 'Eine Stunde mehr für eine Person weniger – geschätzt.', 'B' => 'Rechenfehler.', 'C' => 'Rechenfehler.']],

    ['code' => 'APS-6', 'grp' => 'aps', 'subject' => '', 'topic' => 'Dreisatz', 'difficulty' => 1,
     'stem' => 'Ein Rezept für 4 Personen braucht 300 g Mehl. Wie viel Mehl braucht man für 7 Personen?',
     'options' => ['525 g', '550 g', '575 g', '600 g', '700 g'], 'correct' => 'A',
     'solution' => '300 g / 4 = 75 g pro Person. 7 · 75 g = 525 g.',
     'wrong' => ['E' => '100 g pro Person angenommen.', 'D' => 'Doppelte Menge (für 8 Personen).', 'B' => 'Rechenfehler.', 'C' => 'Rechenfehler.']],

    ['code' => 'APS-7', 'grp' => 'aps', 'subject' => '', 'topic' => 'Prozentuales Wachstum rückwärts', 'difficulty' => 3,
     'stem' => 'Eine Bevölkerung wächst jedes Jahr um 10 %. Nach zwei Jahren hat sie 12 100 Einwohner. Wie viele Einwohner hatte sie zu Beginn?',
     'options' => ['9 680', '9 800', '10 000', '10 100', '10 890'], 'correct' => 'C',
     'solution' => 'Faktor über zwei Jahre: 1,1 · 1,1 = 1,21. 12 100 / 1,21 = 10 000.',
     'wrong' => ['B' => '20 % abgezogen (12 100 · 0,8 ≈ 9 680) bzw. falsch gerundet.', 'A' => '12 100 · 0,8: Prozent vom Endwert abgezogen.', 'E' => '12 100 · 0,9: nur ein Jahr zurück, falscher Grundwert.', 'D' => 'Linear 2 · 1000 abgezogen.']],

    ['code' => 'APS-8', 'grp' => 'aps', 'subject' => '', 'topic' => 'Bewegungsaufgabe: Einholen', 'difficulty' => 3,
     'stem' => 'Ein Zug fährt um 9:40 Uhr mit 120 km/h ab. Ein zweiter Zug fährt um 10:10 Uhr vom gleichen Bahnhof auf derselben Strecke mit 160 km/h ab. Um wie viel Uhr holt der zweite Zug den ersten ein?',
     'options' => ['10:40 Uhr', '11:00 Uhr', '11:10 Uhr', '11:25 Uhr', '11:40 Uhr'], 'correct' => 'E',
     'solution' => 'Um 10:10 Uhr hat der erste Zug 30 min · 120 km/h = 60 km Vorsprung. Der zweite ist 40 km/h schneller. 60 km / 40 km/h = 1,5 h. 10:10 + 1:30 = 11:40 Uhr.',
     'wrong' => ['C' => '1 h statt 1,5 h.', 'A' => '30 min statt 1,5 h.', 'B' => 'Rechenfehler.', 'D' => 'Rechenfehler.']],

    ['code' => 'APS-9', 'grp' => 'aps', 'subject' => '', 'topic' => 'Konzentration und Einheiten', 'difficulty' => 2,
     'stem' => 'Eine Infusion enthält 2,5 L physiologische Kochsalzlösung (0,9 g NaCl pro 100 mL). Wie viel Gramm NaCl enthält sie?',
     'options' => ['0,225 g', '2,25 g', '9 g', '22,5 g', '225 g'], 'correct' => 'D',
     'solution' => '2,5 L = 2500 mL = 25 · 100 mL. 25 · 0,9 g = 22,5 g.',
     'wrong' => ['B' => 'Faktor 10 zu klein (250 mL gerechnet).', 'E' => 'Faktor 10 zu groß.', 'C' => '0,9 g pro Liter angenommen, mal 10.', 'A' => 'Faktor 100 zu klein.']],

    ['code' => 'APS-10', 'grp' => 'aps', 'subject' => '', 'topic' => 'Durchschnitt', 'difficulty' => 3,
     'stem' => 'Der Notendurchschnitt aus fünf Klausuren ist 2,4. Nach der sechsten Klausur beträgt der Durchschnitt 2,5. Welche Note hatte die sechste Klausur?',
     'options' => ['2,5', '2,6', '2,8', '3,0', '3,5'], 'correct' => 'D',
     'solution' => 'Summe nach fünf Klausuren: 5 · 2,4 = 12,0. Summe nach sechs: 6 · 2,5 = 15,0. Sechste Note: 15,0 − 12,0 = 3,0.',
     'wrong' => ['B' => '2,4 + 2 · 0,1 – geschätzt.', 'A' => 'Der neue Durchschnitt ist nicht die neue Note.', 'C' => 'Rechenfehler.', 'E' => 'Rechenfehler.']],

    ['code' => 'APS-11', 'grp' => 'aps', 'subject' => '', 'topic' => 'Flächen und Einheiten', 'difficulty' => 2, 'reserve' => 1,
     'stem' => 'Ein Raum ist 4 m lang und 5 m breit. Er soll mit Fliesen von 25 cm × 20 cm ausgelegt werden. Wie viele Fliesen braucht man (ohne Verschnitt)?',
     'options' => ['40', '100', '200', '400', '4000'], 'correct' => 'D',
     'solution' => 'Raum: 20 m². Fliese: 0,25 m · 0,20 m = 0,05 m². 20 / 0,05 = 400 Fliesen.',
     'wrong' => ['E' => 'Faktor 10 zu groß.', 'A' => 'Faktor 10 zu klein.', 'C' => 'Mit 0,1 m² pro Fliese gerechnet.', 'B' => 'Rechenfehler.']],
];
