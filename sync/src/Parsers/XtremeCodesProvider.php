<?php

declare(strict_types=1);

namespace Kptv\IptvSync\Parsers;

class XtremeCodesProvider extends BaseProvider
{
    private string $apiLive;
    private string $apiSeries;
    private string $apiVod;
    private string $apiLiveCats;
    private string $apiSeriesCats;
    private string $apiVodCats;
    private string $apiSeriesInfo;
    private string $streamLive;
    private string $streamSeries;
    private string $streamVod;
    private array $categoryMaps = [];
    private array $failedCategories = [];
    private array $seriesModified = [];

    public function __construct(array $provider)
    {
        parent::__construct($provider);

        $domain = rtrim($this->domain, '/');
        $username = rawurlencode($this->username ?? '');
        $password = rawurlencode($this->password ?? '');
        $api = "{$domain}/player_api.php?username={$username}&password={$password}&action=";

        $this->apiLive = "{$api}get_live_streams";
        $this->apiSeries = "{$api}get_series";
        $this->apiVod = "{$api}get_vod_streams";
        $this->apiLiveCats = "{$api}get_live_categories";
        $this->apiSeriesCats = "{$api}get_series_categories";
        $this->apiVodCats = "{$api}get_vod_categories";
        $this->apiSeriesInfo = "{$api}get_series_info&series_id={id}";

        $this->streamLive = "{$domain}/live/{$username}/{$password}/{id}.{$this->streamTypeExt}";
        $this->streamSeries = "{$domain}/series/{$username}/{$password}/{id}.{ext}";
        $this->streamVod = "{$domain}/movie/{$username}/{$password}/{id}.{ext}";
    }

    public function fetchStreams(?int $type = null): array
    {
        echo "Fetching streams from Xtreme Codes API...\n";

        $sources = [
            0 => [$this->apiLive, 'live'],
            4 => [$this->apiVod, 'VOD'],
            10 => [$this->apiSeries, 'series'],
        ];
        $this->loadCategories($type);

        // A sync batch fetches only its own listing and reports any fetch failure
        if ($type !== null) {
            [$url, $label] = $sources[$type];
            return $this->fetchListing($url, $type, $label);
        }

        // Existing callers still get an aggregate listing
        $allStreams = [];
        foreach ($sources as $streamType => [$url, $label]) {
            foreach ($this->fetchListing($url, $streamType, $label) as $stream) {
                $allStreams[] = $stream;
            }
            if ($streamType !== 10) {
                sleep(1);
            }
        }

        echo sprintf("Total streams retrieved: %s\n", number_format(count($allStreams)));
        return $allStreams;
    }

    private function fetchListing(string $url, int $type, string $label): array
    {
        echo "Fetching {$label} streams...\n";
        $streams = $this->fetchApi($url, $type);
        echo sprintf("Retrieved %s {$label} streams\n", number_format(count($streams)));
        return $streams;
    }

    private function fetchApi(string $url, int $streamType): array
    {
        $streams = [];

        foreach ($this->fetchCatalog($url) as $item) {
            $streamId = $this->readCatalogId($item, $streamType);
            $name = $item['name'] ?? null;
            if (!is_string($name) || trim($name) === '') {
                throw new \RuntimeException("Missing name in catalog listing for type {$streamType}");
            }

            $extension = $item['container_extension'] ?? null;
            $extension = is_string($extension) && $extension !== '' ? $extension : $this->streamTypeExt;
            $uri = match ($streamType) {
                0 => strtr($this->streamLive, ['{id}' => $streamId]),
                4 => strtr($this->streamVod, [
                    '{id}' => $streamId,
                    '{ext}' => rawurlencode($extension),
                ]),
                10 => strtr($this->apiSeriesInfo, ['{id}' => $streamId]),
            };

            $catId = $item['category_id'] ?? null;
            $catId = is_int($catId) || is_string($catId) ? $catId : '';
            $fallbackGroup = $item['category_name'] ?? null;
            $fallbackGroup = is_string($fallbackGroup) ? trim($fallbackGroup) : '';
            $catName = $this->categoryMaps[$streamType][$catId] ?? ($fallbackGroup !== '' ? $fallbackGroup : null);
            if (isset($this->failedCategories[$streamType]) && $catName === null
                && !in_array((string)$catId, ['', '0'], true)) {
                throw new \RuntimeException("Unavailable category name in catalog listing for type {$streamType}");
            }

            $typeId = $streamType;
            if ($streamType === 0 && (str_contains($name, '24/7') || str_contains($catName ?? '', '24/7'))) {
                $typeId = 5;
                if ($catName === null) {
                    $catName = '24/7 Channels';
                }
            }

            if ($streamType === 10) {
                $timestamp = $item['last_modified'] ?? '';
                $this->seriesModified[$streamId] = is_int($timestamp) || is_string($timestamp) ? (string)$timestamp : '';
            }

            $tvgId = $item['epg_channel_id'] ?? $item['tmdb_id'] ?? null;
            $logo = $item['stream_icon'] ?? $item['cover'] ?? null;
            $streams[] = [
                's_type_id' => $typeId,
                's_orig_name' => $name,
                's_tvg_id' => is_string($tvgId) || is_int($tvgId) ? (string)$tvgId : null,
                's_stream_uri' => $uri,
                's_tvg_group' => $catName,
                's_tvg_logo' => is_string($logo) ? $logo : null,
                's_extras' => $streamType === 10 ? (string)$streamId : null
            ];
        }

        return $streams;
    }

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    private function fetchCatalog(string $url): \Generator
    {
        $data = json_decode($this->makeRequest($url), flags: JSON_BIGINT_AS_STRING);

        if (!is_array($data)) {
            throw new \RuntimeException('Invalid Xtream response: expected a JSON list');
        }

        foreach ($data as $index => $item) {
            if (!is_object($item)) {
                throw new \RuntimeException('Invalid Xtream catalog item');
            }

            yield $index => (array)$item;
        }
    }

