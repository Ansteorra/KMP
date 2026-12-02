<?php
declare(strict_types=1);

use Awards\Model\Entity\Bestowal;
use Awards\Model\Entity\BestowalTodoTemplateItem;
use Awards\Services\BestowalCourtSlotService;

/**
 * @var \App\View\AppView $this
 * @var \Awards\Model\Entity\Bestowal $bestowal
 * @var array{heraldNotes: bool, crownFields: bool} $protectedFieldAccess
 */

$this->extend('/layout/TwitterBootstrap/view_record');

$memberName = $bestowal->getRecipientName();
$protectedFieldAccess ??= ['heraldNotes' => false, 'crownFields' => false];
$canChangeTerminalState = $bestowal->isCompleted() && count($terminalStateOptions ?? []) > 1
    && $user->checkCan('updateState', $bestowal);
$canCancel = (string)$bestowal->lifecycle_status === Bestowal::LIFECYCLE_OPEN
    && $user->checkCan('cancel', $bestowal);

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': ' . __('View Bestowal') . ' - ' . h($memberName);
$this->KMP->endBlock();

echo $this->KMP->startBlock('pageTitle');
echo h($memberName);
$this->KMP->endBlock();

echo $this->KMP->startBlock('recordActions');
echo '<div class="d-flex flex-wrap justify-content-end gap-2">';
if ($canChangeTerminalState) {
    echo $this->Form->button(__('Change terminal state'), [
        'type' => 'button', 'class' => 'btn btn-outline-secondary btn-sm',
        'data-bs-toggle' => 'modal', 'data-bs-target' => '#changeTerminalStateModal',
    ]);
}
if ($user->checkCan('edit', $bestowal)) {
    echo $this->Form->button(
        __(' Edit'),
        [
            'type' => 'button',
            'class' => 'btn btn-primary btn-sm edit-bestowal', 'icon' => 'pencil',
            'data-bs-toggle' => 'modal',
            'data-bs-target' => '#editBestowalModal',
            'data-controller' => 'outlet-btn',
            'data-action' => 'click->outlet-btn#fireNotice',
            'data-outlet-btn-btn-data-value' => json_encode(
                ['id' => $bestowal->id],
                JSON_THROW_ON_ERROR,
            ),
        ],
    );
}
if ($canCancel) {
    echo $this->Html->tag(
        'button',
        __('Cancel Bestowal'),
        [
            'type' => 'button',
            'class' => 'btn btn-danger btn-sm',
            'data-bs-toggle' => 'modal',
            'data-bs-target' => '#cancelBestowalModal',
        ],
    );
}
echo '</div>';
$this->KMP->endBlock();

echo $this->KMP->startBlock('modals');
if ($canChangeTerminalState) {
    echo $this->element('bestowalChangeTerminalStateModal', compact('bestowal', 'terminalStateOptions'));
}
if ($user->checkCan('edit', $bestowal)) {
    echo $this->element('bestowalEditModal', [
        'modalId' => 'editBestowalModal',
        'initialBestowalId' => $bestowal->id,
    ]);
}
if ($canCancel) {
    echo $this->element('bestowalCancelModal', compact('bestowal'));
}
$this->KMP->endBlock();

echo $this->KMP->startBlock('recordDetails');
?>
<tr>
    <th scope="row"><?= __('Member') ?></th>
    <td>
        <?php if ($bestowal->member_id && $user->checkCan('view', $bestowal->member ?? 'Members')) : ?>
            <?= $this->Html->link(
                h($memberName),
                ['plugin' => null, 'controller' => 'Members', 'action' => 'view', $bestowal->member_id],
            ) ?>
        <?php else : ?>
            <?= h($memberName) ?>
        <?php endif; ?>
    </td>
</tr>
<tr>
    <th scope="row"><?= __('Award to Bestow') ?></th>
    <td>
        <?php if ($bestowal->hasValue('award')) : ?>
            <?= h($bestowal->award->abbreviation ?? $bestowal->award->name ?? '') ?>
            <?php if ($bestowal->award->hasValue('level') && !empty($bestowal->award->level->name)) : ?>
                (<?= h($bestowal->award->level->name) ?>)
            <?php endif; ?>
        <?php else : ?>
            <span class="text-muted"><?= __('Not set') ?></span>
        <?php endif; ?>
    </td>
