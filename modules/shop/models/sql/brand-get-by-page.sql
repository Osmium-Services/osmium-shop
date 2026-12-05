SELECT id, name, info_external, logo, description
FROM { TABLE }
WHERE page_id = :pageID
    AND deleted_at IS NULL
