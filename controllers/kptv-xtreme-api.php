<?php

/**
 * KPTV XtreamCodes API Emulation
 * 
 * Full Xtream Codes API compatibility for IPTV apps
 * 
 * @since 8.4
 * @package KP Library
 * @author Kevin Pirnie <me@kpirnie.com>
 */

defined('KPTV_PATH') || die('Direct Access is not allowed!');

if (! class_exists('KPTV_Xtream_API')) {

    class KPTV_Xtream_API extends \KPT\Database
    {

        private const TYPE_LIVE = 0;
        private const TYPE_VOD = 4;
        private const TYPE_247 = 5;
        private const TYPE_SERIES = 10;
        private const TYPE_LIVE_ALL = [self::TYPE_LIVE, self::TYPE_247];

        private ?int $userId = null;
        private ?int $providerId = null;
        private ?object $userRecord = null;

        private bool $logo = false;

        public function __construct()
        {
            parent::__construct(KPTV::get_setting('database'));
            $this->logo = \KPT\Sanitize::input(INPUT_GET, 'logo', FILTER_VALIDATE_BOOLEAN) ?? false;
        }

        /**
         * Main request handler for Xtream Codes API
         */
        public function handleRequest(): void
        {

            // hold the action to take
            $action = \KPT\Sanitize::string($_GET['action'] ?? $_POST['action'] ?? '', false, false);

            // 
            try {
                // Authenticate user first
                if (! $this->authenticateUser()) {
                    $this->sendError('Authentication failed', 401);
                    return;
                }

                // If no action, return user/server info (standard XC behavior)
                if (empty($action)) {
                    $this->getUserInfo();
                    return;
                }

                // match the action
                match ($action) {
                    // Live streams
                    'get_live_categories' => $this->getLiveCategories(),
                    'get_live_streams' => $this->getLiveStreams(),

                    // VOD
                    'get_vod_categories' => $this->getVodCategories(),
                    'get_vod_streams' => $this->getVodStreams(),
                    'get_vod_info' => $this->getVodInfo(),

                    // Series
                    'get_series_categories' => $this->getSeriesCategories(),
                    'get_series' => $this->getSeries(),
                    'get_series_info' => $this->getSeriesInfo(),

                    // EPG
                    'get_short_epg', 'get_simple_data_table' => $this->getShortEpg(),

                    // Panel API
                    'get_panel' => $this->getUserInfo(),

                    default => $this->sendError('Unknown action', 400),
                };
            } catch (\Throwable $e) {
                \KPT\Logger::error("XtreamAPI error", [
                    'action' => $action,
                    'error' => $e->getMessage()
                ]);

                $this->sendError("API error occurred", 500);
            }
        }

        /**
         * Authenticate user from username/password or user parameter
         */
        private function authenticateUser(?string $routeUsername = null, ?string $routePassword = null): bool
        {
            $username = $routeUsername ?? $_GET['username'] ?? $_POST['username'] ?? '';
            $password = $routePassword ?? $_GET['password'] ?? $_POST['password'] ?? '';
            $userParam = $routePassword === null ? ($_GET['user'] ?? $_POST['user'] ?? '') : '';
            $providerParam = $routeUsername === null ? ($_GET['provider'] ?? $_POST['provider'] ?? null) : null;
            $token = $userParam !== '' ? $userParam : $password;

            if (!is_string($token) || !preg_match('/\A[A-Za-z0-9_=-]{1,64}\z/', $token)) {
                return false;
            }

            if ($userParam === '' && $providerParam === null && is_string($username) && $username !== '0' && ctype_digit($username)) {
                $providerParam = $username;
            }

            if ($providerParam !== null) {
                $providerId = filter_var($providerParam, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if ($providerId === false) {
                    return false;
                }
                $this->providerId = $providerId;
            }

            $result = $this->query('CALL FindActiveUserByExportToken(?)')
                ->bind([$token])
                ->single()
                ->fetch();

            if (!$result) {
                return false;
            }

            $this->userId = (int)$result->id;
            if ($this->providerId > 0) {
                $provider = $this->query('CALL GetOwnedProviderId(?, ?)')
                    ->bind([$this->providerId, $this->userId])
                    ->single()
                    ->fetch();

                if (!$provider) {
                    return false;
                }
            }

            return $this->validateUserId();
        }

        /**
         * Validate that the user ID exists and is active
         */
        private function validateUserId(): bool
        {
            if (!$this->userId) {
                return false;
            }

            // get the users record
            $user = $this->query('CALL GetActiveXtreamUser(?)')
                ->bind([$this->userId])
                ->single()
                ->fetch();

            if ($user) {
                $this->userRecord = $user;
                return true;
            }

            return false;
        }

        /**
         * Get user/server info (called when no action specified)
         */
        private function getUserInfo(): void
        {

            $serverInfo = [
                'url' => rtrim(KPTV_URI, '/'),
                'port' => '443',
                'https_port' => '443',
                'server_protocol' => 'https',
                'rtmp_port' => '1935',
                'timezone' => 'America/New_York',
                'timestamp_now' => time(),
                'time_now' => date('Y-m-d H:i:s'),
            ];

            $userInfo = [
                'username' => $_GET['username'] ?? $_POST['username'] ?? '',
                'password' => $_GET['password'] ?? $_POST['password'] ?? '',
                'message' => 'Welcome to KPTV Stream Manager',
                'auth' => 1,
                'status' => 'Active',
                'exp_date' => strtotime('+1 year'),
                'is_trial' => '0',
                'active_cons' => '0',
                'created_at' => strtotime($this->userRecord->u_created ?? 'now'),
                'max_connections' => '1',
                'allowed_output_formats' => ['m3u8', 'ts', 'rtmp'],
            ];

            $this->sendSuccess([
                'user_info' => $userInfo,
                'server_info' => $serverInfo,
            ]);
        }

        /**
         * Get live stream categories
         */
        private function getLiveCategories(): void
        {
            $categories = $this->getCategories(self::TYPE_LIVE_ALL);
            $this->sendSuccess($categories);
        }

        /**
         * Get VOD categories
         */
        private function getVodCategories(): void
        {
            $categories = $this->getCategories(self::TYPE_VOD);
            $this->sendSuccess($categories);
        }

        /**
         * Get series categories
         */
        private function getSeriesCategories(): void
        {
            $categories = $this->getCategories(self::TYPE_SERIES);
            $this->sendSuccess($categories);
        }

        /**
         * Get categories for a stream type
         */
        private function getCategories(int|array $streamType): array
        {

            $types = is_array($streamType) ? $streamType : [$streamType];
            $results = $this->query('CALL ListXtreamCategories(?, ?, ?)')
                ->bind([$this->userId, $this->providerId, json_encode(array_values($types), JSON_THROW_ON_ERROR)])
                ->many()
                ->fetch();

            if (!$results) {
                return [];
            }

            $categories = [];
            $id = 1;

            foreach ($results as $row) {
                $catName = !empty($row->category_name) ? $row->category_name : 'Uncategorized';
                $categories[] = [
                    'category_id' => (string)$id,
                    'category_name' => $catName,
                    'parent_id' => 0,
                ];
                $id++;
            }

            return $categories;
        }

        /**
         * Get live streams
         */
        private function getLiveStreams(): void
        {

            $categoryId = \KPT\Cast::intOrNull($_GET['category_id'] ?? $_POST['category_id'] ?? null);


            $category = null;
            if ($categoryId !== null && $categoryId !== 0) {
                $categories = $this->getCategories(self::TYPE_LIVE_ALL);
                if (!isset($categories[$categoryId - 1])) {
                    $this->sendSuccess([]);
                    return;
                }
                $category = $categories[$categoryId - 1]['category_name'];
            }

            $results = $this->query('CALL ListXtreamLiveStreams(?, ?, ?)')
                ->bind([$this->userId, $this->providerId, $category])
                ->many()
                ->fetch();

            if (!$results) {
                $this->sendSuccess([]);
                return;
            }

            $streams = [];
            $catMap = $this->buildCategoryMap(self::TYPE_LIVE_ALL);

            foreach ($results as $row) {
                // setup the stream logo
                $the_logo = null;
                if ($this->logo) {
                    $the_logo = \KPTV::getLogoFromName($row->name);
                }
                $stream_logo = ($the_logo) ?: $row->stream_icon ?? 'https://cdn.kevp.us/tv/kptv-logo.png';

                $catName = !empty($row->category_name) ? $row->category_name : 'Uncategorized';
                $streams[] = [
                    'num' => (int)$row->num,
                    'name' => $row->name,
                    'stream_type' => 'live',
                    'stream_id' => (int)$row->stream_id,
                    'stream_icon' => $stream_logo,
                    'epg_channel_id' => $row->epg_channel_id,
                    'added' => time(),
                    'category_id' => (string)($catMap[$catName] ?? 1),
                    'category_name' => $catName,
                    'tv_archive' => 1,
                    'direct_source' => $row->direct_source,
                    'tv_archive_duration' => 0,
                    'custom_sid' => $row->custom_sid ?? '',
                ];
            }

            $this->sendSuccess($streams);
        }

        /**
         * Get VOD streams
         */
        private function getVodStreams(): void
        {
            $categoryId = \KPT\Cast::intOrNull($_GET['category_id'] ?? $_POST['category_id'] ?? null);

            $category = null;
            if ($categoryId !== null && $categoryId !== 0) {
                $categories = $this->getCategories(self::TYPE_VOD);
                if (!isset($categories[$categoryId - 1])) {
                    $this->sendSuccess([]);
                    return;
                }
                $category = $categories[$categoryId - 1]['category_name'];
            }

            $results = $this->query('CALL ListXtreamVodStreams(?, ?, ?)')
                ->bind([$this->userId, $this->providerId, $category])
                ->many()
                ->fetch();

            if (!$results) {
                $this->sendSuccess([]);
                return;
            }

            $streams = [];
            $catMap = $this->buildCategoryMap(self::TYPE_VOD);

            foreach ($results as $row) {
                $catName = !empty($row->category_name) ? $row->category_name : 'Uncategorized';

                $extension = $row->container_extension;
                if (empty($extension)) {
                    $extension = pathinfo(parse_url($row->direct_source, PHP_URL_PATH), PATHINFO_EXTENSION);
                    if (empty($extension)) {
                        $extension = 'mp4';
                    }
                }

                $streams[] = [
                    'num' => (int)$row->num,
                    'name' => $row->name,
                    'stream_type' => 'movie',
                    'stream_id' => (int)$row->stream_id,
                    'stream_icon' => $row->stream_icon,
                    'added' => time(),
                    'category_id' => (string)($catMap[$catName] ?? 1),
                    'category_name' => $catName,
                    'container_extension' => $extension,
                    'direct_source' => $row->direct_source,
                ];
            }

            $this->sendSuccess($streams);
        }

        /**
         * Get VOD info for a specific stream
         */
        private function getVodInfo(): void
        {

            $vodId = \KPT\Cast::intOrNull($_GET['vod_id'] ?? $_POST['vod_id'] ?? null);
            if (!$vodId) {
                $this->sendError('vod_id required', 400);
                return;
            }

            $result = $this->query('CALL GetXtreamVodInfo(?, ?, ?)')
                ->bind([$this->userId, $this->providerId, $vodId])
                ->single()
                ->fetch();

            if (!$result) {
                $this->sendSuccess(['info' => []]);
                return;
            }

            $extension = $result->container_extension;
            if (empty($extension)) {
                $extension = pathinfo(parse_url($result->stream_url, PHP_URL_PATH), PATHINFO_EXTENSION);
                if (empty($extension)) {
                    $extension = 'mp4';
                }
            }

            $info = [
                'info' => [
                    'movie_image' => $result->stream_icon,
                    'name' => $result->name,
                    'stream_id' => (int)$result->stream_id,
                    'container_extension' => $extension,
                    'category_name' => $result->category_name ?? 'Uncategorized',
                ],
                'movie_data' => [
                    'stream_id' => (int)$result->stream_id,
                    'name' => $result->name,
                    'container_extension' => $extension,
                ],
            ];

            $this->sendSuccess($info);
        }

        /**
         * Get series list
         */
        private function getSeries(): void
        {

            $categoryId = \KPT\Cast::intOrNull($_GET['category_id'] ?? $_POST['category_id'] ?? null);

            $category = null;
            if ($categoryId !== null && $categoryId !== 0) {
                $categories = $this->getCategories(self::TYPE_SERIES);
                if (!isset($categories[$categoryId - 1])) {
                    $this->sendSuccess([]);
                    return;
                }
                $category = $categories[$categoryId - 1]['category_name'];
            }

            $results = $this->query('CALL ListXtreamSeries(?, ?, ?)')
                ->bind([$this->userId, $this->providerId, $category])
                ->many()
                ->fetch();

            if (!$results) {
                $this->sendSuccess([]);
                return;
            }

            $series = [];
            $catMap = $this->buildCategoryMap(self::TYPE_SERIES);

            $idx = 1;
            foreach ($results as $row) {
                $catName = !empty($row->category_name) ? $row->category_name : 'Uncategorized';
                $series[] = [
                    'num' => $idx,
                    'name' => $row->name,
                    'series_id' => (int)$row->series_id,
                    'cover' => $row->cover,
                    'plot' => '',
                    'cast' => '',
                    'director' => '',
                    'genre' => $catName,
                    'release_date' => '',
                    'last_modified' => $row->last_modified ?: date('Y-m-d H:i:s'),
                    'rating' => '',
                    'rating_5based' => 0,
                    'backdrop_path' => [],
                    'youtube_trailer' => '',
                    'episode_run_time' => '',
                    'category_id' => (string)($catMap[$catName] ?? 1),
                    'category_name' => $catName,
                    'direct_source' => $row->direct_source,
                ];
                ++$idx;
            }

            $this->sendSuccess($series);
        }

        /**
         * Get series info (episodes)
         */
        /**
         * Get series info (episodes)
         */
        private function getSeriesInfo(): void
        {

            $seriesId = \KPT\Cast::intOrNull($_GET['series_id'] ?? $_POST['series_id'] ?? null);

            if (!$seriesId) {
                $this->sendError('series_id required', 400);
                return;
            }

            $result = $this->query('CALL GetXtreamSeriesInfo(?, ?, ?)')
                ->bind([$this->userId, $this->providerId, $seriesId])
                ->single()
                ->fetch();

            if (!$result) {
                $this->sendSuccess(['seasons' => [], 'info' => [], 'episodes' => (object)[]]);
                return;
            }

            $eps = $this->query('CALL ListXtreamSeriesEpisodes(?, ?, ?)')
                ->bind([$this->userId, $result->p_id, $result->stream_id])
                ->many()
                ->fetch();

            $episodes = [];
            $seasons = [];

            foreach ($eps ?: [] as $ep) {
                $season = (int)$ep->se_season;

                $episodes[(string)$season][] = [
                    'id' => (string)$ep->id,
                    'episode_num' => (int)$ep->se_episode_num,
                    'title' => $ep->se_title,
                    'container_extension' => $ep->se_container_ext ?: 'mkv',
                    'info' => [
                        'tmdb_id' => $ep->se_tmdb_id ?? '',
                        'releasedate' => $ep->se_release_date ?? '',
                        'plot' => $ep->se_plot ?? '',
                        'duration_secs' => (int)$ep->se_duration_secs,
                        'duration' => $ep->se_duration ?? '',
                        'movie_image' => $ep->se_cover ?: $result->cover,
                        'cover_big' => $ep->se_cover_big ?: $result->cover,
                        'bitrate' => (int)$ep->se_bitrate,
                        'rating' => (float)$ep->se_rating,
                        'season' => $season,
                        'video' => json_decode((string)$ep->se_video, true) ?: [],
                        'audio' => json_decode((string)$ep->se_audio, true) ?: [],
                    ],
                    'custom_sid' => $ep->se_custom_sid ?? '',
                    'added' => (string)((int)$ep->se_added ?: time()),
                    'season' => $season,
                    'direct_source' => '',
                ];

                if (!isset($seasons[$season])) {
                    $seasons[$season] = [
                        'id' => $season,
                        'name' => 'Season ' . $season,
                        'season_number' => $season,
                        'episode_count' => 0,
                        'cover' => $result->cover,
                        'cover_big' => $result->cover,
                        'air_date' => '',
                        'overview' => '',
                    ];
                }

                $seasons[$season]['episode_count']++;
            }

            ksort($seasons);

            $catName = !empty($result->category_name) ? $result->category_name : 'Uncategorized';
            $catMap = $this->buildCategoryMap(self::TYPE_SERIES);

            $this->sendSuccess([
                'seasons' => array_values($seasons),
                'info' => [
                    'name' => $result->name,
                    'cover' => $result->cover,
                    'plot' => '',
                    'cast' => '',
                    'director' => '',
                    'genre' => $catName,
                    'release_date' => '',
                    'backdrop_path' => [],
                    'youtube_trailer' => '',
                    'episode_run_time' => '',
                    'category_id' => (string)($catMap[$catName] ?? 1),
                    'category_name' => $catName,
                ],
                'episodes' => (object)$episodes,
            ]);
        }


        /**
         * Get short EPG (empty placeholder)
         */
        private function getShortEpg(): void
        {
            // Return empty EPG data
            $this->sendSuccess([
                'epg_listings' => [],
            ]);
        }

        /**
         * Build category name to ID map
         */
        private function buildCategoryMap(int|array $streamType): array
        {
            $categories = $this->getCategories($streamType);
            $map = [];

            foreach ($categories as $cat) {
                $map[$cat['category_name']] = $cat['category_id'];
            }

            return $map;
        }

        /**
         * Send success response
         */
        private function sendSuccess($data): void
        {
            header('Content-Type: application/json');
            header('Cache-Control: no-cache, must-revalidate');
            header('Access-Control-Allow-Origin: *');
            http_response_code(200);
            $flags = JSON_UNESCAPED_SLASHES;
            if (defined('KPTV_DEBUG') && KPTV_DEBUG) {
                $flags |= JSON_PRETTY_PRINT;
            }
            echo json_encode($data, $flags);
            exit;
        }

        /**
         * Send error response
         */
        private function sendError(string $message, int $code = 400): void
        {
            header('Content-Type: application/json');
            header('Access-Control-Allow-Origin: *');
            http_response_code($code);
            echo json_encode([
                'user_info' => [
                    'auth' => 0,
                    'status' => 'Disabled',
                    'message' => $message,
                ],
            ], (defined('KPTV_DEBUG') && KPTV_DEBUG) ? JSON_PRETTY_PRINT : 0);
            exit;
        }

        /**
         * Handle stream playback redirect
         * Redirects to the actual stream URL
         */
        public function handleStreamRedirect(string $username, string $password, string $streamId): void
        {
            $this->redirectStream($username, $password, $streamId, self::TYPE_LIVE_ALL);
        }

        public function handleMovieRedirect(string $username, string $password, string $streamId): void
        {
            $this->redirectStream($username, $password, $streamId, [self::TYPE_VOD]);
        }

        private function redirectStream(string $username, string $password, string $streamId, array $types): void
        {

            // Strip extension from streamId (e.g., "2000597.ts" -> "2000597")
            $streamId = preg_replace('/\.[a-zA-Z0-9]+$/', '', $streamId);

            if (!ctype_digit($streamId) || strlen(ltrim($streamId, '0')) > 20) {
                http_response_code(404);
                die('Stream not found');
            }

            if (!$this->authenticateUser($username, $password)) {
                http_response_code(401);
                die('Unauthorized');
            }

            // Look up the stream
            $result = $this->query('CALL GetXtreamStreamUri(?, ?, ?, ?)')
                ->bind([ltrim($streamId, '0') ?: '0', $this->userId, $this->providerId, json_encode(array_values($types), JSON_THROW_ON_ERROR)])
                ->single()
                ->fetch();

            if (!$result || empty($result->s_stream_uri)) {
                http_response_code(404);
                die('Stream not found');
            }

            // Redirect to actual stream URL
            header('Location: ' . $result->s_stream_uri, true, 302);
            exit;
        }

        /**
         * Handle series episode playback redirect
         * Redirects to the actual episode URL
         */
        public function handleSeriesRedirect(string $username, string $password, string $streamId): void
        {

            // Strip extension from streamId (e.g., "2000597.mkv" -> "2000597")
            $episodeId = preg_replace('/\.[a-zA-Z0-9]+$/', '', $streamId);

            if (!ctype_digit($episodeId) || strlen(ltrim($episodeId, '0')) > 20) {
                http_response_code(404);
                die('Episode not found');
            }

            if (!$this->authenticateUser($username, $password)) {
                http_response_code(401);
                die('Unauthorized');
            }

            // Look up the episode
            $result = $this->query('CALL GetXtreamEpisodeUri(?, ?, ?, ?)')
                ->bind([ltrim($episodeId, '0') ?: '0', $this->userId, $this->providerId, self::TYPE_SERIES])
                ->single()
                ->fetch();

            if (!$result || empty($result->se_stream_uri)) {
                http_response_code(404);
                die('Episode not found');
            }

            // Redirect to actual episode URL
            header('Location: ' . $result->se_stream_uri, true, 302);
            exit;
        }

        /**
         * Handle XMLTV EPG request
         */
        public function handleXmltvRequest(): void
        {
            if (!$this->authenticateUser()) {
                http_response_code(401);
                die('Unauthorized');
            }

            header('Content-Type: text/xml; charset=utf-8');
            header('Cache-Control: no-cache');
            echo '<?xml version="1.0" encoding="utf-8"?>' . PHP_EOL;
            echo '<!DOCTYPE tv SYSTEM "xmltv.dtd">' . PHP_EOL;
            echo '<tv generator-info-name="KPTV Stream Manager" source-info-name="KPTV Stream Manager">';

            // loop streams and output basic channel entries so the app has something to map
            $results = $this->query('CALL ListXtreamXmltvChannels(?, ?)')
                ->bind([$this->userId, $this->providerId])
                ->many()
                ->fetch();

            if ($results) {
                foreach ($results as $row) {
                    echo sprintf(
                        '<channel id="%s"><display-name>%s</display-name><icon src="%s" /></channel>',
                        htmlspecialchars($row->s_tvg_id),
                        htmlspecialchars($row->s_name),
                        htmlspecialchars($row->s_tvg_logo ?? '')
                    ) . PHP_EOL;
                }
            }

            echo '</tv>' . PHP_EOL;
            exit;
        }
    }
}