</tr>
<tr>
    <th scope="row"><?= $bestowal->isCompleted() ? __('Terminal state') : __('Lifecycle Status') ?></th>
    <td><?= h(ucfirst((string)($bestowal->lifecycle_status ?? Bestowal::LIFECYCLE_OPEN))) ?></td>
</tr>
<?php if ($bestowal->isCompleted()) : ?>
<tr>
    <th scope="row"><?= __('Close date') ?></th>
    <td>
        <?php if ($bestowal->bestowed_at !== null) : ?>
            <time datetime="<?= h($bestowal->bestowed_at->format(DATE_ATOM)) ?>">
                <?= h($this->Timezone->date($bestowal->bestowed_at)) ?>
            </time>
        <?php else : ?>
            <span class="text-muted"><?= __('Not recorded') ?></span>
        <?php endif; ?>
    </td>
</tr>
<?php endif; ?>
<tr>
    <th scope="row"><?= __('Source') ?></th>
    <td><?= h($bestowal->source) ?></td>
</tr>
<tr>
    <th scope="row"><?= __('Gathering') ?></th>
    <td>
        <?php if ($bestowal->hasValue('gathering')) : ?>
            <?php if ($user->checkCan('view', $bestowal->gathering)) : ?>
                <?= $this->Html->link(
                    $bestowal->gathering->name,
                    [
                        'plugin' => null,
                        'controller' => 'Gatherings',
                        'action' => 'view',
                        $bestowal->gathering->public_id,
                        '?' => ['tab' => 'gathering-bestowals'],
                    ],
                ) ?>
            <?php else : ?>
                <?= h($bestowal->gathering->name) ?>
            <?php endif; ?>
        <?php endif; ?>
    </td>
</tr>
<?php
$courtSlotLabel = (new BestowalCourtSlotService())->formatCourtSlotDisplay($bestowal);
if ($courtSlotLabel !== '') :
    ?>
<tr>
    <th scope="row"><?= __('Court session') ?></th>
    <td><?= h($courtSlotLabel) ?></td>
</tr>
<?php endif; ?>
<?php if (trim((string)($bestowal->specialty ?? '')) !== '') : ?>
<tr>
    <th scope="row"><?= __('Specialty') ?></th>
    <td><?= h((string)$bestowal->specialty) ?></td>
</tr>
<?php endif; ?>
<?php if ($protectedFieldAccess['heraldNotes']) : ?>
<tr>
    <th scope="row"><?= __('Herald Notes') ?></th>
    <td><?= $this->Text->autoParagraph(h((string)($bestowal->herald_notes ?? ''))) ?></td>
</tr>
<?php endif; ?>
<?php if ($protectedFieldAccess['crownFields']) : ?>
<tr>
    <th scope="row"><?= __('Noble Notes') ?></th>
    <td><?= $this->Text->autoParagraph(h((string)($bestowal->noble_notes ?? ''))) ?></td>
</tr>
<tr>
    <th scope="row"><?= __('Reason Summary') ?></th>
    <td><?= $this->Text->autoParagraph(h((string)($bestowal->reason_summary ?? ''))) ?></td>
</tr>
<tr>
    <th scope="row"><?= __('Linked Recommendations') ?></th>
    <td>
        <?php if (!empty($bestowal->recommendations)) : ?>
            <ul class="list-unstyled mb-0">
                <?php foreach ($bestowal->recommendations as $recommendation) : ?>
                    <?php
                    $recommendationLabel = ($recommendation->award->abbreviation
                        ?? $recommendation->award->name
                        ?? __('Award')) . ' — ' . $recommendation->getRecipientName();
                    $recommendationReason = trim((string)($recommendation->reason ?? ''));
                    ?>
                    <li class="mb-3">
                        <div class="fw-semibold">
                            <?= $this->Html->link(
                                $recommendationLabel,
                                [
                                    'plugin' => 'Awards',
                                    'controller' => 'Recommendations',
                                    'action' => 'view',
                                    $recommendation->id,
                                ],
                            ) ?>
                        </div>
                        <?php
                        if (
                            !empty($recommendation->requester_sca_name)
                            || $recommendation->hasValue('requester')
                        ) :
                            ?>
                            <div class="text-muted small">
                                <?= __('Recommended by') ?>
                                <?= h($recommendation->requester->sca_name ?? $recommendation->requester_sca_name) ?>
                            </div>
                        <?php endif; ?>
                        <div class="mt-1">
                            <span class="fw-semibold"><?= __('Reason:') ?></span>
                            <?php if ($recommendationReason !== '') : ?>
                                <?= $this->Text->autoParagraph(h($recommendationReason)) ?>
                            <?php else : ?>
                                <span class="text-muted"><?= __('No reason recorded') ?></span>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else : ?>
            <span class="text-muted"><?= __('None') ?></span>
        <?php endif; ?>
    </td>
