<?php
declare(strict_types=1);

/**
 * Explains the auto-generated public gathering page offered by the creation wizard.
 *
 * @var \App\View\AppView $this
 */
$siteTitle = (string)$this->KMP->getAppSetting('KMP.ShortSiteTitle', 'KMP');
$examples = [
    [
        'image' => 'help/gathering-page-example-header.webp',
        'width' => 760,
        'height' => 613,
        'alt' => __(
            'Example gathering page header showing the event name, dates and times, time zone, address, '
            . 'hosting group, an Add to Calendar link, RSVP and Find Location buttons, the gathering creator, '
            . 'and a countdown to the start.',
        ),
        'caption' => __('The top of the page: when and where, Add to Calendar, RSVP, and directions.'),
    ],
    [
        'image' => 'help/gathering-page-example-details.webp',
        'width' => 760,
        'height' => 549,
        'alt' => __(
            'Example gathering page sections showing the About This Event description '
            . 'and a Planned Activities list with each activity name and icon.',
        ),
        'caption' => __('Further down: your description, schedule, and planned activities.'),
    ],
];
?>
<div class="modal fade" id="gathering-page-info" tabindex="-1" aria-labelledby="gathering-page-info-title"
    aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title h5" id="gathering-page-info-title">
                    <?= __('About the {0} gathering page', h($siteTitle)) ?>
                </h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal"
                    aria-label="<?= h(__('Close')) ?>"></button>
            </div>
            <div class="modal-body" tabindex="0" role="region"
                aria-label="<?= h(__('Gathering page explanation and examples')) ?>">
                <p>
                    <?= __(
                        '{0} builds a public web page for your gathering from the details you enter, and keeps it up '
                        . 'to date when you edit the gathering. You do not need a website of your own. Once the '
                        . 'gathering is published, the kingdom calendar links to this page.',
                        h($siteTitle),
                    ) ?>
                </p>
                <h3 class="h6"><?= __('What visitors see') ?></h3>
                <ul>
                    <li><?= __('The name, dates and times in the event time zone, location, and hosting group') ?></li>
                    <li><?= __('An Add to Calendar download, your pre-registration link, and RSVP for members') ?></li>
                    <li><?= __('Your description, schedule, and planned activities') ?></li>
                    <li><?= __('The stewards and staff you choose to show, with contact links') ?></li>
                    <li><?= __('Directions to the location') ?></li>
                </ul>
                <p>
                    <?= __(
                        'After you create the gathering, add its schedule, activities, and staff from the gathering '
                        . 'tabs, and preview the page before publishing.',
                    ) ?>
                </p>
                <h3 class="h6"><?= __('Example') ?></h3>
                <?php foreach ($examples as $example) : ?>
                    <figure class="figure d-block">
                        <img src="<?= h($this->Url->image($example['image'])) ?>" alt="<?= h($example['alt']) ?>"
                            class="figure-img img-fluid border rounded" loading="lazy"
                            width="<?= $example['width'] ?>" height="<?= $example['height'] ?>">
                        <figcaption class="figure-caption"><?= h($example['caption']) ?></figcaption>
                    </figure>
                <?php endforeach; ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= __('Close') ?></button>
            </div>
        </div>
    </div>
</div>
