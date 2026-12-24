<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

use Kptv\IptvSync\KpDb;
use Kptv\IptvSync\Database\WhereClause;
use Kptv\IptvSync\Database\ComparisonOperator;
use Kptv\IptvSync\Parsers\ProviderFactory;
use Kptv\IptvSync\Parsers\XtremeCodesProvider;

class EpisodeSync
{
    private const TYPE_SERIES = 10;
    private const CHUNK = 8;
    private const REFRESH_INTERVAL = 86400;
    private const CHECKED_AT_PREFIX = 'checked_at:';

    public function __construct(
        private readonly KpDb $db,
        private readonly bool $force = false
    ) {}

    /** @return array{episodes: int, errors: int} */
    public function syncProvider(array $provider): array
    {
        $totals = ['episodes' => 0, 'errors' => 0];
        $providerId = (int)$provider['id'];
        $userId = (int)$provider['u_id'];

        $parser = ProviderFactory::create($provider);

        if (!$parser instanceof XtremeCodesProvider) {
            echo "Not an Xtreme Codes provider - skipping\n";
            return $totals;
        }

        $parents = $this->db->usesAppProcedures()
            ? $this->db->call_proc('ListSyncSeriesParents', [$userId, $providerId], fetch: true)
            : $this->db->get_all(
                table: 'streams',
                columns: ['id', 's_extras', 's_series_modified'],
                where: [
                    new WhereClause('u_id', $userId, ComparisonOperator::EQ),
                    new WhereClause('p_id', $providerId, ComparisonOperator::EQ),
                    new WhereClause('s_type_id', self::TYPE_SERIES, ComparisonOperator::EQ),
                    new WhereClause('s_active', 1, ComparisonOperator::EQ)
                ]
            );

        if (empty($parents)) {
            echo "No active series for this provider\n";
            return $totals;
        }

        echo sprintf("Found %s active series\n", number_format(count($parents)));

        $modified = $parser->fetchSeriesModified();
        $stale = [];
        $seen = [];
        $duplicates = [];
        $now = time();

        foreach ($parents as $parent) {
            $seriesId = trim((string)($parent['s_extras'] ?? ''));

            if ($seriesId === '') {
                continue;
            }

            if (isset($seen[$seriesId])) {
                unset($stale[$seriesId]);
                $duplicates[$seriesId] = true;
                continue;
            }
            $seen[$seriesId] = true;

            if (!array_key_exists($seriesId, $modified)) {
                continue;
            }

            $current = $modified[$seriesId] ?? '';
            $stored = (string)($parent['s_series_modified'] ?? '');

            $checkedAt = $current === '' ? self::lastLocalRefresh($stored) : null;
            if (!$this->force && (
                ($current !== '' && $stored === $current)
                || ($checkedAt !== null && $checkedAt <= $now && $now - $checkedAt < self::REFRESH_INTERVAL)
            )) {
                continue;
            }

            $stale[$seriesId] = ['id' => (int)$parent['id'], 'modified' => $current, 'stored' => $stored];
        }

        $totals['errors'] += count($duplicates);
        foreach (array_keys($duplicates) as $seriesId) {
            echo "  Series {$seriesId}: multiple active streams share the same upstream ID\n";
        }
        unset($parents, $modified, $seen, $duplicates);

        if (empty($stale)) {
            echo "All series episode lists are current\n";
            return $totals;
        }

        echo sprintf("Refreshing episodes for %s series\n", number_format(count($stale)));

        foreach (array_chunk(array_keys($stale), self::CHUNK) as $batch) {
            $received = 0;
            foreach ($parser->fetchSeriesInfo($batch) as $seriesId => $episodes) {
                $received++;
                try {
                    $totals['episodes'] += $this->writeEpisodes(
                        $provider,
                        $stale[$seriesId]['id'],
                        (string)$seriesId,
                        $stale[$seriesId]['modified'],
                        $stale[$seriesId]['stored'],
                        $episodes,
                        $parser
                    );
                } catch (\Throwable $error) {
                    $totals['errors']++;
                    echo "  Series {$seriesId}: {$error->getMessage()}\n";
                }
            }

            $totals['errors'] += count($batch) - $received;
            echo sprintf("  %s episodes written...\n", number_format($totals['episodes']));
            gc_collect_cycles();
        }

        return $totals;
    }

