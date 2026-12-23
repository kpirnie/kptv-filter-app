<?php

/**
 * KPTV Stream Playlists class
 * 
 * Handles the playlist rendering
 * 
 * @since 8.4
 * @package KP Library
 * @author Kevin Pirnie <me@kpirnie.com>
 */

defined('KPTV_PATH') || die('Direct Access is not allowed!');

// make sure the class isn't already in userspace
if (! class_exists('KPTV_Stream_Playlists')) {

    /**
     * KPTV Stream Playlists class
     * 
     * Handles the playlist rendering
     * 
     * @since 8.4
     * @package KP Library
     * @author Kevin Pirnie <me@kpirnie.com>
     */
    class KPTV_Stream_Playlists extends \KPT\Database
    {
        private bool $logo = false;

        public function __construct()
        {
            parent::__construct(KPTV::get_setting('database'));
            $this->logo = \KPT\Sanitize::input(INPUT_GET, 'logo', FILTER_VALIDATE_BOOLEAN) ?? false;
        }

        /**
         * Handle user playlist route (user + which)
         * 
         * @param string $user Encrypted user ID
         * @param string $which Which streams to pull
         * @return void Outputs M3U playlist directly
         */
        public function handleUserPlaylist(string $user, string $which): void
        {

            try {
                // setup the type of stream to pull...
                $stream_type = ['live' => 0, 'series' => 5, 'vod' => 4, 'episodes' => 10, 'all' => 50];

                // Get playlist data
                $records = ($which === 'episodes')
                    ? $this->getUserEpisodePlaylist($user)
                    : $this->getUserPlaylist($user, $stream_type[$which]);

                // Generate and output M3U
                $this->outputM3UPlaylist($records, $which, $user);
            } catch (\Throwable $e) {
                \KPT\Logger::error("User playlist generation failed", [
                    'which' => $which,
                    'error' => $e->getMessage()
                ]);

                $this->outputErrorResponse("Failed to generate playlist");
            }
        }

        /**
         * Handle provider playlist route (user + provider + which)
         * 
         * @param string $user Encrypted user ID
         * @param string $provider Encrypted provider ID
         * @param string $which Which streams to pull
         * @return void Outputs M3U playlist directly
         */
        public function handleProviderPlaylist(string $user, int $provider, string $which): void
        {

            try {
                // setup the type of stream to pull...
                $stream_type = ['live' => 0, 'series' => 5, 'vod' => 4, 'episodes' => 10, 'all' => 50];

                // Get playlist data
                $records = ($which === 'episodes')
                    ? $this->getProviderEpisodePlaylist($user, $provider)
                    : $this->getGetProviderPlaylist($user, $provider, $stream_type[$which]);

                // Generate and output M3U
                $this->outputM3UPlaylist($records, $which, $user);
            } catch (\Throwable $e) {
                \KPT\Logger::error("Provider playlist generation failed", [
                    'provider' => $provider,
                    'which' => $which,
                    'error' => $e->getMessage()
                ]);

                $this->outputErrorResponse("Failed to generate playlist");
            }
        }

        private function findExportUserId(string $token): ?int
        {
            if (!preg_match('/\A[A-Za-z0-9_=-]{1,64}\z/', $token)) {
                return null;
            }

            $result = $this->query('CALL FindActiveUserByExportToken(?)')
                ->bind([$token])
                ->single()
                ->fetch();

            return $result ? (int)$result->id : null;
        }

        /**
         * Pull streams for a specific provider
         * 
         * @param string $user The encrypted user ID we need to pull a playlist for
         * @param string $provider The encrypted provider ID we need to pull a playlist for
         * @param int $which Which streams are we actually pulling (0=live, 5=series, etc.)
         * @return array|bool Returns matching streams or false if none found
         */
        private function getGetProviderPlaylist(string $user, int $provider, int $which): array|bool
        {

            // setup the provider and user
            $user = $this->findExportUserId($user);
            if ($user === null) return false;

            // if we need to get all
            if ($which === 50) {
                $which = [0, 4, 5];
            }

            // if we're getting series or live
            if (in_array($which, [0, 5])) {
                $which = [0, 5];
            }

            // setup the query to run
            $sql = 'SELECT
                    a.`s_channel` As TvgChNo, 
                    a.`s_name` As TvgName, 
                    a.`s_stream_uri` As Stream, 
                    COALESCE(nullif(a.`s_tvg_id`,""), a.`s_orig_name`) As TvgID, 
                    COALESCE(nullif(a.`s_tvg_group`,""), "Live Channels") As TvgGroup,
                    COALESCE(nullif(a.`s_tvg_logo`,""), "https://cdn.kevp.us/tv/kptv-icon.svg") As TvgLogo, 
                    a.`p_id`,
                    b.`sp_priority` As TvgType,
                    a.`s_type_id` AS StreamType
                    FROM `kptv_streams` a
                    LEFT OUTER JOIN `kptv_stream_providers` b ON b.`id` = a.`p_id`
                    WHERE ( a.`p_id` = ? AND `a`.`u_id` = ? ) AND ( ( a.`s_active` = 1 AND a.s_other = 0 ) AND %s )
                    GROUP BY a.`s_stream_uri`
                    ORDER BY TvgType, a.`s_name` ASC;';

            // if we need to get all streams
            if (is_array($which)) {
                $placeholders = str_repeat('?,', count($which) - 1) . '?';
                $sql = sprintf($sql, "a.`s_type_id` IN ($placeholders)");
            } else {
                $sql = sprintf($sql, "a.`s_type_id` = ?");
            }

            // setup the parameters
            $params = is_array($which)
                ? array_merge([$provider, $user], $which)
                : [$provider, $user, $which];

            // setup the recordset
            $rs = $this->query($sql)->bind($params)->fetch();

            // return the records
            return $this->filterRecords($rs, $which);
        }

        /**
         * Pull streams for a user (all providers)
         * 
         * @param string $user The encrypted user ID we need to pull a playlist for
         * @param int $which Which streams are we actually pulling (0=live, 5=series, etc.)
         * @return array|bool Returns matching streams or false if none found
         */
        private function getUserPlaylist(string $user, int $which): array|bool
        {

            // setup the user
            $user = KPTV::decryptFromUrl($user);

            // if we need to get all
            if ($which === 50) {
                $which = [0, 4, 5];
            }

            // if we're getting series or live
            if (in_array($which, [0, 5])) {
                $which = [0, 5];
            }

            // setup the query to run
            $sql = 'SELECT
                    a.`s_channel` as TvgChNo, 
                    a.`s_name` as TvgName, 
                    a.`s_stream_uri` as Stream, 
                    COALESCE(nullif(a.`s_tvg_id`,""), a.`s_orig_name`) As TvgID, 
                    COALESCE(nullif(a.`s_tvg_group`,""), "Live Channels") As TvgGroup,
                    COALESCE(nullif(a.`s_tvg_logo`,""), "https://cdn.kevp.us/tv/kptv-icon.svg") As TvgLogo, 
                    a.`p_id`,
                    b.`sp_priority` AS TvgType,
                    a.`s_type_id` AS StreamType
                    FROM `kptv_streams` a
                    LEFT OUTER JOIN `kptv_stream_providers` b ON b.`id` = a.`p_id`
                    WHERE a.`u_id` = ? AND ( ( a.`s_active` = 1 AND a.s_other = 0 ) AND %s )
                    GROUP BY a.`s_stream_uri`
                    ORDER BY TvgType, a.`s_name` ASC;';

            // if we need to get all streams
            if (is_array($which)) {
                $placeholders = str_repeat('?,', count($which) - 1) . '?';
                $sql = sprintf($sql, "a.`s_type_id` IN ($placeholders)");
            } else {
                $sql = sprintf($sql, "a.`s_type_id` = ?");
            }

            // setup the parameters
            $params = is_array($which)
                ? array_merge([$user], $which)
                : [$user, $which];

            // setup the recordset
            $rs = $this->query($sql)->bind($params)->fetch();

            // return the records
            return $this->filterRecords($rs, $which);
        }

        /**
         * Pull series episodes for a user (all providers)
         * 
         * @param string $user The encrypted user ID we need to pull a playlist for
         * @return array|bool Returns matching episodes or false if none found
         */
        private function getUserEpisodePlaylist(string $user): array|bool
        {

            // setup the user
            $user = KPTV::decryptFromUrl($user);

            // setup the query to run
            $sql = 'SELECT
                    "0" As TvgChNo, 
                    CONCAT(b.`s_name`, " - S", LPAD(a.`se_season`, 2, "0"), "E", LPAD(a.`se_episode_num`, 2, "0"),
                        CASE WHEN a.`se_title` <> "" THEN CONCAT(" - ", a.`se_title`) ELSE "" END) As TvgName, 
                    a.`se_stream_uri` As Stream, 
                    b.`s_name` As TvgID, 
                    CONCAT(b.`s_name`, " - Season ", LPAD(a.`se_season`, 2, "0")) As TvgGroup,
                    COALESCE(nullif(a.`se_cover`,""), nullif(b.`s_tvg_logo`,""), "https://cdn.kevp.us/tv/kptv-icon.svg") As TvgLogo, 
                    a.`p_id`,
                    c.`sp_priority` As TvgType,
                    b.`s_type_id` AS StreamType
                    FROM `kptv_stream_episodes` a
                    INNER JOIN `kptv_streams` b ON b.`id` = a.`s_id`
                    LEFT OUTER JOIN `kptv_stream_providers` c ON c.`id` = a.`p_id`
                    WHERE a.`u_id` = ? AND ( ( b.`s_active` = 1 AND b.`s_other` = 0 ) AND b.`s_type_id` = 10 )
                    GROUP BY a.`se_stream_uri`
                    ORDER BY TvgType, b.`s_name`, a.`se_season`, a.`se_episode_num` ASC;';

            // return the recordset
            return $this->query($sql)->bind([$user])->fetch();
        }

        /**
         * Pull series episodes for a specific provider
         * 
         * @param string $user The encrypted user ID we need to pull a playlist for
         * @param int $provider The provider ID we need to pull a playlist for
         * @return array|bool Returns matching episodes or false if none found
         */
        private function getProviderEpisodePlaylist(string $user, int $provider): array|bool
        {

            // setup the provider and user
            $user = $this->findExportUserId($user);
            if ($user === null) return false;

            // setup the query to run
            $sql = 'SELECT
                    "0" As TvgChNo, 
                    CONCAT(b.`s_name`, " - S", LPAD(a.`se_season`, 2, "0"), "E", LPAD(a.`se_episode_num`, 2, "0"),
                        CASE WHEN a.`se_title` <> "" THEN CONCAT(" - ", a.`se_title`) ELSE "" END) As TvgName, 
                    a.`se_stream_uri` As Stream, 
                    b.`s_name` As TvgID, 
                    CONCAT(b.`s_name`, " - Season ", LPAD(a.`se_season`, 2, "0")) As TvgGroup,
                    COALESCE(nullif(a.`se_cover`,""), nullif(b.`s_tvg_logo`,""), "https://cdn.kevp.us/tv/kptv-icon.svg") As TvgLogo, 
                    a.`p_id`,
                    c.`sp_priority` As TvgType,
                    b.`s_type_id` AS StreamType
                    FROM `kptv_stream_episodes` a
                    INNER JOIN `kptv_streams` b ON b.`id` = a.`s_id`
                    LEFT OUTER JOIN `kptv_stream_providers` c ON c.`id` = a.`p_id`
                    WHERE ( a.`p_id` = ? AND a.`u_id` = ? ) AND ( ( b.`s_active` = 1 AND b.`s_other` = 0 ) AND b.`s_type_id` = 10 )
                    GROUP BY a.`se_stream_uri`
                    ORDER BY TvgType, b.`s_name`, a.`se_season`, a.`se_episode_num` ASC;';

            // return the recordset
            return $this->query($sql)->bind([$provider, $user])->fetch();
        }

        /**
         * Generate and output M3U playlist (using original working logic)
         * 
         * @param array|bool $records Stream data from database
         * @param string $which Stream type name
         * @return void Outputs M3U content directly
         */
        private function outputM3UPlaylist($records, string $which, ?string $user = null): void
        {

            // make sure there's records
            if ($records) {

                // hold the user
                $user = KPTV::decryptFromUrl($user);

                // set the mimetype and filename to download
                header('Content-Type: application/mpegurl');
                header('Content-Disposition: attachment; filename="' . $which . '.m3u8"');

                // set the expires and caching headers
                header('Expires: ' . gmdate("D, d M Y H:i:s", time() + \KPT\DateTime::DAY_IN_SECONDS) . " GMT", true);
                header('Cache-Control: public, max-age=' . \KPT\DateTime::DAY_IN_SECONDS, true);
                header_remove('set-cookie');

                // start the M3U no matter what
                echo "#EXTM3U" . PHP_EOL;

                // loop over the records
                foreach ($records as $rec) {

                    // start creating the EXTINF line
                    $extinf = sprintf('#EXTINF:-1 tvg-name="%s" tvg-chno="%s" tvg-type="%s"', $rec->TvgName, $rec->TvgChNo, $rec->TvgType);

                    // get a group based on the stream type (live, series, vod)
                    // but only set it if there is nothing in TvgGroup
                    $group = match ($rec->StreamType) {
                        0 => 'Live Channels',
                        5 => '24/7 Channels',
                        4 => 'VOD;Video on Demand',
                        10 => 'Series',
                        default => 'other'
                    };
                    $group = ($rec->TvgGroup) ?? $group;

                    // write the group for the m3u
                    $extinf .= sprintf(' tvg-group="%s"', $group);
                    $extinf .= sprintf(' group-title="%s"', $group);

                    // if there's a tvg-id
                    if (! empty($rec->TvgID)) {
                        $extinf .= sprintf(' tvg-id="%s"', $rec->TvgID);
                    }

                    // setup the stream logo
                    $the_logo = null;
                    if ($this->logo && 0 === $rec->StreamType) {
                        $the_logo = \KPTV::getLogoFromName($rec->TvgName);
                    }
                    $stream_logo = ($the_logo) ?: $rec->TvgLogo ?? 'https://cdn.kevp.us/tv/kptv-logo.png';

                    // add the logo
                    $extinf .= sprintf(' tvg-logo="%s"', $stream_logo);

                    // finish up the extinf line and write it out
                    $extinf .= sprintf(', %s', $rec->TvgName);
                    echo $extinf . PHP_EOL;

                    // write out the stream url line
                    echo $rec->Stream . PHP_EOL;
                }

                // exit the writeout
                exit;
            }
        }

        /**
         * Output error response for playlist requests
         * 
         * @param string $message Error message
         * @return void Outputs error response
         */
        private function outputErrorResponse(string $message): void
        {

            // Set error headers
            http_response_code(500);
            header('Content-Type: application/mpegurl');

            // Output minimal M3U with error
            echo "#EXTM3U" . PHP_EOL;
            echo "# Error: {$message}" . PHP_EOL;
        }


        /**
         * Secondary filter for the retrieved recordset
         * 
         * @param array|bool $records The records returned from the database
         * @param int|array $which Which streams were pulled
         * @return array|bool Returns the filtered records or the original value
         */
        private function filterRecords(array|bool $records, int|array $which): array|bool
        {

            // nothing to filter
            if (! $records || is_array($which)) return $records;

            // the group we need to check against
            $needle = '24/7 Channels';

            // series: everything except the 24/7 groups
            if ($which === 5) {
                $records = array_filter($records, fn($rec) => stripos($rec->TvgGroup ?? '', $needle) === false);

                // live: the 24/7 groups plus all live streams
            } elseif ($which === 0) {
                $records = array_filter($records, fn($rec) => stripos($rec->TvgGroup ?? '', $needle) !== false || (int) $rec->StreamType === 0);
            }

            // return the re-indexed records
            return array_values($records);
        }
    }
}

