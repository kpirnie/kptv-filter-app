<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

use Kptv\IptvSync\Database\ComparisonOperator;
use Kptv\IptvSync\Database\WhereClause;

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
        $scope = [new WhereClause('u_id', $userId, ComparisonOperator::EQ)];
        if (isset($provider['id'])) {
            $scope[] = new WhereClause('p_id', $provider['id'], ComparisonOperator::EQ);
        }

        $fields = array_values(array_diff_key(self::FIELDS, array_flip($this->ignoreFields)));
        if (!$fields) {
            return 0;
        }

        $identityFields = ['s_orig_name', 's_stream_uri', 's_tvg_id', 's_type_id', 's_other'];
        $columns = array_values(array_unique(['id', 's_updated', ...$identityFields, ...$fields]));
        $streams = ($this->db->usesAppProcedures()
            ? $this->db->call_proc('ListSyncFixupStreams', [$userId, $providerId], fetch: true)
            : $this->db->get_all(table: 'streams', columns: $columns, where: $scope)) ?? [];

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

        return $this->writeUpdates($updates, $userId, $providerId, $scope, $identityFields);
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

    private function writeUpdates(array $updates, int $userId, ?int $providerId, array $scope, array $identityFields): int
    {
        $total = 0;

        foreach (array_chunk($updates, self::BATCH_SIZE) as $batch) {
            $this->db->transaction();
            try {
                foreach ($batch as [$previous, $changes]) {
                    if ($this->db->usesAppProcedures()) {
                        $total += $this->db->callAffectedProcedure('UpdateSyncFixupStream', [
                            $userId,
                            $providerId,
                            $previous['id'],
                            json_encode($previous, JSON_THROW_ON_ERROR),
                            json_encode($changes, JSON_THROW_ON_ERROR),
                            date('Y-m-d H:i:s'),
                        ]);
                        continue;
                    }


                    $where = [...$scope, new WhereClause('id', $previous['id'], ComparisonOperator::EQ)];

                    // Preserve edits and identity changes made after the initial read.
                    $check = array_unique(['s_updated', ...$identityFields, ...array_keys($changes)]);
                    foreach ($check as $field) {
                        $value = $previous[$field];
                        if ($value === null) {
                            $where[] = new WhereClause($field, null, ComparisonOperator::IS_NULL);
                        } elseif (in_array($field, ['s_type_id', 's_other', 's_guide'], true)) {
                            $where[] = new WhereClause($field, $value, ComparisonOperator::EQ);
                        } else {
                            $where[] = new WhereClause("HEX({$field})", strtoupper(bin2hex((string)$value)), ComparisonOperator::EQ);
                        }
                    }

                    $total += $this->db->update(
                        table: 'streams',
                        where: $where,
                        data: [...$changes, 's_updated' => date('Y-m-d H:i:s')]
                    );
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
