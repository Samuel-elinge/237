-- 022: Marketing Performance Module — Phase 6 (Lead, Booking and Sales Tracking)
-- Additive only. listing_enquiries and listing_bookings are NOT modified: every enquiry / booking is linked
-- to a lead row (leads.enquiry_id / leads.booking_id) so there is still one booking system and one enquiry inbox.

CREATE TABLE IF NOT EXISTS leads (
  id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  lead_ref             VARCHAR(20)  DEFAULT NULL,                 -- LD-YYYYMM-0001
  business_id          INT UNSIGNED NOT NULL,                     -- listings.id
  source               VARCHAR(20)  NOT NULL DEFAULT 'listing',   -- listing | whatsapp | phone | website_form | booking | landing_page | social
  campaign_id          INT UNSIGNED DEFAULT NULL,                 -- marketing_campaigns.id
  campaign_attr        VARCHAR(12)  DEFAULT NULL,                 -- last_touch (derived from the visitor session) | manual
  enquiry_id           INT UNSIGNED DEFAULT NULL,                 -- listing_enquiries.id (one lead per enquiry)
  booking_id           INT UNSIGNED DEFAULT NULL,                 -- listing_bookings.id  (one lead per booking)
  enquiry_type         VARCHAR(16)  NOT NULL DEFAULT 'general',   -- general | quote | booking | product | support | other
  contact_name         VARCHAR(120) DEFAULT NULL,                 -- manual leads only; linked leads read the enquiry / booking
  contact_phone        VARCHAR(40)  DEFAULT NULL,
  contact_email        VARCHAR(160) DEFAULT NULL,
  enquiry_date         DATETIME     NOT NULL,
  status               VARCHAR(12)  NOT NULL DEFAULT 'new',       -- new | contacted | qualified | pending | converted | lost
  assigned_to          INT UNSIGNED DEFAULT NULL,                 -- users.id
  outcome              VARCHAR(30)  DEFAULT NULL,                 -- reason / result once converted or lost
  outcome_note         VARCHAR(255) DEFAULT NULL,
  notes                TEXT         DEFAULT NULL,
  qualified_at         DATETIME     DEFAULT NULL,
  converted_at         DATETIME     DEFAULT NULL,
  lost_at              DATETIME     DEFAULT NULL,
  booking_completed_at DATETIME     DEFAULT NULL,                 -- owner confirms the booked service actually took place
  created_by           INT UNSIGNED DEFAULT NULL,
  created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_lead_ref (lead_ref),
  UNIQUE KEY uq_lead_enquiry (enquiry_id),
  UNIQUE KEY uq_lead_booking (booking_id),
  KEY idx_lead_biz_date (business_id, enquiry_date),
  KEY idx_lead_biz_status (business_id, status),
  KEY idx_lead_campaign (campaign_id),
  KEY idx_lead_assigned (assigned_to)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lead_status_log (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  lead_id     INT UNSIGNED NOT NULL,
  old_status  VARCHAR(12)  DEFAULT NULL,
  new_status  VARCHAR(12)  NOT NULL,
  changed_by  INT UNSIGNED DEFAULT NULL,                          -- NULL = automatic (synced from the enquiry / booking)
  note        VARCHAR(255) DEFAULT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_lsl_lead (lead_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sales are reported by the business (manual entry). Revenue figures count status 'completed' only.
CREATE TABLE IF NOT EXISTS sales (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  sale_ref         VARCHAR(20)  DEFAULT NULL,                     -- SL-YYYYMM-0001
  business_id      INT UNSIGNED NOT NULL,
  lead_id          INT UNSIGNED NOT NULL,
  customer_ref     VARCHAR(80)  DEFAULT NULL,
  product_service  VARCHAR(190) DEFAULT NULL,
  sale_value       DECIMAL(14,2) NOT NULL,
  currency         VARCHAR(8)   NOT NULL DEFAULT 'XAF',
  sale_date        DATE         NOT NULL,
  sale_status      VARCHAR(12)  NOT NULL DEFAULT 'completed',     -- pending | confirmed | completed | cancelled | refunded
  source           VARCHAR(20)  DEFAULT NULL,                     -- copied from the lead
  campaign_id      INT UNSIGNED DEFAULT NULL,                     -- copied from the lead, kept in step if the lead's campaign changes
  notes            VARCHAR(255) DEFAULT NULL,
  recorded_by      INT UNSIGNED DEFAULT NULL,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sale_ref (sale_ref),
  KEY idx_sale_biz_date (business_id, sale_date),
  KEY idx_sale_lead (lead_id),
  KEY idx_sale_campaign (campaign_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
