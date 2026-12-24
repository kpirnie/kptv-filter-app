<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

use Kptv\IptvSync\KpDb;
use Kptv\IptvSync\Database\WhereClause;
use Kptv\IptvSync\Database\ComparisonOperator;
use Kptv\IptvSync\Database\OrderByClause;
use Kptv\IptvSync\Parsers\M3UProvider;
use Kptv\IptvSync\Parsers\ProviderFactory;

class SyncEngine
{
    private FilterManager $filterManager;

    public function __construct(
        private readonly KpDb $db,
        array $ignoreFields = []
    ) {
        $this->filterManager = new FilterManager($db);
    }

    public function syncProvider(array $provider, int $type): int
    {
        $providerId = (int)$provider['id'];
        $userId = (int)$provider['u_id'];
        $shouldFilter = (int)$provider['sp_should_filter'] === 1;

        echo sprintf("Provider: %s (ID: %d)\n", $provider['sp_name'], $providerId);

        // Get provider parser
        $parser = ProviderFactory::create($provider);

        // Fetch streams from provider
        echo "Fetching streams from provider...\n";
        $rawStreams = $parser->fetchStreams($type);
        echo sprintf("Retrieved %s streams from provider\n", number_format(count($rawStreams)));

        // Apply filters if needed
        if ($shouldFilter) {
            echo "Applying filters...\n";
            $filters = $this->filterManager->getFilters($userId);
            echo sprintf("Found %s active filters for user %d\n", number_format(count($filters)), $userId);

            if (!empty($filters)) {
                $beforeCount = count($rawStreams);
                $rawStreams = $this->filterManager->applyFilters($rawStreams, $filters);
                $afterCount = count($rawStreams);
                $filtered = $beforeCount - $afterCount;

                echo sprintf(
                    "Filter results: %s streams kept, %s filtered out (%.1f%% filtered)\n",
                    number_format($afterCount),
                    number_format($filtered),
                    ($beforeCount > 0 ? ($filtered / $beforeCount * 100) : 0)
                );

                $stats = $this->filterManager->getFilterStats();

                foreach ([0, 4, 5, 10] as $typeId) {
                    $kept = $stats['kept'][$typeId] ?? 0;
                    $drops = $stats['dropped'][$typeId] ?? [];
                    $unmatched = $stats['unmatched_include'][$typeId] ?? 0;
                    arsort($drops);

                    $top = [];
                    foreach (array_slice($drops, 0, 5, true) as $filterId => $count) {
                        $top[] = sprintf('#%d=%s', $filterId, number_format($count));
                    }

                    echo sprintf(
                        "  type %d: %s kept, %s dropped%s\n",
                        $typeId,
                        number_format($kept),
                        number_format(array_sum($drops) + $unmatched),
                        (empty($top) ? '' : ' (top: ' . implode(', ', $top) . ')')
                        . ($unmatched > 0 ? ' (' . number_format($unmatched) . ' matched no include filter)' : '')
                    );
                }
            } else {
                echo "No filters configured - all streams will be processed\n";
            }
        } else {
            echo "Filtering disabled for this provider\n";
        }

        if (empty($rawStreams)) {
            echo "No streams to sync after filtering\n";
            return 0;
        }

        // Live and 24/7 share an upstream listing and a sync transaction
        $types = $type === 0 ? [0, 5] : [$type];
        $providerScope = [
            new WhereClause('u_id', $userId, ComparisonOperator::EQ),
            new WhereClause('p_id', $providerId, ComparisonOperator::EQ),
        ];
        $scope = [...$providerScope, new WhereClause('s_type_id', $types, ComparisonOperator::IN)];
        $otherScope = [...$providerScope, new WhereClause('s_type_id', $types, ComparisonOperator::NOT_IN)];

        $this->db->transaction();
        try {
            $this->db->lockSyncProvider($provider);
            $this->clearStage($userId, $providerId, $type, $scope);
            $displayNames = $this->stageStreams($rawStreams, $userId, $providerId);
            unset($rawStreams);

            echo "Syncing to main streams table...\n";
            $syncedCount = $this->syncTempToStreams(
                $userId,
                $providerId,
                $type,
                $scope,
                $otherScope,
                $parser instanceof M3UProvider,
                $displayNames
            );

            $this->clearStage($userId, $providerId, $type, $scope);
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollback();
            throw $error;
        }

        echo sprintf("Sync complete: %s streams processed\n", number_format($syncedCount));
        return $syncedCount;
    }

    private function clearStage(int $userId, int $providerId, int $type, array $scope): void
    {
        if ($this->db->usesAppProcedures()) {
            $this->db->call_proc('ClearOwnedSyncStage', [$userId, $providerId, $type]);
            return;
        }

        $this->db->delete('stream_temp', $scope);
    }

