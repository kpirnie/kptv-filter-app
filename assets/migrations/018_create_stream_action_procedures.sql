DELIMITER ;;
CREATE PROCEDURE `MoveOwnedStreams` (
    IN `p_user_id` BIGINT,
    IN `p_stream_ids` JSON,
    IN `p_target_type` TINYINT,
    IN `p_source_type` TINYINT,
    IN `p_source_active` BOOLEAN
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
BEGIN
    IF `p_stream_ids` IS NULL OR JSON_TYPE(`p_stream_ids`) <> 'ARRAY'
        OR JSON_LENGTH(`p_stream_ids`) NOT BETWEEN 1 AND 1000
        OR `p_target_type` IS NULL OR `p_target_type` NOT IN (0, 4, 5, 10, 99) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid stream move selection';
    END IF;

    UPDATE `kptv_streams` s
    INNER JOIN JSON_TABLE(`p_stream_ids`, '$[*]' COLUMNS (`id_text` VARCHAR(32) PATH '$')) req
        ON s.`id` = CAST(CASE WHEN req.`id_text` REGEXP '^[1-9][0-9]{0,18}$' THEN req.`id_text` END AS UNSIGNED)
    SET s.`s_type_id` = CASE WHEN `p_target_type` = 99 THEN s.`s_type_id` ELSE `p_target_type` END,
        s.`s_other` = (`p_target_type` = 99)
    WHERE s.`u_id` = `p_user_id`
        AND (`p_source_active` IS NULL OR s.`s_active` = `p_source_active`)
        AND (`p_source_type` IS NULL OR (`p_source_type` = 99 AND s.`s_other` = 1)
            OR (`p_source_type` <> 99 AND s.`s_other` = 0 AND s.`s_type_id` = `p_source_type`));

    SELECT ROW_COUNT() AS `affected`;
END
;;
CREATE PROCEDURE `ToggleOwnedStreamsActive` (
    IN `p_user_id` BIGINT,
    IN `p_stream_ids` JSON,
    IN `p_source_type` TINYINT,
    IN `p_source_active` BOOLEAN
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
BEGIN
    IF `p_stream_ids` IS NULL OR JSON_TYPE(`p_stream_ids`) <> 'ARRAY'
        OR JSON_LENGTH(`p_stream_ids`) NOT BETWEEN 1 AND 1000
        OR `p_source_type` IS NULL OR `p_source_type` NOT IN (0, 4, 5, 10) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid stream activation selection';
    END IF;

    UPDATE `kptv_streams` s
    INNER JOIN JSON_TABLE(`p_stream_ids`, '$[*]' COLUMNS (`id_text` VARCHAR(32) PATH '$')) req
        ON s.`id` = CAST(CASE WHEN req.`id_text` REGEXP '^[1-9][0-9]{0,18}$' THEN req.`id_text` END AS UNSIGNED)
    SET s.`s_active` = NOT s.`s_active`
    WHERE s.`u_id` = `p_user_id` AND s.`s_other` = 0 AND s.`s_type_id` = `p_source_type`
        AND (`p_source_active` IS NULL OR s.`s_active` = `p_source_active`);

    SELECT ROW_COUNT() AS `affected`;
END
;;
DELIMITER ;
