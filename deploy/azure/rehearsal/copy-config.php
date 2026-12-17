<?php
declare(strict_types=1);

// Run in the production admin job. No raw configuration rows may cross into a POC database.
if (!filter_var(getenv('KMP_ADMIN_JOB'), FILTER_VALIDATE_BOOLEAN)) {
    throw new RuntimeException('The rehearsal copy requires an administrative job.');
}

require '/var/www/html/vendor/autoload.php';
$app = new \App\Application('/var/www/html/config');
$app->bootstrap();

use App\Services\BackupService;
use App\Services\Training\TrainingConfigCatalog;
use Cake\Datasource\ConnectionManager;

$env = static function (string $name): string {
    $value = (string)getenv($name);
    if (!preg_match('/^[a-z_][a-z0-9_]{0,62}$/D', $value)) {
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
$probe->begin();
$probe->execute('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
$copied = array_values(array_filter(
    array_diff($probe->getSchemaCollection()->listTables(), BackupService::excludedTables()),
    [TrainingConfigCatalog::class, 'isCopied'],
));
$missing = TrainingConfigCatalog::missingTables($copied);
if ($missing !== []) {
    throw new RuntimeException('Source tenant is missing configuration tables: ' . implode(', ', $missing));
}
sort($copied);

if (($argv[1] ?? '') === 'check') {
    $probe->commit();
    echo 'Copying configuration from ', count($copied), " tables.\n";
    exit(0);
}
if (($argv[1] ?? '') !== 'copy') {
    fwrite(STDERR, "Usage: php copy-config.php check|copy\n");
    exit(64);
}

// Keep the complete raw snapshot on the read-only side of the transfer.
$clean = [];
foreach ($copied as $table) {
    $schema = $probe->getSchemaCollection()->describe($table);
    $nullable = [];
    $types = [];
    foreach ($schema->columns() as $column) {
        $nullable[$column] = (bool)($schema->getColumn($column)['null'] ?? false);
        $type = $schema->getColumnType($column);
        // The driver already returned encoded JSON.
        $types[$column] = in_array($type, ['json', 'jsonb'], true) ? 'string' : $type;
    }
    $quoted = $probe->getDriver()->quoteIdentifier($table);
    $order = in_array('id', $schema->columns(), true) ? ' ORDER BY id' : '';
    $rows = $probe->execute("SELECT * FROM {$quoted}{$order}")->fetchAll('assoc') ?: [];
    $clean[$table] = [TrainingConfigCatalog::scrub($table, $rows, $nullable), $types];
    unset($rows);
}
$probe->commit();

$target = ConnectionManager::get('rehearsal_target');
$target->transactional(static function ($target) use ($env, $clean): void {
    $target->execute('SET LOCAL ROLE ' . $target->getDriver()->quoteIdentifier($env('REHEARSAL_OWNER')));
    foreach ($clean as $table => [$rows, $types]) {
        foreach ($rows as $row) {
            $target->insert($table, $row, array_intersect_key($types, $row));
        }
    }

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
});
