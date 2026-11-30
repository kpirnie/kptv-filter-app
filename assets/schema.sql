SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;


DROP TABLE IF EXISTS `kptv_streams`;
CREATE TABLE IF NOT EXISTS `kptv_streams` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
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
  `s_updated` datetime DEFAULT NULL ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_uid` (`u_id`),
  KEY `idx_pid` (`p_id`),
  KEY `idx_stypeid` (`s_type_id`),
  KEY `idx_sactive` (`s_active`),
  KEY `idx_schannel` (`s_channel`),
  KEY `idx_sactive_stvgid` (`s_active`,`s_tvg_id`(255)),
  KEY `idx_sname_supdated` (`s_name`(255),`s_updated`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `kptv_stream_episodes`;
CREATE TABLE IF NOT EXISTS `kptv_stream_episodes` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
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
  `se_updated` datetime DEFAULT NULL ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_ep_pid_provepid` (`p_id`,`se_prov_ep_id`),
  KEY `idx_ep_uid` (`u_id`),
  KEY `idx_ep_sid` (`s_id`),
  KEY `idx_ep_sid_season_num` (`s_id`,`se_season`,`se_episode_num`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `kptv_stream_filters`;
CREATE TABLE IF NOT EXISTS `kptv_stream_filters` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `u_id` bigint(20) NOT NULL,
  `sf_active` tinyint(1) NOT NULL DEFAULT 1,
  `sf_type_id` tinyint(1) NOT NULL DEFAULT 0,
  `sf_filter` varchar(1024) NOT NULL,
  `sf_created` datetime NOT NULL DEFAULT current_timestamp(),
  `sf_updated` datetime DEFAULT NULL ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_uid_sfactive_sftypeid` (`u_id`,`sf_active`,`sf_type_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `kptv_stream_missing`;
CREATE TABLE IF NOT EXISTS `kptv_stream_missing` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `u_id` bigint(20) NOT NULL,
  `p_id` bigint(20) NOT NULL,
  `stream_id` bigint(20) NOT NULL DEFAULT 0,
  `other_id` bigint(20) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_uid` (`u_id`),
  KEY `idx_pid` (`p_id`),
  KEY `idx_streamid` (`stream_id`),
  KEY `idx_otherid` (`other_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `kptv_stream_providers`;
CREATE TABLE IF NOT EXISTS `kptv_stream_providers` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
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
  `sp_updated` datetime DEFAULT NULL ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_uid` (`u_id`),
  KEY `idx_spname` (`sp_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `kptv_stream_temp`;
CREATE TABLE IF NOT EXISTS `kptv_stream_temp` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `u_id` bigint(20) NOT NULL,
  `p_id` bigint(20) NOT NULL,
  `s_type_id` tinyint(4) NOT NULL DEFAULT 0,
  `s_orig_name` varchar(1024) NOT NULL,
  `s_stream_uri` varchar(2048) NOT NULL DEFAULT '',
  `s_tvg_id` varchar(512) DEFAULT NULL,
  `s_tvg_logo` varchar(2048) DEFAULT NULL,
  `s_extras` varchar(2048) DEFAULT NULL,
  `s_group` varchar(1024) DEFAULT NULL,
  `s_orig_name_lower` varchar(255) GENERATED ALWAYS AS (lcase(`s_orig_name`)) VIRTUAL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `kptv_users`;
CREATE TABLE IF NOT EXISTS `kptv_users` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `u_role` tinyint(2) NOT NULL DEFAULT 0,
  `u_active` tinyint(1) NOT NULL DEFAULT 0,
  `u_name` varchar(128) NOT NULL,
  `u_pass` char(97) NOT NULL,
  `u_hash` char(64) NOT NULL,
  `u_email` varchar(512) NOT NULL,
  `u_lname` varchar(128) DEFAULT NULL,
  `u_fname` varchar(128) DEFAULT NULL,
  `u_created` datetime NOT NULL DEFAULT current_timestamp(),
  `u_updated` datetime DEFAULT NULL ON UPDATE current_timestamp(),
  `last_login` datetime DEFAULT NULL,
  `login_attempts` tinyint(4) DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `session_token` varchar(64) DEFAULT NULL,
  `export_token` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_uname` (`u_name`),
  UNIQUE KEY `idx_uemail` (`u_email`),
  KEY `idx_uactive` (`u_active`),
  KEY `idx_session_token` (`session_token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


ALTER TABLE `kptv_streams` ADD FULLTEXT KEY `idx_ft_sname` (`s_name`);
ALTER TABLE `kptv_streams` ADD FULLTEXT KEY `idx_ft_sorigname` (`s_orig_name`);


/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