    private function stageStreams(array $rawStreams, int $userId, int $providerId): array
    {
        // Insert the current batch into the temporary table
        echo "Inserting streams into temporary table...\n";

        $insertedCount = 0;
        $tempRecords = [];
        $displayNames = [];

        foreach ($rawStreams as $stream) {
            $record = [
                'u_id' => $userId,
                'p_id' => $providerId,
                's_type_id' => $stream['s_type_id'],
                's_orig_name' => $stream['s_orig_name'],
                's_stream_uri' => $stream['s_stream_uri'],
                's_tvg_id' => $stream['s_tvg_id'] ?? null,
                's_tvg_logo' => $stream['s_tvg_logo'] ?? null,
                's_extras' => $stream['s_extras'] ?? null,
                's_group' => $stream['s_tvg_group'] ?? null
            ];

            KpDb::validateTextColumns($record, [
                's_orig_name' => 1024,
                's_stream_uri' => 2048,
                's_tvg_id' => 1024,
                's_tvg_logo' => 2048,
                's_extras' => 2048,
                's_group' => 1024,
            ]);
            $tempRecords[] = $record;
            if (isset($stream['s_name'])) {
                $displayNames[$record['s_type_id']][$record['s_orig_name']][$record['s_stream_uri']] ??= $stream['s_name'];
            }

            if (count($tempRecords) >= 1000) {
                if ($this->db->usesAppProcedures()) {
                    $this->db->insertProcedureRows('InsertSyncStageRows', $tempRecords, 1000);
                } else {
                    $this->db->insert_many(
                        table: 'stream_temp',
                        data: $tempRecords,
                        ignore_duplicates: false,
                        batch_size: 1000
                    );
                }
                $insertedCount += count($tempRecords);
                $tempRecords = [];
            }
        }

        if (!empty($tempRecords)) {
            if ($this->db->usesAppProcedures()) {
                $this->db->insertProcedureRows('InsertSyncStageRows', $tempRecords, 1000);
            } else {
                $this->db->insert_many(
                    table: 'stream_temp',
                    data: $tempRecords,
                    ignore_duplicates: false,
                    batch_size: 1000
                );
            }
            $insertedCount += count($tempRecords);
        }

        echo sprintf("Inserted %s records into temporary table\n", number_format($insertedCount));
        return $displayNames;
    }

