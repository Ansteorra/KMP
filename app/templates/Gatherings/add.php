<?php
declare(strict_types=1);

/**
 * Quick Create: the minimum fields for a new gathering.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Gathering $gathering
 * @var array<int, string> $branches
 * @var array $gatheringTypes
 * @var array $gatheringTypesByBranch
 * @var bool $lockBranch
 * @var int $branchCount
 */

$this->extend('/layout/TwitterBootstrap/dashboard');
$this->assign('title', __('Quick Create Gathering'));
$guidedUrl = ['action' => 'wizard'];
if ($this->getRequest()->getQuery('start_date')) {
    $guidedUrl['?'] = ['start_date' => (string)$this->getRequest()->getQuery('start_date')];
}
?>

<div class="gatherings form content">
    <h1 class="h3 mb-2"><?= $this->element('backButton') ?> <?= __('Quick Create Gathering') ?></h1>
    <p class="mb-3">
        <?= __('Enter the essentials now. You can add staff, activities, a schedule, and public page details later.') ?>
        <?= $this->Html->link(__('Use Guided Setup instead'), $guidedUrl) ?>
    </p>

    <?= $this->Form->create($gathering, [
        'data-controller' => 'gathering-form',
        'data-action' => 'change->gathering-form#branchChanged submit->gathering-form#validateHostingGroup',
        'data-gathering-form-types-by-branch-value' => json_encode($gatheringTypesByBranch),
        'data-gathering-form-hosting-group-error-value' => __('Select a hosting group from the list.'),
    ]) ?>
    <section class="border rounded p-3 mb-3" aria-labelledby="quick-create-basics">
        <h2 id="quick-create-basics" class="h5"><?= __('What are you planning?') ?></h2>
        <?= $this->element('gatherings/basics_fields', compact(
            'branches',
            'gatheringTypes',
            'lockBranch',
            'branchCount',
            'gathering',
        )) ?>
    </section>

    <section class="border rounded p-3 mb-3" aria-labelledby="quick-create-when-where">
        <h2 id="quick-create-when-where" class="h5"><?= __('When and where will it happen?') ?></h2>
        <?= $this->element('gatherings/when_where_fields') ?>
        <p class="form-text mb-0">
            <?= __('The kingdom calendar links to the hosting group\'s website when it has one, '
                . 'otherwise to the generated gathering page. You can change this later.') ?>
        </p>
    </section>

    <div class="d-flex flex-wrap gap-2 justify-content-end">
        <?= $this->Html->link(__('Cancel'), ['action' => 'index'], ['class' => 'btn btn-outline-secondary']) ?>
        <?= $this->Form->button(__('Create Gathering'), [
            'class' => 'btn btn-primary',
            'data-gathering-form-target' => 'submitButton',
        ]) ?>
    </div>
    <?= $this->Form->end() ?>
</div>
