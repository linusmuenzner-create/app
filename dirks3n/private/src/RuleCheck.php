<?php
declare(strict_types=1);

/**
 * Feste Regeln für die Foto-Analyse (ohne KI, darum zuverlässig nachprüfbar):
 * - calc():      Rechenausdruck sicher nachrechnen (kein eval)
 * - recalc():    stimmt ein Ergebnis mit dem Ausdruck überein?
 * - dimension(): Einheit in SI-Grunddimensionen zerlegen; sameUnit() vergleicht zwei Einheiten
 * - balanced():  ist eine Reaktionsgleichung ausgeglichen (Atome und Ladung)?
 */
final class RuleCheck
{
    /** Grunddimensionen: m, kg, s, A, K, mol, cd */
    private const BASE = [
        'm' => [1, 0, 0, 0, 0, 0, 0], 'g' => [0, 1, 0, 0, 0, 0, 0], 's' => [0, 0, 1, 0, 0, 0, 0], 'A' => [0, 0, 0, 1, 0, 0, 0],
        'K' => [0, 0, 0, 0, 1, 0, 0], 'mol' => [0, 0, 0, 0, 0, 1, 0], 'cd' => [0, 0, 0, 0, 0, 0, 1],
        'N' => [1, 1, -2, 0, 0, 0, 0], 'J' => [2, 1, -2, 0, 0, 0, 0], 'W' => [2, 1, -3, 0, 0, 0, 0], 'Pa' => [-1, 1, -2, 0, 0, 0, 0],
        'bar' => [-1, 1, -2, 0, 0, 0, 0], 'C' => [0, 0, 1, 1, 0, 0, 0], 'V' => [2, 1, -3, -1, 0, 0, 0], 'Ohm' => [2, 1, -3, -2, 0, 0, 0],
        'Ω' => [2, 1, -3, -2, 0, 0, 0], 'Hz' => [0, 0, -1, 0, 0, 0, 0], 'L' => [3, 0, 0, 0, 0, 0, 0], 'l' => [3, 0, 0, 0, 0, 0, 0],
        'eV' => [2, 1, -2, 0, 0, 0, 0], 'cal' => [2, 1, -2, 0, 0, 0, 0], 'min' => [0, 0, 1, 0, 0, 0, 0], 'h' => [0, 0, 1, 0, 0, 0, 0],
        'd' => [0, 0, 1, 0, 0, 0, 0], 'dpt' => [-1, 0, 0, 0, 0, 0, 0], 'F' => [-2, -1, 4, 2, 0, 0, 0], 'T' => [0, 1, -2, -1, 0, 0, 0],
        'Bq' => [0, 0, -1, 0, 0, 0, 0], 'Gy' => [2, 0, -2, 0, 0, 0, 0], 'Sv' => [2, 0, -2, 0, 0, 0, 0], 'mmHg' => [-1, 1, -2, 0, 0, 0, 0],
        'atm' => [-1, 1, -2, 0, 0, 0, 0], 'M' => [-3, 0, 0, 0, 0, 1, 0], 'u' => [0, 1, 0, 0, 0, 0, 0], 'dB' => [0, 0, 0, 0, 0, 0, 0],
        '%' => [0, 0, 0, 0, 0, 0, 0], '‰' => [0, 0, 0, 0, 0, 0, 0], '°' => [0, 0, 0, 0, 0, 0, 0], 'rad' => [0, 0, 0, 0, 0, 0, 0],
        '°C' => [0, 0, 0, 0, 1, 0, 0], '1' => [0, 0, 0, 0, 0, 0, 0],
    ];
    private const PREFIX = ['p', 'n', 'µ', 'μ', 'u', 'm', 'c', 'd', 'h', 'k', 'M', 'G'];

