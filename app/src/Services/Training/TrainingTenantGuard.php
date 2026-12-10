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
     * A tenant with at most this many members, besides the seeded administrator, is new and may
     * become a training tenant. Platform Admin adds one: the tenant super user.
     */
    public const NEW_TENANT_MEMBER_LIMIT = 1;

    /**
     * The administrator every provisioned tenant gets from its seeds. It does not count as a member.
     */
    public const SEEDED_ADMIN_EMAIL = 'admin@test.com';

    /**
     * The roster of the seeded administrator's warrant, which does not count as a record.
     */
    public const SEEDED_ADMIN_WARRANT_ROSTER = 'System Admin Warrant Set';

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
     * Whether the tenant was created for training (Platform Admin's Training tenant option, or
     * `tenant provision --training`). Provisioning writes this only when it creates the tenant.
     *
     * @param \App\KMP\TenantMetadata $tenant Tenant metadata
     * @return bool
     */
    public static function isProvisionedForTraining(TenantMetadata $tenant): bool
    {
        return ($tenant->tenantConfig['training']['provisioned'] ?? false) === true;
    }

    /**
     * Refuse a rebuild that could overwrite real data.
     *
     * The target must already be a training tenant. The first rebuild of a new
     * tenant needs a record that it was created for training, the explicit
     * $newTrainingTenant confirmation, at most one member, and no gatherings,
     * documents, warrants, officers or recommendations. The seeded administrator and
     * its warrant are not counted. The first rebuild marks the
     * target as a training tenant before replacing it, so routine resets can only
     * ever replace training tenants and a failed first rebuild can be retried.
     *
     * @param \App\KMP\TenantMetadata $source Tenant supplying configuration
     * @param \App\KMP\TenantMetadata $target Tenant to replace
     * @param int $targetMembers Members in the target tenant, not counting the seeded administrator
     * @param bool $newTrainingTenant Operator confirmed a new tenant becomes a training tenant
     * @param int $targetRecords Rows in the target's activity tables, not counting the seeded administrator's warrant
     * @return void
     */
    public static function assertRebuildAllowed(
        TenantMetadata $source,
        TenantMetadata $target,
        int $targetMembers,
        bool $newTrainingTenant = false,
        int $targetRecords = 0,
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
        if (!self::isProvisionedForTraining($target)) {
            throw new RuntimeException(sprintf(
                'Tenant "%s" was not created for training. Only a tenant provisioned with the Training tenant '
                . 'option (or `tenant provision --training`) can become one.',
                $target->slug,
            ));
        }
        if ($targetMembers > self::NEW_TENANT_MEMBER_LIMIT) {
            throw new RuntimeException(sprintf(
                'Tenant "%s" has %d members besides the seeded administrator and is not a training tenant. '
                . 'Only a new tenant can become one.',
                $target->slug,
                $targetMembers,
            ));
        }
        if ($targetRecords > 0) {
            throw new RuntimeException(sprintf(
                'Tenant "%s" already has gatherings, documents, officers, warrants or recommendations and is '
                . 'not a training tenant. Only a new tenant can become one.',
                $target->slug,
            ));
        }
    }
}
