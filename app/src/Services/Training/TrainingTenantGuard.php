<?php
declare(strict_types=1);

namespace App\Services\Training;

use App\KMP\TenantMetadata;
use RuntimeException;

/**
 * Keeps a training rebuild from wiping a real tenant.
 */
final class TrainingTenantGuard
{
    /**
     * A tenant with at most this many members is new and may become a training tenant.
     */
    public const NEW_TENANT_MEMBER_LIMIT = 1;

    /**
     * Whether platform metadata marks the tenant as a training tenant.
     *
     * @param \App\KMP\TenantMetadata $tenant Tenant metadata
     * @return bool
     */
    public static function isTrainingTenant(TenantMetadata $tenant): bool
    {
        return ($tenant->tenantConfig['training']['enabled'] ?? false) === true;
    }

    /**
     * Refuse a rebuild that could overwrite real data.
     *
     * The target must be a training tenant already, or a new tenant with at most
     * one member. A successful rebuild marks the target as a training tenant.
     *
     * @param \App\KMP\TenantMetadata $source Tenant supplying configuration
     * @param \App\KMP\TenantMetadata $target Tenant to replace
     * @param int $targetMembers Members currently in the target tenant
     * @return void
     */
    public static function assertRebuildAllowed(
        TenantMetadata $source,
        TenantMetadata $target,
        int $targetMembers,
    ): void
    {
        $sameDatabase = $source->dbName === $target->dbName && $source->dbServer === $target->dbServer;
        if ($source->id === $target->id || $sameDatabase) {
            throw new RuntimeException('The source and training tenants must be different databases.');
        }
        if (!self::isTrainingTenant($target) && $targetMembers > self::NEW_TENANT_MEMBER_LIMIT) {
            throw new RuntimeException(sprintf(
                'Tenant "%s" has %d members and is not a training tenant. '
                . 'Rebuild only a new tenant or an existing training tenant.',
                $target->slug,
                $targetMembers,
            ));
        }
    }
}
