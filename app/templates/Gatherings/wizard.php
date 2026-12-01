<?php
declare(strict_types=1);

/**
 * Guided Setup: every gathering detail in one flow, for a new gathering or a rerun.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Gathering $gathering
 * @var \App\Model\Entity\Gathering|null $existing
 * @var array<int, string> $branches
 * @var array $gatheringTypes
 * @var array $gatheringTypesByBranch
 * @var bool $lockBranch
 * @var int $branchCount
 * @var array<int, list<int>> $assignableByBranch
 * @var array<int, list<array{id: int, required: bool}>> $templateActivitiesByType
 * @var array<int, string> $websitesByBranch
 * @var list<int> $editableBranchIds
 * @var string $initialDestination
 * @var list<array{step: int, row: string|null, field: string|null, message: string}> $wizardErrors
 * @var int $errorStep
 * @var string $displayTimezone
 * @var list<array<string, mixed>> $staffRows
 * @var list<array<string, mixed>> $activityRows
 * @var list<array<string, mixed>> $scheduleRows
 */

use App\Services\GatheringWizard\GatheringWizardService as Wizard;

$isRerun = $existing !== null;
$title = $isRerun ? __('Guided Setup: {0}', $existing->name) : __('Guided Setup');
$this->extend('/layout/TwitterBootstrap/dashboard');
$this->assign('title', $title);

$steps = [
    Wizard::STEP_BASICS => __('Basics'),
    Wizard::STEP_WHEN => __('When and where'),
    Wizard::STEP_PUBLIC => __('Public event page'),
    Wizard::STEP_STAFF => __('Staff'),
    Wizard::STEP_ACTIVITIES => __('Activities'),
    Wizard::STEP_SCHEDULE => __('Schedule'),
    Wizard::STEP_REVIEW => __('Review'),
];
$errorsByStep = [];
$rowErrors = ['staff' => [], 'activities' => [], 'schedule' => []];
$stepRows = [
    Wizard::STEP_STAFF => 'staff',
    Wizard::STEP_ACTIVITIES => 'activities',
    Wizard::STEP_SCHEDULE => 'schedule',
];
foreach ($wizardErrors as $error) {
    $errorsByStep[$error['step']][] = $error['message'];
    if ($error['row'] !== null && isset($stepRows[$error['step']])) {
        $rowErrors[$stepRows[$error['step']]][$error['row']][$error['field'] ?? ''][] = $error['message'];
    }
}
$errorSummary = function (int $step) use ($errorsByStep): string {
    if (empty($errorsByStep[$step])) {
        return '';
    }
    $items = '';
    foreach (array_unique($errorsByStep[$step]) as $message) {
        $items .= '<li>' . h($message) . '</li>';
    }

    return '<div class="alert alert-danger" role="alert" tabindex="-1" data-gathering-wizard-error-summary>'
        . '<p class="mb-1 fw-semibold">' . __('Fix these problems before saving:') . '</p>'
        . '<ul class="mb-0">' . $items . '</ul></div>';
};
$startValue = $this->getRequest()->getData('start_date');
$endValue = $this->getRequest()->getData('end_date');
if ($isRerun && !$this->getRequest()->is('post')) {
    $startValue = $this->Timezone->forInput($existing->start_date, null, null, $existing);
    $endValue = $this->Timezone->forInput($existing->end_date, null, null, $existing);
}
$activityNames = [];
$selectedActivityNames = [];
foreach ($activityRows as $activityRow) {
    $activityNames[$activityRow['id']] = $activityRow['name'];
    if ($activityRow['selected']) {
        $selectedActivityNames[$activityRow['id']] = $activityRow['name'];
    }
}
$branchEditable = in_array((int)$gathering->branch_id, $editableBranchIds, true);
// Rows render hidden unless the actor may add them for the current group or they are already attached.
$currentAssignable = array_fill_keys($assignableByBranch[(int)$gathering->branch_id] ?? [], true);
// Staff and Other schedule entries need gathering editing; an unchosen group shows the step until one is picked.
$staffAvailable = $branchEditable || !$gathering->branch_id;
$formUrl = $isRerun ? ['action' => 'wizard', $existing->public_id] : ['action' => 'wizard'];
$newStaffRow = ['key' => '__KEY__', 'id' => null, 'values' => [], 'removed' => false];
$newScheduleRow = ['key' => '__KEY__', 'id' => null, 'values' => [], 'removed' => false];
$nextKey = 1;
foreach ([...$staffRows, ...$scheduleRows] as $row) {
    if (preg_match('/^n(\d+)$/', (string)$row['key'], $match)) {
        $nextKey = max($nextKey, (int)$match[1] + 1);
    }
}
?>

