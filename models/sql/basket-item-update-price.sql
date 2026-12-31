UPDATE {PREFIX}checkout_basket_items
SET unit_price_exc_tax = :unit_price_exc_tax,
    weight = :weight
WHERE id = :id
  AND basket_id = :basket_id
