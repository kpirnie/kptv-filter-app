<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

use Kptv\IptvSync\KpDb;
use Kptv\IptvSync\Database\WhereClause;
use Kptv\IptvSync\Database\ComparisonOperator;
use Kptv\IptvSync\Database\OrderByClause;

class ProviderManager
{
    public function __construct(
        private readonly KpDb $db
    ) {
    }

    public function getProviders(?int $userId = null, ?int $providerId = null): array
    {
        if ($this->db->usesAppProcedures()) {
            return $this->db->call_proc('ListSyncProviders', [$userId, $providerId], fetch: true) ?? [];
        }

        $where = [];

        if ($userId !== null) {
            $where[] = new WhereClause('u_id', $userId, ComparisonOperator::EQ);
        }

        if ($providerId !== null) {
            $where[] = new WhereClause('id', $providerId, ComparisonOperator::EQ);
        }

        $providers = $this->db->get_all(
            table: 'stream_providers',
            where: empty($where) ? null : $where,
            order_by: [new OrderByClause('id')]
        );

        return $providers ?? [];
    }

    public function updateLastSynced(int $userId, int $providerId): void
    {
        $timestamp = date('Y-m-d H:i:s');
        if ($this->db->usesAppProcedures()) {
            $this->db->call_proc('RecordOwnedProviderSync', [$userId, $providerId, $timestamp]);
            return;
        }

        $this->db->update(
            table: 'stream_providers',
            where: [
                new WhereClause('u_id', $userId, ComparisonOperator::EQ),
                new WhereClause('id', $providerId, ComparisonOperator::EQ),
            ],
            data: ['sp_last_synced' => $timestamp]
        );
    }
}
