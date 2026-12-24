<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

use RuntimeException;

class Config
{
    private static ?self $instance = null;

    private function __construct(
        public readonly string $dbdriver,
        public readonly ?string $dbserver,
        public readonly ?int $dbport,
        public readonly string $dbuser,
        public readonly string $dbpassword,
        public readonly string $dbschema,
        public readonly string $dbpath,
        public readonly string $dbTblprefix,
        public readonly ?string $dbcharset,
        public readonly ?string $dbcollation
    ) {}

    public static function load(): self
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        // Read the configured file directly so CLI runs do not reuse cached settings.
        $appPath = defined('KPTV_PATH') ? rtrim(KPTV_PATH, '/') : dirname(__DIR__, 2);
        $configPath = defined('KPTV_CONFIG_PATH') ? KPTV_CONFIG_PATH : $appPath . '/config.json';
        if (!is_readable($configPath) || ($content = file_get_contents($configPath)) === false) {
            throw new RuntimeException('Could not read the application configuration file');
        }

        $config = json_decode($content, flags: JSON_THROW_ON_ERROR);
        if (!is_object($config->database ?? null)) {
            throw new RuntimeException('Database configuration not found in application config');
        }
        $dbConfig = $config->database;
        $port = $dbConfig->port ?? null;
        if ($port !== null && filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) === false) {
            throw new RuntimeException('Invalid database port in application config');
        }

        self::$instance = new self(
            dbdriver: $dbConfig->driver ?? 'sqlite',
            dbserver: $dbConfig->server ?? $dbConfig->host ?? null,
            dbport: $port === null ? null : (int)$port,
            dbuser: $dbConfig->username ?? '',
            dbpassword: $dbConfig->password ?? '',
            dbschema: $dbConfig->schema ?? $dbConfig->database ?? '',
            dbpath: $dbConfig->sqlite_path ?? $dbConfig->path ?? $appPath . '/database.sqlite',
            dbTblprefix: $dbConfig->tbl_prefix ?? 'kptv_',
            dbcharset: $dbConfig->charset ?? null,
            dbcollation: $dbConfig->collation ?? null
        );
        return self::$instance;
    }
}
