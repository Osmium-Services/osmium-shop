-- A brand's description: shown under the heading on the brand's own page. Empty for a brand with none.

ALTER TABLE `{PREFIX}productbrands`
  ADD COLUMN `description` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Shown under the heading on the brand''s page' AFTER `logo`;
