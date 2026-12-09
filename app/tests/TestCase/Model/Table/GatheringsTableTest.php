<?php
declare(strict_types=1);

namespace App\Test\TestCase\Model\Table;

use App\Model\Table\GatheringsTable;
use App\Test\TestCase\BaseTestCase;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests Gathering template activity sync behavior.
 */
class GatheringsTableTest extends BaseTestCase
{
    /**
     * @var \App\Model\Table\GatheringsTable
     */
    protected $Gatherings;

    /**
     * Initialize Gatherings table fixture state.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $config = $this->getTableLocator()->exists('Gatherings') ? [] : ['className' => GatheringsTable::class];
        $this->Gatherings = $this->getTableLocator()->get('Gatherings', $config);
    }

    /**
     * Clean up Gatherings table fixture state.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        unset($this->Gatherings);
        parent::tearDown();
    }

    /** @return void */
    public function testScheduledActivitiesUseChronologicalOrderWithStableSimultaneousSessions(): void
    {
        $source = $this->Gatherings->find()->firstOrFail();
        $gathering = $this->Gatherings->saveOrFail($this->Gatherings->newEntity([
            'name' => 'Scheduled activity ordering fixture', 'created_by' => self::ADMIN_MEMBER_ID,
            'branch_id' => $source->branch_id, 'gathering_type_id' => $source->gathering_type_id,
            'start_date' => $source->start_date, 'end_date' => $source->end_date,
        ]));
        $sessions = $this->getTableLocator()->get('GatheringScheduledActivities');
        $ids = [];
        foreach (['Later session' => 24, 'Earlier session' => 1, 'Simultaneous session' => 1] as $title => $hours) {
            $session = $sessions->saveOrFail($sessions->newEntity([
                'gathering_id' => $gathering->id, 'is_other' => true, 'display_title' => $title,
                'start_datetime' => $gathering->start_date->addHours($hours),
                'has_end_time' => false, 'pre_register' => false, 'created_by' => self::ADMIN_MEMBER_ID,
            ]));
            $ids[] = (int)$session->id;
        }
        $expected = [$ids[1], $ids[2], $ids[0]];

        $this->assertSame($expected, $sessions->find('ordered')
            ->where(['GatheringScheduledActivities.gathering_id' => $gathering->id])
            ->contain(['Gatherings'])->all()->extract('id')->toList());
        $this->assertSame($expected, $sessions->find('byGathering', ['gathering_id' => $gathering->id])
            ->all()->extract('id')->toList());
        $loaded = $this->Gatherings->get($gathering->id, contain: ['GatheringScheduledActivities']);
        $this->assertSame($expected, array_map(
            static fn($session): int => (int)$session->id,
            $loaded->gathering_scheduled_activities,
        ));
    }

