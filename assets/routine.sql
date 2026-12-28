SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;


DELIMITER $$
DROP PROCEDURE IF EXISTS `ActivatePendingAccount`$$
CREATE PROCEDURE `ActivatePendingAccount` (IN `p_email` VARCHAR(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci, IN `p_activation_hash` CHAR(64) CHARACTER SET ascii, IN `p_legacy_token` CHAR(64) CHARACTER SET ascii)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    UPDATE `kptv_users`
    SET `u_active` = 1, `u_hash` = '', `activation_expires` = NULL, `u_updated` = CURRENT_TIMESTAMP
    WHERE `u_email` = `p_email` AND `u_active` = 0 AND `u_hash` <> ''
        AND ((`activation_expires` > CURRENT_TIMESTAMP AND BINARY `u_hash` = BINARY `p_activation_hash`)
            OR (`activation_expires` IS NULL AND `u_created` > DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 24 HOUR)
                AND BINARY `u_hash` = BINARY `p_legacy_token`));

    SELECT ROW_COUNT() AS `changed`;
END$$

DROP PROCEDURE IF EXISTS `BackfillSyncStreamGroup`$$
CREATE PROCEDURE `BackfillSyncStreamGroup` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_stream_id` BIGINT, IN `p_group` VARCHAR(1024), IN `p_type` TINYINT, IN `p_name` VARCHAR(1024) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci, IN `p_uri` VARCHAR(2048) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    UPDATE kptv_streams
    SET s_tvg_group = p_group, s_updated = s_updated
    WHERE u_id = p_user_id AND p_id = p_provider_id AND id = p_stream_id
        AND s_type_id = p_type AND s_orig_name = p_name AND s_stream_uri = p_uri
        AND COALESCE(s_tvg_group, '') = '';
    SELECT ROW_COUNT() AS affected;
END$$

DROP PROCEDURE IF EXISTS `ChangeActiveUserPassword`$$
CREATE PROCEDURE `ChangeActiveUserPassword` (IN `p_new_hash` VARCHAR(255), IN `p_user_id` BIGINT, IN `p_current_hash` VARBINARY(255))  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    UPDATE kptv_users
    SET u_pass = p_new_hash, session_token = NULL, password_reset_hash = NULL,
        password_reset_expires = NULL, login_attempts = 0, locked_until = NULL,
        u_updated = CURRENT_TIMESTAMP
    WHERE id = p_user_id AND u_active = 1 AND BINARY u_pass = BINARY p_current_hash;
    SELECT ROW_COUNT() AS affected;
END$$

DROP PROCEDURE IF EXISTS `CheckAccountRegistration`$$
CREATE PROCEDURE `CheckAccountRegistration` (IN `p_username` VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci, IN `p_email` VARCHAR(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci)  READS SQL DATA SQL SECURITY INVOKER SELECT
    EXISTS(SELECT 1 FROM `kptv_users` WHERE `u_name` = `p_username`) AS `username_used`,
    EXISTS(SELECT 1 FROM `kptv_users` WHERE `u_email` = `p_email`) AS `email_used`,
    (SELECT `u_pass` FROM `kptv_users`
        WHERE `u_name` = `p_username` AND `u_email` = `p_email` AND `u_active` = 0
            AND `activation_expires` IS NOT NULL) AS `pending_password_hash`$$

DROP PROCEDURE IF EXISTS `CleanupStreams`$$
CREATE PROCEDURE `CleanupStreams` ()  MODIFIES SQL DATA SQL SECURITY INVOKER CALL `CleanupStreamsScoped`(NULL, NULL)$$

DROP PROCEDURE IF EXISTS `CleanupStreamsScoped`$$
CREATE PROCEDURE `CleanupStreamsScoped` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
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
END$$

DROP PROCEDURE IF EXISTS `ClearOwnedSyncStage`$$
CREATE PROCEDURE `ClearOwnedSyncStage` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_batch_type` TINYINT)  MODIFIES SQL DATA SQL SECURITY INVOKER DELETE FROM `kptv_stream_temp`
WHERE `u_id` = `p_user_id` AND `p_id` = `p_provider_id`
    AND (`s_type_id` = `p_batch_type` OR (`p_batch_type` = 0 AND `s_type_id` = 5))$$

DROP PROCEDURE IF EXISTS `ConsumePasswordReset`$$
CREATE PROCEDURE `ConsumePasswordReset` (IN `p_reset_hash` CHAR(64) CHARACTER SET ascii, IN `p_password_hash` VARCHAR(255) CHARACTER SET ascii)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    UPDATE `kptv_users`
    SET `u_pass` = `p_password_hash`,
        `password_reset_hash` = NULL,
        `password_reset_expires` = NULL,
        `session_token` = NULL,
        `login_attempts` = 0,
        `locked_until` = NULL,
        `u_updated` = CURRENT_TIMESTAMP
    WHERE `password_reset_hash` = UNHEX(`p_reset_hash`)
        AND `password_reset_expires` > CURRENT_TIMESTAMP
        AND `u_active` = 1;

    SELECT ROW_COUNT() AS `changed`;
END$$

DROP PROCEDURE IF EXISTS `CountAppUsers`$$
CREATE PROCEDURE `CountAppUsers` ()  READS SQL DATA SQL SECURITY INVOKER SELECT COUNT(id) AS total FROM kptv_users$$

DROP PROCEDURE IF EXISTS `CountRequestInRateWindow`$$
CREATE PROCEDURE `CountRequestInRateWindow` (IN `p_scope` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin, IN `p_client_hash` CHAR(64) CHARACTER SET ascii, IN `p_limit` INT UNSIGNED, IN `p_window_seconds` INT UNSIGNED)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    DECLARE `v_now` BIGINT UNSIGNED;
    DECLARE `v_window_end` BIGINT UNSIGNED;
    DECLARE `v_count` INT UNSIGNED;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    DELETE FROM `kptv_request_rate_windows`
    WHERE `window_end` < UNIX_TIMESTAMP() - 3600
    ORDER BY `window_end`
    LIMIT 32;

    START TRANSACTION;

    INSERT INTO `kptv_request_rate_windows` (`scope`, `client_hash`)
    VALUES (`p_scope`, UNHEX(`p_client_hash`))
    ON DUPLICATE KEY UPDATE `client_hash` = VALUES(`client_hash`);

    SELECT `request_count`, `window_end` INTO `v_count`, `v_window_end`
    FROM `kptv_request_rate_windows`
    WHERE `scope` = `p_scope` AND `client_hash` = UNHEX(`p_client_hash`)
    FOR UPDATE;

    SET `v_now` = UNIX_TIMESTAMP();
    IF `v_window_end` <= `v_now` THEN
        SET `v_count` = 1, `v_window_end` = `v_now` + `p_window_seconds`;
    ELSEIF `v_count` <= `p_limit` THEN
        SET `v_count` = `v_count` + 1;
    END IF;

    UPDATE `kptv_request_rate_windows`
    SET `request_count` = `v_count`, `window_end` = `v_window_end`
    WHERE `scope` = `p_scope` AND `client_hash` = UNHEX(`p_client_hash`);

    COMMIT;

    SELECT `v_count` <= `p_limit` AS `allowed`, `v_window_end` - `v_now` AS `retry_after`;
END$$

DROP PROCEDURE IF EXISTS `CreatePendingAccount`$$
CREATE PROCEDURE `CreatePendingAccount` (IN `p_username` VARCHAR(128) CHARACTER SET utf8mb4, IN `p_password_hash` VARCHAR(255) CHARACTER SET ascii, IN `p_activation_hash` CHAR(64) CHARACTER SET ascii, IN `p_email` VARCHAR(512) CHARACTER SET utf8mb4, IN `p_last_name` VARCHAR(128) CHARACTER SET utf8mb4, IN `p_first_name` VARCHAR(128) CHARACTER SET utf8mb4)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    INSERT INTO `kptv_users` (`u_name`, `u_pass`, `u_hash`, `u_email`, `u_lname`, `u_fname`, `activation_expires`)
    VALUES (`p_username`, `p_password_hash`, `p_activation_hash`, `p_email`, `p_last_name`, `p_first_name`,
        DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 24 HOUR));

    SELECT `u_email`, `u_fname` FROM `kptv_users` WHERE `id` = LAST_INSERT_ID();
