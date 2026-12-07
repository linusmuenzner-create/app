<?php
declare(strict_types=1);

/**
 * Deine drei Lyfta-Routinen (so wie in Lyfta angezeigt, Stand 07.12.2026).
 * Die Lyfta-Schnittstelle liefert keine Routinen – deshalb stehen sie hier und werden mit deinen
 * bisherigen Lyfta-Trainings abgeglichen (Übungen, Sätze, Wiederholungen, Gewichte).
 * 'from_lyfta' => true: Wiederholungen werden aus deinen letzten Lyfta-Trainings übernommen
 * (Wadenheben: in Lyfta stand „11–70“).
 */
return [
    'beine' => [
        'name' => 'Beine', 'minutes' => 40, 'legs' => true,
        'exercises' => [
            ['name' => 'Full Squat', 'sets' => 4, 'reps_min' => 8, 'reps_max' => 15, 'rest_s' => 120],
            ['name' => 'Lever Leg Extension', 'sets' => 3, 'reps_min' => 11, 'reps_max' => 12, 'rest_s' => 90],
            ['name' => 'Lever Seated Leg Curl', 'sets' => 3, 'reps_min' => 11, 'reps_max' => 15, 'rest_s' => 90],
            ['name' => 'Walking Lunge', 'sets' => 2, 'reps_min' => 20, 'reps_max' => 20, 'rest_s' => 90],
            ['name' => 'Lever Standing Calf Raise', 'sets' => 2, 'reps_min' => 11, 'reps_max' => 20, 'rest_s' => 60, 'from_lyfta' => true],
        ],
    ],
    'arme' => [
        'name' => 'Arme/Schultern', 'minutes' => 55, 'legs' => false,
        'exercises' => [
            ['name' => 'Lever Preacher Curl', 'sets' => 2, 'reps_min' => 6, 'reps_max' => 12, 'rest_s' => 90],
            ['name' => 'Dumbbell Standing Overhead Press', 'sets' => 2, 'reps_min' => 7, 'reps_max' => 12, 'rest_s' => 120],
            ['name' => 'Cable Single Arm Triceps Pushdown (Rope Attachment)', 'sets' => 2, 'reps_min' => 11, 'reps_max' => 11, 'rest_s' => 60],
            ['name' => 'Drag Curl', 'sets' => 2, 'reps_min' => 9, 'reps_max' => 11, 'rest_s' => 75],
            ['name' => 'Elbow Dips', 'sets' => 2, 'reps_min' => 12, 'reps_max' => 13, 'rest_s' => 90],
            ['name' => 'Push-up', 'sets' => 5, 'reps_min' => 20, 'reps_max' => 20, 'rest_s' => 60],
            ['name' => 'Pull-up', 'sets' => 5, 'reps_min' => 6, 'reps_max' => 6, 'rest_s' => 90],
        ],
    ],
    'brust' => [
        'name' => 'Brust/Rücken', 'minutes' => 45, 'legs' => false,
        'exercises' => [
            ['name' => 'Pull-up', 'sets' => 3, 'reps_min' => 7, 'reps_max' => 12, 'rest_s' => 120],
            ['name' => 'Lever Decline Chest Press', 'sets' => 3, 'reps_min' => 6, 'reps_max' => 15, 'rest_s' => 120],
            ['name' => 'Seated Row', 'sets' => 2, 'reps_min' => 9, 'reps_max' => 12, 'rest_s' => 90],
            ['name' => 'Cable Seated Chest Fly', 'sets' => 2, 'reps_min' => 7, 'reps_max' => 7, 'rest_s' => 75],
            ['name' => 'Cable Seated Wide-grip Row', 'sets' => 2, 'reps_min' => 10, 'reps_max' => 12, 'rest_s' => 90],
            ['name' => 'Lever Incline Chest Press', 'sets' => 2, 'reps_min' => 7, 'reps_max' => 10, 'rest_s' => 90],
        ],
    ],
];
