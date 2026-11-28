-- Design Editor – MariaDB schema + atomic credit ledger
CREATE DATABASE IF NOT EXISTS design_editor CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE design_editor;

CREATE TABLE IF NOT EXISTS users (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email         VARCHAR(190) NOT NULL UNIQUE,
  password_hash VARCHAR(100) NOT NULL,
  credits       INT NOT NULL DEFAULT 0,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT chk_credits_nonneg CHECK (credits >= 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS api_keys (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id      BIGINT UNSIGNED NOT NULL,
  label        VARCHAR(80) NOT NULL DEFAULT 'Desktop plugin',
  prefix       VARCHAR(12) NOT NULL,
  key_hash     CHAR(64) NOT NULL UNIQUE,          -- sha256 of the full key
  last_used_at TIMESTAMP NULL,
  revoked_at   TIMESTAMP NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS workspaces (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    BIGINT UNSIGNED NOT NULL,
  name       VARCHAR(120) NOT NULL DEFAULT 'Untitled project',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS ai_jobs (
  id           CHAR(36) PRIMARY KEY,
  user_id      BIGINT UNSIGNED NOT NULL,
  workspace_id BIGINT UNSIGNED NULL,
  unit         VARCHAR(32) NOT NULL,
  params       JSON NULL,
  cost         INT NOT NULL DEFAULT 0,
  status       ENUM('queued','processing','done','failed') NOT NULL DEFAULT 'queued',
  source       ENUM('web','plugin') NOT NULL DEFAULT 'web',
  input_path   VARCHAR(400) NOT NULL,
  output       JSON NULL,
  error        VARCHAR(600) NULL,
  refunded     TINYINT(1) NOT NULL DEFAULT 0,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at  TIMESTAMP NULL,
  INDEX idx_jobs_user (user_id, created_at),
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS credit_transactions (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id       BIGINT UNSIGNED NOT NULL,
  job_id        CHAR(36) NULL,
  kind          ENUM('grant','debit','refund','purchase') NOT NULL,
  delta         INT NOT NULL,                      -- negative for debit
  balance_after INT NOT NULL,
  note          VARCHAR(200) NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_tx_user (user_id, created_at),
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (job_id) REFERENCES ai_jobs(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Fixed-window rate limiter used by the PHP API (login, register, job creation)
CREATE TABLE IF NOT EXISTS rate_limits (
  bucket       VARCHAR(120) NOT NULL,
  window_start INT UNSIGNED NOT NULL,
  hits         INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (bucket, window_start)
) ENGINE=InnoDB;
