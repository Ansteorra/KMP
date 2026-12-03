<?php
declare(strict_types=1);

/**
 * Re-geocode gatherings whose coordinates an earlier restore rounded to whole degrees.
 *
 * @var \App\View\AppView $this
 * @var array<\App\Model\Entity\Gathering> $gatherings
 */
$this->extend('/layout/TwitterBootstrap/dashboard');
$this->assign('title', __('Gathering Map Repair'));

$mapsApiKey = (string)$this->KMP->getAppSetting('GoogleMaps.ApiKey', '');
$formatDegrees = static fn($value): string => (string)(int)round((float)$value);
?>

<div class="content" data-controller="gathering-coordinate-repair"
    data-gathering-coordinate-repair-api-key-value="<?= h($mapsApiKey) ?>">
    <h1 class="h3 mb-3"><?= __('Gathering Map Repair') ?></h1>
    <p>
        <?= __('An earlier database restore rounded some gathering map locations to whole degrees, which can '
            . 'put directions miles away from the site. This page looks up each saved address again. A result is '
            . 'only offered when it falls inside the rounded area, so a lookup that finds a different place is '
            . 'never saved.') ?>
    </p>

    <?php if ($gatherings === []) : ?>
        <div class="alert alert-success" role="status"><?= __('No gathering map locations need repair.') ?></div>
    <?php elseif ($mapsApiKey === '') : ?>
        <div class="alert alert-warning">
            <?= __('Set the {0} app setting to look up addresses.', '<code>GoogleMaps.ApiKey</code>') ?>
            <?= $this->Html->link(__('Open App Settings'), ['controller' => 'AppSettings', 'action' => 'index']) ?>
        </div>
    <?php endif; ?>

    <?php if ($gatherings !== []) : ?>
        <?= $this->Form->create(null, ['url' => ['action' => 'repairCoordinates']]) ?>
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <button type="button" class="btn btn-primary" data-gathering-coordinate-repair-target="lookup"
                data-action="gathering-coordinate-repair#lookup" <?= $mapsApiKey === '' ? 'disabled' : '' ?>>
                <?= __('Look up addresses') ?>
            </button>
            <?= $this->Form->button(__('Save selected locations'), [
                'type' => 'submit',
                'class' => 'btn btn-success',
                'data-gathering-coordinate-repair-target' => 'save',
                'disabled' => true,
            ]) ?>
            <p class="mb-0" role="status" aria-live="polite" data-gathering-coordinate-repair-target="status">
                <?= __n(
                    '{0} gathering needs its map location repaired.',
                    '{0} gatherings need their map locations repaired.',
                    count($gatherings),
                    count($gatherings),
                ) ?>
            </p>
        </div>
        <noscript>
            <div class="alert alert-warning"><?= __('Looking up addresses requires JavaScript.') ?></div>
        </noscript>

        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <caption class="visually-hidden"><?= __('Gatherings with rounded map locations') ?></caption>
                <thead>
                    <tr>
                        <th scope="col"><?= __('Gathering') ?></th>
                        <th scope="col"><?= __('Address') ?></th>
                        <th scope="col"><?= __('Saved (rounded)') ?></th>
                        <th scope="col"><?= __('Looked up') ?></th>
                        <th scope="col"><?= __('Save') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($gatherings as $gathering) : ?>
                        <?php $checkboxId = 'repair-apply-' . $gathering->id; ?>
                        <tr data-gathering-coordinate-repair-target="row"
                            data-address="<?= h($gathering->location) ?>"
                            data-latitude="<?= h($gathering->latitude) ?>"
                            data-longitude="<?= h($gathering->longitude) ?>">
                            <th scope="row" class="fw-normal">
                                <?= $this->Html->link(
                                    h($gathering->name),
                                    ['action' => 'view', $gathering->public_id],
                                    ['escape' => false],
                                ) ?>
                                <div class="small text-body-secondary">
                                    <?= h($gathering->start_date?->format('Y-m-d')) ?>
                                </div>
                            </th>
                            <td><?= h($gathering->location) ?></td>
                            <td>
                                <?= h($formatDegrees($gathering->latitude)) ?>,
                                <?= h($formatDegrees($gathering->longitude)) ?>
                            </td>
                            <td data-repair-field="result">
                                <span class="text-body-secondary"><?= __('Not looked up yet') ?></span>
                            </td>
                            <td>
                                <input type="hidden" name="repairs[<?= h($gathering->id) ?>][latitude]" value=""
                                    data-repair-field="latitude">
                                <input type="hidden" name="repairs[<?= h($gathering->id) ?>][longitude]" value=""
                                    data-repair-field="longitude">
                                <div class="form-check mb-0">
                                    <input class="form-check-input" type="checkbox" value="1" disabled
                                        id="<?= h($checkboxId) ?>" name="repairs[<?= h($gathering->id) ?>][apply]"
                                        data-repair-field="apply"
                                        data-action="gathering-coordinate-repair#selectionChanged">
                                    <label class="form-check-label" for="<?= h($checkboxId) ?>">
                                        <span class="visually-hidden">
                                            <?= __('Save the looked-up location for {0}', h($gathering->name)) ?>
                                        </span>
                                        <span aria-hidden="true"><?= __('Save') ?></span>
                                    </label>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= $this->Form->end() ?>
    <?php endif; ?>
</div>
