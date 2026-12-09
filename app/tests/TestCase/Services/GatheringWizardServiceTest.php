<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services;

use App\Model\Entity\Gathering;
use App\Model\Entity\Member;
use App\Services\AuthorizationService;
use App\Services\GatheringWizard\GatheringWizardException;
use App\Services\GatheringWizard\GatheringWizardService;
use App\Test\TestCase\BaseTestCase;
use Authorization\Policy\OrmResolver;
use Awards\Model\Entity\Bestowal;
use Cake\I18n\DateTime;

class GatheringWizardServiceTest extends BaseTestCase
{
    private Member $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->getTableLocator()->get('Members')->get(self::ADMIN_MEMBER_ID);
        $this->admin->setAuthorization(new AuthorizationService(new OrmResolver()));
    }

    /** One rerun save adds, edits and removes staff, activities and schedule entries together. */
    public function testRerunAppliesAdditionsEditsAndRemovalsTogether(): void
    {
        $gathering = $this->gathering();
        $keep = $this->activity('Wizard Kept Activity', $gathering);
        $drop = $this->activity('Wizard Dropped Activity', $gathering);
        $add = $this->activity('Wizard Added Activity');
        $gate = $this->staff($gathering, 'Wizard Gate', 'Gate');
        $cook = $this->staff($gathering, 'Wizard Cook', 'Cook');
        $court = $this->entry($gathering, 'Wizard Court', $keep->id, '2027-06-01 15:00:00');
        $moved = $this->entry($gathering, 'Wizard Moved', $drop->id, '2027-06-01 16:00:00');

        (new GatheringWizardService())->save($gathering, [
            'staff' => [
                (string)$gate->id => $this->staffRow($gate, ['role' => 'Gate Captain']),
                (string)$cook->id => $this->staffRow($cook, ['removed' => '1']),
                'n1' => ['member_sca_name' => 'Wizard Herald', 'role' => 'Herald'],
            ],
            'activities' => [
                (string)$keep->id => ['selected' => '1', 'custom_description' => 'Updated text'],
                (string)$drop->id => ['selected' => '0'],
                (string)$add->id => ['selected' => '1', 'custom_description' => ''],
            ],
            'schedule' => [
                (string)$court->id => $this->scheduleRow($court, $gathering),
                // Moving this entry off an activity that is removed in the same save must work.
                (string)$moved->id => $this->scheduleRow($moved, $gathering, ['activity' => (string)$add->id]),
                'n2' => ['activity' => 'other', 'start' => '2027-06-01T12:00', 'duration' => '30', 'title' => 'Wizard Lunch'],
            ],
        ], $this->admin);

        $staff = $this->getTableLocator()->get('GatheringStaff');
        $this->assertSame('Gate Captain', $staff->get($gate->id)->role);
        $this->assertFalse($staff->exists(['id' => $cook->id]));
        $this->assertTrue($staff->exists(['gathering_id' => $gathering->id, 'sca_name' => 'Wizard Herald']));
        $links = $this->getTableLocator()->get('GatheringsGatheringActivities');
        $this->assertSame('Updated text', $links->find()
            ->where(['gathering_id' => $gathering->id, 'gathering_activity_id' => $keep->id])->firstOrFail()->custom_description);
        $this->assertFalse($links->exists(['gathering_id' => $gathering->id, 'gathering_activity_id' => $drop->id]));
        $this->assertTrue($links->exists(['gathering_id' => $gathering->id, 'gathering_activity_id' => $add->id]));
        $entries = $this->getTableLocator()->get('GatheringScheduledActivities');
        $this->assertSame((int)$add->id, (int)$entries->get($moved->id)->gathering_activity_id);
        $this->assertTrue($entries->exists(['gathering_id' => $gathering->id, 'display_title' => 'Wizard Lunch']));
    }

    /** A member without gathering edit rights cannot slip in Other schedule entries. */
    public function testOtherEntriesNeedGatheringEditAccess(): void
    {
        $gathering = $this->gathering();
        $member = $this->getTableLocator()->get('Members')->get(self::TEST_MEMBER_AGATHA_ID);
        $member->setAuthorization(new AuthorizationService(new OrmResolver()));

        try {
            (new GatheringWizardService())->save($gathering, [
                'schedule' => ['n1' => [
                    'activity' => 'other', 'start' => '2027-06-01T10:00', 'duration' => '30', 'title' => 'Sneaky Slot',
                ]],
            ], $member);
            $this->fail('Other entries require gathering edit access.');
        } catch (GatheringWizardException $exception) {
            $this->assertSame(GatheringWizardService::STEP_SCHEDULE, $exception->getErrors()[0]['step']);
            $this->assertStringContainsString('only gathering editors', $exception->getErrors()[0]['message']);
        }
        $this->assertFalse($this->getTableLocator()->get('GatheringScheduledActivities')->exists([
            'display_title' => 'Sneaky Slot',
        ]));
    }

    /** A failing row rolls back the gathering and every earlier row. */
    public function testFailureRollsBackEverything(): void
    {
        $gathering = $this->gathering();
        $gathering->name = 'Wizard Renamed';

        try {
            (new GatheringWizardService())->save($gathering, [
                'staff' => ['n1' => ['member_sca_name' => 'Wizard Rolled Back', 'role' => 'Gate']],
                'schedule' => ['n2' => [
                    'activity' => 'other', 'start' => '2027-07-01T10:00', 'duration' => '60', 'title' => 'Outside',
                ]],
            ], $this->admin);
            $this->fail('An entry outside the gathering dates must fail.');
        } catch (GatheringWizardException $exception) {
            $this->assertSame(GatheringWizardService::STEP_SCHEDULE, $exception->getErrors()[0]['step']);
            $this->assertSame('n2', $exception->getErrors()[0]['row']);
        }

        $this->assertSame('Wizard Rerun Base', $this->getTableLocator()->get('Gatherings')->get($gathering->id)->name);
        $this->assertFalse($this->getTableLocator()->get('GatheringStaff')->exists(['sca_name' => 'Wizard Rolled Back']));
    }

    /** Court-placed schedule entries cannot be removed from the wizard. */
    public function testCourtPlacedEntryCannotBeRemoved(): void
    {
        $gathering = $this->gathering();
        $entry = $this->entry($gathering, 'Wizard Placed Court', null, '2027-06-01 15:00:00');
        $award = $this->getTableLocator()->get('Awards.Awards')->find()->select(['id'])->firstOrFail();
        $bestowals = $this->getTableLocator()->get('Awards.Bestowals');
        $bestowals->saveOrFail($bestowals->newEntity([
            'member_id' => self::ADMIN_MEMBER_ID, 'award_id' => $award->id, 'gathering_id' => $gathering->id,
            'gathering_scheduled_activity_id' => $entry->id, 'lifecycle_status' => Bestowal::LIFECYCLE_OPEN,
            'source' => Bestowal::SOURCE_AD_HOC, 'stack_rank' => 10,
        ]));

        $this->expectException(GatheringWizardException::class);
        $this->expectExceptionMessage('Court placements');
        (new GatheringWizardService())->save($gathering, [
            'schedule' => [(string)$entry->id => $this->scheduleRow($entry, $gathering, ['removed' => '1'])],
        ], $this->admin);
    }

    /** Activities required by the gathering type stay attached even when the browser deselects them. */
    public function testRequiredTemplateActivityStaysAttached(): void
    {
        $gathering = $this->gathering();
        $required = $this->activity('Wizard Required Activity', $gathering, true);

        (new GatheringWizardService())->save($gathering, [
            'activities' => [(string)$required->id => ['selected' => '0']],
        ], $this->admin);

        $this->assertTrue($this->getTableLocator()->get('GatheringsGatheringActivities')->exists([
            'gathering_id' => $gathering->id, 'gathering_activity_id' => $required->id,
        ]));
    }

    /** A row changed elsewhere after the wizard opened is rejected. */
    public function testStaleRowIsRejected(): void
    {
        $gathering = $this->gathering();
        $gate = $this->staff($gathering, 'Wizard Stale Gate', 'Gate');
        $row = $this->staffRow($gate, ['role' => 'Changed here']);
        $row['modified'] = '2000-01-01 00:00:00';

        $this->expectException(GatheringWizardException::class);
        $this->expectExceptionMessage('changed by someone else');
        (new GatheringWizardService())->save($gathering, ['staff' => [(string)$gate->id => $row]], $this->admin);
    }

    /** A stale member-linked row is named after the member, not "Unknown". */
    public function testStaleMemberRowNamesTheMember(): void
    {
        $gathering = $this->gathering();
        $member = $this->getTableLocator()->get('Members')->get(self::TEST_MEMBER_AGATHA_ID);
        $staff = $this->getTableLocator()->get('GatheringStaff');
        $marshal = $staff->saveOrFail($staff->newEntity([
            'gathering_id' => $gathering->id, 'member_id' => $member->id, 'role' => 'Marshal',
            'is_steward' => false, 'sort_order' => 100,
        ]));
        $row = $this->staffRow($marshal, ['role' => 'Changed here']);
        $row['modified'] = '2000-01-01 00:00:00';

        $this->expectException(GatheringWizardException::class);
        $this->expectExceptionMessage('"' . $member->sca_name . '" was changed by someone else');
        (new GatheringWizardService())->save($gathering, ['staff' => [(string)$marshal->id => $row]], $this->admin);
    }

    /** A new member steward left without contact gets the member's contact when the actor may see it. */
    public function testMemberStewardWithoutContactUsesVisibleMemberContact(): void
    {
        $gathering = $this->gathering();
        $member = $this->getTableLocator()->get('Members')->get(self::TEST_MEMBER_BRYCE_ID);
        $this->assertNotEmpty($member->email_address);

        (new GatheringWizardService())->save($gathering, [
            'staff' => ['n1' => $this->memberStewardRow($member)],
        ], $this->admin);

        $saved = $this->getTableLocator()->get('GatheringStaff')->find()
            ->where(['gathering_id' => $gathering->id, 'member_id' => $member->id])->firstOrFail();
        $this->assertTrue($saved->is_steward);
        $this->assertSame($member->email_address, $saved->email);
    }

    /** Without permission to see the member's contact, the steward needs an entered email or phone. */
    public function testMemberStewardWithoutContactNeedsContactWhenMemberContactIsHidden(): void
    {
        $gathering = $this->gathering();
        $member = $this->getTableLocator()->get('Members')->get(self::TEST_MEMBER_BRYCE_ID);
        $actor = $this->getMockBuilder(Member::class)->onlyMethods(['checkCan'])->getMock();
        $actor->set('id', self::ADMIN_MEMBER_ID);
        $actor->setAuthorization(new AuthorizationService(new OrmResolver()));
        $actor->method('checkCan')->willReturnCallback(fn(string $action): bool => $action !== 'viewPii');

        try {
            (new GatheringWizardService())->save($gathering, [
                'staff' => ['n1' => $this->memberStewardRow($member)],
            ], $actor);
            $this->fail('A steward without visible contact details needs an email or phone number.');
        } catch (GatheringWizardException $exception) {
            $error = $exception->getErrors()[0];
            $this->assertSame(GatheringWizardService::STEP_STAFF, $error['step']);
            $this->assertSame('n1', $error['row']);
            $this->assertStringContainsString('email address or phone number', $error['message']);
        }
        $this->assertFalse($this->getTableLocator()->get('GatheringStaff')->exists([
            'gathering_id' => $gathering->id, 'member_id' => $member->id,
        ]));
    }

    /** Unchanged rows are skipped entirely. */
    public function testUnchangedRowsAreNotWritten(): void
    {
        $gathering = $this->gathering();
        $gate = $this->staff($gathering, 'Wizard Untouched', 'Gate');
        $entry = $this->entry($gathering, 'Wizard Untouched Court', null, '2027-06-01 15:00:00');
        $staffModified = $this->getTableLocator()->get('GatheringStaff')->get($gate->id)->modified;
        $entryModified = $this->getTableLocator()->get('GatheringScheduledActivities')->get($entry->id)->modified;

        (new GatheringWizardService())->save($gathering, [
            'staff' => [(string)$gate->id => $this->staffRow($gate)],
            'schedule' => [(string)$entry->id => $this->scheduleRow($entry, $gathering)],
        ], $this->admin);

        $this->assertEquals($staffModified, $this->getTableLocator()->get('GatheringStaff')->get($gate->id)->modified);
        $this->assertEquals(
            $entryModified,
            $this->getTableLocator()->get('GatheringScheduledActivities')->get($entry->id)->modified,
        );
    }

    /** A timezone change keeps each entry's local time in the new timezone. */
    public function testTimezoneChangeKeepsLocalTimes(): void
    {
        $gathering = $this->gathering();
        $entry = $this->entry($gathering, 'Wizard Local Time', null, '2027-06-01 15:00:00');
        $row = $this->scheduleRow($entry, $gathering);
        $this->assertSame('2027-06-01T10:00', $row['start']);
        $gathering->timezone = 'America/New_York';

        (new GatheringWizardService())->save($gathering, [
            'schedule' => [(string)$entry->id => $row],
        ], $this->admin, ['timezoneChanged' => true]);

        $saved = $this->getTableLocator()->get('GatheringScheduledActivities')->get($entry->id);
        $this->assertSame('2027-06-01 14:00', $saved->start_datetime->format('Y-m-d H:i'));
    }

    /** Moving the dates cannot strand entries the save did not touch. */
    public function testSurvivingEntriesMustFitNewDates(): void
    {
        $gathering = $this->gathering();
        $entry = $this->entry($gathering, 'Wizard Stranded', null, '2027-06-02 15:00:00');
        $gathering->end_date = new DateTime('2027-06-01 23:00:00');

        $this->expectException(GatheringWizardException::class);
        $this->expectExceptionMessage('Wizard Stranded');
        (new GatheringWizardService())->save($gathering, [
            'schedule' => [(string)$entry->id => $this->scheduleRow($entry, $gathering)],
        ], $this->admin);
    }

    private function gathering(): Gathering
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $type = $this->getTableLocator()->get('GatheringTypes')->saveOrFail(
            $this->getTableLocator()->get('GatheringTypes')->newEntity(['name' => 'Wizard Service Type ' . uniqid()]),
        );

        return $gatherings->saveOrFail($gatherings->newEntity([
            'name' => 'Wizard Rerun Base',
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'gathering_type_id' => $type->id,
            'start_date' => new DateTime('2027-06-01 14:00:00'),
            'end_date' => new DateTime('2027-06-02 22:00:00'),
            'timezone' => 'America/Chicago',
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
    }

    private function activity(string $name, ?Gathering $attachTo = null, bool $required = false): object
    {
        $activities = $this->getTableLocator()->get('GatheringActivities');
        $activity = $activities->saveOrFail($activities->newEntity(['name' => $name . ' ' . uniqid()]));
        if ($attachTo !== null) {
            $links = $this->getTableLocator()->get('GatheringsGatheringActivities');
            $link = $links->newEntity([
                'gathering_id' => $attachTo->id, 'gathering_activity_id' => $activity->id, 'sort_order' => 1,
            ]);
            $link->not_removable = $required;
            $links->saveOrFail($link);
        }

        return $activity;
    }

    private function staff(Gathering $gathering, string $name, string $role): object
    {
        $staff = $this->getTableLocator()->get('GatheringStaff');

        return $staff->saveOrFail($staff->newEntity([
            'gathering_id' => $gathering->id, 'sca_name' => $name, 'role' => $role,
            'is_steward' => false, 'sort_order' => 100,
        ]));
    }

    private function entry(Gathering $gathering, string $title, ?int $activityId, string $startUtc): object
    {
        $entries = $this->getTableLocator()->get('GatheringScheduledActivities');

        return $entries->saveOrFail($entries->newEntity([
            'gathering_id' => $gathering->id,
            'gathering_activity_id' => $activityId,
            'is_other' => $activityId === null,
            'start_datetime' => new DateTime($startUtc),
            'end_datetime' => (new DateTime($startUtc))->modify('+1 hour'),
            'has_end_time' => true,
            'display_title' => $title,
            'pre_register' => false,
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
    }

    /** A new member steward row with blank contact details. */
    private function memberStewardRow(Member $member): array
    {
        return [
            'id' => '', 'removed' => '0', 'member_public_id' => $member->public_id,
            'member_sca_name' => $member->sca_name, 'role' => 'Event Steward', 'is_steward' => '1',
            'show_on_public_page' => '1', 'email' => '', 'phone' => '', 'contact_notes' => '',
        ];
    }

    /** Render a stored staff row the way the form posts it back. */
    private function staffRow(object $staff, array $changes = []): array
    {
        $stored = $this->getTableLocator()->get('GatheringStaff')->get($staff->id);
        $values = GatheringWizardService::staffValues($stored->toArray());

        return $changes + $values + [
            'id' => (string)$stored->id,
            'modified' => $stored->modified->format('Y-m-d H:i:s'),
            'fingerprint' => GatheringWizardService::fingerprint($values),
            'removed' => '0',
        ];
    }

    /** Render a stored schedule row the way the form posts it back. */
    private function scheduleRow(object $entry, Gathering $gathering, array $changes = []): array
    {
        $stored = $this->getTableLocator()->get('GatheringScheduledActivities')->get($entry->id);
        $values = GatheringWizardService::scheduleValuesFromEntity($stored, (string)$gathering->getOriginal('timezone'));

        return $changes + $values + [
            'id' => (string)$stored->id,
            'modified' => $stored->modified->format('Y-m-d H:i:s'),
            'fingerprint' => GatheringWizardService::fingerprint($values),
            'removed' => '0',
        ];
    }
}