    // ------------------------------------------------------------------ Rechnen
    /** Rechenausdruck auswerten: + − · × * / : ^ ² ³, Klammern, Komma als Dezimalzeichen, 10^-3, sqrt(), Wurzel(), π. Null bei Fehler. */
    public static function calc(string $expr): ?float
    {
        $e = trim($expr);
        if ($e === '' || mb_strlen($e) > 300) return null;
        $e = str_replace(['−', '–', '·', '×', '⋅', ':', '÷', '²', '³', 'π', 'Wurzel', '√', ' '], ['-', '-', '*', '*', '*', '/', '/', '^2', '^3', 'pi', 'sqrt', 'sqrt', ''], $e);
        $e = preg_replace('/(\d),(\d)/', '$1.$2', $e);
        if (!preg_match('/^[0-9.eE+\-*\/^()a-z]+$/', $e)) return null;
        $tokens = [];
        $i = 0;
        $n = strlen($e);
        while ($i < $n) {
            $c = $e[$i];
            if (ctype_digit($c) || $c === '.') {
                if (!preg_match('/\G\d*\.?\d+(?:[eE][+\-]?\d+)?/', $e, $m, 0, $i)) return null;
                $tokens[] = (float)$m[0];
                $i += strlen($m[0]);
                continue;
            }
            if (ctype_alpha($c)) {
                if (!preg_match('/\G[a-z]+/', $e, $m, 0, $i)) return null;
                if (!in_array($m[0], ['pi', 'sqrt', 'log', 'ln'], true)) return null;
                $tokens[] = $m[0] === 'pi' ? M_PI : ['fn', $m[0]];
                $i += strlen($m[0]);
                continue;
            }
            $tokens[] = $c;
            $i++;
        }
        $pos = 0;
        try {
            $v = self::parseSum($tokens, $pos);
        } catch (Throwable $ex) {
            return null;
        }
        if ($pos !== count($tokens) || !is_finite($v)) return null;
        return $v;
    }

    private static function parseSum(array $t, int &$p): float
    {
        $v = self::parseProd($t, $p);
        while ($p < count($t) && ($t[$p] === '+' || $t[$p] === '-')) {
            $op = $t[$p++];
            $r = self::parseProd($t, $p);
            $v = $op === '+' ? $v + $r : $v - $r;
        }
        return $v;
    }

    private static function parseProd(array $t, int &$p): float
    {
        $v = self::parsePow($t, $p);
        while ($p < count($t)) {
            $op = $t[$p];
            if ($op === '*' || $op === '/') {
                $p++;
                $r = self::parsePow($t, $p);
                if ($op === '/' && $r == 0.0) throw new RuntimeException('Division durch 0');
                $v = $op === '*' ? $v * $r : $v / $r;
            } elseif ($op === '(' || is_float($op) || is_array($op)) {
                $v *= self::parsePow($t, $p); // 2(3+4) oder 2pi
            } else {
                break;
            }
        }
        return $v;
    }

    private static function parsePow(array $t, int &$p): float
    {
        $b = self::parseUnary($t, $p);
        if ($p < count($t) && $t[$p] === '^') {
            $p++;
            $ex = self::parsePow($t, $p);
            return $b ** $ex;
        }
        return $b;
    }

    private static function parseUnary(array $t, int &$p): float
    {
        if (($t[$p] ?? null) === '-') { $p++; return -self::parseUnary($t, $p); }
        if (($t[$p] ?? null) === '+') { $p++; return self::parseUnary($t, $p); }
        return self::parseAtom($t, $p);
    }

    private static function parseAtom(array $t, int &$p): float
    {
        $x = $t[$p] ?? null;
        if (is_float($x)) { $p++; return $x; }
        if (is_array($x)) {
            $p++;
            $a = self::parseAtom($t, $p);
            return match ($x[1]) { 'sqrt' => $a < 0 ? throw new RuntimeException('Wurzel negativ') : sqrt($a), 'log' => log10($a), 'ln' => log($a) };
        }
        if ($x === '(') {
            $p++;
            $v = self::parseSum($t, $p);
            if (($t[$p] ?? null) !== ')') throw new RuntimeException('Klammer fehlt');
            $p++;
            return $v;
        }
        throw new RuntimeException('Unerwartetes Zeichen');
    }

    /** Ergebnis nachrechnen. ok=null heißt: nicht prüfbar (Ausdruck unlesbar). Toleranz relativ (Rundung im Kopf). */
    public static function recalc(string $expr, $result, float $tol = 0.03): array
    {
        $v = self::calc($expr);
        $r = is_numeric($result) ? (float)$result : self::calc((string)$result);
        if ($v === null || $r === null) return ['ok' => null, 'value' => $v, 'text' => 'Nicht automatisch nachrechenbar'];
        $ok = abs($v - $r) <= max(abs($v), abs($r)) * $tol + 1e-12;
        return ['ok' => $ok, 'value' => $v, 'text' => $ok ? 'Nachgerechnet: stimmt (' . self::fmt($v) . ')' : 'Nachgerechnet: ' . self::fmt($v) . ' statt ' . self::fmt($r)];
    }

