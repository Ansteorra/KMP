<?php
declare(strict_types=1);

namespace App\Services\Cache;

use APCUIterator;
use App\KMP\TenantMetadata;
use Cake\Cache\Cache;
use Cake\Cache\CacheEngine;
use Cake\Cache\Engine\ApcuEngine;
use Cake\Cache\Engine\ArrayEngine;
use Cake\Cache\Engine\NullEngine;
use Cake\Cache\Engine\RedisEngine;
use Cake\Log\Log;
use Closure;
use RuntimeException;
use Throwable;

/**
 * Deletes one tenant's scoped cache keys without touching other tenants.
 *
 * Shared Redis holds every tenant's cache and all sessions, so a plain
 * Cache::clear() would affect production. Only keys under the tenant's
 * TenantAwareCache prefix are removed. APCu is per container, so only this
 * process's copy is cleared; web containers keep theirs until it expires.
 */
final class TenantCacheClearer
{
    /**
     * Cache configs that hold no tenant data or must survive a restore.
     */
    private const SKIPPED = ['restore_status', '_cake_core_', '_cake_routes_'];

    /**
     * Delete the tenant's scoped keys from every configured cache.
     *
     * @param \App\KMP\TenantMetadata $tenant Tenant whose keys are removed
     * @return int Number of keys deleted
     */
    public static function clear(TenantMetadata $tenant): int
    {
        return self::clearWithReport($tenant)['deleted'];
    }

    /**
     * Delete the tenant's scoped keys and report which cache configs could not be cleared.
     *
     * A config that fails part-way may keep stale entries, so callers should surface `failed`.
     *
     * @param \App\KMP\TenantMetadata $tenant Tenant whose keys are removed
     * @return array{deleted: int, failed: list<string>}
     */
    public static function clearWithReport(TenantMetadata $tenant): array
    {
        $deleted = 0;
        $failed = [];
        foreach (Cache::configured() as $config) {
            if (in_array($config, self::SKIPPED, true)) {
                continue;
            }
            try {
                $deleted += self::clearConfig($config, $tenant);
            } catch (Throwable $e) {
                $failed[] = $config;
                Log::warning(sprintf('Could not clear tenant cache keys in "%s": %s', $config, $e->getMessage()));
            }
        }

        return ['deleted' => $deleted, 'failed' => $failed];
    }

    /**
     * Delete the tenant's scoped keys from one cache config.
     *
     * @param string $config Cache config name
     * @param \App\KMP\TenantMetadata $tenant Tenant whose keys are removed
     * @return int Number of keys deleted
     */
    private static function clearConfig(string $config, TenantMetadata $tenant): int
    {
        $engine = Cache::pool($config);
        if ($engine instanceof NullEngine) {
            $className = (string)(Cache::getConfig($config)['className'] ?? '');
            if (!in_array($className, ['Null', 'null', NullEngine::class], true)) {
                // CakePHP swaps in a NullEngine when the real cache cannot connect; its keys are still stored.
                throw new RuntimeException('cache engine unavailable');
            }

            return 0;
        }
        // Build the prefix with the engine's own key function so grouped configs include their group hash.
        $prefix = Closure::bind(
            fn(string $key): string => $this->_key($key),
            $engine,
            CacheEngine::class,
        )(TenantAwareCache::tenantKeyPrefix($tenant));

        if ($engine instanceof RedisEngine) {
            $pattern = addcslashes($prefix, '*?[]^\\') . '*';
            // Same SCAN and UNLINK that RedisEngine::clear() uses, limited to this tenant's prefix.
            $unlink = Closure::bind(function (string $pattern): int {
                $count = 0;
                foreach ($this->scanKeys($pattern) as $key) {
                    $count += (int)$this->_Redis->unlink($key);
                }

                return $count;
            }, $engine, RedisEngine::class);

            return $unlink($pattern);
        }
        if ($engine instanceof ApcuEngine) {
            $keys = new APCUIterator('/^' . preg_quote($prefix, '/') . '/', APC_ITER_KEY);
            $count = $keys->getTotalCount();
            apcu_delete($keys);

            return $count;
        }
        if ($engine instanceof ArrayEngine) {
            // Process-local, so clearing it cannot reach another tenant's process.
            $engine->clear();

            return 0;
        }
        Log::warning(sprintf(
            'Tenant cache keys in "%s" (%s) were left to expire: only Redis, APCu and array caches '
            . 'can be cleared per tenant.',
            $config,
            $engine::class,
        ));

        return 0;
    }
}
