<?php
declare(strict_types=1);

/**
 * Update 14 (Etappe 1): Liste aller Datenarten, die die App kennt („Registry“).
 *
 * Ein Eintrag beschreibt eine Datenart vollständig:
 *   n      Name                          u    Einheit
 *   g      Gruppe (erholung, schlaf, herz, aktivitaet, koerper, leistung, sonstiges)
 *   agg    Tageswert aus Einzelwerten: sum | avg | last | min | max | derived (wird woanders berechnet)
 *   d      Nachkommastellen              fmt  num | min (Minuten → „7 h 24 min“) | clock (Stunde → „23:30“) | sec (Sekunden → „24:10“)
 *   better up = höher ist besser, down = niedriger ist besser, null = neutral
 *   chart  line | bar
 *   x      „Was bedeutet das?“ (kurz, sachlich, keine Diagnose)
 *   garmin [Kategorie, [Feldnamen …], Faktor]  – optional; daraus übernimmt GarminSync den Tageswert
 *   intra  Schlüssel des Verlaufs in d3_intraday (optional)
 *   by/to  Verknüpfungen „Beeinflusst von“ / „Beeinflusst“
 *   src    daily (d3_daily_metrics, Standard) | tk:<Spalte> (d3_tag_kennzahlen)
 *   opt    nur anzeigen, wenn in den Einstellungen eingeschaltet (z. B. Zyklusdaten)
 *
 * Neue Datenart = ein neuer Eintrag. Anzeige, Detailansicht, Tag-Ansicht, Tabelle, CSV-Export und Katalog
 * erscheinen dann automatisch, sobald Werte ankommen. Ohne Werte zeigt die App „Von Garmin nicht geliefert“.
 */
final class Metrics
{
    public const GROUPS = [
        'erholung' => 'Erholung', 'schlaf' => 'Schlaf', 'herz' => 'Herz und Atmung', 'aktivitaet' => 'Aktivität',
        'koerper' => 'Körperzusammensetzung', 'leistung' => 'Leistung', 'sonstiges' => 'Sonstiges',
    ];

    /** Felder, die Garmin in einer Tageszusammenfassung als „Sekunden“ liefert, werden in Minuten umgerechnet (Faktor 1/60) */
    private const MIN = 1 / 60;

    private static ?array $cache = null;

    /** Nach Freigabe eines neuen Garmin-Felds neu aufbauen */
    public static function reset(): void
    {
        self::$cache = null;
    }

