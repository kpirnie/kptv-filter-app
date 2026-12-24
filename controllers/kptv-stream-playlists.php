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

                $ownedProvider = $this->query('CALL GetOwnedProviderId(?, ?)')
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

            return $this->query('CALL ListPlaylistStreams(?, ?, ?)')
                ->bind([$user, $provider, json_encode((array)$which, JSON_THROW_ON_ERROR)])
                ->many()
                ->fetch();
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

            return $this->query('CALL ListPlaylistStreams(?, ?, ?)')
                ->bind([$user, null, json_encode((array)$which, JSON_THROW_ON_ERROR)])
                ->many()
                ->fetch();
        }

        /**
         * Pull series episodes for a user (all providers)
         * 
         * @param int $user The authenticated user ID
         * @return array|bool Returns matching episodes or false if none found
         */
        private function getUserEpisodePlaylist(int $user): array|bool
        {

            return $this->query('CALL ListPlaylistEpisodes(?, ?)')
                ->bind([$user, null])
                ->many()
                ->fetch();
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

            return $this->query('CALL ListPlaylistEpisodes(?, ?)')
                ->bind([$user, $provider])
                ->many()
                ->fetch();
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
            header('Referrer-Policy: no-referrer');
            header_remove('Expires');
            header_remove('Set-Cookie');

            echo "#EXTM3U" . PHP_EOL;

            $seen = [];
            foreach ($records ?: [] as $rec) {
                $stream = (string)$rec->Stream;
                if ($stream !== $this->playlistLine($stream) || !preg_match('~\A[a-z][a-z0-9+.-]*://[^\x00-\x20\x7f]+\z~i', $stream)) {
                    continue;
                }

                $type = (int)$rec->StreamType;
                $group = $rec->TvgGroup ?? match ($type) {
                    0 => 'Live Channels',
                    5 => '24/7 Channels',
                    4 => 'VOD;Video on Demand',
                    10 => 'Series',
                    default => 'other',
                };
                $entry = serialize([$type, $stream, $rec->TvgID, $rec->TvgName, $rec->TvgChNo, $group]);
                if (isset($seen[$entry])) {
                    continue;
                }
                $seen[$entry] = true;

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
                    $value = strtr($this->playlistLine((string)$value), ['\\' => '\\\\', '"' => "'"]);
                    $extinf .= sprintf(' %s="%s"', $name, $value);
                }

                echo $extinf . ', ' . $this->playlistLine((string)$rec->TvgName) . PHP_EOL;
                echo $stream . PHP_EOL;
            }

            exit;
        }

        private function playlistLine(string $value): string
        {
            return preg_replace('/[\x00-\x1f\x7f]|\xc2[\x80-\x9f]|\xe2\x80[\xa8\xa9]/', ' ', $value);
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
            header('Referrer-Policy: no-referrer');
            header_remove('Expires');

            // Output minimal M3U with error
            echo "#EXTM3U" . PHP_EOL;
            echo "# Error: {$message}" . PHP_EOL;
            exit;
        }


    }
}