    private function syncTempToStreams(
        int $userId,
        int $providerId,
        int $type,
        array $scope,
        array $otherScope,
        bool $isM3u,
        array $displayNames
    ): int {
        $useProcedures = $this->db->usesAppProcedures();
        $args = [$userId, $providerId, $type];

        $existingStreams = $useProcedures
            ? $this->db->call_proc('ListOwnedSyncStreamCandidates', $args, fetch: true)
            : $this->db->get_all(
                table: 'streams',
                columns: ['id', 's_type_id', 's_other', 's_orig_name', 's_stream_uri', 's_updated', 's_extras'],
                where: $scope,
                order_by: [new OrderByClause('id')]
            );

        if ($type === 10 && !empty($existingStreams) && !array_key_exists('s_extras', $existingStreams[0])) {
            throw new \RuntimeException('Install the current routine.sql before syncing series');
        }

        // Build lookups for exact pairs and for matching existing rows after a provider change
        $existingByName = [];
        $existingByUri = [];
        $existingByPair = [];
        $existingSeries = [];
        $crossTypeMatches = [];
        foreach ($existingStreams ?? [] as $s) {
            $typeKey = (int)$s['s_type_id'];
            $nameKey = strtolower($s['s_orig_name']);
            $existingByName[$typeKey][$nameKey][] = $s;
            $existingByUri[$typeKey][$s['s_stream_uri']][] = $s;
            $name = $s['s_orig_name'];
            $uri = $s['s_stream_uri'];
            $existingByPair[$typeKey][$name][$uri] ??= $s;
            $seriesId = $typeKey === 10 ? (string)($s['s_extras'] ?? '') : '';
            if (ctype_digit($seriesId)) {
                $existingSeries[$seriesId] = array_key_exists($seriesId, $existingSeries) ? null : $s;
            }
            $crossTypeMatches[$name] ??= [];
            $crossTypeMatches[$name][$uri] = array_key_exists($uri, $crossTypeMatches[$name]) ? null : $s;
        }
        unset($existingStreams);

        $tempStreams = $useProcedures
            ? $this->db->call_proc('ListOwnedSyncStage', $args, fetch: true)
            : $this->db->get_all(table: 'stream_temp', where: $scope, order_by: [new OrderByClause('id')]);

        if (empty($tempStreams)) {
            echo "No streams in temporary table\n";
            return 0;
        }

        $seenPairs = [];
        $incomingPairCounts = [];
        $incomingUriCounts = [];
        $incomingSeriesCounts = [];
        foreach ($tempStreams as $index => $temp) {
            $typeKey = (int)$temp['s_type_id'];
            $name = $temp['s_orig_name'];
            $uri = $temp['s_stream_uri'];

            if (isset($seenPairs[$typeKey][$name][$uri])) {
                unset($tempStreams[$index]);
                continue;
            }

            $seenPairs[$typeKey][$name][$uri] = true;
            $incomingPairCounts[$name][$uri] = ($incomingPairCounts[$name][$uri] ?? 0) + 1;
            $incomingUriCounts[$typeKey][$uri] = ($incomingUriCounts[$typeKey][$uri] ?? 0) + 1;
            $seriesId = $typeKey === 10 ? (string)($temp['s_extras'] ?? '') : '';
            if (ctype_digit($seriesId)) {
                $incomingSeriesCounts[$seriesId] = ($incomingSeriesCounts[$seriesId] ?? 0) + 1;
            }
        }
        unset($seenPairs);

        // Only consider a moved stream when the incoming pair has one type in this batch.
        $pendingPairs = [];
        foreach ($tempStreams as $temp) {
            $typeKey = (int)$temp['s_type_id'];
            $name = $temp['s_orig_name'];
            $uri = $temp['s_stream_uri'];
            if ($incomingPairCounts[$name][$uri] === 1 && !isset($existingByPair[$typeKey][$name][$uri])) {
                $pendingPairs[$name][$uri] = true;
            }
        }
        $this->findMovedStreams($userId, $providerId, $type, $otherScope, $pendingPairs, $crossTypeMatches);
        unset($pendingPairs);

        $uriUpdates = [];
        $nameUpdates = [];
        $typeUpdates = [];
        $inserts = [];
        $unchanged = 0;
        $ambiguous = 0;
        $processed = [];

        $leftover = [];
        $unmatchedNameCounts = [];

        // Pass 1: reserve exact matches before trying to reconcile changes.
        foreach ($tempStreams as $temp) {
            $typeKey = (int)$temp['s_type_id'];
            $name = $temp['s_orig_name'];
            $uri = $temp['s_stream_uri'];

            $existing = $existingByPair[$typeKey][$name][$uri] ?? null;
            if ($existing === null && $incomingPairCounts[$name][$uri] === 1) {
                $matches = $crossTypeMatches[$name] ?? [];
                if (array_key_exists($uri, $matches) && $matches[$uri] === null) {
                    $ambiguous++;
                    continue;
                }
                $existing = $matches[$uri] ?? null;
            }

            if ($existing !== null) {
                $processed[$existing['id']] = true;
                $seriesId = $typeKey === 10 ? (string)($temp['s_extras'] ?? '') : '';
                if (ctype_digit($seriesId) && !ctype_digit((string)($existing['s_extras'] ?? ''))) {
                    $uriUpdates[] = [$existing['id'], $uri, $seriesId, $existing['s_stream_uri']];
                } elseif (
                    $typeKey === 5
                    && (int)$existing['s_other'] === 0
                    && $existing['s_updated'] === null
                    && (($isM3u && in_array((int)$existing['s_type_id'], [0, 4], true))
                        || ((int)$existing['s_type_id'] === 0
                            && !str_contains($name, '24/7')
                            && str_contains($temp['s_group'] ?? '', '24/7')))
                ) {
                    // Preserve the row ID when correcting an older automatic classification.
                    $typeUpdates[] = $existing['id'];
                } else {
                    $unchanged++;
                }

                continue;
            }

            $leftover[] = $temp;
            $nameKey = strtolower($name);
            $unmatchedNameCounts[$typeKey][$nameKey] = ($unmatchedNameCounts[$typeKey][$nameKey] ?? 0) + 1;
        }

        unset($tempStreams, $crossTypeMatches, $existingByPair, $incomingPairCounts);

        if ($ambiguous > 0) {
            echo sprintf("Skipped %s ambiguous cross-type matches\n", number_format($ambiguous));
        }

        // Pass 2: use the upstream series ID before falling back to display metadata.
        $unmatched = [];
        $ambiguousSeries = 0;
        foreach ($leftover as $temp) {
            $typeKey = (int)$temp['s_type_id'];
            $name = $temp['s_orig_name'];

            $seriesId = $typeKey === 10 ? (string)($temp['s_extras'] ?? '') : '';
            if (ctype_digit($seriesId) && isset($incomingSeriesCounts[$seriesId])) {
                if ($incomingSeriesCounts[$seriesId] > 1
                    || (array_key_exists($seriesId, $existingSeries) && $existingSeries[$seriesId] === null)) {
                    $ambiguousSeries++;
                    continue;
                }

                $existing = $existingSeries[$seriesId] ?? null;
                if ($existing !== null && !isset($processed[$existing['id']])) {
                    if ($existing['s_stream_uri'] !== $temp['s_stream_uri']) {
                        $uriUpdates[] = [$existing['id'], $temp['s_stream_uri'], $seriesId, $existing['s_stream_uri']];
                    }
                    if ($existing['s_orig_name'] !== $name) {
                        $nameUpdates[] = [$existing['id'], $name, $existing['s_orig_name']];
                    }
                    $processed[$existing['id']] = true;
                    continue;
                }
            }

            $nameKey = strtolower($name);

            if ($unmatchedNameCounts[$typeKey][$nameKey] === 1) {
                $candidates = array_values(array_filter(
                    $existingByName[$typeKey][$nameKey] ?? [],
                    static fn (array $row): bool => !isset($processed[$row['id']])
                        && ($seriesId === '' || !ctype_digit((string)($row['s_extras'] ?? '')))
                ));

                if (count($candidates) === 1) {
                    $existing = $candidates[0];
                    $uriUpdates[] = [$existing['id'], $temp['s_stream_uri'], $temp['s_extras'], $existing['s_stream_uri']];
                    if ($existing['s_orig_name'] !== $name) {
                        $nameUpdates[] = [$existing['id'], $name, $existing['s_orig_name']];
                    }
                    $processed[$existing['id']] = true;
                    continue;
                }
            }

            $unmatched[] = $temp;
        }

        unset($existingSeries, $incomingSeriesCounts);
        if ($ambiguousSeries > 0) {
            echo sprintf("Skipped %s ambiguous upstream series matches\n", number_format($ambiguousSeries));
        }

        // Pass 3: match an unambiguous rename by URL or insert the new pair
        foreach ($unmatched as $temp) {
            $typeKey = (int)$temp['s_type_id'];
            $uri = $temp['s_stream_uri'];
            $existing = $existingByUri[$typeKey][$uri] ?? [];

            if ($incomingUriCounts[$typeKey][$uri] === 1 && count($existing) === 1) {
                $streamId = $existing[0]['id'];
                $seriesId = $typeKey === 10 ? (string)($temp['s_extras'] ?? '') : '';
                $storedSeriesId = (string)($existing[0]['s_extras'] ?? '');
                if (!isset($processed[$streamId])
                    && ($seriesId === '' || !ctype_digit($storedSeriesId) || $storedSeriesId === $seriesId)) {
                    $nameUpdates[] = [$streamId, $temp['s_orig_name'], $existing[0]['s_orig_name']];
                    if ($seriesId !== '' && $storedSeriesId !== $seriesId) {
                        $uriUpdates[] = [$streamId, $uri, $seriesId, $uri];
                    }
                    $processed[$streamId] = true;
                    continue;
                }
            }

            $inserts[] = $temp;
        }

        echo sprintf(
            "Analysis: %s URI updates, %s name updates, %s to insert, %s unchanged\n",
            number_format(count($uriUpdates)),
            number_format(count($nameUpdates)),
            number_format(count($inserts)),
            number_format($unchanged)
        );

        $updatedIds = [];

        // Batch URI updates
        if (!empty($uriUpdates)) {
            echo "Updating stream URIs...\n";
            $updateCount = 0;
            foreach ($uriUpdates as [$streamId, $uri, $extras, $previousUri]) {
                $changed = $this->db->usesAppProcedures()
                    ? $this->db->callAffectedProcedure('UpdateSyncStreamUri', [$userId, $providerId, $streamId, $uri, $extras, $previousUri])
                    : $this->db->updateStreamFields($userId, $providerId, $streamId, [
                        's_stream_uri' => $uri,
                        's_extras' => $extras,
                    ], [
                        new WhereClause('HEX(s_stream_uri)', strtoupper(bin2hex($previousUri)), ComparisonOperator::EQ),
                    ]);
                if ($changed) {
                    $updatedIds[$streamId] = true;
                }
                $updateCount += $changed;
                if ($changed && $updateCount % 500 === 0) {
                    echo sprintf("  Updated %s streams...\n", number_format($updateCount));
                }
            }
            echo sprintf("Updated %s stream URIs\n", number_format($updateCount));
        }

        // Batch name updates
        if (!empty($nameUpdates)) {
            echo "Updating stream names...\n";
            $updateCount = 0;
            foreach ($nameUpdates as [$streamId, $name, $previousName]) {
                $changed = $this->db->usesAppProcedures()
                    ? $this->db->callAffectedProcedure('UpdateSyncOriginalName', [$userId, $providerId, $streamId, $name, $previousName])
                    : $this->db->updateStreamFields($userId, $providerId, $streamId, ['s_orig_name' => $name], [
                        new WhereClause('HEX(s_orig_name)', strtoupper(bin2hex($previousName)), ComparisonOperator::EQ),
                    ]);
                if ($changed) {
                    $updatedIds[$streamId] = true;
                }
                $updateCount += $changed;
                if ($changed && $updateCount % 500 === 0) {
                    echo sprintf("  Updated %s streams...\n", number_format($updateCount));
                }
            }
            echo sprintf("Updated %s stream names\n", number_format($updateCount));
        }

        if ($typeUpdates) {
            $reclassified = 0;
            foreach ($typeUpdates as $streamId) {
                $changed = $this->db->usesAppProcedures()
                    ? $this->db->callAffectedProcedure('ReclassifySyncContinuousStream', [$userId, $providerId, $streamId])
                    : $this->db->updateStreamFields($userId, $providerId, $streamId, ['s_type_id' => 5], [
                        new WhereClause('s_type_id', [0, 4], ComparisonOperator::IN),
                        new WhereClause('s_other', 0, ComparisonOperator::EQ),
                        new WhereClause('s_updated', null, ComparisonOperator::IS_NULL),
                    ]);
                if ($changed) {
                    $updatedIds[$streamId] = true;
                }
                $reclassified += $changed;
            }
            echo sprintf("Reclassified %s streams as 24/7\n", number_format($reclassified));
        }

        // Batch inserts - full data for new streams
        if (!empty($inserts)) {
            echo "Inserting new streams...\n";
            $insertRecords = [];
            foreach ($inserts as $data) {
                $name = $displayNames[$data['s_type_id']][$data['s_orig_name']][$data['s_stream_uri']] ?? $data['s_orig_name'];
                KpDb::validateTextColumns(['s_name' => $name], ['s_name' => 1024]);
                $insertRecords[] = [
                    'u_id' => $data['u_id'],
                    'p_id' => $data['p_id'],
                    's_type_id' => $data['s_type_id'],
                    's_active' => 0,
                    's_channel' => '0',
                    's_name' => $name,
                    's_orig_name' => $data['s_orig_name'],
                    's_stream_uri' => $data['s_stream_uri'],
                    's_tvg_id' => $data['s_tvg_id'],
                    's_tvg_logo' => $data['s_tvg_logo'],
                    's_tvg_group' => $data['s_group'],
                    's_extras' => $data['s_extras']
                ];
            }

            if ($this->db->usesAppProcedures()) {
                $this->db->insertProcedureRows('InsertSyncStreams', $insertRecords, 500);
            } else {
                $this->db->insert_many(
                    table: 'streams',
                    data: $insertRecords,
                    ignore_duplicates: false,
                    batch_size: 500
                );
            }
            echo sprintf("Inserted %s new streams\n", number_format(count($inserts)));
        }

        return count($updatedIds) + count($inserts);
    }

