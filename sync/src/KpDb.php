<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

use KPT\Database;
use InvalidArgumentException;

/**
 * Wrapper class for KPT\Database to provide the interface needed by sync engine
 */
class KpDb
{
    private const MAX_BATCH_BYTES = 4 * 1024 * 1024;

    private Database $db;
    private string $tablePrefix;
    private int $chunkSize;
    private string $driver;
    private string $schema;

    public function __construct(
        string $normalizedDriver,
        ?string $host,
        ?int $port,
        string $database,
        string $user,
        string $password,
        string $table_prefix = '',
        int $pool_size = 10,
        int $chunk_size = 1000,
        ?string $charset = null,
        ?string $collation = null
    ) {
        $this->tablePrefix = $table_prefix;
        $this->chunkSize = $chunk_size;
        $this->driver = $normalizedDriver;
        $this->schema = $database;

        $settings = (object) [
            'driver' => $normalizedDriver,
            'server' => $host,
            'port' => $port,
            'schema' => $database,
            'username' => $user,
            'password' => $password,
            'charset' => $charset,
            'collation' => $collation
        ];

        if ($normalizedDriver === 'sqlite') {
            $settings->path = $database;
            unset($settings->server, $settings->port, $settings->schema, $settings->username, $settings->password, $settings->charset, $settings->collation);
        }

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
            normalizedDriver: $config->dbdriver,
            host: $config->dbserver,
            port: $config->dbport,
            database: $config->dbdriver === 'sqlite' ? $config->dbpath : $config->dbschema,
            user: $config->dbuser,
            password: $config->dbpassword,
            table_prefix: $config->dbTblprefix,
            charset: $config->dbcharset,
            collation: $config->dbcollation
        );
    }

    private function buildWhereClause(array $where): array
    {
        if (empty($where)) {
            return ['', []];
        }

        $whereParts = [];
        $whereParams = [];

        foreach ($where as $i => $clause) {
            $field = $clause->field;
            $value = $clause->value;
            $operator = $clause->operator->value;
            $connector = $clause->connector;

            if ($operator === 'IS NULL' || $operator === 'IS NOT NULL') {
                $whereStr = "{$field} {$operator}";
            } elseif ($operator === 'BETWEEN') {
                $whereStr = "{$field} BETWEEN ? AND ?";
                $whereParams = [...$whereParams, ...$value];
            } elseif ($operator === 'IN' || $operator === 'NOT IN') {
                $placeholders = implode(', ', array_fill(0, count($value), '?'));
                $whereStr = "{$field} {$operator} ({$placeholders})";
                $whereParams = [...$whereParams, ...$value];
            } else {
                $whereStr = "{$field} {$operator} ?";
                $whereParams[] = $value;
            }

            $whereParts[] = $i === 0 ? $whereStr : "{$connector} {$whereStr}";
        }

        return [' WHERE ' . implode(' ', $whereParts), $whereParams];
    }

    public function get_all(
        string $table,
        ?array $columns = null,
        ?array $joins = null,
        ?array $where = null,
        ?string $group_by = null,
        ?string $having = null,
        ?array $order_by = null,
        ?int $limit = null,
        ?int $offset = null
    ): ?array {
        $cols = $columns === null || empty($columns) ? '*' : implode(', ', $columns);
        $fullTable = $this->tablePrefix ? "{$this->tablePrefix}{$table}" : $table;

        $query = "SELECT {$cols} FROM {$fullTable}";
        $params = [];

        if ($joins !== null) {
            foreach ($joins as $join) {
                $query .= " {$join}";
            }
        }

        if ($where !== null) {
            [$whereClause, $whereParams] = $this->buildWhereClause($where);
            $query .= $whereClause;
            $params = [...$params, ...$whereParams];
        }

        if ($group_by !== null) {
            $query .= " GROUP BY {$group_by}";
        }

        if ($having !== null) {
            $query .= " HAVING {$having}";
        }

        if ($order_by !== null) {
            $orderClauses = array_map(fn($ob) => (string) $ob, $order_by);
            $query .= ' ORDER BY ' . implode(', ', $orderClauses);
        }

        if ($limit !== null) {
            $query .= " LIMIT {$limit}";
            if ($offset !== null) {
                $query .= " OFFSET {$offset}";
            }
        }

        $this->db->query($query);
        if (!empty($params)) {
            $this->db->bind($params);
        }
        $results = $this->db->asArray()->many()->fetch();

        return empty($results) ? null : $results;
    }

    public function get_one(
        string $table,
        ?array $columns = null,
        ?array $joins = null,
        ?array $where = null,
        ?string $group_by = null,
        ?string $having = null,
        ?array $order_by = null
    ): ?array {
        $result = $this->get_all(
            table: $table,
            columns: $columns,
            joins: $joins,
            where: $where,
            group_by: $group_by,
            having: $having,
            order_by: $order_by,
            limit: 1
        );

        return $result !== null && count($result) > 0 ? $result[0] : null;
    }

    public function insert(string $table, array $data): ?int
    {
        if (empty($data)) {
            throw new InvalidArgumentException('No data provided for insert');
        }

        $columns = implode(', ', array_keys($data));
        $placeholders = implode(', ', array_fill(0, count($data), '?'));
        $fullTable = $this->tablePrefix ? "{$this->tablePrefix}{$table}" : $table;

        $query = "INSERT INTO {$fullTable} ({$columns}) VALUES ({$placeholders})";

        $this->db->query($query)->bind(array_values($data))->execute();
        $lastId = $this->db->getLastId();

        return $lastId !== false ? (int) $lastId : null;
    }

    public function insert_many(
        string $table,
        array $data,
        bool $ignore_duplicates = true,
        int $batch_size = 1000
    ): void {
        if (empty($data)) {
            throw new InvalidArgumentException('No data provided for insert');
        }

        $columns = array_keys($data[0]);
        $columnList = implode(', ', $columns);
        $fullTable = $this->tablePrefix ? "{$this->tablePrefix}{$table}" : $table;

        $ignoreKeyword = $ignore_duplicates
            ? ($this->driver === 'mysql' ? ' IGNORE' : ' OR IGNORE')
            : '';
        $rowPlaceholder = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';

        $batches = array_chunk($data, $batch_size);

        $ownsTransaction = !$this->db->inTransaction();
        foreach ($batches as $batch) {
            if ($ownsTransaction) {
                $this->transaction();
            }

            try {
                $valuesPlaceholders = implode(', ', array_fill(0, count($batch), $rowPlaceholder));
                $query = "INSERT{$ignoreKeyword} INTO {$fullTable} ({$columnList}) VALUES {$valuesPlaceholders}";

                $params = [];
                foreach ($batch as $row) {
                    foreach ($columns as $column) {
                        $params[] = $row[$column] ?? null;
                    }
                }

                if ($this->db->query($query)->bind($params)->execute() === false) {
                    throw new \RuntimeException('Could not insert database batch');
                }
                if ($ownsTransaction) {
                    $this->commit();
                }
            } catch (\Throwable $e) {
                if ($ownsTransaction) {
                    $this->rollback();
                }
                echo "Insert error: " . $e->getMessage() . "\n";
                throw $e;
            }
        }
    }

    public function update(string $table, array $where, array $data): int
    {
        if (empty($data)) {
            throw new InvalidArgumentException('No data provided for update');
        }

        $setClause = implode(', ', array_map(fn($key) => "{$key} = ?", array_keys($data)));
        $fullTable = $this->tablePrefix ? "{$this->tablePrefix}{$table}" : $table;

        [$whereClause, $whereParams] = $this->buildWhereClause($where);

        $query = "UPDATE {$fullTable} SET {$setClause}{$whereClause}";
        $params = [...array_values($data), ...$whereParams];

        $affected = $this->db->query($query)->bind($params)->execute();

        if ($affected === false) {
            throw new \RuntimeException('Could not update database rows');
        }

        return $affected;
    }

    public function updateStreamFields(
        int $userId,
        int $providerId,
        int $streamId,
        array $data,
        array $where = []
    ): int {
        $table = $this->tablePrefix . 'streams';
        $set = implode(', ', array_map(static fn ($column) => "{$column} = ?", array_keys($data)));
        [$scope, $params] = $this->buildWhereClause([
            new WhereClause('id', $streamId, ComparisonOperator::EQ),
            new WhereClause('u_id', $userId, ComparisonOperator::EQ),
            new WhereClause('p_id', $providerId, ComparisonOperator::EQ),
            ...$where,
        ]);

        $affected = $this->db->query("UPDATE {$table} SET {$set}, s_updated = s_updated{$scope}")
            ->bind([...array_values($data), ...$params])
            ->execute();
        if ($affected === false) {
            throw new \RuntimeException('Could not update stream');
        }

        return $affected;
    }

    public function delete(string $table, array $where): int
    {
        $fullTable = $this->tablePrefix ? "{$this->tablePrefix}{$table}" : $table;
        [$whereClause, $whereParams] = $this->buildWhereClause($where);

        $query = "DELETE FROM {$fullTable}{$whereClause}";

        if ($this->db->query($query)->bind($whereParams)->execute() === false) {
            throw new \RuntimeException('Could not delete database rows');
        }

        return 1;
    }

    public function usesAppProcedures(): bool
    {
        return $this->driver === 'mysql' && $this->tablePrefix === 'kptv_';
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

    public function execute_raw(string $query, array $params = [], bool $fetch = false): mixed
    {
        try {
            $this->db->query($query);
            if (!empty($params)) {
                $this->db->bind($params);
            }

            if (!$fetch) {
                $this->db->execute();
                return 0;
            }

            $results = $this->db->asArray()->many()->fetch();
            return empty($results) ? null : $results;
        } catch (\Exception $e) {
            if ($fetch) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * Keep fetch and reconciliation together when separate CLI runs share this database.
     */
    public function withProviderSyncLock(int $userId, int $providerId, callable $work): mixed
    {
        if ($this->driver !== 'mysql') {
            return $work();
        }

        $scope = json_encode([$this->schema, $this->tablePrefix, $userId, $providerId], JSON_THROW_ON_ERROR);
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
        // SQLite serializes writers when the sync clears its staged rows
        if ($this->driver !== 'mysql') {
            return;
        }

        $userId = (int)$provider['u_id'];
        $providerId = (int)$provider['id'];
        if ($this->usesAppProcedures()) {
            $locked = $this->call_proc('LockOwnedSyncProvider', [$userId, $providerId], fetch: true);
            $rows = $locked ? $this->call_proc('ListSyncProviders', [$userId, $providerId], fetch: true) : null;
        } else {
            $table = $this->tablePrefix . 'stream_providers';
            $rows = $this->db->query("SELECT * FROM {$table} WHERE id = ? AND u_id = ? FOR UPDATE")
                ->bind([$providerId, $userId])->asArray()->many()->fetch();
        }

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

    public function query(string $sql): Database
    {
        return $this->db->query($sql);
    }
}
