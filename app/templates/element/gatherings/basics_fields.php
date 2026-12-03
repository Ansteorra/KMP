<?php
declare(strict_types=1);

/**
 * Name, hosting group and gathering type for the create forms.
 *
 * The hosting group is pre-filled only when the actor can create gatherings for exactly one group.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Gathering $gathering
 * @var array<int, string> $branches
 * @var array $gatheringTypes
 * @var bool $lockBranch
 * @var int $branchCount
 */
?>
<?= $this->Form->control('name', [
    'required' => true,
    'placeholder' => __('e.g., Spring Fighter Practice'),
]) ?>
<div class="row">
    <div class="col-md-6" data-gathering-form-target="branch">
        <div data-gathering-form-target="branchSelect">
            <?= $this->Form->control('branch_id', [
                'options' => $branches,
                'empty' => $lockBranch ? false : __('Select a hosting group'),
                'required' => true,
                'disabled' => $lockBranch,
                'label' => __('Hosting group'),
            ]) ?>
        </div>
        <?php if ($lockBranch) : ?>
            <?= $this->Form->hidden('branch_id', ['value' => $gathering->branch_id]) ?>
        <?php elseif ($branchCount > 1) : ?>
            <?php
            $comboAttributes = [
                'idPrefix' => 'gathering-host',
                'data-action' => 'ready->gathering-form#activateBranchAutocomplete',
            ];
            $selectedBranch = $gathering->branch_id;
            if ($selectedBranch !== null && isset($branches[$selectedBranch])) {
                $comboAttributes['data-ac-init-selection-value'] = json_encode([
                    'value' => $selectedBranch,
                    'text' => $branches[$selectedBranch],
                ]);
            }
            ?>
            <fieldset data-gathering-form-target="branchAutocomplete" disabled hidden>
                <?= $this->KMP->comboBoxControl(
                    $this->Form,
                    'branch_name',
                    'branch_id',
                    $branches,
                    __('Hosting group'),
                    true,
                    false,
                    $comboAttributes,
                ) ?>
            </fieldset>
        <?php endif; ?>
    </div>
    <div class="col-md-6">
        <?= $this->Form->control('gathering_type_id', [
            'options' => $gatheringTypes,
            'empty' => __('Select a gathering type'),
            'required' => true,
            'data-gathering-form-target' => 'gatheringTypeSelect',
            'aria-describedby' => 'gathering-type-availability gathering-type-description'
                . ($gathering->getError('gathering_type_id') ? ' gathering-type-id-error' : ''),
            'aria-invalid' => $gathering->getError('gathering_type_id') ? 'true' : 'false',
            'data-action' => 'change->gathering-form#gatheringTypeChanged',
        ]) ?>
        <p id="gathering-type-availability" class="form-text"
            role="status" data-gathering-form-target="typeAvailability">
            <?= __('The gathering type provides its default activities and waiver requirements.') ?>
        </p>
        <p id="gathering-type-description" class="form-text d-none"
            data-gathering-form-target="gatheringTypeDescription"></p>
    </div>
</div>
