ALTER TABLE `kptv_users`
    ADD COLUMN `activation_expires` DATETIME DEFAULT NULL;

DELIMITER ;;
CREATE TRIGGER `ClearAccountActivation`
BEFORE UPDATE ON `kptv_users`
FOR EACH ROW
BEGIN
    IF (OLD.`u_active` = 0 AND NEW.`u_active` = 1)
        OR BINARY OLD.`u_email` <> BINARY NEW.`u_email` THEN
        SET NEW.`activation_expires` = NULL, NEW.`u_hash` = '';
    END IF;
END
;;
CREATE PROCEDURE `CheckAccountRegistration` (
    IN `p_username` VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci,
    IN `p_email` VARCHAR(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci
)
READS SQL DATA
SQL SECURITY INVOKER
SELECT
    EXISTS(SELECT 1 FROM `kptv_users` WHERE `u_name` = `p_username`) AS `username_used`,
    EXISTS(SELECT 1 FROM `kptv_users` WHERE `u_email` = `p_email`) AS `email_used`,
    (SELECT `u_pass` FROM `kptv_users`
        WHERE `u_name` = `p_username` AND `u_email` = `p_email` AND `u_active` = 0
            AND `activation_expires` IS NOT NULL) AS `pending_password_hash`
;;
CREATE PROCEDURE `CreatePendingAccount` (
    IN `p_username` VARCHAR(128) CHARACTER SET utf8mb4,
    IN `p_password_hash` VARCHAR(255) CHARACTER SET ascii,
    IN `p_activation_hash` CHAR(64) CHARACTER SET ascii,
    IN `p_email` VARCHAR(512) CHARACTER SET utf8mb4,
    IN `p_last_name` VARCHAR(128) CHARACTER SET utf8mb4,
    IN `p_first_name` VARCHAR(128) CHARACTER SET utf8mb4
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
BEGIN
    INSERT INTO `kptv_users` (`u_name`, `u_pass`, `u_hash`, `u_email`, `u_lname`, `u_fname`, `activation_expires`)
    VALUES (`p_username`, `p_password_hash`, `p_activation_hash`, `p_email`, `p_last_name`, `p_first_name`,
        DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 24 HOUR));

    SELECT `u_email`, `u_fname` FROM `kptv_users` WHERE `id` = LAST_INSERT_ID();
END
;;
CREATE PROCEDURE `RenewPendingAccountActivation` (
    IN `p_username` VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci,
    IN `p_email` VARCHAR(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci,
    IN `p_current_password_hash` VARBINARY(255),
    IN `p_activation_hash` CHAR(64) CHARACTER SET ascii
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
BEGIN
    UPDATE `kptv_users`
    SET `u_hash` = `p_activation_hash`, `activation_expires` = DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 24 HOUR)
    WHERE `u_name` = `p_username` AND `u_email` = `p_email` AND `u_active` = 0
        AND `activation_expires` IS NOT NULL AND BINARY `u_pass` = `p_current_password_hash`;

    SELECT `u_email`, `u_fname`
    FROM `kptv_users`
    WHERE `u_name` = `p_username` AND `u_email` = `p_email` AND `u_active` = 0
        AND `activation_expires` IS NOT NULL AND BINARY `u_hash` = BINARY `p_activation_hash`;
END
;;
CREATE PROCEDURE `ActivatePendingAccount` (
    IN `p_email` VARCHAR(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci,
    IN `p_activation_hash` CHAR(64) CHARACTER SET ascii,
    IN `p_legacy_token` CHAR(64) CHARACTER SET ascii
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
BEGIN
    UPDATE `kptv_users`
    SET `u_active` = 1, `u_hash` = '', `activation_expires` = NULL, `u_updated` = CURRENT_TIMESTAMP
    WHERE `u_email` = `p_email` AND `u_active` = 0 AND `u_hash` <> ''
        AND ((`activation_expires` > CURRENT_TIMESTAMP AND BINARY `u_hash` = BINARY `p_activation_hash`)
            OR (`activation_expires` IS NULL AND `u_created` > DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 24 HOUR)
                AND BINARY `u_hash` = BINARY `p_legacy_token`));

    SELECT ROW_COUNT() AS `changed`;
END
;;
DELIMITER ;
