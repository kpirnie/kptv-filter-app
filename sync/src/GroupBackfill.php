<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

use Kptv\IptvSync\KpDb;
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

        do {
            $batchUpdated = 0;
            $this->db->transaction();
            try {
                $this->db->lockSyncProvider($provider);
                $dbStreams = $this->db->call_proc('ListSyncGroupCandidates', [$userId, $providerId, $skipVod, $lastId, self::CHUNK], fetch: true);

                $batchCount = count($dbStreams ?? []);
                foreach ($dbStreams ?? [] as $stream) {
                    $lastId = $stream['id'];
                    $group = $groups[$this->streamKey($stream)] ?? null;

                    if ($group === null || (string)$stream['s_tvg_group'] !== '') {
                        continue;
                    }

                    $changed = $this->db->callAffectedProcedure('BackfillSyncStreamGroup', [$userId, $providerId, $lastId, $group, $stream['s_type_id'], $stream['s_orig_name'], $stream['s_stream_uri']]);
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
