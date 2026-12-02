<?php
declare(strict_types=1);

namespace App\Services;

use App\KMP\TimezoneHelper;
use App\Model\Entity\Gathering;
use App\Services\ActionItems\ActionItemService;
use Awards\Model\Entity\Bestowal;
use Cake\ORM\Locator\LocatorAwareTrait;
use RuntimeException;

/**
 * Manages scheduled activity CRUD for gatherings.
 *
 * Handles creation, editing, and deletion of GatheringScheduledActivity records
 * with timezone conversion from user/gathering timezone to UTC.
 */
class GatheringScheduleService
{
    use LocatorAwareTrait;

    private const INPUT_FIELDS = ['gathering_activity_id', 'start_datetime', 'end_datetime', 'duration_minutes',
        'has_end_time', 'display_title', 'description', 'pre_register', 'is_other'];

    /**
     * @param \App\Services\GatheringActivityAuthorizationService|null $authorization Shared batch authority checker.
     */
    public function __construct(private ?GatheringActivityAuthorizationService $authorization = null)
    {
    }

    /**
     * Prepare request data for a scheduled activity: timezone conversion,
     * duration selection and activity flags.
     *
     * @param array $data Raw request data
     * @param \App\Model\Entity\Gathering $gathering The parent gathering
     * @param mixed $identity Authenticated user identity
     * @return array Processed data ready for entity patching
     */
    public function prepareData(array $data, Gathering $gathering, mixed $identity): array
    {
        $timezone = TimezoneHelper::getGatheringTimezone($gathering, $identity);

        if (!empty($data['start_datetime'])) {
            $data['start_datetime'] = TimezoneHelper::toUtc($data['start_datetime'], $timezone);
        }
        if (!empty($data['end_datetime'])) {
            $data['end_datetime'] = TimezoneHelper::toUtc($data['end_datetime'], $timezone);
        }

        if (isset($data['duration_minutes']) && $data['duration_minutes'] !== 'existing') {
            $data['has_end_time'] = $data['duration_minutes'] !== 'other';
            $data['end_datetime'] = $data['has_end_time'] && !empty($data['start_datetime'])
                ? $data['start_datetime']->addMinutes((int)$data['duration_minutes'])
                : null;
        }

        $data['is_other'] = filter_var($data['is_other'] ?? false, FILTER_VALIDATE_BOOLEAN);
        // Handle "other" checkbox
        if (!empty($data['is_other'])) {
            $data['gathering_activity_id'] = null;
        }

        // Open-ended entries have no stored end time.
        if (empty($data['has_end_time'])) {
            $data['end_datetime'] = null;
        }

        return $data;
    }

    /**
     * Create a new scheduled activity for a gathering.
     *
     * @param array $data Request data (already containing gathering_id and created_by)
     * @param \App\Model\Entity\Gathering $gathering The parent gathering
     * @param mixed $identity Authenticated user identity
     * @return array{success: bool, message: string, data?: \App\Model\Entity\GatheringScheduledActivity, errors?: array}
     */
    public function add(array $data, Gathering $gathering, mixed $identity): array
    {
        return $this->withScheduleTransaction(
            function () use ($data, $gathering, $identity): array {
                $current = $this->authorization()->assertSchedule(
                    (int)$gathering->id,
                    $data,
                    (int)$identity->getIdentifier(),
                );

                return $this->createScheduledActivity($data, $current, $identity);
            },
        );
    }

    /** Persist an event schedule entry inside its authorization transaction. */
    private function createScheduledActivity(array $data, Gathering $gathering, mixed $identity): array
    {
        $data = array_intersect_key($data, array_flip(self::INPUT_FIELDS));
        if (!$this->validDuration($data)) {
            return ['success' => false, 'message' => __('Choose a duration from 15 minutes to 4 hours, or Other.')];
        }
        $data['gathering_id'] = $gathering->id;
        $data['created_by'] = $identity->id;

        $data = $this->prepareData($data, $gathering, $identity);

        $table = $this->fetchTable('GatheringScheduledActivities');
        $entity = $table->newEmptyEntity();
        $entity = $table->patchEntity($entity, $data);

        if ($table->save($entity)) {
            return [
                'success' => true,
                'message' => __('Scheduled activity added successfully.'),
                'data' => $entity,
            ];
        }

        return [
            'success' => false,
            'message' => __('Could not add scheduled activity.'),
            'errors' => $this->flattenErrors($entity->getErrors()),
            'entity' => $entity,
        ];
    }

