<?php
declare(strict_types=1);

namespace Waivers\Test\TestCase\Controller;

use App\KMP\Telemetry\RequestQueryCounter;
use App\Model\Entity\Gathering;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\I18n\DateTime;
use DOMDocument;
use DOMXPath;
use ReflectionProperty;
use Waivers\Services\WaiverDashboardService;
use Waivers\Services\WaiverMobileService;
use Waivers\Services\WaiverStateService;
use Waivers\View\Cell\GatheringWaiversCell;

/**
 * End-date compliance and authorized mobile selection regressions.
 */
class WaiverDashboardTest extends HttpIntegrationTestCase
{
    private int $activityId;
    private array $waiverTypeIds;
    private int $gatheringTypeId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->authenticateAsSuperUser();
        DateTime::setTestNow(new DateTime('2026-10-07 12:00:00', 'UTC'));

        $activities = $this->getTableLocator()->get('GatheringActivities');
        $activity = $activities->saveOrFail($activities->newEntity(['name' => 'Dashboard regression activity']));
        $this->activityId = (int)$activity->id;
        $gatheringTypes = $this->getTableLocator()->get('GatheringTypes');
        $this->gatheringTypeId = (int)$gatheringTypes->saveOrFail($gatheringTypes->newEntity([
            'name' => 'Dashboard regression type', 'clonable' => false, 'color' => '#0d6efd',
        ]))->id;
        $types = $this->getTableLocator()->get('Waivers.WaiverTypes');
        $requirements = $this->getTableLocator()->get('Waivers.GatheringActivityWaivers');
        $this->waiverTypeIds = [];
        foreach (['Dashboard adult waiver', 'Dashboard minor waiver'] as $name) {
            $type = $types->saveOrFail($types->newEntity([
                'name' => $name,
                'is_active' => true,
                'retention_policy' => '{"anchor":"gathering_end_date","duration":{"years":7}}',
            ]));
            $this->waiverTypeIds[] = (int)$type->id;
            $requirements->saveOrFail($requirements->newEntity([
                'gathering_activity_id' => $this->activityId,
                'waiver_type_id' => $type->id,
            ]));
        }
    }

    protected function tearDown(): void
    {
        DateTime::setTestNow(null);
        parent::tearDown();
    }

    private function gathering(string $name, string $end, int $branchId = self::TEST_BRANCH_LOCAL_ID): Gathering
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $endDate = new DateTime($end, 'UTC');

        return $gatherings->saveOrFail($gatherings->newEntity([
            'name' => $name,
            'branch_id' => $branchId,
            'gathering_type_id' => $this->gatheringTypeId,
            'description' => 'Waiver regression gathering',
            'location' => 'Test location',
            'start_date' => $endDate->subDays(2),
            'end_date' => $endDate,
            'created_by' => self::ADMIN_MEMBER_ID,
            'gathering_activities' => ['_ids' => [$this->activityId]],
        ], [
            'associated' => ['GatheringActivities'],
            'accessibleFields' => ['gathering_activities' => true],
        ]));
    }

    private function waiver(Gathering $gathering, int $typeId, array $overrides = []): void
    {
        $waivers = $this->getTableLocator()->get('Waivers.GatheringWaivers');
        $waivers->saveOrFail($waivers->newEntity($overrides + [
            'gathering_id' => $gathering->id,
            'waiver_type_id' => $typeId,
            'status' => 'active',
            'is_exemption' => true,
            'exemption_reason' => 'No participants',
            'retention_date' => '2033-10-07',
            'created_by' => self::ADMIN_MEMBER_ID,
        ], ['accessibleFields' => ['deleted' => true]]));
    }

    private function ids(array $gatherings): array
    {
        return array_map(static fn($gathering) => (int)$gathering->id, $gatherings);
    }

    public function testClerkCalendarCombinesDataverseFiltersInHtmlAndJson(): void
    {
        $match = $this->gathering('Calendar result with partial waivers', '2026-10-16 12:00:00');
        $complete = $this->gathering('Calendar result with complete waivers', '2026-10-17 12:00:00');
        $otherBranch = $this->gathering(
            'Calendar result in another branch',
            '2026-10-18 12:00:00',
            self::KINGDOM_BRANCH_ID,
        );
        $otherMonth = $this->gathering('Calendar result next month', '2026-11-15 12:00:00');
        $otherName = $this->gathering('Different name', '2026-10-20 12:00:00');
        foreach ([$match, $complete, $otherBranch, $otherMonth, $otherName] as $gathering) {
            $this->waiver($gathering, $this->waiverTypeIds[0]);
        }
        $this->waiver($complete, $this->waiverTypeIds[1]);
        $branch = $this->getTableLocator()->get('Branches')->get($match->branch_id);
        $filters = [
            'branch_id' => [$branch->public_id],
            'gathering_type_id' => [(string)$this->gatheringTypeId],
            'activity_filter' => [(string)$this->activityId],
            'status' => ['partial'],
        ];
        $url = '/waivers/gathering-waivers/calendar-data?' . http_build_query([
            'year' => 2026, 'month' => 10, 'search' => 'Calendar result', 'filter' => $filters,
        ]);

        $this->get($url);
        $this->assertResponseOk();
        $this->assertContentType('application/json');
        $calendar = json_decode((string)$this->_response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([$match->id], array_column($calendar['events'], 'id'));

        $this->configRequest(['headers' => ['Turbo-Frame' => 'waiver-clerk-calendar-table']]);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('<turbo-frame id="waiver-clerk-calendar-table"');
        $this->assertSame($filters, $this->viewVariable('gridState')['filters']['active']);
        $this->assertSame([$match->id], array_column($this->viewVariable('calendar')['events'], 'id'));
    }

    public function testCalendarStatusUsesMonthWideQueriesWithoutChangingCounts(): void
    {
        $complete = $this->gathering('Calendar batch complete', '2026-10-05 12:00:00');
        $this->waiver($complete, $this->waiverTypeIds[0], ['is_exemption' => false, 'exemption_reason' => null]);
        $this->waiver($complete, $this->waiverTypeIds[1]);
        $this->waiver($complete, $this->waiverTypeIds[0], ['deleted' => new DateTime('2026-10-06 12:00:00')]);
        $this->waiver($complete, $this->waiverTypeIds[1], [
            'is_exemption' => false,
            'exemption_reason' => null,
            'declined_at' => new DateTime('2026-10-06 12:00:00'),
            'declined_by' => self::ADMIN_MEMBER_ID,
            'decline_reason' => 'Illegible scan',
        ]);
        $partial = $this->gathering('Calendar batch partial', '2026-10-12 12:00:00');
        for ($copy = 0; $copy < 2; $copy++) {
            $this->waiver($partial, $this->waiverTypeIds[0], ['is_exemption' => false, 'exemption_reason' => null]);
        }
        $missing = $this->gathering('Calendar batch missing', '2026-10-19 12:00:00');
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $closedWithoutRequirements = $this->gathering('Calendar batch closed', '2026-10-21 12:00:00');
        $gatherings->GatheringActivities->unlink($closedWithoutRequirements, $closedWithoutRequirements->gathering_activities);
        $openWithoutRequirements = $this->gathering('Calendar batch no requirements', '2026-10-23 12:00:00');
        $gatherings->GatheringActivities->unlink($openWithoutRequirements, $openWithoutRequirements->gathering_activities);
        $closures = $this->getTableLocator()->get('Waivers.GatheringWaiverClosures');
        $closureFields = [
            [$closedWithoutRequirements, ['closed_at' => '2026-10-24 12:00:00', 'closed_by' => self::ADMIN_MEMBER_ID]],
            [$partial, ['ready_to_close_at' => '2026-10-13 12:00:00', 'ready_to_close_by' => self::ADMIN_MEMBER_ID]],
        ];
        foreach ($closureFields as [$gathering, $fields]) {
            $closures->saveOrFail($closures->newEntity(['gathering_id' => $gathering->id] + $fields, [
                'accessibleFields' => ['*' => true],
            ]));
        }

        $service = new WaiverDashboardService();
        $branches = [self::TEST_BRANCH_LOCAL_ID];
        $this->get('/waivers/gathering-waivers/calendar-data?year=2026&month=10');
        $baselineQueries = $this->countQueries(fn() => $service->getCalendarData(2026, 10, $branches, null));
        $events = collection($service->getCalendarData(2026, 10, $branches, null)['events'])
            ->indexBy('id')->toArray();

        $this->assertArrayNotHasKey($openWithoutRequirements->id, $events);
        $expected = [
            $complete->id => ['complete', 1, 1, 0, false],
            $partial->id => ['partial', 2, 0, 1, true],
            $missing->id => ['missing', 0, 0, 2, false],
            $closedWithoutRequirements->id => ['closed', 0, 0, 0, false],
        ];
        foreach ($expected as $id => [$status, $uploaded, $exempted, $pending, $readyToClose]) {
            $this->assertSame(
                [$status, $uploaded, $exempted, $pending, $readyToClose],
                [
                    $events[$id]['status'],
                    $events[$id]['uploaded'],
                    $events[$id]['exempted'],
                    $events[$id]['pending'],
                    $events[$id]['ready_to_close'],
                ],
                "Unexpected calendar summary for gathering {$id}.",
            );
        }

        for ($i = 0; $i < 6; $i++) {
            $extra = $this->gathering("Calendar batch extra {$i}", sprintf('2026-10-%02d 12:00:00', 6 + $i));
            $this->waiver($extra, $this->waiverTypeIds[$i % 2]);
        }
        $this->assertSame(
            $baselineQueries,
            $this->countQueries(fn() => $service->getCalendarData(2026, 10, $branches, null)),
            'Calendar queries must not grow with the number of gatherings in the month.',
        );
    }

    public function testReadyToCloseMobileAndTypeSummariesUseFixedQueries(): void
    {
        [$adult, $minor] = $this->waiverTypeIds;
        $state = new WaiverStateService();
        $readyGathering = function (string $name, array $uploadedTypeIds) use ($state): Gathering {
            $gathering = $this->gathering($name, '2026-10-01 12:00:00');
            foreach ($uploadedTypeIds as $typeId) {
                $this->waiver($gathering, $typeId, ['is_exemption' => false, 'exemption_reason' => null]);
            }
            $this->assertTrue($state->markReadyToClose((int)$gathering->id, self::ADMIN_MEMBER_ID)->success);

            return $gathering;
        };
        $partial = $readyGathering('Batch partial', [$adult]);
        $missing = $readyGathering('Batch missing', []);
        $complete = $readyGathering('Batch complete', [$adult, $minor]);
        $this->waiver($missing, $minor, [
            'is_exemption' => false,
            'exemption_reason' => null,
            'declined_at' => new DateTime('2026-10-02 12:00:00'),
            'declined_by' => self::ADMIN_MEMBER_ID,
            'decline_reason' => 'Wrong form',
        ]);
        $expected = [
            $partial->id => [1, ['Dashboard minor waiver'], false],
            $missing->id => [2, ['Dashboard adult waiver', 'Dashboard minor waiver'], false],
            $complete->id => [0, [], true],
        ];
        $summarize = static fn(iterable $gatherings): array => collection($gatherings)
            ->filter(static fn($gathering): bool => isset($expected[$gathering->id]))
            ->combine('id', static fn($gathering): array => [
                $gathering->missing_waiver_count,
                $gathering->missing_waiver_names,
                $gathering->is_waiver_complete,
            ])
            ->toArray();

        $dashboard = new WaiverDashboardService();
        $mobile = new WaiverMobileService();
        $branches = [self::TEST_BRANCH_LOCAL_ID];
        $ready = $dashboard->getGatheringsReadyToClose($branches);
        $this->assertEquals($expected, $summarize($ready));
        $this->assertNotNull(collection($ready)->firstMatch(['id' => $partial->id])->ready_to_close_at);
        $authorized = $mobile->getAuthorizedGatherings($branches, []);
        $this->assertEquals($expected, $summarize($authorized));
        $this->assertTrue(collection($authorized)->firstMatch(['id' => $partial->id])->is_ready_to_close);
        $typeCounts = collection($dashboard->getWaiverTypesSummary($branches))
            ->combine(static fn(array $row): int => (int)$row['waiver_type']->id, 'count')->toArray();
        $this->assertSame(2, $typeCounts[$adult]);
        // The type summary has always counted declined uploads.
        $this->assertSame(2, $typeCounts[$minor]);

        $queries = [
            'ready' => fn() => $dashboard->getGatheringsReadyToClose($branches),
            'mobile' => fn() => $mobile->getAuthorizedGatherings($branches, []),
            'types' => fn() => $dashboard->getWaiverTypesSummary($branches),
        ];
        $baseline = array_map(fn(callable $query): int => $this->countQueries($query), $queries);
        for ($i = 0; $i < 4; $i++) {
            $readyGathering("Batch extra {$i}", [$i % 2 ? $minor : $adult]);
        }
        $types = $this->getTableLocator()->get('Waivers.WaiverTypes');
        $types->saveOrFail($types->newEntity([
            'name' => 'Dashboard extra waiver',
            'is_active' => true,
            'retention_policy' => '{"anchor":"gathering_end_date","duration":{"years":7}}',
        ]));
        $this->assertSame(
            $baseline,
            array_map(fn(callable $query): int => $this->countQueries($query), $queries),
            'Waiver summaries must not issue queries per gathering or per waiver type.',
        );
    }

    /**
     * Count the database queries a callback issues on the test connection.
     */
    private function countQueries(callable $callback): int
    {
        $driver = $this->getTableLocator()->get('Gatherings')->getConnection()->getDriver();
        $originalLogger = $driver->getLogger();
        $wasLogging = (new ReflectionProperty($driver, 'logQueries'))->getValue($driver);
        $counter = new RequestQueryCounter();
        $driver->setLogger($counter);
        $driver->enableQueryLogging();
        try {
            $callback();
        } finally {
            (new ReflectionProperty($driver, 'logger'))->setValue($driver, $originalLogger);
            if (!$wasLogging) {
                $driver->disableQueryLogging();
            }
        }

        return $counter->count();
    }

    public function testLostRequirementsAreCompleteAcrossClosureViewsAndCanBeClosed(): void
    {
        $gathering = $this->gathering('Lost requirements', '2026-09-01 10:00:00');
        $state = new WaiverStateService();
        foreach ($this->waiverTypeIds as $typeId) {
            $this->assertTrue($state->recordLost(
                (int)$gathering->id,
                $typeId,
                'Officer reported loss by email.',
                self::ADMIN_MEMBER_ID,
            )->success);
        }

        $service = new WaiverDashboardService();
        $branches = [self::TEST_BRANCH_LOCAL_ID];
        $this->assertNotContains((int)$gathering->id, $this->ids(
            $service->getGatheringsWithIncompleteWaivers($branches, 30)['missing'],
        ));
        $closing = collection($service->getGatheringsNeedingClosed($branches))->indexBy('id')->toArray();
        $this->assertTrue($closing[$gathering->id]->is_waiver_complete);
        $this->assertSame(0, $closing[$gathering->id]->uploaded_waiver_count);
        $this->assertSame(0, $closing[$gathering->id]->missing_waiver_count);
        $needing = collection($service->getNeedingWaiversData($branches, [])['gatherings'])
            ->indexBy('id')->toArray();
        $this->assertTrue($needing[$gathering->id]->is_waiver_complete);
        $mobile = collection((new WaiverMobileService())->getAuthorizedGatherings($branches, []))
            ->indexBy('id')->toArray();
        $this->assertTrue($mobile[$gathering->id]->is_waiver_complete);
        $this->get('/waivers/gathering-waivers?gathering_id=' . $gathering->id);
        $this->assertResponseOk();
        $calendar = collection($service->getCalendarData(2026, 9, $branches, null)['events'])
            ->indexBy('id')->toArray();
        $this->assertSame('complete', $calendar[$gathering->id]['status']);
        $this->assertSame(0, $calendar[$gathering->id]['pending']);
        $this->assertSame(0, $calendar[$gathering->id]['uploaded']);

        $cell = new GatheringWaiversCell(new ServerRequest(), new Response());
        $cell->display((int)$gathering->id);
        $stats = $cell->viewBuilder()->getVar('overallStats');
        $this->assertSame(2, $stats['lost']);
        $this->assertSame(0, $stats['pending']);
        $this->assertSame(0, $stats['complete']);
        $this->assertTrue($cell->viewBuilder()->getVar('waiverRows')[0]['is_complete']);

        $closures = $this->getTableLocator()->get('Waivers.GatheringWaiverClosures');
        $this->assertNull($closures->getClosureForGathering((int)$gathering->id));
        $this->assertTrue($state->markReadyToClose((int)$gathering->id, self::ADMIN_MEMBER_ID)->success);
        $ready = collection($service->getGatheringsReadyToClose($branches))->indexBy('id')->toArray();
        $this->assertTrue($ready[$gathering->id]->is_waiver_complete);
        $this->assertTrue($state->close((int)$gathering->id, self::ADMIN_MEMBER_ID)->success);
        $this->assertTrue($closures->isGatheringClosed((int)$gathering->id));
    }

    public function testLossOnlySatisfiesItsTypeAndReversalRestoresMissingRequirement(): void
    {
        $gathering = $this->gathering('Mixed requirements', '2026-09-01 10:00:00');
        $state = new WaiverStateService();
        $loss = $state->recordLost(
            (int)$gathering->id,
            $this->waiverTypeIds[0],
            'Officer reported loss.',
            self::ADMIN_MEMBER_ID,
        );
        $this->assertTrue($loss->success);
        $service = new WaiverDashboardService();
        $branches = [self::TEST_BRANCH_LOCAL_ID];
        $missing = collection($service->getGatheringsWithIncompleteWaivers($branches, 30)['missing'])
            ->indexBy('id')->toArray();
        $this->assertSame(['Dashboard minor waiver'], $missing[$gathering->id]->missing_waiver_names);
        $this->waiver($gathering, $this->waiverTypeIds[1]);
        $this->assertNotContains((int)$gathering->id, $this->ids(
            $service->getGatheringsWithIncompleteWaivers($branches, 30)['missing'],
        ));

        $this->assertTrue($state->reverseLoss((int)$loss->data->id, self::ADMIN_MEMBER_ID)->success);
        $missing = collection($service->getGatheringsWithIncompleteWaivers($branches, 30)['missing'])
            ->indexBy('id')->toArray();
        $this->assertSame(['Dashboard adult waiver'], $missing[$gathering->id]->missing_waiver_names);
        $this->waiver($gathering, $this->waiverTypeIds[0], ['is_exemption' => false]);
        $this->assertNotContains((int)$gathering->id, $this->ids(
            $service->getGatheringsWithIncompleteWaivers($branches, 30)['missing'],
        ));
    }

    public function testBucketsUseEndDateAndIncludeOldPartialGatherings(): void
    {
        $old = $this->gathering('Old partial', '2026-06-01 10:00:00');
        $this->waiver($old, $this->waiverTypeIds[0]);
        $day31 = $this->gathering('Day 31', '2026-09-06 23:59:59');
        $day30 = $this->gathering('Day 30', '2026-09-07 00:00:00');
        $endedToday = $this->gathering('Ended today', '2026-10-07 11:00:00');
        $ongoing = $this->gathering('Ongoing', '2026-10-07 13:00:00');
        $future30 = $this->gathering('Future boundary', '2026-11-06 23:59:59');
        $future31 = $this->gathering('Future outside', '2026-11-07 00:00:00');
        $otherBranch = $this->gathering('Other branch', '2026-09-01 10:00:00', self::TEST_BRANCH_STARGATE_ID);

        $service = new WaiverDashboardService();
        $buckets = $service->getGatheringsWithIncompleteWaivers([self::TEST_BRANCH_LOCAL_ID], 30);
        $this->assertContains((int)$old->id, $this->ids($buckets['missing']));
        $this->assertContains((int)$day31->id, $this->ids($buckets['missing']));
        $this->assertContains((int)$day30->id, $this->ids($buckets['due']));
        $this->assertContains((int)$endedToday->id, $this->ids($buckets['due']));
        $this->assertContains((int)$ongoing->id, $this->ids($buckets['upcoming']));
        $this->assertContains((int)$future30->id, $this->ids($buckets['upcoming']));
        $allIds = array_merge(...array_values(array_map($this->ids(...), $buckets)));
        $this->assertNotContains((int)$future31->id, $allIds);
        $this->assertNotContains((int)$otherBranch->id, $allIds);
        $this->assertCount(count(array_unique($allIds)), $allIds, 'Buckets must not overlap');
        $partial = array_values(array_filter($buckets['missing'], fn($g) => $g->id === $old->id))[0];
        $this->assertSame(1, $partial->missing_waiver_count);
        $this->assertSame(['Dashboard minor waiver'], $partial->missing_waiver_names);
        $this->assertSame(['missing' => [], 'due' => [], 'upcoming' => []], $service->getGatheringsWithIncompleteWaivers([], 30));
    }

    public function testComplianceExcludesClosedCancelledDeletedAndSatisfiedRequirements(): void
    {
        $partial = $this->gathering('Partial compliant type', '2026-08-01 10:00:00');
        // Duplicate uploads satisfy only one type; declined/deleted waivers do not satisfy the other.
        $this->waiver($partial, $this->waiverTypeIds[0]);
        $this->waiver($partial, $this->waiverTypeIds[0]);
        $this->waiver($partial, $this->waiverTypeIds[1], ['declined_at' => DateTime::now()]);
        $this->waiver($partial, $this->waiverTypeIds[1], ['deleted' => DateTime::now()]);
        $complete = $this->gathering('Complete', '2026-08-02 10:00:00');
        foreach ($this->waiverTypeIds as $id) {
            $this->waiver($complete, $id);
        }
        $closed = $this->gathering('Closed', '2026-08-03 10:00:00');
        $closures = $this->getTableLocator()->get('Waivers.GatheringWaiverClosures');
        $closures->saveOrFail($closures->newEntity([
            'gathering_id' => $closed->id, 'closed_at' => DateTime::now(), 'closed_by' => self::ADMIN_MEMBER_ID,
        ]));
        $cancelled = $this->gathering('Cancelled', '2026-08-04 10:00:00');
        $deleted = $this->gathering('Deleted', '2026-08-05 10:00:00');
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $gatherings->updateAll(['cancelled_at' => DateTime::now()], ['id' => $cancelled->id]);
        $gatherings->updateAll(['deleted' => DateTime::now()], ['id' => $deleted->id]);

        $service = new WaiverDashboardService();
        $buckets = $service->getGatheringsWithIncompleteWaivers([self::TEST_BRANCH_LOCAL_ID], 30);
        foreach ([$complete, $closed, $cancelled, $deleted] as $excluded) {
            $this->assertNotContains((int)$excluded->id, $this->ids($buckets['missing']));
        }
        $issues = $service->getBranchesWithIssues([self::TEST_BRANCH_LOCAL_ID], $buckets['missing']);
        $this->assertCount(1, $issues);
        $this->assertSame(count($buckets['missing']), $issues[0]['gathering_count']);
        $this->assertSame(array_sum(array_map(fn($g) => $g->missing_waiver_count, $buckets['missing'])), $issues[0]['total_missing_waivers']);
        $this->assertSame($this->ids($buckets['missing']), $this->ids($issues[0]['gatherings']));
        $stats = $service->getDashboardStatistics([self::TEST_BRANCH_LOCAL_ID], $buckets);
        $this->assertSame($issues[0]['gathering_count'], $stats['gatheringsMissingCount']);
    }

    public function testDashboardRendersDueSectionsAndActionableBranchDialog(): void
    {
        $pastDue = $this->gathering('Past due modal fixture', '2026-08-01 10:00:00');
        $this->waiver($pastDue, $this->waiverTypeIds[0]);
        $this->gathering('Due fixture', '2026-09-07 23:59:59');
        $this->gathering('Future fixture', '2026-11-06 23:59:59');
        $this->get('/waivers/gathering-waivers/dashboard');
        $this->assertResponseOk();
        $this->assertContains((int)$pastDue->id, $this->ids($this->viewVariable('gatheringsMissingWaivers')));
        $document = new DOMDocument();
        $previousErrorMode = libxml_use_internal_errors(true);
        try {
            $document->loadHTML((string)$this->_response->getBody());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrorMode);
        }
        $xpath = new DOMXPath($document);
        $this->assertSame(0, $xpath->query('//*[@id="collapse-due-waivers"]//th[contains(., "Days Until Start")]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="collapse-upcoming"]//th[contains(., "Days Until Start")]')->length);
        $modalId = 'branch-past-due-' . self::TEST_BRANCH_LOCAL_ID;
        $this->assertSame(1, $xpath->query('//button[@data-bs-target="#' . $modalId . '"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="' . $modalId . '"][@aria-labelledby="' . str_replace('branch-past-due-', 'branch-past-due-title-', $modalId) . '"]')->length);
        $this->assertGreaterThan(0, $xpath->query('//*[@id="' . $modalId . '"]//li[text()="Dashboard minor waiver"]')->length);
        $this->assertGreaterThan(0, $xpath->query('//*[@id="' . $modalId . '"]//a[contains(@href, "gathering_id=' . $pastDue->id . '")]')->length);
    }

    public function testMobileOmitsGatheringsWhoseTypeWasDeleted(): void
    {
        $listed = $this->gathering('Mobile active type', '2026-10-01 10:00:00');
        $gatheringTypes = $this->getTableLocator()->get('GatheringTypes');
        $deletedType = $gatheringTypes->saveOrFail($gatheringTypes->newEntity([
            'name' => 'Mobile deleted type', 'clonable' => false, 'color' => '#6c757d',
        ]));
        $hidden = $this->gathering('Mobile deleted type gathering', '2026-10-02 10:00:00');
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $gatherings->updateAll(['gathering_type_id' => $deletedType->id], ['id' => $hidden->id]);
        $gatheringTypes->deleteOrFail($deletedType);

        $ids = $this->ids((new WaiverMobileService())->getAuthorizedGatherings([self::TEST_BRANCH_LOCAL_ID], []));
        $this->assertContains((int)$listed->id, $ids);
        $this->assertNotContains((int)$hidden->id, $ids);
    }

    public function testMobileSortsOldestEndFirstAndPreservesBranchAndStewardAccess(): void
    {
        $future = $this->gathering('Mobile future', '2026-10-12 10:00:00');
        $old = $this->gathering('Mobile old', '2026-06-01 10:00:00');
        $current = $this->gathering('Mobile current', '2026-10-07 13:00:00');
        $denied = $this->gathering('Mobile other branch', '2026-05-01 10:00:00', self::TEST_BRANCH_STARGATE_ID);
        $service = new WaiverMobileService();
        $authorized = $service->getAuthorizedGatherings([self::TEST_BRANCH_LOCAL_ID], []);
        $ids = $this->ids($authorized);
        $this->assertSame([(int)$old->id, (int)$current->id, (int)$future->id], array_values(array_intersect($ids, [(int)$future->id, (int)$old->id, (int)$current->id])));
        $this->assertNotContains((int)$denied->id, $ids);
        $this->assertSame([(int)$denied->id], $this->ids($service->getAuthorizedGatherings([], [(int)$denied->id])));
        $this->assertSame([], $service->getAuthorizedGatherings([], []));
    }
}
