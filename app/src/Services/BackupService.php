<?php
declare(strict_types=1);

namespace App\Services;

use App\KMP\TenantMetadata;
use App\Services\Backup\BackupPayloadUpgradeService;
use App\Services\Cache\TenantCacheClearer;
use Cake\Cache\Cache;
use Cake\Database\Connection;
use Cake\Database\Driver\Postgres;
use Cake\Database\Schema\TableSchemaInterface;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Exception;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * PostgreSQL logical backup and restore service.
 *
 * Exports all application tables via direct database reads as JSON, compresses with gzip,
 * and encrypts with AES-256-GCM. Restore reverses the process.
 */
class BackupService
{
    public const FORMAT_VERSION = 2;
    private const CIPHER = 'aes-256-gcm';
    private const PBKDF2_ITERATIONS = 100000;
    private const PBKDF2_ALGO = 'sha256';
    private const SALT_LENGTH = 16;
    private const IV_LENGTH = 12;
    private const TAG_LENGTH = 16;
    private const HEADER_PREFIX_LENGTH = 1048576;

    /**
     * Tables excluded from backup because they contain transient runtime state.
     *
     * Queue state, backup metadata, and session tokens should not cross
     * environments. Phinx migration logs are intentionally preserved so a
     * restored database keeps accurate main/plugin migration history.
     */
    private const EXCLUDED_TABLES = [
        'queued_jobs',
        'queue_processes',
        'backups',
        'sessions',
        'application_read_cache_revision',
        'application_read_cache_changes',
    ];

    /**
     * Runtime tables whose rows are excluded but schemas must be preserved.
     */
    private const OPERATIONAL_SCHEMA_TABLES = [
        'backups',
        'queued_jobs',
        'queue_processes',
        'sessions',
        'application_read_cache_revision',
        'application_read_cache_changes',
    ];

    /**
     * @param string $connectionName CakePHP connection name to back up or restore.
     */
    public function __construct(private readonly string $connectionName = 'default')
    {
    }

    /**
     * Return true when the table should never appear in a backup payload.
     */
    private static function isExcludedTable(string $tableName): bool
    {
        return in_array($tableName, self::EXCLUDED_TABLES, true);
    }

    /**
     * Transient tables whose rows never appear in a logical archive.
     *
     * @return list<string>
     */
    public static function excludedTables(): array
    {
        return self::EXCLUDED_TABLES;
    }

    /**
     * Snapshot migration state for fingerprinting a backup.
     *
     * Returns a map of phinxlog-table-name → array of {version, migration_name}
     * rows sorted by version. The structure stays stable across engines so the
     * fingerprint can be compared between the backup environment
     * and the restore environment (e.g. Postgres).
     *
     * @return array<string, array<int, array{version: string, migration_name: string}>>
     */
    public function getMigrationFingerprint(): array
    {
        $connection = $this->connection();
        $schemaCollection = $connection->getSchemaCollection();
        $fingerprint = [];
        foreach ($schemaCollection->listTables() as $tableName) {
            if (!preg_match('/(?:^|_)phinxlog$/i', $tableName)) {
                continue;
            }
            try {
                $quoted = $connection->getDriver()->quoteIdentifier($tableName);
                $stmt = $connection->execute(
                    "SELECT version, migration_name FROM {$quoted} ORDER BY version ASC",
                );
                $rows = $stmt->fetchAll('assoc') ?: [];
            } catch (Exception $e) {
                // If a phinxlog variant has an unexpected column shape, skip it
                // rather than fail the whole export.
                Log::warning(sprintf(
                    'BackupService: skipping phinxlog "%s" in fingerprint (%s)',
                    $tableName,
                    $e->getMessage(),
                ));
                continue;
            }
            $fingerprint[$tableName] = array_map(static function ($row): array {
                return [
                    'version' => (string)($row['version'] ?? ''),
                    'migration_name' => (string)($row['migration_name'] ?? ''),
                ];
            }, $rows);
        }
        ksort($fingerprint);

        return $fingerprint;
    }

    /**
     * Export all application tables to an encrypted backup file.
     *
     * @param string $encryptionKey User-provided encryption key
     * @return array{data: string, meta: array} Encrypted bytes and metadata
     */
    public function export(string $encryptionKey): array
    {
        $archive = $this->exportLogicalArchive();
        $encrypted = $this->encrypt($archive['data'], $encryptionKey);
        $archive['data'] = $encrypted;
        $archive['meta']['size_bytes'] = strlen($encrypted);

        return $archive;
    }

    /**
     * Export all application tables as a gzip-compressed JSON logical archive.
     *
     * Encryption is intentionally left to the caller so managed platform
     * backups can use per-backup envelope keys without double encryption.
     *
     * @return array{data: string, meta: array{table_count: int, row_count: int, size_bytes: int}}
     */
    public function exportLogicalArchive(): array
    {
        $connection = $this->connection();
        $schemaCollection = $connection->getSchemaCollection();
        $allTables = $schemaCollection->listTables();

        // Filter out transient tables while preserving migration history.
        $tables = array_values(array_filter($allTables, function (string $table) {
            return !self::isExcludedTable($table);
        }));

        sort($tables);

        $migrationFingerprint = $this->getMigrationFingerprint();
        $schemaManifest = (new BackupSchemaManifestService())->export([], $this->connectionName);
        $payload = [
            'meta' => [
                'version' => self::FORMAT_VERSION,
                'created_at' => DateTime::now()->toIso8601String(),
                'table_count' => count($tables),
                'tables' => $tables,
                'migration_fingerprint' => $migrationFingerprint,
            ],
            'schema' => $schemaManifest,
            'tables' => [],
        ];

        $totalRows = 0;

        foreach ($tables as $tableName) {
            $quotedTable = $connection->getDriver()->quoteIdentifier($tableName);
            $stmt = $connection->execute("SELECT * FROM {$quotedTable}");
            $rows = $stmt->fetchAll('assoc') ?: [];

            $payload['tables'][$tableName] = $rows;
            $totalRows += count($rows);
        }

        $payload['meta']['row_count'] = $totalRows;

        // JSON → gzip. Managed backups apply envelope encryption separately.
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('Failed to encode backup data as JSON');
        }

