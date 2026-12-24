DELIMITER ;;

CREATE PROCEDURE `GetActivePasswordHash` (IN p_user_id BIGINT)
READS SQL DATA SQL SECURITY INVOKER
SELECT u_pass FROM kptv_users WHERE id = p_user_id AND u_active = 1
;;

CREATE PROCEDURE `ChangeActiveUserPassword` (
    IN p_new_hash VARCHAR(255), IN p_user_id BIGINT, IN p_current_hash VARBINARY(255)
)
MODIFIES SQL DATA SQL SECURITY INVOKER
BEGIN
    UPDATE kptv_users
    SET u_pass = p_new_hash, session_token = NULL, password_reset_hash = NULL,
        password_reset_expires = NULL, login_attempts = 0, locked_until = NULL,
        u_updated = CURRENT_TIMESTAMP
    WHERE id = p_user_id AND u_active = 1 AND BINARY u_pass = BINARY p_current_hash;
    SELECT ROW_COUNT() AS affected;
END
;;

CREATE PROCEDURE `CountAppUsers` ()
READS SQL DATA SQL SECURITY INVOKER
SELECT COUNT(id) AS total FROM kptv_users
;;

CREATE PROCEDURE `ListAppUsersPage` (IN p_limit BIGINT, IN p_offset BIGINT)
READS SQL DATA SQL SECURITY INVOKER
SELECT * FROM kptv_users ORDER BY u_created DESC LIMIT p_limit OFFSET p_offset
;;

CREATE PROCEDURE `UpdateManagedUser` (
    IN p_first_name VARCHAR(128), IN p_last_name VARCHAR(128),
    IN p_email VARCHAR(512), IN p_role TINYINT, IN p_user_id BIGINT,
    IN p_current_user_id BIGINT
)
MODIFIES SQL DATA SQL SECURITY INVOKER
UPDATE kptv_users
SET u_fname = p_first_name, u_lname = p_last_name, u_email = p_email, u_role = p_role,
    u_updated = CURRENT_TIMESTAMP
WHERE id = p_user_id AND (id <> p_current_user_id OR p_role = 99)
;;

CREATE PROCEDURE `DeleteManagedUser` (IN p_user_id BIGINT, IN p_current_user_id BIGINT)
MODIFIES SQL DATA SQL SECURITY INVOKER
BEGIN
    DECLARE v_provider_id BIGINT;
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
    COMMIT;
END
;;

CREATE PROCEDURE `ListXtreamCategories` (
    IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_types JSON
)
READS SQL DATA SQL SECURITY INVOKER
SELECT DISTINCT s_tvg_group AS category_name
FROM kptv_streams
WHERE u_id = p_user_id AND s_active = 1 AND (p_provider_id IS NULL OR p_id = p_provider_id)
    AND s_type_id IN (SELECT stream_type FROM JSON_TABLE(p_types, '$[*]' COLUMNS (stream_type TINYINT PATH '$')) AS types)
ORDER BY category_name
;;

CREATE PROCEDURE `GetXtreamStreamUri` (
    IN p_stream_id DECIMAL(20,0), IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_types JSON
)
READS SQL DATA SQL SECURITY INVOKER
SELECT s_stream_uri
FROM kptv_streams
WHERE id = p_stream_id AND u_id = p_user_id AND s_active = 1
    AND (p_provider_id IS NULL OR p_id = p_provider_id)
    AND s_type_id IN (SELECT stream_type FROM JSON_TABLE(p_types, '$[*]' COLUMNS (stream_type TINYINT PATH '$')) AS types)
;;

CREATE PROCEDURE `GetXtreamEpisodeUri` (
    IN p_episode_id DECIMAL(20,0), IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_series_type TINYINT
)
READS SQL DATA SQL SECURITY INVOKER
SELECT a.se_stream_uri
FROM kptv_stream_episodes a
INNER JOIN kptv_streams b ON b.id = a.s_id AND b.u_id = a.u_id AND b.p_id = a.p_id
WHERE a.id = p_episode_id AND a.u_id = p_user_id AND b.s_active = 1 AND b.s_type_id = p_series_type
    AND (p_provider_id IS NULL OR a.p_id = p_provider_id)
;;