END$$

DROP PROCEDURE IF EXISTS `DeleteAllMissing`$$
CREATE PROCEDURE `DeleteAllMissing` ()  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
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
END$$

DROP PROCEDURE IF EXISTS `DeleteManagedUser`$$
CREATE PROCEDURE `DeleteManagedUser` (IN `p_user_id` BIGINT, IN `p_current_user_id` BIGINT)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    DECLARE v_provider_id BIGINT;
    DECLARE v_affected INT;
    DECLARE v_done BOOLEAN DEFAULT FALSE;
    DECLARE providers CURSOR FOR
        SELECT id FROM kptv_stream_providers WHERE u_id = p_user_id ORDER BY id FOR UPDATE;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done = TRUE;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    IF p_user_id IS NULL OR p_current_user_id IS NULL OR p_user_id = p_current_user_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid account deletion';
    END IF;

    START TRANSACTION;
    OPEN providers;
    lock_providers: LOOP
        FETCH providers INTO v_provider_id;
        IF v_done THEN
            LEAVE lock_providers;
        END IF;
    END LOOP;
    CLOSE providers;

    DELETE FROM kptv_stream_episodes WHERE u_id = p_user_id;
    DELETE FROM kptv_stream_missing WHERE u_id = p_user_id;
    DELETE FROM kptv_stream_temp WHERE u_id = p_user_id;
    DELETE FROM kptv_streams WHERE u_id = p_user_id;
    DELETE FROM kptv_stream_filters WHERE u_id = p_user_id;
    DELETE FROM kptv_stream_providers WHERE u_id = p_user_id;
    DELETE FROM kptv_users WHERE id = p_user_id;
    SET v_affected = ROW_COUNT();
    COMMIT;
    SELECT v_affected AS affected;
END$$

DROP PROCEDURE IF EXISTS `DeleteSyncEpisodes`$$
CREATE PROCEDURE `DeleteSyncEpisodes` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_series_row_id` BIGINT, IN `p_ids` JSON)  MODIFIES SQL DATA SQL SECURITY INVOKER DELETE FROM kptv_stream_episodes
WHERE u_id = p_user_id AND p_id = p_provider_id AND s_id = p_series_row_id AND id IN (SELECT row_id FROM JSON_TABLE(p_ids, '$[*]' COLUMNS (row_id BIGINT UNSIGNED PATH '$')) AS requested)$$

DROP PROCEDURE IF EXISTS `DeleteSyncMissingRows`$$
CREATE PROCEDURE `DeleteSyncMissingRows` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_ids` JSON)  MODIFIES SQL DATA SQL SECURITY INVOKER DELETE FROM kptv_stream_missing
WHERE u_id = p_user_id AND p_id = p_provider_id AND other_id = 0 AND id IN (SELECT row_id FROM JSON_TABLE(p_ids, '$[*]' COLUMNS (row_id BIGINT PATH '$')) AS requested)$$

DROP PROCEDURE IF EXISTS `FindActiveUserByExportToken`$$
CREATE PROCEDURE `FindActiveUserByExportToken` (IN `p_token` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin)  READS SQL DATA SQL SECURITY INVOKER SELECT `id`
FROM `kptv_users`
WHERE `export_token` = `p_token`
    AND `p_token` <> ''
    AND `u_active` = 1$$

DROP PROCEDURE IF EXISTS `GetActiveLoginCredential`$$
CREATE PROCEDURE `GetActiveLoginCredential` (IN `p_username` VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci)  READS SQL DATA SQL SECURITY INVOKER SELECT `id`, `u_pass`, `locked_until` > CURRENT_TIMESTAMP AS `is_locked`
FROM `kptv_users`
WHERE `u_name` = `p_username` AND `u_active` = 1$$

