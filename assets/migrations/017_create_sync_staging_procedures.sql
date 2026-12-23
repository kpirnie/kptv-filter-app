-- The CLI starts and commits the enclosing reconciliation transaction.
CREATE PROCEDURE `LockOwnedSyncProvider` (
    IN `p_user_id` BIGINT,
    IN `p_provider_id` BIGINT
)
READS SQL DATA
SQL SECURITY INVOKER
SELECT `id`
FROM `kptv_stream_providers`
WHERE `u_id` = `p_user_id` AND `id` = `p_provider_id`
FOR UPDATE;

CREATE PROCEDURE `ClearOwnedSyncStage` (
    IN `p_user_id` BIGINT,
    IN `p_provider_id` BIGINT,
    IN `p_batch_type` TINYINT
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
DELETE FROM `kptv_stream_temp`
WHERE `u_id` = `p_user_id` AND `p_id` = `p_provider_id`
    AND (`s_type_id` = `p_batch_type` OR (`p_batch_type` = 0 AND `s_type_id` = 5));

CREATE PROCEDURE `ListOwnedSyncStage` (
    IN `p_user_id` BIGINT,
    IN `p_provider_id` BIGINT,
    IN `p_batch_type` TINYINT
)
READS SQL DATA
SQL SECURITY INVOKER
SELECT `u_id`, `p_id`, `s_type_id`, `s_orig_name`, `s_stream_uri`, `s_tvg_id`, `s_tvg_logo`, `s_extras`, `s_group`
FROM `kptv_stream_temp`
WHERE `u_id` = `p_user_id` AND `p_id` = `p_provider_id`
    AND (`s_type_id` = `p_batch_type` OR (`p_batch_type` = 0 AND `s_type_id` = 5))
ORDER BY `id`;

CREATE PROCEDURE `ListOwnedSyncStreamCandidates` (
    IN `p_user_id` BIGINT,
    IN `p_provider_id` BIGINT,
    IN `p_batch_type` TINYINT
)
READS SQL DATA
SQL SECURITY INVOKER
SELECT `id`, `s_type_id`, `s_other`, `s_orig_name`, `s_stream_uri`, `s_updated`
FROM `kptv_streams`
WHERE `u_id` = `p_user_id` AND `p_id` = `p_provider_id`
    AND (`s_type_id` = `p_batch_type` OR (`p_batch_type` = 0 AND `s_type_id` = 5))
ORDER BY `id`;
