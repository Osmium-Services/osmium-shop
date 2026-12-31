-- Record a payment that arrived after the order closed. The marker holds the payment's own
-- reference, so a provider sending the same event again adds nothing.
UPDATE {PREFIX}shop_orders
SET admin_notes = TRIM(BOTH '\n' FROM CONCAT(COALESCE(admin_notes, ''), '\n', :note))
WHERE id = :id
  AND status IN ('failed', 'cancelled')
  AND INSTR(COALESCE(admin_notes, ''), :marker) = 0
