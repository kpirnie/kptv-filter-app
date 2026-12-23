ALTER TABLE `kptv_users`
    MODIFY `u_pass` VARCHAR(255) NOT NULL;

ALTER TABLE `kptv_stream_temp`
    MODIFY `s_tvg_id` VARCHAR(1024) DEFAULT NULL,
    MODIFY `s_orig_name_lower` VARCHAR(1024) GENERATED ALWAYS AS (LCASE(`s_orig_name`)) VIRTUAL;