CREATE PROCEDURE `ListXtreamXmltvChannels` (IN p_user_id BIGINT, IN p_provider_id BIGINT)
READS SQL DATA SQL SECURITY INVOKER
SELECT s.s_tvg_id, s.s_name, s.s_tvg_logo
FROM kptv_streams s
INNER JOIN (
    SELECT MIN(id) AS id FROM kptv_streams
    WHERE u_id = p_user_id AND s_active = 1 AND s_type_id = 0 AND s_tvg_id <> ''
        AND (p_provider_id IS NULL OR p_id = p_provider_id)
    GROUP BY s_tvg_id
) channels ON s.id = channels.id
;;

CREATE PROCEDURE `ListSyncOtherTypeStreams` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_batch_type TINYINT, IN p_after BIGINT, IN p_limit INT)
READS SQL DATA SQL SECURITY INVOKER
SELECT id, s_type_id, s_other, s_orig_name, s_stream_uri, s_updated FROM kptv_streams
WHERE u_id = p_user_id AND p_id = p_provider_id AND id > p_after AND s_type_id <> p_batch_type
    AND (p_batch_type <> 0 OR s_type_id <> 5)
ORDER BY id LIMIT p_limit
;;

CREATE PROCEDURE `ListSyncMissingCandidates` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_check_all BOOLEAN, IN p_after BIGINT)
READS SQL DATA SQL SECURITY INVOKER
SELECT id, s_stream_uri, s_orig_name FROM kptv_streams
WHERE u_id = p_user_id AND p_id = p_provider_id AND id > p_after AND (p_check_all OR s_active = 1)
ORDER BY id LIMIT 2000
;;

CREATE PROCEDURE `ListSyncMissingRows` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_ids JSON)
READS SQL DATA SQL SECURITY INVOKER
SELECT id, stream_id FROM kptv_stream_missing
WHERE u_id = p_user_id AND p_id = p_provider_id AND other_id = 0 AND stream_id IN (SELECT row_id FROM JSON_TABLE(p_ids, '$[*]' COLUMNS (row_id BIGINT PATH '$')) AS requested)
ORDER BY id
;;

CREATE PROCEDURE `DeleteSyncMissingRows` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_ids JSON)
MODIFIES SQL DATA SQL SECURITY INVOKER
DELETE FROM kptv_stream_missing
WHERE u_id = p_user_id AND p_id = p_provider_id AND other_id = 0 AND id IN (SELECT row_id FROM JSON_TABLE(p_ids, '$[*]' COLUMNS (row_id BIGINT PATH '$')) AS requested)
;;

CREATE PROCEDURE `ListSyncGroupCandidates` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_skip_vod BOOLEAN, IN p_after BIGINT, IN p_limit INT)
READS SQL DATA SQL SECURITY INVOKER
SELECT id, s_type_id, s_orig_name, s_stream_uri, s_tvg_group FROM kptv_streams
WHERE u_id = p_user_id AND p_id = p_provider_id AND id > p_after AND (NOT p_skip_vod OR s_type_id <> 4)
ORDER BY id LIMIT p_limit
;;

CREATE PROCEDURE `ListSyncSeriesParents` (IN p_user_id BIGINT, IN p_provider_id BIGINT)
READS SQL DATA SQL SECURITY INVOKER
SELECT id, s_extras, s_series_modified FROM kptv_streams
WHERE u_id = p_user_id AND p_id = p_provider_id AND s_type_id = 10 AND s_active = 1
;;

CREATE PROCEDURE `GetSyncSeriesParent` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_stream_id BIGINT, IN p_series_id VARCHAR(2048) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci)
READS SQL DATA SQL SECURITY INVOKER
SELECT s_series_modified FROM kptv_streams
WHERE u_id = p_user_id AND p_id = p_provider_id AND id = p_stream_id AND s_type_id = 10 AND s_active = 1 AND s_extras = p_series_id
;;

CREATE PROCEDURE `ListSyncEpisodes` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_series_row_id BIGINT)
READS SQL DATA SQL SECURITY INVOKER
SELECT id, se_prov_ep_id FROM kptv_stream_episodes
WHERE u_id = p_user_id AND p_id = p_provider_id AND s_id = p_series_row_id
;;

CREATE PROCEDURE `DeleteSyncEpisodes` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_series_row_id BIGINT, IN p_ids JSON)
MODIFIES SQL DATA SQL SECURITY INVOKER
DELETE FROM kptv_stream_episodes
WHERE u_id = p_user_id AND p_id = p_provider_id AND s_id = p_series_row_id AND id IN (SELECT row_id FROM JSON_TABLE(p_ids, '$[*]' COLUMNS (row_id BIGINT UNSIGNED PATH '$')) AS requested)
;;

