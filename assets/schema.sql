SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

DROP TABLE IF EXISTS `kptv_request_rate_windows`;
CREATE TABLE `kptv_request_rate_windows` (
  `scope` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `client_hash` binary(32) NOT NULL,
  `request_count` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `window_end` bigint(20) UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

DROP TABLE IF EXISTS `kptv_streams`;
CREATE TABLE `kptv_streams` (
  `id` bigint(20) NOT NULL,
  `u_id` bigint(20) NOT NULL,
  `p_id` bigint(20) NOT NULL DEFAULT 0,
  `s_type_id` tinyint(4) NOT NULL DEFAULT 0,
  `s_other` tinyint(1) NOT NULL DEFAULT 0,
  `s_active` tinyint(1) NOT NULL DEFAULT 0,
  `s_guide` int(2) NOT NULL DEFAULT 0,
  `s_channel` varchar(64) NOT NULL DEFAULT '0',
  `s_name` varchar(1024) NOT NULL,
  `s_orig_name` varchar(1024) NOT NULL,
  `s_stream_uri` varchar(2048) NOT NULL DEFAULT '',
  `s_tvg_id` varchar(1024) DEFAULT NULL,
  `s_tvg_group` varchar(1024) DEFAULT NULL,
  `s_tvg_logo` varchar(2048) DEFAULT NULL,
  `s_extras` varchar(2048) DEFAULT NULL,
  `s_series_modified` varchar(64) DEFAULT NULL,
  `s_created` datetime NOT NULL DEFAULT current_timestamp(),
  `s_updated` datetime DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `kptv_stream_episodes`;
CREATE TABLE `kptv_stream_episodes` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `u_id` bigint(20) NOT NULL,
  `p_id` bigint(20) NOT NULL DEFAULT 0,
  `s_id` bigint(20) NOT NULL,
  `se_prov_ep_id` varchar(64) NOT NULL,
  `se_season` int(4) NOT NULL DEFAULT 0,
  `se_episode_num` int(6) NOT NULL DEFAULT 0,
  `se_title` varchar(1024) NOT NULL DEFAULT '',
  `se_container_ext` varchar(16) NOT NULL DEFAULT '',
  `se_stream_uri` varchar(2048) NOT NULL DEFAULT '',
  `se_plot` text DEFAULT NULL,
  `se_duration` varchar(32) DEFAULT NULL,
  `se_duration_secs` int(11) NOT NULL DEFAULT 0,
  `se_bitrate` int(11) NOT NULL DEFAULT 0,
  `se_rating` float NOT NULL DEFAULT 0,
  `se_release_date` varchar(32) DEFAULT NULL,
  `se_tmdb_id` varchar(64) DEFAULT NULL,
  `se_cover` varchar(2048) DEFAULT NULL,
  `se_cover_big` varchar(2048) DEFAULT NULL,
  `se_video` text DEFAULT NULL,
  `se_audio` text DEFAULT NULL,
  `se_custom_sid` varchar(256) DEFAULT NULL,
  `se_direct_source` varchar(2048) DEFAULT NULL,
  `se_added` bigint(20) NOT NULL DEFAULT 0,
  `se_extras` text DEFAULT NULL,
  `se_created` datetime NOT NULL DEFAULT current_timestamp(),
  `se_updated` datetime DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `kptv_stream_filters`;
CREATE TABLE `kptv_stream_filters` (
  `id` bigint(20) NOT NULL,
  `u_id` bigint(20) NOT NULL,
  `sf_active` tinyint(1) NOT NULL DEFAULT 1,
  `sf_type_id` tinyint(1) NOT NULL DEFAULT 0,
  `sf_filter` varchar(1024) NOT NULL,
  `sf_created` datetime NOT NULL DEFAULT current_timestamp(),
  `sf_updated` datetime DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `kptv_stream_missing`;
CREATE TABLE `kptv_stream_missing` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `u_id` bigint(20) NOT NULL,
  `p_id` bigint(20) NOT NULL,
  `stream_id` bigint(20) NOT NULL DEFAULT 0,
  `other_id` bigint(20) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `kptv_stream_providers`;
CREATE TABLE `kptv_stream_providers` (
  `id` bigint(20) NOT NULL,
  `u_id` bigint(20) NOT NULL,
  `sp_should_filter` tinyint(1) NOT NULL DEFAULT 1,
  `sp_priority` int(4) NOT NULL DEFAULT 99,
  `sp_name` varchar(256) NOT NULL,
  `sp_cnx_limit` int(4) NOT NULL DEFAULT 1,
  `sp_sub_length` int(4) NOT NULL DEFAULT 0,
  `sp_contact` varchar(256) DEFAULT NULL,
  `sp_cost` float NOT NULL DEFAULT 0,
  `sp_expires` date DEFAULT NULL,
  `sp_type` tinyint(1) NOT NULL DEFAULT 0,
  `sp_domain` varchar(256) NOT NULL,
  `sp_username` varchar(1024) DEFAULT NULL,
  `sp_password` varchar(1024) DEFAULT NULL,
  `sp_stream_type` tinyint(1) NOT NULL DEFAULT 0,
  `sp_refresh_period` int(4) NOT NULL DEFAULT 1,
  `sp_last_synced` datetime DEFAULT NULL,
  `sp_added` datetime NOT NULL DEFAULT current_timestamp(),
  `sp_updated` datetime DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `kptv_stream_temp`;
CREATE TABLE `kptv_stream_temp` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `u_id` bigint(20) NOT NULL,
  `p_id` bigint(20) NOT NULL,
  `s_type_id` tinyint(4) NOT NULL DEFAULT 0,
  `s_orig_name` varchar(1024) NOT NULL,
  `s_stream_uri` varchar(2048) NOT NULL DEFAULT '',
  `s_tvg_id` varchar(1024) DEFAULT NULL,
  `s_tvg_logo` varchar(2048) DEFAULT NULL,
  `s_extras` varchar(2048) DEFAULT NULL,
  `s_group` varchar(1024) DEFAULT NULL,
  `s_orig_name_lower` varchar(1024) GENERATED ALWAYS AS (lcase(`s_orig_name`)) VIRTUAL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `kptv_users`;
CREATE TABLE `kptv_users` (
  `id` bigint(20) NOT NULL,
  `u_role` tinyint(2) NOT NULL DEFAULT 0,
  `u_active` tinyint(1) NOT NULL DEFAULT 0,
  `u_name` varchar(128) NOT NULL,
  `u_pass` varchar(255) NOT NULL,
  `u_hash` char(64) NOT NULL,
  `u_email` varchar(512) NOT NULL,
  `u_lname` varchar(128) DEFAULT NULL,
  `u_fname` varchar(128) DEFAULT NULL,
  `u_created` datetime NOT NULL DEFAULT current_timestamp(),
  `u_updated` datetime DEFAULT NULL ON UPDATE current_timestamp(),
  `last_login` datetime DEFAULT NULL,
  `login_attempts` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `session_token` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin DEFAULT NULL,
  `export_token` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin DEFAULT NULL,
  `password_reset_hash` binary(32) DEFAULT NULL,
  `password_reset_expires` datetime DEFAULT NULL,
  `activation_expires` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
DROP TRIGGER IF EXISTS `ClearAccountActivation`;
DELIMITER $$
CREATE TRIGGER `ClearAccountActivation` BEFORE UPDATE ON `kptv_users` FOR EACH ROW BEGIN
    IF (OLD.`u_active` = 0 AND NEW.`u_active` = 1)
        OR BINARY OLD.`u_email` <> BINARY NEW.`u_email` THEN
        SET NEW.`activation_expires` = NULL, NEW.`u_hash` = '';
    END IF;
END
$$
DELIMITER ;


ALTER TABLE `kptv_request_rate_windows`
  ADD PRIMARY KEY (`scope`,`client_hash`),
  ADD KEY `idx_rate_window_end` (`window_end`);

ALTER TABLE `kptv_streams`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_uid` (`u_id`),
  ADD KEY `idx_pid` (`p_id`),
  ADD KEY `idx_stypeid` (`s_type_id`),
  ADD KEY `idx_sactive` (`s_active`),
  ADD KEY `idx_schannel` (`s_channel`),
  ADD KEY `idx_sactive_stvgid` (`s_active`,`s_tvg_id`(255)),
  ADD KEY `idx_sname_supdated` (`s_name`(255),`s_updated`),
  ADD KEY `idx_stream_owner_provider_type` (`u_id`,`p_id`,`s_type_id`,`s_other`,`s_active`),
  ADD KEY `idx_stream_owner_other_type` (`u_id`,`s_other`,`s_type_id`,`s_active`);
ALTER TABLE `kptv_streams` ADD FULLTEXT KEY `idx_ft_sname` (`s_name`);
ALTER TABLE `kptv_streams` ADD FULLTEXT KEY `idx_ft_sorigname` (`s_orig_name`);

ALTER TABLE `kptv_stream_episodes`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `idx_ep_pid_provepid` (`p_id`,`se_prov_ep_id`),
  ADD KEY `idx_ep_uid` (`u_id`),
  ADD KEY `idx_ep_sid` (`s_id`),
  ADD KEY `idx_ep_sid_season_num` (`s_id`,`se_season`,`se_episode_num`);

ALTER TABLE `kptv_stream_filters`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_uid_sfactive_sftypeid` (`u_id`,`sf_active`,`sf_type_id`);

ALTER TABLE `kptv_stream_missing`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_uid` (`u_id`),
  ADD KEY `idx_pid` (`p_id`),
  ADD KEY `idx_streamid` (`stream_id`),
  ADD KEY `idx_otherid` (`other_id`),
  ADD KEY `idx_missing_owner_provider_stream` (`u_id`,`p_id`,`other_id`,`stream_id`);

ALTER TABLE `kptv_stream_providers`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_uid` (`u_id`),
  ADD KEY `idx_spname` (`sp_name`);

ALTER TABLE `kptv_stream_temp`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_stage_scope` (`u_id`,`p_id`,`s_type_id`);

ALTER TABLE `kptv_users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `idx_uname` (`u_name`),
  ADD UNIQUE KEY `idx_uemail` (`u_email`),
  ADD UNIQUE KEY `idx_export_token` (`export_token`),
  ADD UNIQUE KEY `idx_password_reset_hash` (`password_reset_hash`),
  ADD KEY `idx_uactive` (`u_active`),
  ADD KEY `idx_session_token` (`session_token`);


ALTER TABLE `kptv_streams`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT;

ALTER TABLE `kptv_stream_episodes`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

ALTER TABLE `kptv_stream_filters`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT;

ALTER TABLE `kptv_stream_missing`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

ALTER TABLE `kptv_stream_providers`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT;

ALTER TABLE `kptv_stream_temp`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

ALTER TABLE `kptv_users`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
