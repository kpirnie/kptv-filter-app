ALTER TABLE `kptv_users`
    ADD UNIQUE INDEX `idx_export_token` (`export_token`);

CREATE PROCEDURE `FindActiveUserByExportToken` (
    IN `p_token` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin
)
READS SQL DATA
SQL SECURITY INVOKER
SELECT `id`
FROM `kptv_users`
WHERE `export_token` = `p_token`
    AND `p_token` <> ''
    AND `u_active` = 1;
