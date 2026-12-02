<?php

declare(strict_types=1);

/**
 * KMP Application Configuration
 *
 * This file contains the core CakePHP framework configuration.
 * For detailed documentation on each section, see the docs/ folder:
 *
 * @see docs/2-configuration.md For application configuration overview
 * @see docs/8.1-environment-setup.md For environment variables
 * @see docs/7.1-security-best-practices.md For security configuration
 * @see docs/6.4-caching-strategy.md For caching strategy
 * @see docs/8-deployment.md For deployment configuration
 *
 * Environment-specific overrides should be in app_local.php or .env
 */

use App\Services\Security\SessionCookieConfig;
use App\KMP\Telemetry\SqlRedactor;
use App\Log\Engine\ApplicationInsightsLog;
use App\Log\Formatter\QueryLogFormatter;
use Cake\Cache\Engine\ApcuEngine;
use Cake\Cache\Engine\ArrayEngine;
use Cake\Cache\Engine\FileEngine;
use Cake\Cache\Engine\RedisEngine;
use Cake\Database\Connection;
use Cake\Database\Driver\Postgres;
use Cake\Http\Session\CacheSession;
use Cake\Log\Engine\FileLog;
use Cake\Mailer\Mailer;
use Cake\Mailer\Transport\MailTransport;

// Determine cache engine and Redis config from environment
$runtimeEnvironment = strtolower((string)env('KMP_ENV', env('APP_ENV', '')));
$localHttpEnvironment = in_array(
    $runtimeEnvironment,
    ['dev', 'development', 'local', 'test'],
    true,
);
$defaultCacheEngine = $localHttpEnvironment ? 'apcu' : 'redis';
$requestedCacheEngine = strtolower((string)env('CACHE_ENGINE', $defaultCacheEngine));
$redisFallbackWarnings = [];
$localFallbackCacheEngine = extension_loaded('apcu') ? ApcuEngine::class : FileEngine::class;
$localFallbackCacheEngineName = $localFallbackCacheEngine === ApcuEngine::class ? 'APCu' : 'file cache';
$cacheEngine = $requestedCacheEngine === 'redis' ? RedisEngine::class : ApcuEngine::class;
$cliArgs = array_map('strtolower', $_SERVER['argv'] ?? []);
$isSetupCommand = PHP_SAPI === 'cli' && (in_array('migrations', $cliArgs, true) || in_array('update_database', $cliArgs, true));
if ($cacheEngine === RedisEngine::class && $isSetupCommand) {
    $cacheEngine = ArrayEngine::class;
}
$redisExtensionLoaded = extension_loaded('redis');
if ($cacheEngine === RedisEngine::class && !$redisExtensionLoaded) {
    $redisFallbackWarnings[] = sprintf(
        'CACHE_ENGINE=redis was requested but the redis PHP extension is not loaded; falling back to %s.',
        $localFallbackCacheEngineName,
    );
    $cacheEngine = $localFallbackCacheEngine;
}
$redisConfig = [];
if ($cacheEngine === RedisEngine::class) {
    $redisUrl = trim((string)env('REDIS_URL', ''));
    if ($redisUrl === '') {
        $redisFallbackWarnings[] = sprintf(
            'CACHE_ENGINE=redis was requested but REDIS_URL is empty; falling back to %s.',
            $localFallbackCacheEngineName,
        );
        $cacheEngine = $localFallbackCacheEngine;
    } else {
        $parsed = parse_url($redisUrl) ?: [];
        $redisConfig = [
            'server'   => $parsed['host'] ?? 'redis',
            'port'     => $parsed['port'] ?? 6379,
            'password' => ($parsed['pass'] ?? '') !== ''
                ? rawurldecode($parsed['pass'])
                : env('REDIS_PASSWORD', null),
            'database' => (int)(ltrim($parsed['path'] ?? '/0', '/') ?: '0'),
            'timeout'  => 0,
            'persistent' => filter_var(
                (string)env('REDIS_PERSISTENT', false),
                FILTER_VALIDATE_BOOLEAN,
            ),
            'tls' => ($parsed['scheme'] ?? '') === 'rediss',
        ];
    }
}
if ($cacheEngine === ApcuEngine::class && !extension_loaded('apcu')) {
    error_log('[KMP config] CACHE_ENGINE=apcu was requested but the apcu PHP extension is not loaded; falling back to file cache.');
    $cacheEngine = FileEngine::class;
}
foreach ($redisFallbackWarnings as $redisFallbackWarning) {
    error_log('[KMP config] ' . $redisFallbackWarning);
}
$databaseDriverName = strtolower((string)env('KMP_DB_DRIVER', 'postgres'));
$databaseDriver = match ($databaseDriverName) {
    'postgres', 'pgsql' => Postgres::class,
    default => throw new RuntimeException(
        sprintf(
            'Unsupported KMP_DB_DRIVER value "%s"; KMP supports PostgreSQL only (postgres or pgsql).',
            $databaseDriverName,
        ),
    ),
};
$defaultDatabaseName = env("DB_DATABASE", env("POSTGRES_DB", "kmp"));
$platformDatabaseName = env("PLATFORM_DB_DATABASE", $defaultDatabaseName . "_platform");
$platformAdminAllowedStatuses = array_values(array_filter(array_map(
    static fn(string $value): string => trim($value),
    explode(',', (string)env('KMP_PLATFORM_ADMIN_ALLOWED_STATUSES', 'active')),
)));
$platformAdminHosts = array_values(array_filter(array_map(
    static fn(string $value): string => strtolower(rtrim(trim($value), '.')),
    explode(',', (string)env('KMP_PLATFORM_ADMIN_HOSTS', '')),
)));
$detailedPlatformAdminLoginErrorsDefault = in_array(
    strtolower((string)env('KMP_ENV', env('APP_ENV', ''))),
    ['dev', 'development', 'local', 'test', 'staging'],
    true,
);
$restoreStatusPath = env('RESTORE_STATUS_CACHE_PATH', TMP . 'restore_status' . DS);
if (!is_dir($restoreStatusPath)) {
    @mkdir($restoreStatusPath, 0770, true);
}
@chmod($restoreStatusPath, 0770);
$tenantHostMapCachePath = env('TENANT_HOST_MAP_CACHE_PATH', CACHE . 'tenant_host_map' . DS);
if (!is_dir($tenantHostMapCachePath)) {
    @mkdir($tenantHostMapCachePath, 0770, true);
}
@chmod($tenantHostMapCachePath, 0770);
$tenantHostMapCacheConfig = $cacheEngine === RedisEngine::class
    ? $redisConfig + [
        "className" => RedisEngine::class,
        "duration" => "+30 seconds",
    ]
    : [
        "className" => FileEngine::class,
        "duration" => "+30 seconds",
        "path" => $tenantHostMapCachePath,
    ];
