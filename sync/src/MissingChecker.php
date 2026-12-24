<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

use Kptv\IptvSync\KpDb;
use Kptv\IptvSync\Database\WhereClause;
use Kptv\IptvSync\Database\ComparisonOperator;
use Kptv\IptvSync\Database\OrderByClause;
use Kptv\IptvSync\Parsers\ProviderFactory;
use Kptv\IptvSync\Parsers\XtremeCodesProvider;

class MissingChecker
{
    public function __construct(
        private readonly KpDb $db,
        private readonly bool $checkAll = false
    ) {}

    public function checkProvider(array $provider): int
    {
        $providerId = (int)$provider['id'];
        $userId = (int)$provider['u_id'];

        // Get streams from provider
        $parser = ProviderFactory::create($provider);
        $providerStreams = $parser->fetchStreams();

        // Build a lookup for each provider stream name and URL pair
        $providerPairs = [];
        $playbackUrls = [];
        $seriesIds = [];
        $isXtream = $parser instanceof XtremeCodesProvider;
        foreach ($providerStreams as $stream) {
            $name = (string)($stream['s_orig_name'] ?? '');
            $uri = (string)($stream['s_stream_uri'] ?? '');
            if ($uri !== '') {
                $providerPairs[$name][$uri] = true;
            }
            $type = (int)($stream['s_type_id'] ?? 0);
            if ($isXtream && $uri !== '' && in_array($type, [0, 4, 5], true)) {
                // Live and 24/7 use the same upstream playback IDs.
                $playbackUrls[$type === 5 ? 0 : $type][$uri] = true;
            }

            $seriesId = $type === 10 ? (string)($stream['s_extras'] ?? '') : '';
            if (ctype_digit($seriesId)) {
                $seriesIds[$seriesId] = true;
            }
        }

        unset($providerStreams);

        $scope = [
            new WhereClause('u_id', $userId, ComparisonOperator::EQ),
            new WhereClause('p_id', $providerId, ComparisonOperator::EQ),
        ];
        $streamScope = $scope;
        if (!$this->checkAll) {
            $streamScope[] = new WhereClause('s_active', 1, ComparisonOperator::EQ);
        }

        $missingScope = [...$scope, new WhereClause('other_id', 0, ComparisonOperator::EQ)];
        $missing = 0;
        $lastId = 0;

        $this->db->transaction();
        try {
            $this->db->lockSyncProvider($provider);

            while (true) {
                $streams = $this->db->usesAppProcedures()
                    ? $this->db->call_proc('ListSyncMissingCandidates', [$userId, $providerId, $this->checkAll, $lastId], fetch: true)
                    : $this->db->get_all(
                        table: 'streams',
                        columns: ['id', 's_stream_uri', 's_orig_name', 's_type_id', 's_extras'],
                        where: [...$streamScope, new WhereClause('id', $lastId, ComparisonOperator::GT)],
                        order_by: [new OrderByClause('id')],
                        limit: 2000
                    );

                if (!$streams) {
                    break;
                }
                if ($seriesIds && !array_key_exists('s_extras', $streams[0])) {
                    throw new \RuntimeException('Install the current routine.sql before checking missing series');
                }

                $existing = [];
                $dropIds = [];
                $rows = $this->db->usesAppProcedures()
                    ? $this->db->call_proc('ListSyncMissingRows', [$userId, $providerId, json_encode(array_column($streams, 'id'), JSON_THROW_ON_ERROR)], fetch: true)
                    : $this->db->get_all(
                        table: 'stream_missing',
                        columns: ['id', 'stream_id'],
                        where: [...$missingScope, new WhereClause('stream_id', array_column($streams, 'id'), ComparisonOperator::IN)],
                        order_by: [new OrderByClause('id')]
                    );

                foreach ($rows ?? [] as $row) {
                    if (isset($existing[$row['stream_id']])) {
                        $dropIds[] = $row['id'];
                    } else {
                        $existing[$row['stream_id']] = $row['id'];
                    }
                }

                $records = [];
                foreach ($streams as $stream) {
                    $lastId = $stream['id'];
                    $uri = (string)($stream['s_stream_uri'] ?? '');
                    $name = (string)($stream['s_orig_name'] ?? '');

                    $type = (int)($stream['s_type_id'] ?? 0);
                    $seriesId = $type === 10 ? (string)($stream['s_extras'] ?? '') : '';
                    if (isset($providerPairs[$name][$uri]) || isset($seriesIds[$seriesId])
                        || isset($playbackUrls[$type === 5 ? 0 : $type][$uri])) {
                        if (isset($existing[$lastId])) {
                            $dropIds[] = $existing[$lastId];
                        }
                        continue;
                    }

                    $missing++;
                    if (!isset($existing[$lastId])) {
                        $records[] = [
                            'u_id' => $userId,
                            'p_id' => $providerId,
                            'stream_id' => $lastId,
                            'other_id' => 0,
                            'created_at' => date('Y-m-d H:i:s'),
                        ];
                    }
                }

                if ($records) {
                    if ($this->db->usesAppProcedures()) {
                        $this->db->insertProcedureRows('InsertSyncMissingRows', $records, 1000);
                    } else {
                        $this->db->insert_many(table: 'stream_missing', data: $records, ignore_duplicates: false);
                    }
                }

                if ($dropIds) {
                    if ($this->db->usesAppProcedures()) {
                        $this->db->call_proc('DeleteSyncMissingRows', [$userId, $providerId, json_encode($dropIds, JSON_THROW_ON_ERROR)]);
                    } else {
                        $this->db->delete('stream_missing', [
                            ...$missingScope,
                            new WhereClause('id', $dropIds, ComparisonOperator::IN),
                        ]);
                    }
                }
            }

            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollback();
            throw $error;
        }

        return $missing;
    }
}
