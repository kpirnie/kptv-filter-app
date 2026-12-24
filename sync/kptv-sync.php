<?php

declare(strict_types=1);

ini_set('memory_limit', '4096M');

// Ensure CLI-only execution
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('This script can only be run from the command line.');
}

// Set up the application path
$appPath = dirname(__FILE__, 2) . '/';

// Define KPTV_PATH for the main application
if (!defined('KPTV_PATH')) {
    define('KPTV_PATH', $appPath . '/');
}

// Include the main application's autoloader
require_once $appPath . '/vendor/autoload.php';

// Use the main app's KPT class for configuration
use Kptv\IptvSync\KpDb;
use Kptv\IptvSync\ProviderManager;
use Kptv\IptvSync\SyncEngine;
use Kptv\IptvSync\MissingChecker;
use Kptv\IptvSync\FixupEngine;
use Kptv\IptvSync\EpisodeSync;
use Kptv\IptvSync\GroupBackfill;

class IptvSyncApp
{
    private KpDb $db;
    private ProviderManager $providerManager;
    private SyncEngine $syncEngine;
    private MissingChecker $missingChecker;
    private FixupEngine $fixupEngine;
    private EpisodeSync $episodeSync;
    private GroupBackfill $groupBackfill;

    public function __construct(array $ignoreFields = [], bool $checkAll = false, bool $force = false)
    {
        // Get database configuration from main app config file directly
        // to avoid any caching issues
        $configPath = KPTV_PATH . 'config.json';

        if (!file_exists($configPath)) {
            throw new RuntimeException('Configuration file not found: ' . $configPath);
        }

        $config = json_decode(file_get_contents($configPath));

        if (!$config || !isset($config->database)) {
            throw new RuntimeException('Database configuration not found in application config');
        }

        $dbConfig = $config->database;

        $driver = $dbConfig->driver ?? 'sqlite';
        $database = $driver === 'sqlite'
            ? ($dbConfig->sqlite_path ?? $dbConfig->path ?? KPTV_PATH . 'database.sqlite')
            : ($dbConfig->schema ?? '');

        $this->db = new KpDb(
            normalizedDriver: $driver,
            host: $dbConfig->server ?? '',
            port: (int) ($dbConfig->port ?? 0),
            database: $database,
            user: $dbConfig->username ?? '',
            password: $dbConfig->password ?? '',
            table_prefix: $dbConfig->tbl_prefix ?? 'kptv_',
            pool_size: 10,
            chunk_size: 1000
        );

        $this->providerManager = new ProviderManager($this->db);
        $this->syncEngine = new SyncEngine($this->db, []);
        $this->missingChecker = new MissingChecker($this->db, $checkAll);
        $this->fixupEngine = new FixupEngine($this->db, $ignoreFields);
        $this->episodeSync = new EpisodeSync($this->db, $force);
        $this->groupBackfill = new GroupBackfill($this->db);
    }

    public function runSync(?int $userId, ?int $providerId, array $batches): int
    {
        $providers = $this->providerManager->getProviders($userId, $providerId);

        if (empty($providers)) {
            echo "No providers found\n";
            return $userId === null && $providerId === null ? 0 : 1;
        }

        $totalSynced = 0;
        $totalErrors = 0;

        foreach ($providers as $provider) {
            echo "Syncing provider {$provider['id']} - {$provider['sp_name']}\n";
            $providerFailed = false;

            foreach ($batches as $type => $label) {
                try {
                    echo "Syncing {$label} streams...\n";
                    $totalSynced += $this->syncEngine->syncProvider($provider, $type);
                } catch (\Exception $e) {
                    $providerFailed = true;
                    $totalErrors++;
                    echo "Error syncing {$label} for provider {$provider['id']}: {$e->getMessage()}\n";
                }
            }

            if (!$providerFailed) {
                try {
                    $this->providerManager->updateLastSynced((int)$provider['u_id'], (int)$provider['id']);
                } catch (\Exception $e) {
                    $totalErrors++;
                    echo "Could not record last sync for provider {$provider['id']}: {$e->getMessage()}\n";
                }
            }

            // Force garbage collection at the end of each iteration
            gc_collect_cycles();
        }

        echo str_repeat('=', 60) . "\n";
        echo "SYNC COMPLETE\n";
        echo str_repeat('=', 60) . "\n";
        echo "Providers processed: " . count($providers) . "\n";
        echo "Streams synced: {$totalSynced}\n";
        echo "Errors: {$totalErrors}\n";
        echo str_repeat('=', 60) . "\n\n";
        return $totalErrors > 0 ? 1 : 0;
    }

