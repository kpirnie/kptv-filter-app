-- Existing v2 databases. Import with the target database selected.
-- The decimal shape retains the integer range of the previous FLOAT column.
DELIMITER $$
BEGIN NOT ATOMIC
    IF EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'kptv_stream_providers'
            AND COLUMN_NAME = 'sp_cost'
            AND DATA_TYPE = 'float'
    ) THEN
        ALTER TABLE `kptv_stream_providers`
            MODIFY COLUMN `sp_cost` DECIMAL(41,2) NOT NULL DEFAULT 0.00;
    END IF;
END$$

DROP PROCEDURE IF EXISTS `GetOwnedProviderStreamCounts`$$
CREATE PROCEDURE `GetOwnedProviderStreamCounts` (IN `p_user_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT p.`sp_name` AS `provider_name`,
    COUNT(s.`id`) AS `total_streams`,
    COUNT(CASE WHEN s.`s_active` = 1 AND s.`s_other` = 0 AND s.`s_type_id` = 0 THEN 1 END) AS `active_live`,
    COUNT(CASE WHEN s.`s_active` = 1 AND s.`s_other` = 0 AND s.`s_type_id` = 5 THEN 1 END) AS `active_247`,
    COUNT(CASE WHEN s.`s_active` = 1 AND s.`s_other` = 0 AND s.`s_type_id` = 10 THEN 1 END) AS `active_series`,
    COUNT(CASE WHEN s.`s_active` = 1 AND s.`s_other` = 0 AND s.`s_type_id` = 4 THEN 1 END) AS `active_vod`
FROM `kptv_stream_providers` p
LEFT JOIN `kptv_streams` s ON s.`p_id` = p.`id` AND s.`u_id` = p.`u_id`
WHERE p.`u_id` = `p_user_id`
GROUP BY p.`id`, p.`sp_name`, p.`sp_priority`
ORDER BY p.`sp_priority`, p.`sp_name`, p.`id`$$

DROP PROCEDURE IF EXISTS `GetOwnedStreamCounts`$$
CREATE PROCEDURE `GetOwnedStreamCounts` (IN `p_user_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT COUNT(*) AS `total_streams`,
    COUNT(CASE WHEN `s_active` = 1 AND `s_other` = 0 AND `s_type_id` = 0 THEN 1 END) AS `active_live`,
    COUNT(CASE WHEN `s_active` = 1 AND `s_other` = 0 AND `s_type_id` = 5 THEN 1 END) AS `active_247`,
    COUNT(CASE WHEN `s_active` = 1 AND `s_other` = 0 AND `s_type_id` = 10 THEN 1 END) AS `active_series`,
    COUNT(CASE WHEN `s_active` = 1 AND `s_other` = 0 AND `s_type_id` = 4 THEN 1 END) AS `active_vod`
FROM `kptv_streams`
WHERE `u_id` = `p_user_id`$$

DROP PROCEDURE IF EXISTS `RemoveOwnedStreamFilters`$$
CREATE PROCEDURE `RemoveOwnedStreamFilters` (IN p_user_id BIGINT, IN p_filter_ids JSON)
MODIFIES SQL DATA SQL SECURITY INVOKER
BEGIN
    IF p_filter_ids IS NULL OR JSON_TYPE(p_filter_ids) <> 'ARRAY'
        OR JSON_LENGTH(p_filter_ids) NOT BETWEEN 1 AND 1000 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid filter selection';
    END IF;

    DELETE f
    FROM kptv_stream_filters f
    INNER JOIN JSON_TABLE(p_filter_ids, '$[*]' COLUMNS (id_text VARCHAR(32) PATH '$')) req
        ON f.id = CAST(CASE WHEN req.id_text REGEXP '^[1-9][0-9]{0,18}$' THEN req.id_text END AS UNSIGNED)
    WHERE f.u_id = p_user_id;

    SELECT ROW_COUNT() AS affected;
END$$

DELIMITER ;
