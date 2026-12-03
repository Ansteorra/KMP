<?php
declare(strict_types=1);

namespace App\Controller;

use App\KMP\GridColumns\GatheringsGridColumns;
use App\KMP\TimezoneHelper;
use App\Model\Entity\GatheringActivity;
use App\Services\CsvExportService;
use App\Services\GatheringActivityAuthorizationService;
use App\Services\GatheringActivityPresentationService;
use App\Services\GatheringActivityService;
use App\Services\GatheringCloneService;
use App\Services\GatheringCoordinateRepairService;
use App\Services\GatheringFormOptionsService;
use App\Services\GatheringScheduleService;
use App\Services\GatheringWizard\GatheringWizardException;
use App\Services\GatheringWizard\GatheringWizardForm;
use App\Services\GatheringWizard\GatheringWizardService;
use App\Services\ICalendarService;
use App\Services\IconCatalog;
use App\Services\PublicCalendarService;
use App\Services\PublicCalendarSettings;
use App\Services\ReferenceCatalogue;
use App\Services\Security\OfflineIdentity;
use Cake\Cache\Cache;
use Cake\Event\EventInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\I18n\DateTime as CakeDateTime;
use Cake\Routing\Router;
use DateTime;
use DateTimeInterface;
use DateTimeZone;
use Exception;

/**
 * Gatherings Controller
 *
 * Manages gatherings (events) with activity selection and waiver tracking.
 * Enables gathering stewards to create gatherings with basic information
 * and automatically determines required waivers based on selected activities.
 *
 * @property \App\Model\Table\GatheringsTable $Gatherings
 * @method \App\Model\Entity\Gathering[]|\Cake\Datasource\ResultSetInterface paginate($object = null, array $settings = [])
 */
class GatheringsController extends AppController
{
    use DataverseGridTrait;

    /**
     * Fields Quick Create accepts; everything else is filled in by Guided Setup or the editor.
     */
    private const QUICK_CREATE_FIELDS = [
        'name', 'branch_id', 'gathering_type_id', 'start_date', 'end_date', 'timezone',
        'location', 'latitude', 'longitude',
    ];

    /**
     * Service dependency injection configuration
     *
     * @var array<string> Service injection configuration
     */
    public static array $inject = [
        CsvExportService::class,
        GatheringActivityService::class,
        GatheringCloneService::class,
        GatheringScheduleService::class,
        ICalendarService::class,
    ];

    /**
     * Initialize controller
     *
     * @return void
     */
    public function initialize(): void
    {
        parent::initialize();

        // Authorize model-level operations
        $this->Authorization->authorizeModel(
            'index',
            'add',
            'gridData',
            'calendar',
            'calendarGridData',
            'mobileCalendar',
            'mobileCalendarData',
            'repairCoordinates',
        );
    }

