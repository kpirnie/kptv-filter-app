<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

use Kptv\IptvSync\KpDb;
use Kptv\IptvSync\Database\WhereClause;
use Kptv\IptvSync\Database\ComparisonOperator;
use Kptv\IptvSync\Parsers\ProviderFactory;

class SyncEngine
{
    private FilterManager $filterManager;

    public function __construct(
        private readonly KpDb $db,
        array $ignoreFields = [],
        private readonly bool $skipVod = false
    ) {
        $this->filterManager = new FilterManager($db);
    }

    public function syncProvider(array $provider): int
    {
        $providerId = $provider['id'];
        $userId = $provider['u_id'];
        $shouldFilter = $provider['sp_should_filter'] === 1;

        echo sprintf("Provider: %s (ID: %d)\n", $provider['sp_name'], $providerId);

        // Get provider parser
        $parser = ProviderFactory::create($provider);

        // Fetch streams from provider
        echo "Fetching streams from provider...\n";
        $rawStreams = $parser->fetchStreams($this->skipVod);
        echo sprintf("Retrieved %s streams from provider\n", number_format(count($rawStreams)));

        // Drop VOD before filtering if requested
        if ($this->skipVod) {
            $beforeVod = count($rawStreams);
            $rawStreams = array_values(array_filter(
                $rawStreams,
                fn($s) => (int)($s['s_type_id'] ?? 0) !== 4
            ));
            echo sprintf("Skipping VOD: %s streams dropped\n", number_format($beforeVod - count($rawStreams)));
        }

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
                    arsort($drops);

                    $top = [];
                    foreach (array_slice($drops, 0, 5, true) as $filterId => $count) {
                        $top[] = sprintf('#%d=%s', $filterId, number_format($count));
                    }

                    echo sprintf(
                        "  type %d: %s kept, %s dropped%s\n",
                        $typeId,
                        number_format($kept),
                        number_format(array_sum($drops)),
                        empty($top) ? '' : ' (top: ' . implode(', ', $top) . ')'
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

        // Clear temp table for this provider
        echo "Clearing temporary table...\n";
        $this->db->delete(
            table: 'stream_temp',
            where: [
                new WhereClause('u_id', $userId, ComparisonOperator::EQ),
                new WhereClause('p_id', $providerId, ComparisonOperator::EQ)
            ]
        );

        // Insert into temp table
        if (!empty($rawStreams)) {
            echo "Inserting streams into temporary table...\n";

            $insertedCount = 0;
            $tempRecords = [];

            foreach ($rawStreams as $stream) {
                $tempRecords[] = [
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

                if (count($tempRecords) >= 1000) {
                    $this->db->insert_many(
                        table: 'stream_temp',
                        data: $tempRecords,
                        ignore_duplicates: true,
                        batch_size: 1000
                    );
                    $insertedCount += count($tempRecords);
                    $tempRecords = [];
                }
            }

            if (!empty($tempRecords)) {
                $this->db->insert_many(
                    table: 'stream_temp',
                    data: $tempRecords,
                    ignore_duplicates: true,
                    batch_size: 1000
                );
                $insertedCount += count($tempRecords);
            }

            unset($rawStreams, $tempRecords);

            echo sprintf("Inserted %s records into temporary table\n", number_format($insertedCount));
        }

        // Sync from temp to main streams table
        echo "Syncing to main streams table...\n";
        $syncedCount = $this->syncTempToStreams($userId, $providerId);

        echo sprintf("Sync complete: %s streams processed\n", number_format($syncedCount));
        return $syncedCount;
    }

    private function syncTempToStreams(int $userId, int $providerId): int
    {
        $existingStreams = $this->db->get_all(
            table: 'streams',
            columns: ['id', 's_type_id', 's_orig_name', 's_stream_uri'],
            where: [
                new WhereClause('u_id', $userId, ComparisonOperator::EQ),
                new WhereClause('p_id', $providerId, ComparisonOperator::EQ)
            ]
        );

        // Build lookups for exact pairs and for matching existing rows after a provider change
        $existingByName = [];
        $existingByUri = [];
        $existingByPair = [];
        foreach ($existingStreams ?? [] as $s) {
            $typeKey = (int)$s['s_type_id'];
            $nameKey = strtolower($s['s_orig_name']);
            $existingByName[$typeKey][$nameKey][] = $s;
            $existingByUri[$typeKey][$s['s_stream_uri']][] = $s;
            $existingByPair[$s['s_orig_name']][$s['s_stream_uri']] ??= $s;
        }

        $tempStreams = $this->db->get_all(
            table: 'stream_temp',
            where: [
                new WhereClause('u_id', $userId, ComparisonOperator::EQ),
                new WhereClause('p_id', $providerId, ComparisonOperator::EQ)
            ]
        );

        //$tempStreams = array_filter($tempStreams, fn($s) => (int)($s['s_type_id'] ?? 0) !== 4);

        if (empty($tempStreams)) {
            echo "No streams in temporary table\n";
            return 0;
        }

        $uriUpdates = [];
        $nameUpdates = [];
        $inserts = [];
        $unchanged = 0;
        $processed = []; // Track processed stream IDs to avoid double-processing

        $leftover = [];
        $seenPairs = [];
        $incomingUriCounts = [];

        // Pass 1: reserve exact matches before trying to reconcile changes
        foreach ($tempStreams as $temp) {
            $typeKey = (int)$temp['s_type_id'];
            $name = $temp['s_orig_name'];
            $uri = $temp['s_stream_uri'];

            if (isset($seenPairs[$name][$uri])) {
                continue;
            }
            $seenPairs[$name][$uri] = true;
            $incomingUriCounts[$typeKey][$uri] = ($incomingUriCounts[$typeKey][$uri] ?? 0) + 1;

            $existing = $existingByPair[$name][$uri] ?? null;
            if ($existing !== null) {
                $processed[$existing['id']] = true;
                $unchanged++;
                continue;
            }

            $leftover[] = $temp;
        }

        // Pass 2: keep the existing row when its provider URL changes
        $unmatched = [];
        foreach ($leftover as $temp) {
            $typeKey = (int)$temp['s_type_id'];
            $name = $temp['s_orig_name'];

            foreach ($existingByName[$typeKey][strtolower($name)] ?? [] as $existing) {
                if (isset($processed[$existing['id']])) {
                    continue;
                }

                $uriUpdates[] = [$existing['id'], $temp['s_stream_uri'], $temp['s_extras']];
                if ($existing['s_orig_name'] !== $name) {
                    $nameUpdates[] = [$existing['id'], $name];
                }
                $processed[$existing['id']] = true;
                continue 2;
            }

            $unmatched[] = $temp;
        }

        // Pass 3: match an unambiguous rename by URL or insert the new pair
        foreach ($unmatched as $temp) {
            $typeKey = (int)$temp['s_type_id'];
            $uri = $temp['s_stream_uri'];
            $existing = $existingByUri[$typeKey][$uri] ?? [];

            if ($incomingUriCounts[$typeKey][$uri] === 1 && count($existing) === 1) {
                $streamId = $existing[0]['id'];
                if (!isset($processed[$streamId])) {
                    $nameUpdates[] = [$streamId, $temp['s_orig_name']];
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

        // Batch URI updates
        if (!empty($uriUpdates)) {
            echo "Updating stream URIs...\n";
            $updateCount = 0;
            foreach ($uriUpdates as [$streamId, $uri, $extras]) {
                $this->db->execute_raw(
                    "UPDATE kptv_streams SET s_stream_uri = ?, s_extras = ?, s_updated = s_updated WHERE id = ?",
                    [$uri, $extras, $streamId]
                );
                $updateCount++;
                if ($updateCount % 500 === 0) {
                    echo sprintf("  Updated %s streams...\n", number_format($updateCount));
                }
            }
            echo sprintf("Updated %s stream URIs\n", number_format(count($uriUpdates)));
        }

        // Batch name updates
        if (!empty($nameUpdates)) {
            echo "Updating stream names...\n";
            $updateCount = 0;
            foreach ($nameUpdates as [$streamId, $name]) {
                $this->db->execute_raw(
                    "UPDATE kptv_streams SET s_orig_name = ?, s_updated = s_updated WHERE id = ?",
                    [$name, $streamId]
                );
                $updateCount++;
                if ($updateCount % 500 === 0) {
                    echo sprintf("  Updated %s streams...\n", number_format($updateCount));
                }
            }
            echo sprintf("Updated %s stream names\n", number_format(count($nameUpdates)));
        }

        // Batch inserts - full data for new streams
        if (!empty($inserts)) {
            echo "Inserting new streams...\n";
            $insertRecords = [];
            foreach ($inserts as $data) {
                // Skip VOD streams
                //if ((int)$data['s_type_id'] === 4) {
                //    continue;
                //}
                $insertRecords[] = [
                    'u_id' => $userId,
                    'p_id' => $providerId,
                    's_type_id' => $data['s_type_id'],
                    's_active' => 0,
                    's_channel' => '0',
                    's_name' => $data['s_orig_name'],
                    's_orig_name' => $data['s_orig_name'],
                    's_stream_uri' => $data['s_stream_uri'],
                    's_tvg_id' => $data['s_tvg_id'],
                    's_tvg_logo' => $data['s_tvg_logo'],
                    's_tvg_group' => $data['s_group'],
                    's_extras' => $data['s_extras']
                ];
            }

            $this->db->insert_many(
                table: 'streams',
                data: $insertRecords,
                ignore_duplicates: true,
                batch_size: 500
            );
            echo sprintf("Inserted %s new streams\n", number_format(count($inserts)));
        }

        // Clear temp table after sync
        echo "Cleaning up temporary table...\n";
        $this->db->delete(
            table: 'stream_temp',
            where: [
                new WhereClause('u_id', $userId, ComparisonOperator::EQ),
                new WhereClause('p_id', $providerId, ComparisonOperator::EQ)
            ]
        );

        return count($uriUpdates) + count($nameUpdates) + count($inserts);
    }
}
