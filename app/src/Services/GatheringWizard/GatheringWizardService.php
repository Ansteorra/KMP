<?php
declare(strict_types=1);

namespace App\Services\GatheringWizard;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\Gathering;
use App\Model\Entity\GatheringScheduledActivity;
use App\Model\Entity\Member;
use App\Policy\GatheringPolicy;
use App\Services\GatheringActivityAuthorizationService;
use App\Services\GatheringActivityService;
use App\Services\GatheringScheduleService;
use App\Services\GatheringStaffService;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Throwable;

/**
 * Saves a gathering and its staff, activities and schedule from Guided Setup in one transaction.
 *
 * Savepoints are enabled for the save so nested service transactions roll back cleanly. Rows the
 * actor did not change are skipped and never reauthorized; only rows marked removed are deleted.
 */
class GatheringWizardService
{
    use LocatorAwareTrait;

    public const STEP_BASICS = 1;
    public const STEP_WHEN = 2;
    public const STEP_PUBLIC = 3;
    public const STEP_STAFF = 4;
    public const STEP_ACTIVITIES = 5;
    public const STEP_SCHEDULE = 6;
    public const STEP_REVIEW = 7;

    /**
     * Gathering fields owned by each step, used to route validation errors.
     */
    public const FIELDS_BY_STEP = [
        self::STEP_BASICS => ['name', 'branch_id', 'gathering_type_id'],
        self::STEP_WHEN => ['start_date', 'end_date', 'location', 'timezone', 'latitude', 'longitude'],
        self::STEP_PUBLIC => [
            'website_destination', 'website_url', 'public_page_enabled', 'description',
            'preregister_url', 'preregister_closes_on',
        ],
    ];

    private GatheringActivityAuthorizationService $authorization;
    private GatheringActivityService $activities;
    private GatheringScheduleService $schedule;
    private GatheringStaffService $staff;

    /**
     * @param \App\Services\GatheringActivityAuthorizationService|null $authorization Shared batch checker.
     * @param \App\Services\GatheringStaffService|null $staff Staff writer.
     */
    public function __construct(
        ?GatheringActivityAuthorizationService $authorization = null,
        ?GatheringStaffService $staff = null,
    ) {
        $this->authorization = $authorization ?? new GatheringActivityAuthorizationService();
        $this->activities = new GatheringActivityService($this->authorization);
        $this->schedule = new GatheringScheduleService($this->authorization);
        $this->staff = $staff ?? new GatheringStaffService();
    }

    /**
     * Fingerprint a row's editable values so unchanged rows can be skipped.
     *
     * @param array<string, mixed> $values Normalized row values.
     * @return string
     */
    public static function fingerprint(array $values): string
    {
        ksort($values);

        return sha1((string)json_encode($values));
    }

