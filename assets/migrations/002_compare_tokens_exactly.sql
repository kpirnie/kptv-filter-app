ALTER TABLE `kptv_users`
    MODIFY `session_token` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin DEFAULT NULL,
    MODIFY `export_token` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin DEFAULT NULL;

-- Count duplicate issued export-token groups before adding a unique index.
SELECT COUNT(*) AS `duplicate_export_token_groups`
FROM (
    SELECT 1
    FROM `kptv_users`
    WHERE `export_token` IS NOT NULL
    GROUP BY `export_token`
    HAVING COUNT(*) > 1
) AS `duplicates`;
