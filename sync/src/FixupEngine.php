<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

class FixupEngine
{
    private const BATCH_SIZE = 1000;
    private const FIELDS = [
        'tvg_id' => 's_tvg_id',
        'logo' => 's_tvg_logo',
        'tvg_group' => 's_tvg_group',
        'name' => 's_name',
        'channel' => 's_channel',
        'guide' => 's_guide',
    ];

    public function __construct(
        private readonly KpDb $db,
        private readonly array $ignoreFields = []
    ) {
    }

    public function fixupProvider(array $provider): int
    {
        $userId = (int)$provider['u_id'];
        $providerId = isset($provider['id']) ? (int)$provider['id'] : null;
        $fields = array_values(array_diff_key(self::FIELDS, array_flip($this->ignoreFields)));
        if (!$fields) {
            return 0;
        }

        $streams = $this->db->call_proc('ListSyncFixupStreams', [$userId, $providerId], fetch: true) ?? [];

        $candidates = [];
        foreach ($streams as $stream) {
            foreach ($this->identityKeys($stream) as $key) {
                foreach ($fields as $field) {
                    if ($this->needsFixup($stream, $field)) {
                        continue;
                    }

                    $value = $field === 's_guide' ? (int)$stream[$field] : trim((string)$stream[$field]);
                    $candidates[$key] ??= [];
                    if (!array_key_exists($field, $candidates[$key])) {
                        $candidates[$key][$field] = $value;
                    } elseif ($candidates[$key][$field] !== $value) {
                        $candidates[$key][$field] = null;
                    }
                }
            }
        }

        $updates = [];
        foreach ($streams as $stream) {
            $keys = $this->identityKeys($stream);
            $changes = [];

            foreach ($fields as $field) {
                if (!$this->needsFixup($stream, $field)) {
                    continue;
                }

                $found = [];
                foreach ($keys as $key) {
                    if (array_key_exists($field, $candidates[$key] ?? [])) {
                        $found[] = $candidates[$key][$field];
                    }
                }

                if ($found && !in_array(null, $found, true) && count(array_unique($found)) === 1) {
                    $changes[$field] = $found[0];
                }
            }

            if ($changes) {
                $updates[] = [$stream, $changes];
            }
        }

        return $this->writeUpdates($updates, $userId, $providerId);
    }

    private function identityKeys(array $stream): array
    {
        $name = mb_strtolower(trim((string)$stream['s_orig_name']), 'UTF-8');
        if ($name === '') {
            return [];
        }

        $identity = [(int)$stream['s_type_id'], (int)$stream['s_other'], $name];
        $uri = (string)$stream['s_stream_uri'];
        $tvgId = trim((string)$stream['s_tvg_id']);
        $keys = [];

        if ($uri !== '') {
            $keys[] = serialize([...$identity, 'uri', $uri]);
        }
        if ($tvgId !== '') {
            $keys[] = serialize([...$identity, 'tvg_id', $tvgId]);
        }

        return $keys;
    }

    private function needsFixup(array $stream, string $field): bool
    {
        $value = trim((string)$stream[$field]);

        return match ($field) {
            's_name' => $value === '' || $value === trim((string)$stream['s_orig_name']),
            's_channel' => $value === '' || $value === '0',
            's_guide' => $stream[$field] === null, // 0 is a valid OTA guide.
            default => $value === '',
        };
    }

    private function writeUpdates(array $updates, int $userId, ?int $providerId): int
    {
        $total = 0;

        foreach (array_chunk($updates, self::BATCH_SIZE) as $batch) {
            $this->db->transaction();
            try {
                foreach ($batch as [$previous, $changes]) {
                    $total += $this->db->callAffectedProcedure('UpdateSyncFixupStream', [
                        $userId,
                        $providerId,
                        $previous['id'],
                        json_encode($previous, JSON_THROW_ON_ERROR),
                        json_encode($changes, JSON_THROW_ON_ERROR),
                        date('Y-m-d H:i:s'),
                    ]);
                }
                $this->db->commit();
            } catch (\Throwable $error) {
                $this->db->rollback();
                throw $error;
            }
        }

        return $total;
    }
}