DROP PROCEDURE IF EXISTS `GetActivePasswordHash`$$
CREATE PROCEDURE `GetActivePasswordHash` (IN `p_user_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT u_pass FROM kptv_users WHERE id = p_user_id AND u_active = 1$$

DROP PROCEDURE IF EXISTS `GetActiveSessionUser`$$
CREATE PROCEDURE `GetActiveSessionUser` (IN `p_user_id` BIGINT, IN `p_token` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin, IN `p_max_age_seconds` INT UNSIGNED)  READS SQL DATA SQL SECURITY INVOKER SELECT `id`, `u_name`, `u_email`, `u_role`, `u_fname`, `u_lname`
FROM `kptv_users`
WHERE `id` = `p_user_id`
    AND `u_active` = 1
    AND `session_token` = `p_token`
    AND `p_token` <> ''
    AND `last_login` >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL `p_max_age_seconds` SECOND)$$

DROP PROCEDURE IF EXISTS `GetActiveXtreamUser`$$
CREATE PROCEDURE `GetActiveXtreamUser` (IN `p_user_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT `id`, `u_name`, `u_email`, `u_created`
FROM `kptv_users`
WHERE `id` = `p_user_id` AND `u_active` = 1$$

DROP PROCEDURE IF EXISTS `GetOrIssueExportToken`$$
CREATE PROCEDURE `GetOrIssueExportToken` (IN `p_user_id` BIGINT, IN `p_token` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin, IN `p_replace` BOOLEAN)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    UPDATE `kptv_users`
    SET `export_token` = `p_token`
    WHERE `id` = `p_user_id`
        AND `u_active` = 1
        AND `p_token` <> ''
        AND (`p_replace` = TRUE OR `export_token` IS NULL OR `export_token` = '');

    SELECT `export_token`
    FROM `kptv_users`
    WHERE `id` = `p_user_id` AND `u_active` = 1;
END$$

DROP PROCEDURE IF EXISTS `GetOwnedFilterForUpdate`$$
CREATE PROCEDURE `GetOwnedFilterForUpdate` (IN `p_user_id` BIGINT, IN `p_filter_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT sf_type_id, sf_filter, sf_active
FROM kptv_stream_filters
WHERE u_id = p_user_id AND id = p_filter_id
FOR UPDATE$$

DROP PROCEDURE IF EXISTS `GetOwnedProviderId`$$
CREATE PROCEDURE `GetOwnedProviderId` (IN `p_provider_id` BIGINT, IN `p_user_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT `id`
FROM `kptv_stream_providers`
WHERE `id` = `p_provider_id` AND `u_id` = `p_user_id`$$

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

DROP PROCEDURE IF EXISTS `GetPasswordResetUser`$$
CREATE PROCEDURE `GetPasswordResetUser` (IN `p_reset_hash` CHAR(64) CHARACTER SET ascii)  READS SQL DATA SQL SECURITY INVOKER SELECT `id`
FROM `kptv_users`
WHERE `password_reset_hash` = UNHEX(`p_reset_hash`)
    AND `password_reset_expires` > CURRENT_TIMESTAMP
    AND `u_active` = 1$$

DROP PROCEDURE IF EXISTS `GetSyncSeriesParent`$$
CREATE PROCEDURE `GetSyncSeriesParent` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_stream_id` BIGINT, IN `p_series_id` VARCHAR(2048) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci)  READS SQL DATA SQL SECURITY INVOKER SELECT s_series_modified FROM kptv_streams
WHERE u_id = p_user_id AND p_id = p_provider_id AND id = p_stream_id AND s_type_id = 10 AND s_active = 1 AND s_extras = p_series_id$$

DROP PROCEDURE IF EXISTS `GetXtreamEpgChannel`$$
CREATE PROCEDURE `GetXtreamEpgChannel` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_stream_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT s_tvg_id
FROM kptv_streams
WHERE u_id = p_user_id AND (p_provider_id IS NULL OR p_id = p_provider_id)
    AND id = p_stream_id AND s_active = 1 AND s_other = 0 AND s_type_id IN (0, 5)
    AND s_tvg_id <> ''$$

DROP PROCEDURE IF EXISTS `GetXtreamEpisodeUri`$$
CREATE PROCEDURE `GetXtreamEpisodeUri` (IN `p_episode_id` DECIMAL(20,0), IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_series_type` TINYINT)  READS SQL DATA SQL SECURITY INVOKER SELECT a.se_stream_uri
FROM kptv_stream_episodes a
INNER JOIN kptv_streams b ON b.id = a.s_id AND b.u_id = a.u_id AND b.p_id = a.p_id
WHERE a.id = p_episode_id AND a.u_id = p_user_id AND b.s_active = 1 AND b.s_other = 0 AND b.s_type_id = p_series_type
    AND (p_provider_id IS NULL OR a.p_id = p_provider_id)$$

DROP PROCEDURE IF EXISTS `GetXtreamSeriesInfo`$$
CREATE PROCEDURE `GetXtreamSeriesInfo` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_stream_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT
a.id as stream_id,
a.p_id,
a.s_name as name,
COALESCE(NULLIF(a.s_tvg_logo, ''), 'https://cdn.kevp.us/tv/kptv-icon.svg') as cover,
a.s_tvg_group as category_name,
HEX(WEIGHT_STRING(COALESCE(NULLIF(RTRIM(a.s_tvg_group), ''), 'Uncategorized') COLLATE utf8mb4_general_ci)) AS category_key
FROM kptv_streams a
WHERE a.id = p_stream_id AND a.u_id = p_user_id AND a.s_active = 1 AND a.s_other = 0 AND a.s_type_id = 10
    AND (p_provider_id IS NULL OR a.p_id = p_provider_id)$$

DROP PROCEDURE IF EXISTS `GetXtreamStreamUri`$$
CREATE PROCEDURE `GetXtreamStreamUri` (IN `p_stream_id` DECIMAL(20,0), IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_types` JSON)  READS SQL DATA SQL SECURITY INVOKER SELECT s_stream_uri
FROM kptv_streams
WHERE id = p_stream_id AND u_id = p_user_id AND s_active = 1 AND s_other = 0
    AND (p_provider_id IS NULL OR p_id = p_provider_id)
    AND s_type_id IN (SELECT stream_type FROM JSON_TABLE(p_types, '$[*]' COLUMNS (stream_type TINYINT PATH '$')) AS types)$$

DROP PROCEDURE IF EXISTS `GetXtreamVodInfo`$$
CREATE PROCEDURE `GetXtreamVodInfo` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_stream_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT
a.id as stream_id,
a.s_name as name,
a.s_stream_uri as stream_url,
COALESCE(NULLIF(a.s_tvg_logo, ''), 'https://cdn.kevp.us/tv/kptv-icon.svg') as stream_icon,
a.s_tvg_group as category_name,
a.s_extras as container_extension
FROM kptv_streams a
WHERE a.id = p_stream_id AND a.u_id = p_user_id AND a.s_active = 1 AND a.s_other = 0 AND a.s_type_id = 4
    AND (p_provider_id IS NULL OR a.p_id = p_provider_id)$$

DROP PROCEDURE IF EXISTS `InsertSyncEpisodes`$$
CREATE PROCEDURE `InsertSyncEpisodes` (IN `p_rows` JSON)  MODIFIES SQL DATA SQL SECURITY INVOKER INSERT INTO kptv_stream_episodes (u_id, p_id, s_id, se_prov_ep_id, se_season, se_episode_num, se_title, se_container_ext, se_stream_uri, se_plot, se_duration, se_duration_secs, se_bitrate, se_rating, se_release_date, se_tmdb_id, se_cover, se_cover_big, se_video, se_audio, se_custom_sid, se_direct_source, se_added, se_extras)
SELECT u_id, p_id, s_id, se_prov_ep_id, se_season, se_episode_num, se_title, se_container_ext, se_stream_uri, se_plot, se_duration, se_duration_secs, se_bitrate, se_rating, se_release_date, se_tmdb_id, se_cover, se_cover_big, se_video, se_audio, se_custom_sid, se_direct_source, se_added, se_extras
FROM JSON_TABLE(p_rows, '$[*]' COLUMNS (
        u_id bigint(20) PATH '$.u_id',
        p_id bigint(20) PATH '$.p_id',
        s_id bigint(20) PATH '$.s_id',
        se_prov_ep_id varchar(64) PATH '$.se_prov_ep_id',
        se_season int(4) PATH '$.se_season',
        se_episode_num int(6) PATH '$.se_episode_num',
        se_title varchar(1024) PATH '$.se_title',
        se_container_ext varchar(16) PATH '$.se_container_ext',
        se_stream_uri varchar(2048) PATH '$.se_stream_uri',
        se_plot text PATH '$.se_plot',
        se_duration varchar(32) PATH '$.se_duration',
        se_duration_secs int(11) PATH '$.se_duration_secs',
        se_bitrate int(11) PATH '$.se_bitrate',
        se_rating float PATH '$.se_rating',
        se_release_date varchar(32) PATH '$.se_release_date',
        se_tmdb_id varchar(64) PATH '$.se_tmdb_id',
        se_cover varchar(2048) PATH '$.se_cover',
        se_cover_big varchar(2048) PATH '$.se_cover_big',
        se_video text PATH '$.se_video',
        se_audio text PATH '$.se_audio',
        se_custom_sid varchar(256) PATH '$.se_custom_sid',
        se_direct_source varchar(2048) PATH '$.se_direct_source',
        se_added bigint(20) PATH '$.se_added',
        se_extras text PATH '$.se_extras'
)) AS payload$$

DROP PROCEDURE IF EXISTS `InsertSyncMissingRows`$$
CREATE PROCEDURE `InsertSyncMissingRows` (IN `p_rows` JSON)  MODIFIES SQL DATA SQL SECURITY INVOKER INSERT INTO kptv_stream_missing (u_id, p_id, stream_id, other_id, created_at)
SELECT u_id, p_id, stream_id, other_id, created_at
FROM JSON_TABLE(p_rows, '$[*]' COLUMNS (
        u_id bigint(20) PATH '$.u_id',
        p_id bigint(20) PATH '$.p_id',
        stream_id bigint(20) PATH '$.stream_id',
        other_id bigint(20) PATH '$.other_id',
        created_at datetime PATH '$.created_at'
)) AS payload$$

DROP PROCEDURE IF EXISTS `InsertSyncStageRows`$$
CREATE PROCEDURE `InsertSyncStageRows` (IN `p_rows` JSON)  MODIFIES SQL DATA SQL SECURITY INVOKER INSERT INTO kptv_stream_temp (u_id, p_id, s_type_id, s_orig_name, s_stream_uri, s_tvg_id, s_tvg_logo, s_extras, s_group)
SELECT u_id, p_id, s_type_id, s_orig_name, s_stream_uri, s_tvg_id, s_tvg_logo, s_extras, s_group
FROM JSON_TABLE(p_rows, '$[*]' COLUMNS (
        u_id bigint(20) PATH '$.u_id',
        p_id bigint(20) PATH '$.p_id',
        s_type_id tinyint(4) PATH '$.s_type_id',
        s_orig_name varchar(1024) PATH '$.s_orig_name',
        s_stream_uri varchar(2048) PATH '$.s_stream_uri',
        s_tvg_id VARCHAR(1024) PATH '$.s_tvg_id',
        s_tvg_logo varchar(2048) PATH '$.s_tvg_logo',
        s_extras varchar(2048) PATH '$.s_extras',
        s_group varchar(1024) PATH '$.s_group'
)) AS payload$$

DROP PROCEDURE IF EXISTS `InsertSyncStreams`$$
CREATE PROCEDURE `InsertSyncStreams` (IN `p_rows` JSON)  MODIFIES SQL DATA SQL SECURITY INVOKER INSERT INTO kptv_streams (u_id, p_id, s_type_id, s_active, s_channel, s_name, s_orig_name, s_stream_uri, s_tvg_id, s_tvg_logo, s_tvg_group, s_extras)
SELECT u_id, p_id, s_type_id, s_active, s_channel, s_name, s_orig_name, s_stream_uri, s_tvg_id, s_tvg_logo, s_tvg_group, s_extras
FROM JSON_TABLE(p_rows, '$[*]' COLUMNS (
        u_id bigint(20) PATH '$.u_id',
        p_id bigint(20) PATH '$.p_id',
        s_type_id tinyint(4) PATH '$.s_type_id',
        s_active tinyint(1) PATH '$.s_active',
        s_channel varchar(64) PATH '$.s_channel',
        s_name varchar(1024) PATH '$.s_name',
        s_orig_name varchar(1024) PATH '$.s_orig_name',
        s_stream_uri varchar(2048) PATH '$.s_stream_uri',
        s_tvg_id varchar(1024) PATH '$.s_tvg_id',
        s_tvg_logo varchar(2048) PATH '$.s_tvg_logo',
        s_tvg_group varchar(1024) PATH '$.s_tvg_group',
        s_extras varchar(2048) PATH '$.s_extras'
)) AS payload$$

DROP PROCEDURE IF EXISTS `IssuePasswordReset`$$
CREATE PROCEDURE `IssuePasswordReset` (IN `p_username` VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci, IN `p_email` VARCHAR(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci, IN `p_reset_hash` CHAR(64) CHARACTER SET ascii)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    UPDATE `kptv_users`
    SET `password_reset_hash` = UNHEX(`p_reset_hash`),
        `password_reset_expires` = DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 30 MINUTE)
    WHERE `u_name` = `p_username` AND `u_email` = `p_email` AND `u_active` = 1;

    SELECT `u_email`
    FROM `kptv_users`
    WHERE `password_reset_hash` = UNHEX(`p_reset_hash`) AND `u_active` = 1;
END$$

DROP PROCEDURE IF EXISTS `IssueUserSession`$$
CREATE PROCEDURE `IssueUserSession` (IN `p_user_id` BIGINT, IN `p_current_hash` VARBINARY(255), IN `p_password_hash` VARCHAR(255) CHARACTER SET ascii, IN `p_session_token` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    UPDATE `kptv_users`
    SET `u_pass` = `p_password_hash`,
        `session_token` = `p_session_token`,
        `login_attempts` = 0,
        `locked_until` = NULL,
        `last_login` = CURRENT_TIMESTAMP
    WHERE `id` = `p_user_id`
        AND `u_active` = 1
        AND BINARY `u_pass` = `p_current_hash`
        AND (`locked_until` IS NULL OR `locked_until` <= CURRENT_TIMESTAMP);

    SELECT ROW_COUNT() AS `changed`;
END$$

DROP PROCEDURE IF EXISTS `ListActiveUserFilters`$$
CREATE PROCEDURE `ListActiveUserFilters` (IN `p_user_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT `id`, `sf_type_id`, `sf_filter`
FROM `kptv_stream_filters`
WHERE `u_id` = `p_user_id` AND `sf_active` = 1
ORDER BY `sf_type_id`, `id`$$

DROP PROCEDURE IF EXISTS `ListAppUsersPage`$$
CREATE PROCEDURE `ListAppUsersPage` (IN `p_limit` BIGINT, IN `p_offset` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT * FROM kptv_users ORDER BY u_created DESC LIMIT p_limit OFFSET p_offset$$

DROP PROCEDURE IF EXISTS `ListOwnedProviderNames`$$
CREATE PROCEDURE `ListOwnedProviderNames` (IN `p_user_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT `id`, `sp_name`
FROM `kptv_stream_providers`
WHERE `u_id` = `p_user_id`
ORDER BY `id`$$

DROP PROCEDURE IF EXISTS `ListOwnedProviderOrigins`$$
CREATE PROCEDURE `ListOwnedProviderOrigins` (IN `p_user_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT `sp_domain`
FROM `kptv_stream_providers`
WHERE `u_id` = `p_user_id`$$

DROP PROCEDURE IF EXISTS `ListOwnedStreamGroups`$$
CREATE PROCEDURE `ListOwnedStreamGroups` (IN `p_user_id` BIGINT, IN `p_type_id` TINYINT, IN `p_other` BOOLEAN)  READS SQL DATA SQL SECURITY INVOKER SELECT DISTINCT `s_tvg_group`
FROM `kptv_streams`
WHERE `u_id` = `p_user_id`
    AND ((`p_other` = 1 AND `s_other` = 1)
        OR (`p_other` = 0 AND `s_other` = 0 AND `s_type_id` = `p_type_id`))
ORDER BY `s_tvg_group`$$

DROP PROCEDURE IF EXISTS `ListOwnedSyncStage`$$
CREATE PROCEDURE `ListOwnedSyncStage` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_batch_type` TINYINT)  READS SQL DATA SQL SECURITY INVOKER SELECT `u_id`, `p_id`, `s_type_id`, `s_orig_name`, `s_stream_uri`, `s_tvg_id`, `s_tvg_logo`, `s_extras`, `s_group`
FROM `kptv_stream_temp`
WHERE `u_id` = `p_user_id` AND `p_id` = `p_provider_id`
    AND (`s_type_id` = `p_batch_type` OR (`p_batch_type` = 0 AND `s_type_id` = 5))
ORDER BY `id`$$

DROP PROCEDURE IF EXISTS `ListOwnedSyncStreamCandidates`$$
CREATE PROCEDURE `ListOwnedSyncStreamCandidates` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_batch_type` TINYINT)  READS SQL DATA SQL SECURITY INVOKER SELECT `id`, `s_type_id`, `s_other`, `s_orig_name`, `s_stream_uri`, `s_updated`, s_extras
FROM `kptv_streams`
WHERE `u_id` = `p_user_id` AND `p_id` = `p_provider_id`
    AND (`s_type_id` = `p_batch_type` OR (`p_batch_type` = 0 AND `s_type_id` = 5))
ORDER BY `id`$$

DROP PROCEDURE IF EXISTS `ListPlaylistEpisodes`$$
CREATE PROCEDURE `ListPlaylistEpisodes` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT
'0' As TvgChNo,
CONCAT(b.`s_name`, ' - S', LPAD(a.`se_season`, 2, '0'), 'E', LPAD(a.`se_episode_num`, 2, '0'),
CASE WHEN a.`se_title` <> '' THEN CONCAT(' - ', a.`se_title`) ELSE '' END) As TvgName,
a.`se_stream_uri` As Stream,
b.`s_name` As TvgID,
CONCAT(b.`s_name`, ' - Season ', LPAD(a.`se_season`, 2, '0')) As TvgGroup,
COALESCE(nullif(a.`se_cover`,''), nullif(b.`s_tvg_logo`,''), 'https://cdn.kevp.us/tv/kptv-icon.svg') As TvgLogo,
a.`p_id`,
c.`sp_priority` As TvgType,
b.`s_type_id` AS StreamType
FROM `kptv_stream_episodes` a
INNER JOIN `kptv_streams` b ON b.`id` = a.`s_id` AND b.`u_id` = a.`u_id` AND b.`p_id` = a.`p_id`
LEFT OUTER JOIN `kptv_stream_providers` c ON c.`id` = a.`p_id` AND c.`u_id` = a.`u_id`
WHERE a.u_id = p_user_id AND (p_provider_id IS NULL OR a.p_id = p_provider_id) AND ( ( b.`s_active` = 1 AND b.`s_other` = 0 ) AND b.`s_type_id` = 10 )
ORDER BY TvgType, b.`s_name`, a.`se_season`, a.`se_episode_num` ASC, a.`id` ASC$$

DROP PROCEDURE IF EXISTS `ListPlaylistStreams`$$
CREATE PROCEDURE `ListPlaylistStreams` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_types` JSON)  READS SQL DATA SQL SECURITY INVOKER SELECT
a.`s_channel` As TvgChNo,
a.`s_name` As TvgName,
a.`s_stream_uri` As Stream,
COALESCE(nullif(a.`s_tvg_id`,''), a.`s_orig_name`) As TvgID,
NULLIF(a.`s_tvg_group`, '') AS TvgGroup,
COALESCE(nullif(a.`s_tvg_logo`,''), 'https://cdn.kevp.us/tv/kptv-icon.svg') As TvgLogo,
a.`p_id`,
b.`sp_priority` As TvgType,
a.`s_type_id` AS StreamType
FROM `kptv_streams` a
LEFT OUTER JOIN `kptv_stream_providers` b ON b.`id` = a.`p_id` AND b.`u_id` = a.`u_id`
WHERE a.u_id = p_user_id AND (p_provider_id IS NULL OR a.p_id = p_provider_id)
    AND a.s_active = 1 AND a.s_other = 0
    AND a.s_type_id IN (SELECT stream_type FROM JSON_TABLE(p_types, '$[*]' COLUMNS (stream_type TINYINT PATH '$')) AS types)
ORDER BY TvgType, a.`s_name` ASC, a.`id` ASC$$

DROP PROCEDURE IF EXISTS `ListSyncEpisodes`$$
CREATE PROCEDURE `ListSyncEpisodes` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_series_row_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT id, se_prov_ep_id FROM kptv_stream_episodes
WHERE u_id = p_user_id AND p_id = p_provider_id AND s_id = p_series_row_id$$

DROP PROCEDURE IF EXISTS `ListSyncFixupStreams`$$
CREATE PROCEDURE `ListSyncFixupStreams` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT id, s_updated, s_orig_name, s_stream_uri, s_tvg_id, s_type_id, s_other,
    s_tvg_logo, s_tvg_group, s_name, s_channel, s_guide
FROM kptv_streams
WHERE u_id = p_user_id AND (p_provider_id IS NULL OR p_id = p_provider_id)$$

DROP PROCEDURE IF EXISTS `ListSyncGroupCandidates`$$
CREATE PROCEDURE `ListSyncGroupCandidates` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_skip_vod` BOOLEAN, IN `p_after` BIGINT, IN `p_limit` INT)  READS SQL DATA SQL SECURITY INVOKER SELECT id, s_type_id, s_orig_name, s_stream_uri, s_tvg_group FROM kptv_streams
WHERE u_id = p_user_id AND p_id = p_provider_id AND id > p_after AND (NOT p_skip_vod OR s_type_id <> 4)
ORDER BY id LIMIT p_limit$$

DROP PROCEDURE IF EXISTS `ListSyncMissingCandidates`$$
CREATE PROCEDURE `ListSyncMissingCandidates` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_check_all` BOOLEAN, IN `p_after` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT id, s_stream_uri, s_orig_name, s_type_id, s_extras FROM kptv_streams
WHERE u_id = p_user_id AND p_id = p_provider_id AND id > p_after AND (p_check_all OR s_active = 1)
ORDER BY id LIMIT 2000$$

DROP PROCEDURE IF EXISTS `ListSyncMissingRows`$$
CREATE PROCEDURE `ListSyncMissingRows` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_ids` JSON)  READS SQL DATA SQL SECURITY INVOKER SELECT id, stream_id FROM kptv_stream_missing
WHERE u_id = p_user_id AND p_id = p_provider_id AND other_id = 0 AND stream_id IN (SELECT row_id FROM JSON_TABLE(p_ids, '$[*]' COLUMNS (row_id BIGINT PATH '$')) AS requested)
ORDER BY id$$

DROP PROCEDURE IF EXISTS `ListSyncOtherTypeStreams`$$
CREATE PROCEDURE `ListSyncOtherTypeStreams` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_batch_type` TINYINT, IN `p_after` BIGINT, IN `p_limit` INT)  READS SQL DATA SQL SECURITY INVOKER SELECT id, s_type_id, s_other, s_orig_name, s_stream_uri, s_updated FROM kptv_streams
WHERE u_id = p_user_id AND p_id = p_provider_id AND id > p_after AND s_type_id <> p_batch_type
    AND (p_batch_type <> 0 OR s_type_id <> 5)
ORDER BY id LIMIT p_limit$$

DROP PROCEDURE IF EXISTS `ListSyncProviders`$$
CREATE PROCEDURE `ListSyncProviders` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT *
FROM `kptv_stream_providers`
WHERE (`p_user_id` IS NULL OR `u_id` = `p_user_id`)
    AND (`p_provider_id` IS NULL OR `id` = `p_provider_id`)
ORDER BY `id`$$

DROP PROCEDURE IF EXISTS `ListSyncSeriesParents`$$
CREATE PROCEDURE `ListSyncSeriesParents` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT id, s_extras, s_series_modified FROM kptv_streams
WHERE u_id = p_user_id AND p_id = p_provider_id AND s_type_id = 10 AND s_active = 1$$

DROP PROCEDURE IF EXISTS `ListXtreamCategories`$$
CREATE PROCEDURE `ListXtreamCategories` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_types` JSON)  READS SQL DATA SQL SECURITY INVOKER SELECT MIN(BINARY COALESCE(NULLIF(RTRIM(s_tvg_group), ''), 'Uncategorized')) AS category_name,
    HEX(WEIGHT_STRING(COALESCE(NULLIF(RTRIM(s_tvg_group), ''), 'Uncategorized') COLLATE utf8mb4_general_ci)) AS category_key
