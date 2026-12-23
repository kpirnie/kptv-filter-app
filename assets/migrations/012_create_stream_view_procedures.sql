CREATE PROCEDURE `ListOwnedProviderNames` (IN `p_user_id` BIGINT)
READS SQL DATA
SQL SECURITY INVOKER
SELECT `id`, `sp_name`
FROM `kptv_stream_providers`
WHERE `u_id` = `p_user_id`
ORDER BY `id`;

CREATE PROCEDURE `ListOwnedStreamGroups` (
    IN `p_user_id` BIGINT,
    IN `p_type_id` TINYINT,
    IN `p_other` BOOLEAN
)
READS SQL DATA
SQL SECURITY INVOKER
SELECT DISTINCT `s_tvg_group`
FROM `kptv_streams`
WHERE `u_id` = `p_user_id`
    AND ((`p_other` = 1 AND `s_other` = 1)
        OR (`p_other` = 0 AND `s_other` = 0 AND `s_type_id` = `p_type_id`))
ORDER BY `s_tvg_group`;

CREATE PROCEDURE `GetOwnedStreamCounts` (IN `p_user_id` BIGINT)
READS SQL DATA
SQL SECURITY INVOKER
SELECT COUNT(*) AS `total_streams`,
    COUNT(CASE WHEN `s_active` = 1 AND `s_type_id` = 0 THEN 1 END) AS `active_live`,
    COUNT(CASE WHEN `s_active` = 1 AND `s_type_id` = 5 THEN 1 END) AS `active_247`,
    COUNT(CASE WHEN `s_active` = 1 AND `s_type_id` = 10 THEN 1 END) AS `active_series`,
    COUNT(CASE WHEN `s_active` = 1 AND `s_type_id` = 4 THEN 1 END) AS `active_vod`
FROM `kptv_streams`
WHERE `u_id` = `p_user_id`;

CREATE PROCEDURE `GetOwnedProviderStreamCounts` (IN `p_user_id` BIGINT)
READS SQL DATA
SQL SECURITY INVOKER
SELECT p.`sp_name` AS `provider_name`,
    COUNT(s.`id`) AS `total_streams`,
    COUNT(CASE WHEN s.`s_active` = 1 AND s.`s_type_id` = 0 THEN 1 END) AS `active_live`,
    COUNT(CASE WHEN s.`s_active` = 1 AND s.`s_type_id` = 5 THEN 1 END) AS `active_247`,
    COUNT(CASE WHEN s.`s_active` = 1 AND s.`s_type_id` = 10 THEN 1 END) AS `active_series`,
    COUNT(CASE WHEN s.`s_active` = 1 AND s.`s_type_id` = 4 THEN 1 END) AS `active_vod`
FROM `kptv_stream_providers` p
LEFT JOIN `kptv_streams` s ON s.`p_id` = p.`id` AND s.`u_id` = p.`u_id`
WHERE p.`u_id` = `p_user_id`
GROUP BY p.`id`, p.`sp_name`, p.`sp_priority`
ORDER BY p.`sp_priority`, p.`sp_name`, p.`id`;