    /**
     * Read the last completed refresh recorded for a series with no upstream timestamp.
     */
    public static function lastLocalRefresh(string $stored): ?int
    {
        if (!str_starts_with($stored, self::CHECKED_AT_PREFIX)) {
            return null;
        }

        $timestamp = filter_var(substr($stored, strlen(self::CHECKED_AT_PREFIX)), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        return $timestamp === false ? null : $timestamp;
    }

    private function writeEpisodes(
        array $provider,
        int $streamId,
        string $seriesId,
        string $modified,
        string $stored,
        array $seasons,
        XtremeCodesProvider $parser
    ): int {
        $userId = (int)$provider['u_id'];
        $providerId = (int)$provider['id'];
        $records = [];

        foreach ($seasons as $seasonKey => $episodes) {
            if (!is_array($episodes)) {
                throw new \RuntimeException('Invalid episode list for a season');
            }

            foreach ($episodes as $ep) {
                $id = $ep['id'] ?? null;
                if (!is_array($ep) || (!is_int($id) && !is_string($id))
                    || !preg_match('/\A[^\x00-\x20\x7f]{1,64}\z/u', (string)$id)) {
                    throw new \RuntimeException('Episode response contains an invalid ID');
                }
                $episodeId = (string)$id;

                if (isset($records[$episodeId])) {
                    throw new \RuntimeException('Episode response contains a duplicate ID');
                }

                $info = is_array($ep['info'] ?? null) ? $ep['info'] : [];
                $ext = $ep['container_extension'] ?? '';
                if (!is_string($ext)) {
                    throw new \RuntimeException('Episode response contains an invalid container extension');
                }

                $record = [
                    'u_id' => $userId,
                    'p_id' => $providerId,
                    's_id' => $streamId,
                    'se_prov_ep_id' => $episodeId,
                    'se_season' => (int)($ep['season'] ?? $info['season'] ?? $seasonKey),
                    'se_episode_num' => (int)($ep['episode_num'] ?? 0),
                    'se_title' => $ep['title'] ?? $info['name'] ?? '',
                    'se_container_ext' => $ext,
                    'se_stream_uri' => $parser->buildEpisodeUri($episodeId, $ext),
                    'se_plot' => $info['plot'] ?? null,
                    'se_duration' => $info['duration'] ?? null,
                    'se_duration_secs' => (int)($info['duration_secs'] ?? 0),
                    'se_bitrate' => (int)($info['bitrate'] ?? 0),
                    'se_rating' => (float)($info['rating'] ?? 0),
                    'se_release_date' => $info['releasedate'] ?? $info['release_date'] ?? null,
                    'se_tmdb_id' => $info['tmdb_id'] ?? null,
                    'se_cover' => $info['movie_image'] ?? null,
                    'se_cover_big' => $info['cover_big'] ?? null,
                    'se_video' => isset($info['video']) ? json_encode($info['video'], JSON_THROW_ON_ERROR) : null,
                    'se_audio' => isset($info['audio']) ? json_encode($info['audio'], JSON_THROW_ON_ERROR) : null,
                    'se_custom_sid' => $ep['custom_sid'] ?? null,
                    'se_direct_source' => $ep['direct_source'] ?? null,
                    'se_added' => (int)($ep['added'] ?? 0),
                    'se_extras' => json_encode($ep, JSON_THROW_ON_ERROR)
                ];

                KpDb::validateTextColumns($record, [
                    'se_title' => 1024,
                    'se_container_ext' => 16,
                    'se_stream_uri' => 2048,
                    'se_duration' => 32,
                    'se_release_date' => 32,
                    'se_tmdb_id' => 64,
                    'se_cover' => 2048,
                    'se_cover_big' => 2048,
                    'se_custom_sid' => 256,
                    'se_direct_source' => 2048,
                ]);
                foreach (['se_plot', 'se_video', 'se_audio', 'se_extras'] as $field) {
                    $value = $record[$field];
                    if ($value !== null && (!is_string($value) || strlen($value) > 65535)) {
                        throw new \RuntimeException("Provider returned an invalid or oversized value for {$field}");
                    }
                }
                $records[$episodeId] = $record;
            }
        }

        $providerScope = [
            new WhereClause('u_id', $userId, ComparisonOperator::EQ),
            new WhereClause('p_id', $providerId, ComparisonOperator::EQ),
        ];
        $episodeScope = [...$providerScope, new WhereClause('s_id', $streamId, ComparisonOperator::EQ)];
        $this->db->transaction();

        try {
            $this->db->lockSyncProvider($provider);
            $parent = $this->db->usesAppProcedures()
                ? ($this->db->call_proc('GetSyncSeriesParent', [$userId, $providerId, $streamId, $seriesId], fetch: true)[0] ?? null)
                : $this->db->get_one(
                    table: 'streams',
                    columns: ['s_series_modified'],
                    where: [
                        ...$providerScope,
                        new WhereClause('id', $streamId, ComparisonOperator::EQ),
                        new WhereClause('s_type_id', self::TYPE_SERIES, ComparisonOperator::EQ),
                        new WhereClause('s_active', 1, ComparisonOperator::EQ),
                        new WhereClause('s_extras', $seriesId, ComparisonOperator::EQ),
                    ]
                );

            if (!$parent || (string)($parent['s_series_modified'] ?? '') !== $stored) {
                throw new \RuntimeException('Series changed while its episodes were being fetched');
            }

            $existing = $this->db->usesAppProcedures()
                ? $this->db->call_proc('ListSyncEpisodes', [$userId, $providerId, $streamId], fetch: true)
                : $this->db->get_all(
                    table: 'stream_episodes',
                    columns: ['id', 'se_prov_ep_id'],
                    where: $episodeScope
                );
            $currentIds = array_column($existing ?? [], 'id', 'se_prov_ep_id');
            $new = [];
            $written = 0;

            foreach ($records as $episodeId => $record) {
                if (!isset($currentIds[$episodeId])) {
                    $new[] = $record;
                    continue;
                }

                $written += $this->db->usesAppProcedures()
                    ? $this->db->callAffectedProcedure('UpdateSyncEpisode', [$userId, $providerId, $streamId, $currentIds[$episodeId], json_encode($record, JSON_THROW_ON_ERROR)])
                    : $this->db->update(
                        table: 'stream_episodes',
                        where: [...$episodeScope, new WhereClause('id', $currentIds[$episodeId], ComparisonOperator::EQ)],
                        data: $record
                    );
                unset($currentIds[$episodeId]);
            }

            if ($new) {
                if ($this->db->usesAppProcedures()) {
                    $this->db->insertProcedureRows('InsertSyncEpisodes', $new, 500);
                } else {
                    $this->db->insert_many(table: 'stream_episodes', data: $new, ignore_duplicates: false, batch_size: 500);
                }
                $written += count($new);
            }

            foreach (array_chunk(array_values($currentIds), 500) as $obsoleteIds) {
                if ($this->db->usesAppProcedures()) {
                    $this->db->call_proc('DeleteSyncEpisodes', [$userId, $providerId, $streamId, json_encode($obsoleteIds, JSON_THROW_ON_ERROR)]);
                } else {
                    $this->db->delete('stream_episodes', [
                        ...$episodeScope,
                        new WhereClause('id', $obsoleteIds, ComparisonOperator::IN),
                    ]);
                }
            }

            $timestamp = $modified !== '' ? $modified : self::CHECKED_AT_PREFIX . time();
            if ($this->db->usesAppProcedures()) {
                $this->db->call_proc('UpdateSyncSeriesTimestamp', [$userId, $providerId, $streamId, $timestamp], fetch: true);
            } else {
                $this->db->updateStreamFields($userId, $providerId, $streamId, ['s_series_modified' => $timestamp]);
            }
            $this->db->commit();
            return $written;
        } catch (\Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
    }
}