    /**
     * Update an existing scheduled activity.
     *
     * @param int $scheduledActivityId Scheduled activity id
     * @param array $data Request data
     * @param \App\Model\Entity\Gathering $gathering The parent gathering
     * @param mixed $identity Authenticated user identity
     * @return array{success: bool, message: string, data?: \App\Model\Entity\GatheringScheduledActivity, errors?: array, invalidOwner?: bool}
     */
    public function edit(
        int $scheduledActivityId,
        array $data,
        Gathering $gathering,
        mixed $identity,
    ): array {
        return $this->withScheduleTransaction(
            function () use ($scheduledActivityId, $data, $gathering, $identity): array {
                $authority = $this->authorization();
                $actorId = (int)$identity->getIdentifier();
                $authority->assertScheduledOwner((int)$gathering->id, $scheduledActivityId, $actorId);
                $scheduled = $this->fetchTable('GatheringScheduledActivities')->get($scheduledActivityId);
                $current = $authority->assertSchedule((int)$gathering->id, $data + [
                    'gathering_activity_id' => $scheduled->gathering_activity_id,
                    'is_other' => $scheduled->is_other,
                ], $actorId);

                return $this->updateScheduledActivity($scheduledActivityId, $data, $current, $identity);
            },
        );
    }

    /** Persist an edit only after authorizing both the stored activity and replacement. */
    private function updateScheduledActivity(
        int $scheduledActivityId,
        array $data,
        Gathering $gathering,
        mixed $identity,
    ): array {
        $table = $this->fetchTable('GatheringScheduledActivities');
        $entity = $table->get($scheduledActivityId);

        // Verify ownership
        if ($entity->gathering_id != $gathering->id) {
            return [
                'success' => false,
                'message' => __('Invalid scheduled activity.'),
                'invalidOwner' => true,
            ];
        }

        if (!$this->validDuration($data, true)) {
            return ['success' => false, 'message' => __('Choose a duration from 15 minutes to 4 hours, or Other.')];
        }
        $data = array_intersect_key($data, array_flip(self::INPUT_FIELDS));
        $data['gathering_id'] = $gathering->id;
        $data['modified_by'] = $identity->id;
        $data += ['is_other' => $entity->is_other, 'gathering_activity_id' => $entity->gathering_activity_id];
        $data = $this->prepareData($data, $gathering, $identity);
        if (($data['duration_minutes'] ?? null) === 'existing') {
            $data['end_datetime'] = $entity->end_datetime;
            $data['has_end_time'] = $entity->has_end_time;
        }

        $entity = $table->patchEntity($entity, $data);

        if ($table->save($entity)) {
            return [
                'success' => true,
                'message' => __('Scheduled activity updated successfully.'),
                'data' => $entity,
            ];
        }

        return [
            'success' => false,
            'message' => __('Could not update scheduled activity.'),
            'errors' => $this->flattenErrors($entity->getErrors()),
            'entity' => $entity,
        ];
    }

    /**
     * Accept the duration picker while retaining compatibility with existing datetime clients.
     *
     * @param array $data Submitted fields.
     * @param bool $editing Whether an existing end time can be retained.
     * @return bool
     */
    private function validDuration(array $data, bool $editing = false): bool
    {
        if (!array_key_exists('duration_minutes', $data)) {
            return true;
        }
        $allowed = array_map('strval', range(15, 240, 15));
        $allowed[] = 'other';
        if ($editing) {
            $allowed[] = 'existing';
        }

        return is_scalar($data['duration_minutes'])
            && in_array((string)$data['duration_minutes'], $allowed, true);
    }

    /**
     * Delete a scheduled activity, verifying it belongs to the given gathering.
     *
     * @param int $scheduledActivityId Scheduled activity id
     * @param \App\Model\Entity\Gathering $gathering The parent gathering
     * @param mixed $identity Actual operator; null is reserved for trusted internal callers.
     * @return array{success: bool, message: string, invalidOwner?: bool}
     */
    public function delete(int $scheduledActivityId, Gathering $gathering, mixed $identity = null): array
    {
        return $this->withScheduleTransaction(
            function () use ($scheduledActivityId, $gathering, $identity): array {
                if ($identity !== null) {
                    $this->authorization()->assertScheduledOwner(
                        (int)$gathering->id,
                        $scheduledActivityId,
                        (int)$identity->getIdentifier(),
                    );
                }

                return $this->deleteScheduledActivity($scheduledActivityId, $gathering);
            },
        );
    }

    /** Release court placement before removing an authorized schedule row. */
    private function deleteScheduledActivity(int $scheduledActivityId, Gathering $gathering): array
    {
        $table = $this->fetchTable('GatheringScheduledActivities');
        $entity = $table->get($scheduledActivityId);

        if ($entity->gathering_id != $gathering->id) {
            return [
                'success' => false,
                'message' => __('Invalid scheduled activity.'),
                'invalidOwner' => true,
            ];
        }

        $deleted = $table->getConnection()->transactional(
            function () use ($table, $entity, $scheduledActivityId): bool {
                $this->releaseCourtAssignments($scheduledActivityId);

                return (bool)$table->delete($entity);
            },
        );

        if ($deleted) {
            return [
                'success' => true,
                'message' => __('Scheduled activity deleted successfully.'),
            ];
        }

        return [
            'success' => false,
            'message' => __('Could not delete scheduled activity. Please try again.'),
        ];
    }

