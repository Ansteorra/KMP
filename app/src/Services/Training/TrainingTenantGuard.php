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
     * The target must already be a training tenant. The first rebuild of a new
     * tenant needs the explicit $newTrainingTenant confirmation, and the tenant may
     * have at most one member. A successful rebuild marks the target as a training
     * tenant, so routine resets can only ever replace training tenants.
     *
     * @param \App\KMP\TenantMetadata $source Tenant supplying configuration
     * @param \App\KMP\TenantMetadata $target Tenant to replace
     * @param int $targetMembers Members currently in the target tenant
     * @param bool $newTrainingTenant Operator confirmed a new tenant becomes a training tenant
     * @return void
     */
    public static function assertRebuildAllowed(
        TenantMetadata $source,
        TenantMetadata $target,
        int $targetMembers,
        bool $newTrainingTenant = false,
    ): void {
        $sameDatabase = strcasecmp($source->dbName, $target->dbName) === 0
            && strcasecmp($source->dbServer, $target->dbServer) === 0;
        if ($source->id === $target->id || strcasecmp($source->slug, $target->slug) === 0 || $sameDatabase) {
            throw new RuntimeException('The source and training tenants must be different databases.');
        }
        if (self::isTrainingTenant($source)) {
            throw new RuntimeException(sprintf('Source tenant "%s" is a training tenant.', $source->slug));
        }
        if (!in_array($target->status, ['active', 'suspended'], true)) {
            throw new RuntimeException(sprintf(
                'Tenant "%s" is %s; only an active or suspended tenant can be rebuilt.',
                $target->slug,
                $target->status,
            ));
        }
        if (self::isTrainingTenant($target)) {
            return;
        }
        if (!$newTrainingTenant) {
            throw new RuntimeException(sprintf(
                'Tenant "%s" is not a training tenant. For the first rebuild of a new, empty tenant, '
                . 'pass --new-training-tenant.',
                $target->slug,
            ));
        }
        if ($targetMembers > self::NEW_TENANT_MEMBER_LIMIT) {
            throw new RuntimeException(sprintf(
                'Tenant "%s" has %d members and is not a training tenant. Only a new tenant can become one.',
                $target->slug,
                $targetMembers,
            ));
        }
    }
}