    public function runEpisodes(?int $userId = null, ?int $providerId = null): int
    {
        $providers = $this->providerManager->getProviders($userId, $providerId);

        if (empty($providers)) {
            echo "No providers found\n";
            return $userId === null && $providerId === null ? 0 : 1;
        }

        $totalEpisodes = 0;
        $totalErrors = 0;

        foreach ($providers as $provider) {
            try {
                echo "Syncing episodes for provider {$provider['id']} - {$provider['sp_name']}\n";
                $result = $this->episodeSync->syncProvider($provider);
                $totalEpisodes += $result['episodes'];
                $totalErrors += $result['errors'];
            } catch (\Exception $e) {
                $totalErrors++;
                echo "Error syncing episodes for provider {$provider['id']}: {$e->getMessage()}\n";
            }

            gc_collect_cycles();
        }

        echo str_repeat('=', 60) . "\n";
        echo "EPISODE SYNC COMPLETE\n";
        echo str_repeat('=', 60) . "\n";
        echo "Providers processed: " . count($providers) . "\n";
        echo "Episodes synced: {$totalEpisodes}\n";
        echo "Errors: {$totalErrors}\n";
        echo str_repeat('=', 60) . "\n\n";
        return $totalErrors > 0 ? 1 : 0;
    }

    public function runRegroup(?int $userId = null, ?int $providerId = null, bool $skipVod = false): int
    {
        $providers = $this->providerManager->getProviders($userId, $providerId);

        if (empty($providers)) {
            echo "No providers found\n";
            return $userId === null && $providerId === null ? 0 : 1;
        }

        $totalUpdated = 0;
        $totalErrors = 0;

        foreach ($providers as $provider) {
            try {
                echo "Backfilling groups for provider {$provider['id']} - {$provider['sp_name']}\n";
                $totalUpdated += $this->groupBackfill->backfillProvider($provider, $skipVod);
            } catch (\Exception $e) {
                $totalErrors++;
                echo "Error backfilling provider {$provider['id']}: {$e->getMessage()}\n";
            }

            gc_collect_cycles();
        }

        echo str_repeat('=', 60) . "\n";
        echo "GROUP BACKFILL COMPLETE\n";
        echo str_repeat('=', 60) . "\n";
        echo "Providers processed: " . count($providers) . "\n";
        echo "Groups updated: {$totalUpdated}\n";
        echo "Errors: {$totalErrors}\n";
        echo str_repeat('=', 60) . "\n\n";
        return $totalErrors > 0 ? 1 : 0;
    }

    public function runTestMissing(?int $userId = null, ?int $providerId = null): int
    {
        $providers = $this->providerManager->getProviders($userId, $providerId);

        if (empty($providers)) {
            echo "No providers found\n";
            return $userId === null && $providerId === null ? 0 : 1;
        }

        $totalMissing = 0;

        $totalErrors = 0;

        foreach ($providers as $provider) {
            try {
                echo "Checking provider {$provider['id']} - {$provider['sp_name']}\n";
                $missing = $this->missingChecker->checkProvider($provider);
                $totalMissing += count($missing);
                echo sprintf("Found %s missing streams\n", number_format(count($missing)));
            } catch (\Exception $e) {
                $totalErrors++;
                echo "Error checking provider {$provider['id']}: {$e->getMessage()}\n";
            }

            gc_collect_cycles();
        }

        echo str_repeat('=', 60) . "\n";
        echo "MISSING CHECK COMPLETE\n";
        echo str_repeat('=', 60) . "\n";
        echo "Providers checked: " . count($providers) . "\n";
        echo "Missing streams: {$totalMissing}\n";
        echo "Errors: {$totalErrors}\n";
        echo str_repeat('=', 60) . "\n\n";
        return $totalErrors > 0 ? 1 : 0;
    }

