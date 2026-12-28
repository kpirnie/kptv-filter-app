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
                    'get_short_epg', 'get_simple_data_table' => $this->getShortEpg($action === 'get_simple_data_table'),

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
            header('Cache-Control: private, no-store');
            header('Referrer-Policy: no-referrer');

            $username = $routeUsername ?? $_GET['username'] ?? $_POST['username'] ?? '';
            $password = $routePassword ?? $_GET['password'] ?? $_POST['password'] ?? '';
            $userParam = $routePassword === null ? ($_GET['user'] ?? $_POST['user'] ?? '') : '';
            $providerParam = $routeUsername === null ? ($_GET['provider'] ?? $_POST['provider'] ?? null) : null;
            $token = $userParam !== '' ? $userParam : $password;

            if (!is_string($token) || !preg_match('/\A[A-Za-z0-9_=-]{1,64}\z/', $token)) {
                return false;
            }

            if (!is_string($username) || ($username !== '' && !ctype_digit($username))) {
                return false;
            }

            $usernameId = $username === '' ? null : filter_var($username, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            $providerId = $providerParam === null ? $usernameId : filter_var($providerParam, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($providerId === false || $usernameId === false
                || ($usernameId !== null && $providerId !== $usernameId)) {
                return false;
            }
            $this->providerId = $providerId ?: null;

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

            $origin = parse_url(KPTV_URI);
            $protocol = $origin['scheme'] ?? 'https';
            $port = (string)($origin['port'] ?? ($protocol === 'https' ? 443 : 80));
            $now = time();
            $serverInfo = [
                'url' => rtrim(KPTV_URI, '/'),
                'port' => $port,
                'https_port' => $protocol === 'https' ? $port : null,
                'server_protocol' => $protocol,
                'timezone' => date_default_timezone_get(),
                'timestamp_now' => $now,
                'time_now' => date('Y-m-d H:i:s', $now),
            ];

            $userInfo = [
                'username' => $_GET['username'] ?? $_POST['username'] ?? '',
                'password' => $_GET['password'] ?? $_POST['password'] ?? '',
                'message' => 'Welcome to KPTV Stream Manager',
                'auth' => 1,
                'status' => 'Active',
                'exp_date' => null,
                'is_trial' => '0',
                'created_at' => strtotime($this->userRecord->u_created ?? '') ?: 0,
                'allowed_output_formats' => ['m3u8', 'ts'],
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
        private function getCategories(int|array $streamType, bool $includeKeys = false): array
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
            foreach ($results as $id => $row) {
                $category = [
                    'category_id' => (string)($id + 1),
                    'category_name' => $this->categoryName($row->category_name),
                    'parent_id' => 0,
                ];
                if ($includeKeys) {
                    $category['category_key'] = $row->category_key;
                }
                $categories[] = $category;
            }

            return $categories;
        }

        /**
         * Get live streams
         */
        private function getLiveStreams(): void
        {

            $categories = $this->getCategories(self::TYPE_LIVE_ALL, true);
            $categoryFilter = $this->getCategoryFilter($categories);
            if ($categoryFilter === false) {
                $this->sendSuccess([]);
                return;
            }

            $results = $this->query('CALL ListXtreamLiveStreams(?, ?, ?)')
                ->bind([$this->userId, $this->providerId, $categoryFilter])
                ->many()
                ->fetch();

            if (!$results) {
                $this->sendSuccess([]);
                return;
            }

            $streams = [];
            $catMap = array_column($categories, null, 'category_key');

            foreach ($results as $row) {
                // setup the stream logo
                $the_logo = null;
                if ($this->logo) {
                    $the_logo = \KPTV::getLogoFromName($row->name);
                }
                $stream_logo = ($the_logo) ?: $row->stream_icon ?? 'https://cdn.kevp.us/tv/kptv-logo.png';

                $category = $catMap[$row->category_key] ?? null;
                $catName = $category['category_name'] ?? $this->categoryName($row->category_name);
                $streams[] = [
                    'num' => (int)$row->num,
                    'name' => $row->name,
                    'stream_type' => 'live',
                    'stream_id' => (int)$row->stream_id,
                    'stream_icon' => $stream_logo,
                    'epg_channel_id' => $row->epg_channel_id,
                    'added' => (string)($row->added ?? 0),
                    'category_id' => $category['category_id'] ?? '0',
                    'category_name' => $catName,
                    'tv_archive' => 0,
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
            $categories = $this->getCategories(self::TYPE_VOD, true);
            $categoryFilter = $this->getCategoryFilter($categories);
            if ($categoryFilter === false) {
                $this->sendSuccess([]);
                return;
            }

            $results = $this->query('CALL ListXtreamVodStreams(?, ?, ?)')
                ->bind([$this->userId, $this->providerId, $categoryFilter])
                ->many()
                ->fetch();

            if (!$results) {
                $this->sendSuccess([]);
                return;
            }

            $streams = [];
            $catMap = array_column($categories, null, 'category_key');

            foreach ($results as $row) {
                $category = $catMap[$row->category_key] ?? null;
                $catName = $category['category_name'] ?? $this->categoryName($row->category_name);

                $extension = $row->container_extension;
                if (empty($extension)) {
                    $extension = pathinfo(parse_url($row->direct_source, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION);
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
                    'added' => (string)($row->added ?? 0),
                    'category_id' => $category['category_id'] ?? '0',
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
                $extension = pathinfo(parse_url($result->stream_url, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION);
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
                    'category_name' => $this->categoryName($result->category_name),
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

            $categories = $this->getCategories(self::TYPE_SERIES, true);
            $categoryFilter = $this->getCategoryFilter($categories);
            if ($categoryFilter === false) {
                $this->sendSuccess([]);
                return;
            }

            $results = $this->query('CALL ListXtreamSeries(?, ?, ?)')
                ->bind([$this->userId, $this->providerId, $categoryFilter])
                ->many()
                ->fetch();

            if (!$results) {
                $this->sendSuccess([]);
                return;
            }

            $series = [];
            $catMap = array_column($categories, null, 'category_key');

            $idx = 1;
            foreach ($results as $row) {
                $category = $catMap[$row->category_key] ?? null;
                $catName = $category['category_name'] ?? $this->categoryName($row->category_name);
                $lastModified = (string)($row->last_modified ?? '');
                if (!$lastModified || \Kptv\IptvSync\EpisodeSync::lastLocalRefresh($lastModified) !== null) {
                    $lastModified = (string)($row->added ?? 0);
                }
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
                    'last_modified' => $lastModified,
                    'rating' => '',
                    'rating_5based' => 0,
                    'backdrop_path' => [],
                    'youtube_trailer' => '',
                    'episode_run_time' => '',
                    'category_id' => $category['category_id'] ?? '0',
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
                    'added' => (string)(int)$ep->se_added,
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

            $catMap = array_column($this->getCategories(self::TYPE_SERIES, true), null, 'category_key');
            $category = $catMap[$result->category_key] ?? null;
            $catName = $category['category_name'] ?? $this->categoryName($result->category_name);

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
                    'category_id' => $category['category_id'] ?? '0',
                    'category_name' => $catName,
                ],
                'episodes' => (object)$episodes,
            ]);
        }


        /**
         * Return XMLTV listings for a single owned live channel.
         */
        private function getShortEpg(bool $includePast): void
        {
            $streamId = filter_var($_GET['stream_id'] ?? $_POST['stream_id'] ?? null, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);
            $defaultLimit = $includePast ? 50 : 4;
            $limit = filter_var($_GET['limit'] ?? $_POST['limit'] ?? $defaultLimit, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => 100, 'default' => $defaultLimit],
            ]);

            $listings = [];
            $reader = $streamId === false ? null : $this->openEpg();
            if ($reader === null) {
                $this->sendSuccess(['epg_listings' => $listings]);
                return;
            }

            try {
                $stream = $this->query('CALL GetXtreamEpgChannel(?, ?, ?)')
                    ->bind([$this->userId, $this->providerId, $streamId])
                    ->single()
                    ->fetch();

                if ($stream) {
                    $now = time();
                    $channel = $this->epgChannelKey($stream->s_tvg_id);
                    foreach ($this->epgProgrammes($reader, [$channel => $stream->s_tvg_id]) as $programme) {
                        $start = $this->epgTime($programme->getAttribute('start'));
                        $stop = $this->epgTime($programme->getAttribute('stop'));
                        if ($start === null || ($stop !== null && $stop <= $start)) {
                            continue;
                        }

                        $end = $stop ?? $start;
                        if (!$includePast && ($stop === null ? $start < $now : $end <= $now)) {
                            continue;
                        }

                        // Keep current, recent, and upcoming entries when the full guide exceeds the limit.
                        $priority = $includePast ? max(0, $start - $now, $now - $end) : $start;
                        $rank = [$priority, $start];
                        if (count($listings) === $limit && $rank >= $listings[array_key_last($listings)]['rank']) {
                            continue;
                        }

                        $title = '';
                        $desc = '';
                        if (!$programme->isEmptyElement) {
                            while ($programme->read() && $programme->depth > 1) {
                                if ($programme->depth !== 2 || $programme->nodeType !== XMLReader::ELEMENT) {
                                    continue;
                                }
                                if ($title === '' && $programme->localName === 'title') {
                                    $title = $programme->readString();
                                } elseif ($desc === '' && $programme->localName === 'desc') {
                                    $desc = $programme->readString();
                                }
                            }
                        }

                        $listings[] = [
                            'rank' => $rank,
                            'programme' => [
                                'id' => $streamId . ':' . $start,
                                'channel_id' => $stream->s_tvg_id,
                                'title' => base64_encode($title),
                                'description' => base64_encode($desc),
                                'start' => date('Y-m-d H:i:s', $start),
                                'end' => $stop === null ? '' : date('Y-m-d H:i:s', $stop),
                                'start_timestamp' => $start,
                                'stop_timestamp' => $stop,
                            ],
                        ];
                        usort($listings, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);
                        if (count($listings) > $limit) {
                            array_pop($listings);
                        }
                    }
                }
            } finally {
                $reader->close();
            }

            $programmes = array_column($listings, 'programme');
            usort($programmes, static fn (array $a, array $b): int => $a['start_timestamp'] <=> $b['start_timestamp']);
            $this->sendSuccess(['epg_listings' => $programmes]);
        }

        private function openEpg(): ?XMLReader
        {
            if (!class_exists(XMLReader::class)) {
                return null;
            }

            $configured = KPTV::get_setting('epg_path');
            $path = is_string($configured) && $configured !== ''
                ? $configured
                : dirname(KPTV_PATH) . '/epg.xml';
            $file = str_starts_with($path, '/') ? realpath($path) : false;
            if ($file === false || !is_file($file) || !is_readable($file)) {
                return null;
            }

            $reader = new XMLReader();
            return $reader->open($file, null, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) ? $reader : null;
        }

        private function epgChannelKey(string $id): string
        {
            return mb_strtolower(trim($id), 'UTF-8');
        }

        private function epgProgrammes(XMLReader $reader, array $channels): Generator
        {
            $root = false;
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    return;
                }
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                if ($reader->depth === 0) {
                    if ($root || $reader->name !== 'tv') {
                        return;
                    }
                    $root = true;
                    continue;
                }
                if ($root && $reader->depth === 1 && $reader->name === 'programme') {
                    $channel = $this->epgChannelKey($reader->getAttribute('channel') ?? '');
                    if (isset($channels[$channel])) {
                        yield $reader;
                    }
                }
            }
        }

        private function epgTime(?string $value): ?int
        {
            if ($value === null || !preg_match('/\A(\d{14})(?:\s+([+-]\d{4}))?\z/', trim($value), $parts)) {
                return null;
            }
            $date = DateTimeImmutable::createFromFormat('!YmdHis O', $parts[1] . ' ' . ($parts[2] ?? '+0000'));
            return $date === false || DateTimeImmutable::getLastErrors() !== false ? null : $date->getTimestamp();
        }

        /**
         * Normalize empty category names for listings and filters.
         */
        private function categoryName(?string $name): string
        {
            return $name === null || $name === '' ? 'Uncategorized' : $name;
        }

        /**
         * Resolve the requested category without broadening an invalid filter.
         */
        private function getCategoryFilter(array $categories): string|false|null
        {
            $value = $_GET['category_id'] ?? $_POST['category_id'] ?? null;
            if ($value === null) {
                return null;
            }

            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($id === false || $id === 0) {
                return $id === 0 ? null : false;
            }

            return $categories[$id - 1]['category_name'] ?? false;
        }

        /**
         * Send success response
         */
        private function sendSuccess($data): void
        {
            header('Content-Type: application/json');
            header('Cache-Control: private, no-store');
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

            $this->sendPlaybackRedirect($result->s_stream_uri ?? '', 'Stream not found');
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

            $this->sendPlaybackRedirect($result->se_stream_uri ?? '', 'Episode not found');
        }

        private function sendPlaybackRedirect(string $url, string $notFound): never
        {
            $parts = parse_url($url);
            $schemes = ['http', 'https', 'rtmp', 'rtmps', 'rmmps', 'rtsp', 'srt'];
            if (!isset($parts['scheme'], $parts['host']) || !in_array(strtolower($parts['scheme']), $schemes, true)
                || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]|\xc2[\x80-\x9f]|\xe2\x80[\xa8\xa9]/', $url)) {
                http_response_code(404);
                exit($notFound);
            }

            header('Location: ' . $url, true, 302);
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
            header('Cache-Control: private, no-store');
            echo '<?xml version="1.0" encoding="utf-8"?>' . PHP_EOL;
            echo '<!DOCTYPE tv SYSTEM "xmltv.dtd">' . PHP_EOL;
            echo '<tv generator-info-name="KPTV Stream Manager" source-info-name="KPTV Stream Manager">';

            // loop streams and output basic channel entries so the app has something to map
            $results = $this->query('CALL ListXtreamXmltvChannels(?, ?)')
                ->bind([$this->userId, $this->providerId])
                ->many()
                ->fetch();

            $channels = [];
            $xmlFlags = ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED;
            foreach ($results ?: [] as $row) {
                $id = $row->s_tvg_id;
                // A channel ID must round-trip exactly for programme and client matching.
                if (preg_match('/[\x00-\x1f\x{fffe}\x{ffff}]/u', $id) !== 0) {
                    continue;
                }

                $channels[$this->epgChannelKey($id)][] = $id;
                $logo = trim($row->s_tvg_logo ?? '');
                echo sprintf(
                    '<channel id="%s"><display-name>%s</display-name>%s</channel>',
                    htmlspecialchars($id, $xmlFlags, 'UTF-8'),
                    htmlspecialchars($row->s_name, $xmlFlags, 'UTF-8'),
                    $logo === '' ? '' : '<icon src="' . htmlspecialchars($logo, $xmlFlags, 'UTF-8') . '" />'
                ) . PHP_EOL;
            }

            $reader = $channels ? $this->openEpg() : null;
            if ($reader !== null) {
                try {
                    foreach ($this->epgProgrammes($reader, $channels) as $programme) {
                        $source = $programme->getAttribute('channel') ?? '';
                        $xml = $programme->readOuterXml();
                        foreach ($channels[$this->epgChannelKey($source)] as $id) {
                            if ($source === $id) {
                                echo $xml . PHP_EOL;
                                continue;
                            }

                            $escaped = htmlspecialchars($id, $xmlFlags, 'UTF-8');
                            $rewritten = preg_replace_callback(
                                '/\A(<programme\b(?:"[^"]*"|\x27[^\x27]*\x27|[^"\x27>])*?\s+channel=)(["\x27]).*?\2/s',
                                static fn (array $match): string => $match[1] . '"' . $escaped . '"',
                                $xml,
                                1,
                                $replacements
                            );
                            if ($replacements === 1) {
                                echo $rewritten . PHP_EOL;
                            }
                        }
                    }
                } finally {
                    $reader->close();
                }
            }

            echo '</tv>' . PHP_EOL;
            exit;
        }
    }
}
