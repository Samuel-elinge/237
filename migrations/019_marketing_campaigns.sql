-- 019: Marketing Performance Module — Phase 2 (Campaign Management & Attribution)
-- Note: the pre-existing `campaigns` table belongs to the Creator / Growth Partner programme,
-- so the marketing campaigns live in `marketing_campaigns`.

CREATE TABLE IF NOT EXISTS marketing_campaigns (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  campaign_code       VARCHAR(20)  NOT NULL,                 -- internal unique identifier used in links (cid=)
  name                VARCHAR(150) NOT NULL,
  description         TEXT         DEFAULT NULL,
  business_id         INT UNSIGNED NOT NULL,                 -- listings.id
  campaign_type       VARCHAR(30)  NOT NULL DEFAULT 'brand_awareness',
  channel             VARCHAR(30)  NOT NULL DEFAULT 'other',
  start_date          DATE         DEFAULT NULL,
  end_date            DATE         DEFAULT NULL,
  budget              DECIMAL(12,2) DEFAULT NULL,
  spend               DECIMAL(12,2) DEFAULT NULL,            -- actual expenditure to date
  currency            VARCHAR(8)   NOT NULL DEFAULT 'XAF',
  objective           TEXT         DEFAULT NULL,
  target_audience     TEXT         DEFAULT NULL,
  status              VARCHAR(12)  NOT NULL DEFAULT 'draft', -- draft|scheduled|active|paused|completed|cancelled
  assigned_partner_id INT UNSIGNED DEFAULT NULL,             -- users.id (marketing / growth partner)
  utm_source          VARCHAR(60)  NOT NULL,
  utm_medium          VARCHAR(60)  NOT NULL,
  utm_campaign        VARCHAR(100) NOT NULL,
  utm_content         VARCHAR(100) DEFAULT NULL,
  utm_term            VARCHAR(100) DEFAULT NULL,
  created_by          INT UNSIGNED DEFAULT NULL,
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_mc_code (campaign_code),
  KEY idx_mc_business (business_id),
  KEY idx_mc_partner (assigned_partner_id),
  KEY idx_mc_status (status, start_date, end_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS marketing_campaign_log (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  campaign_id INT UNSIGNED NOT NULL,
  user_id     INT UNSIGNED DEFAULT NULL,
  action      VARCHAR(30)  NOT NULL,                         -- created|updated|status|spend
  detail      VARCHAR(255) DEFAULT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_mcl_campaign (campaign_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
