-- TST MCP cloud platform: tenants, sites, Google properties, snapshots, reports.
-- Applied by bin/migrate.php (do not import by hand). Every statement is
-- idempotent (IF NOT EXISTS) because MySQL DDL cannot be rolled back.

-- agency (tenant) -> client. A client's parent_id is its agency; an agency's is NULL.
CREATE TABLE IF NOT EXISTS accounts (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  type       ENUM('agency','client') NOT NULL,
  parent_id  INT UNSIGNED NULL,
  name       VARCHAR(190) NOT NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_parent (parent_id),
  CONSTRAINT fk_accounts_parent FOREIGN KEY (parent_id) REFERENCES accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dashboard users. agency_staff may later get a client scope table.
CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  email         VARCHAR(190) NOT NULL,
  password_hash VARCHAR(255) NULL,
  role          ENUM('agency_owner','agency_staff','client_viewer') NOT NULL,
  account_id    INT UNSIGNED NOT NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_email (email),
  KEY idx_account (account_id),
  CONSTRAINT fk_users_account FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A plugin install on a domain the license verified.
CREATE TABLE IF NOT EXISTS sites (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  client_id   INT UNSIGNED NOT NULL,
  domain      VARCHAR(253) NOT NULL,                 -- normalised host (see Domain::normalise)
  license_key CHAR(18)     NOT NULL,
  verified_at DATETIME     NULL,                     -- NULL = not yet verified against the license API
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_domain (domain),
  KEY idx_client (client_id),
  CONSTRAINT fk_sites_client FOREIGN KEY (client_id) REFERENCES accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The client's property allowlist: only these may ever be queried for them.
CREATE TABLE IF NOT EXISTS gproperties (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  client_id    INT UNSIGNED NOT NULL,
  site_id      INT UNSIGNED NOT NULL,
  kind         ENUM('gsc','ga4') NOT NULL,
  property_ref VARCHAR(255) NOT NULL,                -- GSC: sc-domain:x.com / https://x.com/ ; GA4: properties/123
  domain       VARCHAR(253) NOT NULL,                -- must equal the site's verified domain
  bound_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kind_ref (kind, property_ref),       -- one property belongs to one client
  KEY idx_client (client_id),
  KEY idx_site (site_id),
  CONSTRAINT fk_gprop_client FOREIGN KEY (client_id) REFERENCES accounts (id) ON DELETE CASCADE,
  CONSTRAINT fk_gprop_site FOREIGN KEY (site_id) REFERENCES sites (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS metric_snapshots (
  id        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  client_id INT UNSIGNED    NOT NULL,
  site_id   INT UNSIGNED    NOT NULL,
  change_id VARCHAR(64)     NULL,                    -- plugin change id this snapshot belongs to
  taken_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  kind      ENUM('baseline','followup') NOT NULL,
  source    ENUM('gsc','ga4','inspect') NOT NULL,
  payload   JSON            NOT NULL,
  PRIMARY KEY (id),
  KEY idx_site_change (site_id, change_id),
  KEY idx_client_taken (client_id, taken_at),
  CONSTRAINT fk_snap_client FOREIGN KEY (client_id) REFERENCES accounts (id) ON DELETE CASCADE,
  CONSTRAINT fk_snap_site FOREIGN KEY (site_id) REFERENCES sites (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS report_templates (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  client_id   INT UNSIGNED NOT NULL,
  name        VARCHAR(190) NOT NULL,
  branding    JSON         NULL,
  layout_html MEDIUMTEXT   NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_client (client_id),
  CONSTRAINT fk_rtpl_client FOREIGN KEY (client_id) REFERENCES accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reports (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  client_id    INT UNSIGNED NOT NULL,
  period       CHAR(7)      NOT NULL,                -- YYYY-MM
  template_id  INT UNSIGNED NULL,
  pdf_path     VARCHAR(255) NULL,                    -- relative to the reports dir, outside public/
  status       ENUM('draft','queued','generated','failed') NOT NULL DEFAULT 'draft',
  generated_at DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_client_period (client_id, period),
  CONSTRAINT fk_reports_client FOREIGN KEY (client_id) REFERENCES accounts (id) ON DELETE CASCADE,
  CONSTRAINT fk_reports_template FOREIGN KEY (template_id) REFERENCES report_templates (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS report_inputs (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  report_id   INT UNSIGNED NOT NULL,
  kind        ENUM('api','screenshot','note') NOT NULL,
  ref         VARCHAR(255) NOT NULL,                 -- snapshot id, upload file name, or note text id
  uploaded_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_report (report_id),
  CONSTRAINT fk_rinput_report FOREIGN KEY (report_id) REFERENCES reports (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
