<?php
declare(strict_types=1);

namespace App\Services\Training;

use App\KMP\TenantMetadata;
use RuntimeException;

/**
 * Safety rules that keep training rebuilds away from real kingdom data.
 */
final class TrainingTenantGuard
{
    /**
     * Whether platform metadata marks the tenant as a disposable training tenant.
     *
     * @param \App\KMP\TenantMetadata $tenant Tenant metadata
     * @return bool
     */
    public static function isTrainingTenant(TenantMetadata $tenant): bool
    {
        return ($tenant->tenantConfig['training']['enabled'] ?? false) === true;
    }

    /**
     * Whether outbound email is disabled for the tenant.
     *
     * @param \App\KMP\TenantMetadata $tenant Tenant metadata
     * @return bool
     */
    public static function emailDisabled(TenantMetadata $tenant): bool
    {
        return strtolower(trim((string)($tenant->tenantConfig['email']['mode'] ?? ''))) === 'disabled';
    }

    /**
     * Refuse any rebuild that could overwrite or copy from the wrong tenant.
     *
     * @param \App\KMP\TenantMetadata $source Production tenant supplying configuration
     * @param \App\KMP\TenantMetadata $target Training tenant to replace
     * @return void
     */
    public static function assertRebuildAllowed(TenantMetadata $source, TenantMetadata $target): void
    {
        $sameDatabase = $source->dbName === $target->dbName && $source->dbServer === $target->dbServer;
        if ($source->id === $target->id || $sameDatabase) {
            throw new RuntimeException('The source and training tenants must be different databases.');
        }
        if (!self::isTrainingTenant($target)) {
            throw new RuntimeException(sprintf(
                'Tenant "%s" is not marked as a training tenant. Run `bin/cake training enable %s` first.',
                $target->slug,
                $target->slug,
            ));
        }
        if (!self::emailDisabled($target)) {
            throw new RuntimeException(sprintf(
                'Training tenant "%s" must have email mode "disabled" so practice actions never send mail.',
                $target->slug,
            ));
        }
        if (self::isTrainingTenant($source)) {
            throw new RuntimeException('The configuration source must be a real (non-training) tenant.');
        }
        if ($source->status !== 'active') {
            throw new RuntimeException(sprintf('Source tenant "%s" must be active.', $source->slug));
        }
        if (!in_array($target->status, ['active', 'suspended'], true)) {
            throw new RuntimeException(sprintf('Training tenant "%s" must be active or suspended.', $target->slug));
        }
    }
}