    /**
     * Normalize posted or stored schedule values for comparison.
     *
     * @param array<string, mixed> $row Row values: activity, start, duration, title, description, pre_register.
     * @return array<string, mixed>
     */
    public static function scheduleValues(array $row): array
    {
        return [
            'activity' => (string)($row['activity'] ?? ''),
            'start' => (string)($row['start'] ?? ''),
            'duration' => (string)($row['duration'] ?? ''),
            'title' => trim((string)($row['title'] ?? '')),
            'description' => trim((string)($row['description'] ?? '')),
            'pre_register' => filter_var($row['pre_register'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * Stored schedule entry as wizard values, in the gathering's wall-clock time.
     *
     * @param \App\Model\Entity\GatheringScheduledActivity $entry Stored entry.
     * @param string $timezone Gathering timezone.
     * @return array<string, mixed>
     */
    public static function scheduleValuesFromEntity(GatheringScheduledActivity $entry, string $timezone): array
    {
        $start = $entry->start_datetime?->setTimezone($timezone);
        $duration = 'other';
        if ($entry->has_end_time && $entry->start_datetime !== null && $entry->end_datetime !== null) {
            $minutes = (int)round(($entry->end_datetime->getTimestamp() - $entry->start_datetime->getTimestamp()) / 60);
            $duration = $minutes >= 15 && $minutes <= 240 && $minutes % 15 === 0 ? (string)$minutes : 'existing';
        }

        return self::scheduleValues([
            'activity' => $entry->is_other ? 'other' : (string)$entry->gathering_activity_id,
            'start' => $start?->format('Y-m-d\TH:i') ?? '',
            'duration' => $duration,
            'title' => $entry->display_title,
            'description' => $entry->description,
            'pre_register' => $entry->pre_register,
        ]);
    }

    /**
     * Normalize staff values for comparison; the person on an existing row is fixed.
     *
     * @param array<string, mixed> $row Posted or stored values.
     * @return array<string, mixed>
     */
    public static function staffValues(array $row): array
    {
        $steward = filter_var($row['is_steward'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return [
            'role' => trim((string)($row['role'] ?? '')),
            'is_steward' => $steward,
            'email' => trim((string)($row['email'] ?? '')),
            'phone' => trim((string)($row['phone'] ?? '')),
            'contact_notes' => trim((string)($row['contact_notes'] ?? '')),
            'show_on_public_page' => $steward
                || filter_var($row['show_on_public_page'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * Persist the gathering and every changed child row, or nothing.
     *
     * The caller has patched, validated and authorized the gathering entity (add or edit, plus
     * template activities). Child rows are reauthorized here inside the transaction.
     *
     * @param \App\Model\Entity\Gathering $gathering Patched gathering (new or existing).
     * @param array<string, mixed> $rows Posted `staff`, `activities` and `schedule` rows.
     * @param \App\KMP\KmpIdentityInterface $identity Request identity.
     * @param array{modified?: string|null, timezoneChanged?: bool} $context Rerun freshness context.
     * @return \App\Model\Entity\Gathering Saved gathering.
     * @throws \App\Services\GatheringWizard\GatheringWizardException On any validation or authorization failure.
     */
    public function save(
        Gathering $gathering,
        array $rows,
        KmpIdentityInterface $identity,
        array $context = [],
    ): Gathering {
        $this->validateRows($rows);
        $connection = $this->fetchTable('Gatherings')->getConnection();
        $savePoints = $connection->isSavePointsEnabled();
        $connection->enableSavePoints(true);
        try {
            return $connection->transactional(
                fn(): Gathering => $this->persist($gathering, $rows, $identity, $context),
            );
        } catch (GatheringWizardException $exception) {
            throw $exception;
        } catch (ForbiddenException $exception) {
            throw GatheringWizardException::at(self::STEP_REVIEW, $exception->getMessage());
        } finally {
            $connection->enableSavePoints($savePoints);
        }
    }

    /**
     * Validate row fields before any write so every problem is reported together.
     *
     * @param array<string, mixed> $rows Posted rows.
     * @return void
     */
    private function validateRows(array $rows): void
    {
        $errors = [];
        foreach ((array)($rows['staff'] ?? []) as $key => $row) {
            if (!is_array($row) || $this->isRemoved($row)) {
                continue;
            }
            $values = self::staffValues($row);
            if ($values['role'] === '') {
                $errors[] = $this->error(self::STEP_STAFF, __('Enter a role.'), (string)$key, 'role');
            }
            $hasPerson = trim((string)($row['member_public_id'] ?? '')) !== ''
                || trim((string)($row['member_sca_name'] ?? '')) !== '';
            if (empty($row['id']) && !$hasPerson) {
                $errors[] = $this->error(
                    self::STEP_STAFF,
                    __('Choose a member or enter an SCA name.'),
                    (string)$key,
                    'member_sca_name',
                );
            }
        }
        foreach ((array)($rows['schedule'] ?? []) as $key => $row) {
            if (!is_array($row) || $this->isRemoved($row)) {
                continue;
            }
            $values = self::scheduleValues($row);
            if ($values['title'] === '') {
                $errors[] = $this->error(self::STEP_SCHEDULE, __('Enter a title.'), (string)$key, 'display_title');
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $values['start'])) {
                $errors[] = $this->error(
                    self::STEP_SCHEDULE,
                    __('Choose a date and time.'),
                    (string)$key,
                    'start_datetime',
                );
            }
            if ($values['activity'] === '') {
                $errors[] = $this->error(
                    self::STEP_SCHEDULE,
                    __('Choose an activity or Other.'),
                    (string)$key,
                    'gathering_activity_id',
                );
            }
        }
        if ($errors !== []) {
            throw new GatheringWizardException($errors);
        }
    }

    /**
     * Write everything inside the transaction, in dependency order.
     *
     * @param \App\Model\Entity\Gathering $gathering Patched gathering.
     * @param array<string, mixed> $rows Posted rows.
     * @param \App\KMP\KmpIdentityInterface $identity Request identity.
     * @param array{modified?: string|null, timezoneChanged?: bool} $context Rerun freshness context.
     * @return \App\Model\Entity\Gathering
     */
    private function persist(
        Gathering $gathering,
        array $rows,
        KmpIdentityInterface $identity,
        array $context,
    ): Gathering {
        $gatherings = $this->fetchTable('Gatherings');
        $actorId = (int)$identity->getIdentifier();
        if (!$gathering->isNew()) {
            $locked = $gatherings->find()
                ->where(['Gatherings.id' => $gathering->id])
                ->epilog('FOR UPDATE')
                ->firstOrFail();
            $this->assertFresh(self::STEP_REVIEW, $locked, $context['modified'] ?? null, null, (string)$locked->name);
        }
        $datesChanged = $gathering->isNew() || $gathering->isDirty('start_date') || $gathering->isDirty('end_date');
        $gathering->modified_by = $actorId;
        if (!$gatherings->save($gathering)) {
            throw new GatheringWizardException($this->gatheringErrors($gathering));
        }
        $gathering = $gatherings->get($gathering->id);
        $this->assertPostedRowsPermitted($gathering, $rows, $identity);

        $selected = $this->applyActivityAdditions($gathering, (array)($rows['activities'] ?? []), $actorId);
        $this->applyScheduleRemovals($gathering, (array)($rows['schedule'] ?? []), $actorId);
        $touchedSchedule = $this->applyScheduleChanges(
            $gathering,
            (array)($rows['schedule'] ?? []),
            $identity,
            !empty($context['timezoneChanged']),
        );
        $this->applyActivityRemovals($gathering, $selected, $identity, $actorId);
        $this->applyStaffChanges($gathering, (array)($rows['staff'] ?? []), $identity, $actorId);
        if ($datesChanged) {
            $this->assertSurvivingScheduleWithinDates($gathering, $touchedSchedule);
        }

        return $gathering;
    }

    /**
     * Check posted activity and schedule rows against current permissions before any child write.
     *
     * Posted values are never trusted: each activity added or removed must be assignable by the actor
     * at this gathering, and every new or changed schedule entry must use an activity that will be
     * attached after the save (or Other, for gathering editors). All problems are reported together.
     *
     * @param \App\Model\Entity\Gathering $gathering Saved gathering with its final group and type.
     * @param array<string, mixed> $rows Posted rows.
     * @param \App\KMP\KmpIdentityInterface $identity Request identity.
     * @return void
     * @throws \App\Services\GatheringWizard\GatheringWizardException When any row is not permitted.
     */
    private function assertPostedRowsPermitted(Gathering $gathering, array $rows, KmpIdentityInterface $identity): void
    {
        $links = $this->fetchTable('GatheringsGatheringActivities')->find()
            ->where(['gathering_id' => $gathering->id])
            ->all()
            ->indexBy('gathering_activity_id')
            ->toArray();
        $posted = [];
        foreach ((array)($rows['activities'] ?? []) as $key => $row) {
            if (is_array($row)) {
                $selected = filter_var($row['selected'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $posted[(int)($row['activity_id'] ?? $key)] = $selected;
            }
        }
        $ids = array_values(array_filter(array_unique([...array_keys($posted), ...array_keys($links)])));
        $catalogue = $ids === [] ? [] : $this->fetchTable('GatheringActivities')->find()
            ->where(['GatheringActivities.id IN' => $ids])
            ->all()
            ->indexBy('id')
            ->toArray();
        $errors = [];
        $attached = [];
        foreach ($links as $activityId => $link) {
            $activityId = (int)$activityId;
            $keep = $link->not_removable || ($posted[$activityId] ?? false);
            if ($keep) {
                $attached[$activityId] = true;
                continue;
            }
            $activity = $catalogue[$activityId] ?? null;
            if ($activity !== null && !$this->authorization->canAssign($identity, $activity, $gathering)) {
                $errors[] = $this->error(self::STEP_ACTIVITIES, __(
                    'You are not authorized to remove {0} from this gathering.',
                    $activity->name,
                ), (string)$activityId);
                $attached[$activityId] = true;
            }
        }
        foreach ($posted as $activityId => $selected) {
            if (!$selected || isset($links[$activityId])) {
                continue;
            }
            $activity = $catalogue[$activityId] ?? null;
            if ($activity === null) {
                $errors[] = $this->error(
                    self::STEP_ACTIVITIES,
                    __('One of the selected activities no longer exists.'),
                    (string)$activityId,
                );
            } elseif (!$this->authorization->canAssign($identity, $activity, $gathering)) {
                $errors[] = $this->error(self::STEP_ACTIVITIES, __(
                    'You are not authorized to add {0} to gatherings in this hosting group.',
                    $activity->name,
                ), (string)$activityId);
            } else {
                $attached[$activityId] = true;
            }
        }

        $canEdit = null;
        foreach ((array)($rows['schedule'] ?? []) as $key => $row) {
            if (!is_array($row) || $this->isRemoved($row)) {
                continue;
            }
            $values = self::scheduleValues($row);
            $unchanged = !empty($row['id']) && self::fingerprint($values) === (string)($row['fingerprint'] ?? '');
            if ($unchanged) {
                continue;
            }
            $title = $values['title'] !== '' ? $values['title'] : __('This schedule entry');
            if ($values['activity'] === 'other') {
                $canEdit ??= $identity->isSuperUser() || (new GatheringPolicy())->canEdit($identity, $gathering);
                if (!$canEdit) {
                    $errors[] = $this->error(self::STEP_SCHEDULE, __(
                        '{0}: only gathering editors can schedule Other activities.',
                        $title,
                    ), (string)$key, 'gathering_activity_id');
                }
            } elseif (!isset($attached[(int)$values['activity']])) {
                $errors[] = $this->error(self::STEP_SCHEDULE, __(
                    '{0}: choose an activity that is part of this gathering.',
                    $title,
                ), (string)$key, 'gathering_activity_id');
            }
        }
        if ($errors !== []) {
            throw new GatheringWizardException($errors);
        }
    }

    /**
     * Attach newly selected activities and update changed descriptions.
     *
     * @param \App\Model\Entity\Gathering $gathering Saved gathering.
     * @param array<string, mixed> $rows Activity rows keyed by activity ID.
     * @param int $actorId Actual operator.
     * @return array<int, bool> Selected activity IDs as keys.
     */
    private function applyActivityAdditions(Gathering $gathering, array $rows, int $actorId): array
    {
        $links = $this->fetchTable('GatheringsGatheringActivities')->find()
            ->where(['gathering_id' => $gathering->id])
            ->all()
            ->indexBy('gathering_activity_id')
            ->toArray();
        $selected = [];
        foreach ($rows as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $activityId = (int)($row['activity_id'] ?? $key);
            if ($activityId <= 0 || !filter_var($row['selected'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }
            $selected[$activityId] = true;
            $description = trim((string)($row['custom_description'] ?? ''));
            $link = $links[$activityId] ?? null;
            if ($link === null) {
                $result = $this->activities->addActivity(
                    (int)$gathering->id,
                    $activityId,
                    array_keys($links),
                    $description,
                    $actorId,
                );
                $links[$activityId] = true;
            } elseif ($description !== trim((string)$link->custom_description)) {
                $result = $this->activities->editDescription((int)$gathering->id, $activityId, $description, $actorId);
            } else {
                continue;
            }
            if (!$result['success']) {
                throw GatheringWizardException::at(self::STEP_ACTIVITIES, $result['message'], (string)$activityId);
            }
        }

        // Template activities attached by the gathering type stay selected even if the browser omitted them.
        foreach ($links as $activityId => $link) {
            if ($link !== true && $link->not_removable) {
                $selected[(int)$activityId] = true;
            }
        }

        return $selected;
    }

    /**
     * Delete schedule entries marked removed, refusing ones with court placements.
     *
     * @param \App\Model\Entity\Gathering $gathering Saved gathering.
     * @param array<string, mixed> $rows Schedule rows.
     * @param int $actorId Actual operator.
     * @return void
     */
    private function applyScheduleRemovals(Gathering $gathering, array $rows, int $actorId): void
    {
        foreach ($rows as $key => $row) {
            if (!is_array($row) || empty($row['id']) || !$this->isRemoved($row)) {
                continue;
            }
            $this->freshScheduleEntry($row, (string)$key, $gathering);
            $result = $this->schedule->deleteUnplaced((int)$row['id'], (int)$gathering->id, $actorId);
            if (!$result['success']) {
                throw GatheringWizardException::at(self::STEP_SCHEDULE, $result['message'], (string)$key);
            }
        }
    }

    /**
     * Update changed schedule entries, then add new ones.
     *
     * @param \App\Model\Entity\Gathering $gathering Saved gathering.
     * @param array<string, mixed> $rows Schedule rows.
     * @param \App\KMP\KmpIdentityInterface $identity Request identity.
     * @param bool $timezoneChanged Whether every surviving entry must be re-saved in the new timezone.
     * @return array<int, bool> IDs of entries written by this save.
     */
    private function applyScheduleChanges(
        Gathering $gathering,
        array $rows,
        KmpIdentityInterface $identity,
        bool $timezoneChanged,
    ): array {
        $touched = [];
        $additions = [];
        foreach ($rows as $key => $row) {
            if (!is_array($row) || $this->isRemoved($row)) {
                continue;
            }
            if (empty($row['id'])) {
                $additions[$key] = $row;
                continue;
            }
            $values = self::scheduleValues($row);
            if (!$timezoneChanged && self::fingerprint($values) === (string)($row['fingerprint'] ?? '')) {
                continue;
            }
            $entry = $this->freshScheduleEntry($row, (string)$key, $gathering);
            $postedActivity = $values['activity'] === 'other' ? null : (int)$values['activity'];
            $storedActivity = $entry->is_other ? null : (int)$entry->gathering_activity_id;
            if ($postedActivity !== $storedActivity && $this->schedule->hasCourtPlacements((int)$entry->id)) {
                throw GatheringWizardException::at(
                    self::STEP_SCHEDULE,
                    __('Court placements use this schedule entry, so its activity cannot change.'),
                    (string)$key,
                    'gathering_activity_id',
                );
            }
            $result = $this->schedule->edit((int)$entry->id, $this->scheduleData($values), $gathering, $identity);
            $this->assertScheduleResult($result, (string)$key);
            $touched[(int)$entry->id] = true;
        }
        foreach ($additions as $key => $row) {
            $result = $this->schedule->add($this->scheduleData(self::scheduleValues($row)), $gathering, $identity);
            $this->assertScheduleResult($result, (string)$key);
            $touched[(int)$result['data']->id] = true;
        }

        return $touched;
    }

    /**
     * Remove deselected activities while enforcing template and waiver locks.
     *
     * @param \App\Model\Entity\Gathering $gathering Saved gathering.
     * @param array<int, bool> $selected Selected activity IDs.
     * @param \App\KMP\KmpIdentityInterface $identity Request identity for waiver policy checks.
     * @param int $actorId Actual operator.
     * @return void
     */
    private function applyActivityRemovals(
        Gathering $gathering,
        array $selected,
        KmpIdentityInterface $identity,
        int $actorId,
    ): void {
        $links = $this->fetchTable('GatheringsGatheringActivities')->find()
            ->where(['gathering_id' => $gathering->id])
            ->contain(['GatheringActivities'])
            ->all();
        foreach ($links as $link) {
            $activityId = (int)$link->gathering_activity_id;
            if (isset($selected[$activityId])) {
                continue;
            }
            $name = (string)($link->gathering_activity->name ?? $activityId);
            if (!$this->authorization->canRemoveActivityWithWaivers($identity, $gathering, $activityId)) {
                throw GatheringWizardException::at(
                    self::STEP_ACTIVITIES,
                    __('{0} cannot be removed because submitted waivers depend on it.', $name),
                    (string)$activityId,
                );
            }
            $result = $this->activities->removeActivity((int)$gathering->id, $activityId, $actorId);
            if (!$result['success']) {
                throw GatheringWizardException::at(
                    self::STEP_ACTIVITIES,
                    __('{0}: {1}', $name, $result['message']),
                    (string)$activityId,
                );
            }
        }
    }

    /**
     * Apply staff removals, edits and additions last so steward self-changes cannot block earlier checks.
     *
     * @param \App\Model\Entity\Gathering $gathering Saved gathering.
     * @param array<string, mixed> $rows Staff rows.
     * @param int $actorId Actual operator.
     * @return void
     */
    private function applyStaffChanges(
        Gathering $gathering,
        array $rows,
        KmpIdentityInterface $identity,
        int $actorId,
    ): void {
        $canEdit = null;
        $assertCanEdit = function (string $key) use ($gathering, $identity, &$canEdit): void {
            // Staff management follows gathering editing; checked before any staff row changes.
            $canEdit ??= $identity->isSuperUser() || (new GatheringPolicy())->canEdit($identity, $gathering);
            if (!$canEdit) {
                throw GatheringWizardException::at(
                    self::STEP_STAFF,
                    __('You are not authorized to manage staff for this gathering.'),
                    $key,
                );
            }
        };
        foreach ($rows as $key => $row) {
            if (!is_array($row) || ($this->isRemoved($row) && empty($row['id']))) {
                continue;
            }
            $unchanged = !empty($row['id']) && !$this->isRemoved($row)
                && self::fingerprint(self::staffValues($row)) === (string)($row['fingerprint'] ?? '');
            if (!$unchanged) {
                $assertCanEdit((string)$key);
            }
        }
        foreach ($rows as $key => $row) {
            if (!is_array($row) || empty($row['id'])) {
                continue;
            }
            // The member name labels conflict messages for member-linked rows.
            $existing = $this->ownedRow('GatheringStaff', (int)$row['id'], $gathering, self::STEP_STAFF, (string)$key, [
                'Members' => fn($query) => $query->select(['Members.id', 'Members.sca_name']),
            ]);
            $values = self::staffValues($row);
            $removed = $this->isRemoved($row);
            if (!$removed && self::fingerprint($values) === (string)($row['fingerprint'] ?? '')) {
                continue;
            }
            $this->assertFresh(
                self::STEP_STAFF,
                $existing,
                $row['modified'] ?? null,
                (string)$key,
                (string)$existing->display_name,
            );
            if ($removed) {
                if (!$this->staff->delete((int)$gathering->id, (int)$row['id'])) {
                    throw GatheringWizardException::at(
                        self::STEP_STAFF,
                        __('The staff member could not be removed.'),
                        (string)$key,
                    );
                }
                continue;
            }
            $saved = $this->staff->update((int)$gathering->id, (int)$row['id'], $values, $actorId);
            $this->assertStaffSaved($saved, (string)$key);
        }
        foreach ($rows as $key => $row) {
            if (!is_array($row) || !empty($row['id']) || $this->isRemoved($row)) {
                continue;
            }
            $data = self::staffValues($row) + [
                'member_public_id' => trim((string)($row['member_public_id'] ?? '')),
                'member_sca_name' => trim((string)($row['member_sca_name'] ?? '')),
            ];
            $saved = $this->staff->create(
                (int)$gathering->id,
                $data,
                $actorId,
                // A member steward's blank contact is copied only when the actor may see it.
                static fn(Member $member): bool => $identity->checkCan('viewPii', $member),
            );
            $this->assertStaffSaved($saved, (string)$key);
        }
    }

    /**
     * Entries this save did not write must still fall inside the gathering's new dates.
     *
     * @param \App\Model\Entity\Gathering $gathering Saved gathering.
     * @param array<int, bool> $touched Entries already validated by their own save.
     * @return void
     */
    private function assertSurvivingScheduleWithinDates(Gathering $gathering, array $touched): void
    {
        $entries = $this->fetchTable('GatheringScheduledActivities')->find()
            ->where(['gathering_id' => $gathering->id])
            ->all();
        $outside = [];
        foreach ($entries as $entry) {
            if (isset($touched[(int)$entry->id])) {
                continue;
            }
            $end = $entry->end_datetime ?? $entry->start_datetime;
            if ($entry->start_datetime < $gathering->start_date || $end > $gathering->end_date) {
                $outside[] = (string)$entry->display_title;
            }
        }
        if ($outside !== []) {
            throw GatheringWizardException::at(self::STEP_WHEN, __(
                'These schedule entries fall outside the new dates: {0}. Move them or change the dates.',
                implode(', ', $outside),
            ), null, 'start_date');
        }
    }

    /**
     * Map the wizard's schedule values to the schedule service's input fields.
     *
     * @param array<string, mixed> $values Normalized schedule values.
     * @return array<string, mixed>
     */
    private function scheduleData(array $values): array
    {
        $isOther = $values['activity'] === 'other';

        return [
            'is_other' => $isOther,
            'gathering_activity_id' => $isOther ? null : (int)$values['activity'],
            'start_datetime' => $values['start'],
            'duration_minutes' => $values['duration'],
            'display_title' => $values['title'],
            'description' => $values['description'],
            'pre_register' => $values['pre_register'],
        ];
    }

    /**
     * @param array<string, mixed> $result Schedule service result.
     * @param string $key Row key.
     * @return void
     */
    private function assertScheduleResult(array $result, string $key): void
    {
        if (!empty($result['success'])) {
            return;
        }
        $messages = $result['errors'] ?? [];
        throw GatheringWizardException::at(
            self::STEP_SCHEDULE,
            $messages !== [] ? implode(' ', $messages) : (string)$result['message'],
            $key,
        );
    }

    /**
     * @param \Cake\Datasource\EntityInterface $saved Staff entity returned by the staff service.
     * @param string $key Row key.
     * @return void
     */
    private function assertStaffSaved(EntityInterface $saved, string $key): void
    {
        if (!$saved->hasErrors()) {
            return;
        }
        $errors = [];
        foreach ($saved->getErrors() as $field => $fieldErrors) {
            foreach ((array)$fieldErrors as $message) {
                if (is_string($message)) {
                    $errors[] = $this->error(self::STEP_STAFF, $message, $key, (string)$field);
                }
            }
        }
        $errors = $errors ?: [$this->error(self::STEP_STAFF, __('The staff member could not be saved.'), $key)];
        throw new GatheringWizardException($errors);
    }

    /**
     * Load a posted schedule entry that belongs to the gathering and has not changed elsewhere.
     *
     * @param array<string, mixed> $row Posted row.
     * @param string $key Row key.
     * @param \App\Model\Entity\Gathering $gathering Parent gathering.
     * @return \Cake\Datasource\EntityInterface
     */
    private function freshScheduleEntry(array $row, string $key, Gathering $gathering): EntityInterface
    {
        $id = (int)$row['id'];
        $entry = $this->ownedRow('GatheringScheduledActivities', $id, $gathering, self::STEP_SCHEDULE, $key);
        $title = (string)$entry->get('display_title');
        $this->assertFresh(self::STEP_SCHEDULE, $entry, $row['modified'] ?? null, $key, $title);

        return $entry;
    }

    /**
     * Load a child row and confirm it belongs to the gathering.
     *
     * @param string $table Table alias.
     * @param int $id Row ID.
     * @param \App\Model\Entity\Gathering $gathering Parent gathering.
     * @param int $step Wizard step.
     * @param string $key Row key.
     * @param array<array-key, mixed> $contain Associations to load.
     * @return \Cake\Datasource\EntityInterface
     */
    private function ownedRow(
        string $table,
        int $id,
        Gathering $gathering,
        int $step,
        string $key,
        array $contain = [],
    ): EntityInterface {
        try {
            $row = $this->fetchTable($table)->get($id, contain: $contain);
        } catch (Throwable) {
            $row = null;
        }
        if ($row === null || (int)$row->get('gathering_id') !== (int)$gathering->id) {
            throw GatheringWizardException::at($step, __('This item no longer belongs to the gathering.'), $key);
        }

        return $row;
    }

    /**
     * Reject a row changed elsewhere after the wizard opened.
     *
     * @param int $step Wizard step.
     * @param \Cake\Datasource\EntityInterface $row Stored row.
     * @param mixed $postedModified `modified` value rendered into the form.
     * @param string|null $key Row key.
     * @param string $label Name shown to the user.
     * @return void
     */
    private function assertFresh(
        int $step,
        EntityInterface $row,
        mixed $postedModified,
        ?string $key,
        string $label,
    ): void {
        if ($postedModified === null || $postedModified === '') {
            return;
        }
        $stored = $row->get('modified');
        $storedValue = $stored instanceof DateTime ? $stored->format('Y-m-d H:i:s') : (string)$stored;
        if ($storedValue !== (string)$postedModified) {
            throw GatheringWizardException::at($step, __(
                '"{0}" was changed by someone else after you opened Guided Setup. Reload to see the latest details.',
                $label,
            ), $key);
        }
    }

    /**
     * Route gathering validation errors to their steps.
     *
     * @param \App\Model\Entity\Gathering $gathering Unsaved gathering.
     * @return list<array{step: int, row: string|null, field: string|null, message: string}>
     */
    private function gatheringErrors(Gathering $gathering): array
    {
        $errors = [];
        foreach ($gathering->getErrors() as $field => $fieldErrors) {
            $step = self::STEP_REVIEW;
            foreach (self::FIELDS_BY_STEP as $candidate => $fields) {
                if (in_array($field, $fields, true)) {
                    $step = $candidate;
                    break;
                }
            }
            foreach ((array)$fieldErrors as $message) {
                if (is_string($message)) {
                    $errors[] = $this->error($step, $message, null, (string)$field);
                }
            }
        }

        return $errors ?: [$this->error(self::STEP_REVIEW, __('The gathering could not be saved.'))];
    }

    /**
     * @param array<string, mixed> $row Posted row.
     * @return bool
     */
    private function isRemoved(array $row): bool
    {
        return filter_var($row['removed'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return array{step: int, row: string|null, field: string|null, message: string}
     */
    private function error(int $step, string $message, ?string $row = null, ?string $field = null): array
    {
        return ['step' => $step, 'row' => $row, 'field' => $field, 'message' => $message];
    }
}
