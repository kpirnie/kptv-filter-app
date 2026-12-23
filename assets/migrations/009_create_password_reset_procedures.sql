ALTER TABLE `kptv_users`
    ADD COLUMN `password_reset_hash` BINARY(32) DEFAULT NULL,
    ADD COLUMN `password_reset_expires` DATETIME DEFAULT NULL,
    ADD UNIQUE INDEX `idx_password_reset_hash` (`password_reset_hash`);

DELIMITER ;;
CREATE PROCEDURE `IssuePasswordReset` (
    IN `p_username` VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci,
    IN `p_email` VARCHAR(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci,
    IN `p_reset_hash` CHAR(64) CHARACTER SET ascii
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
BEGIN
    UPDATE `kptv_users`
    SET `password_reset_hash` = UNHEX(`p_reset_hash`),
        `password_reset_expires` = DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 30 MINUTE)
    WHERE `u_name` = `p_username` AND `u_email` = `p_email` AND `u_active` = 1;

    SELECT `u_email`
    FROM `kptv_users`
    WHERE `password_reset_hash` = UNHEX(`p_reset_hash`) AND `u_active` = 1;
END
;;
CREATE PROCEDURE `GetPasswordResetUser` (IN `p_reset_hash` CHAR(64) CHARACTER SET ascii)
READS SQL DATA
SQL SECURITY INVOKER
SELECT `id`
FROM `kptv_users`
WHERE `password_reset_hash` = UNHEX(`p_reset_hash`)
    AND `password_reset_expires` > CURRENT_TIMESTAMP
    AND `u_active` = 1
;;
CREATE PROCEDURE `ConsumePasswordReset` (
    IN `p_reset_hash` CHAR(64) CHARACTER SET ascii,
    IN `p_password_hash` VARCHAR(255) CHARACTER SET ascii
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
BEGIN
    UPDATE `kptv_users`
    SET `u_pass` = `p_password_hash`,
        `password_reset_hash` = NULL,
        `password_reset_expires` = NULL,
        `session_token` = NULL,
        `login_attempts` = 0,
        `locked_until` = NULL,
        `u_updated` = CURRENT_TIMESTAMP
    WHERE `password_reset_hash` = UNHEX(`p_reset_hash`)
        AND `password_reset_expires` > CURRENT_TIMESTAMP
        AND `u_active` = 1;

    SELECT ROW_COUNT() AS `changed`;
END
;;
DELIMITER ;
