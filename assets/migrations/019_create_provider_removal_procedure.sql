DELIMITER ;;
CREATE PROCEDURE `RemoveOwnedProviders` (
    IN `p_user_id` BIGINT,
    IN `p_provider_ids` JSON
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
BEGIN
    DECLARE `v_provider_id` BIGINT;
    DECLARE `v_owned` INT UNSIGNED DEFAULT 0;
    DECLARE `v_done` BOOLEAN DEFAULT FALSE;
    DECLARE `providers` CURSOR FOR
        SELECT p.`id`
        FROM `kptv_stream_providers` p
        INNER JOIN JSON_TABLE(`p_provider_ids`, '$[*]' COLUMNS (`id_text` VARCHAR(32) PATH '$')) req
            ON p.`id` = CAST(CASE WHEN req.`id_text` REGEXP '^[1-9][0-9]{0,18}$' THEN req.`id_text` END AS UNSIGNED)
        WHERE p.`u_id` = `p_user_id`
        ORDER BY p.`id`
        FOR UPDATE;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET `v_done` = TRUE;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    IF `p_provider_ids` IS NULL OR JSON_TYPE(`p_provider_ids`) <> 'ARRAY'
        OR JSON_LENGTH(`p_provider_ids`) NOT BETWEEN 1 AND 1000 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid provider selection';
    END IF;

    START TRANSACTION;

    -- Take the same provider-row locks used by sync before touching dependent rows.
    OPEN `providers`;
    count_providers: LOOP
        FETCH `providers` INTO `v_provider_id`;
        IF `v_done` THEN
            LEAVE count_providers;
        END IF;
        SET `v_owned` = `v_owned` + 1;
    END LOOP;
    CLOSE `providers`;

    IF `v_owned` <> JSON_LENGTH(`p_provider_ids`) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Selected provider no longer exists in scope';
    END IF;

    DELETE e
    FROM `kptv_stream_episodes` e
    INNER JOIN JSON_TABLE(`p_provider_ids`, '$[*]' COLUMNS (`id` BIGINT PATH '$')) req ON req.`id` = e.`p_id`
    WHERE e.`u_id` = `p_user_id`;

    DELETE m
    FROM `kptv_stream_missing` m
    INNER JOIN JSON_TABLE(`p_provider_ids`, '$[*]' COLUMNS (`id` BIGINT PATH '$')) req ON req.`id` = m.`p_id`
    WHERE m.`u_id` = `p_user_id`;

    DELETE t
    FROM `kptv_stream_temp` t
    INNER JOIN JSON_TABLE(`p_provider_ids`, '$[*]' COLUMNS (`id` BIGINT PATH '$')) req ON req.`id` = t.`p_id`
    WHERE t.`u_id` = `p_user_id`;

    DELETE s
    FROM `kptv_streams` s
    INNER JOIN JSON_TABLE(`p_provider_ids`, '$[*]' COLUMNS (`id` BIGINT PATH '$')) req ON req.`id` = s.`p_id`
    WHERE s.`u_id` = `p_user_id`;

    DELETE p
    FROM `kptv_stream_providers` p
    INNER JOIN JSON_TABLE(`p_provider_ids`, '$[*]' COLUMNS (`id` BIGINT PATH '$')) req ON req.`id` = p.`id`
    WHERE p.`u_id` = `p_user_id`;

    IF ROW_COUNT() <> `v_owned` THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Provider selection changed during removal';
    END IF;

    COMMIT;

    SELECT `v_owned` AS `removed`;
END
;;
DELIMITER ;
