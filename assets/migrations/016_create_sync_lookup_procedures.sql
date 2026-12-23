CREATE PROCEDURE `ListActiveUserFilters` (IN `p_user_id` BIGINT)
READS SQL DATA
SQL SECURITY INVOKER
SELECT `id`, `sf_type_id`, `sf_filter`
FROM `kptv_stream_filters`
WHERE `u_id` = `p_user_id` AND `sf_active` = 1
ORDER BY `sf_type_id`, `id`;

CREATE PROCEDURE `ListSyncProviders` (
    IN `p_user_id` BIGINT,
    IN `p_provider_id` BIGINT
)
READS SQL DATA
SQL SECURITY INVOKER
SELECT *
FROM `kptv_stream_providers`
WHERE (`p_user_id` IS NULL OR `u_id` = `p_user_id`)
    AND (`p_provider_id` IS NULL OR `id` = `p_provider_id`)
ORDER BY `id`;

CREATE PROCEDURE `RecordOwnedProviderSync` (
    IN `p_user_id` BIGINT,
    IN `p_provider_id` BIGINT,
    IN `p_synced_at` DATETIME
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
UPDATE `kptv_stream_providers`
SET `sp_last_synced` = `p_synced_at`
WHERE `u_id` = `p_user_id` AND `id` = `p_provider_id`;
