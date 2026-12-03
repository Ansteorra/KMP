<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\Training;

use App\KMP\TenantMetadata;
use App\Services\Training\TrainingConfigCatalog;
use App\Services\Training\TrainingRebuildOptions;
use App\Services\Training\TrainingSeed;
use App\Services\Training\TrainingTenantBuilder;
use App\Services\Training\TrainingTenantGuard;
use Cake\TestSuite\TestCase;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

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
        foreach ([['Email.SmtpPassword' => 'x'], ['KMP.ShortSiteTitle' => 5]] as $settings) {
            try {
                TrainingSeed::fromJson((string)json_encode([
                    'version' => 1,
                    'members' => [$member],
                    'settings' => $settings,
                ]));
                $this->fail('Invalid training seed settings should be rejected.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('setting', $e->getMessage());
            }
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
        ], []);
        $this->assertSame(
            ['Activity.SecretaryEmail', 'Awards.ViewConfig.Default'],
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

        $this->assertTrue(TrainingConfigCatalog::isCopied('roles_permissions'));
        $this->assertTrue(TrainingConfigCatalog::isCopied('officers_phinxlog'));
        $this->assertFalse(TrainingConfigCatalog::isCopied('members'));
        $this->assertFalse(TrainingConfigCatalog::isCopied('awards_recommendations'));
    }

    public function testGuardOnlyReplacesTrainingOrNewTenants(): void
    {
        $prod = $this->tenant('prod', []);
        $training = $this->tenant('training', ['training' => ['enabled' => true]]);
        $fresh = $this->tenant('fresh', []);

        TrainingTenantGuard::assertRebuildAllowed($prod, $training, 57);
        TrainingTenantGuard::assertRebuildAllowed($prod, $fresh, 0, true);
        TrainingTenantGuard::assertRebuildAllowed($prod, $fresh, 1, true);
        $this->assertTrue(TrainingTenantGuard::isTrainingTenant($training));
        $this->assertFalse(TrainingTenantGuard::isTrainingTenant($fresh));

        $upperHost = new TenantMetadata('id-x', 'other', 'Other', 'active', 'DB', 'KMP_PROD', 'r', null, ['training' => ['enabled' => true]]);
        $archived = new TenantMetadata('id-a', 'old', 'Old', 'archived', 'db', 'kmp_old', 'r', null, ['training' => ['enabled' => true]]);
        foreach (
            [
                'real tenant' => [$prod, $this->tenant('kingdom', []), 2, true],
                'new tenant without confirmation' => [$prod, $fresh, 0, false],
                'configured tenant without confirmation' => [$prod, $fresh, 1, false],
                'same tenant' => [$training, $training, 57, false],
                'same database' => [$prod, $this->tenant('prod', ['training' => ['enabled' => true]]), 0, false],
                'same database, different case' => [$prod, $upperHost, 0, false],
                'training source' => [$training, $this->tenant('training2', ['training' => ['enabled' => true]]), 0, false],
                'archived target' => [$prod, $archived, 0, false],
            ] as $case => [$source, $target, $members, $confirmed]
        ) {
            try {
                TrainingTenantGuard::assertRebuildAllowed($source, $target, $members, $confirmed);
                $this->fail(sprintf('Rebuild should be refused: %s.', $case));
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testOptionsEnforceTrainingLimits(): void
    {
        $asOf = new DateTimeImmutable('2026-12-02');
        $this->assertSame(4, (new TrainingRebuildOptions($asOf))->horizonMonths);
        $this->assertSame('TestPassword', TrainingRebuildOptions::PASSWORD);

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
