-- Upgrade a Phase 1 database (sql/schema.sql before the admin panel) to Phase 2.
-- Run ONCE, in phpMyAdmin > Import or: mysql -u USER -p DBNAME < sql/migrations/002_admin_panel.sql
-- A fresh install only needs sql/schema.sql.

ALTER TABLE licenses
  MODIFY status ENUM('pending','active','suspended','expired','cancelled') NOT NULL DEFAULT 'pending';

ALTER TABLE payments
  ADD COLUMN proof_file  VARCHAR(64)  NULL AFTER proof_note,
  ADD COLUMN reviewed_by INT UNSIGNED NULL AFTER status,
  ADD COLUMN reviewed_at DATETIME     NULL AFTER reviewed_by;

CREATE TABLE IF NOT EXISTS admin_users (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username      VARCHAR(60)  NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_login_attempts (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip_hash      CHAR(64)     NOT NULL,
  username     VARCHAR(60)  NOT NULL,
  attempted_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ip_time (ip_hash, attempted_at),
  KEY idx_user_time (username, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_audit (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  admin_id   INT UNSIGNED NULL,
  license_id INT UNSIGNED NULL,
  action     VARCHAR(40)  NOT NULL,
  details    VARCHAR(500) NOT NULL DEFAULT '',
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_license (license_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
