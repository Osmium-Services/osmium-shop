UPDATE {PREFIX}products SET price_exc_tax = :price, updated_at = NOW() WHERE id = :id AND deleted_at IS NULL
