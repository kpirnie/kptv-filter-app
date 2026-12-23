DELIMITER ;;
CREATE PROCEDURE `RemoveOwnedMissingStreams` (
    IN `p_user_id` BIGINT,
    IN `p_missing_ids` JSON,
    IN `p_delete_streams` BOOLEAN
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
BEGIN
    IF `p_missing_ids` IS NULL OR JSON_TYPE(`p_missing_ids`) <> 'ARRAY'
        OR JSON_LENGTH(`p_missing_ids`) NOT BETWEEN 1 AND 1000 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid missing-stream selection';
    END IF;

    DELETE m, s, e
    FROM `kptv_stream_missing` m
    INNER JOIN JSON_TABLE(`p_missing_ids`, '$[*]' COLUMNS (`id_text` VARCHAR(32) PATH '$')) req
        ON req.`id_text` REGEXP '^[1-9][0-9]{0,18}$'
        AND m.`id` = CAST(req.`id_text` AS UNSIGNED)
    LEFT JOIN `kptv_streams` s ON `p_delete_streams` = TRUE
        AND s.`id` = m.`stream_id` AND m.`stream_id` > 0
        AND s.`u_id` = m.`u_id` AND s.`p_id` = m.`p_id`
    LEFT JOIN `kptv_stream_episodes` e ON e.`s_id` = s.`id`
        AND e.`u_id` = s.`u_id` AND e.`p_id` = s.`p_id`
    WHERE m.`u_id` = `p_user_id`;

    SELECT ROW_COUNT() AS `affected`;
END
;;
DELIMITER ;
