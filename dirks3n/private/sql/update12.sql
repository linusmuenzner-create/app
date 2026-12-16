-- dirks3n Update 11, Teil f–k (Migration 12): Foto-Analyse, Karten, Übungsfragen, Wiederholung, Tests.
-- Nur neue Tabellen; neue Spalten an bestehenden Tabellen fügt Migrate.php hinzu (ohne Datenverlust).

-- Inhalte aus der Analyse (Durchgang 1 + 3), je mit Seite und Quellsatz
CREATE TABLE IF NOT EXISTS d3_nw_items (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  unit_id     INT UNSIGNED NOT NULL,
  upload_id   INT UNSIGNED NULL,
  typ         VARCHAR(12)  NOT NULL DEFAULT 'fakt',   -- definition | fakt | prozess | formel | regel | abbildung | aufgabe
  text        VARCHAR(1000) NOT NULL,
  source      VARCHAR(1000) NOT NULL DEFAULT '',      -- Quellsatz (wörtlich von der Seite)
  page        SMALLINT     NULL,
  goal_id     INT UNSIGNED NULL,
  pass_no     TINYINT      NOT NULL DEFAULT 1,        -- 1 = Erfassung, 3 = Lückenprüfung
  verdict     VARCHAR(10)  NOT NULL DEFAULT 'offen',  -- offen | ok | falsch | unsicher (Durchgang 2)
  note        VARCHAR(500) NOT NULL DEFAULT '',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_unit (unit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Karteikarten der Lernphase
CREATE TABLE IF NOT EXISTS d3_nw_cards (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  unit_id     INT UNSIGNED NOT NULL,
  goal_id     INT UNSIGNED NULL,                      -- Lernziel-Bezug
  item_id     INT UNSIGNED NULL,
  ctype       VARCHAR(12)  NOT NULL DEFAULT 'frage',  -- frage | begriff | luecke | prozess | formel | nachbau
  front       VARCHAR(1000) NOT NULL,
  back        VARCHAR(2000) NOT NULL,
  source      VARCHAR(1000) NOT NULL DEFAULT '',
  page        SMALLINT     NULL,
  relevance   TINYINT      NULL,
  difficulty  TINYINT      NOT NULL DEFAULT 2,        -- 1 leicht | 2 mittel | 3 schwer
  status      VARCHAR(10)  NOT NULL DEFAULT 'aktiv',  -- aktiv | gemeldet | geloescht
  report_note VARCHAR(500) NOT NULL DEFAULT '',
  hash        CHAR(40)     NOT NULL,                  -- Doppelte erkennen
  sr_stage    TINYINT      NOT NULL DEFAULT 0,
  due         DATE         NULL,
  reps        SMALLINT     NOT NULL DEFAULT 0,
  lapses      SMALLINT     NOT NULL DEFAULT 0,
  unsure      SMALLINT     NOT NULL DEFAULT 0,
  last_result VARCHAR(10)  NULL,                      -- richtig | unsicher | falsch
  last_at     DATETIME     NULL,
  edited      TINYINT(1)   NOT NULL DEFAULT 0,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hash (unit_id, hash),
  KEY idx_due (status, due),
  KEY idx_goal (goal_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Übungsfragen (KI, aus Buchseite): 5 Antworten, genau eine richtig, zweite Prüfung
CREATE TABLE IF NOT EXISTS d3_nw_questions (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  unit_id     INT UNSIGNED NOT NULL,
  goal_id     INT UNSIGNED NULL,
  stem        VARCHAR(1000) NOT NULL,
  options_json TEXT        NOT NULL,                  -- genau 5
  correct     TINYINT      NOT NULL,                  -- 0–4
  explanation VARCHAR(1500) NOT NULL DEFAULT '',
  source      VARCHAR(1000) NOT NULL DEFAULT '',
  page        SMALLINT     NULL,
  relevance   TINYINT      NULL,
  checked     VARCHAR(10)  NOT NULL DEFAULT 'offen',  -- offen | ok | falsch (zweite Prüfung)
  status      VARCHAR(10)  NOT NULL DEFAULT 'pausiert', -- aktiv erst nach bestandener Prüfung | gemeldet | geloescht
  report_note VARCHAR(500) NOT NULL DEFAULT '',
  hash        CHAR(40)     NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hash (unit_id, hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jede Antwort (Wiederholung, 20-min-Test, Sonntagstest) – Grundlage für Wissenskarte und Lernziel-Checkliste
CREATE TABLE IF NOT EXISTS d3_nw_answers (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind        CHAR(1)      NOT NULL,                  -- c = Karte, q = Übungsfrage
  ref_id      INT UNSIGNED NOT NULL,
  unit_id     INT UNSIGNED NOT NULL,
  goal_id     INT UNSIGNED NULL,
  result      VARCHAR(10)  NOT NULL,                  -- richtig | unsicher | falsch
  context     VARCHAR(12)  NOT NULL DEFAULT 'wdh',    -- wdh | abschluss20 | sonntag | final
  test_id     INT UNSIGNED NULL,
  day         DATE         NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_unit (unit_id, day),
  KEY idx_ref (kind, ref_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