        $compressed = gzencode($json, 9);
        if ($compressed === false) {
            throw new RuntimeException('Failed to compress backup data');
        }

        return [
            'data' => $compressed,
            'meta' => [
                'table_count' => count($tables),
                'row_count' => $totalRows,
                'size_bytes' => strlen($compressed),
            ],
        ];
    }

    /**
     * Validate that an encrypted backup can be opened before starting restore side effects.
     *
     * This decrypts, decompresses, and validates the payload structure only; it
     * does not reset schema, write rows, queue work, or mutate restore status.
     */
    public function validateImportPayload(string $encryptedData, string $encryptionKey): void
    {
        $this->validateLogicalArchive($this->decrypt($encryptedData, $encryptionKey));
    }

    /**
     * Validate a gzip-compressed JSON logical archive without restoring it.
     */
    public function validateLogicalArchive(string $compressedData): void
    {
        $this->decodeLogicalPayload($compressedData);
    }

    /**
     * Protect a managed logical archive with a temporary tenant restore credential.
     */
    public function encryptLogicalArchive(string $compressedData, string $encryptionKey): string
    {
        $this->validateLogicalArchiveHeader($compressedData);

        return $this->encrypt($compressedData, $encryptionKey);
    }

    /**
     * Validate that an encrypted backup starts with the expected JSON metadata.
     *
     * This intentionally avoids full JSON decoding in web requests; the queued
     * restore task performs full validation before making restore changes.
     */
    public function validateImportHeader(string $encryptedData, string $encryptionKey): void
    {
        $compressed = $this->decrypt($encryptedData, $encryptionKey);
        try {
            $this->validateLogicalArchiveHeader($compressed);
        } finally {
            sodium_memzero($compressed);
        }
    }

    /**
     * Decrypt a passphrase-protected backup into its logical archive.
     *
     * Used by the platform legacy-import path to convert a `.kmpbackup`
     * (upstream/self-service format) into a managed envelope-encrypted backup.
     */
    public function decryptToLogicalArchive(string $encryptedData, string $encryptionKey): string
    {
        return $this->decrypt($encryptedData, $encryptionKey);
    }

    /**
     * Validate the bounded header of a compressed logical archive.
     */
    private function validateLogicalArchiveHeader(string $compressedData): void
    {
        $jsonPrefix = $this->readGzipPrefix($compressedData, self::HEADER_PREFIX_LENGTH);

        if (
            !str_contains($jsonPrefix, '"meta"')
            || !str_contains($jsonPrefix, '"version":' . self::FORMAT_VERSION)
        ) {
            throw new RuntimeException('Invalid backup file header');
        }
    }

    /**
     * Decompress only the requested prefix without expanding the full archive.
     */
    private function readGzipPrefix(string $compressedData, int $maxLength): string
    {
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Unable to open backup validation stream');
        }

        try {
            $length = strlen($compressedData);
            $offset = 0;
            while ($offset < $length) {
                $written = fwrite($stream, substr($compressedData, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Unable to buffer backup data for validation');
                }
                $offset += $written;
            }
            if (!rewind($stream)) {
                throw new RuntimeException('Unable to rewind backup validation stream');
            }

            $warning = null;
            set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
                $warning = sprintf('%d: %s', $severity, $message);

                return true;
            });
            try {
                $filter = stream_filter_append(
                    $stream,
                    'zlib.inflate',
                    STREAM_FILTER_READ,
                    ['window' => 31],
                );
                $prefix = $filter === false ? false : stream_get_contents($stream, $maxLength);
            } finally {
                restore_error_handler();
            }
            if ($warning !== null || $filter === false || $prefix === false || $prefix === '') {
                throw new RuntimeException('Failed to decompress backup data — wrong key or corrupt file');
            }

            return $prefix;
        } finally {
            fclose($stream);
        }
    }

    /**
     * Import (restore) from an encrypted backup.
     *
     * @param string $encryptedData Raw encrypted backup bytes
     * @param string $encryptionKey User-provided encryption key
     * @param callable(array<string, mixed>):void|null $progressReporter Restore progress callback
     * @param callable|array{ignoreSchemaMismatch?: bool, cacheTenant?: \App\KMP\TenantMetadata}|null $options
     *   Restore options, or migration runner for BC. `cacheTenant` limits cache clearing to that tenant's keys.
     * @param callable():void|null $migrationRunner Post-import migration callback
     * @return array{table_count: int, row_count: int, constraints_not_valid?: int,
     *   payload_upgrade?: array<string, mixed>, post_restore?: array<string, int>} Import statistics
     */
    public function import(
        string $encryptedData,
        string $encryptionKey,
        ?callable $progressReporter = null,
        array|callable|null $options = [],
        ?callable $migrationRunner = null,
    ): array {
        $this->reportProgress($progressReporter, 'decrypting', 'Decrypting backup file.');
        $compressedData = $this->decrypt($encryptedData, $encryptionKey);

        return $this->importLogicalArchive(
            $compressedData,
            $progressReporter,
            $options,
            $migrationRunner,
        );
    }

    /**
     * Import a gzip-compressed JSON logical archive.
     *
     * @param string $compressedData Gzip-compressed versioned JSON payload
     * @param callable(array<string, mixed>):void|null $progressReporter Restore progress callback
     * @param callable|array{ignoreSchemaMismatch?: bool, cacheTenant?: \App\KMP\TenantMetadata}|null $options
     *   Restore options, or migration runner for BC. `cacheTenant` limits cache clearing to that tenant's keys.
     * @param callable():void|null $migrationRunner Post-import migration callback
     * @return array{table_count: int, row_count: int, constraints_not_valid?: int,
     *   payload_upgrade?: array<string, mixed>, post_restore?: array<string, int>}
     */
    public function importLogicalArchive(
        string $compressedData,
        ?callable $progressReporter = null,
        array|callable|null $options = [],
        ?callable $migrationRunner = null,
    ): array {
        if (is_callable($options) && $migrationRunner === null) {
            $migrationRunner = $options;
            $options = [];
        }
        $ignoreSchemaMismatch = (bool)(is_array($options) ? ($options['ignoreSchemaMismatch'] ?? false) : false);
        $cacheTenant = is_array($options) ? ($options['cacheTenant'] ?? null) : null;
        if ($cacheTenant !== null && !$cacheTenant instanceof TenantMetadata) {
            throw new InvalidArgumentException('cacheTenant must be a TenantMetadata instance.');
        }

        $payload = $this->decodeLogicalPayload($compressedData, $progressReporter);
        $upgrade = (new BackupPayloadUpgradeService())->upgrade($payload, $progressReporter);
        $payload = $upgrade['payload'];
        $payload = $this->ensureOperationalSchemaTables($payload);

        $this->reportSchemaMismatch($payload, $ignoreSchemaMismatch, $progressReporter);

        $stats = $this->importPayloadRows($payload, $progressReporter);
        $compatibilityPayload = $payload;
        $compatibilityPayload['tables'] = array_fill_keys(array_keys($payload['tables']), []);
        unset($payload);

        if ($migrationRunner !== null) {
            $this->reportProgress($progressReporter, 'migrating', 'Applying application migrations.');
            $this->clearApplicationCachesForRestore($cacheTenant);
            $migrationRunner();
            $this->clearApplicationCachesForRestore($cacheTenant);
            $this->reportProgress($progressReporter, 'migrated', 'Application migrations completed.', [
                'table_count' => $stats['table_count'],
                'tables_processed' => $stats['table_count'],
                'row_count' => $stats['row_count'],
                'rows_processed' => $stats['row_count'],
            ]);
        }

        $postRestoreStats = (new BackupRestoreCompatibilityService())->reconcile(
            $this->connection(),
            $compatibilityPayload,
            $progressReporter,
        );
        $this->clearApplicationCachesForRestore($cacheTenant);
        $this->reportProgress($progressReporter, 'completed', 'Restore transaction committed.', [
            'table_count' => $stats['table_count'],
            'tables_processed' => $stats['table_count'],
            'row_count' => $stats['row_count'],
            'rows_processed' => $stats['row_count'],
            'post_restore' => $postRestoreStats,
        ]);

        $stats['post_restore'] = $postRestoreStats;
        $stats['payload_upgrade'] = $upgrade['stats'];

        return $stats;
    }

    /**
     * Add operational table definitions that older backup manifests omitted.
     *
     * The rows remain excluded from the restore payload, but preserving table
     * shapes keeps runtime services usable after schema reset.
     *
     * @param array{meta: array<string, mixed>, schema: array<string, mixed>, tables: array<string, mixed>} $payload
     * @return array{meta: array<string, mixed>, schema: array<string, mixed>, tables: array<string, mixed>}
     */
    private function ensureOperationalSchemaTables(array $payload): array
    {
        $schemaTables = $payload['schema']['tables'] ?? [];
        if (!is_array($schemaTables)) {
            return $payload;
        }

        $missingTables = array_values(array_diff(self::OPERATIONAL_SCHEMA_TABLES, array_keys($schemaTables)));
        if ($missingTables === []) {
            return $payload;
        }

        $connection = $this->connection();
        $currentTables = $connection->getSchemaCollection()->listTables();
        $availableMissingTables = array_values(array_intersect($missingTables, $currentTables));
        if ($availableMissingTables === []) {
            return $payload;
        }

        $preservedSchema = (new BackupSchemaManifestService())->export(
            array_values(array_diff($currentTables, $availableMissingTables)),
            $this->connectionName,
        );
        foreach ($availableMissingTables as $tableName) {
            if (isset($preservedSchema['tables'][$tableName])) {
                $payload['schema']['tables'][$tableName] = $preservedSchema['tables'][$tableName];
            }
        }

        return $payload;
    }

    /**
     * @param callable(array<string, mixed>):void|null $progressReporter
     * @return array{meta: array<string, mixed>, schema: array<string, mixed>, tables: array<string, mixed>}
     */
    private function decodeLogicalPayload(
        string $compressedData,
        ?callable $progressReporter = null,
    ): array {
        $this->reportProgress($progressReporter, 'decompressing', 'Decompressing backup payload.');
        $json = gzdecode($compressedData);
        if ($json === false) {
            throw new RuntimeException('Failed to decompress backup data — wrong key or corrupt file');
        }

        $this->reportProgress($progressReporter, 'validating', 'Validating backup payload.');
        $payload = json_decode($json, true);
        if (!is_array($payload) || !isset($payload['meta']) || !is_array($payload['meta'])) {
            throw new RuntimeException('Invalid backup file structure');
        }
        if (($payload['meta']['version'] ?? null) !== self::FORMAT_VERSION) {
            throw new RuntimeException('Unsupported backup format. Regenerate the backup with this KMP release.');
        }
        if (
            !isset($payload['tables'], $payload['schema'])
            || !is_array($payload['schema'])
            || !is_array($payload['tables'])
        ) {
            throw new RuntimeException('Invalid backup file structure');
        }

        return $payload;
    }

    /**
     * @param array{schema: array<string, mixed>, tables: array<string, mixed>} $payload
     * @param callable(array<string, mixed>):void|null $progressReporter
     * @return array{table_count: int, row_count: int}
     */
    private function importPayloadRows(array $payload, ?callable $progressReporter = null): array
    {
        $tablesToRestore = [];
        foreach ($payload['tables'] as $tableName => $rows) {
            if (self::isExcludedTable($tableName)) {
                continue;
            }
            $tablesToRestore[$tableName] = is_array($rows) ? $rows : [];
        }

        $connection = $this->connection();
        $driver = $connection->getDriver();
        if (!$driver instanceof Postgres) {
            throw new RuntimeException('Backup restore requires PostgreSQL.');
        }
        $tableCount = count($tablesToRestore);
        $totalRows = 0;
        $processedTables = 0;
        $notValidatedConstraintCount = 0;

        $connection->begin();
        try {
            $this->reportProgress(
                $progressReporter,
                'resetting_schema',
                'Resetting database schema to backup structure.',
            );
            (new DatabaseSchemaResetService())->reset($payload['schema'], $progressReporter);

            $schemaCollection = $connection->getSchemaCollection();
            $tablesToRestore = $this->buildRestoreTableMap($tablesToRestore, $schemaCollection->listTables());
            $legacyPayloadTables = array_values(
                array_diff(array_keys($payload['tables']), array_keys($tablesToRestore)),
            );
            $tableCount = count($tablesToRestore);

            $this->reportProgress($progressReporter, 'preparing', 'Preparing database restore transaction.', [
                'table_count' => $tableCount,
                'tables_processed' => 0,
                'rows_processed' => 0,
                'tables_from_backup' => count($payload['tables']),
                'tables_cleared' => count(array_diff(array_keys($tablesToRestore), array_keys($payload['tables']))),
                'legacy_tables_available' => count($legacyPayloadTables),
            ]);

            // Managed Postgres blocks session_replication_role and DISABLE TRIGGER ALL.
            // Drop FK constraints transactionally, restore data, then re-add constraints.
            $this->reportProgress(
                $progressReporter,
                'preparing_constraints',
                'Dropping foreign key constraints for restore.',
                [
                    'table_count' => $tableCount,
                    'tables_processed' => $processedTables,
                    'rows_processed' => $totalRows,
                ],
            );
            $droppedForeignKeys = $this->dropPostgresForeignKeys(
                $connection,
                $driver,
                array_keys($tablesToRestore),
            );
            $this->reportProgress(
                $progressReporter,
                'preparing_constraints',
                sprintf('Dropped %d foreign key constraints. Starting table restore.', count($droppedForeignKeys)),
                [
                    'table_count' => $tableCount,
                    'tables_processed' => $processedTables,
                    'rows_processed' => $totalRows,
                ],
            );

            foreach ($tablesToRestore as $tableName => $rows) {
                $this->reportProgress($progressReporter, 'restoring_table', sprintf(
                    'Restoring table %s (%d/%d).',
                    $tableName,
                    $processedTables + 1,
                    $tableCount,
                ), [
                    'current_table' => $tableName,
                    'table_count' => $tableCount,
                    'tables_processed' => $processedTables,
                    'rows_processed' => $totalRows,
                ]);

                $tableSchema = $schemaCollection->describe($tableName, ['forceRefresh' => true]);
                $quotedTable = $driver->quoteIdentifier($tableName);
                // Use transactional TRUNCATE on Postgres to avoid long-running DELETEs on large tables.
                // CASCADE is required because FK constraints may reference this table.
                $connection->execute("TRUNCATE TABLE {$quotedTable} RESTART IDENTITY CASCADE");

                $rows = $this->filterRowsToCurrentColumns($rows, $tableSchema);
                if (!empty($rows)) {
                    $columns = array_keys($rows[0]);
                    if ($columns === []) {
                        $rows = [];
                    } else {
                        $tableRowCount = count($rows);
                        $tableRowsProcessed = 0;
                        $nextProgressAt = 100;
                        $insertBatchSize = $this->getInsertBatchSize(count($columns));
                        foreach (array_chunk($rows, $insertBatchSize) as $batch) {
                            $this->insertBatchRows(
                                $connection,
                                $driver,
                                $quotedTable,
                                $columns,
                                $batch,
                                $tableSchema,
                            );

                            $insertedRows = count($batch);
                            $totalRows += $insertedRows;
                            $tableRowsProcessed += $insertedRows;

                            if ($tableRowsProcessed >= $nextProgressAt || $tableRowsProcessed >= $tableRowCount) {
                                $this->reportProgress($progressReporter, 'restoring_table', sprintf(
                                    'Restoring table %s (%d/%d): %d/%d rows.',
                                    $tableName,
                                    $processedTables + 1,
                                    $tableCount,
                                    $tableRowsProcessed,
                                    $tableRowCount,
                                ), [
                                    'current_table' => $tableName,
                                    'current_table_rows_processed' => $tableRowsProcessed,
                                    'current_table_row_count' => $tableRowCount,
                                    'table_count' => $tableCount,
                                    'tables_processed' => $processedTables,
                                    'rows_processed' => $totalRows,
                                ]);
                                $nextProgressAt += 100;
                            }
                        }
                    }
                }

                $processedTables++;
                $this->reportProgress($progressReporter, 'table_restored', sprintf(
                    'Restored table %s (%d/%d).',
                    $tableName,
                    $processedTables,
                    $tableCount,
                ), [
                    'current_table' => $tableName,
                    'table_count' => $tableCount,
                    'tables_processed' => $processedTables,
                    'rows_processed' => $totalRows,
                ]);
            }

            $this->reportProgress(
                $progressReporter,
                'finalizing_constraints',
                sprintf('Recreating %d foreign key constraints.', count($droppedForeignKeys)),
                [
                    'table_count' => $tableCount,
                    'tables_processed' => $processedTables,
                    'rows_processed' => $totalRows,
                ],
            );
            $notValidatedConstraintCount = $this->restorePostgresForeignKeys(
                $connection,
                $driver,
                $droppedForeignKeys,
            );
            if ($notValidatedConstraintCount > 0) {
                $this->reportProgress(
                    $progressReporter,
                    'finalizing_constraints',
                    sprintf(
                        'Restore completed with warnings: %d foreign '
                        . 'key constraints were left NOT VALID due '
                        . 'existing orphaned data.',
                        $notValidatedConstraintCount,
                    ),
                    [
                        'table_count' => $tableCount,
                        'tables_processed' => $processedTables,
                        'rows_processed' => $totalRows,
                        'constraints_not_valid' => $notValidatedConstraintCount,
                    ],
                );
            }

            $this->reportProgress($progressReporter, 'finalizing', 'Finalizing restore.', [
                'table_count' => $tableCount,
                'tables_processed' => $processedTables,
                'rows_processed' => $totalRows,
            ]);

            $this->resetPostgresSequences($connection, $schemaCollection, $driver, array_keys($tablesToRestore));

            $connection->commit();
            $this->reportProgress($progressReporter, 'data_imported', 'Backup data import committed.', [
                'table_count' => $tableCount,
                'tables_processed' => $processedTables,
                'row_count' => $totalRows,
                'rows_processed' => $totalRows,
            ]);
        } catch (Throwable $e) {
            $connection->rollback();
            throw new RuntimeException('Restore failed: ' . $e->getMessage(), 0, $e);
        }

        return [
            'table_count' => $tableCount,
            'row_count' => $totalRows,
            'constraints_not_valid' => $notValidatedConstraintCount,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param callable(array<string, mixed>):void|null $progressReporter
     */
    private function reportSchemaMismatch(
        array $payload,
        bool $ignoreSchemaMismatch,
        ?callable $progressReporter = null,
    ): void {
        if ($ignoreSchemaMismatch) {
            return;
        }

        $backupFingerprint = $payload['meta']['migration_fingerprint'] ?? null;
        if (!is_array($backupFingerprint) || empty($backupFingerprint)) {
            return;
        }

        $currentFingerprint = $this->getMigrationFingerprint();
        if ($currentFingerprint === $backupFingerprint) {
            return;
        }

        $diff = $this->describeFingerprintDiff($backupFingerprint, $currentFingerprint);
        $this->reportProgress(
            $progressReporter,
            'schema_mismatch',
            'Backup schema differs from the current database; applying schema-aware restore.',
            ['migration_fingerprint_diff' => $diff],
        );
    }

    /**
     * Build restore table map for the current schema.
     *
     * A backup is a full logical snapshot. When an older backup is restored into
     * a newer schema, tables introduced after the backup was taken must be
     * emptied so stale current-environment data cannot survive the restore.
     * Tables that no longer exist in the current schema are left in the decoded
     * payload for compatibility migrators, but they are not inserted directly.
     *
     * @param array<string, array<int, array<string, mixed>>> $payloadTables
     * @param array<int, string> $currentTables
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function buildRestoreTableMap(array $payloadTables, array $currentTables): array
    {
        $payloadTables = array_filter(
            $payloadTables,
            static fn(string $tableName): bool => !self::isExcludedTable($tableName),
            ARRAY_FILTER_USE_KEY,
        );

        $currentRestoreTables = [];
        foreach ($currentTables as $tableName) {
            if (!self::isExcludedTable($tableName)) {
                $currentRestoreTables[] = $tableName;
            }
        }
        sort($currentRestoreTables);

        $tablesToRestore = [];
        foreach ($currentRestoreTables as $tableName) {
            $tablesToRestore[$tableName] = $payloadTables[$tableName] ?? [];
        }

        return $tablesToRestore;
    }

    /**
     * Drop columns that existed in the backup environment but no longer exist
     * in the current schema.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function filterRowsToCurrentColumns(array $rows, TableSchemaInterface $tableSchema): array
    {
        if ($rows === []) {
            return $rows;
        }

        $currentColumns = array_flip($tableSchema->columns());

        return array_map(
            static fn(array $row): array => array_intersect_key($row, $currentColumns),
            $rows,
        );
    }

    /**
     * Return the configured backup target connection.
     */
    private function connection(): Connection
    {
        /** @var \Cake\Database\Connection $connection */
        $connection = ConnectionManager::get($this->connectionName);

        return $connection;
    }

    /**
     * Drop FK constraints for Postgres tables and return definitions for later re-add.
     *
     * @param array<int, string> $tableNames
     * @return array<int, array{table: string, name: string, definition: string}>
     */
    private function dropPostgresForeignKeys(
        $connection,
        $driver,
        array $tableNames,
    ): array {
        if ($tableNames === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($tableNames), '?'));
        $sql = <<<SQL
SELECT t.relname AS table_name,
       c.conname AS constraint_name,
       pg_get_constraintdef(c.oid) AS definition
FROM pg_catalog.pg_constraint c
INNER JOIN pg_catalog.pg_class t ON t.oid = c.conrelid
INNER JOIN pg_catalog.pg_namespace n ON n.oid = t.relnamespace
WHERE c.contype = 'f'
  AND t.relname IN ({$placeholders})
  AND n.nspname = ANY(current_schemas(false))
ORDER BY t.relname, c.conname
SQL;
        $rows = $connection->execute($sql, array_values($tableNames))->fetchAll('assoc') ?: [];
        $dropped = [];

        foreach ($rows as $row) {
            $tableName = $row['table_name'] ?? null;
            $constraintName = $row['constraint_name'] ?? null;
            $definition = $row['definition'] ?? null;
            if (
                !is_string($tableName)
                || $tableName === ''
                || !is_string($constraintName)
                || $constraintName === ''
                || !is_string($definition)
                || $definition === ''
            ) {
                throw new RuntimeException('PostgreSQL returned incomplete foreign key metadata.');
            }

            $quotedTable = $driver->quoteIdentifier($tableName);
            $quotedConstraint = $driver->quoteIdentifier($constraintName);
            $connection->execute("ALTER TABLE {$quotedTable} DROP CONSTRAINT {$quotedConstraint}");

            $dropped[] = [
                'table' => $tableName,
                'name' => $constraintName,
                'definition' => $definition,
            ];
        }

        return $dropped;
    }

    /**
     * Re-add previously dropped Postgres FK constraints.
     *
     * @param array<int, array{table: string, name: string, definition: string}> $droppedForeignKeys
     */
    private function restorePostgresForeignKeys($connection, $driver, array $droppedForeignKeys): int
    {
        $notValidatedConstraintCount = 0;

        foreach ($droppedForeignKeys as $index => $foreignKey) {
            $quotedTable = $driver->quoteIdentifier($foreignKey['table']);
            $quotedConstraint = $driver->quoteIdentifier($foreignKey['name']);
            $constraintDefinition = stripos($foreignKey['definition'], 'NOT VALID') === false
                ? $foreignKey['definition'] . ' NOT VALID'
                : $foreignKey['definition'];
            $savepoint = sprintf('kmp_fk_validate_%d', $index);
            $constraintAdded = false;
            $connection->execute("SAVEPOINT {$savepoint}");
            try {
                $connection->execute(
                    "ALTER TABLE {$quotedTable} ADD CONSTRAINT {$quotedConstraint} {$constraintDefinition}",
                );
                $constraintAdded = true;
                $connection->execute(
                    "ALTER TABLE {$quotedTable} VALIDATE CONSTRAINT {$quotedConstraint}",
                );
                $connection->execute("RELEASE SAVEPOINT {$savepoint}");
            } catch (Throwable $e) {
                // Roll back the add/validate attempt so validation errors do not leave
                // the restore transaction aborted before final sequence/reset work runs.
                $connection->execute("ROLLBACK TO SAVEPOINT {$savepoint}");
                $connection->execute("RELEASE SAVEPOINT {$savepoint}");
                if (!$constraintAdded) {
                    throw $e;
                }

                $connection->execute(
                    "ALTER TABLE {$quotedTable} ADD CONSTRAINT {$quotedConstraint} {$constraintDefinition}",
                );
                // Keep the constraint as NOT VALID when legacy/orphaned rows are present.
                $notValidatedConstraintCount++;
                Log::warning(sprintf(
                    'Restore warning: FK %s on %s left NOT VALID: %s',
                    $foreignKey['name'],
                    $foreignKey['table'],
                    $e->getMessage(),
                ));
            }
        }

        return $notValidatedConstraintCount;
    }

    /**
     * Get insert batch size.
     *
     * @param int $columnCount
     * @return int
     */
    private function getInsertBatchSize(int $columnCount): int
    {
        // Keep a safety buffer under Postgres' 65535 parameter limit.
        $maxRowsByParams = intdiv(60000, max(1, $columnCount));

        return max(1, min(200, $maxRowsByParams));
    }

    /**
     * Reset Postgres sequences so new rows follow restored primary keys.
     *
     * @param array<int, string> $tableNames
     */
    private function resetPostgresSequences(
        Connection $connection,
        $schemaCollection,
        $driver,
        array $tableNames,
    ): void {
        foreach ($tableNames as $tableName) {
            $tableSchema = $schemaCollection->describe($tableName);
            if (!in_array('id', $tableSchema->columns(), true)) {
                continue;
            }

            $sequence = $connection->execute(
                "SELECT pg_get_serial_sequence(?, 'id')",
                [$tableName],
            )->fetchColumn(0);
            if (!$sequence) {
                continue;
            }

            $quotedTable = $driver->quoteIdentifier($tableName);
            $connection->execute(
                'SELECT setval(CAST(? AS regclass), COALESCE(MAX(id), 1), COALESCE(MAX(id), 0) > 0) '
                . "FROM {$quotedTable}",
                [$sequence],
            );
        }
    }

    /**
     * @param array<int, string> $columns
     * @param array<int, array<string, mixed>> $batch
     */
    private function insertBatchRows(
        $connection,
        $driver,
        string $quotedTable,
        array $columns,
        array $batch,
        TableSchemaInterface $tableSchema,
    ): void {
        if ($batch === []) {
            return;
        }

        $rowPlaceholder = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $valueSql = [];
        $params = [];

        foreach ($batch as $row) {
            $normalizedRow = $this->normalizeRowForInsert($row, $columns, $tableSchema);
            $valueSql[] = $rowPlaceholder;
            foreach ($columns as $column) {
                $params[] = $normalizedRow[$column] ?? null;
            }
        }

        $quotedCols = implode(', ', array_map([$driver, 'quoteIdentifier'], $columns));
        $connection->execute(
            "INSERT INTO {$quotedTable} ({$quotedCols}) VALUES " . implode(', ', $valueSql),
            $params,
        );
    }

    /**
     * Build a short human-readable diff between backup and current
     * migration fingerprints for error messages.
     *
     * @param array<string, array<int, array{version: string, migration_name: string}>> $backup
     * @param array<string, array<int, array{version: string, migration_name: string}>> $current
     */
    private function describeFingerprintDiff(array $backup, array $current): string
    {
        $lines = [];
        $allTables = array_unique(array_merge(array_keys($backup), array_keys($current)));
        sort($allTables);
        foreach ($allTables as $table) {
            $backupVersions = array_column($backup[$table] ?? [], 'version');
            $currentVersions = array_column($current[$table] ?? [], 'version');
            $onlyInBackup = array_values(array_diff($backupVersions, $currentVersions));
            $onlyInCurrent = array_values(array_diff($currentVersions, $backupVersions));
            if ($onlyInBackup === [] && $onlyInCurrent === []) {
                continue;
            }
            $lines[] = sprintf('  %s:', $table);
            if ($onlyInBackup !== []) {
                $lines[] = sprintf(
                    '    only in backup  : %s',
                    implode(', ', array_slice($onlyInBackup, 0, 5))
                    . (count($onlyInBackup) > 5 ? sprintf(' (+%d more)', count($onlyInBackup) - 5) : ''),
                );
            }
            if ($onlyInCurrent !== []) {
                $lines[] = sprintf(
                    '    only in current : %s',
                    implode(', ', array_slice($onlyInCurrent, 0, 5))
                    . (count($onlyInCurrent) > 5 ? sprintf(' (+%d more)', count($onlyInCurrent) - 5) : ''),
                );
            }
        }

        return $lines === []
            ? '  (fingerprints differ in structure but no version-level diff)'
            : implode("\n", $lines);
    }

    /**
     * @param callable(array<string, mixed>):void|null $progressReporter
     * @param array<string, mixed> $context
     */
    private function reportProgress(
        ?callable $progressReporter,
        string $phase,
        string $message,
        array $context = [],
    ): void {
        if ($progressReporter === null) {
            return;
        }

        $progressReporter(array_merge($context, [
            'phase' => $phase,
            'message' => $message,
        ]));
    }

    /**
     * Clear Cake cache pools around restore so schema and runtime state match DB.
     *
     * With a tenant, only that tenant's scoped keys are removed, so shared caches
     * and sessions of other tenants stay intact.
     *
     * @param \App\KMP\TenantMetadata|null $tenant Limit clearing to this tenant
     * @return void
     */
    private function clearApplicationCachesForRestore(?TenantMetadata $tenant = null): void
    {
        if ($tenant !== null) {
            TenantCacheClearer::clear($tenant);

            return;
        }
        foreach (Cache::configured() as $cacheConfig) {
            if (in_array($cacheConfig, ['restore_status', '_cake_core_', '_cake_routes_'], true)) {
                continue;
            }

            try {
                if (!Cache::clear($cacheConfig)) {
                    Log::warning(sprintf('Failed to clear cache config "%s" after restore.', $cacheConfig));
                }
            } catch (Throwable $e) {
                Log::warning(sprintf(
                    'Failed to clear cache config "%s" after restore: %s',
                    $cacheConfig,
                    $e->getMessage(),
                ));
            }
        }
    }

    /**
     * Normalize row values for PostgreSQL restores, coercing temporal values from
     * ISO-8601 JSON forms to DB-friendly SQL literal formats.
     *
     * @param array<string, mixed> $row
     * @param array<int, string> $columns
     * @return array<string, mixed>
     */
    private function normalizeRowForInsert(
        array $row,
        array $columns,
        TableSchemaInterface $tableSchema,
    ): array {
        // Postgres rejects empty strings for non-text types.
        // Coerce legacy empty-string values so non-nullable boolean/numeric columns
        // get a valid fallback (for example required => 0) instead of ''.
        foreach ($columns as $column) {
            if (!array_key_exists($column, $row)) {
                continue;
            }

            $columnType = $tableSchema->getColumnType($column);
            if ($columnType === null) {
                continue;
            }

            if ($row[$column] === null) {
                $normalizedNull = $this->normalizeNullForRestore($tableSchema, $column, $columnType);
                if ($normalizedNull['converted']) {
                    $row[$column] = $normalizedNull['value'];
                }

                continue;
            }

            $normalizedComplex = $this->normalizeComplexValueForRestore($row[$column], $columnType);
            if ($normalizedComplex['converted']) {
                $row[$column] = $normalizedComplex['value'];

                continue;
            }

            if ($columnType === 'boolean') {
                $row[$column] = $this->normalizeBooleanForPostgres($tableSchema, $column, $row[$column]);

                continue;
            }

            if (!is_string($row[$column]) || trim($row[$column]) !== '') {
                continue;
            }

            if (in_array($columnType, ['string', 'text', 'citext', 'char', 'uuid'], true)) {
                continue;
            }

            $normalizedEmpty = $this->normalizeEmptyStringForRestore($tableSchema, $column, $columnType);
            if ($normalizedEmpty['converted']) {
                $row[$column] = $normalizedEmpty['value'];

                continue;
            }

            $row[$column] = null;
        }

        return $row;
    }

    /**
     * Normalize Postgres boolean column values from mixed JSON payload forms.
     */
    private function normalizeBooleanForPostgres(TableSchemaInterface $tableSchema, string $column, mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        if (is_int($value) || is_float($value)) {
            return ((int)$value) === 0 ? 0 : 1;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if ($normalized === '') {
                $fallback = $this->normalizeEmptyStringForRestore($tableSchema, $column, 'boolean');

                return $fallback['converted'] ? $fallback['value'] : null;
            }
            if (in_array($normalized, ['1', 'true', 't', 'yes', 'y', 'on'], true)) {
                return 1;
            }
            if (in_array($normalized, ['0', 'false', 'f', 'no', 'n', 'off'], true)) {
                return 0;
            }
        }

        if ($value === null) {
            $fallback = $this->normalizeNullForRestore($tableSchema, $column, 'boolean');
            if ($fallback['converted']) {
                return $fallback['value'];
            }
        }

        return $value;
    }

    /**
     * Coerce empty-string values for numeric/boolean/temporal restore columns.
     *
     * @return array{converted: bool, value: mixed}
     */
    private function normalizeEmptyStringForRestore(
        TableSchemaInterface $tableSchema,
        string $column,
        string $columnType,
    ): array {
        $columnDefinition = $tableSchema->getColumn($column) ?? [];
        if (array_key_exists('default', $columnDefinition) && $columnDefinition['default'] !== null) {
            return [
                'converted' => true,
                'value' => $this->normalizeColumnScalarForRestore($columnDefinition['default'], $columnType),
            ];
        }

        if ($tableSchema->isNullable($column)) {
            return ['converted' => true, 'value' => null];
        }

        return match ($columnType) {
            'boolean', 'integer', 'biginteger', 'smallinteger', 'tinyinteger' => ['converted' => true, 'value' => 0],
            'float', 'decimal' => ['converted' => true, 'value' => 0.0],
            default => ['converted' => false, 'value' => ''],
        };
    }

    /**
     * Coerce nulls for non-nullable restore columns.
     *
     * @return array{converted: bool, value: mixed}
     */
    private function normalizeNullForRestore(
        TableSchemaInterface $tableSchema,
        string $column,
        string $columnType,
    ): array {
        if ($tableSchema->isNullable($column)) {
            return ['converted' => false, 'value' => null];
        }

        $columnDefinition = $tableSchema->getColumn($column) ?? [];
        if (array_key_exists('default', $columnDefinition) && $columnDefinition['default'] !== null) {
            return [
                'converted' => true,
                'value' => $this->normalizeColumnScalarForRestore($columnDefinition['default'], $columnType),
            ];
        }

        if ($column === 'additional_info' && in_array($columnType, ['json', 'jsonb', 'text', 'string'], true)) {
            return ['converted' => true, 'value' => '{}'];
        }

        return match ($columnType) {
            'boolean', 'integer', 'biginteger', 'smallinteger', 'tinyinteger' => ['converted' => true, 'value' => 0],
            'float', 'decimal' => ['converted' => true, 'value' => 0.0],
            'json', 'jsonb' => ['converted' => true, 'value' => '{}'],
            'text', 'string', 'citext', 'char', 'uuid' => ['converted' => true, 'value' => ''],
            default => ['converted' => false, 'value' => null],
        };
    }

    /**
     * Coerce scalar values into DB-safe representations for PostgreSQL restores.
     */
    private function normalizeColumnScalarForRestore(mixed $value, string $columnType): mixed
    {
        if (is_bool($value) && $this->isNumericColumnType($columnType)) {
            return $value ? 1 : 0;
        }

        if ((is_int($value) || is_float($value)) && $columnType === 'boolean') {
            return ((int)$value) === 0 ? 0 : 1;
        }

        if (is_string($value) && $value !== '' && $this->isIntegerLikeType($columnType) && is_numeric($value)) {
            return (int)$value;
        }

        if (
            is_string($value) && $value !== '' && in_array(
                $columnType,
                ['float', 'decimal'],
                true,
            ) && is_numeric($value)
        ) {
            return (float)$value;
        }

        return $value;
    }

    /**
     * Coerce array/object values for PostgreSQL restores.
     *
     * @return array{converted: bool, value: mixed}
     */
    private function normalizeComplexValueForRestore(mixed $value, string $columnType): array
    {
        if (!is_array($value) && !is_object($value)) {
            return ['converted' => false, 'value' => $value];
        }

        if (!in_array($columnType, ['json', 'jsonb', 'text', 'string', 'citext', 'char', 'uuid'], true)) {
            return ['converted' => false, 'value' => $value];
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            return ['converted' => true, 'value' => ''];
        }

        return ['converted' => true, 'value' => $encoded];
    }

    /**
     * Check if integer like type.
     *
     * @param string $columnType
     * @return bool
     */
    private function isIntegerLikeType(string $columnType): bool
    {
        return in_array($columnType, ['boolean', 'integer', 'biginteger', 'smallinteger', 'tinyinteger'], true);
    }

    /**
     * Check if numeric column type.
     *
     * @param string $columnType
     * @return bool
     */
    private function isNumericColumnType(string $columnType): bool
    {
        return $this->isIntegerLikeType($columnType) || in_array($columnType, ['float', 'decimal'], true);
    }

    /**
     * Encrypt data with AES-256-GCM using a PBKDF2-derived key.
     *
     * Output format: salt(16) + iv(12) + tag(16) + ciphertext
     */
    private function encrypt(string $data, string $passphrase): string
    {
        $salt = random_bytes(self::SALT_LENGTH);
        $key = $this->deriveKey($passphrase, $salt);
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $data,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH,
        );

        if ($ciphertext === false) {
            throw new RuntimeException('Encryption failed');
        }

        return $salt . $iv . $tag . $ciphertext;
    }

    /**
     * Decrypt data encrypted by encrypt().
     */
    private function decrypt(string $data, string $passphrase): string
    {
        $minLen = self::SALT_LENGTH + self::IV_LENGTH + self::TAG_LENGTH + 1;
        if (strlen($data) < $minLen) {
            throw new RuntimeException('Invalid encrypted data — too short');
        }

        $offset = 0;
        $salt = substr($data, $offset, self::SALT_LENGTH);
        $offset += self::SALT_LENGTH;
        $iv = substr($data, $offset, self::IV_LENGTH);
        $offset += self::IV_LENGTH;
        $tag = substr($data, $offset, self::TAG_LENGTH);
        $offset += self::TAG_LENGTH;
        $ciphertext = substr($data, $offset);

        $key = $this->deriveKey($passphrase, $salt);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
        );

        if ($plaintext === false) {
            throw new RuntimeException('Decryption failed — wrong encryption key or corrupt file');
        }

        return $plaintext;
    }

    /**
     * Derive a 256-bit key from a passphrase using PBKDF2.
     */
    private function deriveKey(string $passphrase, string $salt): string
    {
        return hash_pbkdf2(self::PBKDF2_ALGO, $passphrase, $salt, self::PBKDF2_ITERATIONS, 32, true);
    }
}
