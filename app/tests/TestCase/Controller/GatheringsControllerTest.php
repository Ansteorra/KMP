<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\KMP\GridColumns\GatheringsGridColumns;
use App\KMP\Telemetry\RequestQueryCounter;
use App\KMP\TenantContext;
use App\KMP\TenantMetadata;
use App\KMP\TimezoneHelper;
use App\Model\Entity\ActionItem;
use App\Model\Entity\GatheringActivity;
use App\Model\Entity\GridView;
use App\Services\GridViewService;
use App\Services\PublicCalendarSettings;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Awards\Model\Entity\Bestowal;
use Awards\Model\Entity\BestowalTodoTemplateItem;
use Awards\Model\Entity\CourtAgendaItem;
use Awards\Model\Entity\CourtAgendaSegment;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Waivers\Policy\GatheringWaiverPolicy;

/**
 * App\Controller\GatheringsController Test Case
 *
 * Tests CRUD operations, activity selection, waiver requirement determination,
 * and activity locking functionality for gatherings.
 *
 * @uses \App\Controller\GatheringsController
 */
class GatheringsControllerTest extends HttpIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->authenticateAsSuperUser();
    }

    /**
     * Test index method
     *
     * @return void
     * @uses \App\Controller\GatheringsController::index()
     */
    public function testIndex(): void
    {
        $this->get('/gatherings');
        $this->assertResponseOk();
        $this->assertResponseContains('Gatherings');
    }

    /**
     * Test grid table frame keeps column metadata when date/type filters are applied.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::gridData()
     */
    public function testGridDataTableFrameRendersColumnsWithFilteredRows(): void
    {
        $monthStart = new DateTimeImmutable('first day of this month 00:00:00', new DateTimeZone('UTC'));
        $monthEnd = $monthStart->modify('last day of this month');
        $gatheringStart = $monthStart->modify('+14 days')->setTime(10, 0);
        $gatheringEnd = $gatheringStart->modify('+2 hours');
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $gathering = $gatherings->newEntity([
            'branch_id' => 2,
            'gathering_type_id' => 1,
            'name' => 'Grid Frame Column Regression',
            'description' => 'Verifies filtered table-frame responses render columns.',
            'start_date' => $gatheringStart,
            'end_date' => $gatheringEnd,
            'location' => 'Grid Test Site',
            'timezone' => 'America/Chicago',
            'public_page_enabled' => true,
            'created_by' => self::ADMIN_MEMBER_ID,
        ]);
        $gatherings->saveOrFail($gathering);

        $this->configRequest([
            'headers' => ['Turbo-Frame' => 'gatherings-grid-table'],
        ]);
        $this->get(
            '/gatherings/grid-data?start_date_start=' . $monthStart->format('Y-m-d')
            . '&start_date_end=' . $monthEnd->format('Y-m-d')
            . '&filter%5Bgathering_type_id%5D%5B%5D=1&dirty%5Bfilters%5D=1'
            . '&search=Grid%20Frame%20Column%20Regression',
        );

        $this->assertResponseOk();
        $body = (string)$this->_response->getBody();
        $this->assertStringContainsString('data-column-key="name"', $body);
        $this->assertStringContainsString('data-column-key="gathering_type_id"', $body);
        $this->assertResponseContains('Grid Frame Column Regression');
    }

    /**
     * Filter-only metadata cannot be forced into the rendered grid columns.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::gridData()
     */
    public function testGridDataExcludesFilterOnlyColumnsFromRequestedColumns(): void
    {
        $this->configRequest([
            'headers' => ['Turbo-Frame' => 'gatherings-grid-table'],
        ]);
        $this->get('/gatherings/grid-data?columns=name,relative_event_date');

        $this->assertResponseOk();
        $this->assertResponseContains('data-column-key="name"');
        $this->assertResponseNotContains('data-column-key="relative_event_date"');
    }

    /**
     * A saved relative-date filter resolves "today" on every request.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::gridData()
     */
    public function testSavedGridViewFiltersGatheringsTodayOrAfter(): void
    {
        $past = $this->createCalendarGathering('Relative Date Filter Past', false, [
            'start_date' => date('Y-m-d H:i:s', strtotime('-2 days')),
            'end_date' => date('Y-m-d H:i:s', strtotime('-2 days +4 hours')),
        ]);
        $future = $this->createCalendarGathering('Relative Date Filter Future', false, [
            'start_date' => date('Y-m-d H:i:s', strtotime('+2 days')),
            'end_date' => date('Y-m-d H:i:s', strtotime('+2 days +4 hours')),
        ]);
        $ongoing = $this->createCalendarGathering('Relative Date Filter Ongoing', false, [
            'start_date' => date('Y-m-d H:i:s', strtotime('-2 days')),
            'end_date' => date('Y-m-d H:i:s', strtotime('+2 days')),
        ]);
        $currentUser = $this->getTableLocator()->get('Members')->get(self::ADMIN_MEMBER_ID);
        $gridView = (new GridViewService())->createView([
            'grid_key' => 'Gatherings.index.main',
            'name' => 'Rolling Future Gatherings',
            'config' => json_encode([
                'filters' => [
                    [
                        'field' => 'relative_event_date',
                        'operator' => 'in',
                        'value' => ['today_or_after'],
                    ],
                ],
            ]),
        ], $currentUser);
        $this->assertInstanceOf(GridView::class, $gridView);
        if (!$gridView instanceof GridView) {
            return;
        }

        $this->get(
            '/gatherings/grid-data?view_id=' . $gridView->id
            . '&search=Relative%20Date%20Filter',
        );

        $this->assertResponseOk();
        $this->assertResponseContains($future->name);
        $this->assertResponseContains($ongoing->name);
        $this->assertResponseNotContains($past->name);
    }

    /**
     * A copied system view keeps its symbolic schedule scope while other filters are edited.
     */
    public function testCopiedGatheringViewKeepsScheduleWindowWhenFiltersAreDirty(): void
    {
        $prefix = 'Copied Schedule Window ' . uniqid();
        $overlap = $this->createCalendarGathering($prefix . ' Overlap', false, [
            'start_date' => (new DateTimeImmutable(
                'first day of last month 00:00:00',
                new DateTimeZone('UTC'),
            ))->format('Y-m-d H:i:s'),
            'end_date' => (new DateTimeImmutable(
                'last day of next month 23:59:59',
                new DateTimeZone('UTC'),
            ))->format('Y-m-d H:i:s'),
        ]);
        $past = $this->createCalendarGathering($prefix . ' Past', false, [
            'start_date' => (new DateTimeImmutable(
                'first day of -5 months 00:00:00',
                new DateTimeZone('UTC'),
            ))->format('Y-m-d H:i:s'),
            'end_date' => (new DateTimeImmutable(
                'last day of -4 months 23:59:59',
                new DateTimeZone('UTC'),
            ))->format('Y-m-d H:i:s'),
        ]);
        $this->assertContains(
            [
                'field' => 'schedule_window',
                'operator' => 'eq',
                'value' => GatheringsGridColumns::SCHEDULE_WINDOW_THIS_MONTH,
            ],
            GatheringsGridColumns::getSystemViews()['sys-gatherings-this-month']['config']['filters'],
        );
        $currentUser = $this->getTableLocator()->get('Members')->get(self::ADMIN_MEMBER_ID);
        $gridView = (new GridViewService())->createView([
            'grid_key' => 'Gatherings.index.main',
            'name' => 'Copied This Month ' . uniqid(),
            'config' => json_encode([
                'filters' => [
                    [
                        'field' => 'schedule_window',
                        'operator' => 'in',
                        'value' => [GatheringsGridColumns::SCHEDULE_WINDOW_THIS_MONTH],
                    ],
                    [
                        'field' => 'gathering_type_id',
                        'operator' => 'in',
                        'value' => ['1'],
                    ],
                ],
            ]),
        ], $currentUser);
        $this->assertInstanceOf(GridView::class, $gridView);
        if (!$gridView instanceof GridView) {
            return;
        }
        $this->assertSame(
            ['schedule_window', 'gathering_type_id'],
            array_column($gridView->getConfigArray()['filters'], 'field'),
        );

        $this->get('/gatherings/grid-data?' . http_build_query([
            'view_id' => $gridView->id,
            'search' => $prefix,
            'filter' => [
                'schedule_window' => GatheringsGridColumns::SCHEDULE_WINDOW_THIS_MONTH,
                'gathering_type_id' => '1',
            ],
            'dirty' => ['filters' => '1'],
        ]));

        $this->assertResponseOk();
        $this->assertResponseContains($overlap->name);
        $this->assertResponseNotContains($past->name);
        $gridState = $this->viewVariable('gridState');
        $this->assertSame(
            [GatheringsGridColumns::SCHEDULE_WINDOW_THIS_MONTH],
            $gridState['filters']['active']['schedule_window'],
        );
        $this->assertContains('schedule_window', $gridState['config']['lockedFilters']);
        $this->assertFalse($gridState['filters']['available']['schedule_window']['showInFilterMenu']);
    }

    /**
     * Test view method
     *
     * @return void
     * @uses \App\Controller\GatheringsController::view()
     */
    public function testView(): void
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $gathering = $gatherings->find()
            ->contain(['Creators'])
            ->first();
        if (!$gathering) {
            $this->markTestSkipped('No gathering found in seed data');
        }
        $this->get('/gatherings/view/' . $gathering->public_id);
        $this->assertResponseOk();
        $this->assertResponseContains('Created By');
        $this->assertResponseContains(h($gathering->creator->sca_name));

        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/gatherings/view/' . $gathering->public_id);
        $this->assertResponseOk();
        $this->assertResponseNotContains('Created By');
    }

    /** Confirm prompts keep quoted record names intact inside the escaped attribute. */
    public function testViewConfirmMessagesEscapeQuotedNames(): void
    {
        $gathering = $this->createCalendarGathering('Fall "Crown" Tourney', false, [
            'cancelled_at' => DateTime::now(),
        ]);
        $this->linkActivity($gathering, 'Open "Target" Archery');

        $this->get('/gatherings/view/' . $gathering->public_id);
        $this->assertResponseOk();

        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML((string)$this->_response->getBody());
        libxml_clear_errors();
        $messages = [];
        foreach ((new DOMXPath($dom))->query('//a[@data-confirm-message]') as $link) {
            $messages[] = $link->getAttribute('data-confirm-message');
        }
        $this->assertContains('Are you sure you want to restore "Fall "Crown" Tourney"?', $messages);
        $this->assertContains('Remove "Open "Target" Archery" from this gathering?', $messages);
        $this->assertResponseContains('data-confirm-message="Remove &quot;Open &quot;Target&quot; Archery&quot; from this gathering?"');
        $this->assertResponseNotContains('Archery"=""');
    }

    /** Members get the native reader and only contacts marked for sharing. */
    public function testMemberReaderKeepsPrivateContactsAndManagementOut(): void
    {
        $gathering = $this->createCalendarGathering('Native reader gathering', false, [
            'description' => 'A **readable** day of activities.',
            'location' => 'Reader Park, Testville',
            'public_page_enabled' => false,
        ]);
        $staff = $this->getTableLocator()->get('GatheringStaff');
        foreach ([true => 'Shared contact', false => 'Private contact'] as $shared => $name) {
            $staff->saveOrFail($staff->newEntity([
                'gathering_id' => $gathering->id,
                'sca_name' => $name,
                'role' => 'Helper',
                'show_on_public_page' => (bool)$shared,
                'email' => $shared ? 'shared@example.test' : 'private@example.test',
                'created_by' => self::ADMIN_MEMBER_ID,
            ]));
        }
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/gatherings/view/' . $gathering->public_id);
        $this->assertResponseOk();
        $this->assertResponseContains('gathering-reader');
        $this->assertResponseContains('id="nav-overview-tab"');
        $this->assertResponseContains('<strong>readable</strong>');
        $this->assertResponseContains('Shared contact');
        $this->assertResponseNotContains('Private contact');
        $this->assertResponseNotContains('private@example.test');
        $this->assertResponseNotContains('gathering-public-surface');
        $this->assertResponseNotContains('fonts.googleapis.com');
        $this->assertResponseNotContains('id="nav-details-tab"');
        $this->assertResponseNotContains('id="nav-staff-tab"');
        $this->assertResponseNotContains('id="qrCodeModal"');
        $this->assertSame(1, substr_count((string)$this->_response->getBody(), 'id="attendGatheringModal"'));
    }

    /** Metadata is a secondary panel, while authorized tools retain their original targets. */
    public function testOrganizerReaderKeepsToolsAndOneRsvpModal(): void
    {
        $gathering = $this->createCalendarGathering('Organizer reader', false, ['public_page_enabled' => true]);
        $this->get('/gatherings/view/' . $gathering->public_id);
        $this->assertResponseOk();
        foreach (['nav-overview', 'nav-details', 'nav-schedule', 'nav-activities', 'nav-attendance'] as $panel) {
            $this->assertResponseContains('id="' . $panel . '"');
        }
        $body = (string)$this->_response->getBody();
        $this->assertLessThan(strpos($body, 'Created By'), strpos($body, 'id="nav-tabButtons"'));
        $this->assertSame(1, substr_count($body, 'id="attendGatheringModal"'));
        $this->assertSame(1, substr_count($body, 'id="qrCodeModal"'));
        $this->assertSame('upcoming', $this->viewVariable('readerStatus'));
        $this->assertTrue($this->viewVariable('readerCanRsvp'));
        // The public page link sits with the event links below the summaries, not in the header tools.
        $this->assertSame(1, substr_count($body, 'View Public Page'));
        $this->assertGreaterThan(strpos($body, 'gathering-reader-links'), strpos($body, 'View Public Page'));
        $this->assertLessThan(strpos($body, 'id="nav-tabButtons"'), strpos($body, 'View Public Page'));
    }

    /** Cancellation prevents new RSVPs; owners can still update an existing RSVP. */
    public function testReaderCancellationAndExistingAttendance(): void
    {
        $gathering = $this->createCalendarGathering('Cancelled reader', false);
        $gathering->set('cancelled_at', new DateTime());
        $this->getTableLocator()->get('Gatherings')->saveOrFail($gathering);
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/gatherings/view/' . $gathering->public_id);
        $this->assertResponseOk();
        $this->assertSame('cancelled', $this->viewVariable('readerStatus'));
        $this->assertFalse($this->viewVariable('readerCanRsvp'));
        $this->assertResponseNotContains('id="attendGatheringModal"');

        $attendances = $this->getTableLocator()->get('GatheringAttendances');
        $attendances->saveOrFail($attendances->newEntity([
            'gathering_id' => $gathering->id,
            'member_id' => self::TEST_MEMBER_AGATHA_ID,
        ]));
        $this->get('/gatherings/view/' . $gathering->public_id);
        $this->assertResponseOk();
        $this->assertTrue($this->viewVariable('readerCanRsvp'));
        $this->assertResponseContains('Update Attendance');
    }

    /** The duration picker persists computed ends and can switch back to an open-ended entry. */
    public function testScheduleDurationPickerPersistsAndEdits(): void
    {
        $gathering = $this->createCalendarGathering('Duration picker', false, [
            'start_date' => new DateTimeImmutable('2026-10-10 00:00:00', new DateTimeZone('UTC')),
            'end_date' => new DateTimeImmutable('2026-10-12 00:00:00', new DateTimeZone('UTC')),
        ]);
        $data = [
            'start_datetime' => '2026-10-10T23:45', 'duration_minutes' => '90',
            'is_other' => '1', 'display_title' => 'Midnight activity', 'description' => 'Timing regression',
        ];
        $this->post('/gatherings/add-scheduled-activity/' . $gathering->public_id, $data);
        $this->assertResponseOk();
        $result = json_decode((string)$this->_response->getBody(), true);
        $this->assertTrue($result['success'], json_encode($result));
        $table = $this->getTableLocator()->get('GatheringScheduledActivities');
        $activity = $table->get($result['data']['id']);
        $this->assertTrue($activity->has_end_time);
        $this->assertSame('2026-10-11 04:45', $activity->start_datetime->format('Y-m-d H:i'));
        $this->assertSame('2026-10-11 06:15', $activity->end_datetime->format('Y-m-d H:i'));

        $url = '/gatherings/edit-scheduled-activity/' . $gathering->public_id . '/' . $activity->id;
        $this->post($url, array_replace($data, ['duration_minutes' => 'existing', 'display_title' => 'Renamed']));
        $this->assertTrue(json_decode((string)$this->_response->getBody(), true)['success']);
        $this->assertSame('2026-10-11 06:15', $table->get($activity->id)->end_datetime->format('Y-m-d H:i'));

        $this->post($url, array_replace($data, ['duration_minutes' => 'other']));
        $this->assertTrue(json_decode((string)$this->_response->getBody(), true)['success']);
        $this->assertNull($table->get($activity->id)->end_datetime);
        $this->assertFalse($table->get($activity->id)->has_end_time);
    }

    /** Reject unsupported durations and activities whose computed end exceeds the gathering. */
    public function testScheduleDurationPickerRejectsInvalidAndOutOfRangeDurations(): void
    {
        $gathering = $this->createCalendarGathering('Duration bounds', false, [
            'start_date' => new DateTimeImmutable('2026-10-10 00:00:00', new DateTimeZone('UTC')),
            'end_date' => new DateTimeImmutable('2026-10-10 23:00:00', new DateTimeZone('UTC')),
        ]);
        foreach (['17', '0', '-15', '241', 'existing', '60'] as $duration) {
            $this->post('/gatherings/add-scheduled-activity/' . $gathering->public_id, [
                'start_datetime' => '2026-10-10T17:45', 'duration_minutes' => $duration,
                'is_other' => '1', 'display_title' => 'Must not save',
            ]);
            $this->assertResponseOk();
            $result = json_decode((string)$this->_response->getBody(), true);
            $this->assertFalse($result['success'], json_encode($result));
        }
    }

    /** Scheduled activities show exact minute durations, including quarter-hour choices. */
    public function testViewRendersScheduledActivityDurations(): void
    {
        $gathering = $this->createCalendarGathering('Schedule Duration Regression', false);
        $scheduledActivities = $this->getTableLocator()->get('GatheringScheduledActivities');
        $expectedLabels = [
            1 => '1 minute', 15 => '15 minutes', 30 => '30 minutes', 45 => '45 minutes',
            60 => '60 minutes', 90 => '90 minutes', 120 => '120 minutes', 240 => '240 minutes',
        ];
        foreach ($expectedLabels as $minutes => $label) {
            $activity = $this->createScheduledActivity(
                $gathering,
                self::ADMIN_MEMBER_ID,
                'Duration ' . $minutes,
            );
            $activity->has_end_time = true;
            $activity->end_datetime = $activity->start_datetime->modify('+' . $minutes . ' minutes');
            $scheduledActivities->saveOrFail($activity);
        }
        $this->createScheduledActivity($gathering, self::ADMIN_MEMBER_ID, 'Open-ended activity');

        $this->get('/gatherings/view/' . $gathering->public_id);
        $this->assertResponseOk();
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML((string)$this->_response->getBody());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        foreach ($expectedLabels as $minutes => $label) {
            $cells = $xpath->query('//tr[td/strong[text()="Duration ' . $minutes . '"]]/td[1]');
            $this->assertCount(1, $cells);
            $text = preg_replace('/\s+/', ' ', $cells->item(0)->textContent);
            $this->assertStringContainsString('(' . $label . ')', $text);
        }
        $openEndedCells = $xpath->query('//tr[td/strong[text()="Open-ended activity"]]/td[1]');
        $this->assertCount(1, $openEndedCells);
        $this->assertStringNotContainsString('minute', $openEndedCells->item(0)->textContent);
    }

    /**
     * Creator metadata remains visible when a gathering has no explicit timezone.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::view()
     */
    public function testViewShowsCreatorWithoutGatheringTimezone(): void
    {
        $gathering = $this->createCalendarGathering('Gathering Without Timezone', false, [
            'timezone' => null,
        ]);

        $this->get('/gatherings/view/' . $gathering->public_id);

        $this->assertResponseOk();
        $this->assertResponseContains('Created By');
    }

    /**
     * Share controls remain operable so disabled-state guidance is reachable.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::view()
     */
    public function testViewShareControlsAreAccessible(): void
    {
        $disabledGathering = $this->createCalendarGathering('Private Gathering', false, [
            'public_page_enabled' => false,
        ]);
        $this->get('/gatherings/view/' . $disabledGathering->public_id);

        $this->assertResponseOk();
        $this->assertResponseContains('Public landing page is disabled for this gathering.');
        $this->assertResponseNotContains('aria-expanded="false" disabled');

        $enabledGathering = $this->createCalendarGathering('Public Gathering', false, [
            'public_page_enabled' => true,
        ]);
        $this->get('/gatherings/view/' . $enabledGathering->public_id);

        $this->assertResponseOk();
        $this->assertResponseContains('label class="text-muted d-block mb-2" for="publicLandingUrlInput"');
    }

    /**
     * Quick Create is one short form; a multi-group actor picks the hosting group.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::add()
     */
    public function testAddGet(): void
    {
        $this->get('/gatherings/add');
        $this->assertResponseOk();
        $this->assertResponseContains('Quick Create Gathering');
        $this->assertResponseContains('data-controller="gathering-form"');
        $this->assertResponseNotContains('gathering-wizard');
        $this->assertResponseNotContains('website_destination');
        $this->assertResponseNotContains('name="description"');
        $this->assertResponseContains('href="/gatherings/wizard"');
        $this->assertResponseContains('data-controller="quarter-hour-datetime" data-datetime-field="start_date"');
        $this->assertResponseContains('<option value="09:15">');
        $this->assertResponseNotContains('<option value="09:10">');
        $this->assertResponseNotContains('type="datetime-local"');
        $this->assertResponseContains('name="location"');
        $this->assertResponseContains('name="timezone"');

        $this->assertNull($this->viewVariable('gathering')->branch_id, 'Multi-group actors choose a hosting group.');
        $this->assertResponseContains('role="combobox"');
        $this->assertResponseContains('id="gathering-host-branch_name-disp"');
        $this->assertResponseNotContains('data-ac-init-selection-value');
    }

    /** A creator limited to one hosting group gets it pre-filled and locked. */
    public function testAddPrefillsTheOnlyHostingGroup(): void
    {
        $this->grantGatheringCreation(self::TEST_MEMBER_AGATHA_ID, self::TEST_BRANCH_LOCAL_ID);
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);

        $this->get('/gatherings/add');

        $this->assertResponseOk();
        $this->assertSame([self::TEST_BRANCH_LOCAL_ID], array_keys($this->viewVariable('branches')));
        $this->assertSame(self::TEST_BRANCH_LOCAL_ID, $this->viewVariable('gathering')->branch_id);
        $this->assertTrue($this->viewVariable('lockBranch'));
        $this->assertResponseContains('type="hidden" name="branch_id" value="' . self::TEST_BRANCH_LOCAL_ID . '"');
    }

    /** Calendar day links keep pre-filling the start of a Quick Create. */
    public function testAddPrefillsTheCalendarStartDate(): void
    {
        $this->get('/gatherings/add?start_date=2027-03-04T09:00');

        $this->assertResponseOk();
        $this->assertSame('2027-03-04 09:00', $this->viewVariable('gathering')->start_date->format('Y-m-d H:i'));
        $this->assertResponseContains('href="/gatherings/wizard?start_date=2027-03-04T09%3A00"');
    }

    /** Grant a branch-only gathering creation role. */
    private function grantGatheringCreation(int $memberId, int $branchId): void
    {
        $permissions = $this->getTableLocator()->get('Permissions');
        $permission = $permissions->saveOrFail($permissions->newEntity([
            'name' => 'Create local gatherings fixture ' . $memberId, 'scoping_rule' => 'Branch Only',
        ]));
        $policies = $this->getTableLocator()->get('PermissionPolicies');
        $grants = [
            ['App\\Policy\\GatheringPolicy', 'canAdd'],
            ['App\\Policy\\GatheringPolicy', 'canEdit'],
            ['App\\Policy\\GatheringsTablePolicy', 'canAdd'],
        ];
        foreach ($grants as [$class, $method]) {
            $policies->saveOrFail($policies->newEntity([
                'permission_id' => $permission->id,
                'policy_class' => $class, 'policy_method' => $method,
            ]));
        }
        $roles = $this->getTableLocator()->get('Roles');
        $role = $roles->saveOrFail($roles->newEntity(['name' => 'Local gathering creator fixture ' . $memberId]));
        $roles->getConnection()->insert('roles_permissions', [
            'role_id' => $role->id, 'permission_id' => $permission->id,
            'created' => DateTime::now()->toDateTimeString(), 'created_by' => self::ADMIN_MEMBER_ID,
        ]);
        $memberRoles = $this->getTableLocator()->get('MemberRoles');
        $memberRoles->saveOrFail($memberRoles->newEntity([
            'member_id' => $memberId, 'role_id' => $role->id, 'branch_id' => $branchId,
            'start_on' => DateTime::now()->subDays(1), 'expires_on' => DateTime::now()->addDays(1),
            'approver_id' => self::ADMIN_MEMBER_ID,
            'created_by' => self::ADMIN_MEMBER_ID, 'modified_by' => self::ADMIN_MEMBER_ID,
        ]));
        Cache::clearGroup('security');
    }

    public function testAddFiltersTypesWithRestrictedDefaultActivities(): void
    {
        [$restricted, $allowed] = $this->createTypePermissionFixtures();
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);
        $this->get('/gatherings/add');

        $this->assertResponseOk();
        $this->assertResponseNotContains($restricted->name);
        $this->assertResponseContains($allowed->name);
        $this->assertResponseContains('aria-describedby="gathering-type-availability gathering-type-description"');
    }

    public function testAddSuperuserCanSelectRestrictedTypesForEveryBranch(): void
    {
        [$restricted] = $this->createTypePermissionFixtures();
        $this->get('/gatherings/add');

        $this->assertResponseOk();
        $choices = $this->viewVariable('gatheringTypesByBranch');
        foreach ([self::KINGDOM_BRANCH_ID, self::TEST_BRANCH_STARGATE_ID] as $branchId) {
            $this->assertContains($restricted->id, array_column($choices[$branchId], 'value'));
        }
    }

    public function testAddTypeChoicesRespectActivityGrantBranchScope(): void
    {
        [$restricted, , , $activityPermission] = $this->createTypePermissionFixtures();
        $permissions = $this->getTableLocator()->get('Permissions');
        $global = $permissions->saveOrFail($permissions->newEntity([
            'name' => 'Create gathering anywhere fixture', 'scoping_rule' => 'Global',
        ]));
        $policies = $this->getTableLocator()->get('PermissionPolicies');
        foreach (['canAdd', 'canEdit'] as $method) {
            $policies->saveOrFail($policies->newEntity([
                'permission_id' => $global->id,
                'policy_class' => 'App\\Policy\\GatheringPolicy', 'policy_method' => $method,
            ]));
        }
        $roles = $this->getTableLocator()->get('Roles');
        $role = $roles->saveOrFail($roles->newEntity([
            'name' => 'Branch-scoped activity fixture',
        ]));
        foreach ([$global->id, $activityPermission->id] as $permissionId) {
            $roles->getConnection()->insert('roles_permissions', [
                'role_id' => $role->id, 'permission_id' => $permissionId,
                'created' => DateTime::now()->toDateTimeString(), 'created_by' => self::ADMIN_MEMBER_ID,
            ]);
        }
        $memberRoles = $this->getTableLocator()->get('MemberRoles');
        $memberRoles->saveOrFail($memberRoles->newEntity([
            'member_id' => self::TEST_MEMBER_BRYCE_ID, 'role_id' => $role->id,
            'branch_id' => self::TEST_BRANCH_STARGATE_ID,
            'start_on' => DateTime::now()->subDays(1), 'expires_on' => DateTime::now()->addDays(1),
            'approver_id' => self::ADMIN_MEMBER_ID,
            'created_by' => self::ADMIN_MEMBER_ID, 'modified_by' => self::ADMIN_MEMBER_ID,
        ]));
        Cache::clearGroup('security');
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);
        $driver = $roles->getConnection()->getDriver();
        $originalLogger = $driver->getLogger();
        $wasLogging = (new ReflectionProperty($driver, 'logQueries'))->getValue($driver);
        $ruleReads = 0;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('log')->willReturnCallback(function ($level, $message, $context) use (&$ruleReads): void {
            if (str_contains((string)$message, 'FROM gathering_activity_assignment_permissions')) {
                $ruleReads++;
            }
        });
        $driver->setLogger(new RequestQueryCounter($logger));
        $driver->enableQueryLogging();
        try {
            $this->get('/gatherings/add');
        } finally {
            (new ReflectionProperty($driver, 'logger'))->setValue($driver, $originalLogger);
            if (!$wasLogging) {
                $driver->disableQueryLogging();
            }
        }

        $this->assertResponseOk();
        $this->assertSame(1, $ruleReads, 'Branches and template activities must share one rules read.');
        $choices = $this->viewVariable('gatheringTypesByBranch');
        $this->assertContains($restricted->id, array_column($choices[self::TEST_BRANCH_STARGATE_ID], 'value'));
        $this->assertNotContains($restricted->id, array_column($choices[self::KINGDOM_BRANCH_ID], 'value'));
    }

    public function testAddRejectsRestrictedTypeWithoutSavingAndPreservesForm(): void
    {
        [$restricted] = $this->createTypePermissionFixtures();
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);
        $this->post('/gatherings/add', [
            'branch_id' => self::TEST_BRANCH_STARGATE_ID,
            'gathering_type_id' => $restricted->id,
            'name' => 'Restricted type submission',
            'start_date' => '2027-01-01T09:00',
        ]);

        $this->assertResponseCode(422);
        $this->assertResponseContains('activities you are not authorized to assign');
        $this->assertResponseContains('value="Restricted type submission"');
        $this->assertResponseContains('aria-describedby="gathering-type-availability gathering-type-description gathering-type-id-error"');
        $this->assertResponseContains('id="gathering-type-id-error"');
        $this->assertResponseNotContains('Page Not Found');
        $this->assertFalse($this->getTableLocator()->get('Gatherings')->exists([
            'name' => 'Restricted type submission',
        ]));
    }

    public function testAddAllowsTypeWithUnrestrictedDefaultActivities(): void
    {
        [, $allowed, $activity] = $this->createTypePermissionFixtures();
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);
        $this->post('/gatherings/add', [
            'branch_id' => self::TEST_BRANCH_STARGATE_ID,
            'gathering_type_id' => $allowed->id,
            'name' => 'Allowed type submission',
            'start_date' => '2027-01-01T09:00',
        ]);

        $this->assertRedirect();
        $gathering = $this->getTableLocator()->get('Gatherings')->find()
            ->where(['name' => 'Allowed type submission'])->firstOrFail();
        $this->assertTrue($this->getTableLocator()->get('GatheringsGatheringActivities')->exists([
            'gathering_id' => $gathering->id, 'gathering_activity_id' => $activity->id,
        ]));
    }

    /** Types with mixed default activities must reject any unauthorized activity. */
    private function createTypePermissionFixtures(): array
    {
        $types = $this->getTableLocator()->get('GatheringTypes');
        $restricted = $types->saveOrFail($types->newEntity(['name' => 'Restricted default activity type']));
        $allowed = $types->saveOrFail($types->newEntity(['name' => 'Allowed default activity type']));
        $activities = $this->getTableLocator()->get('GatheringActivities');
        $ordinary = $activities->saveOrFail($activities->newEntity(['name' => 'Ordinary default fixture']));
        $protected = $activities->saveOrFail($activities->newEntity(['name' => 'Protected default fixture']));
        $permissions = $this->getTableLocator()->get('Permissions');
        $permission = $permissions->saveOrFail($permissions->newEntity([
            'name' => 'Restricted default fixture grant', 'scoping_rule' => 'Branch Only',
        ]));
        $rules = $this->getTableLocator()->get('GatheringActivityAssignmentPermissions');
        $rules->saveOrFail($rules->newEntity([
            'gathering_activity_id' => $protected->id, 'permission_id' => $permission->id,
        ]));
        $links = $this->getTableLocator()->get('GatheringTypeGatheringActivities');
        foreach ([[$restricted, $ordinary], [$restricted, $protected], [$allowed, $ordinary]] as [$type, $activity]) {
            $links->saveOrFail($links->newEntity([
                'gathering_type_id' => $type->id, 'gathering_activity_id' => $activity->id,
                'not_removable' => false,
            ]));
        }

        return [$restricted, $allowed, $ordinary, $permission];
    }

    /**
     * Quick Create links the calendar to the group's own website when it has one.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::add()
     */
    public function testAddPostUsesTheHostingGroupWebsite(): void
    {
        $branches = $this->getTableLocator()->get('Branches');
        $branch = $branches->get(self::TEST_BRANCH_STARGATE_ID);
        $branch->links = [
            ['url' => 'https://facebook.example.test/stargate', 'type' => 'facebook'],
            ['url' => 'https://stargate.example.test/', 'type' => 'link'],
        ];
        $branches->saveOrFail($branch);
        $this->enableCsrfToken();
        $this->post('/gatherings/add', [
            'branch_id' => self::TEST_BRANCH_STARGATE_ID,
            'gathering_type_id' => 1,
            'name' => 'New Test Gathering',
            // Quick Create ignores fields outside its form.
            'description' => 'Not part of quick create',
            'public_page_enabled' => '1',
            'start_date' => '2025-08-01T10:00',
            'end_date' => '2025-08-03T16:00',
            'location' => 'Test Location',
        ]);
        $this->assertRedirectContains('/gatherings/view/');

        $gathering = $this->getTableLocator()->get('Gatherings')->find()
            ->where(['name' => 'New Test Gathering'])->firstOrFail();
        $this->assertSame('https://stargate.example.test/', $gathering->website_url);
        $this->assertFalse($gathering->public_page_enabled);
        $this->assertNull($gathering->description);
        $this->assertSame('Test Location', $gathering->location);
        $this->assertFalse($gathering->published);
    }

    /** Without a usable group website, Quick Create links to the generated gathering page. */
    public function testAddPostFallsBackToTheGeneratedPage(): void
    {
        $branches = $this->getTableLocator()->get('Branches');
        $branch = $branches->get(self::TEST_BRANCH_STARGATE_ID);
        $branch->links = [['url' => 'javascript:alert(1)', 'type' => 'link']];
        $branches->saveOrFail($branch);
        $this->post('/gatherings/add', [
            'branch_id' => self::TEST_BRANCH_STARGATE_ID,
            'gathering_type_id' => 1,
            'name' => 'Generated page gathering',
            'start_date' => '2027-08-01T10:00',
        ]);
        $this->assertRedirectContains('/gatherings/view/');

        $gathering = $this->getTableLocator()->get('Gatherings')->find()
            ->where(['name' => 'Generated page gathering'])->firstOrFail();
        $this->assertNull($gathering->website_url);
        $this->assertTrue($gathering->public_page_enabled);
    }

    public static function gatheringDestinationChoices(): array
    {
        return [
            'hosted' => ['kmp', 'https://example.test/old', null, true],
            'external' => ['external', 'https://example.test/current', 'https://example.test/current', false],
            'unlinked' => ['none', 'https://example.test/old', null, false],
        ];
    }

    #[DataProvider('gatheringDestinationChoices')]
    public function testWizardGatheringDestination(
        string $choice,
        string $submittedUrl,
        ?string $savedUrl,
        bool $hasPublicPage,
    ): void {
        $name = 'Guided gathering ' . $choice;
        $this->post('/gatherings/wizard', [
            'name' => $name,
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'gathering_type_id' => $this->getTableLocator()->get('GatheringTypes')->find()->firstOrFail()->id,
            'start_date' => '2027-02-10T10:00',
            'website_destination' => $choice,
            'website_url' => $submittedUrl,
            // A stale checkbox value cannot add a second destination.
            'public_page_enabled' => '1',
        ]);
        $this->assertRedirectContains('/gatherings/view/');
        $gathering = $this->getTableLocator()->get('Gatherings')->find()->where(['name' => $name])->firstOrFail();
        $this->assertSame($savedUrl, $gathering->website_url);
        $this->assertSame($hasPublicPage, $gathering->public_page_enabled);
        $this->assertFalse($gathering->published);
    }

    public function testWizardGatheringExternalDestinationRequiresUrl(): void
    {
        $this->post('/gatherings/wizard', [
            'name' => 'Guided gathering without external URL',
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'gathering_type_id' => $this->getTableLocator()->get('GatheringTypes')->find()->firstOrFail()->id,
            'start_date' => '2027-02-10T10:00',
            'website_destination' => 'external',
            'website_url' => '',
        ]);
        $this->assertResponseCode(422);
        $this->assertResponseContains('Enter the website visitors should open.');
        $this->assertResponseContains('data-gathering-wizard-error-step-value="3"');
        $this->assertResponseContains('value="Guided gathering without external URL"');
    }

    /** Guided Setup renders all seven steps and starts multi-group actors without a hosting group. */
    public function testWizardGetNew(): void
    {
        $this->get('/gatherings/wizard');

        $this->assertResponseOk();
        $this->assertResponseContains('data-controller="gathering-form gathering-wizard"');
        foreach (['1. Basics', '4. Staff', '5. Activities', '6. Schedule', '7. Review'] as $step) {
            $this->assertResponseContains($step);
        }
        $this->assertResponseContains('name="staff[__KEY__][role]"');
        $this->assertResponseContains('name="schedule[__KEY__][title]"');
        $this->assertResponseContains('data-gathering-wizard-target="activity"');
        $this->assertResponseContains('Create Gathering');
        $this->assertResponseContains('data-gathering-wizard-furthest-step-value="0"');
        $this->assertNull($this->viewVariable('gathering')->branch_id);
        $this->assertResponseNotContains('name="_modified"');
    }

    /** Step 5 offers only activities the member may add; restricted ones need their grant. */
    public function testWizardOffersOnlyAssignableActivities(): void
    {
        [, , $ordinary, $permission] = $this->createTypePermissionFixtures();
        $protected = $this->getTableLocator()->get('GatheringActivityAssignmentPermissions')->find()
            ->where(['permission_id' => $permission->id])->firstOrFail()->gathering_activity_id;
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);

        $this->get('/gatherings/wizard');

        $this->assertResponseOk();
        $offered = array_column($this->viewVariable('activityRows'), 'id');
        $this->assertNotContains((int)$protected, $offered, 'Restricted activities need their assignment grant.');
        $this->assertResponseNotContains('id="wizard-activity-' . $protected . '"');
        $assignable = $this->viewVariable('assignableByBranch');
        $this->assertNotEmpty($assignable, 'The member can create gatherings in at least one group.');
        foreach ($assignable as $branchActivityIds) {
            $this->assertNotContains((int)$protected, $branchActivityIds);
        }
        if (in_array((int)$ordinary->id, array_merge(...array_values($assignable)), true)) {
            // Unrestricted activities stay open to members who can edit gatherings in a group.
            $this->assertContains((int)$ordinary->id, $offered);
        }
        $this->assertResponseContains('Choose a hosting group in step 1 to see the activities you can add.');
    }

    /** A forged post cannot add a restricted activity or schedule entries that depend on it. */
    public function testWizardRejectsForgedActivityAndItsSchedule(): void
    {
        [, $allowed, , $permission] = $this->createTypePermissionFixtures();
        $protected = (int)$this->getTableLocator()->get('GatheringActivityAssignmentPermissions')->find()
            ->where(['permission_id' => $permission->id])->firstOrFail()->gathering_activity_id;
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);

        $this->post('/gatherings/wizard', [
            'name' => 'Forged activity gathering',
            'branch_id' => self::TEST_BRANCH_STARGATE_ID,
            'gathering_type_id' => $allowed->id,
            'start_date' => '2027-05-01T09:00',
            'end_date' => '2027-05-01T17:00',
            'website_destination' => 'kmp',
            'activities' => [(string)$protected => ['activity_id' => $protected, 'selected' => '1']],
            'schedule' => [
                'n1' => ['activity' => (string)$protected, 'start' => '2027-05-01T10:00', 'duration' => '60',
                    'title' => 'Forged Bout'],
                'n2' => ['activity' => '999999', 'start' => '2027-05-01T11:00', 'duration' => '60',
                    'title' => 'Unknown Activity Slot'],
            ],
        ]);

        $this->assertResponseCode(422);
        $this->assertResponseContains('data-gathering-wizard-error-step-value="5"');
        $this->assertResponseContains('You are not authorized to add Protected default fixture');
        $this->assertResponseContains('Forged Bout: choose an activity that is part of this gathering.');
        $this->assertResponseContains('Unknown Activity Slot: choose an activity that is part of this gathering.');
        $this->assertFalse($this->getTableLocator()->get('Gatherings')->exists(['name' => 'Forged activity gathering']));
        $this->assertFalse($this->getTableLocator()->get('GatheringsGatheringActivities')->exists([
            'gathering_activity_id' => $protected,
        ]));
        $this->assertFalse($this->getTableLocator()->get('GatheringScheduledActivities')->exists([
            'display_title IN' => ['Forged Bout', 'Unknown Activity Slot'],
        ]));
    }

    /** Rerunning Guided Setup loads the gathering's staff and schedule for editing. */
    public function testWizardRerunLoadsExistingDetails(): void
    {
        [$gathering] = $this->createWizardGathering();

        $this->get('/gatherings/wizard/' . $gathering->public_id);

        $this->assertResponseOk();
        $this->assertResponseContains('Guided Setup: ' . $gathering->name);
        $this->assertResponseContains('Wizard Gate Captain');
        $this->assertResponseContains('value="Wizard Opening Court"');
        $this->assertResponseContains('name="_modified"');
        $this->assertResponseContains('data-gathering-wizard-furthest-step-value="7"');
        $this->assertResponseContains('Save changes');
    }

    /** A rerun shows member-linked staff by name with their stored role and contact, and saving it changes nothing. */
    public function testWizardRerunShowsMemberStaffAndKeepsThemOnUnchangedSave(): void
    {
        [$gathering] = $this->createWizardGathering();
        $members = $this->getTableLocator()->get('Members');
        $steward = $members->get(self::TEST_MEMBER_AGATHA_ID);
        $marshal = $members->get(self::TEST_MEMBER_BRYCE_ID);
        $staff = $this->getTableLocator()->get('GatheringStaff');
        $stewardRow = $staff->saveOrFail($staff->newEntity([
            'gathering_id' => $gathering->id, 'member_id' => $steward->id, 'role' => 'Event Steward',
            'is_steward' => true, 'email' => 'wizard-steward@example.test', 'phone' => '555-0100',
            'contact_notes' => 'Text first', 'sort_order' => 0,
        ]));
        $marshalRow = $staff->saveOrFail($staff->newEntity([
            'gathering_id' => $gathering->id, 'member_id' => $marshal->id, 'role' => 'Marshal in Charge',
            'is_steward' => false, 'sort_order' => 101,
        ]));
        $before = $staff->find()->where(['gathering_id' => $gathering->id])->orderBy(['id' => 'ASC'])
            ->all()->map(fn($row) => $row->toArray())->toList();

        $this->get('/gatherings/wizard/' . $gathering->public_id);

        $this->assertResponseOk();
        $this->assertResponseNotContains('data-row-label="Unknown"');
        $this->assertResponseContains('data-row-label="' . h($steward->sca_name) . '"');
        $this->assertResponseContains('data-row-label="' . h($marshal->sca_name) . '"');
        $xpath = $this->wizardXPath();
        $field = fn(int $id, string $name): string => (string)$xpath->evaluate(
            sprintf('string(//*[@name="staff[%d][%s]"][not(@type="hidden")]/@value)', $id, $name),
        );
        $this->assertSame('Event Steward', $field($stewardRow->id, 'role'));
        $this->assertSame('wizard-steward@example.test', $field($stewardRow->id, 'email'));
        $this->assertSame('555-0100', $field($stewardRow->id, 'phone'));
        $this->assertSame('Marshal in Charge', $field($marshalRow->id, 'role'));

        // Submit the rendered form untouched, as a browser would.
        $this->post('/gatherings/wizard/' . $gathering->public_id, $this->wizardFormData($xpath));

        $this->assertRedirectContains('/gatherings/view/' . $gathering->public_id);
        $after = $staff->find()->where(['gathering_id' => $gathering->id])->orderBy(['id' => 'ASC'])
            ->all()->map(fn($row) => $row->toArray())->toList();
        $this->assertEquals($before, $after);
    }

    /** Members who cannot edit a gathering cannot rerun its Guided Setup. */
    public function testWizardRerunRequiresEditAccess(): void
    {
        [$gathering] = $this->createWizardGathering();
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);

        $this->get('/gatherings/wizard/' . $gathering->public_id);

        $this->assertResponseNotContains('Guided Setup: ' . $gathering->name);
        $this->assertResponseCode(302);
    }

    /** One Guided Setup save creates the gathering with staff, an extra activity and a schedule entry. */
    public function testWizardPostCreatesGatheringWithChildren(): void
    {
        $activity = $this->getTableLocator()->get('GatheringActivities')->saveOrFail(
            $this->getTableLocator()->get('GatheringActivities')->newEntity([
                'name' => 'Wizard Archery Range', 'description' => 'Target archery.',
            ]),
        );
        $this->post('/gatherings/wizard', [
            'name' => 'Wizard Created Gathering',
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'gathering_type_id' => $this->getTableLocator()->get('GatheringTypes')->find()->firstOrFail()->id,
            'start_date' => '2027-05-01T09:00',
            'end_date' => '2027-05-01T17:00',
            'timezone' => 'America/Chicago',
            'website_destination' => 'kmp',
            'staff' => ['n1' => [
                'id' => '', 'removed' => '0', 'member_public_id' => '', 'member_sca_name' => 'Wizard Volunteer',
                'role' => 'Gate', 'is_steward' => '0', 'show_on_public_page' => '1',
            ]],
            'activities' => [(string)$activity->id => [
                'activity_id' => $activity->id, 'selected' => '1', 'custom_description' => 'Bring your own bow.',
            ]],
            'schedule' => ['n2' => [
                'id' => '', 'removed' => '0', 'activity' => (string)$activity->id, 'start' => '2027-05-01T10:00',
                'duration' => '120', 'title' => 'Open Range', 'description' => '', 'pre_register' => '0',
            ]],
        ]);

        $this->assertRedirectContains('/gatherings/view/');
        $gathering = $this->getTableLocator()->get('Gatherings')->find()
            ->where(['name' => 'Wizard Created Gathering'])->firstOrFail();
        $this->assertTrue($gathering->public_page_enabled);
        $this->assertTrue($this->getTableLocator()->get('GatheringStaff')->exists([
            'gathering_id' => $gathering->id, 'sca_name' => 'Wizard Volunteer', 'role' => 'Gate',
        ]));
        $link = $this->getTableLocator()->get('GatheringsGatheringActivities')->find()
            ->where(['gathering_id' => $gathering->id, 'gathering_activity_id' => $activity->id])->firstOrFail();
        $this->assertSame('Bring your own bow.', $link->custom_description);
        $entry = $this->getTableLocator()->get('GatheringScheduledActivities')->find()
            ->where(['gathering_id' => $gathering->id, 'display_title' => 'Open Range'])->firstOrFail();
        $this->assertSame('2027-05-01 15:00', $entry->start_datetime->format('Y-m-d H:i'));
        $this->assertSame('2027-05-01 17:00', $entry->end_datetime->format('Y-m-d H:i'));
    }

    /** Row errors re-render the form on the failing step with the posted rows kept. */
    public function testWizardPostRowErrorsKeepPostedRows(): void
    {
        $this->post('/gatherings/wizard', [
            'name' => 'Wizard Invalid Schedule',
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'gathering_type_id' => $this->getTableLocator()->get('GatheringTypes')->find()->firstOrFail()->id,
            'start_date' => '2027-05-01T09:00',
            'website_destination' => 'kmp',
            'staff' => ['n1' => [
                'id' => '', 'removed' => '0', 'member_sca_name' => 'Kept Volunteer', 'role' => 'Herald',
            ]],
            'schedule' => ['n2' => [
                'id' => '', 'removed' => '0', 'activity' => 'other', 'start' => '2027-05-01T10:00',
                'duration' => '60', 'title' => '',
            ]],
        ]);

        $this->assertResponseCode(422);
        $this->assertResponseContains('data-gathering-wizard-error-step-value="6"');
        $this->assertResponseContains('Enter a title.');
        $this->assertResponseContains('value="Herald"');
        $this->assertResponseContains('name="schedule[n2][title]"');
        $this->assertFalse($this->getTableLocator()->get('Gatherings')->exists(['name' => 'Wizard Invalid Schedule']));
    }

    /** Parse the last response's Guided Setup form. */
    private function wizardXPath(): DOMXPath
    {
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML((string)$this->_response->getBody());
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    /**
     * Collect the values a browser would submit from the Guided Setup form, skipping row templates.
     *
     * @return array<string, mixed>
     */
    private function wizardFormData(DOMXPath $xpath): array
    {
        $pairs = [];
        $controls = $xpath->query('//form[contains(@data-controller, "gathering-wizard")]'
            . '//*[self::input or self::textarea or self::select][@name][not(ancestor::template)]');
        foreach ($controls as $control) {
            $name = $control->getAttribute('name');
            $disabled = $control->hasAttribute('disabled')
                || $xpath->evaluate('count(ancestor::fieldset[@disabled])', $control) > 0;
            if ($disabled || str_starts_with($name, '_Token') || $name === '_csrfToken') {
                continue;
            }
            $type = strtolower($control->getAttribute('type'));
            if (in_array($type, ['submit', 'button', 'file'], true)) {
                continue;
            }
            if (in_array($type, ['checkbox', 'radio'], true) && !$control->hasAttribute('checked')) {
                continue;
            }
            $value = match ($control->nodeName) {
                'textarea' => $control->textContent,
                'select' => (string)($xpath->query('.//option[@selected]', $control)->length > 0
                    ? $xpath->evaluate('string(.//option[@selected][1]/@value)', $control)
                    : $xpath->evaluate('string(.//option[1]/@value)', $control)),
                default => $control->getAttribute('value'),
            };
            $pairs[] = rawurlencode($name) . '=' . rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $data);

        return $data;
    }

    /**
     * @return array{0: \App\Model\Entity\Gathering}
     */
    private function createWizardGathering(): array
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $gathering = $gatherings->saveOrFail($gatherings->newEntity([
            'name' => 'Wizard Rerun Gathering',
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'gathering_type_id' => $this->getTableLocator()->get('GatheringTypes')->find()->firstOrFail()->id,
            'start_date' => new DateTime('2027-06-01 14:00:00'),
            'end_date' => new DateTime('2027-06-02 22:00:00'),
            'timezone' => 'America/Chicago',
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
        $staff = $this->getTableLocator()->get('GatheringStaff');
        $staff->saveOrFail($staff->newEntity([
            'gathering_id' => $gathering->id, 'sca_name' => 'Wizard Gate Captain', 'role' => 'Gate',
            'is_steward' => false, 'sort_order' => 100,
        ]));
        $this->createScheduledActivity($gathering, self::ADMIN_MEMBER_ID, 'Wizard Opening Court');

        return [$gathering];
    }

    /**
     * Test add method - POST with activities selected
     *
     * @return void
     * @uses \App\Controller\GatheringsController::add()
     */
    public function testAddPostWithActivities(): void
    {
        $this->enableCsrfToken();
        $this->post('/gatherings/add', [
            'branch_id' => 2,
            'gathering_type_id' => 1,
            'name' => 'Gathering with Activities',
            'description' => 'Test gathering with selected activities',
            'start_date' => '2025-09-01',
            'end_date' => '2025-09-03',
            'location' => 'Activity Test Location',
            'gathering_activities' => [
                '_ids' => [1, 2],
            ],
        ]);
        $this->assertResponseSuccess();

        // Verify the gathering was created
        $Gatherings = $this->getTableLocator()->get('Gatherings');
        $gathering = $Gatherings->find()
            ->where(['name' => 'Gathering with Activities'])
            ->first();

        $this->assertNotNull($gathering);
    }

    /**
     * Test edit method - GET
     *
     * @return void
     * @uses \App\Controller\GatheringsController::edit()
     */
    public function testEditGet(): void
    {
        $this->get('/gatherings/edit/1');
        $this->assertResponseOk();
        $this->assertResponseContains('Edit Gathering');
        $this->assertResponseContains('data-datetime-field="start_date"');
        $this->assertResponseContains('data-datetime-field="end_date"');
        $this->assertMatchesRegularExpression(
            '/<input type="hidden" name="start_date"[^>]*value="\d{4}-\d{2}-\d{2}T\d{2}:\d{2}"/',
            (string)$this->_response->getBody(),
        );
        $this->assertResponseNotContains('type="datetime-local"');
    }

    /** The edit form names the public page after the site and accepts only https links. */
    public function testEditPublicDetailsUseSiteTitleAndRequireHttps(): void
    {
        $original = Configure::read('KMP.ShortSiteTitle');
        Configure::write('KMP.ShortSiteTitle', 'Guild & <Friends>');
        try {
            $this->get('/gatherings/edit/1');
        } finally {
            Configure::write('KMP.ShortSiteTitle', $original);
        }
        $this->assertResponseOk();
        $this->assertResponseContains('Enable Guild &amp; &lt;Friends&gt; public event page');
        $this->assertResponseContains('enabled Guild &amp; &lt;Friends&gt; public event page');
        $this->assertResponseNotContains('KMP public event page');
        $this->assertResponseNotContains('Guild & <Friends>');
        $this->assertResponseNotContains('https:// or http://');
        $this->assertSame(2, substr_count(
            (string)$this->_response->getBody(),
            'pattern="[Hh][Tt][Tt][Pp][Ss]://.+"',
        ));
    }

    /**
     * Test edit method - POST with valid data
     *
     * @return void
     * @uses \App\Controller\GatheringsController::edit()
     */
    public function testEditPost(): void
    {
        $this->enableCsrfToken();
        $this->post('/gatherings/edit/1', [
            'name' => 'Updated Spring Crown',
            'description' => 'Updated description',
            'start_date' => '2025-05-15',
            'end_date' => '2025-05-17',
            'location' => 'Updated Location',
        ]);
        $this->assertResponseSuccess();

        // Verify the gathering was updated
        $Gatherings = $this->getTableLocator()->get('Gatherings');
        $gathering = $Gatherings->get(1);
        $this->assertEquals('Updated Spring Crown', $gathering->name);
        $this->assertRedirect(['action' => 'view', $gathering->public_id]);
    }

    /**
     * Test delete method
     *
     * @return void
     * @uses \App\Controller\GatheringsController::delete()
     */
    public function testDelete(): void
    {
        $Gatherings = $this->getTableLocator()->get('Gatherings');
        $gathering = $Gatherings->find()->orderBy(['id' => 'DESC'])->first();
        if (!$gathering) {
            $this->markTestSkipped('No gathering found in seed data');
        }

        $this->enableCsrfToken();
        $this->post('/gatherings/delete/' . $gathering->id);
        $this->assertResponseSuccess();
        $this->assertRedirect(['action' => 'index']);
    }

    /**
     * Test date validation - end_date must be >= start_date
     *
     * @return void
     * @uses \App\Controller\GatheringsController::add()
     */
    public function testDateValidation(): void
    {
        $this->enableCsrfToken();
        $this->post('/gatherings/add', [
            'branch_id' => 2,
            'gathering_type_id' => 1,
            'name' => 'Invalid Date Gathering',
            'description' => 'End date before start date',
            'start_date' => '2025-08-10',
            'end_date' => '2025-08-05', // Before start_date
            'location' => 'Test Location',
        ]);

        // Verify the gathering was NOT created (validation failure)
        $Gatherings = $this->getTableLocator()->get('Gatherings');
        $query = $Gatherings->find()->where(['name' => 'Invalid Date Gathering']);
        $this->assertEquals(0, $query->count());
    }

    /**
     * Test multi-day gathering date ranges (T121)
     *
     * @return void
     * @uses \App\Controller\GatheringsController::add()
     */
    public function testMultiDayGatheringDateRanges(): void
    {
        $this->enableCsrfToken();
        $this->post('/gatherings/add', [
            'branch_id' => 2,
            'gathering_type_id' => 1,
            'name' => 'Long Multi-Day Event',
            'description' => 'Week-long gathering',
            'start_date' => '2025-08-01',
            'end_date' => '2025-08-07', // 7 days
            'location' => 'Test Location',
        ]);
        $this->assertResponseSuccess();

        // Verify the gathering was created
        $Gatherings = $this->getTableLocator()->get('Gatherings');
        $gathering = $Gatherings->find()->where(['name' => 'Long Multi-Day Event'])->first();
        $this->assertNotNull($gathering);
    }

    /**
     * Test required waiver consolidation (T122)
     * When multiple activities require the same waiver type, it should appear once
     *
     * @return void
     * @uses \App\Controller\GatheringsController::view()
     */
    public function testRequiredWaiverConsolidation(): void
    {
        // Find a gathering that has both activities and waivers
        $Gatherings = $this->getTableLocator()->get('Gatherings');
        $GatheringWaivers = $this->getTableLocator()->get('Waivers.GatheringWaivers');

        $waiver = $GatheringWaivers->find()
            ->contain(['Gatherings'])
            ->first();
        if (!$waiver || !$waiver->gathering) {
            $this->markTestSkipped('No gathering with waivers found in seed data');
        }

        $gathering = $Gatherings->get($waiver->gathering_id);
        $this->get('/gatherings/view/' . $gathering->public_id);
        $this->assertResponseOk();

        // The view should load successfully with activities tab content
        $this->assertResponseContains('Activities');
    }

    /**
     * Test calendar grid returns all events in the requested range.
     *
     * The calendar view is bounded by date range and intentionally disables
     * Dataverse pagination so dense months are not capped at the old 200 rows.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::calendarGridData()
     */
    public function testCalendarGridDataReturnsMoreThanDefaultPageLimit(): void
    {
        $Gatherings = $this->getTableLocator()->get('Gatherings');
        $eventCount = 205;
        $records = [];

        for ($i = 1; $i <= $eventCount; $i++) {
            $day = (($i - 1) % 31) + 1;
            $hour = 8 + (($i - 1) % 10);
            $records[] = [
                'public_id' => sprintf('pg%06d', $i),
                'branch_id' => 2,
                'gathering_type_id' => 1,
                'name' => sprintf('Pagination Off Calendar Event %03d', $i),
                'description' => 'Calendar pagination regression test event.',
                'start_date' => sprintf('2099-12-%02d %02d:00:00', $day, $hour),
                'end_date' => sprintf('2099-12-%02d %02d:30:00', $day, $hour),
                'location' => 'Calendar Pagination Test Site',
                'timezone' => 'America/Chicago',
                'public_page_enabled' => true,
                'created_by' => self::ADMIN_MEMBER_ID,
            ];
        }

        $entities = $Gatherings->newEntities($records);
        $this->assertCount($eventCount, $Gatherings->saveManyOrFail($entities));

        $this->configRequest([
            'headers' => ['Turbo-Frame' => 'gatherings-calendar-grid-table'],
        ]);
        $this->get('/gatherings/calendar-grid-data?view=month&year=2099&month=12');

        $this->assertResponseOk();
        $this->assertResponseContains('Pagination Off Calendar Event 001');
        $this->assertResponseContains('Pagination Off Calendar Event 200');
        $this->assertResponseContains('Pagination Off Calendar Event 205');
    }

    /**
     * Personal calendar views are available to ordinary members and apply saved filters.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::calendarGridData()
     */
    public function testCalendarSavedViewsAreAvailableToAllMembers(): void
    {
        $branches = $this->getTableLocator()->get('Branches')->find()
            ->select(['id', 'public_id'])
            ->where(['public_id IS NOT' => null])
            ->orderBy(['id' => 'ASC'])
            ->limit(2)
            ->all()
            ->toList();
        $this->assertCount(2, $branches, 'Seed data must provide two branches for calendar view filtering.');

        $matching = $this->createCalendarGathering('Personal Calendar View Match', false, [
            'branch_id' => (int)$branches[0]->id,
            'start_date' => '2099-10-15 10:00:00',
            'end_date' => '2099-10-15 18:00:00',
        ]);
        $excluded = $this->createCalendarGathering('Personal Calendar View Excluded', false, [
            'branch_id' => (int)$branches[1]->id,
            'start_date' => '2099-10-16 10:00:00',
            'end_date' => '2099-10-16 18:00:00',
        ]);
        $member = $this->getTableLocator()->get('Members')->get(self::TEST_MEMBER_BRYCE_ID);
        $gridView = (new GridViewService())->createView([
            'grid_key' => 'Gatherings.calendar.main',
            'name' => 'My Branch Calendar',
            'config' => json_encode([
                'filters' => [[
                    'field' => 'branch_id',
                    'operator' => 'in',
                    'value' => [(string)$branches[0]->public_id],
                ]],
            ]),
        ], $member);
        $this->assertInstanceOf(GridView::class, $gridView);
        if (!$gridView instanceof GridView) {
            return;
        }
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);

        $this->get('/gatherings/calendar-grid-data?' . http_build_query([
            'view_id' => $gridView->id,
            'view' => 'list',
            'year' => '2099',
            'month' => '10',
        ]));

        $this->assertResponseOk();
        $this->assertResponseContains($matching->name);
        $this->assertResponseNotContains($excluded->name);
        $this->assertResponseContains('aria-label="Saved calendar views"');
        $this->assertResponseContains('role="tablist"');
        $this->assertResponseNotContains('flex-nowrap overflow-x-auto');
        $this->assertResponseContains('grid-view#saveView');
        $gridState = $this->viewVariable('gridState');
        $this->assertTrue($gridState['config']['canAddViews']);
        $this->assertTrue($gridState['config']['showViewTabs']);
        $this->assertSame((int)$gridView->id, (int)$gridState['view']['currentId']);
        $this->assertContains('My Branch Calendar', array_column($gridState['view']['available'], 'name'));
    }

    /**
     * Calendar navigation exposes the rendered mode and opens list events outside its frame.
     *
     * @return void
     */
    public function testCalendarViewControlsAndListEventTargets(): void
    {
        $this->createCalendarGathering('Calendar Navigation Target', false, [
            'start_date' => '2099-10-15 10:00:00',
            'end_date' => '2099-10-15 18:00:00',
        ]);
        $this->createCalendarGathering('Cancelled Calendar Navigation Target', true, [
            'start_date' => '2099-10-16 10:00:00',
            'end_date' => '2099-10-16 18:00:00',
        ]);
        foreach (['month', 'week', 'list'] as $mode) {
            $this->get('/gatherings/calendar-grid-data?year=2099&month=10&view=' . $mode);
            $this->assertResponseOk();
            $dom = new DOMDocument();
            $previous = libxml_use_internal_errors(true);
            try {
                $dom->loadHTML((string)$this->_response->getBody());
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }
            $xpath = new DOMXPath($dom);
            $selected = $xpath->query('//a[@data-calendar-view-mode][@aria-current="true"]');
            $this->assertCount(1, $selected);
            $this->assertSame($mode, $selected->item(0)->getAttribute('data-calendar-view-mode'));
            if ($mode === 'list') {
                $titles = $xpath->query('//h5/a[contains(@href,"/gatherings/view/")]');
                $this->assertGreaterThanOrEqual(2, $titles->length);
                foreach ($titles as $title) {
                    $this->assertSame('_top', $title->getAttribute('data-turbo-frame'));
                }
            }
        }
    }

    /**
     * Today navigation renders a scroll target in every calendar mode.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::calendarGridData()
     */
    public function testCalendarTodayNavigationRendersTargetInEveryView(): void
    {
        $baseQuery = 'year=2000&month=01&scroll_to_today=1';

        foreach (['month', 'week', 'list'] as $view) {
            $this->configRequest([
                'headers' => ['Turbo-Frame' => 'gatherings-calendar-grid-table'],
            ]);
            $weekStart = $view === 'week' ? '&week_start=2000-01-01' : '';
            $this->get("/gatherings/calendar-grid-data?view={$view}&{$baseQuery}{$weekStart}");

            $this->assertResponseOk();
            $this->assertResponseContains('id="gatherings-calendar-today"');
            $this->assertResponseContains('data-gatherings-calendar-scroll-to-today-value="1"');
        }
    }

    /**
     * The list-view today marker precedes a gathering already in progress.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::calendarGridData()
     */
    public function testCalendarListTodayMarkerPrecedesOngoingGathering(): void
    {
        $today = new DateTimeImmutable('now', new DateTimeZone(TimezoneHelper::getAppTimezone()));
        $ongoing = $this->createCalendarGathering('Ongoing Calendar Gathering', false, [
            'start_date' => $today->modify('-2 days')->format('Y-m-d 10:00:00'),
            'end_date' => $today->modify('+2 days')->format('Y-m-d 18:00:00'),
        ]);

        $this->configRequest([
            'headers' => ['Turbo-Frame' => 'gatherings-calendar-grid-table'],
        ]);
        $this->get(sprintf(
            '/gatherings/calendar-grid-data?view=list&year=%s&month=%s&scroll_to_today=1',
            $today->format('Y'),
            $today->format('m'),
        ));

        $this->assertResponseOk();
        $body = (string)$this->_response->getBody();
        $markerPosition = strpos($body, 'id="gatherings-calendar-today"');
        $gatheringPosition = strpos($body, h($ongoing->name));
        $this->assertNotFalse($markerPosition);
        $this->assertNotFalse($gatheringPosition);
        $this->assertLessThan($gatheringPosition, $markerPosition);
    }

    /**
     * The calendar list view shows the pre-register link when open and hides
     * it once pre-registration has closed.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::calendarGridData()
     */
    public function testCalendarListPreregisterLinkVisibility(): void
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $gatherings->saveOrFail($gatherings->newEntity([
            'public_id' => 'prgopen1',
            'branch_id' => 2,
            'gathering_type_id' => 1,
            'name' => 'Prereg Open Calendar Event',
            'start_date' => '2099-11-10 10:00:00',
            'end_date' => '2099-11-10 16:00:00',
            'timezone' => 'America/Chicago',
            'preregister_url' => 'https://ex.test/open-prereg',
            'preregister_closes_on' => '2099-11-01',
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
        $gatherings->saveOrFail($gatherings->newEntity([
            'public_id' => 'prgclsd1',
            'branch_id' => 2,
            'gathering_type_id' => 1,
            'name' => 'Prereg Closed Calendar Event',
            'start_date' => '2099-11-12 10:00:00',
            'end_date' => '2099-11-12 16:00:00',
            'timezone' => 'America/Chicago',
            'preregister_url' => 'https://ex.test/closed-prereg',
            // close date already in the past
            'preregister_closes_on' => '2000-01-01',
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));

        $this->configRequest([
            'headers' => ['Turbo-Frame' => 'gatherings-calendar-grid-table'],
        ]);
        $this->get('/gatherings/calendar-grid-data?view=list&year=2099&month=11');

        $this->assertResponseOk();
        $this->assertResponseContains('https://ex.test/open-prereg');
        $this->assertResponseNotContains('https://ex.test/closed-prereg');
    }

    /**
     * The calendar quick-view modal shows the pre-register link when open.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::quickView()
     */
    public function testQuickViewShowsOpenPreregisterLink(): void
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $gathering = $gatherings->saveOrFail($gatherings->newEntity([
            'public_id' => 'prgqv001',
            'branch_id' => 2,
            'gathering_type_id' => 1,
            'name' => 'Prereg Quick View Event',
            'start_date' => '2099-11-20 10:00:00',
            'end_date' => '2099-11-20 16:00:00',
            'timezone' => 'America/Chicago',
            'preregister_url' => 'https://ex.test/qv-prereg',
            'preregister_closes_on' => '2099-11-15',
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));

        $this->get('/gatherings/quick-view/' . $gathering->public_id);

        $this->assertResponseOk();
        $this->assertResponseContains('https://ex.test/qv-prereg');
        $this->assertResponseContains('Pre-Register');
    }

    public function testPublicLandingGroupsScheduleByGatheringTimezoneDate(): void
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $scheduledActivities = $this->getTableLocator()->get('GatheringScheduledActivities');

        $gathering = $gatherings->newEntity([
            'public_id' => 'tzpub001',
            'branch_id' => 2,
            'gathering_type_id' => 1,
            'name' => 'Timezone Grouping Public Test Event',
            'description' => 'Verifies public schedule date grouping.',
            'start_date' => '2099-12-01 00:00:00',
            'end_date' => '2099-12-03 12:00:00',
            'location' => 'Timezone Test Site',
            'timezone' => 'America/Los_Angeles',
            'public_page_enabled' => true,
            'created_by' => self::ADMIN_MEMBER_ID,
        ]);
        $savedGathering = $gatherings->save($gathering);
        $this->assertNotFalse($savedGathering);

        $scheduled = $scheduledActivities->newEntity([
            'gathering_id' => $savedGathering->id,
            'start_datetime' => '2099-12-02 01:30:00',
            'end_datetime' => '2099-12-02 02:00:00',
            'has_end_time' => true,
            'display_title' => 'Late Night Activity',
            'description' => 'Crosses local day boundary from UTC.',
            'pre_register' => false,
            'is_other' => true,
            'created_by' => self::ADMIN_MEMBER_ID,
        ]);
        $savedScheduled = $scheduledActivities->save($scheduled);
        $this->assertNotFalse($savedScheduled);

        $this->get('/gatherings/public-landing/' . $savedGathering->public_id);
        $this->assertResponseOk();
        $this->assertResponseContains('Tuesday, December 1, 2099');
        $this->assertResponseNotContains('Wednesday, December 2, 2099');
        $this->assertResponseContains('5:30 PM');
    }

    /**
     * Test activity management remains available when waivers are uploaded.
     *
     * When waivers have been uploaded for a gathering, editors can still add
     * activities because late activity additions may introduce new waiver needs,
     * but removals remain locked to preserve waiver context.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::view()
     */
    public function testActivityManagementAvailableWhenWaiversUploaded(): void
    {
        $gathering = $this->getGatheringWithUploadedWaivers();
        $this->get('/gatherings/view/' . $gathering->public_id);
        $this->assertResponseOk();

        $this->assertResponseContains('Add Activity');
        $this->assertResponseContains('addActivityModal');
    }

    /**
     * Test adding an activity remains allowed when waivers are uploaded.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::addActivity()
     */
    public function testAddActivityAllowedWhenWaiversUploaded(): void
    {
        $gathering = $this->getGatheringWithUploadedWaivers();
        $activity = $this->getActivityNotLinkedToGathering((int)$gathering->id);
        $links = $this->getTableLocator()->get('GatheringsGatheringActivities');

        $beforeCount = $links->find()
            ->where([
                'gathering_id' => $gathering->id,
                'gathering_activity_id' => $activity->id,
            ])
            ->count();
        $this->assertSame(0, $beforeCount);

        $this->post('/gatherings/add-activity/' . $gathering->id, [
            'activity_id' => (string)$activity->id,
            'custom_description' => 'Late-added activity that now needs waiver coverage.',
        ]);

        $this->assertRedirect(['action' => 'view', $gathering->public_id, '?' => ['tab' => 'activities']]);

        $link = $links->find()
            ->where([
                'gathering_id' => $gathering->id,
                'gathering_activity_id' => $activity->id,
            ])
            ->first();
        $this->assertNotNull($link);
        $this->assertSame('Late-added activity that now needs waiver coverage.', $link->custom_description);
    }

    /**
     * Test policy blocks removing an activity when it is the last one requiring submitted waivers.
     *
     * @return void
     * @uses \Waivers\Policy\GatheringWaiverPolicy::canRemoveGatheringActivity()
     */
    public function testRemoveActivityBlockedWhenLastRequiredWaiverActivity(): void
    {
        $gathering = $this->getGatheringWithUploadedWaivers();
        $waiverTypeId = $this->getSubmittedWaiverTypeIdForGathering((int)$gathering->id);
        $activity = $this->getLinkedActivityForGathering((int)$gathering->id);
        $this->ensureActivityIsOnlyWaiverRequirement((int)$gathering->id, (int)$activity->id, $waiverTypeId);

        $waiverPolicy = new GatheringWaiverPolicy();
        $authorizationEntity = $this->getTableLocator()->get('Waivers.GatheringWaivers')->newEmptyEntity();
        $authorizationEntity->gathering_id = (int)$gathering->id;
        $authorizationEntity->gathering = $gathering;

        $this->assertFalse(
            $waiverPolicy->canRemoveGatheringActivity(
                $this->getTableLocator()->get('Members')->get(self::ADMIN_MEMBER_ID),
                $authorizationEntity,
                (int)$activity->id,
            ),
        );
    }

    /**
     * Test removing an activity is allowed when another activity still requires submitted waivers.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::removeActivity()
     */
    public function testRemoveActivityAllowedWhenAnotherActivityStillRequiresSubmittedWaiver(): void
    {
        $gathering = $this->getGatheringWithUploadedWaivers();
        $waiverTypeId = $this->getSubmittedWaiverTypeIdForGathering((int)$gathering->id);
        $activityToRemove = $this->getLinkedActivityForGathering((int)$gathering->id);
        $links = $this->getTableLocator()->get('GatheringsGatheringActivities');

        $otherActivity = $this->getActivityNotLinkedToGathering((int)$gathering->id);
        $newLink = $links->newEntity([
            'gathering_id' => $gathering->id,
            'gathering_activity_id' => $otherActivity->id,
            'sort_order' => 999,
        ]);
        $this->assertNotFalse($links->save($newLink));

        $this->ensureActivitiesShareWaiverRequirement(
            (int)$gathering->id,
            (int)$activityToRemove->id,
            (int)$otherActivity->id,
            $waiverTypeId,
        );

        $beforeCount = $links->find()
            ->where([
                'gathering_id' => $gathering->id,
                'gathering_activity_id' => $activityToRemove->id,
            ])
            ->count();
        $this->assertSame(1, $beforeCount);

        $this->post('/gatherings/remove-activity/' . $gathering->id . '/' . $activityToRemove->id);

        $this->assertRedirect(['action' => 'view', $gathering->public_id, '?' => ['tab' => 'activities']]);

        $afterCount = $links->find()
            ->where([
                'gathering_id' => $gathering->id,
                'gathering_activity_id' => $activityToRemove->id,
            ])
            ->count();
        $this->assertSame(0, $afterCount);
    }

    public function testCourtScheduleManagerCanAddScheduledActivity(): void
    {
        $gathering = $this->getScheduleTestGathering();
        $memberId = self::TEST_MEMBER_AGATHA_ID;
        $courtActivity = $this->createCourtActivity($gathering, true);
        $this->grantCourtSchedulePermission($memberId, (int)$gathering->branch_id);
        $this->authenticateAsMember($memberId);

        $this->post('/gatherings/add-scheduled-activity/' . $gathering->public_id, [
            'start_datetime' => $this->localScheduleInput($gathering, 1),
            'has_end_time' => '0',
            'display_title' => 'Delegated Court Session',
            'description' => 'Created by a court schedule manager.',
            'pre_register' => '0',
            'is_other' => '0',
            'gathering_activity_id' => (string)$courtActivity->id,
        ]);

        $this->assertResponseOk();
        $scheduledActivities = $this->getTableLocator()->get('GatheringScheduledActivities');
        $created = $scheduledActivities->find()
            ->where([
                'gathering_id' => $gathering->id,
                'display_title' => 'Delegated Court Session',
                'created_by' => $memberId,
            ])
            ->first();
        $this->assertNotNull($created);
        $this->assertSame((int)$courtActivity->id, (int)$created->gathering_activity_id);
    }

    public function testCourtScheduleManagerCanAttachCourtActivityBeforeBestowalAssignment(): void
    {
        $gathering = $this->getScheduleTestGathering();
        $memberId = self::TEST_MEMBER_AGATHA_ID;
        $courtActivity = $this->createCourtActivity($gathering, false);
        $this->assertFalse($this->getTableLocator()->get('Awards.Bestowals')->exists([
            'gathering_id' => (int)$gathering->id,
        ]));
        $this->grantCourtSchedulePermission($memberId, (int)$gathering->branch_id);
        $this->authenticateAsMember($memberId);

        $this->post('/gatherings/add-activity/' . $gathering->id, [
            'activity_id' => (string)$courtActivity->id,
            'custom_description' => 'Royal Court for this gathering.',
        ]);

        $this->assertRedirect(['action' => 'view', $gathering->public_id, '?' => ['tab' => 'activities']]);
        $link = $this->getTableLocator()->get('GatheringsGatheringActivities')->find()
            ->where([
                'gathering_id' => (int)$gathering->id,
                'gathering_activity_id' => (int)$courtActivity->id,
            ])
            ->first();
        $this->assertNotNull($link);
        $this->assertSame('Royal Court for this gathering.', $link->custom_description);
    }

    public function testCourtScheduleManagerCannotAttachNonCourtActivity(): void
    {
        $gathering = $this->getScheduleTestGathering();
        $memberId = self::TEST_MEMBER_AGATHA_ID;
        $nonCourtActivity = $this->createNonCourtActivity();
        $this->grantCourtSchedulePermission($memberId, (int)$gathering->branch_id);
        $this->authenticateAsMember($memberId);

        $this->post('/gatherings/add-activity/' . $gathering->id, [
            'activity_id' => (string)$nonCourtActivity->id,
        ]);

        $this->assertResponseCode(403);
        $this->assertFalse($this->getTableLocator()->get('GatheringsGatheringActivities')->exists([
            'gathering_id' => (int)$gathering->id,
            'gathering_activity_id' => (int)$nonCourtActivity->id,
        ]));
    }

    public function testCourtScheduleManagerCannotScheduleOtherActivity(): void
    {
        $gathering = $this->getScheduleTestGathering();
        $memberId = self::TEST_MEMBER_AGATHA_ID;
        $this->grantCourtSchedulePermission($memberId, (int)$gathering->branch_id);
        $this->authenticateAsMember($memberId);

        $this->post('/gatherings/add-scheduled-activity/' . $gathering->public_id, [
            'start_datetime' => $this->localScheduleInput($gathering, 1),
            'has_end_time' => '0',
            'display_title' => 'Forged Other Activity',
            'description' => 'Should be rejected.',
            'pre_register' => '0',
            'is_other' => '1',
        ]);

        $this->assertResponseCode(403);
        $this->assertFalse($this->getTableLocator()->get('GatheringScheduledActivities')->exists([
            'gathering_id' => (int)$gathering->id,
            'display_title' => 'Forged Other Activity',
        ]));
    }

    public function testStewardCannotBypassConfiguredActivityRules(): void
    {
        $gathering = $this->getScheduleTestGathering();
        $activity = $this->createCourtActivity($gathering, true);
        $this->grantCourtSchedulePermission(self::TEST_MEMBER_BRYCE_ID, (int)$gathering->branch_id);
        $memberId = self::TEST_MEMBER_AGATHA_ID;
        $staff = $this->getTableLocator()->get('GatheringStaff');
        $staff->saveOrFail($staff->newEntity([
            'gathering_id' => $gathering->id, 'member_id' => $memberId, 'role' => 'Steward',
            'is_steward' => true, 'email' => 'synthetic@example.test',
        ]));
        $this->authenticateAsMember($memberId);
        $this->post('/gatherings/edit-activity-description/' . $gathering->id, [
            'activity_id' => $activity->id, 'custom_description' => 'Unauthorized restricted edit',
        ]);
        $this->assertResponseCode(403);
        $this->post('/gatherings/add-scheduled-activity/' . $gathering->public_id, [
            'gathering_activity_id' => $activity->id, 'is_other' => '0',
            'start_datetime' => $this->localScheduleInput($gathering, 1),
            'display_title' => 'Unauthorized restricted schedule', 'has_end_time' => '0',
        ]);
        $this->assertResponseCode(403);
        $this->assertFalse($this->getTableLocator()->get('GatheringScheduledActivities')->exists([
            'gathering_id' => $gathering->id, 'display_title' => 'Unauthorized restricted schedule',
        ]));
    }

    public function testDelegateCannotSwitchToUnrelatedTypeOrForgeScheduleOwnership(): void
    {
        $gathering = $this->getScheduleTestGathering();
        $activity = $this->createCourtActivity($gathering, true);
        $other = $this->createNonCourtActivity();
        $memberId = self::TEST_MEMBER_AGATHA_ID;
        $scheduled = $this->createScheduledActivity($gathering, self::ADMIN_MEMBER_ID, 'Authorized activity', $activity->id);
        $this->grantCourtSchedulePermission($memberId, (int)$gathering->branch_id);
        $this->authenticateAsMember($memberId);
        $url = '/gatherings/edit-scheduled-activity/' . $gathering->public_id . '/' . $scheduled->id;
        $this->post($url, ['gathering_activity_id' => $other->id, 'is_other' => 'false']);
        $this->assertResponseCode(403);
        $this->post($url, [
            'gathering_activity_id' => $activity->id, 'is_other' => '0',
            'gathering_id' => -1, 'created_by' => $memberId, 'id' => -1,
            'start_datetime' => $this->localScheduleInput($gathering, 2),
            'has_end_time' => '0', 'display_title' => 'Valid delegated edit',
        ]);
        $this->assertResponseOk();
        $persisted = $this->getTableLocator()->get('GatheringScheduledActivities')->get($scheduled->id);
        $this->assertSame((int)$gathering->id, (int)$persisted->gathering_id);
        $this->assertSame(self::ADMIN_MEMBER_ID, (int)$persisted->created_by);
        $this->assertSame('Valid delegated edit', $persisted->display_title);
    }

    public function testCourtScheduleManagerCanEditOwnScheduledActivity(): void
    {
        $gathering = $this->getScheduleTestGathering();
        $memberId = self::TEST_MEMBER_AGATHA_ID;
        $courtActivity = $this->createCourtActivity($gathering, true);
        $scheduledActivity = $this->createScheduledActivity(
            $gathering,
            $memberId,
            'Own Court Session',
            (int)$courtActivity->id,
        );
        $this->grantCourtSchedulePermission($memberId, (int)$gathering->branch_id);
        $this->authenticateAsMember($memberId);

        $this->post(
            '/gatherings/edit-scheduled-activity/' . $gathering->public_id . '/' . $scheduledActivity->id,
            [
                'start_datetime' => $this->localScheduleInput($gathering, 2),
                'has_end_time' => '0',
                'display_title' => 'Updated Own Court Session',
                'description' => 'Updated by original creator.',
                'pre_register' => '0',
                'is_other' => '0',
                'gathering_activity_id' => (string)$courtActivity->id,
            ],
        );

        $this->assertResponseOk();
        $updated = $this->getTableLocator()->get('GatheringScheduledActivities')->get($scheduledActivity->id);
        $this->assertSame('Updated Own Court Session', $updated->display_title);
        $this->assertSame($memberId, (int)$updated->created_by);
    }

    public function testActivityDelegateCanEditAnotherCreatorsSameActivitySchedule(): void
    {
        $gathering = $this->getScheduleTestGathering();
        $memberId = self::TEST_MEMBER_AGATHA_ID;
        $courtActivity = $this->createCourtActivity($gathering, true);
        $scheduledActivity = $this->createScheduledActivity(
            $gathering,
            self::ADMIN_MEMBER_ID,
            'Someone Else Court Session',
            (int)$courtActivity->id,
        );
        $this->grantCourtSchedulePermission($memberId, (int)$gathering->branch_id);
        $this->authenticateAsMember($memberId);

        $this->post(
            '/gatherings/edit-scheduled-activity/' . $gathering->public_id . '/' . $scheduledActivity->id,
            [
                'start_datetime' => $this->localScheduleInput($gathering, 2),
                'has_end_time' => '0',
                'display_title' => 'Unauthorized Edit Attempt',
                'description' => 'Should not save.',
                'pre_register' => '0',
                'is_other' => '0',
                'gathering_activity_id' => (string)$courtActivity->id,
            ],
        );

        $this->assertResponseOk();
        $unchanged = $this->getTableLocator()->get('GatheringScheduledActivities')->get($scheduledActivity->id);
        $this->assertSame('Unauthorized Edit Attempt', $unchanged->display_title);
    }

    public function testActivityDelegateCannotDeleteUnrelatedOtherSchedule(): void
    {
        $gathering = $this->getScheduleTestGathering();
        $memberId = self::TEST_MEMBER_AGATHA_ID;
        $scheduledActivity = $this->createScheduledActivity($gathering, $memberId, 'Delete Protected Court Session');
        $this->grantCourtSchedulePermission($memberId, (int)$gathering->branch_id);
        $this->authenticateAsMember($memberId);

        $this->post('/gatherings/delete-scheduled-activity/' . $gathering->public_id . '/' . $scheduledActivity->id);

        $this->assertResponseCode(403);
        $exists = $this->getTableLocator()->get('GatheringScheduledActivities')
            ->exists(['id' => $scheduledActivity->id]);
        $this->assertTrue($exists);
    }

    #[DataProvider('scheduleDeleteFormats')]
    public function testDeleteScheduledActivityClearsBestowalCourtAssignments(bool $json): void
    {
        $gathering = $this->getScheduleTestGathering();
        $scheduledActivity = $this->createScheduledActivity(
            $gathering,
            self::ADMIN_MEMBER_ID,
            'Court Slot to Delete',
        );
        $award = $this->getTableLocator()->get('Awards.Awards')
            ->find()
            ->select(['id'])
            ->firstOrFail();
        $bestowals = $this->getTableLocator()->get('Awards.Bestowals');
        $bestowal = $bestowals->saveOrFail($bestowals->newEntity([
            'member_id' => self::ADMIN_MEMBER_ID,
            'award_id' => $award->id,
            'gathering_id' => $gathering->id,
            'gathering_scheduled_activity_id' => $scheduledActivity->id,
            'lifecycle_status' => Bestowal::LIFECYCLE_OPEN,
            'source' => Bestowal::SOURCE_AD_HOC,
            'stack_rank' => 10,
        ]));
        $agendas = $this->getTableLocator()->get('Awards.CourtAgendas');
        $agenda = $agendas->saveOrFail($agendas->newEntity([
            'gathering_id' => $gathering->id,
            'name' => 'Delete Court Slot Agenda',
            'is_default' => true,
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
        $segments = $this->getTableLocator()->get('Awards.CourtAgendaSegments');
        $segment = $segments->saveOrFail($segments->newEntity([
            'court_agenda_id' => $agenda->id,
            'gathering_scheduled_activity_id' => $scheduledActivity->id,
            'name' => 'Court Slot to Delete',
            'court_type' => CourtAgendaSegment::TYPE_COURT,
            'sort_order' => 10,
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
        $items = $this->getTableLocator()->get('Awards.CourtAgendaItems');
        $item = $items->saveOrFail($items->newEntity([
            'court_agenda_segment_id' => $segment->id,
            'bestowal_id' => $bestowal->id,
            'item_type' => CourtAgendaItem::TYPE_BESTOWAL,
            'role' => CourtAgendaItem::ROLE_PRESENT,
            'sort_order' => 10,
            'estimated_minutes' => 5,
            'duration_locked' => false,
            'include_reasons' => true,
            'include_specialties' => true,
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
        $actionItems = $this->getTableLocator()->get('ActionItems');
        $addedToAgendaTodo = $actionItems->saveOrFail($actionItems->newEntity([
            'entity_type' => Bestowal::ACTION_ITEM_ENTITY_TYPE,
            'entity_id' => (int)$bestowal->id,
            'title' => 'Added to Agenda',
            'assignee_type' => ActionItem::ASSIGNEE_TYPE_MEMBER,
            'assignee_config' => ['member_id' => self::ADMIN_MEMBER_ID],
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'status' => ActionItem::STATUS_COMPLETED,
            'completed_by' => self::ADMIN_MEMBER_ID,
            'is_gating' => true,
            'sort_order' => 20,
            'source_ref' => BestowalTodoTemplateItem::ITEM_KEY_ADDED_TO_AGENDA,
            'completion_config' => [
                ActionItem::COMPLETION_CONFIG_AUTO_COMPLETE => true,
                'required_fields' => [
                    [
                        'provider' => BestowalTodoTemplateItem::COMPLETION_PROVIDER_BESTOWAL_COURT_SLOT,
                        'field' => BestowalTodoTemplateItem::REQUIRED_FIELD_COURT_SLOT,
                    ],
                ],
            ],
        ]));

        if ($json) {
            $this->configRequest(['headers' => ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']]);
        }
        $this->post('/gatherings/delete-scheduled-activity/' . $gathering->public_id . '/' . $scheduledActivity->id);

        if ($json) {
            $this->assertResponseOk();
            $this->assertContentType('application/json');
            $this->assertTrue(json_decode((string)$this->_response->getBody(), true)['success']);
        } else {
            $this->assertRedirect(['action' => 'view', $gathering->public_id]);
        }
        $updatedBestowal = $bestowals->get((int)$bestowal->id);
        $this->assertNull($updatedBestowal->gathering_scheduled_activity_id);
        $this->assertFalse((bool)$updatedBestowal->roaming_court);
        $this->assertFalse($segments->exists(['id' => (int)$segment->id]));
        $this->assertFalse($items->exists(['id' => (int)$item->id]));
        $this->assertTrue($actionItems->get((int)$addedToAgendaTodo->id)->isOpen());
        $this->assertFalse(
            $this->getTableLocator()->get('GatheringScheduledActivities')->exists(['id' => $scheduledActivity->id]),
        );
    }

    public static function scheduleDeleteFormats(): array
    {
        return [[false], [true]];
    }

    public function testCourtScheduleManagerSeesOnlyDelegatedScheduleControls(): void
    {
        $gathering = $this->getScheduleTestGathering();
        $memberId = self::TEST_MEMBER_AGATHA_ID;
        $courtActivity = $this->createCourtActivity($gathering, true);
        $this->createScheduledActivity(
            $gathering,
            $memberId,
            'Own Delegated Court',
            (int)$courtActivity->id,
        );
        $this->createScheduledActivity(
            $gathering,
            self::ADMIN_MEMBER_ID,
            'Other Court',
            (int)$courtActivity->id,
        );
        $this->grantCourtSchedulePermission($memberId, (int)$gathering->branch_id);
        $this->authenticateAsMember($memberId);

        $this->get('/gatherings/view/' . $gathering->public_id);

        $this->assertResponseOk();
        $this->assertResponseContains('id="nav-schedule-tab"');
        $this->assertResponseContains('Add Activity');
        $this->assertResponseContains('Add Scheduled Activity');
        $this->assertResponseContains((string)$courtActivity->name);
        $this->assertResponseNotContains('This is an &quot;Other&quot; activity');
        $this->assertResponseContains('aria-label="Edit Own Delegated Court"');
        $this->assertResponseContains('aria-label="Edit Other Court"');
        $this->assertResponseContains('aria-label="Delete Own Delegated Court"');
        $this->assertResponseContains('aria-label="Delete Other Court"');
        $this->assertResponseNotContains('href="/gatherings/edit/');
    }

    /**
     * Test authorization - unauthenticated user
     *
     * @return void
     * @uses \App\Controller\GatheringsController::index()
     */
    public function testIndexUnauthenticated(): void
    {
        $this->session(['Auth' => null]);
        $this->get('/gatherings');
        $this->assertRedirect();
    }

    /**
     * Create a future gathering for public-calendar tests.
     */
    private function createCalendarGathering(string $name, bool $published, array $extra = []): object
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $futureDate = new DateTimeImmutable('+10 days', new DateTimeZone('America/Chicago'));
        $gathering = $gatherings->newEntity($extra + [
            'branch_id' => 2,
            'gathering_type_id' => 1,
            'name' => $name,
            'start_date' => $futureDate->setTime(10, 0),
            'end_date' => $futureDate->setTime(18, 0),
            'timezone' => 'America/Chicago',
            'created_by' => self::ADMIN_MEMBER_ID,
        ]);
        $gatherings->saveOrFail($gathering);
        if ($published) {
            // published is guarded against mass assignment; set explicitly
            $gathering->set('published', true);
            $gatherings->saveOrFail($gathering);
        }

        return $gathering;
    }

    /**
     * The public kingdom calendar is unauthenticated and only lists published events.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::publicCalendar()
     */
    public function testTrainingNoticeShowsOnPublicEventMobileAndErrorLayoutsOnlyInTrainingTenants(): void
    {
        $training = new TenantMetadata(
            'id-training',
            'training',
            'Training',
            'active',
            'db',
            'kmp_training',
            'kmp_training_role',
            null,
            ['training' => ['enabled' => true]],
        );
        // Public pages, because a session does not carry into another tenant's context.
        $pages = ['/events', '/events?embed=1', '/offline?page=calendar'];
        foreach ($pages as $page) {
            TenantContext::with($training, fn() => $this->get($page));
            $this->assertResponseOk($page);
            $this->assertResponseContains('kmp-training-banner', $page . ' shows the training notice');

            $this->get($page);
            $this->assertResponseOk($page);
            $this->assertResponseNotContains('kmp-training-banner', $page . ' has no notice outside training');
        }

        // The production error layout, which debug mode replaces with the developer error page.
        $debug = Configure::read('debug');
        Configure::write('debug', false);
        try {
            $missing = '/gatherings/public-landing/no-such-gathering';
            TenantContext::with($training, fn() => $this->get($missing));
            $this->assertResponseCode(404);
            $this->assertResponseContains('kmp-training-banner', 'Error pages show the training notice');

            $this->get($missing);
            $this->assertResponseCode(404);
            $this->assertResponseNotContains('kmp-training-banner');
        } finally {
            Configure::write('debug', $debug);
        }
    }

    public function testPublicCalendarGroupsActivitiesAndPrioritizesRoyalProgressActivitiesAndOrderCircles(): void
    {
        $published = $this->createCalendarGathering('Grouped filter published fixture', true);
        $draft = $this->createCalendarGathering('Grouped filter draft fixture', false);
        $circle = $this->linkActivity($published, 'Group filter Laurel', GatheringActivity::TYPE_ORDER_CIRCLE);
        $this->linkActivity($published, 'Group filter Archery', 'Martial');
        $this->linkActivity($published, 'Group filter Crown reception', 'Royal Progress');
        $this->linkActivity($draft, 'Group filter private activity', 'Youth');
        $this->session(['Auth' => null]);
        $this->get('/events?' . http_build_query([
            'activities' => [$circle->id], 'circles' => '1',
        ]));
        $this->assertResponseOk();
        $dom = new DOMDocument();
        $previousErrors = libxml_use_internal_errors(true);
        $dom->loadHTML((string)$this->_response->getBody());
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
        $xpath = new DOMXPath($dom);
        $groups = $xpath->query('//details[@data-activity-type]');
        $this->assertSame('Royal Progress', $groups->item(0)->getAttribute('data-activity-type'));
        $this->assertSame('Order Circle', $groups->item(1)->getAttribute('data-activity-type'));
        $this->assertTrue($groups->item(0)->hasAttribute('open'));
        $this->assertTrue($groups->item(1)->hasAttribute('open'));
        $this->assertFalse($groups->item(2)->hasAttribute('open'));
        $this->assertSame(1, $xpath->query('//details[@data-activity-type="Royal Progress"]//input[@name="activities[]"]')->length);
        $this->assertSame(1, $xpath->query('//details[@data-activity-type="Order Circle"]//input[@name="circles"][@checked]')->length);
        $this->assertSame(1, $xpath->query('//details[@data-activity-type="Order Circle"]//input[@name="activities[]"][@checked]')->length);
        $this->assertResponseNotContains('name="royal_progress[]"');
        $this->assertResponseContains('Any Royal Progress');
        $this->assertResponseNotContains('Group filter private activity');
        $this->assertSame('(2)', trim($xpath->query('//*[@data-public-calendar-target="activityCount"]')->item(0)->textContent));
        $selectedNames = $xpath->query('//*[@data-public-calendar-target="selectedLabels"]/li');
        $this->assertSame(
            ['Any order circle', 'Group filter Laurel'],
            array_map(static fn($item) => $item->textContent, iterator_to_array($selectedNames)),
        );
        $this->assertSame(0, $xpath->query('//*[@data-public-calendar-target="selectedSummary"][@hidden]')->length);
    }

    public function testAnyRoyalProgressMatchesEveryConfiguredRoyalActivityWithoutRsvps(): void
    {
        $events = [];
        $activityNames = ['Crown Presence regression', 'Heir Presence regression', 'Coronet Presence regression'];
        foreach ($activityNames as $index => $name) {
            $events[] = $this->createCalendarGathering('Royal type filter event ' . $index, true);
            $this->linkActivity($events[$index], $name, GatheringActivity::TYPE_ROYAL_PROGRESS);
        }
        $multiple = $this->createCalendarGathering('Several royal activities fixture', true);
        foreach ($activityNames as $name) {
            $this->linkActivity($multiple, $name, GatheringActivity::TYPE_ROYAL_PROGRESS);
        }
        $ordinary = $this->createCalendarGathering('Crown named event without Royal Progress fixture', true);
        $this->linkActivity($ordinary, 'Crown named court activity fixture', 'Court');
        $draft = $this->createCalendarGathering('Unpublished royal activity fixture', false);
        $this->linkActivity($draft, $activityNames[1], GatheringActivity::TYPE_ROYAL_PROGRESS);
        $this->session(['Auth' => null]);
        $this->get('/events?royals=1');
        $this->assertResponseOk();
        foreach ($events as $event) {
            $this->assertResponseContains($event->name);
        }
        $this->assertResponseContains($multiple->name);
        $this->assertResponseNotContains($ordinary->name);
        $this->assertResponseNotContains($draft->name);
        $ids = [];
        foreach ($this->viewVariable('calendarMonths') as $month) {
            foreach ($month['rows'] as $row) {
                if (!$row['empty']) {
                    $ids[] = $row['event']['gathering']->id;
                }
            }
        }
        $this->assertSame(1, count(array_filter($ids, static fn($id) => $id === $multiple->id)));
        $this->assertTrue($this->viewVariable('royalsOnly'));
        $this->assertTrue($this->viewVariable('hasFilters'));
        $this->assertSame(['Any Royal Progress'], $this->viewVariable('selectedActivityLabels'));
        $this->assertResponseContains('name="royals"');
        $this->assertResponseContains('>This month onward</a>');
        $this->assertResponseContains('<h1 class="visually-hidden">Kingdom Calendar</h1>');
        $this->assertResponseNotContains('Event archive');
        $this->assertResponseNotContains('Published event history');
        $this->assertResponseNotContains('name="royal_progress[]"');
        $this->get('/events');
        $this->assertResponseOk();
        $this->assertResponseContains($ordinary->name);
        $this->assertResponseNotContains('<h1>Upcoming Events</h1>');
        $this->assertFalse($this->viewVariable('royalsOnly'));
    }

    public function testAnyRoyalProgressCombinesWithCircleAndIndividualActivityFilters(): void
    {
        $matching = $this->createCalendarGathering('Royal circle matching fixture', true);
        $royalOnly = $this->createCalendarGathering('Royal activity without circle fixture', true);
        $circleOnly = $this->createCalendarGathering('Circle without royal activity fixture', true);
        $this->linkActivity($matching, 'Royal circle presence fixture', GatheringActivity::TYPE_ROYAL_PROGRESS);
        $this->linkActivity($royalOnly, 'Royal circle presence fixture', GatheringActivity::TYPE_ROYAL_PROGRESS);
        $circle = $this->linkActivity($matching, 'Royal circle Laurel fixture', GatheringActivity::TYPE_ORDER_CIRCLE);
        $this->linkActivity($circleOnly, $circle->name, GatheringActivity::TYPE_ORDER_CIRCLE);
        $this->session(['Auth' => null]);
        $this->get('/events?' . http_build_query([
            'royals' => '1', 'circles' => '1', 'activities' => [$circle->id],
        ]));
        $this->assertResponseOk();
        $this->assertResponseContains($matching->name);
        $this->assertResponseNotContains($royalOnly->name);
        $this->assertResponseNotContains($circleOnly->name);
        $this->assertSame(['Any Royal Progress', 'Any order circle', $circle->name], $this->viewVariable('selectedActivityLabels'));
    }

    public function testPublicCalendarFilterShowsConfiguredArtworkBesideNativeSelectionControls(): void
    {
        $gathering = $this->createCalendarGathering('Activity filter artwork fixture', true);
        $table = $this->getTableLocator()->get('GatheringActivities');
        $circle = $this->linkActivity($gathering, 'Filter artwork Laurel', 'Order Circle');
        $circle->icon_name = 'laurel-wreath';
        $circle->foreground_color = '#14532D';
        $circle->background_color = '#E8F5E9';
        $table->saveOrFail($circle);
        $upload = $this->linkActivity($gathering, 'Filter uploaded artwork');
        $upload->icon_source = 'upload';
        $artworkHash = str_repeat('b', 64);
        $upload->icon_asset_key = 'images/' . str_repeat('a', 32) . '/' . $artworkHash . '.png';
        $table->saveOrFail($upload);
        $this->session(['Auth' => null]);
        $this->get('/events?' . http_build_query(['activities' => [$circle->id]]));
        $this->assertResponseOk();
        $dom = new DOMDocument();
        $previousErrors = libxml_use_internal_errors(true);
        $dom->loadHTML((string)$this->_response->getBody());
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
        $xpath = new DOMXPath($dom);
        $choice = '//label[@class="kc-activity-choice"][input[@name="activities[]"][@value="' . $circle->id . '"]]';
        $this->assertSame(1, $xpath->query($choice . '/input[@class="btn-check"][@checked]')->length);
        $this->assertSame(1, $xpath->query($choice . '//span[@class="kc-choice-icon"][@aria-hidden="true"]//kmp-icon[@name="laurel-wreath"]')->length);
        $this->assertSame(1, $xpath->query($choice . '//*[@data-activity-badge][contains(@style,"#14532D")][contains(@style,"#E8F5E9")]')->length);
        $this->assertSame('Filter artwork Laurel', $xpath->query($choice . '//span[@class="kc-choice-name"]')->item(0)->textContent);
        $this->assertSame(1, $xpath->query($choice . '//kmp-icon[@class="kc-choice-selected"][@aria-hidden="true"]')->length);
        $uploadedChoice = '//label[@class="kc-activity-choice"][input[@name="activities[]"][@value="' . $upload->id . '"]]';
        $this->assertSame(1, $xpath->query($uploadedChoice . '//span[@class="gathering-activity-mask"][contains(@style,"' . $artworkHash . '.png")]')->length);
    }

    public function testPublicCalendarActivityOverflowUsesConfiguredPriorityAndBoundedPicker(): void
    {
        $gathering = $this->createCalendarGathering('Ordered public activity fixture', true, [
            'public_page_enabled' => true, 'location' => '123 Public Road, Testville, TX',
        ]);
        $table = $this->getTableLocator()->get('GatheringActivities');
        $ids = [];
        foreach (['Zulu', 'Alpha', 'Beta', 'Delta', 'Echo', 'First'] as $name) {
            $type = match ($name) {
                'Zulu' => GatheringActivity::TYPE_ROYAL_PROGRESS,
                'Echo' => GatheringActivity::TYPE_ORDER_CIRCLE,
                default => GatheringActivity::TYPE_GENERAL,
            };
            $activity = $this->linkActivity($gathering, 'Priority ' . $name, $type);
            $activity->set('display_order', in_array($name, ['Zulu', 'Echo'], true) ? 999 : ($name === 'First' ? 0 : 1));
            $table->saveOrFail($activity);
            $ids[$name] = $activity->id;
        }
        $this->session(['Auth' => null]);
        $this->get('/events?sort=name&direction=asc');
        $this->assertResponseOk();
        $dom = new DOMDocument();
        $previousErrors = libxml_use_internal_errors(true);
        $dom->loadHTML((string)$this->_response->getBody());
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
        $xpath = new DOMXPath($dom);
        $row = $xpath->query('//tr[@data-action="click->public-calendar#toggleRow"][.//a[contains(@href,"'
            . $gathering->public_id . '")]]')->item(0);
        $this->assertNotNull($row);
        $badges = $xpath->query('.//*[@data-activity-badge]', $row);
        $actual = [];
        foreach ($badges as $badge) {
            $actual[] = (int)$badge->getAttribute('data-activity-badge');
        }
        $this->assertSame([$ids['Zulu'], $ids['Echo'], $ids['First'], $ids['Alpha']], $actual);
        $this->assertSame(1, $xpath->query('.//button[contains(@class,"kc-overflow")]', $row)->length);
        $this->assertStringContainsString('123 Public Road', $row->textContent);
        $panelId = $xpath->query('.//details/summary', $row)->item(0)->getAttribute('aria-controls');
        $this->assertGreaterThanOrEqual(6, $xpath->query('//tr[@id="' . $panelId . '"]//*[@data-activity-badge]')->length);
        $detailBadges = $xpath->query('//tr[@id="' . $panelId . '"]//*[@data-activity-badge]');
        $detailIds = array_map(static fn($badge) => (int)$badge->getAttribute('data-activity-badge'), iterator_to_array($detailBadges));
        $this->assertSame(
            [$ids['Zulu'], $ids['Echo'], $ids['First'], $ids['Alpha'], $ids['Beta'], $ids['Delta']],
            array_slice($detailIds, 0, count($ids)),
        );
        foreach ($ids as $id) {
            $this->assertSame(1, $xpath->query('//tr[@id="' . $panelId . '"]//*[@data-activity-badge="' . $id . '"]')->length);
        }
        $this->assertResponseContains('data-public-calendar-target="activitySearch"');
        $this->assertResponseContains('class="kc-empty-weekend"');
    }

    public function testPublicCalendarListsOnlyPublishedEvents(): void
    {
        $published = $this->createCalendarGathering('Published Kingdom Event Alpha', true);
        $unpublished = $this->createCalendarGathering('Unpublished Draft Event Beta', false);

        $this->session(['Auth' => null]);
        $this->get('/events');

        $this->assertResponseOk();
        $this->assertResponseContains('Kingdom Calendar');
        $this->assertResponseContains($published->name);
        $this->assertResponseNotContains($unpublished->name);
    }

    /** @return array<string, array{string, list<string>}> */
    public static function publicArchiveCases(): array
    {
        return [
            'default keeps entire current month' => ['', ['Current completed', 'Current ongoing', 'Future']],
            'explicit past month' => ['?month=5&year=2025', ['Old May', 'Cross month']],
            'legacy month link' => ['?month=2025-05', ['Old May', 'Cross month']],
            'year only' => ['?year=2025', ['Old May', 'Old June', 'Cross month']],
            'month across years' => ['?month=5', ['Old May', 'Cross month', 'Recent May', 'Distant future']],
            'blank dates' => ['?month=&year=', ['Old May', 'Old June', 'Cross month', 'Recent May',
                'Current completed', 'Current ongoing', 'Future', 'Distant future']],
            'explicit archive' => ['?view=archive', ['Old May', 'Old June', 'Cross month', 'Recent May',
                'Current completed', 'Current ongoing', 'Future', 'Distant future']],
        ];
    }

    #[DataProvider('publicArchiveCases')]
    public function testPublicCalendarDateSelection(string $query, array $expected): void
    {
        DateTime::setTestNow(new DateTime('2027-06-20 12:00:00', 'America/Chicago'));
        try {
            $dates = [
                'Old May' => ['2025-05-12 18:00:00', '2025-05-12 20:00:00'],
                'Old June' => ['2025-06-12 18:00:00', '2025-06-12 20:00:00'],
                'Cross month' => ['2025-04-30 18:00:00', '2025-05-01 20:00:00'],
                'Recent May' => ['2027-05-12 18:00:00', '2027-05-12 20:00:00'],
                'Current completed' => ['2027-06-01 18:00:00', '2027-06-01 20:00:00'],
                'Current ongoing' => ['2027-06-19 18:00:00', '2027-06-21 20:00:00'],
                'Future' => ['2027-07-12 18:00:00', '2027-07-12 20:00:00'],
                'Distant future' => ['2031-05-12 18:00:00', '2031-05-12 20:00:00'],
            ];
            foreach ($dates as $name => [$start, $end]) {
                $this->createCalendarGathering('Archive fixture ' . $name, true, [
                    'start_date' => new DateTime($start, 'UTC'), 'end_date' => new DateTime($end, 'UTC'),
                ]);
            }
            $this->createCalendarGathering('Archive unpublished fixture', false, [
                'start_date' => new DateTime('2025-05-12'), 'end_date' => new DateTime('2025-05-13'),
            ]);
            $this->session(['Auth' => null]);
            $this->get('/events' . $query);
            $this->assertResponseOk();
            foreach (array_keys($dates) as $name) {
                if (in_array($name, $expected, true)) {
                    $this->assertResponseContains('Archive fixture ' . $name);
                } else {
                    $this->assertResponseNotContains('Archive fixture ' . $name);
                }
            }
            $this->assertResponseNotContains('Archive unpublished fixture');
            $this->assertResponseContains('id="calendar-year"');
            $this->assertResponseContains('id="calendar-month"');
        } finally {
            DateTime::setTestNow(null);
        }
    }

    public function testPublicCalendarUndatedFiltersFindHistoricalRoyalAndCircleEvents(): void
    {
        $event = $this->createCalendarGathering('Historical royal circle fixture', true, [
            'start_date' => new DateTime('2020-05-12 18:00:00', 'UTC'),
            'end_date' => new DateTime('2020-05-12 20:00:00', 'UTC'),
            'branch_id' => self::TEST_BRANCH_LOCAL_ID,
        ]);
        $royal = $this->linkActivity($event, 'Historical Crown fixture', GatheringActivity::TYPE_ROYAL_PROGRESS);
        $this->linkActivity($event, 'Historical circle fixture', GatheringActivity::TYPE_ORDER_CIRCLE);
        $this->session(['Auth' => null]);
        $this->get('/events?' . http_build_query([
            'month' => '', 'year' => '', 'branch' => self::TEST_BRANCH_LOCAL_ID,
            'royals' => '1', 'circles' => '1', 'activities' => [$royal->id],
        ]));
        $this->assertResponseOk();
        $this->assertResponseContains($event->name);
        $this->assertResponseContains($royal->name);
        $this->assertResponseContains('May 2020 (AS-LV)');
        $this->assertResponseNotContains('12 May A.S.');
    }

    public function testPublicCalendarRsvpUsesOneModalPerEventAndLoginReturnsToExpandedCalendar(): void
    {
        $event = $this->createCalendarGathering('Calendar RSVP & return fixture', true, [
            'public_page_enabled' => true,
            'end_date' => new DateTime('+30 days'),
        ]);
        $this->createCalendarGathering('Second RSVP modal fixture', true);
        $this->get('/events');
        $this->assertResponseOk();
        $dom = new DOMDocument();
        $previousErrors = libxml_use_internal_errors(true);
        $dom->loadHTML((string)$this->_response->getBody());
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
        $xpath = new DOMXPath($dom);
        $ids = [];
        foreach ($xpath->query('//div[contains(@class, "modal")]//input[@id] | //div[contains(@class, "modal")]//textarea[@id]') as $input) {
            $this->assertArrayNotHasKey($input->getAttribute('id'), $ids);
            $ids[$input->getAttribute('id')] = true;
        }
        $this->assertResponseContains('data-bs-target="#calendar-rsvp-' . $event->id . '"');
        $this->assertSame(1, substr_count((string)$this->_response->getBody(), 'id="calendar-rsvp-' . $event->id . '"'));
        $this->assertResponseContains('action="/gathering-attendances/add"');

        $this->session(['Auth' => null]);
        $query = ['view' => 'archive', 'month' => '', 'year' => '', 'q' => $event->name];
        $this->get('/events?' . http_build_query($query));
        $this->assertResponseOk();
        $this->assertResponseContains('Log in to RSVP');
        $checkedRows = 0;
        foreach ($this->viewVariable('calendarMonths') as $month) {
            foreach ($month['rows'] as $row) {
                if (!$row['empty'] && $row['event']['gathering']->id === $event->id) {
                    $returnUrl = '/events?' . http_build_query($query) . '#event-details-' . $row['key'];
                    $this->assertResponseContains(rawurlencode($returnUrl));
                    $checkedRows++;
                }
            }
        }
        $this->assertGreaterThan(0, $checkedRows);
        $this->assertResponseNotContains('id="calendar-rsvp-' . $event->id . '"');
    }

    public function testPublicCalendarRsvpSaveAndCancelledEditing(): void
    {
        $event = $this->createCalendarGathering('Editable calendar RSVP fixture', true);
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->configRequest(['headers' => ['Referer' => '/events']]);
        $this->post('/gathering-attendances/add', [
            'gathering_id' => $event->id, 'member_id' => self::TEST_MEMBER_AGATHA_ID,
            'share_with_kingdom' => '0', 'share_with_hosting_group' => '1', 'share_with_crown' => '0',
        ]);
        $this->assertRedirect();
        $attendance = $this->getTableLocator()->get('GatheringAttendances')->find()
            ->where(['gathering_id' => $event->id, 'member_id' => self::TEST_MEMBER_AGATHA_ID])->firstOrFail();
        $event->set('cancelled_at', new DateTime());
        $this->getTableLocator()->get('Gatherings')->saveOrFail($event);
        $this->get('/events');
        $this->assertResponseOk();
        $this->assertResponseContains('aria-label="Update RSVP for Editable calendar RSVP fixture"');
        $this->assertResponseContains('action="/gathering-attendances/edit/' . $attendance->id . '"');

        $this->session(['Auth' => null]);
        $this->get('/events?q=' . rawurlencode($event->name));
        $this->assertResponseOk();
        $this->assertResponseNotContains('Log in to RSVP');
        $this->assertResponseNotContains('id="calendar-rsvp-' . $event->id . '"');
    }

    #[DataProvider('hostingGroupWebsiteCases')]
    public function testPublicLandingLinksHostingGroupName(array $links, ?string $website): void
    {
        $branches = $this->getTableLocator()->get('Branches');
        $branch = $branches->get(self::TEST_BRANCH_STARGATE_ID);
        $branch->name = 'Hosts & Friends';
        $branch->links = $links;
        $branches->saveOrFail($branch);
        $event = $this->createCalendarGathering('Hosting group website fixture', true, [
            'branch_id' => $branch->id,
            'public_page_enabled' => true,
            'website_url' => 'https://example.org/event',
        ]);
        $this->session(['Auth' => null]);

        $this->get('/gatherings/public-landing/' . $event->public_id);

        $this->assertResponseOk();
        $document = new DOMDocument();
        $previousErrors = libxml_use_internal_errors(true);
        try {
            $this->assertTrue($document->loadHTML((string)$this->_response->getBody()));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }
        $xpath = new DOMXPath($document);
        $selectors = [
            '//span[kmp-icon[@name="building"]]',
            '//footer[contains(@class, "gathering-public-footer")]//p[1]',
        ];
        foreach ($selectors as $selector) {
            $container = $xpath->query($selector)->item(0);
            $this->assertNotNull($container);
            $this->assertStringContainsString($branch->name, $container->textContent);
            $anchors = $xpath->query('./a', $container);
            $this->assertSame($website === null ? 0 : 1, $anchors->length);
            if ($website !== null) {
                $this->assertSame($website, $anchors->item(0)->getAttribute('href'));
                $this->assertSame($branch->name, $anchors->item(0)->textContent);
            }
        }
    }

    public static function hostingGroupWebsiteCases(): array
    {
        return [
            'main website, not social or event website' => [[
                ['type' => 'facebook', 'url' => 'https://facebook.example.org/hosts'],
                ['type' => 'link', 'url' => 'https://hosts.example.org/?a=1&b=2'],
            ], 'https://hosts.example.org/?a=1&b=2'],
            'no links' => [[], null],
            'social links only' => [[['type' => 'facebook', 'url' => 'https://facebook.example.org/hosts']], null],
            'unsafe website' => [[['type' => 'link', 'url' => 'javascript:alert(1)']], null],
        ];
    }

    public function testPublicLandingRsvpPrecedesDetailsAndUsesEventLocalSocietyDates(): void
    {
        $event = $this->createCalendarGathering('Early RSVP fixture', true, [
            'public_page_enabled' => true,
            'start_date' => new DateTime('2030-05-01 00:00:00', 'UTC'),
            'end_date' => new DateTime('2030-05-02 00:00:00', 'UTC'),
        ]);
        $this->get('/gatherings/public-landing/' . $event->public_id);
        $this->assertResponseOk();
        $body = (string)$this->_response->getBody();
        $this->assertLessThan(strpos($body, '<!-- Event Information Cards -->'), strpos($body, 'id="rsvp"'));
        $this->assertResponseContains('data-bs-target="#attendGatheringModal"');
        $this->assertResponseContains('Apr 30, 2030 (AS-LXIV)');
        $this->assertResponseContains('May 01, 2030 (AS-LXV)');
        $this->assertSame(2, substr_count($body, '(AS-'));

        $this->get('/gatherings/view/' . $event->public_id);
        $this->assertResponseOk();
        $this->assertResponseContains('Apr 30, 2030 (AS-LXIV)');
        $this->assertResponseContains('May 1, 2030 (AS-LXV)');
        $this->assertSame(2, substr_count((string)$this->_response->getBody(), '(AS-'));
    }

    public function testPublicLandingUsesOneTimezoneForDatesTimesAndSocietyYear(): void
    {
        $members = $this->getTableLocator()->get('Members');
        $members->updateAll(['timezone' => 'Pacific/Kiritimati'], ['id' => self::ADMIN_MEMBER_ID]);
        $this->authenticateAsSuperUser();
        $event = $this->createCalendarGathering('Member timezone Society fixture', true, [
            'public_page_enabled' => true,
            'timezone' => null,
            'start_date' => new DateTime('2030-04-30 09:30:00', 'UTC'),
            'end_date' => new DateTime('2030-04-30 10:30:00', 'UTC'),
        ]);
        $this->get('/gatherings/public-landing/' . $event->public_id);
        $this->assertResponseOk();
        // One UTC day spans local April 30/May 1; both dates and both AS years are required.
        $this->assertResponseContains('Apr 30, 2030 (AS-LXIV)');
        $this->assertResponseContains('May 01, 2030 (AS-LXV)');
        $this->assertResponseContains('11:30 PM');
        $this->assertResponseContains('12:30 AM');
    }

    public function testArchivePaginationPreservesBlankDatesAndFiltersAcrossBatches(): void
    {
        $prefix = 'Archive paging fixture';
        // Nonmatching local months force the bounded scan across more than one batch.
        for ($i = 0; $i < 101; $i++) {
            $this->createCalendarGathering($prefix . ' April ' . $i, true, [
                'start_date' => new DateTime('2027-05-01 00:00:00', 'UTC'),
                'end_date' => new DateTime('2027-05-01 02:00:00', 'UTC'),
            ]);
        }
        $expected = [];
        for ($i = 0; $i < 51; $i++) {
            $expected[] = $this->createCalendarGathering($prefix . ' May ' . $i, true, [
                'start_date' => new DateTime('2027-05-02 18:00:00', 'UTC'),
                'end_date' => new DateTime('2027-05-02 20:00:00', 'UTC'),
            ])->id;
        }
        $this->createCalendarGathering($prefix . ' unpublished', false, [
            'start_date' => new DateTime('2027-05-02 18:00:00', 'UTC'),
            'end_date' => new DateTime('2027-05-02 20:00:00', 'UTC'),
        ]);
        $this->session(['Auth' => null]);
        $query = ['view' => 'archive', 'q' => $prefix, 'month' => '5', 'year' => ''];
        $seen = [];
        foreach ([1, 2] as $page) {
            $this->get('/events?' . http_build_query($query + ['page' => $page]));
            $this->assertResponseOk();
            $ids = [];
            foreach ($this->viewVariable('calendarMonths') as $month) {
                foreach ($month['rows'] as $row) {
                    $this->assertFalse($row['empty']);
                    $ids[] = $row['event']['gathering']->id;
                }
            }
            $this->assertCount($page === 1 ? 50 : 1, $ids);
            $this->assertSame($page === 1, $this->viewVariable('archiveHasNext'));
            $this->assertResponseNotContains($prefix . ' April');
            $this->assertResponseNotContains($prefix . ' unpublished');
            $this->assertResponseContains('month=5&amp;year=&amp;page=' . ($page === 1 ? 2 : 1));
            array_push($seen, ...$ids);
        }
        $this->assertSame($expected, $seen);
        // Blank dates are still unrestricted, but returned in bounded pages.
        $this->get('/events?' . http_build_query(['view' => 'archive', 'q' => $prefix, 'month' => '', 'year' => '']));
        $this->assertResponseOk();
        $this->assertSame(50, $this->viewVariable('eventCount'));
        $this->assertTrue($this->viewVariable('archiveHasNext'));
    }

    public function testEventPagesShowSocietyYearOnlyOnceWithinTheSameSocietyYear(): void
    {
        foreach (['2030-11-22 20:00:00', '2030-11-24 20:00:00'] as $end) {
            $event = $this->createCalendarGathering('Compact Society year fixture', true, [
                'public_page_enabled' => true,
                'start_date' => new DateTime('2030-11-22 18:00:00', 'UTC'),
                'end_date' => new DateTime($end, 'UTC'),
            ]);
            foreach (['public-landing', 'view'] as $action) {
                $this->get('/gatherings/' . $action . '/' . $event->public_id);
                $this->assertResponseOk();
                $this->assertResponseContains('Nov 22, 2030 (AS-LXV)');
                $this->assertSame(1, substr_count((string)$this->_response->getBody(), '(AS-'));
            }
        }
    }

    public function testMobileCalendarAndRsvpFormUseActivitiesWithoutRoyalAttendanceMetadata(): void
    {
        $gathering = $this->createCalendarGathering('Activity-based Royal Progress fixture', true);
        $activity = $this->linkActivity($gathering, 'Crown visit activity fixture', 'Royal Progress');
        $this->get('/gatherings/mobile-calendar-data?' . http_build_query([
            'year' => $gathering->start_date->format('Y'), 'month' => $gathering->start_date->format('m'),
        ]));
        $this->assertResponseOk();
        $body = json_decode((string)$this->_response->getBody(), true);
        $event = array_column($body['data']['events'], null, 'id')[$gathering->id];
        $this->assertContains($activity->name, array_column($event['activities'], 'name'));
        $this->assertArrayNotHasKey('royal_progress', $event);
        $this->assertFalse($event['user_attending']);
        $this->get('/gatherings/attendance-modal/' . $gathering->id);
        $this->assertResponseOk();
        $this->assertResponseContains('share_with_kingdom');
        $this->assertResponseNotContains('royal_progress_enabled');
        $this->assertResponseNotContains('progress_officer_id');
        $this->assertResponseNotContains('Attend as Royal Progress');
    }

    /**
     * Link an activity to a gathering through the join table.
     */
    private function linkActivity(object $gathering, string $activityName, string $activityType = GatheringActivity::TYPE_GENERAL): object
    {
        $activities = $this->getTableLocator()->get('GatheringActivities');
        $activity = $activities->find()->where(['name' => $activityName])->first();
        if (!$activity) {
            $activity = $activities->saveOrFail($activities->newEntity([
                'name' => $activityName,
                'activity_type' => $activityType,
            ]));
        }

        $links = $this->getTableLocator()->get('GatheringsGatheringActivities');
        $links->saveOrFail($links->newEntity([
            'gathering_id' => $gathering->id,
            'gathering_activity_id' => $activity->id,
            'sort_order' => 1,
        ]));

        return $activity;
    }

    /**
     * The public calendar can be filtered by activity - circles are just
     * activities, so this covers the circles facet too.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::publicCalendar()
     */
    public function testPublicCalendarFiltersByActivity(): void
    {
        $withCircle = $this->createCalendarGathering('Circle Event Theta', true);
        $without = $this->createCalendarGathering('No Circle Event Iota', true);
        $circleActivity = $this->linkActivity($withCircle, 'Pelican Circle');

        $this->session(['Auth' => null]);
        $this->get('/events?activities[]=' . $circleActivity->id);

        $this->assertResponseOk();
        $this->assertResponseContains($withCircle->name);
        $this->assertResponseNotContains($without->name);
        // The filter bar lists the activity as an option
        $this->assertResponseContains('Pelican Circle');
    }

    /** @return array<string, array{string, bool}> */
    public static function publicBusinessVisibilityCases(): array
    {
        $cases = [];
        foreach (['planned', 'mixed schedule', 'business schedule', 'business only'] as $mode) {
            foreach ([false, true] as $signedIn) {
                $cases[$mode . ($signedIn ? ' signed in' : ' anonymous')] = [$mode, $signedIn];
            }
        }

        return $cases;
    }

    #[DataProvider('publicBusinessVisibilityCases')]
    public function testPublicLandingHidesBusinessActivitiesAndSessions(string $mode, bool $signedIn): void
    {
        $gathering = $this->createCalendarGathering('Public visibility fixture', true, ['public_page_enabled' => true]);
        $links = $this->getTableLocator()->get('GatheringsGatheringActivities');
        $links->deleteAll(['gathering_id' => $gathering->id]);
        $gate = $this->linkActivity($gathering, 'Administrative gate visibility fixture', 'Business');
        if ($mode !== 'business only') {
            $arts = $this->linkActivity($gathering, 'Public painting visibility fixture', 'Arts & Sciences');
        }
        if ($mode !== 'planned') {
            $businessSession = $this->createScheduledActivity($gathering, self::ADMIN_MEMBER_ID, 'Gate staffing visibility fixture', $gate->id);
        }
        if ($mode === 'mixed schedule') {
            $this->createScheduledActivity($gathering, self::ADMIN_MEMBER_ID, 'Public painting session fixture', $arts->id);
            $this->createScheduledActivity($gathering, self::ADMIN_MEMBER_ID, 'Public welcome session fixture');
        }
        if (!$signedIn) {
            $this->session(['Auth' => null]);
        }
        $this->get('/gatherings/public-landing/' . $gathering->public_id);
        $this->assertResponseOk();
        $this->assertResponseNotContains($gate->name);
        $this->assertResponseNotContains('Gate staffing visibility fixture');
        $this->assertResponseNotContains('data-activity-badge="' . $gate->id . '"');
        if ($mode === 'mixed schedule') {
            $this->assertResponseContains('Public painting session fixture');
            $this->assertResponseContains('Public welcome session fixture');
            $this->assertResponseContains('schedule-day-medieval');
        } else {
            $this->assertResponseNotContains('schedule-day-medieval');
            if ($mode === 'business only') {
                $this->assertResponseNotContains('activities-compact');
            } else {
                $this->assertResponseContains('Public painting visibility fixture');
                $this->assertResponseContains('activities-compact');
            }
        }
        $this->assertTrue($links->exists(['gathering_id' => $gathering->id, 'gathering_activity_id' => $gate->id]));
        if (isset($businessSession)) {
            $this->assertTrue($this->getTableLocator()->get('GatheringScheduledActivities')->exists(['id' => $businessSession->id]));
        }

        $this->authenticateAsSuperUser();
        $this->get('/gatherings/view/' . $gathering->public_id);
        $this->assertResponseOk();
        $this->assertResponseContains($gate->name);
        if (isset($businessSession)) {
            $this->assertResponseContains('Gate staffing visibility fixture');
        }
    }

    public function testPublicCalendarShowsActivityIconsOnceAndOmitsAdministrativeActivities(): void
    {
        $gathering = $this->createCalendarGathering('Public activity presentation fixture', true, ['public_page_enabled' => true]);
        $gate = $this->linkActivity($gathering, 'Administrative gate fixture', 'Business');
        $gate->display_order = 0;
        $this->getTableLocator()->get('GatheringActivities')->saveOrFail($gate);
        $publicActivities = [['Laurel circle fixture', 'Order Circle'], ['Royal visit fixture', 'Royal Progress'],
            ['Arts class fixture', 'Arts & Sciences'], ['Sparring fixture', 'Martial']];
        foreach ($publicActivities as [$name, $type]) {
            $this->linkActivity($gathering, $name, $type);
        }
        $this->session(['Auth' => null]);
        $this->get('/events?q=' . urlencode($gathering->name));
        $this->assertResponseOk();
        $dom = new DOMDocument();
        $previousErrors = libxml_use_internal_errors(true);
        $dom->loadHTML((string)$this->_response->getBody());
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
        $xpath = new DOMXPath($dom);
        $row = $xpath->query('//tr[@data-action="click->public-calendar#toggleRow"][.//a[contains(@href,"'
            . $gathering->public_id . '")]]')->item(0);
        $this->assertNotNull($row);
        $this->assertSame(4, $xpath->query('.//*[@data-activity-badge]', $row)->length);
        $this->assertSame(0, $xpath->query('.//*[contains(@class,"kc-progress-icon") or contains(@class,"kc-circle-icon")]', $row)->length);
        $this->assertSame(0, $xpath->query('//details[@data-activity-type="Business"]')->length);
        $this->assertResponseNotContains('Administrative gate fixture');
        $this->assertSame(0, $xpath->query(
            '//*[contains(concat(" ", normalize-space(@class), " "), " kc-activity-chip-circle ")]',
        )->length);
        $this->assertResponseNotContains('data-royal-progress-badge');
        $this->assertTrue($this->getTableLocator()->get('GatheringsGatheringActivities')->exists([
            'gathering_id' => $gathering->id, 'gathering_activity_id' => $gate->id,
        ]));
    }

    /**
     * Activities are folded behind a <details> expander so the mobile list
     * stays scannable, while the essentials (title, date, location) stay
     * inline.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::publicCalendar()
     */
    public function testPublicCalendarCollapsesActivitiesBehindDetails(): void
    {
        $gathering = $this->createCalendarGathering('Details Fold Event Sigma', true);
        $this->linkActivity($gathering, 'Grand Feast');

        $this->session(['Auth' => null]);
        $this->get('/events');

        $this->assertResponseOk();
        // The expander wraps the activities; essentials remain outside it
        $this->assertResponseContains('<details class="kc-more"');
        $this->assertResponseContains('class="kc-detail-row"');
        $this->assertResponseContains('data-action="click->public-calendar#toggleRow"');
        $this->assertResponseContains('Grand Feast');
        $this->assertResponseContains('Details Fold Event Sigma');
    }

    public function testPublicCalendarEventLinkPrecedence(): void
    {
        $both = $this->createCalendarGathering('Both websites', true, [
            'public_page_enabled' => true,
            'website_url' => 'https://example.org/event-site',
        ]);
        $hosted = $this->createCalendarGathering('Hosted website', true, ['public_page_enabled' => true]);
        $this->createCalendarGathering('External only', true, [
            'public_page_enabled' => false,
            'website_url' => 'https://example.org/only-external',
        ]);
        $noSite = $this->createCalendarGathering('No website', true, ['public_page_enabled' => false]);

        $this->session(['Auth' => null]);
        $this->get('/events');
        $this->assertResponseOk();
        $this->assertResponseContains('href="https://example.org/event-site">Both websites');
        $this->assertResponseContains('href="/gatherings/public-landing/' . $hosted->public_id . '">Hosted website');
        $this->assertResponseContains('href="https://example.org/only-external">External only');
        $this->assertResponseContains('<span class="kc-event-name">No website</span>');

        $this->get('/gatherings/feed?filter[gathering_type_id][]=' . $both->gathering_type_id);
        $this->assertResponseOk();
        $this->assertResponseContains('URL:https://example.org/event-site');
        $this->assertResponseContains('/gatherings/public-landing/' . $hosted->public_id);
        $this->assertResponseNotContains('/gatherings/public-landing/' . $both->public_id);

        $this->get('/gatherings/download-calendar/' . $both->public_id);
        $this->assertResponseOk();
        $this->assertResponseContains('URL:https://example.org/event-site');
        $this->get('/gatherings/download-calendar/' . $noSite->public_id);
        $this->assertResponseOk();
        $this->assertResponseNotContains('URL:');

        $this->get('/gatherings/public-landing/' . $both->public_id);
        $this->assertResponseOk();
        $this->assertResponseContains('https://example.org/event-site');
    }

    public function testEmbeddedCalendarCanBeFramedWithoutExposingSignedInControls(): void
    {
        $gathering = $this->createCalendarGathering('Embedded RSVP fixture', true, [
            'public_page_enabled' => true,
            'preregister_url' => 'https://registrations.example.org/entry',
        ]);
        $settings = $this->getTableLocator()->get('AppSettings');
        $this->assertTrue($settings->updateSetting(PublicCalendarSettings::KEY, 'json', json_encode([
            'embed_origins' => "https://kingdom.example\nhttps://www.kingdom.example:8443/",
            'intro' => 'Standalone calendar introduction',
        ], JSON_THROW_ON_ERROR)));

        $this->get('/events');
        $this->assertResponseOk();
        $this->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->assertHeaderNotContains('Content-Security-Policy', 'https://kingdom.example');
        $this->assertResponseContains('Standalone calendar introduction');
        $this->assertResponseContains('id="calendar-rsvp-' . $gathering->id . '"');

        $originalSiteTitle = Configure::read('KMP.ShortSiteTitle');
        Configure::write('KMP.ShortSiteTitle', 'Guild & <Friends>');
        try {
            $this->get('/events?embed=1&q=Embedded+RSVP+fixture');
        } finally {
            Configure::write('KMP.ShortSiteTitle', $originalSiteTitle);
        }
        $this->assertResponseOk();
        $this->assertFalse($this->_response->hasHeader('X-Frame-Options'));
        $this->assertFalse($this->_response->hasHeader(PublicCalendarSettings::FRAME_ORIGINS_HEADER));
        $this->assertHeaderContains(
            'Content-Security-Policy',
            "frame-ancestors 'self' https://kingdom.example https://www.kingdom.example:8443",
        );
        $this->assertHeaderContains('Cache-Control', 'no-store');
        $this->assertResponseNotContains('class="kc-masthead"');
        $this->assertResponseNotContains('class="kc-footer"');
        $this->assertResponseNotContains('Standalone calendar introduction');
        $this->assertResponseNotContains('id="calendar-rsvp-');
        $this->assertResponseNotContains('id="flash-messages"');
        $this->assertResponseContains('<input type="hidden" name="embed" value="1">');
        $this->assertResponseContains('href="/events?embed=1&amp;view=archive"');
        $this->assertResponseContains('https://registrations.example.org/entry" class="kc-button" target="_blank"');
        $this->assertMatchesRegularExpression(
            '/href="\/events\?q=Embedded(?:%20|\+)RSVP(?:%20|\+)fixture#event-details-/',
            (string)$this->_response->getBody(),
        );
        $this->assertResponseContains('RSVP in Guild &amp; &lt;Friends&gt;');
        $this->assertResponseNotContains('RSVP in KMP');

        $this->get('/gatherings/public-landing/' . $gathering->public_id . '?embed=1');
        $this->assertResponseOk();
        $this->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->assertHeaderNotContains('Content-Security-Policy', 'https://kingdom.example');
    }

    public function testEmbeddedCalendarContentTogglesAndInvalidStoredOrigins(): void
    {
        $settings = $this->getTableLocator()->get('AppSettings');
        $this->assertTrue($settings->updateSetting(PublicCalendarSettings::KEY, 'json', json_encode([
            'show_header' => '0',
            'show_subscribe' => '0',
            'show_footer' => '0',
            'header_title' => 'Embed calendar header',
            'artwork' => 'none',
            'header_subtitle' => '',
            'intro' => '',
            'footer_title' => '',
            'footer_body' => 'Embedded footer **with emphasis**.',
            'embed_header' => '1',
            'embed_intro' => '1',
            'embed_footer' => '1',
            'embed_origins' => 'https://kingdom.example; frame-ancestors *',
        ], JSON_THROW_ON_ERROR)));

        $this->get('/events?embed=1');
        $this->assertResponseOk();
        $this->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->assertHeaderNotContains('Content-Security-Policy', 'https://kingdom.example');
        $this->assertResponseContains('<strong>Embed calendar header</strong>');
        $this->assertResponseNotContains('class="kc-subscribe-link"');
        $this->assertResponseNotContains('class="kc-copy"></div>');
        $this->assertResponseContains('Embedded footer <strong>with emphasis</strong>.');

        $this->get('/events');
        $this->assertResponseOk();
        $this->assertResponseNotContains('class="kc-masthead"');
        $this->assertResponseNotContains('Embedded footer');
        $this->assertResponseNotContains('Tourneys, courts, classes, and gatherings.');
    }

    /**
     * The pre-registration link renders as a call-to-action on the public
     * landing page.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::publicLanding()
     */
    public function testPublicLandingShowsPreregisterLink(): void
    {
        $gathering = $this->createCalendarGathering('Prereg Event Nu', true, [
            'public_page_enabled' => true,
            'preregister_url' => 'https://example.org/prereg-and-pay',
            'preregister_closes_on' => '2099-12-31',
        ]);

        $this->session(['Auth' => null]);
        $this->get('/gatherings/public-landing/' . $gathering->public_id);

        $this->assertResponseOk();
        $this->assertResponseContains('https://example.org/prereg-and-pay');
        $this->assertResponseContains(__('Pre-Register'));
        // The close date is surfaced as an "until" note
        $this->assertResponseContains('December 31, 2099');
    }

    /**
     * Once pre-registration has closed, the landing page hides the button.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::publicLanding()
     */
    public function testPublicLandingHidesClosedPreregisterLink(): void
    {
        $gathering = $this->createCalendarGathering('Prereg Closed Event Xi', true, [
            'public_page_enabled' => true,
            'preregister_url' => 'https://example.org/closed-prereg',
            'preregister_closes_on' => '2000-01-01',
        ]);

        $this->session(['Auth' => null]);
        $this->get('/gatherings/public-landing/' . $gathering->public_id);

        $this->assertResponseOk();
        $this->assertResponseNotContains('https://example.org/closed-prereg');
    }

    /**
     * Multi-day events show a duration ribbon counting calendar days (date-only,
     * so a Fri 5pm–Sun 3pm event reads as 3 days, not 2).
     *
     * @return void
     * @uses \App\Controller\GatheringsController::publicCalendar()
     */
    public function testPublicCalendarShowsMultiDayDuration(): void
    {
        // Fri 17:00 -> Sun 15:00 is under 2*24h but spans 3 calendar days.
        // Dates stay within the calendar's +2 year horizon so they list.
        $this->createCalendarGathering('Three Day War', true, [
            'start_date' => '2027-11-12 17:00:00',
            'end_date' => '2027-11-14 15:00:00',
        ]);

        $this->session(['Auth' => null]);
        $this->get('/events');

        $this->assertResponseOk();
        $this->assertResponseContains('kc-event-through');
        $this->assertResponseContains('3 days');
    }

    /**
     * The admin "Public calendar CSS" app setting is injected into /events so
     * kingdoms can restyle the page.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::publicCalendar()
     */
    public function testPublicCalendarInjectsCustomCss(): void
    {
        $this->getTableLocator()->get('AppSettings')->setAppSetting(
            'Plugin.PublicGatherings.CustomCSS',
            '.kingdom-calendar-page { --kc-accent: #abcdef; }',
            'css',
        );

        $this->session(['Auth' => null]);
        $this->get('/events');

        $this->assertResponseOk();
        $this->assertResponseContains('<style>');
        $this->assertResponseContains('--kc-accent: #abcdef;');
    }

    /**
     * Custom CSS cannot break out of the injected <style> element.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::publicCalendar()
     */
    public function testPublicCalendarCustomCssCannotBreakOutOfStyleTag(): void
    {
        $this->getTableLocator()->get('AppSettings')->setAppSetting(
            'Plugin.PublicGatherings.CustomCSS',
            'body{}</style><script>alert(1)</script>',
            'css',
        );

        $this->session(['Auth' => null]);
        $this->get('/events');

        $this->assertResponseOk();
        // The closing tag is neutralized, so no live script is injected
        $this->assertResponseNotContains('</style><script>alert(1)');
        $this->assertResponseContains('<\/style>');
    }

    /**
     * The public calendar is meant to be iframed, so it must not record
     * itself in the back-navigation stack.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::publicCalendar()
     */
    public function testPublicCalendarDoesNotUpdatePageStack(): void
    {
        // An authenticated KMP user may load a page that iframes /events; the
        // iframe request shares their session, so the calendar must not push
        // itself onto their back-navigation stack. setUp() authenticates.
        $this->get('/events');

        $this->assertResponseOk();
        // The pageStack view variable reflects the in-request navigation-history
        // computation. The public calendar is excluded, so it must never appear.
        $pageStack = (array)$this->viewVariable('pageStack');
        $this->assertNotContains(
            '/events',
            $pageStack,
            'The public calendar must not be recorded in navigation history.',
        );
    }

    /**
     * The public iCal feed only includes published events.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::feed()
     */
    public function testFeedOnlyIncludesPublishedEvents(): void
    {
        $published = $this->createCalendarGathering('Feed Published Event Delta', true);
        $unpublished = $this->createCalendarGathering('Feed Unpublished Event Epsilon', false);

        $this->session(['Auth' => null]);
        $this->get('/gatherings/feed');

        $this->assertResponseOk();
        $this->assertResponseContains($published->name);
        $this->assertResponseNotContains($unpublished->name);
    }

    /**
     * Publishing requires the dedicated publish permission; a regular member
     * cannot publish even their own branch's gathering.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::publish()
     */
    public function testPublishDeniedWithoutPermission(): void
    {
        $gathering = $this->createCalendarGathering('Publish Denied Event Zeta', false);

        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->post('/gatherings/publish/' . $gathering->id . '?publish=true');

        $gatherings = $this->getTableLocator()->get('Gatherings');
        $this->assertFalse((bool)$gatherings->get($gathering->id)->published);
    }

    /**
     * A super user can publish and unpublish, stamping published_by/on.
     *
     * @return void
     * @uses \App\Controller\GatheringsController::publish()
     */
    public function testPublishAndUnpublishAsSuperUser(): void
    {
        $gathering = $this->createCalendarGathering('Publish Allowed Event Eta', false);

        $this->post('/gatherings/publish/' . $gathering->id . '?publish=true');
        $this->assertRedirect();

        $gatherings = $this->getTableLocator()->get('Gatherings');
        $published = $gatherings->get($gathering->id);
        $this->assertTrue((bool)$published->published);
        $this->assertNotNull($published->published_by);
        $this->assertNotNull($published->published_on);

        $this->post('/gatherings/publish/' . $gathering->id . '?publish=false');
        $unpublished = $gatherings->get($gathering->id);
        $this->assertFalse((bool)$unpublished->published);
        $this->assertNull($unpublished->published_by);
        $this->assertNull($unpublished->published_on);
    }

    private function getGatheringWithUploadedWaivers()
    {
        $GatheringWaivers = $this->getTableLocator()->get('Waivers.GatheringWaivers');
        $Gatherings = $this->getTableLocator()->get('Gatherings');

        $waiver = $GatheringWaivers->find()
            ->contain(['Gatherings'])
            ->first();
        if (!$waiver || !$waiver->gathering) {
            $this->markTestSkipped('No gathering with waivers found in seed data');
        }

        return $Gatherings->get($waiver->gathering_id, contain: ['GatheringActivities']);
    }

    private function getActivityNotLinkedToGathering(int $gatheringId)
    {
        $links = $this->getTableLocator()->get('GatheringsGatheringActivities');
        $linkedActivityIds = $links->find()
            ->select(['gathering_activity_id'])
            ->where(['gathering_id' => $gatheringId])
            ->all()
            ->extract('gathering_activity_id')
            ->toList();

        $activities = $this->getTableLocator()->get('GatheringActivities');
        $query = $activities->find()->orderBy(['id' => 'ASC']);
        if (!empty($linkedActivityIds)) {
            $query->where(['id NOT IN' => $linkedActivityIds]);
        }

        $activity = $query->first();
        if (!$activity) {
            $this->markTestSkipped('No unlinked gathering activity available in seed data');
        }

        return $activity;
    }

    private function getLinkedActivityForGathering(int $gatheringId)
    {
        $links = $this->getTableLocator()->get('GatheringsGatheringActivities');
        $link = $links->find()
            ->where(['gathering_id' => $gatheringId])
            ->first();

        if (!$link) {
            $activity = $this->getActivityNotLinkedToGathering($gatheringId);
            $link = $links->newEntity([
                'gathering_id' => $gatheringId,
                'gathering_activity_id' => $activity->id,
                'sort_order' => 999,
            ]);
            $this->assertNotFalse($links->save($link));
        }

        return $this->getTableLocator()->get('GatheringActivities')->get($link->gathering_activity_id);
    }

    private function getScheduleTestGathering()
    {
        $gathering = $this->getTableLocator()->get('Gatherings')->find()
            ->where(['branch_id IS NOT' => null])
            ->contain(['GatheringActivities', 'GatheringScheduledActivities'])
            ->first();
        if (!$gathering) {
            $this->markTestSkipped('No gathering with a branch found in seed data');
        }

        return $gathering;
    }

    private function grantCourtSchedulePermission(int $memberId, int $branchId): void
    {
        $permissions = $this->getTableLocator()->get('Permissions');
        $roles = $this->getTableLocator()->get('Roles');
        $connection = $roles->getConnection();

        $permission = $permissions->find()->where(['name' => 'Can Manage Court Schedule'])->first();
        if ($permission === null) {
            $permission = $permissions->newEntity([
                'name' => 'Can Manage Court Schedule',
                'require_active_membership' => false,
                'require_active_background_check' => false,
                'require_min_age' => 0,
                'is_system' => false,
                'is_super_user' => false,
                'requires_warrant' => false,
                'scoping_rule' => 'Branch Only',
            ]);
            $permissions->saveOrFail($permission);
        }

        $activityIds = $this->getTableLocator()->get('Awards.AwardGatheringActivities')->find()
            ->all()->extract('gathering_activity_id')->toList();
        $rules = $this->getTableLocator()->get('GatheringActivityAssignmentPermissions');
        foreach (array_unique($activityIds) as $activityId) {
            $conditions = ['gathering_activity_id' => $activityId, 'permission_id' => $permission->id];
            if (!$rules->exists($conditions)) {
                $rules->saveOrFail($rules->newEntity($conditions));
            }
        }

        $role = $roles->newEntity([
            'name' => 'Test Court Schedule Manager ' . $memberId . '-' . $branchId,
        ]);
        $roles->saveOrFail($role);

        $connection->execute(
            'INSERT INTO roles_permissions (role_id, permission_id, created, created_by)
             VALUES (?, ?, NOW(), 1)',
            [(int)$role->id, (int)$permission->id],
        );
        $connection->execute(
            'INSERT INTO member_roles
             (member_id, role_id, branch_id, start_on, expires_on, approver_id, entity_type, created, modified, created_by, modified_by)
             VALUES (?, ?, ?, ?, ?, 1, ?, NOW(), NOW(), 1, 1)',
            [$memberId, (int)$role->id, $branchId, '2020-01-01 00:00:00', '2100-01-01', 'Direct Grant'],
        );

        // The role/permission rows above are inserted via raw SQL, bypassing the ORM
        // afterSave hooks that normally clear the security cache. The member_permissions
        // cache config belongs to the 'security' group, so clear that group directly
        // (clearGroup('member_permissions') would be a no-op — no such group exists).
        Cache::clearGroup('security');
    }

    private function createScheduledActivity(
        $gathering,
        int $createdBy,
        string $title,
        ?int $gatheringActivityId = null,
    ) {
        $scheduledActivities = $this->getTableLocator()->get('GatheringScheduledActivities');
        $scheduledActivity = $scheduledActivities->newEntity([
            'gathering_id' => $gathering->id,
            'start_datetime' => (clone $gathering->start_date)->modify('+1 hour'),
            'has_end_time' => false,
            'display_title' => $title,
            'description' => $title . ' description.',
            'pre_register' => false,
            'is_other' => $gatheringActivityId === null,
            'gathering_activity_id' => $gatheringActivityId,
            'created_by' => $createdBy,
        ]);
        $saved = $scheduledActivities->save($scheduledActivity);
        $this->assertNotFalse($saved, 'Expected scheduled activity fixture to save');

        return $saved;
    }

    private function createCourtActivity($gathering, bool $linkToGathering): object
    {
        $activity = $this->getTableLocator()->get('GatheringActivities')->saveOrFail(
            $this->getTableLocator()->get('GatheringActivities')->newEntity([
                'name' => 'Scoped Court Activity ' . $gathering->id . '-' . ($linkToGathering ? 'linked' : 'available'),
                'description' => 'Court-capable activity for authorization testing.',
            ]),
        );
        $award = $this->getTableLocator()->get('Awards.Awards')->find()->select(['id'])->firstOrFail();
        $awardActivities = $this->getTableLocator()->get('Awards.AwardGatheringActivities');
        $awardActivities->saveOrFail($awardActivities->newEntity([
            'award_id' => (int)$award->id,
            'gathering_activity_id' => (int)$activity->id,
        ]));

        if ($linkToGathering) {
            $links = $this->getTableLocator()->get('GatheringsGatheringActivities');
            $links->saveOrFail($links->newEntity([
                'gathering_id' => (int)$gathering->id,
                'gathering_activity_id' => (int)$activity->id,
                'sort_order' => 999,
            ]));
        }

        return $activity;
    }

    private function createNonCourtActivity(): object
    {
        $activities = $this->getTableLocator()->get('GatheringActivities');

        return $activities->saveOrFail($activities->newEntity([
            'name' => 'Non-Court Authorization Test Activity',
            'description' => 'Not associated with any award.',
        ]));
    }

    private function localScheduleInput($gathering, int $hoursAfterStart): string
    {
        $start = (clone $gathering->start_date)->modify('+' . $hoursAfterStart . ' hours');

        return TimezoneHelper::toUserTimezone($start, null, null, $gathering)->format('Y-m-d\TH:i');
    }

    private function getSubmittedWaiverTypeIdForGathering(int $gatheringId): int
    {
        $waiver = $this->getTableLocator()
            ->get('Waivers.GatheringWaivers')
            ->find()
            ->where(['gathering_id' => $gatheringId])
            ->orderBy(['id' => 'ASC'])
            ->first();

        if (!$waiver || !$waiver->waiver_type_id) {
            $this->markTestSkipped('No submitted waiver type found for gathering');
        }

        return (int)$waiver->waiver_type_id;
    }

    private function ensureActivityIsOnlyWaiverRequirement(int $gatheringId, int $activityId, int $waiverTypeId): void
    {
        $links = $this->getTableLocator()->get('GatheringsGatheringActivities');
        $linkedActivityIds = $links->find()
            ->select(['gathering_activity_id'])
            ->where(['gathering_id' => $gatheringId])
            ->all()
            ->extract('gathering_activity_id')
            ->toList();

        $requirements = $this->getTableLocator()->get('Waivers.GatheringActivityWaivers');
        $requirements->deleteAll([
            'waiver_type_id' => $waiverTypeId,
            'gathering_activity_id IN' => $linkedActivityIds,
        ]);

        $requirement = $requirements->newEntity([
            'gathering_activity_id' => $activityId,
            'waiver_type_id' => $waiverTypeId,
        ]);
        $this->assertNotFalse($requirements->save($requirement));
    }

    private function ensureActivitiesShareWaiverRequirement(
        int $gatheringId,
        int $activityId,
        int $otherActivityId,
        int $waiverTypeId,
    ): void {
        $this->ensureActivityIsOnlyWaiverRequirement($gatheringId, $activityId, $waiverTypeId);

        $requirements = $this->getTableLocator()->get('Waivers.GatheringActivityWaivers');
        $otherRequirement = $requirements->newEntity([
            'gathering_activity_id' => $otherActivityId,
            'waiver_type_id' => $waiverTypeId,
        ]);
        $this->assertNotFalse($requirements->save($otherRequirement));
    }

    public function testRepairCoordinatesListsRoundedGatherings(): void
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $gatherings->updateAll(['latitude' => null, 'longitude' => null], ['1 = 1']);
        $gathering = $gatherings->find()->where(['deleted IS' => null])->orderBy(['id' => 'ASC'])->firstOrFail();
        $gatherings->updateAll(
            ['location' => '4500 US-270, McAlester, OK 74501, USA', 'latitude' => '35', 'longitude' => '-96'],
            ['id' => $gathering->id],
        );

        $this->get('/gatherings/repair-coordinates');

        $this->assertResponseOk();
        $this->assertResponseContains('Gathering Map Repair');
        $this->assertResponseContains('data-controller="gathering-coordinate-repair"');
        $this->assertResponseContains(h($gathering->name));
        $this->assertResponseContains('data-address="4500 US-270, McAlester, OK 74501, USA"');
        $this->assertResponseContains('name="repairs[' . $gathering->id . '][apply]"');
        $this->assertResponseContains('Save the looked-up location for');
    }

    public function testRepairCoordinatesSavesOnlyMatchedRows(): void
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $gatherings->updateAll(['latitude' => null, 'longitude' => null], ['1 = 1']);
        [$near, $far] = $gatherings->find()->where(['deleted IS' => null])->orderBy(['id' => 'ASC'])->limit(2)
            ->all()->toList();
        $gatherings->updateAll(
            ['location' => '4500 US-270, McAlester, OK', 'latitude' => '35', 'longitude' => '-96'],
            ['id IN' => [$near->id, $far->id]],
        );

        $this->post('/gatherings/repair-coordinates', ['repairs' => [
            $near->id => ['apply' => '1', 'latitude' => '34.94457290', 'longitude' => '-95.82496190'],
            $far->id => ['apply' => '1', 'latitude' => '33.10000000', 'longitude' => '-96.00000000'],
        ]]);

        $this->assertResponseCode(303);
        $this->assertRedirectContains('/gatherings/repair-coordinates');
        $this->assertSame('34.94457290', (string)$gatherings->get($near->id)->latitude);
        $this->assertSame('35.00000000', (string)$gatherings->get($far->id)->latitude);
    }

    public function testRepairCoordinatesRequiresTheRepairPolicy(): void
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $gathering = $gatherings->find()->where(['deleted IS' => null])->orderBy(['id' => 'ASC'])->firstOrFail();
        $gatherings->updateAll(
            ['location' => '4500 US-270, McAlester, OK', 'latitude' => '35', 'longitude' => '-96'],
            ['id' => $gathering->id],
        );
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);

        $this->get('/gatherings/repair-coordinates');
        $this->assertRedirectContains('/pages/unauthorized');

        $this->post('/gatherings/repair-coordinates', ['repairs' => [
            $gathering->id => ['apply' => '1', 'latitude' => '34.94457290', 'longitude' => '-95.82496190'],
        ]]);
        $this->assertRedirectContains('/pages/unauthorized');
        $this->assertSame('35.00000000', (string)$gatherings->get($gathering->id)->latitude);
    }

    /** A role granted the table-level repair policy sees the Config menu link and can open the page. */
    public function testRepairCoordinatesMenuFollowsTheTablePolicyGrant(): void
    {
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);
        $this->get('/gatherings/calendar');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Gathering Map Repair');

        $permissions = $this->getTableLocator()->get('Permissions');
        $permission = $permissions->saveOrFail($permissions->newEntity([
            'name' => 'Repair gathering coordinates fixture', 'scoping_rule' => 'Global',
        ]));
        $this->getTableLocator()->get('PermissionPolicies')->saveOrFail(
            $this->getTableLocator()->get('PermissionPolicies')->newEntity([
                'permission_id' => $permission->id,
                'policy_class' => 'App\\Policy\\GatheringsTablePolicy',
                'policy_method' => 'canRepairCoordinates',
            ]),
        );
        $roles = $this->getTableLocator()->get('Roles');
        $role = $roles->saveOrFail($roles->newEntity(['name' => 'Coordinate repair fixture']));
        $roles->getConnection()->insert('roles_permissions', [
            'role_id' => $role->id, 'permission_id' => $permission->id,
            'created' => DateTime::now()->toDateTimeString(), 'created_by' => self::ADMIN_MEMBER_ID,
        ]);
        $memberRoles = $this->getTableLocator()->get('MemberRoles');
        $memberRoles->saveOrFail($memberRoles->newEntity([
            'member_id' => self::TEST_MEMBER_BRYCE_ID, 'role_id' => $role->id,
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'start_on' => DateTime::now()->subDays(1), 'expires_on' => DateTime::now()->addDays(1),
            'approver_id' => self::ADMIN_MEMBER_ID,
            'created_by' => self::ADMIN_MEMBER_ID, 'modified_by' => self::ADMIN_MEMBER_ID,
        ]));
        Cache::clearGroup('security');
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);

        $this->get('/gatherings/calendar');
        $this->assertResponseOk();
        $this->assertResponseContains('Gathering Map Repair');

        $this->get('/gatherings/repair-coordinates');
        $this->assertResponseOk();
    }
}
