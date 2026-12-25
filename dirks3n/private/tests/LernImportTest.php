<?php
declare(strict_types=1);

/** Update 13 – Tests für den Lern-Import (TEIL D Nr. 4). Läuft nur in einer Transaktion (tests/lernimport.php). */
final class LernImportTest
{
    private static array $r = [];
    private static function ok(string $n, bool $p, string $d = ''): void { self::$r[] = [$n, $p, $d]; }

    private static function base(): array
    {
        $j = json_decode((string)file_get_contents(D3_ROOT . '/docs/lern-import/beispiel-lerneinheit.json'), true);
        unset($j['nur_beispiel']);
        return $j;
    }

    private static function errs(array $j): string
    {
        return implode(' | ', LernImport::check(json_encode($j, JSON_UNESCAPED_UNICODE))['errors']);
    }

    public static function run(): array
    {
        self::$r = [];
        $ex = (string)file_get_contents(D3_ROOT . '/docs/lern-import/beispiel-lerneinheit.json');
        LernImport::$testMode = false;
        $c = LernImport::check($ex);
        self::ok('Beispieldatei (nur_beispiel: true) wird im echten Betrieb abgelehnt', !$c['ok'] && str_contains(implode(' ', $c['errors']), 'Beispieldatei'));
        LernImport::$testMode = true;
        $c = LernImport::check($ex, 'bio-02-01.json');
        self::ok('Beispieldatei im Testmodus gültig: 3 Lernziele, 5 Karten, 3 Fragen, 3 Begriffe, 40 % Abdeckung', $c['ok'] && $c['summary']['karten'] === 5 && $c['summary']['fragen'] === 3 && $c['summary']['lernziele'] === 3 && $c['summary']['begriffe'] === 3 && $c['summary']['abdeckung'] === 40,
            implode(' | ', $c['errors']));
        self::ok('Vorschau nennt fehlende Seiten und unsichere Stellen als Warnung', $c['ok'] && str_contains(implode(' ', $c['warnings']), 'fehlen') && str_contains(implode(' ', $c['warnings']), 'Unsicher S. 10'));
        LernImport::$testMode = false;

        $u = LernImport::unitFor('bio-02-01');
        self::ok('einheit_id aus dem Plan: Biologie 2.1 → bio-02-01, Auftrag enthält ID, Seiten und Schema', $u && str_contains(LernImport::auftrag($u['id']), 'einheit_id: bio-02-01') && str_contains(LernImport::auftrag($u['id']), 'Seiten: 9 bis 19') && str_contains(LernImport::auftrag($u['id']), 'Schema Version 1'));

        // je ein Test pro Validierungsregel
        $j = self::base(); $j['fragen'][0]['optionen'] = array_slice($j['fragen'][0]['optionen'], 0, 4);
        self::ok('Regel: falsche Optionenzahl → „Frage Q1: 4 Optionen, nötig sind genau 5.“', str_contains(self::errs($j), 'Frage Q1: Optionen: 4 Optionen, nötig sind genau 5.') || str_contains(self::errs($j), 'Frage Q1') && str_contains(self::errs($j), '4 Optionen'), self::errs($j));
        $j = self::base(); $j['fragen'][0]['richtig'] = 5;
        self::ok('Regel: richtig außerhalb → „Frage Q1: richtig = 5, erlaubt ist 0 bis 4.“', str_contains(self::errs($j), 'Frage Q1: richtig = 5, erlaubt ist 0 bis 4.'), self::errs($j));
        $j = self::base(); $j['einheit']['einheit_id'] = 'bio-99-01';
        self::ok('Regel: falsche einheit_id wird abgelehnt', str_contains(self::errs($j), 'gibt es im Plan nicht'), self::errs($j));
        $j = self::base(); $j['karten'][1]['seite'] = 40;
        self::ok('Regel: Seite außerhalb des Bereichs', str_contains(self::errs($j), 'Karte K2: Seite 40 liegt außerhalb von 9–19'), self::errs($j));
        $j = self::base(); $j['einheit']['seite_bis'] = 25;
        self::ok('Regel: Seitenbereich passt nicht zur Einheit', str_contains(self::errs($j), 'passt nicht zur Einheit'), self::errs($j));
        $j = self::base(); $j['fragen'][1]['label'] = 'Übungsfrage (KI)';
        self::ok('Regel: falsches Label', str_contains(self::errs($j), 'Frage Q2: Label muss genau „Übungsfrage (KI, aus Buchseite)“ sein'), self::errs($j));
        $j = self::base(); $j['karten'][2]['id'] = 'K1';
        self::ok('Regel: doppelte IDs', str_contains(self::errs($j), 'Karte K1: ID kommt doppelt vor.'), self::errs($j));
        $j = self::base(); $j['fragen'][0]['lernziel_ids'] = ['LZ9'];
        self::ok('Regel: Verweis auf fehlendes Lernziel', str_contains(self::errs($j), 'Frage Q1: Lernziel LZ9 gibt es nicht.'), self::errs($j));
        $j = self::base(); unset($j['pruefung']);
        self::ok('Regel: Pflichtfeld fehlt', str_contains(self::errs($j), 'Feld „pruefung“ fehlt.'), self::errs($j));
        $j = self::base(); $j['karten'][0]['extra'] = 1;
        self::ok('Regel: unbekanntes Feld', str_contains(self::errs($j), 'Karte K1: unbekanntes Feld „extra“.'), self::errs($j));
        $j = self::base(); $j['karten'][0]['typ'] = 'quiz';
        self::ok('Regel: Kartentyp nicht erlaubt', str_contains(self::errs($j), 'Karte K1: typ = „quiz“, erlaubt:'), self::errs($j));
        $bad = LernImport::check('{"schema_version": 1, "einheit": {');
        self::ok('Regel: kaputtes JSON → verständliche Meldung', !$bad['ok'] && str_contains($bad['errors'][0], 'Kein gültiges JSON'));
        $fenced = LernImport::check("Hier ist die Datei:\n```json\n" . json_encode(self::base(), JSON_UNESCAPED_UNICODE) . "\n```\nViel Erfolg!");
        self::ok('Chat-Antwort mit ```json … ``` wird erkannt', $fenced['ok'], implode(' | ', $fenced['errors']));

        // Übernehmen, Unicode und LaTeX
        $j = self::base();
        $j['karten'][0]['rueckseite'] = 'Größe ΔG = ΔH − TΔS; Formel $\\frac{a}{b}$ und Ä Ö Ü ß';
        $text = json_encode($j, JSON_UNESCAPED_UNICODE);
        $a = LernImport::apply($text, 'neu', 'bio-02-01.json');
        $back = (string)Db::value("SELECT back FROM d3_nw_cards WHERE unit_id = ? AND ext_id = 'K1'", [$u['id']]);
        self::ok('Import neu: 5 Karten, 3 Fragen, Status „importiert“', $a['counts']['karten_neu'] === 5 && $a['counts']['fragen_neu'] === 3 && $a['status']['status'] === 'importiert', json_encode($a['counts']));
        self::ok('Unicode (Umlaute, Δ) und LaTeX bleiben erhalten', $back === 'Größe ΔG = ΔH − TΔS; Formel $\\frac{a}{b}$ und Ä Ö Ü ß', $back);
        $q = Db::one("SELECT label, status, correct FROM d3_nw_questions WHERE unit_id = ? AND ext_id = 'Q1'", [$u['id']]);
        self::ok('Fragen tragen das Label „Übungsfrage (KI, aus Buchseite)“ und sind sofort aktiv', $q && $q['label'] === LernImport::LABEL && $q['status'] === 'aktiv');
        $err = ''; try { LernImport::apply($text, 'neu'); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
        self::ok('Erneuter Import fragt: Ersetzen oder Ergänzung', str_contains($err, 'Ersetzen'));

        // Ersetzen: Lernstand gleicher Karten bleibt, fehlende werden stillgelegt (nicht gelöscht)
        $k1 = (int)Db::value("SELECT id FROM d3_nw_cards WHERE unit_id = ? AND ext_id = 'K1'", [$u['id']]);
        Db::run("UPDATE d3_nw_cards SET sr_stage = 3, reps = 4 WHERE id = ?", [$k1]);
        Db::run("INSERT INTO d3_nw_answers (kind, ref_id, unit_id, result, context, day) VALUES ('c', ?, ?, 'richtig', 'wdh', ?)", [$k1, $u['id'], today()]);
        $j2 = $j; $j2['karten'][0]['vorderseite'] = 'Was sind Prozyten? (korrigiert)'; array_pop($j2['karten']);
        $r = LernImport::apply(json_encode($j2, JSON_UNESCAPED_UNICODE), 'ersetzen');
        $k1b = Db::one('SELECT id, sr_stage, reps, front FROM d3_nw_cards WHERE id = ?', [$k1]);
        $k5 = (string)Db::value("SELECT status FROM d3_nw_cards WHERE unit_id = ? AND ext_id = 'K5'", [$u['id']]);
        self::ok('Ersetzen: gleiche Karten-ID behält Lernstand und Statistik, Text aktualisiert', (int)$k1b['sr_stage'] === 3 && (int)$k1b['reps'] === 4 && str_contains($k1b['front'], 'korrigiert')
            && (int)Db::value("SELECT COUNT(*) FROM d3_nw_answers WHERE kind = 'c' AND ref_id = ?", [$k1]) === 1, json_encode($k1b));
        self::ok('Ersetzen: entfallene Karte wird stillgelegt, nicht gelöscht', $k5 === 'ersetzt' && $r['counts']['karten_stillgelegt'] === 1);
        // Ergänzung: nur Neues
        $j3 = $j2; $j3['karten'][] = ['id' => 'K9', 'typ' => 'begriff', 'vorderseite' => 'Was ist ein Testbegriff?', 'rueckseite' => 'Nur für den Test.', 'seite' => 11, 'wichtigkeit' => 2, 'grund' => 'zusatz'];
        $e = LernImport::apply(json_encode($j3, JSON_UNESCAPED_UNICODE), 'ergaenzung');
        self::ok('Ergänzung: nur neue Karten, Vorhandenes unverändert', $e['counts']['karten_neu'] === 1 && $e['counts']['karten_geaendert'] === 0);
        // Rückgängig: nur der neueste zuerst
        $first = (int)$a['import_id'];
        $err = ''; try { LernImport::undo((int)$r['import_id']); } catch (InvalidArgumentException $x) { $err = $x->getMessage(); }
        self::ok('Rückgängig: ältere Importe erst nach dem neueren', str_contains($err, 'neueren'));
        LernImport::undo((int)$e['import_id']);
        LernImport::undo((int)$r['import_id']);
        $k1c = Db::one('SELECT sr_stage, front, status FROM d3_nw_cards WHERE id = ?', [$k1]);
        $k5b = (string)Db::value("SELECT status FROM d3_nw_cards WHERE unit_id = ? AND ext_id = 'K5'", [$u['id']]);
        $k9 = (string)Db::value("SELECT status FROM d3_nw_cards WHERE unit_id = ? AND ext_id = 'K9'", [$u['id']]);
        self::ok('Rückgängig: alter Text zurück, stillgelegte Karte wieder aktiv, neue Karte stillgelegt, Lernstand bleibt', !str_contains($k1c['front'], 'korrigiert') && (int)$k1c['sr_stage'] === 3 && $k5b === 'aktiv' && $k9 === 'geloescht', json_encode([$k1c, $k5b, $k9]));
        LernImport::undo($first);
        self::ok('Rückgängig bis zum Anfang: Einheit wieder „offen“, Antworten bleiben gespeichert', LernImport::unitStatus($u['id'])['status'] === 'offen' && (int)Db::value("SELECT COUNT(*) FROM d3_nw_answers WHERE kind = 'c' AND ref_id = ?", [$k1]) === 1);

        // Mehrteilig
        $p1 = self::base(); $p1['einheit']['teil'] = ['nr' => 1, 'von' => 2];
        $p2 = self::base(); $p2['einheit']['teil'] = ['nr' => 2, 'von' => 2];
        foreach ($p2['karten'] as $i => $k) $p2['karten'][$i]['vorderseite'] .= ' (Teil 2)';
        foreach ($p2['fragen'] as $i => $k) $p2['fragen'][$i]['frage'] .= ' (Teil 2)';
        LernImport::apply(json_encode($p1, JSON_UNESCAPED_UNICODE), 'neu');
        $s1 = LernImport::unitStatus($u['id']);
        LernImport::apply(json_encode($p2, JSON_UNESCAPED_UNICODE), 'neu');
        $s2 = LernImport::unitStatus($u['id']);
        $nK = (int)Db::value("SELECT COUNT(*) FROM d3_nw_cards WHERE unit_id = ? AND status = 'aktiv' AND origin = 'import'", [$u['id']]);
        self::ok('Mehrteilig: nach Teil 1 „Teil 2 von 2 fehlt“, nach Teil 2 vollständig, Inhalte zusammengeführt (10 Karten)', $s1['status'] === 'teilimport' && $s1['text'] === 'Teil 2 von 2 fehlt' && $s2['status'] === 'importiert' && $nK === 10, json_encode([$s1, $s2, $nK]));

        // Fehler melden + Bericht
        $qid = (int)Db::value("SELECT id FROM d3_nw_questions WHERE unit_id = ? AND ext_id = 't1-Q1'", [$u['id']]);
        LernImport::report('q', $qid, 'mehrdeutig', 'Zwei Antworten passen');
        $txt = LernImport::reportExport();
        self::ok('Fehler melden: Frage ausgeschlossen, Bericht enthält Einheit, ID, Text und Hinweis', Db::value('SELECT status FROM d3_nw_questions WHERE id = ?', [$qid]) === 'gemeldet'
            && str_contains($txt, 'einheit_id: bio-02-01') && str_contains($txt, 't1-Q1') && str_contains($txt, 'mehrdeutig: Zwei Antworten passen') && LernImport::unitStatus($u['id'])['status'] === 'fehler', mb_substr($txt, 0, 200));
        $ov = LernImport::overview('ohne');
        self::ok('Übersicht: Filter „noch ohne Import“ blendet importierte Einheiten aus', !in_array($u['id'], array_column($ov['units'], 'id'), true) && count($ov['units']) > 50);
        return self::$r;
    }
}