    private function readCatalogId(array $item, int $type): string
    {
        $id = $type === 10
            ? ($item['series_id'] ?? $item['stream_id'] ?? null)
            : ($item['stream_id'] ?? null);

        if ((!is_int($id) && !is_string($id)) || !ctype_digit((string)$id) || ltrim((string)$id, '0') === '') {
            throw new \RuntimeException("Invalid stream ID in catalog listing for type {$type}");
        }

        return (string)$id;
    }

    private function loadCategories(?int $type): void
    {
        $this->failedCategories = [];
        $sources = [
            0 => $this->apiLiveCats,
            4 => $this->apiVodCats,
            10 => $this->apiSeriesCats,
        ];

        foreach ($sources as $typeId => $url) {
            $this->categoryMaps[$typeId] = [];

            if ($type !== null && $typeId !== $type) {
                continue;
            }

            try {
                $categories = [];
                foreach ($this->fetchCatalog($url) as $cat) {
                    $catId = $cat['category_id'] ?? null;
                    $catName = $cat['category_name'] ?? null;

                    if ((!is_int($catId) && !is_string($catId)) || $catId === ''
                        || !is_string($catName) || trim($catName) === '') {
                        continue;
                    }

                    $categories[$catId] = trim($catName);
                }
                $this->categoryMaps[$typeId] = $categories;
            } catch (\RuntimeException $e) {
                $this->failedCategories[$typeId] = true;
                echo "⚠️  Error fetching categories for type {$typeId}: {$e->getMessage()}\n";
            }
        }

        echo sprintf(
            "Loaded categories: %s live, %s vod, %s series\n",
            number_format(count($this->categoryMaps[0])),
            number_format(count($this->categoryMaps[4])),
            number_format(count($this->categoryMaps[10]))
        );
    }

    public function getSeriesModified(): array
    {
        return $this->seriesModified;
    }

    public function fetchSeriesModified(): array
    {
        $modified = [];

        foreach ($this->fetchCatalog($this->apiSeries) as $item) {
            $seriesId = $this->readCatalogId($item, 10);
            $timestamp = $item['last_modified'] ?? '';
            if (!is_int($timestamp) && !is_string($timestamp)) {
                throw new \RuntimeException('Invalid modification timestamp in the series catalog');
            }
            $timestamp = trim((string)$timestamp);
            if (in_array($timestamp, ['0', '0000-00-00 00:00:00'], true)) {
                $timestamp = '';
            }
            if (isset($modified[$seriesId]) && $modified[$seriesId] !== $timestamp) {
                throw new \RuntimeException('Conflicting modification timestamps for the same series ID');
            }
            $modified[$seriesId] = $timestamp;
        }

        return $modified;
    }

    /**
     * @return \Generator<int|string, array> Episode seasons keyed by provider series ID
     */
    public function fetchSeriesInfo(array $seriesIds): \Generator
    {
        $urls = [];

        foreach ($seriesIds as $seriesId) {
            $urls[(string)$seriesId] = strtr($this->apiSeriesInfo, ['{id}' => rawurlencode((string)$seriesId)]);
        }

        $responses = $this->makeMultiRequest($urls, ['User-Agent: VLC/3.0.21 LibVLC/3.0.21']);

        foreach (array_keys($urls) as $seriesId) {
            $response = $responses[$seriesId] ?? null;
            unset($responses[$seriesId]);

            if ($response === null) {
                $error = 'No cURL response';
            } elseif ($response['too_large']) {
                $error = 'Episode response exceeds the 16 MiB response limit';
            } elseif ($response['result'] !== CURLE_OK) {
                $code = $response['result'];
                $error = "cURL {$code} - " . curl_strerror($code);
            } else {
                $status = $response['status'];
                $body = $response['body'];

                if ($status < 200 || $status >= 300 || $status === 206) {
                    $error = "Unexpected HTTP status {$status}";
                } elseif ($body === '') {
                    $error = "HTTP {$status} - empty response";
                } else {
                    $data = json_decode($body, true, flags: JSON_BIGINT_AS_STRING);

                    if (json_last_error() !== JSON_ERROR_NONE) {
                        $error = "HTTP {$status} - invalid JSON (" . strlen($body) . " bytes): "
                            . json_last_error_msg();
                    } elseif (is_array($data['episodes'] ?? null)
                        && ($data['episodes'] !== [] || empty($data['detail']))) {
                        $episodes = $data['episodes'];
                        unset($data, $body, $response);
                        yield $seriesId => $episodes;
                        unset($episodes);
                        continue;
                    } elseif (is_array($data) && array_key_exists('detail', $data)) {
                        $error = "HTTP {$status} - provider returned detail without episodes";
                    } else {
                        $error = "HTTP {$status} - missing or invalid episode list";
                    }
                }
            }

            echo "  Series {$seriesId}: {$error}\n";
        }
    }

    public function buildEpisodeUri(string $episodeId, string $extension): string
    {
        return strtr($this->streamSeries, [
            '{id}' => rawurlencode($episodeId),
            '{ext}' => rawurlencode($extension !== '' ? $extension : 'mkv'),
        ]);
    }
}
