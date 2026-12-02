<?php
declare(strict_types=1);

namespace App\Services\Training;

use App\KMP\TenantMetadata;
use App\Services\MailCapture;
use InvalidArgumentException;
use RuntimeException;

/**
 * Safety rules that keep training rebuilds away from real kingdom data and
 * keep training mail in the capture mailbox.
 */
final class TrainingTenantGuard
{
    /**
     * Email mode every training tenant stores.
     */
    public const EMAIL_MODE = 'capture';

    /**
     * Whether platform metadata marks the tenant as a disposable training tenant.
     *
     * @param \App\KMP\TenantMetadata $tenant Tenant metadata
     * @return bool
     */
    public static function isTrainingTenant(TenantMetadata $tenant): bool
    {
        return self::isTrainingConfig($tenant->tenantConfig);
    }

    /**
     * Whether a stored tenant_config marks a training tenant.
     *
     * @param array<string, mixed> $config Tenant configuration
     * @return bool
     */
    public static function isTrainingConfig(array $config): bool
    {
        return ($config['training']['enabled'] ?? false) === true;
    }

    /**
     * Whether the tenant stores the capture email mode.
     *
     * @param \App\KMP\TenantMetadata $tenant Tenant metadata
     * @return bool
     */
    public static function emailCaptured(TenantMetadata $tenant): bool
    {
        return strtolower(trim((string)($tenant->tenantConfig['email']['mode'] ?? ''))) === self::EMAIL_MODE;
    }

    /**
     * Refuse training setup when this deployment has no capture mailbox.
     *
     * @return void
     */
    public static function assertMailCaptureConfigured(): void
    {
        if (!MailCapture::isConfigured()) {
            throw new RuntimeException(
                'Training tenants send mail only to a capture mailbox. '
                . 'Set KMP_MAIL_CAPTURE_SMTP_HOST (for example, the Mailpit SMTP host) first.',
            );
        }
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
        if (!self::emailCaptured($target)) {
            throw new RuntimeException(sprintf(
                'Training tenant "%s" must have email mode "capture". Run `bin/cake training enable %s` again.',
                $target->slug,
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

    /**
     * Keep the training marker when an administrator saves tenant configuration.
     *
     * Configuration forms rebuild tenant_config from form fields, which would
     * otherwise drop the marker and let a training tenant send real mail.
     *
     * @param array<string, mixed> $storedConfig Raw stored tenant_config
     * @param array<string, mixed> $newConfig Configuration built from the form
     * @return array<string, mixed>
     */
    public static function preserveOnConfigChange(array $storedConfig, array $newConfig): array
    {
        if (!self::isTrainingConfig($storedConfig)) {
            return $newConfig;
        }
        $mode = strtolower(trim((string)($newConfig['email']['mode'] ?? 'default')));
        if ($mode !== self::EMAIL_MODE) {
            throw new InvalidArgumentException('Training tenants must keep email mode Capture.');
        }
        $newConfig['training'] = $storedConfig['training'];

        return $newConfig;
    }
}
