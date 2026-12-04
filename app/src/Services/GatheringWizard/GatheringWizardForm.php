<?php
declare(strict_types=1);

namespace App\Services\GatheringWizard;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\Gathering;
use App\Policy\GatheringPolicy;
use App\Services\GatheringActivityAuthorizationService;
use App\Services\GatheringScheduleService;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Builds Guided Setup rows from stored records and posted values, with lock reasons.
 *
 * Stored rows carry their `modified` stamp and a fingerprint of their editable values so the
 * save can skip unchanged rows and detect edits made elsewhere.
 */
class GatheringWizardForm
{
    use LocatorAwareTrait;

    /**
     * Staff rows: stored staff overlaid with posted values, then posted new rows.
     *
     * @param \App\Model\Entity\Gathering|null $existing Persisted gathering for a rerun.
     * @param array<string, mixed> $posted Posted staff rows.
     * @return list<array<string, mixed>>
     */
    public function staffRows(?Gathering $existing, array $posted): array
    {
        $rows = [];
        if ($existing !== null) {
            // Member-linked rows take their name from the member, so load it for `display_name`.
            $stored = $this->fetchTable('GatheringStaff')->find()
                ->contain(['Members' => fn($query) => $query->select(['Members.id', 'Members.sca_name'])])
                ->where(['GatheringStaff.gathering_id' => $existing->id])
                ->orderBy([
                    'GatheringStaff.is_steward' => 'DESC',
                    'GatheringStaff.sort_order' => 'ASC',
                    'GatheringStaff.id' => 'ASC',
                ])
                ->all();
            foreach ($stored as $staff) {
                $values = GatheringWizardService::staffValues($staff->toArray());
                $key = (string)$staff->id;
                $postedRow = (array)($posted[$key] ?? []);
                $rows[] = [
                    'key' => $key,
                    'id' => (int)$staff->id,
                    'modified' => $this->stamp($staff->modified),
                    'fingerprint' => GatheringWizardService::fingerprint($values),
                    'name' => (string)$staff->display_name,
                    'is_member' => $staff->member_id !== null,
                    'removed' => filter_var($postedRow['removed'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'values' => $postedRow !== [] ? GatheringWizardService::staffValues($postedRow) : $values,
                ];
                unset($posted[$key]);
            }
        }
        foreach ($posted as $key => $postedRow) {
            if (!is_array($postedRow) || !empty($postedRow['id']) || !str_starts_with((string)$key, 'n')) {
                continue;
            }
            $rows[] = [
                'key' => (string)$key,
                'id' => null,
                'name' => trim((string)($postedRow['member_sca_name'] ?? '')),
                'member_public_id' => trim((string)($postedRow['member_public_id'] ?? '')),
                'member_sca_name' => trim((string)($postedRow['member_sca_name'] ?? '')),
                'removed' => false,
                'values' => GatheringWizardService::staffValues($postedRow),
            ];
        }

        return $rows;
    }

    /**
     * One row per catalogue activity with its selection, description and locks.
     *
     * @param \App\Model\Entity\Gathering|null $existing Persisted gathering for a rerun.
     * @param array<\App\Model\Entity\GatheringActivity> $catalogue Activity catalogue.
     * @param array<string, mixed>|null $posted Posted activity rows, or null on first render.
     * @param \App\KMP\KmpIdentityInterface $identity Request identity.
     * @return list<array<string, mixed>>
     */
    public function activityRows(
        ?Gathering $existing,
        array $catalogue,
        ?array $posted,
        KmpIdentityInterface $identity,
    ): array {
        $links = [];
        $placedActivityIds = [];
        $authorization = new GatheringActivityAuthorizationService();
        if ($existing !== null) {
            $links = $this->fetchTable('GatheringsGatheringActivities')->find()
                ->where(['gathering_id' => $existing->id])
                ->all()
                ->indexBy('gathering_activity_id')
                ->toArray();
            $schedule = new GatheringScheduleService();
            $entries = $this->fetchTable('GatheringScheduledActivities')->find()
                ->where(['gathering_id' => $existing->id, 'gathering_activity_id IS NOT' => null])
                ->all();
            foreach ($entries as $entry) {
                if ($schedule->hasCourtPlacements((int)$entry->id)) {
                    $placedActivityIds[(int)$entry->gathering_activity_id] = true;
                }
            }
        }
        $rows = [];
        foreach ($catalogue as $activity) {
            $activityId = (int)$activity->id;
            $link = $links[$activityId] ?? null;
            $postedRow = $posted[(string)$activityId] ?? null;
            $lock = null;
            if ($link !== null && $link->not_removable) {
                $lock = __('Required by the gathering type.');
            } elseif (isset($placedActivityIds[$activityId])) {
                $lock = __('Award court placements use this activity\'s schedule.');
            } elseif ($link !== null && !$authorization->canAssign($identity, $activity, $existing)) {
                $lock = __('You are not authorized to change this activity.');
            } elseif (
                $link !== null
                && !$authorization->canRemoveActivityWithWaivers($identity, $existing, $activityId)
            ) {
                $lock = __('Submitted waivers depend on this activity.');
            }
            $storedDescription = (string)($link->custom_description ?? '');
            $rows[] = [
                'id' => $activityId,
                'name' => (string)$activity->name,
                'default_description' => (string)($activity->description ?? ''),
                'linked' => $link !== null,
                'selected' => $postedRow !== null
                    ? filter_var($postedRow['selected'] ?? false, FILTER_VALIDATE_BOOLEAN)
                    : $link !== null,
                'custom_description' => $postedRow !== null
                    ? trim((string)($postedRow['custom_description'] ?? ''))
                    : $storedDescription,
                'lock' => $lock,
            ];
        }

        return $rows;
    }

    /**
     * Schedule rows in the gathering's wall-clock time, stored entries first, then posted additions.
     *
     * @param \App\Model\Entity\Gathering|null $existing Persisted gathering for a rerun.
     * @param string $timezone Timezone the stored entries are shown in.
     * @param array<string, mixed> $posted Posted schedule rows.
     * @param \App\KMP\KmpIdentityInterface $identity Request identity.
     * @return list<array<string, mixed>>
     */
    public function scheduleRows(
        ?Gathering $existing,
        string $timezone,
        array $posted,
        KmpIdentityInterface $identity,
    ): array {
        $rows = [];
        if ($existing !== null) {
            $schedule = new GatheringScheduleService();
            $policy = new GatheringPolicy();
            $entries = $this->fetchTable('GatheringScheduledActivities')->find()
                ->where(['gathering_id' => $existing->id])
                ->orderBy(['start_datetime' => 'ASC', 'id' => 'ASC'])
                ->all();
            foreach ($entries as $entry) {
                $values = GatheringWizardService::scheduleValuesFromEntity($entry, $timezone);
                $key = (string)$entry->id;
                $postedRow = (array)($posted[$key] ?? []);
                $canManage = $identity->isSuperUser()
                    || $policy->canEditScheduledActivity($identity, $existing, $entry);
                $rows[] = [
                    'key' => $key,
                    'id' => (int)$entry->id,
                    'modified' => $this->stamp($entry->modified),
                    'fingerprint' => GatheringWizardService::fingerprint($values),
                    'placed' => $schedule->hasCourtPlacements((int)$entry->id),
                    'readOnly' => $canManage ? null : __('You are not authorized to change this schedule entry.'),
                    'removed' => filter_var($postedRow['removed'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'values' => $postedRow !== [] && $canManage
                        ? GatheringWizardService::scheduleValues($postedRow)
                        : $values,
                ];
                unset($posted[$key]);
            }
        }
        foreach ($posted as $key => $postedRow) {
            if (!is_array($postedRow) || !empty($postedRow['id']) || !str_starts_with((string)$key, 'n')) {
                continue;
            }
            $rows[] = [
                'key' => (string)$key,
                'id' => null,
                'placed' => false,
                'readOnly' => null,
                'removed' => false,
                'values' => GatheringWizardService::scheduleValues($postedRow),
            ];
        }

        return $rows;
    }

    /**
     * The website choice a gathering currently represents.
     *
     * @param \App\Model\Entity\Gathering $gathering Gathering.
     * @return string external, kmp or none
     */
    public function destinationFor(Gathering $gathering): string
    {
        if (trim((string)$gathering->website_url) !== '') {
            return 'external';
        }

        return $gathering->public_page_enabled ? 'kmp' : 'none';
    }

    /**
     * Format a `modified` stamp the way the save compares it.
     *
     * @param mixed $modified Stored value.
     * @return string
     */
    private function stamp(mixed $modified): string
    {
        return $modified instanceof DateTime ? $modified->format('Y-m-d H:i:s') : (string)$modified;
    }
}
