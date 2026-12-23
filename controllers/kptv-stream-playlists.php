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
        private const STREAM_TYPES = ['live' => 0, 'series' => 5, 'vod' => 4, 'all' => 50];

        private bool $logo = false;

        public function __construct()
        {
            parent::__construct(KPTV::get_setting('database'));
            $this->logo = \KPT\Sanitize::input(INPUT_GET, 'logo', FILTER_VALIDATE_BOOLEAN) ?? false;
        }

        /**
         * Handle user playlist route (user + which)
         * 
         * @param string $user Export token
         * @param string $which Which streams to pull
         * @return void Outputs M3U playlist directly
         */
        public function handleUserPlaylist(string $user, string $which): void
        {

            try {
                if ($which !== 'episodes' && !isset(self::STREAM_TYPES[$which])) {
                    $this->outputErrorResponse('Playlist not found', 404);
                    return;
                }

                $userId = $this->findExportUserId($user);
                if ($userId === null) {
                    $this->outputErrorResponse('Invalid export token', 401);
                    return;
                }

                $records = $which === 'episodes' ? $this->getUserEpisodePlaylist($userId) : $this->getUserPlaylist($userId, self::STREAM_TYPES[$which]);

                if ($which === 'all') {
                    $episodes = $this->getUserEpisodePlaylist($userId);
                    $records = [...($records ?: []), ...($episodes ?: [])];
                }

                $this->outputM3UPlaylist($records, $which);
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
         * @param string $user Export token
         * @param int $provider Provider ID
         * @param string $which Which streams to pull
         * @return void Outputs M3U playlist directly
         */
        public function handleProviderPlaylist(string $user, int $provider, string $which): void
        {

            try {
                if ($which !== 'episodes' && !isset(self::STREAM_TYPES[$which])) {
                    $this->outputErrorResponse('Playlist not found', 404);
                    return;
                }

                $userId = $this->findExportUserId($user);
                if ($userId === null) {
                    $this->outputErrorResponse('Invalid export token', 401);
                    return;
                }

                $ownedProvider = $this->query('SELECT id FROM kptv_stream_providers WHERE id = ? AND u_id = ?')
                    ->bind([$provider, $userId])
                    ->single()
                    ->fetch();

                if (!$ownedProvider) {
                    $this->outputErrorResponse('Provider not found', 404);
                    return;
                }

                $records = $which === 'episodes' ? $this->getProviderEpisodePlaylist($userId, $provider) : $this->getGetProviderPlaylist($userId, $provider, self::STREAM_TYPES[$which]);

                if ($which === 'all') {
                    $episodes = $this->getProviderEpisodePlaylist($userId, $provider);
                    $records = [...($records ?: []), ...($episodes ?: [])];
                }

                $this->outputM3UPlaylist($records, $which);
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
         * @param int $user The authenticated user ID
         * @param string $provider The encrypted provider ID we need to pull a playlist for
         * @param int $which Which streams are we actually pulling (0=live, 5=24/7, etc.)
         * @return array|bool Returns matching streams or false if none found
         */
        private function getGetProviderPlaylist(int $user, int $provider, int $which): array|bool
        {

            // if we need to get all
            if ($which === 50) {
                $which = [0, 4, 5];
            }

            // if we're getting series or live
            if ($which === 0) {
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
                    LEFT OUTER JOIN `kptv_stream_providers` b ON b.`id` = a.`p_id` AND b.`u_id` = a.`u_id`
                    WHERE ( a.`p_id` = ? AND `a`.`u_id` = ? ) AND ( ( a.`s_active` = 1 AND a.s_other = 0 ) AND %s )
                    ORDER BY TvgType, a.`s_name` ASC, a.`id` ASC;';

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
            return $rs;
        }

        /**
         * Pull streams for a user (all providers)
         * 
         * @param int $user The authenticated user ID
         * @param int $which Which streams are we actually pulling (0=live, 5=24/7, etc.)
         * @return array|bool Returns matching streams or false if none found
         */
        private function getUserPlaylist(int $user, int $which): array|bool
        {

            // if we need to get all
            if ($which === 50) {
                $which = [0, 4, 5];
            }

            // if we're getting series or live
            if ($which === 0) {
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
                    LEFT OUTER JOIN `kptv_stream_providers` b ON b.`id` = a.`p_id` AND b.`u_id` = a.`u_id`
                    WHERE a.`u_id` = ? AND ( ( a.`s_active` = 1 AND a.s_other = 0 ) AND %s )
                    ORDER BY TvgType, a.`s_name` ASC, a.`id` ASC;';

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
            return $rs;
        }

        /**
         * Pull series episodes for a user (all providers)
         * 
         * @param int $user The authenticated user ID
         * @return array|bool Returns matching episodes or false if none found
         */
        private function getUserEpisodePlaylist(int $user): array|bool
        {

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
                    INNER JOIN `kptv_streams` b ON b.`id` = a.`s_id` AND b.`u_id` = a.`u_id` AND b.`p_id` = a.`p_id`
                    LEFT OUTER JOIN `kptv_stream_providers` c ON c.`id` = a.`p_id` AND c.`u_id` = a.`u_id`
                    WHERE a.`u_id` = ? AND ( ( b.`s_active` = 1 AND b.`s_other` = 0 ) AND b.`s_type_id` = 10 )
                    ORDER BY TvgType, b.`s_name`, a.`se_season`, a.`se_episode_num` ASC, a.`id` ASC;';

            // return the recordset
            return $this->query($sql)->bind([$user])->fetch();
        }

        /**
         * Pull series episodes for a specific provider
         * 
         * @param int $user The authenticated user ID
         * @param int $provider The provider ID we need to pull a playlist for
         * @return array|bool Returns matching episodes or false if none found
         */
        private function getProviderEpisodePlaylist(int $user, int $provider): array|bool
        {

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
                    INNER JOIN `kptv_streams` b ON b.`id` = a.`s_id` AND b.`u_id` = a.`u_id` AND b.`p_id` = a.`p_id`
                    LEFT OUTER JOIN `kptv_stream_providers` c ON c.`id` = a.`p_id` AND c.`u_id` = a.`u_id`
                    WHERE ( a.`p_id` = ? AND a.`u_id` = ? ) AND ( ( b.`s_active` = 1 AND b.`s_other` = 0 ) AND b.`s_type_id` = 10 )
                    ORDER BY TvgType, b.`s_name`, a.`se_season`, a.`se_episode_num` ASC, a.`id` ASC;';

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
        private function outputM3UPlaylist(array|bool $records, string $which): void
        {
            header('Content-Type: application/mpegurl');
            header('Content-Disposition: attachment; filename="' . $which . '.m3u8"');
            header('Cache-Control: private, no-store');
            header_remove('Expires');
            header_remove('Set-Cookie');

            echo "#EXTM3U" . PHP_EOL;

            $seen = [];
            foreach ($records ?: [] as $rec) {
                $stream = (string)$rec->Stream;
                if (isset($seen[$stream]) || !preg_match('~\A[a-z][a-z0-9+.-]*://[^\x00-\x20\x7f]+\z~i', $stream)) {
                    continue;
                }

                $seen[$stream] = true;

                $type = (int)$rec->StreamType;
                $group = $rec->TvgGroup ?? match ($type) {
                    0 => 'Live Channels',
                    5 => '24/7 Channels',
                    4 => 'VOD;Video on Demand',
                    10 => 'Series',
                    default => 'other',
                };
                $logo = $this->logo && $type === 0 ? \KPTV::getLogoFromName($rec->TvgName) : null;
                $attributes = [
                    'tvg-name' => $rec->TvgName,
                    'tvg-chno' => $rec->TvgChNo,
                    'tvg-type' => $rec->TvgType,
                    'tvg-group' => $group,
                    'group-title' => $group,
                ];

                if (!empty($rec->TvgID)) {
                    $attributes['tvg-id'] = $rec->TvgID;
                }
                $attributes['tvg-logo'] = $logo ?: ($rec->TvgLogo ?? 'https://cdn.kevp.us/tv/kptv-logo.png');

                $extinf = '#EXTINF:-1';
                foreach ($attributes as $name => $value) {
                    $value = str_replace('"', "'", $this->playlistLine((string)$value));
                    $extinf .= sprintf(' %s="%s"', $name, $value);
                }

                echo $extinf . ', ' . $this->playlistLine((string)$rec->TvgName) . PHP_EOL;
                echo $stream . PHP_EOL;
            }

            exit;
        }

        private function playlistLine(string $value): string
        {
            return preg_replace('/[\x00-\x1f\x7f]/', ' ', $value);
        }

        /**
         * Output error response for playlist requests
         * 
         * @param string $message Error message
         * @return void Outputs error response
         */
        private function outputErrorResponse(string $message, int $status = 500): void
        {

            // Set error headers
            http_response_code($status);
            header('Content-Type: application/mpegurl');
            header('Cache-Control: private, no-store');
            header_remove('Expires');

            // Output minimal M3U with error
            echo "#EXTM3U" . PHP_EOL;
            echo "# Error: {$message}" . PHP_EOL;
            exit;
        }


    }
}

