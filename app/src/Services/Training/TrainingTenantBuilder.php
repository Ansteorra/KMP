<?php
declare(strict_types=1);

namespace App\Services\Training;

use App\Application;
use App\KMP\TenantMetadata;
use App\Model\Behavior\PublicIdBehavior;
use App\Services\BackupSchemaManifestService;
use App\Services\BackupService;
use App\Services\Cache\TenantCacheClearer;
use App\Services\Platform\PostgresTenantMigrationLockManager;
use App\Services\Platform\TenantHostResolver;
use App\Services\Platform\TenantLifecycleService;
use App\Services\RestoreStatusService;
use App\Services\TenantConnectionManager;
use App\Services\WorkflowEngine\TriggerDispatcher;
use Awards\Services\RecommendationSubmissionService;
use Cake\Core\Container;
use Cake\Core\Plugin;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use DateTimeImmutable;
use DateTimeZone;
use Officers\Services\OfficerManagerInterface;
use RuntimeException;
use Throwable;

/**
 * Rebuild a disposable training tenant from production configuration.
 *
 * Production supplies every table in {@see TrainingConfigCatalog} with its
 * original ids, so roles, permissions, offices, activities, gathering types,
 * awards, and workflows behave exactly as they do for the real kingdom. All
 * people and activity are replaced with the committed persona seed plus
 * generated events, recommendations, and warrant requests dated from the
 * rebuild day. The target is suspended while it is replaced.
 */
class TrainingTenantBuilder
{
    public const DEFAULT_SEED_PATH = ROOT . DS . 'resources' . DS . 'training' . DS . 'training-seed.json';

    private const SYSTEM_ACTOR_KEY = 'admin';

    /**
     * Tables a newly provisioned tenant leaves empty; rows here mean the tenant is in use.
     */
    private const REAL_ACTIVITY_TABLES = [
        'gatherings',
        'documents',
        'warrants',
        'officers_officers',
        'awards_recommendations',
    ];

    /**
     * @var list<string>
     */
    private array $warnings = [];

    /**
     * @var array<string, int>
     */
    private array $counts = [];

    /**
     * @var callable(string):void|null
     */
    private $reporter;

    private ?Container $container = null;

    /**
     * @param \Cake\Database\Connection $platform Platform metadata connection
     * @param \App\Services\TenantConnectionManager $tenants Tenant connection manager
     * @param callable(string):void|null $reporter Progress output
     */
    public function __construct(
        private readonly Connection $platform,
        private readonly TenantConnectionManager $tenants,
        ?callable $reporter = null,
    ) {
        $this->reporter = $reporter;
    }

    /**
     * Replace the training tenant's data.
     *
     * @param string $sourceSlug Production tenant slug
     * @param string $targetSlug Training tenant slug
     * @param \App\Services\Training\TrainingRebuildOptions $options Rebuild options
     * @return array{counts: array<string, int>, warnings: list<string>}
     */
    public function rebuild(string $sourceSlug, string $targetSlug, TrainingRebuildOptions $options): array
    {
        $this->warnings = [];
        $this->counts = [];
        $source = $this->tenant($sourceSlug);
        $target = $this->tenant($targetSlug);
        [$targetMembers, $targetRecords] = $this->tenants->withTenant($target, fn(): array => $this->targetSize());
        TrainingTenantGuard::assertRebuildAllowed(
            $source,
            $target,
            $targetMembers,
            $options->newTrainingTenant,
            $targetRecords,
        );
        $seed = TrainingSeed::load($options->seedPath);

        $this->report(sprintf('Reading production configuration from %s.', $source->slug));
        $snapshot = $this->tenants->withTenant($source, fn(): array => $this->snapshotSource());
        $this->report(sprintf(
            'Captured %d configuration rows from %d tables.',
            $snapshot['row_count'],
            count(TrainingConfigCatalog::TABLES),
        ));

        if ($options->dryRun) {
            $this->report('Dry run: the training tenant was not changed.');

            return ['counts' => ['config_rows' => $snapshot['row_count']], 'warnings' => $this->warnings];
        }

        $lifecycle = new TenantLifecycleService($this->platform);
        $reason = sprintf('Training rebuild from %s as of %s', $source->slug, $options->asOf->format('Y-m-d'));
        if ($target->status === 'active') {
            $lifecycle->transition($target->id, 'suspended', null, $reason, ['tenantId' => $target->id]);
        }
        $suspended = $this->tenant($targetSlug);
        if ($suspended->id !== $target->id) {
            throw new RuntimeException(sprintf(
                'Tenant "%s" changed during the rebuild; nothing was replaced.',
                $targetSlug,
            ));
        }

        try {
            $this->tenants->withTenant($suspended, function () use (
                $snapshot,
                $seed,
                $options,
                $suspended,
                $source,
                $target,
                $lifecycle,
                $reason,
            ): void {
                $status = new RestoreStatusService();
                if (!$status->acquireLock(['message' => 'Training tenant rebuild in progress.'], 1800)) {
                    throw new RuntimeException('Another restore or rebuild holds the training tenant lock.');
                }
                /** @var \Cake\Database\Connection $connection */
                $connection = ConnectionManager::get('default');
                $migrationLock = null;
                // markCompleted() and markFailed() delete the restore lock. Nothing deletes it again, since by
                // then it could belong to another rebuild.
                try {
                    // The same advisory lock as `tenant migrate`, so a release cannot migrate this tenant mid-rebuild.
                    $migrationLock = (new PostgresTenantMigrationLockManager())->acquire($connection, $suspended);
                    if (!$migrationLock->acquired) {
                        throw new RuntimeException('A tenant migration is running for the training tenant; try again.');
                    }
                    $this->assertSnapshotIsCurrent($snapshot);
                    if (!TrainingTenantGuard::isTrainingTenant($suspended)) {
                        // Count again now that the tenant is suspended, so a write made while it was still
                        // active cannot slip past the first-conversion check.
                        [$members, $records] = $this->targetSize();
                        TrainingTenantGuard::assertRebuildAllowed(
                            $source,
                            $suspended,
                            $members,
                            $options->newTrainingTenant,
                            $records,
                        );
                    }
                    // Mark it before replacing anything, so a failed first rebuild can be retried as a reset.
                    $this->markTrainingTenant($suspended->id);
                    $this->report('Replacing training data with production configuration.');
                    (new BackupService('default'))->importLogicalArchive(
                        $this->archive($snapshot, $seed),
                        null,
                        ['cacheTenant' => $suspended],
                    );
                    $this->repinProductionCatalog($snapshot);
                    $this->populate($seed, $options);
                    $cache = TenantCacheClearer::clearWithReport($suspended);
                    if ($cache['failed'] !== []) {
                        $this->warn(sprintf(
                            'Cached data in %s could not be cleared; pages may show old values until it expires',
                            implode(', ', $cache['failed']),
                        ));
                    }
                    // Still under the migration lock, so a release cannot migrate the tenant in between.
                    $this->platform->update('tenants', [
                        'schema_version' => $source->schemaVersion,
                        'modified_at' => gmdate('Y-m-d H:i:s'),
                    ], ['id' => $target->id]);
                    TenantHostResolver::clearCache();
                    $lifecycle->transition($target->id, 'active', null, $reason, ['tenantId' => $target->id]);
                    $status->markCompleted('Training tenant rebuilt.');
                } catch (Throwable $e) {
                    $status->markFailed('Training tenant rebuild failed: ' . $e->getMessage());
                    throw $e;
                } finally {
                    $migrationLock?->release();
                }
            });
        } catch (Throwable $e) {
            $this->keepSuspendedAfterFailure($target->id, $reason);
            throw $e;
        }

        if ($this->tenant($sourceSlug)->schemaVersion !== $source->schemaVersion) {
            $this->warn(sprintf(
                '%s was migrated during the rebuild, so training has the older schema; run the reset again',
                $source->slug,
            ));
        }
        $this->report(sprintf('Training tenant %s is active again.', $target->slug));

        return ['counts' => $this->counts, 'warnings' => $this->warnings];
    }

