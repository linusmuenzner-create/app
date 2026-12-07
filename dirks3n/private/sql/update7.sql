-- dirks3n Update 7: Einstufungstest 90 min (Aufgabenbank, Testläufe, Antworten)
-- Wird beim ersten Öffnen der App automatisch ausgeführt (mit Sicherung vorher).
-- Nur falls das nicht klappt: in phpMyAdmin ausführen. Es wird nichts gelöscht.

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