    public static function all(): array
    {
        if (self::$cache !== null) return self::$cache;
        $all = [
            // ---------------------------------------------------------------- Erholung
            'readiness' => ['n' => 'Bereitschaft', 'u' => '', 'g' => 'erholung', 'agg' => 'derived', 'src' => 'tk:readiness', 'd' => 0, 'better' => 'up', 'chart' => 'line',
                'x' => 'Eigene Schätzung (0 bis 100) aus HRV, Ruhepuls, Schlaf und Trainingslast im Vergleich zu deinem Normalwert. Ohne KI berechnet.',
                'by' => ['hrv', 'resting_hr', 'sleep_min', 'training_load'], 'to' => []],
            'garmin_readiness' => ['n' => 'Training Readiness (Garmin)', 'u' => '', 'g' => 'erholung', 'agg' => 'last', 'd' => 0, 'better' => 'up', 'chart' => 'line',
                'x' => 'Wert, den deine Uhr selbst berechnet. Die genaue Formel kennt nur Garmin.', 'garmin' => ['readiness', ['score', 'trainingReadinessScore', 'value']]],
            'body_battery' => ['n' => 'Body Battery (Tagesschnitt)', 'u' => '', 'g' => 'erholung', 'agg' => 'avg', 'd' => 0, 'better' => 'up', 'chart' => 'line', 'intra' => 'body_battery',
                'x' => 'Garmins Energiewert von 0 bis 100. Lädt im Schlaf und in Ruhe, sinkt durch Stress und Bewegung.', 'by' => ['sleep_min', 'stress', 'training_load'], 'to' => []],
            'bb_start' => ['n' => 'Body Battery morgens', 'u' => '', 'g' => 'erholung', 'agg' => 'derived', 'd' => 0, 'better' => 'up', 'chart' => 'line', 'intra' => 'body_battery',
                'x' => 'Erster Body-Battery-Wert nach dem Aufwachen. Zeigt, wie gut die Nacht geladen hat.', 'by' => ['sleep_min', 'hrv'], 'to' => ['readiness']],
            'bb_max' => ['n' => 'Body Battery Höchstwert', 'u' => '', 'g' => 'erholung', 'agg' => 'max', 'd' => 0, 'better' => 'up', 'chart' => 'line',
                'x' => 'Höchster Body-Battery-Wert des Tages.', 'garmin' => ['body_battery', ['bodyBatteryHighestValue', 'bodyBatteryHighValue', 'highestValue']]],
            'bb_min' => ['n' => 'Body Battery Tiefstwert', 'u' => '', 'g' => 'erholung', 'agg' => 'min', 'd' => 0, 'better' => 'up', 'chart' => 'line',
                'x' => 'Niedrigster Body-Battery-Wert des Tages.', 'garmin' => ['body_battery', ['bodyBatteryLowestValue', 'bodyBatteryLowValue', 'lowestValue']]],
            'bb_charged' => ['n' => 'Body Battery geladen', 'u' => '', 'g' => 'erholung', 'agg' => 'last', 'd' => 0, 'better' => 'up', 'chart' => 'bar',
                'x' => 'Wie viele Punkte die Body Battery an diesem Tag aufgeladen hat (vor allem im Schlaf).', 'garmin' => ['daily', ['bodyBatteryChargedValue']]],
            'bb_drained' => ['n' => 'Body Battery verbraucht', 'u' => '', 'g' => 'erholung', 'agg' => 'last', 'd' => 0, 'better' => null, 'chart' => 'bar',
                'x' => 'Wie viele Punkte an diesem Tag verbraucht wurden (Stress, Bewegung).', 'garmin' => ['daily', ['bodyBatteryDrainedValue']]],
            'stress' => ['n' => 'Stress (Tagesschnitt)', 'u' => '', 'g' => 'erholung', 'agg' => 'avg', 'd' => 0, 'better' => 'down', 'chart' => 'line', 'intra' => 'stress',
                'x' => 'Garmins Stresswert 0 bis 100 aus der Herzfrequenzvariabilität. 0–25 Ruhe, 26–50 niedrig, 51–75 mittel, 76–100 hoch. Auch Sport und Koffein erhöhen ihn.',
                'by' => ['sleep_min', 'training_load'], 'to' => ['body_battery', 'sleep_min']],
            'stress_max' => ['n' => 'Stress Höchstwert', 'u' => '', 'g' => 'erholung', 'agg' => 'max', 'd' => 0, 'better' => 'down', 'chart' => 'line',
                'x' => 'Höchster Stresswert des Tages.', 'garmin' => ['daily', ['maxStressLevel']]],
            'stress_rest_min' => ['n' => 'Stress: Ruhe', 'u' => 'min', 'g' => 'erholung', 'agg' => 'last', 'd' => 0, 'fmt' => 'min', 'better' => 'up', 'chart' => 'bar',
                'x' => 'Minuten mit Stresswert 0 bis 25.', 'garmin' => ['daily', ['restStressDurationInSeconds'], self::MIN]],
            'stress_low_min' => ['n' => 'Stress: niedrig', 'u' => 'min', 'g' => 'erholung', 'agg' => 'last', 'd' => 0, 'fmt' => 'min', 'better' => null, 'chart' => 'bar',
                'x' => 'Minuten mit Stresswert 26 bis 50.', 'garmin' => ['daily', ['lowStressDurationInSeconds'], self::MIN]],
            'stress_med_min' => ['n' => 'Stress: mittel', 'u' => 'min', 'g' => 'erholung', 'agg' => 'last', 'd' => 0, 'fmt' => 'min', 'better' => 'down', 'chart' => 'bar',
                'x' => 'Minuten mit Stresswert 51 bis 75.', 'garmin' => ['daily', ['mediumStressDurationInSeconds'], self::MIN]],
            'stress_high_min' => ['n' => 'Stress: hoch', 'u' => 'min', 'g' => 'erholung', 'agg' => 'last', 'd' => 0, 'fmt' => 'min', 'better' => 'down', 'chart' => 'bar',
                'x' => 'Minuten mit Stresswert 76 bis 100.', 'garmin' => ['daily', ['highStressDurationInSeconds'], self::MIN]],
            'hrv' => ['n' => 'HRV (Nacht)', 'u' => 'ms', 'g' => 'erholung', 'agg' => 'avg', 'd' => 0, 'better' => 'up', 'chart' => 'line', 'intra' => 'hrv',
                'x' => 'Herzfrequenzvariabilität im Schlaf: wie stark der Abstand zwischen Herzschlägen schwankt. Höher als dein Normalwert spricht meist für gute Erholung. Nur mit dir selbst vergleichen.',
                'by' => ['sleep_min', 'training_load', 'stress'], 'to' => ['readiness']],
            'hrv_weekly' => ['n' => 'HRV 7-Tage-Schnitt', 'u' => 'ms', 'g' => 'erholung', 'agg' => 'last', 'd' => 0, 'better' => 'up', 'chart' => 'line',
                'x' => 'Durchschnitt der letzten 7 Nächte, von Garmin geliefert.', 'garmin' => ['hrv', ['weeklyAvg', 'hrvWeeklyAverage']]],
            'hrv_peak' => ['n' => 'HRV 5-Minuten-Höchstwert', 'u' => 'ms', 'g' => 'erholung', 'agg' => 'last', 'd' => 0, 'better' => 'up', 'chart' => 'line',
                'x' => 'Höchster 5-Minuten-Wert der Nacht.', 'garmin' => ['hrv', ['lastNight5MinHigh']]],
            'hrv_base_low' => ['n' => 'HRV Normalbereich unten (Garmin)', 'u' => 'ms', 'g' => 'erholung', 'agg' => 'last', 'd' => 0, 'better' => null, 'chart' => 'line',
                'x' => 'Untere Grenze deines Normalbereichs laut Garmin.', 'garmin' => ['hrv', ['baseline.balancedLow', 'balancedLow']]],
            'hrv_base_high' => ['n' => 'HRV Normalbereich oben (Garmin)', 'u' => 'ms', 'g' => 'erholung', 'agg' => 'last', 'd' => 0, 'better' => null, 'chart' => 'line',
                'x' => 'Obere Grenze deines Normalbereichs laut Garmin.', 'garmin' => ['hrv', ['baseline.balancedUpper', 'balancedUpper', 'balancedHigh']]],
            'skin_temp' => ['n' => 'Hauttemperatur-Abweichung', 'u' => '°C', 'g' => 'erholung', 'agg' => 'avg', 'd' => 1, 'better' => null, 'chart' => 'line',
                'x' => 'Abweichung der Hauttemperatur im Schlaf von deinem Normalwert. Schwankt auch durch Raumtemperatur und Bettdecke.',
                'garmin' => ['skin_temp', ['avgDeviationCelsius', 'skinTempDeviation', 'deviation', 'averageDeviation']]],

            // ---------------------------------------------------------------- Schlaf
            'sleep_min' => ['n' => 'Schlafdauer', 'u' => 'min', 'g' => 'schlaf', 'agg' => 'derived', 'd' => 0, 'fmt' => 'min', 'better' => 'up', 'chart' => 'bar',
                'x' => 'Geschlafene Zeit der Nacht vor diesem Tag (ohne Wachphasen).', 'by' => ['stress', 'training_load'], 'to' => ['hrv', 'resting_hr', 'bb_start', 'readiness', 'learn_pct']],
            'sleep_deep_min' => ['n' => 'Tiefschlaf', 'u' => 'min', 'g' => 'schlaf', 'agg' => 'derived', 'd' => 0, 'fmt' => 'min', 'better' => 'up', 'chart' => 'bar',
                'x' => 'Zeit im Tiefschlaf. Die Uhr schätzt die Phasen aus Puls und Bewegung.'],
            'sleep_core_min' => ['n' => 'Leichtschlaf', 'u' => 'min', 'g' => 'schlaf', 'agg' => 'derived', 'd' => 0, 'fmt' => 'min', 'better' => null, 'chart' => 'bar',
                'x' => 'Zeit im leichten Schlaf.'],
            'sleep_rem_min' => ['n' => 'REM-Schlaf', 'u' => 'min', 'g' => 'schlaf', 'agg' => 'derived', 'd' => 0, 'fmt' => 'min', 'better' => 'up', 'chart' => 'bar',
                'x' => 'Zeit im REM-Schlaf (Traumschlaf).'],
            'sleep_awake_min' => ['n' => 'Wach in der Nacht', 'u' => 'min', 'g' => 'schlaf', 'agg' => 'derived', 'd' => 0, 'fmt' => 'min', 'better' => 'down', 'chart' => 'bar',
                'x' => 'Wachphasen zwischen Einschlafen und Aufstehen.'],
            'sleep_bedtime' => ['n' => 'Einschlafzeit', 'u' => 'Uhr', 'g' => 'schlaf', 'agg' => 'derived', 'd' => 2, 'fmt' => 'clock', 'better' => null, 'chart' => 'line',
                'x' => 'Uhrzeit des Einschlafens.'],
            'sleep_wake' => ['n' => 'Aufwachzeit', 'u' => 'Uhr', 'g' => 'schlaf', 'agg' => 'derived', 'd' => 2, 'fmt' => 'clock', 'better' => null, 'chart' => 'line',
                'x' => 'Uhrzeit des letzten Aufwachens.'],
            'sleep_score' => ['n' => 'Schlafscore (Garmin)', 'u' => '', 'g' => 'schlaf', 'agg' => 'last', 'd' => 0, 'better' => 'up', 'chart' => 'line',
                'x' => 'Garmins Bewertung der Nacht (0 bis 100).'],
            'sleep_stress' => ['n' => 'Stress im Schlaf', 'u' => '', 'g' => 'schlaf', 'agg' => 'last', 'd' => 0, 'better' => 'down', 'chart' => 'line',
                'x' => 'Durchschnittlicher Stresswert während des Schlafs.', 'garmin' => ['sleep', ['avgSleepStress', 'averageStressLevel', 'sleepStress']]],
            'sleep_restless' => ['n' => 'Unruhige Momente', 'u' => '', 'g' => 'schlaf', 'agg' => 'last', 'd' => 0, 'better' => 'down', 'chart' => 'bar',
                'x' => 'Wie oft die Uhr im Schlaf Bewegung erkannt hat.', 'garmin' => ['sleep', ['restlessMomentsCount', 'restlessMoments']]],
            'sleep_need_min' => ['n' => 'Schlafbedarf (Garmin)', 'u' => 'min', 'g' => 'schlaf', 'agg' => 'last', 'd' => 0, 'fmt' => 'min', 'better' => null, 'chart' => 'line',
                'x' => 'Wie viel Schlaf Garmin für diese Nacht empfohlen hat.', 'garmin' => ['sleep', ['sleepNeed.actual', 'sleepNeedInMinutes', 'sleepNeed']]],
            'nap_min' => ['n' => 'Nickerchen', 'u' => 'min', 'g' => 'schlaf', 'agg' => 'sum', 'd' => 0, 'fmt' => 'min', 'better' => null, 'chart' => 'bar',
                'x' => 'Schlaf am Tag (Nickerchen), zählt nicht zur Nacht.'],
            'sleep_resp' => ['n' => 'Atmung im Schlaf', 'u' => '/min', 'g' => 'schlaf', 'agg' => 'last', 'd' => 1, 'better' => null, 'chart' => 'line',
                'x' => 'Durchschnittliche Atemzüge pro Minute im Schlaf.', 'garmin' => ['sleep', ['avgSleepRespirationValue', 'averageRespirationValue', 'avgRespiration']]],
            'sleep_spo2' => ['n' => 'SpO2 im Schlaf', 'u' => '%', 'g' => 'schlaf', 'agg' => 'last', 'd' => 0, 'better' => 'up', 'chart' => 'line',
                'x' => 'Durchschnittliche Sauerstoffsättigung im Schlaf (Schätzung der Uhr).', 'garmin' => ['sleep', ['avgSpO2', 'averageSpO2Value', 'avgSleepSpo2']]],

            // ---------------------------------------------------------------- Herz und Atmung
            'resting_hr' => ['n' => 'Ruhepuls', 'u' => 'bpm', 'g' => 'herz', 'agg' => 'avg', 'd' => 0, 'better' => 'down', 'chart' => 'line',
                'x' => 'Niedrigster stabiler Puls in Ruhe. Liegt er einige Schläge über deinem Normalwert, kann das an harter Belastung, wenig Schlaf, Alkohol oder einem Infekt liegen.',
                'by' => ['training_load', 'sleep_min'], 'to' => ['readiness']],
            'hr_avg' => ['n' => 'Puls Tagesschnitt', 'u' => 'bpm', 'g' => 'herz', 'agg' => 'derived', 'd' => 0, 'better' => null, 'chart' => 'line', 'intra' => 'hr',
                'x' => 'Durchschnittlicher Puls über den Tag.', 'garmin' => ['daily', ['averageHeartRateInBeatsPerMinute']]],
            'hr_min' => ['n' => 'Puls Tiefstwert', 'u' => 'bpm', 'g' => 'herz', 'agg' => 'derived', 'd' => 0, 'better' => null, 'chart' => 'line',
                'x' => 'Niedrigster Puls des Tages.', 'garmin' => ['daily', ['minHeartRateInBeatsPerMinute']]],
            'hr_max' => ['n' => 'Puls Höchstwert', 'u' => 'bpm', 'g' => 'herz', 'agg' => 'derived', 'd' => 0, 'better' => null, 'chart' => 'line',
                'x' => 'Höchster Puls des Tages.', 'garmin' => ['daily', ['maxHeartRateInBeatsPerMinute']]],
            'spo2' => ['n' => 'SpO2 (Blutsauerstoff)', 'u' => '%', 'g' => 'herz', 'agg' => 'avg', 'd' => 0, 'better' => 'up', 'chart' => 'line', 'intra' => 'spo2',
                'x' => 'Geschätzte Sauerstoffsättigung des Blutes. Uhren messen das ungenauer als ein Fingerclip. Einzelne niedrige Werte sind oft Messfehler.'],
            'spo2_min' => ['n' => 'SpO2 Tiefstwert', 'u' => '%', 'g' => 'herz', 'agg' => 'min', 'd' => 0, 'better' => 'up', 'chart' => 'line',
                'x' => 'Niedrigster gemessener SpO2-Wert.', 'garmin' => ['spo2', ['lowestSpO2', 'minSpo2', 'lowestSpo2Value']]],
            'resp_rate' => ['n' => 'Atemfrequenz', 'u' => '/min', 'g' => 'herz', 'agg' => 'avg', 'd' => 1, 'better' => null, 'chart' => 'line', 'intra' => 'resp_rate',
                'x' => 'Atemzüge pro Minute. Ändert sich im Alltag wenig, deshalb fallen Abweichungen auf.'],

            // ---------------------------------------------------------------- Aktivität
            'steps' => ['n' => 'Schritte', 'u' => '', 'g' => 'aktivitaet', 'agg' => 'sum', 'd' => 0, 'better' => 'up', 'chart' => 'bar', 'intra' => 'steps_15',
                'x' => 'Schritte des Tages.', 'to' => ['sleep_min']],
            'distance_km' => ['n' => 'Distanz (Tag)', 'u' => 'km', 'g' => 'aktivitaet', 'agg' => 'sum', 'd' => 1, 'better' => 'up', 'chart' => 'bar',
                'x' => 'Zurückgelegte Strecke des ganzen Tages.', 'garmin' => ['daily', ['distanceInMeters'], 0.001]],
            'floors' => ['n' => 'Etagen', 'u' => '', 'g' => 'aktivitaet', 'agg' => 'sum', 'd' => 0, 'better' => 'up', 'chart' => 'bar',
                'x' => 'Gestiegene Etagen (je etwa 3 Höhenmeter).', 'garmin' => ['daily', ['floorsClimbed']]],
            'active_kcal' => ['n' => 'Aktive Kalorien', 'u' => 'kcal', 'g' => 'aktivitaet', 'agg' => 'sum', 'd' => 0, 'better' => null, 'chart' => 'bar',
                'x' => 'Kalorien durch Bewegung (Schätzung der Uhr).'],
            'basal_kcal' => ['n' => 'Ruhe-Kalorien', 'u' => 'kcal', 'g' => 'aktivitaet', 'agg' => 'sum', 'd' => 0, 'better' => null, 'chart' => 'bar',
                'x' => 'Grundumsatz: Kalorien, die der Körper in Ruhe verbraucht.'],
            'int_mod_min' => ['n' => 'Intensitätsminuten moderat', 'u' => 'min', 'g' => 'aktivitaet', 'agg' => 'sum', 'd' => 0, 'better' => 'up', 'chart' => 'bar',
                'x' => 'Minuten mit mäßiger Anstrengung.', 'garmin' => ['daily', ['moderateIntensityDurationInSeconds'], self::MIN]],
            'int_vig_min' => ['n' => 'Intensitätsminuten intensiv', 'u' => 'min', 'g' => 'aktivitaet', 'agg' => 'sum', 'd' => 0, 'better' => 'up', 'chart' => 'bar',
                'x' => 'Minuten mit hoher Anstrengung. Garmin zählt sie doppelt.', 'garmin' => ['daily', ['vigorousIntensityDurationInSeconds'], self::MIN]],
            'exercise_min' => ['n' => 'Intensitätsminuten (gewichtet)', 'u' => 'min', 'g' => 'aktivitaet', 'agg' => 'sum', 'd' => 0, 'better' => 'up', 'chart' => 'bar',
                'x' => 'Moderat plus doppelt intensiv, wie Garmin es zählt. Empfehlung der WHO: 150 pro Woche.'],
            'training_min' => ['n' => 'Trainingszeit', 'u' => 'min', 'g' => 'aktivitaet', 'agg' => 'derived', 'd' => 0, 'fmt' => 'min', 'better' => null, 'chart' => 'bar',
                'x' => 'Summe aller Trainings des Tages (doppelte Aufzeichnungen nur einmal gezählt).'],
            'training_load' => ['n' => 'Trainingslast', 'u' => 'Punkte', 'g' => 'aktivitaet', 'agg' => 'derived', 'd' => 0, 'better' => null, 'chart' => 'bar',
                'x' => 'Eigene Rechnung: Dauer mal Anstrengung (aus dem Puls). Garmins eigener Wert heißt dort „Trainingsbelastung“ und ist anders skaliert.',
                'by' => [], 'to' => ['hrv', 'resting_hr', 'readiness', 'bb_start']],
            'workouts' => ['n' => 'Trainings', 'u' => '', 'g' => 'aktivitaet', 'agg' => 'derived', 'd' => 0, 'better' => null, 'chart' => 'bar', 'x' => 'Anzahl Trainings am Tag.'],
            'run_km' => ['n' => 'Lauf-Kilometer', 'u' => 'km', 'g' => 'aktivitaet', 'agg' => 'derived', 'd' => 1, 'better' => 'up', 'chart' => 'bar', 'x' => 'Gelaufene Kilometer.'],
            'strength_min' => ['n' => 'Krafttraining', 'u' => 'min', 'g' => 'aktivitaet', 'agg' => 'derived', 'd' => 0, 'fmt' => 'min', 'better' => null, 'chart' => 'bar', 'x' => 'Minuten Krafttraining.'],
            'yoga_min' => ['n' => 'Mobility und Yoga', 'u' => 'min', 'g' => 'aktivitaet', 'agg' => 'derived', 'd' => 0, 'fmt' => 'min', 'better' => null, 'chart' => 'bar', 'x' => 'Minuten Mobility und Yoga.'],
            'steps_goal' => ['n' => 'Schrittziel (Garmin)', 'u' => '', 'g' => 'sonstiges', 'agg' => 'last', 'd' => 0, 'better' => null, 'chart' => 'line',
                'x' => 'Tagesziel für Schritte, das die Uhr gesetzt hat.', 'garmin' => ['daily', ['stepsGoal']]],
            'floors_goal' => ['n' => 'Etagenziel (Garmin)', 'u' => '', 'g' => 'sonstiges', 'agg' => 'last', 'd' => 0, 'better' => null, 'chart' => 'line',
                'x' => 'Tagesziel für Etagen.', 'garmin' => ['daily', ['floorsClimbedGoal']]],

            // ---------------------------------------------------------------- Körperzusammensetzung
            'weight' => ['n' => 'Gewicht', 'u' => 'kg', 'g' => 'koerper', 'agg' => 'last', 'd' => 1, 'better' => null, 'chart' => 'line', 'x' => 'Gewicht (letzte Messung des Tages).'],
            'body_fat' => ['n' => 'Körperfett', 'u' => '%', 'g' => 'koerper', 'agg' => 'last', 'd' => 1, 'better' => null, 'chart' => 'line',
                'x' => 'Körperfettanteil laut Waage. Waagen mit Strommessung schwanken je nach Wasserhaushalt um mehrere Prozentpunkte.'],
            'muscle_kg' => ['n' => 'Muskelmasse', 'u' => 'kg', 'g' => 'koerper', 'agg' => 'last', 'd' => 1, 'better' => null, 'chart' => 'line',
                'x' => 'Muskelmasse laut Waage (Schätzung).', 'garmin' => ['weight', ['muscleMassInGrams'], 0.001]],
            'bmi' => ['n' => 'BMI', 'u' => '', 'g' => 'koerper', 'agg' => 'last', 'd' => 1, 'better' => null, 'chart' => 'line',
                'x' => 'Gewicht durch Größe zum Quadrat. Sagt bei Sportlern mit viel Muskulatur wenig aus.', 'garmin' => ['weight', ['bmi']]],
            'body_water' => ['n' => 'Körperwasser', 'u' => '%', 'g' => 'koerper', 'agg' => 'last', 'd' => 1, 'better' => null, 'chart' => 'line',
                'x' => 'Wasseranteil laut Waage.', 'garmin' => ['weight', ['bodyWaterInPercent']]],
            'hydration_ml' => ['n' => 'Getrunken (Garmin)', 'u' => 'ml', 'g' => 'koerper', 'agg' => 'sum', 'd' => 0, 'better' => null, 'chart' => 'bar',
                'x' => 'In Garmin Connect eingetragene Trinkmenge.', 'garmin' => ['hydration', ['valueInML', 'hydrationInML', 'intakeInML']]],
            'cycle_day' => ['n' => 'Zyklustag', 'u' => '', 'g' => 'koerper', 'agg' => 'last', 'd' => 0, 'better' => null, 'chart' => 'line', 'opt' => 'cycle',
                'x' => 'Tag im Zyklus, nur wenn du die Anzeige eingeschaltet hast.', 'garmin' => ['cycle', ['dayInCycle', 'cycleDay']]],

            // ---------------------------------------------------------------- Leistung
            'vo2max' => ['n' => 'VO2max', 'u' => 'ml/kg/min', 'g' => 'leistung', 'agg' => 'last', 'd' => 1, 'better' => 'up', 'chart' => 'line',
                'x' => 'Geschätzte maximale Sauerstoffaufnahme, ein Maß für die Ausdauer. Die Uhr schätzt sie aus Läufen mit Puls und Tempo.', 'to' => ['fitness_age']],
            'fitness_age' => ['n' => 'Fitness-Alter (Garmin)', 'u' => 'Jahre', 'g' => 'leistung', 'agg' => 'last', 'd' => 0, 'better' => 'down', 'chart' => 'line',
                'x' => 'Garmins Schätzung aus VO2max und weiteren Werten. Die App rechnet zusätzlich selbst (Körper › Fitness-Alter).', 'by' => ['vo2max', 'resting_hr']],
            'acwr' => ['n' => 'Belastungsverhältnis (akut/chronisch)', 'u' => '', 'g' => 'leistung', 'agg' => 'derived', 'src' => 'tk:ramp', 'd' => 2, 'better' => null, 'chart' => 'line',
                'x' => 'Trainingslast der letzten 7 Tage geteilt durch den Schnitt der letzten 4 Wochen. 0,8 bis 1,3 gilt als gleichmäßige Steigerung, über 1,5 als sprunghaft.',
                'by' => ['training_load'], 'to' => ['readiness']],
            'load_acute' => ['n' => 'Last 7 Tage', 'u' => 'Punkte', 'g' => 'leistung', 'agg' => 'derived', 'src' => 'tk:load_acute', 'd' => 0, 'better' => null, 'chart' => 'line',
                'x' => 'Summe der Trainingslast der letzten 7 Tage.'],
            'load_chronic' => ['n' => 'Last 4-Wochen-Schnitt', 'u' => 'Punkte', 'g' => 'leistung', 'agg' => 'derived', 'src' => 'tk:load_chronic', 'd' => 0, 'better' => null, 'chart' => 'line',
                'x' => 'Durchschnittliche Wochenlast der letzten 4 Wochen.'],
            'sleep_debt_min' => ['n' => 'Schlafschuld (14 Nächte)', 'u' => 'min', 'g' => 'schlaf', 'agg' => 'derived', 'src' => 'tk:sleep_debt_min', 'd' => 0, 'fmt' => 'min', 'better' => 'down', 'chart' => 'line',
                'x' => 'Fehlender Schlaf gegenüber deinem Ziel, summiert über 14 Nächte. Nächte ohne Daten zählen nicht.'],
            'training_status' => ['n' => 'Trainingszustand (Garmin)', 'u' => '', 'g' => 'leistung', 'agg' => 'last', 'd' => 0, 'better' => null, 'chart' => 'line',
                'x' => 'Garmins Einordnung (z. B. produktiv, erholend). Als Zahl gespeichert, Bedeutung siehe Tag-Ansicht.', 'garmin' => ['training_status', ['trainingStatus', 'trainingStatusCode']]],
            'perf_condition' => ['n' => 'Leistungszustand (Garmin)', 'u' => '', 'g' => 'leistung', 'agg' => 'last', 'd' => 0, 'better' => 'up', 'chart' => 'line',
                'x' => 'Garmins Vergleich deiner aktuellen Form mit deinem Durchschnitt (−20 bis +20).', 'garmin' => ['activities', ['performanceCondition', 'endPerformanceCondition']]],
            'lactate_hr' => ['n' => 'Laktatschwelle Puls', 'u' => 'bpm', 'g' => 'leistung', 'agg' => 'last', 'd' => 0, 'better' => null, 'chart' => 'line',
                'x' => 'Puls an deiner Laktatschwelle (Schätzung der Uhr).', 'garmin' => ['lactate', ['lactateThresholdHeartRate', 'heartRate']]],
            'lactate_pace' => ['n' => 'Laktatschwelle Tempo', 'u' => 'min/km', 'g' => 'leistung', 'agg' => 'last', 'd' => 0, 'fmt' => 'sec', 'better' => 'down', 'chart' => 'line',
                'x' => 'Tempo an deiner Laktatschwelle, als Zeit pro Kilometer.', 'garmin' => ['lactate', ['lactateThresholdPaceInSecondsPerKm', 'paceSecondsPerKm']]],
            'race_5k' => ['n' => 'Prognose 5 km', 'u' => '', 'g' => 'leistung', 'agg' => 'last', 'd' => 0, 'fmt' => 'sec', 'better' => 'down', 'chart' => 'line',
                'x' => 'Garmins Laufzeit-Prognose für 5 km.', 'garmin' => ['race', ['raceTime5K', 'time5K', 'fiveKPrediction']]],
            'race_10k' => ['n' => 'Prognose 10 km', 'u' => '', 'g' => 'leistung', 'agg' => 'last', 'd' => 0, 'fmt' => 'sec', 'better' => 'down', 'chart' => 'line',
                'x' => 'Garmins Laufzeit-Prognose für 10 km.', 'garmin' => ['race', ['raceTime10K', 'time10K', 'tenKPrediction']]],
            'race_hm' => ['n' => 'Prognose Halbmarathon', 'u' => '', 'g' => 'leistung', 'agg' => 'last', 'd' => 0, 'fmt' => 'sec', 'better' => 'down', 'chart' => 'line',
                'x' => 'Garmins Laufzeit-Prognose für 21,1 km.', 'garmin' => ['race', ['raceTimeHalf', 'timeHalfMarathon', 'halfMarathonPrediction']]],

            // ---------------------------------------------------------------- Sonstiges
            'device_battery' => ['n' => 'Akku der Uhr', 'u' => '%', 'g' => 'sonstiges', 'agg' => 'last', 'd' => 0, 'better' => null, 'chart' => 'line',
                'x' => 'Akkustand der Uhr beim letzten Abgleich.', 'garmin' => ['device', ['batteryLevel', 'batteryPercent']]],
            'wear_min' => ['n' => 'Tragezeit', 'u' => 'min', 'g' => 'sonstiges', 'agg' => 'last', 'd' => 0, 'fmt' => 'min', 'better' => null, 'chart' => 'bar',
                'x' => 'Wie lange die Uhr am Handgelenk war. Unter 20 Stunden sind Tageswerte oft unvollständig.', 'garmin' => ['daily', ['wellnessWearTimeInSeconds', 'wearTimeInSeconds'], self::MIN]],

            // ---------------------------------------------------------------- Lernen (für Verknüpfungen; kommt aus dem Lern-Tab)
            'learn_min' => ['n' => 'Lernzeit', 'u' => 'min', 'g' => 'sonstiges', 'agg' => 'derived', 'd' => 0, 'fmt' => 'min', 'better' => 'up', 'chart' => 'bar', 'learn' => true, 'src' => 'learn',
                'x' => 'Erledigte Lernblöcke aus dem Lern-Tab.'],
            'learn_pct' => ['n' => 'Testergebnis (Lernen)', 'u' => '%', 'g' => 'sonstiges', 'agg' => 'derived', 'd' => 0, 'better' => 'up', 'chart' => 'line', 'learn' => true, 'src' => 'learn',
                'x' => 'Anteil richtiger Antworten in Tests und Wiederholungen des Tages (ab 5 Antworten).', 'by' => ['sleep_min', 'hrv']],
        ];
        // Update 15: von dir freigegebene neue Garmin-Felder (Einstellungen > Garmin > Vollständigkeit > Neue Felder)
        foreach ((array)(class_exists('Settings') ? Settings::get('garmin_custom_metrics', []) : []) as $k => $c) {
            if (!is_array($c) || empty($c['path']) || empty($c['dtype']) || isset($all[$k])) continue;
            $all[$k] = ['n' => (string)$c['n'], 'u' => (string)($c['u'] ?? ''), 'g' => 'sonstiges', 'agg' => 'last', 'd' => 1, 'chart' => 'line', 'custom' => true,
                'x' => 'Von dir freigegebenes Garmin-Feld „' . $c['path'] . '“. Die App zeigt den Wert so, wie Garmin ihn liefert.', 'garmin' => [(string)$c['dtype'], [(string)$c['path']]]];
        }
        foreach ($all as $k => &$m) {
            $m += ['u' => '', 'd' => 0, 'fmt' => 'num', 'better' => null, 'chart' => 'line', 'by' => [], 'to' => [], 'src' => 'daily', 'x' => ''];
            $m['key'] = $k;
        }
        unset($m);
        return self::$cache = $all;
    }