    /**
     * Whether award court work references a scheduled activity.
     *
     * @param int $scheduledActivityId Scheduled gathering activity ID.
     * @return bool
     */
    public function hasCourtPlacements(int $scheduledActivityId): bool
    {
        $condition = ['gathering_scheduled_activity_id' => $scheduledActivityId];

        return $this->fetchTable('Awards.Bestowals')->exists($condition)
            || $this->fetchTable('Awards.CourtAgendaSegments')->exists($condition);
    }

    /**
     * Delete a schedule entry inside the caller's transaction only when no court work depends on it.
     *
     * The row is locked first: placements need a key-share lock on it, so none can appear before the delete.
     * Unlike delete(), this never releases bestowal or agenda placements.
     *
     * @param int $scheduledActivityId Scheduled gathering activity ID.
     * @param int $gatheringId Expected parent gathering ID.
     * @param int $actorId Actual operator.
     * @return array{success: bool, message: string}
     */
    public function deleteUnplaced(int $scheduledActivityId, int $gatheringId, int $actorId): array
    {
        $table = $this->fetchTable('GatheringScheduledActivities');
        $entity = $table->find()
            ->where(['GatheringScheduledActivities.id' => $scheduledActivityId])
            ->epilog('FOR UPDATE')
            ->first();
        if ($entity === null || (int)$entity->gathering_id !== $gatheringId) {
            return ['success' => false, 'message' => __('Invalid scheduled activity.')];
        }
        $this->authorization()->assertScheduledOwner($gatheringId, $scheduledActivityId, $actorId);
        if ($this->hasCourtPlacements($scheduledActivityId)) {
            return [
                'success' => false,
                'message' => __('Court placements use this schedule entry, so it cannot be removed here.'),
            ];
        }
        if (!$table->delete($entity)) {
            return ['success' => false, 'message' => __('Could not delete scheduled activity. Please try again.')];
        }

        return ['success' => true, 'message' => __('Scheduled activity deleted successfully.')];
    }

    /** Use the caller's shared checker so batch writes load permissions once. */
    private function authorization(): GatheringActivityAuthorizationService
    {
        return $this->authorization ??= new GatheringActivityAuthorizationService();
    }

    /** Validation failures must roll back the authorization transaction instead of attempting a commit. */
    private function withScheduleTransaction(callable $operation): array
    {
        $result = [];
        $this->fetchTable('GatheringScheduledActivities')->getConnection()->transactional(
            function () use ($operation, &$result): bool {
                $result = $operation();

                return (bool)$result['success'];
            },
        );

        return $result;
    }

    /**
     * Clear award court assignments that depend on a scheduled activity being deleted.
     *
     * @param int $scheduledActivityId Scheduled gathering activity ID.
     * @return void
     */
    private function releaseCourtAssignments(int $scheduledActivityId): void
    {
        $bestowals = $this->fetchTable('Awards.Bestowals');
        $affectedRows = $bestowals->find()
            ->select(['id', 'gathering_id', 'member_id'])
            ->where(['gathering_scheduled_activity_id' => $scheduledActivityId])
            ->enableHydration(false)
            ->all();
        $affectedBestowalIds = [];
        $invalidations = [];
        foreach ($affectedRows as $row) {
            $affectedBestowalIds[] = (int)$row['id'];
            if (TurboConfig::liveEnabled()) {
                $previous = $bestowals->newEmptyEntity()->patch($row, ['guard' => false]);
                $invalidations += UiUpdateRegistry::changes($bestowals, $previous);
            }
        }

        $bestowals->updateAll(
            [
                'gathering_scheduled_activity_id' => null,
                'roaming_court' => false,
            ],
            ['gathering_scheduled_activity_id' => $scheduledActivityId],
        );
        // updateAll bypasses ORM behavior callbacks; record on this same transaction.
        (new UiUpdateOutbox())->record($bestowals->getConnection(), $invalidations);
        $actionItemService = new ActionItemService();
        foreach ($affectedBestowalIds as $bestowalId) {
            $syncResult = $actionItemService->syncRequiredFieldCompletionStates(
                Bestowal::ACTION_ITEM_ENTITY_TYPE,
                $bestowalId,
            );
            if (!$syncResult->success) {
                throw new RuntimeException((string)$syncResult->reason);
            }
        }

        $segments = $this->fetchTable('Awards.CourtAgendaSegments');
        $linkedSegments = $segments->find()
            ->where(['gathering_scheduled_activity_id' => $scheduledActivityId])
            ->all();
        foreach ($linkedSegments as $segment) {
            $segments->deleteOrFail($segment);
        }
    }

    /**
     * Flatten CakePHP nested validation errors into a simple string array.
     *
     * @param array $errors Nested error array from entity
     * @return array<string>
     */
    private function flattenErrors(array $errors): array
    {
        $messages = [];
        foreach ($errors as $fieldErrors) {
            foreach ($fieldErrors as $error) {
                $messages[] = is_string($error) ? $error : implode(', ', $error);
            }
        }

        return $messages;
    }
}