    public function runFixup(?int $userId = null, ?int $providerId = null): int
    {
        $providers = $this->providerManager->getProviders($userId, $providerId);

        if (empty($providers)) {
            echo "No providers found\n";
            return $userId === null && $providerId === null ? 0 : 1;
        }

        // Get unique user IDs from providers
        $userIds = array_unique(array_column($providers, 'u_id'));

        $totalFixed = 0;

        $totalErrors = 0;

        foreach ($userIds as $uid) {
            try {
                echo "Fixing up streams for user {$uid}\n";
                $count = $this->fixupEngine->fixupProvider(['u_id' => $uid, 'id' => $providerId]);
                $totalFixed += $count;
            } catch (\Exception $e) {
                $totalErrors++;
                echo "Error fixing user {$uid}: {$e->getMessage()}\n";
            }

            gc_collect_cycles();
        }

        echo str_repeat('=', 60) . "\n";
        echo "FIXUP COMPLETE\n";
        echo str_repeat('=', 60) . "\n";
        echo "Users processed: " . count($userIds) . "\n";
        echo "Records fixed: {$totalFixed}\n";
        echo "Errors: {$totalErrors}\n";
        echo str_repeat('=', 60) . "\n\n";
        return $totalErrors > 0 ? 1 : 0;
    }


    public function runCleanup(?int $userId, ?int $providerId): int
    {
        echo "Removing orphaned records...\n";
        $result = $this->db->call_proc('CleanupStreamsScoped', [$userId, $providerId], fetch: true);
        $counts = $result[0] ?? null;

        if ($counts === null) {
            throw new \RuntimeException('Cleanup did not return removal counts');
        }

        echo str_repeat('=', 60) . "\n";
        echo "CLEANUP COMPLETE\n";
        printf("Orphaned streams: %d\n", $counts['streams']);
        printf("Orphaned episodes: %d\n", $counts['episodes']);
        printf("Orphaned missing records: %d\n", $counts['missing']);
        printf("Orphaned staging rows: %d\n", $counts['staging']);
        echo str_repeat('=', 60) . "\n\n";
        return 0;
    }
}


function printHelp(): void
{
    echo <<<HELP
IPTV Provider Sync - PHP 8.4

Usage: php kptv-sync.php <action> [options]

Actions:
  sync          Sync streams from providers (updates only s_orig_name and s_stream_uri)
  testmissing   Check for missing streams
  fixup         Run metadata fixup (propagates metadata across matching streams)
  cleanup       Remove orphaned streams, episodes, missing records, and staging rows
  episodes      Fetch season/episode data for active series (Xtreme Codes only)
  regroup       Backfill s_tvg_group on existing streams from the provider

Options:
  --user-id <id>        Filter by user ID
  --provider-id <id>    Filter by provider ID
  --debug               Include a stack trace for fatal errors
  --check-all           Check all streams including inactive (testmissing only)
  --ignore <fields>     Fields to ignore during fixup (comma-separated)
                        Available: tvg_id, logo, tvg_group, guide, name, channel
  --force               Refresh all episode data, ignoring last_modified (episodes only)
  --sync-ls             Sync Live (including 24/7) and Series, the default
  --live-only           Sync Live and 24/7 only
  --series-only         Sync Series only
  --vod-only            Sync VOD only
  --skip-vod            Skip VOD streams and categories (regroup only)
  --help                Show this help

Examples:
  php kptv-sync.php sync
  php kptv-sync.php sync --user-id 1
  php kptv-sync.php sync --provider-id 32
  php kptv-sync.php testmissing
  php kptv-sync.php testmissing --check-all
  php kptv-sync.php fixup
  php kptv-sync.php fixup --ignore logo,channel
  php kptv-sync.php cleanup --provider-id 32
  php kptv-sync.php episodes
  php kptv-sync.php episodes --provider-id 32 --force
  php kptv-sync.php regroup
  php kptv-sync.php regroup --provider-id 32 --skip-vod

HELP;
}

