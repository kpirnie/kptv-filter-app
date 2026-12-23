DELIMITER ;;
CREATE PROCEDURE `CleanupStreamsScoped` (
    IN `p_user_id` BIGINT,
    IN `p_provider_id` BIGINT
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
BEGIN
    DECLARE `v_streams` BIGINT UNSIGNED DEFAULT 0;
    DECLARE `v_episodes` BIGINT UNSIGNED DEFAULT 0;
    DECLARE `v_missing` BIGINT UNSIGNED DEFAULT 0;
    DECLARE `v_staging` BIGINT UNSIGNED DEFAULT 0;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    -- A zero provider ID is used by providerless streams.
    DELETE s
    FROM `kptv_streams` s
    LEFT JOIN `kptv_stream_providers` p ON p.`id` = s.`p_id`
    WHERE s.`p_id` > 0 AND p.`id` IS NULL
        AND (`p_user_id` IS NULL OR s.`u_id` = `p_user_id`)
        AND (`p_provider_id` IS NULL OR s.`p_id` = `p_provider_id`);
    SET `v_streams` = ROW_COUNT();

    DELETE e
    FROM `kptv_stream_episodes` e
    LEFT JOIN `kptv_streams` s ON s.`id` = e.`s_id`
    WHERE s.`id` IS NULL
        AND (`p_user_id` IS NULL OR e.`u_id` = `p_user_id`)
        AND (`p_provider_id` IS NULL OR e.`p_id` = `p_provider_id`);
    SET `v_episodes` = ROW_COUNT();

    DELETE m
    FROM `kptv_stream_missing` m
    LEFT JOIN `kptv_streams` s ON s.`id` = m.`stream_id`
    WHERE m.`stream_id` > 0 AND m.`other_id` = 0 AND s.`id` IS NULL
        AND (`p_user_id` IS NULL OR m.`u_id` = `p_user_id`)
        AND (`p_provider_id` IS NULL OR m.`p_id` = `p_provider_id`);
    SET `v_missing` = ROW_COUNT();

    -- Sync owns the staging rows for each existing provider.
    DELETE t
    FROM `kptv_stream_temp` t
    LEFT JOIN `kptv_stream_providers` p ON p.`id` = t.`p_id`
    WHERE t.`p_id` > 0 AND p.`id` IS NULL
        AND (`p_user_id` IS NULL OR t.`u_id` = `p_user_id`)
        AND (`p_provider_id` IS NULL OR t.`p_id` = `p_provider_id`);
    SET `v_staging` = ROW_COUNT();

    COMMIT;

    SELECT `v_streams` AS `streams`, `v_episodes` AS `episodes`,
        `v_missing` AS `missing`, `v_staging` AS `staging`;
END
;;

CREATE OR REPLACE PROCEDURE `CleanupStreams`()
MODIFIES SQL DATA
SQL SECURITY INVOKER
CALL `CleanupStreamsScoped`(NULL, NULL)
;;
DELIMITER ;
