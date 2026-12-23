DROP PROCEDURE IF EXISTS `DeleteAllMissing`;
DELIMITER ;;
CREATE PROCEDURE `DeleteAllMissing`()
BEGIN
    DELETE m, s, e
    FROM `kptv_stream_missing` m
    LEFT JOIN `kptv_streams` s
        ON s.`id` = m.`stream_id`
        AND m.`stream_id` > 0
        AND s.`u_id` = m.`u_id`
        AND s.`p_id` = m.`p_id`
    LEFT JOIN `kptv_stream_episodes` e
        ON e.`s_id` = s.`id`
        AND e.`u_id` = s.`u_id`
        AND e.`p_id` = s.`p_id`;
END
;;
DELIMITER ;
