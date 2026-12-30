-- Text here now sorts and matches like every other table (utf8mb4_unicode_ci). Stored text is unchanged.

ALTER TABLE `{PREFIX}productcategories_lock` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE `{PREFIX}productoptiontypes` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE `{PREFIX}productoptionvalues` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
