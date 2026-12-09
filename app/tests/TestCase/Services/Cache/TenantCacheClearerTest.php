<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\Cache;

use App\KMP\TenantContext;
use App\KMP\TenantMetadata;
use App\Services\Cache\TenantAwareCache;
use App\Services\Cache\TenantCacheClearer;
use Cake\Cache\Cache;
use Cake\Cache\Engine\ApcuEngine;
use Cake\Cache\Engine\RedisEngine;
use Cake\TestSuite\TestCase;

/**
 * Clearing one tenant's cache must leave other tenants and sessions in a shared cache intact.
 */
class TenantCacheClearerTest extends TestCase
{
    private const CONFIG = 'tenant_cache_clearer_test';

    protected function tearDown(): void
    {
        if (in_array(self::CONFIG, Cache::configured(), true)) {
            Cache::clear(self::CONFIG);
            Cache::drop(self::CONFIG);
        }
        parent::tearDown();
    }

    public function testApcuClearsOnlyTheTargetTenantsKeys(): void
    {
        $this->assertTrue(
            function_exists('apcu_enabled') && apcu_enabled(),
            'APCu must be enabled for the CLI (phpunit.xml.dist sets apc.enable_cli=1).',
        );
        Cache::setConfig(self::CONFIG, ['className' => ApcuEngine::class, 'prefix' => 'tcc_test_']);

        $this->assertOnlyTargetTenantCleared();
    }

    public function testApcuClearsTenantKeysInAGroupedConfig(): void
    {
        $this->assertTrue(function_exists('apcu_enabled') && apcu_enabled(), 'APCu must be enabled for the CLI.');
        // Like member_permissions and branch_structure: keys are stored behind a group hash.
        Cache::setConfig(self::CONFIG, [
            'className' => ApcuEngine::class,
            'prefix' => 'tcc_test_',
            'groups' => ['security', 'member_security'],
        ]);

        $this->assertOnlyTargetTenantCleared();
    }

    public function testUnreachableCacheIsReportedAsFailed(): void
    {
        if (!extension_loaded('redis')) {
            $this->markTestSkipped('The redis extension is required.');
        }
        Cache::setConfig(self::CONFIG, [
            'className' => RedisEngine::class,
            'server' => '127.0.0.1',
            'port' => 1,
            'timeout' => 1,
            'prefix' => 'tcc_test_',
        ]);

        $report = TenantCacheClearer::clearWithReport($this->tenant('1', 'training'));

        $this->assertContains(self::CONFIG, $report['failed']);
        Cache::drop(self::CONFIG);
    }

    public function testRedisClearsOnlyTheTargetTenantsKeys(): void
    {
        $host = (string)getenv('KMP_TEST_REDIS_HOST');
        if ($host === '' || !extension_loaded('redis')) {
            $this->markTestSkipped('Set KMP_TEST_REDIS_HOST to run against a disposable Redis.');
        }
        Cache::setConfig(self::CONFIG, [
            'className' => RedisEngine::class,
            'server' => $host,
            'port' => (int)(getenv('KMP_TEST_REDIS_PORT') ?: 6379),
            'prefix' => 'tcc_test_',
            'groups' => ['security'],
        ]);

        $this->assertOnlyTargetTenantCleared();
    }

    /**
     * Write keys for the target, a tenant with an overlapping id, and an unscoped
     * session-like key; clear the target; check only its keys are gone.
     *
     * @return void
     */
    private function assertOnlyTargetTenantCleared(): void
    {
        $target = $this->tenant('1', 'training');
        $neighbour = $this->tenant('10', 'training');
        $production = $this->tenant('2', 'ansteorra');
        foreach ([$target, $neighbour, $production] as $tenant) {
            TenantContext::with($tenant, function () use ($tenant): void {
                Cache::write(TenantAwareCache::tenantScopedKey('app_setting_KMP.ShortSiteTitle'), $tenant->slug, self::CONFIG);
                Cache::write(TenantAwareCache::tenantScopedKey('permissions_7'), [1, 2], self::CONFIG);
            });
        }
        Cache::write('session_abc123', 'signed-in production user', self::CONFIG);

        $deleted = TenantCacheClearer::clear($target);

        $this->assertGreaterThanOrEqual(2, $deleted);
        $this->assertNull(Cache::read(TenantAwareCache::tenantKeyPrefix($target) . 'app_setting_KMP.ShortSiteTitle', self::CONFIG));
        $this->assertNull(Cache::read(TenantAwareCache::tenantKeyPrefix($target) . 'permissions_7', self::CONFIG));
        foreach ([$neighbour, $production] as $tenant) {
            $this->assertSame(
                $tenant->slug,
                Cache::read(TenantAwareCache::tenantKeyPrefix($tenant) . 'app_setting_KMP.ShortSiteTitle', self::CONFIG),
            );
            $this->assertSame([1, 2], Cache::read(TenantAwareCache::tenantKeyPrefix($tenant) . 'permissions_7', self::CONFIG));
        }
        $this->assertSame('signed-in production user', Cache::read('session_abc123', self::CONFIG));
    }

    private function tenant(string $id, string $slug): TenantMetadata
    {
        return new TenantMetadata($id, $slug, ucfirst($slug), 'active', 'db', 'kmp_tenant_' . $slug, 'role_' . $slug);
    }
}