// Main execution
try {
    // Manually parse arguments to support options anywhere in the command line
    $action = null;
    $options = [];
    $syncModes = [
        '--sync-ls' => [0 => 'Live', 10 => 'Series'],
        '--live-only' => [0 => 'Live'],
        '--series-only' => [10 => 'Series'],
        '--vod-only' => [4 => 'VOD'],
    ];

    for ($i = 1; $i < count($argv); $i++) {
        $arg = $argv[$i];

        if ($arg === '--help') {
            $options['help'] = true;
        } elseif ($arg === '--debug') {
            $options['debug'] = true;
        } elseif ($arg === '--check-all') {
            $options['check-all'] = true;
        } elseif ($arg === '--user-id' && isset($argv[$i + 1])) {
            $options['user-id'] = $argv[++$i];
        } elseif ($arg === '--force') {
            $options['force'] = true;
        } elseif ($arg === '--skip-vod') {
            $options['skip-vod'] = true;
        } elseif (isset($syncModes[$arg])) {
            $options['sync-modes'][$arg] = true;
        } elseif ($arg === '--provider-id' && isset($argv[$i + 1])) {
            $options['provider-id'] = $argv[++$i];
        } elseif ($arg === '--ignore' && isset($argv[$i + 1])) {
            $options['ignore'] = $argv[++$i];
        } elseif ($arg !== '' && $arg[0] !== '-' && $action === null) {
            $action = $arg;
        } else {
            echo "Error: Unexpected argument '{$arg}'\n";
            exit(1);
        }
    }

    if (isset($options['help']) || $action === null) {
        printHelp();
        exit(0);
    }

    $validActions = ['sync', 'testmissing', 'fixup', 'cleanup', 'episodes', 'regroup'];
    if (!in_array($action, $validActions, true)) {
        echo "Error: Invalid action '{$action}'\n\n";
        printHelp();
        exit(1);
    }

    $checkAll = isset($options['check-all']);
    foreach (['user-id', 'provider-id'] as $flag) {
        if (isset($options[$flag])) {
            $id = filter_var($options[$flag], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                throw new \InvalidArgumentException("--{$flag} requires a positive integer");
            }
            $options[$flag] = $id;
        }
    }
    $userId = $options['user-id'] ?? null;
    $providerId = $options['provider-id'] ?? null;
    $force = isset($options['force']);
    $selectedModes = array_keys($options['sync-modes'] ?? []);
    if (count($selectedModes) > 1 || ($selectedModes && $action !== 'sync')) {
        echo "Error: Select one sync mode and use it with the sync action\n";
        exit(1);
    }
    $batches = $syncModes[$selectedModes[0] ?? '--sync-ls'];
    $skipVod = isset($options['skip-vod']);
    $actionOptions = ['skip-vod' => 'regroup', 'ignore' => 'fixup', 'check-all' => 'testmissing', 'force' => 'episodes'];
    foreach ($actionOptions as $flag => $requiredAction) {
        if (isset($options[$flag]) && $action !== $requiredAction) {
            throw new \InvalidArgumentException("--{$flag} only applies to {$requiredAction}");
        }
    }

    // Process ignore fields (only applies to fixup)
    $ignoreFields = [];
    if (isset($options['ignore'])) {
        $ignoreFields = array_map('trim', explode(',', $options['ignore']));
        $validIgnoreFields = ['tvg_id', 'logo', 'tvg_group', 'guide', 'name', 'channel'];
        $invalidFields = array_diff($ignoreFields, $validIgnoreFields);
        if (!empty($invalidFields)) {
            echo "Error: Invalid ignore fields: " . implode(', ', $invalidFields) . "\n";
            exit(1);
        }
    }

    if ($ignoreFields) {
        echo "Ignoring fields: " . implode(', ', $ignoreFields) . "\n";
    }

    if ($checkAll) {
        echo "Checking all streams (including inactive)\n";
    }

    $app = new IptvSyncApp($ignoreFields, $checkAll, $force);
    exit(match ($action) {
        'sync' => $app->runSync($userId, $providerId, $batches),
        'episodes' => $app->runEpisodes($userId, $providerId),
        'testmissing' => $app->runTestMissing($userId, $providerId),
        'fixup' => $app->runFixup($userId, $providerId),
        'cleanup' => $app->runCleanup($userId, $providerId),
        'regroup' => $app->runRegroup($userId, $providerId, $skipVod),
    });
} catch (\Throwable $e) {
    echo "Fatal error: {$e->getMessage()}\n";
    if (isset($options['debug']) && $options['debug']) {
        foreach ($e->getTrace() as $index => $frame) {
            $location = isset($frame['file']) ? $frame['file'] . ':' . ($frame['line'] ?? 0) : '[internal]';
            $function = ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'];
            echo "#{$index} {$location} {$function}()\n";
        }
    }
    exit(1);
}
