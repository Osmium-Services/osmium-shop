-- A site whose orders table was made before the shop became a service can lack these two columns, because
-- 003 leaves an existing table alone. Without them, looking up an order fails.

ALTER TABLE `{PREFIX}shop_orders`
  ADD COLUMN IF NOT EXISTS `xero_invoice_id` varchar(64) DEFAULT NULL AFTER `admin_notes`,
  ADD COLUMN IF NOT EXISTS `xero_synced_at` datetime DEFAULT NULL AFTER `xero_invoice_id`;
