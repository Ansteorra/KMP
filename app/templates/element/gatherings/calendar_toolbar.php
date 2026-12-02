<?php
declare(strict_types=1);

/**
 * Gatherings Calendar Toolbar
 *
 * Contains all the controls that should NOT reload when filters change:
 * - Month/week navigation controls
 * - Filter dropdown
 * - View mode switcher
 * - Filter pills container
 *
 * @var \App\View\AppView $this
 * @var array $gridState Complete grid state object
 * @var array $calendarMeta Calendar metadata
 * @var string $viewMode Current view mode (month, week, list)
 */

use Cake\ORM\TableRegistry;

$year = $calendarMeta['year'] ?? (int)date('Y');
$month = $calendarMeta['month'] ?? (int)date('m');
$selectedBranch = $calendarMeta['selectedBranch'] ?? null;
$startDate = $calendarMeta['startDate'] ?? null;
$prevMonth = $calendarMeta['prevMonth'] ?? null;
$nextMonth = $calendarMeta['nextMonth'] ?? null;
$queryParams = $calendarMeta['queryParams'] ?? $this->getRequest()->getQueryParams();
$todayDate = $calendarMeta['todayDate'] ?? date('Y-m-d');

// Remove pagination when building navigation URLs
unset($queryParams['page']);

$baseParams = $queryParams;
$identity = $this->getRequest()->getAttribute('identity');

$buildFrameUrl = function (array $overrides = []) use ($baseParams) {
    $params = array_merge($baseParams, $overrides);
    foreach ($params as $key => $value) {
        if ($value === null) {
            unset($params[$key]);
        }
    }

    return [
        'controller' => 'Gatherings',
        'action' => 'calendarGridData',
        '?' => $params,
    ];
};

// Calculate week start date for week view
$weekStartDate = null;
if ($viewMode === 'week' && $startDate instanceof DateTimeInterface) {
    $weekStartDate = clone $startDate;
    $weekDay = (int)$weekStartDate->format('w');
    if ($weekDay > 0) {
        $weekStartDate->modify("-{$weekDay} days");
    }
}

// Build navigation URLs
if ($viewMode === 'week' && $weekStartDate instanceof DateTimeInterface) {
    $prevWeek = (clone $weekStartDate)->modify('-7 days');
    $nextWeek = (clone $weekStartDate)->modify('+7 days');

    $prevUrl = $buildFrameUrl([
        'year' => $prevWeek->format('Y'),
        'month' => $prevWeek->format('m'),
        'week_start' => $prevWeek->format('Y-m-d'),
        'scroll_to_today' => null,
    ]);

    $nextUrl = $buildFrameUrl([
        'year' => $nextWeek->format('Y'),
        'month' => $nextWeek->format('m'),
        'week_start' => $nextWeek->format('Y-m-d'),
        'scroll_to_today' => null,
    ]);

    $todayUrl = $buildFrameUrl([
        'year' => substr($todayDate, 0, 4),
        'month' => substr($todayDate, 5, 2),
        'week_start' => $todayDate,
        'scroll_to_today' => '1',
    ]);
} else {
    $prevUrl = $prevMonth
        ? $buildFrameUrl([
            'year' => $prevMonth->format('Y'),
            'month' => $prevMonth->format('m'),
            'week_start' => null,
            'scroll_to_today' => null,
        ])
        : null;
    $nextUrl = $nextMonth
        ? $buildFrameUrl([
            'year' => $nextMonth->format('Y'),
            'month' => $nextMonth->format('m'),
            'week_start' => null,
            'scroll_to_today' => null,
        ])
        : null;
    $todayUrl = $buildFrameUrl([
        'year' => substr($todayDate, 0, 4),
        'month' => substr($todayDate, 5, 2),
        'week_start' => null,
        'scroll_to_today' => '1',
    ]);
}

$weekLinkStart = $weekStartDate
    ?? ($startDate instanceof DateTimeInterface
        ? $startDate
        : new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)));

$monthUrl = $buildFrameUrl(['view' => 'month', 'week_start' => null, 'scroll_to_today' => null]);
$weekUrl = $buildFrameUrl([
    'view' => 'week',
    'week_start' => $weekLinkStart instanceof DateTimeInterface ? $weekLinkStart->format('Y-m-d') : date('Y-m-d'),
    'scroll_to_today' => null,
]);
$listUrl = $buildFrameUrl(['view' => 'list', 'week_start' => null, 'scroll_to_today' => null]);

$gatheringsTable = TableRegistry::getTableLocator()->get('Gatherings');
$tempGathering = $gatheringsTable->newEmptyEntity();
$canAddGathering = $identity && $identity->checkCan('add', $tempGathering);
?>