</tr>
<?php endif; ?>
<?php
$this->KMP->endBlock();

$todoItems = $todoItems ?? [];
$todoEligibility = $todoEligibility ?? [];
$todoGatingTotal = $todoGatingTotal ?? 0;
$todoGatingDone = $todoGatingDone ?? 0;
$allGatingComplete = $allGatingComplete ?? false;
$lifecycleStatus = (string)($bestowal->lifecycle_status ?? '');
$alreadyGiven = $bestowal->isCompleted();
$currentPageUrl = $this->Url->build([
    'plugin' => 'Awards',
    'controller' => 'Bestowals',
    'action' => 'view',
    $bestowal->id,
]);
$gatingPercent = $todoGatingTotal > 0 ? (int)round($todoGatingDone / $todoGatingTotal * 100) : 0;
?>
<?php $this->KMP->startBlock('tabButtons'); ?>
<button class="nav-link" id="nav-bestowalTodos-tab" data-bs-toggle="tab" data-bs-target="#nav-bestowalTodos"
    type="button" role="tab" aria-controls="nav-bestowalTodos" aria-selected="false"
    data-detail-tabs-target="tabBtn" data-tab-order="5" style="order: 5;"><?= __('To-Dos') ?>
    <?php if ($todoGatingTotal > 0) : ?>
        <span class="badge bg-secondary"><?= h($todoGatingDone . '/' . $todoGatingTotal) ?></span>
    <?php endif; ?>
</button>
<button class="nav-link" id="nav-notes-tab" data-bs-toggle="tab" data-bs-target="#nav-notes"
    type="button" role="tab" aria-controls="nav-notes" aria-selected="false"
    data-detail-tabs-target="tabBtn" data-tab-order="10" style="order: 10;">
    <?= __('Notes') ?>