CREATE PROCEDURE `UpdateSyncStreamUri` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_stream_id BIGINT, IN p_uri VARCHAR(2048), IN p_extras VARCHAR(2048))
MODIFIES SQL DATA SQL SECURITY INVOKER
BEGIN
    UPDATE kptv_streams
    SET s_stream_uri = p_uri, s_extras = p_extras, s_updated = s_updated
    WHERE u_id = p_user_id AND p_id = p_provider_id AND id = p_stream_id;
    SELECT ROW_COUNT() AS affected;
END
;;

CREATE PROCEDURE `UpdateSyncOriginalName` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_stream_id BIGINT, IN p_name VARCHAR(1024))
MODIFIES SQL DATA SQL SECURITY INVOKER
BEGIN
    UPDATE kptv_streams
    SET s_orig_name = p_name, s_updated = s_updated
    WHERE u_id = p_user_id AND p_id = p_provider_id AND id = p_stream_id;
    SELECT ROW_COUNT() AS affected;
END
;;

CREATE PROCEDURE `ReclassifySyncContinuousStream` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_stream_id BIGINT)
MODIFIES SQL DATA SQL SECURITY INVOKER
BEGIN
    UPDATE kptv_streams
    SET s_type_id = 5, s_updated = s_updated
    WHERE u_id = p_user_id AND p_id = p_provider_id AND id = p_stream_id AND s_type_id = 0 AND s_other = 0 AND s_updated IS NULL;
    SELECT ROW_COUNT() AS affected;
END
;;

CREATE PROCEDURE `UpdateSyncSeriesTimestamp` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_stream_id BIGINT, IN p_modified VARCHAR(64))
MODIFIES SQL DATA SQL SECURITY INVOKER
BEGIN
    UPDATE kptv_streams
    SET s_series_modified = p_modified, s_updated = s_updated
    WHERE u_id = p_user_id AND p_id = p_provider_id AND id = p_stream_id;
    SELECT ROW_COUNT() AS affected;
END
;;

CREATE PROCEDURE `BackfillSyncStreamGroup` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_stream_id BIGINT, IN p_group VARCHAR(1024), IN p_type TINYINT, IN p_name VARCHAR(1024) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci,
    IN p_uri VARCHAR(2048) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci)
MODIFIES SQL DATA SQL SECURITY INVOKER
BEGIN
    UPDATE kptv_streams
    SET s_tvg_group = p_group, s_updated = s_updated
    WHERE u_id = p_user_id AND p_id = p_provider_id AND id = p_stream_id
        AND s_type_id = p_type AND s_orig_name = p_name AND s_stream_uri = p_uri
        AND COALESCE(s_tvg_group, '') = '';
    SELECT ROW_COUNT() AS affected;
END
;;

CREATE PROCEDURE `InsertSyncStageRows` (IN p_rows JSON)
MODIFIES SQL DATA SQL SECURITY INVOKER
INSERT INTO kptv_stream_temp (u_id, p_id, s_type_id, s_orig_name, s_stream_uri, s_tvg_id, s_tvg_logo, s_extras, s_group)
SELECT u_id, p_id, s_type_id, s_orig_name, s_stream_uri, s_tvg_id, s_tvg_logo, s_extras, s_group
FROM JSON_TABLE(p_rows, '$[*]' COLUMNS (
        u_id bigint(20) PATH '$.u_id',
        p_id bigint(20) PATH '$.p_id',
        s_type_id tinyint(4) PATH '$.s_type_id',
        s_orig_name varchar(1024) PATH '$.s_orig_name',
        s_stream_uri varchar(2048) PATH '$.s_stream_uri',
        s_tvg_id varchar(512) PATH '$.s_tvg_id',
        s_tvg_logo varchar(2048) PATH '$.s_tvg_logo',
        s_extras varchar(2048) PATH '$.s_extras',
        s_group varchar(1024) PATH '$.s_group'
)) AS payload
;;

CREATE PROCEDURE `InsertSyncStreams` (IN p_rows JSON)
MODIFIES SQL DATA SQL SECURITY INVOKER
INSERT INTO kptv_streams (u_id, p_id, s_type_id, s_active, s_channel, s_name, s_orig_name, s_stream_uri, s_tvg_id, s_tvg_logo, s_tvg_group, s_extras)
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
)) AS payload
;;

