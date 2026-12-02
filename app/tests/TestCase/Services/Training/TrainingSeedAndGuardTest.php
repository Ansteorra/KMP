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

    public function testGuardRequiresMarkedTrainingTargetWithEmailDisabled(): void
    {
        $prod = $this->tenant('prod', []);
        $training = $this->tenant('training', ['training' => ['enabled' => true], 'email' => ['mode' => 'disabled']]);

        TrainingTenantGuard::assertRebuildAllowed($prod, $training);
        $this->assertTrue(TrainingTenantGuard::isTrainingTenant($training));

        foreach (
            [
                [$prod, $this->tenant('other', [])],
                [$prod, $this->tenant('other', ['training' => ['enabled' => true]])],
                [$training, $this->tenant('t2', ['training' => ['enabled' => true], 'email' => ['mode' => 'disabled']])],
                [$prod, $prod],
            ] as [$source, $target]
        ) {
            try {
                TrainingTenantGuard::assertRebuildAllowed($source, $target);
                $this->fail(sprintf('Rebuild %s -> %s should be refused.', $source->slug, $target->slug));
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testOptionsEnforceTrainingLimits(): void
    {
        $asOf = new DateTimeImmutable('2026-12-02');
        $this->assertSame(4, (new TrainingRebuildOptions($asOf, 'TrainingPassword1'))->horizonMonths);

        $this->expectException(InvalidArgumentException::class);
        new TrainingRebuildOptions($asOf, 'TrainingPassword1', eventCount: 26);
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
