<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

use Kptv\IptvSync\KpDb;

class ProviderManager
{
    public function __construct(
        private readonly KpDb $db
    ) {
    }

    public function getProviders(?int $userId = null, ?int $providerId = null): array
    {
        return $this->db->call_proc('ListSyncProviders', [$userId, $providerId], fetch: true) ?? [];
    }

    public function updateLastSynced(int $userId, int $providerId): void
    {
        $timestamp = date('Y-m-d H:i:s');
        $this->db->call_proc('RecordOwnedProviderSync', [$userId, $providerId, $timestamp]);
    }
}