CREATE PROCEDURE `InsertSyncMissingRows` (IN p_rows JSON)
MODIFIES SQL DATA SQL SECURITY INVOKER
INSERT INTO kptv_stream_missing (u_id, p_id, stream_id, other_id, created_at)
SELECT u_id, p_id, stream_id, other_id, created_at
FROM JSON_TABLE(p_rows, '$[*]' COLUMNS (
        u_id bigint(20) PATH '$.u_id',
        p_id bigint(20) PATH '$.p_id',
        stream_id bigint(20) PATH '$.stream_id',
        other_id bigint(20) PATH '$.other_id',
        created_at datetime PATH '$.created_at'
)) AS payload
;;

CREATE PROCEDURE `InsertSyncEpisodes` (IN p_rows JSON)
MODIFIES SQL DATA SQL SECURITY INVOKER
INSERT INTO kptv_stream_episodes (u_id, p_id, s_id, se_prov_ep_id, se_season, se_episode_num, se_title, se_container_ext, se_stream_uri, se_plot, se_duration, se_duration_secs, se_bitrate, se_rating, se_release_date, se_tmdb_id, se_cover, se_cover_big, se_video, se_audio, se_custom_sid, se_direct_source, se_added, se_extras)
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
)) AS payload
;;

CREATE PROCEDURE `UpdateSyncEpisode` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_series_row_id BIGINT, IN p_episode_id BIGINT UNSIGNED, IN p_row JSON)
MODIFIES SQL DATA SQL SECURITY INVOKER
BEGIN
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
END
;;

CREATE PROCEDURE `ListXtreamLiveStreams` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_category VARCHAR(1024) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci)
READS SQL DATA SQL SECURITY INVOKER
SELECT
a.id as stream_id,
a.s_channel as num,
a.s_name as name,
a.s_stream_uri as direct_source,
a.s_tvg_id as epg_channel_id,
COALESCE(NULLIF(a.s_tvg_logo, ''), 'https://cdn.kevp.us/tv/kptv-icon.svg') as stream_icon,
a.s_tvg_group as category_name,
b.sp_priority as stream_type,
a.s_extras as custom_sid
FROM kptv_streams a
LEFT OUTER JOIN kptv_stream_providers b ON b.id = a.p_id AND b.u_id = a.u_id
WHERE a.u_id = p_user_id AND a.s_active = 1 AND a.s_type_id IN (0, 5)
    AND (p_provider_id IS NULL OR a.p_id = p_provider_id)
    AND (p_category IS NULL OR COALESCE(NULLIF(a.s_tvg_group, ''), 'Uncategorized') = p_category)
ORDER BY b.sp_priority, a.s_name ASC
;;

CREATE PROCEDURE `ListXtreamVodStreams` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_category VARCHAR(1024) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci)
READS SQL DATA SQL SECURITY INVOKER
SELECT
a.id as stream_id,
a.s_channel as num,
a.s_name as name,
a.s_stream_uri as direct_source,
COALESCE(NULLIF(a.s_tvg_logo, ''), 'https://cdn.kevp.us/tv/kptv-icon.svg') as stream_icon,
a.s_tvg_group as category_name,
b.sp_priority as stream_type,
a.s_extras as container_extension
FROM kptv_streams a
LEFT OUTER JOIN kptv_stream_providers b ON b.id = a.p_id AND b.u_id = a.u_id
WHERE a.u_id = p_user_id AND a.s_active = 1 AND a.s_type_id = 4
    AND (p_provider_id IS NULL OR a.p_id = p_provider_id)
    AND (p_category IS NULL OR COALESCE(NULLIF(a.s_tvg_group, ''), 'Uncategorized') = p_category)
ORDER BY b.sp_priority, a.s_name ASC
;;

CREATE PROCEDURE `ListXtreamSeries` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_category VARCHAR(1024) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci)
READS SQL DATA SQL SECURITY INVOKER
SELECT
a.id as series_id,
a.s_channel as num,
a.s_name as name,
a.s_stream_uri as direct_source,
COALESCE(NULLIF(a.s_tvg_logo, ''), 'https://cdn.kevp.us/tv/kptv-icon.svg') as cover,
a.s_series_modified as last_modified,
a.s_tvg_group as category_name,
b.sp_priority as stream_type
FROM kptv_streams a
LEFT OUTER JOIN kptv_stream_providers b ON b.id = a.p_id AND b.u_id = a.u_id
WHERE a.u_id = p_user_id AND a.s_active = 1 AND a.s_type_id = 10
    AND (p_provider_id IS NULL OR a.p_id = p_provider_id)
    AND (p_category IS NULL OR COALESCE(NULLIF(a.s_tvg_group, ''), 'Uncategorized') = p_category)
