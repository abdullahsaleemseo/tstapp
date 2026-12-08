-- TST MCP cloud platform: dashboard sign-in, API tokens, staff scope, Google cache, audit log.
-- Applied by bin/migrate.php. Idempotent (IF NOT EXISTS).

-- agency_staff see only the clients listed here (agency_owner sees all of the agency).
CREATE TABLE IF NOT EXISTS user_client_access (
  user_id   INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id, client_id),
  KEY idx_client (client_id),
  CONSTRAINT fk_uca_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_uca_client FOREIGN KEY (client_id) REFERENCES accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bearer tokens for the API / MCP server. account_id = an agency (all its clients)
-- or one client. Only the SHA-256 of the token is stored; it is shown once.
CREATE TABLE IF NOT EXISTS api_tokens (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  account_id   INT UNSIGNED NOT NULL,
  name         VARCHAR(100) NOT NULL,
  token_hash   CHAR(64)     NOT NULL,
  token_prefix CHAR(12)     NOT NULL,                -- first chars, to recognise it in the list
  created_by   INT UNSIGNED NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at DATETIME     NULL,
  revoked_at   DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_token_hash (token_hash),
  KEY idx_account (account_id),
  CONSTRAINT fk_tokens_account FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_login_attempts (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip_hash      CHAR(64)     NOT NULL,
  email        VARCHAR(190) NOT NULL,
  attempted_at DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY idx_ip (ip_hash, attempted_at),
  KEY idx_email (email, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Google API answers, keyed by sha256(property + query). Saves quota.
CREATE TABLE IF NOT EXISTS google_cache (
  cache_key  CHAR(64)   NOT NULL,
  payload    MEDIUMTEXT NOT NULL,
  expires_at DATETIME   NOT NULL,
  PRIMARY KEY (cache_key),
  KEY idx_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who read or changed what (every Google read and every binding change).
CREATE TABLE IF NOT EXISTS cloud_audit (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  agency_id  INT UNSIGNED    NULL,
  client_id  INT UNSIGNED    NULL,
  user_id    INT UNSIGNED    NULL,
  token_id   INT UNSIGNED    NULL,
  action     VARCHAR(60)     NOT NULL,
  site_id    INT UNSIGNED    NULL,
  detail     VARCHAR(255)    NOT NULL DEFAULT '',
  created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_agency_time (agency_id, created_at),
  KEY idx_client_time (client_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
