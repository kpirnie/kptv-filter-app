DROP PROCEDURE IF EXISTS `CleanupStreams`;
DELIMITER ;;
CREATE PROCEDURE `CleanupStreams`()
BEGIN
    START TRANSACTION;
    
    DELETE FROM `kptv_streams`
    WHERE NOT EXISTS (
        SELECT 1
        FROM `kptv_stream_providers`
        WHERE `kptv_stream_providers`.`id` = `kptv_streams`.`p_id`
    );

    DELETE FROM `kptv_stream_episodes`
    WHERE NOT EXISTS (
        SELECT 1
        FROM `kptv_streams`
        WHERE `kptv_streams`.`id` = `kptv_stream_episodes`.`s_id`
    );
    
    DELETE s1
    FROM `kptv_streams` s1
    LEFT JOIN (
        SELECT MAX(`id`) AS max_id, `s_stream_uri`
        FROM `kptv_streams`
        GROUP BY `s_stream_uri`
    ) s2 ON s1.`id` = s2.max_id
    WHERE s2.max_id IS NULL;
    
    TRUNCATE TABLE `kptv_stream_temp`;

    COMMIT;
END
;;
DELIMITER ;

DROP PROCEDURE IF EXISTS `DeleteAllMissing`;
DELIMITER ;;
CREATE PROCEDURE `DeleteAllMissing`()
BEGIN
    
    DELETE FROM `kptv_streams`
    WHERE `id` IN (
        SELECT `stream_id` FROM `kptv_stream_missing`
        WHERE `stream_id` > 0
    );
    
    TRUNCATE `kptv_stream_missing`;
END
;;
DELIMITER ;

DROP PROCEDURE IF EXISTS `ResetStreamIDs`;
DELIMITER ;;
CREATE PROCEDURE `ResetStreamIDs`()
BEGIN
    DECLARE v_max_id BIGINT;
    DECLARE v_next_val BIGINT;
    DECLARE v_sql TEXT;

    SET FOREIGN_KEY_CHECKS = 0;
    
    ALTER TABLE `kptv_streams` MODIFY `id` BIGINT NOT NULL;
    ALTER TABLE `kptv_streams` DROP PRIMARY KEY;
    
    SET @counter = 0;
    UPDATE `kptv_streams`
    SET id = (@counter := @counter + 1)
    ORDER BY `id`;
    
    ALTER TABLE `kptv_streams`
    MODIFY `id` BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY;

    SELECT COALESCE(MAX(`id`), 0) INTO v_max_id FROM `kptv_streams`;
    SET v_next_val = v_max_id + 1;
    SET v_sql = CONCAT('ALTER TABLE kptv_streams AUTO_INCREMENT = ', v_next_val);

    PREPARE stmt FROM v_sql;
    EXECUTE stmt;
    DEALLOCATE PREPARE stmt;

    SET FOREIGN_KEY_CHECKS = 1;
END
;;
DELIMITER ;

DROP PROCEDURE IF EXISTS `UpdateStreamGroups`;
DELIMITER ;;
CREATE PROCEDURE `UpdateStreamGroups`()
BEGIN
    UPDATE `kptv_streams`
    SET `s_tvg_group` = CASE `s_type_id`
            WHEN 0 THEN 'Live'
            WHEN 5 THEN '24/7 Shows'
            WHEN 10 THEN 'Series'
        END
    WHERE `u_id` = 1001 AND `s_active` = 1
      AND `s_type_id` IN (0, 5, 10);
END
;;
DELIMITER ;
