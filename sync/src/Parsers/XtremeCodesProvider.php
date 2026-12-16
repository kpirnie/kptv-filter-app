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
    private array $seriesModified = [];

    public function __construct(array $provider)
    {
        parent::__construct($provider);

        $api = "{$this->domain}/player_api.php?username={$this->username}&password={$this->password}&action=";

        $this->apiLive = "{$api}get_live_streams";
        $this->apiSeries = "{$api}get_series";
        $this->apiVod = "{$api}get_vod_streams";
        $this->apiLiveCats = "{$api}get_live_categories";
        $this->apiSeriesCats = "{$api}get_series_categories";
        $this->apiVodCats = "{$api}get_vod_categories";
        $this->apiSeriesInfo = "{$api}get_series_info&series_id=%s";

        $this->streamLive = "{$this->domain}/live/{$this->username}/{$this->password}/%s.{$this->streamTypeExt}";
        $this->streamSeries = "{$this->domain}/series/{$this->username}/{$this->password}/%s.%s";
        $this->streamVod = "{$this->domain}/movie/{$this->username}/{$this->password}/%s.%s";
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
            try {
                $allStreams = [...$allStreams, ...$this->fetchListing($url, $streamType, $label)];
                if ($streamType !== 10) {
                    sleep(1);
                }
            } catch (\Exception $e) {
                echo "⚠️  Error fetching {$label} streams: {$e->getMessage()}\n";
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
        //if ($streamType === 4) {
        //    return [];
        //}

        $response = $this->makeRequest($url);
        $data = json_decode($response, true);

        if (!is_array($data)) {
            // Surface the actual response for diagnosis
            $preview = substr($response, 0, 300);
            throw new \RuntimeException(
                "Invalid API response - expected array, got: {$preview}"
            );
        }

        $streams = [];
        $skipped = 0;

        foreach ($data as $item) {

            //$itemType = $item['stream_type'] ?? null;
            //if ($itemType === 'movie' || $itemType === 4 || $itemType === '4') {
            //    continue;
            //}
            //$catName = strtolower($item['category_name'] ?? '');
            //if (str_contains($catName, 'vod') || str_contains($catName, 'movie') || str_contains($catName, 'film')) {
            //    continue;
            //}

            $streamId = $item['stream_id'] ?? $item['series_id'] ?? null;

            if ($streamId === null) {
                $skipped++;
                continue;
            }

            $uri = match ($streamType) {
                0 => sprintf($this->streamLive, $streamId),
                4 => sprintf(
                    $this->streamVod,
                    $streamId,
                    (string)($item['container_extension'] ?? '') ?: $this->streamTypeExt
                ),
                10 => sprintf($this->apiSeriesInfo, $streamId),
                default => ''
            };

            if (empty($uri)) {
                $skipped++;
                continue;
            }

            $name = $item['name'] ?? '';
            $catId = (string)($item['category_id'] ?? '');
            $catName = $this->categoryMaps[$streamType][$catId] ?? ($item['category_name'] ?? null);

            $typeId = $streamType;
            if ($streamType === 0 && (str_contains($name, '24/7') || str_contains($catName ?? '', '24/7'))) {
                $typeId = 5;
                if (!isset($this->categoryMaps[$streamType][$catId]) && str_contains($name, '24/7')) {
                    $catName = '24/7 Channels';
                }
            }

            if ($streamType === 10) {
                $this->seriesModified[(string)$streamId] = (string)($item['last_modified'] ?? '');
            }

            $streams[] = [
                's_type_id' => $typeId,
                's_orig_name' => $name,
                's_tvg_id' => $item['epg_channel_id'] ?? $item['tmdb_id'] ?? null,
                's_stream_uri' => $uri,
                's_tvg_group' => $catName,
                's_tvg_logo' => $item['stream_icon'] ?? $item['cover'] ?? null,
                's_extras' => $streamType === 10 ? (string)$streamId : null
            ];
        }

        if ($skipped > 0) {
            echo sprintf("  Skipped %s items (missing stream_id)\n", number_format($skipped));
        }

        return $streams;
    }

    private function loadCategories(?int $type): void
    {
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
                $data = json_decode($this->makeRequest($url), true);
            } catch (\Exception $e) {
                echo "⚠️  Error fetching categories for type {$typeId}: {$e->getMessage()}\n";
                continue;
            }

            if (!is_array($data)) {
                continue;
            }

            foreach ($data as $cat) {
                $catId = (string)($cat['category_id'] ?? '');
                $catName = trim((string)($cat['category_name'] ?? ''));

                if ($catId === '' || $catName === '') {
                    continue;
                }

                $this->categoryMaps[$typeId][$catId] = $catName;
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
        $data = json_decode($this->makeRequest($this->apiSeries), true);

        if (!is_array($data)) {
            return [];
        }

        $modified = [];

        foreach ($data as $item) {
            $seriesId = $item['series_id'] ?? $item['stream_id'] ?? null;

            if ($seriesId === null) {
                continue;
            }

            $modified[(string)$seriesId] = (string)($item['last_modified'] ?? '');
        }

        return $modified;
    }

    public function fetchSeriesInfo(array $seriesIds): array
    {
        $urls = [];

        foreach ($seriesIds as $seriesId) {
            $urls[(string)$seriesId] = sprintf($this->apiSeriesInfo, $seriesId);
        }

        $out = [];
        $responses = $this->makeMultiRequest($urls, ['User-Agent: VLC/3.0.21 LibVLC/3.0.21']);

        foreach (array_keys($urls) as $seriesId) {
            $response = $responses[$seriesId] ?? null;

            if ($response === null) {
                $error = 'No cURL response';
            } elseif ($response['result'] !== CURLE_OK) {
                $code = $response['result'];
                $error = "cURL {$code} - " . curl_strerror($code);
            } else {
                $status = $response['status'];
                $body = $response['body'];

                if ($status < 200 || $status >= 300) {
                    $error = "Unexpected HTTP status {$status}";
                } elseif ($body === '') {
                    $error = "HTTP {$status} - empty response";
                } else {
                    $data = json_decode($body, true);

                    if (json_last_error() !== JSON_ERROR_NONE) {
                        $error = "HTTP {$status} - invalid JSON (" . strlen($body) . " bytes): "
                            . json_last_error_msg();
                    } elseif (is_array($data['episodes'] ?? null)) {
                        $out[$seriesId] = $data;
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

        return $out;
    }

    public function buildEpisodeUri(string $episodeId, string $extension): string
    {
        return sprintf($this->streamSeries, $episodeId, $extension !== '' ? $extension : 'mkv');
    }
}
