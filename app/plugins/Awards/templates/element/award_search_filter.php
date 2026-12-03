<?php

/**
 * Award search by domain and name for the recommendation forms.
 *
 * Used inside the awards-rec-add controller. Results, the screen-reader status, and
 * the hidden domain field are filled in by rec-add-controller.js.
 *
 * @var \App\View\AppView $this
 * @var iterable<int|string, string> $awardsDomains Domain names keyed by id.
 */
?>
<div class="row g-2 mb-1">
    <div class="col-sm-4">
        <label class="form-label" for="award_domain_filter"><?= __('Domain') ?></label>
        <select
            class="form-select"
            id="award_domain_filter"
            aria-describedby="award_search_help"
            data-awards-rec-add-target="domainFilter"
            data-action="change->awards-rec-add#onDomainFilterChange"
        >
            <option value=""><?= __('All Domains') ?></option>
            <?php foreach ($awardsDomains as $domainId => $domainName) : ?>
                <option value="<?= h($domainId) ?>"><?= h($domainName) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-sm-8">
        <label class="form-label" for="award_search"><?= __('Find an Award') ?></label>
        <div class="input-group">
            <input
                type="text"
                class="form-control"
                id="award_search"
                placeholder="<?= h(__('Type part of an award name')) ?>"
                autocomplete="off"
                aria-describedby="award_search_help"
                aria-controls="award_descriptions"
                data-awards-rec-add-target="searchInput"
                data-action="input->awards-rec-add#onSearchInput keydown.enter->awards-rec-add#preventSubmit"
            />
            <button
                class="btn btn-outline-secondary"
                type="button"
                id="clear-search"
                aria-label="<?= h(__('Clear award search')) ?>"
                data-action="click->awards-rec-add#clearSearch"
            >
                <?= $this->Icon->render('x') ?>
            </button>
        </div>
    </div>
</div>
<div id="award_search_help" class="form-text mb-2">
    <?= __('Choose a domain, type part of an award name, or both.') ?>
</div>
<div
    id="award-search-results"
    class="visually-hidden"
    role="status"
    aria-live="polite"
    data-awards-rec-add-target="searchStatus"
></div>
<?= $this->Form->hidden('domain_id', [
    'data-awards-rec-add-target' => 'hiddenDomainId',
]) ?>
<div class="role p-3" id="award_descriptions" data-awards-rec-add-target="awardDescriptions"></div>