<div class="row mb-3 align-items-center">
    <div class="col-md-6">
        <h3 class="mb-0">
            <kmp-icon name="calendar-event"  aria-hidden="true"></kmp-icon>
            <?= $selectedBranch ? h($selectedBranch) . ' ' : '' ?><?= __('Calendar') ?>
        </h3>
    </div>
    <div class="col-md-6 text-end d-flex justify-content-end gap-2">
        <a class="btn btn-outline-secondary" href="<?= $this->Url->build(['action' => 'index']) ?>"
            data-turbo-frame="_top">
            <kmp-icon name="menu-2"  aria-hidden="true"></kmp-icon> <?= __('List View') ?>
        </a>
        <?php if ($canAddGathering) : ?>
            <a class="btn btn-primary" href="<?= $this->Url->build(['action' => 'add']) ?>" data-turbo-frame="_top">
                <kmp-icon name="circle-plus"  aria-hidden="true"></kmp-icon> <?= __('Quick create') ?>
            </a>
            <a class="btn btn-outline-primary" href="<?= $this->Url->build(['action' => 'wizard']) ?>"
                data-turbo-frame="_top">
                <kmp-icon name="list-check"  aria-hidden="true"></kmp-icon> <?= __('Guided setup') ?>
            </a>
        <?php endif; ?>
    </div>
</div>

<?= $this->element('grid_view_tabs', [
    'gridState' => $gridState,
    'controllerName' => 'grid-view',
    'ariaLabel' => __('Saved calendar views'),
]) ?>