FROM kptv_streams
WHERE u_id = p_user_id AND s_active = 1 AND s_other = 0 AND (p_provider_id IS NULL OR p_id = p_provider_id)
    AND s_type_id IN (SELECT stream_type FROM JSON_TABLE(p_types, '$[*]' COLUMNS (stream_type TINYINT PATH '$')) AS types)
GROUP BY category_key
ORDER BY category_name$$

DROP PROCEDURE IF EXISTS `ListXtreamLiveStreams`$$
CREATE PROCEDURE `ListXtreamLiveStreams` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_category` VARCHAR(1024) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci)  READS SQL DATA SQL SECURITY INVOKER SELECT
a.id as stream_id,
a.s_channel as num,
a.s_name as name,
UNIX_TIMESTAMP(a.s_created) AS added,
a.s_stream_uri as direct_source,
a.s_tvg_id as epg_channel_id,
COALESCE(NULLIF(a.s_tvg_logo, ''), 'https://cdn.kevp.us/tv/kptv-icon.svg') as stream_icon,
a.s_tvg_group as category_name,
HEX(WEIGHT_STRING(COALESCE(NULLIF(RTRIM(a.s_tvg_group), ''), 'Uncategorized') COLLATE utf8mb4_general_ci)) AS category_key,
b.sp_priority as stream_type,
a.s_extras as custom_sid
FROM kptv_streams a
LEFT OUTER JOIN kptv_stream_providers b ON b.id = a.p_id AND b.u_id = a.u_id
WHERE a.u_id = p_user_id AND a.s_active = 1 AND a.s_other = 0 AND a.s_type_id IN (0, 5)
    AND (p_provider_id IS NULL OR a.p_id = p_provider_id)
    AND (p_category IS NULL OR COALESCE(NULLIF(RTRIM(a.s_tvg_group), ''), 'Uncategorized') = p_category)
ORDER BY b.sp_priority, a.s_name ASC$$

DROP PROCEDURE IF EXISTS `ListXtreamSeries`$$
CREATE PROCEDURE `ListXtreamSeries` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_category` VARCHAR(1024) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci)  READS SQL DATA SQL SECURITY INVOKER SELECT
a.id as series_id,
a.s_channel as num,
a.s_name as name,
UNIX_TIMESTAMP(a.s_created) AS added,
a.s_stream_uri as direct_source,
COALESCE(NULLIF(a.s_tvg_logo, ''), 'https://cdn.kevp.us/tv/kptv-icon.svg') as cover,
a.s_series_modified as last_modified,
a.s_tvg_group as category_name,
HEX(WEIGHT_STRING(COALESCE(NULLIF(RTRIM(a.s_tvg_group), ''), 'Uncategorized') COLLATE utf8mb4_general_ci)) AS category_key,
b.sp_priority as stream_type
FROM kptv_streams a
LEFT OUTER JOIN kptv_stream_providers b ON b.id = a.p_id AND b.u_id = a.u_id
WHERE a.u_id = p_user_id AND a.s_active = 1 AND a.s_other = 0 AND a.s_type_id = 10
    AND (p_provider_id IS NULL OR a.p_id = p_provider_id)
    AND (p_category IS NULL OR COALESCE(NULLIF(RTRIM(a.s_tvg_group), ''), 'Uncategorized') = p_category)
