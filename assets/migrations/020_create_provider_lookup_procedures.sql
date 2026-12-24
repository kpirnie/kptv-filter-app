CREATE PROCEDURE `GetOwnedProviderId` (
    IN `p_provider_id` BIGINT,
    IN `p_user_id` BIGINT
)
READS SQL DATA
SQL SECURITY INVOKER
SELECT `id`
FROM `kptv_stream_providers`
WHERE `id` = `p_provider_id` AND `u_id` = `p_user_id`;

CREATE PROCEDURE `ListOwnedProviderOrigins` (IN `p_user_id` BIGINT)
READS SQL DATA
SQL SECURITY INVOKER
SELECT `sp_domain`
FROM `kptv_stream_providers`
WHERE `u_id` = `p_user_id`;
