<?php
declare(strict_types=1);

/**
 * Copy helper for build-source.sh. `tables` lists the configuration tables training copies
 * (except app_settings); `scrub` cleans the copied rows the way training receives them, copies
 * cleaned app_settings from the source, and resets sequences.
 *
 * Reads SOURCE_DB, REHEARSAL_SOURCE_DB and REHEARSAL_OWNER from the environment. The source
 * connection is read only.
 */

require '/var/www/html/vendor/autoload.php';
$app = new \App\Application('/var/www/html/config');
$app->bootstrap();

use App\Services\BackupService;
use App\Services\Training\TrainingConfigCatalog;
use Cake\Datasource\ConnectionManager;

$env = static function (string $name): string {
    $value = (string)getenv($name);
    if (!preg_match('/^[a-z_][a-z0-9_]*$/D', $value)) {
        throw new RuntimeException("{$name} must be a plain identifier.");
    }

    return $value;
};
$base = ConnectionManager::getConfig('platform');
unset($base['url']);
// A fresh schema description per database: never a cached one from another database.
$base['cacheMetadata'] = false;
ConnectionManager::setConfig('rehearsal_source_probe', ['database' => $env('SOURCE_DB')] + $base);
ConnectionManager::setConfig('rehearsal_target', ['database' => $env('REHEARSAL_SOURCE_DB')] + $base);
$probe = ConnectionManager::get('rehearsal_source_probe');
$probe->execute('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY');
$copied = array_values(array_filter(
    array_diff($probe->getSchemaCollection()->listTables(), BackupService::excludedTables()),
    [TrainingConfigCatalog::class, 'isCopied'],
));
$missing = TrainingConfigCatalog::missingTables($copied);
if ($missing !== []) {
    throw new RuntimeException('Source tenant is missing configuration tables: ' . implode(', ', $missing));
}
sort($copied);

if (($argv[1] ?? '') === 'tables') {
    echo implode("\n", array_diff($copied, ['app_settings'])), "\n";
    exit(0);
}
if (($argv[1] ?? '') !== 'scrub') {
    fwrite(STDERR, "Usage: php copy-config.php tables|scrub\n");
    exit(64);
}

$target = ConnectionManager::get('rehearsal_target');
$target->execute('SET ROLE ' . $target->getDriver()->quoteIdentifier($env('REHEARSAL_OWNER')));

$describe = static function (string $table) use ($target): array {
    $schema = $target->getSchemaCollection()->describe($table);
    $nullable = [];
    $types = [];
    foreach ($schema->columns() as $column) {
        $nullable[$column] = (bool)($schema->getColumn($column)['null'] ?? false);
        $types[$column] = $schema->getColumnType($column);
    }

    return [$schema->columns(), $nullable, $types];
};

$changed = 0;
$deleted = 0;
foreach (array_diff($copied, ['app_settings']) as $table) {
    if (TrainingConfigCatalog::isMigrationHistory($table)) {
        continue;
    }
    [$columns, $nullable, $types] = $describe($table);
    $hasId = in_array('id', $columns, true);
    $quoted = $target->getDriver()->quoteIdentifier($table);
    $rows = $target->execute("SELECT * FROM {$quoted}" . ($hasId ? ' ORDER BY id' : ''))->fetchAll('assoc') ?: [];
    $scrubbed = TrainingConfigCatalog::scrub($table, $rows, $nullable);
    if ($scrubbed === $rows) {
        continue;
    }
    if (!$hasId) {
        throw new RuntimeException("Cleaning changed {$table}, which has no id column.");
    }
    $byId = array_column($scrubbed, null, 'id');
    foreach ($rows as $row) {
        $after = $byId[$row['id']] ?? null;
        if ($after === null) {
            $target->delete($table, ['id' => $row['id']]);
            $deleted++;
            continue;
        }
        $diff = array_filter(
            $after,
            static fn($value, $column): bool => ($row[$column] ?? null) !== $value,
            ARRAY_FILTER_USE_BOTH,
        );
        if ($diff !== []) {
            $target->update($table, $diff, ['id' => $row['id']], array_intersect_key($types, $diff));
            $changed++;
        }
    }
}
echo "Cleaned configuration rows: {$changed} changed, {$deleted} removed.\n";

// app_settings never lands uncleaned: read it from the source and insert only what training keeps.
[, $nullable, $types] = $describe('app_settings');
$types = array_map(static fn(string $type): string => $type === 'json' ? 'string' : $type, $types);
$settings = TrainingConfigCatalog::scrub(
    'app_settings',
    $probe->execute('SELECT * FROM app_settings ORDER BY id')->fetchAll('assoc') ?: [],
    $nullable,
);
foreach ($settings as $row) {
    $target->insert('app_settings', $row, array_intersect_key($types, $row));
}
echo 'Kept app_settings rows: ', count($settings), ".\n";

$sequences = $target->execute(
    "SELECT c.relname AS tbl, a.attname AS col, pg_get_serial_sequence(quote_ident(c.relname), a.attname) AS seq
       FROM pg_class c JOIN pg_attribute a ON a.attrelid = c.oid
      WHERE c.relkind = 'r' AND c.relnamespace = 'public'::regnamespace AND a.attnum > 0
        AND pg_get_serial_sequence(quote_ident(c.relname), a.attname) IS NOT NULL",
)->fetchAll('assoc') ?: [];
$driver = $target->getDriver();
foreach ($sequences as $sequence) {
    $table = $driver->quoteIdentifier($sequence['tbl']);
    $target->execute(sprintf(
        'SELECT setval(%s, COALESCE((SELECT MAX(%s) FROM %s), 1), (SELECT COUNT(*) > 0 FROM %s))',
        $driver->quote($sequence['seq']),
        $driver->quoteIdentifier($sequence['col']),
        $table,
        $table,
    ));
}
echo 'Reset sequences: ', count($sequences), ".\n";
