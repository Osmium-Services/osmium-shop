SELECT *
FROM {PREFIX}shop_orders
WHERE order_ref = :order_ref
  AND payment_provider = :payment_provider
LIMIT 1
