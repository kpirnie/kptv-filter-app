DELIMITER ;;
CREATE PROCEDURE `GetOrIssueExportToken` (
    IN `p_user_id` BIGINT,
    IN `p_token` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin,
    IN `p_replace` BOOLEAN
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
BEGIN
    UPDATE `kptv_users`
    SET `export_token` = `p_token`
    WHERE `id` = `p_user_id`
        AND `u_active` = 1
        AND `p_token` <> ''
        AND (`p_replace` = TRUE OR `export_token` IS NULL OR `export_token` = '');

    SELECT `export_token`
    FROM `kptv_users`
    WHERE `id` = `p_user_id` AND `u_active` = 1;
END
;;
DELIMITER ;
