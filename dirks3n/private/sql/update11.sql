-- dirks3n Update 11: Lernphase Naturwissenschaft (bis 31.1.2027) – Buchstruktur nach Unterkapiteln, freie Tage,
-- fester Lernplan, Foto-Upload je Unterkapitel, Lernziele, Tests. Vorbereitet für Phase 3 (Feld phase, Fächergruppen).
-- Wird beim ersten Öffnen der App automatisch ausgeführt (Sicherung "vor-update-11" vorher, Migration 11).
-- Nur falls das nicht klappt: in phpMyAdmin ausführen. Es wird nichts gelöscht oder überschrieben.
-- Rückgängig: private/sql/rollback11.sql (löscht NUR die Tabellen dieses Updates).

-- Fächer (Gruppe "nat" in Phase NW; später auch andere Untertests als eigene Gruppe)
CREATE TABLE IF NOT EXISTS d3_nw_subjects (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  skey       VARCHAR(30)  NOT NULL,                  -- z. B. biologie
  name       VARCHAR(60)  NOT NULL,                  -- wie im Import ("Biologie")
  book       VARCHAR(160) NOT NULL DEFAULT '',
  grp        VARCHAR(10)  NOT NULL DEFAULT 'nat',
  phase      VARCHAR(6)   NOT NULL DEFAULT 'NW',
  sort       INT          NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_skey (skey)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS d3_nw_chapters (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  subject_id    INT UNSIGNED NOT NULL,
  nr            VARCHAR(12)  NOT NULL,
  title         VARCHAR(200) NOT NULL DEFAULT '',
  relevance     TINYINT      NULL,                   -- 1 niedrig, 2 mittel, 3 hoch (NULL = noch unbekannt)
  relevance_src VARCHAR(10)  NOT NULL DEFAULT '',    -- import | foto | bestaetigt
  page_from     SMALLINT     NULL,
  page_to       SMALLINT     NULL,
  sort          INT          NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_chapter (subject_id, nr)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lerneinheit = Unterkapitel (wird nie zerrissen, außer es ist länger als ein Lerntag)
CREATE TABLE IF NOT EXISTS d3_nw_units (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ukey          CHAR(40)     NOT NULL,               -- Zuordnung beim erneuten Import: Fach + Kapitel + Unterkapitel
  subject_id    INT UNSIGNED NOT NULL,
  chapter_id    INT UNSIGNED NOT NULL,
  title         VARCHAR(200) NOT NULL,
  page_from     SMALLINT     NOT NULL,
  page_to       SMALLINT     NOT NULL,
  relevance     TINYINT      NULL,                   -- eigener Hinweis am Unterkapitel (sonst gilt das Kapitel)
  subtest       VARCHAR(5)   NOT NULL DEFAULT 'nw',
  phase         VARCHAR(6)   NOT NULL DEFAULT 'NW',
  sort          INT          NOT NULL DEFAULT 0,
  status        VARCHAR(10)  NOT NULL DEFAULT 'offen', -- offen | teil | gelernt
  pages_done_to SMALLINT     NULL,
  learned_at    DATETIME     NULL,
  compact       TINYINT(1)   NOT NULL DEFAULT 0,     -- Kompaktmodus (nur mit deiner Bestätigung)
  active        TINYINT(1)   NOT NULL DEFAULT 1,     -- 0 = im neuen Import nicht mehr enthalten (Fortschritt bleibt)
  tms_unit_id   INT UNSIGNED NULL,                   -- Verknüpfung mit dem alten Stoff (Update 9)
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ukey (ukey),
  KEY idx_order (active, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lernziele eines Unterkapitels (wörtlich aus dem Buch, über die Foto-Analyse)
CREATE TABLE IF NOT EXISTS d3_nw_goals (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  unit_id    INT UNSIGNED NOT NULL,
  nr         TINYINT      NOT NULL,
  text       VARCHAR(600) NOT NULL,
  operator   VARCHAR(30)  NOT NULL DEFAULT '',
  page       SMALLINT     NULL,
  passed_at  DATETIME     NULL,                      -- erste bestandene Abfrage
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_goal (unit_id, nr)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lernplan Tag für Tag (lernplan_tage)
CREATE TABLE IF NOT EXISTS d3_nw_plan (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  day        DATE         NOT NULL,
  unit_id    INT UNSIGNED NOT NULL,
  part_no    TINYINT      NOT NULL DEFAULT 1,
  part_of    TINYINT      NOT NULL DEFAULT 1,
  page_from  SMALLINT     NOT NULL,
  page_to    SMALLINT     NOT NULL,
  effort     DOUBLE       NOT NULL DEFAULT 0,        -- Seiten × Fachfaktor × Relevanzfaktor
  est_min    SMALLINT     NOT NULL DEFAULT 0,
  status     VARCHAR(10)  NOT NULL DEFAULT 'geplant', -- geplant | erledigt | verpasst
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_day (day),
  KEY idx_unit (unit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Freie Tage (Feiertage, Urlaub, Krankheit): kein Lernauftrag, kein Test, kein Lernblock
CREATE TABLE IF NOT EXISTS d3_free_days (
  day        DATE         NOT NULL,
  reason     VARCHAR(120) NOT NULL DEFAULT '',
  kind       VARCHAR(10)  NOT NULL DEFAULT 'eigen',  -- feiertag | optional | eigen
  free       TINYINT(1)   NOT NULL DEFAULT 1,        -- optional: 0 = Lerntag, 1 = frei
  PRIMARY KEY (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Foto-Upload je Lerntag/Unterkapitel (Fotos liegen in private/uploads/nw, nie öffentlich)
CREATE TABLE IF NOT EXISTS d3_nw_uploads (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  day         DATE         NOT NULL,
  units_json  TEXT         NOT NULL,                 -- [unit_id, …] mit erwarteten Seiten
  expected_from SMALLINT   NOT NULL,
  expected_to SMALLINT     NOT NULL,
  status      VARCHAR(12)  NOT NULL DEFAULT 'offen', -- offen | lesen | pruefen | bereit | analyse | fertig | fehler
  check_json  TEXT         NULL,                     -- Seitenprüfung: fehlend, doppelt, Reihenfolge, fremd
  confirmed   TINYINT(1)   NOT NULL DEFAULT 0,       -- unvollständigen Satz bewusst bestätigt
  progress    TINYINT      NOT NULL DEFAULT 0,
  note        VARCHAR(500) NOT NULL DEFAULT '',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS d3_nw_pages (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  upload_id     INT UNSIGNED NOT NULL,
  seq           SMALLINT     NOT NULL,               -- Reihenfolge beim Hochladen
  file          VARCHAR(80)  NOT NULL DEFAULT '',
  sha1          CHAR(40)     NOT NULL DEFAULT '',    -- doppelte Fotos erkennen
  bytes         INT          NOT NULL DEFAULT 0,
  quality_json  TEXT         NULL,
  page_detected SMALLINT     NULL,                   -- gelesene Seitenzahl
  page_conf     TINYINT      NULL,
  unit_id       INT UNSIGNED NULL,
  analysis_json MEDIUMTEXT   NULL,
  status        VARCHAR(10)  NOT NULL DEFAULT 'neu', -- neu | ok | neu_foto | fremd | doppelt
  page_manual   TINYINT(1)   NOT NULL DEFAULT 0,     -- Seitenzahl von dir eingetragen
  attempts      TINYINT      NOT NULL DEFAULT 0,     -- Warteschlange: Fehlversuche
  next_try      DATETIME     NULL,                   -- Warteschlange: frühester nächster Versuch (Backoff)
  error         VARCHAR(300) NOT NULL DEFAULT '',
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_upload (upload_id, seq),
  KEY idx_queue (status, next_try)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tests der Phase NW: 20-Minuten-Abschlusstest, Sonntagstest, großer Abschlusstest am 31.1.
CREATE TABLE IF NOT EXISTS d3_nw_tests (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  type        VARCHAR(12)  NOT NULL,                 -- abschluss20 | sonntag | final
  day         DATE         NOT NULL,
  quiz_id     INT UNSIGNED NULL,
  result_json MEDIUMTEXT   NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_day (day, type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