    /**
     * Before filter callback
     *
     * @param \Cake\Event\EventInterface $event The beforeFilter event
     * @return \Cake\Http\Response|null|void
     */
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);

        // Allow public access to landing page, kingdom calendar, calendar download, and feed
        $this->Authentication->allowUnauthenticated(['publicLanding', 'publicCalendar', 'downloadCalendar', 'feed']);
    }

    /**
     * Index method
     *
     * Lists all gatherings with filtering options.
     *
     * @return \Cake\Http\Response|null|void Renders view
     */
    public function index()
    {
        // Dataverse grid handles all data loading via gridData action
        // This action now only renders the dv_grid shell defined in the template
        $this->set('user', $this->Authentication->getIdentity());
    }

    /**
     * Grid Data provider for gatherings index dv_grid
     *
     * @param \App\Services\CsvExportService $csvExportService CSV export service
     * @return \Cake\Http\Response|null
     */
    public function gridData(CsvExportService $csvExportService)
    {
        $securityGathering = $this->Gatherings->newEmptyEntity();
        $this->Authorization->authorize($securityGathering, 'index');

        $currentUser = $this->Authentication->getIdentity();
        $userTimezone = TimezoneHelper::getUserTimezone($currentUser);

        $systemViews = GatheringsGridColumns::getSystemViews(['timezone' => $userTimezone]);
        $queryContext = $this->resolveDataverseGridQueryContext([
            'gridKey' => 'Gatherings.index.main',
            'gridColumnsClass' => GatheringsGridColumns::class,
            'systemViews' => $systemViews,
            'defaultSystemView' => 'sys-gatherings-this-month',
            'defaultSort' => ['Gatherings.start_date' => 'DESC'],
        ]);
        $contain = [];
        if ($queryContext->loadsColumn('branch_id')) {
            $contain['Branches'] = ['fields' => ['id', 'name']];
        }
        if ($queryContext->loadsColumn('gathering_type_id')) {
            $contain['GatheringTypes'] = ['fields' => ['id', 'name']];
        }
        if ($queryContext->loadsAny(['activity_count', 'activity_filter'])) {
            $contain['GatheringActivities'] = [
                'fields' => [
                    'GatheringActivities.id', 'GatheringActivities.name',
                    'GatheringActivities.activity_type', 'GatheringActivities.display_order',
                ],
            ];
        }

        $baseQuery = $this->Gatherings->find()
            ->select([
                'Gatherings.id',
                'Gatherings.public_id',
                'Gatherings.name',
                'Gatherings.branch_id',
                'Gatherings.gathering_type_id',
                'Gatherings.start_date',
                'Gatherings.end_date',
                'Gatherings.location',
                'Gatherings.cancelled_at',
                'Gatherings.created',
                'Gatherings.modified',
            ])
            ->contain($contain)
            ->leftJoinWith('GatheringActivities')
            ->distinct();

        $result = $this->processDataverseGrid([
            'gridKey' => 'Gatherings.index.main',
            'gridColumnsClass' => GatheringsGridColumns::class,
            'baseQuery' => $baseQuery,
            'tableName' => 'Gatherings',
            'defaultSort' => ['Gatherings.start_date' => 'DESC'],
            'defaultPageSize' => 25,
            'systemViews' => $systemViews,
            'defaultSystemView' => 'sys-gatherings-this-month',
            'showAllTab' => false,
            'canAddViews' => true,
            'canFilter' => true,
            'canExportCsv' => true,
            'showFilterPills' => true,
        ]);

        if (!empty($result['isCsvExport'])) {
            return $this->handleCsvExport($result, $csvExportService, 'gatherings');
        }

        // Set view variables for dv_grid_* elements
        $this->set([
            'data' => $result['data'],
            'gatherings' => $result['data'],
            'gridState' => $result['gridState'],
            'columns' => $result['columnsMetadata'],
            'visibleColumns' => $result['visibleColumns'],
            'dropdownFilterColumns' => $result['dropdownFilterColumns'],
            'filterOptions' => $result['filterOptions'],
            'currentFilters' => $result['currentFilters'],
            'currentSearch' => $result['currentSearch'],
            'currentView' => $result['currentView'],
            'availableViews' => $result['availableViews'],
            'gridKey' => $result['gridKey'],
            'currentSort' => $result['currentSort'],
            'currentMember' => $result['currentMember'],
            'rowActions' => GatheringsGridColumns::getRowActions(),
        ]);

        // Build URLs for grid
        $queryParams = $this->request->getQueryParams();
        $dataUrl = Router::url(['action' => 'gridData']);
        $tableDataUrl = $dataUrl;
        if (!empty($queryParams)) {
            $tableDataUrl .= '?' . http_build_query($queryParams);
        }

        // Determine which template to render based on Turbo-Frame header
        $turboFrame = $this->request->getHeaderLine('Turbo-Frame');
        $frameId = 'gatherings-grid';

        if ($turboFrame === $frameId . '-table') {
            $this->set('tableFrameId', $frameId . '-table');
            $this->viewBuilder()->disableAutoLayout();
            $this->viewBuilder()->setTemplate('../element/dv_grid_table');
        } else {
            $this->set('frameId', $frameId);
            $this->set('dataUrl', $dataUrl);
            $this->set('tableDataUrl', $tableDataUrl);
            $this->viewBuilder()->disableAutoLayout();
            $this->viewBuilder()->setTemplate('../element/dv_grid_content');
        }
    }

    /**
     * Calendar view method
     *
     * Displays gatherings in an interactive calendar format with month/week/list views.
     * Allows users to view, filter, and mark attendance for gatherings.
     *
     * @return \Cake\Http\Response|null|void Renders calendar view
     */
    public function calendar()
    {
        $securityGathering = $this->Gatherings->newEmptyEntity();
        $this->Authorization->authorize($securityGathering, 'index');

        $currentUser = $this->Authentication->getIdentity();
        $userTimezone = TimezoneHelper::getUserTimezone($currentUser);
        $timezone = new DateTimeZone($userTimezone);
        $today = new DateTime('now', $timezone);

        $defaultYear = (int)$today->format('Y');
        $defaultMonth = (int)$today->format('m');
        $defaultView = $this->request->getQuery('view', 'month');

        $this->set(compact('defaultYear', 'defaultMonth', 'defaultView'));
    }

    /**
     * Dataverse grid data provider for calendar layout
     *
     * @param \App\Services\CsvExportService $csvExportService CSV export service
     * @return \Cake\Http\Response|null
     */
    public function calendarGridData(CsvExportService $csvExportService)
    {
        $securityGathering = $this->Gatherings->newEmptyEntity();
        $this->Authorization->authorize($securityGathering, 'index');

        $currentUser = $this->Authentication->getIdentity();
        $userTimezone = TimezoneHelper::getUserTimezone($currentUser);
        $timezone = new DateTimeZone($userTimezone);
        $today = new DateTime('now', $timezone);

        $year = (int)$this->request->getQuery('year', $today->format('Y'));
        $month = (int)$this->request->getQuery('month', $today->format('m'));
        $view = $this->request->getQuery('view', 'month');
        $weekStartParam = $this->request->getQuery('week_start');
        $scrollToToday = $this->request->getQuery('scroll_to_today') === '1';

        if ($scrollToToday) {
            $year = (int)$today->format('Y');
            $month = (int)$today->format('m');
            $weekStartParam = $today->format('Y-m-d');
        }

        if ($year < 1900 || $year > 2100) {
            $year = (int)$today->format('Y');
        }
        if ($month < 1 || $month > 12) {
            $month = (int)$today->format('m');
        }
        if (!in_array($view, ['month', 'week', 'list'], true)) {
            $view = 'month';
        }

        if ($view === 'week') {
            $startDate = null;

            if (is_string($weekStartParam) && $weekStartParam !== '') {
                try {
                    $startDate = new DateTime($weekStartParam, $timezone);
                } catch (Exception $exception) {
                    $startDate = null;
                }
            }

            if ($startDate === null) {
                $startDate = new DateTime('now', $timezone);
            }

            $startDate->setTime(0, 0, 0);
            $year = (int)$startDate->format('Y');
            $month = (int)$startDate->format('m');
        } else {
            $startDate = new DateTime(sprintf('%04d-%02d-01', $year, $month), $timezone);
        }
        $endDate = (clone $startDate)->modify('last day of this month')->setTime(23, 59, 59);

        $calendarStart = clone $startDate;
        $dayOfWeek = (int)$calendarStart->format('w');
        if ($dayOfWeek > 0) {
            $calendarStart->modify("-{$dayOfWeek} days");
        }

        $calendarEnd = clone $endDate;
        $endDayOfWeek = (int)$calendarEnd->format('w');
        if ($endDayOfWeek < 6) {
            $calendarEnd->modify('+' . (6 - $endDayOfWeek) . ' days');
        }

        $calendarStartUtc = TimezoneHelper::toUtc($calendarStart->format('Y-m-d H:i:s'), $userTimezone);
        $calendarEndUtc = TimezoneHelper::toUtc($calendarEnd->format('Y-m-d H:i:s'), $userTimezone);

        $calendarStartUtcString = $calendarStartUtc->format('Y-m-d H:i:s');
        $calendarEndUtcString = $calendarEndUtc->format('Y-m-d H:i:s');

        $baseQuery = $this->Gatherings->find()
            ->select([
                'Gatherings.id',
                'Gatherings.public_id',
                'Gatherings.name',
                'Gatherings.branch_id',
                'Gatherings.gathering_type_id',
                'Gatherings.start_date',
                'Gatherings.end_date',
                'Gatherings.location',
                'Gatherings.preregister_url',
                'Gatherings.preregister_closes_on',
                'Gatherings.cancelled_at',
                'Gatherings.created',
                'Gatherings.modified',
            ])
            ->contain([
                'Branches' => ['fields' => ['id', 'name', 'public_id']],
                'GatheringTypes' => ['fields' => ['id', 'name', 'color']],
                'GatheringActivities',
                'GatheringAttendances' => [
                    'conditions' => ['GatheringAttendances.member_id' => $currentUser->id],
                    'fields' => ['id', 'gathering_id', 'member_id'],
                ],
            ])
            ->leftJoinWith('GatheringActivities')
            ->distinct()
            ->where([
                'OR' => [
                    [
                        'Gatherings.start_date >=' => $calendarStartUtcString,
                        'Gatherings.start_date <=' => $calendarEndUtcString,
                    ],
                    [
                        'Gatherings.end_date >=' => $calendarStartUtcString,
                        'Gatherings.end_date <=' => $calendarEndUtcString,
                    ],
                    [
                        'Gatherings.start_date <' => $calendarStartUtcString,
                        'Gatherings.end_date >' => $calendarEndUtcString,
                    ],
                ],
            ])
            ->orderBy(['Gatherings.start_date' => 'ASC']);

        $result = $this->processDataverseGrid([
            'gridKey' => 'Gatherings.calendar.main',
            'gridColumnsClass' => GatheringsGridColumns::class,
            'baseQuery' => $baseQuery,
            'tableName' => 'Gatherings',
            'defaultSort' => ['Gatherings.start_date' => 'ASC'],
            'disablePagination' => true,
            'showAllTab' => true,
            'showViewTabs' => true,
            'canAddViews' => true,
            'canFilter' => true,
            'canExportCsv' => false,
            'enableColumnPicker' => false,
            'showFilterPills' => true,
        ]);

        if (!empty($result['isCsvExport'])) {
            return $this->handleCsvExport($result, $csvExportService, 'gatherings-calendar');
        }

        foreach ($result['data'] as $gathering) {
            if (isset($gathering->gathering_activities)) {
                $gathering->activity_count = count($gathering->gathering_activities);
            }
        }

        $currentFilters = $result['currentFilters'] ?? [];
        $branchName = null;
        $branchFilter = $currentFilters['branch_id'] ?? null;

        if (is_array($branchFilter)) {
            $branchFilter = $branchFilter[0] ?? null;
        }

        if ($branchFilter) {
            $branchName = $this->Gatherings->Branches->find()
                ->select(['name'])
                ->where(['Branches.public_id' => $branchFilter])
                ->first()
                ?->name;
        }

        $prevMonth = (clone $startDate)->modify('-1 month');
        $nextMonth = (clone $startDate)->modify('+1 month');

        $queryParams = $this->request->getQueryParams();
        if ($view === 'week' && empty($queryParams['week_start']) && $startDate instanceof DateTimeInterface) {
            $queryParams['week_start'] = $startDate->format('Y-m-d');
        }

        $calendarMeta = [
            'year' => $year,
            'month' => $month,
            'view' => $view,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'calendarStart' => $calendarStart,
            'calendarEnd' => $calendarEnd,
            'prevMonth' => $prevMonth,
            'nextMonth' => $nextMonth,
            'selectedBranch' => $branchName,
            'queryParams' => $queryParams,
            'todayDate' => $today->format('Y-m-d'),
        ];

        $this->set([
            'gatherings' => $result['data'],
            'gridState' => $result['gridState'],
            'columns' => $result['columnsMetadata'],
            'visibleColumns' => $result['visibleColumns'],
            'searchableColumns' => GatheringsGridColumns::getSearchableColumns(),
            'dropdownFilterColumns' => $result['dropdownFilterColumns'],
            'filterOptions' => $result['filterOptions'],
            'currentFilters' => $currentFilters,
            'currentSearch' => $result['currentSearch'],
            'gridKey' => $result['gridKey'],
            'currentSort' => $result['currentSort'],
            'currentMember' => $result['currentMember'],
            'frameId' => 'gatherings-calendar-grid',
            'customElement' => 'gatherings/calendar_renderer',
            'customElementOptions' => [
                'calendarMeta' => $calendarMeta,
                'viewMode' => $view,
            ],
            'rowActions' => [],
        ]);

        $turboFrame = $this->request->getHeaderLine('Turbo-Frame');

        if ($turboFrame === 'gatherings-calendar-grid-table') {
            // Inner frame: just calendar grid (reloads with filters/navigation)
            $this->set('data', $result['data']);
            $this->set('tableFrameId', 'gatherings-calendar-grid-table');
            $this->viewBuilder()->disableAutoLayout();
            $this->viewBuilder()->setTemplate('../element/dv_grid_table');
        } else {
            // Outer frame: toolbar + calendar grid (toolbar doesn't reload)
            $this->set('data', $result['data']);
            $this->set('calendarMeta', $calendarMeta);
            $this->viewBuilder()->disableAutoLayout();
            $this->viewBuilder()->setTemplate('../element/gatherings/calendar_content');
        }
    }

    /**
     * Quick view method for calendar modal
     *
     * Returns a simplified view of a gathering for the calendar quick view modal.
     * This provides essential information without the full page layout.
     *
     * @param string|null $publicId Gathering public id.
     * @return \Cake\Http\Response|null|void Renders quick view partial
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function quickView($publicId = null)
    {
        $gathering = $this->Gatherings->find('byPublicId', [$publicId])
            ->contain([
                'Branches' => ['fields' => ['id', 'name']],
                'GatheringTypes' => ['fields' => ['id', 'name', 'color', 'clonable']],
                'GatheringActivities',
                'GatheringAttendances' => [
                    'Members' => ['fields' => ['id', 'sca_name']],
                    'conditions' => [
                        'OR' => [
                            'GatheringAttendances.share_with_kingdom' => true,
                        ],
                    ],
                ],
                'Creators' => ['fields' => ['id', 'sca_name']],
            ])
            ->select([
                'id',
                'public_id',
                'name',
                'description',
                'start_date',
                'end_date',
                'location',
                'latitude',
                'longitude',
                'preregister_url',
                'preregister_closes_on',
                'cancelled_at',
                'branch_id',
                'gathering_type_id',
                'created',
                'modified',
            ])
            ->firstOrFail();

        // Limit attendances to 10 for the quick view
        if (!empty($gathering->gathering_attendances)) {
            $gathering->gathering_attendances = array_slice($gathering->gathering_attendances, 0, 10);
        }

        $this->Authorization->authorize($gathering);

        // Check if current user is attending
        $currentUser = $this->Authentication->getIdentity();
        $userAttendance = $this->Gatherings->GatheringAttendances
            ->find()
            ->where([
                'gathering_id' => $gathering->id,
                'member_id' => $currentUser->id,
            ])
            ->first();

        // Check if user can still attend (gathering hasn't ended)
        // Compare against start of today; Cake\I18n\Date is not a DateTimeInterface in
        // Chronos 3, so DateTime (end_date) vs Date comparisons are unreliable.
        $today = CakeDateTime::now()->startOfDay();
        $canAttend = $gathering->end_date >= $today;

        $this->set(compact('gathering', 'userAttendance', 'canAttend'));
    }

    /**
     * Attendance Modal - Returns the attendance modal content for AJAX loading
     *
     * This action provides the attendance modal form dynamically for use in the calendar view.
     * It reuses the attendGatheringModal element to ensure consistent UI and functionality.
     *
     * @param string|null $id Gathering ID
     * @return void
     */
    public function attendanceModal($id = null)
    {
        $this->request->allowMethod(['get']);

        $gathering = $this->Gatherings->get($id, [
            'contain' => [
                'Branches' => ['fields' => ['id', 'name']],
                'GatheringTypes' => ['fields' => ['id', 'name']],
            ],
            'fields' => [
                'id',
                'name',
                'start_date',
                'end_date',
                'branch_id',
                'gathering_type_id',
            ],
        ]);

        $this->Authorization->authorize($gathering, 'quickView');

        $currentUser = $this->Authentication->getIdentity();

        // Check if editing existing attendance
        $attendanceId = $this->request->getQuery('attendance_id');
        $userAttendance = null;

        if ($attendanceId) {
            $userAttendance = $this->Gatherings->GatheringAttendances
                ->find()
                ->where([
                    'id' => $attendanceId,
                    'member_id' => $currentUser->id,
                    'gathering_id' => $id,
                ])
                ->first();
        }

        // Render just the modal content (not full layout)
        $this->viewBuilder()->setLayout('ajax');
        $this->set(compact('gathering', 'userAttendance', 'currentUser'));
    }

    /**
     * All gatherings method - Filtered gathering listing with export capability
     *
     * Provides gathering listing with temporal filtering (this_month, next_month, future, previous),
     * pagination, and CSV export. Uses user timezone for accurate month boundary calculations.
     *
     * @param \App\Services\CsvExportService $csvExportService CSV export service
     * @param string $state Temporal filter state (this_month|next_month|future|previous)
     * @return \Cake\Http\Response|null|void Renders gathering list or returns CSV export
     * @throws \Cake\Http\Exception\NotFoundException When invalid state provided
     * @see https://github.com/Ansteorra/KMP/blob/main/docs/4.6-gatherings-system.md For complete gatherings documentation
     */
    public function allGatherings(CsvExportService $csvExportService, $state)
    {
        // Validate state parameter to prevent invalid filter attempts
        if (!in_array($state, ['this_month', 'next_month', 'future', 'previous'])) {
            throw new NotFoundException('Invalid gathering state filter');
        }

        // Create security entity for authorization checking
        $securityGathering = $this->Gatherings->newEmptyEntity();
        $this->Authorization->authorize($securityGathering, 'index');

        // Build base query with optimized association loading
        $gatheringsQuery = $this->Gatherings->find()
            ->select([
                'Gatherings.id',
                'Gatherings.public_id',
                'Gatherings.name',
                'Gatherings.start_date',
                'Gatherings.end_date',
                'Gatherings.branch_id',
                'Gatherings.gathering_type_id',
                'Gatherings.created',
            ])
            ->contain([
                'Branches' => ['fields' => ['id', 'name']],
                'GatheringTypes' => ['fields' => ['id', 'name']],
                'GatheringActivities',
                'Creators' => ['fields' => ['id', 'sca_name']],
            ]);

        // Apply temporal filtering based on current date and month boundaries
        // Use user's timezone for accurate month boundary calculations
        $currentUser = $this->Authentication->getIdentity();
        $userTimezone = TimezoneHelper::getUserTimezone($currentUser);
        $timezone = new DateTimeZone($userTimezone);

        $today = new DateTime('now', $timezone);
        $today->setTime(0, 0, 0); // Set to start of day for accurate comparisons

        // Calculate month boundaries in user's timezone
        $thisMonthStart = new DateTime('first day of this month', $timezone);
        $thisMonthStart->setTime(0, 0, 0);

        $thisMonthEnd = new DateTime('last day of this month', $timezone);
        $thisMonthEnd->setTime(23, 59, 59);

        $nextMonthStart = new DateTime('first day of next month', $timezone);
        $nextMonthStart->setTime(0, 0, 0);

        $nextMonthEnd = new DateTime('last day of next month', $timezone);
        $nextMonthEnd->setTime(23, 59, 59);

        // Convert boundaries to UTC for database queries (gatherings are stored in UTC)
        $thisMonthStartUtc = TimezoneHelper::toUtc($thisMonthStart->format('Y-m-d H:i:s'), $userTimezone);
        $thisMonthEndUtc = TimezoneHelper::toUtc($thisMonthEnd->format('Y-m-d H:i:s'), $userTimezone);
        $nextMonthStartUtc = TimezoneHelper::toUtc($nextMonthStart->format('Y-m-d H:i:s'), $userTimezone);
        $nextMonthEndUtc = TimezoneHelper::toUtc($nextMonthEnd->format('Y-m-d H:i:s'), $userTimezone);

        switch ($state) {
            case 'this_month':
                // Gatherings that overlap with the current calendar month
                $gatheringsQuery = $gatheringsQuery->where([
                    'OR' => [
                        // Starts this month
                        [
                            'Gatherings.start_date >=' => $thisMonthStartUtc->format('Y-m-d H:i:s'),
                            'Gatherings.start_date <=' => $thisMonthEndUtc->format('Y-m-d H:i:s'),
                        ],
                        // Ends this month
                        [
                            'Gatherings.end_date >=' => $thisMonthStartUtc->format('Y-m-d H:i:s'),
                            'Gatherings.end_date <=' => $thisMonthEndUtc->format('Y-m-d H:i:s'),
                        ],
                        // Spans across this month
                        [
                            'Gatherings.start_date <' => $thisMonthStartUtc->format('Y-m-d H:i:s'),
                            'Gatherings.end_date >' => $thisMonthEndUtc->format('Y-m-d H:i:s'),
                        ],
                    ],
                ]);
                break;
            case 'next_month':
                // Gatherings that overlap with next calendar month
                $gatheringsQuery = $gatheringsQuery->where([
                    'OR' => [
                        // Starts next month
                        [
                            'Gatherings.start_date >=' => $nextMonthStartUtc->format('Y-m-d H:i:s'),
                            'Gatherings.start_date <=' => $nextMonthEndUtc->format('Y-m-d H:i:s'),
                        ],
                        // Ends next month
                        [
                            'Gatherings.end_date >=' => $nextMonthStartUtc->format('Y-m-d H:i:s'),
                            'Gatherings.end_date <=' => $nextMonthEndUtc->format('Y-m-d H:i:s'),
                        ],
                        // Spans across next month
                        [
                            'Gatherings.start_date <' => $nextMonthStartUtc->format('Y-m-d H:i:s'),
                            'Gatherings.end_date >' => $nextMonthEndUtc->format('Y-m-d H:i:s'),
                        ],
                    ],
                ]);
                break;
            case 'future':
                // Gatherings that start after next month
                $gatheringsQuery = $gatheringsQuery->where([
                    'Gatherings.start_date >' => $nextMonthEndUtc->format('Y-m-d H:i:s'),
                ]);
                break;
            case 'previous':
                // Past gatherings that ended before this month
                $gatheringsQuery = $gatheringsQuery->where([
                    'Gatherings.end_date <' => $thisMonthStartUtc->format('Y-m-d H:i:s'),
                ]);
                break;
        }

        // Apply search conditions if provided
        $gatheringsQuery = $this->addConditions($gatheringsQuery);

        // Default ordering by start date
        $gatheringsQuery = $gatheringsQuery->order(['Gatherings.start_date' => 'DESC']);

        // CSV export for filtered gathering data
        if ($this->isCsvRequest()) {
            return $csvExportService->outputCsv(
                $gatheringsQuery,
                'gatherings.csv',
            );
        }

        // Paginated results for web interface
        $gatherings = $this->paginate($gatheringsQuery);

        $this->set(compact('gatherings', 'state'));
    }

    /**
     * Add conditions - Optimize gathering queries for performance and security
     *
     * Applies query optimization and field selection for gathering listing operations.
     * Supports branch filtering via query parameters.
     *
     * @param \Cake\ORM\Query $query Base gathering query to optimize
     * @return \Cake\ORM\Query Optimized query with conditions
     */
    protected function addConditions($query)
    {
        // Apply branch filter if provided
        if ($this->request->getQuery('branch_id')) {
            $query->where(['Gatherings.branch_id' => $this->request->getQuery('branch_id')]);
        }

        // Placeholder for additional search and filter conditions
        return $query;
    }

    /**
     * View method
     *
     * Displays gathering details including activities and required waivers.
     *
     * @param string|null $id Gathering id.
     * @return \Cake\Http\Response|null|void Renders view
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function view($publicId = null)
    {
        $gathering = $this->Gatherings->find('byPublicId', [$publicId])
            ->contain([
                'Branches',
                'GatheringTypes' => ['fields' => ['id', 'name', 'clonable']],
                'GatheringActivities',
                'GatheringScheduledActivities' => [
                    'GatheringActivities',
                    'Creators' => ['fields' => ['id', 'sca_name']],
                    'Modifiers' => ['fields' => ['id', 'sca_name']],
                    'sort' => [
                        'GatheringScheduledActivities.start_datetime' => 'ASC',
                        'GatheringScheduledActivities.id' => 'ASC',
                    ],
                ],
                'GatheringStaff' => [
                    'Members' => ['fields' => ['id', 'sca_name']],
                    'sort' => [
                        'GatheringStaff.is_steward' => 'DESC',
                        'GatheringStaff.sort_order' => 'ASC',
                    ],
                ],
                'Creators' => ['fields' => ['id', 'sca_name']],
                'GatheringAttendances' => [
                    'Members' => ['fields' => ['id', 'sca_name']],
                    'conditions' => [
                        'OR' => [
                            'GatheringAttendances.share_with_hosting_group' => true,
                            'GatheringAttendances.share_with_kingdom' => true,
                        ],
                    ],
                ],
            ])
            ->firstOrFail();

        $user = $this->Authentication->getIdentity();
        $canView = $user->can('view', $gathering);
        $canViewManagement = $user->can('viewManagement', $gathering);
        $canEditGathering = $user->can('edit', $gathering);

        //TODO: find a way to do this with out breaking the plugin/core boundry.
        // Check if waivers exist (for activity locking)
        // This is used to determine if activities can be added/removed
        $hasWaivers = false;
        $waiverRemovalAuthorization = null;
        if (class_exists('Waivers\Model\Table\GatheringWaiversTable')) {
            $gatheringWaiversTable = $this->fetchTable('Waivers.GatheringWaivers');
            $hasWaivers = $gatheringWaiversTable
                ->find()->where(['gathering_id' => $gathering->id])->count() > 0;

            if ($hasWaivers) {
                $waiverRemovalAuthorization = $gatheringWaiversTable->newEmptyEntity();
                $waiverRemovalAuthorization->gathering_id = $gathering->id;
                $waiverRemovalAuthorization->gathering = $gathering;
            }
        }

        // Get available activities (not already in this gathering)
        $existingActivityIds = array_column($gathering->gathering_activities, 'id');
        $availableActivities = $this->Gatherings->GatheringActivities->find('forDisplay')
            ->where(['id NOT IN' => $existingActivityIds ?: [0]]);
        $availableActivities = $availableActivities->all()
            ->filter(fn($activity): bool => $user->checkCan('manageActivity', $gathering, $activity))->toList();
        $canAddActivity = $availableActivities !== [];

        // Get total attendance count (all attendance records, including private)
        $totalAttendanceCount = $this->Gatherings->GatheringAttendances
            ->find()
            ->where(['gathering_id' => $gathering->id])
            ->count();

        // Check if current user has an attendance record for this gathering
        $currentUser = $this->Authentication->getIdentity();
        $userAttendance = $this->Gatherings->GatheringAttendances
            ->find()
            ->where([
                'gathering_id' => $gathering->id,
                'member_id' => $currentUser->id,
            ])
            ->first();

        $kingdomAttendances = [];
        if ($gathering->public_page_enabled && $currentUser) {
            $kingdomAttendances = $this->Gatherings->GatheringAttendances
                ->find()
                ->contain(['Members' => ['fields' => ['id', 'sca_name']]])
                ->where([
                    'gathering_id' => $gathering->id,
                    'share_with_kingdom' => true,
                ])
                ->orderBy(['Members.sca_name' => 'ASC'])
                ->all()
                ->toArray();
        }

        // Build schedule data for public view (used by view_public template)
        // Enrich scheduled activities with custom descriptions from junction table
        $customDescriptions = [];
        foreach ($gathering->gathering_activities as $gatheringActivity) {
            if (!empty($gatheringActivity->custom_description)) {
                $customDescriptions[$gatheringActivity->id] = $gatheringActivity->custom_description;
            }
        }
        foreach ($gathering->gathering_scheduled_activities as $scheduledActivity) {
            if (
                $scheduledActivity->gathering_activity_id
                && isset($customDescriptions[$scheduledActivity->gathering_activity_id])
            ) {
                $scheduledActivity->gathering_activity
                    ->custom_description = $customDescriptions[$scheduledActivity->gathering_activity_id];
            }
        }

        // Group scheduled activities by date
        $scheduleByDate = [];
        foreach ($gathering->gathering_scheduled_activities as $scheduledActivity) {
            $localStart = TimezoneHelper::toUserTimezone(
                $scheduledActivity->start_datetime,
                null,
                null,
                $gathering,
            );
            $date = $localStart->format('Y-m-d');
            if (!isset($scheduleByDate[$date])) {
                $scheduleByDate[$date] = [];
            }
            $scheduleByDate[$date][] = $scheduledActivity;
        }

        // Calculate event duration
        $durationDays = $gathering->start_date->diffInDays($gathering->end_date) + 1;

        // The signed-in reader shows public contacts; private staffing stays in the authorized staff tab.
        $readerStaff = array_values(array_filter(
            $gathering->gathering_staff,
            static fn($staff): bool => (bool)$staff->show_on_public_page,
        ));
        $readerTimezone = TimezoneHelper::getGatheringTimezone($gathering, $currentUser);
        $now = CakeDateTime::now();
        $readerStatus = $gathering->is_cancelled ? 'cancelled' : (
            $gathering->end_date < $now ? 'past' : ($gathering->start_date <= $now ? 'ongoing' : 'upcoming')
        );
        // Match the attendance endpoints: events ending today remain eligible.
        $readerCanRsvp = $gathering->end_date >= $now->startOfDay()
            && (!$gathering->is_cancelled || $userAttendance !== null);
        $mapQuery = $gathering->latitude !== null && $gathering->longitude !== null
            ? $gathering->latitude . ',' . $gathering->longitude : $gathering->location;
        $readerDirectionsUrl = $mapQuery
            ? 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($mapQuery) : null;

        $this->set(compact(
            'gathering',
            'hasWaivers',
            'waiverRemovalAuthorization',
            'availableActivities',
            'canEditGathering',
            'canViewManagement',
            'canAddActivity',
            'totalAttendanceCount',
            'userAttendance',
            'kingdomAttendances',
            'scheduleByDate',
            'durationDays',
            'readerStaff',
            'readerTimezone',
            'readerStatus',
            'readerCanRsvp',
            'readerDirectionsUrl',
        ));

        // Override recordId to use integer ID for plugin cells that expect it
        // (recordId is auto-set to the URL param which is now public_id)
        $this->set('recordId', $gathering->id);
        //if the user can view the gathering use the standard view template
        if ($canView) {
            $this->viewBuilder()->setTemplate('view');
        } else {
            //if the user can not view the gathering use the limited view template
            $this->viewBuilder()->setTemplate('view_public');
        }
    }

    /**
     * Add method (Quick Create)
     *
     * Creates a gathering from the minimum fields. Guided Setup (wizard) fills in the rest.
     *
     * @return \Cake\Http\Response|null|void Redirects on successful add, renders view otherwise.
     */
    public function add()
    {
        $gathering = $this->Gatherings->newEmptyEntity()->set('public_page_enabled', true);
        $this->Authorization->authorize($gathering);
        $currentUser = $this->Authentication->getIdentity();
        $formOptions = new GatheringFormOptionsService();
        $branches = $formOptions->creatableBranches($currentUser);

        if (!$this->request->is('post')) {
            $gathering->branch_id = $formOptions->defaultBranchId($branches);
            $this->applyStartDateQuery($gathering);
        }

        if ($this->request->is('post')) {
            $data = $this->prepareGatheringDates(
                $this->request->getData(),
                TimezoneHelper::getUserTimezone($currentUser),
            );
            $data['created_by'] = $currentUser->id;
            $gathering = $this->Gatherings->patchEntity($gathering, $data, [
                'fields' => [...self::QUICK_CREATE_FIELDS, 'created_by'],
            ]);
            if ($gathering->branch_id) {
                // The calendar links to the group's own website when it has one, else the generated page.
                $website = $formOptions->websitesByBranch([(int)$gathering->branch_id])[(int)$gathering->branch_id]
                    ?? null;
                $gathering->website_url = $website;
                $gathering->public_page_enabled = $website === null;
            }
            if (!$gathering->hasErrors()) {
                $this->Authorization->authorize($gathering, 'add');
                $this->guardTemplateActivities($gathering);
            }

            if ($this->Gatherings->save($gathering)) {
                $this->Flash->success(__(
                    'The gathering "{0}" has been created successfully.',
                    $gathering->name,
                ));

                return $this->redirect(['action' => 'view', $gathering->public_id]);
            }

            $this->setResponse($this->getResponse()->withStatus(422));
            $this->flashGatheringErrors($gathering);
        }

        $this->setCreateFormOptions($formOptions, $branches);
        $this->set(compact('gathering'));
    }

    /**
     * Re-geocode gathering addresses whose coordinates an earlier restore rounded to whole degrees.
     *
     * The browser looks each address up with the Maps key; the service saves only results that round to the
     * stored coordinates.
     *
     * @return \Cake\Http\Response|null|void
     */
    public function repairCoordinates()
    {
        $this->request->allowMethod(['get', 'post']);
        $service = new GatheringCoordinateRepairService($this->Gatherings);
        if ($this->request->is('post')) {
            $result = $service->apply((array)$this->request->getData('repairs', []));
            if ($result['updated'] > 0) {
                $this->Flash->success(__n(
                    'Repaired the map location of {0} gathering.',
                    'Repaired the map locations of {0} gatherings.',
                    $result['updated'],
                    $result['updated'],
                ));
            }
            foreach ($result['rejected'] as $reason) {
                $this->Flash->error($reason);
            }
            if ($result['updated'] === 0 && $result['rejected'] === []) {
                $this->Flash->warning(__('Select at least one matched gathering to save.'));
            }

            return $this->redirect(['action' => 'repairCoordinates'], 303);
        }

        $this->set('gatherings', $service->candidates());
    }

    /**
     * Guided Setup: create a gathering with staff, activities and schedule, or rerun it on an existing one.
     *
     * Nothing is written until Review; the gathering and every changed row save in one transaction.
     *
     * @param string|null $publicId Gathering public ID for a rerun.
     * @return \Cake\Http\Response|null|void
     */
    public function wizard(?string $publicId = null)
    {
        $currentUser = $this->Authentication->getIdentity();
        $formOptions = new GatheringFormOptionsService();
        $wizardForm = new GatheringWizardForm();
        $existing = null;
        if ($publicId !== null) {
            $existing = $this->Gatherings->find('byPublicId', [$publicId])->contain(['Branches'])->firstOrFail();
            $this->Authorization->authorize($existing, 'edit');
            $gathering = $existing;
        } else {
            $gathering = $this->Gatherings->newEmptyEntity()->set('public_page_enabled', true);
            $this->Authorization->authorize($gathering, 'add');
        }
        $branches = $formOptions->creatableBranches($currentUser);
        if ($existing !== null && !isset($branches[$existing->branch_id])) {
            // Editors outside the creation scope keep the current group.
            $branches = [$existing->branch_id => $existing->branch->name ?? __('Current group')] + $branches;
        }
        $initialDestination = $existing !== null ? $wizardForm->destinationFor($existing) : 'external';
        $oldTimezone = $existing !== null ? TimezoneHelper::getGatheringTimezone($existing, $currentUser) : null;
        $posted = ['staff' => [], 'activities' => null, 'schedule' => []];
        $wizardErrors = [];

        if (!$this->request->is(['post', 'put', 'patch'])) {
            if ($existing === null) {
                $gathering->branch_id = $formOptions->defaultBranchId($branches);
                $this->applyStartDateQuery($gathering);
            }
        } else {
            $data = $this->request->getData();
            $posted = [
                'staff' => (array)($data['staff'] ?? []),
                'activities' => (array)($data['activities'] ?? []),
                'schedule' => (array)($data['schedule'] ?? []),
            ];
            $expectedModified = (string)($data['_modified'] ?? '');
            $destination = $data['website_destination'] ?? null;
            $data = $this->prepareGatheringDates(
                $data,
                $oldTimezone ?? TimezoneHelper::getUserTimezone($currentUser),
            );
            $fields = [...self::QUICK_CREATE_FIELDS, 'description', 'website_url', 'public_page_enabled',
                'preregister_url', 'preregister_closes_on'];
            if ($existing === null) {
                $data['created_by'] = $currentUser->id;
                $fields[] = 'created_by';
            }
            if (in_array($destination, ['kmp', 'external', 'none'], true)) {
                if ($existing === null || $destination !== $initialDestination) {
                    // The calendar links to exactly one destination: the generated page or the group's site.
                    $data['public_page_enabled'] = $destination === 'kmp';
                    if ($destination !== 'external') {
                        $data['website_url'] = null;
                    }
                } else {
                    // An unchanged choice keeps the stored public page setting exactly as it is.
                    unset($data['public_page_enabled']);
                    if ($destination !== 'external') {
                        unset($data['website_url']);
                    }
                }
            }
            $gathering = $this->Gatherings->patchEntity($gathering, $data, ['fields' => $fields]);
            if ($destination !== null && !in_array($destination, ['kmp', 'external', 'none'], true)) {
                $gathering->setError('website_destination', __('Choose where visitors should go.'));
            }
            if (
                $destination === 'external' && trim((string)$gathering->website_url) === ''
                && !$gathering->getError('website_url')
            ) {
                $gathering->setError('website_url', __('Enter the website visitors should open.'));
            }
            if (!$gathering->hasErrors()) {
                if ($existing === null || $gathering->isDirty('branch_id')) {
                    $this->Authorization->authorize($gathering, 'add');
                }
                $typeOrGroupChanged = $gathering->isDirty('gathering_type_id') || $gathering->isDirty('branch_id');
                if ($existing === null || $typeOrGroupChanged) {
                    $this->guardTemplateActivities($gathering);
                }
            }
            if (!$gathering->hasErrors()) {
                $newTimezone = TimezoneHelper::getGatheringTimezone($gathering, $currentUser);
                try {
                    $saved = (new GatheringWizardService())->save($gathering, $posted, $currentUser, [
                        'modified' => $existing !== null ? $expectedModified : null,
                        'timezoneChanged' => $existing !== null && $oldTimezone !== $newTimezone,
                    ]);
                    $this->Flash->success($existing === null
                        ? __('The gathering "{0}" has been created successfully.', $saved->name)
                        : __('The gathering "{0}" has been updated successfully.', $saved->name));

                    return $this->redirect(['action' => 'view', $saved->public_id]);
                } catch (GatheringWizardException $exception) {
                    $wizardErrors = $exception->getErrors();
                    foreach ($wizardErrors as $error) {
                        if ($error['row'] === null && $error['field'] !== null) {
                            $gathering->setError($error['field'], [$error['message']]);
                        }
                    }
                    if ($existing === null) {
                        // The save was rolled back, so the re-rendered form must not look persisted.
                        $gathering->unset(['id', 'public_id']);
                        $gathering->setNew(true);
                    }
                }
            } else {
                foreach ($gathering->getErrors() as $field => $fieldErrors) {
                    $step = GatheringWizardService::STEP_REVIEW;
                    foreach (GatheringWizardService::FIELDS_BY_STEP as $candidate => $stepFields) {
                        if (in_array($field, $stepFields, true)) {
                            $step = $candidate;
                            break;
                        }
                    }
                    foreach ((array)$fieldErrors as $message) {
                        if (is_string($message)) {
                            $wizardErrors[] = ['step' => $step, 'row' => null, 'field' => (string)$field,
                                'message' => $message];
                        }
                    }
                }
            }
            $this->setResponse($this->getResponse()->withStatus(422));
            $this->Flash->error(__('The gathering could not be saved. Review the highlighted steps.'));
        }

        $catalogue = $this->setCreateFormOptions($formOptions, $branches, $existing);
        // Offer only activities the actor may add in at least one hosting group, plus ones already attached;
        // the browser narrows this to the chosen group and the save reauthorizes every addition.
        $assignableByBranch = (array)$this->viewBuilder()->getVar('assignableByBranch');
        $offeredIds = array_fill_keys(array_merge(...array_values($assignableByBranch)), true);
        if ($existing !== null) {
            $linkedIds = $this->fetchTable('GatheringsGatheringActivities')->find()
                ->select(['gathering_activity_id'])
                ->where(['gathering_id' => $existing->id])
                ->all()->extract('gathering_activity_id')->toList();
            $offeredIds += array_fill_keys(array_map('intval', $linkedIds), true);
        }
        $catalogue = array_values(array_filter(
            $catalogue,
            static fn($activity): bool => isset($offeredIds[(int)$activity->id]),
        ));
        $displayTimezone = $oldTimezone ?? TimezoneHelper::getUserTimezone($currentUser);
        $editableBranchIds = [];
        foreach (array_keys($branches) as $branchId) {
            $candidate = $existing !== null && (int)$existing->branch_id === (int)$branchId ? $existing : null;
            if ($candidate === null) {
                $candidate = $this->Gatherings->newEmptyEntity();
                $candidate->branch_id = $branchId;
            }
            if ($currentUser->checkCan('edit', $candidate)) {
                $editableBranchIds[] = (int)$branchId;
            }
        }
        $errorStep = $wizardErrors === [] ? 0 : min(array_column($wizardErrors, 'step'));
        $this->set([
            'gathering' => $gathering,
            'existing' => $existing,
            'staffRows' => $wizardForm->staffRows($existing, $posted['staff']),
            'activityRows' => $wizardForm->activityRows($existing, $catalogue, $posted['activities'], $currentUser),
            'scheduleRows' => $wizardForm->scheduleRows($existing, $displayTimezone, $posted['schedule'], $currentUser),
            'templateActivitiesByType' => $formOptions->templateActivitiesByType(ReferenceCatalogue::gatheringTypes()),
            'websitesByBranch' => $formOptions->websitesByBranch(array_keys($branches)),
            'editableBranchIds' => $editableBranchIds,
            'initialDestination' => $initialDestination,
            'wizardErrors' => $wizardErrors,
            'errorStep' => $errorStep,
            'displayTimezone' => $displayTimezone,
        ]);
    }

    /**
     * Pre-fill start and end from the calendar's day links.
     *
     * @param \App\Model\Entity\Gathering $gathering New gathering.
     * @return void
     */
    private function applyStartDateQuery($gathering): void
    {
        $startDateParam = $this->request->getQuery('start_date');
        if (!$startDateParam) {
            return;
        }
        try {
            $gathering->start_date = new CakeDateTime($startDateParam);
            $gathering->end_date = new CakeDateTime($startDateParam);
        } catch (Exception $e) {
            // Ignore invalid date — form will show empty fields
        }
    }

    /**
     * Convert submitted wall-clock start/end to UTC and default a blank end to the start.
     *
     * @param array $data Request data.
     * @param string $fallbackTimezone Timezone used when the form leaves the event timezone blank.
     * @return array
     */
    private function prepareGatheringDates(array $data, string $fallbackTimezone): array
    {
        $timezone = !empty($data['timezone']) ? $data['timezone'] : $fallbackTimezone;
        foreach (['start_date', 'end_date'] as $field) {
            if (!empty($data[$field]) && is_string($data[$field])) {
                $data[$field] = TimezoneHelper::toUtc($data[$field], $timezone);
            }
        }
        if (empty($data['end_date']) && !empty($data['start_date'])) {
            $data['end_date'] = $data['start_date'];
        }

        return $data;
    }

    /**
     * Report template-activity denials on the type field instead of failing the whole request.
     *
     * @param \App\Model\Entity\Gathering $gathering Gathering being created or moved.
     * @return void
     */
    private function guardTemplateActivities($gathering): void
    {
        try {
            $this->authorizeTemplateActivities($gathering);
        } catch (ForbiddenException) {
            $gathering->setError('gathering_type_id', [
                'activityPermission' => __(
                    'You cannot create this gathering type for the selected branch because it includes '
                    . 'activities you are not authorized to assign. Choose another type.',
                ),
            ]);
        }
    }

    /**
     * Summarize entity validation errors in a flash message.
     *
     * @param \App\Model\Entity\Gathering $gathering Unsaved gathering.
     * @return void
     */
    private function flashGatheringErrors($gathering): void
    {
        $errorMessages = [];
        foreach ($gathering->getErrors() as $fieldErrors) {
            foreach ($fieldErrors as $error) {
                if (is_string($error)) {
                    $errorMessages[] = $error;
                }
            }
        }
        if ($errorMessages !== []) {
            $this->Flash->error(__('The gathering could not be saved: {0}', implode(', ', $errorMessages)));
        } else {
            $this->Flash->error(__('The gathering could not be saved. Please, try again.'));
        }
    }

    /**
     * Share hosting-group and gathering-type choices for the create forms.
     *
     * @param \App\Services\GatheringFormOptionsService $formOptions Options builder.
     * @param array<int, string> $branches Creatable hosting groups.
     * @param \App\Model\Entity\Gathering|null $existing Persisted gathering for a wizard rerun.
     * @return array<\App\Model\Entity\GatheringActivity> Activity catalogue used for the choices.
     */
    private function setCreateFormOptions(
        GatheringFormOptionsService $formOptions,
        array $branches,
        $existing = null,
    ): array {
        $currentUser = $this->Authentication->getIdentity();
        $activities = $this->fetchTable('GatheringActivities')->find('forDisplay')
            ->select(['id', 'name', 'description'])
            ->toArray();
        $assignableByBranch = $formOptions->assignableActivityIdsByBranch(
            $currentUser,
            array_keys($branches),
            $activities,
            $existing,
        );
        $gatheringTypesRaw = ReferenceCatalogue::gatheringTypes();
        $gatheringTypesByBranch = $formOptions->typesByBranch($gatheringTypesRaw, $assignableByBranch);
        // The native select lists every type available somewhere; the controller filters by group.
        $availableTypes = [];
        foreach ($gatheringTypesByBranch as $branchTypes) {
            foreach ($branchTypes as $type) {
                $availableTypes[$type['value']] = $type;
            }
        }
        $branchCount = count($branches);
        $lockBranch = $branchCount === 1;
        $gatheringTypes = array_values($availableTypes);

        $this->set(compact(
            'branches',
            'gatheringTypes',
            'gatheringTypesByBranch',
            'lockBranch',
            'branchCount',
            'assignableByBranch',
            'gatheringTypesRaw',
        ));

        return $activities;
    }

    /**
     * Edit method
     *
     * Edits an existing gathering.
     * Activities are locked if waivers have been uploaded (T118).
     *
     * @param string|null $id Gathering id.
     * @return \Cake\Http\Response|null|void Redirects on successful edit, renders view otherwise.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function edit($id = null)
    {
        $gathering = $this->Gatherings->get($id, contain: ['Branches']);
        $this->Authorization->authorize($gathering);

        if ($this->request->is(['patch', 'post', 'put'])) {
            $data = $this->request->getData();

            // Convert datetime inputs from user/gathering timezone to UTC for storage
            if (!empty($data['start_date'])) {
                $timezone = !empty($data['timezone']) ? $data['timezone'] :
                    TimezoneHelper::getGatheringTimezone($gathering, $this->Authentication->getIdentity());
                $data['start_date'] = TimezoneHelper::toUtc($data['start_date'], $timezone);
            }

            if (!empty($data['end_date'])) {
                $timezone = !empty($data['timezone']) ? $data['timezone'] :
                    TimezoneHelper::getGatheringTimezone($gathering, $this->Authentication->getIdentity());
                $data['end_date'] = TimezoneHelper::toUtc($data['end_date'], $timezone);
            }

            $gathering = $this->Gatherings->patchEntity($gathering, $data);
            if (!$gathering->hasErrors() && $gathering->isDirty('branch_id')) {
                // Moving an event requires creation authority in its destination group.
                $this->Authorization->authorize($gathering, 'add');
            }
            if (
                !$gathering->hasErrors()
                && ($gathering->isDirty('gathering_type_id') || $gathering->isDirty('branch_id'))
            ) {
                $this->authorizeTemplateActivities($gathering);
            }

            if ($this->Gatherings->save($gathering)) {
                $this->Flash->success(__(
                    'The gathering "{0}" has been updated successfully.',
                    $gathering->name,
                ));

                return $this->redirect(['action' => 'view', $gathering->public_id]);
            }

            $errors = $gathering->getErrors();
            if (!empty($errors)) {
                $errorMessages = [];
                foreach ($errors as $fieldErrors) {
                    foreach ($fieldErrors as $error) {
                        $errorMessages[] = $error;
                    }
                }
                $this->Flash->error(__(
                    'The gathering could not be saved: {0}',
                    implode(', ', $errorMessages),
                ));
            } else {
                $this->Flash->error(__('The gathering could not be saved. Please, try again.'));
            }
        }

        // Load form options - filter branches based on user permissions
        $currentUser = $this->Authentication->getIdentity();
        $branchIds = $currentUser->getBranchIdsForAction('edit', $gathering);

        // Determine if branch should be locked (non-editable)
        // Lock branch if:
        // 1. User has no branch scope (empty array - e.g., stewards with no standard permissions)
        // 2. User has branch scope but current gathering's branch is not in their scope
        $lockBranch = false;
        $branches = [];

        if ($branchIds === null) {
            // Global access - user can edit any branch
            $branches = $this->Gatherings->Branches->find('list')->orderBy(['name' => 'ASC'])->toArray();
            $lockBranch = false;
        } elseif (empty($branchIds)) {
            // No branch scope (e.g., steward with no standard permissions)
            // Lock to current branch
            $lockBranch = true;
            $branches = [$gathering->branch_id => $gathering->branch->name ?? 'Current Branch'];
        } elseif (!in_array($gathering->branch_id, $branchIds)) {
            // User has branch scope but gathering's branch is not in their scope
            // Lock to current branch
            $lockBranch = true;
            $branches = [$gathering->branch_id => $gathering->branch->name ?? 'Current Branch'];
        } else {
            // User has branch scope and gathering's branch is in their scope
            $branches = $this->Gatherings->Branches->find('list')
                ->where(['Branches.id IN' => $branchIds])
                ->orderBy(['name' => 'ASC'])
                ->toArray();
            $lockBranch = false;
        }

        $branchCount = count($branches);
        // Single available branch: lock it
        if (!$lockBranch && $branchCount === 1) {
            $lockBranch = true;
        }

        $gatheringTypesRaw = $this->Gatherings->GatheringTypes->find()
            ->select(['id', 'name', 'description'])
            ->orderBy(['name' => 'ASC'])
            ->toArray();

        $gatheringTypes = array_map(
            fn($t) => [
                'value' => $t->id,
                'text' => $t->name,
                'data-description' => $t->description ?? '',
            ],
            $gatheringTypesRaw,
        );

        $this->set(compact('gathering', 'branches', 'gatheringTypes', 'lockBranch', 'branchCount'));
    }

    /**
     * Publish method
     *
     * Publish or unpublish an existing gathering.
     *
     * @param string|null $id Gathering id.
     * @param bool $publish Whether to publish (true) or unpublish (false) the gathering.
     * @return \Cake\Http\Response|null|void Redirects on successful edit, renders view otherwise.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function publish($id = null)
    {
        $publish = $this->request->getQuery('publish');
        $publish = filter_var($publish, FILTER_VALIDATE_BOOLEAN);
        $gathering = $this->Gatherings->get($id, contain: ['Branches']);
        if (!$gathering) {
            throw new NotFoundException(__('Gathering not found'));
        }
        $this->Authorization->authorize($gathering);

        if ($this->request->is(['post'])) {
            $gathering->published = $publish;
            if (!$gathering->published) {
                $gathering->published_by = null;
                $gathering->published_on = null;
            } else {
                $gathering->published_by = $this->Authentication->getIdentity()->id;
                $gathering->published_on = CakeDateTime::now();
            }

            if ($this->Gatherings->save($gathering)) {
                $this->Flash->success(__(
                    'The gathering "{0}" has been updated successfully.',
                    $gathering->name,
                ));
            } else {
                $this->Flash->error(__('The gathering could not be saved. Please, try again.'));
            }
        }

        return $this->redirect(['action' => 'view', $gathering->public_id]);
    }

    /**
     * Delete method
     *
     * Soft deletes a gathering.
     *
     * @param string|null $id Gathering id.
     * @return \Cake\Http\Response|null Redirects to index.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function delete($id = null)
    {
        $this->request->allowMethod(['post', 'delete']);
        $gathering = $this->Gatherings->get($id);
        $this->Authorization->authorize($gathering);

        $gatheringName = $gathering->name;

        if ($this->Gatherings->delete($gathering)) {
            $this->Flash->success(__(
                'The gathering "{0}" has been deleted successfully.',
                $gatheringName,
            ));
        } else {
            $errors = $gathering->getErrors();
            if (!empty($errors)) {
                $errorMessages = [];
                foreach ($errors as $fieldErrors) {
                    foreach ($fieldErrors as $error) {
                        $errorMessages[] = $error;
                    }
                }
                $this->Flash->error(__(
                    'The gathering "{0}" could not be deleted: {1}',
                    $gatheringName,
                    implode(', ', $errorMessages),
                ));
            } else {
                $this->Flash->error(__(
                    'The gathering "{0}" could not be deleted. Please, try again.',
                    $gatheringName,
                ));
            }
        }

        return $this->redirect(['action' => 'index']);
    }

    /**
     * Cancel method
     *
     * Marks a gathering as cancelled without deleting it.
     * Preserves all associated data (waivers, attendances, etc.)
     *
     * @param string|null $id Gathering id.
     * @return \Cake\Http\Response|null Redirects to view.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function cancel($id = null)
    {
        $this->request->allowMethod(['post']);
        $gathering = $this->Gatherings->get($id);
        $this->Authorization->authorize($gathering, 'edit');

        $gatheringName = $gathering->name;

        // Check if already cancelled
        if ($gathering->cancelled_at !== null) {
            $this->Flash->warning(__(
                'The gathering "{0}" is already cancelled.',
                $gatheringName,
            ));

            return $this->redirect(['action' => 'view', $gathering->public_id]);
        }

        // Mark as cancelled
        $gathering->cancelled_at = CakeDateTime::now();
        $gathering->cancellation_reason = $this->request->getData('cancellation_reason');

        if ($this->Gatherings->save($gathering)) {
            $this->Flash->success(__(
                'The gathering "{0}" has been cancelled.',
                $gatheringName,
            ));
        } else {
            $this->Flash->error(__(
                'The gathering "{0}" could not be cancelled. Please try again.',
                $gatheringName,
            ));
        }

        return $this->redirect(['action' => 'view', $gathering->public_id]);
    }

    /**
     * Uncancel method
     *
     * Removes the cancelled status from a gathering.
     *
     * @param string|null $id Gathering id.
     * @return \Cake\Http\Response|null Redirects to view.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function uncancel($id = null)
    {
        $this->request->allowMethod(['post']);
        $gathering = $this->Gatherings->get($id);
        $this->Authorization->authorize($gathering, 'edit');

        $gatheringName = $gathering->name;

        // Check if not cancelled
        if ($gathering->cancelled_at === null) {
            $this->Flash->warning(__(
                'The gathering "{0}" is not cancelled.',
                $gatheringName,
            ));

            return $this->redirect(['action' => 'view', $gathering->public_id]);
        }

        // Remove cancellation
        $gathering->cancelled_at = null;
        $gathering->cancellation_reason = null;

        if ($this->Gatherings->save($gathering)) {
            $this->Flash->success(__(
                'The gathering "{0}" has been restored.',
                $gatheringName,
            ));
        } else {
            $this->Flash->error(__(
                'The gathering "{0}" could not be restored. Please try again.',
                $gatheringName,
            ));
        }

        return $this->redirect(['action' => 'view', $gathering->public_id]);
    }

    /**
     * Add Activity method
     *
     * Adds one or more activities to a gathering via modal.
     *
     * @param string|null $id Gathering id.
     * @return \Cake\Http\Response|null Redirects to view.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function addActivity(GatheringActivityService $activityService, $id = null)
    {
        $this->request->allowMethod(['post']);
        $gathering = $this->Gatherings->get($id, contain: ['GatheringActivities']);
        $activityId = (int)$this->request->getData('activity_id');
        $this->authorizeActivityChange($gathering, $activityId);

        $existingIds = array_column($gathering->gathering_activities, 'id');
        $customDescription = $this->request->getData('custom_description');

        $result = $activityService->addActivity(
            (int)$id,
            (int)$activityId,
            $existingIds,
            $customDescription,
            (int)$this->Authentication->getIdentity()->getIdentifier(),
        );

        $this->Flash->{$result['type']}($result['message']);

        return $this->redirect(['action' => 'view', $gathering->public_id, '?' => ['tab' => 'activities']]);
    }

    /**
     * Remove Activity method
     *
     * Removes an activity from a gathering.
     *
     * @param string|null $gatheringId Gathering id.
     * @param string|null $activityId Activity id.
     * @return \Cake\Http\Response|null Redirects to view.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function removeActivity(GatheringActivityService $activityService, $gatheringId = null, $activityId = null)
    {
        $this->request->allowMethod(['post']);
        $gathering = $this->Gatherings->get($gatheringId);
        $this->authorizeActivityChange($gathering, (int)$activityId);

        $canRemove = (new GatheringActivityAuthorizationService())->canRemoveActivityWithWaivers(
            $this->Authentication->getIdentity(),
            $gathering,
            (int)$activityId,
        );
        if (!$canRemove) {
            $this->Flash->error(__(
                'Cannot remove this activity because it is the last one supporting submitted waivers.',
            ));

            return $this->redirect(['action' => 'view', $gathering->public_id, '?' => ['tab' => 'activities']]);
        }

        $result = $activityService->removeActivity(
            (int)$gatheringId,
            (int)$activityId,
            (int)$this->Authentication->getIdentity()->getIdentifier(),
        );
        $this->Flash->{$result['type']}($result['message']);

        return $this->redirect(['action' => 'view', $gathering->public_id, '?' => ['tab' => 'activities']]);
    }

    /**
     * Edit Activity Description method
     *
     * Updates the custom description for an activity in a gathering.
     *
     * @param string|null $gatheringId Gathering id.
     * @return \Cake\Http\Response|null Redirects to view.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function editActivityDescription(GatheringActivityService $activityService, $gatheringId = null)
    {
        $this->request->allowMethod(['post']);
        $gathering = $this->Gatherings->get($gatheringId);
        $activityId = (int)$this->request->getData('activity_id');
        $this->authorizeActivityChange($gathering, $activityId);

        $customDescription = $this->request->getData('custom_description');
        $result = $activityService->editDescription(
            (int)$gatheringId,
            (int)$activityId,
            $customDescription,
            (int)$this->Authentication->getIdentity()->getIdentifier(),
        );

        $this->Flash->{$result['type']}($result['message']);

        return $this->redirect(['action' => 'view', $gathering->public_id, '?' => ['tab' => 'activities']]);
    }

    /**
     * Clone method
     *
     * Creates a copy of an existing gathering with new name and dates.
     * Optionally includes all activities from the original gathering.
     *
     * @param string|null $id Gathering id to clone.
     * @return \Cake\Http\Response|null Redirects on success.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function clone(GatheringCloneService $cloneService, $id = null)
    {
        $this->request->allowMethod(['post']);

        // Get the original gathering with all its activities, staff, and schedule
        $originalGathering = $this->Gatherings->get($id, contain: [
            'GatheringActivities',
            'GatheringStaff' => ['Members'],
            'GatheringScheduledActivities' => ['GatheringActivities'],
        ]);
        $this->Authorization->authorize($originalGathering, 'add');

        // Check if the gathering type is clonable
        $gatheringType = $this->Gatherings->GatheringTypes->get($originalGathering->gathering_type_id);
        if (!$gatheringType->clonable) {
            $this->Flash->error(__('This gathering type cannot be cloned.'));

            return $this->redirect(['action' => 'view', $originalGathering->public_id]);
        }

        // Create new gathering entity with data from form
        $data = $this->request->getData();
        $data['branch_id'] = $originalGathering->branch_id;
        $data['gathering_type_id'] = $originalGathering->gathering_type_id;
        $data['location'] = $originalGathering->location;
        $data['description'] = $originalGathering->description;
        $data['public_page_enabled'] = $originalGathering->public_page_enabled;
        $data['created_by'] = $this->Authentication->getIdentity()->id;

        // Convert datetime inputs from user/gathering timezone to UTC for storage
        if (!empty($data['start_date'])) {
            $timezone = !empty($data['timezone']) ? $data['timezone'] :
                TimezoneHelper::getUserTimezone($this->Authentication->getIdentity());
            $data['start_date'] = TimezoneHelper::toUtc($data['start_date'], $timezone);
        }

        if (!empty($data['end_date'])) {
            $timezone = !empty($data['timezone']) ? $data['timezone'] :
                TimezoneHelper::getUserTimezone($this->Authentication->getIdentity());
            $data['end_date'] = TimezoneHelper::toUtc($data['end_date'], $timezone);
        }

        // Default end_date to start_date if not provided
        if (empty($data['end_date']) && !empty($data['start_date'])) {
            $data['end_date'] = $data['start_date'];
        }

        $newGathering = $this->Gatherings->newEntity($data);

        $copiedActivityIds = [];
        if (!empty($data['clone_activities'])) {
            $copiedActivityIds = array_column($originalGathering->gathering_activities, 'id');
        }
        if (!empty($data['clone_schedule'])) {
            $copiedActivityIds = array_merge($copiedActivityIds, array_filter(
                array_column($originalGathering->gathering_scheduled_activities, 'gathering_activity_id'),
            ));
        }
        if (!$newGathering->hasErrors()) {
            $this->authorizeTemplateActivities($newGathering, $copiedActivityIds, empty($data['clone_activities']));
        }

        // Skip template activity sync — clone manages activities from the source gathering
        if ($this->Gatherings->save($newGathering, ['skipTemplateSync' => true])) {
            $clonedActivities = 0;
            $clonedStaff = 0;
            $clonedSchedule = 0;

            if (!empty($data['clone_activities'])) {
                $clonedActivities = $cloneService->cloneActivities($originalGathering, $newGathering);
            } else {
                // Not cloning activities — let template sync run normally
                $this->Gatherings->syncTemplateActivities($newGathering);
            }

            if (!empty($data['clone_staff'])) {
                $clonedStaff = $cloneService->cloneStaff($originalGathering, $newGathering);
            }

            if (!empty($data['clone_schedule'])) {
                $clonedSchedule = $cloneService->cloneSchedule($originalGathering, $newGathering);
            }

            $this->Flash->success($cloneService->buildSuccessMessage(
                $newGathering->name,
                $clonedActivities,
                $clonedStaff,
                $clonedSchedule,
            ));

            return $this->redirect(['action' => 'view', $newGathering->public_id]);
        }

        $errors = $newGathering->getErrors();
        if (!empty($errors)) {
            $errorMessages = [];
            foreach ($errors as $fieldErrors) {
                foreach ($fieldErrors as $error) {
                    $errorMessages[] = $error;
                }
            }
            $this->Flash->error(__(
                'Could not clone gathering: {0}',
                implode(', ', $errorMessages),
            ));
        } else {
            $this->Flash->error(__('Could not clone gathering. Please try again.'));
        }

        return $this->redirect(['action' => 'view', $originalGathering->public_id]);
    }

    /**
     * Add scheduled activity
     *
     * Creates a new scheduled activity for a gathering via AJAX modal.
     *
     * @param string|null $id Gathering id
     * @return \Cake\Http\Response|null JSON response
     */
    public function addScheduledActivity(
        GatheringScheduleService $scheduleService,
        $publicId = null,
    ) {
        $this->request->allowMethod(['post']);
        $this->viewBuilder()->setClassName('Json');

        $gathering = $this->Gatherings->find('byPublicId', [$publicId])->firstOrFail();
        $identity = $this->Authentication->getIdentity();
        $this->authorizeScheduleActivity($gathering, $this->request->getData());

        $result = $scheduleService->add(
            $this->request->getData(),
            $gathering,
            $identity,
        );

        $this->set($result);
        $this->viewBuilder()->setOption('serialize', ['success', 'message', 'data', 'errors']);

        return null;
    }

    /**
     * Edit scheduled activity
     *
     * Updates an existing scheduled activity via AJAX modal.
     *
     * @param string|null $gatheringId Gathering id
     * @param string|null $id Scheduled activity id
     * @return \Cake\Http\Response|null JSON response
     */
    public function editScheduledActivity(
        GatheringScheduleService $scheduleService,
        $gatheringPublicId = null,
        $id = null,
    ) {
        $this->request->allowMethod(['post', 'put', 'patch']);
        $this->viewBuilder()->setClassName('Json');

        $gathering = $this->Gatherings->find('byPublicId', [$gatheringPublicId])->firstOrFail();
        $scheduledActivity = $this->fetchTable('GatheringScheduledActivities')->get((int)$id);
        // The AuthorizationComponent::authorize() cannot forward extra arguments to
        // the policy, so resolve the service directly to pass the scheduled activity
        // (required for the ownership check in GatheringPolicy::canEditScheduledActivity).
        $this->Authorization->skipAuthorization();
        $authorizationService = $this->request->getAttribute('authorization');
        $identity = $this->Authentication->getIdentity();
        if (
            $authorizationService === null
            || !$authorizationService->can($identity, 'editScheduledActivity', $gathering, $scheduledActivity)
        ) {
            throw new ForbiddenException(__('You are not authorized to edit this scheduled activity.'));
        }
        $this->authorizeScheduleActivity($gathering, $this->request->getData() + [
            'gathering_activity_id' => $scheduledActivity->gathering_activity_id,
            'is_other' => $scheduledActivity->is_other,
        ]);

        $result = $scheduleService->edit(
            (int)$id,
            $this->request->getData(),
            $gathering,
            $this->Authentication->getIdentity(),
        );

        $this->set($result);
        $this->viewBuilder()->setOption('serialize', ['success', 'message', 'data', 'errors']);

        return null;
    }

    /** Authorize one activity through the shared branch-scoped policy. */
    private function authorizeActivityChange($gathering, int $activityId): void
    {
        $activity = $this->fetchTable('GatheringActivities')->get($activityId);
        $this->Authorization->skipAuthorization();
        $authorization = $this->request->getAttribute('authorization');
        $identity = $this->Authentication->getIdentity();
        if (!$authorization || !$authorization->can($identity, 'manageActivity', $gathering, $activity)) {
            throw new ForbiddenException(__('You are not authorized to manage this activity at this gathering.'));
        }
    }

    /** Check automatic template assignments and copied activities through the same scoped policy. */
    private function authorizeTemplateActivities(
        $gathering,
        array $additionalIds = [],
        bool $includeTemplate = true,
    ): void {
        $this->Authorization->skipAuthorization();
        (new GatheringActivityAuthorizationService())->assertTemplateActivities(
            $this->Authentication->getIdentity(),
            $gathering,
            $additionalIds,
            $includeTemplate,
        );
    }

    /** Authorize both the activity type and its attachment to the parent gathering. */
    private function authorizeScheduleActivity($gathering, array $data): void
    {
        if (filter_var($data['is_other'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $this->Authorization->skipAuthorization();
            $authorization = $this->request->getAttribute('authorization');
            if (!$authorization || !$authorization->can($this->Authentication->getIdentity(), 'edit', $gathering)) {
                throw new ForbiddenException(__('You are not authorized to schedule Other activities.'));
            }

            return;
        }
        $activityId = (int)($data['gathering_activity_id'] ?? 0);
        $this->authorizeActivityChange($gathering, $activityId);
        if (
            !$this->fetchTable('GatheringsGatheringActivities')->exists([
            'gathering_id' => $gathering->id, 'gathering_activity_id' => $activityId,
            ])
        ) {
            throw new ForbiddenException(__('Only activities attached to this gathering may be scheduled.'));
        }
    }

    /**
     * Delete scheduled activity
     *
     * Removes a scheduled activity from a gathering.
     *
     * @param string|null $gatheringId Gathering id
     * @param string|null $id Scheduled activity id
     * @return \Cake\Http\Response|null Redirect response
     */
    public function deleteScheduledActivity(
        GatheringScheduleService $scheduleService,
        $gatheringPublicId = null,
        $id = null,
    ) {
        $this->request->allowMethod(['post', 'delete']);

        $gathering = $this->Gatherings->find('byPublicId', [$gatheringPublicId])->firstOrFail();
        $scheduled = $this->fetchTable('GatheringScheduledActivities')->get((int)$id);
        $this->Authorization->skipAuthorization();
        $authorization = $this->request->getAttribute('authorization');
        if (
            !$authorization || !$authorization->can(
                $this->Authentication->getIdentity(),
                'deleteScheduledActivity',
                $gathering,
                $scheduled,
            )
        ) {
            throw new ForbiddenException(__('You are not authorized to delete this scheduled activity.'));
        }

        $result = $scheduleService->delete((int)$id, $gathering, $this->Authentication->getIdentity());

        if ($this->request->is('ajax') || $this->request->accepts('application/json')) {
            return $this->response->withType('application/json')
                ->withStatus($result['success'] ? 200 : 422)
                ->withStringBody(json_encode($result));
        }

        if (!empty($result['invalidOwner'])) {
            $this->Flash->error($result['message']);
        } elseif ($result['success']) {
            $this->Flash->success($result['message']);
        } else {
            $this->Flash->error($result['message']);
        }

        return $this->redirect(['action' => 'view', $gathering->public_id]);
    }

    /**
     * Public landing page for a gathering
     *
     * Displays a beautiful, mobile-friendly event landing page that requires no authentication.
     * This page showcases all gathering information including schedule, activities, location,
     * and provides a streamlined experience for potential attendees.
     *
     * @param string|null $id Gathering id
     * @return \Cake\Http\Response|null|void Renders view
     */
    public function publicLanding($publicId = null)
    {
        // Skip authorization for public page
        $this->Authorization->skipAuthorization();

        // Use a clean layout without authentication
        $this->viewBuilder()->setLayout('public_event');

        // Load the gathering with all related data
        $gathering = $this->Gatherings->find('byPublicId', [$publicId])
            ->contain([
                'Branches',
                'GatheringTypes',
                'Creators' => ['fields' => ['id', 'sca_name']],
                'GatheringStaff' => [
                    'Members' => ['fields' => ['id', 'sca_name']],
                    'conditions' => ['GatheringStaff.show_on_public_page' => true],
                    'sort' => ['GatheringStaff.is_steward' => 'DESC', 'GatheringStaff.sort_order' => 'ASC'],
                ],
                'GatheringActivities' => [
                    'sort' => ['GatheringsGatheringActivities.sort_order' => 'ASC'],
                ],
                'GatheringScheduledActivities' => [
                    'GatheringActivities',
                    'sort' => [
                        'GatheringScheduledActivities.start_datetime' => 'ASC',
                        'GatheringScheduledActivities.id' => 'ASC',
                    ],
                ],
            ])
            ->firstOrFail();

        // Check if public page is enabled for this gathering
        if (!$gathering->public_page_enabled) {
            throw new NotFoundException(__('The public page for this gathering is not available.'));
        }

        // Public projections exclude administrative work, even for signed-in staff.
        $gathering->gathering_activities = PublicCalendarService::publicActivities($gathering->gathering_activities);
        $gathering->gathering_scheduled_activities = PublicCalendarService::publicScheduledActivities(
            $gathering->gathering_scheduled_activities,
        );

        // Enrich scheduled activities with custom descriptions from junction table
        // Create a map of gathering_activity_id => custom_description
        $customDescriptions = [];
        foreach ($gathering->gathering_activities as $gatheringActivity) {
            if (!empty($gatheringActivity->custom_description)) {
                $customDescriptions[$gatheringActivity->id] = $gatheringActivity->custom_description;
            }
        }

        // Apply custom descriptions to scheduled activities
        foreach ($gathering->gathering_scheduled_activities as $scheduledActivity) {
            if (
                $scheduledActivity->gathering_activity_id
                && isset($customDescriptions[$scheduledActivity->gathering_activity_id])
            ) {
                $scheduledActivity->gathering_activity
                    ->custom_description = $customDescriptions[$scheduledActivity->gathering_activity_id];
            }
        }

        // Group scheduled activities by date
        $scheduleByDate = [];
        foreach ($gathering->gathering_scheduled_activities as $scheduledActivity) {
            $localStart = TimezoneHelper::toUserTimezone(
                $scheduledActivity->start_datetime,
                null,
                null,
                $gathering,
            );
            $date = $localStart->format('Y-m-d');
            if (!isset($scheduleByDate[$date])) {
                $scheduleByDate[$date] = [];
            }
            $scheduleByDate[$date][] = $scheduledActivity;
        }

        // Calculate event duration
        $durationDays = $gathering->start_date->diffInDays($gathering->end_date) + 1;

        // Check if user is authenticated and load their attendance record
        $user = null;
        $userAttendance = null;

        $identity = $this->Authentication->getIdentity();
        if ($identity) {
            $user = $this->fetchTable('Members')->get($identity->id);

            // Check if user has an attendance record for this gathering
            $attendanceTable = $this->fetchTable('GatheringAttendances');
            $userAttendance = $attendanceTable->find()
                ->where([
                    'gathering_id' => $gathering->id,
                    'member_id' => $user->id,
                ])
                ->first();
        }

        $kingdomAttendances = [];
        if ($identity) {
            $kingdomAttendances = $this->fetchTable('GatheringAttendances')
                ->find()
                ->contain(['Members' => ['fields' => ['id', 'sca_name']]])
                ->where([
                    'gathering_id' => $gathering->id,
                    'share_with_kingdom' => true,
                ])
                ->orderBy(['Members.sca_name' => 'ASC'])
                ->all()
                ->toArray();
        }

        $this->set(compact(
            'gathering',
            'scheduleByDate',
            'durationDays',
            'user',
            'userAttendance',
            'kingdomAttendances',
        ));
    }

    /**
     * Public kingdom calendar - a read-only, list-first view of published events.
     *
     * The public replacement for the legacy kingdom events page. Requires no
     * authentication and only lists gatherings explicitly published to the
     * kingdom calendar (issues #58/#60). Events are grouped by month and show
     * activity icons and web links inline.
     *
     * @return \Cake\Http\Response|null|void Renders view
     */
    public function publicCalendar()
    {
        $this->Authorization->skipAuthorization();
        $this->viewBuilder()->setLayout('public_event');

        $calendarSettings = (new PublicCalendarSettings($this->fetchTable('AppSettings')))->load();
        $calendarEmbed = $this->request->getQuery('embed') === '1';
        $calendarStyle = PublicCalendarSettings::style($calendarSettings);
        $calendarLogo = $calendarSettings['artwork'] === 'logo'
            ? PublicCalendarSettings::logoUrl($calendarSettings) : null;
        $calendarIcon = $calendarSettings['artwork'] === 'none'
            ? null : IconCatalog::canonical($calendarSettings['header_icon']);
        if ($calendarEmbed) {
            $response = $this->response->withHeader('Cache-Control', 'private, no-store');
            $origins = PublicCalendarSettings::frameOrigins($calendarSettings['embed_origins']);
            $calendarPath = $this->request->getAttribute('base', '') . '/events';
            if (
                $origins && $this->request->is(['get', 'head'])
                && $this->request->getUri()->getPath() === $calendarPath
            ) {
                $response = $response->withHeader(PublicCalendarSettings::FRAME_ORIGINS_HEADER, implode(' ', $origins));
            }
            $this->setResponse($response);
        }

        $today = CakeDateTime::now(TimezoneHelper::getUserTimezone())->startOfDay();
        $horizon = $today->addYears(2)->endOfDay();
        $publishedConditions = ['Gatherings.published' => true];

        // Activity filter - circles are just activities (e.g. "Laurel Circle"),
        // so filtering by activity covers the circles facet too
        $selectedActivityIds = array_values(array_unique(array_filter(array_map(
            'intval',
            (array)$this->request->getQuery('activities', []),
        ))));

        $search = $this->request->getQuery('q', '');
        $search = is_string($search) ? mb_substr(trim($search), 0, 200) : '';
        $selectedBranchId = (int)$this->request->getQuery('branch', 0);
        $circlesOnly = $this->request->getQuery('circles') === '1';
        $royalsOnly = $this->request->getQuery('royals') === '1';
        $hasFilters = $search !== '' || $selectedBranchId > 0 || $circlesOnly || $royalsOnly
            || $selectedActivityIds !== [];
        $monthOptions = [];
        for ($month = 1; $month <= 12; $month++) {
            $monthOptions[$month] = $today->startOfYear()->addMonths($month - 1)->format('F');
        }
        $monthInput = $this->request->getQuery('month', '');
        $yearInput = $this->request->getQuery('year', '');
        // Preserve links from the original combined month/year selector.
        if (is_string($monthInput) && preg_match('/^(\d{4})-(\d{2})$/D', $monthInput, $parts)) {
            $yearInput = $parts[1];
            $monthInput = $parts[2];
        }
        $selectedMonth = is_string($monthInput) && preg_match('/^(0?[1-9]|1[0-2])$/D', $monthInput)
            ? (int)$monthInput : null;
        $selectedYear = is_string($yearInput) && preg_match('/^[1-9]\d{3}$/D', $yearInput)
            ? (int)$yearInput : null;
        $isArchive = $this->request->getQuery('view') === 'archive' || $hasFilters
            || $selectedMonth !== null || $selectedYear !== null
            || ($monthInput === '' && $this->request->getQuery('month') !== null)
            || ($yearInput === '' && $this->request->getQuery('year') !== null);
        $from = $isArchive ? null : $today->startOfMonth();
        $until = $isArchive ? null : $horizon;
        if ($selectedYear !== null) {
            $from = new CakeDateTime(sprintf('%04d-%02d-01', $selectedYear, $selectedMonth ?? 1), 'UTC');
            $until = $selectedMonth !== null ? $from->endOfMonth() : $from->endOfYear();
        }

        $boundsQuery = $this->Gatherings->find()->where($publishedConditions);
        $bounds = $boundsQuery->select([
            'first_date' => $boundsQuery->func()->min('Gatherings.start_date')->setReturnType('datetime'),
            'last_date' => $boundsQuery->func()->max('Gatherings.end_date')->setReturnType('datetime'),
        ])->disableHydration()->first();
        $firstYear = (int)$today->format('Y');
        $lastYear = (int)$horizon->format('Y');
        if ($bounds['first_date']) {
            // Include adjacent years for events whose local date crosses a UTC year boundary.
            $firstYear = min($firstYear, (int)(new CakeDateTime($bounds['first_date']))->subDays(1)->format('Y'));
            $lastYear = max($lastYear, (int)(new CakeDateTime($bounds['last_date']))->addDays(1)->format('Y'));
        }
        $yearOptions = array_combine(range($firstYear, $lastYear), range($firstYear, $lastYear));
        if ($selectedYear !== null) {
            $yearOptions[$selectedYear] = $selectedYear;
            ksort($yearOptions);
        }

        $query = $this->Gatherings->find()
            ->contain([
                'Branches' => ['fields' => ['id', 'name']],
                'GatheringTypes' => ['fields' => ['id', 'name', 'color']],
                'GatheringActivities',
            ])
            ->where($publishedConditions)
            ->orderBy(['Gatherings.start_date' => 'ASC', 'Gatherings.id' => 'ASC']);

        // Widen UTC bounds for event-local dates; the row builder applies the exact local range.
        if ($from !== null) {
            $query->where(['Gatherings.end_date >=' => $from->subDays(1)]);
        }
        if ($until !== null) {
            $query->where(['Gatherings.start_date <=' => $until->addDays(1)]);
        }

        if ($selectedActivityIds !== []) {
            $activityGatheringIds = $this->fetchTable('GatheringsGatheringActivities')->find()
                ->select(['gathering_id'])
                ->where(['gathering_activity_id IN' => $selectedActivityIds]);
            $query->where(['Gatherings.id IN' => $activityGatheringIds]);
        }

        if ($circlesOnly) {
            $circleGatheringIds = $this->fetchTable('GatheringsGatheringActivities')->find()
                ->select(['gathering_id'])->innerJoinWith(
                    'GatheringActivities',
                    static fn($q) => $q->where([
                        'GatheringActivities.activity_type' => GatheringActivity::TYPE_ORDER_CIRCLE,
                    ]),
                );
            $query->where(['Gatherings.id IN' => $circleGatheringIds]);
        }
        if ($royalsOnly) {
            $royalGatheringIds = $this->fetchTable('GatheringsGatheringActivities')->find()
                ->select(['gathering_id'])->innerJoinWith(
                    'GatheringActivities',
                    static fn($q) => $q->where([
                        'GatheringActivities.activity_type' => GatheringActivity::TYPE_ROYAL_PROGRESS,
                    ]),
                );
            $query->where(['Gatherings.id IN' => $royalGatheringIds]);
        }
        if ($selectedBranchId > 0) {
            $query->where(['Gatherings.branch_id' => $selectedBranchId]);
        }
        if ($search !== '') {
            $pattern = '%' . addcslashes($search, '\\%_') . '%';
            $query->innerJoinWith('Branches')->where(['OR' => [
                'Gatherings.name ILIKE' => $pattern,
                'Gatherings.location ILIKE' => $pattern,
                'Branches.name ILIKE' => $pattern,
            ]]);
        }

        $calendarService = new PublicCalendarService();
        $archivePage = max(1, min(1000000, (int)$this->request->getQuery('page', 1)));
        $archiveHasNext = false;
        if ($isArchive) {
            $page = $calendarService->archivePage($query, $archivePage, $from, $until, $selectedMonth);
            $archiveHasNext = $page['hasNext'];
            $query->where(['Gatherings.id IN' => $page['ids'] ?: [-1]]);
        }
        $gatherings = $query->all();

        // Filter options: activities present on any published event,
        // regardless of the currently applied filter
        $publishedGatheringIds = $this->Gatherings->find()
            ->select(['id'])
            ->where($publishedConditions);
        $activityIdsOnCalendar = $this->fetchTable('GatheringsGatheringActivities')->find()
            ->select(['gathering_activity_id'])
            ->where(['gathering_id IN' => $publishedGatheringIds]);
        $availableActivities = $this->fetchTable('GatheringActivities')->find()
            ->select([
                'id', 'name', 'display_order', 'activity_type', 'icon_name', 'icon_source', 'icon_asset_key',
                'foreground_color', 'background_color',
            ])
            ->where(['GatheringActivities.id IN' => $activityIdsOnCalendar])->all()->toList();
        $activityGroups = PublicCalendarService::groupActivityOptions($availableActivities);
        $activitiesById = array_column($availableActivities, null, 'id');
        $selectedActivityLabels = [];
        if ($royalsOnly) {
            $selectedActivityLabels[] = __('Any Royal Progress');
        }
        if ($circlesOnly) {
            $selectedActivityLabels[] = __('Any order circle');
        }
        foreach (PublicCalendarService::publicActivities($availableActivities) as $activity) {
            if (in_array($activity->id, $selectedActivityIds, true)) {
                $selectedActivityLabels[] = $activity->name;
            }
        }

        $branchOptions = $this->fetchTable('Branches')->find('list')
            ->where(['Branches.id IN' => $this->Gatherings->find()->select(['branch_id'])->where($publishedConditions)])
            ->orderBy(['Branches.name' => 'ASC'])->toArray();
        $calendarMonths = $calendarService->build($gatherings, $from, $until, $selectedMonth, !$isArchive);
        $visibleIds = [];
        foreach ($calendarMonths as $month) {
            foreach ($month['rows'] as $row) {
                if (!$row['empty']) {
                    $visibleIds[$row['event']['gathering']->id] = true;
                }
            }
        }
        $eventCount = count($visibleIds);
        $user = null;
        $calendarAttendances = [];
        $rsvpGatherings = [];
        $identity = $calendarEmbed ? null : $this->Authentication->getIdentity();
        if ($identity) {
            $user = $this->fetchTable('Members')->get($identity->id);
            if ($visibleIds !== []) {
                $calendarAttendances = $this->fetchTable('GatheringAttendances')->find()
                    ->where(['member_id' => $user->id, 'gathering_id IN' => array_keys($visibleIds)])
                    ->all()->indexBy('gathering_id')->toArray();
            }
            foreach ($gatherings as $gathering) {
                if (
                    isset($visibleIds[$gathering->id]) && $gathering->end_date >= CakeDateTime::now()
                    && (!$gathering->is_cancelled || isset($calendarAttendances[$gathering->id]))
                ) {
                    $rsvpGatherings[$gathering->id] = $gathering;
                }
            }
        }

        $this->set(compact(
            'calendarSettings',
            'calendarEmbed',
            'calendarStyle',
            'calendarLogo',
            'calendarIcon',
            'calendarMonths',
            'eventCount',
            'activityGroups',
            'activitiesById',
            'selectedActivityIds',
            'selectedActivityLabels',
            'search',
            'selectedBranchId',
            'circlesOnly',
            'royalsOnly',
            'monthOptions',
            'yearOptions',
            'selectedYear',
            'isArchive',
            'archivePage',
            'archiveHasNext',
            'user',
            'calendarAttendances',
            'rsvpGatherings',
            'selectedMonth',
            'branchOptions',
            'hasFilters',
        ));
    }

    /**
     * Public iCalendar subscription feed.
     *
     * Returns a multi-event VCALENDAR that calendar apps can subscribe to.
     * Accepts the same filter[column][] query parameters as the calendar grid.
     *
     * @param \App\Services\ICalendarService $iCalendarService iCalendar service
     * @return \Cake\Http\Response iCalendar feed response
     */
    public function feed(ICalendarService $iCalendarService)
    {
        $this->Authorization->skipAuthorization();

        $cutoff = new CakeDateTime('-30 days');
        $feedUntil = new CakeDateTime('+2 years');
        $query = $this->Gatherings->find()
            ->contain([
                'Branches',
                'GatheringTypes',
                'GatheringActivities',
                'GatheringStaff' => [
                    'conditions' => ['GatheringStaff.show_on_public_page' => true],
                    'Members' => ['fields' => ['id', 'sca_name']],
                ],
            ])
            ->where([
                'Gatherings.end_date >=' => $cutoff,
                'Gatherings.start_date <=' => $feedUntil,
                // Only events explicitly published to the kingdom calendar
                // appear in the public feed (issue #58).
                'Gatherings.published' => true,
            ])
            ->orderBy(['Gatherings.start_date' => 'ASC']);

        // Apply the same grid filters the calendar UI uses
        $columnsMetadata = GatheringsGridColumns::getColumns();
        $incomingFilters = $this->request->getQuery('filter', []);
        if (!is_array($incomingFilters)) {
            $incomingFilters = [];
        }
        $calendarNameParts = [];
        $normalizedFilters = [];

        foreach ($incomingFilters as $columnKey => $filterValue) {
            if (empty($filterValue)) {
                continue;
            }

            $columnMeta = $columnsMetadata[$columnKey] ?? null;
            if (!$columnMeta || empty($columnMeta['filterable'])) {
                continue;
            }

            // Skip custom-handler and date-range columns (feed uses its own date range)
            if (!empty($columnMeta['customFilterHandler']) || ($columnMeta['filterType'] ?? null) === 'date-range') {
                continue;
            }

            $fieldToFilter = $columnMeta['queryField'] ?? $columnKey;
            $qualifiedField = strpos($fieldToFilter, '.') === false
                ? 'Gatherings.' . $fieldToFilter
                : $fieldToFilter;

            $values = is_array($filterValue) ? $filterValue : [$filterValue];
            $values = array_values(array_filter($values, static fn($value): bool => $value !== '' && $value !== null));
            sort($values);
            if (empty($values)) {
                continue;
            }
            $normalizedFilters[$columnKey] = $values;
            $query->where([$qualifiedField . ' IN' => $values]);
        }

        ksort($normalizedFilters);
        // Build calendar display name from active filter values
        if (!empty($incomingFilters['branch_id'])) {
            $branchIds = (array)$incomingFilters['branch_id'];
            $branchNames = $this->fetchTable('Branches')->find()
                ->select(['name'])
                ->where(['Branches.public_id IN' => $branchIds])
                ->all()
                ->extract('name')
                ->toArray();
            if (!empty($branchNames)) {
                $calendarNameParts[] = implode(', ', $branchNames);
            }
        }
        if (!empty($incomingFilters['gathering_type_id'])) {
            $typeIds = array_map('intval', (array)$incomingFilters['gathering_type_id']);
            $typeNames = $this->fetchTable('GatheringTypes')->find()
                ->select(['name'])
                ->where(['id IN' => $typeIds])
                ->all()
                ->extract('name')
                ->toArray();
            if (!empty($typeNames)) {
                $calendarNameParts[] = implode(', ', $typeNames);
            }
        }

        $calendarName = 'KMP Gatherings';
        if (!empty($calendarNameParts)) {
            $calendarName .= ' - ' . implode(' / ', $calendarNameParts);
        }

        $baseUrl = $this->request->scheme() . '://' . $this->request->host()
            . $this->request->getAttribute('base');

        $cacheKey = 'gatherings_ical_' . sha1(json_encode([
            'baseUrl' => $baseUrl,
            'filters' => $normalizedFilters,
            'from' => $cutoff->format('Y-m-d'),
            'until' => $feedUntil->format('Y-m-d'),
        ]));
        $icsContent = Cache::remember($cacheKey, function () use (
            $iCalendarService,
            $query,
            $calendarName,
            $baseUrl,
        ): string {
            return $iCalendarService->generateFeed($query->all(), $calendarName, $baseUrl);
        }, 'grid_filter_options');
        $etag = '"' . sha1($icsContent) . '"';

        $response = $this->response
            ->withType('text/calendar')
            ->withCharset('UTF-8')
            ->withHeader('Content-Disposition', 'inline')
            ->withHeader('Cache-Control', 'public, max-age=900')
            ->withHeader('ETag', $etag);

        if ($this->request->getHeaderLine('If-None-Match') === $etag) {
            return $response->withStatus(304);
        }

        return $response
            ->withStringBody($icsContent);
    }

    /**
     * Download calendar file for a gathering
     *
     * Generates an iCalendar (.ics) file that can be imported into
     * calendar applications (Google Calendar, Outlook, iOS Calendar, etc.)
     *
     * Security logic:
     * - If gathering has public_page_enabled = true: accessible to anyone (authenticated or not)
     * - If gathering has public_page_enabled = false: requires authentication (but no policy check)
     *
     * @param \App\Services\ICalendarService $iCalendarService iCalendar service
     * @param string|null $publicId Gathering public ID (for public access)
     * @param int|null $id Gathering ID (for authenticated access)
     * @return \Cake\Http\Response iCalendar file download response
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When gathering not found
     */
    public function downloadCalendar(ICalendarService $iCalendarService, ?string $publicId = null)
    {
        if (!$publicId) {
            throw new NotFoundException(__('Gathering not found.'));
        }
        $gathering = $this->Gatherings->find()
            ->where(['Gatherings.public_id' => $publicId])
            ->contain([
                'Branches',
                'GatheringTypes',
                'GatheringActivities',
                'GatheringStaff' => [
                    'Members' => ['fields' => ['id', 'sca_name']],
                ],
            ])
            ->firstOrFail();

        // Build public URL
        $baseUrl = $this->request->getAttribute('base');
        $fullBaseUrl = $this->request->scheme() . '://' . $this->request->host() . $baseUrl;
        $eventUrl = $gathering->publicEventUrl($fullBaseUrl . '/gatherings/public-landing/' . $gathering->public_id);

        // Calendar downloads are public for gatherings with a public landing
        // page or published to the kingdom calendar; otherwise require login.
        if ($gathering->public_page_enabled === false && $gathering->published === false) {
            // Private gathering - require authentication but no policy check
            $identity = $this->Authentication->getIdentity();
            if (!$identity) {
                throw new NotFoundException(__('The calendar for this gathering is not publicly available.'));
            }
        }

        // Skip authorization policy check - authentication (if required) is sufficient
        $this->Authorization->skipAuthorization();
        // Generate iCalendar content
        $icsContent = $iCalendarService->generateICalendar($gathering, $eventUrl);

        // Generate filename
        $filename = $iCalendarService->getFilename($gathering) . '.ics';

        // Create response with iCalendar content
        $response = $this->response
            ->withType('text/calendar')
            ->withCharset('UTF-8')
            ->withDownload($filename)
            ->withStringBody($icsContent);

        return $response;
    }

    /**
     * Mobile calendar view
     *
     * Renders a touch-optimized calendar view for mobile devices.
     * Uses swipe navigation and simplified event display.
     *
     * @return \Cake\Http\Response|null|void
     */
    public function mobileCalendar()
    {
        $securityGathering = $this->Gatherings->newEmptyEntity();
        $this->Authorization->authorize($securityGathering, 'index');

        $currentUser = $this->Authentication->getIdentity();
        $userTimezone = TimezoneHelper::getUserTimezone($currentUser);
        $timezone = new DateTimeZone($userTimezone);
        $today = new DateTime('now', $timezone);

        $defaultYear = (int)$today->format('Y');
        $defaultMonth = (int)$today->format('m');

        // Get member's auth card URL for offline navigation
        $member = $this->Authentication->getIdentity();
        $authCardUrl = $member ? '/members/view-mobile-card' : '/';

        $this->set(compact('defaultYear', 'defaultMonth', 'authCardUrl'));
        $this->viewBuilder()->setLayout('mobile_app');
    }

    /**
     * Mobile calendar data endpoint
     *
     * Returns JSON data for the mobile calendar view.
     * Optimized for mobile with minimal data transfer.
     *
     * @return \Cake\Http\Response
     */
    public function mobileCalendarData()
    {
        $this->response = OfflineIdentity::bind($this->response, $this->request);
        $securityGathering = $this->Gatherings->newEmptyEntity();
        $this->Authorization->authorize($securityGathering, 'index');

        $this->request->allowMethod(['get']);

        $currentUser = $this->Authentication->getIdentity();
        $userTimezone = TimezoneHelper::getUserTimezone($currentUser);
        $timezone = new DateTimeZone($userTimezone);

        $year = (int)$this->request->getQuery('year', date('Y'));
        $month = (int)$this->request->getQuery('month', date('m'));

        // Validate parameters
        if ($year < 1900 || $year > 2100) {
            $year = (int)date('Y');
        }
        if ($month < 1 || $month > 12) {
            $month = (int)date('m');
        }

        // Calculate calendar boundaries (month view aligned to weeks)
        $startDate = new DateTime(sprintf('%04d-%02d-01', $year, $month), $timezone);
        $endDate = (clone $startDate)->modify('last day of this month')->setTime(23, 59, 59);

        // Align to week boundaries (Sunday start)
        $calendarStart = clone $startDate;
        $dayOfWeek = (int)$calendarStart->format('w');
        if ($dayOfWeek > 0) {
            $calendarStart->modify("-{$dayOfWeek} days");
        }
        $calendarStart->setTime(0, 0, 0);

        $calendarEnd = clone $endDate;
        $endDayOfWeek = (int)$calendarEnd->format('w');
        if ($endDayOfWeek < 6) {
            $calendarEnd->modify('+' . (6 - $endDayOfWeek) . ' days');
        }
        $calendarEnd->setTime(23, 59, 59);

        // Convert to UTC for query
        $calendarStartUtc = TimezoneHelper::toUtc($calendarStart->format('Y-m-d H:i:s'), $userTimezone);
        $calendarEndUtc = TimezoneHelper::toUtc($calendarEnd->format('Y-m-d H:i:s'), $userTimezone);

        // Query gatherings
        $gatherings = $this->Gatherings->find()
            ->select([
                'Gatherings.id',
                'Gatherings.public_id',
                'Gatherings.name',
                'Gatherings.start_date',
                'Gatherings.end_date',
                'Gatherings.location',
                'Gatherings.cancelled_at',
                'Gatherings.public_page_enabled',
            ])
            ->contain([
                'Branches' => ['fields' => ['id', 'name']],
                'GatheringTypes' => ['fields' => ['id', 'name', 'color']],
                'GatheringActivities',
                'GatheringAttendances' => function ($q) use ($currentUser) {
                    return $q->where(['GatheringAttendances.member_id' => $currentUser->id]);
                },
            ])
            ->where([
                'OR' => [
                    [
                        'Gatherings.start_date >=' => $calendarStartUtc->format('Y-m-d H:i:s'),
                        'Gatherings.start_date <=' => $calendarEndUtc->format('Y-m-d H:i:s'),
                    ],
                    [
                        'Gatherings.end_date >=' => $calendarStartUtc->format('Y-m-d H:i:s'),
                        'Gatherings.end_date <=' => $calendarEndUtc->format('Y-m-d H:i:s'),
                    ],
                    [
                        'Gatherings.start_date <=' => $calendarStartUtc->format('Y-m-d H:i:s'),
                        'Gatherings.end_date >=' => $calendarEndUtc->format('Y-m-d H:i:s'),
                    ],
                ],
            ])
            ->order(['Gatherings.start_date' => 'ASC'])
            ->all();

        // Format for mobile display
        $events = [];
        foreach ($gatherings as $gathering) {
            // Convert dates to user timezone
            $startLocal = TimezoneHelper::toUserTimezone($gathering->start_date, $userTimezone);
            $endLocal = TimezoneHelper::toUserTimezone($gathering->end_date, $userTimezone);

            $events[] = [
                'id' => $gathering->id,
                'public_id' => $gathering->public_id,
                'name' => $gathering->name,
                'start_date' => $startLocal->format('Y-m-d'),
                'start_time' => $startLocal->format('H:i'),
                'end_date' => $endLocal->format('Y-m-d'),
                'end_time' => $endLocal->format('H:i'),
                'location' => $gathering->location,
                'is_cancelled' => $gathering->cancelled_at !== null,
                'is_multi_day' => $startLocal->format('Y-m-d') !== $endLocal->format('Y-m-d'),
                'branch' => $gathering->branch ? $gathering->branch->name : null,
                'public_page_enabled' => (bool)$gathering->public_page_enabled,
                'type' => $gathering->gathering_type ? [
                    'name' => $gathering->gathering_type->name,
                    'color' => $gathering->gathering_type->color,
                ] : null,
                'activities' => array_map(function ($activity) {
                    return GatheringActivityPresentationService::appearanceData($activity);
                }, $gathering->gathering_activities ?? []),
                'user_attending' => !empty($gathering->gathering_attendances),
                'attendance_id' => !empty($gathering->gathering_attendances)
                    ? $gathering->gathering_attendances[0]->id
                    : null,
                'share_with_kingdom' => !empty($gathering->gathering_attendances)
                    ? $gathering->gathering_attendances[0]->share_with_kingdom
                    : false,
                'share_with_hosting_group' => !empty($gathering->gathering_attendances)
                    ? $gathering->gathering_attendances[0]->share_with_hosting_group
                    : false,
                'share_with_crown' => !empty($gathering->gathering_attendances)
                    ? $gathering->gathering_attendances[0]->share_with_crown
                    : false,
                'public_note' => !empty($gathering->gathering_attendances)
                    ? $gathering->gathering_attendances[0]->public_note
                    : null,
            ];
        }

        // Calculate navigation
        $prevMonth = (clone $startDate)->modify('-1 month');
        $nextMonth = (clone $startDate)->modify('+1 month');

        $response = [
            'success' => true,
            'data' => [
                'year' => $year,
                'month' => $month,
                'month_name' => $startDate->format('F'),
                'calendar_start' => $calendarStart->format('Y-m-d'),
                'calendar_end' => $calendarEnd->format('Y-m-d'),
                'events' => $events,
                'navigation' => [
                    'prev' => [
                        'year' => (int)$prevMonth->format('Y'),
                        'month' => (int)$prevMonth->format('m'),
                    ],
                    'next' => [
                        'year' => (int)$nextMonth->format('Y'),
                        'month' => (int)$nextMonth->format('m'),
                    ],
                ],
            ],
        ];

        return $this->response
            ->withType('application/json')
            ->withStringBody(json_encode($response));
    }
}