    public static function fmt(float $v): string
    {
        if ($v != 0.0 && (abs($v) >= 1e6 || abs($v) < 1e-3)) return str_replace('.', ',', sprintf('%.3g', $v));
        return str_replace('.', ',', (string)round($v, 4));
    }

    // ------------------------------------------------------------------ Einheiten
    /** Einheit → Dimensionsvektor; null = unbekannte Einheit */
    public static function dimension(string $unit): ?array
    {
        $u = trim($unit);
        if ($u === '' || $u === '-' || $u === '1') return [0, 0, 0, 0, 0, 0, 0];
        $u = str_replace(['·', '⋅', '×', '*', '²', '³', '⁻¹', '⁻²', '⁻³', 'Ohm', '−'], [' ', ' ', ' ', ' ', '^2', '^3', '^-1', '^-2', '^-3', 'Ω', '-'], $u);
        $u = preg_replace('/\s+/', ' ', $u);
        $dim = [0, 0, 0, 0, 0, 0, 0];
        // Zähler / Nenner: alles nach dem ersten "/" zählt negativ (auch "J/(mol K)" und "J/mol/K")
        $parts = explode('/', $u);
        foreach ($parts as $i => $part) {
            $part = trim($part, " ()");
            if ($part === '') { if ($i === 0) continue; return null; }
            if ($i === 0 && $part === '1') continue;
            foreach (explode(' ', $part) as $tok) {
                $tok = trim($tok, '()');
                if ($tok === '') continue;
                $exp = 1;
                if (preg_match('/^(.+?)\^?(-?\d)$/u', $tok, $m) && !isset(self::BASE[$tok])) { $tok = $m[1]; $exp = (int)$m[2]; $tok = rtrim($tok, '^'); }
                $d = self::unitDim($tok);
                if ($d === null) return null;
                $sign = $i === 0 ? 1 : -1;
                foreach ($d as $k => $x) $dim[$k] += $sign * $exp * $x;
            }
        }
        return $dim;
    }

    private static function unitDim(string $t): ?array
    {
        if (isset(self::BASE[$t])) return self::BASE[$t];
        foreach (self::PREFIX as $p) {
            if (str_starts_with($t, $p) && isset(self::BASE[mb_substr($t, mb_strlen($p))]) && mb_substr($t, mb_strlen($p)) !== '') {
                $rest = mb_substr($t, mb_strlen($p));
                if (in_array($rest, ['%', '‰', '°', '°C', '1', 'M'], true)) return null;
                return self::BASE[$rest];
            }
        }
        return null;
    }

    /** Haben zwei Einheiten dieselbe Dimension? ok=null: eine Einheit unbekannt */
    public static function sameUnit(string $a, string $b): array
    {
        $da = self::dimension($a);
        $db = self::dimension($b);
        if ($da === null || $db === null) return ['ok' => null, 'text' => 'Einheit nicht automatisch prüfbar (' . ($da === null ? $a : $b) . ')'];
        $ok = $da === $db;
        return ['ok' => $ok, 'text' => $ok ? "Einheit passt ($a)" : "Einheit passt nicht: $a statt $b"];
    }

    // ------------------------------------------------------------------ Reaktionsgleichungen
    /** Ist die Gleichung ausgeglichen? ok=null: nicht lesbar */
    public static function balanced(string $eq): array
    {
        $eq = str_replace(['⇌', '⟶', '→', '<->', '<=>', '⇄', '−'], ['->', '->', '->', '->', '->', '->', '-'], trim($eq));
        $sides = preg_split('/->|=/', $eq);
        if (count($sides) !== 2) return ['ok' => null, 'text' => 'Kein Reaktionspfeil erkannt'];
        $count = [];
        $charge = [0, 0];
        foreach ($sides as $si => $side) {
            foreach (preg_split('/\s\+\s|\s\+(?=\s*\d*\s*[A-Z(\[])/', ' ' . trim($side) . ' ') as $term) {
                $term = trim($term);
                if ($term === '') continue;
                if (!preg_match('/^(\d+(?:[.,]\d+)?)?\s*(.+)$/u', $term, $m)) return ['ok' => null, 'text' => "Nicht lesbar: $term"];
                $coef = $m[1] !== '' ? (float)str_replace(',', '.', $m[1]) : 1.0;
                $f = self::formula($m[2]);
                if ($f === null) return ['ok' => null, 'text' => "Formel nicht lesbar: {$m[2]}"];
                foreach ($f['atoms'] as $el => $n) $count[$el][$si] = ($count[$el][$si] ?? 0) + $coef * $n;
                $charge[$si] += $coef * $f['charge'];
            }
        }
        $diff = [];
        foreach ($count as $el => $c) if (abs(($c[0] ?? 0) - ($c[1] ?? 0)) > 1e-9) $diff[] = "$el: " . self::fmt($c[0] ?? 0) . ' links, ' . self::fmt($c[1] ?? 0) . ' rechts';
        if (abs($charge[0] - $charge[1]) > 1e-9) $diff[] = 'Ladung: ' . self::fmt($charge[0]) . ' links, ' . self::fmt($charge[1]) . ' rechts';
        if (!$count) return ['ok' => null, 'text' => 'Keine Formeln erkannt'];
        return ['ok' => !$diff, 'text' => $diff ? 'Nicht ausgeglichen – ' . implode('; ', $diff) : 'Ausgeglichen (Atome und Ladung)'];
    }

