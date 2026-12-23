<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

use Kptv\IptvSync\KpDb;
use Kptv\IptvSync\Database\WhereClause;
use Kptv\IptvSync\Database\ComparisonOperator;
use Kptv\IptvSync\Database\OrderByClause;

class FilterManager
{
    private array $regexCache = [];
    private int $regexErrorCount = 0;
    private array $dropStats = [];
    private array $keptStats = [];
    private array $unmatchedIncludeStats = [];

    public function __construct(
        private readonly KpDb $db
    ) {}

    public function getFilters(int $userId): array
    {
        if ($this->db->usesAppProcedures()) {
            return $this->db->call_proc('ListActiveUserFilters', [$userId], fetch: true) ?? [];
        }

        $filters = $this->db->get_all(
            table: 'stream_filters',
            where: [
                new WhereClause('u_id', $userId, ComparisonOperator::EQ),
                new WhereClause('sf_active', 1, ComparisonOperator::EQ)
            ],
            order_by: [new OrderByClause('sf_type_id'), new OrderByClause('id')]
        );

        return $filters ?? [];
    }

    public function applyFilters(array $streams, array $filters): array
    {
        $this->clearCache();
        $this->dropStats = [];
        $this->keptStats = [];
        $this->unmatchedIncludeStats = [];

        $activeFilters = [];
        foreach ($filters as $filter) {
            $filter['sf_type_id'] = (int)$filter['sf_type_id'];
            $type = $filter['sf_type_id'];
            $pattern = $filter['sf_filter'];

            if ($type !== 0 && trim($pattern) === '') {
                continue;
            }

            if (in_array($type, [0, 2, 3, 4], true)) {
                $validation = $this->validatePattern($pattern);
                if (!$validation['valid']) {
                    $this->regexErrorCount++;
                    throw new \RuntimeException("Invalid regex in filter {$filter['id']}: {$validation['error']}");
                }
            }

            $activeFilters[] = $filter;
        }

        $filtered = [];
        $chunkSize = 1000;
        $chunks = array_chunk($streams, $chunkSize);

        foreach ($chunks as $chunk) {
            foreach ($chunk as $stream) {
                if ($this->shouldIncludeStream($stream, $activeFilters)) {
                    $typeId = (int)($stream['s_type_id'] ?? 0);
                    $this->keptStats[$typeId] = ($this->keptStats[$typeId] ?? 0) + 1;
                    $filtered[] = $stream;
                }
            }

            // Clear regex cache every chunk to free memory
            $this->regexCache = [];

            gc_collect_cycles();
        }

        return $filtered;
    }

    private function shouldIncludeStream(array $stream, array $filters): bool
    {
        $name = $stream['s_orig_name'] ?? '';
        $uri = $stream['s_stream_uri'] ?? '';
        $group = $stream['s_tvg_group'] ?? '';

        $hasIncludeFilter = false;
        $explicitlyIncluded = false;

        // Process all filters
        foreach ($filters as $f) {
            $filterType = $f['sf_type_id'];
            $filterValue = $f['sf_filter'];

            // Type 0: Always include (regex name)
            if ($filterType === 0) {
                $hasIncludeFilter = true;
                if ($this->matchesRegex($filterValue, $name, (int)$f['id'])) {
                    $explicitlyIncluded = true;
                }
            }

            // Type 1: Exclude (string name) - case-insensitive substring match
            if ($filterType === 1 && stripos($name, $filterValue) !== false) {
                return $this->recordDrop($stream, (int)$f['id']);
            }

            // Type 2: Exclude (regex name)
            if ($filterType === 2) {
                if ($this->matchesRegex($filterValue, $name, (int)$f['id'])) {
                    return $this->recordDrop($stream, (int)$f['id']);
                }
            }

            // Type 3: Exclude (regex stream URI)
            if ($filterType === 3) {
                if ($this->matchesRegex($filterValue, $uri, (int)$f['id'])) {
                    return $this->recordDrop($stream, (int)$f['id']);
                }
            }

            // Type 4: Exclude (regex group)
            if ($filterType === 4) {
                if ($this->matchesRegex($filterValue, $group, (int)$f['id'])) {
                    return $this->recordDrop($stream, (int)$f['id']);
                }
            }
        }

        // If there are include filters and stream wasn't explicitly included, exclude it
        if ($hasIncludeFilter && !$explicitlyIncluded) {
            $typeId = (int)($stream['s_type_id'] ?? 0);
            $this->unmatchedIncludeStats[$typeId] = ($this->unmatchedIncludeStats[$typeId] ?? 0) + 1;
            return false;
        }

        return true;
    }

    private function recordDrop(array $stream, int $filterId): bool
    {
        $typeId = (int)($stream['s_type_id'] ?? 0);
        $this->dropStats[$typeId][$filterId] = ($this->dropStats[$typeId][$filterId] ?? 0) + 1;

        return false;
    }

    /**
     * Match string against regex pattern with proper error handling and caching
     * 
     * @param string $pattern The regex pattern (without delimiters)
     * @param string $subject The string to match against
     * @param int $filterId Filter ID for error reporting
     * @return bool True if pattern matches
     */
    private function matchesRegex(string $pattern, string $subject, int $filterId): bool
    {
        if ($subject === '') {
            return false;
        }

        if (isset($this->regexCache[$pattern][$subject])) {
            return $this->regexCache[$pattern][$subject];
        }

        $result = @preg_match($this->wrapPattern($pattern), $subject);
        if ($result === false) {
            $this->regexErrorCount++;
            throw new \RuntimeException("Regex error in filter {$filterId}: " . preg_last_error_msg());
        }

        return $this->regexCache[$pattern][$subject] = $result === 1;
    }

    /**
     * Wrap pattern with delimiters if needed
     * 
     * @param string $pattern The regex pattern
     * @return string Pattern with delimiters and case-insensitive flag
     */
    private function wrapPattern(string $pattern): string
    {
        $pattern = trim($pattern);

        // choose a delimiter that leaves the stored PCRE escapes intact
        foreach (['/', '~', '#', '%', '!', '@', "\x01"] as $delimiter) {
            if (!str_contains($pattern, $delimiter)) {
                return $delimiter . $pattern . $delimiter . 'iu';
            }
        }

        throw new \InvalidArgumentException('No available delimiter for regex pattern');
    }

    public function getFilterStats(): array
    {
        return [
            'kept' => $this->keptStats,
            'dropped' => $this->dropStats,
            'unmatched_include' => $this->unmatchedIncludeStats,
        ];
    }

    /**
     * Clear the regex cache
     */
    public function clearCache(): void
    {
        $this->regexCache = [];
        $this->regexErrorCount = 0;
    }

    /**
     * Get regex cache statistics
     */
    public function getCacheStats(): array
    {
        return [
            'cache_size' => count($this->regexCache),
            'error_count' => $this->regexErrorCount
        ];
    }

    /**
     * Validate a regex pattern
     * 
     * @param string $pattern The pattern to validate
     * @return array ['valid' => bool, 'error' => string|null]
     */
    public function validatePattern(string $pattern): array
    {
        if (trim($pattern) === '') {
            return ['valid' => false, 'error' => 'Empty regex pattern'];
        }

        try {
            $result = @preg_match($this->wrapPattern($pattern), '');

            if ($result === false) {
                return [
                    'valid' => false,
                    'error' => preg_last_error_msg()
                ];
            }

            return [
                'valid' => true,
                'error' => null
            ];
        } catch (\Exception $e) {
            return [
                'valid' => false,
                'error' => $e->getMessage()
            ];
        }
    }
}
