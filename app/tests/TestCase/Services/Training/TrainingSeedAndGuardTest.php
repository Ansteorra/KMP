<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\Training;

use App\KMP\TenantMetadata;
use App\Services\Training\TrainingConfigCatalog;
use App\Services\Training\TrainingRebuildOptions;
use App\Services\Training\TrainingSeed;
use App\Services\Training\TrainingTenantBuilder;
use App\Services\Training\TrainingTenantGuard;
use Cake\Datasource\ConnectionManager;
use Cake\TestSuite\TestCase;
use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Log\AbstractLogger;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Stringable;

class TrainingSeedAndGuardTest extends TestCase
{
    public function testCommittedSeedIsValidAndSmall(): void
    {
        $seed = TrainingSeed::load(TrainingTenantBuilder::DEFAULT_SEED_PATH);
        $members = $seed->members();
        $personas = array_count_values(array_column($members, 'persona'));

        $this->assertLessThanOrEqual(80, count($members));
        $this->assertSame(1, $personas['admin'] ?? 0);
        $this->assertSame(25, $personas['regular'] ?? 0);
        $this->assertNotEmpty($seed->pendingHires());
        $this->assertLessThanOrEqual(25, count($seed->events()['names']));
        $this->assertSame(100, $seed->recommendations()['count']);
        $this->assertSame('TRN', $seed->settings()['KMP.ShortSiteTitle'] ?? null);
        $this->assertSame('Training Management Portal', $seed->settings()['KMP.LongSiteTitle'] ?? null);
        $this->assertSame('no', $seed->settings()['Plugin.GitHubIssueSubmitter.Active'] ?? null);
        foreach ($members as $member) {
            $this->assertMatchesRegularExpression(
                '/@(ampdemo\.com|amp\.ansteorra\.org|example\.test)$/',
                $member['email_address'],
                'Training personas use fictional addresses only.',
            );
        }
    }

