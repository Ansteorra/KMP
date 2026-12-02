<?php
declare(strict_types=1);

namespace App\Command;

use App\KMP\TenantMetadata;
use App\Services\Platform\PlatformAuditService;
use App\Services\Platform\TenantHostResolver;
use App\Services\Secrets\SecretStoreFactory;
use App\Services\TenantConnectionManager;
use App\Services\Training\TrainingTenantGuard;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use RuntimeException;

/**
 * Mark a freshly provisioned tenant as a disposable training tenant.
 */
class TrainingEnableCommand extends Command
{
    /**
     * Most members a tenant may hold before it can be marked for training.
     */
    private const MAX_EXISTING_MEMBERS = 1;

    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'training enable';
    }

    /**
     * @inheritDoc
     */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription(
                'Mark a newly provisioned tenant as a training tenant whose email goes only to the capture mailbox. '
                . 'Training tenants are wiped by `training rebuild`.',
            )
            ->addArgument('tenant', ['help' => 'Training tenant slug.', 'required' => true])
            ->addOption('yes', [
                'help' => 'Confirm that this tenant may be wiped by future training rebuilds.',
                'boolean' => true,
                'default' => false,
            ]);
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        try {
            if (!(bool)$args->getOption('yes')) {
                throw new RuntimeException('Pass --yes to confirm the tenant may be wiped by training rebuilds.');
            }
            /** @var \Cake\Database\Connection $platform */
            $platform = ConnectionManager::get('platform');
            $tenant = $this->tenant($platform, (string)$args->getArgument('tenant'));
            TrainingTenantGuard::assertMailCaptureConfigured();
            if (TrainingTenantGuard::isTrainingTenant($tenant) && TrainingTenantGuard::emailCaptured($tenant)) {
                $io->success(sprintf('Tenant %s is already a training tenant.', $tenant->slug));

                return self::CODE_SUCCESS;
            }
            if (!TrainingTenantGuard::isTrainingTenant($tenant)) {
                $this->assertDisposable($tenant);
            }

            $config = $tenant->tenantConfig;
            $config['training'] = ['enabled' => true];
            $config['email'] = ['mode' => TrainingTenantGuard::EMAIL_MODE];
            $platform->transactional(function (Connection $db) use ($tenant, $config): void {
                $db->update('tenants', [
                    'tenant_config' => json_encode($config, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    'modified_at' => gmdate('Y-m-d H:i:s'),
                ], ['id' => $tenant->id]);
                (new PlatformAuditService($db))->record(
                    'tenant.training_enabled',
                    null,
                    'tenant',
                    $tenant->id,
                    'Marked as a disposable training tenant from the CLI.',
                    ['slug' => $tenant->slug, 'email_mode' => TrainingTenantGuard::EMAIL_MODE],
                    false,
                    ['tenantId' => $tenant->id],
                );
            });
            TenantHostResolver::clearCache();
            $io->success(sprintf(
                'Tenant %s is now a training tenant; its email goes only to the capture mailbox. '
                . 'Run `bin/cake training rebuild`.',
                $tenant->slug,
            ));

            return self::CODE_SUCCESS;
        } catch (RuntimeException $e) {
            $io->err($e->getMessage());

            return self::CODE_ERROR;
        }
    }

    /**
     * @param \Cake\Database\Connection $platform Platform connection
     * @param string $slug Tenant slug
     * @return \App\KMP\TenantMetadata
     */
    private function tenant(Connection $platform, string $slug): TenantMetadata
    {
        $row = $platform->execute('SELECT * FROM tenants WHERE slug = :slug LIMIT 1', ['slug' => $slug])
            ->fetch('assoc');
        if (!is_array($row)) {
            throw new RuntimeException(sprintf('Tenant "%s" was not found.', $slug));
        }

        return TenantMetadata::fromPlatformRow($row);
    }

    /**
     * Refuse to mark a tenant that already holds real people.
     *
     * @param \App\KMP\TenantMetadata $tenant Tenant metadata
     * @return void
     */
    private function assertDisposable(TenantMetadata $tenant): void
    {
        $manager = new TenantConnectionManager(SecretStoreFactory::fromConfig());
        $count = $manager->withTenant($tenant, function (): int {
            /** @var \Cake\Database\Connection $db */
            $db = ConnectionManager::get('default');

            return (int)$db->execute('SELECT COUNT(*) FROM members')->fetchColumn(0);
        });
        if ($count > self::MAX_EXISTING_MEMBERS) {
            throw new RuntimeException(sprintf(
                'Tenant %s already has %d members. Only a newly provisioned tenant can become a training tenant.',
                $tenant->slug,
                $count,
            ));
        }
    }
}
