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
