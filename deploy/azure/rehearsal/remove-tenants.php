<?php
declare(strict_types=1);

use App\Services\BackupStorageService;
use Cake\Datasource\ConnectionManager;

// Run through run-job-script.sh in the POC administrative job. Bind retries to
// the IDs recorded at provisioning, even if an archived slug has been reused.
if (!filter_var(getenv('KMP_ADMIN_JOB'), FILTER_VALIDATE_BOOLEAN)) {
    throw new RuntimeException('Rehearsal cleanup requires an administrative job.');
}
$expected = [];
foreach (preg_split('/\s+/', trim((string)getenv('REHEARSAL_TENANTS'))) as $pair) {
    if (!preg_match('/^(rehearsal-[a-z0-9]+(?:-[a-z0-9]+)*)=([0-9a-f-]{36})$/D', $pair, $match)
        || isset($expected[$match[1]])
    ) {
        throw new RuntimeException('REHEARSAL_TENANTS requires distinct rehearsal-slug=UUID pairs.');
    }
    $expected[$match[1]] = $match[2];
}

require '/var/www/html/vendor/autoload.php';
$app = new \App\Application('/var/www/html/config');
$app->bootstrap();

// DROP DATABASE needs a separate, nontransactional connection to the same server.
$base = ConnectionManager::getConfig('platform');
unset($base['url']);
ConnectionManager::setConfig('rehearsal_maintenance', ['database' => 'postgres'] + $base);
$maintenance = ConnectionManager::get('rehearsal_maintenance');
$platform = ConnectionManager::get('platform');
$platform->transactional(static function ($platform) use ($expected, $maintenance): void {
    // Hold all rows until the last destructive operation. A concurrent removal must fail before touching files.
    $slots = implode(', ', array_fill(0, count($expected), '?'));
    $targets = $platform->execute(
        "SELECT id, slug, db_name, db_role FROM tenants WHERE slug IN ($slots) AND status = 'archived'
         ORDER BY slug FOR UPDATE NOWAIT",
        array_keys($expected),
    )->fetchAll('assoc');
    if (count($targets) !== count($expected)) {
        throw new RuntimeException('Every requested tenant must exist and be archived.');
    }
    foreach ($targets as $tenant) {
        if ($tenant['id'] !== $expected[$tenant['slug']]) {
            throw new RuntimeException('Tenant identity changed. Check the original rehearsal registration.');
        }
        foreach ([$tenant['db_name'], $tenant['db_role']] as $name) {
            if (!preg_match('/^[a-z_][a-z0-9_]{0,62}$/D', $name) || !str_contains($name, 'rehearsal')) {
                throw new RuntimeException('Each database and role must be a rehearsal identifier.');
            }
        }
    }

    $storage = new BackupStorageService();
    $fs = (new ReflectionProperty($storage, 'filesystem'))->getValue($storage);
    foreach ($targets as $tenant) {
        $prefix = 'tenants/' . $tenant['slug'] . '/';
        foreach ($fs->listContents($prefix, true) as $item) {
            if ($item->isFile() && str_starts_with($item->path(), $prefix)) {
                $fs->delete($item->path());
            }
        }
    }

    // Files and DDL cannot roll back. A retry can finish any partial removal using the locked registry.
    $driver = $maintenance->getDriver();
    foreach ($targets as $tenant) {
        $db = $driver->quoteIdentifier($tenant['db_name']);
        $role = $driver->quoteIdentifier($tenant['db_role']);
        $maintenance->execute("DROP DATABASE IF EXISTS {$db} WITH (FORCE)");
        $maintenance->execute("DROP ROLE IF EXISTS {$role}");
    }
    foreach ($targets as $tenant) {
        foreach (['platform_secret_values', 'tenant_secrets_index'] as $table) {
            $platform->execute(
                "DELETE FROM {$table} WHERE tenant_id = ? OR (tenant_id IS NULL AND name LIKE ?)",
                [$tenant['id'], 'tenant.' . $tenant['slug'] . '.%'],
            );
        }
        $deleted = $platform->execute(
            "DELETE FROM tenants WHERE id = ? AND status = 'archived'",
            [$tenant['id']],
        );
        if ($deleted->rowCount() !== 1) {
            throw new RuntimeException('Could not remove the locked rehearsal tenant.');
        }
    }
});
echo 'Removed rehearsal tenants, backups, secrets, databases and roles for ', implode(', ', array_keys($expected)), ".\n";