    public function testSeedRejectsDuplicateMembersAndUnknownHires(): void
    {
        $member = ['key' => 'a', 'sca_name' => 'A', 'email_address' => 'a@example.test'];
        try {
            TrainingSeed::fromJson((string)json_encode(['version' => 1, 'members' => [$member, $member]]));
            $this->fail('Duplicate members should be rejected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('duplicated', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        TrainingSeed::fromJson((string)json_encode([
            'version' => 1,
            'members' => [$member],
            'pending_hires' => [['member' => 'missing', 'office' => 'Local Seneschal']],
        ]));
    }

    public function testSeedSettingsReplaceCopiedValuesAndAddMissingOnes(): void
    {
        $seed = TrainingSeed::fromJson((string)json_encode([
            'version' => 1,
            'members' => [['key' => 'a', 'sca_name' => 'A', 'email_address' => 'a@example.test']],
            'settings' => ['KMP.ShortSiteTitle' => 'TRN', 'KMP.Training.Note' => 'Practice data'],
        ]));

        $rows = $seed->applySettings([
            ['id' => 4, 'name' => 'KMP.DefaultTimezone', 'value' => 'America/Chicago'],
            ['id' => 9, 'name' => 'KMP.ShortSiteTitle', 'value' => 'AMP'],
        ], '2026-01-05 08:00:00');

        $this->assertSame('America/Chicago', $rows[0]['value']);
        $this->assertSame('TRN', $rows[1]['value']);
        $this->assertSame(9, $rows[1]['id']);
        $this->assertSame(10, $rows[2]['id']);
        $this->assertSame('KMP.Training.Note', $rows[2]['name']);
        $this->assertSame('Practice data', $rows[2]['value']);
        $this->assertCount(3, $rows);
    }

    public function testSeedRejectsCredentialAndNonStringSettings(): void
    {
        $member = ['key' => 'a', 'sca_name' => 'A', 'email_address' => 'a@example.test'];
        $credentialValue = ['Some.Integration' => "---\nRepo: kmp\ntoken: abc\n"];
        foreach ([['Email.SmtpPassword' => 'x'], ['KMP.ShortSiteTitle' => 5], $credentialValue] as $settings) {
            // fail() throws a RuntimeException subclass, so it must stay outside the try.
            try {
                TrainingSeed::fromJson((string)json_encode([
                    'version' => 1,
                    'members' => [$member],
                    'settings' => $settings,
                ]));
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('setting', $e->getMessage());
                continue;
            }
            $this->fail('Invalid training seed settings should be rejected: ' . json_encode($settings));
        }
    }

    public function testSeedRejectsShapesTheRebuildWouldFailOnAfterReplacingData(): void
    {
        $member = ['key' => 'a', 'sca_name' => 'A', 'email_address' => 'a@example.test'];
        $cases = [
            'events.names as text' => ['events' => ['names' => 'Spring Coronation']],
            'recommendation reasons as text' => ['recommendations' => ['reasons' => 'Service']],
            'recommendation count above the limit' => ['recommendations' => ['count' => 501]],
            'recommendation count as text' => ['recommendations' => ['count' => '50']],
            'member branch as a list' => ['members' => [$member + ['branch' => ['Ansteorra']]]],
            'office without a name' => ['members' => [$member + ['offices' => [['branch' => 'Ansteorra']]]]],
            'role branch as a number' => ['members' => [$member + ['roles' => [['role' => 'Admin', 'branch' => 3]]]]],
            'pending hire office as a list' => [
                'pending_hires' => [['member' => 'a', 'office' => ['Local Seneschal']]],
            ],
            'shared membership number' => ['members' => [
                $member + ['membership_number' => '11111'],
                ['key' => 'b', 'sca_name' => 'B', 'email_address' => 'b@example.test', 'membership_number' => '11111'],
            ]],
        ];
        foreach ($cases as $case => $override) {
            try {
                TrainingSeed::fromJson((string)json_encode(array_merge(['version' => 1, 'members' => [$member]], $override)));
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
                continue;
            }
            $this->fail(sprintf('The seed should be rejected: %s.', $case));
        }

        $seed = TrainingSeed::fromJson((string)json_encode([
            'version' => 1,
            'members' => [$member],
            'recommendations' => ['count' => 0],
        ]));
        $this->assertSame(0, $seed->recommendations()['count'], 'Omitted sections keep their defaults.');
        $this->assertSame([], $seed->events()['names']);
    }

    public function testProductionNamesResolveSeedNamesThatProductionRenamed(): void
    {
        $seed = TrainingSeed::fromJson((string)json_encode([
            'version' => 1,
            'members' => [['key' => 'a', 'sca_name' => 'A', 'email_address' => 'a@example.test']],
            'production_names' => [
                'offices' => [
                    'Local Armored Marshal' => 'Local Armored Officer',
                    'Local Herald' => 'Local Herald Renamed',
                    'Local Rapier Marshal' => 'Missing Office',
                ],
                'branches' => ['Canton of Wyldewode' => 'Hamlet of Wyldewode'],
            ],
        ]));
        $key = TrainingTenantBuilder::normalizeName(...);
        $catalog = [
            'offices' => [
                $key('Local Armored Officer') => ['id' => 7, 'name' => 'Local Armored Officer'],
                $key('Local Herald') => ['id' => 8, 'name' => 'Local Herald'],
                $key('Local Herald Renamed') => ['id' => 9, 'name' => 'Local Herald Renamed'],
            ],
            'branches' => [$key('Hamlet of Wyldewode') => ['id' => 30, 'name' => 'Hamlet of Wyldewode']],
            'kingdom' => ['id' => 1],
        ];

        $resolved = $seed->applyProductionNames($catalog, $key);

        $this->assertSame(7, $resolved['offices'][$key('Local Armored Marshal')]['id']);
        $this->assertSame(30, $resolved['branches'][$key('  canton of   WYLDEWODE ')]['id']);
        $this->assertSame(8, $resolved['offices'][$key('Local Herald')]['id'], 'A name the database has is kept.');
        $this->assertArrayNotHasKey(
            $key('Local Rapier Marshal'),
            $resolved['offices'],
            'A mapping to a name production lacks still leaves the seed name missing, so the rebuild warns.',
        );
        $this->assertSame($catalog['kingdom'], $resolved['kingdom']);
        $this->assertSame(
            $catalog,
            TrainingSeed::fromJson((string)json_encode([
                'version' => 1,
                'members' => [['key' => 'a', 'sca_name' => 'A', 'email_address' => 'a@example.test']],
            ]))->applyProductionNames($catalog, $key),
            'A seed without production_names leaves the catalogue unchanged.',
        );
    }

    public function testProductionNamesOnlyResolveDirectMatchesInEitherOrder(): void
    {
        $key = TrainingTenantBuilder::normalizeName(...);
        $catalog = ['offices' => [$key('Current') => ['id' => 7]]];
        $aliases = ['Renamed' => 'Current', 'Old' => 'Renamed'];
        foreach ([$aliases, array_reverse($aliases, true)] as $map) {
            $seed = TrainingSeed::fromJson((string)json_encode([
                'version' => 1,
                'members' => [['key' => 'a', 'sca_name' => 'A', 'email_address' => 'a@example.test']],
                'production_names' => ['offices' => $map],
            ]));
            $resolved = $seed->applyProductionNames($catalog, $key);
            $this->assertSame(7, $resolved['offices'][$key('Renamed')]['id']);
            $this->assertArrayNotHasKey($key('Old'), $resolved['offices']);
        }
    }

    public function testSeedRejectsMalformedProductionNames(): void
    {
        $member = ['key' => 'a', 'sca_name' => 'A', 'email_address' => 'a@example.test'];
        $cases = [
            'a list' => ['Local Armored Officer'],
            'an unknown kind' => ['gathering_types' => ['Feast' => 'Banquet']],
            'a kind as a list' => ['offices' => ['Local Armored Officer']],
            'a production name as a list' => ['offices' => ['Local Armored Marshal' => ['Local Armored Officer']]],
            'an empty production name' => ['offices' => ['Local Armored Marshal' => ' ']],
        ];
        foreach ($cases as $case => $names) {
            try {
                TrainingSeed::fromJson((string)json_encode([
                    'version' => 1,
                    'members' => [$member],
                    'production_names' => $names,
                ]));
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('production_names', $e->getMessage(), $case);
                continue;
            }
            $this->fail(sprintf('production_names should be rejected: %s.', $case));
        }
    }

    public function testCommittedSeedMapsTheNamesProductionRenamed(): void
    {
        $seed = TrainingSeed::load(TrainingTenantBuilder::DEFAULT_SEED_PATH);
        $key = TrainingTenantBuilder::normalizeName(...);
        // Production's names, as of the 2026-12-10 production reset.
        $production = [
            'branches' => ['Hamlet of Wyldewode'],
            'offices' => [
                'Baronial Agenda Deputy',
                'Local Armored Officer',
                'Principality Coronet',
                'Principality Agenda Deputy',
            ],
        ];
        $catalog = [];
        foreach ($production as $kind => $names) {
            foreach ($names as $i => $name) {
                $catalog[$kind][$key($name)] = ['id' => $i + 1, 'name' => $name];
            }
        }
        $resolved = $seed->applyProductionNames($catalog, $key);

        foreach (
            [
                ['branches', 'Canton of Wyldewode'],
                ['offices', 'Baronial Court Agenda Deputy'],
                ['offices', 'Local Armored Marshal'],
                ['offices', 'Principality Consort'],
                ['offices', 'Principality Court Agenda Deputy'],
            ] as [$kind, $seedName]
        ) {
            $this->assertArrayHasKey($key($seedName), $resolved[$kind], $seedName . ' resolves in production.');
        }
    }

    public function testMemberDefaultsUseFictionalPhoneRange(): void
    {
        $seed = TrainingSeed::fromJson((string)json_encode([
            'version' => 1,
            'members' => [['key' => 'a', 'sca_name' => 'A', 'email_address' => 'a@example.test']],
        ]));

        $this->assertSame('555-0103', $seed->memberDefaults(3)['phone_number']);
        $this->assertSame('121 Practice Lane', $seed->memberDefaults(3)['street_address']);
    }

    public function testCatalogScrubsPeopleFilesAndSecrets(): void
    {
        $settings = TrainingConfigCatalog::scrub('app_settings', [
            ['name' => 'KMP.ShortSiteTitle', 'value' => 'AMP', 'created_by' => 9],
            ['name' => 'GoogleMaps.ApiKey', 'value' => 'secret'],
            ['name' => 'Email.SmtpPassword', 'value' => 'secret'],
        ], ['created_by' => true]);
        $this->assertSame([['name' => 'KMP.ShortSiteTitle', 'value' => 'AMP', 'created_by' => null]], $settings);

        $kept = TrainingConfigCatalog::scrub('app_settings', [
            ['name' => 'Activity.SecretaryEmail', 'value' => 'secretary@example.test'],
            ['name' => 'Awards.ViewConfig.Default', 'value' => "---\ntable:\n  filter: []\n", 'type' => 'yaml'],
            ['name' => 'KMP.GitHub', 'value' => "---\nOwner: Ansteorra\nToken: ghp_example\n", 'type' => 'yaml'],
            ['name' => 'Some.Integration', 'value' => "---\nRepo: kmp\ntoken: abc\n", 'type' => 'yaml'],
            ['name' => 'Backup.encryptionKey', 'value' => 'abc'],
            ['name' => 'Custom.Login', 'value' => 'hunter2', 'type' => 'password'],
            ['name' => 'Activities.api_access.gw_gate', 'value' => 'short'],
            ['name' => 'Other.Value', 'value' => 'giE36JsEazhckMdFCbYfE9pgdTNLE9hdp8T2ZMgw'],
            ['name' => 'Some.Service', 'value' => '{"endpoint": "https://example.test", "access_token": "abc"}'],
            ['name' => 'Mail.Relay', 'value' => "---\nhost: relay\nsmtp-password: abc\n", 'type' => 'yaml'],
            ['name' => 'Grid.Columns', 'value' => '{"sort_key": "name", "monkey": "business"}', 'type' => 'json'],
        ], []);
        $this->assertSame(
            ['Activity.SecretaryEmail', 'Awards.ViewConfig.Default', 'Grid.Columns'],
            array_column($kept, 'name'),
            'Credentials are dropped by name, type, or value.',
        );

        $activities = TrainingConfigCatalog::scrub(
            'gathering_activities',
            [['id' => 4, 'icon_document_id' => 12, 'modified_by' => 3]],
            ['icon_document_id' => true, 'modified_by' => false],
        );
        $this->assertNull($activities[0]['icon_document_id']);
        $this->assertSame(3, $activities[0]['modified_by'], 'Required columns are left intact.');

        $steps = TrainingConfigCatalog::scrub('awards_approval_process_steps', [
            ['id' => 1, 'approver_type' => 'member', 'approver_source_id' => 4821],
            ['id' => 2, 'approver_type' => 'role', 'approver_source_id' => 12],
        ], []);
        $this->assertSame(TrainingConfigCatalog::SYSTEM_MEMBER_ID, $steps[0]['approver_source_id']);
        $this->assertSame(12, $steps[1]['approver_source_id'], 'Role, permission and office targets are kept.');
        $items = TrainingConfigCatalog::scrub('awards_bestowal_todo_template_items', [
            ['id' => 1, 'assignee_type' => 'member', 'assignee_source_id' => 4821],
            ['id' => 2, 'assignee_type' => 'office', 'assignee_source_id' => 7],
        ], []);
        $this->assertSame(TrainingConfigCatalog::SYSTEM_MEMBER_ID, $items[0]['assignee_source_id']);
        $this->assertSame(7, $items[1]['assignee_source_id']);

        $this->assertTrue(TrainingConfigCatalog::isCopied('roles_permissions'));
        $this->assertTrue(TrainingConfigCatalog::isCopied('officers_phinxlog'));
        $this->assertFalse(TrainingConfigCatalog::isCopied('members'));
        $this->assertFalse(TrainingConfigCatalog::isCopied('awards_recommendations'));
    }

    public function testGuardOnlyReplacesTrainingOrNewTenants(): void
    {
        $prod = $this->tenant('prod', []);
        $training = $this->tenant('training', ['training' => ['enabled' => true]]);
        $fresh = $this->tenant('fresh', ['training' => ['provisioned' => true]]);

        TrainingTenantGuard::assertRebuildAllowed($prod, $training, 57);
        TrainingTenantGuard::assertRebuildAllowed($prod, $fresh, 0, true);
        TrainingTenantGuard::assertRebuildAllowed($prod, $fresh, 1, true);
        $this->assertTrue(TrainingTenantGuard::isTrainingTenant($training));
        $this->assertFalse(TrainingTenantGuard::isTrainingTenant($fresh));
        $this->assertTrue(TrainingTenantGuard::isProvisionedForTraining($fresh));

        $upperHost = new TenantMetadata('id-x', 'other', 'Other', 'active', 'DB', 'KMP_PROD', 'r', null, ['training' => ['enabled' => true]]);
        $archived = new TenantMetadata('id-a', 'old', 'Old', 'archived', 'db', 'kmp_old', 'r', null, ['training' => ['enabled' => true]]);
        foreach (
            [
                'real tenant' => [$prod, $this->tenant('kingdom', []), 2, true],
                'small tenant not created for training' => [$prod, $this->tenant('kingdom', []), 1, true],
                'empty tenant not created for training' => [$prod, $this->tenant('kingdom', []), 0, true],
                'new tenant without confirmation' => [$prod, $fresh, 0, false],
                'configured tenant without confirmation' => [$prod, $fresh, 1, false],
                'same tenant' => [$training, $training, 57, false],
                'same database' => [$prod, $this->tenant('prod', ['training' => ['enabled' => true]]), 0, false],
                'same database, different case' => [$prod, $upperHost, 0, false],
                'training source' => [$training, $this->tenant('training2', ['training' => ['enabled' => true]]), 0, false],
                'archived target' => [$prod, $archived, 0, false],
                'new tenant with gatherings or officers' => [$prod, $fresh, 1, true, 3],
            ] as $case => $arguments
        ) {
            try {
                TrainingTenantGuard::assertRebuildAllowed(...$arguments);
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
                continue;
            }
            $this->fail(sprintf('Rebuild should be refused: %s.', $case));
        }
    }

    public function testOnlyRequiredConfigurationTablesMustExistInTheSource(): void
    {
        $withoutSeeds = array_values(array_diff(TrainingConfigCatalog::TABLES, ['cake_seeds']));
        $this->assertSame([], TrainingConfigCatalog::missingTables($withoutSeeds));
        $this->assertSame([], TrainingConfigCatalog::missingTables(TrainingConfigCatalog::TABLES));
        $this->assertSame(
            ['roles'],
            TrainingConfigCatalog::missingTables(array_values(array_diff($withoutSeeds, ['roles']))),
        );
        $this->assertTrue(TrainingConfigCatalog::isCopied('cake_seeds'), 'A source that has seeds still copies them.');
    }

    public function testNewTenantSizeLeavesOutTheSeededAdministratorAndItsWarrant(): void
    {
        /** @var \Cake\Database\Connection $connection */
        $connection = ConnectionManager::get('default');
        $builder = (new ReflectionClass(TrainingTenantBuilder::class))->newInstanceWithoutConstructor();
        $targetSize = new ReflectionMethod($builder, 'targetSize');
        $warrant = $connection->execute(
            'SELECT member_id, warrant_roster_id FROM warrants ORDER BY id LIMIT 1',
        )->fetch('assoc');
        $this->assertIsArray($warrant, 'The test database needs a warrant.');

        $connection->begin();
        try {
            [$members, $records] = $targetSize->invoke($builder);
            // Give one member the shape provisioning seeds: admin@test.com with the System Admin warrant.
            $connection->update('members', ['email_address' => 'Admin@Test.com'], ['id' => $warrant['member_id']]);
            $connection->update(
                'warrant_rosters',
                ['name' => TrainingTenantGuard::SEEDED_ADMIN_WARRANT_ROSTER],
                ['id' => $warrant['warrant_roster_id']],
            );
            $seededWarrants = (int)$connection->execute(
                'SELECT COUNT(*) FROM warrants WHERE member_id = ? AND warrant_roster_id = ?',
                [$warrant['member_id'], $warrant['warrant_roster_id']],
            )->fetchColumn(0);

            $this->assertSame([$members - 1, $records - $seededWarrants], $targetSize->invoke($builder));
        } finally {
            $connection->rollback();
        }
    }

    public function testArchiveGivesTheSystemMemberAPublicId(): void
    {
        $builder = (new ReflectionClass(TrainingTenantBuilder::class))->newInstanceWithoutConstructor();
        $archive = (new ReflectionMethod($builder, 'archive'))->invoke(
            $builder,
            ['tables' => ['app_settings' => []], 'schema' => [], 'fingerprint' => [], 'row_count' => 0],
            TrainingSeed::load(TrainingTenantBuilder::DEFAULT_SEED_PATH),
        );
        $payload = json_decode((string)gzdecode($archive), true, 512, JSON_THROW_ON_ERROR);

        $this->assertCount(1, $payload['tables']['members']);
        $this->assertMatchesRegularExpression(
            '/^[A-Za-z2-9]{8}$/',
            (string)($payload['tables']['members'][0]['public_id'] ?? ''),
            'A source whose members.public_id is NOT NULL needs one on the system member.',
        );
    }

    public function testSourceIsReadInOneReadOnlyRepeatableReadTransaction(): void
    {
        /** @var \Cake\Database\Connection $connection */
        $connection = ConnectionManager::get('default');
        $this->assertFalse($connection->inTransaction(), 'This test needs the source connection outside a transaction.');
        $queries = [];
        $logger = new class ($queries) extends AbstractLogger {
            /**
             * @param list<string> $queries Logged statements
             */
            public function __construct(private array &$queries)
            {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->queries[] = (string)$message;
            }
        };
        $driver = $connection->getDriver();
        $previousLogger = $driver->getLogger();
        $wasLogging = (fn(): bool => $this->logQueries)->call($driver);
        $driver->setLogger($logger);
        $driver->enableQueryLogging();
        $builder = (new ReflectionClass(TrainingTenantBuilder::class))->newInstanceWithoutConstructor();
        try {
            $snapshot = (new ReflectionMethod($builder, 'snapshotSource'))->invoke($builder);
        } finally {
            if (!$wasLogging) {
                $driver->disableQueryLogging();
            }
            if ($previousLogger !== null) {
                $driver->setLogger($previousLogger);
            }
        }

        $isolation = array_keys(array_filter(
            $queries,
            fn(string $sql): bool => str_contains($sql, 'REPEATABLE READ, READ ONLY'),
        ));
        $firstRead = array_keys(array_filter($queries, fn(string $sql): bool => str_contains($sql, '"roles"')));
        $this->assertCount(1, $isolation, 'The snapshot sets its isolation once.');
        $this->assertNotSame([], $firstRead);
        $this->assertLessThan($firstRead[0], $isolation[0], 'The isolation is set before the first read.');
        $this->assertFalse($connection->inTransaction(), 'The snapshot transaction is closed.');
        $roles = array_column($snapshot['tables']['roles'], 'id');
        foreach ($snapshot['tables']['roles_permissions'] as $grant) {
            $this->assertContains($grant['role_id'], $roles);
        }
    }

    public function testOptionsEnforceTrainingLimits(): void
    {
        $asOf = new DateTimeImmutable('2026-12-02');
        $this->assertSame(4, (new TrainingRebuildOptions($asOf))->horizonMonths);
        $this->assertSame('TestPassword', TrainingRebuildOptions::PASSWORD);

        $rejected = false;
        try {
            new TrainingRebuildOptions($asOf, recommendationCount: TrainingSeed::MAX_RECOMMENDATIONS + 1);
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        $this->assertTrue($rejected, 'A recommendation count above the limit should be rejected.');
        $this->assertSame(0, (new TrainingRebuildOptions($asOf, recommendationCount: 0))->recommendationCount);

        $this->expectException(InvalidArgumentException::class);
        new TrainingRebuildOptions($asOf, eventCount: 26);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function tenant(string $slug, array $config): TenantMetadata
    {
        return new TenantMetadata(
            'id-' . $slug,
            $slug,
            ucfirst($slug),
            'active',
            'db',
            'kmp_' . $slug,
            'kmp_' . $slug . '_role',
            null,
            $config,
        );
    }
}
