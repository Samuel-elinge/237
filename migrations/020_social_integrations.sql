-- 020: Marketing Performance Module — Phase 4 (Social Media Analytics Integration)
-- Tokens are stored AES-256-GCM encrypted (key = SOCIAL_TOKEN_KEY in server config). Passwords are never requested.

CREATE TABLE IF NOT EXISTS social_accounts (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id      INT UNSIGNED NOT NULL,                     -- listings.id
  platform         VARCHAR(12)  NOT NULL,                     -- facebook | instagram | tiktok
  external_id      VARCHAR(64)  NOT NULL,                     -- Page id / IG user id / TikTok open_id
  display_name     VARCHAR(190) DEFAULT NULL,
  username         VARCHAR(120) DEFAULT NULL,
  profile_url      VARCHAR(255) DEFAULT NULL,
  status           VARCHAR(14)  NOT NULL DEFAULT 'active',    -- active | expired | revoked | error | disconnected
  access_token_enc TEXT         DEFAULT NULL,
  refresh_token_enc TEXT        DEFAULT NULL,
  token_expires_at DATETIME     DEFAULT NULL,
  scopes           VARCHAR(500) DEFAULT NULL,
  connected_by     INT UNSIGNED DEFAULT NULL,                 -- users.id
  connected_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  disconnected_at  DATETIME     DEFAULT NULL,
  last_sync_at     DATETIME     DEFAULT NULL,                 -- last attempt
  last_success_at  DATETIME     DEFAULT NULL,                 -- last fully/partly successful sync
  sync_status      VARCHAR(14)  NOT NULL DEFAULT 'pending',   -- pending | success | partial | failed | rate_limited
  last_error_code  VARCHAR(40)  DEFAULT NULL,
  last_error       VARCHAR(255) DEFAULT NULL,
  retry_after      DATETIME     DEFAULT NULL,                 -- set on rate limits / outages
  unavailable_metrics VARCHAR(500) DEFAULT NULL,              -- comma list of metrics the platform refused on last sync
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sa (business_id, platform, external_id),
  KEY idx_sa_status (status, last_success_at),
  KEY idx_sa_business (business_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per account × metric × day. Historical daily snapshots; never overwritten with zeros for missing data.
CREATE TABLE IF NOT EXISTS social_metrics (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  account_id   INT UNSIGNED NOT NULL,
  business_id  INT UNSIGNED NOT NULL,
  platform     VARCHAR(12)  NOT NULL,
  metric       VARCHAR(48)  NOT NULL,                         -- e.g. followers, reach, views, engagement
  period       VARCHAR(10)  NOT NULL DEFAULT 'day',           -- day (activity during date) | snapshot (state at date)
  metric_date  DATE         NOT NULL,
  value        DECIMAL(20,2) NOT NULL,
  retrieved_at DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sm (account_id, metric, period, metric_date),
  KEY idx_sm_biz (business_id, platform, metric_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Content performance (latest known totals per post/video)
CREATE TABLE IF NOT EXISTS social_posts (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  account_id    INT UNSIGNED NOT NULL,
  business_id   INT UNSIGNED NOT NULL,
  platform      VARCHAR(12)  NOT NULL,
  external_id   VARCHAR(80)  NOT NULL,
  posted_at     DATETIME     DEFAULT NULL,
  title         VARCHAR(300) DEFAULT NULL,
  permalink     VARCHAR(500) DEFAULT NULL,
  media_type    VARCHAR(24)  DEFAULT NULL,                    -- post | photo | video | reel | carousel ...
  is_video      TINYINT(1)   NOT NULL DEFAULT 0,
  views         INT UNSIGNED DEFAULT NULL,                    -- NULL = not provided by the platform
  reach         INT UNSIGNED DEFAULT NULL,
  likes         INT UNSIGNED DEFAULT NULL,                    -- reactions on Facebook
  comments      INT UNSIGNED DEFAULT NULL,
  shares        INT UNSIGNED DEFAULT NULL,
  saves         INT UNSIGNED DEFAULT NULL,
  retrieved_at  DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sp (account_id, external_id),
  KEY idx_sp_biz (business_id, platform, posted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS social_sync_log (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  account_id    INT UNSIGNED DEFAULT NULL,
  business_id   INT UNSIGNED DEFAULT NULL,
  platform      VARCHAR(12)  DEFAULT NULL,
  trigger_type  VARCHAR(10)  NOT NULL DEFAULT 'cron',          -- cron | manual | connect | system
  user_id       INT UNSIGNED DEFAULT NULL,
  started_at    DATETIME     NOT NULL,
  finished_at   DATETIME     DEFAULT NULL,
  status        VARCHAR(14)  NOT NULL,                         -- success | partial | failed | skipped | rate_limited | connected | disconnected
  metrics_stored INT UNSIGNED NOT NULL DEFAULT 0,
  message       VARCHAR(500) DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_ssl_account (account_id, started_at),
  KEY idx_ssl_time (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
