CREATE PROCEDURE `GetActiveLoginCredential` (
    IN `p_username` VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci
)
READS SQL DATA
SQL SECURITY INVOKER
SELECT `id`, `u_pass`, `locked_until` > CURRENT_TIMESTAMP AS `is_locked`
FROM `kptv_users`
WHERE `u_name` = `p_username` AND `u_active` = 1;

CREATE PROCEDURE `RecordFailedLogin` (
    IN `p_user_id` BIGINT,
    IN `p_current_hash` VARBINARY(255),
    IN `p_attempt_limit` INT UNSIGNED,
    IN `p_lock_seconds` INT UNSIGNED
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
UPDATE `kptv_users`
SET `locked_until` = CASE
        WHEN `login_attempts` + 1 >= `p_attempt_limit`
            THEN DATE_ADD(CURRENT_TIMESTAMP, INTERVAL `p_lock_seconds` SECOND)
        ELSE `locked_until`
    END,
    `login_attempts` = LEAST(`login_attempts` + 1, `p_attempt_limit`)
WHERE `id` = `p_user_id`
    AND `u_active` = 1
    AND BINARY `u_pass` = `p_current_hash`
    AND (`locked_until` IS NULL OR `locked_until` <= CURRENT_TIMESTAMP);

DELIMITER ;;
CREATE PROCEDURE `IssueUserSession` (
    IN `p_user_id` BIGINT,
    IN `p_current_hash` VARBINARY(255),
    IN `p_password_hash` VARCHAR(255) CHARACTER SET ascii,
    IN `p_session_token` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
BEGIN
    UPDATE `kptv_users`
    SET `u_pass` = `p_password_hash`,
        `session_token` = `p_session_token`,
        `login_attempts` = 0,
        `locked_until` = NULL,
        `last_login` = CURRENT_TIMESTAMP
    WHERE `id` = `p_user_id`
        AND `u_active` = 1
        AND BINARY `u_pass` = `p_current_hash`
        AND (`locked_until` IS NULL OR `locked_until` <= CURRENT_TIMESTAMP);

    SELECT ROW_COUNT() AS `changed`;
END
;;
DELIMITER ;