    /** Bedeutung von Zahlencodes (Garmin liefert manche Werte als Wort) */
    public const CODES = ['training_status' => [0 => 'kein Status', 1 => 'Formverlust', 2 => 'Erholung', 3 => 'Erhaltend', 4 => 'Produktiv', 5 => 'Höchstform', 6 => 'Überlastung', 7 => 'Unproduktiv', 8 => 'Angespannt']];

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /** Tageswerte, die der Aggregator aus Einzelwerten (d3_health_samples) bildet */
    public static function byAgg(string $agg): array
    {
        return array_keys(array_filter(self::all(), fn($m) => $m['agg'] === $agg && $m['src'] === 'daily' && empty($m['learn'])));
    }

    /** Garmin-Zuordnungen je Kategorie: [Kategorie => [[Schlüssel, Felder, Faktor], …]] */
    public static function garminMap(): array
    {
        $out = [];
        foreach (self::all() as $k => $m) {
            if (empty($m['garmin'])) continue;
            [$cat, $fields] = $m['garmin'];
            $out[$cat][] = [$k, $fields, (float)($m['garmin'][2] ?? 1.0)];
        }
        return $out;
    }

    /** Wert lesbar machen (Server-Seite, z. B. für Befunde und CSV) */
    public static function format(string $key, ?float $v): string
    {
        if ($v === null) return '–';
        if (isset(self::CODES[$key][(int)$v])) return self::CODES[$key][(int)$v];
        $m = self::get($key) ?? ['fmt' => 'num', 'd' => 1, 'u' => ''];
        switch ($m['fmt']) {
            case 'min': $t = (int)round($v); return intdiv($t, 60) ? intdiv($t, 60) . ' h ' . sprintf('%02d', $t % 60) . ' min' : $t . ' min';
            case 'clock': $h = fmod($v, 24); return sprintf('%02d:%02d', (int)floor($h), (int)round(($h - floor($h)) * 60) % 60);
            case 'sec': $s = (int)round($v); return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
        }
        return number_format($v, (int)$m['d'], ',', '.') . ($m['u'] !== '' ? ' ' . $m['u'] : '');
    }

    /** Für den Browser: alles außer den Garmin-Feldnamen */
    public static function forClient(): array
    {
        $out = [];
        foreach (self::all() as $k => $m) {
            $out[$k] = ['key' => $k, 'n' => $m['n'], 'u' => $m['u'], 'g' => $m['g'], 'd' => $m['d'], 'fmt' => $m['fmt'], 'better' => $m['better'], 'chart' => $m['chart'],
                'x' => $m['x'], 'by' => $m['by'], 'to' => $m['to'], 'opt' => $m['opt'] ?? null, 'intra' => $m['intra'] ?? null, 'codes' => self::CODES[$k] ?? null, 'src' => $m['src']];
        }
        return $out;
    }
}
