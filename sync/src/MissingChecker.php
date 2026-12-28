<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

use Kptv\IptvSync\KpDb;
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

        // Build a lookup for each provider stream name and URL pair
        $providerPairs = [];
        $playbackUrls = [];
        $seriesIds = [];
        $isXtream = $parser instanceof XtremeCodesProvider;
        foreach ($parser->iterateStreams() as $stream) {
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

        $missing = 0;
        $lastId = 0;

        // Only reconcile after the complete provider catalog has been validated.
        $this->db->transaction();
        try {
            $this->db->lockSyncProvider($provider);

            while (true) {
                $streams = $this->db->call_proc('ListSyncMissingCandidates', [$userId, $providerId, $this->checkAll, $lastId], fetch: true);

                if (!$streams) {
                    break;
                }
                if ($seriesIds && !array_key_exists('s_extras', $streams[0])) {
                    throw new \RuntimeException('Install the current routine.sql before checking missing series');
                }

                $existing = [];
                $dropIds = [];
                $rows = $this->db->call_proc('ListSyncMissingRows', [$userId, $providerId, json_encode(array_column($streams, 'id'), JSON_THROW_ON_ERROR)], fetch: true);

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
                    $this->db->insertProcedureRows('InsertSyncMissingRows', $records, 1000);
                }

                if ($dropIds) {
                    $this->db->call_proc('DeleteSyncMissingRows', [$userId, $providerId, json_encode($dropIds, JSON_THROW_ON_ERROR)]);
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
