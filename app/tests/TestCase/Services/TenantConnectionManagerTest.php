<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services;

use App\KMP\Telemetry\RequestQueryCounter;
use App\KMP\TenantContext;
use App\KMP\TenantMetadata;
use App\Services\TenantConnectionManager;
use App\Test\TestCase\Support\ArraySecretStore;
use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use Cake\Datasource\ConnectionManager;
use Cake\TestSuite\TestCase;
use RuntimeException;

class TenantConnectionManagerTest extends TestCase
{
    public function testTenantConnectionSwitchRetainsTheActiveRequestQueryCounter(): void
    {
        $config = ConnectionManager::getConfig('default');
        $this->assertIsArray($config);
        $tenant = new TenantMetadata(
            'counter-tenant',
            'counter',
            'Counter fixture',
            'active',
            (string)$config['host'],
            (string)$config['database'],
            (string)$config['username'],
        );
        $manager = new TenantConnectionManager(new ArraySecretStore([
            'tenant.counter.db.password' => (string)($config['password'] ?? ''),
        ]));
        $counter = RequestQueryCounter::instance();
        $counter->beginRequest('fixture-request', 'GET', 'counter.localhost', '/members', '/members', '', false);
        try {
            $manager->withTenant($tenant, function () use ($counter): void {
                $connection = ConnectionManager::get('default');
                $this->assertSame($counter, $connection->getDriver()->getLogger());
                $counter->reset();
                $this->assertSame(1, (int)$connection->execute('SELECT 1')->fetch()[0]);
                $this->assertSame(1, $counter->count());
            });
        } finally {
            $counter->clearRequest();
            $counter->reset();
        }
        $this->assertNull(TenantContext::tryCurrent());
    }

    public function testWithTenantBindsTenantConnectionAndRestoresContext(): void
    {
        $defaultConfig = ConnectionManager::getConfig('default');
        $this->assertIsArray($defaultConfig);
        $password = (string)($defaultConfig['password'] ?? '');
        $tenant = new TenantMetadata(
            'tenant-id',
            'demo',
            'Demo',
            'active',
            (string)$defaultConfig['host'],
            (string)$defaultConfig['database'],
            (string)$defaultConfig['username'],
            '20260516000000',
        );
        $manager = new TenantConnectionManager(new ArraySecretStore([
            'tenant.demo.db.password' => $password,
        ]));

        $result = $manager->withTenant($tenant, function (): string {
            $this->assertSame('demo', TenantContext::slug());
            $connection = ConnectionManager::get(TenantConnectionManager::CONNECTION_ALIAS);

            return (string)$connection->execute('SELECT 1')->fetch()[0];
        });

        $this->assertSame('1', $result);
        $this->assertNull(TenantContext::tryCurrent());
        $this->assertFalse(in_array(TenantConnectionManager::CONNECTION_ALIAS, ConnectionManager::configured(), true));
    }

    public function testEachTenantDatabaseHasItsOwnSchemaCache(): void
    {
        $manager = new TenantConnectionManager(new ArraySecretStore([
            'tenant.kingdom.db.password' => 'secret',
            'tenant.training.db.password' => 'secret',
            'tenant.renamed.db.password' => 'secret',
        ]));
        $tenant = fn(string $slug, string $database): TenantMetadata => new TenantMetadata(
            $slug . '-id',
            $slug,
            ucfirst($slug),
            'active',
            'db.example.test',
            $database,
            $slug . '_role',
        );

        $kingdom = $manager->buildConnectionConfig($tenant('kingdom', 'kmp_kingdom'));
        $training = $manager->buildConnectionConfig($tenant('training', 'kmp_training'));
        $sameDatabase = $manager->buildConnectionConfig($tenant('renamed', 'KMP_KINGDOM'));

        // Cake keys cached table descriptions by this prefix, not by the shared connection name.
        $this->assertSame(TenantConnectionManager::CONNECTION_ALIAS, $kingdom['name']);
        $this->assertNotSame($kingdom['cacheKeyPrefix'], $training['cacheKeyPrefix']);
        $this->assertSame($kingdom['cacheKeyPrefix'], $sameDatabase['cacheKeyPrefix']);
        $this->assertNotSame(TenantConnectionManager::CONNECTION_ALIAS, $kingdom['cacheKeyPrefix']);
    }

    public function testMissingPasswordSecretFailsFast(): void
    {
        $manager = new TenantConnectionManager(new ArraySecretStore([]));

        $this->expectException(RuntimeException::class);
        $manager->buildConnectionConfig(new TenantMetadata(
            'tenant-id',
            'demo',
            'Demo',
            'active',
            'db',
            'demo_db',
            'demo_role',
        ));
    }

    public function testWithTenantRoutesDefaultConnectionAndRestoresIt(): void
    {
        $previousDefaultConfig = ConnectionManager::getConfig('default');
        $previousDefaultAlias = ConnectionManager::aliases()['default'] ?? null;
        $this->assertIsArray($previousDefaultConfig);
        $directory = ROOT . DS . 'tmp' . DS . 'tests';
        if (!is_dir($directory)) {
            mkdir($directory, 0770, true);
        }
        $baseDatabase = $directory . DS . 'tenant-manager-default.sqlite';
        $tenantDatabase = $directory . DS . 'tenant-manager-tenant.sqlite';
        foreach ([$baseDatabase, $tenantDatabase] as $database) {
            if (file_exists($database)) {
                unlink($database);
            }
        }

        try {
            if ($previousDefaultAlias !== null) {
                ConnectionManager::dropAlias('default');
            }
            ConnectionManager::drop('default');
            ConnectionManager::setConfig('default', [
                'className' => Connection::class,
                'driver' => Sqlite::class,
                'database' => $baseDatabase,
                'host' => 'localhost',
                'username' => 'base',
                'password' => 'base-secret',
                'cacheMetadata' => false,
                'quoteIdentifiers' => false,
            ]);
            ConnectionManager::get('default')->execute('CREATE TABLE base_marker (id INTEGER PRIMARY KEY)');

            $tenant = new TenantMetadata(
                'tenant-id',
                'demo',
                'Demo',
                'active',
                'localhost',
                $tenantDatabase,
                'tenant_user',
            );
            $manager = new TenantConnectionManager(new ArraySecretStore([
                'tenant.demo.db.password' => 'tenant-secret',
            ]));

            $manager->withTenant($tenant, function () use ($tenantDatabase): void {
                $this->assertSame($tenantDatabase, ConnectionManager::get('default')->config()['database'] ?? null);
                ConnectionManager::get('default')->execute('CREATE TABLE tenant_marker (id INTEGER PRIMARY KEY)');
                $this->assertTrue(in_array(
                    'tenant_marker',
                    ConnectionManager::get(TenantConnectionManager::CONNECTION_ALIAS)->getSchemaCollection()->listTables(),
                    true,
                ));
            });

            $this->assertSame($baseDatabase, ConnectionManager::getConfig('default')['database'] ?? null);
            $this->assertFalse(in_array(
                'tenant_marker',
                ConnectionManager::get('default')->getSchemaCollection()->listTables(),
                true,
            ));
        } finally {
            if (array_key_exists('default', ConnectionManager::aliases())) {
                ConnectionManager::dropAlias('default');
            }
            ConnectionManager::drop('default');
            if ($previousDefaultAlias !== null) {
                ConnectionManager::alias($previousDefaultAlias, 'default');
            } else {
                ConnectionManager::setConfig('default', $previousDefaultConfig);
            }
            foreach ([$baseDatabase, $tenantDatabase] as $database) {
                if (file_exists($database)) {
                    unlink($database);
                }
            }
        }
    }
}
