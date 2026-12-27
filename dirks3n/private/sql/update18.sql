-- Update 15 (Migration 18): Garmin-Datenpipeline. Nur neue Tabellen, bestehende Daten werden nicht verändert. Wiederholbar.

-- Jeder Abruf bei Garmin (für Vollständigkeit, Lücken und die Zahl der Abrufe pro Tag). Kein Schlüssel, kein Token, keine Werte.
CREATE TABLE IF NOT EXISTS d3_garmin_fetch_log (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ep_id VARCHAR(20) NOT NULL,
  pass VARCHAR(12) NOT NULL,
  day_from DATE NULL,
  day_to DATE NULL,
  http_status SMALLINT NOT NULL,
  records INT NOT NULL DEFAULT 0,
  bytes INT NOT NULL DEFAULT 0,
  ms INT NOT NULL DEFAULT 0,
  error VARCHAR(240) NOT NULL DEFAULT '',
  at_utc DATETIME NOT NULL,
  KEY k_at (at_utc),
  KEY k_ep_day (ep_id, day_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Felderkatalog: jedes Feld, das Garmin je geliefert hat (nur Name und Typ, keine Werte)
CREATE TABLE IF NOT EXISTS d3_garmin_fields (
  dtype VARCHAR(24) NOT NULL,
  path VARCHAR(255) NOT NULL,
  ftype VARCHAR(12) NOT NULL,
  first_seen DATETIME NOT NULL,
  last_seen DATETIME NOT NULL,
  seen INT UNSIGNED NOT NULL DEFAULT 0,
  status VARCHAR(12) NOT NULL DEFAULT 'neu',
  metric_key VARCHAR(40) NULL,
  PRIMARY KEY (dtype, path),
  KEY k_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "Abweichung melden": Werte der App passen nicht zu Garmin Connect
CREATE TABLE IF NOT EXISTS d3_garmin_reports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  day DATE NOT NULL,
  metric VARCHAR(40) NOT NULL,
  app_value VARCHAR(60) NOT NULL DEFAULT '',
  note VARCHAR(500) NOT NULL DEFAULT '',
  status VARCHAR(12) NOT NULL DEFAULT 'offen',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Zeitreihe einer Aktivität (aus FIT oder Garmin-Samples), Sekunden ab Start
CREATE TABLE IF NOT EXISTS d3_activity_samples (
  workout_id INT UNSIGNED NOT NULL,
  t INT UNSIGNED NOT NULL,
  hr SMALLINT UNSIGNED NULL,
  speed FLOAT NULL,
  dist FLOAT NULL,
  elev FLOAT NULL,
  cad SMALLINT UNSIGNED NULL,
  power SMALLINT UNSIGNED NULL,
  temp FLOAT NULL,
  lat DOUBLE NULL,
  lon DOUBLE NULL,
  PRIMARY KEY (workout_id, t)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Etappe 2: Bereitschaft je Tag (für Verlauf und lernende Gewichte)
CREATE TABLE IF NOT EXISTS d3_readiness_days (
  day         DATE         NOT NULL,
  score       TINYINT UNSIGNED NULL,
  comp_json   TEXT         NULL,
  weights_ver INT          NOT NULL DEFAULT 0,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Etappe 2: Trainingsvorschläge als Entwurf im Kalender (annehmen oder ablehnen)
CREATE TABLE IF NOT EXISTS d3_suggestions (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  day        DATE         NOT NULL,
  kind       VARCHAR(20)  NOT NULL,
  mode       VARCHAR(20)  NOT NULL DEFAULT '',
  title      VARCHAR(160) NOT NULL,
  start_at   DATETIME     NOT NULL,
  end_at     DATETIME     NOT NULL,
  reason     VARCHAR(500) NOT NULL DEFAULT '',
  status     VARCHAR(12)  NOT NULL DEFAULT 'entwurf',
  event_id   BIGINT UNSIGNED NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_at DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_day_kind (day, kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Etappe 3: Zuordnung Übung → Muskeln und Bewegungsmuster (von dir korrigierbar)
CREATE TABLE IF NOT EXISTS d3_exercise_map (
  name           VARCHAR(160) NOT NULL,
  primary_json   VARCHAR(400) NOT NULL DEFAULT '[]',
  secondary_json VARCHAR(400) NOT NULL DEFAULT '[]',
  movement       VARCHAR(20)  NOT NULL DEFAULT '',
  source         VARCHAR(12)  NOT NULL DEFAULT 'manuell',
  confirmed      TINYINT(1)   NOT NULL DEFAULT 1,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Etappe 4: Strava-Aktivitäten (Rohdaten) und zwischengespeicherte Lauf-Kennzahlen
CREATE TABLE IF NOT EXISTS d3_strava_activities (
  strava_id VARCHAR(24) NOT NULL,
  workout_id INT UNSIGNED NULL,
  sport VARCHAR(40) NOT NULL DEFAULT '',
  start_at DATETIME NOT NULL,
  is_run TINYINT(1) NOT NULL DEFAULT 0,
  streams TINYINT(1) NOT NULL DEFAULT 0,
  json MEDIUMTEXT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (strava_id),
  KEY idx_workout (workout_id),
  KEY idx_start (start_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS d3_run_metrics (
  workout_id INT UNSIGNED NOT NULL,
  day DATE NOT NULL,
  version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  json MEDIUMTEXT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (workout_id),
  KEY idx_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
