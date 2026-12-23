ALTER TABLE `kptv_stream_temp`
    ADD INDEX `idx_stage_scope` (`u_id`, `p_id`, `s_type_id`);
