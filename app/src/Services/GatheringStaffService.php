<?php
declare(strict_types=1);

namespace App\Services;

use App\Model\Entity\GatheringStaff;
use App\Model\Entity\Member;
use App\Model\Table\GatheringStaffTable;
use Cake\ORM\Locator\LocatorAwareTrait;
use Closure;

/**
 * Write rules for gathering staff rows, shared by the staff modal and the guided setup wizard.
 *
 * Methods do not open their own outer transaction, flash, or redirect, so callers may run them
 * inside a larger transaction. Callers must authorize gathering editing first.
 */
class GatheringStaffService
{
    use LocatorAwareTrait;

    /**
     * Fields a caller may mass-assign; `gathering_id`, `sort_order` and audit fields are server-owned.
     *
     * @var list<string>
     */
    public const WRITABLE_FIELDS = [
        'member_id',
        'sca_name',
        'role',
        'is_steward',
        'email',
        'phone',
        'contact_notes',
        'show_on_public_page',
    ];

    /** First sort order assigned to stewards. */
    public const STEWARD_SORT_START = 0;

    /** First sort order assigned to non-steward staff. */
    public const OTHER_SORT_START = 100;

    private GatheringStaffTable $staffTable;

    /**
     * @param \App\Model\Table\GatheringStaffTable|null $staffTable Staff table; defaults to the locator instance.
     */
    public function __construct(?GatheringStaffTable $staffTable = null)
    {
        /** @var \App\Model\Table\GatheringStaffTable $table */
        $table = $staffTable ?? $this->fetchTable('GatheringStaff');
        $this->staffTable = $table;
    }

    /**
     * Normalize submitted staff data: resolve `member_public_id`, fall back from
     * `member_sca_name` to `sca_name`, pin `gathering_id`, and keep stewards public.
     *
     * @param int $gatheringId Gathering that owns the row.
     * @param array<string, mixed> $data Submitted form data.
     * @return array<string, mixed>
     */
    public function prepareData(int $gatheringId, array $data): array
    {
        if (!empty($data['member_public_id'])) {
            $member = $this->staffTable->Members->find('byPublicId', [$data['member_public_id']])->first();
            if ($member) {
                $data['member_id'] = $member->id;
            }
            unset($data['member_public_id']);
        }

        if (empty($data['member_id']) && !empty($data['member_sca_name'])) {
            $data['sca_name'] = $data['member_sca_name'];
            unset($data['member_sca_name']);
        }

        // Validation sees the owning gathering; the field whitelist keeps it from being assigned.
        $data['gathering_id'] = $gatheringId;

        if (!empty($data['is_steward'])) {
            $data['show_on_public_page'] = true;
        }

        return $data;
    }

    /**
     * Add a staff row to a gathering.
     *
     * For a new steward linked to a member with no email or phone, the member's contact
     * details are copied only when `$mayCopyMemberContact` returns true for that member
     * (callers pass their `viewPii` authorization check). Without it the steward contact
     * rule reports the missing details as before.
     *
     * @param int $gatheringId Gathering that owns the row.
     * @param array<string, mixed> $data Submitted form data.
     * @param int $actorId Member recorded as creator and modifier.
     * @param \Closure(\App\Model\Entity\Member): bool|null $mayCopyMemberContact Contact-copy authorization check.
     * @return \App\Model\Entity\GatheringStaff Saved entity, or the unsaved entity carrying its errors.
     */
    public function create(
        int $gatheringId,
        array $data,
        int $actorId,
        ?Closure $mayCopyMemberContact = null,
    ): GatheringStaff {
        $staff = $this->staffTable->newEmptyEntity();
        $staff->gathering_id = $gatheringId;
        $staff = $this->staffTable->patchEntity(
            $staff,
            $this->prepareData($gatheringId, $data),
            ['fields' => self::WRITABLE_FIELDS],
        );
        $staff->sort_order = $this->nextSortOrder($gatheringId, (bool)$staff->is_steward);

        if ($mayCopyMemberContact !== null) {
            $this->copyMemberContact($staff, $mayCopyMemberContact);
        }

        $staff->created_by = $actorId;
        $staff->modified_by = $actorId;
        $this->staffTable->save($staff);

        return $staff;
    }