<div class="card mb-3">
    <div class="card-body">
        <div class="row align-items-center g-2">
            <div class="col-auto">
                <?php if ($prevUrl) : ?>
                    <?= $this->Html->link('<kmp-icon name="chevron-left"  aria-hidden="true"></kmp-icon>'
                        . '<span class="visually-hidden">'
                        . h($viewMode === 'week' ? __('Previous Week') : __('Previous Month')) . '</span>', $prevUrl, [
                        'escape' => false,
                        'class' => 'btn btn-outline-primary',
                        'title' => $viewMode === 'week' ? __('Previous Week') : __('Previous Month'),
                        'aria-label' => $viewMode === 'week' ? __('Previous Week') : __('Previous Month'),
                        'data-turbo-frame' => 'gatherings-calendar-grid-table',
                        'data-gatherings-calendar-nav' => 'prev',
                    ]) ?>
                <?php endif; ?>
            </div>
            <div class="col text-center">
                <h4 class="mb-0" data-gatherings-calendar-header>
                    <?= $startDate
                        ? h($this->Timezone->format($startDate, null, 'F Y'))
                        : sprintf('%s %s', date('F'), date('Y')) ?>
                </h4>
            </div>
            <div class="col-auto">
                <?php if ($nextUrl) : ?>
                    <?= $this->Html->link('<kmp-icon name="chevron-right"  aria-hidden="true"></kmp-icon>'
                        . '<span class="visually-hidden">'
                        . h($viewMode === 'week' ? __('Next Week') : __('Next Month')) . '</span>', $nextUrl, [
                        'escape' => false,
                        'class' => 'btn btn-outline-primary',
                        'title' => $viewMode === 'week' ? __('Next Week') : __('Next Month'),
                        'aria-label' => $viewMode === 'week' ? __('Next Week') : __('Next Month'),
                        'data-turbo-frame' => 'gatherings-calendar-grid-table',
                        'data-gatherings-calendar-nav' => 'next',
                    ]) ?>
                <?php endif; ?>
            </div>
            <div class="col-auto">
                <?= $this->Html->link(__('Today'), $todayUrl, [
                    'class' => 'btn btn-outline-secondary',
                    'data-turbo-frame' => 'gatherings-calendar-grid-table',
                    'data-gatherings-calendar-nav' => 'today',
                ]) ?>
            </div>
            <div class="col-auto">
                <?= $this->element('dv_custom_filter_controls') ?>
            </div>
            <div class="col-auto">
                <div class="btn-group" role="group" aria-label="<?= __('View mode') ?>">
                    <?= $this->Html->link('<kmp-icon name="calendar-month"  aria-hidden="true"></kmp-icon>'
                        . '<span class="visually-hidden">' . h(__('Month View')) . '</span>'
                        . '<kmp-icon name="check" aria-hidden="true" data-calendar-view-indicator class="ms-1'
                        . ($viewMode === 'month' ? '' : ' d-none') . '"></kmp-icon>', $monthUrl, [
                        'escape' => false,
                        'class' => 'btn btn-sm ' . ($viewMode === 'month' ? 'btn-primary' : 'btn-outline-primary'),
                        'title' => __('Month View'),
                        'aria-label' => __('Month View'),
                        'aria-current' => $viewMode === 'month' ? 'true' : null,
                        'data-calendar-view-mode' => 'month',
                        'data-turbo-frame' => 'gatherings-calendar-grid-table',
                    ]) ?>
                    <?= $this->Html->link('<kmp-icon name="calendar-week"  aria-hidden="true"></kmp-icon>'
                        . '<span class="visually-hidden">' . h(__('Week View')) . '</span>'
                        . '<kmp-icon name="check" aria-hidden="true" data-calendar-view-indicator class="ms-1'
                        . ($viewMode === 'week' ? '' : ' d-none') . '"></kmp-icon>', $weekUrl, [
                        'escape' => false,
                        'class' => 'btn btn-sm ' . ($viewMode === 'week' ? 'btn-primary' : 'btn-outline-primary'),
                        'title' => __('Week View'),
                        'aria-label' => __('Week View'),
                        'aria-current' => $viewMode === 'week' ? 'true' : null,
                        'data-calendar-view-mode' => 'week',
                        'data-turbo-frame' => 'gatherings-calendar-grid-table',
                    ]) ?>
                    <?= $this->Html->link('<kmp-icon name="list"  aria-hidden="true"></kmp-icon>'
                        . '<span class="visually-hidden">' . h(__('List View')) . '</span>'
                        . '<kmp-icon name="check" aria-hidden="true" data-calendar-view-indicator class="ms-1'
                        . ($viewMode === 'list' ? '' : ' d-none') . '"></kmp-icon>', $listUrl, [
                        'escape' => false,
                        'class' => 'btn btn-sm ' . ($viewMode === 'list' ? 'btn-primary' : 'btn-outline-primary'),
                        'title' => __('List View'),
                        'aria-label' => __('List View'),
                        'aria-current' => $viewMode === 'list' ? 'true' : null,
                        'data-calendar-view-mode' => 'list',
                        'data-turbo-frame' => 'gatherings-calendar-grid-table',
                    ]) ?>
                </div>
            </div>
            <div class="col-auto">
                <?php
                // Build feed URL with current filter params (same format the feed action accepts)
                $feedParams = [];
                if (!empty($queryParams['filter']) && is_array($queryParams['filter'])) {
                    $feedParams['filter'] = $queryParams['filter'];
                }
                $feedUrl = $this->Url->build(
                    ['controller' => 'Gatherings', 'action' => 'feed', '?' => $feedParams],
                    ['fullBase' => true],
                );
                $baseFeedUrl = $this->Url->build(
                    ['controller' => 'Gatherings', 'action' => 'feed'],
                    ['fullBase' => true],
                );
                ?>
                <div class="dropdown">
                    <button class="btn btn-sm btn-outline-success dropdown-toggle" type="button"
                        data-bs-toggle="dropdown" aria-expanded="false"
                        title="<?= __('Subscribe to Calendar') ?>">
                        <kmp-icon name="rss"  aria-hidden="true"></kmp-icon> <?= __('Subscribe') ?>
                    </button>
                    <div class="dropdown-menu dropdown-menu-end p-3" style="min-width: 350px;">
                        <h6 class="dropdown-header px-0"><?= __('Subscribe to Calendar Feed') ?></h6>
                        <p class="text-muted small mb-2">
                            <?= __(
                                'Copy this URL and add it as a calendar subscription in your calendar app '
                                . '(Google Calendar, Apple Calendar, Outlook, etc.).',
                            ) ?>
                        </p>
                        <div class="input-group input-group-sm">
                            <input type="text" class="form-control" id="calendarFeedUrl"
                                data-base-feed-url="<?= h($baseFeedUrl) ?>"
                                value="<?= h($feedUrl) ?>" readonly
                                data-controller="clipboard"
                                data-action="focus->clipboard#selectSource">
                            <button class="btn btn-outline-primary" type="button"
                                data-controller="clipboard"
                                data-action="clipboard#copy"
                                data-clipboard-source-selector-value="#calendarFeedUrl"
                                data-clipboard-success-message-value="<?=
                                    h(__('Calendar feed URL copied to clipboard.')) ?>">
                                <kmp-icon name="clipboard"  aria-hidden="true"></kmp-icon>
                                <span class="visually-hidden"><?= __('Copy calendar feed URL') ?></span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="row mt-3">
            <div class="col-12 d-flex flex-wrap gap-2 align-items-center grid-view-badges"
                data-filter-pills-container></div>
        </div>
    </div>
</div>
