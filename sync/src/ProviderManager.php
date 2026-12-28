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

    public function updateLastSynced(array $provider): void
    {
        $this->db->transaction();
        try {
            $this->db->lockSyncProvider($provider);
            $this->db->call_proc('RecordOwnedProviderSync', [
                (int)$provider['u_id'],
                (int)$provider['id'],
                date('Y-m-d H:i:s'),
            ]);
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
    }
}