    /**
     * Update a staff row that belongs to the given gathering.
     *
     * @param int $gatheringId Gathering that must own the row.
     * @param int $staffId Staff row ID.
     * @param array<string, mixed> $data Submitted form data.
     * @param int $actorId Member recorded as modifier.
     * @return \App\Model\Entity\GatheringStaff Saved entity, or the unsaved entity carrying its errors.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When the row is missing or belongs elsewhere.
     */
    public function update(int $gatheringId, int $staffId, array $data, int $actorId): GatheringStaff
    {
        $staff = $this->staffTable->patchEntity(
            $this->getOwned($gatheringId, $staffId),
            $this->prepareData($gatheringId, $data),
            ['fields' => self::WRITABLE_FIELDS],
        );
        $staff->modified_by = $actorId;
        $this->staffTable->save($staff);

        return $staff;
    }

    /**
     * Remove a staff row that belongs to the given gathering.
     *
     * @param int $gatheringId Gathering that must own the row.
     * @param int $staffId Staff row ID.
     * @return bool Whether the row was removed.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When the row is missing or belongs elsewhere.
     */
    public function delete(int $gatheringId, int $staffId): bool
    {
        return $this->staffTable->delete($this->getOwned($gatheringId, $staffId));
    }

    /**
     * Load a live staff row only when it belongs to the given gathering.
     *
     * @param int $gatheringId Gathering that must own the row.
     * @param int $staffId Staff row ID.
     * @return \App\Model\Entity\GatheringStaff
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When the row is missing or belongs elsewhere.
     */
    public function getOwned(int $gatheringId, int $staffId): GatheringStaff
    {
        /** @var \App\Model\Entity\GatheringStaff $staff */
        $staff = $this->staffTable->find()
            ->where([
                'GatheringStaff.id' => $staffId,
                'GatheringStaff.gathering_id' => $gatheringId,
            ])
            ->firstOrFail();

        return $staff;
    }

    /**
     * Next sort order: stewards start at 0, other staff at 100, each one past the current maximum.
     *
     * @param int $gatheringId Gathering ID.
     * @param bool $isSteward Whether the row is a steward.
     * @return int
     */
    public function nextSortOrder(int $gatheringId, bool $isSteward): int
    {
        $maxOrder = $this->staffTable->find()
            ->where([
                'gathering_id' => $gatheringId,
                'is_steward' => $isSteward,
            ])
            ->select(['max_order' => 'MAX(sort_order)'])
            ->first();

        if ($maxOrder && isset($maxOrder->max_order)) {
            return (int)$maxOrder->max_order + 1;
        }

        return $isSteward ? self::STEWARD_SORT_START : self::OTHER_SORT_START;
    }

    /**
     * Fill a new member-linked steward's blank contact details before rules run.
     *
     * @param \App\Model\Entity\GatheringStaff $staff New staff entity.
     * @param \Closure(\App\Model\Entity\Member): bool $mayCopyMemberContact Contact-copy authorization check.
     * @return void
     */
    private function copyMemberContact(GatheringStaff $staff, Closure $mayCopyMemberContact): void
    {
        if (
            !$staff->isNew()
            || !$staff->is_steward
            || empty($staff->member_id)
            || !empty($staff->email)
            || !empty($staff->phone)
        ) {
            return;
        }

        // Policy fields match the contact lookup endpoint so viewPii decides on the same data.
        $member = $this->staffTable->Members->find()
            ->select(['id', 'public_id', 'branch_id', 'parent_id', 'birth_month', 'birth_year',
                'sca_name', 'email_address', 'phone_number'])
            ->where(['Members.id' => $staff->member_id])
            ->first();
        if (!$member instanceof Member || !$mayCopyMemberContact($member)) {
            return;
        }

        if (!empty($member->email_address)) {
            $staff->email = $member->email_address;
        }
        if (!empty($member->phone_number)) {
            $staff->phone = $member->phone_number;
        }
    }
}