ORDER BY b.sp_priority, a.s_name ASC$$

DROP PROCEDURE IF EXISTS `ListXtreamSeriesEpisodes`$$
CREATE PROCEDURE `ListXtreamSeriesEpisodes` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_series_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT
id,
se_season,
se_episode_num,
se_title,
se_container_ext,
se_plot,
se_duration,
se_duration_secs,
se_bitrate,
se_rating,
se_release_date,
se_tmdb_id,
se_cover,
se_cover_big,
se_video,
se_audio,
se_custom_sid,
se_added
FROM kptv_stream_episodes
WHERE s_id = p_series_id AND u_id = p_user_id AND p_id = p_provider_id
ORDER BY se_season ASC, se_episode_num ASC$$

DROP PROCEDURE IF EXISTS `ListXtreamVodStreams`$$
CREATE PROCEDURE `ListXtreamVodStreams` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_category` VARCHAR(1024) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci)  READS SQL DATA SQL SECURITY INVOKER SELECT
a.id as stream_id,
a.s_channel as num,
a.s_name as name,
UNIX_TIMESTAMP(a.s_created) AS added,
a.s_stream_uri as direct_source,
COALESCE(NULLIF(a.s_tvg_logo, ''), 'https://cdn.kevp.us/tv/kptv-icon.svg') as stream_icon,
a.s_tvg_group as category_name,
HEX(WEIGHT_STRING(COALESCE(NULLIF(RTRIM(a.s_tvg_group), ''), 'Uncategorized') COLLATE utf8mb4_general_ci)) AS category_key,
b.sp_priority as stream_type,
a.s_extras as container_extension
FROM kptv_streams a
LEFT OUTER JOIN kptv_stream_providers b ON b.id = a.p_id AND b.u_id = a.u_id
WHERE a.u_id = p_user_id AND a.s_active = 1 AND a.s_other = 0 AND a.s_type_id = 4
    AND (p_provider_id IS NULL OR a.p_id = p_provider_id)
    AND (p_category IS NULL OR COALESCE(NULLIF(RTRIM(a.s_tvg_group), ''), 'Uncategorized') = p_category)
ORDER BY b.sp_priority, a.s_name ASC$$

DROP PROCEDURE IF EXISTS `ListXtreamXmltvChannels`$$
CREATE PROCEDURE `ListXtreamXmltvChannels` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT s.s_tvg_id, s.s_name, s.s_tvg_logo
FROM kptv_streams s
INNER JOIN (
    SELECT MIN(id) AS id FROM kptv_streams
    WHERE u_id = p_user_id AND s_active = 1 AND s_other = 0 AND s_type_id IN (0, 5) AND s_tvg_id <> ''
        AND (p_provider_id IS NULL OR p_id = p_provider_id)
    GROUP BY s_tvg_id
) channels ON s.id = channels.id$$

DROP PROCEDURE IF EXISTS `LockOwnedSyncProvider`$$
CREATE PROCEDURE `LockOwnedSyncProvider` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT)  READS SQL DATA SQL SECURITY INVOKER SELECT `id`
FROM `kptv_stream_providers`
WHERE `u_id` = `p_user_id` AND `id` = `p_provider_id`
FOR UPDATE$$

DROP PROCEDURE IF EXISTS `MoveOwnedStreams`$$
CREATE PROCEDURE `MoveOwnedStreams` (IN `p_user_id` BIGINT, IN `p_stream_ids` JSON, IN `p_target_type` TINYINT, IN `p_source_type` TINYINT, IN `p_source_active` BOOLEAN)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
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
END$$

DROP PROCEDURE IF EXISTS `ReclassifySyncContinuousStream`$$
CREATE PROCEDURE `ReclassifySyncContinuousStream` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_id_arg` BIGINT)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    UPDATE kptv_streams
    SET s_type_id = 5, s_updated = s_updated
    WHERE u_id = p_user_id AND p_id = p_provider_id AND id = p_id_arg AND s_type_id IN (0, 4) AND s_other = 0 AND s_updated IS NULL;
    SELECT ROW_COUNT() AS affected;
