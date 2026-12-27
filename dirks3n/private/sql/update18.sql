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