    /** Summenformel mit Klammern und Ladung: Ca(OH)2, SO4^2-, Fe3+, H3O+, e- */
    public static function formula(string $f): ?array
    {
        $f = trim(str_replace(['⁺', '⁻', '₂', '₃', '₄', '₅', '₆', '₇', '₈', '₉', '₁', '⁰', '²', '³'], ['+', '-', '2', '3', '4', '5', '6', '7', '8', '9', '1', '0', '2', '3'], $f));
        $f = preg_replace('/\((aq|s|l|g)\)$/', '', $f);
        if ($f === 'e-' || $f === 'e^-' || $f === 'e') return ['atoms' => [], 'charge' => -1];
        $charge = 0;
        if (preg_match('/(\^?)(\d*)([+-])$/', $f, $m)) {
            // Ladung: "SO4^2-" eindeutig. Ohne ^: einzelnes Element (Fe3+, Ca2+) → Zahl ist Ladung;
            // mehratomig (NH4+, MnO4-) → Zahl ist Index; zwei Ziffern (SO42-) → letzte Ziffer ist Ladung
            $base = substr($f, 0, -strlen($m[0]));
            $digits = $m[2];
            if ($m[1] === '' && $digits !== '' && !preg_match('/^[A-Z][a-z]?$/', $base)) {
                if (strlen($digits) >= 2) { $base .= substr($digits, 0, -1); $digits = substr($digits, -1); }
                else { $base .= $digits; $digits = ''; }
            }
            $charge = ($digits === '' ? 1 : (int)$digits) * ($m[3] === '+' ? 1 : -1);
            $f = $base;
        }
        if ($f === '' || !preg_match('/^[A-Za-z0-9()\[\]]+$/', $f)) return null;
        $stack = [[]];
        $i = 0;
        $n = strlen($f);
        while ($i < $n) {
            $c = $f[$i];
            if ($c === '(' || $c === '[') { $stack[] = []; $i++; continue; }
            if ($c === ')' || $c === ']') {
                if (count($stack) < 2) return null;
                $i++;
                preg_match('/\G\d*/', $f, $m, 0, $i);
                $mul = $m[0] === '' ? 1 : (int)$m[0];
                $i += strlen($m[0]);
                $top = array_pop($stack);
                foreach ($top as $el => $k) $stack[count($stack) - 1][$el] = ($stack[count($stack) - 1][$el] ?? 0) + $k * $mul;
                continue;
            }
            if (!preg_match('/\G([A-Z][a-z]?)(\d*)/', $f, $m, 0, $i)) return null;
            $stack[count($stack) - 1][$m[1]] = ($stack[count($stack) - 1][$m[1]] ?? 0) + ($m[2] === '' ? 1 : (int)$m[2]);
            $i += strlen($m[0]);
        }
        if (count($stack) !== 1) return null;
        return ['atoms' => $stack[0], 'charge' => $charge];
    }

    // ------------------------------------------------------------------ Lösungsschlüssel
    /** "1A 2C 3 D, 4: E" → [1 => 'A', 2 => 'C', ...] */
    public static function answerKey(string $s): array
    {
        $out = [];
        if (preg_match_all('/(\d{1,3})\s*[).:=-]?\s*([A-Ea-e])\b/u', $s, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) $out[(int)$x[1]] = strtoupper($x[2]);
        }
        ksort($out);
        return $out;
    }
}
