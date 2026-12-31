-- One statement, so the hold and its note cannot part. The same reason twice changes nothing:
-- providers send an event again when they are not sure it arrived.
UPDATE {PREFIX}shop_orders
SET admin_notes = TRIM(BOTH '\n' FROM CONCAT(COALESCE(admin_notes, ''), '\n', :note)),
    payment_hold = :reason
WHERE id = :id
  AND (payment_hold IS NULL OR payment_hold <> :same_reason)