    /**
     * Sync template activities and not_removable flags on type change.
     *
     * @return void
     */
    public function testTypeChangeSyncsTemplateActivitiesAndNotRemovableFlags(): void
    {
        $gatheringTypes = $this->getTableLocator()->get('GatheringTypes');
        $gatheringActivities = $this->getTableLocator()->get('GatheringActivities');
        $typeActivities = $this->getTableLocator()->get('GatheringTypeGatheringActivities');
        $gatheringLinks = $this->getTableLocator()->get('GatheringsGatheringActivities');
        $branches = $this->getTableLocator()->get('Branches');

        $unique = uniqid('sync', true);
        $typeA = $gatheringTypes->saveOrFail($gatheringTypes->newEntity([
            'name' => "Type A {$unique}",
            'description' => 'Type A template',
            'clonable' => true,
            'color' => '#112233',
        ]));
        $typeB = $gatheringTypes->saveOrFail($gatheringTypes->newEntity([
            'name' => "Type B {$unique}",
            'description' => 'Type B template',
            'clonable' => true,
            'color' => '#223344',
        ]));

        $activityA = $gatheringActivities->saveOrFail($gatheringActivities->newEntity(['name' => "A {$unique}"]));
        $activityB = $gatheringActivities->saveOrFail($gatheringActivities->newEntity(['name' => "B {$unique}"]));
        $activityC = $gatheringActivities->saveOrFail($gatheringActivities->newEntity(['name' => "C {$unique}"]));
        $branch = $branches->saveOrFail($branches->newEntity([
            'name' => "Branch {$unique}",
            'location' => "Location {$unique}",
        ]));

        $typeActivities->saveOrFail($typeActivities->newEntity([
            'gathering_type_id' => $typeA->id,
            'gathering_activity_id' => $activityA->id,
            'not_removable' => true,
        ]));
        $typeActivities->saveOrFail($typeActivities->newEntity([
            'gathering_type_id' => $typeB->id,
            'gathering_activity_id' => $activityA->id,
            'not_removable' => false,
        ]));
        $typeActivities->saveOrFail($typeActivities->newEntity([
            'gathering_type_id' => $typeB->id,
            'gathering_activity_id' => $activityB->id,
            'not_removable' => true,
        ]));

        $gathering = $this->Gatherings->saveOrFail($this->Gatherings->newEntity([
            'branch_id' => (int)$branch->id,
            'gathering_type_id' => $typeA->id,
            'name' => "Gathering {$unique}",
            'start_date' => '2030-01-10 10:00:00',
            'end_date' => '2030-01-12 10:00:00',
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));

        $linkA = $gatheringLinks->find()
            ->where(['gathering_id' => $gathering->id, 'gathering_activity_id' => $activityA->id])
            ->firstOrFail();
        $this->assertTrue((bool)$linkA->not_removable);

        $gatheringLinks->saveOrFail($gatheringLinks->newEntity([
            'gathering_id' => $gathering->id,
            'gathering_activity_id' => $activityC->id,
            'sort_order' => 999,
            'not_removable' => true,
        ]));

        $gathering->gathering_type_id = $typeB->id;
        $this->Gatherings->saveOrFail($gathering);

        $updatedLinkA = $gatheringLinks->find()
            ->where(['gathering_id' => $gathering->id, 'gathering_activity_id' => $activityA->id])
            ->firstOrFail();
        $this->assertFalse((bool)$updatedLinkA->not_removable);

        $addedLinkB = $gatheringLinks->find()
            ->where(['gathering_id' => $gathering->id, 'gathering_activity_id' => $activityB->id])
            ->firstOrFail();
        $this->assertTrue((bool)$addedLinkB->not_removable);

        $updatedLinkC = $gatheringLinks->find()
            ->where(['gathering_id' => $gathering->id, 'gathering_activity_id' => $activityC->id])
            ->firstOrFail();
        $this->assertFalse((bool)$updatedLinkC->not_removable);
    }

    /**
     * The is_preregistration_open virtual reflects URL presence, cancellation,
     * and the close date.
     *
     * @return void
     */
    public function testIsPreregistrationOpenVirtual(): void
    {
        $make = fn(array $data) => $this->Gatherings->newEntity([
                'branch_id' => 2,
                'gathering_type_id' => 1,
                'name' => 'Prereg Virtual',
                'start_date' => '2099-01-01 10:00:00',
                'end_date' => '2099-01-01 12:00:00',
                'created_by' => 1,
            ] + $data);

        // No URL -> closed
        $this->assertFalse($make([])->is_preregistration_open);

        // URL, no close date -> open until the event
        $this->assertTrue($make(['preregister_url' => 'https://ex.test/p'])->is_preregistration_open);

        // URL + future close date -> open
        $future = $make([
            'preregister_url' => 'https://ex.test/p',
            'preregister_closes_on' => Date::now()->addDays(7),
        ]);
        $this->assertTrue($future->is_preregistration_open);

        // URL + today's close date -> still open (inclusive)
        $today = $make([
            'preregister_url' => 'https://ex.test/p',
            'preregister_closes_on' => Date::now(),
        ]);
        $this->assertTrue($today->is_preregistration_open);

        // URL + past close date -> closed
        $past = $make([
            'preregister_url' => 'https://ex.test/p',
            'preregister_closes_on' => Date::now()->subDays(1),
        ]);
        $this->assertFalse($past->is_preregistration_open);

        // Cancelled -> closed even with an open URL
        $cancelled = $make(['preregister_url' => 'https://ex.test/p']);
        $cancelled->cancelled_at = DateTime::now();
        $this->assertFalse($cancelled->is_preregistration_open);
    }

    /**
     * Gathering website and pre-registration links accept only https URLs.
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function gatheringLinkCases(): array
    {
        return [
            'website https' => ['website_url', 'https://example.test/event', true],
            'website upper-case scheme' => ['website_url', 'HTTPS://example.test/event', true],
            'website http' => ['website_url', 'http://example.test/event', false],
            'website no scheme' => ['website_url', 'example.test/event', false],
            'preregistration https' => ['preregister_url', 'https://example.test/register', true],
            'preregistration http' => ['preregister_url', 'http://example.test/register', false],
            'preregistration ftp' => ['preregister_url', 'ftp://example.test/register', false],
        ];
    }

    #[DataProvider('gatheringLinkCases')]
    public function testGatheringLinksRequireHttps(string $field, string $url, bool $valid): void
    {
        $gathering = $this->Gatherings->newEntity([
            'branch_id' => 2,
            'gathering_type_id' => 1,
            'name' => 'Link validation',
            'start_date' => '2099-01-01 10:00:00',
            'end_date' => '2099-01-01 12:00:00',
            $field => $url,
        ]);

        $errors = $gathering->getError($field);
        if ($valid) {
            $this->assertSame([], $errors);

            return;
        }
        $this->assertArrayHasKey('httpsUrl', $errors);
        $this->assertStringContainsString('https://', $errors['httpsUrl']);
        $this->assertStringNotContainsString('http://', $errors['httpsUrl']);
    }

    /** An older http website is not used as the public calendar link. */
    public function testPublicEventUrlIgnoresHttpWebsite(): void
    {
        $gathering = $this->Gatherings->newEmptyEntity();
        $gathering->website_url = 'http://example.test/event';
        $gathering->public_page_enabled = true;
        $this->assertSame('/landing', $gathering->publicEventUrl('/landing'));

        $gathering->website_url = 'https://example.test/event';
        $this->assertSame('https://example.test/event', $gathering->publicEventUrl('/landing'));
    }
}
