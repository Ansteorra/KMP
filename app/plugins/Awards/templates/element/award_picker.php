<?php

/**
 * Award field for the recommendation forms.
 *
 * One grouped combobox searches and chooses the award. Browse-by-type chips sit under it
 * until an award is chosen, then a detail card shows the chosen award. rec-add-controller.js
 * fills the combobox, chips, and card from AwardsController::allAwardsForSearch and sets
 * the hidden domain field from the chosen award.
 *
 * @var \App\View\AppView $this
 */

echo $this->KMP->comboBoxControl(
    $this->Form,
    'award_name',
    'award_id',
    [],
    __('Award'),
    true,
    false,
    [
        'data-awards-rec-add-target' => 'award',
        'data-action' => 'ready->awards-rec-add#acConnected change->awards-rec-add#onAwardChange',
        'data-ac-list-on-empty-value' => 'false',
        'data-ac-empty-message-value' => __('No awards match. Try fewer letters.'),
        'placeholder' => __('Type an award or barony'),
        'describedBy' => 'award-picker-help',
    ],
);
?>
<div class="award-picker-extras mb-3">
    <div class="award-browse" data-awards-rec-add-target="browse" hidden>
        <div class="form-text mt-0 mb-1" id="award-browse-label"><?= __('Browse by type') ?></div>
        <div
            class="award-type-chips"
            role="group"
            aria-labelledby="award-browse-label"
            data-awards-rec-add-target="typeChips"
        ></div>
    </div>
    <div id="award-picker-help" class="form-text" data-awards-rec-add-target="awardHelp">
        <?= __('Search by name, or pick a type to browse.') ?>
    </div>
    <div
        class="alert alert-warning award-load-error mt-2 mb-0"
        role="alert"
        data-awards-rec-add-target="awardLoadError"
        hidden
    >
        <span><?= __("The award list didn't load, so you can't choose an award yet.") ?></span>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-action="awards-rec-add#retryAwardList">
            <?= __('Try again') ?>
        </button>
    </div>
    <div class="card award-detail mt-2" data-awards-rec-add-target="awardDetail" hidden>
        <div class="card-body">
            <div class="award-detail-badges" data-awards-rec-add-target="awardBadges"></div>
            <p class="mb-0" data-awards-rec-add-target="awardDescription"></p>
        </div>
    </div>
    <div class="visually-hidden" role="status" aria-live="polite" data-awards-rec-add-target="awardStatus"></div>
</div>
<?= $this->Form->hidden('domain_id', ['data-awards-rec-add-target' => 'hiddenDomainId']) ?>
