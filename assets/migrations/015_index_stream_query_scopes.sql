-- Support per-provider sync and export queries, plus the stream-list filters.
ALTER TABLE `kptv_streams`
    ADD INDEX `idx_stream_owner_provider_type` (`u_id`, `p_id`, `s_type_id`, `s_other`, `s_active`),
    ADD INDEX `idx_stream_owner_other_type` (`u_id`, `s_other`, `s_type_id`, `s_active`);

-- Support missing-check reconciliation of selected stream IDs within a provider.
ALTER TABLE `kptv_stream_missing`
    ADD INDEX `idx_missing_owner_provider_stream` (`u_id`, `p_id`, `other_id`, `stream_id`);
