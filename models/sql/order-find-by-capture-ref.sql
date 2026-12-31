SELECT *
FROM {PREFIX}shop_orders
WHERE payment_capture_ref = :payment_capture_ref
  AND payment_provider = :payment_provider
LIMIT 1
