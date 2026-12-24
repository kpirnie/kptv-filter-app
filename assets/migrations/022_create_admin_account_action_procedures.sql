CREATE PROCEDURE `ToggleUserActiveStatus` (
    IN `p_user_id` BIGINT,
    IN `p_current_user_id` BIGINT
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
UPDATE `kptv_users`
SET `u_active` = IF(`u_active`, 0, 1)
WHERE `id` = `p_user_id` AND `id` <> `p_current_user_id`;

CREATE PROCEDURE `UnlockUserAccount` (IN `p_user_id` BIGINT)
MODIFIES SQL DATA
SQL SECURITY INVOKER
UPDATE `kptv_users`
SET `login_attempts` = 0, `locked_until` = NULL
WHERE `id` = `p_user_id`;
