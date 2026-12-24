CREATE PROCEDURE `GetActiveXtreamUser` (IN `p_user_id` BIGINT)
READS SQL DATA
SQL SECURITY INVOKER
SELECT `id`, `u_name`, `u_email`, `u_created`
FROM `kptv_users`
WHERE `id` = `p_user_id` AND `u_active` = 1;