<div class="gatherings form content">
    <h1 class="h3 mb-2"><?= $this->element('backButton') ?> <?= h($title) ?></h1>
    <p class="mb-3">
        <?= $isRerun
            ? __('Review and fill in every part of this gathering. Nothing changes until you save on the Review step.')
            : __('Set up the gathering, staff, activities, and schedule. '
                . 'Nothing is created until you save on the Review step.') ?>
    </p>

    <?= $this->Form->create($gathering, [
        'url' => $formUrl,
        'data-controller' => 'gathering-form gathering-wizard',
        'data-action' => 'submit->gathering-wizard#submit change->gathering-form#branchChanged '
            . 'change->gathering-wizard#formChanged wizard-rows:changed->gathering-wizard#scheduleRowsChanged',
        'data-gathering-form-types-by-branch-value' => json_encode($gatheringTypesByBranch),
        'data-gathering-wizard-error-step-value' => $errorStep,
        'data-gathering-wizard-furthest-step-value' => $isRerun || $errorStep > 0 ? count($steps) : 0,
        'data-gathering-wizard-empty-value' => __('Not supplied'),
        'data-gathering-wizard-end-error-value' => __('End date and time must be on or after the start.'),
        'data-gathering-wizard-hosting-group-error-value' => __('Select a hosting group from the list.'),
        'data-gathering-wizard-schedule-range-error-value' => __(
            'Schedule entries must fall within the gathering dates.',
        ),
        'data-gathering-wizard-assignable-value' => json_encode((object)$assignableByBranch),
        'data-gathering-wizard-template-activities-value' => json_encode((object)$templateActivitiesByType),
        'data-gathering-wizard-websites-value' => json_encode((object)$websitesByBranch),
        'data-gathering-wizard-editable-branches-value' => json_encode($editableBranchIds),
        'data-gathering-wizard-required-text-value' => __('Required by the gathering type.'),
        'data-gathering-wizard-unavailable-text-value' => __('Not available for this hosting group.'),
        'data-gathering-wizard-no-group-text-value' => __(
            'Choose a hosting group in step 1 to see the activities you can add.',
        ),
        'data-gathering-wizard-schedule-window-text-value' => __('This gathering runs from {0} to {1}.'),
        'data-gathering-wizard-schedule-end-error-value' => __('This entry would end after the gathering ends.'),
        'data-gathering-wizard-no-activities-text-value' => __(
            'There are no activities you can add for this hosting group.',
        ),
        'data-gathering-wizard-labels-value' => json_encode([
            'new' => __('new'),
            'changed' => __('updated'),
            'removed' => __('will be removed'),
            'none' => __('None'),
            'staffLater' => __('Staff are added later by someone who can edit this gathering.'),
        ]),
    ]) ?>
    <?php if ($isRerun) : ?>
        <?= $this->Form->hidden('_modified', [
            'value' => $this->getRequest()->getData('_modified') ?? $existing->modified?->format('Y-m-d H:i:s'),
        ]) ?>
    <?php endif; ?>
    <?= $this->element('wizard/steps', [
        'label' => __('Guided Setup steps'),
        'steps' => array_values($steps),
        'panelIdPrefix' => 'gathering-wizard-step-',
        'controller' => 'gathering-wizard',
    ]) ?>

    <section class="border rounded p-3 mb-3" id="gathering-wizard-step-1" aria-labelledby="gathering-basics"
        data-gathering-wizard-target="panel">
        <h2 id="gathering-basics" class="h5" tabindex="-1"><?= __('What are you planning?') ?></h2>
        <?= $errorSummary(Wizard::STEP_BASICS) ?>
        <?= $this->element('gatherings/basics_fields', compact(
            'branches',
            'gatheringTypes',
            'lockBranch',
            'branchCount',
            'gathering',
        )) ?>
    </section>

    <section class="border rounded p-3 mb-3" id="gathering-wizard-step-2" aria-labelledby="gathering-when-where"
        data-gathering-wizard-target="panel">
        <h2 id="gathering-when-where" class="h5" tabindex="-1"><?= __('When and where will it happen?') ?></h2>
        <?= $errorSummary(Wizard::STEP_WHEN) ?>
        <?= $this->element('gatherings/when_where_fields', compact('startValue', 'endValue')) ?>
    </section>

    <?= $this->element('gatherings/public_details_form', [
        'guided' => true,
        'destination' => $initialDestination,
        'errorSummary' => $errorSummary(Wizard::STEP_PUBLIC),
    ]) ?>

    <section class="border rounded p-3 mb-3" id="gathering-wizard-step-4" aria-labelledby="gathering-staff"
        data-gathering-wizard-target="panel" data-controller="wizard-rows"
        data-wizard-rows-next-key-value="<?= $nextKey ?>"
        data-wizard-rows-new-label-value="<?= __('New staff member') ?>"
        data-wizard-rows-added-value="<?= __('Staff member added.') ?>"
        data-wizard-rows-removed-value="<?= __('{0} will be removed.') ?>"
        data-wizard-rows-restored-value="<?= __('{0} will be kept.') ?>">
        <h2 id="gathering-staff" class="h5" tabindex="-1"><?= __('Who is on staff?') ?></h2>
        <?= $errorSummary(Wizard::STEP_STAFF) ?>
        <p class="form-text" data-gathering-wizard-target="staffIntro"<?= $staffAvailable ? '' : ' hidden' ?>>
            <?= __('Add stewards and other staff. '
                . 'Stewards appear on the public page and can manage waivers for this gathering.') ?>
        </p>
        <div class="alert alert-info" data-gathering-wizard-target="staffUnavailable"<?=
            $staffAvailable ? ' hidden' : '' ?>>
            <?= __('You can create gatherings for this hosting group but not edit them, so staff are added later '
                . 'by someone who can edit it. Continue to the next step.') ?>
        </div>
        <fieldset class="border-0 p-0 m-0" data-gathering-wizard-target="staffList"<?=
            $staffAvailable ? '' : ' disabled hidden' ?>>
            <legend class="visually-hidden"><?= __('Staff members') ?></legend>
            <div data-wizard-rows-target="list">
                <?php foreach ($staffRows as $staffRow) : ?>
                    <?= $this->element('gatherings/wizard/staff_row', [
                        'row' => $staffRow,
                        'rowErrors' => $rowErrors['staff'][$staffRow['key']] ?? [],
                    ]) ?>
                <?php endforeach; ?>
            </div>
            <p class="text-muted" data-wizard-rows-target="empty"<?= $staffRows === [] ? '' : ' hidden' ?>>
                <?= __('No staff added yet.') ?>
            </p>
            <button type="button" class="btn btn-outline-primary" data-action="wizard-rows#add"
                data-wizard-rows-target="addButton">
                <?= $this->Icon->render('user-plus') ?> <?= __('Add staff member') ?>
            </button>
            <template data-wizard-rows-target="template">
                <?= $this->element('gatherings/wizard/staff_row', ['row' => $newStaffRow, 'rowErrors' => []]) ?>
            </template>
        </fieldset>
        <div class="visually-hidden" role="status" aria-live="polite" data-wizard-rows-target="status"></div>
    </section>

    <section class="border rounded p-3 mb-3" id="gathering-wizard-step-5" aria-labelledby="gathering-activities"
        data-gathering-wizard-target="panel">
        <h2 id="gathering-activities" class="h5" tabindex="-1"><?= __('Which activities will be offered?') ?></h2>
        <?= $errorSummary(Wizard::STEP_ACTIVITIES) ?>
        <p class="form-text">
            <?= __('Activities appear on the public page and decide which waivers are needed. '
                . 'The gathering type adds its default activities automatically.') ?>
        </p>
        <?php $anyOffered = array_filter(
            $activityRows,
            static fn(array $row): bool => $row['linked'] || isset($currentAssignable[(int)$row['id']]),
        ) !== []; ?>
        <p class="alert alert-info" data-gathering-wizard-target="activityEmpty"<?= $anyOffered ? ' hidden' : '' ?>>
            <?= $gathering->branch_id
                ? __('There are no activities you can add for this hosting group.')
                : __('Choose a hosting group in step 1 to see the activities you can add.') ?>
        </p>
        <fieldset>
            <legend class="visually-hidden"><?= __('Activities') ?></legend>
            <?php foreach ($activityRows as $activityRow) : ?>
                <?php
                $activityId = (int)$activityRow['id'];
                $prefix = 'wizard-activity-' . $activityId;
                $locked = $activityRow['lock'] !== null;
                $descriptionLocked = $locked
                    && $activityRow['lock'] === __('You are not authorized to change this activity.');
                $activityErrors = $rowErrors['activities'][(string)$activityId][''] ?? [];
                ?>
                <?php $offered = $activityRow['linked'] || isset($currentAssignable[$activityId]); ?>
                <div class="border-bottom py-2" data-gathering-wizard-target="activity"
                    data-activity-id="<?= $activityId ?>" data-linked="<?= $activityRow['linked'] ? 'true' : 'false' ?>"
                    data-server-lock="<?= $locked ? 'true' : 'false' ?>"<?= $offered ? '' : ' hidden' ?>>
                    <input type="hidden" name="activities[<?= $activityId ?>][activity_id]" value="<?= $activityId ?>">
                    <input type="hidden" name="activities[<?= $activityId ?>][selected]" value="0">
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input" id="<?= h($prefix) ?>"
                            name="activities[<?= $activityId ?>][selected]" value="1" data-wizard-activity-checkbox
                            aria-describedby="<?= h($prefix) ?>-note"
                            data-action="change->gathering-wizard#activityToggled"
                            <?= $activityRow['selected'] ? ' checked' : '' ?><?= $locked ? ' disabled' : '' ?>>
                        <label class="form-check-label fw-semibold" for="<?= h($prefix) ?>">
                            <?= h($activityRow['name']) ?>
                        </label>
                    </div>
                    <?php if ($locked && $activityRow['selected']) : ?>
                        <input type="hidden" name="activities[<?= $activityId ?>][selected]" value="1">
                    <?php endif; ?>
                    <p class="form-text mb-1 ms-4" id="<?= h($prefix) ?>-note" data-wizard-activity-note><?=
                        h((string)($activityRow['lock'] ?? '')) ?></p>
                    <?php foreach ($activityErrors as $message) : ?>
                        <div class="invalid-feedback d-block ms-4"><?= h($message) ?></div>
                    <?php endforeach; ?>
                    <div class="ms-4" data-wizard-activity-details<?= $activityRow['selected'] ? '' : ' hidden' ?>>
                        <?php if ($descriptionLocked) : ?>
                            <input type="hidden" name="activities[<?= $activityId ?>][custom_description]"
                                value="<?= h($activityRow['custom_description']) ?>">
                        <?php else : ?>
                            <label class="form-label small mb-1" for="<?= h($prefix) ?>-description">
                                <?= __('Description for this gathering (optional)') ?>
                            </label>
                            <textarea class="form-control form-control-sm" rows="2" id="<?= h($prefix) ?>-description"
                                name="activities[<?= $activityId ?>][custom_description]"
                                aria-describedby="<?= h($prefix) ?>-default"><?=
                                    h($activityRow['custom_description']) ?></textarea>
                            <p class="form-text" id="<?= h($prefix) ?>-default">
                                <?= $activityRow['default_description'] !== ''
                                    ? __(
                                        'Leave blank to use the standard description: {0}',
                                        h($activityRow['default_description']),
                                    )
                                    : __('Leave blank to show no description.') ?>
                            </p>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </fieldset>
        <div class="visually-hidden" role="status" aria-live="polite"
            data-gathering-wizard-target="activityStatus"></div>
    </section>

    <section class="border rounded p-3 mb-3" id="gathering-wizard-step-6" aria-labelledby="gathering-schedule"
        data-gathering-wizard-target="panel" data-controller="wizard-rows"
        data-wizard-rows-next-key-value="<?= $nextKey ?>"
        data-wizard-rows-new-label-value="<?= __('New schedule entry') ?>"
        data-wizard-rows-added-value="<?= __('Schedule entry added.') ?>"
        data-wizard-rows-removed-value="<?= __('{0} will be removed.') ?>"
        data-wizard-rows-restored-value="<?= __('{0} will be kept.') ?>">
        <h2 id="gathering-schedule" class="h5" tabindex="-1"><?= __('What is the schedule?') ?></h2>
        <?= $errorSummary(Wizard::STEP_SCHEDULE) ?>
        <p class="form-text">
            <?= __(
                'Add the times for activities and other parts of the day. Times are in the event timezone ({0}).',
                h($displayTimezone),
            ) ?>
        </p>
        <p class="fw-semibold" data-gathering-wizard-target="scheduleWindow" hidden></p>
        <div data-wizard-rows-target="list">
            <?php foreach ($scheduleRows as $scheduleRow) : ?>
                <?= $this->element('gatherings/wizard/schedule_row', [
                    'row' => $scheduleRow,
                    'activityOptions' => $selectedActivityNames,
                    'allowOther' => $branchEditable,
                    'rowErrors' => $rowErrors['schedule'][$scheduleRow['key']] ?? [],
                ]) ?>
            <?php endforeach; ?>
        </div>
        <p class="text-muted" data-wizard-rows-target="empty"<?= $scheduleRows === [] ? '' : ' hidden' ?>>
            <?= __('No schedule entries yet.') ?>
        </p>
        <button type="button" class="btn btn-outline-primary" data-action="wizard-rows#add"
            data-wizard-rows-target="addButton">
            <?= $this->Icon->render('calendar-plus') ?> <?= __('Add schedule entry') ?>
        </button>
        <template data-wizard-rows-target="template">
            <?= $this->element('gatherings/wizard/schedule_row', [
                'row' => $newScheduleRow,
                'activityOptions' => $selectedActivityNames,
                'allowOther' => $branchEditable,
                'rowErrors' => [],
            ]) ?>
        </template>
        <div class="visually-hidden" role="status" aria-live="polite" data-wizard-rows-target="status"></div>
        <template data-gathering-wizard-target="otherOption">
            <option value="other"><?= __('Other') ?></option>
        </template>
    </section>

    <section class="border rounded p-3 mb-3" id="gathering-wizard-step-7" aria-labelledby="gathering-review"
        data-gathering-wizard-target="panel" hidden>
        <h2 id="gathering-review" class="h5" tabindex="-1"><?= __('Review your gathering') ?></h2>
        <?= $errorSummary(Wizard::STEP_REVIEW) ?>
        <dl class="row">
            <?php
            $reviewFields = [
                'name' => __('Name'), 'branch_id' => __('Hosting group'), 'gathering_type_id' => __('Gathering type'),
                'start_date' => __('Start'), 'end_date' => __('End'), 'timezone' => __('Event timezone'),
                'location' => __('Location'), 'website_destination' => __('Calendar link'),
                'description' => __('Description'), 'preregister_url' => __('Pre-registration'),
                'preregister_closes_on' => __('Pre-registration closes'),
            ];
            foreach ($reviewFields as $field => $label) :
                ?>
                <dt class="col-sm-4"><?= h($label) ?></dt>
                <dd class="col-sm-8 text-break text-wrap" data-gathering-wizard-target="review"
                    data-field="<?= h($field) ?>"></dd>
            <?php endforeach; ?>
        </dl>
        <?php
        $reviewSections = ['staff' => __('Staff'), 'activities' => __('Activities'), 'schedule' => __('Schedule')];
        foreach ($reviewSections as $section => $heading) :
            ?>
            <h3 class="h6"><?= h($heading) ?></h3>
            <ul class="mb-3" data-gathering-wizard-target="reviewList" data-section="<?= h($section) ?>"></ul>
        <?php endforeach; ?>
        <p class="mb-0" data-gathering-wizard-target="timezoneNotice" hidden>
            <?= __('The event timezone changed. Schedule entries keep their local times in the new timezone.') ?>
        </p>
        <p class="mb-0"><?= __('Publishing the gathering on the kingdom calendar is a separate step.') ?></p>
    </section>

    <?= $this->element('wizard/actions', [
        'controller' => 'gathering-wizard',
        'cancelUrl' => $isRerun ? ['action' => 'view', $existing->public_id] : ['action' => 'index'],
        'submitLabel' => $isRerun ? __('Save changes') : __('Create Gathering'),
        'submitOptions' => ['data-gathering-form-target' => 'submitButton'],
    ]) ?>
    <?= $this->Form->end() ?>
    <?= $this->element('gatherings/public_page_info_modal') ?>
</div>