    /**
     * Count the current tenant's members and rows in its activity tables, leaving out what
     * provisioning seeds into every tenant: the administrator and its System Admin warrant.
     *
     * @return array{0: int, 1: int}
     */
    private function targetSize(): array
    {
        /** @var \Cake\Database\Connection $connection */
        $connection = ConnectionManager::get('default');
        $tables = $connection->getSchemaCollection()->listTables();
        $seededAdmin = [TrainingTenantGuard::SEEDED_ADMIN_EMAIL];
        $records = 0;
        foreach (array_intersect(self::REAL_ACTIVITY_TABLES, $tables) as $table) {
            $quoted = $connection->getDriver()->quoteIdentifier($table);
            $records += (int)$connection->execute("SELECT COUNT(*) FROM {$quoted}")->fetchColumn(0);
        }
        if (in_array('warrants', $tables, true) && in_array('warrant_rosters', $tables, true)) {
            $records -= (int)$connection->execute(
                'SELECT COUNT(*) FROM warrants w JOIN members m ON m.id = w.member_id '
                . 'JOIN warrant_rosters r ON r.id = w.warrant_roster_id '
                . 'WHERE LOWER(m.email_address) = ? AND r.name = ?',
                [...$seededAdmin, TrainingTenantGuard::SEEDED_ADMIN_WARRANT_ROSTER],
            )->fetchColumn(0);
        }
        $members = (int)$connection->execute(
            'SELECT COUNT(*) FROM members WHERE LOWER(email_address) IS DISTINCT FROM ?',
            $seededAdmin,
        )->fetchColumn(0);

        return [$members, $records];
    }

    /**
     * Load tenant metadata by slug.
     *
     * @param string $slug Tenant slug
     * @return \App\KMP\TenantMetadata
     */
    private function tenant(string $slug): TenantMetadata
    {
        $row = $this->platform->execute('SELECT * FROM tenants WHERE slug = :slug LIMIT 1', ['slug' => $slug])
            ->fetch('assoc');
        if (!is_array($row)) {
            throw new RuntimeException(sprintf('Tenant "%s" was not found.', $slug));
        }

        return TenantMetadata::fromPlatformRow($row);
    }

    /**
     * Set `training.enabled` on the tenant's current config without rewriting the rest of it, so an
     * operator's config change saved during the rebuild (such as the Mailpit SMTP setting) is kept.
     *
     * @param string $tenantId Tenant id
     * @return void
     */
    private function markTrainingTenant(string $tenantId): void
    {
        $this->platform->execute(
            "UPDATE tenants SET tenant_config = jsonb_set(COALESCE(tenant_config::jsonb, '{}'::jsonb), "
            . "'{training}', '{\"enabled\": true}'::jsonb)::json, modified_at = :now WHERE id = :id",
            ['id' => $tenantId, 'now' => gmdate('Y-m-d H:i:s')],
        );
        TenantHostResolver::clearCache();
    }

    /**
     * Refuse to import a snapshot older than the training schema, which happens when a release migrated
     * the training tenant after the snapshot was taken.
     *
     * @param array<string, mixed> $snapshot Source snapshot
     * @return void
     */
    private function assertSnapshotIsCurrent(array $snapshot): void
    {
        // Keyed by history table too: core and plugins can share a version number.
        $versions = static function (array $fingerprint): array {
            $all = [];
            foreach ($fingerprint as $table => $rows) {
                foreach ((array)$rows as $row) {
                    $all[$table . ':' . (string)($row['version'] ?? '')] = true;
                }
            }

            return $all;
        };
        $missing = array_diff_key(
            $versions((new BackupService('default'))->getMigrationFingerprint()),
            $versions((array)$snapshot['fingerprint']),
        );
        if ($missing !== []) {
            throw new RuntimeException(
                'The training tenant has migrations the production snapshot does not, probably from a release '
                . 'that ran during this rebuild. Nothing was replaced; run the reset again.',
            );
        }
    }

    /**
     * Leave a failed rebuild suspended, even if someone reactivated the tenant while it ran.
     *
     * @param string $tenantId Tenant id
     * @param string $reason Lifecycle reason
     * @return void
     */
    private function keepSuspendedAfterFailure(string $tenantId, string $reason): void
    {
        try {
            $status = $this->platform->execute('SELECT status FROM tenants WHERE id = :id', ['id' => $tenantId])
                ->fetchColumn(0);
            if ($status === 'active') {
                (new TenantLifecycleService($this->platform))->transition(
                    $tenantId,
                    'suspended',
                    null,
                    $reason . ' (failed; kept suspended)',
                    ['tenantId' => $tenantId],
                );
            }
        } catch (Throwable $e) {
            $this->warn('The failed training tenant could not be suspended again: ' . $e->getMessage());
        }
    }

