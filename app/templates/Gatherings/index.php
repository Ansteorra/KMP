<?php

use Cake\ORM\TableRegistry;
/**
 * Gatherings Index - Tabbed Interface for Gathering Management
 *
 * This view provides a tabbed interface for viewing gatherings filtered by
 * temporal state using Turbo Frames for efficient content loading.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\User $user
 */
?>
<?php
$this->extend('/layout/TwitterBootstrap/dashboard');

echo $this->KMP->startBlock('title');
echo $this->KMP->getAppSetting('KMP.ShortSiteTitle') . ': Gatherings';
$this->KMP->endBlock();
?>
<div class="row align-items-start">
    <div class="col">
        <h3>
            Gatherings
        </h3>
    </div>
    <div class="col text-end">
        <?= $this->Html->link(
            '<kmp-icon name="calendar-event"  aria-hidden="true"></kmp-icon> Calendar View',
            ['action' => 'calendar'],
            ['class' => 'btn btn-info', 'escape' => false],
        ) ?>
        <?php
        $gatheringsTable = TableRegistry::getTableLocator()->get('Gatherings');
        $tempGathering = $gatheringsTable->newEmptyEntity();
        $branch_id = $branch_id ?? null;
        if ($branch_id) {
            $tempGathering->branch_id = $branch_id;
        }
        if ($user->checkCan('add', $tempGathering)) :
            ?>
            <?= $this->Html->link(
                ' ' . __('Quick create'),
                ['action' => 'add'],
                ['class' => 'btn btn-primary', 'icon' => 'circle-plus', 'data-turbo-frame' => '_top'],
            ) ?>
            <?= $this->Html->link(
                ' ' . __('Guided setup'),
                ['action' => 'wizard'],
                ['class' => 'btn btn-outline-primary', 'icon' => 'list-check', 'data-turbo-frame' => '_top'],
            ) ?>
        <?php endif; ?>
    </div>
</div>

<?= $this->element('dv_grid', [
    'gridKey' => 'Gatherings.index.main',
    'frameId' => 'gatherings-grid',
    'dataUrl' => $this->Url->build(['action' => 'gridData']),
]) ?>