$restoreStatusCacheConfig = $cacheEngine === RedisEngine::class
    ? $redisConfig + [
        "className" => RedisEngine::class,
        "duration" => "+2 days",
        "prefix" => "kmp_restore_",
    ]
    : [
        "className" => FileEngine::class,
        "duration" => "+2 days",
        "prefix" => "kmp_restore_",
        "path" => $restoreStatusPath,
        "mask" => 0666,
        "dirMask" => 0770,
    ];
$sessionDefaults = strtolower((string)env(
    'KMP_SESSION_DEFAULTS',
    $cacheEngine === RedisEngine::class ? 'cache' : 'php',
));
$sessionHandler = $sessionDefaults === 'cache'
    ? [
        "engine" => CacheSession::class,
        "config" => env('KMP_SESSION_CACHE_CONFIG', 'default'),
    ]
    : null;
$dbQueryLogEnabled = filter_var(env('PERF_DB_QUERY_LOG_ENABLED', false), FILTER_VALIDATE_BOOLEAN);

$appInsightsConnectionString = trim((string)env('APPINSIGHTS_CONNECTION_STRING', ''));
$appInsightsTransport = strtolower(trim((string)env('APPINSIGHTS_TRANSPORT', 'direct')));
$appInsightsOtlpEndpoint = $appInsightsTransport === 'otlp'
    ? trim((string)env('OTEL_EXPORTER_OTLP_ENDPOINT', ''))
    : '';
$appInsightsDestinationConfigured = $appInsightsTransport === 'otlp'
    ? $appInsightsOtlpEndpoint !== ''
    : $appInsightsConnectionString !== '';
$appInsightsLogEnabled = $appInsightsDestinationConfigured &&
    filter_var((string)env('APPINSIGHTS_LOG_ENABLED', false), FILTER_VALIDATE_BOOLEAN);
$appInsightsErrorLogEnabled = $appInsightsLogEnabled &&
    filter_var((string)env('APPINSIGHTS_ERROR_LOG_ENABLED', true), FILTER_VALIDATE_BOOLEAN);
$appInsightsQueryLogEnabled = $appInsightsLogEnabled &&
    filter_var((string)env('APPINSIGHTS_QUERY_LOG_ENABLED', false), FILTER_VALIDATE_BOOLEAN);
$appInsightsLogConfig = [
    'className' => ApplicationInsightsLog::class,
    'connectionString' => $appInsightsConnectionString,
    'cloudRole' => env('APPINSIGHTS_CLOUD_ROLE', 'kmp'),
    'cloudRoleInstance' => env('APPINSIGHTS_CLOUD_ROLE_INSTANCE', gethostname() ?: ''),
    'timeout' => (float)env('APPINSIGHTS_LOG_TIMEOUT', 2.0),
    'batchSize' => (int)env(
        'APPINSIGHTS_LOG_BATCH_SIZE',
        $appInsightsTransport === 'otlp' ? 512 : 25,
    ),
    'otlpEndpoint' => $appInsightsOtlpEndpoint,
    'otlpTimeout' => (float)env('APPINSIGHTS_OTLP_TIMEOUT', 0.05),
];