END$$

DROP PROCEDURE IF EXISTS `RecordFailedLogin`$$
CREATE PROCEDURE `RecordFailedLogin` (IN `p_user_id` BIGINT, IN `p_current_hash` VARBINARY(255), IN `p_attempt_limit` INT UNSIGNED, IN `p_lock_seconds` INT UNSIGNED)  MODIFIES SQL DATA SQL SECURITY INVOKER UPDATE `kptv_users`
SET `locked_until` = CASE
        WHEN `login_attempts` + 1 >= `p_attempt_limit`
            THEN DATE_ADD(CURRENT_TIMESTAMP, INTERVAL `p_lock_seconds` SECOND)
        ELSE `locked_until`
    END,
    `login_attempts` = LEAST(`login_attempts` + 1, `p_attempt_limit`)
WHERE `id` = `p_user_id`
    AND `u_active` = 1
    AND BINARY `u_pass` = `p_current_hash`
    AND (`locked_until` IS NULL OR `locked_until` <= CURRENT_TIMESTAMP)$$

DROP PROCEDURE IF EXISTS `RecordOwnedProviderSync`$$
CREATE PROCEDURE `RecordOwnedProviderSync` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_synced_at` DATETIME)  MODIFIES SQL DATA SQL SECURITY INVOKER UPDATE `kptv_stream_providers`
SET `sp_last_synced` = `p_synced_at`
WHERE `u_id` = `p_user_id` AND `id` = `p_provider_id`$$

DROP PROCEDURE IF EXISTS `RemoveOwnedMissingStreams`$$
CREATE PROCEDURE `RemoveOwnedMissingStreams` (IN `p_user_id` BIGINT, IN `p_missing_ids` JSON, IN `p_delete_streams` BOOLEAN)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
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
END$$

DROP PROCEDURE IF EXISTS `RemoveOwnedProviders`$$
CREATE PROCEDURE `RemoveOwnedProviders` (IN `p_user_id` BIGINT, IN `p_provider_ids` JSON)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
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
    count_providers:LOOP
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
END$$

DROP PROCEDURE IF EXISTS `RemoveOwnedStreamFilters`$$
CREATE PROCEDURE `RemoveOwnedStreamFilters` (IN `p_user_id` BIGINT, IN `p_filter_ids` JSON)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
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

DROP PROCEDURE IF EXISTS `RemoveOwnedStreams`$$
CREATE PROCEDURE `RemoveOwnedStreams` (IN `p_user_id` BIGINT, IN `p_stream_ids` JSON, IN `p_source_type` TINYINT, IN `p_source_active` BOOLEAN)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    DECLARE v_row_id BIGINT;
    DECLARE v_removed INT UNSIGNED DEFAULT 0;
    DECLARE v_locked_ids LONGTEXT DEFAULT '[]';
    DECLARE v_done BOOLEAN DEFAULT FALSE;
    DECLARE providers CURSOR FOR
        SELECT id FROM kptv_stream_providers WHERE u_id = p_user_id ORDER BY id FOR UPDATE;
    DECLARE streams CURSOR FOR
        SELECT s.id FROM kptv_streams s
        WHERE s.u_id = p_user_id
            AND (p_source_active IS NULL OR s.s_active = p_source_active)
            AND ((p_source_type = 99 AND s.s_other = 1)
                OR (s.s_other = 0 AND s.s_type_id = p_source_type))
            AND s.id IN (
                SELECT CAST(req.id_text AS UNSIGNED)
                FROM JSON_TABLE(p_stream_ids, '$[*]' COLUMNS (id_text VARCHAR(32) PATH '$')) req
                WHERE req.id_text REGEXP '^[1-9][0-9]{0,18}$'
            )
        ORDER BY s.id FOR UPDATE;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done = TRUE;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    IF p_stream_ids IS NULL OR JSON_TYPE(p_stream_ids) <> 'ARRAY'
        OR JSON_LENGTH(p_stream_ids) NOT BETWEEN 1 AND 1000
        OR p_source_type IS NULL OR p_source_type NOT IN (0, 4, 5, 10, 99) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid stream removal selection';
    END IF;

    START TRANSACTION;

    -- Sync and episode refresh lock providers before changing their streams.
    OPEN providers;
    lock_providers: LOOP
        FETCH providers INTO v_row_id;
        IF v_done THEN
            LEAVE lock_providers;
        END IF;
    END LOOP;
    CLOSE providers;

    SET v_done = FALSE;
    OPEN streams;
    lock_streams: LOOP
        FETCH streams INTO v_row_id;
        IF v_done THEN
            LEAVE lock_streams;
        END IF;
        SET v_locked_ids = JSON_ARRAY_APPEND(v_locked_ids, '$', v_row_id);
        SET v_removed = v_removed + 1;
    END LOOP;
    CLOSE streams;

    DELETE s, e, m
    FROM kptv_streams s
    INNER JOIN JSON_TABLE(v_locked_ids, '$[*]' COLUMNS (row_id BIGINT PATH '$')) ids
        ON ids.row_id = s.id
    LEFT JOIN kptv_stream_episodes e ON e.s_id = s.id AND e.u_id = s.u_id AND e.p_id = s.p_id
    LEFT JOIN kptv_stream_missing m ON m.stream_id = s.id AND m.u_id = s.u_id AND m.p_id = s.p_id
    WHERE s.u_id = p_user_id;

    COMMIT;
    SELECT v_removed AS removed;
END$$

DROP PROCEDURE IF EXISTS `RenewPendingAccountActivation`$$
CREATE PROCEDURE `RenewPendingAccountActivation` (IN `p_username` VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci, IN `p_email` VARCHAR(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci, IN `p_current_password_hash` VARBINARY(255), IN `p_activation_hash` CHAR(64) CHARACTER SET ascii)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    UPDATE `kptv_users`
    SET `u_hash` = `p_activation_hash`, `activation_expires` = DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 24 HOUR)
    WHERE `u_name` = `p_username` AND `u_email` = `p_email` AND `u_active` = 0
        AND `activation_expires` IS NOT NULL AND BINARY `u_pass` = `p_current_password_hash`;

    SELECT `u_email`, `u_fname`
    FROM `kptv_users`
    WHERE `u_name` = `p_username` AND `u_email` = `p_email` AND `u_active` = 0
        AND `activation_expires` IS NOT NULL AND BINARY `u_hash` = BINARY `p_activation_hash`;
END$$

DROP PROCEDURE IF EXISTS `RevokeUserSession`$$
CREATE PROCEDURE `RevokeUserSession` (IN `p_user_id` BIGINT, IN `p_token` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin)  MODIFIES SQL DATA SQL SECURITY INVOKER UPDATE `kptv_users`
SET `session_token` = NULL
WHERE `id` = `p_user_id`
    AND `session_token` = `p_token`
    AND `p_token` <> ''$$

DROP PROCEDURE IF EXISTS `SaveOwnedStreamFilter`$$
CREATE PROCEDURE `SaveOwnedStreamFilter` (IN `p_user_id` BIGINT, IN `p_filter_id` BIGINT, IN `p_type` TINYINT, IN `p_pattern` VARCHAR(1024), IN `p_active` BOOLEAN)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    IF p_user_id IS NULL OR p_type IS NULL OR p_type NOT IN (0, 1, 2, 3, 4)
        OR p_pattern IS NULL OR p_active IS NULL OR p_active NOT IN (0, 1) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid stream filter';
    END IF;

    IF p_filter_id IS NULL THEN
        INSERT INTO kptv_stream_filters (u_id, sf_type_id, sf_filter, sf_active)
        VALUES (p_user_id, p_type, p_pattern, p_active);
        SELECT LAST_INSERT_ID() AS id;
    ELSE
        UPDATE kptv_stream_filters
        SET sf_type_id = p_type, sf_filter = p_pattern, sf_active = p_active
        WHERE u_id = p_user_id AND id = p_filter_id;
        SELECT p_filter_id AS id;
    END IF;
END$$

DROP PROCEDURE IF EXISTS `ToggleOwnedStreamsActive`$$
CREATE PROCEDURE `ToggleOwnedStreamsActive` (IN `p_user_id` BIGINT, IN `p_stream_ids` JSON, IN `p_source_type` TINYINT, IN `p_source_active` BOOLEAN)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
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
END$$

DROP PROCEDURE IF EXISTS `ToggleUserActiveStatus`$$
CREATE PROCEDURE `ToggleUserActiveStatus` (IN `p_user_id` BIGINT, IN `p_current_user_id` BIGINT)  MODIFIES SQL DATA SQL SECURITY INVOKER UPDATE `kptv_users`
SET `u_active` = IF(`u_active`, 0, 1)
WHERE `id` = `p_user_id` AND `id` <> `p_current_user_id`$$

DROP PROCEDURE IF EXISTS `UnlockUserAccount`$$
CREATE PROCEDURE `UnlockUserAccount` (IN `p_user_id` BIGINT)  MODIFIES SQL DATA SQL SECURITY INVOKER UPDATE `kptv_users`
SET `login_attempts` = 0, `locked_until` = NULL
WHERE `id` = `p_user_id`$$

DROP PROCEDURE IF EXISTS `UpdateManagedUser`$$
CREATE PROCEDURE `UpdateManagedUser` (IN `p_first_name` VARCHAR(128), IN `p_last_name` VARCHAR(128), IN `p_email` VARCHAR(512), IN `p_role` TINYINT, IN `p_user_id` BIGINT, IN `p_current_user_id` BIGINT)  MODIFIES SQL DATA SQL SECURITY INVOKER UPDATE kptv_users
SET u_fname = p_first_name, u_lname = p_last_name, u_email = p_email, u_role = p_role,
    u_updated = CURRENT_TIMESTAMP
WHERE id = p_user_id AND (id <> p_current_user_id OR p_role = 99)$$

DROP PROCEDURE IF EXISTS `UpdateSyncEpisode`$$
CREATE PROCEDURE `UpdateSyncEpisode` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_series_row_id` BIGINT, IN `p_episode_id` BIGINT UNSIGNED, IN `p_row` JSON)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    UPDATE kptv_stream_episodes AS episode
    INNER JOIN JSON_TABLE(p_row, '$' COLUMNS (
        se_prov_ep_id varchar(64) PATH '$.se_prov_ep_id',
        se_season int(4) PATH '$.se_season',
        se_episode_num int(6) PATH '$.se_episode_num',
        se_title varchar(1024) PATH '$.se_title',
        se_container_ext varchar(16) PATH '$.se_container_ext',
        se_stream_uri varchar(2048) PATH '$.se_stream_uri',
        se_plot text PATH '$.se_plot',
        se_duration varchar(32) PATH '$.se_duration',
        se_duration_secs int(11) PATH '$.se_duration_secs',
        se_bitrate int(11) PATH '$.se_bitrate',
        se_rating float PATH '$.se_rating',
        se_release_date varchar(32) PATH '$.se_release_date',
        se_tmdb_id varchar(64) PATH '$.se_tmdb_id',
        se_cover varchar(2048) PATH '$.se_cover',
        se_cover_big varchar(2048) PATH '$.se_cover_big',
        se_video text PATH '$.se_video',
        se_audio text PATH '$.se_audio',
        se_custom_sid varchar(256) PATH '$.se_custom_sid',
        se_direct_source varchar(2048) PATH '$.se_direct_source',
        se_added bigint(20) PATH '$.se_added',
        se_extras text PATH '$.se_extras'
    )) AS payload ON episode.id = p_episode_id
    SET episode.se_prov_ep_id = payload.se_prov_ep_id,
        episode.se_season = payload.se_season,
        episode.se_episode_num = payload.se_episode_num,
        episode.se_title = payload.se_title,
        episode.se_container_ext = payload.se_container_ext,
        episode.se_stream_uri = payload.se_stream_uri,
        episode.se_plot = payload.se_plot,
        episode.se_duration = payload.se_duration,
        episode.se_duration_secs = payload.se_duration_secs,
        episode.se_bitrate = payload.se_bitrate,
        episode.se_rating = payload.se_rating,
        episode.se_release_date = payload.se_release_date,
        episode.se_tmdb_id = payload.se_tmdb_id,
        episode.se_cover = payload.se_cover,
        episode.se_cover_big = payload.se_cover_big,
        episode.se_video = payload.se_video,
        episode.se_audio = payload.se_audio,
        episode.se_custom_sid = payload.se_custom_sid,
        episode.se_direct_source = payload.se_direct_source,
        episode.se_added = payload.se_added,
        episode.se_extras = payload.se_extras
    WHERE episode.u_id = p_user_id AND episode.p_id = p_provider_id AND episode.s_id = p_series_row_id;
    SELECT ROW_COUNT() AS affected;
