<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

use Kptv\IptvSync\KpDb;
use Kptv\IptvSync\Database\WhereClause;
use Kptv\IptvSync\Database\ComparisonOperator;
use Kptv\IptvSync\Database\OrderByClause;
use Kptv\IptvSync\Parsers\ProviderFactory;

class GroupBackfill
{
    private const CHUNK = 2000;

    public function __construct(
        private readonly KpDb $db
    ) {}

    public function backfillProvider(array $provider, bool $skipVod = false): int
    {
        $providerId = (int)$provider['id'];
        $userId = (int)$provider['u_id'];

        $parser = ProviderFactory::create($provider);

        echo "Fetching streams from provider...\n";
        $groups = [];
        foreach ($skipVod ? [0, 10] : [null] as $type) {
            $rawStreams = $parser->fetchStreams($type);

            foreach ($rawStreams as $stream) {
                $uri = (string)($stream['s_stream_uri'] ?? '');
                $group = trim((string)($stream['s_tvg_group'] ?? ''));

                if ($uri === '' || $group === '') {
                    continue;
                }

                KpDb::validateTextColumns(['s_tvg_group' => $group], ['s_tvg_group' => 1024]);
                $key = $this->streamKey($stream);
                if (!array_key_exists($key, $groups)) {
                    $groups[$key] = $group;
                } elseif ($groups[$key] !== $group) {
                    $groups[$key] = null;
                }
            }

            unset($rawStreams);
        }

        gc_collect_cycles();

        echo sprintf("Built %s group mappings\n", number_format(count($groups)));

        if (empty($groups)) {
            return 0;
        }

        $updated = 0;
        $lastId = 0;
        $where = [
            new WhereClause('u_id', $userId, ComparisonOperator::EQ),
            new WhereClause('p_id', $providerId, ComparisonOperator::EQ)
        ];
        if ($skipVod) {
            $where[] = new WhereClause('s_type_id', 4, ComparisonOperator::NE);
        }

        do {
            $batchUpdated = 0;
            $this->db->transaction();
            try {
                $this->db->lockSyncProvider($provider);
                $dbStreams = $this->db->usesAppProcedures()
                    ? $this->db->call_proc('ListSyncGroupCandidates', [$userId, $providerId, $skipVod, $lastId, self::CHUNK], fetch: true)
                    : $this->db->get_all(
                        table: 'streams',
                        columns: ['id', 's_type_id', 's_orig_name', 's_stream_uri', 's_tvg_group'],
                        where: [...$where, new WhereClause('id', $lastId, ComparisonOperator::GT)],
                        order_by: [new OrderByClause('id')],
                        limit: self::CHUNK
                    );

                $batchCount = count($dbStreams ?? []);
                foreach ($dbStreams ?? [] as $stream) {
                    $lastId = $stream['id'];
                    $group = $groups[$this->streamKey($stream)] ?? null;

                    if ($group === null || (string)$stream['s_tvg_group'] !== '') {
                        continue;
                    }

                    $changed = $this->db->usesAppProcedures()
                        ? $this->db->callAffectedProcedure('BackfillSyncStreamGroup', [$userId, $providerId, $lastId, $group, $stream['s_type_id'], $stream['s_orig_name'], $stream['s_stream_uri']])
                        : $this->db->updateStreamFields($userId, $providerId, (int)$lastId, ['s_tvg_group' => $group], [
                            new WhereClause('s_type_id', $stream['s_type_id'], ComparisonOperator::EQ),
                            new WhereClause('s_orig_name', $stream['s_orig_name'], ComparisonOperator::EQ),
                            new WhereClause('s_stream_uri', $stream['s_stream_uri'], ComparisonOperator::EQ),
                            new WhereClause("COALESCE(s_tvg_group, '')", '', ComparisonOperator::EQ),
                        ]);
                    $batchUpdated += $changed;
                }
                $this->db->commit();
            } catch (\Throwable $error) {
                $this->db->rollback();
                throw $error;
            }

            $updated += $batchUpdated;
            if ($batchUpdated) {
                echo sprintf("  Updated %s groups...\n", number_format($updated));
            }
            unset($dbStreams);
        } while ($batchCount === self::CHUNK);

        echo sprintf("Updated %s stream groups\n", number_format($updated));

        return $updated;
    }

    private function streamKey(array $stream): string
    {
        return serialize([
            (int)($stream['s_type_id'] ?? 0),
            (string)($stream['s_orig_name'] ?? ''),
            (string)($stream['s_stream_uri'] ?? ''),
        ]);
    }
}