    /**
     * Read schema, migration history, and configuration rows from the source tenant.
     *
     * The reads share one read-only, repeatable-read transaction, so a role created and granted while
     * they run cannot leave a grant without its role. The target's migration lock does not cover them.
     *
     * @return array<string, mixed> Keys: schema, tables (rows by table), fingerprint, row_count
     */
    private function snapshotSource(): array
    {
        /** @var \Cake\Database\Connection $connection */
        $connection = ConnectionManager::get('default');
        if ($connection->inTransaction()) {
            // The caller's transaction already fixes what these reads see.
            return $this->readSource($connection);
        }

        return $connection->transactional(function (Connection $connection): array {
            $connection->execute('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

            return $this->readSource($connection);
        });
    }

    /**
     * Read the source snapshot on the given connection.
     *
     * @param \Cake\Database\Connection $connection Source tenant connection
     * @return array<string, mixed>
     */
    private function readSource(Connection $connection): array
    {
        $excluded = BackupService::excludedTables();
        $schemaCollection = $connection->getSchemaCollection();
        $tables = array_values(array_diff($schemaCollection->listTables(), $excluded));
        sort($tables);

        $missing = TrainingConfigCatalog::missingTables($tables);
        if ($missing !== []) {
            throw new RuntimeException('Source tenant is missing configuration tables: ' . implode(', ', $missing));
        }

        $rows = [];
        $rowCount = 0;
        foreach ($tables as $table) {
            if (!TrainingConfigCatalog::isCopied($table)) {
                $rows[$table] = [];
                continue;
            }
            $schema = $schemaCollection->describe($table);
            $nullable = [];
            foreach ($schema->columns() as $column) {
                $nullable[$column] = (bool)($schema->getColumn($column)['null'] ?? false);
            }
            $quoted = $connection->getDriver()->quoteIdentifier($table);
            $order = in_array('id', $schema->columns(), true) ? ' ORDER BY id' : '';
            $tableRows = $connection->execute("SELECT * FROM {$quoted}{$order}")->fetchAll('assoc') ?: [];
            $rows[$table] = TrainingConfigCatalog::scrub($table, $tableRows, $nullable);
            $rowCount += count($rows[$table]);
        }

        return [
            'schema' => (new BackupSchemaManifestService())->export($excluded, 'default'),
            'tables' => $rows,
            'fingerprint' => (new BackupService('default'))->getMigrationFingerprint(),
            'row_count' => $rowCount,
        ];
    }

    /**
     * Encode the snapshot in the logical restore format.
     *
     * The system persona is written as member 1 so restore bookkeeping that
     * attributes changes to the first member has a valid actor. Seed settings
     * replace the copied production values, for example the short site title.
     *
     * @param array<string, mixed> $snapshot Source snapshot from snapshotSource()
     * @param \App\Services\Training\TrainingSeed $seed Persona seed
     * @return string
     */
    private function archive(array $snapshot, TrainingSeed $seed): string
    {
        $system = $seed->systemMember();
        $snapshot['tables']['members'] = [[
            'id' => 1,
            // Required: production's members.public_id is NOT NULL.
            'public_id' => PublicIdBehavior::randomId(),
            'password' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            'sca_name' => $system['sca_name'],
            'first_name' => $system['first_name'] ?? 'Training',
            'last_name' => $system['last_name'] ?? 'Administrator',
            'email_address' => $system['email_address'],
            'status' => $system['status'] ?? 'verified',
            'created' => $this->sqlNow(),
        ]];
        $snapshot['tables']['app_settings'] = $seed->applySettings(
            $snapshot['tables']['app_settings'] ?? [],
            $this->sqlNow(),
        );
        $json = json_encode([
            'meta' => [
                'version' => BackupService::FORMAT_VERSION,
                'created_at' => DateTime::now()->toIso8601String(),
                'table_count' => count($snapshot['tables']),
                'tables' => array_keys($snapshot['tables']),
                'migration_fingerprint' => $snapshot['fingerprint'],
                'row_count' => $snapshot['row_count'],
                'training' => true,
            ],
            'schema' => $snapshot['schema'],
            'tables' => $snapshot['tables'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $compressed = gzencode($json, 6);
        if ($compressed === false) {
            throw new RuntimeException('Unable to compress the training archive.');
        }

        return $compressed;
    }

    /**
     * Put back production's exact workflow and award-process rows.
     *
     * Restore reconciliation republishes bundled defaults when it sees a
     * difference; training must match production instead.
     *
     * @param array{tables: array<string, list<array<string, mixed>>>} $snapshot Source snapshot
     * @return void
     */
    private function repinProductionCatalog(array $snapshot): void
    {
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');
        $groups = [
            ['workflow_definitions', ['workflow_versions']],
            ['awards_approval_processes', ['awards_approval_process_steps']],
            ['awards_bestowal_todo_templates', ['awards_bestowal_todo_template_items']],
        ];
        $db->transactional(function (Connection $db) use ($snapshot, $groups): void {
            foreach ($groups as [$parent, $children]) {
                $types = $this->columnTypes($db, $parent);
                foreach ($snapshot['tables'][$parent] ?? [] as $row) {
                    $id = $row['id'];
                    unset($row['id']);
                    $db->update($parent, $row, ['id' => $id], $types);
                }
                foreach (array_merge($children, [$parent]) as $table) {
                    $ids = array_column($snapshot['tables'][$table] ?? [], 'id');
                    $query = $db->deleteQuery($table);
                    if ($ids !== []) {
                        $query->where(['id NOT IN' => $ids]);
                    }
                    $removed = $query->execute()->rowCount();
                    if ($removed > 0) {
                        $this->report(sprintf(
                            'Re-pinned %s to production (removed %d restore defaults).',
                            $table,
                            $removed,
                        ));
                    }
                }
                foreach ($children as $table) {
                    $types = $this->columnTypes($db, $table);
                    foreach ($snapshot['tables'][$table] ?? [] as $row) {
                        $id = $row['id'];
                        unset($row['id']);
                        $db->update($table, $row, ['id' => $id], $types);
                    }
                }
            }
        });
    }

    /**
     * Column types used to bind raw rows correctly.
     *
     * @param \Cake\Database\Connection $db Connection
     * @param string $table Table name
     * @return array<string, string>
     */
    private function columnTypes(Connection $db, string $table): array
    {
        $schema = $db->getSchemaCollection()->describe($table, ['forceRefresh' => true]);
        $types = [];
        foreach ($schema->columns() as $column) {
            $type = (string)$schema->getColumnType($column);
            // Raw rows already hold serialized JSON; binding as json would encode it twice.
            $types[$column] = in_array($type, ['json', 'jsonb'], true) ? 'string' : $type;
        }

        return $types;
    }

    /**
     * Generate the training people and scenarios in the target tenant.
     *
     * @param \App\Services\Training\TrainingSeed $seed Persona seed
     * @param \App\Services\Training\TrainingRebuildOptions $options Options
     * @return void
     */
    private function populate(TrainingSeed $seed, TrainingRebuildOptions $options): void
    {
        $catalog = $seed->applyProductionNames($this->catalog(), self::normalizeName(...));
        $planner = new TrainingScenarioPlanner($options->randomSeed);

        $this->report('Creating training personas.');
        $members = $this->createMembers($seed, $catalog, $options);
        $actorId = 1;

        $this->createDirectRoles($seed, $catalog, $members, $actorId, $options);
        $this->createPersonaOfficers($seed, $catalog, $members, $actorId, $options);
        $this->createAuthorizations($seed, $catalog, $members, $actorId, $options);

        $this->report('Creating kingdom events.');
        $gatheringIds = $this->createEvents($seed, $catalog, $planner, $actorId, $options);

        $this->report('Requesting officer hires that need warrant approval.');
        $this->requestPendingHires($seed, $catalog, $members, $actorId, $options);

        $this->report('Submitting award recommendations.');
        $this->submitRecommendations($seed, $catalog, $planner, $members, $gatheringIds, $options);
    }

    /**
     * Build name-indexed lookups for the copied production catalogue.
     *
     * @return array<string, mixed>
     */
    private function catalog(): array
    {
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');
        $index = static function (array $rows): array {
            $out = [];
            foreach ($rows as $row) {
                $out[self::normalizeName($row['name'])] ??= $row;
            }

            return $out;
        };
        $branches = $db->execute('SELECT id, name, type, parent_id FROM branches WHERE deleted IS NULL ORDER BY id')
            ->fetchAll('assoc');
        $kingdom = null;
        foreach ($branches as $branch) {
            if ($branch['type'] === 'Kingdom' && $branch['parent_id'] === null) {
                $kingdom = $branch;
                break;
            }
        }
        if ($kingdom === null) {
            throw new RuntimeException('Production configuration has no top-level Kingdom branch.');
        }
        $settings = [];
        foreach ($db->execute('SELECT name, value FROM app_settings')->fetchAll('assoc') as $row) {
            $settings[(string)$row['name']] = (string)$row['value'];
        }

        return [
            'kingdom' => $kingdom,
            'branches' => $index($branches),
            'localBranches' => array_values(array_filter(
                $branches,
                static fn(array $b): bool => $b['type'] === 'Local Group',
            )),
            'roles' => $index($db->execute('SELECT id, name FROM roles WHERE deleted IS NULL')->fetchAll('assoc')),
            'offices' => $index($db->execute(
                'SELECT id, name, requires_warrant, grants_role_id FROM officers_offices WHERE deleted IS NULL',
            )->fetchAll('assoc')),
            'activities' => $index($db->execute(
                'SELECT id, name, grants_role_id FROM activities_activities WHERE deleted IS NULL',
            )->fetchAll('assoc')),
            'gatheringTypes' => $index($db->execute(
                'SELECT id, name FROM gathering_types WHERE deleted IS NULL',
            )->fetchAll('assoc')),
            'awards' => $db->execute(
                'SELECT id, name, branch_id FROM awards_awards WHERE deleted IS NULL AND is_active = true ORDER BY id',
            )->fetchAll('assoc'),
            'settings' => $settings,
            'timezone' => $settings['KMP.DefaultTimezone'] ?? 'UTC',
        ];
    }

    /**
     * Resolve a branch by name, falling back to the kingdom.
     *
     * @param array<string, mixed> $catalog Catalogue
     * @param string|null $name Branch name
     * @param string $context Warning context
     * @param bool $fallback Whether to fall back to the kingdom
     * @return array<string, mixed>|null
     */
    private function branch(array $catalog, ?string $name, string $context, bool $fallback = true): ?array
    {
        if ($name !== null && isset($catalog['branches'][$this->key($name)])) {
            return $catalog['branches'][$this->key($name)];
        }
        if ($name !== null) {
            $this->warn(sprintf('%s: branch "%s" is not in production', $context, $name));
        }

        return $fallback ? $catalog['kingdom'] : null;
    }

    /**
     * @param \App\Services\Training\TrainingSeed $seed Seed
     * @param array<string, mixed> $catalog Catalogue
     * @param \App\Services\Training\TrainingRebuildOptions $options Options
     * @return array<string, array{id: int, sca_name: string, email_address: string, branch_id: int, persona: string}>
     */
    private function createMembers(TrainingSeed $seed, array $catalog, TrainingRebuildOptions $options): array
    {
        $table = TableRegistry::getTableLocator()->get('Members');
        $systemKey = $seed->systemMember()['key'];
        $members = [];
        foreach ($seed->members() as $index => $persona) {
            $branch = $this->branch($catalog, $persona['branch'] ?? null, 'Member ' . $persona['sca_name']);
            $contact = $seed->memberDefaults($index);
            $entity = $persona['key'] === $systemKey ? $table->get(1) : $table->newEmptyEntity();
            $entity = $table->patchEntity($entity, [
                'street_address' => $persona['street_address'] ?? $contact['street_address'],
                'city' => $persona['city'] ?? $contact['city'],
                'state' => $persona['state'] ?? $contact['state'],
                'zip' => $persona['zip'] ?? $contact['zip'],
                'phone_number' => $persona['phone_number'] ?? $contact['phone_number'],
                'sca_name' => $persona['sca_name'],
                'first_name' => $persona['first_name'] ?? 'Training',
                'last_name' => $persona['last_name'] ?? 'Member',
                'email_address' => $persona['email_address'],
                'status' => $persona['status'] ?? 'verified',
                'branch_id' => (int)$branch['id'],
                'title' => $persona['title'] ?? null,
                'pronouns' => $persona['pronouns'] ?? null,
                'membership_number' => $persona['membership_number'] ?? null,
                'membership_expires_on' => $this->offsetDate(
                    $options,
                    $persona['membership_expires_offset_days'] ?? null,
                ),
                'background_check_expires_on' => $this->offsetDate(
                    $options,
                    $persona['background_check_expires_offset_days'] ?? null,
                ),
                'birth_month' => $persona['birth_month'] ?? null,
                'birth_year' => $persona['birth_year'] ?? null,
                'verified_date' => ($persona['status'] ?? '') === 'verified' ? DateTime::now() : null,
                'password' => TrainingRebuildOptions::PASSWORD,
            ], ['validate' => false, 'accessibleFields' => ['*' => true]]);
            $entity->setDirty('password', true);
            if (!$table->save($entity, ['checkRules' => false])) {
                throw new RuntimeException(sprintf(
                    'Unable to create training member %s: %s',
                    $persona['sca_name'],
                    json_encode($entity->getErrors()),
                ));
            }
            $members[$persona['key']] = [
                'id' => (int)$entity->id,
                'sca_name' => (string)$entity->sca_name,
                'email_address' => (string)$entity->email_address,
                'branch_id' => (int)$entity->branch_id,
                'persona' => $persona['key'] === $systemKey
                    ? self::SYSTEM_ACTOR_KEY
                    : (string)($persona['persona'] ?? 'regular'),
            ];
        }
        $this->counts['members'] = count($members);

        return $members;
    }

    /**
     * Grant roles assigned directly (not through an office).
     *
     * @param \App\Services\Training\TrainingSeed $seed Seed
     * @param array<string, mixed> $catalog Catalogue
     * @param array<string, array<string, mixed>> $members Members by key
     * @param int $actorId Approving member
     * @param \App\Services\Training\TrainingRebuildOptions $options Options
     * @return void
     */
    private function createDirectRoles(
        TrainingSeed $seed,
        array $catalog,
        array $members,
        int $actorId,
        TrainingRebuildOptions $options,
    ): void {
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');
        $count = 0;
        foreach ($seed->members() as $persona) {
            foreach ($persona['roles'] ?? [] as $grant) {
                $role = $catalog['roles'][$this->key($grant['role'])] ?? null;
                if ($role === null) {
                    $this->warn(sprintf('%s: role "%s" is not in production', $persona['sca_name'], $grant['role']));
                    continue;
                }
                $branch = isset($grant['branch'])
                    ? $this->branch($catalog, $grant['branch'], $persona['sca_name'] . ' role', false)
                    : null;
                if (isset($grant['branch']) && $branch === null) {
                    // Never widen a branch-scoped grant to the whole kingdom.
                    continue;
                }
                $db->insertQuery('member_roles', [
                    'member_id' => $members[$persona['key']]['id'],
                    'role_id' => (int)$role['id'],
                    'branch_id' => $branch['id'] ?? null,
                    'start_on' => $this->sqlDate($options->asOf->modify('-30 days')),
                    'expires_on' => null,
                    'entity_type' => 'Direct Grant',
                    'entity_id' => $members[$persona['key']]['id'],
                    'approver_id' => $actorId,
                    'created' => $this->sqlNow(),
                    'created_by' => $actorId,
                ])->execute();
                $count++;
            }
        }
        $this->counts['direct_roles'] = $count;
    }

    /**
     * Seat persona officers, grant office roles, and give them active warrants.
     *
     * @param \App\Services\Training\TrainingSeed $seed Seed
     * @param array<string, mixed> $catalog Catalogue
     * @param array<string, array<string, mixed>> $members Members by key
     * @param int $actorId Approving member
     * @param \App\Services\Training\TrainingRebuildOptions $options Options
     * @return void
     */
    private function createPersonaOfficers(
        TrainingSeed $seed,
        array $catalog,
        array $members,
        int $actorId,
        TrainingRebuildOptions $options,
    ): void {
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');
        $officeIds = [];
        $created = [];
        foreach ($seed->members() as $persona) {
            foreach ($persona['offices'] ?? [] as $assignment) {
                $office = $catalog['offices'][$this->key($assignment['office'])] ?? null;
                if ($office === null) {
                    $this->warn(sprintf(
                        '%s: office "%s" is not in production',
                        $persona['sca_name'],
                        $assignment['office'],
                    ));
                    continue;
                }
                $branch = $this->branch(
                    $catalog,
                    $assignment['branch'] ?? null,
                    $persona['sca_name'] . ' office',
                    false,
                );
                if ($branch === null) {
                    continue;
                }
                $start = $options->asOf->modify(sprintf('%+d days', (int)($assignment['start_offset_days'] ?? -30)));
                $expires = isset($assignment['expires_offset_days'])
                    ? $options->asOf->modify(sprintf('%+d days', (int)$assignment['expires_offset_days']))
                    : null;
                if ($expires !== null && $expires <= $options->asOf) {
                    continue;
                }
                $status = $start > $options->asOf ? 'Upcoming' : 'Current';
                $statement = $db->insertQuery('officers_officers', [
                    'member_id' => $members[$persona['key']]['id'],
                    'branch_id' => (int)$branch['id'],
                    'office_id' => (int)$office['id'],
                    'start_on' => $this->sqlDate($start),
                    'expires_on' => $expires !== null ? $this->sqlDate($expires) : null,
                    'status' => $status,
                    'deputy_description' => $assignment['deputy_description'] ?? null,
                    'approver_id' => $actorId,
                    'approval_date' => $this->sqlNow(),
                    'created' => $this->sqlNow(),
                    'created_by' => $actorId,
                ])->epilog('RETURNING id')->execute();
                $created[] = [
                    'id' => (int)$statement->fetchColumn(0),
                    'member_id' => $members[$persona['key']]['id'],
                    'office' => $office,
                    'branch' => $branch,
                    'start' => $start,
                    'expires' => $expires,
                ];
                $officeIds[(int)$office['id']] = true;
            }
        }

        $manager = $this->service(OfficerManagerInterface::class);
        foreach (array_keys($officeIds) as $officeId) {
            $result = $manager->recalculateOfficersForOffice($officeId, $actorId);
            if (!$result->success) {
                throw new RuntimeException('Unable to grant office roles: ' . $result->reason);
            }
        }
        $this->counts['persona_officers'] = count($created);
        $this->counts['persona_warrants'] = $this->createPersonaWarrants($created, $actorId, $options);
    }

    /**
     * Give warrant-required persona offices an approved warrant.
     *
     * @param list<array<string, mixed>> $officers Created officers
     * @param int $actorId Approving member
     * @param \App\Services\Training\TrainingRebuildOptions $options Options
     * @return int
     */
    private function createPersonaWarrants(array $officers, int $actorId, TrainingRebuildOptions $options): int
    {
        $warranted = array_values(array_filter(
            $officers,
            static fn(array $o): bool => (bool)$o['office']['requires_warrant'],
        ));
        if ($warranted === []) {
            return 0;
        }
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');
        $rosterId = (int)$db->insertQuery('warrant_rosters', [
            'name' => 'Training persona warrants',
            'approvals_required' => 1,
            'approval_count' => 1,
            'status' => 'Approved',
            'created' => $this->sqlNow(),
            'created_by' => $actorId,
        ])->epilog('RETURNING id')->execute()->fetchColumn(0);

        $created = 0;
        foreach ($warranted as $officer) {
            $memberRoleId = $db->execute(
                'SELECT granted_member_role_id FROM officers_officers WHERE id = :id',
                ['id' => $officer['id']],
            )->fetchColumn(0);
            // Use the warrant period that covers the officer's start, which can be after --as-of.
            $period = $db->execute(
                'SELECT end_date FROM warrant_periods WHERE start_date <= :d AND end_date >= :d '
                . 'ORDER BY end_date DESC LIMIT 1',
                ['d' => $this->sqlDate($officer['start'])],
            )->fetchColumn(0);
            $expires = $officer['expires'];
            if ($period) {
                $periodEnd = new DateTimeImmutable((string)$period, new DateTimeZone('UTC'));
                $expires = $expires === null || $periodEnd < $expires ? $periodEnd : $expires;
            }
            if ($expires !== null && $expires < $officer['start']) {
                $this->warn(sprintf(
                    'No warrant for %s as %s: its warrant would end before the office starts',
                    $officer['branch']['name'],
                    $officer['office']['name'],
                ));
                continue;
            }
            $db->insertQuery('warrants', [
                'name' => sprintf('Hiring Warrant: %s - %s', $officer['branch']['name'], $officer['office']['name']),
                'member_id' => $officer['member_id'],
                'warrant_roster_id' => $rosterId,
                'entity_type' => 'Officers.Officers',
                'entity_id' => $officer['id'],
                'member_role_id' => $memberRoleId ?: null,
                'start_on' => $this->sqlDate($officer['start']),
                'expires_on' => $this->sqlDate($expires ?? $options->asOf->modify('+1 year')),
                'approved_date' => $this->sqlNow(),
                'status' => $officer['start'] > $options->asOf ? 'Upcoming' : 'Current',
                'created' => $this->sqlNow(),
                'created_by' => $actorId,
            ])->execute();
            $created++;
        }

        return $created;
    }

    /**
     * Restore persona activity authorizations.
     *
     * @param \App\Services\Training\TrainingSeed $seed Seed
     * @param array<string, mixed> $catalog Catalogue
     * @param array<string, array<string, mixed>> $members Members by key
     * @param int $actorId Approving member
     * @param \App\Services\Training\TrainingRebuildOptions $options Options
     * @return void
     */
    private function createAuthorizations(
        TrainingSeed $seed,
        array $catalog,
        array $members,
        int $actorId,
        TrainingRebuildOptions $options,
    ): void {
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');
        $count = 0;
        foreach ($seed->members() as $persona) {
            foreach ($persona['authorizations'] ?? [] as $authorization) {
                $activity = $catalog['activities'][$this->key($authorization['activity'])] ?? null;
                if ($activity === null) {
                    $this->warn(sprintf(
                        '%s: activity "%s" is not in production',
                        $persona['sca_name'],
                        $authorization['activity'],
                    ));
                    continue;
                }
                $memberId = $members[$persona['key']]['id'];
                $start = $options->asOf->modify(
                    sprintf('%+d days', (int)($authorization['start_offset_days'] ?? -180)),
                );
                $expires = $options->asOf->modify(
                    sprintf('%+d days', (int)($authorization['expires_offset_days'] ?? 365)),
                );
                $authorizationId = (int)$db->insertQuery('activities_authorizations', [
                    'member_id' => $memberId,
                    'activity_id' => (int)$activity['id'],
                    'start_on' => $this->sqlDate($start),
                    'expires_on' => $this->sqlDate($expires),
                    'approval_count' => 1,
                    'status' => 'Approved',
                    'is_renewal' => false,
                    'created' => $this->sqlNow(),
                ], ['is_renewal' => 'boolean'])->epilog('RETURNING id')->execute()->fetchColumn(0);
                if ($activity['grants_role_id'] !== null) {
                    $memberRoleId = (int)$db->insertQuery('member_roles', [
                        'member_id' => $memberId,
                        'role_id' => (int)$activity['grants_role_id'],
                        'start_on' => $this->sqlDate($start),
                        'expires_on' => $this->sqlDate($expires),
                        'entity_type' => 'Activities.Authorizations',
                        'entity_id' => $authorizationId,
                        'approver_id' => $actorId,
                        'created' => $this->sqlNow(),
                        'created_by' => $actorId,
                    ])->epilog('RETURNING id')->execute()->fetchColumn(0);
                    $db->updateQuery('activities_authorizations')
                        ->set(['granted_member_role_id' => $memberRoleId])
                        ->where(['id' => $authorizationId])
                        ->execute();
                }
                $count++;
            }
        }
        $this->counts['authorizations'] = $count;
    }

    /**
     * Create bare kingdom events with no activities, staff, or courts.
     *
     * @param \App\Services\Training\TrainingSeed $seed Seed
     * @param array<string, mixed> $catalog Catalogue
     * @param \App\Services\Training\TrainingScenarioPlanner $planner Planner
     * @param int $actorId Creating member
     * @param \App\Services\Training\TrainingRebuildOptions $options Options
     * @return list<int>
     */
    private function createEvents(
        TrainingSeed $seed,
        array $catalog,
        TrainingScenarioPlanner $planner,
        int $actorId,
        TrainingRebuildOptions $options,
    ): array {
        $events = $seed->events();
        $type = null;
        foreach ($events['gathering_types'] as $name) {
            $type = $catalog['gatheringTypes'][$this->key($name)] ?? null;
            if ($type !== null) {
                break;
            }
        }
        if ($type === null) {
            $this->warn('No configured kingdom gathering type exists in production; events were skipped.');

            return [];
        }
        $names = $events['names'];
        $count = min($options->eventCount, count($names));
        $dates = $planner->eventWeekends($options->asOf, $options->horizonMonths, $count);
        $table = TableRegistry::getTableLocator()->get('Gatherings');
        $ids = [];
        foreach ($dates as $i => $date) {
            $gathering = $table->newEntity([
                'branch_id' => (int)$catalog['kingdom']['id'],
                'gathering_type_id' => (int)$type['id'],
                'name' => $names[$i],
                'description' => 'Training event. Add activities, staff, schedules, and courts to practice.',
                'start_date' => new DateTime(TrainingScenarioPlanner::toUtc($date['start'], $catalog['timezone'])),
                'end_date' => new DateTime(TrainingScenarioPlanner::toUtc($date['end'], $catalog['timezone'])),
                'timezone' => $catalog['timezone'],
                'location' => $events['location'] !== '' ? $events['location'] : null,
                'published' => true,
                'published_on' => DateTime::now(),
                'published_by' => $actorId,
                'public_page_enabled' => true,
                'created_by' => $actorId,
            ], ['validate' => false, 'accessibleFields' => ['*' => true]]);
            if (!$table->save($gathering, ['skipTemplateSync' => true, 'checkRules' => false])) {
                throw new RuntimeException('Unable to create training event ' . $names[$i]);
            }
            $ids[] = (int)$gathering->id;
        }
        $this->counts['events'] = count($ids);

        return $ids;
    }

    /**
     * Start real officer-hire workflows so warrant rosters await approval.
     *
     * @param \App\Services\Training\TrainingSeed $seed Seed
     * @param array<string, mixed> $catalog Catalogue
     * @param array<string, array<string, mixed>> $members Members by key
     * @param int $actorId Hiring member
     * @param \App\Services\Training\TrainingRebuildOptions $options Options
     * @return void
     */
    private function requestPendingHires(
        TrainingSeed $seed,
        array $catalog,
        array $members,
        int $actorId,
        TrainingRebuildOptions $options,
    ): void {
        $dispatcher = $this->service(TriggerDispatcher::class);
        $periods = $this->warrantPeriods($options->asOf->getTimezone());
        $started = 0;
        foreach ($seed->pendingHires() as $hire) {
            $member = $members[$hire['member']] ?? null;
            $office = $catalog['offices'][$this->key($hire['office'])] ?? null;
            $branch = $this->branch($catalog, $hire['branch'] ?? null, 'Pending hire', false);
            if ($member === null || $office === null || $branch === null) {
                $this->warn(sprintf('Pending hire %s / %s was skipped', $hire['member'], $hire['office']));
                continue;
            }
            $wanted = $options->asOf->modify(sprintf('%+d days', (int)($hire['start_offset_days'] ?? 14)));
            $start = TrainingScenarioPlanner::hireStart($options->asOf, $wanted, $periods);
            if ($start === null) {
                $this->warn(sprintf(
                    'Officer hire for %s was skipped: no warrant period covers any day from %s to %s. '
                    . 'Add the next warrant period in production.',
                    $member['sca_name'],
                    $options->asOf->modify('+1 day')->format('Y-m-d'),
                    $wanted->format('Y-m-d'),
                ));
                continue;
            }
            if ($start->format('Y-m-d') !== $wanted->format('Y-m-d')) {
                $this->report(sprintf(
                    'Officer hire for %s starts %s instead of %s, the last day a warrant period covers.',
                    $member['sca_name'],
                    $start->format('Y-m-d'),
                    $wanted->format('Y-m-d'),
                ));
            }
            $startOn = DateTime::parse($start->format('Y-m-d 00:00:00'))->toDateTimeString();
            $context = [
                'memberId' => $member['id'], 'member_id' => $member['id'],
                'officeId' => (int)$office['id'], 'office_id' => (int)$office['id'],
                'branchId' => (int)$branch['id'], 'branch_id' => (int)$branch['id'],
                'startOn' => $startOn, 'start_on' => $startOn,
                'expiresOn' => null, 'end_on' => null,
                'deputyDescription' => null, 'deputy_description' => null,
                'approverId' => $actorId, 'approver_id' => $actorId,
                'emailAddress' => null, 'email_address' => null,
                'kingdom_id' => (int)$catalog['kingdom']['id'],
            ];
            $failure = $this->dispatchFailure($dispatcher->dispatch('Officers.HireRequested', $context, $actorId));
            $requested = $this->pendingWarrantExists($member['id'], (int)$office['id'], (int)$branch['id']);
            if ($failure === null && !$requested) {
                $failure = 'no pending warrant was requested (check the member is warrantable '
                    . 'and the office requires a warrant)';
            }
            if ($failure === null) {
                $started++;
            } else {
                $this->warn(sprintf('Officer hire for %s did not complete: %s', $member['sca_name'], $failure));
            }
        }
        $this->counts['pending_hires'] = $started;
    }

    /**
     * Return the copied warrant periods as start and end dates.
     *
     * @param \DateTimeZone $zone Zone the dates are read in
     * @return list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>
     */
    private function warrantPeriods(DateTimeZone $zone): array
    {
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');
        $periods = [];
        foreach ($db->execute('SELECT start_date, end_date FROM warrant_periods')->fetchAll('assoc') as $row) {
            if ($row['start_date'] === null || $row['end_date'] === null) {
                continue;
            }
            $periods[] = [
                new DateTimeImmutable(substr((string)$row['start_date'], 0, 10), $zone),
                new DateTimeImmutable(substr((string)$row['end_date'], 0, 10), $zone),
            ];
        }

        return $periods;
    }

    /**
     * Whether the hire produced a pending warrant awaiting approval.
     *
     * @param int $memberId Member id
     * @param int $officeId Office id
     * @param int $branchId Branch id
     * @return bool
     */
    private function pendingWarrantExists(int $memberId, int $officeId, int $branchId): bool
    {
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');

        return (int)$db->execute(
            "SELECT COUNT(*) FROM warrants w
             JOIN officers_officers o ON o.id = w.entity_id AND w.entity_type = 'Officers.Officers'
             WHERE w.status = 'Pending' AND o.member_id = :member AND o.office_id = :office AND o.branch_id = :branch",
            ['member' => $memberId, 'office' => $officeId, 'branch' => $branchId],
        )->fetchColumn(0) > 0;
    }

    /**
     * Submit recommendations through the production recommendation workflow.
     *
     * @param \App\Services\Training\TrainingSeed $seed Seed
     * @param array<string, mixed> $catalog Catalogue
     * @param \App\Services\Training\TrainingScenarioPlanner $planner Planner
     * @param array<string, array<string, mixed>> $members Members by key
     * @param list<int> $gatheringIds Training events
     * @param \App\Services\Training\TrainingRebuildOptions $options Options
     * @return void
     */
    private function submitRecommendations(
        TrainingSeed $seed,
        array $catalog,
        TrainingScenarioPlanner $planner,
        array $members,
        array $gatheringIds,
        TrainingRebuildOptions $options,
    ): void {
        $config = $seed->recommendations();
        $total = $options->recommendationCount ?? $config['count'];
        $subjects = array_values(array_filter(
            $members,
            static fn(array $m): bool => $m['persona'] !== self::SYSTEM_ACTOR_KEY,
        ));
        $requesters = $subjects;
        if ($total <= 0 || $subjects === [] || $catalog['awards'] === []) {
            $this->warn('Recommendations were skipped because members or awards are missing.');

            return;
        }
        $plan = $planner->recommendationPlan(
            $total,
            count($subjects),
            count($catalog['awards']),
            count($config['outsiders']),
        );
        $callOptions = $this->options($catalog['settings']['Awards.CallIntoCourtOptions'] ?? '', 'I do not know');
        $availability = $this->options($catalog['settings']['Awards.CourtAvailabilityOptions'] ?? '', 'I do not know');
        $dispatcher = $this->service(TriggerDispatcher::class);
        $fallback = new RecommendationSubmissionService();
        $recommendations = TableRegistry::getTableLocator()->get('Awards.Recommendations');
        $usedFallback = null;
        $created = array_fill_keys([
            TrainingScenarioPlanner::REC_MEMBER,
            TrainingScenarioPlanner::REC_DUPLICATE,
            TrainingScenarioPlanner::REC_OUTSIDER,
            TrainingScenarioPlanner::REC_MISSPELLED,
        ], 0);

        foreach ($plan as $i => $entry) {
            $award = $catalog['awards'][$entry['award']];
            $subject = $entry['member'] !== null ? $subjects[$entry['member']] : null;
            $requester = $requesters[($i * 7 + $entry['variant']) % count($requesters)];
            if ($subject !== null && $requester['id'] === $subject['id']) {
                $requester = $requesters[($i * 7 + $entry['variant'] + 1) % count($requesters)];
            }
            $data = [
                'award_id' => (int)$award['id'],
                'reason' => $config['reasons'][$i % count($config['reasons'])],
                'call_into_court' => $callOptions[$i % count($callOptions)],
                'court_availability' => $availability[$i % count($availability)],
                'contact_email' => $requester['email_address'],
                'gatherings' => ['_ids' => $gatheringIds !== [] && $i % 2 === 0
                    ? [$gatheringIds[$planner->next(count($gatheringIds))]]
                    : []],
            ];
            switch ($entry['type']) {
                case TrainingScenarioPlanner::REC_OUTSIDER:
                    $local = $catalog['localBranches'][$planner->next(max(1, count($catalog['localBranches'])))]
                        ?? $catalog['kingdom'];
                    $data += [
                        'member_sca_name' => $config['outsiders'][(int)$entry['outsider']],
                        'branch_id' => (int)$local['id'],
                        'not_found' => true,
                    ];
                    break;
                case TrainingScenarioPlanner::REC_MISSPELLED:
                    $data += [
                        'member_sca_name' => TrainingScenarioPlanner::misspell($subject['sca_name'], $entry['variant']),
                        'branch_id' => $subject['branch_id'],
                        'not_found' => true,
                    ];
                    break;
                default:
                    $data += [
                        'member_id' => $subject['id'],
                        'member_sca_name' => $subject['sca_name'],
                        'branch_id' => $subject['branch_id'],
                    ];
            }
            $requesterContext = [
                'id' => $requester['id'],
                'sca_name' => $requester['sca_name'],
                'email_address' => $requester['email_address'],
                'phone_number' => null,
            ];
            $lastId = $this->lastRecommendationId();
            $failure = $this->dispatchFailure($dispatcher->dispatch('Awards.RecommendationCreateRequested', [
                'data' => $data,
                'requesterContext' => $requesterContext,
                'kingdom_id' => (int)$catalog['kingdom']['id'],
            ], $requester['id']));
            $ok = $failure === null;
            if (!$ok && $this->lastRecommendationId() > $lastId) {
                // A workflow saved the recommendation before another step failed; do not save it twice.
                $ok = true;
                $this->warn(sprintf('Recommendation %d was saved, but its workflow reported %s', $i + 1, $failure));
            }
            if (!$ok) {
                $usedFallback ??= $failure;
                $result = $fallback->submitAuthenticated($recommendations, $data, $requesterContext);
                $ok = (bool)($result['success'] ?? false);
            }
            if ($ok) {
                $created[$entry['type']]++;
            } else {
                $this->warn(sprintf('Recommendation %d (%s) could not be submitted', $i + 1, $entry['type']));
            }
        }
        if ($usedFallback !== null) {
            $this->warn(sprintf(
                'The recommendation workflow did not run for some submissions (%s); they were saved directly.',
                $usedFallback,
            ));
        }
        $this->counts['recommendations'] = array_sum($created);
        foreach ($created as $type => $count) {
            $this->counts['recommendations_' . $type] = $count;
        }
    }

    /**
     * Highest recommendation id in the training tenant, used to detect a workflow that already saved one.
     *
     * @return int
     */
    private function lastRecommendationId(): int
    {
        /** @var \Cake\Database\Connection $db */
        $db = ConnectionManager::get('default');

        return (int)$db->execute('SELECT COALESCE(MAX(id), 0) FROM awards_recommendations')->fetchColumn(0);
    }

    /**
     * Describe why a workflow dispatch failed, or return null when it succeeded.
     *
     * @param array<mixed> $results Dispatch results
     * @return string|null
     */
    private function dispatchFailure(array $results): ?string
    {
        if ($results === []) {
            return 'no active workflow handled the event';
        }
        foreach ($results as $result) {
            if (is_object($result) && property_exists($result, 'success') && !$result->success) {
                return (string)($result->reason ?? 'workflow failed');
            }
        }

        return null;
    }

    /**
     * Resolve a service from the application container.
     *
     * @template T
     * @param class-string<T> $id Service id
     * @return T
     */
    private function service(string $id): mixed
    {
        if ($this->container === null) {
            // A new Application replaces the shared plugin collection; keep the loaded one.
            $plugins = Plugin::getCollection();
            $application = new Application(CONFIG);
            Plugin::setCollection($plugins);
            $this->container = new Container();
            $application->services($this->container);
            foreach ($plugins->with('services') as $plugin) {
                $plugin->services($this->container);
            }
        }

        return $this->container->get($id);
    }

    /**
     * Normalize catalogue names so whitespace and case differences still match.
     *
     * @param mixed $name Name
     * @return string
     */
    public static function normalizeName(mixed $name): string
    {
        return mb_strtolower((string)preg_replace('/\s+/u', ' ', trim((string)$name)));
    }

    /**
     * @param mixed $name Name
     * @return string
     */
    private function key(mixed $name): string
    {
        return self::normalizeName($name);
    }

    /**
     * @param string $value Comma-separated setting
     * @param string $default Default option
     * @return list<string>
     */
    private function options(string $value, string $default): array
    {
        $options = array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));

        return $options !== [] ? $options : [$default];
    }

    /**
     * @param \App\Services\Training\TrainingRebuildOptions $options Options
     * @param mixed $offset Day offset
     * @return \Cake\I18n\Date|null
     */
    private function offsetDate(TrainingRebuildOptions $options, mixed $offset): ?Date
    {
        if ($offset === null) {
            return null;
        }

        return new Date($options->asOf->modify(sprintf('%+d days', (int)$offset))->format('Y-m-d'));
    }

    /**
     * @param \DateTimeImmutable $date Date
     * @return string
     */
    private function sqlDate(DateTimeImmutable $date): string
    {
        return $date->format('Y-m-d 00:00:00');
    }

    /**
     * @return string
     */
    private function sqlNow(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /**
     * @param string $message Warning
     * @return void
     */
    private function warn(string $message): void
    {
        $this->warnings[] = $message;
        $this->report('warning: ' . $message);
    }

    /**
     * @param string $message Progress message
     * @return void
     */
    private function report(string $message): void
    {
        if ($this->reporter !== null) {
            ($this->reporter)($message);
        }
    }
}