return [
    // Web-only local connection pooling; CLI/admin/queue jobs retain direct connections.
    'DatabasePool' => [
        'enabled' => filter_var(env('KMP_DB_POOL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'directory' => '/run/kmp-db-pool',
        'databaseSlots' => (int)env('KMP_DB_POOL_DATABASE_SLOTS', 6),
        'connectionsPerDatabase' => (int)env('KMP_DB_POOL_SIZE', 2),
    ],
    // The public offline shell must never contain request-specific debug markup.
    'DebugKit' => ['ignorePathsPattern' => '#^/offline(?:/|$)#'],
    /** @var bool Enable debug mode - set via DEBUG environment variable */
    "debug" => filter_var(env("DEBUG", false), FILTER_VALIDATE_BOOLEAN),

    /** Preserve the per-plugin migration tables used by tenant and backup workflows. */
    'Migrations' => [
        'legacyTables' => true,
    ],

    /** @var array Platform metadata health/degraded-mode settings */
    "Platform" => [
        "health" => [
            "retryAttempts" => (int)env("PLATFORM_HEALTH_RETRY_ATTEMPTS", 0),
            "retryDelayMs" => (int)env("PLATFORM_HEALTH_RETRY_DELAY_MS", 0),
        ],
        "telemetry" => [
            "enabled" => filter_var(env("PLATFORM_TENANT_TELEMETRY_ENABLED", true), FILTER_VALIDATE_BOOLEAN),
            "slowRequestMs" => (int)env("PLATFORM_TENANT_SLOW_REQUEST_MS", 1000),
        ],
        "runtime" => [
            "cache" => [
                "requestedEngine" => $requestedCacheEngine,
                "effectiveEngine" => $cacheEngine,
            ],
            "session" => [
                "defaults" => $sessionDefaults,
            ],
        ],
        "adminMfa" => [
            "window" => (int)env("PLATFORM_ADMIN_TOTP_WINDOW", 1),
            "period" => (int)env("PLATFORM_ADMIN_TOTP_PERIOD", 30),
            "digits" => (int)env("PLATFORM_ADMIN_TOTP_DIGITS", 6),
            "algorithm" => env("PLATFORM_ADMIN_TOTP_ALGORITHM", "sha1"),
        ],
        "adminPortal" => [
            "enabled" => filter_var(env("KMP_PLATFORM_ADMIN_PORTAL_ENABLED", false), FILTER_VALIDATE_BOOLEAN),
            "hosts" => $platformAdminHosts,
            "allowedStatuses" => $platformAdminAllowedStatuses === []
                ? ['active']
                : $platformAdminAllowedStatuses,
            "detailedLoginErrors" => filter_var(
                env("KMP_PLATFORM_ADMIN_DETAILED_LOGIN_ERRORS", $detailedPlatformAdminLoginErrorsDefault),
                FILTER_VALIDATE_BOOLEAN,
            ),
            "dataConsole" => [
                "enabled" => filter_var(env("KMP_PLATFORM_DATA_CONSOLE_ENABLED", false), FILTER_VALIDATE_BOOLEAN),
            ],
        ],
    ],

    /** @see docs/2-configuration.md#application-settings */
    "App" => [
        /** @var string Application namespace for autoloading */
        "namespace" => "App",

        /** @var string Display title for the application */
        "title" => "AMS",

        /** @var string Application logo/badge filename in webroot/img/ */
        "appGraphic" => "badge.png",

        /** @var string Character encoding for HTML and database */
        "encoding" => env("APP_ENCODING", "UTF-8"),

        /** @var string Default locale for internationalization */
        "defaultLocale" => env("APP_DEFAULT_LOCALE", "en_US"),

        /** @var string Default timezone for date/time operations */
        "defaultTimezone" => env("APP_DEFAULT_TIMEZONE", "UTC"),

        /** @var string|false Base subdirectory if app is not in document root */
        "base" => env("BASE_SUB", false),

        /** @var string Source code directory name */
        "dir" => "src",

        /** @var string Public web files directory */
        "webroot" => "webroot",

        /** @var string Absolute path to webroot directory */
        "wwwRoot" => WWW_ROOT,

        /** @var string|null Base URL for non-mod_rewrite configurations */
        //'baseUrl' => env('SCRIPT_NAME'),

        /** @var string|false Full base URL for absolute links (auto-detected if false) */
        "fullBaseUrl" => env("APP_FULL_BASE_URL", false),

        /** @var string Web path to images directory */
        "imageBaseUrl" => "img/",

        /** @var string Web path to CSS directory */
        "cssBaseUrl" => "css/",

        /** @var string Web path to JavaScript directory */
        "jsBaseUrl" => "js/",

        /** @var array<string, array<string>> File system paths configuration */
        "paths" => [
            /** @var array<string> Plugin directories */
            "plugins" => [ROOT . DS . "plugins" . DS],

            /** @var array<string> Template directories */
            "templates" => [ROOT . DS . "templates" . DS],

            /** @var array<string> Locale files for translations */
            "locales" => [RESOURCES . "locales" . DS],
        ],

        /** @var string Application version loaded from version.txt */
        "version" => @file_get_contents(CONFIG . "version.txt") ?: 'unknown',

        /** @var string Container image tag (set at build time or via env) */
        "imageTag" => env("IMAGE_TAG", trim((string)@file_get_contents(CONFIG . "version.txt")) ?: 'unknown'),

        /** @var string Release channel: release, beta, dev, nightly */
        "releaseChannel" => env("RELEASE_CHANNEL", trim((string)@file_get_contents(CONFIG . "channel.txt")) ?: 'release'),

        /** @var string Container registry base (no tag) */
        "containerRegistry" => env("CONTAINER_REGISTRY", "ghcr.io/jhandel/kmp"),

        /** @var string Deployment provider: docker, railway, azure, aws, fly, vpc, shared */
        "deploymentProvider" => env("DEPLOYMENT_PROVIDER", env("KMP_DEPLOY_PROVIDER", "docker")),
    ],

    /** @see docs/7.1-security-best-practices.md#encryption-and-cryptographic-salt */
    "Security" => [
        /** @var string Cryptographic salt - must be 32+ characters, keep secret */
        "salt" => env("SECURITY_SALT"),
    ],

    /** @see docs/10.4-asset-management.md */
    "Asset" => [
        /** @var bool|string Asset timestamping for cache busting */
        //'timestamp' => true,

        /** @var string Browser cache duration for assets */
        // 'cacheTime' => '+1 year'
    ],

    /** @see docs/6.4-caching-strategy.md */
    "Cache" => [
        /** @var array Default cache configuration for general application data */
        "default" => $redisConfig + [
            "className" => $cacheEngine,
            'duration' => '+1 hours',
        ],

        /**
         * Platform tenant host map cache.
         * Shared across all tenants/users and explicitly cleared when platform tenant registry changes.
         */
        "tenant_host_map" => $tenantHostMapCacheConfig,

        /** 
         * Member Permissions Cache
         * Stores individual member permission data for fast authorization checks.
         * Short TTL ensures permission changes are reflected quickly.
         */
        "member_permissions" => $redisConfig + [
            "className" => $cacheEngine,
            "duration" => "+30 minutes",
            'groups' => ['security', 'member_security']
        ],

        /**
         * Permissions Structure Cache
         * Stores the role/permission hierarchy and relationships.
         * Long TTL as this structure changes infrequently.
         */
        "permissions_structure" => $redisConfig + [
            "className" => $cacheEngine,
            "duration" => "+999 days",
            'groups' => ['security']
        ],

        /**
         * Branch Structure Cache
         * Stores organizational hierarchy and branch relationships.
         * Long TTL as organizational structure is relatively stable.
         */
        "branch_structure" => $redisConfig + [
            "className" => $cacheEngine,
            "duration" => "+999 days",
            'groups' => ['security']
        ],

        /**
         * Grid Filter Options Cache
         * Stores relatively static dropdown option lists used by dataverse grids.
         * Short TTL keeps admin edits visible without re-querying on every frame refresh.
         */
        "grid_filter_options" => $redisConfig + [
            "className" => $cacheEngine,
            "duration" => "+10 minutes",
        ],

        /**
         * Restore Status Cache
         * Uses Redis when available so restore lock/progress state is shared across replicas.
         */
        "restore_status" => $restoreStatusCacheConfig,

        /**
         * CakePHP Translation Cache
         * Stores compiled translation files for internationalization.
         * Framework-managed cache for i18n performance optimization.
         * Duration reduced to +2 minutes when debug = true.
         */
        "_cake_translations_" => $redisConfig + [
            "className" => $cacheEngine,
            "duration" => "+1 years",
            "url" => env("CACHE_CAKECORE_URL", null),
        ],

        /**
         * CakePHP Model Metadata Cache
         * Stores database schema descriptions and table listings.
         * Framework-managed cache for ORM performance optimization.
         * Duration reduced to +2 minutes when debug = true.
         */
        "_cake_model_" => $redisConfig + [
            "className" => $cacheEngine,
            "duration" => "+1 years",
            "url" => env("CACHE_CAKEMODEL_URL", null),
            "prefix" => "kmp_model_",
        ],
    ],

    /** @see docs/7.1-security-best-practices.md */
    "Error" => [
        /** @var string Custom renderer that returns JSON for /api/ routes */
        "exceptionRenderer" => \App\Error\ApiExceptionRenderer::class,

        /** @var int PHP error reporting level */
        "errorLevel" => E_ALL & ~E_USER_DEPRECATED,

        /** @var array<string> Exception classes to skip for logging */
        "skipLog" => [\Cake\Http\Exception\MissingControllerException::class],

        /** @var bool Whether to log exceptions */
        "log" => true,

        /** @var bool Whether to include backtraces in logs */
        "trace" => true,

        /** @var array<string> File paths where deprecations should be ignored */
        "ignoredDeprecationPaths" => ['vendor/cakephp/cakephp/src/Event/EventManager.php'],
    ],

    /** @see docs/7.1-security-best-practices.md */
    "Debugger" => [
        /** @var string IDE for deep-linking from debug output */
        "editor" => "phpstorm",
    ],

    /** @see docs/8.1-environment-setup.md#email-configuration */
    "EmailTransport" => [
        /** @var array Default email transport configuration */
        "default" => [
            "className" => "Smtp",

            /** @var string SMTP server hostname */
            "host" => "localhost",

            /** @var int SMTP server port */
            "port" => 25,

            /** @var int Connection timeout in seconds */
            "timeout" => 30,

            /** @var string|null SMTP username (set via environment) */
            //'username' => null,

            /** @var string|null SMTP password (set via environment) */
            //'password' => null,

            /** @var string|null SMTP client identifier */
            "client" => null,

            /** @var bool Enable TLS encryption */
            "tls" => false,

            /** @var string|null Complete transport URL from environment */
            "url" => env("EMAIL_TRANSPORT_DEFAULT_URL", null),
        ],
    ],

    /**
     * Capture mailbox (for example Mailpit) for tenants in email mode "capture"
     * and every training tenant. Without a host, their mail is discarded.
     *
     * @see docs/8.1-environment-setup.md#email-configuration
     */
    'MailCapture' => [
        'host' => env('KMP_MAIL_CAPTURE_SMTP_HOST', ''),
        'port' => (int)env('KMP_MAIL_CAPTURE_SMTP_PORT', 1025),
        'username' => env('KMP_MAIL_CAPTURE_SMTP_USERNAME', ''),
        'tls' => filter_var(env('KMP_MAIL_CAPTURE_SMTP_TLS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /** @see docs/8.1-environment-setup.md#email-configuration */
    "Email" => [
        /** @var array Default email delivery profile */
        "default" => [
            /** @var string Transport configuration to use */
            "transport" => "default",

            /** @var string Default sender address */
            "from" => "you@localhost",

            /** @var string Character encoding (inherits from App.encoding if not set) */
            //'charset' => 'utf-8',

            /** @var string Header character encoding */
            //'headerCharset' => 'utf-8',
        ],
    ],

    "Queue" => [
        // Avoid the incompatible legacy Tools mailer fallback in Queue.Email.
        "mailerClass" => Mailer::class,
    ],

    /** @see docs/2-configuration.md#database-configuration and docs/8.1-environment-setup.md#database-configuration */
    "Datasources" => [
        /**
         * Default Database Connection
         * 
         * Primary database connection for KMP application data.
         * Settings here provide safe defaults that work in most environments.
         * Production deployments should override in app_local.php.
         */
        "default" => [
            /** @var string Connection class for database abstraction */
            "className" => Connection::class,

            /** @var string Database driver selected by KMP_DB_DRIVER */
            "driver" => $databaseDriver,

            /** @var string Database hostname */
            "host" => env("DB_HOST", env("PGHOST", "localhost")),

            /** @var int Database port */
            "port" => env("DB_PORT", env("POSTGRES_PORT", 5432)),

            /** @var string Database username */
            "username" => env("DB_USERNAME", env("POSTGRES_USER", "postgres")),

            /** @var string Database password */
            "password" => env("DB_PASSWORD", env("POSTGRES_PASSWORD", "")),

            /** @var string Database name */
            "database" => env("DB_DATABASE", env("POSTGRES_DB", "kmp")),

            /** @var string|null Complete database DSN URL */
            "url" => env("DATABASE_URL", null),

            /** @var bool Use persistent connections (false for better resource management) */
            "persistent" => false,

            /** @var string Database timezone (UTC for consistency) */
            "timezone" => "UTC",

            /** @var string Character encoding */
            //'encoding' => 'utf8',

            /** @var array PDO connection flags */
            "flags" => [PDO::ATTR_EMULATE_PREPARES => true],

            /** @var bool Cache database metadata for performance */
            "cacheMetadata" => true,

            /** @var bool Log database queries for performance debugging */
            "log" => $dbQueryLogEnabled,

            /** @var bool Quote identifiers for reserved words/special characters */
            "quoteIdentifiers" => false,

            /** @var array Database initialization commands */
        ],

        /**
         * Test Database Connection
         * 
         * Separate database connection for automated testing.
         * Provides isolation between test and development data.
         * Configuration mirrors default connection for consistency.
         */
        "test" => [
            /** @var string Connection class for database abstraction */
            "className" => Connection::class,

            /** @var string Database driver selected by KMP_DB_DRIVER */
            "driver" => $databaseDriver,

            /** @var string Test database hostname */
            "host" => env("DB_HOST", env("PGHOST", "localhost")),

            /** @var int Test database port */
            "port" => env("DB_PORT", env("POSTGRES_PORT", 5432)),

            /** @var string Test database username */
            "username" => env("DB_USERNAME", env("POSTGRES_USER", "postgres")),

            /** @var string Test database password */
            "password" => env("DB_PASSWORD", env("POSTGRES_PASSWORD", "")),

            /** @var string Test database name */
            "database" => env("DB_DATABASE", env("POSTGRES_DB", "kmp")) . "_test",

            /** @var string|null Complete test database DSN URL */
            "url" => env("DATABASE_TEST_URL", env("DATABASE_URL", null)),

            /** @var bool Use persistent connections */
            "persistent" => false,

            /** @var string Database timezone */
            "timezone" => "UTC",

            /** @var string Character encoding */
            //'encoding' => 'utf8',

            /** @var array PDO connection flags */
            "flags" => [PDO::ATTR_EMULATE_PREPARES => true],

            /** @var bool Cache database metadata */
            "cacheMetadata" => true,

            /** @var bool Quote identifiers */
            "quoteIdentifiers" => false,

            /** @var bool Log database queries for performance debugging */
            "log" => $dbQueryLogEnabled,

            /** @var array Database initialization commands */
        ],

        /**
         * Platform metadata database connection.
         *
         * This connection is reserved for tenant registry, platform-admin
         * identity, secrets metadata, audit, and operational job state. Tenant
         * application data must remain on the default/tenant database track.
         */
        "platform" => [
            "className" => Connection::class,
            "driver" => $databaseDriver,
            "host" => env("PLATFORM_DB_HOST", env("DB_HOST", env("PGHOST", "localhost"))),
            "port" => env("PLATFORM_DB_PORT", env("DB_PORT", env("POSTGRES_PORT", 5432))),
            "username" => env("PLATFORM_DB_USERNAME", env("DB_USERNAME", env("POSTGRES_USER", "postgres"))),
            "password" => env("PLATFORM_DB_PASSWORD", env("DB_PASSWORD", env("POSTGRES_PASSWORD", ""))),
            "database" => $platformDatabaseName,
            "url" => env("PLATFORM_DATABASE_URL", null),
            "persistent" => false,
            "timezone" => "UTC",
            "flags" => [PDO::ATTR_EMULATE_PREPARES => true],
            "cacheMetadata" => true,
            "quoteIdentifiers" => false,
            "log" => $dbQueryLogEnabled,
        ],

        /**
         * Test platform metadata database connection.
         */
        "test_platform" => [
            "className" => Connection::class,
            "driver" => $databaseDriver,
            "host" => env("PLATFORM_DB_HOST", env("DB_HOST", env("PGHOST", "localhost"))),
            "port" => env("PLATFORM_DB_PORT", env("DB_PORT", env("POSTGRES_PORT", 5432))),
            "username" => env("PLATFORM_DB_USERNAME", env("DB_USERNAME", env("POSTGRES_USER", "postgres"))),
            "password" => env("PLATFORM_DB_PASSWORD", env("DB_PASSWORD", env("POSTGRES_PASSWORD", ""))),
            "database" => env("PLATFORM_DB_TEST_DATABASE", $platformDatabaseName . "_test"),
            "url" => env("PLATFORM_DATABASE_TEST_URL", null),
            "persistent" => false,
            "timezone" => "UTC",
            "flags" => [PDO::ATTR_EMULATE_PREPARES => true],
            "cacheMetadata" => true,
            "quoteIdentifiers" => false,
            "log" => $dbQueryLogEnabled,
        ],
    ],

    /** @see docs/8.1-environment-setup.md#logging-configuration */
    "Log" => [
        /**
         * Debug Log Channel
         * 
         * Captures development and informational messages.
         * Includes notices, info, and debug level messages.
         * Primary channel for development troubleshooting.
         */
        "debug" => [
            /** @var string Log engine class */
            "className" => \App\Log\Engine\PrivateFileLog::class,
            "mask" => 0600,
            "dirMask" => 0700,

            /** @var string Log file directory path */
            "path" => LOGS,

            /** @var string Log filename */
            "file" => "debug",

            /** @var string|null External log service URL */
            "url" => env("LOG_DEBUG_URL", null),

            /** @var array|null Log scopes for filtering */
            "scopes" => null,

            /** @var array Log levels to capture */
            "levels" => ["notice", "info", "debug"],
        ],

        /**
         * Error Log Channel
         * 
         * Captures production errors and critical issues.
         * Includes warnings, errors, critical, alert, and emergency levels.
         * Primary channel for production monitoring.
         */
        "error" => [
            /** @var string Log engine class */
            "className" => \App\Log\Engine\PrivateFileLog::class,
            "mask" => 0600,
            "dirMask" => 0700,

            /** @var string Log file directory path */
            "path" => LOGS,

            /** @var string Log filename */
            "file" => "error",

            /** @var string|null External log service URL */
            "url" => env("LOG_ERROR_URL", null),

            /** @var array|null Log scopes for filtering */
            "scopes" => null,

            /** @var array Log levels to capture */
            "levels" => ["warning", "error", "critical", "alert", "emergency"],
        ],

        /**
         * Database Query Log Channel
         * 
         * Captures SQL queries when database logging is enabled.
         * Useful for performance analysis and debugging.
         * Enable by setting 'log' => true in datasource configuration.
         */
        "queries" => [
            /** @var string Log engine class */
            "className" => \App\Log\Engine\PrivateFileLog::class,
            "mask" => 0600,
            "dirMask" => 0700,

            /** @var array Formatter that adds HTTP request correlation details */
            "formatter" => [
                "className" => QueryLogFormatter::class,
            ],

            /** @var string Log file directory path */
            "path" => LOGS,

            /** @var string Log filename */
            "file" => "queries",

            /** @var string|null External log service URL */
            "url" => env("LOG_QUERIES_URL", null),

            /** @var array Log scopes for database queries */
            "scopes" => ["cake.database.queries"],

            /** @var string Maximum query log file size before rotation */
            "size" => env("LOG_QUERIES_FILE_SIZE", "10MB"),

            /** @var int Number of rotated query log files to retain */
            "rotate" => (int)env("LOG_QUERIES_FILE_ROTATE", 5),
        ],

        /**
         * Request Performance Log Channel
         *
         * Captures slow request timing emitted by optional middleware instrumentation.
         * This channel is intended for performance risk monitoring in production-like environments.
         */
        "performance" => [
            /** @var string Log engine class */
            "className" => \App\Log\Engine\PrivateFileLog::class,
            "mask" => 0600,
            "dirMask" => 0700,

            /** @var string Log file directory path */
            "path" => LOGS,

            /** @var string Log filename */
            "file" => "performance",

            /** @var string|null External log service URL */
            "url" => env("LOG_PERFORMANCE_URL", null),

            /** @var array Log scopes for request performance instrumentation */
            "scopes" => ["app.performance"],

            /** @var array Log levels to capture */
            "levels" => ["info", "warning"],

            /** @var string Maximum performance log file size before rotation */
            "size" => env("LOG_PERFORMANCE_FILE_SIZE", "10MB"),

            /** @var int Number of rotated performance log files to retain */
            "rotate" => (int)env("LOG_PERFORMANCE_FILE_ROTATE", 5),
        ],

        ...($appInsightsErrorLogEnabled ? [
            "appInsightsErrors" => $appInsightsLogConfig + [
                /** @var string Application Insights telemetry channel label */
                "channel" => PHP_SAPI === 'cli' ? "cli-errors" : "errors",

                /** @var array|null Match the default error channel's unscoped errors */
                "scopes" => null,

                /** @var array Log levels to capture */
                "levels" => ["warning", "error", "critical", "alert", "emergency"],
            ],
        ] : []),

        ...($appInsightsQueryLogEnabled ? [
            "appInsightsQueries" => $appInsightsLogConfig + [
                /** @var string Application Insights telemetry channel label */
                "channel" => "queries",

                /** @var array Log scopes for database queries */
                "scopes" => ["cake.database.queries"],

                /** @var float Application Insights sampling percentage */
                "sampleRate" => (float)env('APPINSIGHTS_QUERY_SAMPLE_RATE', 10.0),

                /**
                 * Redact bound parameter values and PII patterns from SQL
                 * before export. PrivateFileLog also redacts all local query
                 * copies, including the shared debug channel.
                 *
                 * @var callable
                 */
                "messageSanitizer" => [SqlRedactor::class, 'redact'],
            ],
        ] : []),

        ...($appInsightsLogEnabled ? [
            "appInsightsPerformance" => $appInsightsLogConfig + [
                /** @var string Application Insights telemetry channel label */
                "channel" => "performance",

                /** @var array Log scopes for request performance instrumentation */
                "scopes" => ["app.performance"],

                /** @var array Log levels to capture */
                "levels" => ["info", "warning"],
            ],
        ] : []),
    ],

    /*
     * Session configuration.
     * @see docs/7.1-security-best-practices.md#session-security-configuration
     */
    /** @see docs/7.1-security-best-practices.md#session-security-configuration */
    "Session" => array_filter([
        /** @var string Session handler type */
        "defaults" => $sessionDefaults,

        /** @var array|null Cache-backed session handler configuration */
        "handler" => $sessionHandler,

        /** @var int Session timeout in minutes */
        "timeout" => 30,

        /** @var string Session cookie name */
        "cookie" => "PHPSESSID",

        /** @var array PHP session ini settings for security */
        "ini" => SessionCookieConfig::withDomainOverride([
            /** @var bool Require HTTPS for session cookies */
            "session.cookie_secure" => filter_var(
                env('KMP_SESSION_COOKIE_SECURE', $localHttpEnvironment ? 'false' : 'true'),
                FILTER_VALIDATE_BOOLEAN,
            ),

            /** @var bool Prevent JavaScript access to session cookies */
            "session.cookie_httponly" => true,

            /** @var string CSRF protection via SameSite policy */
            "session.cookie_samesite" => "Strict",

            /** @var bool Validate session IDs for security */
            "session.use_strict_mode" => true,
        ]),
    ], static fn(mixed $value): bool => $value !== null),

    'Backups' => [
        // Archives have independent configuration and container permissions.
        'storage' => [
            'adapter' => env('BACKUP_STORAGE_ADAPTER', 'local'),
            'azure' => [
                'authMode' => env('AZURE_STORAGE_AUTH_MODE', 'connectionString'),
                'accountName' => env('AZURE_STORAGE_ACCOUNT_NAME'),
                'managedIdentityClientId' => env('AZURE_CLIENT_ID'),
                'connectionString' => env('AZURE_BACKUP_STORAGE_CONNECTION_STRING'),
                'container' => env('AZURE_BACKUP_STORAGE_CONTAINER'),
            ],
            's3' => [
                'bucket' => env('AWS_BACKUP_S3_BUCKET'),
                'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
                'endpoint' => env('AWS_BACKUP_S3_ENDPOINT'),
            ],
        ],
    ],
    // Explicitly public artwork is served directly by the web server or object store/CDN.
    'PublicAssets' => [
        'adapter' => env('PUBLIC_ASSETS_ADAPTER', 'local'),
        'baseUrl' => env('PUBLIC_ASSETS_BASE_URL', ''),
        'azureContainer' => env('PUBLIC_ASSETS_AZURE_CONTAINER', 'public-assets'),
        'localPath' => WWW_ROOT . 'public-assets',
    ],
    /**
     * Document Management Configuration
     * @see docs/4.7-document-management-system.md#storage-configuration
     */
    'Documents' => [
        /**
         * Storage Configuration
         *
         * Select the storage adapter and configure adapter-specific settings.
         * Each adapter has its own configuration block with only the relevant options.
         */
        'storage' => [
            /**
             * Active Storage Adapter
             *
             * Options: 'local', 'azure', or 's3'
             * - local: Stores files in the local filesystem
             * - azure: Stores files in Azure Blob Storage
             * - s3: Stores files in an S3-compatible bucket (AWS S3, MinIO, etc)
             */
            'adapter' => 'local',

            /**
             * Local Filesystem Adapter Configuration
             *
             * Used when adapter is set to 'local'.
             */
            'local' => [
                /**
                 * Base path for storing uploaded documents
                 *
                 * Default: ROOT/images/uploaded
                 */
                'path' => ROOT . DS . 'images' . DS . 'uploaded',
            ],

            /**
             * Azure Blob Storage Adapter Configuration
             *
             * Used when adapter is set to 'azure'.
             */
            'azure' => [
                /**
                 * Azure Storage Authentication
                 *
                 * Prefer managedIdentity in Azure Container Apps. connectionString
                 * remains available for legacy/dev setups that cannot use Entra ID.
                 */
                'authMode' => env('AZURE_STORAGE_AUTH_MODE', 'connectionString'),
                'accountName' => env('AZURE_STORAGE_ACCOUNT_NAME'),
                'managedIdentityClientId' => env('AZURE_CLIENT_ID'),
                'connectionString' => env('AZURE_STORAGE_CONNECTION_STRING'),

                /**
                 * Azure Blob Container Name
                 *
                 * The name of the container where documents will be stored.
                 * Default: 'documents'
                 */
                'container' => 'documents',
                'containerPrefix' => env('AZURE_STORAGE_CONTAINER_PREFIX', 'documents'),

                /**
                 * Path Prefix (optional)
                 *
                 * Optional prefix to prepend to all file paths within the container.
                 * Useful for organizing files or supporting multiple environments in one container.
                 * Default: '' (no prefix)
                 */
                'prefix' => '',
            ],

            /**
             * S3 Adapter Configuration
             *
             * Used when adapter is set to 's3'.
             */
            's3' => [
                /**
                 * S3 Bucket Name
                 *
                 * Should be set via AWS_S3_BUCKET.
                 */
                'bucket' => env('AWS_S3_BUCKET'),

                /**
                 * AWS Region
                 *
                 * Should be set via AWS_DEFAULT_REGION.
                 */
                'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),

                /**
                 * Access Key ID (optional)
                 *
                 * Leave null to use instance/task role credentials.
                 */
                'key' => env('AWS_ACCESS_KEY_ID'),

                /**
                 * Secret Access Key (optional)
                 *
                 * Leave null to use instance/task role credentials.
                 */
                'secret' => env('AWS_SECRET_ACCESS_KEY'),

                /**
                 * Session token (optional)
                 */
                'sessionToken' => env('AWS_SESSION_TOKEN'),

                /**
                 * Optional object key prefix.
                 */
                'prefix' => env('AWS_S3_PREFIX', ''),

                /**
                 * Optional custom endpoint (for S3-compatible providers like MinIO).
                 */
                'endpoint' => env('AWS_S3_ENDPOINT'),

                /**
                 * Force path-style addressing (required by some S3-compatible providers).
                 */
                'usePathStyleEndpoint' => filter_var(
                    env('AWS_S3_USE_PATH_STYLE_ENDPOINT', false),
                    FILTER_VALIDATE_BOOLEAN,
                ),
            ],
        ],

        /**
         * Maximum File Size (bytes)
         *
         * Files larger than this limit will be rejected during upload to prevent
         * memory exhaustion. The entire file is loaded into memory for checksum
         * calculation and storage operations.
         *
         * Common values:
         * - 10 MB: 10 * 1024 * 1024
         * - 50 MB: 50 * 1024 * 1024 (default)
         * - 100 MB: 100 * 1024 * 1024
         *
         * Note: Also ensure PHP's upload_max_filesize and post_max_size are set
         * appropriately in php.ini to handle files of this size.
         */
        'maxFileSize' => 50 * 1024 * 1024, // 50 MB
    ],
];