</button>
<?php $this->KMP->endBlock(); ?>
<?php $this->KMP->startBlock('tabContent'); ?>
<div class="related tab-pane fade m-3" id="nav-bestowalTodos" role="tabpanel"
    aria-labelledby="nav-bestowalTodos-tab" data-detail-tabs-target="tabContent" tabindex="0"
    style="order: 5;">
    <h4 class="h5"><?= __('Preparation checks') ?></h4>
    <?= $this->element('bestowal_todo_checklist', [
        'todoItems' => $todoItems,
        'terminalStateByTodoId' => $terminalStateByTodoId ?? [],
        'todoEligibility' => $todoEligibility,
        'todoRequirementStatus' => $todoRequirementStatus ?? [],
        'todoBlockedStatus' => $todoBlockedStatus ?? [],
        'todoGatingTotal' => $todoGatingTotal,
        'todoGatingDone' => $todoGatingDone,
        'gatingPercent' => $gatingPercent,
        'currentPageUrl' => $currentPageUrl,
    ]) ?>

    <?php if ($user->checkCan('updateState', $bestowal)) : ?>
        <div class="border-top pt-3">
            <?php if ($alreadyGiven) : ?>
                <p class="mb-0">
                    <kmp-icon name="award" class="text-success me-1" aria-hidden="true"></kmp-icon>
                    <?= h(__('This bestowal has been marked {0}.', ucfirst($lifecycleStatus))) ?>
                </p>
            <?php elseif (!$bestowal->allowsActionItemMutations()) : ?>
                <p class="mb-0"><?= h($bestowal->actionItemReadOnlyReason()) ?></p>
            <?php elseif (!empty($terminalTodos)) : ?>
                <p><?= __('Complete the lead terminal To-Do above and choose its completion outcome.') ?></p>
                <?php /* Older snapshots retain their original controls until explicit synchronization. */ ?>
                <div class="d-flex flex-wrap gap-2">
                    <?php foreach ($terminalTodos as $terminalTodo) : ?>
                        <?php if (
                            !empty($todoEligibility[$terminalTodo->id])
                            && BestowalTodoTemplateItem::terminalOutcomesFor($terminalTodo) === []
) : ?>
                            <?= $this->Form->postLink(
                                __('Mark {0}', ucfirst(BestowalTodoTemplateItem::terminalStatusFor($terminalTodo))),
                                ['plugin' => 'Awards', 'controller' => 'Bestowals', 'action' => 'markGiven'],
                                [
                                    'class' => 'btn btn-primary',
                                    'data' => [
                                        'bestowalId' => $bestowal->id,
                                        'terminalItemId' => $terminalTodo->id,
                                        'current_page' => $currentPageUrl,
                                    ],
                                    'confirm' => $terminalTodo->complete_confirmation,
                                    'aria-label' => __(
                                        'Complete {0}: mark {1}',
                                        $terminalTodo->title,
                                        ucfirst(BestowalTodoTemplateItem::terminalStatusFor($terminalTodo)),
                                    ),
                                ],
                            ) ?>
                        <?php endif; ?>
                        <?php if (
                            !empty($todoEligibility[$terminalTodo->id]) && $terminalTodo->isCompleted()
                            && BestowalTodoTemplateItem::terminalOutcomesFor($terminalTodo) !== []
) : ?>
                            <?= $this->Form->create(null, [
                                'url' => ['plugin' => 'Awards', 'controller' => 'Bestowals', 'action' => 'markGiven'],
                            ]) ?>
                            <?= $this->Form->hidden('bestowalId', ['value' => $bestowal->id]) ?>
                            <?= $this->Form->hidden('terminalItemId', ['value' => $terminalTodo->id]) ?>
                            <?= $this->element('bestowal_terminal_outcome_field', ['item' => $terminalTodo]) ?>
                            <?= $this->Form->button(__('Finalize bestowal'), [
                                'class' => 'btn btn-primary',
                                'data-confirm-message' => $terminalTodo->complete_confirmation,
                            ]) ?>
                            <?= $this->Form->end() ?>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php elseif ($allGatingComplete) : ?>
                <?= $this->Form->postLink(
                    '<kmp-icon name="award" class="me-1" aria-hidden="true"></kmp-icon>' . __('Mark Given'),
                    ['plugin' => 'Awards', 'controller' => 'Bestowals', 'action' => 'markGiven'],
                    [
                        'escapeTitle' => false,
                        'class' => 'btn btn-primary',
                        'data' => ['bestowalId' => $bestowal->id, 'current_page' => $currentPageUrl],
                        'confirm' => __('Mark this bestowal as given?'),
                    ],
                ) ?>
                <p class="form-text mb-0">
                    <?= __('All required checks are complete.') ?>
                </p>
            <?php else : ?>
                <button type="button" class="btn btn-primary" disabled
                    aria-describedby="mark-given-help"><?= __('Mark Given') ?></button>
                <p class="form-text mb-0" id="mark-given-help">
                    <?= __('Complete all required checks before the bestowal can be marked given.') ?>
                </p>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
<div class="related tab-pane fade m-3" id="nav-notes" role="tabpanel"
    aria-labelledby="nav-notes-tab" data-detail-tabs-target="tabContent" data-tab-order="10"
    tabindex="0" style="order: 10;">
    <?= $this->cell('Notes', [
        'entity_id' => $bestowal->id,
        'entity_type' => Bestowal::ACTION_ITEM_ENTITY_TYPE,
        'viewPrivate' => false,
        'canCreate' => $user->checkCan('addNote', $bestowal),
    ]) ?>
</div>
<?php $this->KMP->endBlock(); ?>
