<?php
declare(strict_types=1);

namespace App\Services;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\Gathering;
use App\Model\Entity\GatheringActivity;
use App\Model\Entity\Member;
use App\Policy\GatheringActivityPolicy;
use App\Policy\GatheringPolicy;
use Cake\Http\Exception\ForbiddenException;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Rechecks live event activity authority inside mutation transactions.
 *
 * One instance memoizes the actor and catalogue rules, so a batch operation shares one permission load.
 */
class GatheringActivityAuthorizationService
{
    use LocatorAwareTrait;

    /**
     * @var array<int, \App\Model\Entity\Member>
     */
    private array $actors = [];

    private ?GatheringActivityPolicy $activityPolicy = null;

    /** Reload persisted context; callers hold the transaction through their write. */
    public function assertActivity(int $gatheringId, int $activityId, int $actorId): Gathering
    {
        $gathering = $this->fetchTable('Gatherings')->get($gatheringId);
        $activity = $this->fetchTable('GatheringActivities')->get($activityId);
        $this->assertAssignable($this->actor($actorId), $activity, $gathering);

        return $gathering;
    }

    /** Validate both typed activity ownership and the editor-only Other schedule path. */
    public function assertSchedule(int $gatheringId, array $data, int $actorId): Gathering
    {
        if (filter_var($data['is_other'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $gathering = $this->fetchTable('Gatherings')->get($gatheringId);
            $actor = $this->actor($actorId);
            if (!$actor->isSuperUser() && !(new GatheringPolicy())->canEdit($actor, $gathering)) {
                throw new ForbiddenException(__('You are not authorized to schedule Other activities.'));
            }

            return $gathering;
        }
        $activityId = (int)($data['gathering_activity_id'] ?? 0);
        $gathering = $this->assertActivity($gatheringId, $activityId, $actorId);
        if (
            !$this->fetchTable('GatheringsGatheringActivities')->exists([
                'gathering_id' => $gatheringId, 'gathering_activity_id' => $activityId,
            ])
        ) {
            throw new ForbiddenException(__('Only activities attached to this gathering may be scheduled.'));
        }

        return $gathering;
    }

    /** Both the stored schedule row and any replacement activity must be authorized. */
    public function assertScheduledOwner(int $gatheringId, int $scheduledId, int $actorId): void
    {
        $gathering = $this->fetchTable('Gatherings')->get($gatheringId);
        $scheduled = $this->fetchTable('GatheringScheduledActivities')->get($scheduledId);
        $actor = $this->actor($actorId);
        if (
            (int)$scheduled->gathering_id !== $gatheringId
            || (!$actor->isSuperUser()
                && !(new GatheringPolicy())->canEditScheduledActivity($actor, $gathering, $scheduled))
        ) {
            throw new ForbiddenException(__('You are not authorized to manage this scheduled activity.'));
        }
    }

    /**
     * Check automatic template assignments and copied activities for a create, type change, or move.
     *
     * A moved gathering must be assignable in both its original and destination branch.
     *
     * @param \App\KMP\KmpIdentityInterface $actor Actual operator.
     * @param \App\Model\Entity\Gathering $gathering Gathering with its proposed branch and type.
     * @param array<int> $additionalIds Extra activity IDs the operation will attach.
     * @param bool $includeTemplate Whether the type's template activities will be attached.
     * @return void
     * @throws \Cake\Http\Exception\ForbiddenException When any activity is not assignable.
     */
    public function assertTemplateActivities(
        KmpIdentityInterface $actor,
        Gathering $gathering,
        array $additionalIds = [],
        bool $includeTemplate = true,
    ): void {
        $ids = $includeTemplate ? $this->fetchTable('GatheringTypeGatheringActivities')->find()
            ->where(['gathering_type_id' => $gathering->gathering_type_id])
            ->all()->extract('gathering_activity_id')->toList() : [];
        if (!$gathering->isNew()) {
            $ids = array_merge($ids, $this->fetchTable('GatheringsGatheringActivities')->find()
                ->where(['gathering_id' => $gathering->id])->all()->extract('gathering_activity_id')->toList());
        }
        $original = null;
        if (!$gathering->isNew() && $gathering->isDirty('branch_id')) {
            $original = clone $gathering;
            $original->branch_id = $gathering->getOriginal('branch_id');
        }
        $activities = $this->fetchTable('GatheringActivities');
        foreach (array_unique(array_map('intval', array_merge($ids, $additionalIds))) as $activityId) {
            $activity = $activities->get($activityId);
            $this->assertAssignable($actor, $activity, $gathering);
            if ($original !== null) {
                $this->assertAssignable($actor, $activity, $original);
            }
        }
    }

    /**
     * Whether removing an activity keeps every submitted waiver supported.
     *
     * Evaluate immediately before each unlink so a batch sees the effect of earlier removals.
     *
     * @param \App\KMP\KmpIdentityInterface $actor Request identity able to run policy checks.
     * @param \App\Model\Entity\Gathering $gathering Parent gathering.
     * @param int $activityId Activity being removed.
     * @return bool
     */
    public function canRemoveActivityWithWaivers(
        KmpIdentityInterface $actor,
        Gathering $gathering,
        int $activityId,
    ): bool {
        if (!(new GatheringActivityService())->hasUploadedWaivers((int)$gathering->id)) {
            return true;
        }
        $waiverAuthorization = $this->fetchTable('Waivers.GatheringWaivers')->newEmptyEntity();
        $waiverAuthorization->gathering_id = $gathering->id;
        $waiverAuthorization->gathering = $gathering;

        return $actor->checkCan('removeGatheringActivity', $waiverAuthorization, $activityId);
    }

    /**
     * Whether the actor may assign the activity at the gathering, including unsaved candidates.
     *
     * @param \App\KMP\KmpIdentityInterface $actor Actual operator.
     * @param \App\Model\Entity\GatheringActivity $activity Catalogue activity.
     * @param \App\Model\Entity\Gathering $gathering Gathering with a branch.
     * @return bool
     */
    public function canAssign(KmpIdentityInterface $actor, GatheringActivity $activity, Gathering $gathering): bool
    {
        return $this->activityPolicy()->canAssign($actor, $activity, $gathering);
    }

    /** Throw the shared denial when the actor cannot assign the activity. */
    private function assertAssignable(
        KmpIdentityInterface $actor,
        GatheringActivity $activity,
        Gathering $gathering,
    ): void {
        if (!$this->canAssign($actor, $activity, $gathering)) {
            throw new ForbiddenException(__('You are not authorized to manage this activity at this gathering.'));
        }
    }

    /** Load each operator once per batch. */
    private function actor(int $actorId): Member
    {
        return $this->actors[$actorId] ??= $this->fetchTable('Members')->get($actorId);
    }

    /** One policy instance shares its catalogue rule map across the batch. */
    private function activityPolicy(): GatheringActivityPolicy
    {
        return $this->activityPolicy ??= new GatheringActivityPolicy();
    }
}
