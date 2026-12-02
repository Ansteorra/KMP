<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services;

use App\Model\Entity\Gathering;
use App\Model\Entity\Member;
use App\Services\GatheringStaffService;
use App\Test\TestCase\BaseTestCase;
use Cake\Datasource\Exception\RecordNotFoundException;

class GatheringStaffServiceTest extends BaseTestCase
{
    private GatheringStaffService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new GatheringStaffService();
    }

    /** A member public ID resolves to member_id and the autocomplete text is not stored. */
    public function testCreateResolvesMemberPublicId(): void
    {
        $gathering = $this->gathering();
        $member = $this->getTableLocator()->get('Members')->get(self::TEST_MEMBER_BRYCE_ID);

        $staff = $this->service->create((int)$gathering->id, [
            'member_public_id' => $member->public_id,
            'member_sca_name' => $member->sca_name,
            'role' => 'Herald',
            'is_steward' => '0',
        ], self::ADMIN_MEMBER_ID);

        $this->assertFalse($staff->isNew(), json_encode($staff->getErrors()));
        $this->assertSame(self::TEST_MEMBER_BRYCE_ID, (int)$staff->member_id);
        $this->assertNull($staff->sca_name);
        $this->assertSame(self::ADMIN_MEMBER_ID, (int)$staff->created_by);
        $this->assertSame(self::ADMIN_MEMBER_ID, (int)$staff->modified_by);
    }

    /** Free-text names without a matched member fall back to sca_name. */
    public function testCreateFallsBackToScaNameWithoutMember(): void
    {
        $gathering = $this->gathering();

        $staff = $this->service->create((int)$gathering->id, [
            'member_public_id' => 'no-such-public-id',
            'member_sca_name' => 'Wulfric of Nowhere',
            'role' => 'Water Bearer',
            'is_steward' => '0',
        ], self::ADMIN_MEMBER_ID);

        $this->assertFalse($staff->isNew(), json_encode($staff->getErrors()));
        $this->assertNull($staff->member_id);
        $this->assertSame('Wulfric of Nowhere', $staff->sca_name);
    }

    /** Stewards are always shown publicly, even when the form asks otherwise. */
    public function testStewardsAreForcedOntoThePublicPage(): void
    {
        $gathering = $this->gathering();

        $staff = $this->service->create((int)$gathering->id, [
            'sca_name' => 'Aelfgifu Steward',
            'role' => 'Steward',
            'is_steward' => '1',
            'email' => 'steward@example.test',
            'show_on_public_page' => '0',
        ], self::ADMIN_MEMBER_ID);
        $this->assertFalse($staff->isNew(), json_encode($staff->getErrors()));
        $this->assertTrue($staff->show_on_public_page);

        $other = $this->service->create((int)$gathering->id, [
            'sca_name' => 'Quiet Helper',
            'role' => 'Helper',
            'is_steward' => '0',
            'show_on_public_page' => '0',
        ], self::ADMIN_MEMBER_ID);
        $updated = $this->service->update((int)$gathering->id, (int)$other->id, [
            'is_steward' => '1',
            'phone' => '555-0100',
            'show_on_public_page' => '0',
        ], self::ADMIN_MEMBER_ID);
        $this->assertFalse($updated->hasErrors(), json_encode($updated->getErrors()));
        $this->assertTrue($this->getTableLocator()->get('GatheringStaff')->get($other->id)->show_on_public_page);
    }

    /** Stewards number from 0 and other staff from 100, each one past the current maximum. */
    public function testSortOrderSeparatesStewardsFromOtherStaff(): void
    {
        $gatheringId = (int)$this->gathering()->id;
        $steward = fn(string $name) => $this->service->create($gatheringId, [
            'sca_name' => $name, 'role' => 'Steward', 'is_steward' => '1', 'email' => 'x@example.test',
        ], self::ADMIN_MEMBER_ID);
        $other = fn(string $name) => $this->service->create($gatheringId, [
            'sca_name' => $name, 'role' => 'Helper', 'is_steward' => '0',
        ], self::ADMIN_MEMBER_ID);

        $this->assertSame(0, $steward('Steward A')->sort_order);
        $this->assertSame(100, $other('Helper A')->sort_order);
        $this->assertSame(1, $steward('Steward B')->sort_order);
        $this->assertSame(101, $other('Helper B')->sort_order);
    }

    /** Server-owned fields cannot be mass-assigned through create or update. */
    public function testWhitelistBlocksServerOwnedFields(): void
    {
        $gathering = $this->gathering();
        $foreign = $this->gathering('Foreign Staff Gathering');

        $staff = $this->service->create((int)$gathering->id, [
            'gathering_id' => $foreign->id,
            'sca_name' => 'Sneaky Helper',
            'role' => 'Helper',
            'is_steward' => '0',
            'sort_order' => 5,
            'deleted' => '2020-01-01 00:00:00',
            'created_by' => self::TEST_MEMBER_BRYCE_ID,
        ], self::ADMIN_MEMBER_ID);
        $this->assertFalse($staff->isNew(), json_encode($staff->getErrors()));
        $this->assertSame((int)$gathering->id, (int)$staff->gathering_id);
        $this->assertSame(100, $staff->sort_order);
        $this->assertNull($staff->deleted);
        $this->assertSame(self::ADMIN_MEMBER_ID, (int)$staff->created_by);

        $updated = $this->service->update((int)$gathering->id, (int)$staff->id, [
            'gathering_id' => $foreign->id,
            'role' => 'Head Helper',
            'deleted' => '2020-01-01 00:00:00',
            'sort_order' => 7,
        ], self::TEST_MEMBER_BRYCE_ID);
        $this->assertFalse($updated->hasErrors(), json_encode($updated->getErrors()));
        $stored = $this->getTableLocator()->get('GatheringStaff')->get($staff->id);
        $this->assertSame('Head Helper', $stored->role);
        $this->assertSame((int)$gathering->id, (int)$stored->gathering_id);
        $this->assertSame(100, $stored->sort_order);
        $this->assertNull($stored->deleted);
        $this->assertSame(self::TEST_MEMBER_BRYCE_ID, (int)$stored->modified_by);
    }

    /** A staff row from another gathering is neither updated nor deleted. */
    public function testUpdateAndDeleteRequireTheOwningGathering(): void
    {
        $gathering = $this->gathering();
        $foreign = $this->gathering('Foreign Staff Gathering');
        $staff = $this->service->create((int)$gathering->id, [
            'sca_name' => 'Owned Helper', 'role' => 'Helper', 'is_steward' => '0',
        ], self::ADMIN_MEMBER_ID);

        try {
            $this->service->update((int)$foreign->id, (int)$staff->id, ['role' => 'Hijacked'], self::ADMIN_MEMBER_ID);
            $this->fail('A foreign gathering must not update the staff row.');
        } catch (RecordNotFoundException) {
        }
        try {
            $this->service->delete((int)$foreign->id, (int)$staff->id);
            $this->fail('A foreign gathering must not delete the staff row.');
        } catch (RecordNotFoundException) {
        }

        $table = $this->getTableLocator()->get('GatheringStaff');
        $this->assertSame('Helper', $table->get($staff->id)->role);
        $this->assertTrue($this->service->delete((int)$gathering->id, (int)$staff->id));
        $this->assertFalse($table->exists(['id' => $staff->id]));
    }

    /** Validation and rule failures come back on the unsaved entity. */
    public function testCreateReturnsErrorsWithoutSaving(): void
    {
        $gathering = $this->gathering();

        $staff = $this->service->create((int)$gathering->id, [
            'sca_name' => 'Unreachable Steward',
            'role' => 'Steward',
            'is_steward' => '1',
        ], self::ADMIN_MEMBER_ID);

        $this->assertTrue($staff->isNew());
        $this->assertArrayHasKey('stewardContactInfo', $staff->getError('email'));
    }

    /** An authorized new member steward with blank contact inherits the member's details before rules run. */
    public function testNewStewardCopiesMemberContactWhenAuthorized(): void
    {
        $gathering = $this->gathering();
        $member = $this->getTableLocator()->get('Members')->get(self::TEST_MEMBER_BRYCE_ID);
        $this->assertNotEmpty($member->email_address);
        $checked = [];

        $staff = $this->service->create((int)$gathering->id, [
            'member_public_id' => $member->public_id,
            'role' => 'Steward',
            'is_steward' => '1',
            'email' => '',
            'phone' => '',
        ], self::ADMIN_MEMBER_ID, function (Member $candidate) use (&$checked): bool {
            $checked[] = (int)$candidate->id;

            return true;
        });

        $this->assertSame([self::TEST_MEMBER_BRYCE_ID], $checked);
        $this->assertFalse($staff->isNew(), json_encode($staff->getErrors()));
        $this->assertSame($member->email_address, $staff->email);
        $this->assertSame($member->phone_number ?: null, $staff->phone ?: null);
    }

    /** Without contact-copy authorization the steward rule still reports missing contact details. */
    public function testNewStewardDoesNotCopyMemberContactWhenUnauthorized(): void
    {
        $gathering = $this->gathering();
        $member = $this->getTableLocator()->get('Members')->get(self::TEST_MEMBER_BRYCE_ID);
        $data = [
            'member_public_id' => $member->public_id,
            'role' => 'Steward',
            'is_steward' => '1',
        ];

        $denied = $this->service->create((int)$gathering->id, $data, self::ADMIN_MEMBER_ID, fn(Member $m): bool => false);
        $unchecked = $this->service->create((int)$gathering->id, $data, self::ADMIN_MEMBER_ID);

        foreach ([$denied, $unchecked] as $staff) {
            $this->assertTrue($staff->isNew());
            $this->assertEmpty($staff->email);
            $this->assertArrayHasKey('stewardContactInfo', $staff->getError('email'));
        }
    }

    /** Entered contact details are never replaced by the member's. */
    public function testNewStewardKeepsEnteredContact(): void
    {
        $gathering = $this->gathering();
        $member = $this->getTableLocator()->get('Members')->get(self::TEST_MEMBER_BRYCE_ID);

        $staff = $this->service->create((int)$gathering->id, [
            'member_public_id' => $member->public_id,
            'role' => 'Steward',
            'is_steward' => '1',
            'phone' => '555-0199',
        ], self::ADMIN_MEMBER_ID, fn(Member $m): bool => true);

        $this->assertFalse($staff->isNew(), json_encode($staff->getErrors()));
        $this->assertEmpty($staff->email);
        $this->assertSame('555-0199', $staff->phone);
    }

    private function gathering(string $name = 'Staff Service Gathering'): Gathering
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');

        /** @var \App\Model\Entity\Gathering $gathering */
        $gathering = $gatherings->saveOrFail($gatherings->newEntity([
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'gathering_type_id' => 1,
            'name' => $name,
            'start_date' => '2099-08-10 10:00:00',
            'end_date' => '2099-08-10 16:00:00',
            'timezone' => 'America/Chicago',
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));

        return $gathering;
    }
}
