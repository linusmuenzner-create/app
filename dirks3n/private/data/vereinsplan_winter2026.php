<?php
declare(strict_types=1);

/**
 * Vereinsplan „Wintervorbereitung 2026/2027“ (ASC Neuenheim) – Pflicht vom 07.12. bis einschließlich 28.12.2026.
 * Geklärt mit Linus (07.12.2026):
 *  - 30 Min Dauerlauf: Pace 4:20–4:50 /km, 45 Min Dauerlauf: Pace 5:00–5:15 /km
 *  - Donnerstag „High-Speed-Running“ = Erwärmung, Sprints, 6 × 60 m, Cool-down. Sprints nur am Donnerstag.
 *  - Ein Sprint = 10–20 m Beschleunigung, direkt weiter 40–60 m Höchstgeschwindigkeit.
 *  - Dienstag und Freitag: Erwärmung, Dauerlauf, Cool-down.
 *  - Kraft A/B/C des Vereins wird NICHT übernommen → eigene Lyfta-Routinen (Mo Arme/Schultern, Mi Brust/Rücken, Sa Beine).
 *  - Keine Plyometrie zusätzlich, kein Rumpf-Workout (KSC Stabi).
 *  - Sonntag Pause. Keine Mannschaftstrainings oder Spiele bis 28.12. (Winterpause).
 */

$warmup = [
    ['block' => 'aufwaermen', 'name' => 'Einlaufen', 'detail' => '5 min locker', 'minutes' => 5],
    ['block' => 'aufwaermen', 'name' => 'Lauf-ABC', 'detail' => '10 min, wie am Spieltag', 'minutes' => 10],
    ['block' => 'aufwaermen', 'name' => 'Steigerungsläufe', 'detail' => '2 × 40 m (80 % und 90 %)', 'sets' => 2, 'distance_m' => 40, 'minutes' => 2],
];
$cooldown = [
    ['block' => 'cooldown', 'name' => 'Auslaufen', 'detail' => '5–10 min locker', 'minutes' => 8],
    ['block' => 'cooldown', 'name' => 'Mobilisation', 'detail' => '4–5 Mobilisationsübungen', 'minutes' => 5],
];

return [
    'name' => 'Wintervorbereitung 2026/2027',
    'club' => 'ASC Neuenheim',
    'valid_from' => '2026-12-07',
    'valid_to' => '2026-12-28',
    'source' => 'PDF „Vorbereitungsplan Wintervorbereitung 2026/2027“ (vom Verein), Angaben geklärt am 07.12.2026',
    // ISO-Wochentag (1 = Montag … 7 = Sonntag) → Einheiten
    'week' => [1 => ['kraft_arme'], 2 => ['lauf30'], 3 => ['kraft_brust'], 4 => ['hsr'], 5 => ['lauf45'], 6 => ['kraft_beine'], 7 => []],
    'rest_days' => [7],
    'units' => [
        'lauf30' => [
            'title' => 'Lauf 30 Min', 'duty' => true, 'kind' => 'Lauf', 'intensity' => 'mittel', 'minutes' => 60, 'hard' => false,
            'match' => ['type' => 'run', 'main_min' => 30, 'pace' => ['4:20', '4:50'], 'gps_ok' => true],
            'blocks' => array_merge($warmup, [
                ['block' => 'lauf', 'name' => 'Dauerlauf', 'detail' => '30 min, Pace 4:20–4:50 /km', 'minutes' => 30, 'pace' => '4:35', 'pace_from' => '4:20', 'pace_to' => '4:50'],
            ], $cooldown),
        ],
        'lauf45' => [
            'title' => 'Lauf 45 Min', 'duty' => true, 'kind' => 'Lauf', 'intensity' => 'mittel', 'minutes' => 75, 'hard' => false,
            'match' => ['type' => 'run', 'main_min' => 45, 'pace' => ['5:00', '5:15'], 'gps_ok' => true],
            'blocks' => array_merge($warmup, [
                ['block' => 'lauf', 'name' => 'Dauerlauf', 'detail' => '45 min, Pace 5:00–5:15 /km', 'minutes' => 45, 'pace' => '5:08', 'pace_from' => '5:00', 'pace_to' => '5:15'],
            ], $cooldown),
        ],
        'hsr' => [
            'title' => 'High-Speed-Running', 'duty' => true, 'kind' => 'Intervalle', 'intensity' => 'hart', 'minutes' => 75, 'hard' => true,
            // GPS ist bei 60 m und Sprints ungenau → die App fragt nach und lässt Zeiten eintragen
            'match' => ['type' => 'sprint', 'gps_ok' => false, 'reps' => 6, 'target_s' => 9.5, 'distance_m' => 60],
            'blocks' => array_merge($warmup, [
                ['block' => 'intervall', 'name' => 'Sprints', 'detail' => '8 Läufe: je 10–20 m Beschleunigung, direkt weiter 40–60 m Höchsttempo · 4 × 80 %, 4 × 100 % · 4 min Pause (volle Erholung)',
                 'sets' => 8, 'rest_s' => 240, 'minutes' => 0.3],
                ['block' => 'intervall', 'name' => 'High Speed Running', 'detail' => '6 × 60 m in je 9,5 s · 90 s Pause', 'sets' => 6, 'rest_s' => 90, 'minutes' => 0.2, 'distance_m' => 60, 'target_s' => 9.5],
            ], $cooldown),
        ],
        'kraft_arme' => ['title' => 'Kraft: Arme/Schultern', 'duty' => false, 'kind' => 'Kraft', 'intensity' => 'mittel', 'routine' => 'arme', 'hard' => false],
        'kraft_brust' => ['title' => 'Kraft: Brust/Rücken', 'duty' => false, 'kind' => 'Kraft', 'intensity' => 'mittel', 'routine' => 'brust', 'hard' => false],
        'kraft_beine' => ['title' => 'Kraft: Beine', 'duty' => false, 'kind' => 'Kraft', 'intensity' => 'mittel', 'routine' => 'beine', 'hard' => false, 'legs' => true],
    ],
    'notes' => [
        'Krafttraining A, B und C aus dem Vereinsplan wird durch deine eigenen Lyfta-Routinen ersetzt (deine Entscheidung).',
        'Keine zusätzlichen Plyometrie-Blöcke, kein Rumpf-Workout (KSC Stabi) – deine Entscheidung.',
        'Sonntag ist Ruhetag. Bis 28.12. keine Mannschaftstrainings oder Spiele (Winterpause).',
    ],
    'unclear' => [
        ['where' => 'PDF Seite 3', 'text' => 'Überschriften der Krafttabellen geschwärzt, Text zu „2–3 Wiederholungen in Reserve“ bricht ab. Betrifft nur Kraft A/B/C – nicht übernommen.', 'resolved' => true],
        ['where' => 'PDF Seite 4', 'text' => 'Seite leer. Laut dir fehlt nichts für die Laufeinheiten.', 'resolved' => true],
    ],
];
