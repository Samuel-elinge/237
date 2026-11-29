-- Reviews moderation: flagged column (already applied on live 2026-11-29)
ALTER TABLE reviews ADD COLUMN flagged TINYINT(1) NOT NULL DEFAULT 0;
