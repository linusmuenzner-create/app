-- dirks3n – Datenbankschema (MySQL 5.7+ / MariaDB 10.3+)
-- Einmalig in phpMyAdmin ausführen (Reiter "SQL" → Inhalt einfügen → OK).
-- Alle Tabellen haben das Präfix "d3_", damit sie sich nicht mit anderen Tabellen mischen.

SET NAMES utf8mb4;

-- Benutzer (es gibt nur dich, aber sauber als Tabelle)
CREATE TABLE IF NOT EXISTS d3_users (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username      VARCHAR(60)  NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fehlgeschlagene Logins (Schutz gegen Passwort-Raten)
CREATE TABLE IF NOT EXISTS d3_login_attempts (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip_hash      CHAR(64)     NOT NULL,
  attempted_at DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY idx_time (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Einstellungen / Profil (Schlüssel → JSON-Wert)
CREATE TABLE IF NOT EXISTS d3_settings (
  k          VARCHAR(64) NOT NULL,
  v          MEDIUMTEXT  NOT NULL,
  updated_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (k)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rohdaten aus Apple Health (und später Garmin/Google über Apple Health)
-- Eine Zeile = ein Messwert. Doppelte Übertragungen werden über den UNIQUE-Schlüssel erkannt.
CREATE TABLE IF NOT EXISTS d3_health_samples (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  metric     VARCHAR(40)  NOT NULL,           -- z. B. hrv, resting_hr, steps, sleep
  source     VARCHAR(60)  NOT NULL DEFAULT '', -- Quell-App (falls übertragen)
  start_at   DATETIME     NOT NULL,
  end_at     DATETIME     NOT NULL,
  value      DOUBLE       NULL,               -- Zahlenwert
  text_value VARCHAR(40)  NOT NULL DEFAULT '', -- z. B. Schlafphase "deep"
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sample (metric, source, start_at, end_at, text_value),
  KEY idx_metric_time (metric, start_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Trainings (aus Apple Health; Google Health / Garmin schreiben dorthin)
CREATE TABLE IF NOT EXISTS d3_workouts (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  source       VARCHAR(60)  NOT NULL DEFAULT '',
  activity     VARCHAR(80)  NOT NULL,
  category     VARCHAR(20)  NOT NULL DEFAULT 'other', -- strength, cardio, hiit, mobility, walk, other
  start_at     DATETIME     NOT NULL,
  end_at       DATETIME     NOT NULL,
  duration_min DOUBLE       NOT NULL DEFAULT 0,
  energy_kcal  DOUBLE       NULL,
  distance_km  DOUBLE       NULL,
  avg_hr       DOUBLE       NULL,
  details_json MEDIUMTEXT   NULL,                   -- z. B. Splits, Zonen (falls vorhanden)
  load_score   DOUBLE       NOT NULL DEFAULT 0,       -- berechnete Belastung
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_workout (start_at, activity),
  KEY idx_start (start_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tageswerte (aus den Rohdaten berechnet) – Grundlage für Diagramme
CREATE TABLE IF NOT EXISTS d3_daily_metrics (
  day    DATE        NOT NULL,
  metric VARCHAR(40) NOT NULL,
  value  DOUBLE      NOT NULL,
  PRIMARY KEY (day, metric),
  KEY idx_metric_day (metric, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tägliche Trainingsentscheidung
CREATE TABLE IF NOT EXISTS d3_decisions (
  day          DATE         NOT NULL,
  readiness    INT          NULL,
  train        TINYINT(1)   NOT NULL DEFAULT 0,
  kind         VARCHAR(40)  NOT NULL,
  focus        VARCHAR(160) NOT NULL DEFAULT '',
  intensity    VARCHAR(20)  NOT NULL DEFAULT '',
  duration_min INT          NOT NULL DEFAULT 0,
  time_hint    VARCHAR(120) NOT NULL DEFAULT '',
  reasoning    TEXT         NOT NULL,
  details_json MEDIUMTEXT   NULL,
  engine       VARCHAR(10)  NOT NULL DEFAULT 'rules', -- 'ai' oder 'rules'
  revisions    INT          NOT NULL DEFAULT 0,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kalendertermine (ICS-Import, selbst eingetragen oder vom Coach im Chat)
CREATE TABLE IF NOT EXISTS d3_calendar_events (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  origin     VARCHAR(20)  NOT NULL DEFAULT 'ics', -- 'ics' (importiert), 'app' (selbst eingetragen), 'coach' (vom Coach)
  uid        VARCHAR(255) NOT NULL,
  title      VARCHAR(255) NOT NULL DEFAULT '',
  location   VARCHAR(255) NOT NULL DEFAULT '',
  start_at   DATETIME     NOT NULL,
  end_at     DATETIME     NOT NULL,
  all_day    TINYINT(1)   NOT NULL DEFAULT 0,
  category   VARCHAR(20)  NOT NULL DEFAULT 'termin', -- termin | football_training | football_match | sport | other
  notes      VARCHAR(500) NOT NULL DEFAULT '',
  repeat_weekly TINYINT(1) NOT NULL DEFAULT 0,       -- 1 = wiederholt sich (Regel in repeat_rule)
  repeat_rule   VARCHAR(10) NOT NULL DEFAULT '',     -- daily | weekly | biweekly | monthly | yearly
  repeat_until  DATE      NULL,
  reminder_min  INT       NULL,                      -- Erinnerung x Minuten vorher (NULL = keine)
  travel_min    INT       NOT NULL DEFAULT 0,        -- Wegzeit vorher (Minuten)
  fixed         TINYINT(1) NOT NULL DEFAULT 0,       -- 1 = wird nie automatisch verschoben (Update 9)
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_event (origin, uid, start_at),
  KEY idx_start (start_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- KI-Kosten (für die Monatsobergrenze)
CREATE TABLE IF NOT EXISTS d3_ai_usage (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  purpose       VARCHAR(40)  NOT NULL,
  model         VARCHAR(60)  NOT NULL,
  input_tokens  INT          NOT NULL DEFAULT 0,
  output_tokens INT          NOT NULL DEFAULT 0,
  cache_read    INT          NOT NULL DEFAULT 0,
  cache_write   INT          NOT NULL DEFAULT 0,
  cost_usd      DECIMAL(10,6) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Protokoll der Datenübertragungen (für "Letzte Synchronisation")
CREATE TABLE IF NOT EXISTS d3_sync_log (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  received_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  kind        VARCHAR(20)  NOT NULL,   -- 'health', 'calendar', 'cron'
  items       INT          NOT NULL DEFAULT 0,
  info        VARCHAR(500) NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  KEY idx_kind_time (kind, received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Fitbit / Google Health (seit Update 002) =====

-- Google-Zugang (Tokens werden VERSCHLÜSSELT gespeichert)
CREATE TABLE IF NOT EXISTS d3_oauth_tokens (
  provider      VARCHAR(20)  NOT NULL,              -- 'google'
  access_token  TEXT         NULL,                  -- verschlüsselt
  refresh_token TEXT         NULL,                  -- verschlüsselt
  expires_at    DATETIME     NULL,
  scopes        TEXT         NULL,
  account_id    VARCHAR(64)  NOT NULL DEFAULT '',   -- healthUserId von Google
  status        VARCHAR(20)  NOT NULL DEFAULT 'connected', -- connected | reauth
  last_error    VARCHAR(500) NOT NULL DEFAULT '',
  connected_at  DATETIME     NULL,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (provider)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Einmal-Codes für den Google-Login (10 Minuten gültig)
CREATE TABLE IF NOT EXISTS d3_oauth_states (
  state         CHAR(64)     NOT NULL,
  code_verifier VARCHAR(128) NOT NULL,
  created_at    DATETIME     NOT NULL,
  PRIMARY KEY (state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Abruf-Fortschritt je Datenart (für das Nachladen früherer Tage)
CREATE TABLE IF NOT EXISTS d3_google_sync (
  data_type     VARCHAR(40)  NOT NULL,
  backfill_from DATE         NULL,                  -- ältester bereits geladener Tag
  last_sync_at  DATETIME     NULL,
  last_error    VARCHAR(500) NOT NULL DEFAULT '',
  PRIMARY KEY (data_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Herzfrequenz minutengenau (Ø / min / max je Minute)
CREATE TABLE IF NOT EXISTS d3_heart_rate (
  ts      DATETIME NOT NULL,   -- Beginn der Minute (Ortszeit)
  bpm_avg DOUBLE   NOT NULL,
  bpm_min DOUBLE   NOT NULL,
  bpm_max DOUBLE   NOT NULL,
  PRIMARY KEY (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Ziel-Chat (seit Update 004) =====

-- Chat-Verläufe (Ziel-Chat, später auch Coach)
CREATE TABLE IF NOT EXISTS d3_chat_messages (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  thread     VARCHAR(20)  NOT NULL,            -- 'goals' | 'coach'
  role       VARCHAR(12)  NOT NULL,            -- 'user' | 'assistant'
  content    TEXT         NOT NULL,
  meta_json  MEDIUMTEXT   NULL,                -- z. B. vorgeschlagene Ziele
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_thread (thread, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Strukturierte Ziele
CREATE TABLE IF NOT EXISTS d3_goals (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  status     VARCHAR(12)  NOT NULL DEFAULT 'active', -- active | archived
  category   VARCHAR(20)  NOT NULL,                  -- strength | muscle | running_speed | endurance | fat_loss | health | other
  title      VARCHAR(160) NOT NULL,
  metric     VARCHAR(120) NOT NULL DEFAULT '',       -- z. B. "5-km-Zeit"
  target     VARCHAR(80)  NOT NULL DEFAULT '',       -- z. B. "unter 20:00 min"
  baseline   VARCHAR(80)  NOT NULL DEFAULT '',       -- z. B. "aktuell 23:30 min"
  deadline   DATE         NULL,
  priority   TINYINT      NOT NULL DEFAULT 2,        -- 1 = wichtigstes Ziel
  notes      VARCHAR(500) NOT NULL DEFAULT '',
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  archived_at DATETIME    NULL,
  PRIMARY KEY (id),
  KEY idx_status (status, priority)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Feine Tagesverläufe (stündliche Schritte/Kalorien) =====

CREATE TABLE IF NOT EXISTS d3_intraday (
  metric VARCHAR(30) NOT NULL,   -- steps_hour | active_kcal_hour
  ts     DATETIME    NOT NULL,   -- Beginn der Stunde (Ortszeit)
  value  DOUBLE      NOT NULL,
  PRIMARY KEY (metric, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Lyfta (Krafttraining) =====

-- Übungen aus Lyfta (deine ausgeführten + gesuchte aus dem Katalog)
CREATE TABLE IF NOT EXISTS d3_lyfta_exercises (
  id             INT UNSIGNED NOT NULL,
  name           VARCHAR(160) NOT NULL,
  exercise_type  VARCHAR(40)  NOT NULL DEFAULT '',
  image_name     VARCHAR(160) NOT NULL DEFAULT '',
  equipment      VARCHAR(160) NOT NULL DEFAULT '',
  body_parts     VARCHAR(160) NOT NULL DEFAULT '',
  target_muscles VARCHAR(255) NOT NULL DEFAULT '',
  performed      TINYINT(1)   NOT NULL DEFAULT 0,
  preference     TINYINT      NOT NULL DEFAULT 0,   -- -1 mag ich nicht, 0 automatisch, 1 mag ich
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Abgeschlossene Lyfta-Trainings
CREATE TABLE IF NOT EXISTS d3_lyfta_workouts (
  id           BIGINT UNSIGNED NOT NULL,          -- ID bei Lyfta
  title        VARCHAR(200) NOT NULL DEFAULT '',
  performed_at DATETIME     NOT NULL,
  duration_min DOUBLE       NULL,
  volume       DOUBLE       NULL,
  body_weight  DOUBLE       NULL,
  synced_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_performed (performed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Einzelne Sätze der Lyfta-Trainings
CREATE TABLE IF NOT EXISTS d3_lyfta_sets (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  workout_id    BIGINT UNSIGNED NOT NULL,
  ex_order      SMALLINT     NOT NULL,
  exercise_id   INT UNSIGNED NOT NULL,
  exercise_name VARCHAR(160) NOT NULL,
  set_no        SMALLINT     NOT NULL,
  set_type      TINYINT      NOT NULL DEFAULT 0,   -- 0 normal, sonst Aufwärm-/Drop-Satz usw.
  weight        DOUBLE       NULL,
  reps          SMALLINT     NULL,
  rir           DOUBLE       NULL,
  duration_s    INT          NULL,
  distance      DOUBLE       NULL,
  is_record     TINYINT(1)   NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_workout (workout_id, ex_order, set_no),
  KEY idx_exercise (exercise_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Welche Tagespläne schon als Vorlage in Lyfta angelegt wurden
CREATE TABLE IF NOT EXISTS d3_lyfta_pushes (
  day          DATE         NOT NULL,
  revision     INT          NOT NULL DEFAULT 0,
  template_id  BIGINT UNSIGNED NULL,
  title        VARCHAR(200) NOT NULL DEFAULT '',
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (day, revision)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Coach: Planänderungen (sichtbar im Kalender) =====

CREATE TABLE IF NOT EXISTS d3_plan_changes (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  day         DATE         NOT NULL,
  initiator   VARCHAR(10)  NOT NULL,                 -- coach | user
  status      VARCHAR(10)  NOT NULL DEFAULT 'proposed', -- proposed | applied | rejected
  reason      VARCHAR(500) NOT NULL DEFAULT '',
  old_json    MEDIUMTEXT   NULL,
  new_json    MEDIUMTEXT   NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_at  DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_day (day, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Yoga & Mobility =====

CREATE TABLE IF NOT EXISTS d3_yoga_sessions (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  day          DATE         NOT NULL,
  title        VARCHAR(160) NOT NULL DEFAULT '',
  focus        VARCHAR(160) NOT NULL DEFAULT '',
  planned_min  SMALLINT     NOT NULL DEFAULT 30,
  actual_sec   INT          NOT NULL DEFAULT 0,
  plan_json    MEDIUMTEXT   NOT NULL,                -- geplante Posen mit Haltezeiten
  done_json    MEDIUMTEXT   NULL,                    -- tatsächlich gehaltene Posen
  status       VARCHAR(10)  NOT NULL DEFAULT 'done', -- done | partial
  started_at   DATETIME     NOT NULL,
  finished_at  DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Selbst gemessene Beweglichkeitswerte
CREATE TABLE IF NOT EXISTS d3_mobility_tests (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  test_key   VARCHAR(40)  NOT NULL,
  day        DATE         NOT NULL,
  value      DOUBLE       NOT NULL,
  note       VARCHAR(200) NOT NULL DEFAULT '',
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_test (test_key, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Habits =====

CREATE TABLE IF NOT EXISTS d3_habits (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name           VARCHAR(80)  NOT NULL,
  emoji          VARCHAR(16)  NOT NULL DEFAULT 'habit',  -- Icon-Name (früher Emoji)
  color          VARCHAR(9)   NOT NULL DEFAULT '#7cc000',
  schedule_type  VARCHAR(16)  NOT NULL DEFAULT 'daily',  -- daily | weekdays | per_week
  weekdays       VARCHAR(20)  NOT NULL DEFAULT '1,2,3,4,5,6,7', -- 1 = Montag
  times_per_week TINYINT      NOT NULL DEFAULT 0,
  part_of_day    VARCHAR(10)  NOT NULL DEFAULT 'anytime', -- morning | midday | evening | anytime
  time_of_day    TIME         NULL,
  reminder       TINYINT(1)   NOT NULL DEFAULT 0,
  target_value   DOUBLE       NULL,                   -- z. B. 3 (Liter)
  target_unit    VARCHAR(20)  NOT NULL DEFAULT '',
  auto_source    VARCHAR(16)  NOT NULL DEFAULT '',    -- '' | yoga | training | steps | sleep
  auto_threshold DOUBLE       NULL,                   -- z. B. 10000 Schritte, 7,5 h Schlaf
  sort           SMALLINT     NOT NULL DEFAULT 0,
  archived       TINYINT(1)   NOT NULL DEFAULT 0,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS d3_habit_logs (
  habit_id   INT UNSIGNED NOT NULL,
  day        DATE         NOT NULL,
  value      DOUBLE       NOT NULL DEFAULT 0,
  done       TINYINT(1)   NOT NULL DEFAULT 0,
  auto       TINYINT(1)   NOT NULL DEFAULT 0,
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (habit_id, day),
  KEY idx_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Monatsauswertungen (Archiv)
CREATE TABLE IF NOT EXISTS d3_habit_reports (
  month      CHAR(7)      NOT NULL,                  -- YYYY-MM
  stats_json MEDIUMTEXT   NOT NULL,
  summary    TEXT         NULL,                      -- Text der KI (oder Regeln)
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Mitteilungen =====

-- Mitteilungen in der App (Glocke oben rechts)
CREATE TABLE IF NOT EXISTS d3_notifications (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind       VARCHAR(20)  NOT NULL,                  -- habit_report | reminder | plan_change | info
  title      VARCHAR(160) NOT NULL,
  body       VARCHAR(500) NOT NULL DEFAULT '',
  url        VARCHAR(200) NOT NULL DEFAULT '',
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  read_at    DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_unread (read_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Push-Abos (iPhone-Mitteilungen)
CREATE TABLE IF NOT EXISTS d3_push_subscriptions (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  endpoint_hash CHAR(64)     NOT NULL,
  endpoint      TEXT         NOT NULL,
  p256dh        VARCHAR(200) NOT NULL,
  auth          VARCHAR(100) NOT NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_ok_at    DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_endpoint (endpoint_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bereits verschickte Erinnerungen (keine doppelten Mitteilungen)
CREATE TABLE IF NOT EXISTS d3_push_sent (
  sent_key VARCHAR(80) NOT NULL,
  sent_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (sent_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Trainingsbewertung (1–100) & Analyse =====
CREATE TABLE IF NOT EXISTS d3_workout_ratings (
  workout_id    BIGINT UNSIGNED NOT NULL,
  day           DATE         NOT NULL,
  score         TINYINT      NULL,                  -- 1–100 (berechnet)
  rpe           TINYINT      NULL,                  -- gefühlte Anstrengung 1–10 (von dir)
  note          VARCHAR(300) NOT NULL DEFAULT '',
  analysis_json MEDIUMTEXT   NULL,
  data_hash     CHAR(32)     NOT NULL DEFAULT '',
  computed_at   DATETIME     NULL,
  PRIMARY KEY (workout_id),
  KEY idx_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Wochenplanung, Bewertungsversionen, bearbeitete Trainings

-- Sonntags-Planung: Wochenentwurf zum Bestätigen
CREATE TABLE IF NOT EXISTS d3_week_plans (
  week_start   DATE         NOT NULL,
  status       VARCHAR(12)  NOT NULL DEFAULT 'entwurf', -- entwurf | bestaetigt
  study_hours  DOUBLE       NOT NULL DEFAULT 0,
  notes        TEXT         NULL,
  draft_json   MEDIUMTEXT   NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  confirmed_at DATETIME     NULL,
  PRIMARY KEY (week_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Trainingsbewertung: Versionen (alt/neu) und deine Korrekturen
CREATE TABLE IF NOT EXISTS d3_rating_versions (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  workout_id  BIGINT UNSIGNED NOT NULL,
  version     SMALLINT     NOT NULL,
  score       TINYINT      NULL,
  check_score TINYINT      NULL,                     -- unabhängige Zweitprüfung
  status      VARCHAR(12)  NOT NULL DEFAULT 'ok',    -- ok | abweichung | geklaert
  reason      VARCHAR(300) NOT NULL DEFAULT '',
  analysis_json MEDIUMTEXT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_workout (workout_id, version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS d3_workout_overrides (
  workout_id   BIGINT UNSIGNED NOT NULL,
  duration_min DOUBLE       NULL,
  rpe          TINYINT      NULL,
  plan_day     DATE         NULL,                    -- falsche Zuordnung korrigieren
  aborted      TINYINT(1)   NOT NULL DEFAULT 0,      -- Training abgebrochen
  excluded     TINYINT(1)   NOT NULL DEFAULT 0,      -- falsche Daten → nicht bewerten
  note         VARCHAR(300) NOT NULL DEFAULT '',
  updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (workout_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Update 5: Ernährung (Schnelleingabe + Foto-Schätzung) =====
CREATE TABLE IF NOT EXISTS d3_nutrition (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  day        DATE         NOT NULL,
  eaten_at   DATETIME     NOT NULL,
  label      VARCHAR(160) NOT NULL DEFAULT '',
  kcal       INT          NOT NULL DEFAULT 0,
  protein_g  DOUBLE       NOT NULL DEFAULT 0,
  carbs_g    DOUBLE       NULL,
  fat_g      DOUBLE       NULL,
  source     VARCHAR(10)  NOT NULL DEFAULT 'quick',   -- quick | photo
  note       VARCHAR(300) NOT NULL DEFAULT '',
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id), KEY idx_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Update 5: Trainingsvorlagen (Lyfta, Verlauf, CSV) =====
CREATE TABLE IF NOT EXISTS d3_train_templates (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name           VARCHAR(160) NOT NULL,
  source         VARCHAR(10)  NOT NULL DEFAULT 'history', -- lyfta | history | csv
  ext_id         VARCHAR(64)  NOT NULL DEFAULT '',
  exercises_json MEDIUMTEXT   NOT NULL,                   -- [{name, sets, reps, weight}]
  used_count     INT          NOT NULL DEFAULT 0,
  last_used      DATE         NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id), UNIQUE KEY uq_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Update 7: Einstufungstest 90 min
CREATE TABLE IF NOT EXISTS d3_pt_tasks (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code VARCHAR(20) NOT NULL,
  grp VARCHAR(8) NOT NULL,
  subject VARCHAR(12) NOT NULL DEFAULT '',
  topic VARCHAR(120) NOT NULL DEFAULT '',
  difficulty TINYINT NOT NULL DEFAULT 2,
  label VARCHAR(10) NOT NULL DEFAULT 'nachbau',
  source VARCHAR(200) NOT NULL DEFAULT '',
  stem MEDIUMTEXT NOT NULL,
  options_json TEXT NOT NULL,
  correct CHAR(1) NOT NULL,
  solution MEDIUMTEXT NOT NULL,
  wrong_json TEXT NULL,
  reserve TINYINT NOT NULL DEFAULT 0,
  active TINYINT NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id), UNIQUE KEY uq_code (code), KEY idx_grp (grp)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS d3_pt_runs (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind VARCHAR(20) NOT NULL DEFAULT 'einstufung90',
  status VARCHAR(12) NOT NULL DEFAULT 'bereit',
  groups_json MEDIUMTEXT NOT NULL,
  cur_group TINYINT NOT NULL DEFAULT 0,
  started_at DATETIME NULL,
  finished_at DATETIME NULL,
  result_json MEDIUMTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id), KEY idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS d3_pt_answers (
  run_id INT UNSIGNED NOT NULL,
  task_id INT UNSIGNED NOT NULL,
  grp VARCHAR(8) NOT NULL,
  pos SMALLINT NOT NULL,
  answer CHAR(1) NULL,
  confidence VARCHAR(8) NULL,
  seconds INT NOT NULL DEFAULT 0,
  flagged TINYINT NOT NULL DEFAULT 0,
  error_type VARCHAR(16) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (run_id, task_id), KEY idx_run (run_id, grp, pos)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ===== Update 8: Vereinsplan, Trainings von Hand / bearbeitet, Doppelte =====
CREATE TABLE IF NOT EXISTS d3_club_plans (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(160) NOT NULL,
    club VARCHAR(120) NOT NULL DEFAULT '',
    valid_from DATE NOT NULL,
    valid_to DATE NOT NULL,
    source VARCHAR(300) NOT NULL DEFAULT '',
    status VARCHAR(12) NOT NULL DEFAULT 'entwurf',
    plan_json MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id), KEY idx_status (status, valid_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS d3_duty_units (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    plan_id INT UNSIGNED NOT NULL,
    unit_key VARCHAR(30) NOT NULL,
    duty TINYINT(1) NOT NULL DEFAULT 1,
    planned_day DATE NOT NULL,
    day DATE NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'offen',
    workout_id BIGINT UNSIGNED NULL,
    confirmed TINYINT(1) NOT NULL DEFAULT 0,
    match_json TEXT NULL,
    manual_json TEXT NULL,
    variant VARCHAR(20) NOT NULL DEFAULT '',
    moved_by VARCHAR(10) NOT NULL DEFAULT '',
    moved_reason VARCHAR(300) NOT NULL DEFAULT '',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id), UNIQUE KEY uq_unit (plan_id, planned_day, unit_key), KEY idx_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS d3_workout_pairs (
    a_id BIGINT UNSIGNED NOT NULL,
    b_id BIGINT UNSIGNED NOT NULL,
    same TINYINT(1) NOT NULL,
    decided_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (a_id, b_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE d3_workout_overrides
  ADD COLUMN activity VARCHAR(80) NULL,
  ADD COLUMN category VARCHAR(20) NULL,
  ADD COLUMN start_at DATETIME NULL,
  ADD COLUMN distance_km DOUBLE NULL,
  ADD COLUMN avg_hr DOUBLE NULL,
  ADD COLUMN location VARCHAR(120) NULL,
  ADD COLUMN intervals_json TEXT NULL,
  ADD COLUMN hidden TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN merged_into BIGINT UNSIGNED NULL,
  ADD COLUMN edited TINYINT(1) NOT NULL DEFAULT 0;

-- ===== Update 9: Lernumbau =====
-- Neuer Lernbereich: Fehler (vorerst aus dem Einstufungstest)
CREATE TABLE IF NOT EXISTS d3_tms_mistakes (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  source     VARCHAR(12)  NOT NULL DEFAULT 'einstufung',
  run_id     INT UNSIGNED NULL,
  task_code  VARCHAR(20)  NOT NULL DEFAULT '',
  subtest    VARCHAR(5)   NOT NULL DEFAULT '',
  topic      VARCHAR(120) NOT NULL DEFAULT '',
  cause      VARCHAR(14)  NOT NULL DEFAULT 'wissen',
  note       VARCHAR(300) NOT NULL DEFAULT '',
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_run (source, run_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ================= Update 9: Lernbereich TMSnat (Stoff, Plan, Karten, Fragen, Tests, XP)
-- Stoff: Bücher, Kapitel, Abschnitte, Simulationen, Einleitungen (Seed aus private/data/tms_stoff.php, in der Prüfansicht änderbar)
CREATE TABLE IF NOT EXISTS d3_tms_units (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind          VARCHAR(12)  NOT NULL,                 -- hinweise | abschnitt | einleitung | simulation
  subtest       VARCHAR(5)   NOT NULL,
  book          VARCHAR(10)  NOT NULL,                 -- bio | chemie | physik | mathe | mng | qfp | fl | tv | dt | aps
  chapter       VARCHAR(10)  NOT NULL DEFAULT '',
  chapter_title VARCHAR(120) NOT NULL DEFAULT '',
  code          VARCHAR(12)  NOT NULL,                 -- z. B. 4.6, S3, E, H
  title         VARCHAR(160) NOT NULL DEFAULT '',
  page_from     SMALLINT     NULL,
  page_to       SMALLINT     NULL,
  est_end       TINYINT(1)   NOT NULL DEFAULT 0,       -- Ende geschätzt (Quelle sagte „Ende?“)
  sim_no        SMALLINT     NULL,
  sol_page      SMALLINT     NULL,
  extra_json    TEXT         NULL,
  reserved      TINYINT(1)   NOT NULL DEFAULT 0,       -- für die Generalproben (Phase C) reserviert
  sort          INT          NOT NULL DEFAULT 0,
  pages_done_to SMALLINT     NULL,                     -- bis zu dieser Seite gelesen
  done          TINYINT(1)   NOT NULL DEFAULT 0,
  done_at       DATETIME     NULL,
  hard          TINYINT(1)   NOT NULL DEFAULT 0,       -- im Sonntags-Check-in als schwer markiert
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_unit (book, code),
  KEY idx_kind (kind, subtest)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lernplan: einzelne Einheiten Tag für Tag
CREATE TABLE IF NOT EXISTS d3_tms_sessions (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  day         DATE         NOT NULL,
  start_time  TIME         NULL,
  minutes     SMALLINT     NOT NULL,
  kind        VARCHAR(14)  NOT NULL,
  unit_id     INT UNSIGNED NULL,
  subtest     VARCHAR(5)   NOT NULL DEFAULT '',
  book        VARCHAR(10)  NOT NULL DEFAULT '',
  title       VARCHAR(200) NOT NULL DEFAULT '',
  detail      VARCHAR(600) NOT NULL DEFAULT '',
  page_from   SMALLINT     NULL,
  page_to     SMALLINT     NULL,
  ref_json    TEXT         NULL,
  phase       CHAR(1)      NOT NULL DEFAULT 'A',
  plan_key    VARCHAR(60)  NOT NULL DEFAULT '',
  status      VARCHAR(10)  NOT NULL DEFAULT 'geplant', -- geplant | erledigt | verpasst
  fix         TINYINT(1)   NOT NULL DEFAULT 0,
  started_at  DATETIME     NULL,
  done_at     DATETIME     NULL,
  used_min    SMALLINT     NULL,
  import_done TINYINT(1)   NOT NULL DEFAULT 0,
  result_json TEXT         NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_day (day, status),
  KEY idx_unit (unit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Automatische Verschiebungen (mit Rückgängig)
CREATE TABLE IF NOT EXISTS d3_tms_moves (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  item_type  VARCHAR(10)  NOT NULL,                    -- lernen | training
  title      VARCHAR(200) NOT NULL DEFAULT '',
  from_json  TEXT         NOT NULL,
  to_json    TEXT         NOT NULL,
  reason     VARCHAR(200) NOT NULL DEFAULT '',
  undo_json  TEXT         NULL,
  seen       TINYINT(1)   NOT NULL DEFAULT 0,
  undone_at  DATETIME     NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Simulationen: Ergebnis (richtig von X, Zeit, falsche Nummern)
CREATE TABLE IF NOT EXISTS d3_tms_sims (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id INT UNSIGNED NULL,
  unit_id    INT UNSIGNED NULL,
  subtest    VARCHAR(5)   NOT NULL,
  sim_no     SMALLINT     NULL,
  correct    SMALLINT     NOT NULL,
  total      SMALLINT     NOT NULL,
  seconds    INT          NOT NULL DEFAULT 0,
  wrong_json TEXT         NULL,
  hardest    VARCHAR(120) NOT NULL DEFAULT '',
  context    VARCHAR(12)  NOT NULL DEFAULT 'uebung',  -- uebung | generalprobe
  day        DATE         NOT NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_sub (subtest, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lernfragen (aus deinem Claude-Chat importiert) – werden nie automatisch gelöscht
CREATE TABLE IF NOT EXISTS d3_tms_questions (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  unit_id     INT UNSIGNED NULL,
  book        VARCHAR(10)  NOT NULL,
  chapter     VARCHAR(10)  NOT NULL DEFAULT '',
  typ         VARCHAR(8)   NOT NULL,                   -- mc | frei | rechnen
  frage       TEXT         NOT NULL,
  optionen_json TEXT       NULL,
  loesung     TEXT         NOT NULL,
  erklaerung  TEXT         NULL,
  norm        VARCHAR(190) NOT NULL DEFAULT '',
  difficult   TINYINT(1)   NOT NULL DEFAULT 0,
  flagged     TINYINT(1)   NOT NULL DEFAULT 0,          -- „falsch generiert“ gemeldet
  ef          DOUBLE       NOT NULL DEFAULT 2.5,
  interval_d  SMALLINT     NOT NULL DEFAULT 0,
  reps        SMALLINT     NOT NULL DEFAULT 0,
  due         DATE         NULL,
  origin      VARCHAR(8)   NOT NULL DEFAULT 'chat',    -- chat | foto | wissen (Update 10)
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_book (book, chapter),
  KEY idx_norm (book, norm)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Karteikarten (SM-2) – werden nie automatisch gelöscht
CREATE TABLE IF NOT EXISTS d3_tms_cards (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  unit_id     INT UNSIGNED NULL,
  book        VARCHAR(10)  NOT NULL,
  chapter     VARCHAR(10)  NOT NULL DEFAULT '',
  art         VARCHAR(8)   NOT NULL DEFAULT 'begriff',  -- begriff | formel | regel
  vorne       TEXT         NOT NULL,
  hinten      TEXT         NOT NULL,
  norm        VARCHAR(190) NOT NULL DEFAULT '',
  difficult   TINYINT(1)   NOT NULL DEFAULT 0,
  flagged     TINYINT(1)   NOT NULL DEFAULT 0,
  ef          DOUBLE       NOT NULL DEFAULT 2.5,
  interval_d  SMALLINT     NOT NULL DEFAULT 0,
  reps        SMALLINT     NOT NULL DEFAULT 0,
  lapses      SMALLINT     NOT NULL DEFAULT 0,
  due         DATE         NULL,
  last_review DATETIME     NULL,
  origin      VARCHAR(8)   NOT NULL DEFAULT 'chat',    -- chat | foto | wissen (Update 10)
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_due (due),
  KEY idx_book (book, chapter),
  KEY idx_norm (book, norm)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jede Antwort (Karten, Fragen, Zwischentest, Boss) – für Ampel, Statistik, Fehleranalyse
CREATE TABLE IF NOT EXISTS d3_tms_answers (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  item_type  CHAR(1)      NOT NULL,                     -- q = Frage, c = Karte
  item_id    INT UNSIGNED NOT NULL,
  book       VARCHAR(10)  NOT NULL DEFAULT '',
  chapter    VARCHAR(10)  NOT NULL DEFAULT '',
  correct    TINYINT(1)   NOT NULL,
  grade      TINYINT      NULL,
  mode       VARCHAR(12)  NOT NULL DEFAULT '',
  ms         INT          NULL,
  ref_id     INT UNSIGNED NULL,                         -- Zwischentest/Boss
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_item (item_type, item_id),
  KEY idx_created (created_at),
  KEY idx_book (book, chapter)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Zwischentests und Wochen-Boss
CREATE TABLE IF NOT EXISTS d3_tms_quizzes (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind        VARCHAR(12)  NOT NULL,                    -- zwischentest | boss | uebung
  session_id  INT UNSIGNED NULL,
  status      VARCHAR(10)  NOT NULL DEFAULT 'offen',    -- offen | fertig
  items_json  MEDIUMTEXT   NOT NULL,
  result_json MEDIUMTEXT   NULL,
  started_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_kind (kind, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Motivation: XP-Ereignisse (jede Sache zählt nur einmal)
CREATE TABLE IF NOT EXISTS d3_tms_xp (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  day        DATE         NOT NULL,
  kind       VARCHAR(20)  NOT NULL,
  ref        VARCHAR(60)  NOT NULL,
  xp         SMALLINT     NOT NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_xp (kind, ref),
  KEY idx_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ================= Update 10: Regelwerk, Wissensbasis, Foto-Analyse
-- Regelwerk: was automatisch verschoben/gekürzt/gestrichen wurde und warum (annehmen oder zurücknehmen)
CREATE TABLE IF NOT EXISTS d3_schedule_log (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  day        DATE         NOT NULL,
  uid        VARCHAR(80)  NOT NULL,
  title      VARCHAR(250) NOT NULL DEFAULT '',
  grp        VARCHAR(10)  NOT NULL DEFAULT '',
  action     VARCHAR(12)  NOT NULL,              -- verschoben | gekuerzt | gestrichen | rueckstand | konflikt
  from_at    DATETIME     NULL,
  from_min   SMALLINT     NULL,
  to_at      DATETIME     NULL,
  to_min     SMALLINT     NULL,
  reason     VARCHAR(500) NOT NULL DEFAULT '',
  status     VARCHAR(10)  NOT NULL DEFAULT 'neu', -- neu | ok | zurueck
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_day (day),
  KEY idx_uid (uid),
  KEY idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- TMSnat-Wissensbasis: jede Version als eigene Zeile (aktive Version = active 1, alte bleiben zum Zurückholen)
CREATE TABLE IF NOT EXISTS d3_knowledge (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  version    VARCHAR(20)  NOT NULL,
  kb_date    DATE         NOT NULL,
  origin     VARCHAR(12)  NOT NULL DEFAULT 'mitgeliefert', -- mitgeliefert | import
  data_json  MEDIUMTEXT   NOT NULL,
  active     TINYINT(1)   NOT NULL DEFAULT 0,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_active (active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Foto-Analyse nach einer Seite/Simulation. Fotos liegen nur kurz in private/uploads/photo (nicht öffentlich) und werden
-- nach dem Speichern/Verwerfen sofort, sonst spätestens nach 24 h gelöscht.
CREATE TABLE IF NOT EXISTS d3_photo_jobs (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id   INT UNSIGNED NULL,
  mode         VARCHAR(10)  NOT NULL,                 -- nat | strategie
  subtest      VARCHAR(5)   NOT NULL DEFAULT '',
  book         VARCHAR(10)  NOT NULL DEFAULT '',
  unit_id      INT UNSIGNED NULL,
  label        VARCHAR(200) NOT NULL DEFAULT '',
  trial        TINYINT(1)   NOT NULL DEFAULT 0,       -- Probemodus: nichts wird gespeichert
  status       VARCHAR(12)  NOT NULL DEFAULT 'neu',   -- neu | wartet | pruefen | gespeichert | verworfen | fehler | abgelaufen
  answer_key   TEXT         NULL,                     -- eingetragene Lösung (nicht Nat)
  images_json  TEXT         NULL,                     -- Dateinamen + Qualitätswerte
  result_json  MEDIUMTEXT   NULL,                     -- geprüfte Punkte mit Sicherheit
  model1       VARCHAR(60)  NOT NULL DEFAULT '',
  model2       VARCHAR(60)  NOT NULL DEFAULT '',
  note         VARCHAR(500) NOT NULL DEFAULT '',
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  analysed_at  DATETIME     NULL,
  images_deleted_at DATETIME NULL,
  done_at      DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_status (status),
  KEY idx_session (session_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Deine Rückmeldung je Punkt (richtig/falsch) – Grundlage für den Genauigkeitsbericht
CREATE TABLE IF NOT EXISTS d3_photo_feedback (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  job_id     INT UNSIGNED NOT NULL,
  ref        VARCHAR(10)  NOT NULL,
  verdict    VARCHAR(8)   NOT NULL,                   -- richtig | falsch
  conf       TINYINT UNSIGNED NOT NULL DEFAULT 0,
  check2     VARCHAR(10)  NOT NULL DEFAULT '',        -- Urteil der zweiten Prüfung
  rule_ok    TINYINT(1)   NULL,                       -- Regelprüfung: 1 ok, 0 Fehler, NULL nicht prüfbar
  note       VARCHAR(300) NOT NULL DEFAULT '',
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_item (job_id, ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Herkunft von Fragen/Karten (chat = aus deinem Claude-Chat, foto = "Lernfrage (KI)"/"Übung (KI)", wissen = Wissensbasis)
-- Die Spalten legt die Migration an (ALTER TABLE ... ADD COLUMN origin), nur falls sie fehlen.
