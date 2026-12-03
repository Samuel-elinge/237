-- 018 — Marketing Performance Module, Phase 1: analytics foundation
-- Additive only. Existing tables (marketplace_impressions, listing_views,
-- listing_enquiries, listing_bookings) are NOT modified; they are synced in.

CREATE TABLE IF NOT EXISTS analytics_event_types (
  code           VARCHAR(40)  NOT NULL,
  label          VARCHAR(80)  NOT NULL,
  category       VARCHAR(30)  NOT NULL DEFAULT 'engagement',  -- visibility|engagement|conversion|campaign
  dedup_minutes  SMALLINT UNSIGNED NOT NULL DEFAULT 10,
  is_conversion  TINYINT(1)   NOT NULL DEFAULT 0,
  accepts_public TINYINT(1)   NOT NULL DEFAULT 1,             -- may be sent by browsers via the API
  active         TINYINT(1)   NOT NULL DEFAULT 1,
  PRIMARY KEY (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO analytics_event_types (code,label,category,dedup_minutes,is_conversion,accepts_public) VALUES
 ('listing_impression','Listing shown in search results','visibility',5,0,1),
 ('listing_view','Business profile opened','visibility',30,0,1),
 ('whatsapp_click','WhatsApp button clicked','engagement',10,0,1),
 ('phone_click','Phone number clicked','engagement',10,0,1),
 ('email_click','Email clicked','engagement',10,0,1),
 ('website_click','External website clicked','engagement',10,0,1),
 ('directions_click','Directions clicked','engagement',10,0,1),
 ('booking_click','Booking button clicked','engagement',10,0,1),
 ('booking_request','Booking request submitted','conversion',0,1,0),
 ('enquiry_submit','Enquiry form submitted','conversion',0,1,0),
 ('product_view','Product viewed','engagement',10,0,1),
 ('offer_view','Offer viewed','engagement',30,0,1),
 ('offer_click','Offer clicked','engagement',10,0,1),
 ('offer_redeemed','Offer redeemed','conversion',0,1,0),
 ('qr_scan','Business QR code accessed','campaign',30,0,1),
 ('campaign_visit','Visit via campaign link','campaign',30,0,1),
 ('card_interaction','Digital card interaction','engagement',10,0,1);

CREATE TABLE IF NOT EXISTS analytics_events (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id   INT UNSIGNED DEFAULT NULL,          -- listings.id
  campaign_id   INT UNSIGNED DEFAULT NULL,
  event_type    VARCHAR(40)  NOT NULL,
  source        VARCHAR(60)  DEFAULT NULL,
  medium        VARCHAR(60)  DEFAULT NULL,
  campaign      VARCHAR(100) DEFAULT NULL,
  referrer      VARCHAR(255) DEFAULT NULL,          -- host + path only, no query string
  landing_page  VARCHAR(255) DEFAULT NULL,          -- path only
  session_hash  CHAR(64)     DEFAULT NULL,          -- daily-rotating hash, no cookie, no raw IP
  device        VARCHAR(12)  DEFAULT NULL,          -- mobile|tablet|desktop|unknown
  entity_type   VARCHAR(30)  DEFAULT NULL,          -- listing|product|offer|service...
  entity_id     INT UNSIGNED DEFAULT NULL,
  metadata      TEXT         DEFAULT NULL,          -- JSON, PII-scrubbed
  legacy_ref    VARCHAR(40)  DEFAULT NULL,          -- idempotency key for synced historic rows
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_legacy_ref (legacy_ref),
  KEY idx_ae_business_date (business_id, created_at),
  KEY idx_ae_type_date (event_type, created_at),
  KEY idx_ae_campaign (campaign_id),
  KEY idx_ae_session (session_hash, created_at),
  KEY idx_ae_date (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS analytics_sessions (
  session_hash   CHAR(64) NOT NULL,
  first_seen     DATETIME NOT NULL,
  last_seen      DATETIME NOT NULL,
  device         VARCHAR(12) DEFAULT NULL,
  first_source   VARCHAR(60) DEFAULT NULL,
  first_medium   VARCHAR(60) DEFAULT NULL,
  first_campaign VARCHAR(100) DEFAULT NULL,
  event_count    INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (session_hash),
  KEY idx_as_last (last_seen)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS analytics_daily_summaries (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  summary_date    DATE NOT NULL,
  business_id     INT UNSIGNED NOT NULL DEFAULT 0,   -- 0 = not tied to a business
  event_type      VARCHAR(40)  NOT NULL,
  source          VARCHAR(60)  NOT NULL DEFAULT '',
  medium          VARCHAR(60)  NOT NULL DEFAULT '',
  campaign        VARCHAR(100) NOT NULL DEFAULT '',
  event_count     INT UNSIGNED NOT NULL DEFAULT 0,
  unique_sessions INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ads (summary_date, business_id, event_type, source, medium, campaign),
  KEY idx_ads_business (business_id, summary_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS analytics_failed_events (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  reason      VARCHAR(40) NOT NULL,
  payload     VARCHAR(600) DEFAULT NULL,
  client_hash CHAR(16) DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_af_date (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS analytics_sync_state (
  name       VARCHAR(40) NOT NULL,
  last_id    BIGINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at DATETIME DEFAULT NULL,
  PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
