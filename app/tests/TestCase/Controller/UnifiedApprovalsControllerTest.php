<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\AppController;
use App\KMP\GridColumns\ApprovalsGridColumns;
use App\Model\Entity\GridView;
use App\Model\Entity\WorkflowApproval;
use App\Model\Entity\WorkflowApprovalResponse;
use App\Model\Entity\WorkflowApprovalTriageState;
use App\Model\Table\WorkflowApprovalsTable;
use App\Services\GridViewService;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Awards\Model\Entity\ApprovalProcessStep;
use Awards\Model\Entity\Recommendation;
use Awards\Model\Entity\RecommendationApprovalRun;
use Awards\Model\Entity\RecommendationFeedbackRequest;
use Awards\Model\Entity\RecommendationFeedbackRequestRecipient;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;

/**
 * Unified Approvals route integration tests.
 *
 * Covers the /approvals scope and legacy redirect routes
 * defined in config/routes.php.
 *
 * @uses \App\Controller\ApprovalsController
 */
class UnifiedApprovalsControllerTest extends HttpIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->skipIfPostgres();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
    }

    // =====================================================
    // Unauthenticated → redirect to login
    // =====================================================

    public function testUnauthenticatedApprovalsRedirects(): void
    {
        $this->get('/approvals');
        $this->assertRedirectContains('/login');
    }

    public function testUnauthenticatedGridDataRedirects(): void
    {
        $this->get('/approvals/grid-data');
        $this->assertRedirectContains('/login');
    }

    public function testUnauthenticatedKanbanLaneRedirects(): void
    {
        $this->get('/approvals/kanban-lane?triage_state=new');
        $this->assertRedirectContains('/login');
    }

    public function testUnauthenticatedRespondRedirects(): void
    {
        $this->get('/approvals/respond/some-token');
        $this->assertRedirectContains('/login');
    }

    // =====================================================
    // Authenticated access
    // =====================================================

    public function testAuthenticatedApprovalsReturnsOk(): void
    {
        $this->authenticateAsSuperUser();
        $this->get('/approvals');
        $this->assertResponseOk();
    }

    public function testAuthenticatedNonSuperUserCanAccessApprovals(): void
    {
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/approvals');
        $this->assertResponseOk();
    }

    public function testMobileApprovalsRedirectsWhenNoPendingApprovals(): void
    {
        TableRegistry::getTableLocator()->get('WorkflowApprovals')->updateAll(
            ['status' => WorkflowApproval::STATUS_CANCELLED],
            ['status' => WorkflowApproval::STATUS_PENDING],
        );
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);

        $this->get('/approvals/mobile');

        $this->assertRedirectContains('/members/view-mobile-card');
    }

    public function testMobileApprovalsReturnsOkWhenPendingApprovalsExist(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $this->createApproval($instanceId, $executionLogId);

        $this->get('/approvals/mobile');

        $this->assertResponseOk();
        $this->assertResponseContains('mobile-approvals');
        $this->assertResponseContains('Approvals');
        $this->assertResponseContains(
            'data-mobile-approvals-per-page-value="' . AppController::MOBILE_QUEUE_DEFAULT_PER_PAGE . '"',
        );
    }

    public function testMobileApprovalsDataPaginatesPendingApprovals(): void
    {
        $this->authenticateAsSuperUser();
        $this->cancelSeededPendingApprovals();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        for ($i = 0; $i < 3; $i++) {
            $this->createApproval($instanceId, $executionLogId, 'Mobile Approval ' . $i);
        }
        $this->configRequest([
            'headers' => [
                'Accept' => 'application/json',
                'X-Requested-With' => 'XMLHttpRequest',
            ],
        ]);

        $this->get('/approvals/mobile-data?per_page=2&page=1');

        $this->assertResponseOk();
        $this->assertContentType('application/json');
        $pageOne = json_decode((string)$this->_response->getBody(), true);
        $this->assertCount(2, $pageOne['approvals'] ?? []);
        $this->assertSame(3, $pageOne['pagination']['total'] ?? null);
        $this->assertTrue($pageOne['pagination']['hasNextPage'] ?? false);

        $this->get('/approvals/mobile-data?per_page=2&page=2');

        $this->assertResponseOk();
        $pageTwo = json_decode((string)$this->_response->getBody(), true);
        $this->assertCount(1, $pageTwo['approvals'] ?? []);
        $this->assertFalse($pageTwo['pagination']['hasNextPage'] ?? true);
        $pageOneIds = array_column($pageOne['approvals'], 'id');
        $pageTwoIds = array_column($pageTwo['approvals'], 'id');
        $this->assertSame([], array_values(array_intersect($pageOneIds, $pageTwoIds)));
    }

    public function testAuthenticatedGridDataReturnsOk(): void
    {
        $this->authenticateAsSuperUser();
        $this->get('/approvals/grid-data');
        $this->assertResponseOk();
    }

    public function testDecisionsGridIdentifiesApprovalResetAfterProcessUpdate(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $approvalId = $this->createApproval(
            $instanceId,
            $executionLogId,
            'Reset decision presentation test',
        );
        $responsesTable = TableRegistry::getTableLocator()->get('WorkflowApprovalResponses');
        $responsesTable->saveOrFail($responsesTable->newEntity([
            'workflow_approval_id' => $approvalId,
            'member_id' => self::ADMIN_MEMBER_ID,
            'decision' => WorkflowApprovalResponse::DECISION_APPROVE,
            'comment' => 'Decision made before process update.',
            'responded_at' => DateTime::now(),
        ]));
        TableRegistry::getTableLocator()->get('WorkflowInstances')->updateAll(
            [
                'status' => 'cancelled',
                'error_info' => json_encode([
                    'cancellation_reason' => RecommendationApprovalRun::TERMINAL_REASON_PROCESS_RESTARTED,
                ]),
            ],
            ['id' => $instanceId],
        );
        TableRegistry::getTableLocator()->get('WorkflowApprovals')->updateAll(
            ['status' => WorkflowApproval::STATUS_CANCELLED],
            ['id' => $approvalId],
        );

        $this->get('/approvals/grid-data?view_id=sys-approvals-decisions');

        $this->assertResponseOk();
        $this->assertResponseContains('Reset decision presentation test');
        $this->assertResponseContains('Reset — approval process updated');
    }

    public function testAuthenticatedKanbanLaneReturnsOk(): void
    {
        $this->authenticateAsSuperUser();
        $this->get('/approvals/kanban-lane?triage_state=new&view_id=sys-approvals-triage-board');
        $this->assertResponseOk();
        $this->assertResponseContains('approval-kanban-lane-new');
    }

    public function testKanbanLaneShowsLoadMoreWhenMoreApprovalsExist(): void
    {
        $this->authenticateAsSuperUser();
        $this->cancelSeededPendingApprovals();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        for ($i = 0; $i < 21; $i++) {
            $this->createApproval($instanceId, $executionLogId);
        }
        $this->get('/approvals/kanban-lane?triage_state=new&view_id=sys-approvals-triage-board');

        $this->assertResponseOk();
        $this->assertResponseContains('21 approvals');
        $this->assertResponseContains('Load more');
        $this->assertResponseContains('Page 1 of 2');
        $this->assertResponseNotContains('All 20 approvals loaded');
    }

    public function testKanbanLaneSecondPageDoesNotRepeatFirstPageWhenModifiedTimestampsTie(): void
    {
        $this->authenticateAsSuperUser();
        $this->cancelSeededPendingApprovals();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $approvalIds = [];
        for ($i = 0; $i < 25; $i++) {
            $approvalIds[] = $this->createApproval($instanceId, $executionLogId, 'Approval ' . $i);
        }

        TableRegistry::getTableLocator()->get('WorkflowApprovals')->updateAll(
            ['modified' => '2026-06-14 12:00:00'],
            ['id IN' => $approvalIds],
        );

        $this->get('/approvals/kanban-lane?triage_state=new&view_id=sys-approvals-triage-board&page=1');
        $this->assertResponseOk();
        preg_match_all('/<article[^>]+data-approval-id="(\d+)"/', (string)$this->_response->getBody(), $pageOneMatches);

        $this->get('/approvals/kanban-lane?triage_state=new&view_id=sys-approvals-triage-board&page=2');
        $this->assertResponseOk();
        preg_match_all('/<article[^>]+data-approval-id="(\d+)"/', (string)$this->_response->getBody(), $pageTwoMatches);

        $pageOneIds = $pageOneMatches[1] ?? [];
        $pageTwoIds = $pageTwoMatches[1] ?? [];
        $this->assertCount(20, $pageOneIds);
        $this->assertCount(5, $pageTwoIds);
        $this->assertSame([], array_values(array_intersect($pageOneIds, $pageTwoIds)));
    }

    private function cancelSeededPendingApprovals(): void
    {
        $this->getTableLocator()->get('WorkflowApprovals')->updateAll(
            ['status' => WorkflowApproval::STATUS_CANCELLED],
            ['status' => WorkflowApproval::STATUS_PENDING],
        );
    }

    public function testKanbanLaneNextPageUrlDropsEscapedAmpersandQueryKeys(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        for ($i = 0; $i < 21; $i++) {
            $this->createApproval($instanceId, $executionLogId, 'Approval ' . $i);
        }

        $this->get(
            '/approvals/kanban-lane?view_id=sys-approvals-triage-board' .
            '&amp%3Btriage_state=reviewing&amp%3Bpage=9&triage_state=new&page=1',
        );

        $this->assertResponseOk();
        $body = (string)$this->_response->getBody();
        preg_match('/data-next-url="([^"]+)"/', $body, $matches);
        $nextUrl = $matches[1] ?? '';

        $this->assertSame(
            '/approvals/kanban-lane?view_id=sys-approvals-triage-board&amp;triage_state=new&amp;page=2',
            $nextUrl,
        );
        $this->assertStringNotContainsString('amp%3B', $nextUrl);
        $this->assertStringNotContainsString('&amp;amp', $nextUrl);
    }

    public function testKanbanLaneSearchReturnsOkWhenCurrentApproverColumnIsHidden(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $this->createApproval($instanceId, $executionLogId);

        $this->get('/approvals/kanban-lane?triage_state=new&view_id=sys-approvals-triage-board&search=499');

        $this->assertResponseOk();
        $this->assertResponseContains('approval-kanban-lane-new');
    }

    public function testKanbanGridSearchReturnsOkWhenCurrentApproverColumnIsHidden(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $this->createApproval($instanceId, $executionLogId);

        $this->get('/approvals/grid-data?view_id=sys-approvals-triage-board&search=499');

        $this->assertResponseOk();
        $this->assertResponseContains('approval-kanban');
    }

    public function testKanbanLaneSearchMatchesCachedApprovalRequestTitle(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $this->createApproval($instanceId, $executionLogId, 'Award Recommendation: Thibaut de Meaux');

        $this->get('/approvals/kanban-lane?triage_state=new&view_id=sys-approvals-triage-board&search=Thibaut%20de%20Meaux');

        $this->assertResponseOk();
        $this->assertResponseContains('Award Recommendation: Thibaut de Meaux');
    }

    public function testKanbanGridSearchMatchesCachedApprovalRequestTitle(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $this->createApproval($instanceId, $executionLogId, 'Warrant Roster: Kingdom Chatelaine');

        $this->get('/approvals/grid-data?view_id=sys-approvals-triage-board&search=Kingdom%20Chatelaine');

        $this->assertResponseOk();
        $rows = array_values(iterator_to_array($this->viewVariable('data')));
        $this->assertCount(1, $rows);
        $this->assertSame('Warrant Roster: Kingdom Chatelaine', $rows[0]->request);
    }

    public function testAwardApprovalGridPayloadRequiresGatheringFromWorkflowSlug(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext('awards-recommendation-submitted');
        $recommendation = $this->createExistingRecommendation();
        $run = $this->createRecommendationApprovalRunWithSteps((int)$recommendation->id, $instanceId, 'crown');
        $this->createApproval(
            $instanceId,
            $executionLogId,
            'Award Recommendation: Needs Gathering',
            [
                'member_id' => self::ADMIN_MEMBER_ID,
                'award_approval_run_id' => (int)$run->id,
                'award_approval_step_key' => 'crown',
            ],
        );

        $this->get('/approvals/grid-data');

        $this->assertResponseOk();
        $rows = array_values(iterator_to_array($this->viewVariable('data')));
        $this->assertNotEmpty($rows);
        $targetRows = array_values(array_filter(
            $rows,
            static fn($row): bool => (string)($row->request ?? '') === 'Award Recommendation: Needs Gathering',
        ));
        $this->assertNotEmpty($targetRows);
        $payload = json_decode((string)$targetRows[0]->bulk_response_payload, true);
        $this->assertTrue($payload['approver_config']['requires_bestowal_gathering'] ?? false);
    }

    public function testAwardApprovalGridPayloadUsesAwardsRecommendationGatheringLookup(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext('awards-recommendation-submitted');
        $recommendation = $this->createExistingRecommendation();
        $run = $this->createRecommendationApprovalRunWithSteps((int)$recommendation->id, $instanceId, 'crown');
        $this->createApproval(
            $instanceId,
            $executionLogId,
            'Award Recommendation: Ranked Gathering Lookup',
            [
                'member_id' => self::ADMIN_MEMBER_ID,
                'award_approval_run_id' => (int)$run->id,
                'award_approval_step_key' => 'crown',
            ],
        );

        $this->get('/approvals/grid-data');

        $this->assertResponseOk();
        $rows = array_values(iterator_to_array($this->viewVariable('data')));
        $this->assertNotEmpty($rows);
        $targetRows = array_values(array_filter(
            $rows,
            static fn($row): bool => (string)($row->request ?? '') === 'Award Recommendation: Ranked Gathering Lookup',
        ));
        $this->assertNotEmpty($targetRows);
        $payload = json_decode((string)$targetRows[0]->bulk_response_payload, true);
        $this->assertSame(
            '/awards/bestowals/gatherings-for-bestowal-auto-complete?recommendation_id=' . (int)$recommendation->id,
            $payload['approver_config']['bestowal_gathering_url'] ?? null,
        );
    }

    public function testAwardApprovalGridPayloadSuppressesGatheringForNonFinalApprovalStep(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext('awards-recommendation-submitted');
        $recommendation = $this->createExistingRecommendation();
        $run = $this->createRecommendationApprovalRunWithSteps((int)$recommendation->id, $instanceId, 'local');
        $this->createApproval(
            $instanceId,
            $executionLogId,
            'Award Recommendation: Non-final Step',
            [
                'member_id' => self::ADMIN_MEMBER_ID,
                'requires_bestowal_gathering' => true,
                'award_approval_run_id' => (int)$run->id,
                'award_approval_step_key' => 'local',
            ],
        );

        $this->get('/approvals/grid-data');

        $this->assertResponseOk();
        $payload = $this->approvalPayloadForRequest('Award Recommendation: Non-final Step');
        $this->assertArrayNotHasKey('requires_bestowal_gathering', $payload['approver_config']);
        $this->assertArrayNotHasKey('bestowal_gathering_url', $payload['approver_config']);
    }

    public function testAwardApprovalGridPayloadAllowsGatheringForFinalApprovalStep(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext('awards-recommendation-submitted');
        $recommendation = $this->createExistingRecommendation();
        $run = $this->createRecommendationApprovalRunWithSteps((int)$recommendation->id, $instanceId, 'crown');
        $this->createApproval(
            $instanceId,
            $executionLogId,
            'Award Recommendation: Final Step',
            [
                'member_id' => self::ADMIN_MEMBER_ID,
                'requires_bestowal_gathering' => true,
                'award_approval_run_id' => (int)$run->id,
                'award_approval_step_key' => 'crown',
            ],
        );

        $this->get('/approvals/grid-data');

        $this->assertResponseOk();
        $payload = $this->approvalPayloadForRequest('Award Recommendation: Final Step');
        $this->assertTrue($payload['approver_config']['requires_bestowal_gathering'] ?? false);
        $this->assertSame(
            '/awards/bestowals/gatherings-for-bestowal-auto-complete?recommendation_id=' . (int)$recommendation->id,
            $payload['approver_config']['bestowal_gathering_url'] ?? null,
        );
    }

    public function testAwardApprovalKanbanPayloadRequiresGatheringFromWorkflowSlug(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext('awards-recommendation-submitted');
        $recommendation = $this->createExistingRecommendation();
        $run = $this->createRecommendationApprovalRunWithSteps((int)$recommendation->id, $instanceId, 'crown');
        $approvalId = $this->createApproval(
            $instanceId,
            $executionLogId,
            'Award Recommendation: Kanban Gathering',
            [
                'member_id' => self::ADMIN_MEMBER_ID,
                'award_approval_run_id' => (int)$run->id,
                'award_approval_step_key' => 'crown',
            ],
        );

        $this->get('/approvals/kanban-lane?triage_state=new&view_id=sys-approvals-triage-board');

        $this->assertResponseOk();
        $this->assertResponseContains('Award Recommendation: Kanban Gathering');
        $this->assertResponseContains('&quot;id&quot;:' . $approvalId);
        $this->assertResponseContains('&quot;requires_bestowal_gathering&quot;:true');
    }

    public function testBestowalGatheringsAutoCompleteReturnsOnlyFutureGatherings(): void
    {
        $this->authenticateAsSuperUser();
        $futureId = $this->createGathering('ApprovalAuto Future', '+30 days');
        $this->createGathering('ApprovalAuto Past', '-30 days');

        $this->get('/approvals/bestowal-gatherings-auto-complete?q=ApprovalAuto');

        $this->assertResponseOk();
        $body = (string)$this->_response->getBody();
        $this->assertStringContainsString('Future', $body);
        $this->assertStringContainsString('data-ac-value="' . $futureId . '"', $body);
        $this->assertStringNotContainsString('ApprovalAuto Past', $body);
    }

    // =====================================================
    // Token deep-link handling
    // =====================================================

    public function testTokenDeepLinkWithInvalidToken(): void
    {
        $this->authenticateAsSuperUser();
        $this->get('/approvals/respond/invalid-token');
        // Invalid token should not cause a 500; expect redirect or 4xx
        $code = $this->_response->getStatusCode();
        $this->assertTrue(
            $code >= 200 && $code < 500,
            "Expected a non-server-error response for invalid token, got {$code}",
        );
    }

    // =====================================================
    // Legacy redirect: /authorization-approvals/my-queue
    // =====================================================

    public function testOldMyQueueRedirects(): void
    {
        $this->get('/authorization-approvals/my-queue');
        $this->assertRedirectContains('/approvals');
        $this->assertResponseCode(302);
    }

    public function testOldMyQueueWithIdRedirects(): void
    {
        $this->get('/authorization-approvals/my-queue/123');
        $this->assertRedirectContains('/approvals');
        $this->assertResponseCode(302);
    }

    // =====================================================
    // Workflow-scoped approval routes still work
    // =====================================================

    public function testWorkflowApprovalsRouteStillWorks(): void
    {
        $this->authenticateAsSuperUser();
        $this->get('/workflows/approvals');
        $this->assertResponseOk();
    }

    // =====================================================
    // Grid data response format
    // =====================================================

    public function testGridDataReturnsExpectedViewVariables(): void
    {
        $this->authenticateAsSuperUser();
        $this->get('/approvals/grid-data');
        $this->assertResponseOk();

        $this->assertNotEmpty($this->viewVariable('columns'), 'Expected columns view variable to be set');
        $gridState = $this->viewVariable('gridState');
        $this->assertNotNull($gridState, 'Expected gridState view variable to be set');
        $this->assertNotNull($this->viewVariable('data'), 'Expected data view variable to be set');
        $this->assertSame(WorkflowApproval::STATUS_PENDING, $gridState['filters']['active']['status_label']);
        $this->assertSame(
            ApprovalsGridColumns::MEMBER_SCOPE_AWAITING_RESPONSE,
            $gridState['filters']['active']['member_scope'],
        );
        $this->assertContains('status_label', $gridState['config']['lockedFilters']);
        $this->assertContains('member_scope', $gridState['config']['lockedFilters']);
        $this->assertFalse($gridState['filters']['available']['member_scope']['showInFilterMenu']);
    }

    public function testMyApprovalsGridAllowsCustomViews(): void
    {
        $this->authenticateAsSuperUser();

        $this->get('/approvals/grid-data');

        $this->assertResponseOk();
        $gridState = $this->viewVariable('gridState');
        $this->assertTrue($gridState['config']['canAddViews']);
        $this->assertSame(WorkflowApproval::STATUS_PENDING, $gridState['filters']['active']['status_label']);
        $this->assertSame(
            ApprovalsGridColumns::MEMBER_SCOPE_AWAITING_RESPONSE,
            $gridState['filters']['active']['member_scope'],
        );
        $this->assertContains('status_label', $gridState['config']['lockedFilters']);
        $this->assertContains('member_scope', $gridState['config']['lockedFilters']);
        $this->assertFalse($gridState['filters']['available']['member_scope']['showInFilterMenu']);
    }

    public function testCustomMyApprovalsViewPreservesPendingScopeFilters(): void
    {
        $this->authenticateAsSuperUser();
        $this->cancelSeededPendingApprovals();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $mineId = $this->createApproval(
            $instanceId,
            $executionLogId,
            'Custom Pending Scope Mine',
            ['member_id' => self::ADMIN_MEMBER_ID],
        );
        $otherId = $this->createApproval(
            $instanceId,
            $executionLogId,
            'Custom Pending Scope Other',
            ['member_id' => self::TEST_MEMBER_AGATHA_ID],
        );
        $viewName = 'Custom Pending Approvals ' . uniqid();
        $gridView = $this->createCustomApprovalsView(
            $viewName,
            [WorkflowApproval::STATUS_PENDING],
            ApprovalsGridColumns::MEMBER_SCOPE_AWAITING_RESPONSE,
        );
        $this->assertSame(
            ['status_label', 'member_scope'],
            array_column($gridView->getConfigArray()['filters'], 'field'),
        );

        $this->get('/approvals/grid-data?' . http_build_query([
            'view_id' => $gridView->id,
            'search' => 'Custom Pending Scope',
        ]));

        $this->assertResponseOk();
        $rows = array_values(iterator_to_array($this->viewVariable('data')));
        $rowIds = array_map(static fn($row): int => (int)$row->id, $rows);
        $this->assertContains($mineId, $rowIds);
        $this->assertNotContains($otherId, $rowIds);
        $gridState = $this->viewVariable('gridState');
        $this->assertSame((int)$gridView->id, $gridState['view']['currentId']);
        $this->assertSame($viewName, $gridState['view']['currentName']);
        $this->assertSame([WorkflowApproval::STATUS_PENDING], $gridState['filters']['active']['status_label']);
        $this->assertSame(
            [ApprovalsGridColumns::MEMBER_SCOPE_AWAITING_RESPONSE],
            $gridState['filters']['active']['member_scope'],
        );
        $this->assertContains('member_scope', $gridState['config']['lockedFilters']);
        $this->assertFalse($gridState['filters']['available']['member_scope']['showInFilterMenu']);
    }

    public function testCustomMyApprovalsViewPreservesDecisionsScopeFilters(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $mineId = $this->createApproval(
            $instanceId,
            $executionLogId,
            'Custom Decision Scope Mine',
        );
        $otherId = $this->createApproval(
            $instanceId,
            $executionLogId,
            'Custom Decision Scope Other',
        );
        $feedbackId = $this->createApproval(
            $instanceId,
            $executionLogId,
            'Custom Decision Scope Feedback',
        );
        $approvals = $this->getTableLocator()->get('WorkflowApprovals');
        $approvals->updateAll(
            ['status' => WorkflowApproval::STATUS_APPROVED],
            ['id IN' => [$mineId, $otherId, $feedbackId]],
        );
        $responses = $this->getTableLocator()->get('WorkflowApprovalResponses');
        $responses->saveOrFail($responses->newEntity([
            'workflow_approval_id' => $mineId,
            'member_id' => self::ADMIN_MEMBER_ID,
            'decision' => WorkflowApprovalResponse::DECISION_APPROVE,
            'responded_at' => DateTime::now(),
        ]));
        $responses->saveOrFail($responses->newEntity([
            'workflow_approval_id' => $otherId,
            'member_id' => self::TEST_MEMBER_AGATHA_ID,
            'decision' => WorkflowApprovalResponse::DECISION_APPROVE,
            'responded_at' => DateTime::now(),
        ]));
        $feedbackResponse = $responses->saveOrFail($responses->newEntity([
            'workflow_approval_id' => $feedbackId,
            'member_id' => self::ADMIN_MEMBER_ID,
            'decision' => WorkflowApprovalResponse::DECISION_APPROVE,
            'responded_at' => DateTime::now(),
        ]));
        $feedbackRequests = $this->getTableLocator()->get('Awards.RecommendationFeedbackRequests');
        $feedbackRequest = $feedbackRequests->saveOrFail($feedbackRequests->newEntity([
            'requester_id' => self::ADMIN_MEMBER_ID,
            'workflow_instance_id' => $instanceId,
            'status' => RecommendationFeedbackRequest::STATUS_COMPLETED,
            'message' => 'Custom decisions scope regression',
            'completed_at' => DateTime::now(),
        ]));
        $feedbackRecipients = $this->getTableLocator()
            ->get('Awards.RecommendationFeedbackRequestRecipients');
        $feedbackRecipients->saveOrFail($feedbackRecipients->newEntity([
            'feedback_request_id' => (int)$feedbackRequest->id,
            'recipient_id' => self::ADMIN_MEMBER_ID,
            'workflow_approval_id' => $feedbackId,
            'workflow_approval_response_id' => (int)$feedbackResponse->id,
            'status' => RecommendationFeedbackRequestRecipient::STATUS_RESPONDED,
            'responded_at' => DateTime::now(),
        ]));
        $decisionStatuses = [
            WorkflowApproval::STATUS_APPROVED,
            WorkflowApproval::STATUS_REJECTED,
            WorkflowApproval::STATUS_EXPIRED,
            WorkflowApproval::STATUS_CANCELLED,
        ];
        $gridView = $this->createCustomApprovalsView(
            'Custom Decisions ' . uniqid(),
            $decisionStatuses,
            ApprovalsGridColumns::MEMBER_SCOPE_RESPONDED,
        );
        $this->assertSame(
            ['status_label', 'member_scope'],
            array_column($gridView->getConfigArray()['filters'], 'field'),
        );

        $this->get('/approvals/grid-data?' . http_build_query([
            'view_id' => $gridView->id,
            'search' => 'Custom Decision Scope',
        ]));

        $this->assertResponseOk();
        $rows = array_values(iterator_to_array($this->viewVariable('data')));
        $rowIds = array_map(static fn($row): int => (int)$row->id, $rows);
        $this->assertContains($mineId, $rowIds);
        $this->assertNotContains($otherId, $rowIds);
        $this->assertNotContains($feedbackId, $rowIds);
        $gridState = $this->viewVariable('gridState');
        $this->assertSame($decisionStatuses, $gridState['filters']['active']['status_label']);
        $this->assertSame(
            [ApprovalsGridColumns::MEMBER_SCOPE_RESPONDED],
            $gridState['filters']['active']['member_scope'],
        );
        $this->assertContains('member_scope', $gridState['config']['lockedFilters']);
        $this->assertFalse($gridState['filters']['available']['member_scope']['showInFilterMenu']);
    }

    public function testMyApprovalsRequesterMemberFilterUsesDisplayedRequester(): void
    {
        $this->authenticateAsSuperUser();
        $this->cancelSeededPendingApprovals();
        [$mineInstanceId, $mineExecutionLogId] = $this->createWorkflowContext();
        [$otherInstanceId, $otherExecutionLogId] = $this->createWorkflowContext();
        $mineId = $this->createApproval(
            $mineInstanceId,
            $mineExecutionLogId,
            'Requester Member Filter Mine',
        );
        $otherId = $this->createApproval(
            $otherInstanceId,
            $otherExecutionLogId,
            'Requester Member Filter Other',
        );
        $this->getTableLocator()->get('WorkflowApprovals')->updateAll(
            ['requester_member_id' => self::ADMIN_MEMBER_ID],
            ['id' => $mineId],
        );
        $this->getTableLocator()->get('WorkflowApprovals')->updateAll(
            ['requester_member_id' => self::TEST_MEMBER_AGATHA_ID],
            ['id' => $otherId],
        );

        $this->get('/approvals/grid-data?' . http_build_query([
            'view_id' => 'sys-approvals-pending',
            'search' => 'Requester Member Filter',
            'filter' => ['requester' => self::ADMIN_MEMBER_ID],
        ]));

        $this->assertResponseOk();
        $rows = array_values(iterator_to_array($this->viewVariable('data')));
        $rowIds = array_map(static fn($row): int => (int)$row->id, $rows);
        $this->assertContains($mineId, $rowIds);
        $this->assertNotContains($otherId, $rowIds);
        $requester = $this->getTableLocator()->get('Members')->get(self::ADMIN_MEMBER_ID);
        $this->assertSame($requester->sca_name, $rows[0]->requester);
        $this->assertSame(
            (string)self::ADMIN_MEMBER_ID,
            (string)$this->viewVariable('gridState')['filters']['active']['requester'],
        );
    }

    public function testMyApprovalsAddsCountedTabForEachPendingWorkflowType(): void
    {
        $this->authenticateAsSuperUser();
        $this->cancelSeededPendingApprovals();
        $suffix = uniqid();
        $scrollName = 'Scroll Type ' . $suffix;
        $warrantName = 'Approval Type ' . $suffix;
        [$scrollInstanceId, $scrollLogId] = $this->createNamedWorkflowContext($scrollName);
        [$warrantInstanceId, $warrantLogId] = $this->createNamedWorkflowContext($warrantName);
        [$otherInstanceId, $otherLogId] = $this->createNamedWorkflowContext('Other Member Type ' . $suffix);
        [$decidedInstanceId, $decidedLogId] = $this->createNamedWorkflowContext('Decided Type ' . $suffix);
        $this->createApproval($scrollInstanceId, $scrollLogId, 'Type Tab Scroll 1');
        $this->createApproval($scrollInstanceId, $scrollLogId, 'Type Tab Scroll 2');
        $this->createApproval($warrantInstanceId, $warrantLogId, 'Type Tab Warrant');
        $this->createApproval(
            $otherInstanceId,
            $otherLogId,
            'Type Tab Other',
            ['member_id' => self::TEST_MEMBER_AGATHA_ID],
        );
        $decidedId = $this->createApproval($decidedInstanceId, $decidedLogId, 'Type Tab Decided');
        $this->getTableLocator()->get('WorkflowApprovals')->updateAll(
            ['status' => WorkflowApproval::STATUS_APPROVED],
            ['id' => $decidedId],
        );
        $responses = $this->getTableLocator()->get('WorkflowApprovalResponses');
        $responses->saveOrFail($responses->newEntity([
            'workflow_approval_id' => $decidedId,
            'member_id' => self::ADMIN_MEMBER_ID,
            'decision' => WorkflowApprovalResponse::DECISION_APPROVE,
            'responded_at' => DateTime::now(),
        ]));
        WorkflowApprovalsTable::clearPendingApprovalEligibilityCache();

        $this->get('/approvals/grid-data?search=no-matching-approvals');

        $this->assertResponseOk();
        $state = $this->viewVariable('gridState');
        $this->assertSame(
            ['Pending Action Items', $warrantName, $scrollName, 'Triage Board', 'Decisions'],
            array_column($state['view']['available'], 'name'),
        );
        $this->assertSame('sys-approvals-pending', $state['view']['currentId']);
        $byName = array_column($state['view']['available'], null, 'name');
        $this->assertSame(3, $byName['Pending Action Items']['count']);
        $this->assertSame('3 awaiting your response', $byName['Pending Action Items']['countLabel']);
        $this->assertSame(2, $byName[$scrollName]['count']);
        $this->assertSame('2 awaiting your response', $byName[$scrollName]['countLabel']);
        $this->assertSame(1, $byName[$warrantName]['count']);
        $this->assertSame(ApprovalsGridColumns::typeViewId($scrollName), $byName[$scrollName]['id']);
        $this->assertFalse($byName[$scrollName]['canManage']);
        $this->assertArrayNotHasKey('count', $byName['Decisions']);
    }

    public function testApprovalTypeTabListsOnlyThatWorkflowsApprovalsAwaitingMember(): void
    {
        $this->authenticateAsSuperUser();
        $this->cancelSeededPendingApprovals();
        $name = 'Scroll 100%_Type ' . uniqid();
        [$instanceId, $logId] = $this->createNamedWorkflowContext($name);
        [$similarInstanceId, $similarLogId] = $this->createNamedWorkflowContext($name . ' extra');
        $firstId = $this->createApproval($instanceId, $logId, 'Exact Type 1');
        $secondId = $this->createApproval($instanceId, $logId, 'Exact Type 2');
        $this->createApproval(
            $instanceId,
            $logId,
            'Exact Type Other Member',
            ['member_id' => self::TEST_MEMBER_AGATHA_ID],
        );
        $this->createApproval($similarInstanceId, $similarLogId, 'Similar Type');
        WorkflowApprovalsTable::clearPendingApprovalEligibilityCache();

        $this->get('/approvals/grid-data?' . http_build_query([
            'view_id' => ApprovalsGridColumns::typeViewId($name),
        ]));

        $this->assertResponseOk();
        $rowIds = array_map(
            static fn($row): int => (int)$row->id,
            array_values(iterator_to_array($this->viewVariable('data'))),
        );
        $this->assertEqualsCanonicalizing([$firstId, $secondId], $rowIds);
        $state = $this->viewVariable('gridState');
        $this->assertSame(ApprovalsGridColumns::typeViewId($name), $state['view']['currentId']);
        $this->assertSame($name, $state['view']['currentName']);
        $this->assertSame($name, $state['filters']['active']['workflow_name']);
        $this->assertSame(WorkflowApproval::STATUS_PENDING, $state['filters']['active']['status_label']);
    }

    public function testTableRefreshDropsHandledTypeTabAndFallsBackToPending(): void
    {
        $this->authenticateAsSuperUser();
        $this->cancelSeededPendingApprovals();
        $suffix = uniqid();
        $handledName = 'Handled Type ' . $suffix;
        $remainingName = 'Remaining Type ' . $suffix;
        [$handledInstanceId, $handledLogId] = $this->createNamedWorkflowContext($handledName);
        [$remainingInstanceId, $remainingLogId] = $this->createNamedWorkflowContext($remainingName);
        $handledId = $this->createApproval($handledInstanceId, $handledLogId);
        $this->createApproval($remainingInstanceId, $remainingLogId);
        $this->getTableLocator()->get('WorkflowApprovals')->updateAll(
            ['status' => WorkflowApproval::STATUS_APPROVED],
            ['id' => $handledId],
        );
        WorkflowApprovalsTable::clearPendingApprovalEligibilityCache();

        $this->configRequest(['headers' => ['Turbo-Frame' => 'approvals-grid-table']]);
        $this->get('/approvals/grid-data?' . http_build_query([
            'view_id' => ApprovalsGridColumns::typeViewId($handledName),
        ]));

        $this->assertResponseOk();
        $this->assertResponseContains('id="approvals-grid-table"');
        $state = $this->viewVariable('gridState');
        $this->assertSame('sys-approvals-pending', $state['view']['currentId']);
        $this->assertSame(
            ['Pending Action Items', $remainingName, 'Triage Board', 'Decisions'],
            array_column($state['view']['available'], 'name'),
        );
        $this->assertSame(1, $state['view']['available'][0]['count']);
        // Table refreshes replace the tabs without reloading full column and filter-source metadata.
        $this->assertSame([], $state['columns']['all']);
    }

    // =====================================================
    // Admin: all approvals access control
    // =====================================================

    public function testAllApprovalsRequiresAdminAccess(): void
    {
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/approvals/all');

        $code = $this->_response->getStatusCode();
        $this->assertTrue(
            $code === 403 || $code === 302,
            "Expected 403 Forbidden or 302 redirect for non-admin, got {$code}",
        );
    }

    public function testAllApprovalsAccessibleByAdmin(): void
    {
        $this->authenticateAsSuperUser();
        $this->get('/approvals/all');
        $this->assertResponseOk();
    }

    public function testAllApprovalsGridDataReturnsOkForAdmin(): void
    {
        $this->authenticateAsSuperUser();
        $this->get('/approvals/all/grid-data');
        $this->assertResponseOk();

        $this->assertNotNull($this->viewVariable('data'), 'Expected data view variable to be set');
        $this->assertNotNull($this->viewVariable('gridState'), 'Expected gridState view variable to be set');
        $this->assertNotNull($this->viewVariable('columns'), 'Expected columns view variable to be set');
    }

    // =====================================================
    // Eligible approvers requires authentication
    // =====================================================

    public function testEligibleApproversRequiresAuth(): void
    {
        $this->get('/approvals/eligible-approvers/1');
        $this->assertRedirectContains('/login');
    }

    // =====================================================
    // Record approval requires POST
    // =====================================================

    public function testRecordApprovalRequiresPost(): void
    {
        $this->authenticateAsSuperUser();
        $this->get('/approvals/record');

        $code = $this->_response->getStatusCode();
        $this->assertTrue(
            $code === 405 || $code >= 400,
            "Expected 405 Method Not Allowed or 4xx for GET to record endpoint, got {$code}",
        );
    }

    // =====================================================
    // Reassign approval requires admin
    // =====================================================

    public function testReassignApprovalRequiresAdmin(): void
    {
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->post('/approvals/reassign', [
            'approvalId' => 1,
            'newApproverId' => 2,
        ]);

        $code = $this->_response->getStatusCode();
        $this->assertTrue(
            $code === 403 || $code === 302,
            "Expected 403 Forbidden or 302 redirect for non-admin reassign, got {$code}",
        );
    }

    // =====================================================
    // Approval detail requires authentication
    // =====================================================

    public function testApprovalDetailRequiresAuth(): void
    {
        $this->get('/approvals/detail/1');
        $this->assertRedirectContains('/login');
    }

    public function testApprovalReadsDenyUnrelatedMembersWithinAndAcrossBranches(): void
    {
        $members = $this->getTableLocator()->get('Members');
        $viewer = $members->get(self::TEST_MEMBER_AGATHA_ID);
        $sameBranchMember = $members->find()
            ->where(['branch_id' => $viewer->branch_id, 'Members.id !=' => $viewer->id])
            ->firstOrFail();
        $this->assertNotSame($viewer->branch_id, $members->get(self::TEST_MEMBER_BRYCE_ID)->branch_id);
        foreach ([(int)$sameBranchMember->id, self::TEST_MEMBER_BRYCE_ID] as $ownerId) {
            [$instanceId, $logId] = $this->createWorkflowContext();
            $approvalId = $this->createApproval($instanceId, $logId, 'Private approval', ['member_id' => $ownerId]);
            $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
            $this->configRequest(['headers' => ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']]);
            foreach (['detail/', 'eligible-approvers/'] as $path) {
                $this->get('/approvals/' . $path . $approvalId);
                $this->assertResponseCode(403);
                $this->assertResponseNotContains('Private approval');
                $this->get('/approvals/' . $path . $approvalId . '?context=reassign');
                $this->assertResponseCode(403);
            }
        }
    }

    public function testAssignedApproverCanReadDetailAndNextCandidatesButNotReassignmentCandidates(): void
    {
        [$instanceId, $logId] = $this->createWorkflowContext();
        $approvalId = $this->createApproval(
            $instanceId,
            $logId,
            'Assigned approval',
            ['member_id' => self::TEST_MEMBER_AGATHA_ID],
        );
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->configRequest(['headers' => ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/approvals/detail/' . $approvalId);
        $this->assertResponseOk();
        $this->assertSame($approvalId, json_decode((string)$this->_response->getBody(), true)['approvalId']);
        $this->get('/approvals/eligible-approvers/' . $approvalId);
        $this->assertResponseOk();
        $this->get('/approvals/eligible-approvers/' . $approvalId . '?context=reassign');
        $this->assertResponseCode(403);
    }

    public function testCompletedApprovalHistoryIsLimitedToRespondentsAndAdministrators(): void
    {
        [$instanceId, $logId] = $this->createWorkflowContext();
        $approvalId = $this->createApproval($instanceId, $logId);
        $responses = $this->getTableLocator()->get('WorkflowApprovalResponses');
        $responses->saveOrFail($responses->newEntity([
            'workflow_approval_id' => $approvalId,
            'member_id' => self::TEST_MEMBER_AGATHA_ID,
            'decision' => 'approve',
            'comment' => 'Private response history sentinel',
            'responded_at' => DateTime::now(),
        ]));
        $this->getTableLocator()->get('WorkflowApprovals')->updateAll(
            ['status' => WorkflowApproval::STATUS_APPROVED],
            ['id' => $approvalId],
        );
        $this->configRequest(['headers' => ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']]);
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);
        $this->get('/approvals/detail/' . $approvalId);
        $this->assertResponseCode(403);
        $this->assertResponseNotContains('Private response history sentinel');
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/approvals/detail/' . $approvalId);
        $this->assertResponseOk();
        $this->assertResponseContains('Private response history sentinel');
        $this->get('/approvals/eligible-approvers/' . $approvalId);
        $this->assertResponseCode(403);
        $this->authenticateAsSuperUser();
        $this->get('/approvals/detail/' . $approvalId);
        $this->assertResponseOk();
    }

    public function testReassigningAnApprovalRevokesThePreviousApproversReadAccess(): void
    {
        [$instanceId, $logId] = $this->createWorkflowContext();
        $approvalId = $this->createApproval(
            $instanceId,
            $logId,
            'Reassigned approval',
            ['member_id' => self::TEST_MEMBER_AGATHA_ID],
        );
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->configRequest(['headers' => ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']]);
        $this->get('/approvals/detail/' . $approvalId);
        $this->assertResponseOk();
        $table = $this->getTableLocator()->get('WorkflowApprovals');
        $approval = $table->get($approvalId);
        $approval->approver_config = ['member_id' => self::TEST_MEMBER_BRYCE_ID];
        $table->saveOrFail($approval);
        $this->get('/approvals/detail/' . $approvalId);
        $this->assertResponseCode(403);
        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);
        $this->get('/approvals/detail/' . $approvalId);
        $this->assertResponseOk();
        $this->authenticateAsSuperUser();
        $this->get('/approvals/eligible-approvers/' . $approvalId . '?context=reassign');
        $this->assertResponseOk();
    }

    public function testMissingApprovalReadsReturnNotFound(): void
    {
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->configRequest(['headers' => ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']]);
        foreach (['detail/', 'eligible-approvers/'] as $path) {
            $this->get('/approvals/' . $path . PHP_INT_MAX);
            $this->assertResponseCode(404);
        }
    }

    public function testApprovalDetailExplainsProcessUpdateReset(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $approvalId = $this->createApproval($instanceId, $executionLogId);
        TableRegistry::getTableLocator()->get('WorkflowInstances')->updateAll(
            [
                'status' => 'cancelled',
                'error_info' => json_encode([
                    'cancellation_reason' => RecommendationApprovalRun::TERMINAL_REASON_PROCESS_RESTARTED,
                ]),
            ],
            ['id' => $instanceId],
        );
        TableRegistry::getTableLocator()->get('WorkflowApprovals')->updateAll(
            ['status' => WorkflowApproval::STATUS_CANCELLED],
            ['id' => $approvalId],
        );

        $this->configRequest([
            'headers' => [
                'Accept' => 'application/json',
                'X-Requested-With' => 'XMLHttpRequest',
            ],
        ]);
        $this->get('/approvals/detail/' . $approvalId);

        $this->assertResponseOk();
        $this->assertContentType('application/json');
        $payload = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame('cancelled', $payload['progress']['status'] ?? null);
        $this->assertSame(
            'Reset — approval process updated',
            $payload['progress']['statusLabel'] ?? null,
        );
        $this->assertSame(
            'This approval was cancelled because the approval process changed. ' .
            'A new approval was started using the current process, so earlier decisions do not count toward it.',
            $payload['progress']['statusExplanation'] ?? null,
        );
    }

    public function testUpdateTriageSavesPrivateNoteAsJson(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $approvalId = $this->createApproval($instanceId, $executionLogId);

        $this->configRequest([
            'headers' => [
                'Accept' => 'application/json',
                'X-Requested-With' => 'XMLHttpRequest',
            ],
        ]);
        $this->post('/approvals/triage', [
            'approvalId' => $approvalId,
            'state' => WorkflowApprovalTriageState::STATE_READY_TO_DECIDE,
            'note' => 'Checked the private context.',
        ]);

        $this->assertResponseOk();
        $this->assertContentType('application/json');
        $payload = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame(true, $payload['success'] ?? null);
        $this->assertSame('Checked the private context.', $payload['triage']['note'] ?? null);

        $triage = TableRegistry::getTableLocator()->get('WorkflowApprovalTriageStates')->find()
            ->where([
                'workflow_approval_id' => $approvalId,
                'member_id' => self::ADMIN_MEMBER_ID,
            ])
            ->firstOrFail();
        $this->assertSame(WorkflowApprovalTriageState::STATE_READY_TO_DECIDE, $triage->get('state'));
        $this->assertSame('Checked the private context.', $triage->get('note'));
    }

    public function testRecordApprovalAjaxFailureIncludesErrorField(): void
    {
        $this->authenticateAsSuperUser();
        $this->configRequest([
            'headers' => [
                'Accept' => 'application/json',
                'X-Requested-With' => 'XMLHttpRequest',
            ],
        ]);

        $this->post('/approvals/record', [
            'approvalId' => 999999,
            'decision' => WorkflowApprovalResponse::DECISION_APPROVE,
            'comment' => '',
        ]);

        $this->assertResponseOk();
        $this->assertContentType('application/json');
        $payload = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame(false, $payload['success'] ?? null);
        $this->assertSame('Approval not found.', $payload['error'] ?? null);
    }

    public function testBulkRecordApprovalRecordsSameTypeResponses(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $firstApprovalId = $this->createApproval($instanceId, $executionLogId, 'Bulk Approval 1', requiredCount: 2);
        $secondApprovalId = $this->createApproval($instanceId, $executionLogId, 'Bulk Approval 2', requiredCount: 2);

        $this->post('/approvals/record', [
            'approvalIds' => implode(',', [$firstApprovalId, $secondApprovalId]),
            'decision' => WorkflowApprovalResponse::DECISION_APPROVE,
            'comment' => 'Bulk approved.',
            'page_context_url' => '/approvals',
        ]);

        $this->assertRedirectContains('/approvals');
        $this->assertFlashMessage('Recorded 2 approval response(s).');
        $this->assertFlashElement('flash/success');
        $responsesTable = TableRegistry::getTableLocator()->get('WorkflowApprovalResponses');
        $responses = $responsesTable->find()
            ->where(['workflow_approval_id IN' => [$firstApprovalId, $secondApprovalId]])
            ->all();
        $this->assertCount(2, $responses);
    }

    public function testBulkRecordApprovalPersistsBestowalGatheringForWorkflowRecovery(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $approverConfig = [
            'member_id' => self::ADMIN_MEMBER_ID,
            'requires_bestowal_gathering' => true,
        ];
        $firstApprovalId = $this->createApproval(
            $instanceId,
            $executionLogId,
            'Bulk Award Approval 1',
            $approverConfig,
        );
        $secondApprovalId = $this->createApproval(
            $instanceId,
            $executionLogId,
            'Bulk Award Approval 2',
            $approverConfig,
        );
        $gatheringId = $this->createGathering('Bulk Approval Recovery Gathering', '+30 days');

        $this->post('/approvals/record', [
            'approvalIds' => implode(',', [$firstApprovalId, $secondApprovalId]),
            'decision' => WorkflowApprovalResponse::DECISION_APPROVE,
            'bestowal_gathering_id' => $gatheringId,
            'comment' => '',
            'page_context_url' => '/approvals',
        ]);

        $this->assertRedirectContains('/approvals');
        $approvalsTable = TableRegistry::getTableLocator()->get('WorkflowApprovals');
        foreach ([$firstApprovalId, $secondApprovalId] as $approvalId) {
            $approval = $approvalsTable->get($approvalId);
            $this->assertSame(WorkflowApproval::STATUS_APPROVED, $approval->status);
            $this->assertSame($gatheringId, (int)$approval->approver_config['bestowal_gathering_id']);
        }
    }

    public function testBulkRecordApprovalValidatesGatheringForEveryRecommendation(): void
    {
        $this->authenticateAsSuperUser();
        $firstAwardId = $this->createAwardForGatheringEligibility('Supported');
        $secondAwardId = $this->createAwardForGatheringEligibility('Unsupported');
        $gatheringId = $this->createGathering('Bulk Award Eligibility Gathering', '+30 days');
        $this->linkGatheringToAward($gatheringId, $firstAwardId);

        [$firstInstanceId, $firstExecutionLogId] = $this->createWorkflowContext();
        [$secondInstanceId, $secondExecutionLogId] = $this->createWorkflowContext();
        $firstRecommendation = $this->createExistingRecommendation($firstAwardId);
        $secondRecommendation = $this->createExistingRecommendation($secondAwardId);
        $this->createRecommendationApprovalRun((int)$firstRecommendation->id, $firstInstanceId);
        $this->createRecommendationApprovalRun((int)$secondRecommendation->id, $secondInstanceId);
        $approverConfig = [
            'member_id' => self::ADMIN_MEMBER_ID,
            'requires_bestowal_gathering' => true,
            'award_approval_is_final_step' => true,
        ];
        $firstApprovalId = $this->createApproval(
            $firstInstanceId,
            $firstExecutionLogId,
            'Supported Award Approval',
            $approverConfig,
        );
        $secondApprovalId = $this->createApproval(
            $secondInstanceId,
            $secondExecutionLogId,
            'Unsupported Award Approval',
            $approverConfig,
        );

        $this->post('/approvals/record', [
            'approvalIds' => implode(',', [$firstApprovalId, $secondApprovalId]),
            'decision' => WorkflowApprovalResponse::DECISION_APPROVE,
            'bestowal_gathering_id' => $gatheringId,
            'comment' => '',
            'page_context_url' => '/approvals',
        ]);

        $this->assertRedirectContains('/approvals');
        $this->assertFlashMessage('Select a valid, future gathering for the bestowal.');
        $this->assertFlashElement('flash/error');
        $responsesTable = TableRegistry::getTableLocator()->get('WorkflowApprovalResponses');
        $this->assertSame(
            0,
            $responsesTable->find()
                ->where(['workflow_approval_id IN' => [$firstApprovalId, $secondApprovalId]])
                ->count(),
        );
        $approvalsTable = TableRegistry::getTableLocator()->get('WorkflowApprovals');
        foreach ([$firstApprovalId, $secondApprovalId] as $approvalId) {
            $approval = $approvalsTable->get($approvalId);
            $this->assertSame(WorkflowApproval::STATUS_PENDING, $approval->status);
            $this->assertArrayNotHasKey('bestowal_gathering_id', $approval->approver_config);
        }
    }

    public function testBulkRecordApprovalRejectsMixedApprovalTypes(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $firstApprovalId = $this->createApproval($instanceId, $executionLogId, 'Bulk Approval 1');
        $secondApprovalId = $this->createApproval(
            $instanceId,
            $executionLogId,
            'Bulk Approval 2',
            ['member_id' => self::ADMIN_MEMBER_ID, 'requires_comment' => true],
        );

        $this->post('/approvals/record', [
            'approvalIds' => implode(',', [$firstApprovalId, $secondApprovalId]),
            'decision' => WorkflowApprovalResponse::DECISION_APPROVE,
            'comment' => '',
            'page_context_url' => '/approvals',
        ]);

        $this->assertRedirectContains('/approvals');
        $responsesTable = TableRegistry::getTableLocator()->get('WorkflowApprovalResponses');
        $responseCount = $responsesTable->find()
            ->where(['workflow_approval_id IN' => [$firstApprovalId, $secondApprovalId]])
            ->count();
        $this->assertSame(0, $responseCount);
    }

    public function testRecordApprovalAllowsAwardBestowalApprovalWithoutGathering(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $approvalId = $this->createApproval(
            $instanceId,
            $executionLogId,
            'Award Approval',
            [
                'member_id' => self::ADMIN_MEMBER_ID,
                'requires_bestowal_gathering' => true,
            ],
        );

        $this->post('/approvals/record', [
            'approvalId' => $approvalId,
            'decision' => WorkflowApprovalResponse::DECISION_APPROVE,
            'comment' => '',
            'page_context_url' => '/approvals',
        ]);

        $this->assertRedirectContains('/approvals');
        $responsesTable = TableRegistry::getTableLocator()->get('WorkflowApprovalResponses');
        $responseCount = $responsesTable->find()
            ->where(['workflow_approval_id' => $approvalId])
            ->count();
        $this->assertSame(1, $responseCount);
    }

    public function testRecordApprovalPersistsBestowalGatheringForWorkflowRecovery(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $approvalId = $this->createApproval(
            $instanceId,
            $executionLogId,
            'Award Approval Recovery',
            [
                'member_id' => self::ADMIN_MEMBER_ID,
                'requires_bestowal_gathering' => true,
            ],
            requiredCount: 2,
        );
        $gatheringId = $this->createGathering('Approval Recovery Gathering', '+30 days');

        $this->post('/approvals/record', [
            'approvalId' => $approvalId,
            'decision' => WorkflowApprovalResponse::DECISION_APPROVE,
            'bestowal_gathering_id' => $gatheringId,
            'comment' => '',
            'page_context_url' => '/approvals',
        ]);

        $this->assertRedirectContains('/approvals');
        $approval = TableRegistry::getTableLocator()->get('WorkflowApprovals')->get($approvalId);
        $this->assertSame(WorkflowApproval::STATUS_PENDING, $approval->status);
        $this->assertTrue($approval->approver_config['requires_bestowal_gathering']);
        $this->assertSame($gatheringId, (int)$approval->approver_config['bestowal_gathering_id']);
    }

    public function testRecordApprovalRejectsPastGatheringForAwardBestowalApproval(): void
    {
        $this->authenticateAsSuperUser();
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $approvalId = $this->createApproval(
            $instanceId,
            $executionLogId,
            'Award Approval',
            [
                'member_id' => self::ADMIN_MEMBER_ID,
                'requires_bestowal_gathering' => true,
            ],
        );
        $pastGatheringId = $this->createGathering('ApprovalAuto Past Submit', '-30 days');

        $this->post('/approvals/record', [
            'approvalId' => $approvalId,
            'decision' => WorkflowApprovalResponse::DECISION_APPROVE,
            'bestowal_gathering_id' => $pastGatheringId,
            'comment' => '',
            'page_context_url' => '/approvals',
        ]);

        $this->assertRedirectContains('/approvals');
        $responsesTable = TableRegistry::getTableLocator()->get('WorkflowApprovalResponses');
        $responseCount = $responsesTable->find()
            ->where(['workflow_approval_id' => $approvalId])
            ->count();
        $this->assertSame(0, $responseCount);
    }

    /**
     * @return array{0:int,1:int}
     */
    private function createWorkflowContext(?string $definitionSlug = null): array
    {
        $defTable = TableRegistry::getTableLocator()->get('WorkflowDefinitions');
        $def = null;
        if ($definitionSlug !== null) {
            $def = $defTable->find()->where(['slug' => $definitionSlug])->first();
        }
        if (!$def) {
            $def = $defTable->newEntity([
                'name' => 'Approvals Controller Test ' . uniqid(),
                'slug' => $definitionSlug ?? 'approvals-controller-test-' . uniqid(),
                'trigger_type' => 'manual',
            ]);
            $defTable->saveOrFail($def);
        }

        $versionsTable = TableRegistry::getTableLocator()->get('WorkflowVersions');
        $versionNumber = ((int)$versionsTable->find()
            ->where(['workflow_definition_id' => $def->id])
            ->select(['max_version' => $versionsTable->find()->func()->max('version_number')])
            ->first()
            ?->get('max_version')) + 1;
        $version = $versionsTable->newEntity([
            'workflow_definition_id' => $def->id,
            'version_number' => $versionNumber,
            'definition' => [
                'nodes' => [
                    'trigger' => ['type' => 'trigger', 'outputs' => [['target' => 'end']]],
                    'end' => ['type' => 'end', 'outputs' => []],
                ],
            ],
            'status' => 'published',
        ]);
        $versionsTable->saveOrFail($version);

        $instancesTable = TableRegistry::getTableLocator()->get('WorkflowInstances');
        $instance = $instancesTable->newEntity([
            'workflow_definition_id' => $def->id,
            'workflow_version_id' => $version->id,
            'status' => 'waiting',
            'context' => [],
        ]);
        $instancesTable->saveOrFail($instance);

        $logsTable = TableRegistry::getTableLocator()->get('WorkflowExecutionLogs');
        $log = $logsTable->newEntity([
            'workflow_instance_id' => $instance->id,
            'node_id' => 'approval_node',
            'node_type' => 'approval',
            'status' => 'waiting',
        ]);
        $logsTable->saveOrFail($log);

        return [(int)$instance->id, (int)$log->id];
    }

    /**
     * Create a workflow context whose definition has the given display name.
     *
     * @return array{0:int,1:int} Workflow instance and execution log IDs.
     */
    private function createNamedWorkflowContext(string $name): array
    {
        [$instanceId, $executionLogId] = $this->createWorkflowContext();
        $instance = $this->getTableLocator()->get('WorkflowInstances')->get($instanceId);
        $this->getTableLocator()->get('WorkflowDefinitions')->updateAll(
            ['name' => $name],
            ['id' => $instance->workflow_definition_id],
        );

        return [$instanceId, $executionLogId];
    }

    private function createApproval(
        int $instanceId,
        int $executionLogId,
        string $requestTitle = 'Approval Required: Test Request',
        array $approverConfig = ['member_id' => self::ADMIN_MEMBER_ID],
        int $requiredCount = 1,
    ): int {
        $approvalsTable = TableRegistry::getTableLocator()->get('WorkflowApprovals');
        $approval = $approvalsTable->newEntity([
            'workflow_instance_id' => $instanceId,
            'node_id' => 'approval_node',
            'execution_log_id' => $executionLogId,
            'approver_type' => WorkflowApproval::APPROVER_TYPE_MEMBER,
            'approver_config' => $approverConfig,
            'request_title' => $requestTitle,
            'required_count' => $requiredCount,
            'approved_count' => 0,
            'rejected_count' => 0,
            'status' => WorkflowApproval::STATUS_PENDING,
            'allow_parallel' => true,
            'version' => 1,
        ]);
        $approvalsTable->saveOrFail($approval);

        return (int)$approval->id;
    }

    /**
     * @param array<int, string> $statuses
     */
    private function createCustomApprovalsView(
        string $name,
        array $statuses,
        string $memberScope,
    ): GridView {
        $currentUser = $this->getTableLocator()->get('Members')->get(self::ADMIN_MEMBER_ID);
        $gridView = (new GridViewService())->createView([
            'grid_key' => 'Workflows.approvals.main',
            'name' => $name,
            'config' => json_encode([
                'filters' => [
                    [
                        'field' => 'status_label',
                        'operator' => 'in',
                        'value' => $statuses,
                    ],
                    [
                        'field' => 'member_scope',
                        'operator' => 'in',
                        'value' => [$memberScope],
                    ],
                ],
                'sort' => [],
                'columns' => [],
                'pageSize' => 25,
            ]),
        ], $currentUser);
        $this->assertNotFalse($gridView, 'Failed to create custom My Approvals grid view');

        return $gridView;
    }

    private function createExistingRecommendation(?int $awardId = null): Recommendation
    {
        $member = TableRegistry::getTableLocator()->get('Members')->get(self::ADMIN_MEMBER_ID);
        $awardId ??= (int)TableRegistry::getTableLocator()->get('Awards.Awards')
            ->find()
            ->select(['id'])
            ->firstOrFail()
            ->id;
        $statuses = Recommendation::getStatuses();
        $status = array_key_first($statuses);

        $recommendations = TableRegistry::getTableLocator()->get('Awards.Recommendations');
        $recommendation = $recommendations->newEntity([
            'requester_id' => (int)$member->id,
            'member_id' => (int)$member->id,
            'branch_id' => (int)$member->branch_id,
            'award_id' => $awardId,
            'status' => $status,
            'state' => $statuses[$status][0],
            'state_date' => DateTime::now(),
            'requester_sca_name' => (string)$member->sca_name,
            'member_sca_name' => (string)$member->sca_name,
            'contact_email' => (string)$member->email_address,
            'contact_number' => (string)($member->phone_number ?? ''),
            'reason' => 'Unified approval gathering lookup test',
            'call_into_court' => 'Not Set',
            'court_availability' => 'Not Set',
            'person_to_notify' => '',
            'not_found' => false,
        ]);

        return $recommendations->saveOrFail($recommendation);
    }

    private function createRecommendationApprovalRun(int $recommendationId, int $workflowInstanceId): RecommendationApprovalRun
    {
        $approvalProcesses = TableRegistry::getTableLocator()->get('Awards.ApprovalProcesses');
        $approvalProcess = $approvalProcesses->find()->select(['id'])->first();
        if ($approvalProcess === null) {
            $approvalProcess = $approvalProcesses->saveOrFail($approvalProcesses->newEntity([
                'name' => 'Unified Approval Lookup Test',
                'description' => 'Seeded by unified approval controller test.',
                'is_active' => true,
            ]));
        }

        $runs = TableRegistry::getTableLocator()->get('Awards.RecommendationApprovalRuns');

        return $runs->saveOrFail($runs->newEntity([
            'recommendation_id' => $recommendationId,
            'approval_process_id' => (int)$approvalProcess->id,
            'workflow_instance_id' => $workflowInstanceId,
            'status' => RecommendationApprovalRun::STATUS_IN_PROGRESS,
            'current_step_key' => 'approval',
            'current_step_label' => 'Approval',
            'started' => DateTime::now(),
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function approvalPayloadForRequest(string $requestTitle): array
    {
        $rows = array_values(iterator_to_array($this->viewVariable('data')));
        $this->assertNotEmpty($rows);
        $targetRows = array_values(array_filter(
            $rows,
            static fn($row): bool => (string)($row->request ?? '') === $requestTitle,
        ));
        $this->assertNotEmpty($targetRows);
        $payload = json_decode((string)$targetRows[0]->bulk_response_payload, true);
        $this->assertIsArray($payload);

        return $payload;
    }

    private function createRecommendationApprovalRunWithSteps(
        int $recommendationId,
        int $workflowInstanceId,
        string $currentStepKey,
    ): RecommendationApprovalRun {
        $approvalProcesses = TableRegistry::getTableLocator()->get('Awards.ApprovalProcesses');
        $approvalProcess = $approvalProcesses->saveOrFail($approvalProcesses->newEntity([
            'name' => 'Unified Approval Step Test ' . uniqid('', true),
            'description' => 'Seeded by unified approval controller test.',
            'is_active' => true,
            'approval_process_steps' => [
                [
                    'step_key' => 'local',
                    'label' => 'Local approval',
                    'sequence' => 1,
                    'step_type' => ApprovalProcessStep::STEP_TYPE_APPROVAL,
                    'approver_type' => ApprovalProcessStep::APPROVER_TYPE_MEMBER,
                    'approver_source_id' => self::ADMIN_MEMBER_ID,
                    'branch_mode' => ApprovalProcessStep::BRANCH_MODE_AWARD,
                    'threshold_mode' => ApprovalProcessStep::THRESHOLD_ANY,
                    'on_reject' => ApprovalProcessStep::ACTION_RETURN_PREVIOUS,
                    'on_request_changes' => ApprovalProcessStep::ACTION_RETURN_PREVIOUS,
                    'retain_read_visibility' => true,
                ],
                [
                    'step_key' => 'crown',
                    'label' => 'Crown approval',
                    'sequence' => 2,
                    'step_type' => ApprovalProcessStep::STEP_TYPE_APPROVAL,
                    'approver_type' => ApprovalProcessStep::APPROVER_TYPE_MEMBER,
                    'approver_source_id' => self::ADMIN_MEMBER_ID,
                    'branch_mode' => ApprovalProcessStep::BRANCH_MODE_AWARD,
                    'threshold_mode' => ApprovalProcessStep::THRESHOLD_ANY,
                    'on_reject' => ApprovalProcessStep::ACTION_RETURN_PREVIOUS,
                    'on_request_changes' => ApprovalProcessStep::ACTION_RETURN_PREVIOUS,
                    'retain_read_visibility' => true,
                ],
            ],
        ], ['associated' => ['ApprovalProcessSteps']]));

        $runs = TableRegistry::getTableLocator()->get('Awards.RecommendationApprovalRuns');

        return $runs->saveOrFail($runs->newEntity([
            'recommendation_id' => $recommendationId,
            'approval_process_id' => (int)$approvalProcess->id,
            'workflow_instance_id' => $workflowInstanceId,
            'status' => RecommendationApprovalRun::STATUS_IN_PROGRESS,
            'current_step_key' => $currentStepKey,
            'current_step_label' => $currentStepKey === 'crown' ? 'Crown approval' : 'Local approval',
            'started' => DateTime::now(),
        ]));
    }

    private function createGathering(string $name, string $startModifier): int
    {
        $branches = TableRegistry::getTableLocator()->get('Branches');
        $branch = $branches->find()->select(['id'])->firstOrFail();
        $types = TableRegistry::getTableLocator()->get('GatheringTypes');
        $type = $types->find()->select(['id'])->firstOrFail();
        $startDate = date('Y-m-d H:i:s', strtotime($startModifier));

        $gatherings = TableRegistry::getTableLocator()->get('Gatherings');
        $gathering = $gatherings->newEntity([
            'branch_id' => (int)$branch->id,
            'gathering_type_id' => (int)$type->id,
            'name' => $name,
            'start_date' => $startDate,
            'end_date' => $startDate,
            'location' => 'Test Hall',
            'created_by' => self::ADMIN_MEMBER_ID,
        ]);
        $gatherings->saveOrFail($gathering);

        return (int)$gathering->id;
    }

    private function linkGatheringToAward(int $gatheringId, int $awardId): void
    {
        $gatheringActivities = TableRegistry::getTableLocator()->get('GatheringActivities');
        $activity = $gatheringActivities->saveOrFail($gatheringActivities->newEntity([
            'name' => 'Approval award activity ' . uniqid('', true),
        ]));
        $awardActivities = TableRegistry::getTableLocator()->get('Awards.AwardGatheringActivities');
        $awardActivities->saveOrFail($awardActivities->newEntity([
            'award_id' => $awardId,
            'gathering_activity_id' => (int)$activity->id,
        ]));
        $gatheringActivityLinks = TableRegistry::getTableLocator()->get('GatheringsGatheringActivities');
        $gatheringActivityLinks->saveOrFail($gatheringActivityLinks->newEntity([
            'gathering_id' => $gatheringId,
            'gathering_activity_id' => (int)$activity->id,
            'sort_order' => 1,
            'not_removable' => false,
        ]));
    }

    private function createAwardForGatheringEligibility(string $label): int
    {
        $awards = TableRegistry::getTableLocator()->get('Awards.Awards');
        $seedAward = $awards->find()
            ->select(['domain_id', 'level_id', 'branch_id'])
            ->where(['is_active' => true])
            ->firstOrFail();
        $suffix = uniqid('', true);
        $award = $awards->saveOrFail($awards->newEntity([
            'name' => $label . ' gathering eligibility award ' . $suffix,
            'abbreviation' => strtoupper(substr(sha1($suffix), 0, 12)),
            'domain_id' => (int)$seedAward->domain_id,
            'level_id' => (int)$seedAward->level_id,
            'branch_id' => (int)$seedAward->branch_id,
            'is_active' => true,
        ]));

        return (int)$award->id;
    }
}
