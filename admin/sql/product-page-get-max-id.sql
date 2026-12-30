-- Below the admin threshold: page ids from 2000 are reserved for admin pages (OsmiumAdmin::ADMIN_PAGE_ID_THRESHOLD)
SELECT
    MAX(page_id) AS max_id
FROM
    { PREFIX }products_pages
WHERE
    page_id < 2000;
