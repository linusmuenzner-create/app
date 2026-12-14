-- dirks3n Update 10: Regelwerk für den Kalender, TMSnat-Wissensbasis, Foto-Analyse.
-- Wird beim ersten Öffnen der App automatisch ausgeführt (Sicherung "vor-update-10" vorher, Migration 10).
-- Nur falls das nicht klappt: in phpMyAdmin ausführen. Es wird nichts gelöscht oder überschrieben.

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