    private function findMovedStreams(int $userId, int $providerId, int $type, array $scope, array $pendingPairs, array &$crossTypeMatches): void
    {
        $lastId = 0;
        $chunkSize = 1000;
        while ($pendingPairs) {
            $rows = $this->db->usesAppProcedures()
                ? $this->db->call_proc('ListSyncOtherTypeStreams', [$userId, $providerId, $type, $lastId, $chunkSize], fetch: true)
                : $this->db->get_all(
                    table: 'streams',
                    columns: ['id', 's_type_id', 's_other', 's_orig_name', 's_stream_uri', 's_updated'],
                    where: [...$scope, new WhereClause('id', $lastId, ComparisonOperator::GT)],
                    order_by: [new OrderByClause('id')],
                    limit: $chunkSize
                );

            foreach ($rows ?? [] as $row) {
                $lastId = $row['id'];
                $name = $row['s_orig_name'];
                $uri = $row['s_stream_uri'];
                if (isset($pendingPairs[$name][$uri])) {
                    $crossTypeMatches[$name] ??= [];
                    $crossTypeMatches[$name][$uri] = array_key_exists($uri, $crossTypeMatches[$name]) ? null : $row;
                }
            }

            if (count($rows ?? []) < $chunkSize) {
                break;
            }
        }
    }
}