END$$

DROP PROCEDURE IF EXISTS `UpdateSyncFixupStream`$$
CREATE PROCEDURE `UpdateSyncFixupStream` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_stream_id` BIGINT, IN `p_previous` JSON, IN `p_changes` JSON, IN `p_updated` DATETIME)  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    UPDATE kptv_streams AS stream
    INNER JOIN JSON_TABLE(p_previous, '$' COLUMNS (
        s_updated DATETIME PATH '$.s_updated',
        s_orig_name VARCHAR(1024) PATH '$.s_orig_name',
        s_stream_uri VARCHAR(2048) PATH '$.s_stream_uri',
        s_tvg_id VARCHAR(1024) PATH '$.s_tvg_id',
        s_type_id TINYINT PATH '$.s_type_id',
        s_other TINYINT PATH '$.s_other',
        s_tvg_logo VARCHAR(2048) PATH '$.s_tvg_logo',
        s_tvg_group VARCHAR(1024) PATH '$.s_tvg_group',
        s_name VARCHAR(1024) PATH '$.s_name',
        s_channel VARCHAR(64) PATH '$.s_channel',
        s_guide INT PATH '$.s_guide'
    )) AS previous ON stream.id = p_stream_id
    INNER JOIN JSON_TABLE(p_changes, '$' COLUMNS (
        s_tvg_id VARCHAR(1024) PATH '$.s_tvg_id',
        has_s_tvg_id TINYINT EXISTS PATH '$.s_tvg_id',
        s_tvg_logo VARCHAR(2048) PATH '$.s_tvg_logo',
        has_s_tvg_logo TINYINT EXISTS PATH '$.s_tvg_logo',
        s_tvg_group VARCHAR(1024) PATH '$.s_tvg_group',
        has_s_tvg_group TINYINT EXISTS PATH '$.s_tvg_group',
        s_name VARCHAR(1024) PATH '$.s_name',
        has_s_name TINYINT EXISTS PATH '$.s_name',
        s_channel VARCHAR(64) PATH '$.s_channel',
        has_s_channel TINYINT EXISTS PATH '$.s_channel',
        s_guide INT PATH '$.s_guide',
        has_s_guide TINYINT EXISTS PATH '$.s_guide'
    )) AS changes ON TRUE
    SET stream.s_tvg_id = IF(changes.has_s_tvg_id, changes.s_tvg_id, stream.s_tvg_id),
        stream.s_tvg_logo = IF(changes.has_s_tvg_logo, changes.s_tvg_logo, stream.s_tvg_logo),
        stream.s_tvg_group = IF(changes.has_s_tvg_group, changes.s_tvg_group, stream.s_tvg_group),
        stream.s_name = IF(changes.has_s_name, changes.s_name, stream.s_name),
        stream.s_channel = IF(changes.has_s_channel, changes.s_channel, stream.s_channel),
        stream.s_guide = IF(changes.has_s_guide, changes.s_guide, stream.s_guide),
        stream.s_updated = p_updated
    WHERE stream.u_id = p_user_id AND (p_provider_id IS NULL OR stream.p_id = p_provider_id)
        AND (stream.s_updated <=> previous.s_updated)
        AND (BINARY stream.s_orig_name <=> BINARY previous.s_orig_name)
        AND (BINARY stream.s_stream_uri <=> BINARY previous.s_stream_uri)
        AND (BINARY stream.s_tvg_id <=> BINARY previous.s_tvg_id)
        AND (stream.s_type_id <=> previous.s_type_id)
        AND (stream.s_other <=> previous.s_other)
        AND (NOT changes.has_s_tvg_logo OR (BINARY stream.s_tvg_logo <=> BINARY previous.s_tvg_logo))
        AND (NOT changes.has_s_tvg_group OR (BINARY stream.s_tvg_group <=> BINARY previous.s_tvg_group))
        AND (NOT changes.has_s_name OR (BINARY stream.s_name <=> BINARY previous.s_name))
        AND (NOT changes.has_s_channel OR (BINARY stream.s_channel <=> BINARY previous.s_channel))
        AND (NOT changes.has_s_guide OR (stream.s_guide <=> previous.s_guide));
    SELECT ROW_COUNT() AS affected;
END$$

DROP PROCEDURE IF EXISTS `UpdateSyncOriginalName`$$
CREATE PROCEDURE `UpdateSyncOriginalName` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_id_arg` BIGINT, IN `p_name` VARCHAR(1024), IN `p_previous_name` VARCHAR(1024))  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    UPDATE kptv_streams
    SET s_orig_name = p_name, s_updated = s_updated
    WHERE u_id = p_user_id AND p_id = p_provider_id AND id = p_id_arg
        AND BINARY s_orig_name = BINARY p_previous_name;
    SELECT ROW_COUNT() AS affected;
