-- Nightshift schema (MariaDB 10.11). Idempotent: safe to run again.

CREATE TABLE IF NOT EXISTS tasks (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  parent_id           INT UNSIGNED NULL,          -- set when a planning shift split a big task
  after_id            INT UNSIGNED NULL,          -- sequential parts: claimable once this task is in review/done
  repo                VARCHAR(140) NOT NULL,      -- canonical id, see private/forge.php (widened below)
  title               VARCHAR(200) NOT NULL,
  body                TEXT NOT NULL,              -- instructions (markdown)
  acceptance          TEXT NULL,                  -- definition of done
  size                CHAR(1) NOT NULL DEFAULT 'M', -- S catnap, M shift, L double (split first)
  status              VARCHAR(16) NOT NULL DEFAULT 'pending',
                      -- pending (repo not verified) | queued | claimed | review | done | split | blocked | cancelled
  priority            INT NOT NULL DEFAULT 0,
  verify_code         VARCHAR(40) NOT NULL,
  maintainer_key_hash CHAR(64) NOT NULL,
  maintainer_handle   VARCHAR(40) NULL,
  handoff             TEXT NULL,                  -- notes for the next shift on this task
  parts_done          INT NOT NULL DEFAULT 0,
  attempts            INT NOT NULL DEFAULT 0,
  pr_url              VARCHAR(300) NULL,          -- latest PR delivered for this task
  pr_checked_at       DATETIME NULL,
  ip_hash             CHAR(64) NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY k_status (status, priority, id),
  KEY k_parent (parent_id),
  KEY k_repo (repo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leases (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  task_id     INT UNSIGNED NOT NULL,
  volunteer   VARCHAR(40) NOT NULL,
  client      VARCHAR(40) NULL,
  token_hash  CHAR(64) NOT NULL,
  status      VARCHAR(12) NOT NULL DEFAULT 'active', -- active | done | expired | released
  claimed_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at  DATETIME NOT NULL,
  UNIQUE KEY u_token (token_hash),
  KEY k_task (task_id, status),
  KEY k_vol (volunteer, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reports (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  task_id     INT UNSIGNED NOT NULL,
  lease_id    INT UNSIGNED NOT NULL,
  volunteer   VARCHAR(40) NOT NULL,
  outcome     VARCHAR(12) NOT NULL, -- delivered | partial | plan | blocked | failed | released
  pr_url      VARCHAR(300) NULL,
  patch       MEDIUMTEXT NULL,
  summary     TEXT NULL,
  handoff     TEXT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_task (task_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS volunteers (
  handle      VARCHAR(40) PRIMARY KEY,
  first_seen  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  shifts      INT NOT NULL DEFAULT 0,
  deliveries  INT NOT NULL DEFAULT 0,
  points      INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS events (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind        VARCHAR(16) NOT NULL, -- posted | verified | claimed | delivered | partial | plan | blocked | merged | ...
  message     VARCHAR(300) NOT NULL,
  task_id     INT UNSIGNED NULL,
  volunteer   VARCHAR(40) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_hits (
  bucket      VARCHAR(80) NOT NULL,
  hit_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_bucket (bucket, hit_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- v2: review shifts, issue import, teams, calibration, mail.
ALTER TABLE tasks ADD COLUMN IF NOT EXISTS kind VARCHAR(8) NOT NULL DEFAULT 'work';
ALTER TABLE tasks ADD COLUMN IF NOT EXISTS review_of INT UNSIGNED NULL;
ALTER TABLE tasks ADD COLUMN IF NOT EXISTS author VARCHAR(40) NULL;
ALTER TABLE tasks ADD COLUMN IF NOT EXISTS review_state VARCHAR(12) NULL;
ALTER TABLE tasks ADD COLUMN IF NOT EXISTS review_rounds INT NOT NULL DEFAULT 0;
ALTER TABLE tasks ADD COLUMN IF NOT EXISTS source VARCHAR(8) NOT NULL DEFAULT 'form';
ALTER TABLE tasks ADD COLUMN IF NOT EXISTS issue_number INT NULL;
ALTER TABLE tasks ADD COLUMN IF NOT EXISTS notify_email VARCHAR(200) NULL;
ALTER TABLE tasks ADD COLUMN IF NOT EXISTS merge_lease_until DATETIME NULL;
ALTER TABLE tasks ADD INDEX IF NOT EXISTS k_issue (repo, issue_number);
ALTER TABLE tasks ADD INDEX IF NOT EXISTS k_review (review_of);
ALTER TABLE leases ADD COLUMN IF NOT EXISTS kind VARCHAR(8) NOT NULL DEFAULT 'work';
ALTER TABLE reports ADD COLUMN IF NOT EXISTS verdict VARCHAR(10) NULL;
ALTER TABLE reports ADD COLUMN IF NOT EXISTS minutes INT NULL;
ALTER TABLE reports ADD COLUMN IF NOT EXISTS budget_pct INT NULL;
ALTER TABLE reports ADD COLUMN IF NOT EXISTS tokens INT NULL;
ALTER TABLE reports ADD COLUMN IF NOT EXISTS model VARCHAR(60) NULL;
ALTER TABLE reports ADD COLUMN IF NOT EXISTS size CHAR(1) NULL;
ALTER TABLE reports ADD COLUMN IF NOT EXISTS kind VARCHAR(8) NULL;
ALTER TABLE volunteers ADD COLUMN IF NOT EXISTS team VARCHAR(40) NULL;
ALTER TABLE volunteers ADD INDEX IF NOT EXISTS k_team (team);
-- Optional volunteer passkey: SHA-256 of the key; once set, claims for the handle must carry it.
ALTER TABLE volunteers ADD COLUMN IF NOT EXISTS passkey_hash CHAR(64) NULL;

CREATE TABLE IF NOT EXISTS repos (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  repo              VARCHAR(140) NOT NULL,
  key_hash          CHAR(64) NULL,          -- live maintainer key (after verification)
  pending_code      VARCHAR(40) NULL,       -- verify code waiting to appear in .nightshift.yml
  pending_key_hash  CHAR(64) NULL,
  maintainer_handle VARCHAR(40) NULL,
  email             VARCHAR(200) NULL,
  import_label      VARCHAR(50) NOT NULL DEFAULT 'nightshift',
  verified_at       DATETIME NULL,
  last_sync         DATETIME NULL,
  etag              VARCHAR(120) NULL,
  sync_note         VARCHAR(300) NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY u_repo (repo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS outbox (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  to_email    VARCHAR(200) NOT NULL,
  subject     VARCHAR(200) NOT NULL,
  body        TEXT NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at     DATETIME NULL,
  attempts    INT NOT NULL DEFAULT 0,
  error       VARCHAR(300) NULL,
  KEY k_unsent (sent_at, attempts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS unsubscribed (
  email_hash  CHAR(64) PRIMARY KEY,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kv (
  k           VARCHAR(60) PRIMARY KEY,
  v           TEXT NULL,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE repos ADD COLUMN IF NOT EXISTS pending_email VARCHAR(200) NULL;
ALTER TABLE repos ADD COLUMN IF NOT EXISTS pending_handle VARCHAR(40) NULL;

-- Canonical repo ids are longer for GitLab subgroups and Codeberg ("gitlab.com/group/sub/name").
ALTER TABLE tasks MODIFY COLUMN repo VARCHAR(255) NOT NULL;
ALTER TABLE repos MODIFY COLUMN repo VARCHAR(255) NOT NULL;
