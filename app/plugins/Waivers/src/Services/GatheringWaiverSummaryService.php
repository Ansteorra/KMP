<?php
declare(strict_types=1);

namespace Waivers\Services;

use Cake\ORM\Locator\LocatorAwareTrait;

/** Separate uploaded documents, exemptions and still-unfulfilled waiver requirements. */
class GatheringWaiverSummaryService
{
    use LocatorAwareTrait;

    /** Return active lost waiver type IDs per gathering without counting them as uploads. */
    public function getLostTypeIdsByGathering(array $gatheringIds): array
    {
        if ($gatheringIds === []) {
            return [];
        }

        $result = [];
        $losses = $this->fetchTable('Waivers.GatheringWaiverLosses')->find()
            ->select(['gathering_id', 'waiver_type_id'])
            ->where(['gathering_id IN' => $gatheringIds, 'reversed_at IS' => null]);
        foreach ($losses as $loss) {
            $result[(int)$loss->gathering_id][] = (int)$loss->waiver_type_id;
        }

        return $result;
    }

    /**
     * Return required waiver type IDs per gathering from its loaded `gathering_activities`.
     *
     * Gatherings without requirements are omitted. Uses one query for the whole set.
     *
     * @param iterable<\App\Model\Entity\Gathering> $gatherings Gatherings with activities contained
     * @return array<int, array<int>>
     */
    public function getRequiredTypeIdsByGathering(iterable $gatherings): array
    {
        $activityIdsByGathering = [];
        foreach ($gatherings as $gathering) {
            foreach ($gathering->gathering_activities ?? [] as $activity) {
                $activityIdsByGathering[(int)$gathering->id][] = (int)$activity->id;
            }
        }
        if ($activityIdsByGathering === []) {
            return [];
        }

        $typeIdsByActivity = [];
        $activityIds = array_values(array_unique(array_merge(...array_values($activityIdsByGathering))));
        $requirements = $this->fetchTable('Waivers.GatheringActivityWaivers')->find()
            ->select(['gathering_activity_id', 'waiver_type_id'])
            ->where(['gathering_activity_id IN' => $activityIds, 'deleted IS' => null])
            ->distinct(['gathering_activity_id', 'waiver_type_id'])
            ->disableHydration();
        foreach ($requirements as $row) {
            $typeIdsByActivity[(int)$row['gathering_activity_id']][] = (int)$row['waiver_type_id'];
        }

        $result = [];
        foreach ($activityIdsByGathering as $gatheringId => $activityIds) {
            $typeIds = [];
            foreach ($activityIds as $activityId) {
                $typeIds += array_flip($typeIdsByActivity[$activityId] ?? []);
            }
            if ($typeIds !== []) {
                $result[$gatheringId] = array_keys($typeIds);
            }
        }

        return $result;
    }

    /**
     * Set `missing_waiver_count`, `missing_waiver_names` and `is_waiver_complete` on each gathering.
     *
     * Valid (not deleted or declined) submissions and active loss reports satisfy a requirement.
     * Uses a fixed number of queries regardless of how many gatherings are passed.
     *
     * @param iterable<\App\Model\Entity\Gathering> $gatherings Gatherings with activities contained
     * @return void
     */
    public function applyMissingWaiverStatus(iterable $gatherings): void
    {
        $requiredByGathering = $this->getRequiredTypeIdsByGathering($gatherings);
        $gatheringIds = array_keys($requiredByGathering);
        $submittedByGathering = [];
        if ($gatheringIds !== []) {
            $submissions = $this->fetchTable('Waivers.GatheringWaivers')->find()
                ->select(['gathering_id', 'waiver_type_id'])
                ->where(['gathering_id IN' => $gatheringIds, 'deleted IS' => null, 'declined_at IS' => null])
                ->distinct(['gathering_id', 'waiver_type_id'])
                ->disableHydration();
            foreach ($submissions as $row) {
                $submittedByGathering[(int)$row['gathering_id']][] = (int)$row['waiver_type_id'];
            }
        }
        $lostByGathering = $this->getLostTypeIdsByGathering($gatheringIds);

        $missingByGathering = [];
        foreach ($requiredByGathering as $gatheringId => $requiredTypeIds) {
            $missing = array_diff(
                $requiredTypeIds,
                $submittedByGathering[$gatheringId] ?? [],
                $lostByGathering[$gatheringId] ?? [],
            );
            if ($missing !== []) {
                $missingByGathering[$gatheringId] = array_flip($missing);
            }
        }
        $typeNames = [];
        if ($missingByGathering !== []) {
            $typeNames = $this->fetchTable('Waivers.WaiverTypes')->find()
                ->select(['id', 'name'])
                ->where(['id IN' => array_keys(array_replace(...array_values($missingByGathering)))])
                ->orderBy(['name' => 'ASC'])
                ->disableHydration()
                ->all()
                ->combine('id', 'name')
                ->toArray();
        }

        foreach ($gatherings as $gathering) {
            $missing = $missingByGathering[(int)$gathering->id] ?? [];
            $gathering->missing_waiver_count = count($missing);
            $gathering->missing_waiver_names = array_values(array_intersect_key($typeNames, $missing));
            $gathering->is_waiver_complete = $missing === [];
        }
    }

    /** Count valid submissions and identify types needing a synthetic summary row. */
    public function summarize(int $gatheringId, array $requiredWaiverTypes): array
    {
        $countsMap = [];
        $exemptionCounts = [];
        $submittedTypeIds = [];
        $waivers = $this->fetchTable('Waivers.GatheringWaivers')->find()
            ->select(['waiver_type_id', 'is_exemption', 'declined_at'])
            ->where(['gathering_id' => $gatheringId]);
        foreach ($waivers as $waiver) {
            $id = $waiver->waiver_type_id;
            $submittedTypeIds[$id] = true;
            if ($waiver->declined_at !== null) {
                continue;
            }
            if ($waiver->is_exemption) {
                $exemptionCounts[$id] = ($exemptionCounts[$id] ?? 0) + 1;
            } else {
                $countsMap[$id] = ($countsMap[$id] ?? 0) + 1;
            }
        }
        $pendingWaiverTypes = [];
        foreach ($requiredWaiverTypes as $requirement) {
            $id = $requirement->waiver_type_id;
            if (!isset($submittedTypeIds[$id])) {
                $pendingWaiverTypes[] = $requirement->waiver_type;
            }
        }

        return compact('countsMap', 'exemptionCounts', 'pendingWaiverTypes');
    }
}
