<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

use KPT\Database;

/**
 * Wrapper class for KPT\Database to provide the interface needed by sync engine
 */
class KpDb
{
    private const MAX_BATCH_BYTES = 4 * 1024 * 1024;

    private Database $db;
    private string $schema;

    public function __construct(
        ?string $host,
        ?int $port,
        string $database,
        string $user,
        string $password,
        ?string $charset = null,
        ?string $collation = null
    ) {
        $this->schema = $database;

        $settings = (object) [
            'driver' => 'mysql',
            'server' => $host,
            'port' => $port,
            'schema' => $database,
            'username' => $user,
            'password' => $password,
            'charset' => $charset,
            'collation' => $collation
        ];

        $this->db = new class ($settings) extends Database {
            public function execute(): mixed
            {
                $result = parent::execute();
                $query = $this->current_query ?? '';

                // A CALL can leave result sets pending even when no rows are needed.
                if (str_starts_with($query, 'CALL ')) {
                    $statement = $this->stmt_cache[$query] ?? null;
                    $statement?->closeCursor();
                }

                return $result;
            }
        };
    }

    /**
     * Create instance from main app's database configuration
     */
    public static function fromAppConfig(): self
    {
        $config = Config::load();

        return new self(
            host: $config->dbserver,
            port: $config->dbport,
            database: $config->dbschema,
            user: $config->dbuser,
            password: $config->dbpassword,
            charset: $config->dbcharset,
            collation: $config->dbcollation
        );
    }

    public function call_proc(string $procedure_name, array $args = [], bool $fetch = false): mixed
    {
        $placeholders = implode(', ', array_fill(0, count($args), '?'));
        $statement = $this->db->query("CALL {$procedure_name}({$placeholders})");
        if ($args) {
            $statement->bind($args);
        }

        if ($fetch) {
            return $statement->asArray()->many()->fetch() ?: null;
        }

        if ($statement->execute() === false) {
            throw new \RuntimeException('Could not execute database procedure');
        }

        return 0;
    }

    public function callAffectedProcedure(string $procedure, array $args): int
    {
        $rows = $this->call_proc($procedure, $args, fetch: true);
        if (!isset($rows[0]['affected'])) {
            throw new \RuntimeException('Database procedure did not return an affected row count');
        }

        return (int)$rows[0]['affected'];
    }

    /**
     * Reject values that JSON_TABLE would truncate before the write.
     */
    public static function validateTextColumns(array $row, array $limits): void
    {
        foreach ($limits as $field => $limit) {
            $value = $row[$field] ?? null;
            if ($value === null) {
                continue;
            }
            if (!is_string($value) && !is_int($value) && !is_float($value)) {
                throw new \RuntimeException("Provider returned an invalid value for {$field}");
            }

            $text = (string)$value;
            if (strlen($text) > $limit && mb_strlen($text, 'UTF-8') > $limit) {
                throw new \RuntimeException("Provider value for {$field} exceeds {$limit} characters");
            }
        }
    }

    public function insertProcedureRows(string $procedure, array $rows, int $batchSize): void
    {
        $batch = [];
        $bytes = 2; // JSON array brackets.
        foreach ($rows as $row) {
            $encoded = json_encode($row, JSON_THROW_ON_ERROR);
            $rowBytes = strlen($encoded);
            if ($batch && (count($batch) >= $batchSize || $bytes + $rowBytes + 1 > self::MAX_BATCH_BYTES)) {
                $this->call_proc($procedure, ['[' . implode(',', $batch) . ']']);
                $batch = [];
                $bytes = 2;
            }

            $bytes += $rowBytes + ($batch ? 1 : 0);
            $batch[] = $encoded;
        }

        if ($batch) {
            $this->call_proc($procedure, ['[' . implode(',', $batch) . ']']);
        }
    }

    /**
     * Keep fetch and reconciliation together when separate CLI runs share this database.
     */
    public function withProviderSyncLock(int $userId, int $providerId, callable $work): mixed
    {
        $scope = json_encode([$this->schema, 'kptv_', $userId, $providerId], JSON_THROW_ON_ERROR);
        $lock = 'kptv:' . substr(hash('sha256', $scope), 0, 59);
        $result = $this->db->query('SELECT GET_LOCK(?, 0) AS acquired')
            ->bind([$lock])
            ->asArray()
            ->single()
            ->fetch();
        if ((int)($result['acquired'] ?? 0) !== 1) {
            throw new \RuntimeException('Could not lock provider. Another job may already be running.');
        }

        try {
            return $work();
        } finally {
            try {
                $this->db->query('SELECT RELEASE_LOCK(?)')
                    ->bind([$lock])
                    ->single()
                    ->fetch();
            } catch (\Throwable) {
                \KPT\Logger::error('Could not release the provider run lock', ['provider_id' => $providerId]);
            }
        }
    }

    public function lockSyncProvider(array $provider): void
    {
        $userId = (int)$provider['u_id'];
        $providerId = (int)$provider['id'];
        $locked = $this->call_proc('LockOwnedSyncProvider', [$userId, $providerId], fetch: true);
        $rows = $locked ? $this->call_proc('ListSyncProviders', [$userId, $providerId], fetch: true) : null;

        if (empty($rows)) {
            throw new \RuntimeException('Sync provider no longer exists');
        }

        // Refuse to reconcile a catalog fetched with a different endpoint or credentials.
        $current = $rows[0];
        $fields = ['sp_domain', 'sp_username', 'sp_password', 'sp_type', 'sp_stream_type', 'sp_should_filter'];
        foreach ($fields as $field) {
            if ((string)($provider[$field] ?? '') !== (string)($current[$field] ?? '')) {
                throw new \RuntimeException('Provider settings changed during the fetch. Run the job again.');
            }
        }
    }

    public function transaction(): void
    {
        if (!$this->db->transaction()) {
            throw new \RuntimeException('Could not start database transaction');
        }
    }

    public function commit(): void
    {
        if (!$this->db->commit()) {
            throw new \RuntimeException('Could not commit database transaction');
        }
    }

    public function rollback(): void
    {
        $this->db->rollback();
    }
}
