UPDATE {PREFIX}shop_orders
SET admin_notes = TRIM(BOTH '\n' FROM CONCAT(COALESCE(admin_notes, ''), '\n', :note)),
    payment_hold = NULL
WHERE id = :id
  AND payment_hold IS NOT NULL