ORDER BY b.sp_priority, a.s_name ASC
;;

CREATE PROCEDURE `GetXtreamVodInfo` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_stream_id BIGINT)
READS SQL DATA SQL SECURITY INVOKER
SELECT
a.id as stream_id,
a.s_name as name,
a.s_stream_uri as stream_url,
COALESCE(NULLIF(a.s_tvg_logo, ''), 'https://cdn.kevp.us/tv/kptv-icon.svg') as stream_icon,
a.s_tvg_group as category_name,
a.s_extras as container_extension
FROM kptv_streams a
WHERE a.id = p_stream_id AND a.u_id = p_user_id AND a.s_active = 1 AND a.s_type_id = 4
    AND (p_provider_id IS NULL OR a.p_id = p_provider_id)
;;

CREATE PROCEDURE `GetXtreamSeriesInfo` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_stream_id BIGINT)
READS SQL DATA SQL SECURITY INVOKER
SELECT
a.id as stream_id,
a.p_id,
a.s_name as name,
COALESCE(NULLIF(a.s_tvg_logo, ''), 'https://cdn.kevp.us/tv/kptv-icon.svg') as cover,
a.s_tvg_group as category_name
FROM kptv_streams a
WHERE a.id = p_stream_id AND a.u_id = p_user_id AND a.s_active = 1 AND a.s_type_id = 10
    AND (p_provider_id IS NULL OR a.p_id = p_provider_id)
;;

CREATE PROCEDURE `ListXtreamSeriesEpisodes` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_series_id BIGINT)
READS SQL DATA SQL SECURITY INVOKER
SELECT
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
ORDER BY se_season ASC, se_episode_num ASC
;;

CREATE PROCEDURE `ListPlaylistStreams` (IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_types JSON)
READS SQL DATA SQL SECURITY INVOKER
SELECT
a.`s_channel` As TvgChNo,
a.`s_name` As TvgName,
a.`s_stream_uri` As Stream,
COALESCE(nullif(a.`s_tvg_id`,''), a.`s_orig_name`) As TvgID,
COALESCE(nullif(a.`s_tvg_group`,''), 'Live Channels') As TvgGroup,
COALESCE(nullif(a.`s_tvg_logo`,''), 'https://cdn.kevp.us/tv/kptv-icon.svg') As TvgLogo,
a.`p_id`,
b.`sp_priority` As TvgType,
a.`s_type_id` AS StreamType
FROM `kptv_streams` a
LEFT OUTER JOIN `kptv_stream_providers` b ON b.`id` = a.`p_id` AND b.`u_id` = a.`u_id`
WHERE a.u_id = p_user_id AND (p_provider_id IS NULL OR a.p_id = p_provider_id)
    AND a.s_active = 1 AND a.s_other = 0
    AND a.s_type_id IN (SELECT stream_type FROM JSON_TABLE(p_types, '$[*]' COLUMNS (stream_type TINYINT PATH '$')) AS types)
ORDER BY TvgType, a.`s_name` ASC, a.`id` ASC
;;

CREATE PROCEDURE `ListPlaylistEpisodes` (IN p_user_id BIGINT, IN p_provider_id BIGINT)
READS SQL DATA SQL SECURITY INVOKER
SELECT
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
ORDER BY TvgType, b.`s_name`, a.`se_season`, a.`se_episode_num` ASC, a.`id` ASC
;;

CREATE PROCEDURE `ListSyncFixupStreams` (IN p_user_id BIGINT, IN p_provider_id BIGINT)
READS SQL DATA SQL SECURITY INVOKER
SELECT id, s_updated, s_orig_name, s_stream_uri, s_tvg_id, s_type_id, s_other,
    s_tvg_logo, s_tvg_group, s_name, s_channel, s_guide
FROM kptv_streams
WHERE u_id = p_user_id AND (p_provider_id IS NULL OR p_id = p_provider_id)
;;

CREATE PROCEDURE `UpdateSyncFixupStream` (
    IN p_user_id BIGINT, IN p_provider_id BIGINT, IN p_stream_id BIGINT,
    IN p_previous JSON, IN p_changes JSON, IN p_updated DATETIME
)
MODIFIES SQL DATA SQL SECURITY INVOKER
BEGIN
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
END
;;

DELIMITER ;
