<?php
declare(strict_types=1);

namespace App\Services;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\Gathering;
use App\Policy\GatheringActivityPolicy;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Builds hosting-group, gathering-type, activity and website choices for gathering create forms.
 *
 * Choices are evaluated per hosting group with one catalogue rule read; saves still reauthorize.
 */
class GatheringFormOptionsService
{
    use LocatorAwareTrait;

    private ?GatheringActivityPolicy $activityPolicy = null;

    /**
     * Hosting groups where the actor may create gatherings.
     *
     * @param \App\KMP\KmpIdentityInterface $user Actor.
     * @return array<int, string> Branch names keyed by ID.
     */
    public function creatableBranches(KmpIdentityInterface $user): array
    {
        $branches = ReferenceCatalogue::branches();
        $branchIds = $user->getBranchIdsForAction('add', 'Gatherings');
        if ($branchIds !== null) {
            $branches = array_intersect_key($branches, array_fill_keys($branchIds, true));
        }

        return $branches;
    }

    /**
     * Pre-fill the hosting group only when the actor has exactly one choice.
     *
     * @param array<int, string> $branches Creatable branches.
     * @return int|null
     */
    public function defaultBranchId(array $branches): ?int
    {
        return count($branches) === 1 ? (int)array_key_first($branches) : null;
    }

    /**
     * Activity IDs the actor may assign in each hosting group.
     *
     * Unsaved candidates have no event delegations, so native catalogue rules decide. Pass the persisted
     * gathering to evaluate its own branch with delegations included.
     *
     * @param \App\KMP\KmpIdentityInterface $user Actor.
     * @param array<int> $branchIds Hosting groups to evaluate.
     * @param array<\App\Model\Entity\GatheringActivity> $activities Catalogue activities.
     * @param \App\Model\Entity\Gathering|null $existing Persisted gathering for a rerun.
     * @return array<int, list<int>> Assignable activity IDs keyed by branch ID.
     */
    public function assignableActivityIdsByBranch(
        KmpIdentityInterface $user,
        array $branchIds,
        array $activities,
        ?Gathering $existing = null,
    ): array {
        $allIds = array_map(static fn($activity): int => (int)$activity->id, $activities);
        $byBranch = [];
        if ($user->isSuperUser()) {
            foreach ($branchIds as $branchId) {
                $byBranch[(int)$branchId] = $allIds;
            }

            return $byBranch;
        }
        foreach ($branchIds as $branchId) {
            $branchId = (int)$branchId;
            if ($existing !== null && (int)$existing->branch_id === $branchId) {
                $candidate = $existing;
            } else {
                $candidate = $this->fetchTable('Gatherings')->newEmptyEntity();
                $candidate->branch_id = $branchId;
            }
            $byBranch[$branchId] = [];
            foreach ($activities as $activity) {
                $allowed = $candidate === $existing
                    ? $this->activityPolicy()->canAssign($user, $activity, $candidate)
                    : $this->activityPolicy()->canAssignNatively($user, $activity, $candidate);
                if ($allowed) {
                    $byBranch[$branchId][] = (int)$activity->id;
                }
            }
        }

        return $byBranch;
    }

    /**
     * Gathering types whose template activities the actor may assign, per hosting group.
     *
     * @param array<\App\Model\Entity\GatheringType> $types Types with their template activities.
     * @param array<int, list<int>> $assignableByBranch Output of assignableActivityIdsByBranch().
     * @return array<int, list<array{value: int, text: string, data-description: string}>>
     */
    public function typesByBranch(array $types, array $assignableByBranch): array
    {
        $byBranch = [];
        foreach ($assignableByBranch as $branchId => $activityIds) {
            $allowed = array_fill_keys($activityIds, true);
            $byBranch[$branchId] = [];
            foreach ($types as $type) {
                foreach ($type->gathering_activities ?? [] as $activity) {
                    if (!isset($allowed[(int)$activity->id])) {
                        continue 2;
                    }
                }
                $byBranch[$branchId][] = [
                    'value' => (int)$type->id,
                    'text' => (string)$type->name,
                    'data-description' => (string)($type->description ?? ''),
                ];
            }
        }

        return $byBranch;
    }

    /**
     * Template activities each type attaches, with whether the type requires them.
     *
     * @param array<\App\Model\Entity\GatheringType> $types Types with their template activities.
     * @return array<int, list<array{id: int, required: bool}>>
     */
    public function templateActivitiesByType(array $types): array
    {
        $byType = [];
        foreach ($types as $type) {
            $byType[(int)$type->id] = [];
            foreach ($type->gathering_activities ?? [] as $activity) {
                $byType[(int)$type->id][] = [
                    'id' => (int)$activity->id,
                    'required' => (bool)($activity->_joinData->not_removable ?? false),
                ];
            }
        }

        return $byType;
    }

    /**
     * Each hosting group's own website, for the calendar link default.
     *
     * @param array<int> $branchIds Hosting groups.
     * @return array<int, string> Website URLs keyed by branch ID; groups without one are omitted.
     */
    public function websitesByBranch(array $branchIds): array
    {
        if ($branchIds === []) {
            return [];
        }
        $websites = [];
        $branches = $this->fetchTable('Branches')->find()
            ->select(['id', 'links'])
            ->where(['Branches.id IN' => array_map('intval', $branchIds)])
            ->all();
        foreach ($branches as $branch) {
            $website = $branch->eventWebsite();
            if ($website !== null) {
                $websites[(int)$branch->id] = $website;
            }
        }

        return $websites;
    }

    /** One policy instance shares its catalogue rule map across every hosting group. */
    private function activityPolicy(): GatheringActivityPolicy
    {
        return $this->activityPolicy ??= new GatheringActivityPolicy();
    }
}
