<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$guided = $guided ?? false;
$descriptionHasError = $this->Form->isFieldError('description');
$siteTitle = (string)$this->KMP->getAppSetting('KMP.ShortSiteTitle', 'KMP');
// Browsers check this before submit; GatheringsTable enforces the same https-only rule on save.
$httpsPattern = '[Hh][Tt][Tt][Pp][Ss]://.+';
$httpsTitle = __('Enter a full URL starting with https://');
?>
<?php if ($guided) : ?>
    <?php
    // The group's own site is the default choice; the generated page stays the recommended alternative.
    // A rerun passes the gathering's current choice.
    $destination = (string)($this->Form->getSourceValue('website_destination') ?: ($destination ?? 'external'));
    $destinationHasError = $this->Form->isFieldError('website_destination');
    $destinations = [
        'external' => __("Link to your group's website"),
        'kmp' => __('{0} auto-generated gathering page (recommended)', $siteTitle),
        'none' => __('Show the gathering without a website link'),
    ];
    ?>
<section class="border rounded p-3 mb-3" id="gathering-wizard-step-3" aria-labelledby="gathering-public-details"
    data-gathering-wizard-target="panel">
    <h2 id="gathering-public-details" class="h5" tabindex="-1"><?= __('What should visitors see?') ?></h2>
    <?= $errorSummary ?? '' ?>
    <fieldset class="mb-3" data-action="change->gathering-wizard#updateWebsite"
        aria-describedby="website-destination-help<?= $destinationHasError ? ' website-destination-error' : '' ?>">
        <legend class="h6"><?= __('Where should the kingdom calendar link to this gathering?') ?></legend>
        <p class="form-text">
            <?= __('{0} can host a page with your event details, schedule, activities, and staff.', h($siteTitle)) ?>
        </p>
        <?php foreach ($destinations as $value => $optionLabel) : ?>
            <?php $checkedAttribute = $value === $destination ? ' checked' : ''; ?>
            <div class="form-check">
                <input class="form-check-input<?= $destinationHasError ? ' is-invalid' : '' ?>" type="radio"
                    name="website_destination" id="website-destination-<?= h($value) ?>" value="<?= h($value) ?>"
                    required<?= $checkedAttribute ?>>
                <label class="form-check-label" for="website-destination-<?= h($value) ?>">
                    <?= h($optionLabel) ?>
                </label>
                <?php if ($value === 'kmp') : ?>
                    <button type="button" class="btn btn-link btn-sm p-0 ms-1 align-baseline"
                        data-bs-toggle="modal" data-bs-target="#gathering-page-info" aria-haspopup="dialog">
                        <?= $this->Icon->render('info-circle') ?> <?= __('Learn more') ?><span
                            class="visually-hidden"> <?= __('about the {0} gathering page', h($siteTitle)) ?></span>
                    </button>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <p class="form-text mb-0" id="website-destination-help">
            <?= __('This choice applies after the gathering is published to the kingdom calendar.') ?>
        </p>
        <?php if ($destinationHasError) : ?>
            <div class="invalid-feedback d-block" id="website-destination-error">
                <?= h(implode(' ', (array)$this->Form->getContext()->error('website_destination'))) ?>
            </div>
        <?php endif; ?>
    </fieldset>
    <div data-gathering-wizard-target="externalFields">
<?php else : ?>
<fieldset class="border rounded p-3 mt-3">
    <legend class="float-none w-auto px-2 h5"><?= __('Public event details') ?></legend>
<?php endif; ?>
    <?= $this->Form->control('website_url', [
        'type' => 'url',
        'label' => $guided ? __('Gathering webpage or local group website') : __('External event website (optional)'),
        'placeholder' => 'https://…',
        'pattern' => $httpsPattern,
        'title' => $httpsTitle,
        'help' => $guided ? __('Enter the full URL, starting with https://.')
            : __(
                'The kingdom calendar opens this website when you provide a URL. It must start with https://. '
                . 'Leave it blank to link to the enabled {0} public event page.',
                h($siteTitle),
            ),
    ]) ?>
    <?php if ($guided) : ?>
    </div>
    <?php else : ?>
        <?= $this->Form->control('public_page_enabled', [
            'type' => 'checkbox',
            'label' => __('Enable {0} public event page', $siteTitle),
            'help' => __(
                'You can preview the page after saving. Publishing to the kingdom calendar is a separate step. '
                . 'If both website options are blank or off, a published event appears without a website link.',
            ),
        ]) ?>
    <?php endif; ?>
    <?= $this->Form->label('description', __('Event description'), ['class' => 'form-label mb-1']) ?>
    <p id="description-help" class="form-text mt-0 mb-2">
        <?= h(__(
            'Include admission, parking, accessibility, and what attendees should bring. Use Markdown for formatting. '
            . 'After saving, use Schedule, Activities, and Staff to add more public details.',
        )) ?>
    </p>
    <?= $this->Form->control('description', [
        'type' => 'textarea',
        'rows' => 4,
        'label' => false,
        'data-controller' => $guided ? null : 'markdown-editor',
        'data-gathering-wizard-target' => $guided ? 'description' : null,
        'data-markdown-editor-min-height-value' => '200px',
        'aria-describedby' => 'description-help' . ($descriptionHasError ? ' description-error' : ''),
        'aria-invalid' => $descriptionHasError ? 'true' : 'false',
    ]) ?>
    <?php if ($guided) : ?>
    <details class="border rounded p-3">
        <summary class="fw-semibold mb-2"><?= __('Add a pre-registration link (optional)') ?></summary>
    <?php endif; ?>
    <div class="row">
        <div class="col-md-7">
            <?= $this->Form->control('preregister_url', [
                'type' => 'url',
                'label' => __('Pre-Registration Link'),
                'placeholder' => 'https://…',
                'pattern' => $httpsPattern,
                'title' => $httpsTitle,
                'help' => __(
                    'Link to an external registration or payment page from the calendar and {0} event page. '
                    . 'It must start with https://.',
                    h($siteTitle),
                ),
            ]) ?>
        </div>
        <div class="col-md-5">
            <?= $this->Form->control('preregister_closes_on', [
                'type' => 'date',
                'label' => __('Pre-Registration Closes'),
                'empty' => true,
                'help' => __(
                    'Last day the pre-registration link is shown. Leave blank to keep it open until the event.',
                ),
            ]) ?>
        </div>
    </div>
    <?php if ($guided) : ?>
    </details>
</section>
    <?php else : ?>
</fieldset>
    <?php endif; ?>