END$$

DROP PROCEDURE IF EXISTS `UpdateSyncSeriesTimestamp`$$
CREATE PROCEDURE `UpdateSyncSeriesTimestamp` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_id_arg` BIGINT, IN `p_modified` VARCHAR(64))  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    UPDATE kptv_streams
    SET s_series_modified = p_modified, s_updated = s_updated
    WHERE u_id = p_user_id AND p_id = p_provider_id AND id = p_id_arg;
    SELECT ROW_COUNT() AS affected;
END$$

DROP PROCEDURE IF EXISTS `UpdateSyncStreamUri`$$
CREATE PROCEDURE `UpdateSyncStreamUri` (IN `p_user_id` BIGINT, IN `p_provider_id` BIGINT, IN `p_id_arg` BIGINT, IN `p_uri` VARCHAR(2048), IN `p_extras` VARCHAR(2048), IN `p_previous_uri` VARCHAR(2048))  MODIFIES SQL DATA SQL SECURITY INVOKER BEGIN
    UPDATE kptv_streams
    SET s_stream_uri = p_uri, s_extras = p_extras, s_updated = s_updated
    WHERE u_id = p_user_id AND p_id = p_provider_id AND id = p_id_arg
        AND BINARY s_stream_uri = BINARY p_previous_uri;
    SELECT ROW_COUNT() AS affected;
END$$

DELIMITER ;

DROP TRIGGER IF EXISTS `ClearAccountActivation`;
DELIMITER $$
CREATE TRIGGER `ClearAccountActivation` BEFORE UPDATE ON `kptv_users` FOR EACH ROW BEGIN
    IF (OLD.u_active = 0 AND NEW.u_active = 1) OR BINARY OLD.u_email <> BINARY NEW.u_email THEN
        SET NEW.activation_expires = NULL, NEW.u_hash = '';
    END IF;

    IF (OLD.u_active = 1 AND NEW.u_active = 0) OR BINARY OLD.u_email <> BINARY NEW.u_email THEN
        SET NEW.password_reset_hash = NULL, NEW.password_reset_expires = NULL;
    END IF;

    IF OLD.u_active = 1 AND NEW.u_active = 0 THEN
        SET NEW.session_token = NULL;
    END IF;
END
$$
DELIMITER ;


/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
