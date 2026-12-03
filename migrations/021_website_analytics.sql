-- 021: Marketing Performance Module — Phase 5 (Website Analytics Integration: Google Analytics 4 + Search Console)
-- One connected Google account per business. Tokens AES-256-GCM encrypted (SOCIAL_TOKEN_KEY). Read-only scopes.

CREATE TABLE IF NOT EXISTS web_accounts (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id      INT UNSIGNED NOT NULL,                      -- listings.id
  domain           VARCHAR(190) NOT NULL,                      -- normalised host entered by the business (no scheme, no www)
  google_email     VARCHAR(190) DEFAULT NULL,
  access_token_enc TEXT         DEFAULT NULL,
  refresh_token_enc TEXT        DEFAULT NULL,
  token_expires_at DATETIME     DEFAULT NULL,
  scopes           VARCHAR(500) DEFAULT NULL,
  ga4_property_id  VARCHAR(30)  DEFAULT NULL,                  -- numeric property id
  ga4_property_name VARCHAR(190) DEFAULT NULL,
  ga4_verified_host VARCHAR(190) DEFAULT NULL,                 -- web data-stream host that matched the domain
  gsc_site_url     VARCHAR(255) DEFAULT NULL,                  -- e.g. sc-domain:example.com or https://example.com/
  status           VARCHAR(14)  NOT NULL DEFAULT 'active',     -- active | expired | revoked | disconnected
  connected_by     INT UNSIGNED DEFAULT NULL,
  connected_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  disconnected_at  DATETIME     DEFAULT NULL,
  last_sync_at     DATETIME     DEFAULT NULL,
  last_success_at  DATETIME     DEFAULT NULL,
  sync_status      VARCHAR(14)  NOT NULL DEFAULT 'pending',    -- pending | success | partial | failed | rate_limited
  last_error_code  VARCHAR(40)  DEFAULT NULL,
  last_error       VARCHAR(255) DEFAULT NULL,
  retry_after      DATETIME     DEFAULT NULL,
  unavailable_metrics VARCHAR(500) DEFAULT NULL,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_wa_business (business_id),
  KEY idx_wa_status (status, last_success_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Daily metric snapshots (ga4: active_users, total_users, sessions, page_views, engagement_rate, key_events | gsc: clicks, impressions, ctr, position)
CREATE TABLE IF NOT EXISTS web_metrics (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  account_id   INT UNSIGNED NOT NULL,
  business_id  INT UNSIGNED NOT NULL,
  source       VARCHAR(6)   NOT NULL,                          -- ga4 | gsc
  metric       VARCHAR(40)  NOT NULL,
  metric_date  DATE         NOT NULL,
  value        DECIMAL(20,4) NOT NULL,
  retrieved_at DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_wm (account_id, source, metric, metric_date),
  KEY idx_wm_biz (business_id, source, metric_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ranked breakdowns for the most recent reporting window (replaced on every sync).
-- kind: ga4_page | ga4_landing | ga4_channel | ga4_source | ga4_device | ga4_campaign | ga4_event | gsc_query | gsc_page
-- m1..m4 meaning per kind is documented in includes/website-analytics.php (webBreakdownCols)
CREATE TABLE IF NOT EXISTS web_breakdowns (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  account_id   INT UNSIGNED NOT NULL,
  business_id  INT UNSIGNED NOT NULL,
  kind         VARCHAR(16)  NOT NULL,
  item         VARCHAR(400) NOT NULL,
  range_from   DATE         NOT NULL,
  range_to     DATE         NOT NULL,
  m1           DECIMAL(20,4) DEFAULT NULL,
  m2           DECIMAL(20,4) DEFAULT NULL,
  m3           DECIMAL(20,4) DEFAULT NULL,
  m4           DECIMAL(20,4) DEFAULT NULL,
  retrieved_at DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY idx_wb (account_id, kind, range_to)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS web_sync_log (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  account_id    INT UNSIGNED DEFAULT NULL,
  business_id   INT UNSIGNED DEFAULT NULL,
  trigger_type  VARCHAR(10)  NOT NULL DEFAULT 'cron',
  user_id       INT UNSIGNED DEFAULT NULL,
  started_at    DATETIME     NOT NULL,
  finished_at   DATETIME     DEFAULT NULL,
  status        VARCHAR(14)  NOT NULL,
  rows_stored   INT UNSIGNED NOT NULL DEFAULT 0,
  message       VARCHAR(500) DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_wsl_account (account_id, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
