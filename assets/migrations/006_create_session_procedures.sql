CREATE PROCEDURE `GetActiveSessionUser` (
    IN `p_user_id` BIGINT,
    IN `p_token` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin,
    IN `p_max_age_seconds` INT UNSIGNED
)
READS SQL DATA
SQL SECURITY INVOKER
SELECT `id`, `u_name`, `u_email`, `u_role`, `u_fname`, `u_lname`
FROM `kptv_users`
WHERE `id` = `p_user_id`
    AND `u_active` = 1
    AND `session_token` = `p_token`
    AND `p_token` <> ''
    AND `last_login` >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL `p_max_age_seconds` SECOND);

CREATE PROCEDURE `RevokeUserSession` (
    IN `p_user_id` BIGINT,
    IN `p_token` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
UPDATE `kptv_users`
SET `session_token` = NULL
WHERE `id` = `p_user_id`
    AND `session_token` = `p_token`
    AND `p_token` <> '';
