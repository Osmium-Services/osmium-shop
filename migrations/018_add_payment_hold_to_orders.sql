-- Why an order must not be sent yet: its payment was disputed or reversed after it was taken.
-- NULL means no hold. The status stays as it is, so stock, invoices and reports are not affected.

ALTER TABLE `{PREFIX}shop_orders`
  ADD COLUMN IF NOT EXISTS `payment_hold` varchar(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Why this order must not be dispatched yet, or NULL' AFTER `payment_payer_email`;
